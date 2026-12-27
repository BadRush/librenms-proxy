<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyIngestBatch;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use BadRush\Proxy\Services\AlertSuppressionService;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Services\RrdReplayService;
use BadRush\Proxy\Tests\TestCase;
use Illuminate\Support\Facades\DB;

final class ProxyApiTest extends TestCase
{
    public function test_full_proxy_lifecycle_heartbeat_manifest_signed_ingest_and_alert_suppression(): void
    {
        $plainToken = 'lnp_test_token_123456';
        $signingSecret = 'test_signing_secret_abcdef';

        $node = ProxyNode::query()->create([
            'proxy_uuid' => '99999999-8888-7777-6666-555555555555',
            'name' => 'Branch Jakarta Core',
            'site_code' => 'br-jkt',
            'tier' => 'full',
            'token_hash' => hash('sha256', $plainToken),
            'signing_secret' => $signingSecret,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'poll_interval_sec' => 300,
            'status' => 'pending',
        ]);

        ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'logical_hostname' => 'br-jkt-core01',
            'target_ip' => '10.10.1.1',
            'snmp_version' => 'v2c',
            'icmp_enabled' => true,
            'os_sn_probe_enabled' => true,
        ]);

        $authHeaders = [
            'Authorization' => 'Bearer '.$plainToken,
            'X-Proxy-Id' => $node->proxy_uuid,
        ];

        // 1. Heartbeat brings proxy online
        $hb = $this->postJson('/api/proxy/v1/heartbeat', [
            'agent_epoch' => time(),
            'queued_batches' => 0,
            'sqlite_bytes' => 16384,
            'agent_version' => '0.1.0',
        ], $authHeaders);

        $hb->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('clock_status', 'ok')
            ->assertJsonPath('last_acked_seq', 0);

        // 2. Manifest fetch + ETag 304 caching
        $manifest = $this->getJson('/api/proxy/v1/manifest', $authHeaders);
        $manifest->assertOk()->assertJsonPath('devices.0.logical_hostname', 'br-jkt-core01');
        $etag = (string) $manifest->headers->get('ETag');

        $this->getJson('/api/proxy/v1/manifest', array_merge($authHeaders, ['If-None-Match' => $etag]))
            ->assertStatus(304);

        // 3. Simulate WAN outage -> AlertSuppressionService marks proxy offline with single alert
        $node->refresh();
        $node->forceFill(['last_heartbeat_at' => now()->subMinutes(10)])->save();

        /** @var AlertSuppressionService $suppression */
        $suppression = $this->app->make(AlertSuppressionService::class);
        $marked = $suppression->sweepStaleProxies(180);
        self::assertCount(1, $marked);

        $node->refresh();
        self::assertSame('offline', $node->status);
        self::assertTrue($node->alerts_suppressed);
        self::assertSame(1, ProxyOfflineEvent::query()->where('event_type', 'proxy_unreachable')->count());

        // 4. WAN recovers -> heartbeat lifts suppression and logs recovery
        $this->postJson('/api/proxy/v1/heartbeat', [
            'agent_epoch' => time(),
            'queued_batches' => 3,
            'sqlite_bytes' => 65536,
            'agent_version' => '0.1.0',
        ], $authHeaders)->assertOk()->assertJsonPath('recovered', true);

        $node->refresh();
        self::assertFalse($node->alerts_suppressed);

        // 5. Replay 3 chronologically signed batches (including OS/SN inventory + offline device event)
        $verifier = new HmacChainVerifier;
        $prevHash = ProxyNode::GENESIS_HASH;
        $baseTs = (int) (floor(time() / 300) * 300) - 900;

        for ($seq = 1; $seq <= 3; $seq++) {
            $ts = $baseTs + (($seq - 1) * 300);
            $payloadArray = [
                'samples' => [[
                    'logical_hostname' => 'br-jkt-core01',
                    'ts' => $ts,
                    'icmp' => ['status' => 1, 'rtt_avg_ms' => 4.2 + $seq],
                    'ports' => [['port_id' => 10, 'in_octets' => $seq * 5_000_000, 'out_octets' => $seq * 2_000_000]],
                    'inventory' => ['os' => 'routeros', 'hardware' => 'CCR2116-12G-4S+', 'serial' => 'SN-JKT-0001'],
                ]],
                'events' => $seq === 2 ? [[
                    'event_type' => 'device_down_offline',
                    'severity' => 'critical',
                    'occurred_at' => $ts,
                    'message' => 'br-jkt-core01 brief power flap during WAN outage',
                ]] : [],
            ];

            $rawJson = json_encode($payloadArray, JSON_THROW_ON_ERROR);
            $payloadHash = $verifier->computePayloadHash($rawJson);
            $chainHash = $verifier->computeChainHash($node->proxy_uuid, $seq, $ts, $prevHash, $payloadHash);
            $sig = 'sha256='.$verifier->signChainHash($signingSecret, $chainHash);

            $resp = $this->postJson('/api/proxy/v1/ingest', [
                'seq' => $seq,
                'collected_at' => $ts,
                'prev_hash' => $prevHash,
                'chain_hash' => $chainHash,
                'payload_raw' => $rawJson,
            ], array_merge($authHeaders, [
                'X-Proxy-Timestamp' => (string) time(),
                'X-Proxy-Seq' => (string) $seq,
                'X-Proxy-Signature' => $sig,
            ]));

            $resp->assertOk()->assertJsonPath('status', 'applied')->assertJsonPath('acked_seq', $seq);
            $prevHash = $chainHash;
        }

        // Verify detected OS / SN persisted and offline event replayed
        $map = ProxyDeviceMap::query()->where('logical_hostname', 'br-jkt-core01')->firstOrFail();
        self::assertSame('routeros', $map->detected_os);
        self::assertSame('SN-JKT-0001', $map->detected_serial);
        self::assertSame(1, ProxyOfflineEvent::query()->where('event_type', 'device_down_offline')->count());

        // Verify RRD file actually received all 3 chronological points (native LibreNMS 26.x icmp-perf.rrd)
        /** @var RrdReplayService $rrd */
        $rrd = $this->app->make(RrdReplayService::class);
        $icmpPath = $rrd->resolveRrdPath('br-jkt-core01', 'icmp-perf.rrd');
        self::assertSame($baseTs + 600, $rrd->lastUpdate($icmpPath));

        // Verify signing_secret is encrypted at rest in the database (raw column != plaintext)
        $rawSecret = DB::table('proxy_nodes')
            ->where('id', $node->id)
            ->value('signing_secret');
        self::assertIsString($rawSecret);
        self::assertNotSame($signingSecret, $rawSecret);
    }

    public function test_enforces_cross_branch_tenant_isolation_and_seq_header_consistency(): void
    {
        $tokenA = 'lnp_branch_a_token';
        $secretA = 'secret_branch_a';

        $nodeA = ProxyNode::query()->create([
            'proxy_uuid' => '11111111-1111-1111-1111-111111111111',
            'name' => 'Branch A',
            'site_code' => 'br-a',
            'tier' => 'micro',
            'token_hash' => hash('sha256', $tokenA),
            'signing_secret' => $secretA,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'poll_interval_sec' => 300,
            'status' => 'online',
        ]);

        $nodeB = ProxyNode::query()->create([
            'proxy_uuid' => '22222222-2222-2222-2222-222222222222',
            'name' => 'Branch B',
            'site_code' => 'br-b',
            'tier' => 'micro',
            'token_hash' => hash('sha256', 'lnp_branch_b_token'),
            'signing_secret' => 'secret_branch_b',
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'poll_interval_sec' => 300,
            'status' => 'online',
        ]);

        $mapB = ProxyDeviceMap::query()->create([
            'proxy_node_id' => $nodeB->id,
            'logical_hostname' => 'br-b-rtr01',
            'target_ip' => '192.168.1.1',
        ]);

        $verifier = new HmacChainVerifier;
        $ts = (int) (floor(time() / 300) * 300) - 300;
        $rawJson = json_encode([
            'samples' => [[
                'logical_hostname' => 'br-b-rtr01', // belongs to Branch B, NOT Branch A!
                'ts' => $ts,
                'icmp' => ['status' => 1, 'rtt_avg_ms' => 1.5],
                'inventory' => ['os' => 'spoofed-os', 'serial' => 'SPOOFED'],
            ]],
            'events' => [[
                'device_map_id' => $mapB->id, // belongs to Branch B, must NOT link!
                'event_type' => 'device_down_offline',
                'severity' => 'bogus_level',
                'occurred_at' => $ts,
                'message' => 'attempted cross-branch event linkage',
            ]],
        ], JSON_THROW_ON_ERROR);

        $pHash = $verifier->computePayloadHash($rawJson);
        $cHash = $verifier->computeChainHash($nodeA->proxy_uuid, 1, $ts, ProxyNode::GENESIS_HASH, $pHash);
        $sig = 'sha256='.$verifier->signChainHash($secretA, $cHash);

        $headers = [
            'Authorization' => 'Bearer '.$tokenA,
            'X-Proxy-Id' => $nodeA->proxy_uuid,
            'X-Proxy-Timestamp' => (string) time(),
            'X-Proxy-Signature' => $sig,
        ];

        // 0. Heartbeat rejects negative counters & overly long agent_version with 422 (no MariaDB 500)
        $this->postJson('/api/proxy/v1/heartbeat', [
            'agent_epoch' => time(),
            'queued_batches' => -5,
            'sqlite_bytes' => -100,
            'agent_version' => str_repeat('x', 64),
        ], $headers)->assertStatus(422);

        // 1. Mismatched X-Proxy-Seq header must be rejected with 422
        $this->postJson('/api/proxy/v1/ingest', [
            'seq' => 1,
            'collected_at' => $ts,
            'prev_hash' => ProxyNode::GENESIS_HASH,
            'chain_hash' => $cHash,
            'payload_raw' => $rawJson,
        ], array_merge($headers, ['X-Proxy-Seq' => '99']))
            ->assertStatus(422)
            ->assertJsonPath('error', 'seq_header_mismatch');

        // 2. Valid seq header, but foreign logical_hostname must NOT write Branch B's RRD or inventory
        //    and foreign device_map_id on replayed event must be stripped to null + severity normalized
        $this->postJson('/api/proxy/v1/ingest', [
            'seq' => 1,
            'collected_at' => $ts,
            'prev_hash' => ProxyNode::GENESIS_HASH,
            'chain_hash' => $cHash,
            'payload_raw' => $rawJson,
        ], array_merge($headers, ['X-Proxy-Seq' => '1']))
            ->assertOk()
            ->assertJsonPath('applied_rrd_updates', 0)
            ->assertJsonPath('applied_events', 1);

        $mapB->refresh();
        self::assertNull($mapB->detected_os);
        self::assertNull($mapB->detected_serial);

        $replayed = ProxyOfflineEvent::query()
            ->where('proxy_node_id', $nodeA->id)
            ->where('event_type', 'device_down_offline')
            ->firstOrFail();
        self::assertNull($replayed->proxy_device_map_id);
        self::assertSame('warning', $replayed->severity);
    }

    public function test_reset_chain_allows_reingesting_seq_1_in_new_generation_without_duplicate_key_error(): void
    {
        $plainToken = 'lnp_resync_test_token';
        $signingSecret = 'resync_signing_secret_12345';

        $node = ProxyNode::query()->create([
            'proxy_uuid' => '77777777-6666-5555-4444-333333333333',
            'name' => 'Branch Surabaya',
            'site_code' => 'br-sby-resync',
            'tier' => 'micro',
            'token_hash' => hash('sha256', $plainToken),
            'signing_secret' => $signingSecret,
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'poll_interval_sec' => 300,
            'status' => 'online',
        ]);

        ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'logical_hostname' => 'br-sby-edge01',
            'target_ip' => '10.20.1.1',
        ]);

        $verifier = new HmacChainVerifier;
        $baseTs = (int) (floor(time() / 300) * 300) - 900;
        $authHeaders = [
            'Authorization' => 'Bearer '.$plainToken,
            'X-Proxy-Id' => $node->proxy_uuid,
        ];

        $sendBatch = function (int $chainGen, int $seq, int $ts, string $prevHash) use ($node, $signingSecret, $verifier, $authHeaders): string {
            $rawJson = json_encode([
                'samples' => [[
                    'logical_hostname' => 'br-sby-edge01',
                    'ts' => $ts,
                    'icmp' => ['status' => 1, 'rtt_avg_ms' => 5.0 + $seq],
                ]],
                'events' => [],
            ], JSON_THROW_ON_ERROR);

            $payloadHash = $verifier->computePayloadHash($rawJson);
            $chainHash = $verifier->computeChainHash($node->proxy_uuid, $seq, $ts, $prevHash, $payloadHash);
            $sig = 'sha256='.$verifier->signChainHash($signingSecret, $chainHash);

            $this->postJson('/api/proxy/v1/ingest', [
                'seq' => $seq,
                'chain_generation' => $chainGen,
                'collected_at' => $ts,
                'prev_hash' => $prevHash,
                'chain_hash' => $chainHash,
                'payload_raw' => $rawJson,
            ], array_merge($authHeaders, [
                'X-Proxy-Timestamp' => (string) time(),
                'X-Proxy-Seq' => (string) $seq,
                'X-Proxy-Chain-Gen' => (string) $chainGen,
                'X-Proxy-Signature' => $sig,
            ]))
                ->assertOk()
                ->assertJsonPath('status', 'applied')
                ->assertJsonPath('acked_seq', $seq)
                ->assertJsonPath('chain_generation', $chainGen);

            return $chainHash;
        };

        // Generation 1: ingest seq 1 and seq 2
        $hash1 = $sendBatch(1, 1, $baseTs, ProxyNode::GENESIS_HASH);
        $sendBatch(1, 2, $baseTs + 300, $hash1);

        // Simulate Central Re-sync (bumps chain_generation to 2 and resets seq/hash anchor)
        $node->refresh();
        self::assertSame(2, $node->last_acked_seq);
        $node->forceFill([
            'chain_generation' => 2,
            'last_acked_seq' => 0,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
        ])->save();

        // Generation 2: agent starts fresh from seq=1 — must succeed without duplicate key HTTP 500
        $sendBatch(2, 1, $baseTs + 600, ProxyNode::GENESIS_HASH);

        // Both generation 1 and generation 2 audit batches must coexist intact
        self::assertSame(3, ProxyIngestBatch::query()->where('proxy_node_id', $node->id)->count());
        self::assertSame(2, ProxyIngestBatch::query()->where('proxy_node_id', $node->id)->where('chain_generation', 1)->count());
        self::assertSame(1, ProxyIngestBatch::query()->where('proxy_node_id', $node->id)->where('chain_generation', 2)->where('seq', 1)->count());
    }
}
