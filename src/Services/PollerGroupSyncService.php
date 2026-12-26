<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manages the 1-to-1 mapping between each ProxyNode and a native LibreNMS `poller_groups` entry.
 *
 * When a ProxyNode is created, it registers a dedicated Poller Group (`Proxy: {name} ({site_code})`)
 * so NOC engineers can assign devices directly from native `Devices -> Add Device` and `Edit Device`
 * (default poller group 0 remains Master / LibreNMS Central).
 */
final class PollerGroupSyncService
{
    public function __construct(
        private readonly NativeSnmpCredentialResolver $credentialResolver = new NativeSnmpCredentialResolver,
        private readonly ?ReverseSnmpRelayService $discoveryRelay = null,
    ) {}

    public function ensurePollerGroupForProxy(ProxyNode $node): ?int
    {
        if (! config('librenms-proxy.auto_poller_group', true) || ! Schema::hasTable('poller_groups')) {
            return $node->poller_group_id;
        }

        $groupName = $this->formatGroupName($node);
        $descr = sprintf('Managed by LibreNMS Proxy %s (%s)', $node->name, $node->site_code);

        if ($node->poller_group_id !== null) {
            $exists = DB::table('poller_groups')->where('id', $node->poller_group_id)->exists();
            if ($exists) {
                DB::table('poller_groups')
                    ->where('id', $node->poller_group_id)
                    ->update(['group_name' => $groupName, 'descr' => $descr]);

                return $node->poller_group_id;
            }
        }

        $existingId = DB::table('poller_groups')->where('group_name', $groupName)->value('id');
        $groupId = $existingId !== null
            ? (int) $existingId
            : (int) DB::table('poller_groups')->insertGetId([
                'group_name' => $groupName,
                'descr' => $descr,
            ]);

        $node->forceFill(['poller_group_id' => $groupId])->save();

        return $groupId;
    }

    /**
     * Release devices back to Master (poller_group = 0) and remove the proxy's dedicated Poller Group.
     */
    public function cleanupPollerGroupForProxy(ProxyNode $node): void
    {
        if ($node->poller_group_id === null) {
            return;
        }

        if (Schema::hasTable('devices')) {
            DB::table('devices')
                ->where('poller_group', $node->poller_group_id)
                ->update(['poller_group' => 0]);
        }

        if (Schema::hasTable('poller_groups')) {
            DB::table('poller_groups')->where('id', $node->poller_group_id)->delete();
        }
    }

    /**
     * Synchronize a native LibreNMS Device record with `proxy_device_maps` whenever
     * its `poller_group`, `hostname`, `overwrite_ip`, or SNMP attributes change.
     *
     * @param  array{
     *     device_id: int,
     *     hostname: string,
     *     overwrite_ip?: string|null,
     *     poller_group?: int|null,
     *     port?: int|null,
     *     snmpver?: string|null,
     *     community?: string|null,
     *     authlevel?: string|null,
     *     authname?: string|null,
     *     authpass?: string|null,
     *     authalgo?: string|null,
     *     cryptopass?: string|null,
     *     cryptoalgo?: string|null,
     *     disabled?: int|bool|null
     * }  $deviceData
     */
    public function syncFromNativeDevice(array $deviceData): ?ProxyDeviceMap
    {
        $deviceId = (int) $deviceData['device_id'];
        $pollerGroup = (int) ($deviceData['poller_group'] ?? 0);
        $hostname = trim((string) $deviceData['hostname']);

        if ($deviceId <= 0 || $hostname === '') {
            return null;
        }

        /** @var ProxyNode|null $targetProxy */
        $targetProxy = $pollerGroup > 0
            ? ProxyNode::query()->where('poller_group_id', $pollerGroup)->first()
            : null;

        /** @var ProxyDeviceMap|null $existing */
        $existing = ProxyDeviceMap::query()->where('device_id', $deviceId)->first();

        // Moved back to Master (poller_group = 0) or non-proxy group -> disable/detach mapping
        if ($targetProxy === null) {
            if ($existing !== null) {
                $oldProxyId = $existing->proxy_node_id;
                $existing->delete();
                $this->bumpManifestVersion($oldProxyId);
            }

            return null;
        }

        $overwriteIp = is_string($deviceData['overwrite_ip'] ?? null) ? trim($deviceData['overwrite_ip']) : '';
        $targetIp = $overwriteIp !== '' ? $overwriteIp : $hostname;
        $snmpVer = strtolower((string) ($deviceData['snmpver'] ?? 'v2c')) === 'v3' ? 'v3' : 'v2c';
        $snmpPort = max(1, (int) ($deviceData['port'] ?? 161));
        $enabled = ! (bool) ($deviceData['disabled'] ?? false);

        $credentials = $snmpVer === 'v3'
            ? array_filter([
                'username' => (string) ($deviceData['authname'] ?? ''),
                'auth_level' => (string) ($deviceData['authlevel'] ?? 'authPriv'),
                'auth_proto' => (string) ($deviceData['authalgo'] ?? 'SHA'),
                'auth_pass' => (string) ($deviceData['authpass'] ?? ''),
                'priv_proto' => (string) ($deviceData['cryptoalgo'] ?? 'AES'),
                'priv_pass' => (string) ($deviceData['cryptopass'] ?? ''),
            ], static fn (string $v): bool => $v !== '')
            : array_filter([
                'community' => (string) ($deviceData['community'] ?? ''),
            ], static fn (string $v): bool => $v !== '');

        // LibreNMS 26.11+: pull SNMP version/port/credentials from device_polling_methods + secrets
        if ($credentials === []) {
            $nativeSnmp = $this->credentialResolver->resolveFromNativeLibreNms($deviceId);
            if ($nativeSnmp !== null) {
                $snmpVer = $nativeSnmp['snmp_version'];
                $snmpPort = $nativeSnmp['snmp_port'];
                $credentials = $nativeSnmp['credentials'];
            }
        }

        $oldProxyId = $existing?->proxy_node_id;

        $profile = $existing !== null ? ($existing->snmp_profile ?? []) : [];
        if ($credentials !== [] && ($profile['credential_source'] ?? null) !== 'custom') {
            $profile['credentials'] = $credentials;
            $profile['credential_source'] = 'native';
        }

        if ($existing !== null) {
            $existing->forceFill([
                'proxy_node_id' => $targetProxy->id,
                'logical_hostname' => $hostname,
                'target_ip' => $targetIp,
                'snmp_port' => $snmpPort,
                'snmp_version' => $snmpVer,
                'snmp_profile' => $profile,
                'enabled' => $enabled,
            ])->save();

            if ($oldProxyId !== null && $oldProxyId !== $targetProxy->id) {
                $this->bumpManifestVersion($oldProxyId);
            }
            $this->bumpManifestVersion($targetProxy->id);

            return $existing;
        }

        $map = ProxyDeviceMap::query()->create([
            'proxy_node_id' => $targetProxy->id,
            'device_id' => $deviceId,
            'logical_hostname' => $hostname,
            'target_ip' => $targetIp,
            'snmp_port' => $snmpPort,
            'snmp_version' => $snmpVer,
            'snmp_profile' => $profile,
            'icmp_enabled' => true,
            'os_sn_probe_enabled' => true,
            'enabled' => $enabled,
        ]);

        $this->bumpManifestVersion($targetProxy->id);

        if ($enabled && config('librenms-proxy.auto_discover_new_devices', true) && Schema::hasTable('proxy_discovery_jobs')) {
            $relay = $this->discoveryRelay ?? new ReverseSnmpRelayService($this->credentialResolver);
            $relay->enqueueForDevice($map, 'auto_new');
        }

        return $map;
    }

    public function detachNativeDevice(int $deviceId): void
    {
        /** @var ProxyDeviceMap|null $existing */
        $existing = ProxyDeviceMap::query()->where('device_id', $deviceId)->first();
        if ($existing === null) {
            return;
        }

        $proxyId = $existing->proxy_node_id;
        $existing->delete();
        $this->bumpManifestVersion($proxyId);
    }

    public function formatGroupName(ProxyNode $node): string
    {
        return sprintf('Proxy: %s (%s)', $node->name, $node->site_code);
    }

    private function bumpManifestVersion(int $proxyNodeId): void
    {
        ProxyNode::query()->whereKey($proxyNodeId)->increment('manifest_version');
    }
}
