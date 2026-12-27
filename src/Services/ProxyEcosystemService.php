<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyIngestBatch;
use BadRush\Proxy\Models\ProxyNode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only Cross-Plugin Ecosystem Contract for sibling LibreNMS v2 plugins
 * (e.g. `badrush/weathermap-v2` and `badrush/librenms-grapher`).
 *
 * Security invariant: strictly read-only and NEVER exposes proxy tokens,
 * signing secrets, or SNMP credentials.
 */
final class ProxyEcosystemService
{
    public const SCHEMA_VERSION = 1;

    /**
     * Global health & branch summary snapshot for NOC dashboards and plugin overlays.
     *
     * @return array<string, mixed>
     */
    public function getSummary(): array
    {
        $branches = $this->getBranches();
        $online = 0;
        $offline = 0;
        $buffering = 0;
        $devicesTotal = 0;
        $queuedBranchCycles = 0;
        $queuedOutbox = 0;

        foreach ($branches as $b) {
            if ($b['status'] === 'online') {
                $online++;
            } elseif ($b['status'] === 'offline') {
                $offline++;
            }
            if ($b['is_buffering']) {
                $buffering++;
            }
            $devicesTotal += (int) $b['device_count'];
            $queuedBranchCycles += (int) $b['queued_batches'];
            $queuedOutbox += (int) $b['outbox_queued'];
        }

        $failedOutbox = ProxyIngestBatch::query()
            ->where('status', ProxyIngestBatch::STATUS_FAILED)
            ->count();

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'generated_at' => now()->toIso8601String(),
            'proxies_total' => count($branches),
            'proxies_online' => $online,
            'proxies_offline' => $offline,
            'proxies_buffering' => $buffering,
            'devices_total' => $devicesTotal,
            'queued_branch_cycles' => $queuedBranchCycles,
            'queued_outbox_batches' => $queuedOutbox,
            'failed_outbox_batches' => $failedOutbox,
            'branches' => $branches,
        ];
    }

    /**
     * Per-branch / POP proxy node snapshots (for weathermap POP nodes & grapher site filters).
     *
     * @return list<array<string, mixed>>
     */
    public function getBranches(?string $siteCode = null): array
    {
        $query = ProxyNode::query()
            ->with(['deviceMaps' => static function ($q): void {
                $q->where('enabled', true)->select(['id', 'proxy_node_id', 'device_id', 'logical_hostname']);
            }])
            ->orderBy('site_code');

        if ($siteCode !== null && trim($siteCode) !== '') {
            $query->where('site_code', trim($siteCode));
        }

        /** @var Collection<int, ProxyNode> $nodes */
        $nodes = $query->get();

        $outboxCounts = ProxyIngestBatch::query()
            ->where('status', ProxyIngestBatch::STATUS_QUEUED)
            ->select('proxy_node_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('proxy_node_id')
            ->pluck('cnt', 'proxy_node_id')
            ->all();

        $out = [];
        foreach ($nodes as $node) {
            $outboxQueued = (int) ($outboxCounts[$node->id] ?? 0);
            $isBuffering = $node->queued_batches > 0 || $outboxQueued > 0;
            $badge = $this->resolveBadge($node->status, $isBuffering);

            $deviceIds = [];
            foreach ($node->deviceMaps as $dm) {
                if ($dm->device_id !== null) {
                    $deviceIds[] = (int) $dm->device_id;
                }
            }

            $out[] = [
                'proxy_node_id' => $node->id,
                'proxy_uuid' => $node->proxy_uuid,
                'site_code' => $node->site_code,
                'name' => $node->name,
                'poller_group_id' => $node->poller_group_id,
                'tier' => $node->tier,
                'status' => $node->status,
                'badge' => $badge,
                'is_buffering' => $isBuffering,
                'alerts_suppressed' => (bool) $node->alerts_suppressed,
                'queued_batches' => (int) $node->queued_batches,
                'outbox_queued' => $outboxQueued,
                'sqlite_bytes' => (int) $node->sqlite_bytes,
                'last_clock_skew_sec' => (int) $node->last_clock_skew_sec,
                'agent_version' => $node->agent_version,
                'agent_outdated' => $node->isAgentOutdated(),
                'last_heartbeat_at' => $node->last_heartbeat_at?->toIso8601String(),
                'offline_since' => $node->offline_since?->toIso8601String(),
                'device_count' => $node->deviceMaps->count(),
                'device_ids' => $deviceIds,
            ];
        }

        return $out;
    }

    /**
     * Lookup proxy overlay status for a single native LibreNMS `device_id`.
     *
     * @return array<string, mixed>|null
     */
    public function getDeviceStatus(int $deviceId): ?array
    {
        $rows = $this->getDevices(null, [$deviceId]);

        return $rows[0] ?? null;
    }

    /**
     * Per-device proxy overlay list (filterable by `site_code` or `device_ids`).
     *
     * @param  list<int>|null  $deviceIds
     * @return list<array<string, mixed>>
     */
    public function getDevices(?string $siteCode = null, ?array $deviceIds = null): array
    {
        $query = ProxyDeviceMap::query();
        $query->with('proxyNode')
            ->where('enabled', true)
            ->orderBy('logical_hostname');

        if ($siteCode !== null && trim($siteCode) !== '') {
            $trimmedSite = trim($siteCode);
            $query->whereHas('proxyNode', static function ($q) use ($trimmedSite): void {
                $q->where('site_code', $trimmedSite);
            });
        }

        if ($deviceIds !== null && $deviceIds !== []) {
            $query->whereIn('device_id', $deviceIds);
        }

        /** @var Collection<int, ProxyDeviceMap> $maps */
        $maps = $query->get();
        if ($maps->isEmpty()) {
            return [];
        }

        $outboxCounts = ProxyIngestBatch::query()
            ->where('status', ProxyIngestBatch::STATUS_QUEUED)
            ->select('proxy_node_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('proxy_node_id')
            ->pluck('cnt', 'proxy_node_id')
            ->all();

        $nativeDeviceIds = $maps->pluck('device_id')->filter(static fn (mixed $v): bool => is_numeric($v))->map(static fn (mixed $v): int => (int) $v)->values()->all();

        $opticalCounts = [];
        if ($nativeDeviceIds !== [] && Schema::hasTable('sensors')) {
            $opticalCounts = DB::table('sensors')
                ->whereIn('device_id', $nativeDeviceIds)
                ->where('sensor_class', 'dbm')
                ->select('device_id', DB::raw('COUNT(*) as cnt'))
                ->groupBy('device_id')
                ->pluck('cnt', 'device_id')
                ->all();
        }

        $bgpCounts = [];
        if ($nativeDeviceIds !== [] && Schema::hasTable('bgpPeers')) {
            $bgpCounts = DB::table('bgpPeers')
                ->whereIn('device_id', $nativeDeviceIds)
                ->select('device_id', DB::raw('COUNT(*) as cnt'))
                ->groupBy('device_id')
                ->pluck('cnt', 'device_id')
                ->all();
        }

        $out = [];
        foreach ($maps as $map) {
            $node = $map->proxyNode;
            if ($node === null) {
                continue;
            }
            $outboxQueued = (int) ($outboxCounts[$node->id] ?? 0);
            $isBuffering = $node->queued_batches > 0 || $outboxQueued > 0;
            $devId = $map->device_id;

            $out[] = [
                'device_map_id' => $map->id,
                'device_id' => $devId,
                'logical_hostname' => $map->logical_hostname,
                'target_ip' => $map->target_ip,
                'detected_os' => $map->detected_os,
                'site_code' => $node->site_code,
                'proxy_name' => $node->name,
                'poller_group_id' => $node->poller_group_id,
                'proxy_status' => $node->status,
                'badge' => $this->resolveBadge($node->status, $isBuffering),
                'is_buffering' => $isBuffering,
                'alerts_suppressed' => (bool) $node->alerts_suppressed,
                'queued_batches' => (int) $node->queued_batches,
                'outbox_queued' => $outboxQueued,
                'last_synced_at' => $node->last_heartbeat_at?->toIso8601String(),
                'offline_since' => $node->offline_since?->toIso8601String(),
                'optical_sensors_count' => $devId !== null ? (int) ($opticalCounts[$devId] ?? 0) : 0,
                'bgp_peers_count' => $devId !== null ? (int) ($bgpCounts[$devId] ?? 0) : 0,
            ];
        }

        return $out;
    }

    /**
     * LLDP / CDP neighbor links for proxy-managed devices (for `weathermap-v2` auto-topology).
     *
     * @return list<array<string, mixed>>
     */
    public function getTopologyLinks(?string $siteCode = null): array
    {
        if (! Schema::hasTable('links')) {
            return [];
        }

        $devices = $this->getDevices($siteCode);
        $byDeviceId = [];
        foreach ($devices as $d) {
            if ($d['device_id'] !== null) {
                $byDeviceId[(int) $d['device_id']] = $d;
            }
        }
        if ($byDeviceId === []) {
            return [];
        }

        $portNames = [];
        if (Schema::hasTable('ports')) {
            $portNames = DB::table('ports')
                ->whereIn('device_id', array_keys($byDeviceId))
                ->pluck('ifName', 'port_id')
                ->all();
        }

        $rows = DB::table('links')
            ->whereIn('local_device_id', array_keys($byDeviceId))
            ->where('active', 1)
            ->orderBy('id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $localDevId = (int) $row->local_device_id;
            $localInfo = $byDeviceId[$localDevId] ?? null;
            if ($localInfo === null) {
                continue;
            }
            $localPortId = $row->local_port_id !== null ? (int) $row->local_port_id : null;
            $remoteDevId = (int) ($row->remote_device_id ?? 0);

            $out[] = [
                'link_id' => (int) $row->id,
                'site_code' => $localInfo['site_code'],
                'proxy_badge' => $localInfo['badge'],
                'protocol' => (string) ($row->protocol ?? 'lldp'),
                'local_device_id' => $localDevId,
                'local_hostname' => $localInfo['logical_hostname'],
                'local_port_id' => $localPortId,
                'local_port_name' => $localPortId !== null ? (string) ($portNames[$localPortId] ?? '') : '',
                'remote_device_id' => $remoteDevId > 0 ? $remoteDevId : null,
                'remote_hostname' => (string) $row->remote_hostname,
                'remote_port' => (string) $row->remote_port,
                'remote_platform' => (string) ($row->remote_platform ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Optical SFP/DOM (`dbm`) sensors and BGP peers for `librenms-grapher` quick-add picker.
     *
     * @return array{
     *     schema_version: int,
     *     optical_sensors: list<array<string, mixed>>,
     *     bgp_peers: list<array<string, mixed>>
     * }
     */
    public function getGrapherMetrics(?string $siteCode = null, ?int $deviceId = null): array
    {
        $devices = $this->getDevices($siteCode, $deviceId !== null ? [$deviceId] : null);
        $byDeviceId = [];
        foreach ($devices as $d) {
            if ($d['device_id'] !== null) {
                $byDeviceId[(int) $d['device_id']] = $d;
            }
        }

        $opticalSensors = [];
        if ($byDeviceId !== [] && Schema::hasTable('sensors')) {
            $rows = DB::table('sensors')
                ->whereIn('device_id', array_keys($byDeviceId))
                ->where('sensor_class', 'dbm')
                ->orderBy('device_id')
                ->orderBy('sensor_id')
                ->get(['sensor_id', 'device_id', 'sensor_class', 'sensor_type', 'sensor_index', 'sensor_descr', 'sensor_current']);

            foreach ($rows as $s) {
                $devId = (int) $s->device_id;
                $info = $byDeviceId[$devId] ?? null;
                if ($info === null) {
                    continue;
                }
                $type = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $s->sensor_type) ?: 'generic';
                $index = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $s->sensor_index) ?: '0';

                $opticalSensors[] = [
                    'sensor_id' => (int) $s->sensor_id,
                    'device_id' => $devId,
                    'logical_hostname' => $info['logical_hostname'],
                    'site_code' => $info['site_code'],
                    'proxy_badge' => $info['badge'],
                    'descr' => (string) $s->sensor_descr,
                    'current_dbm' => (float) $s->sensor_current,
                    'rrd_file' => sprintf('sensor-dbm-%s-%s.rrd', $type, $index),
                ];
            }
        }

        $bgpPeers = [];
        if ($byDeviceId !== [] && Schema::hasTable('bgpPeers')) {
            $rows = DB::table('bgpPeers')
                ->whereIn('device_id', array_keys($byDeviceId))
                ->orderBy('device_id')
                ->orderBy('bgpPeer_id')
                ->get(['bgpPeer_id', 'device_id', 'bgpPeerIdentifier', 'bgpPeerRemoteAddr', 'bgpPeerRemoteAs', 'bgpPeerState', 'bgpPeerFsmEstablishedTime']);

            foreach ($rows as $b) {
                $devId = (int) $b->device_id;
                $info = $byDeviceId[$devId] ?? null;
                if ($info === null) {
                    continue;
                }
                $peerId = (string) ($b->bgpPeerIdentifier ?: $b->bgpPeerRemoteAddr);
                $safePeer = preg_replace('/[^A-Za-z0-9._-]/', '_', $peerId) ?: 'peer';

                $bgpPeers[] = [
                    'bgp_peer_id' => (int) $b->bgpPeer_id,
                    'device_id' => $devId,
                    'logical_hostname' => $info['logical_hostname'],
                    'site_code' => $info['site_code'],
                    'proxy_badge' => $info['badge'],
                    'peer_ip' => (string) ($b->bgpPeerRemoteAddr ?: $peerId),
                    'identifier' => $peerId,
                    'remote_as' => (int) $b->bgpPeerRemoteAs,
                    'state' => (string) $b->bgpPeerState,
                    'established_time' => (int) $b->bgpPeerFsmEstablishedTime,
                    'rrd_file' => sprintf('bgp-%s.rrd', $safePeer),
                ];
            }
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'optical_sensors' => $opticalSensors,
            'bgp_peers' => $bgpPeers,
        ];
    }

    private function resolveBadge(string $status, bool $isBuffering): string
    {
        if ($status === 'offline') {
            return 'wan_down';
        }
        if ($status === 'online' && $isBuffering) {
            return 'buffering';
        }

        return $status;
    }
}
