<?php

/**
 * Laravel integration example / Esempio di integrazione Laravel
 * ------------------------------------------------------------------
 * This file is illustrative — copy the relevant parts into your app.
 * File illustrativo — copia le parti rilevanti nella tua applicazione.
 */

// === 1) .env =======================================================
//
// POS_HOST=192.168.1.100
// POS_PORT=10000
// POS_TERMINAL_ID="00000000"
// POS_CASH_REGISTER_ID="00000001"
// POS_LRC_MODE=stx
// POS_CONNECT_TIMEOUT=5
// POS_READ_TIMEOUT=120
//
// NB: keep IDs with leading zeros in quotes / tieni gli ID con zeri
// iniziali tra virgolette, così non perdono gli zeri.

// === 2) config/services.php ========================================
//
// 'pos' => [
//     'host'             => env('POS_HOST', '127.0.0.1'),
//     'port'             => (int) env('POS_PORT', 10000),
//     'terminal_id'      => env('POS_TERMINAL_ID', '00000000'),
//     'cash_register_id' => env('POS_CASH_REGISTER_ID', '00000001'),
//     'lrc_mode'         => env('POS_LRC_MODE', 'stx'),
//     'connect_timeout'  => (int) env('POS_CONNECT_TIMEOUT', 5),
//     'read_timeout'     => (int) env('POS_READ_TIMEOUT', 120),
// ],

// === 3) A factory to build the client from config ==================
// === 3) Factory per costruire il client dalla config ===============

namespace App\Services\Pos;

use Protocollo17\Pos\Protocol17Client;

class PosFactory
{
    public static function make(?callable $debugLog = null): Protocol17Client
    {
        $cfg = config('services.pos');

        return new Protocol17Client(
            host:           $cfg['host'],
            port:           $cfg['port'],
            terminalId:     $cfg['terminal_id'],
            cashRegisterId: $cfg['cash_register_id'],
            connectTimeout: $cfg['connect_timeout'],
            readTimeout:    $cfg['read_timeout'],
            lrcMode:        $cfg['lrc_mode'],
            debugLog:       $debugLog,
        );
    }
}

// === 4) A route to trigger a payment ===============================
// === 4) Route per avviare un pagamento =============================
//
// use App\Services\Pos\PosFactory;
//
// Route::get('/pos/pay/{amount}', function (float $amount) {
//     set_time_limit(140);
//     $log = [];
//     $client = PosFactory::make(fn ($m) => $log[] = $m);
//
//     try {
//         $result = $client->pay(
//             (int) round($amount * 100),
//             fn ($status) => $log[] = "POS: $status"
//         );
//         return response()->json(['result' => $result, 'trace' => $log]);
//     } catch (\Throwable $e) {
//         return response()->json(['error' => $e->getMessage(), 'trace' => $log], 502);
//     }
// });
