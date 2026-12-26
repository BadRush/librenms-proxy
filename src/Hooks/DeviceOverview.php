<?php

declare(strict_types=1);

namespace BadRush\Proxy\Hooks;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\ProxyServiceProvider;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook;

final class DeviceOverview implements DeviceOverviewHook
{
    public function authorize(?Authenticatable $user = null): bool
    {
        if ($user instanceof Authorizable) {
            return $user->can('global-read') || $user->can('plugin.admin');
        }

        return true;
    }

    /**
     * LibreNMS OverviewController renders each DeviceOverviewHook result directly
     * in Blade (`{{ $pluginView }}`), so this hook MUST return a View instance.
     *
     * @param  array<string, mixed>  $settings
     */
    public function handle(
        string $pluginName = ProxyServiceProvider::PLUGIN_NAME,
        array $settings = [],
        ?object $device = null,
    ): View {
        $deviceId = $device !== null && isset($device->device_id) ? (int) $device->device_id : null;
        $mapping = $deviceId !== null
            ? ProxyDeviceMap::query()->with(['proxyNode', 'latestDiscoveryJob'])->where('device_id', $deviceId)->first()
            : null;

        return view("{$pluginName}::device-overview", [
            'title' => 'Proxy',
            'mapping' => $mapping,
            'settings' => $settings,
        ]);
    }
}
