<?php

declare(strict_types=1);

namespace BadRush\Proxy;

use BadRush\Proxy\Hooks\DeviceOverview;
use BadRush\Proxy\Hooks\Menu;
use BadRush\Proxy\Hooks\Settings;
use BadRush\Proxy\Services\AlertSuppressionService;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Services\ManifestCompiler;
use BadRush\Proxy\Services\RrdReplayService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use LibreNMS\Interfaces\Plugins\Hooks\SettingsHook;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;

final class ProxyServiceProvider extends ServiceProvider
{
    public const PLUGIN_NAME = 'librenms-proxy';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/librenms-proxy.php', self::PLUGIN_NAME);

        $this->app->singleton(HmacChainVerifier::class);
        $this->app->singleton(ManifestCompiler::class);
        $this->app->singleton(AlertSuppressionService::class);
        $this->app->singleton(RrdReplayService::class, static function (): RrdReplayService {
            return new RrdReplayService(
                rrdDir: (string) config('librenms-proxy.rrd_dir', '/opt/librenms/rrd'),
                rrdtoolBinary: (string) config('librenms-proxy.rrdtool_binary', 'rrdtool'),
                rrdcachedAddress: is_string(config('librenms-proxy.rrdcached_address'))
                    ? config('librenms-proxy.rrdcached_address')
                    : null,
            );
        });
    }

    public function boot(): void
    {
        RateLimiter::for('librenms-proxy-api', static function (Request $request): Limit {
            $perMinute = max(1, (int) config('librenms-proxy.api_rate_limit_per_minute', 120));
            $key = (string) $request->header('X-Proxy-Id', '') ?: (string) $request->ip();

            return Limit::perMinute($perMinute)->by($key);
        });

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', self::PLUGIN_NAME);
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        if ($this->app->bound(PluginManagerInterface::class)) {
            /** @var PluginManagerInterface $pluginManager */
            $pluginManager = $this->app->make(PluginManagerInterface::class);
            $pluginManager->publishHook(self::PLUGIN_NAME, MenuEntryHook::class, Menu::class);
            $pluginManager->publishHook(self::PLUGIN_NAME, DeviceOverviewHook::class, DeviceOverview::class);
            $pluginManager->publishHook(self::PLUGIN_NAME, SettingsHook::class, Settings::class);
        }
    }
}
