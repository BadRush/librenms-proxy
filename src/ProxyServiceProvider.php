<?php

declare(strict_types=1);

namespace BadRush\Proxy;

use BadRush\Proxy\Console\Commands\DrainProxyQueueCommand;
use BadRush\Proxy\Console\Commands\ProxyHealthCheckCommand;
use BadRush\Proxy\Console\Commands\PruneProxyHistoryCommand;
use BadRush\Proxy\Console\Commands\ScheduleProxyDiscoveryCommand;
use BadRush\Proxy\Console\Commands\SweepStaleProxiesCommand;
use BadRush\Proxy\Hooks\DeviceOverview;
use BadRush\Proxy\Hooks\Menu;
use BadRush\Proxy\Hooks\Settings;
use BadRush\Proxy\Observers\DevicePollingMethodProxyObserver;
use BadRush\Proxy\Observers\DeviceProxySyncObserver;
use BadRush\Proxy\Services\AlertSuppressionService;
use BadRush\Proxy\Services\BulkDeviceOnboardingService;
use BadRush\Proxy\Services\FleetUpdatePolicyService;
use BadRush\Proxy\Services\HistoryPruningService;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Services\LibreNmsNativeSyncService;
use BadRush\Proxy\Services\ManifestCompiler;
use BadRush\Proxy\Services\NativeSnmpCredentialResolver;
use BadRush\Proxy\Services\NativeYamlDiscoveryCompiler;
use BadRush\Proxy\Services\PollerGroupSyncService;
use BadRush\Proxy\Services\ProxyEcosystemService;
use BadRush\Proxy\Services\ProxyQueueDrainService;
use BadRush\Proxy\Services\RecommendedAlertRuleService;
use BadRush\Proxy\Services\ReverseSnmpRelayService;
use BadRush\Proxy\Services\RrdReplayService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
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
        $this->app->singleton(NativeSnmpCredentialResolver::class);
        $this->app->singleton(NativeYamlDiscoveryCompiler::class);
        $this->app->singleton(ReverseSnmpRelayService::class);
        $this->app->singleton(ManifestCompiler::class);
        $this->app->singleton(AlertSuppressionService::class);
        $this->app->singleton(PollerGroupSyncService::class);
        $this->app->singleton(RrdReplayService::class, static function (): RrdReplayService {
            $configuredDir = config('librenms-proxy.rrd_dir');
            if (! is_string($configuredDir) || trim($configuredDir) === '') {
                $nativeConfigClass = 'App\\Facades\\LibrenmsConfig';
                if (class_exists($nativeConfigClass)) {
                    $detected = $nativeConfigClass::get('rrd_dir');
                    if (is_string($detected) && trim($detected) !== '') {
                        $configuredDir = $detected;
                    }
                }
            }

            $rrdDir = is_string($configuredDir) && trim($configuredDir) !== ''
                ? $configuredDir
                : '/opt/librenms/rrd';

            return new RrdReplayService(
                rrdDir: $rrdDir,
                rrdtoolBinary: (string) config('librenms-proxy.rrdtool_binary', 'rrdtool'),
                rrdcachedAddress: is_string(config('librenms-proxy.rrdcached_address'))
                    ? config('librenms-proxy.rrdcached_address')
                    : null,
            );
        });
        $this->app->singleton(LibreNmsNativeSyncService::class);
        $this->app->singleton(ProxyQueueDrainService::class);
        $this->app->singleton(HistoryPruningService::class);
        $this->app->singleton(RecommendedAlertRuleService::class);
        $this->app->singleton(BulkDeviceOnboardingService::class);
        $this->app->singleton(FleetUpdatePolicyService::class);
        $this->app->singleton(ProxyEcosystemService::class);
        $this->app->alias(ProxyEcosystemService::class, 'librenms-proxy.ecosystem');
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
        if (config('librenms-proxy.show_in_topbar', true)) {
            // Appended as low-priority fallback for LibreNMS `@includeIf('menu.custom')`
            // so any admin-created `/opt/librenms/resources/views/menu/custom.blade.php` always takes precedence.
            View::addLocation(__DIR__.'/../resources/views/topbar');
        }
        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        if ($this->app->runningInConsole()) {
            $this->commands([
                SweepStaleProxiesCommand::class,
                ScheduleProxyDiscoveryCommand::class,
                ProxyHealthCheckCommand::class,
                PruneProxyHistoryCommand::class,
                DrainProxyQueueCommand::class,
            ]);
        }

        $this->app->booted(function (): void {
            if ($this->app->bound(Schedule::class)) {
                /** @var Schedule $schedule */
                $schedule = $this->app->make(Schedule::class);
                $schedule->command('librenms-proxy:sweep-stale')
                    ->everyMinute()
                    ->withoutOverlapping();
                $schedule->command('librenms-proxy:schedule-discovery')
                    ->hourly()
                    ->withoutOverlapping();
                $schedule->command('librenms-proxy:prune-history')
                    ->dailyAt('02:30')
                    ->withoutOverlapping();
                if (config('librenms-proxy.ingest_mode', 'sync') === 'queue') {
                    $schedule->command('librenms-proxy:drain-queue')
                        ->everyMinute()
                        ->withoutOverlapping();
                }
            }
        });

        // Attach native LibreNMS Device & DevicePollingMethod observers so
        // `Devices -> Add Device` / `Edit Device` automatically routes devices
        // to the selected Proxy's Poller Group and syncs native 26.11 SNMP secrets.
        /** @var class-string $nativeDeviceClass */
        $nativeDeviceClass = 'App\\Models\\Device';
        if (class_exists($nativeDeviceClass) && is_subclass_of($nativeDeviceClass, Model::class)) {
            $nativeDeviceClass::observe(DeviceProxySyncObserver::class);
        }

        /** @var class-string $nativePollingMethodClass */
        $nativePollingMethodClass = 'App\\Models\\DevicePollingMethod';
        if (class_exists($nativePollingMethodClass) && is_subclass_of($nativePollingMethodClass, Model::class)) {
            $nativePollingMethodClass::observe(DevicePollingMethodProxyObserver::class);
        }

        if ($this->app->bound(PluginManagerInterface::class)) {
            /** @var PluginManagerInterface $pluginManager */
            $pluginManager = $this->app->make(PluginManagerInterface::class);
            $pluginManager->publishHook(self::PLUGIN_NAME, MenuEntryHook::class, Menu::class);
            $pluginManager->publishHook(self::PLUGIN_NAME, DeviceOverviewHook::class, DeviceOverview::class);
            $pluginManager->publishHook(self::PLUGIN_NAME, SettingsHook::class, Settings::class);
        }
    }
}
