<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Services\LibreNmsNativeSyncService;
use BadRush\Proxy\Services\ManifestCompiler;
use BadRush\Proxy\Services\PollerGroupSyncService;
use BadRush\Proxy\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class NativeIntegrationTest extends TestCase
{
    private function createSimulatedLibreNmsTables(): void
    {
        Schema::create('poller_groups', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('group_name');
            $table->string('descr')->nullable();
        });

        Schema::create('devices', function (Blueprint $table): void {
            $table->increments('device_id');
            $table->string('hostname');
            $table->string('overwrite_ip')->nullable();
            $table->integer('poller_group')->default(0);
            $table->integer('status')->default(1);
            $table->string('status_reason')->default('');
            $table->unsignedBigInteger('uptime')->nullable();
            $table->string('os')->nullable();
            $table->string('hardware')->nullable();
            $table->string('serial')->nullable();
            $table->timestamp('last_polled')->nullable();
            $table->timestamp('last_ping')->nullable();
        });

        Schema::create('ports', function (Blueprint $table): void {
            $table->increments('port_id');
            $table->unsignedInteger('device_id');
            $table->integer('ifIndex');
            $table->integer('deleted')->default(0);
            $table->integer('disabled')->default(0);
            $table->string('ifOperStatus')->nullable();
            $table->unsignedBigInteger('ifInOctets')->default(0);
            $table->unsignedBigInteger('ifOutOctets')->default(0);
            $table->unsignedBigInteger('ifInErrors')->default(0);
            $table->unsignedBigInteger('ifOutErrors')->default(0);
            $table->unsignedBigInteger('poll_time')->nullable();
        });

        Schema::create('processors', function (Blueprint $table): void {
            $table->increments('processor_id');
            $table->unsignedInteger('device_id');
            $table->string('processor_type');
            $table->string('processor_index');
            $table->string('processor_oid');
            $table->integer('processor_precision')->default(1);
            $table->float('processor_usage')->default(0);
        });

        Schema::create('mempools', function (Blueprint $table): void {
            $table->increments('mempool_id');
            $table->unsignedInteger('device_id');
            $table->string('mempool_type');
            $table->string('mempool_class')->default('system');
            $table->string('mempool_index');
            $table->integer('mempool_precision')->default(1);
            $table->unsignedBigInteger('mempool_used')->default(0);
            $table->unsignedBigInteger('mempool_free')->default(0);
            $table->unsignedBigInteger('mempool_total')->default(0);
            $table->integer('mempool_perc')->default(0);
        });

        Schema::create('sensors', function (Blueprint $table): void {
            $table->increments('sensor_id');
            $table->unsignedInteger('device_id');
            $table->string('sensor_class');
            $table->string('sensor_type');
            $table->string('sensor_index');
            $table->string('sensor_oid');
            $table->float('sensor_divisor')->default(1);
            $table->float('sensor_multiplier')->default(1);
            $table->float('sensor_current')->default(0);
        });

        Schema::create('alert_schedule', function (Blueprint $table): void {
            $table->increments('schedule_id');
            $table->integer('recurring')->default(0);
            $table->dateTime('start');
            $table->dateTime('end');
            $table->string('title');
            $table->text('notes')->nullable();
            $table->integer('behavior')->default(1);
        });

        Schema::create('alert_schedulables', function (Blueprint $table): void {
            $table->unsignedInteger('schedule_id');
            $table->unsignedInteger('alert_schedulable_id');
            $table->string('alert_schedulable_type');
        });

        Schema::create('eventlog', function (Blueprint $table): void {
            $table->increments('event_id');
            $table->dateTime('datetime');
            $table->unsignedInteger('device_id')->default(0);
            $table->text('message');
            $table->string('type')->nullable();
            $table->string('reference')->nullable();
            $table->string('username')->nullable();
            $table->integer('severity')->default(1);
        });
    }

    public function test_one_proxy_per_poller_group_native_device_sync_and_alert_schedule_suppression(): void
    {
        $this->createSimulatedLibreNmsTables();

        $token = 'lnp_native_int_token';
        $secret = 'native_int_secret';

        $node = ProxyNode::query()->create([
            'proxy_uuid' => '77777777-1111-2222-3333-444444444444',
            'name' => 'Surabaya DC',
            'site_code' => 'br-sby',
            'tier' => 'full',
            'token_hash' => hash('sha256', $token),
            'signing_secret' => $secret,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'status' => 'online',
            'last_heartbeat_at' => now()->subMinutes(10),
        ]);

        /** @var PollerGroupSyncService $pgSync */
        $pgSync = $this->app->make(PollerGroupSyncService::class);
        $pgId = $pgSync->ensurePollerGroupForProxy($node);
        self::assertNotNull($pgId);
        self::assertDatabaseHas('poller_groups', [
            'id' => $pgId,
            'group_name' => 'Proxy: Surabaya DC (br-sby)',
        ]);

        // Simulate NOC adding a device in native `Devices -> Add Device` and choosing Proxy's Poller Group
        $deviceId = (int) DB::table('devices')->insertGetId([
            'hostname' => 'br-sby-rtr01',
            'overwrite_ip' => '192.168.1.1',
            'poller_group' => $pgId,
        ]);

        DB::table('ports')->insert([
            'port_id' => 501,
            'device_id' => $deviceId,
            'ifIndex' => 1,
        ]);
        DB::table('processors')->insert([
            'processor_id' => 701,
            'device_id' => $deviceId,
            'processor_type' => 'hr',
            'processor_index' => '1',
            'processor_oid' => '.1.3.6.1.2.1.25.3.3.1.2.1',
        ]);
        DB::table('sensors')->insert([
            'sensor_id' => 901,
            'device_id' => $deviceId,
            'sensor_class' => 'temperature',
            'sensor_type' => 'mikrotik',
            'sensor_index' => '1',
            'sensor_oid' => '.1.3.6.1.4.1.14988.1.1.3.10.0',
            'sensor_divisor' => 10,
            'sensor_multiplier' => 1,
        ]);

        $map = $pgSync->syncFromNativeDevice([
            'device_id' => $deviceId,
            'hostname' => 'br-sby-rtr01',
            'overwrite_ip' => '192.168.1.1',
            'poller_group' => $pgId,
            'snmpver' => 'v3',
            'authname' => 'noc-v3',
            'authalgo' => 'SHA256',
            'authpass' => 'auth-pass',
            'cryptoalgo' => 'AES',
            'cryptopass' => 'priv-pass',
        ]);

        self::assertInstanceOf(ProxyDeviceMap::class, $map);
        self::assertSame('192.168.1.1', $map->target_ip);
        self::assertSame('v3', $map->snmp_version);

        // ManifestCompiler auto-compiles native ports, processors, and sensors!
        $node->refresh();
        /** @var ManifestCompiler $compiler */
        $compiler = $this->app->make(ManifestCompiler::class);
        $manifest = $compiler->compile($node);
        self::assertCount(1, $manifest['devices']);
        self::assertSame(501, $manifest['devices'][0]['ports'][0]['port_id']);
        self::assertSame(701, $manifest['devices'][0]['processors'][0]['processor_id']);
        self::assertSame(901, $manifest['devices'][0]['sensors'][0]['sensor_id']);

        // Run artisan sweep command -> creates native alert_schedule + alert_schedulables + eventlog!
        $this->artisan('librenms-proxy:sweep-stale')->assertSuccessful();

        $node->refresh();
        self::assertSame('offline', $node->status);
        self::assertTrue($node->alerts_suppressed);
        self::assertNotNull($node->active_alert_schedule_id);
        self::assertDatabaseHas('alert_schedule', ['schedule_id' => $node->active_alert_schedule_id, 'behavior' => 1]);
        self::assertDatabaseHas('alert_schedulables', [
            'schedule_id' => $node->active_alert_schedule_id,
            'alert_schedulable_id' => $deviceId,
            'alert_schedulable_type' => 'device',
        ]);
        self::assertSame(1, DB::table('eventlog')->count());

        // Heartbeat recovers -> closes native alert_schedule
        $authHeaders = [
            'Authorization' => 'Bearer '.$token,
            'X-Proxy-Id' => $node->proxy_uuid,
        ];
        $this->postJson('/api/proxy/v1/heartbeat', [
            'agent_epoch' => time(),
            'queued_batches' => 1,
            'sqlite_bytes' => 32768,
            'agent_version' => '0.2.0',
        ], $authHeaders)->assertOk()->assertJsonPath('recovered', true);

        $node->refresh();
        self::assertNull($node->active_alert_schedule_id);
        self::assertFalse($node->alerts_suppressed);

        // Move device back to Master (poller_group = 0) -> automatically detaches from proxy
        self::assertNull($pgSync->syncFromNativeDevice([
            'device_id' => $deviceId,
            'hostname' => 'br-sby-rtr01',
            'poller_group' => 0,
        ]));
        self::assertSame(0, ProxyDeviceMap::query()->where('device_id', $deviceId)->count());
    }

    public function test_gzip_ingest_signed_discontinuity_recovery_and_chain_generation_enforcement(): void
    {
        $token = 'lnp_gzip_disc_token';
        $secret = 'gzip_disc_secret';

        $node = ProxyNode::query()->create([
            'proxy_uuid' => '88888888-1111-2222-3333-444444444444',
            'name' => 'Medan',
            'site_code' => 'br-mdn',
            'tier' => 'micro',
            'token_hash' => hash('sha256', $token),
            'signing_secret' => $secret,
            'chain_generation' => 2,
            'last_acked_seq' => 10,
            'last_chain_hash' => str_repeat('a', 64),
            'status' => 'online',
        ]);

        ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'logical_hostname' => 'br-mdn-rtr01',
            'target_ip' => '192.168.1.1',
        ]);

        $verifier = new HmacChainVerifier;
        $ts = (int) (floor(time() / 300) * 300) - 300;
        $rawPayload = json_encode([
            'samples' => [[
                'logical_hostname' => 'br-mdn-rtr01',
                'ts' => $ts,
                'icmp' => ['status' => 1, 'rtt_avg_ms' => 5.5],
            ]],
        ], JSON_THROW_ON_ERROR);

        // Simulate ring-buffer pruned seq 11..15 while offline > 14d; agent resumes at seq 16
        $seq = 16;
        $prevHash = str_repeat('b', 64);
        $pHash = $verifier->computePayloadHash($rawPayload);
        $cHash = $verifier->computeChainHash($node->proxy_uuid, $seq, $ts, $prevHash, $pHash);
        $sig = 'sha256='.$verifier->signChainHash($secret, $cHash);

        // 1. Stale chain_generation (1 vs expected 2) -> rejected with 409
        $staleBody = json_encode([
            'seq' => $seq,
            'chain_generation' => 1,
            'collected_at' => $ts,
            'prev_hash' => $prevHash,
            'chain_hash' => $cHash,
            'payload_raw' => $rawPayload,
            'discontinuity' => [
                'reason' => 'retention_pruned',
                'dropped_from_seq' => 11,
                'dropped_to_seq' => 15,
                'dropped_count' => 5,
            ],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/proxy/v1/ingest', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_X_PROXY_ID' => $node->proxy_uuid,
            'HTTP_X_PROXY_TIMESTAMP' => (string) time(),
            'HTTP_X_PROXY_SEQ' => (string) $seq,
            'HTTP_X_PROXY_CHAIN_GEN' => '1',
            'HTTP_X_PROXY_SIGNATURE' => $sig,
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_CONTENT_ENCODING' => 'gzip',
            'HTTP_ACCEPT' => 'application/json',
        ], (string) gzencode($staleBody))
            ->assertStatus(409)
            ->assertJsonPath('error', 'chain_generation_mismatch');

        // 2. Valid chain_generation=2 + gzip body + signed retention discontinuity -> 200 OK & critical audit event
        $validBody = json_encode([
            'seq' => $seq,
            'chain_generation' => 2,
            'collected_at' => $ts,
            'prev_hash' => $prevHash,
            'chain_hash' => $cHash,
            'payload_raw' => $rawPayload,
            'discontinuity' => [
                'reason' => 'retention_pruned',
                'dropped_from_seq' => 11,
                'dropped_to_seq' => 15,
                'dropped_count' => 5,
            ],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/proxy/v1/ingest', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_X_PROXY_ID' => $node->proxy_uuid,
            'HTTP_X_PROXY_TIMESTAMP' => (string) time(),
            'HTTP_X_PROXY_SEQ' => (string) $seq,
            'HTTP_X_PROXY_CHAIN_GEN' => '2',
            'HTTP_X_PROXY_SIGNATURE' => $sig,
            'HTTP_CONTENT_TYPE' => 'application/json',
            'HTTP_CONTENT_ENCODING' => 'gzip',
            'HTTP_ACCEPT' => 'application/json',
        ], (string) gzencode($validBody))
            ->assertOk()
            ->assertJsonPath('acked_seq', 16)
            ->assertJsonPath('discontinuity_acknowledged', true);

        self::assertSame(1, ProxyOfflineEvent::query()->where('event_type', 'buffer_retention_pruned')->count());
    }

    public function test_snmp_only_sample_without_icmp_recovers_native_device_status(): void
    {
        $this->createSimulatedLibreNmsTables();

        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => 'Branch Edge Proxy',
            'site_code' => 'br-edge-01',
            'tier' => 'micro',
            'token_hash' => hash('sha256', 'tok-edge-1'),
            'signing_secret' => 'sec-edge-1',
            'status' => 'online',
        ]);

        $deviceId = DB::table('devices')->insertGetId([
            'hostname' => 'br-edge-rtr01',
            'status' => 0,
            'status_reason' => 'icmp',
            'poller_group' => 1,
        ]);

        ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'device_id' => $deviceId,
            'logical_hostname' => 'br-edge-rtr01',
            'target_ip' => '198.51.100.10',
            'enabled' => true,
        ]);

        $ts = (int) (floor(time() / 300) * 300) - 300;
        $sync = app(LibreNmsNativeSyncService::class);
        $res = $sync->applyBatch($node, [[
            'logical_hostname' => 'br-edge-rtr01',
            'ts' => $ts,
            'system' => ['uptime_ticks' => 174866400],
            'ports' => [[
                'port_id' => 2413,
                'in_octets' => 100000,
                'out_octets' => 200000,
            ]],
        ]]);

        self::assertGreaterThanOrEqual(2, $res['applied_rrd_updates']);

        $deviceRow = DB::table('devices')->where('device_id', $deviceId)->first();
        self::assertNotNull($deviceRow);
        self::assertSame(1, (int) $deviceRow->status);
        self::assertSame('', (string) $deviceRow->status_reason);
        self::assertSame(1748664, (int) $deviceRow->uptime);
    }
}
