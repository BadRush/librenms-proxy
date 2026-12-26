<?php

declare(strict_types=1);

namespace BadRush\Proxy\Observers;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Services\NativeSnmpCredentialResolver;
use Illuminate\Database\Eloquent\Model;

/**
 * Listens to native LibreNMS 26.11+ `App\Models\DevicePollingMethod` saves so updating
 * a device's SNMP secret, version, or port in native LibreNMS automatically syncs
 * `proxy_device_maps` and increments the assigned Proxy's `manifest_version`.
 */
final class DevicePollingMethodProxyObserver
{
    public function __construct(
        private readonly NativeSnmpCredentialResolver $credentialResolver,
    ) {}

    public function saved(Model $method): void
    {
        $deviceId = (int) $method->getAttribute('device_id');
        if ($deviceId <= 0) {
            return;
        }

        /** @var ProxyDeviceMap|null $map */
        $map = ProxyDeviceMap::query()->where('device_id', $deviceId)->first();
        if ($map === null) {
            return;
        }

        $profile = $map->snmp_profile ?? [];
        if (($profile['credential_source'] ?? null) === 'custom') {
            return;
        }

        $native = $this->credentialResolver->resolveFromNativeLibreNms($deviceId);
        if ($native === null) {
            return;
        }

        if ($native['credentials'] !== []) {
            $profile['credentials'] = $native['credentials'];
            $profile['credential_source'] = 'native';
        }

        $map->forceFill([
            'snmp_version' => $native['snmp_version'],
            'snmp_port' => $native['snmp_port'],
            'snmp_profile' => $profile,
        ])->save();

        ProxyNode::query()->whereKey($map->proxy_node_id)->increment('manifest_version');
    }
}
