<?php

declare(strict_types=1);

namespace BadRush\Proxy\Hooks;

use BadRush\Proxy\ProxyServiceProvider;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use LibreNMS\Interfaces\Plugins\Hooks\SettingsHook;

final class Settings implements SettingsHook
{
    public function authorize(?Authenticatable $user = null): bool
    {
        if ($user instanceof Authorizable) {
            return $user->can('plugin.admin');
        }

        return true;
    }

    /**
     * LibreNMS PluginSettingsController merges the returned associative array
     * into `view('plugins.settings', $data)` and expects `content_view`.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function handle(string $pluginName = ProxyServiceProvider::PLUGIN_NAME, array $settings = []): array
    {
        return [
            'content_view' => "{$pluginName}::settings",
            'settings' => $settings,
            'poller_group_id' => (int) config('librenms-proxy.poller_group_id', 99),
            'clock_skew_warn_seconds' => (int) config('librenms-proxy.clock_skew_warn_seconds', 5),
            'heartbeat_timeout_seconds' => (int) config('librenms-proxy.heartbeat_timeout_seconds', 180),
        ];
    }
}
