<?php

use App\Core\Notifications\Http\Controllers\ChatWebhookController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/healthz', function () {
    $checks = ['database' => 'unknown', 'redis' => 'unknown'];

    try {
        DB::connection('platform')->select('select 1');
        $checks['database'] = 'ok';
    } catch (\Throwable) {
        $checks['database'] = 'down';
    }

    try {
        \Illuminate\Support\Facades\Cache::get('healthz');
        $checks['redis'] = 'ok';
    } catch (\Throwable) {
        $checks['redis'] = 'down';
    }

    $healthy = !in_array('down', $checks, true);

    return response()->json([
        'status' => $healthy ? 'healthy' : 'degraded',
        'platform' => 'RUDIMAH',
        'checks' => $checks,
        'timestamp' => now()->toIso8601String(),
    ], $healthy ? 200 : 503);
});

// Webhook integrasi obrolan WAHA & Telegram Bot
Route::post('/webhook/whatsapp', [ChatWebhookController::class, 'handleWhatsApp'])->middleware('throttle:webhooks');
Route::post('/webhook/telegram', [ChatWebhookController::class, 'handleTelegram'])->middleware('throttle:webhooks');
