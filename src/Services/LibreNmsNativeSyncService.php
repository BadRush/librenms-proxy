<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Applies verified chronological proxy telemetry to native LibreNMS 26.x RRD files
 * and native LibreNMS MariaDB tables (`devices`, `ports`, `processors`, `mempools`,
 * `sensors`, `eventlog`) while strictly enforcing branch tenant isolation.
 */
final class LibreNmsNativeSyncService
{
    public function __construct(
        private readonly RrdReplayService $rrdReplay,
        private readonly AlertSuppressionService $alertSuppression,
    ) {}

    /**
     * Apply a verified batch's samples and replayed offline events.
     *
     * @param  list<array<string, mixed>>  $samples
     * @param  list<array<string, mixed>>  $events
     * @return array{applied_rrd_updates: int, applied_events: int}
     */
    public function applyBatch(ProxyNode $node, array $samples, array $events = []): array
    {
        $appliedRrd = $this->applyTelemetrySamples($node, $samples);
        $appliedEvents = $events !== []
            ? $this->alertSuppression->recordReplayedEvents($node, $events)
            : 0;

        return [
            'applied_rrd_updates' => $appliedRrd,
            'applied_events' => $appliedEvents,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $samples
     */
    public function applyTelemetrySamples(ProxyNode $node, array $samples): int
    {
        $applied = 0;
        $step = max(60, $node->poll_interval_sec);

        /** @var array<string, ProxyDeviceMap> $allowedMap */
        $allowedMap = [];
        /** @var Collection<int, ProxyDeviceMap> $maps */
        $maps = ProxyDeviceMap::query()
            ->where('proxy_node_id', $node->id)
            ->where('enabled', true)
            ->get();

        foreach ($maps as $m) {
            $allowedMap[$m->logical_hostname] = $m;
        }

        $hasDevicesTable = Schema::hasTable('devices');
        $hasLastPingColumn = $hasDevicesTable && Schema::hasColumn('devices', 'last_ping');
        $hasLastPingTimetakenColumn = $hasDevicesTable && Schema::hasColumn('devices', 'last_ping_timetaken');
        $hasLastPollAttemptedColumn = $hasDevicesTable && Schema::hasColumn('devices', 'last_poll_attempted');
        $hasLastPolledTimetakenColumn = $hasDevicesTable && Schema::hasColumn('devices', 'last_polled_timetaken');
        $hasStatusColumn = $hasDevicesTable && Schema::hasColumn('devices', 'status');
        $hasStatusReasonColumn = $hasDevicesTable && Schema::hasColumn('devices', 'status_reason');
        $isMySql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        $hasPortsTable = Schema::hasTable('ports');
        $hasPortInPrev = $hasPortsTable && Schema::hasColumn('ports', 'ifInOctets_prev');
        $hasPortOutPrev = $hasPortsTable && Schema::hasColumn('ports', 'ifOutOctets_prev');
        $hasPortInDelta = $hasPortsTable && Schema::hasColumn('ports', 'ifInOctets_delta');
        $hasPortOutDelta = $hasPortsTable && Schema::hasColumn('ports', 'ifOutOctets_delta');
        $hasPortInRate = $hasPortsTable && Schema::hasColumn('ports', 'ifInOctets_rate');
        $hasPortOutRate = $hasPortsTable && Schema::hasColumn('ports', 'ifOutOctets_rate');
        $hasPortInErrPrev = $hasPortsTable && Schema::hasColumn('ports', 'ifInErrors_prev');
        $hasPortOutErrPrev = $hasPortsTable && Schema::hasColumn('ports', 'ifOutErrors_prev');
        $hasPortInErrDelta = $hasPortsTable && Schema::hasColumn('ports', 'ifInErrors_delta');
        $hasPortOutErrDelta = $hasPortsTable && Schema::hasColumn('ports', 'ifOutErrors_delta');
        $hasPortInErrRate = $hasPortsTable && Schema::hasColumn('ports', 'ifInErrors_rate');
        $hasPortOutErrRate = $hasPortsTable && Schema::hasColumn('ports', 'ifOutErrors_rate');
        $hasPortPollPrev = $hasPortsTable && Schema::hasColumn('ports', 'poll_prev');
        $hasPortPollPeriod = $hasPortsTable && Schema::hasColumn('ports', 'poll_period');
        $needsPortRateRead = $hasPortInPrev || $hasPortOutPrev || $hasPortInDelta || $hasPortOutDelta || $hasPortInRate || $hasPortOutRate
            || $hasPortInErrPrev || $hasPortOutErrPrev || $hasPortInErrDelta || $hasPortOutErrDelta || $hasPortInErrRate || $hasPortOutErrRate
            || $hasPortPollPrev || $hasPortPollPeriod;
        $hasProcessorsTable = Schema::hasTable('processors');
        $hasMempoolsTable = Schema::hasTable('mempools');
        $hasSensorsTable = Schema::hasTable('sensors');
        $hasSensorPrevColumn = $hasSensorsTable && Schema::hasColumn('sensors', 'sensor_prev');
        $hasBgpPeersTable = Schema::hasTable('bgpPeers');
        $appTimezone = (string) (config('app.timezone') ?: date_default_timezone_get());

        foreach ($samples as $sample) {
            $logicalHost = (string) ($sample['logical_hostname'] ?? '');
            $ts = (int) ($sample['ts'] ?? 0);

            // Strict branch tenant isolation: ignore any sample not belonging to $node
            if ($logicalHost === '' || $ts <= 0 || ! isset($allowedMap[$logicalHost])) {
                continue;
            }

            $deviceMap = $allowedMap[$logicalHost];
            $deviceId = $deviceMap->device_id;
            if ($deviceId === null && $hasDevicesTable && $node->poller_group_id !== null) {
                $matchedId = DB::table('devices')
                    ->where('hostname', $logicalHost)
                    ->where('poller_group', $node->poller_group_id)
                    ->value('device_id');
                if ($matchedId !== null) {
                    $deviceId = (int) $matchedId;
                    $deviceMap->forceFill(['device_id' => $deviceId])->save();
                }
            }
            $deviceUpdates = [];

            // 1. OS / Hardware / Serial inventory update
            if (isset($sample['inventory']) && is_array($sample['inventory'])) {
                $inv = $sample['inventory'];
                $os = is_string($inv['os'] ?? null) && $inv['os'] !== '' ? $inv['os'] : null;
                $hw = is_string($inv['hardware'] ?? null) && $inv['hardware'] !== '' ? $inv['hardware'] : null;
                $sn = is_string($inv['serial'] ?? null) && $inv['serial'] !== '' ? $inv['serial'] : null;

                $deviceMap->forceFill([
                    'detected_os' => $os ?? $deviceMap->detected_os,
                    'detected_hardware' => $hw ?? $deviceMap->detected_hardware,
                    'detected_serial' => $sn ?? $deviceMap->detected_serial,
                ])->save();

                if ($os !== null) {
                    $deviceUpdates['os'] = $os;
                }
                if ($hw !== null) {
                    $deviceUpdates['hardware'] = $hw;
                }
                if ($sn !== null) {
                    $deviceUpdates['serial'] = $sn;
                }
            }

            // 2. ICMP ping RRD (`icmp-perf.rrd`) + device reachability status
            if (isset($sample['icmp']) && is_array($sample['icmp']) && array_key_exists('rtt_avg_ms', $sample['icmp'])) {
                $icmpStatus = (int) ($sample['icmp']['status'] ?? 1);
                $avg = (float) $sample['icmp']['rtt_avg_ms'];
                $min = (float) ($sample['icmp']['rtt_min_ms'] ?? $avg);
                $max = (float) ($sample['icmp']['rtt_max_ms'] ?? $avg);
                $xmt = (int) ($sample['icmp']['xmt'] ?? 2);
                $lossPct = (float) ($sample['icmp']['packet_loss_pct'] ?? 0.0);
                $rcv = isset($sample['icmp']['rcv'])
                    ? (int) $sample['icmp']['rcv']
                    : (int) round($xmt * max(0.0, min(100.0, 100.0 - $lossPct)) / 100.0);

                $rrdPath = $this->rrdReplay->resolveRrdPath($logicalHost, 'icmp-perf.rrd');
                $this->rrdReplay->ensureIcmpPerfRrd($rrdPath, $ts, $step, $step * 2);
                $res = $this->rrdReplay->replaySamples(
                    $rrdPath,
                    [['ts' => $ts, 'values' => [$avg, $xmt, $rcv, $min, $max]]],
                    RrdReplayService::ICMP_PERF_DS,
                );
                $applied += $res['applied'];

                if ($hasStatusColumn) {
                    $deviceUpdates['status'] = $icmpStatus > 0 ? 1 : 0;
                }
                if ($hasStatusReasonColumn) {
                    $deviceUpdates['status_reason'] = $icmpStatus > 0 ? '' : 'icmp';
                }
                if ($hasLastPingColumn) {
                    $deviceUpdates['last_ping'] = $this->formatDeviceTimestamp($ts, $appTimezone, $isMySql, 'last_ping');
                }
                if ($hasLastPingTimetakenColumn) {
                    $deviceUpdates['last_ping_timetaken'] = round(max(0.0, $avg), 2);
                }
            }

            // 3. System Uptime RRD (`uptime.rrd`)
            if (isset($sample['system']) && is_array($sample['system'])) {
                $sys = $sample['system'];
                if (isset($sys['uptime_ticks']) && is_numeric($sys['uptime_ticks']) && (int) $sys['uptime_ticks'] > 0) {
                    $uptimeSeconds = (int) floor(((int) $sys['uptime_ticks']) / 100);
                    $rrdPath = $this->rrdReplay->resolveRrdPath($logicalHost, 'uptime.rrd');
                    $this->rrdReplay->ensureUptimeRrd($rrdPath, $ts, $step, $step * 2);
                    $res = $this->rrdReplay->replaySamples(
                        $rrdPath,
                        [['ts' => $ts, 'values' => [$uptimeSeconds]]],
                        ['uptime'],
                    );
                    $applied += $res['applied'];
                    $deviceUpdates['uptime'] = $uptimeSeconds;
                }
            }

            // 4. Native LibreNMS 15-DS IF-MIB Port counters (`port-id{id}.rrd` via --template)
            if (isset($sample['ports']) && is_array($sample['ports'])) {
                foreach ($sample['ports'] as $port) {
                    if (! is_array($port) || ! isset($port['port_id'], $port['in_octets'], $port['out_octets'])) {
                        continue;
                    }

                    $portId = (int) $port['port_id'];
                    $template = ['INOCTETS', 'OUTOCTETS'];
                    $values = [(int) $port['in_octets'], (int) $port['out_octets']];

                    if (isset($port['in_errors'])) {
                        $template[] = 'INERRORS';
                        $values[] = (int) $port['in_errors'];
                    }
                    if (isset($port['out_errors'])) {
                        $template[] = 'OUTERRORS';
                        $values[] = (int) $port['out_errors'];
                    }
                    if (isset($port['in_ucast_pkts'])) {
                        $template[] = 'INUCASTPKTS';
                        $values[] = (int) $port['in_ucast_pkts'];
                    }
                    if (isset($port['out_ucast_pkts'])) {
                        $template[] = 'OUTUCASTPKTS';
                        $values[] = (int) $port['out_ucast_pkts'];
                    }

                    $rrdFile = sprintf('port-id%d.rrd', $portId);
                    $rrdPath = $this->rrdReplay->resolveRrdPath($logicalHost, $rrdFile);
                    $this->rrdReplay->ensurePortRrd($rrdPath, $ts, $step, $step * 2);
                    $res = $this->rrdReplay->replaySamples(
                        $rrdPath,
                        [['ts' => $ts, 'values' => $values]],
                        $template,
                    );
                    $applied += $res['applied'];

                    if ($hasPortsTable && $deviceId !== null) {
                        $inOctets = (int) $port['in_octets'];
                        $outOctets = (int) $port['out_octets'];
                        $portDbUpdates = [
                            'ifInOctets' => $inOctets,
                            'ifOutOctets' => $outOctets,
                            'poll_time' => $ts,
                        ];

                        if ($needsPortRateRead) {
                            $readCols = ['ifInOctets', 'ifOutOctets', 'poll_time'];
                            if ($hasPortInErrPrev || $hasPortInErrDelta || $hasPortInErrRate) {
                                $readCols[] = 'ifInErrors';
                            }
                            if ($hasPortOutErrPrev || $hasPortOutErrDelta || $hasPortOutErrRate) {
                                $readCols[] = 'ifOutErrors';
                            }
                            $existingPort = DB::table('ports')
                                ->where('port_id', $portId)
                                ->where('device_id', $deviceId)
                                ->first($readCols);

                            if ($existingPort !== null) {
                                $prevIn = (int) ($existingPort->ifInOctets ?? 0);
                                $prevOut = (int) ($existingPort->ifOutOctets ?? 0);
                                $prevPoll = (int) ($existingPort->poll_time ?? 0);
                                $period = ($prevPoll > 0 && $ts > $prevPoll) ? ($ts - $prevPoll) : 0;

                                if ($hasPortInPrev) {
                                    $portDbUpdates['ifInOctets_prev'] = $prevIn;
                                }
                                if ($hasPortOutPrev) {
                                    $portDbUpdates['ifOutOctets_prev'] = $prevOut;
                                }
                                if ($hasPortPollPrev && $prevPoll > 0) {
                                    $portDbUpdates['poll_prev'] = $prevPoll;
                                }
                                if ($period > 0) {
                                    $inDelta = $inOctets >= $prevIn ? ($inOctets - $prevIn) : 0;
                                    $outDelta = $outOctets >= $prevOut ? ($outOctets - $prevOut) : 0;
                                    if ($hasPortPollPeriod) {
                                        $portDbUpdates['poll_period'] = $period;
                                    }
                                    if ($hasPortInDelta) {
                                        $portDbUpdates['ifInOctets_delta'] = $inDelta;
                                    }
                                    if ($hasPortOutDelta) {
                                        $portDbUpdates['ifOutOctets_delta'] = $outDelta;
                                    }
                                    if ($hasPortInRate) {
                                        $portDbUpdates['ifInOctets_rate'] = (int) round($inDelta / $period);
                                    }
                                    if ($hasPortOutRate) {
                                        $portDbUpdates['ifOutOctets_rate'] = (int) round($outDelta / $period);
                                    }
                                }

                                if (isset($port['in_errors'])) {
                                    $inErr = (int) $port['in_errors'];
                                    $prevInErr = (int) ($existingPort->ifInErrors ?? 0);
                                    if ($hasPortInErrPrev) {
                                        $portDbUpdates['ifInErrors_prev'] = $prevInErr;
                                    }
                                    if ($period > 0) {
                                        $inErrDelta = $inErr >= $prevInErr ? ($inErr - $prevInErr) : 0;
                                        if ($hasPortInErrDelta) {
                                            $portDbUpdates['ifInErrors_delta'] = $inErrDelta;
                                        }
                                        if ($hasPortInErrRate) {
                                            $portDbUpdates['ifInErrors_rate'] = (int) round($inErrDelta / $period);
                                        }
                                    }
                                }

                                if (isset($port['out_errors'])) {
                                    $outErr = (int) $port['out_errors'];
                                    $prevOutErr = (int) ($existingPort->ifOutErrors ?? 0);
                                    if ($hasPortOutErrPrev) {
                                        $portDbUpdates['ifOutErrors_prev'] = $prevOutErr;
                                    }
                                    if ($period > 0) {
                                        $outErrDelta = $outErr >= $prevOutErr ? ($outErr - $prevOutErr) : 0;
                                        if ($hasPortOutErrDelta) {
                                            $portDbUpdates['ifOutErrors_delta'] = $outErrDelta;
                                        }
                                        if ($hasPortOutErrRate) {
                                            $portDbUpdates['ifOutErrors_rate'] = (int) round($outErrDelta / $period);
                                        }
                                    }
                                }
                            }
                        }

                        if (isset($port['oper_status'])) {
                            $portDbUpdates['ifOperStatus'] = (int) $port['oper_status'] === 1 ? 'up' : 'down';
                        }
                        if (isset($port['in_errors'])) {
                            $portDbUpdates['ifInErrors'] = (int) $port['in_errors'];
                        }
                        if (isset($port['out_errors'])) {
                            $portDbUpdates['ifOutErrors'] = (int) $port['out_errors'];
                        }
                        DB::table('ports')
                            ->where('port_id', $portId)
                            ->where('device_id', $deviceId)
                            ->update($portDbUpdates);
                    }
                }
            }

            // 5. Processors / CPU (`processor-{type}-{index}.rrd`)
            if (isset($sample['processors']) && is_array($sample['processors'])) {
                foreach ($sample['processors'] as $proc) {
                    if (! is_array($proc) || ! isset($proc['usage'])) {
                        continue;
                    }
                    $type = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($proc['type'] ?? 'hr')) ?: 'hr';
                    $index = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($proc['index'] ?? '0')) ?: '0';
                    $usage = round((float) $proc['usage'], 2);

                    $rrdPath = $this->rrdReplay->resolveRrdPath($logicalHost, "processor-{$type}-{$index}.rrd");
                    $this->rrdReplay->ensureProcessorRrd($rrdPath, $ts, $step, $step * 2);
                    $res = $this->rrdReplay->replaySamples(
                        $rrdPath,
                        [['ts' => $ts, 'values' => [$usage]]],
                        ['usage'],
                    );
                    $applied += $res['applied'];

                    if ($hasProcessorsTable && $deviceId !== null && isset($proc['processor_id'])) {
                        DB::table('processors')
                            ->where('processor_id', (int) $proc['processor_id'])
                            ->where('device_id', $deviceId)
                            ->update(['processor_usage' => $usage]);
                    }
                }
            }

            // 6. Mempools / RAM (`mempool-{type}-{class}-{index}.rrd`)
            if (isset($sample['mempools']) && is_array($sample['mempools'])) {
                foreach ($sample['mempools'] as $mem) {
                    if (! is_array($mem) || ! isset($mem['used'], $mem['free'])) {
                        continue;
                    }
                    $type = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($mem['type'] ?? 'hr')) ?: 'hr';
                    $class = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($mem['class'] ?? 'system')) ?: 'system';
                    $index = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($mem['index'] ?? '0')) ?: '0';
                    $used = max(0, (int) $mem['used']);
                    $free = max(0, (int) $mem['free']);

                    $rrdPath = $this->rrdReplay->resolveRrdPath($logicalHost, "mempool-{$type}-{$class}-{$index}.rrd");
                    $this->rrdReplay->ensureMempoolRrd($rrdPath, $ts, $step, $step * 2);
                    $res = $this->rrdReplay->replaySamples(
                        $rrdPath,
                        [['ts' => $ts, 'values' => [$used, $free]]],
                        ['used', 'free'],
                    );
                    $applied += $res['applied'];

                    if ($hasMempoolsTable && $deviceId !== null && isset($mem['mempool_id'])) {
                        $total = $used + $free;
                        $perc = $total > 0 ? (int) round(($used / $total) * 100) : 0;
                        DB::table('mempools')
                            ->where('mempool_id', (int) $mem['mempool_id'])
                            ->where('device_id', $deviceId)
                            ->update([
                                'mempool_used' => $used,
                                'mempool_free' => $free,
                                'mempool_total' => $total,
                                'mempool_perc' => $perc,
                            ]);
                    }
                }
            }

            // 7. Health Sensors (`sensor-{class}-{type}-{index}.rrd`)
            if (isset($sample['sensors']) && is_array($sample['sensors'])) {
                foreach ($sample['sensors'] as $sensor) {
                    if (! is_array($sensor) || ! isset($sensor['value'])) {
                        continue;
                    }
                    $class = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($sensor['class'] ?? 'temperature')) ?: 'temperature';
                    $type = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($sensor['type'] ?? 'generic')) ?: 'generic';
                    $index = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($sensor['index'] ?? (string) ($sensor['sensor_id'] ?? '0'))) ?: '0';
                    $value = (float) $sensor['value'];

                    $rrdPath = $this->rrdReplay->resolveRrdPath($logicalHost, "sensor-{$class}-{$type}-{$index}.rrd");
                    $this->rrdReplay->ensureSensorRrd($rrdPath, $ts, $step, $step * 2);
                    $res = $this->rrdReplay->replaySamples(
                        $rrdPath,
                        [['ts' => $ts, 'values' => [$value]]],
                        ['sensor'],
                    );
                    $applied += $res['applied'];

                    if ($hasSensorsTable && $deviceId !== null && isset($sensor['sensor_id'])) {
                        $sensorUpdates = ['sensor_current' => $value];
                        if ($hasSensorPrevColumn) {
                            $prevCurrent = DB::table('sensors')
                                ->where('sensor_id', (int) $sensor['sensor_id'])
                                ->where('device_id', $deviceId)
                                ->value('sensor_current');
                            if ($prevCurrent !== null && is_numeric($prevCurrent)) {
                                $sensorUpdates['sensor_prev'] = (float) $prevCurrent;
                            }
                        }
                        DB::table('sensors')
                            ->where('sensor_id', (int) $sensor['sensor_id'])
                            ->where('device_id', $deviceId)
                            ->update($sensorUpdates);
                    }
                }
            }

            // 8. BGP Peers (`bgp-{peer}.rrd` + native `bgpPeers` table)
            if (isset($sample['bgp_peers']) && is_array($sample['bgp_peers'])) {
                foreach ($sample['bgp_peers'] as $peer) {
                    if (! is_array($peer)) {
                        continue;
                    }
                    $peerId = is_string($peer['identifier'] ?? null) && trim($peer['identifier']) !== ''
                        ? trim($peer['identifier'])
                        : (is_string($peer['peer_ip'] ?? null) ? trim($peer['peer_ip']) : '');
                    if ($peerId === '') {
                        continue;
                    }

                    $safePeer = preg_replace('/[^A-Za-z0-9._-]/', '_', $peerId) ?: 'peer';
                    $outUpdates = max(0, (int) ($peer['out_updates'] ?? 0));
                    $inUpdates = max(0, (int) ($peer['in_updates'] ?? 0));
                    $outTotal = max(0, (int) ($peer['out_total_messages'] ?? 0));
                    $inTotal = max(0, (int) ($peer['in_total_messages'] ?? 0));
                    $established = max(0, (int) ($peer['established_time'] ?? 0));

                    $rrdPath = $this->rrdReplay->resolveRrdPath($logicalHost, "bgp-{$safePeer}.rrd");
                    $this->rrdReplay->ensureBgpRrd($rrdPath, $ts, $step, $step * 2);
                    $res = $this->rrdReplay->replaySamples(
                        $rrdPath,
                        [['ts' => $ts, 'values' => [$outUpdates, $inUpdates, $outTotal, $inTotal, $established]]],
                        RrdReplayService::BGP_DS,
                    );
                    $applied += $res['applied'];

                    if ($hasBgpPeersTable && $deviceId !== null) {
                        $bgpUpdates = [
                            'bgpPeerOutUpdates' => $outUpdates,
                            'bgpPeerInUpdates' => $inUpdates,
                            'bgpPeerOutTotalMessages' => $outTotal,
                            'bgpPeerInTotalMessages' => $inTotal,
                            'bgpPeerFsmEstablishedTime' => $established,
                        ];
                        if (is_string($peer['state'] ?? null) && $peer['state'] !== '') {
                            $bgpUpdates['bgpPeerState'] = substr($peer['state'], 0, 32);
                        }
                        if (is_string($peer['admin_status'] ?? null) && $peer['admin_status'] !== '') {
                            $bgpUpdates['bgpPeerAdminStatus'] = substr($peer['admin_status'], 0, 32);
                        }
                        if (isset($peer['in_update_elapsed_time']) && is_numeric($peer['in_update_elapsed_time'])) {
                            $bgpUpdates['bgpPeerInUpdateElapsedTime'] = max(0, (int) $peer['in_update_elapsed_time']);
                        }

                        DB::table('bgpPeers')
                            ->where('device_id', $deviceId)
                            ->where('bgpPeerIdentifier', $peerId)
                            ->update($bgpUpdates);
                    }
                }
            }

            // 9. Sync native `devices.last_polled` & device state
            if ($hasDevicesTable && $deviceId !== null) {
                if (! array_key_exists('status', $deviceUpdates)) {
                    $hasSnmpPayload = (isset($sample['system']) && is_array($sample['system']) && $sample['system'] !== [])
                        || (isset($sample['inventory']) && is_array($sample['inventory']) && $sample['inventory'] !== [])
                        || (isset($sample['ports']) && is_array($sample['ports']) && $sample['ports'] !== [])
                        || (isset($sample['processors']) && is_array($sample['processors']) && $sample['processors'] !== [])
                        || (isset($sample['mempools']) && is_array($sample['mempools']) && $sample['mempools'] !== [])
                        || (isset($sample['sensors']) && is_array($sample['sensors']) && $sample['sensors'] !== [])
                        || (isset($sample['bgp_peers']) && is_array($sample['bgp_peers']) && $sample['bgp_peers'] !== []);

                    if ($hasSnmpPayload) {
                        if ($hasStatusColumn) {
                            $deviceUpdates['status'] = 1;
                        }
                        if ($hasStatusReasonColumn) {
                            $deviceUpdates['status_reason'] = '';
                        }
                    } elseif (array_key_exists('snmp_reachable', $sample) && $sample['snmp_reachable'] === false) {
                        if ($hasStatusColumn) {
                            $deviceUpdates['status'] = 0;
                        }
                        if ($hasStatusReasonColumn) {
                            $deviceUpdates['status_reason'] = 'snmp';
                        }
                    }
                }
                $lastPolledVal = $this->formatDeviceTimestamp($ts, $appTimezone, $isMySql, 'last_polled');
                if (! $isMySql && is_string($lastPolledVal) && $ts < (time() - 600)) {
                    $existingLastPolled = DB::table('devices')->where('device_id', $deviceId)->value('last_polled');
                    if (! is_string($existingLastPolled) || $existingLastPolled === '' || $lastPolledVal >= $existingLastPolled) {
                        $deviceUpdates['last_polled'] = $lastPolledVal;
                    }
                } else {
                    $deviceUpdates['last_polled'] = $lastPolledVal;
                }
                if ($hasLastPollAttemptedColumn) {
                    $deviceUpdates['last_poll_attempted'] = $this->formatDeviceTimestamp($ts, $appTimezone, $isMySql, 'last_poll_attempted');
                }
                if ($hasLastPolledTimetakenColumn) {
                    $pollDuration = is_numeric($sample['poll_duration_sec'] ?? null)
                        ? max(0.01, (float) $sample['poll_duration_sec'])
                        : 0.5;
                    $deviceUpdates['last_polled_timetaken'] = round($pollDuration, 2);
                }
                DB::table('devices')->where('device_id', $deviceId)->update($deviceUpdates);
            }
        }

        return $applied;
    }

    /**
     * Format a Unix epoch timestamp into the database server's exact session timezone so
     * LibreNMS `NOW()` comparisons (e.g. `Checks.php` 15-minute unpolled check and
     * `poll-log.inc.php`) never suffer from PHP-FPM vs CLI vs MariaDB timezone drift.
     *
     * Historical replay samples (`$ts < time() - 600`) use `GREATEST(...)` on MySQL/MariaDB
     * so replaying buffered offline batches never moves `last_polled` backwards.
     */
    private function formatDeviceTimestamp(int $ts, string $appTimezone, bool $isMySql, ?string $monotonicColumn = null): mixed
    {
        if ($isMySql) {
            if ($monotonicColumn !== null && $ts < (time() - 600)) {
                return DB::raw(sprintf(
                    "GREATEST(COALESCE(`%s`, '1970-01-01 00:00:00'), FROM_UNIXTIME(%d))",
                    $monotonicColumn,
                    $ts,
                ));
            }

            return DB::raw(sprintf('FROM_UNIXTIME(%d)', $ts));
        }

        return Carbon::createFromTimestamp($ts, $appTimezone)->toDateTimeString();
    }
}
