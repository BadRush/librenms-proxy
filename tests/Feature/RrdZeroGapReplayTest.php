<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Services\RrdReplayService;
use BadRush\Proxy\Tests\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

final class RrdZeroGapReplayTest extends TestCase
{
    public function test_chronological_replay_after_two_hour_wan_outage_produces_zero_nan_gaps(): void
    {
        /** @var RrdReplayService $rrd */
        $rrd = $this->app->make(RrdReplayService::class);

        $step = 300;
        $t0 = 1766678400; // aligned to 300s boundary

        $icmpRrd = $rrd->resolveRrdPath('br-sby-rtr01', 'icmp-perf.rrd');
        $portRrd = $rrd->resolveRrdPath('br-sby-rtr01', 'port-id101.rrd');

        $rrd->ensureIcmpPerfRrd($icmpRrd, $t0, $step, $step * 2);
        $rrd->ensurePortRrd($portRrd, $t0, $step, $step * 2);

        // 1. Baseline poll while WAN is online (T0)
        $rrd->replaySamples($icmpRrd, [['ts' => $t0, 'values' => [12.4, 2, 2, 11.9, 12.9]]], RrdReplayService::ICMP_PERF_DS);
        $rrd->replaySamples($portRrd, [['ts' => $t0, 'values' => [1_000_000, 500_000]]], ['INOCTETS', 'OUTOCTETS']);

        // 2. Simulate 2-hour WAN outage (24 polls * 300s = 7200s) buffered locally on branch
        //    Notice: Central native poller does NOT touch these files during the outage.
        $bufferedIcmp = [];
        $bufferedPort = [];
        for ($i = 1; $i <= 24; $i++) {
            $ts = $t0 + ($i * $step);
            $avg = 10.0 + ($i % 5);
            $bufferedIcmp[] = ['ts' => $ts, 'values' => [$avg, 2, 2, $avg - 0.5, $avg + 0.5]];
            $bufferedPort[] = ['ts' => $ts, 'values' => [1_000_000 + ($i * 3_000_000), 500_000 + ($i * 1_500_000)]];
        }

        // 3. WAN recovers -> chronological replay applies all 24 historical points using --template
        $icmpRes = $rrd->replaySamples($icmpRrd, $bufferedIcmp, RrdReplayService::ICMP_PERF_DS);
        $portRes = $rrd->replaySamples($portRrd, $bufferedPort, ['INOCTETS', 'OUTOCTETS']);

        self::assertSame(24, $icmpRes['applied']);
        self::assertSame(0, $icmpRes['skipped']);
        self::assertSame(24, $portRes['applied']);

        // 4. Verify ZERO NaN gaps across the entire 2-hour outage window on native LibreNMS 26.x schemas!
        $icmpFetch = $rrd->fetchRange($icmpRrd, $t0 + $step, $t0 + (24 * $step), 'AVERAGE', RrdReplayService::ICMP_PERF_DS);
        $portFetch = $rrd->fetchRange($portRrd, $t0 + $step, $t0 + (24 * $step), 'AVERAGE', ['INOCTETS', 'OUTOCTETS']);

        self::assertSame(0, $icmpFetch['nan'], 'Native icmp-perf.rrd must have 0 NaN gaps after chronological replay');
        self::assertGreaterThanOrEqual(23, $icmpFetch['valid']);

        self::assertSame(0, $portFetch['nan'], 'Native 15-DS port-id*.rrd INOCTETS/OUTOCTETS must have 0 NaN gaps');
        self::assertGreaterThanOrEqual(23, $portFetch['valid']);

        // 5. Idempotency: re-sending an already applied batch skips all safely without error
        $dupRes = $rrd->replaySamples($icmpRrd, $bufferedIcmp, RrdReplayService::ICMP_PERF_DS);
        self::assertSame(0, $dupRes['applied']);
        self::assertSame(24, $dupRes['skipped']);

        // 6. Verify uptime, processor, mempool, and sensor native LibreNMS 26.x RRDs also achieve 0 NaN gaps
        $uptimeRrd = $rrd->resolveRrdPath('br-sby-rtr01', 'uptime.rrd');
        $cpuRrd = $rrd->resolveRrdPath('br-sby-rtr01', 'processor-hr-1.rrd');
        $memRrd = $rrd->resolveRrdPath('br-sby-rtr01', 'mempool-hr-system-0.rrd');
        $sensorRrd = $rrd->resolveRrdPath('br-sby-rtr01', 'sensor-temperature-mikrotik-1.rrd');

        $rrd->ensureUptimeRrd($uptimeRrd, $t0, $step, $step * 2);
        $rrd->ensureProcessorRrd($cpuRrd, $t0, $step, $step * 2);
        $rrd->ensureMempoolRrd($memRrd, $t0, $step, $step * 2);
        $rrd->ensureSensorRrd($sensorRrd, $t0, $step, $step * 2);

        $uptimeSamples = [];
        $cpuSamples = [];
        $memSamples = [];
        $sensorSamples = [];
        for ($i = 0; $i <= 6; $i++) {
            $ts = $t0 + ($i * $step);
            $uptimeSamples[] = ['ts' => $ts, 'values' => [86400 + ($i * $step)]];
            $cpuSamples[] = ['ts' => $ts, 'values' => [20.5 + $i]];
            $memSamples[] = ['ts' => $ts, 'values' => [512_000_000, 1_536_000_000]];
            $sensorSamples[] = ['ts' => $ts, 'values' => [42.0 + ($i * 0.5)]];
        }

        $rrd->replaySamples($uptimeRrd, $uptimeSamples, ['uptime']);
        $rrd->replaySamples($cpuRrd, $cpuSamples, ['usage']);
        $rrd->replaySamples($memRrd, $memSamples, ['used', 'free']);
        $rrd->replaySamples($sensorRrd, $sensorSamples, ['sensor']);

        self::assertSame(0, $rrd->fetchRange($uptimeRrd, $t0 + $step, $t0 + (6 * $step), 'AVERAGE', ['uptime'])['nan']);
        self::assertSame(0, $rrd->fetchRange($cpuRrd, $t0 + $step, $t0 + (6 * $step), 'AVERAGE', ['usage'])['nan']);
        self::assertSame(0, $rrd->fetchRange($memRrd, $t0 + $step, $t0 + (6 * $step), 'AVERAGE', ['used', 'free'])['nan']);
        self::assertSame(0, $rrd->fetchRange($sensorRrd, $t0 + $step, $t0 + (6 * $step), 'AVERAGE', ['sensor'])['nan']);
    }

    public function test_created_rrds_have_native_multi_tier_rras_and_unbounded_port_counter_max(): void
    {
        /** @var RrdReplayService $rrd */
        $rrd = $this->app->make(RrdReplayService::class);
        $t0 = 1766678400;

        $portRrd = $rrd->resolveRrdPath('br-core-400g', 'port-id400.rrd');
        $rrd->ensurePortRrd($portRrd, $t0, 300, 600);

        $infoProc = new Process(['rrdtool', 'info', $portRrd]);
        $infoProc->mustRun();
        $info = $infoProc->getOutput();

        // Port DS upper bound must be U (reported by rrdtool info as NaN) to support >100Gbps uplinks
        self::assertStringContainsString('ds[INOCTETS].max = NaN', $info);
        self::assertStringContainsString('ds[OUTOCTETS].max = NaN', $info);

        // Multi-tier native LibreNMS RRAs (5m/7d, 30m/30d, 2h/120d, 1d/4y across AVERAGE/MIN/MAX)
        self::assertStringContainsString('rra[0].cf = "AVERAGE"', $info);
        self::assertStringContainsString('rra[0].pdp_per_row = 1', $info);
        self::assertStringContainsString('rra[3].cf = "AVERAGE"', $info);
        self::assertStringContainsString('rra[3].pdp_per_row = 288', $info);
        self::assertStringContainsString('rra[3].rows = 1440', $info);
        self::assertStringContainsString('rra[4].cf = "MIN"', $info);
        self::assertStringContainsString('rra[8].cf = "MAX"', $info);
        self::assertStringContainsString('rra[11].cf = "MAX"', $info);
        self::assertStringContainsString('rra[11].pdp_per_row = 288', $info);

        // Custom rrd_rra config is honored while rejecting malformed/injected tokens
        config()->set('librenms-proxy.rrd_rra', 'RRA:AVERAGE:0.5:1:500 --bad-flag RRA:MAX:0.5:12:720');
        self::assertSame(
            ['RRA:AVERAGE:0.5:1:500', 'RRA:MAX:0.5:12:720'],
            $rrd->resolveRras(),
        );
    }

    public function test_resolve_rrd_path_blocks_path_traversal_and_hidden_segments(): void
    {
        /** @var RrdReplayService $rrd */
        $rrd = $this->app->make(RrdReplayService::class);

        $invalidInputs = [
            ['..', 'icmp-perf.rrd'],
            ['.', 'icmp-perf.rrd'],
            ['../escape', 'icmp-perf.rrd'],
            ['.hidden', 'icmp-perf.rrd'],
            ['a..b', 'icmp-perf.rrd'],
            ['branch/sub', 'icmp-perf.rrd'],
            ['branch\\sub', 'icmp-perf.rrd'],
            ['br-valid', '../escape.rrd'],
            ['br-valid', '.hidden.rrd'],
            ['br-valid', 'not-rrd.txt'],
        ];

        foreach ($invalidInputs as [$host, $file]) {
            try {
                $rrd->resolveRrdPath($host, $file);
                self::fail("Expected RuntimeException for host='{$host}', file='{$file}'");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
