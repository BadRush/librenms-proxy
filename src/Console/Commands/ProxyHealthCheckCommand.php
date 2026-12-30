<?php

declare(strict_types=1);

namespace BadRush\Proxy\Console\Commands;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyDiscoveryJob;
use BadRush\Proxy\Models\ProxyIngestBatch;
use BadRush\Proxy\Models\ProxyNode;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

final class ProxyHealthCheckCommand extends Command
{
    protected $signature = 'librenms-proxy:health {--json : Output health diagnostics as JSON}';

    protected $description = 'Inspect LibreNMS Proxy Central plugin health, RRD storage, proxy states, and drift alerts.';

    public function handle(): int
    {
        $tablesOk = Schema::hasTable('proxy_nodes')
            && Schema::hasTable('proxy_device_maps')
            && Schema::hasTable('proxy_ingest_batches')
            && Schema::hasTable('proxy_offline_events')
            && Schema::hasTable('proxy_discovery_jobs');

        $rrdDir = $this->resolveRrdDir();
        $rrdWritable = is_dir($rrdDir) && is_writable($rrdDir);

        $rrdBinary = (string) config('librenms-proxy.rrdtool_binary', 'rrdtool');
        $rrdCheck = new Process([$rrdBinary, '--version']);
        $rrdCheck->setTimeout(5);
        $rrdCheck->run();
        $rrdAvailable = $rrdCheck->isSuccessful();

        $warnDrift = (int) config('librenms-proxy.clock_skew_warn_seconds', 5);
        $proxiesTotal = $tablesOk ? ProxyNode::query()->count() : 0;
        $proxiesOnline = $tablesOk ? ProxyNode::query()->where('status', 'online')->count() : 0;
        $proxiesOffline = $tablesOk ? ProxyNode::query()->where('status', 'offline')->count() : 0;
        $devicesTotal = $tablesOk ? ProxyDeviceMap::query()->where('enabled', true)->count() : 0;
        $pendingCycles = $tablesOk ? (int) ProxyNode::query()->sum('queued_batches') : 0;
        $driftingProxies = $tablesOk
            ? ProxyNode::query()
                ->where(static function ($q) use ($warnDrift): void {
                    $q->where('last_clock_skew_sec', '>', $warnDrift)
                        ->orWhere('last_clock_skew_sec', '<', -$warnDrift);
                })
                ->count()
            : 0;
        $pollWarnMs = max(1000, (int) config('librenms-proxy.poll_duration_warn_ms', 120000));
        $deltaWarnSec = max(60, (int) config('librenms-proxy.cycle_delta_warn_seconds', 450));
        $slowPollProxies = ($tablesOk && Schema::hasColumn('proxy_nodes', 'last_poll_duration_ms'))
            ? ProxyNode::query()
                ->where(static function ($q) use ($pollWarnMs, $deltaWarnSec): void {
                    $q->where('last_poll_duration_ms', '>', $pollWarnMs)
                        ->orWhere('last_cycle_delta_sec', '>', $deltaWarnSec);
                })
                ->count()
            : 0;
        $queuedDiscoveries = $tablesOk
            ? ProxyDiscoveryJob::query()->whereIn('status', [ProxyDiscoveryJob::STATUS_QUEUED, ProxyDiscoveryJob::STATUS_DISPATCHED])->count()
            : 0;
        $queuedIngestBatches = $tablesOk
            ? ProxyIngestBatch::query()->where('status', ProxyIngestBatch::STATUS_QUEUED)->count()
            : 0;
        $failedIngestBatches = $tablesOk
            ? ProxyIngestBatch::query()->where('status', ProxyIngestBatch::STATUS_FAILED)->count()
            : 0;
        $recommendedAgentVersion = (string) config('librenms-proxy.recommended_agent_version', '0.5.0');
        $outdatedProxies = 0;
        if ($tablesOk) {
            /** @var Collection<int, ProxyNode> $versionedNodes */
            $versionedNodes = ProxyNode::query()
                ->whereNotNull('agent_version')
                ->where('agent_version', '!=', '')
                ->get(['id', 'agent_version']);
            $outdatedProxies = $versionedNodes
                ->filter(static fn (ProxyNode $n): bool => $n->isAgentOutdated($recommendedAgentVersion))
                ->count();
        }

        $healthy = $tablesOk && $rrdWritable && $rrdAvailable && $proxiesOffline === 0 && $failedIngestBatches === 0;

        $report = [
            'status' => $healthy ? 'healthy' : ($tablesOk && $rrdAvailable ? 'degraded' : 'unhealthy'),
            'tables_ready' => $tablesOk,
            'rrd_dir' => $rrdDir,
            'rrd_dir_writable' => $rrdWritable,
            'rrdtool_available' => $rrdAvailable,
            'ingest_mode' => (string) config('librenms-proxy.ingest_mode', 'sync'),
            'max_ingest_bytes' => (int) config('librenms-proxy.max_ingest_bytes', 8 * 1024 * 1024),
            'api_rate_limit_per_minute' => (int) config('librenms-proxy.api_rate_limit_per_minute', 120),
            'recommended_agent_version' => $recommendedAgentVersion,
            'proxies_total' => $proxiesTotal,
            'proxies_online' => $proxiesOnline,
            'proxies_offline' => $proxiesOffline,
            'outdated_proxies' => $outdatedProxies,
            'devices_enabled' => $devicesTotal,
            'pending_cycles' => $pendingCycles,
            'drifting_proxies' => $driftingProxies,
            'slow_poll_proxies' => $slowPollProxies,
            'queued_discovery_jobs' => $queuedDiscoveries,
            'queued_ingest_batches' => $queuedIngestBatches,
            'failed_ingest_batches' => $failedIngestBatches,
        ];

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $tablesOk && $rrdAvailable ? self::SUCCESS : self::FAILURE;
        }

        $this->info(sprintf('LibreNMS Proxy Health: %s', strtoupper($report['status'])));
        $this->table(
            ['Check', 'Value'],
            [
                ['Migrations / Tables', $tablesOk ? 'OK' : 'MISSING'],
                ['RRD Directory', sprintf('%s (%s)', $rrdDir, $rrdWritable ? 'writable' : 'NOT WRITABLE')],
                ['rrdtool Binary', $rrdAvailable ? 'OK' : 'MISSING'],
                ['Ingest Mode', $report['ingest_mode']],
                ['Proxies', sprintf('%d online / %d offline / %d total', $proxiesOnline, $proxiesOffline, $proxiesTotal)],
                ['Outdated Agents', sprintf('%d (recommended: v%s)', $outdatedProxies, $recommendedAgentVersion)],
                ['Enabled Devices', (string) $devicesTotal],
                ['Pending Sync Cycles', (string) $pendingCycles],
                ['Queued Outbox Batches', (string) $queuedIngestBatches],
                ['Failed Ingest Batches', (string) $failedIngestBatches],
                ['Time Drift Proxies', (string) $driftingProxies],
                ['Slow Poll Proxies', (string) $slowPollProxies],
                ['Active Discovery Jobs', (string) $queuedDiscoveries],
            ],
        );

        return $tablesOk && $rrdAvailable ? self::SUCCESS : self::FAILURE;
    }

    private function resolveRrdDir(): string
    {
        $configured = config('librenms-proxy.rrd_dir');
        if (is_string($configured) && trim($configured) !== '') {
            return $configured;
        }
        $nativeConfigClass = 'App\\Facades\\LibrenmsConfig';
        if (class_exists($nativeConfigClass)) {
            $detected = $nativeConfigClass::get('rrd_dir');
            if (is_string($detected) && trim($detected) !== '') {
                return $detected;
            }
        }

        return '/opt/librenms/rrd';
    }
}
