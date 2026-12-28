<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ManifestCompiler
{
    public function __construct(
        private readonly NativeSnmpCredentialResolver $credentialResolver = new NativeSnmpCredentialResolver,
    ) {}

    /**
     * Default Phase 1 (MVP) Core Network & Health OIDs.
     *
     * @return array<string, array<string, string>>
     */
    public static function defaultOidCatalog(): array
    {
        return [
            'system' => [
                'sysDescr' => '1.3.6.1.2.1.1.1.0',
                'sysObjectID' => '1.3.6.1.2.1.1.2.0',
                'sysUpTime' => '1.3.6.1.2.1.1.3.0',
                'sysName' => '1.3.6.1.2.1.1.5.0',
                'sysLocation' => '1.3.6.1.2.1.1.6.0',
            ],
            'inventory_sn' => [
                'entPhysicalDescr' => '1.3.6.1.2.1.47.1.1.1.1.2.1',
                'entPhysicalSerialNum' => '1.3.6.1.2.1.47.1.1.1.1.11.1',
                'entPhysicalModelName' => '1.3.6.1.2.1.47.1.1.1.1.13.1',
                'mikrotikSerial' => '1.3.6.1.4.1.14988.1.1.7.3.0',
            ],
            'if_mib_64' => [
                'ifName' => '1.3.6.1.2.1.31.1.1.1.1',
                'ifHCInOctets' => '1.3.6.1.2.1.31.1.1.1.6',
                'ifHCOutOctets' => '1.3.6.1.2.1.31.1.1.1.10',
                'ifHighSpeed' => '1.3.6.1.2.1.31.1.1.1.15',
                'ifAlias' => '1.3.6.1.2.1.31.1.1.1.18',
                'ifAdminStatus' => '1.3.6.1.2.1.2.2.1.7',
                'ifOperStatus' => '1.3.6.1.2.1.2.2.1.8',
                'ifInErrors' => '1.3.6.1.2.1.2.2.1.14',
                'ifOutErrors' => '1.3.6.1.2.1.2.2.1.20',
            ],
            'cpu_mem' => [
                'hrProcessorLoad' => '1.3.6.1.2.1.25.3.3.1.2',
                'hrMemorySize' => '1.3.6.1.2.1.25.2.2.0',
            ],
        ];
    }

    /**
     * Compile a deterministic JSON-serializable polling manifest for an edge proxy.
     * Supports overlapping private IPs by keeping logical_hostname globally unique
     * while scoping target_ip strictly to the assigned branch proxy.
     *
     * @return array<string, mixed>
     */
    public function compile(ProxyNode $node): array
    {
        /** @var Collection<int, ProxyDeviceMap> $maps */
        $maps = $node->deviceMaps()
            ->where('enabled', true)
            ->orderBy('id')
            ->get();

        $hasPorts = Schema::hasTable('ports');
        $hasProcessors = Schema::hasTable('processors');
        $hasMempools = Schema::hasTable('mempools');
        $hasMempoolDeleted = $hasMempools && Schema::hasColumn('mempools', 'mempool_deleted');
        $hasSensors = Schema::hasTable('sensors');
        $hasSensorDeleted = $hasSensors && Schema::hasColumn('sensors', 'sensor_deleted');
        $hasSensorUserFunc = $hasSensors && Schema::hasColumn('sensors', 'user_func');
        $hasBgpPeers = Schema::hasTable('bgpPeers');

        $devices = $maps
            ->map(function (ProxyDeviceMap $map) use ($hasPorts, $hasProcessors, $hasMempools, $hasMempoolDeleted, $hasSensors, $hasSensorDeleted, $hasSensorUserFunc, $hasBgpPeers): array {
                $profile = $map->snmp_profile ?? [];
                $ports = is_array($profile['ports'] ?? null) ? $profile['ports'] : [];
                $processors = is_array($profile['processors'] ?? null) ? $profile['processors'] : [];
                $mempools = is_array($profile['mempools'] ?? null) ? $profile['mempools'] : [];
                $sensors = is_array($profile['sensors'] ?? null) ? $profile['sensors'] : [];
                $bgpPeers = is_array($profile['bgp_peers'] ?? null) ? $profile['bgp_peers'] : [];

                if ($map->device_id !== null) {
                    if ($ports === [] && $hasPorts) {
                        $ports = DB::table('ports')
                            ->where('device_id', $map->device_id)
                            ->where('deleted', 0)
                            ->where('disabled', 0)
                            ->orderBy('ifIndex')
                            ->get(['port_id', 'ifIndex'])
                            ->map(static fn (object $p): array => [
                                'port_id' => (int) $p->port_id,
                                'if_index' => (int) $p->ifIndex,
                            ])
                            ->all();
                    }

                    if ($processors === [] && $hasProcessors) {
                        $processors = DB::table('processors')
                            ->where('device_id', $map->device_id)
                            ->orderBy('processor_id')
                            ->get(['processor_id', 'processor_type', 'processor_index', 'processor_oid', 'processor_precision'])
                            ->map(static fn (object $p): array => [
                                'processor_id' => (int) $p->processor_id,
                                'type' => (string) $p->processor_type,
                                'index' => (string) $p->processor_index,
                                'oid' => (string) $p->processor_oid,
                                'precision' => max(1, (int) ($p->processor_precision ?? 1)),
                            ])
                            ->all();
                    }

                    if ($mempools === [] && $hasMempools) {
                        $mempoolQuery = DB::table('mempools')
                            ->where('device_id', $map->device_id);
                        if ($hasMempoolDeleted) {
                            $mempoolQuery->where('mempool_deleted', 0);
                        }
                        $mempools = $mempoolQuery
                            ->orderBy('mempool_id')
                            ->get(['mempool_id', 'mempool_type', 'mempool_class', 'mempool_index', 'mempool_precision', 'mempool_used_oid', 'mempool_free_oid', 'mempool_total_oid'])
                            ->map(static function (object $m): array {
                                $type = (string) $m->mempool_type;
                                $idx = (string) $m->mempool_index;
                                $usedOid = is_string($m->mempool_used_oid ?? null) ? trim($m->mempool_used_oid) : '';
                                $freeOid = is_string($m->mempool_free_oid ?? null) ? trim($m->mempool_free_oid) : '';
                                $totalOid = is_string($m->mempool_total_oid ?? null) ? trim($m->mempool_total_oid) : '';

                                if ($usedOid === '' && $type === 'hrstorage' && $idx !== '') {
                                    $usedOid = '.1.3.6.1.2.1.25.2.3.1.6.'.$idx;
                                    $totalOid = $totalOid !== '' ? $totalOid : '.1.3.6.1.2.1.25.2.3.1.5.'.$idx;
                                }

                                return [
                                    'mempool_id' => (int) $m->mempool_id,
                                    'type' => $type,
                                    'class' => (string) ($m->mempool_class ?? 'system'),
                                    'index' => $idx,
                                    'used_oid' => $usedOid,
                                    'free_oid' => $freeOid,
                                    'total_oid' => $totalOid,
                                    'precision' => max(1, (int) ($m->mempool_precision ?? 1)),
                                ];
                            })
                            ->all();
                    }

                    if ($sensors === [] && $hasSensors) {
                        $sensorCols = ['sensor_id', 'sensor_class', 'sensor_type', 'sensor_index', 'sensor_oid', 'sensor_divisor', 'sensor_multiplier'];
                        if ($hasSensorUserFunc) {
                            $sensorCols[] = 'user_func';
                        }
                        $sensorQuery = DB::table('sensors')
                            ->where('device_id', $map->device_id);
                        if ($hasSensorDeleted) {
                            $sensorQuery->where('sensor_deleted', 0);
                        }
                        $sensors = $sensorQuery
                            ->orderBy('sensor_id')
                            ->get($sensorCols)
                            ->map(static function (object $s) use ($hasSensorUserFunc): array {
                                $row = [
                                    'sensor_id' => (int) $s->sensor_id,
                                    'class' => (string) $s->sensor_class,
                                    'type' => (string) $s->sensor_type,
                                    'index' => (string) $s->sensor_index,
                                    'oid' => (string) $s->sensor_oid,
                                    'divisor' => (float) ($s->sensor_divisor ?: 1),
                                    'multiplier' => (float) ($s->sensor_multiplier ?: 1),
                                ];
                                if ($hasSensorUserFunc && is_string($s->user_func ?? null) && trim($s->user_func) !== '') {
                                    $row['user_func'] = trim($s->user_func);
                                }

                                return $row;
                            })
                            ->all();
                    }

                    if ($bgpPeers === [] && $hasBgpPeers) {
                        $bgpPeers = DB::table('bgpPeers')
                            ->where('device_id', $map->device_id)
                            ->orderBy('bgpPeer_id')
                            ->get(['bgpPeerIdentifier', 'bgpPeerRemoteAddr', 'bgpPeerRemoteAs'])
                            ->map(static fn (object $b): array => [
                                'peer_ip' => (string) ($b->bgpPeerRemoteAddr ?: $b->bgpPeerIdentifier),
                                'identifier' => (string) $b->bgpPeerIdentifier,
                                'remote_as' => (int) $b->bgpPeerRemoteAs,
                            ])
                            ->all();
                    }
                }

                $resolved = $this->credentialResolver->resolveForDeviceMap($map);
                $rawCredentials = $resolved['credentials'];

                return [
                    'device_map_id' => $map->id,
                    'device_id' => $map->device_id,
                    'logical_hostname' => $map->logical_hostname,
                    'target_ip' => $map->target_ip,
                    'snmp_port' => $resolved['snmp_port'],
                    'snmp_version' => $resolved['snmp_version'],
                    'icmp_enabled' => $map->icmp_enabled,
                    'os_sn_probe_enabled' => $map->os_sn_probe_enabled,
                    'credentials' => $rawCredentials === [] ? (object) [] : $rawCredentials,
                    'ports' => $ports,
                    'processors' => $processors,
                    'mempools' => $mempools,
                    'sensors' => $sensors,
                    'bgp_peers' => $bgpPeers,
                ];
            })
            ->values()
            ->all();

        return [
            'schema_version' => 1,
            'proxy_uuid' => $node->proxy_uuid,
            'site_code' => $node->site_code,
            'tier' => $node->tier,
            'chain_generation' => max(1, (int) ($node->chain_generation ?? 1)),
            'manifest_version' => $node->manifest_version,
            'poll_interval_sec' => $node->poll_interval_sec,
            'buffer_policy' => [
                'retention_days' => $node->retention_days,
                'max_disk_mb' => $node->max_disk_mb,
            ],
            'oid_catalog' => self::defaultOidCatalog(),
            'devices' => $devices,
        ];
    }
}
