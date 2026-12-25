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
    });
