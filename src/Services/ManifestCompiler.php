<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use Illuminate\Database\Eloquent\Collection;

final class ManifestCompiler
{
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

        $devices = $maps
            ->map(function (ProxyDeviceMap $map): array {
                $profile = $map->snmp_profile ?? [];

                return [
                    'device_map_id' => $map->id,
                    'device_id' => $map->device_id,
                    'logical_hostname' => $map->logical_hostname,
                    'target_ip' => $map->target_ip,
                    'snmp_port' => $map->snmp_port,
                    'snmp_version' => $map->snmp_version,
                    'icmp_enabled' => $map->icmp_enabled,
                    'os_sn_probe_enabled' => $map->os_sn_probe_enabled,
                    'credentials' => $profile['credentials'] ?? [],
                    'ports' => $profile['ports'] ?? [],
                    'processors' => $profile['processors'] ?? [],
                    'mempools' => $profile['mempools'] ?? [],
                    'sensors' => $profile['sensors'] ?? [],
                ];
            })
            ->values()
            ->all();

        return [
            'schema_version' => 1,
            'proxy_uuid' => $node->proxy_uuid,
            'site_code' => $node->site_code,
            'tier' => $node->tier,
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
