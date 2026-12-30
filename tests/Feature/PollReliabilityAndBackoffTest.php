<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyDiscoveryJob;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use BadRush\Proxy\Services\ReverseSnmpRelayService;
use BadRush\Proxy\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class PollReliabilityAndBackoffTest extends TestCase
{
    public function test_discovery_exponential_failure_backoff_and_manual_force_bypass(): void
    {
        $node = $this->createProxy('Jakarta Cyber', 'jkt-cyber-1', 'tok-jkt-1');
        $map = ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'logical_hostname' => 'jkt-acl-blocked',
            'target_ip' => '175.176.164.210',
            'snmp_version' => 'v2c',
            'snmp_port' => 161,
            'enabled' => true,
        ]);

        /** @var ReverseSnmpRelayService $relay */
        $relay = app(ReverseSnmpRelayService::class);

        $this->assertSame(0, $relay->calculateFailureBackoffMinutes(0));
        $this->assertSame(15, $relay->calculateFailureBackoffMinutes(1));
        $this->assertSame(30, $relay->calculateFailureBackoffMinutes(2));
        $this->assertSame(60, $relay->calculateFailureBackoffMinutes(3));
        $this->assertSame(360, $relay->calculateFailureBackoffMinutes(4));
        $this->assertSame(360, $relay->calculateFailureBackoffMinutes(9));

        $now = Carbon::parse('2026-12-30 10:00:00');
        Carbon::setTestNow($now);

        try {
            // 1st failure 5m ago -> inside 15m backoff -> scheduled enqueue skipped
            $this->createDiscoveryJob($node, $map, ProxyDiscoveryJob::STATUS_FAILED, $now->copy()->subMinutes(5));
            $this->assertSame(1, $relay->consecutiveFailureCount($map));
            $this->assertTrue($relay->isInFailureBackoff($map, $now));
            $this->assertSame(0, $relay->enqueueStaleDevices($node));

            // 2nd failure 20m ago -> inside 30m backoff -> still skipped
            $this->createDiscoveryJob($node, $map, ProxyDiscoveryJob::STATUS_FAILED, $now->copy()->subMinutes(20));
            $this->assertSame(2, $relay->consecutiveFailureCount($map));
            $this->assertTrue($relay->isInFailureBackoff($map, $now));
            $this->assertSame(0, $relay->enqueueStaleDevices($node));

            // 3rd failure 45m ago -> inside 60m backoff -> still skipped
            $this->createDiscoveryJob($node, $map, ProxyDiscoveryJob::STATUS_FAILED, $now->copy()->subMinutes(45));
            $this->assertSame(3, $relay->consecutiveFailureCount($map));
            $this->assertTrue($relay->isInFailureBackoff($map, $now));
            $this->assertSame(0, $relay->enqueueStaleDevices($node));

            // 4th failure 2h ago -> inside 6h (360m) backoff -> still skipped
            $this->createDiscoveryJob($node, $map, ProxyDiscoveryJob::STATUS_FAILED, $now->copy()->subHours(2));
            $this->assertSame(4, $relay->consecutiveFailureCount($map));
            $this->assertTrue($relay->isInFailureBackoff($map, $now));
            $this->assertSame(0, $relay->enqueueStaleDevices($node));

            // Force / manual trigger always bypasses backoff
            $this->assertSame(1, $relay->enqueueStaleDevices($node, true));
            $this->assertDatabaseHas('proxy_discovery_jobs', [
                'proxy_device_map_id' => $map->id,
                'status' => ProxyDiscoveryJob::STATUS_QUEUED,
            ]);

            // Completed job resets consecutive failure count to 0
            ProxyDiscoveryJob::query()
                ->where('proxy_device_map_id', $map->id)
                ->where('status', ProxyDiscoveryJob::STATUS_QUEUED)
                ->update([
                    'status' => ProxyDiscoveryJob::STATUS_COMPLETED,
                    'completed_at' => $now,
                ]);
            $this->assertSame(0, $relay->consecutiveFailureCount($map));
            $this->assertFalse($relay->isInFailureBackoff($map, $now));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_heartbeat_records_cycle_telemetry_and_deduplicates_slow_poll_warning(): void
    {
        if (! Schema::hasTable('eventlog')) {
            Schema::create('eventlog', static function (Blueprint $table): void {
                $table->increments('event_id');
                $table->unsignedInteger('device_id')->default(0);
                $table->dateTime('datetime');
                $table->text('message');
                $table->string('type', 64)->nullable();
                $table->string('reference', 64)->nullable();
                $table->string('username', 128)->nullable();
                $table->tinyInteger('severity')->default(2);
            });
        }

        $node = $this->createProxy('Jakarta Cyber', 'jkt-cyber-1', 'tok-hb-1');

        // 1. Healthy cycle telemetry (poll_took=4.8s, cycle_delta=300s) -> stored, zero warnings
        $this->withHeaders([
            'Authorization' => 'Bearer tok-hb-1',
            'X-Proxy-Id' => $node->proxy_uuid,
        ])->postJson('/api/proxy/v1/heartbeat', [
            'agent_epoch' => time(),
            'queued_batches' => 0,
            'sqlite_bytes' => 4096,
            'agent_version' => '0.9.4',
            'last_poll_duration_ms' => 4800,
            'last_cycle_delta_sec' => 300,
        ])->assertOk();

        $node->refresh();
        $this->assertSame(4800, $node->last_poll_duration_ms);
        $this->assertSame(300, $node->last_cycle_delta_sec);
        $this->assertSame(0, ProxyOfflineEvent::query()->where('event_type', 'poll_cycle_slow')->count());

        // 2. Heartbeat-danger cycle (poll_took=145s, cycle_delta=580s) -> logs 1 warning + native eventlog
        $this->withHeaders([
            'Authorization' => 'Bearer tok-hb-1',
            'X-Proxy-Id' => $node->proxy_uuid,
        ])->postJson('/api/proxy/v1/heartbeat', [
            'agent_epoch' => time(),
            'queued_batches' => 1,
            'sqlite_bytes' => 8192,
            'agent_version' => '0.9.4',
            'last_poll_duration_ms' => 145000,
            'last_cycle_delta_sec' => 580,
        ])->assertOk();

        $node->refresh();
        $this->assertSame(145000, $node->last_poll_duration_ms);
        $this->assertSame(580, $node->last_cycle_delta_sec);
        $this->assertSame(1, ProxyOfflineEvent::query()->where('event_type', 'poll_cycle_slow')->count());
        $this->assertSame(1, DB::table('eventlog')->where('type', 'proxy')->where('severity', 4)->count());

        // 3. Subsequent heartbeat 30s later with same slow telemetry is deduplicated by 15m cooldown
        $this->withHeaders([
            'Authorization' => 'Bearer tok-hb-1',
            'X-Proxy-Id' => $node->proxy_uuid,
        ])->postJson('/api/proxy/v1/heartbeat', [
            'agent_epoch' => time(),
            'queued_batches' => 0,
            'sqlite_bytes' => 8192,
            'agent_version' => '0.9.4',
            'last_poll_duration_ms' => 145000,
            'last_cycle_delta_sec' => 580,
        ])->assertOk();

        $this->assertSame(1, ProxyOfflineEvent::query()->where('event_type', 'poll_cycle_slow')->count());
    }

    private function createProxy(string $name, string $siteCode, string $plainToken): ProxyNode
    {
        return ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => $name,
            'site_code' => $siteCode,
            'tier' => 'micro',
            'token_hash' => hash('sha256', $plainToken),
            'signing_secret' => 'test-signing-secret',
            'chain_generation' => 1,
            'last_acked_seq' => 0,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'manifest_version' => 1,
            'poll_interval_sec' => 300,
            'retention_days' => 14,
            'max_disk_mb' => 1024,
            'status' => 'online',
            'agent_version' => '0.9.4',
            'last_heartbeat_at' => now(),
        ]);
    }

    private function createDiscoveryJob(ProxyNode $node, ProxyDeviceMap $map, string $status, Carbon $completedAt): ProxyDiscoveryJob
    {
        return ProxyDiscoveryJob::query()->create([
            'proxy_node_id' => $node->id,
            'proxy_device_map_id' => $map->id,
            'status' => $status,
            'trigger_source' => 'scheduled',
            'requested_at' => $completedAt->copy()->subSeconds(10),
            'dispatched_at' => $completedAt->copy()->subSeconds(8),
            'completed_at' => $completedAt,
            'error_message' => $status === ProxyDiscoveryJob::STATUS_FAILED ? 'snmp system probe failed: request timeout' : null,
        ]);
    }
}
