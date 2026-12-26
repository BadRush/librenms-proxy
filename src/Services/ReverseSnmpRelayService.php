<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyDiscoveryJob;
use BadRush\Proxy\Models\ProxyNode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coordinates outbound-only Reverse SNMP Discovery Jobs between Central LibreNMS
 * and branch Proxy Agents behind NAT / overlapping private IPs.
 */
final class ReverseSnmpRelayService
{
    public function __construct(
        private readonly NativeSnmpCredentialResolver $credentialResolver,
    ) {}

    public function enqueueForDevice(ProxyDeviceMap $map, string $trigger = 'manual'): ProxyDiscoveryJob
    {
        $timeoutSec = max(30, (int) config('librenms-proxy.discovery_job_timeout_seconds', 180));
        $cutoff = now()->subSeconds($timeoutSec);

        /** @var ProxyDiscoveryJob|null $active */
        $active = ProxyDiscoveryJob::query()
            ->where('proxy_device_map_id', $map->id)
            ->whereIn('status', [ProxyDiscoveryJob::STATUS_QUEUED, ProxyDiscoveryJob::STATUS_DISPATCHED])
            ->where(static function ($q) use ($cutoff): void {
                $q->where('status', ProxyDiscoveryJob::STATUS_QUEUED)
                    ->orWhere('dispatched_at', '>=', $cutoff);
            })
            ->orderByDesc('id')
            ->first();

        if ($active !== null) {
            return $active;
        }

        return ProxyDiscoveryJob::query()->create([
            'proxy_node_id' => $map->proxy_node_id,
            'proxy_device_map_id' => $map->id,
            'status' => ProxyDiscoveryJob::STATUS_QUEUED,
            'trigger_source' => $trigger,
            'requested_at' => now(),
        ]);
    }

    public function enqueueForProxy(ProxyNode $node, string $trigger = 'manual'): int
    {
        /** @var Collection<int, ProxyDeviceMap> $maps */
        $maps = $node->deviceMaps()
            ->where('enabled', true)
            ->orderBy('id')
            ->get();

        $queued = 0;
        foreach ($maps as $map) {
            $this->enqueueForDevice($map, $trigger);
            $queued++;
        }

        return $queued;
    }

    public function enqueueStaleDevices(?ProxyNode $node = null, bool $force = false): int
    {
        $intervalHours = max(1, (int) config('librenms-proxy.discovery_interval_hours', 24));
        $threshold = now()->subHours($intervalHours);

        $query = ProxyDeviceMap::query()
            ->where('enabled', true)
            ->whereHas('proxyNode', static function ($q): void {
                $q->where('status', '!=', 'disabled');
            });

        if ($node !== null) {
            $query->where('proxy_node_id', $node->id);
        }

        if (! $force) {
            $query->where(static function ($q) use ($threshold): void {
                $q->whereNull('last_discovered_at')
                    ->orWhere('last_discovered_at', '<=', $threshold);
            });
        }

        /** @var Collection<int, ProxyDeviceMap> $maps */
        $maps = $query->orderBy('id')->get();
        $count = 0;

        foreach ($maps as $map) {
            $this->enqueueForDevice($map, 'scheduled');
            $count++;
        }

        return $count;
    }

    /**
     * Atomically claim the next queued discovery job strictly scoped to $node.
     *
     * @return array<string, mixed>|null
     */
    public function claimNextJob(ProxyNode $node): ?array
    {
        $timeoutSec = max(30, (int) config('librenms-proxy.discovery_job_timeout_seconds', 180));

        return DB::transaction(function () use ($node, $timeoutSec): ?array {
            // Expire timed-out dispatched jobs so devices can be retried cleanly
            ProxyDiscoveryJob::query()
                ->where('proxy_node_id', $node->id)
                ->where('status', ProxyDiscoveryJob::STATUS_DISPATCHED)
                ->where('dispatched_at', '<', now()->subSeconds($timeoutSec))
                ->update([
                    'status' => ProxyDiscoveryJob::STATUS_FAILED,
                    'completed_at' => now(),
                    'error_message' => 'Discovery job timed out waiting for proxy result.',
                ]);

            /** @var ProxyDiscoveryJob|null $job */
            $job = ProxyDiscoveryJob::query()
                ->where('proxy_node_id', $node->id)
                ->where('status', ProxyDiscoveryJob::STATUS_QUEUED)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($job === null) {
                return null;
            }

            /** @var ProxyDeviceMap|null $map */
            $map = ProxyDeviceMap::query()
                ->whereKey($job->proxy_device_map_id)
                ->where('proxy_node_id', $node->id)
                ->where('enabled', true)
                ->first();

            if ($map === null) {
                $job->forceFill([
                    'status' => ProxyDiscoveryJob::STATUS_FAILED,
                    'completed_at' => now(),
                    'error_message' => 'Target device is disabled or no longer assigned to this proxy.',
                ])->save();

                return null;
            }

            $job->forceFill([
                'status' => ProxyDiscoveryJob::STATUS_DISPATCHED,
                'dispatched_at' => now(),
            ])->save();

            $resolved = $this->credentialResolver->resolveForDeviceMap($map);

            return [
                'job_id' => $job->id,
                'device_map_id' => $map->id,
                'device_id' => $map->device_id,
                'logical_hostname' => $map->logical_hostname,
                'target_ip' => $map->target_ip,
                'snmp_port' => $resolved['snmp_port'],
                'snmp_version' => $resolved['snmp_version'],
                'credentials' => $resolved['credentials'] === [] ? (object) [] : $resolved['credentials'],
                'timeout_sec' => 10,
                'max_interfaces' => 256,
            ];
        });
    }

    /**
     * Apply verified discovery results from a branch Proxy Agent to native LibreNMS tables
     * and bump manifest_version so the agent immediately polls all discovered entities.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     status: string,
     *     manifest_version: int,
     *     summary: array<string, int|string|null>
     * }
     */
    public function applyResult(ProxyNode $node, ProxyDiscoveryJob $job, array $payload): array
    {
        /** @var ProxyDeviceMap|null $map */
        $map = ProxyDeviceMap::query()
            ->whereKey($job->proxy_device_map_id)
            ->where('proxy_node_id', $node->id)
            ->first();

        if ($map === null) {
            $job->forceFill([
                'status' => ProxyDiscoveryJob::STATUS_FAILED,
                'completed_at' => now(),
                'error_message' => 'Device mapping not found for this proxy.',
            ])->save();

            return [
                'status' => 'failed',
                'manifest_version' => $node->manifest_version,
                'summary' => [],
            ];
        }

        $resultStatus = is_string($payload['status'] ?? null) ? strtolower($payload['status']) : 'ok';
        if ($resultStatus !== 'ok') {
            $errMsg = is_string($payload['error'] ?? null) && trim($payload['error']) !== ''
                ? substr(trim($payload['error']), 0, 500)
                : 'SNMP discovery failed on branch proxy.';

            $job->forceFill([
                'status' => ProxyDiscoveryJob::STATUS_FAILED,
                'completed_at' => now(),
                'error_message' => $errMsg,
            ])->save();

            $this->logEvent($map->device_id, sprintf('Proxy discovery failed on %s: %s', $node->site_code, $errMsg), 4);

            return [
                'status' => 'failed',
                'manifest_version' => $node->manifest_version,
                'summary' => ['ports' => 0, 'processors' => 0, 'mempools' => 0, 'sensors' => 0],
            ];
        }

        $system = is_array($payload['system'] ?? null) ? $payload['system'] : [];
        $portsInput = is_array($payload['ports'] ?? null) ? $payload['ports'] : [];
        $processorsInput = is_array($payload['processors'] ?? null) ? $payload['processors'] : [];
        $mempoolsInput = is_array($payload['mempools'] ?? null) ? $payload['mempools'] : [];
        $sensorsInput = is_array($payload['sensors'] ?? null) ? $payload['sensors'] : [];

        $detectedOs = $this->cleanString($system['os'] ?? null, 64);
        $detectedHw = $this->cleanString($system['hardware'] ?? null, 191);
        $detectedSn = $this->cleanString($system['serial'] ?? null, 191);
        $sysName = $this->cleanString($system['sys_name'] ?? null, 128);
        $sysDescr = $this->cleanString($system['sys_descr'] ?? null, 255);
        $sysObjectId = $this->cleanString($system['sys_object_id'] ?? null, 128);

        $deviceId = $map->device_id;

        $summary = DB::transaction(function () use (
            $node,
            $job,
            $map,
            $deviceId,
            $detectedOs,
            $detectedHw,
            $detectedSn,
            $sysName,
            $sysDescr,
            $sysObjectId,
            $portsInput,
            $processorsInput,
            $mempoolsInput,
            $sensorsInput
        ): array {
            $now = now();

            $portCount = 0;
            $processorCount = 0;
            $mempoolCount = 0;
            $sensorCount = 0;

            $profilePorts = [];
            $profileProcessors = [];
            $profileMempools = [];
            $profileSensors = [];

            if ($deviceId !== null && Schema::hasTable('devices')) {
                $devUpdates = array_filter([
                    'sysName' => $sysName,
                    'sysDescr' => $sysDescr,
                    'sysObjectID' => $sysObjectId,
                    'os' => $detectedOs,
                    'hardware' => $detectedHw,
                    'serial' => $detectedSn,
                    'last_discovered' => $now->toDateTimeString(),
                ], static fn (mixed $v): bool => $v !== null);

                DB::table('devices')->where('device_id', $deviceId)->update($devUpdates);
            }

            // 1. Upsert IF-MIB Ports
            $hasPortsTable = $deviceId !== null && Schema::hasTable('ports');
            foreach ($portsInput as $p) {
                if (! is_array($p) || ! is_numeric($p['if_index'] ?? null)) {
                    continue;
                }
                $ifIndex = (int) $p['if_index'];
                if ($ifIndex <= 0) {
                    continue;
                }

                $ifDescr = $this->cleanString($p['if_descr'] ?? null, 255) ?? ('if'.$ifIndex);
                $ifName = $this->cleanString($p['if_name'] ?? null, 255) ?? $ifDescr;
                $ifAlias = $this->cleanString($p['if_alias'] ?? null, 255) ?? '';
                $ifType = $this->cleanString($p['if_type'] ?? null, 64) ?? 'ethernetCsmacd';
                $ifSpeed = is_numeric($p['if_speed'] ?? null) ? max(0, (int) $p['if_speed']) : 0;
                $ifMtu = is_numeric($p['if_mtu'] ?? null) ? max(0, (int) $p['if_mtu']) : 1500;
                $ifOper = $this->normalizePortStatus($p['oper_status'] ?? 'up');
                $ifAdmin = $this->normalizePortStatus($p['admin_status'] ?? 'up');
                $ifMac = $this->cleanString($p['phys_address'] ?? null, 64) ?? '';

                if ($hasPortsTable) {
                    $existingPortId = DB::table('ports')
                        ->where('device_id', $deviceId)
                        ->where('ifIndex', $ifIndex)
                        ->value('port_id');

                    $portPayload = [
                        'ifDescr' => $ifDescr,
                        'ifName' => $ifName,
                        'ifAlias' => $ifAlias,
                        'ifType' => $ifType,
                        'ifSpeed' => $ifSpeed,
                        'ifMtu' => $ifMtu,
                        'ifOperStatus' => $ifOper,
                        'ifAdminStatus' => $ifAdmin,
                        'ifPhysAddress' => $ifMac,
                        'deleted' => 0,
                    ];

                    if ($existingPortId !== null) {
                        DB::table('ports')->where('port_id', (int) $existingPortId)->update($portPayload);
                        $portId = (int) $existingPortId;
                    } else {
                        $portPayload['device_id'] = $deviceId;
                        $portPayload['ifIndex'] = $ifIndex;
                        $portPayload['disabled'] = 0;
                        $portPayload['ignore'] = 0;
                        $portId = (int) DB::table('ports')->insertGetId($portPayload);
                    }
                    $profilePorts[] = ['port_id' => $portId, 'if_index' => $ifIndex];
                } else {
                    $profilePorts[] = ['port_id' => $ifIndex, 'if_index' => $ifIndex];
                }
                $portCount++;
            }

            // 2. Upsert Processors (CPU)
            $hasProcessorsTable = $deviceId !== null && Schema::hasTable('processors');
            foreach ($processorsInput as $proc) {
                if (! is_array($proc) || ! is_string($proc['oid'] ?? null) || trim($proc['oid']) === '') {
                    continue;
                }
                $type = $this->cleanString($proc['type'] ?? null, 16) ?? 'hr';
                $index = $this->cleanString((string) ($proc['index'] ?? '0'), 32) ?? '0';
                $oid = substr(trim($proc['oid']), 0, 128);
                $descr = $this->cleanString($proc['descr'] ?? null, 64) ?? ('Processor '.$index);
                $usage = is_numeric($proc['usage'] ?? null) ? (int) round((float) $proc['usage']) : 0;
                $precision = is_numeric($proc['precision'] ?? null) ? max(1, (int) $proc['precision']) : 1;

                if ($hasProcessorsTable) {
                    $existingProcId = DB::table('processors')
                        ->where('device_id', $deviceId)
                        ->where('processor_type', $type)
                        ->where('processor_index', $index)
                        ->value('processor_id');

                    $procPayload = [
                        'processor_oid' => $oid,
                        'processor_descr' => $descr,
                        'processor_usage' => $usage,
                        'processor_precision' => $precision,
                    ];

                    if ($existingProcId !== null) {
                        DB::table('processors')->where('processor_id', (int) $existingProcId)->update($procPayload);
                        $procId = (int) $existingProcId;
                    } else {
                        $procPayload['device_id'] = $deviceId;
                        $procPayload['processor_type'] = $type;
                        $procPayload['processor_index'] = $index;
                        $procId = (int) DB::table('processors')->insertGetId($procPayload);
                    }
                    $profileProcessors[] = [
                        'processor_id' => $procId,
                        'type' => $type,
                        'index' => $index,
                        'oid' => $oid,
                        'precision' => $precision,
                    ];
                } else {
                    $profileProcessors[] = [
                        'processor_id' => $processorCount + 1,
                        'type' => $type,
                        'index' => $index,
                        'oid' => $oid,
                        'precision' => $precision,
                    ];
                }
                $processorCount++;
            }

            // 3. Upsert Mempools (RAM)
            $hasMempoolsTable = $deviceId !== null && Schema::hasTable('mempools');
            foreach ($mempoolsInput as $mem) {
                if (! is_array($mem)) {
                    continue;
                }
                $type = $this->cleanString($mem['type'] ?? null, 32) ?? 'hrstorage';
                $class = $this->cleanString($mem['class'] ?? null, 32) ?? 'system';
                $index = $this->cleanString((string) ($mem['index'] ?? '0'), 16) ?? '0';
                $descr = $this->cleanString($mem['descr'] ?? null, 128) ?? 'Physical memory';
                $precision = is_numeric($mem['precision'] ?? null) ? max(1, (int) $mem['precision']) : 1;
                $total = is_numeric($mem['total'] ?? null) ? max(0, (int) $mem['total']) : 0;
                $used = is_numeric($mem['used'] ?? null) ? max(0, (int) $mem['used']) : 0;
                $free = is_numeric($mem['free'] ?? null) ? max(0, (int) $mem['free']) : max(0, $total - $used);
                $perc = $total > 0 ? (int) round(($used / $total) * 100) : 0;

                if ($hasMempoolsTable) {
                    $existingMemId = DB::table('mempools')
                        ->where('device_id', $deviceId)
                        ->where('mempool_type', $type)
                        ->where('mempool_index', $index)
                        ->value('mempool_id');

                    $memPayload = [
                        'mempool_class' => $class,
                        'mempool_descr' => $descr,
                        'mempool_precision' => $precision,
                        'mempool_perc' => $perc,
                        'mempool_used' => $used,
                        'mempool_free' => $free,
                        'mempool_total' => $total,
                        'mempool_deleted' => 0,
                    ];
                    if ($type === 'hrstorage' && $index !== '' && Schema::hasColumn('mempools', 'mempool_used_oid')) {
                        $memPayload['mempool_used_oid'] = '.1.3.6.1.2.1.25.2.3.1.6.'.$index;
                        $memPayload['mempool_total_oid'] = '.1.3.6.1.2.1.25.2.3.1.5.'.$index;
                    }

                    if ($existingMemId !== null) {
                        DB::table('mempools')->where('mempool_id', (int) $existingMemId)->update($memPayload);
                        $memId = (int) $existingMemId;
                    } else {
                        $memPayload['device_id'] = $deviceId;
                        $memPayload['mempool_type'] = $type;
                        $memPayload['mempool_index'] = $index;
                        $memId = (int) DB::table('mempools')->insertGetId($memPayload);
                    }
                    $profileMempools[] = [
                        'mempool_id' => $memId,
                        'type' => $type,
                        'class' => $class,
                        'index' => $index,
                        'precision' => $precision,
                    ];
                } else {
                    $profileMempools[] = [
                        'mempool_id' => $mempoolCount + 1,
                        'type' => $type,
                        'class' => $class,
                        'index' => $index,
                        'precision' => $precision,
                    ];
                }
                $mempoolCount++;
            }

            // 4. Upsert Health Sensors (Temperature, Voltage, etc.)
            $hasSensorsTable = $deviceId !== null && Schema::hasTable('sensors');
            foreach ($sensorsInput as $sensor) {
                if (! is_array($sensor) || ! is_string($sensor['oid'] ?? null) || trim($sensor['oid']) === '') {
                    continue;
                }
                $class = $this->cleanString($sensor['class'] ?? null, 64) ?? 'temperature';
                $type = $this->cleanString($sensor['type'] ?? null, 255) ?? 'generic';
                $index = $this->cleanString((string) ($sensor['index'] ?? '0'), 64) ?? '0';
                $oid = substr(trim($sensor['oid']), 0, 255);
                $descr = $this->cleanString($sensor['descr'] ?? null, 255) ?? ucfirst($class);
                $value = is_numeric($sensor['value'] ?? null) ? (float) $sensor['value'] : 0.0;
                $divisor = is_numeric($sensor['divisor'] ?? null) && (float) $sensor['divisor'] != 0.0 ? (float) $sensor['divisor'] : 1.0;
                $multiplier = is_numeric($sensor['multiplier'] ?? null) && (float) $sensor['multiplier'] != 0.0 ? (float) $sensor['multiplier'] : 1.0;

                if ($hasSensorsTable) {
                    $existingSensorId = DB::table('sensors')
                        ->where('device_id', $deviceId)
                        ->where('sensor_class', $class)
                        ->where('sensor_type', $type)
                        ->where('sensor_index', $index)
                        ->value('sensor_id');

                    $sensorPayload = [
                        'sensor_oid' => $oid,
                        'sensor_descr' => $descr,
                        'sensor_current' => $value,
                        'sensor_divisor' => (int) round($divisor),
                        'sensor_multiplier' => (int) round($multiplier),
                        'sensor_deleted' => 0,
                    ];

                    if ($existingSensorId !== null) {
                        DB::table('sensors')->where('sensor_id', (int) $existingSensorId)->update($sensorPayload);
                        $sensorId = (int) $existingSensorId;
                    } else {
                        $sensorPayload['device_id'] = $deviceId;
                        $sensorPayload['sensor_class'] = $class;
                        $sensorPayload['sensor_type'] = $type;
                        $sensorPayload['sensor_index'] = $index;
                        $sensorId = (int) DB::table('sensors')->insertGetId($sensorPayload);
                    }
                    $profileSensors[] = [
                        'sensor_id' => $sensorId,
                        'class' => $class,
                        'type' => $type,
                        'index' => $index,
                        'oid' => $oid,
                        'divisor' => $divisor,
                        'multiplier' => $multiplier,
                    ];
                } else {
                    $profileSensors[] = [
                        'sensor_id' => $sensorCount + 1,
                        'class' => $class,
                        'type' => $type,
                        'index' => $index,
                        'oid' => $oid,
                        'divisor' => $divisor,
                        'multiplier' => $multiplier,
                    ];
                }
                $sensorCount++;
            }

            // Persist discovered entities into snmp_profile when device has no native row
            $profile = $map->snmp_profile ?? [];
            if ($deviceId === null) {
                $profile['ports'] = $profilePorts;
                $profile['processors'] = $profileProcessors;
                $profile['mempools'] = $profileMempools;
                $profile['sensors'] = $profileSensors;
            }

            $map->forceFill([
                'detected_os' => $detectedOs ?? $map->detected_os,
                'detected_hardware' => $detectedHw ?? $map->detected_hardware,
                'detected_serial' => $detectedSn ?? $map->detected_serial,
                'snmp_profile' => $profile,
                'last_discovered_at' => $now,
            ])->save();

            $summaryData = [
                'os' => $detectedOs ?? $map->detected_os,
                'ports' => $portCount,
                'processors' => $processorCount,
                'mempools' => $mempoolCount,
                'sensors' => $sensorCount,
            ];

            $job->forceFill([
                'status' => ProxyDiscoveryJob::STATUS_COMPLETED,
                'completed_at' => $now,
                'summary_json' => $summaryData,
                'error_message' => null,
            ])->save();

            ProxyNode::query()->whereKey($node->id)->increment('manifest_version');

            $this->logEvent(
                $deviceId,
                sprintf(
                    'Proxy discovery completed via %s: %d ports, %d CPUs, %d mempools, %d sensors',
                    $node->site_code,
                    $portCount,
                    $processorCount,
                    $mempoolCount,
                    $sensorCount,
                ),
                1
            );

            return $summaryData;
        });

        $node->refresh();

        return [
            'status' => 'completed',
            'manifest_version' => $node->manifest_version,
            'summary' => $summary,
        ];
    }

    private function normalizePortStatus(mixed $raw): string
    {
        if (is_int($raw) || is_numeric($raw)) {
            return (int) $raw === 1 ? 'up' : 'down';
        }
        $v = strtolower(trim((string) $raw));

        return $v === 'up' ? 'up' : 'down';
    }

    private function cleanString(mixed $value, int $maxLen): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }

        return substr($trimmed, 0, $maxLen);
    }

    private function logEvent(?int $deviceId, string $message, int $severity): void
    {
        if ($deviceId === null || ! Schema::hasTable('eventlog')) {
            return;
        }

        DB::table('eventlog')->insert([
            'device_id' => $deviceId,
            'datetime' => now()->toDateTimeString(),
            'message' => substr($message, 0, 255),
            'type' => 'discovery',
            'reference' => 'librenms-proxy',
            'username' => 'librenms-proxy',
            'severity' => $severity,
        ]);
    }
}
