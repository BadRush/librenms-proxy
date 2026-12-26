<?php

declare(strict_types=1);

use BadRush\Proxy\Http\Controllers\DiscoveryRelayController;
use BadRush\Proxy\Http\Controllers\ProxyApiController;
use BadRush\Proxy\Http\Middleware\AuthenticateProxy;
use Illuminate\Support\Facades\Route;

Route::prefix('api/proxy/v1')
    ->middleware(['throttle:librenms-proxy-api', AuthenticateProxy::class])
    ->group(function (): void {
        Route::post('/heartbeat', [ProxyApiController::class, 'heartbeat'])->name('librenms-proxy.api.heartbeat');
        Route::get('/manifest', [ProxyApiController::class, 'manifest'])->name('librenms-proxy.api.manifest');
        Route::post('/ingest', [ProxyApiController::class, 'ingest'])->name('librenms-proxy.api.ingest');
        Route::post('/discovery/poll', [DiscoveryRelayController::class, 'poll'])->name('librenms-proxy.api.discovery.poll');
        Route::post('/discovery/result', [DiscoveryRelayController::class, 'result'])->name('librenms-proxy.api.discovery.result');
    });
