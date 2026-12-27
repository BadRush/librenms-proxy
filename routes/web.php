<?php

declare(strict_types=1);

use BadRush\Proxy\Http\Controllers\ProxyUiController;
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
    });
