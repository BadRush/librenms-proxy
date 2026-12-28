<?php

declare(strict_types=1);

use BadRush\Proxy\Http\Controllers\EcosystemApiController;
use BadRush\Proxy\Http\Controllers\ProxyUiController;
use BadRush\Proxy\Http\Middleware\AuthenticateEcosystemRead;
use Illuminate\Support\Facades\Route;

/** @var list<string> $webMiddleware */
$webMiddleware = is_array(config('librenms-proxy.web_middleware'))
    ? config('librenms-proxy.web_middleware')
    : ['web', 'auth', 'can:plugin.admin'];

Route::prefix('plugins/librenms-proxy')
    ->middleware($webMiddleware)
    ->group(function (): void {
        Route::get('/', [ProxyUiController::class, 'index'])->name('librenms-proxy.dashboard');
        Route::post('/nodes', [ProxyUiController::class, 'store'])->name('librenms-proxy.nodes.store');
        Route::patch('/nodes/{proxyNode}', [ProxyUiController::class, 'update'])->name('librenms-proxy.nodes.update');
        Route::patch('/nodes/{proxyNode}/update-policy', [ProxyUiController::class, 'updateNodePolicy'])->name('librenms-proxy.nodes.update-policy');
        Route::post('/nodes/{proxyNode}/rotate-token', [ProxyUiController::class, 'rotateToken'])->name('librenms-proxy.nodes.rotate-token');
        Route::post('/nodes/{proxyNode}/reset-chain', [ProxyUiController::class, 'resetChain'])->name('librenms-proxy.nodes.reset-chain');
        Route::post('/nodes/{proxyNode}/discover', [ProxyUiController::class, 'discoverProxy'])->name('librenms-proxy.nodes.discover');
        Route::delete('/nodes/{proxyNode}', [ProxyUiController::class, 'destroy'])->name('librenms-proxy.nodes.destroy');

        Route::post('/devices', [ProxyUiController::class, 'storeSharedIpDevice'])->name('librenms-proxy.devices.store');
        Route::post('/devices/import-csv', [ProxyUiController::class, 'importDevicesCsv'])->name('librenms-proxy.devices.import-csv');
        Route::post('/devices/{deviceMap}/discover', [ProxyUiController::class, 'discoverDevice'])->name('librenms-proxy.devices.discover');
        Route::delete('/devices/{deviceMap}', [ProxyUiController::class, 'destroyDevice'])->name('librenms-proxy.devices.destroy');

        Route::post('/scans', [ProxyUiController::class, 'storeSubnetScan'])->name('librenms-proxy.scans.store');
        Route::post('/scans/{subnetScan}/enroll', [ProxyUiController::class, 'enrollScanCandidates'])->name('librenms-proxy.scans.enroll');

        Route::post('/alert-rules/install', [ProxyUiController::class, 'installRecommendedAlertRules'])->name('librenms-proxy.alert-rules.install');
        Route::post('/settings/auto-update', [ProxyUiController::class, 'updateFleetAutoUpdate'])->name('librenms-proxy.settings.auto-update');
    });

// Read-only Cross-Plugin Ecosystem API (for weathermap-v2, librenms-grapher, & NOC TV Kiosk)
Route::prefix('plugins/librenms-proxy/api/ecosystem')
    ->middleware(['web', AuthenticateEcosystemRead::class, 'throttle:librenms-proxy-api'])
    ->group(function (): void {
        Route::get('/summary', [EcosystemApiController::class, 'summary'])->name('librenms-proxy.ecosystem.summary');
        Route::get('/branches', [EcosystemApiController::class, 'branches'])->name('librenms-proxy.ecosystem.branches');
        Route::get('/devices', [EcosystemApiController::class, 'devices'])->name('librenms-proxy.ecosystem.devices');
        Route::get('/devices/{deviceId}', [EcosystemApiController::class, 'device'])
            ->whereNumber('deviceId')
            ->name('librenms-proxy.ecosystem.device');
        Route::get('/topology', [EcosystemApiController::class, 'topology'])->name('librenms-proxy.ecosystem.topology');
        Route::get('/grapher', [EcosystemApiController::class, 'grapher'])->name('librenms-proxy.ecosystem.grapher');
    });
