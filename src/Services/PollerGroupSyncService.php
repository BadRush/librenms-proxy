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

    /**
     * Reconcile native LibreNMS `devices.poller_group` assignments against `proxy_device_maps`.
     *
     * Catches devices reassigned or removed via legacy `dbUpdate()`, REST API, CLI, or raw SQL
     * that bypassed Eloquent `DeviceProxySyncObserver`, preventing unpolled-device gaps.
     *
     * @return array{synced: int, detached: int}
     */
    public function reconcileNativePollerGroups(?ProxyNode $onlyNode = null): array
    {
        if (! Schema::hasTable('devices') || ! Schema::hasColumn('devices', 'poller_group')) {
            return ['synced' => 0, 'detached' => 0];
        }

        $nodes = $onlyNode !== null
            ? ($onlyNode->poller_group_id !== null && $onlyNode->poller_group_id > 0 ? [$onlyNode] : [])
            : ProxyNode::query()
                ->whereNotNull('poller_group_id')
                ->where('poller_group_id', '>', 0)
                ->get()
                ->all();

        if ($nodes === []) {
            return ['synced' => 0, 'detached' => 0];
        }

        /** @var array<int, ProxyNode> $groupToNode */
        $groupToNode = [];
        /** @var list<int> $nodeIds */
        $nodeIds = [];
        foreach ($nodes as $node) {
            if ($node->poller_group_id !== null && $node->poller_group_id > 0) {
                $groupToNode[(int) $node->poller_group_id] = $node;
                $nodeIds[] = (int) $node->id;
            }
        }

        if ($groupToNode === []) {
            return ['synced' => 0, 'detached' => 0];
        }

        $candidateCols = [
            'device_id',
            'hostname',
            'poller_group',
            'overwrite_ip',
            'disabled',
            'port',
            'snmpver',
            'community',
            'authlevel',
            'authname',
            'authpass',
            'authalgo',
            'cryptopass',
            'cryptoalgo',
        ];
        $selectCols = ['device_id', 'hostname', 'poller_group'];
        foreach ($candidateCols as $col) {
            if (! in_array($col, $selectCols, true) && Schema::hasColumn('devices', $col)) {
                $selectCols[] = $col;
            }
        }

        $nativeDevices = DB::table('devices')
            ->whereIn('poller_group', array_keys($groupToNode))
            ->get($selectCols);

        /** @var array<int, ProxyDeviceMap> $mapsByDeviceId */
        $mapsByDeviceId = [];
        $existingMaps = ProxyDeviceMap::query()
            ->whereIn('proxy_node_id', $nodeIds)
            ->whereNotNull('device_id')
            ->get();
        foreach ($existingMaps as $map) {
            if ($map->device_id !== null) {
                $mapsByDeviceId[(int) $map->device_id] = $map;
            }
        }

        $seenDeviceIds = [];
        $synced = 0;
        $detached = 0;

        foreach ($nativeDevices as $dev) {
            $deviceId = (int) $dev->device_id;
            $pollerGroup = (int) ($dev->poller_group ?? 0);
            $hostname = trim((string) ($dev->hostname ?? ''));
            if ($deviceId <= 0 || $hostname === '' || ! isset($groupToNode[$pollerGroup])) {
                continue;
            }

            $seenDeviceIds[$deviceId] = true;
            $targetNode = $groupToNode[$pollerGroup];
            $overwriteIp = is_string($dev->overwrite_ip ?? null) ? trim($dev->overwrite_ip) : '';
            $expectedIp = $overwriteIp !== '' ? $overwriteIp : $hostname;
            $expectedEnabled = ! (bool) ($dev->disabled ?? false);

            $existing = $mapsByDeviceId[$deviceId] ?? null;
            $needsSync = $existing === null
                || (int) $existing->proxy_node_id !== (int) $targetNode->id
                || $existing->logical_hostname !== $hostname
                || $existing->target_ip !== $expectedIp
                || (bool) $existing->enabled !== $expectedEnabled;

            if ($needsSync) {
                $this->syncFromNativeDevice([
                    'device_id' => $deviceId,
                    'hostname' => $hostname,
                    'overwrite_ip' => $overwriteIp !== '' ? $overwriteIp : null,
                    'poller_group' => $pollerGroup,
                    'port' => is_numeric($dev->port ?? null) ? (int) $dev->port : 161,
                    'snmpver' => is_string($dev->snmpver ?? null) ? $dev->snmpver : 'v2c',
                    'community' => is_string($dev->community ?? null) ? $dev->community : null,
                    'authlevel' => is_string($dev->authlevel ?? null) ? $dev->authlevel : null,
                    'authname' => is_string($dev->authname ?? null) ? $dev->authname : null,
                    'authpass' => is_string($dev->authpass ?? null) ? $dev->authpass : null,
                    'authalgo' => is_string($dev->authalgo ?? null) ? $dev->authalgo : null,
                    'cryptopass' => is_string($dev->cryptopass ?? null) ? $dev->cryptopass : null,
                    'cryptoalgo' => is_string($dev->cryptoalgo ?? null) ? $dev->cryptoalgo : null,
                    'disabled' => ! $expectedEnabled,
                ]);
                $synced++;
            }
        }

        foreach ($mapsByDeviceId as $deviceId => $map) {
            if (isset($seenDeviceIds[$deviceId])) {
                continue;
            }

            $currentGroup = DB::table('devices')->where('device_id', $deviceId)->value('poller_group');
            $nodeGroup = null;
            foreach ($nodes as $n) {
                if ((int) $n->id === (int) $map->proxy_node_id) {
                    $nodeGroup = $n->poller_group_id !== null ? (int) $n->poller_group_id : null;
                    break;
                }
            }

            if ($currentGroup === null || (int) $currentGroup !== $nodeGroup) {
                $this->detachNativeDevice($deviceId);
                $detached++;
            }
        }

        return [
            'synced' => $synced,
            'detached' => $detached,
        ];
    }

    /**
     * Ensure a minimal LibreNMS 26.11 STRICT-mode-compatible native `devices` row exists
     * for a proxy-onboarded device (Shared-IP, CSV import, or Subnet Scan enrollment).
     */
    public function ensureNativeDeviceForProxy(
        ProxyNode $node,
        string $logicalHostname,
        string $targetIp,
        ?string $os = null,
    ): ?int {
        if (! Schema::hasTable('devices')) {
            return null;
        }

        $pollerGroupId = $this->ensurePollerGroupForProxy($node)
            ?? (int) config('librenms-proxy.poller_group_id', 99);

        $existingId = DB::table('devices')->where('hostname', $logicalHostname)->value('device_id');
        if ($existingId !== null) {
            $updates = ['poller_group' => $pollerGroupId];
            if (Schema::hasColumn('devices', 'overwrite_ip')) {
                $updates['overwrite_ip'] = $targetIp;
            }
            if ($os !== null && $os !== '' && Schema::hasColumn('devices', 'os')) {
                $currentOs = DB::table('devices')->where('device_id', (int) $existingId)->value('os');
                if (! is_string($currentOs) || trim($currentOs) === '' || strtolower(trim($currentOs)) === 'generic') {
                    $updates['os'] = substr($os, 0, 32);
                }
            }
            DB::table('devices')->where('device_id', (int) $existingId)->update($updates);

            return (int) $existingId;
        }

        $insert = [
            'hostname' => substr($logicalHostname, 0, 128),
        ];
        if (Schema::hasColumn('devices', 'poller_group')) {
            $insert['poller_group'] = $pollerGroupId;
        }
        if (Schema::hasColumn('devices', 'overwrite_ip')) {
            $insert['overwrite_ip'] = $targetIp;
        }
        if (Schema::hasColumn('devices', 'status_reason')) {
            $insert['status_reason'] = '';
        }
        if (Schema::hasColumn('devices', 'status')) {
            $insert['status'] = 1;
        }
        if (Schema::hasColumn('devices', 'os')) {
            $insert['os'] = ($os !== null && $os !== '') ? substr($os, 0, 32) : 'generic';
        }
        if (Schema::hasColumn('devices', 'type')) {
            $insert['type'] = 'network';
        }

        return (int) DB::table('devices')->insertGetId($insert);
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
