<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Events\ProxyRecovered;
use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use BadRush\Proxy\Services\AlertSuppressionService;
use BadRush\Proxy\Services\BulkDeviceOnboardingService;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Services\LibreNmsNativeSyncService;
use BadRush\Proxy\Services\ManifestCompiler;
use BadRush\Proxy\Services\PollerGroupSyncService;
use BadRush\Proxy\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
            $table->timestamp('last_poll_attempted')->nullable();
            $table->double('last_polled_timetaken')->nullable();
            $table->timestamp('last_ping')->nullable();
            $table->double('last_ping_timetaken')->nullable();
            $table->boolean('disabled')->default(false);
        });

        Schema::create('ports', function (Blueprint $table): void {
            $table->increments('port_id');
            $table->unsignedInteger('device_id');
            $table->integer('ifIndex');
            $table->integer('deleted')->default(0);
            $table->integer('disabled')->default(0);
            $table->string('ifOperStatus')->nullable();
            $table->unsignedBigInteger('ifInOctets')->default(0);
            $table->unsignedBigInteger('ifInOctets_prev')->default(0);
            $table->unsignedBigInteger('ifInOctets_delta')->default(0);
            $table->unsignedBigInteger('ifInOctets_rate')->default(0);
            $table->unsignedBigInteger('ifOutOctets')->default(0);
            $table->unsignedBigInteger('ifOutOctets_prev')->default(0);
            $table->unsignedBigInteger('ifOutOctets_delta')->default(0);
            $table->unsignedBigInteger('ifOutOctets_rate')->default(0);
            $table->unsignedBigInteger('ifInErrors')->default(0);
            $table->unsignedBigInteger('ifInErrors_prev')->default(0);
            $table->unsignedBigInteger('ifInErrors_delta')->default(0);
            $table->unsignedBigInteger('ifInErrors_rate')->default(0);
            $table->unsignedBigInteger('ifOutErrors')->default(0);
            $table->unsignedBigInteger('ifOutErrors_prev')->default(0);
            $table->unsignedBigInteger('ifOutErrors_delta')->default(0);
            $table->unsignedBigInteger('ifOutErrors_rate')->default(0);
            $table->unsignedBigInteger('poll_time')->nullable();
            $table->unsignedBigInteger('poll_prev')->nullable();
            $table->unsignedBigInteger('poll_period')->nullable();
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
            $table->float('sensor_prev')->nullable();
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

    public function test_syncs_app_timezone_timestamps_port_rates_and_sensor_prev(): void
    {
        $this->createSimulatedLibreNmsTables();
        config()->set('app.timezone', 'Asia/Jakarta');

        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => 'WIB Edge Proxy',
            'site_code' => 'br-wib-01',
            'tier' => 'micro',
            'token_hash' => hash('sha256', 'tok-wib-1'),
            'signing_secret' => 'sec-wib-1',
            'status' => 'online',
        ]);

        $deviceId = DB::table('devices')->insertGetId([
            'hostname' => 'br-wib-rtr01',
            'status' => 1,
            'status_reason' => '',
            'poller_group' => 1,
        ]);

        $t1 = 1798389000; // 2026-12-27 16:30:00 UTC = 2026-12-27 23:30:00 WIB
        $t2 = $t1 + 300;  // 2026-12-27 16:35:00 UTC = 2026-12-27 23:35:00 WIB

        $portId = DB::table('ports')->insertGetId([
            'device_id' => $deviceId,
            'ifIndex' => 1,
            'ifInOctets' => 1000000,
            'ifOutOctets' => 2000000,
            'poll_time' => $t1,
        ]);

        $sensorId = DB::table('sensors')->insertGetId([
            'device_id' => $deviceId,
            'sensor_class' => 'temperature',
            'sensor_type' => 'routeros',
            'sensor_index' => '1',
            'sensor_oid' => '.1.3.6.1.4.1.14988.1.1.3.10.0',
            'sensor_current' => 42.5,
        ]);

        ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'device_id' => $deviceId,
            'logical_hostname' => 'br-wib-rtr01',
            'target_ip' => '198.51.100.20',
            'enabled' => true,
        ]);

        $sync = app(LibreNmsNativeSyncService::class);
        $sync->applyBatch($node, [[
            'logical_hostname' => 'br-wib-rtr01',
            'ts' => $t2,
            'icmp' => ['status' => 1, 'rtt_avg_ms' => 1.2],
            'ports' => [[
                'port_id' => $portId,
                'in_octets' => 1000000 + (300 * 12500),  // 12,500 B/s = 100 kbps
                'out_octets' => 2000000 + (300 * 25000), // 25,000 B/s = 200 kbps
                'oper_status' => 1,
            ]],
            'sensors' => [[
                'sensor_id' => $sensorId,
                'class' => 'temperature',
                'type' => 'routeros',
                'index' => '1',
                'value' => 44.0,
            ]],
        ]]);

        $device = DB::table('devices')->where('device_id', $deviceId)->first();
        self::assertNotNull($device);
        self::assertSame('2026-12-27 23:35:00', (string) $device->last_polled);
        self::assertSame('2026-12-27 23:35:00', (string) $device->last_poll_attempted);
        self::assertSame(0.5, (float) $device->last_polled_timetaken);
        self::assertSame('2026-12-27 23:35:00', (string) $device->last_ping);
        self::assertSame(1.2, (float) $device->last_ping_timetaken);

        $port = DB::table('ports')->where('port_id', $portId)->first();
        self::assertNotNull($port);
        self::assertSame(1000000, (int) $port->ifInOctets_prev);
        self::assertSame(2000000, (int) $port->ifOutOctets_prev);
        self::assertSame(3750000, (int) $port->ifInOctets_delta);
        self::assertSame(7500000, (int) $port->ifOutOctets_delta);
        self::assertSame(12500, (int) $port->ifInOctets_rate);
        self::assertSame(25000, (int) $port->ifOutOctets_rate);
        self::assertSame($t1, (int) $port->poll_prev);
        self::assertSame(300, (int) $port->poll_period);

        $sensor = DB::table('sensors')->where('sensor_id', $sensorId)->first();
        self::assertNotNull($sensor);
        self::assertSame(44.0, (float) $sensor->sensor_current);
        self::assertSame(42.5, (float) $sensor->sensor_prev);
    }

    public function test_heartbeat_reconciles_native_poller_group_changes_and_historical_replay_never_regresses_last_polled(): void
    {
        $this->createSimulatedLibreNmsTables();

        $token = 'lnp_reconcile_tok';
        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => 'Jakarta Edge',
            'site_code' => 'br-jkt',
            'tier' => 'full',
            'token_hash' => hash('sha256', $token),
            'signing_secret' => 'sec-jkt',
            'status' => 'online',
            'manifest_version' => 1,
        ]);

        /** @var PollerGroupSyncService $pgSync */
        $pgSync = $this->app->make(PollerGroupSyncService::class);
        $pgId = $pgSync->ensurePollerGroupForProxy($node);
        self::assertNotNull($pgId);

        // Simulate legacy dbUpdate() / direct SQL moving a device into the proxy's poller_group
        $deviceId = (int) DB::table('devices')->insertGetId([
            'hostname' => 'jkt-core-01',
            'overwrite_ip' => '10.30.0.1',
            'poller_group' => $pgId,
            'status' => 1,
            'disabled' => false,
        ]);

        self::assertSame(0, ProxyDeviceMap::query()->where('device_id', $deviceId)->count());

        // Heartbeat reconciles native poller_group immediately and bumps manifest_version
        $this->postJson('/api/proxy/v1/heartbeat', [
            'agent_epoch' => time(),
            'queued_batches' => 0,
            'sqlite_bytes' => 4096,
            'agent_version' => '0.8.0',
        ], [
            'Authorization' => 'Bearer '.$token,
            'X-Proxy-Id' => $node->proxy_uuid,
        ])->assertOk()->assertJsonPath('manifest_version', 2);

        self::assertDatabaseHas('proxy_device_maps', [
            'proxy_node_id' => $node->id,
            'device_id' => $deviceId,
            'logical_hostname' => 'jkt-core-01',
            'target_ip' => '10.30.0.1',
            'enabled' => 1,
        ]);

        // Live sample sets last_polled; older historical replay batch must NOT regress last_polled backwards
        $sync = app(LibreNmsNativeSyncService::class);
        $liveTs = time();
        $oldTs = $liveTs - 3600;

        $sync->applyBatch($node, [[
            'logical_hostname' => 'jkt-core-01',
            'ts' => $liveTs,
            'poll_duration_sec' => 1.75,
            'icmp' => ['status' => 1, 'rtt_avg_ms' => 3.4],
        ]]);
        $afterLive = (string) DB::table('devices')->where('device_id', $deviceId)->value('last_polled');
        self::assertNotSame('', $afterLive);
        self::assertSame(1.75, (float) DB::table('devices')->where('device_id', $deviceId)->value('last_polled_timetaken'));

        $sync->applyBatch($node, [[
            'logical_hostname' => 'jkt-core-01',
            'ts' => $oldTs,
            'icmp' => ['status' => 1, 'rtt_avg_ms' => 2.1],
        ]]);
        $afterReplay = (string) DB::table('devices')->where('device_id', $deviceId)->value('last_polled');
        self::assertSame($afterLive, $afterReplay);

        // Moving device back to Master (poller_group = 0) via raw SQL -> reconciled & detached
        DB::table('devices')->where('device_id', $deviceId)->update(['poller_group' => 0]);
        $reconciled = $pgSync->reconcileNativePollerGroups($node);
        self::assertSame(1, $reconciled['detached']);
        self::assertSame(0, ProxyDeviceMap::query()->where('device_id', $deviceId)->count());
    }

    public function test_core_production_audit_fixes_utc_alert_schedule_auto_native_devices_error_rates_snmp_down_and_ingest_recovery(): void
    {
        $this->createSimulatedLibreNmsTables();
        config()->set('app.timezone', 'Asia/Jakarta');

        $token = 'lnp_audit_tok';
        $secret = 'audit_secret';
        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => 'Makassar Branch',
            'site_code' => 'br-mks',
            'tier' => 'full',
            'token_hash' => hash('sha256', $token),
            'signing_secret' => $secret,
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'status' => 'online',
            'last_heartbeat_at' => Carbon::parse('2026-12-28 14:50:00', 'Asia/Jakarta'),
        ]);

        /** @var BulkDeviceOnboardingService $onboarding */
        $onboarding = $this->app->make(BulkDeviceOnboardingService::class);

        // #3 Auto-create native LibreNMS `devices` rows for CSV import & Subnet Scan enrollment
        $csvRes = $onboarding->importCsv($node, "logical_hostname,target_ip,snmp_version,snmp_port,community\nmks-core01,10.40.0.1,v2c,161,public\n");
        self::assertSame(1, $csvRes['created']);
        $csvMap = ProxyDeviceMap::query()->where('logical_hostname', 'mks-core01')->firstOrFail();
        self::assertNotNull($csvMap->device_id);
        self::assertDatabaseHas('devices', [
            'device_id' => $csvMap->device_id,
            'hostname' => 'mks-core01',
            'overwrite_ip' => '10.40.0.1',
            'status_reason' => '',
        ]);

        $scan = $onboarding->queueSubnetScan($node, '10.40.0.0/24', 'v2c', 161, ['community' => 'public']);
        $onboarding->applyScanResult($node, $scan, [
            'status' => 'ok',
            'candidates' => [[
                'ip' => '10.40.0.2',
                'sys_name' => 'sw01',
                'sys_descr' => 'RouterOS CRS326',
                'os' => 'routeros',
            ]],
        ]);
        $enrollRes = $onboarding->enrollCandidates($node, $scan->fresh(), ['10.40.0.2']);
        self::assertSame(1, $enrollRes['created']);
        $scanMap = ProxyDeviceMap::query()->where('target_ip', '10.40.0.2')->firstOrFail();
        self::assertNotNull($scanMap->device_id);
        self::assertDatabaseHas('devices', [
            'device_id' => $scanMap->device_id,
            'overwrite_ip' => '10.40.0.2',
            'os' => 'routeros',
        ]);

        // #4 Port error rates & deltas + #5 SNMP-only DOWN detection (`status=0, status_reason='snmp'`)
        $t1 = time() - 300;
        $t2 = time();
        $portId = DB::table('ports')->insertGetId([
            'device_id' => $csvMap->device_id,
            'ifIndex' => 1,
            'ifInOctets' => 1000,
            'ifOutOctets' => 2000,
            'ifInErrors' => 10,
            'ifOutErrors' => 20,
            'poll_time' => $t1,
        ]);

        /** @var LibreNmsNativeSyncService $sync */
        $sync = $this->app->make(LibreNmsNativeSyncService::class);
        $sync->applyBatch($node, [
            [
                'logical_hostname' => 'mks-core01',
                'ts' => $t2,
                'ports' => [[
                    'port_id' => $portId,
                    'in_octets' => 1000 + (300 * 100),
                    'out_octets' => 2000 + (300 * 200),
                    'in_errors' => 10 + 600,  // 2 err/sec
                    'out_errors' => 20 + 900, // 3 err/sec
                ]],
            ],
            [
                'logical_hostname' => $scanMap->logical_hostname,
                'ts' => $t2,
                'snmp_reachable' => false,
            ],
        ]);

        $portRow = DB::table('ports')->where('port_id', $portId)->first();
        self::assertNotNull($portRow);
        self::assertSame(10, (int) $portRow->ifInErrors_prev);
        self::assertSame(600, (int) $portRow->ifInErrors_delta);
        self::assertSame(2, (int) $portRow->ifInErrors_rate);
        self::assertSame(20, (int) $portRow->ifOutErrors_prev);
        self::assertSame(900, (int) $portRow->ifOutErrors_delta);
        self::assertSame(3, (int) $portRow->ifOutErrors_rate);

        $downDev = DB::table('devices')->where('device_id', $scanMap->device_id)->first();
        self::assertNotNull($downDev);
        self::assertSame(0, (int) $downDev->status);
        self::assertSame('snmp', (string) $downDev->status_reason);

        // #1 alert_schedule start/end written in strict UTC (matching LibreNMS 26.11 AlertSchedule::scopeIsActive)
        /** @var AlertSuppressionService $suppression */
        $suppression = $this->app->make(AlertSuppressionService::class);
        $wibNow = Carbon::parse('2026-12-28 15:00:00', 'Asia/Jakarta'); // 08:00:00 UTC
        $marked = $suppression->sweepStaleProxies(180, $wibNow);
        self::assertCount(1, $marked);

        $node->refresh();
        self::assertSame('offline', $node->status);
        self::assertTrue($node->alerts_suppressed);
        self::assertNotNull($node->active_alert_schedule_id);
        $sched = DB::table('alert_schedule')->where('schedule_id', $node->active_alert_schedule_id)->first();
        self::assertNotNull($sched);
        self::assertSame('2026-12-28 08:00:00', (string) $sched->start);

        // #9 POST /api/proxy/v1/ingest on an offline proxy immediately lifts suppression & dispatches ProxyRecovered
        Event::fake([ProxyRecovered::class]);
        $verifier = new HmacChainVerifier;
        $rawPayload = json_encode([
            'samples' => [[
                'logical_hostname' => 'mks-core01',
                'ts' => $t2,
                'icmp' => ['status' => 1, 'rtt_avg_ms' => 2.5],
            ]],
        ], JSON_THROW_ON_ERROR);
        $pHash = $verifier->computePayloadHash($rawPayload);
        $cHash = $verifier->computeChainHash($node->proxy_uuid, 1, $t2, ProxyNode::GENESIS_HASH, $pHash);
        $sig = 'sha256='.$verifier->signChainHash($secret, $cHash);

        $this->postJson('/api/proxy/v1/ingest', [
            'seq' => 1,
            'chain_generation' => 1,
            'collected_at' => $t2,
            'prev_hash' => ProxyNode::GENESIS_HASH,
            'chain_hash' => $cHash,
            'payload_raw' => $rawPayload,
        ], [
            'Authorization' => 'Bearer '.$token,
            'X-Proxy-Id' => $node->proxy_uuid,
            'X-Proxy-Timestamp' => (string) time(),
            'X-Proxy-Seq' => '1',
            'X-Proxy-Chain-Gen' => '1',
            'X-Proxy-Signature' => $sig,
        ])->assertOk();

        $node->refresh();
        self::assertSame('online', $node->status);
        self::assertFalse($node->alerts_suppressed);
        self::assertNull($node->active_alert_schedule_id);
        Event::assertDispatched(ProxyRecovered::class);
    }
}
