<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Services\RrdReplayService;
use BadRush\Proxy\Tests\TestCase;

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
    }
}
