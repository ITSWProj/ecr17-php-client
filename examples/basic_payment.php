<?php

/**
 * Minimal standalone example for Protocol17Client.
 * Esempio standalone minimale per Protocol17Client.
 *
 * Run / Esegui:  php examples/basic_payment.php 1.00
 */

require __DIR__ . '/../src/Protocol17Client.php';

use Protocollo17\Pos\Protocol17Client;

// --- Configuration / Configurazione ---------------------------------------
$host           = '192.168.1.100';  // POS terminal IP / IP del POS
$port           = 10000;            // TCP port / porta TCP
$terminalId     = '00000000';       // wildcard for testing / jolly per test
$cashRegisterId = '00000001';
$lrcMode        = 'stx';            // try stx|std|noetx|stx_noetx if you get NAK
// ---------------------------------------------------------------------------

// Amount in euros from CLI, default 1.00 / Importo in euro da CLI, default 1.00
$euros = (float) ($argv[1] ?? '1.00');
$cents = (int) round($euros * 100);

$client = new Protocol17Client(
    host:           $host,
    port:           $port,
    terminalId:     $terminalId,
    cashRegisterId: $cashRegisterId,
    lrcMode:        $lrcMode,
    debugLog:       fn (string $m) => fwrite(STDERR, "[debug] $m\n"),
);

echo "Sending payment / Invio pagamento: EUR " . number_format($euros, 2) . "\n";

try {
    $result = $client->pay($cents, function (string $status) {
        echo "  POS > $status\n";
    });

    echo "\n--- Result / Esito ---\n";
    if ($result['approved']) {
        echo "APPROVED / APPROVATA\n";
        echo "  Auth code / Autorizzazione: {$result['auth_code']}\n";
        echo "  Card type / Tipo carta:     {$result['card_type']}\n";
        echo "  Read type / Tipo lettura:   {$result['read_type']}\n";
        echo "  STAN:                       {$result['stan']}\n";
        echo "  Date/time / Data ora:       {$result['datetime']}\n";
    } else {
        echo "DECLINED / NEGATA\n";
        echo "  Reason / Motivo: " . ($result['description'] ?? $result['result_desc']) . "\n";
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "ERROR / ERRORE: {$e->getMessage()}\n");
    exit(1);
}
