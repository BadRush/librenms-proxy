<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyDiscoveryJob;
use BadRush\Proxy\Models\ProxyNode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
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
        private readonly NativeYamlDiscoveryCompiler $yamlCompiler = new NativeYamlDiscoveryCompiler,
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
            if (! $force && $this->isInFailureBackoff($map)) {
                continue;
            }
            $this->enqueueForDevice($map, 'scheduled');
            $count++;
        }

        return $count;
    }

    /**
     * Exponential backoff schedule for repeatedly failing discovery jobs per device:
     * 1st failure -> 15m, 2nd -> 30m, 3rd -> 60m, 4th+ -> 360m (6h).
     */
    public function calculateFailureBackoffMinutes(int $consecutiveFailures): int
    {
        return match (true) {
            $consecutiveFailures <= 0 => 0,
            $consecutiveFailures === 1 => 15,
            $consecutiveFailures === 2 => 30,
            $consecutiveFailures === 3 => 60,
            default => 360,
        };
    }

    /**
     * Count consecutive failed discovery jobs since the most recent completed job for this device.
     */
    public function consecutiveFailureCount(ProxyDeviceMap $map): int
    {
        /** @var Collection<int, ProxyDiscoveryJob> $recent */
        $recent = ProxyDiscoveryJob::query()
            ->where('proxy_device_map_id', $map->id)
            ->whereIn('status', [ProxyDiscoveryJob::STATUS_COMPLETED, ProxyDiscoveryJob::STATUS_FAILED])
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'status', 'completed_at', 'created_at']);

        $failures = 0;
        foreach ($recent as $job) {
            if ($job->status === ProxyDiscoveryJob::STATUS_FAILED) {
                $failures++;
            } else {
                break;
            }
        }

        return $failures;
    }

    /**
     * Returns true when a device is still inside its exponential failure cooldown window
     * after consecutive failed discovery attempts. Manual triggers bypass this backoff.
     */
    public function isInFailureBackoff(ProxyDeviceMap $map, ?Carbon $now = null): bool
    {
        $failures = $this->consecutiveFailureCount($map);
        if ($failures <= 0) {
            return false;
        }

        /** @var ProxyDiscoveryJob|null $latestFailed */
        $latestFailed = ProxyDiscoveryJob::query()
            ->where('proxy_device_map_id', $map->id)
            ->where('status', ProxyDiscoveryJob::STATUS_FAILED)
            ->orderByDesc('id')
            ->first(['id', 'completed_at', 'created_at']);

        if ($latestFailed === null) {
            return false;
        }

        $failedAt = $latestFailed->completed_at ?? $latestFailed->created_at;
        if ($failedAt === null) {
            return false;
        }

        $reference = $now ?? now();
        $backoffMinutes = $this->calculateFailureBackoffMinutes($failures);

        return $reference->lessThan($failedAt->copy()->addMinutes($backoffMinutes));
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

            $knownOs = $map->detected_os;
            if (($knownOs === null || $knownOs === '') && $map->device_id !== null && Schema::hasTable('devices')) {
                $nativeOs = DB::table('devices')->where('device_id', $map->device_id)->value('os');
                if (is_string($nativeOs) && trim($nativeOs) !== '' && strtolower(trim($nativeOs)) !== 'generic') {
                    $knownOs = trim($nativeOs);
                }
            }
            $walkPlan = is_string($knownOs) && $knownOs !== ''
                ? $this->yamlCompiler->compileAgentWalkPlan($knownOs)
                : [];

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
                'walk_plan' => $walkPlan,
                'discover_bgp' => true,
                'discover_neighbors' => true,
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
        $bgpPeersInput = is_array($payload['bgp_peers'] ?? null) ? $payload['bgp_peers'] : [];
        $neighborsInput = is_array($payload['neighbors'] ?? null) ? $payload['neighbors'] : [];
        $walkResults = is_array($payload['walk_results'] ?? null) ? $payload['walk_results'] : [];

        $sysName = $this->cleanString($system['sys_name'] ?? null, 128);
        $sysDescr = $this->cleanString($system['sys_descr'] ?? null, 255);
        $sysObjectId = $this->cleanString($system['sys_object_id'] ?? null, 128);

        $yamlDetectedOs = $this->yamlCompiler->detectOs($sysObjectId, $sysDescr);
        $detectedOs = $yamlDetectedOs ?? $this->cleanString($system['os'] ?? null, 64);
        $detectedHw = $this->cleanString($system['hardware'] ?? null, 191);
        $detectedSn = $this->cleanString($system['serial'] ?? null, 191);

        $previousOs = $map->detected_os;
        $effectiveOs = $detectedOs ?? $previousOs;

        $evaluatedSensorScopes = [];

        // Evaluate generic OID walks returned by the Go Agent against LibreNMS Master YAML definitions
        if ($effectiveOs !== null && $effectiveOs !== '' && $walkResults !== []) {
            $plan = $this->yamlCompiler->compileWalkPlan($effectiveOs);
            if ($plan !== []) {
                $evaluated = $this->yamlCompiler->evaluateGenericWalks($effectiveOs, $plan, $walkResults);
                $evaluatedSensorScopes = $evaluated['evaluated_sensor_scopes'];
                foreach ($evaluated['sensors'] as $evalSensor) {
                    $sensorsInput[] = [
                        'class' => $evalSensor['class'],
                        'type' => $evalSensor['type'],
                        'index' => $evalSensor['index'],
                        'oid' => $evalSensor['oid'],
                        'descr' => $evalSensor['descr'],
                        'descr_resolved' => $evalSensor['descr_resolved'],
                        'group' => $evalSensor['group'],
                        'value' => $evalSensor['current'],
                        'divisor' => $evalSensor['divisor'],
                        'multiplier' => $evalSensor['multiplier'],
                        'user_func' => $evalSensor['user_func'],
                    ];
                }
                foreach ($evaluated['processors'] as $evalProc) {
                    $processorsInput[] = $evalProc;
                }
            }
        }

        $deviceId = $map->device_id;

        $summary = DB::transaction(function () use (
            $node,
            $job,
            $map,
            $deviceId,
            $effectiveOs,
            $detectedOs,
            $detectedHw,
            $detectedSn,
            $sysName,
            $sysDescr,
            $sysObjectId,
            $portsInput,
            $processorsInput,
            $mempoolsInput,
            $sensorsInput,
            $evaluatedSensorScopes,
            $bgpPeersInput,
            $neighborsInput
        ): array {
            $now = now();
            $isMySql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
            $nowDbTimestamp = $isMySql
                ? DB::raw(sprintf('FROM_UNIXTIME(%d)', $now->getTimestamp()))
                : $now->toDateTimeString();

            $portCount = 0;
            $processorCount = 0;
            $mempoolCount = 0;
            $sensorCount = 0;
            $bgpPeerCount = 0;
            $linkCount = 0;

            $profilePorts = [];
            $profileProcessors = [];
            $profileMempools = [];
            $profileSensors = [];
            $profileBgpPeers = [];

            if ($deviceId !== null && Schema::hasTable('devices')) {
                $devUpdates = array_filter([
                    'sysName' => $sysName,
                    'sysDescr' => $sysDescr,
                    'sysObjectID' => $sysObjectId,
                    'os' => $detectedOs,
                    'hardware' => $detectedHw,
                    'serial' => $detectedSn,
                    'last_discovered' => $nowDbTimestamp,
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
                    $oidWithDot = '.'.ltrim($oid, '.');
                    $oidWithoutDot = ltrim($oid, '.');
                    $existingProcId = DB::table('processors')
                        ->where('device_id', $deviceId)
                        ->where('processor_type', $type)
                        ->where('processor_index', $index)
                        ->value('processor_id');
                    if ($existingProcId === null) {
                        $existingProcId = DB::table('processors')
                            ->where('device_id', $deviceId)
                            ->whereIn('processor_oid', [$oidWithDot, $oidWithoutDot])
                            ->orderBy('processor_id')
                            ->value('processor_id');
                    }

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
            $hasSensorUserFuncCol = $hasSensorsTable && Schema::hasColumn('sensors', 'user_func');
            $hasSensorGroupCol = $hasSensorsTable && Schema::hasColumn('sensors', 'group');
            $keptSensorIds = [];
            foreach ($sensorsInput as $sensor) {
                if (! is_array($sensor) || ! is_string($sensor['oid'] ?? null) || trim($sensor['oid']) === '') {
                    continue;
                }
                $class = $this->cleanString($sensor['class'] ?? null, 64) ?? 'temperature';
                $type = $this->cleanString($sensor['type'] ?? null, 255) ?? 'generic';
                $index = $this->cleanString((string) ($sensor['index'] ?? '0'), 64) ?? '0';
                $oid = substr(trim($sensor['oid']), 0, 255);
                $descr = $this->cleanString($sensor['descr'] ?? null, 255) ?? ucfirst($class);
                $descrResolved = array_key_exists('descr_resolved', $sensor) ? (bool) $sensor['descr_resolved'] : true;
                $group = $this->cleanString($sensor['group'] ?? null, 255);
                $value = is_numeric($sensor['value'] ?? null) ? (float) $sensor['value'] : 0.0;
                $divisor = is_numeric($sensor['divisor'] ?? null) && (float) $sensor['divisor'] != 0.0 ? (float) $sensor['divisor'] : 1.0;
                $multiplier = is_numeric($sensor['multiplier'] ?? null) && (float) $sensor['multiplier'] != 0.0 ? (float) $sensor['multiplier'] : 1.0;
                $userFunc = $this->cleanString($sensor['user_func'] ?? null, 64);

                if ($hasSensorsTable) {
                    $oidWithDot = '.'.ltrim($oid, '.');
                    $oidWithoutDot = ltrim($oid, '.');

                    $existingSensor = DB::table('sensors')
                        ->where('device_id', $deviceId)
                        ->where('sensor_class', $class)
                        ->where('sensor_type', $type)
                        ->where('sensor_index', $index)
                        ->first(['sensor_id', 'sensor_descr']);

                    if ($existingSensor === null) {
                        // Deduplicate against existing native LibreNMS Master sensors that share the
                        // exact same (device_id, sensor_class, sensor_oid) under a different index/type.
                        $existingSensor = DB::table('sensors')
                            ->where('device_id', $deviceId)
                            ->where('sensor_class', $class)
                            ->whereIn('sensor_oid', [$oidWithDot, $oidWithoutDot])
                            ->orderBy('sensor_id')
                            ->first(['sensor_id', 'sensor_descr']);
                    }

                    $existingSensorId = $existingSensor !== null ? (int) $existingSensor->sensor_id : null;
                    $effectiveDescr = $descr;
                    if (
                        $existingSensor !== null
                        && ! $descrResolved
                        && is_string($existingSensor->sensor_descr ?? null)
                        && trim($existingSensor->sensor_descr) !== ''
                        && ! $this->isGenericFallbackSensorDescr($existingSensor->sensor_descr, $class)
                    ) {
                        $effectiveDescr = trim($existingSensor->sensor_descr);
                    }

                    $sensorPayload = [
                        'sensor_oid' => $oid,
                        'sensor_descr' => $effectiveDescr,
                        'sensor_current' => $value,
                        'sensor_divisor' => (int) round($divisor),
                        'sensor_multiplier' => (int) round($multiplier),
                        'sensor_deleted' => 0,
                    ];
                    if ($userFunc !== null && $hasSensorUserFuncCol) {
                        $sensorPayload['user_func'] = $userFunc;
                    }
                    if ($group !== null && $hasSensorGroupCol) {
                        $sensorPayload['group'] = $group;
                    }

                    if ($existingSensorId !== null) {
                        DB::table('sensors')->where('sensor_id', $existingSensorId)->update($sensorPayload);
                        $sensorId = $existingSensorId;
                    } else {
                        $sensorPayload['device_id'] = $deviceId;
                        $sensorPayload['sensor_class'] = $class;
                        $sensorPayload['sensor_type'] = $type;
                        $sensorPayload['sensor_index'] = $index;
                        $sensorId = (int) DB::table('sensors')->insertGetId($sensorPayload);
                    }
                    $keptSensorIds[] = $sensorId;
                    $profileSensors[] = array_filter([
                        'sensor_id' => $sensorId,
                        'class' => $class,
                        'type' => $type,
                        'index' => $index,
                        'oid' => $oid,
                        'divisor' => $divisor,
                        'multiplier' => $multiplier,
                        'user_func' => $userFunc,
                    ], static fn (mixed $v): bool => $v !== null);
                } else {
                    $profileSensors[] = array_filter([
                        'sensor_id' => $sensorCount + 1,
                        'class' => $class,
                        'type' => $type,
                        'index' => $index,
                        'oid' => $oid,
                        'divisor' => $divisor,
                        'multiplier' => $multiplier,
                        'user_func' => $userFunc,
                    ], static fn (mixed $v): bool => $v !== null);
                }
                $sensorCount++;
            }

            // Self-healing cleanup: remove stale/misclassified or duplicate proxy-discovered
            // sensors under walked YAML base OIDs that were filtered out by `skip_values` or
            // superseded by an existing native Master sensor with the same (class, oid).
            if (
                $hasSensorsTable
                && $effectiveOs !== null
                && $effectiveOs !== ''
                && $evaluatedSensorScopes !== []
            ) {
                $keptLookup = array_values(array_unique($keptSensorIds));
                foreach ($evaluatedSensorScopes as $baseOid => $evaluatedClasses) {
                    if ($evaluatedClasses === []) {
                        continue;
                    }
                    $baseWithDot = '.'.ltrim($baseOid, '.');
                    $baseWithoutDot = ltrim($baseOid, '.');

                    $pruneQuery = DB::table('sensors')
                        ->where('device_id', $deviceId)
                        ->where('sensor_type', $effectiveOs)
                        ->whereIn('sensor_class', $evaluatedClasses)
                        ->where(static function ($q) use ($baseWithDot, $baseWithoutDot): void {
                            $q->where('sensor_oid', 'like', $baseWithDot.'.%')
                                ->orWhere('sensor_oid', 'like', $baseWithoutDot.'.%')
                                ->orWhere('sensor_oid', $baseWithDot)
                                ->orWhere('sensor_oid', $baseWithoutDot);
                        });

                    if ($keptLookup !== []) {
                        $pruneQuery->whereNotIn('sensor_id', $keptLookup);
                    }

                    $pruneQuery->delete();
                }
            }

            // 5. Upsert BGP Peers (BGP4-MIB -> native `bgpPeers`)
            $hasBgpTable = $deviceId !== null && Schema::hasTable('bgpPeers');
            foreach ($bgpPeersInput as $peer) {
                if (! is_array($peer)) {
                    continue;
                }
                $peerIp = $this->cleanString($peer['peer_ip'] ?? ($peer['remote_addr'] ?? null), 64);
                if ($peerIp === null) {
                    continue;
                }
                $remoteAs = is_numeric($peer['remote_as'] ?? null) ? max(0, (int) $peer['remote_as']) : 0;
                $state = $this->cleanString($peer['state'] ?? null, 32) ?? 'idle';
                $adminStatus = $this->cleanString($peer['admin_status'] ?? null, 32) ?? 'start';
                $localAddr = $this->cleanString($peer['local_addr'] ?? null, 64) ?? '';
                $identifier = $this->cleanString($peer['identifier'] ?? null, 64) ?? $peerIp;
                $descr = $this->cleanString($peer['descr'] ?? null, 191) ?? '';
                $inUpdates = is_numeric($peer['in_updates'] ?? null) ? max(0, (int) $peer['in_updates']) : 0;
                $outUpdates = is_numeric($peer['out_updates'] ?? null) ? max(0, (int) $peer['out_updates']) : 0;
                $inTotal = is_numeric($peer['in_total_messages'] ?? null) ? max(0, (int) $peer['in_total_messages']) : 0;
                $outTotal = is_numeric($peer['out_total_messages'] ?? null) ? max(0, (int) $peer['out_total_messages']) : 0;
                $establishedTime = is_numeric($peer['established_time'] ?? null) ? max(0, (int) $peer['established_time']) : 0;
                $elapsedTime = is_numeric($peer['in_update_elapsed_time'] ?? null) ? max(0, (int) $peer['in_update_elapsed_time']) : 0;

                if ($hasBgpTable) {
                    $existingPeerId = DB::table('bgpPeers')
                        ->where('device_id', $deviceId)
                        ->where('bgpPeerIdentifier', $identifier)
                        ->value('bgpPeer_id');

                    $bgpPayload = [
                        'astext' => $remoteAs > 0 ? 'AS'.$remoteAs : '',
                        'bgpPeerRemoteAs' => $remoteAs,
                        'bgpPeerState' => $state,
                        'bgpPeerAdminStatus' => $adminStatus,
                        'bgpLocalAddr' => $localAddr,
                        'bgpPeerRemoteAddr' => $peerIp,
                        'bgpPeerDescr' => $descr,
                        'bgpPeerInUpdates' => $inUpdates,
                        'bgpPeerOutUpdates' => $outUpdates,
                        'bgpPeerInTotalMessages' => $inTotal,
                        'bgpPeerOutTotalMessages' => $outTotal,
                        'bgpPeerFsmEstablishedTime' => $establishedTime,
                        'bgpPeerInUpdateElapsedTime' => $elapsedTime,
                    ];

                    if ($existingPeerId !== null) {
                        DB::table('bgpPeers')->where('bgpPeer_id', (int) $existingPeerId)->update($bgpPayload);
                    } else {
                        $bgpPayload['device_id'] = $deviceId;
                        $bgpPayload['bgpPeerIdentifier'] = $identifier;
                        DB::table('bgpPeers')->insert($bgpPayload);
                    }
                }

                $profileBgpPeers[] = [
                    'peer_ip' => $peerIp,
                    'identifier' => $identifier,
                    'remote_as' => $remoteAs,
                ];
                $bgpPeerCount++;
            }

            // 6. Upsert LLDP / CDP Neighbors (strict tenant isolation within same proxy_node_id)
            $hasLinksTable = $deviceId !== null && Schema::hasTable('links');
            if ($hasLinksTable && $neighborsInput !== []) {
                $branchMaps = ProxyDeviceMap::query()
                    ->where('proxy_node_id', $node->id)
                    ->whereNotNull('device_id')
                    ->get(['device_id', 'logical_hostname', 'target_ip']);

                $remoteDeviceLookup = [];
                foreach ($branchMaps as $bm) {
                    if ($bm->device_id !== null) {
                        $remoteDeviceLookup[strtolower($bm->logical_hostname)] = (int) $bm->device_id;
                        $remoteDeviceLookup[strtolower($bm->target_ip)] = (int) $bm->device_id;
                    }
                }

                foreach ($neighborsInput as $nb) {
                    if (! is_array($nb)) {
                        continue;
                    }
                    $remoteHost = $this->cleanString($nb['remote_hostname'] ?? null, 128);
                    $remotePort = $this->cleanString($nb['remote_port'] ?? null, 128);
                    if ($remoteHost === null || $remotePort === null) {
                        continue;
                    }

                    $protocol = strtolower($this->cleanString($nb['protocol'] ?? null, 11) ?? 'lldp');
                    $remotePlatform = $this->cleanString($nb['remote_platform'] ?? null, 256) ?? '';
                    $remoteVersion = $this->cleanString($nb['remote_version'] ?? null, 256) ?? '';
                    $localIfIndex = is_numeric($nb['local_if_index'] ?? null) ? (int) $nb['local_if_index'] : 0;

                    $localPortId = null;
                    if ($localIfIndex > 0 && Schema::hasTable('ports')) {
                        $foundPort = DB::table('ports')
                            ->where('device_id', $deviceId)
                            ->where('ifIndex', $localIfIndex)
                            ->value('port_id');
                        $localPortId = $foundPort !== null ? (int) $foundPort : null;
                    }

                    $shortRemote = strtolower(explode('.', $remoteHost)[0]);
                    $remoteDeviceId = $remoteDeviceLookup[strtolower($remoteHost)]
                        ?? $remoteDeviceLookup[$shortRemote]
                        ?? 0;

                    $existingLinkId = DB::table('links')
                        ->where('local_device_id', $deviceId)
                        ->where('local_port_id', $localPortId)
                        ->where('remote_hostname', $remoteHost)
                        ->where('remote_port', $remotePort)
                        ->value('id');

                    $linkPayload = [
                        'local_port_id' => $localPortId,
                        'local_device_id' => $deviceId,
                        'remote_port_id' => null,
                        'active' => 1,
                        'protocol' => $protocol,
                        'remote_hostname' => $remoteHost,
                        'remote_device_id' => $remoteDeviceId,
                        'remote_port' => $remotePort,
                        'remote_platform' => $remotePlatform,
                        'remote_version' => $remoteVersion,
                    ];

                    if ($existingLinkId !== null) {
                        DB::table('links')->where('id', (int) $existingLinkId)->update($linkPayload);
                    } else {
                        DB::table('links')->insert($linkPayload);
                    }
                    $linkCount++;
                }
            }

            // Persist discovered entities into snmp_profile when device has no native row
            $profile = $map->snmp_profile ?? [];
            if ($deviceId === null) {
                $profile['ports'] = $profilePorts;
                $profile['processors'] = $profileProcessors;
                $profile['mempools'] = $profileMempools;
                $profile['sensors'] = $profileSensors;
                $profile['bgp_peers'] = $profileBgpPeers;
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
                'bgp_peers' => $bgpPeerCount,
                'links' => $linkCount,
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
                    'Proxy discovery completed via %s: %d ports, %d CPUs, %d mempools, %d sensors, %d BGP peers, %d links',
                    $node->site_code,
                    $portCount,
                    $processorCount,
                    $mempoolCount,
                    $sensorCount,
                    $bgpPeerCount,
                    $linkCount,
                ),
                1
            );

            return $summaryData;
        });

        // Auto-schedule one follow-up vendor YAML discovery pass when OS was newly detected
        // and no vendor walk_results were collected during the initial probe pass.
        if (
            ($previousOs === null || $previousOs === '' || strtolower($previousOs) === 'generic')
            && $effectiveOs !== null
            && $effectiveOs !== ''
            && $walkResults === []
            && $job->trigger_source !== 'yaml_followup'
            && $this->yamlCompiler->compileWalkPlan($effectiveOs) !== []
        ) {
            $this->enqueueForDevice($map, 'yaml_followup');
        }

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

    private function isGenericFallbackSensorDescr(string $descr, string $class): bool
    {
        $pattern = '/^'.preg_quote(ucfirst($class), '/').'\s+[0-9.]+$/i';

        return preg_match($pattern, trim($descr)) === 1;
    }

    private function logEvent(?int $deviceId, string $message, int $severity): void
    {
        if ($deviceId === null || ! Schema::hasTable('eventlog')) {
            return;
        }

        $isMySql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        $datetime = $isMySql
            ? DB::raw(sprintf('FROM_UNIXTIME(%d)', time()))
            : now()->toDateTimeString();

        DB::table('eventlog')->insert([
            'device_id' => $deviceId,
            'datetime' => $datetime,
            'message' => substr($message, 0, 255),
            'type' => 'discovery',
            'reference' => 'librenms-proxy',
            'username' => 'librenms-proxy',
            'severity' => $severity,
        ]);
    }
}
