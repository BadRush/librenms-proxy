<?php

declare(strict_types=1);

use BadRush\Proxy\Http\Controllers\DiscoveryRelayController;
use BadRush\Proxy\Http\Controllers\ProxyApiController;
use BadRush\Proxy\Http\Controllers\ProxyInstallerController;
use BadRush\Proxy\Http\Controllers\SubnetScanRelayController;
use BadRush\Proxy\Http\Middleware\AuthenticateProxy;
use Illuminate\Support\Facades\Route;

// Public read-only Plug-and-Play installer script & optional Central binary mirror
Route::prefix('api/proxy/v1')
    ->middleware(['throttle:librenms-proxy-api'])
    ->group(function (): void {
        Route::get('/install.sh', [ProxyInstallerController::class, 'installScript'])->name('librenms-proxy.api.install-script');
        Route::get('/agent-binary/{artifact}', [ProxyInstallerController::class, 'agentBinary'])
            ->where('artifact', '(amd64|arm64)(\.sha256)?')
            ->name('librenms-proxy.api.agent-binary');
    });

Route::prefix('api/proxy/v1')
    ->middleware(['throttle:librenms-proxy-api', AuthenticateProxy::class])
    ->group(function (): void {
        Route::post('/heartbeat', [ProxyApiController::class, 'heartbeat'])->name('librenms-proxy.api.heartbeat');
        Route::get('/manifest', [ProxyApiController::class, 'manifest'])->name('librenms-proxy.api.manifest');
        Route::post('/ingest', [ProxyApiController::class, 'ingest'])->name('librenms-proxy.api.ingest');
        Route::post('/discovery/poll', [DiscoveryRelayController::class, 'poll'])->name('librenms-proxy.api.discovery.poll');
        Route::post('/discovery/result', [DiscoveryRelayController::class, 'result'])->name('librenms-proxy.api.discovery.result');
        Route::post('/scans/poll', [SubnetScanRelayController::class, 'poll'])->name('librenms-proxy.api.scans.poll');
        Route::post('/scans/result', [SubnetScanRelayController::class, 'result'])->name('librenms-proxy.api.scans.result');
    });
