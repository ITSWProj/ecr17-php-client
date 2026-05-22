<?php

namespace Protocollo17\Pos;

use RuntimeException;

/**
 * ============================================================================
 *  Protocol17Client — PHP client for POS amount exchange over "Protocollo 17"
 * ============================================================================
 *
 * Implements the Italian "ECR17" standard (a.k.a. Protocollo 17 / Ingenico
 * protocol) for communication between a cash register (ECR) and a payment
 * terminal (POS) over TCP/IP.
 *
 * Protocol reference (public Nexi "Traditional POS" documentation):
 *   https://developer.nexigroup.com/traditionalpos/en-EU/docs/
 *
 * This library is NOT affiliated with, endorsed by, or supported by Nexi,
 * PAX, Ingenico, or any acquirer. Use at your own risk. See README/DISCLAIMER.
 *
 * --- TRANSACTION FLOW -------------------------------------------------------
 *
 *   ECR (cash register)                     POS (terminal)
 *      |                                         |
 *      |---- STX | request | ETX | LRC --------> |   send amount
 *      | <--- ACK | ETX | LRC ------------------ |   "frame received OK"
 *      |     (or NAK if frame is malformed)      |
 *      | <--- SOH | "Insert card" | EOT -------- |   status messages
 *      | <--- SOH | "Enter PIN"    | EOT -------- |  (display, no ack needed)
 *      | <--- STX | response | ETX | LRC ------- |   final result
 *      |---- ACK | ETX | LRC ------------------> |   "result received OK"
 *      |                                         |
 *
 * --- LRC CALCULATION --------------------------------------------------------
 *
 *   Control byte appended to each frame, computed with an XOR starting from a
 *   BASE VALUE of 0x7F (NOT 0x00 as in standard LRC implementations!).
 *   The $lrcMode selects WHICH bytes enter the XOR:
 *     - 'stx'       : 0x7F ^ STX ^ payload ^ ETX
 *     - 'std'       : 0x7F ^ payload ^ ETX
 *     - 'noetx'     : 0x7F ^ payload
 *     - 'stx_noetx' : 0x7F ^ STX ^ payload
 *
 *   IMPORTANT: the correct mode depends on the terminal/acquirer. It has been
 *   reported that some PAX terminals require 'stx'. Always verify on YOUR
 *   device with a minimal test amount. The mode is fully parametric.
 *
 * --- QUICK USAGE ------------------------------------------------------------
 *
 *   $client = new Protocol17Client(
 *       host:           '192.168.1.100',
 *       port:           10000,
 *       terminalId:     '00000000',   // wildcard accepted by the terminal
 *       cashRegisterId: '00000001',
 *       lrcMode:        'stx',
 *   );
 *   $result = $client->pay(100, fn($status) => echo "POS: $status\n"); // EUR 1.00
 *
 *   if ($result['approved']) { ... } else { ... $result['description'] }
 * ============================================================================
 */
class Protocol17Client
{
    // --- Protocol control characters (ASCII) ---
    private const STX = "\x02"; // Start of Text       — start of application frame
    private const ETX = "\x03"; // End of Text         — end of application frame
    private const EOT = "\x04"; // End of Transmission — end of a status message
    private const SOH = "\x01"; // Start of Heading    — start of a status message
    private const ACK = "\x06"; // Acknowledge         — frame received OK
    private const NAK = "\x15"; // Negative Acknowledge — malformed frame, retransmit

    /** Base value the LRC computation starts from (Nexi spec: 0x7F). */
    private const LRC_BASE = 0x7F;

    /**
     * @param string        $host           Terminal IP address (e.g. "192.168.1.100").
     * @param int           $port           Terminal TCP port (often 10000; check the menu).
     * @param string        $terminalId     Terminal ID (8 digits). "00000000" is a wildcard
     *                                       accepted by the terminal, handy for testing.
     *                                       In production use the real TID for reconciliation.
     * @param string        $cashRegisterId Cash register identifier (8 digits), your choice.
     * @param int           $connectTimeout TCP connect timeout in seconds.
     * @param int           $readTimeout    Read timeout in seconds; must cover the whole
     *                                       transaction (card wait + PIN + host): 90-120s.
     * @param string        $lrcMode        LRC mode: stx|std|noetx|stx_noetx.
     * @param callable|null $debugLog        Optional byte-level log callback: fn(string).
     */
    public function __construct(
        private string $host,
        private int $port,
        private string $terminalId = '00000000',
        private string $cashRegisterId = '00000001',
        private int $connectTimeout = 5,
        private int $readTimeout = 120,
        private string $lrcMode = 'stx',
        private $debugLog = null,
    ) {}

    /**
     * Run a payment transaction.
     *
     * @param int           $amountCents Amount in CENTS (e.g. EUR 1.00 => 100).
     * @param callable|null $onStatus    Called for each status message the terminal
     *                                    sends during the transaction: fn(string $msg).
     *
     * @return array Structured result (see parseResponse). Main keys:
     *               'approved' (bool), 'result' ("00"/"01"/...), 'result_desc',
     *               and when approved: 'pan', 'auth_code', 'read_type', 'stan'...
     *
     * @throws RuntimeException on connection error, NAK, timeout or unexpected frame.
     */
    public function pay(int $amountCents, ?callable $onStatus = null): array
    {
        $socket = @stream_socket_client(
            "tcp://{$this->host}:{$this->port}", $errno, $errstr, $this->connectTimeout
        );
        if (!$socket) {
            throw new RuntimeException("Connection failed: $errstr ($errno)");
        }
        stream_set_timeout($socket, $this->readTimeout);

        try {
            // === STEP 1: send the payment request ===
            $msg = $this->buildPaymentMessage($amountCents);
            $this->writeFrame($socket, $msg);

            // === STEP 2: physical confirmation (ACK/NAK) of the request ===
            $conf = $this->readControl($socket);
            if ($conf === 'NAK') {
                throw new RuntimeException('Terminal rejected the request (NAK) - check LRC/structure');
            }
            if ($conf !== 'ACK') {
                throw new RuntimeException("Expected ACK, got: $conf");
            }
            $this->log('Request accepted (ACK), transaction in progress...');

            // === STEP 3: status messages loop + final response ===
            while (true) {
                $first = $this->readByte($socket);

                // --- Status message: SOH + 20 chars + EOT (NOT acknowledged) ---
                if ($first === self::SOH) {
                    $text = $this->readExactly($socket, 20);
                    $eot  = $this->readByte($socket);
                    if ($eot !== self::EOT) {
                        $this->log('Warning: status message without trailing EOT');
                    }
                    if ($onStatus) $onStatus(trim($text));
                    continue;
                }

                // --- Final application response: STX + payload + ETX + LRC ---
                if ($first === self::STX) {
                    $payload = '';
                    while (true) {
                        $b = $this->readByte($socket);
                        if ($b === self::ETX) break;
                        $payload .= $b;
                        if (strlen($payload) > 1024) {
                            throw new RuntimeException('Response too long');
                        }
                    }
                    $lrcRx   = ord($this->readByte($socket));
                    $lrcCalc = $this->lrc($payload . self::ETX);
                    if ($lrcRx !== $lrcCalc) {
                        $this->log(sprintf('Response LRC mismatch: rx=%02X calc=%02X', $lrcRx, $lrcCalc));
                    }

                    // STEP 4: acknowledge the result (3-byte ACK)
                    $this->writeControl($socket, self::ACK);

                    return $this->parseResponse($payload);
                }

                if ($first === self::EOT) {
                    throw new RuntimeException('Terminal closed the session without a final response');
                }

                throw new RuntimeException('Unexpected byte: ' . bin2hex($first));
            }
        } finally {
            fclose($socket);
        }
    }

    /**
     * Build the 167-char fixed-position payment application message.
     * Structure per Nexi "Payment request message".
     */
    private function buildPaymentMessage(int $amountCents): string
    {
        $m  = str_pad($this->terminalId, 8, '0', STR_PAD_LEFT);     // pos 1   Terminal ID (8)
        $m .= '0';                                                  // pos 9   Reserved '0'
        $m .= 'P';                                                  // pos 10  Message code 'P'
        $m .= str_pad($this->cashRegisterId, 8, '0', STR_PAD_LEFT); // pos 11  Cash register ID (8)
        $m .= '0';                                                  // pos 19  Additional data: no
        $m .= '00';                                                 // pos 20  Reserved (2)
        $m .= '0';                                                  // pos 22  Card not yet inserted
        $m .= '0';                                                  // pos 23  Payment type: automatic
        $m .= str_pad((string)$amountCents, 8, '0', STR_PAD_LEFT);  // pos 24  Amount in cents (8)
        $m .= str_repeat(' ', 128);                                 // pos 32  Text to print (128)
        $m .= '00000000';                                           // pos 160 Reserved (8)
        return $m; // total length: 167
    }

    /** Send an application frame: STX | payload | ETX | LRC. */
    private function writeFrame($socket, string $payload): void
    {
        $frame = self::STX . $payload . self::ETX . chr($this->lrc($payload . self::ETX));
        $this->log('TX frame (' . strlen($frame) . ' bytes): ' . bin2hex($frame));
        $this->fullWrite($socket, $frame);
    }

    /** Send a control message (ACK/NAK): ctrl | ETX | LRC (3 bytes). */
    private function writeControl($socket, string $ctrl): void
    {
        $frame = $ctrl . self::ETX . chr($this->lrc($ctrl . self::ETX));
        $this->fullWrite($socket, $frame);
        $this->log('TX ctrl: ' . bin2hex($frame));
    }

    /** Read the terminal's physical confirmation and consume the trailing ETX+LRC. */
    private function readControl($socket): string
    {
        $b = $this->readByte($socket);
        if ($b === self::ACK || $b === self::NAK) {
            $this->readByte($socket); // ETX
            $this->readByte($socket); // LRC
            return $b === self::ACK ? 'ACK' : 'NAK';
        }
        return 'UNKNOWN(' . bin2hex($b) . ')';
    }

    /**
     * Compute the LRC starting from base value 0x7F.
     * @param string $dataWithEtx payload with ETX already appended.
     */
    private function lrc(string $dataWithEtx): int
    {
        $payload = substr($dataWithEtx, 0, -1); // strip trailing ETX
        $lrc = self::LRC_BASE;                  // 0x7F

        switch ($this->lrcMode) {
            case 'stx':       // 0x7F ^ STX ^ payload ^ ETX
                $lrc ^= ord(self::STX);
                $bytes = $payload . self::ETX;
                break;
            case 'noetx':     // 0x7F ^ payload
                $bytes = $payload;
                break;
            case 'stx_noetx': // 0x7F ^ STX ^ payload
                $lrc ^= ord(self::STX);
                $bytes = $payload;
                break;
            case 'std':       // 0x7F ^ payload ^ ETX
            default:
                $bytes = $payload . self::ETX;
                break;
        }

        for ($i = 0, $l = strlen($bytes); $i < $l; $i++) {
            $lrc ^= ord($bytes[$i]);
        }
        return $lrc & 0xFF;
    }

    /**
     * Parse the payment response message.
     * Handles both code 'E' (no currency exchange) and 'V' (with DCC).
     */
    private function parseResponse(string $p): array
    {
        $out = [
            'terminal_id'  => substr($p, 0, 8),   // pos 1,  len 8
            'message_code' => substr($p, 9, 1),   // pos 10: 'E' or 'V'
            'result'       => substr($p, 10, 2),  // pos 11, len 2
        ];
        $out['approved'] = $out['result'] === '00';

        $out['result_desc'] = match ($out['result']) {
            '00'    => 'Approved',
            '01'    => 'Declined/cancelled',
            '05'    => 'Card not present',
            '09'    => 'Unknown tag from GT',
            default => 'Unknown',
        };

        if ($out['result'] === '00') {
            // --- Positive transaction ---
            $out['pan']          = ltrim(substr($p, 12, 19), '0'); // pos 13, len 19
            $out['read_type']    = substr($p, 31, 3);              // pos 32, len 3 (ICC/MAG/...)
            $out['auth_code']    = trim(substr($p, 34, 6));        // pos 35, len 6
            $out['datetime_raw'] = substr($p, 40, 7);              // pos 41, len 7 (DDDHHMM)
            $out['datetime']     = $this->decodeDateTime($out['datetime_raw']);
        } else {
            // --- Negative transaction ---
            $out['description']  = trim(substr($p, 12, 24));       // pos 13, len 24
            // pos 37, len 11: reserved
        }

        // --- Common fields (present in both positive and negative responses) ---
        $out['card_type'] = match (substr($p, 47, 1)) {            // pos 48
            '1'     => 'Debit (Bancomat)',
            '2'     => 'Credit card',
            '3'     => 'Other card',
            default => 'N/A',
        };
        $out['acquirer_id'] = trim(substr($p, 48, 11));            // pos 49, len 11
        $out['stan']        = substr($p, 59, 6);                   // pos 60, len 6
        $out['online_id']   = substr($p, 65, 6);                   // pos 66, len 6

        // --- Currency exchange data (only when code 'V') ---
        if ($out['message_code'] === 'V' && strlen($p) >= 83) {
            $out['action_code']    = substr($p, 71, 3);            // pos 72, len 3
            $out['original_amount']= (int) substr($p, 74, 8);      // pos 75, len 8
            $out['dcc']            = substr($p, 82, 1) === '1';    // pos 83, len 1
            if ($out['dcc']) {
                $out['exchange_rate']  = substr($p, 83, 8);        // pos 84,  len 8
                $out['currency']       = substr($p, 91, 3);        // pos 92,  len 3
                $out['dcc_amount']     = (int) substr($p, 94, 12); // pos 95,  len 12
                $out['dcc_precision']  = (int) substr($p, 106, 1); // pos 107, len 1
            }
        }

        $out['raw'] = $p; // always available as a debugging safety net
        return $out;
    }

    /**
     * Decode DDDHHMM into a readable date.
     * DDD = days since Jan 1st of the current year (day 1 = Jan 1st).
     * Example: "2111520" => 29/07 15:20.
     */
    private function decodeDateTime(string $dddhhmm): ?string
    {
        if (!preg_match('/^(\d{3})(\d{2})(\d{2})$/', $dddhhmm, $mt)) {
            return null;
        }
        [, $days, $hh, $mm] = $mt;
        $year = (int) date('Y');
        $date = \DateTime::createFromFormat('Y-m-d', "$year-01-01")
            ->modify('+' . ((int)$days - 1) . ' days');
        return $date->format('d/m/Y') . " {$hh}:{$mm}";
    }

    /** Write all bytes to the socket, handling partial writes. */
    private function fullWrite($socket, string $data): void
    {
        $w = 0; $t = strlen($data);
        while ($w < $t) {
            $n = fwrite($socket, substr($data, $w));
            if (!$n) throw new RuntimeException('Write failed');
            $w += $n;
        }
    }

    /** Read exactly 1 byte, handling timeout and disconnection. */
    private function readByte($socket): string
    {
        $b = fread($socket, 1);
        $meta = stream_get_meta_data($socket);
        if ($meta['timed_out']) throw new RuntimeException('Read timeout');
        if ($b === '' || $b === false) {
            if (feof($socket)) throw new RuntimeException('Terminal closed the connection');
            throw new RuntimeException('Read failed');
        }
        return $b;
    }

    /** Read exactly N bytes. */
    private function readExactly($socket, int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) $buf .= $this->readByte($socket);
        return $buf;
    }

    /** Forward a message to the debug callback, if set. */
    private function log(string $msg): void
    {
        if ($this->debugLog) ($this->debugLog)($msg);
    }
}
