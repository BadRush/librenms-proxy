<?php

declare(strict_types=1);

namespace BadRush\Proxy\Observers;

use BadRush\Proxy\Services\PollerGroupSyncService;
use Illuminate\Database\Eloquent\Model;

/**
 * Listens to native LibreNMS `App\Models\Device` lifecycle events so adding or editing
 * a device via `Devices -> Add Device` / `Edit Device` automatically routes it to the
 * selected Proxy's Poller Group (or back to Master when `poller_group = 0`).
 */
final class DeviceProxySyncObserver
{
    public function __construct(
        private readonly PollerGroupSyncService $syncService,
    ) {}

    public function saved(Model $device): void
    {
        $deviceId = (int) $device->getAttribute('device_id');
        $hostname = (string) $device->getAttribute('hostname');

        if ($deviceId <= 0 || $hostname === '') {
            return;
        }

        $this->syncService->syncFromNativeDevice([
            'device_id' => $deviceId,
            'hostname' => $hostname,
            'overwrite_ip' => is_string($device->getAttribute('overwrite_ip')) ? $device->getAttribute('overwrite_ip') : null,
            'poller_group' => (int) ($device->getAttribute('poller_group') ?? 0),
            'port' => is_numeric($device->getAttribute('port')) ? (int) $device->getAttribute('port') : 161,
            'snmpver' => is_string($device->getAttribute('snmpver')) ? $device->getAttribute('snmpver') : 'v2c',
            'community' => is_string($device->getAttribute('community')) ? $device->getAttribute('community') : null,
            'authlevel' => is_string($device->getAttribute('authlevel')) ? $device->getAttribute('authlevel') : null,
            'authname' => is_string($device->getAttribute('authname')) ? $device->getAttribute('authname') : null,
            'authpass' => is_string($device->getAttribute('authpass')) ? $device->getAttribute('authpass') : null,
            'authalgo' => is_string($device->getAttribute('authalgo')) ? $device->getAttribute('authalgo') : null,
            'cryptopass' => is_string($device->getAttribute('cryptopass')) ? $device->getAttribute('cryptopass') : null,
            'cryptoalgo' => is_string($device->getAttribute('cryptoalgo')) ? $device->getAttribute('cryptoalgo') : null,
            'disabled' => (bool) ($device->getAttribute('disabled') ?? false),
        ]);
    }

    public function deleted(Model $device): void
    {
        $deviceId = (int) $device->getAttribute('device_id');
        if ($deviceId > 0) {
            $this->syncService->detachNativeDevice($deviceId);
        }
    }
}
