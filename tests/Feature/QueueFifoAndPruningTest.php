<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Jobs\ApplyProxyBatchJob;
use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyDiscoveryJob;
use BadRush\Proxy\Models\ProxyIngestBatch;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Services\LibreNmsNativeSyncService;
use BadRush\Proxy\Services\ProxyQueueDrainService;
use BadRush\Proxy\Services\RrdReplayService;
use BadRush\Proxy\Tests\TestCase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

final class QueueFifoAndPruningTest extends TestCase
{
    public function test_queue_mode_persists_transactional_outbox_and_drains_strict_fifo_with_zero_nan_gaps(): void
    {
        Queue::fake();
        config()->set('librenms-proxy.ingest_mode', 'queue');
        config()->set('librenms-proxy.queue_drain_batch_limit', 3);

        $plainToken = 'lnp_fifo_queue_token';
        $signingSecret = 'fifo_queue_signing_secret_xyz';

        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => 'FIFO Branch',
            'site_code' => 'br-fifo',
            'tier' => 'full',
            'token_hash' => hash('sha256', $plainToken),
            'signing_secret' => $signingSecret,
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'poll_interval_sec' => 300,
            'status' => 'online',
        ]);

        ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'logical_hostname' => 'br-fifo-rtr01',
            'target_ip' => '10.50.1.1',
        ]);

        $verifier = new HmacChainVerifier;
        $baseTs = 1766678400; // aligned to 300s boundary
        $prevHash = ProxyNode::GENESIS_HASH;
        $headers = [
            'Authorization' => 'Bearer '.$plainToken,
            'X-Proxy-Id' => $node->proxy_uuid,
        ];

        for ($seq = 1; $seq <= 8; $seq++) {
            $ts = $baseTs + (($seq - 1) * 300);
            $rawJson = json_encode([
                'samples' => [[
                    'logical_hostname' => 'br-fifo-rtr01',
                    'ts' => $ts,
                    'icmp' => ['status' => 1, 'rtt_avg_ms' => 8.0 + $seq],
                    'ports' => [['port_id' => 77, 'in_octets' => $seq * 2_500_000, 'out_octets' => $seq * 1_200_000]],
                ]],
                'events' => [],
            ], JSON_THROW_ON_ERROR);

            $payloadHash = $verifier->computePayloadHash($rawJson);
            $chainHash = $verifier->computeChainHash($node->proxy_uuid, $seq, $ts, $prevHash, $payloadHash);
            $sig = 'sha256='.$verifier->signChainHash($signingSecret, $chainHash);

            $this->postJson('/api/proxy/v1/ingest', [
                'seq' => $seq,
                'chain_generation' => 1,
                'collected_at' => $ts,
                'prev_hash' => $prevHash,
                'chain_hash' => $chainHash,
                'payload_raw' => $rawJson,
            ], array_merge($headers, [
                'X-Proxy-Timestamp' => (string) time(),
                'X-Proxy-Seq' => (string) $seq,
                'X-Proxy-Chain-Gen' => '1',
                'X-Proxy-Signature' => $sig,
            ]))
                ->assertOk()
                ->assertJsonPath('status', 'queued')
                ->assertJsonPath('acked_seq', $seq);

            $prevHash = $chainHash;
        }

        // All 8 batches are safely stored in DB outbox with compressed payload; lightweight jobs dispatched
        Queue::assertPushed(ApplyProxyBatchJob::class, static function (ApplyProxyBatchJob $job) use ($node): bool {
            return $job->proxyNodeId === $node->id && $job->seq === null && $job->samples === [];
        });
        self::assertSame(8, ProxyIngestBatch::query()->where('status', ProxyIngestBatch::STATUS_QUEUED)->count());
        self::assertSame(8, ProxyIngestBatch::query()->whereNotNull('pending_payload')->count());

        // Health command accurately reports queued outbox batches
        $this->artisan('librenms-proxy:health', ['--json' => true])
            ->expectsOutputToContain('"queued_ingest_batches": 8')
            ->expectsOutputToContain('"failed_ingest_batches": 0')
            ->assertExitCode(0);

        // Pass 1 via ApplyProxyBatchJob drains strictly seq 1..3 (limit=3) and re-dispatches continuation
        Queue::fake();
        $job = new ApplyProxyBatchJob($node->id);
        $job->handle(
            $this->app->make(ProxyQueueDrainService::class),
            $this->app->make(LibreNmsNativeSyncService::class),
        );

        self::assertSame(3, ProxyIngestBatch::query()->where('status', ProxyIngestBatch::STATUS_APPLIED)->count());
        self::assertSame(5, ProxyIngestBatch::query()->where('status', ProxyIngestBatch::STATUS_QUEUED)->count());
        self::assertSame(
            [1, 2, 3],
            ProxyIngestBatch::query()
                ->where('status', ProxyIngestBatch::STATUS_APPLIED)
                ->orderBy('seq')
                ->pluck('seq')
                ->all(),
        );
        self::assertSame(
            0,
            ProxyIngestBatch::query()
                ->where('status', ProxyIngestBatch::STATUS_APPLIED)
                ->whereNotNull('pending_payload')
                ->count(),
        );
        Queue::assertPushed(ApplyProxyBatchJob::class, 1);

        // Simulate Redis flush & recover remaining 5 batches via ops CLI `librenms-proxy:drain-queue --sync`
        $this->artisan('librenms-proxy:drain-queue', ['--proxy' => 'br-fifo', '--sync' => true, '--limit' => 10])
            ->expectsOutputToContain('Drained 5 batch(es) synchronously (0 failed, 0 remaining).')
            ->assertExitCode(0);

        self::assertSame(8, ProxyIngestBatch::query()->where('status', ProxyIngestBatch::STATUS_APPLIED)->count());
        self::assertSame(0, ProxyIngestBatch::query()->where('status', ProxyIngestBatch::STATUS_QUEUED)->count());
        self::assertSame(0, ProxyIngestBatch::query()->whereNotNull('pending_payload')->count());

        // Verify strict chronological replay produced ZERO NaN gaps in native RRD files
        /** @var RrdReplayService $rrd */
        $rrd = $this->app->make(RrdReplayService::class);
        $icmpRrd = $rrd->resolveRrdPath('br-fifo-rtr01', 'icmp-perf.rrd');
        $portRrd = $rrd->resolveRrdPath('br-fifo-rtr01', 'port-id77.rrd');

        $icmpFetch = $rrd->fetchRange($icmpRrd, $baseTs + 300, $baseTs + (7 * 300), 'AVERAGE', RrdReplayService::ICMP_PERF_DS);
        $portFetch = $rrd->fetchRange($portRrd, $baseTs + 300, $baseTs + (7 * 300), 'AVERAGE', ['INOCTETS', 'OUTOCTETS']);

        self::assertSame(0, $icmpFetch['nan']);
        self::assertGreaterThanOrEqual(6, $icmpFetch['valid']);
        self::assertSame(0, $portFetch['nan']);
        self::assertGreaterThanOrEqual(6, $portFetch['valid']);
    }

    public function test_drainer_isolates_corrupt_payload_marks_failed_and_health_reports_degraded(): void
    {
        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => 'Corrupt Batch Branch',
            'site_code' => 'br-corrupt',
            'tier' => 'micro',
            'token_hash' => hash('sha256', 'lnp_corrupt_tok'),
            'signing_secret' => 'corrupt-secret',
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'status' => 'online',
        ]);

        ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'logical_hostname' => 'br-corrupt-rtr01',
            'target_ip' => '10.60.1.1',
        ]);

        /** @var ProxyQueueDrainService $drainer */
        $drainer = $this->app->make(ProxyQueueDrainService::class);
        $ts = 1766678400;

        // Seq 1 has corrupt compressed payload; seq 2 is valid
        $badBatch = ProxyIngestBatch::query()->create([
            'proxy_node_id' => $node->id,
            'chain_generation' => 1,
            'seq' => 1,
            'collected_at' => $ts,
            'prev_hash' => ProxyNode::GENESIS_HASH,
            'chain_hash' => str_repeat('a', 64),
            'payload_sha256' => str_repeat('b', 64),
            'pending_payload' => 'gzb64:!!!not-valid-base64!!!',
            'sample_count' => 1,
            'status' => ProxyIngestBatch::STATUS_QUEUED,
            'received_at' => now(),
        ]);

        $validJson = json_encode([
            'samples' => [[
                'logical_hostname' => 'br-corrupt-rtr01',
                'ts' => $ts + 300,
                'icmp' => ['status' => 1, 'rtt_avg_ms' => 3.5],
            ]],
            'events' => [],
        ], JSON_THROW_ON_ERROR);

        $goodBatch = ProxyIngestBatch::query()->create([
            'proxy_node_id' => $node->id,
            'chain_generation' => 1,
            'seq' => 2,
            'collected_at' => $ts + 300,
            'prev_hash' => str_repeat('a', 64),
            'chain_hash' => str_repeat('c', 64),
            'payload_sha256' => str_repeat('d', 64),
            'pending_payload' => $drainer->encodePendingPayload($validJson),
            'sample_count' => 1,
            'status' => ProxyIngestBatch::STATUS_QUEUED,
            'received_at' => now(),
        ]);

        $res = $drainer->drainForProxy($node, 10);
        self::assertSame(1, $res['failed']);
        self::assertSame(1, $res['processed']);
        self::assertSame(0, $res['remaining']);

        $badBatch->refresh();
        $goodBatch->refresh();
        self::assertSame(ProxyIngestBatch::STATUS_FAILED, $badBatch->status);
        self::assertNull($badBatch->pending_payload);
        self::assertNotNull($badBatch->error_message);
        self::assertSame(ProxyIngestBatch::STATUS_APPLIED, $goodBatch->status);
        self::assertNull($goodBatch->pending_payload);

        self::assertSame(1, ProxyOfflineEvent::query()->where('event_type', 'ingest_batch_failed')->count());

        // Health command must degrade status when any ingest batch is failed
        $this->artisan('librenms-proxy:health', ['--json' => true])
            ->expectsOutputToContain('"status": "degraded"')
            ->expectsOutputToContain('"failed_ingest_batches": 1')
            ->assertExitCode(0);
    }

    public function test_prune_history_deletes_old_terminal_records_while_protecting_queued_failed_and_latest_discovery(): void
    {
        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => 'Prune Branch',
            'site_code' => 'br-prune',
            'tier' => 'micro',
            'token_hash' => hash('sha256', 'lnp_prune_tok'),
            'signing_secret' => 'prune-secret',
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'status' => 'online',
        ]);

        $map = ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'logical_hostname' => 'br-prune-rtr01',
            'target_ip' => '10.70.1.1',
        ]);

        $oldDate = now()->subDays(45);
        $recentDate = now()->subDays(5);

        // Ingest batches: 2 old applied + 1 old rejected (prunable), 1 old queued + 1 old failed + 1 recent applied (protected)
        $batchSpecs = [
            [1, ProxyIngestBatch::STATUS_APPLIED, $oldDate],
            [2, ProxyIngestBatch::STATUS_APPLIED, $oldDate],
            [3, ProxyIngestBatch::STATUS_REJECTED, $oldDate],
            [4, ProxyIngestBatch::STATUS_QUEUED, $oldDate],
            [5, ProxyIngestBatch::STATUS_FAILED, $oldDate],
            [6, ProxyIngestBatch::STATUS_APPLIED, $recentDate],
        ];
        foreach ($batchSpecs as [$seq, $status, $receivedAt]) {
            ProxyIngestBatch::query()->create([
                'proxy_node_id' => $node->id,
                'chain_generation' => 1,
                'seq' => $seq,
                'collected_at' => $receivedAt->getTimestamp(),
                'prev_hash' => ProxyNode::GENESIS_HASH,
                'chain_hash' => str_repeat((string) $seq, 64),
                'payload_sha256' => str_repeat((string) $seq, 64),
                'sample_count' => 1,
                'status' => $status,
                'received_at' => $receivedAt,
            ]);
        }

        // Offline events: 2 old (>90d, prunable) + 1 recent (10d, protected)
        foreach ([now()->subDays(120), now()->subDays(95), now()->subDays(10)] as $idx => $when) {
            ProxyOfflineEvent::query()->create([
                'proxy_node_id' => $node->id,
                'event_type' => 'proxy_unreachable',
                'severity' => 'warning',
                'occurred_at' => $when->getTimestamp(),
                'message' => 'Event #'.$idx,
            ]);
        }

        // Discovery jobs: older completed (prunable), latest completed (PROTECTED even if >30d!), old failed (prunable), old queued (PROTECTED)
        $oldCompleted1 = ProxyDiscoveryJob::query()->create([
            'proxy_node_id' => $node->id,
            'proxy_device_map_id' => $map->id,
            'status' => ProxyDiscoveryJob::STATUS_COMPLETED,
            'trigger_source' => 'scheduled',
            'requested_at' => now()->subDays(60),
            'completed_at' => now()->subDays(60),
        ]);
        $latestCompleted = ProxyDiscoveryJob::query()->create([
            'proxy_node_id' => $node->id,
            'proxy_device_map_id' => $map->id,
            'status' => ProxyDiscoveryJob::STATUS_COMPLETED,
            'trigger_source' => 'scheduled',
            'requested_at' => now()->subDays(45),
            'completed_at' => now()->subDays(45),
        ]);
        $oldFailed = ProxyDiscoveryJob::query()->create([
            'proxy_node_id' => $node->id,
            'proxy_device_map_id' => $map->id,
            'status' => ProxyDiscoveryJob::STATUS_FAILED,
            'trigger_source' => 'manual',
            'requested_at' => now()->subDays(45),
            'completed_at' => now()->subDays(45),
        ]);
        $oldQueued = ProxyDiscoveryJob::query()->create([
            'proxy_node_id' => $node->id,
            'proxy_device_map_id' => $map->id,
            'status' => ProxyDiscoveryJob::STATUS_QUEUED,
            'trigger_source' => 'manual',
            'requested_at' => now()->subDays(45),
        ]);

        // 1. Dry-run reports exact prunable counts without deleting anything
        $this->artisan('librenms-proxy:prune-history', ['--dry-run' => true])
            ->expectsOutputToContain('[DRY-RUN] Would prune 3 ingest batch(es), 2 offline event(s), and 2 discovery job(s).')
            ->assertExitCode(0);
        self::assertSame(6, ProxyIngestBatch::query()->count());
        self::assertSame(3, ProxyOfflineEvent::query()->count());
        self::assertSame(4, ProxyDiscoveryJob::query()->count());

        // 2. Real prune deletes only eligible old terminal records
        $this->artisan('librenms-proxy:prune-history')
            ->expectsOutputToContain('Pruned 3 ingest batch(es), 2 offline event(s), and 2 discovery job(s).')
            ->assertExitCode(0);

        self::assertSame([4, 5, 6], ProxyIngestBatch::query()->orderBy('seq')->pluck('seq')->all());
        self::assertSame(1, ProxyOfflineEvent::query()->count());
        self::assertNull(ProxyDiscoveryJob::query()->find($oldCompleted1->id));
        self::assertNull(ProxyDiscoveryJob::query()->find($oldFailed->id));
        self::assertNotNull(ProxyDiscoveryJob::query()->find($latestCompleted->id));
        self::assertNotNull(ProxyDiscoveryJob::query()->find($oldQueued->id));
    }
}
