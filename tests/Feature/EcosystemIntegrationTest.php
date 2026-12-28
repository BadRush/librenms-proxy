<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Events\ProxyBatchSynced;
use BadRush\Proxy\Events\ProxyRecovered;
use BadRush\Proxy\Events\ProxyWentOffline;
use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyIngestBatch;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Services\AlertSuppressionService;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Services\ProxyEcosystemService;
use BadRush\Proxy\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class EcosystemIntegrationTest extends TestCase
{
    public function test_ecosystem_api_enforces_auth_supports_kiosk_token_and_never_leaks_secrets(): void
    {
        $this->createNativeOverlayTables();

        try {
            $kioskToken = 'eco_readonly_kiosk_token_987654321';
            config()->set('librenms-proxy.ecosystem_api_token', $kioskToken);

            $nodeOnline = ProxyNode::query()->create([
                'proxy_uuid' => (string) Str::uuid(),
                'name' => 'POP Surabaya',
                'site_code' => 'pop-sby',
                'poller_group_id' => 11,
                'tier' => 'full',
                'token_hash' => hash('sha256', 'super-secret-proxy-bearer'),
                'signing_secret' => 'super-secret-signing-key',
                'chain_generation' => 1,
                'last_chain_hash' => ProxyNode::GENESIS_HASH,
                'status' => 'online',
                'queued_batches' => 4,
                'agent_version' => '0.8.1',
                'last_heartbeat_at' => now(),
            ]);

            $nodeOffline = ProxyNode::query()->create([
                'proxy_uuid' => (string) Str::uuid(),
                'name' => 'POP Bandung',
                'site_code' => 'pop-bdg',
                'poller_group_id' => 12,
                'tier' => 'micro',
                'token_hash' => hash('sha256', 'secret-bdg-bearer'),
                'signing_secret' => 'secret-bdg-signing',
                'chain_generation' => 1,
                'last_chain_hash' => ProxyNode::GENESIS_HASH,
                'status' => 'offline',
                'alerts_suppressed' => true,
                'offline_since' => now()->subMinutes(15),
                'agent_version' => '0.6.0',
            ]);

            $devSbyCore = DB::table('devices')->insertGetId(['hostname' => 'sby-core01']);
            $devSbyDist = DB::table('devices')->insertGetId(['hostname' => 'sby-dist01']);
            $devBdgEdge = DB::table('devices')->insertGetId(['hostname' => 'bdg-edge01']);

            ProxyDeviceMap::query()->create([
                'proxy_node_id' => $nodeOnline->id,
                'device_id' => $devSbyCore,
                'logical_hostname' => 'sby-core01',
                'target_ip' => '10.10.0.1',
                'detected_os' => 'routeros',
                'snmp_profile' => ['credential_source' => 'custom', 'credentials' => ['community' => 'TopSecretSNMP!']],
            ]);
            ProxyDeviceMap::query()->create([
                'proxy_node_id' => $nodeOnline->id,
                'device_id' => $devSbyDist,
                'logical_hostname' => 'sby-dist01',
                'target_ip' => '10.10.0.2',
                'detected_os' => 'ios',
            ]);
            ProxyDeviceMap::query()->create([
                'proxy_node_id' => $nodeOffline->id,
                'device_id' => $devBdgEdge,
                'logical_hostname' => 'bdg-edge01',
                'target_ip' => '10.20.0.1',
                'detected_os' => 'vrp',
            ]);

            $portId = DB::table('ports')->insertGetId([
                'device_id' => $devSbyCore,
                'ifName' => 'sfp-sfpplus1',
            ]);
            DB::table('links')->insert([
                'local_port_id' => $portId,
                'local_device_id' => $devSbyCore,
                'active' => 1,
                'protocol' => 'lldp',
                'remote_hostname' => 'sby-dist01',
                'remote_device_id' => $devSbyDist,
                'remote_port' => 'Gi1/0/1',
                'remote_platform' => 'Cisco IOS',
                'remote_version' => '17.9',
            ]);
            DB::table('sensors')->insert([
                'device_id' => $devSbyCore,
                'sensor_class' => 'dbm',
                'sensor_type' => 'routeros',
                'sensor_index' => '1',
                'sensor_descr' => 'SFP1 Rx Power',
                'sensor_current' => -4.25,
            ]);
            DB::table('bgpPeers')->insert([
                'device_id' => $devSbyCore,
                'bgpPeerIdentifier' => '203.0.113.1',
                'bgpPeerRemoteAddr' => '203.0.113.1',
                'bgpPeerRemoteAs' => 64512,
                'bgpPeerState' => 'established',
                'bgpPeerFsmEstablishedTime' => 42000,
            ]);

            // 1. Unauthenticated request without kiosk token must be rejected with 401
            $this->getJson('/plugins/librenms-proxy/api/ecosystem/summary')->assertStatus(401);

            // Wrong kiosk token must also be rejected with 401
            $this->getJson('/plugins/librenms-proxy/api/ecosystem/summary', [
                'X-Ecosystem-Token' => 'wrong-token',
            ])->assertStatus(401);

            // 2. Valid Kiosk token returns summary with buffering & wan_down badges and ZERO leaked secrets
            $headers = ['X-Ecosystem-Token' => $kioskToken];
            $summaryResp = $this->getJson('/plugins/librenms-proxy/api/ecosystem/summary', $headers)
                ->assertOk()
                ->assertHeader('X-Proxy-Ecosystem-Version', '1')
                ->assertJsonPath('proxies_total', 2)
                ->assertJsonPath('proxies_online', 1)
                ->assertJsonPath('proxies_offline', 1)
                ->assertJsonPath('proxies_buffering', 1)
                ->assertJsonPath('devices_total', 3);

            $rawBody = (string) $summaryResp->getContent();
            self::assertStringNotContainsString('super-secret', $rawBody);
            self::assertStringNotContainsString('TopSecretSNMP!', $rawBody);

            // 3. Per-device overlay for weathermap-v2 (supports Bearer token auth too)
            $this->getJson("/plugins/librenms-proxy/api/ecosystem/devices/{$devSbyCore}", [
                'Authorization' => 'Bearer '.$kioskToken,
            ])
                ->assertOk()
                ->assertJsonPath('device.badge', 'buffering')
                ->assertJsonPath('device.optical_sensors_count', 1)
                ->assertJsonPath('device.bgp_peers_count', 1);

            $this->getJson("/plugins/librenms-proxy/api/ecosystem/devices/{$devBdgEdge}", $headers)
                ->assertOk()
                ->assertJsonPath('device.badge', 'wan_down')
                ->assertJsonPath('device.alerts_suppressed', true);

            $this->getJson('/plugins/librenms-proxy/api/ecosystem/devices/999999', $headers)->assertStatus(404);

            // 4. Topology endpoint for weathermap-v2 auto-link suggestions
            $this->getJson('/plugins/librenms-proxy/api/ecosystem/topology?site_code=pop-sby', $headers)
                ->assertOk()
                ->assertJsonPath('links.0.local_hostname', 'sby-core01')
                ->assertJsonPath('links.0.local_port_name', 'sfp-sfpplus1')
                ->assertJsonPath('links.0.remote_device_id', $devSbyDist)
                ->assertJsonPath('links.0.proxy_badge', 'buffering');

            // 5. Grapher endpoint for librenms-grapher quick-add optical dBm & BGP metrics
            $this->getJson('/plugins/librenms-proxy/api/ecosystem/grapher?site_code=pop-sby', $headers)
                ->assertOk()
                ->assertJsonPath('optical_sensors.0.rrd_file', 'sensor-dbm-routeros-1.rrd')
                ->assertJsonPath('optical_sensors.0.current_dbm', -4.25)
                ->assertJsonPath('bgp_peers.0.rrd_file', 'bgp-203.0.113.1.rrd')
                ->assertJsonPath('bgp_peers.0.remote_as', 64512);

            // 6. In-process PHP service alias resolves cleanly for zero-coupling sibling plugins
            self::assertTrue($this->app->bound('librenms-proxy.ecosystem'));
            /** @var ProxyEcosystemService $svc */
            $svc = $this->app->make('librenms-proxy.ecosystem');
            self::assertSame('wan_down', $svc->getDeviceStatus($devBdgEdge)['badge'] ?? null);
        } finally {
            $this->dropNativeOverlayTables();
        }
    }

    public function test_dispatches_laravel_domain_events_on_offline_recovery_and_batch_sync(): void
    {
        Event::fake([ProxyWentOffline::class, ProxyRecovered::class, ProxyBatchSynced::class]);

        $token = 'lnp_evt_tok';
        $secret = 'evt_signing_secret';
        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => 'Event Branch',
            'site_code' => 'br-evt',
            'tier' => 'micro',
            'token_hash' => hash('sha256', $token),
            'signing_secret' => $secret,
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'status' => 'online',
            'last_heartbeat_at' => now()->subMinutes(10),
        ]);

        ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'device_id' => 77,
            'logical_hostname' => 'br-evt-rtr01',
            'target_ip' => '10.99.0.1',
        ]);

        /** @var AlertSuppressionService $suppression */
        $suppression = $this->app->make(AlertSuppressionService::class);
        $suppression->sweepStaleProxies(180);

        Event::assertDispatched(ProxyWentOffline::class, static function (ProxyWentOffline $e) use ($node): bool {
            return $e->proxyNodeId === $node->id && $e->siteCode === 'br-evt' && $e->affectedDeviceIds === [77];
        });

        $node->refresh();
        $suppression->markRecoveredIfOffline($node);
        Event::assertDispatched(ProxyRecovered::class, static fn (ProxyRecovered $e): bool => $e->proxyNodeId === $node->id);

        // Sync batch ingest dispatches ProxyBatchSynced
        $verifier = new HmacChainVerifier;
        $ts = 1766678400;
        $rawJson = json_encode([
            'samples' => [[
                'logical_hostname' => 'br-evt-rtr01',
                'ts' => $ts,
                'icmp' => ['status' => 1, 'rtt_avg_ms' => 2.5],
            ]],
            'events' => [],
        ], JSON_THROW_ON_ERROR);
        $cHash = $verifier->computeChainHash($node->proxy_uuid, 1, $ts, ProxyNode::GENESIS_HASH, $verifier->computePayloadHash($rawJson));
        $sig = 'sha256='.$verifier->signChainHash($secret, $cHash);

        $this->postJson('/api/proxy/v1/ingest', [
            'seq' => 1,
            'chain_generation' => 1,
            'collected_at' => $ts,
            'prev_hash' => ProxyNode::GENESIS_HASH,
            'chain_hash' => $cHash,
            'payload_raw' => $rawJson,
        ], [
            'Authorization' => 'Bearer '.$token,
            'X-Proxy-Id' => $node->proxy_uuid,
            'X-Proxy-Timestamp' => (string) time(),
            'X-Proxy-Seq' => '1',
            'X-Proxy-Chain-Gen' => '1',
            'X-Proxy-Signature' => $sig,
        ])->assertOk();

        Event::assertDispatched(ProxyBatchSynced::class, static function (ProxyBatchSynced $e) use ($node): bool {
            return $e->proxyNodeId === $node->id && $e->seq === 1 && $e->appliedRrdUpdates >= 1;
        });
        self::assertSame(1, ProxyIngestBatch::query()->where('proxy_node_id', $node->id)->count());
    }

    private function createNativeOverlayTables(): void
    {
        Schema::create('devices', function (Blueprint $table): void {
            $table->increments('device_id');
            $table->string('hostname', 191);
        });
        Schema::create('ports', function (Blueprint $table): void {
            $table->increments('port_id');
            $table->unsignedInteger('device_id');
            $table->string('ifName', 128)->default('');
        });
        Schema::create('links', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('local_port_id')->nullable();
            $table->unsignedInteger('local_device_id');
            $table->boolean('active')->default(true);
            $table->string('protocol', 11)->nullable();
            $table->string('remote_hostname', 128);
            $table->unsignedInteger('remote_device_id')->default(0);
            $table->string('remote_port', 128);
            $table->string('remote_platform', 256)->nullable();
            $table->string('remote_version', 256)->default('');
        });
        Schema::create('sensors', function (Blueprint $table): void {
            $table->increments('sensor_id');
            $table->unsignedInteger('device_id');
            $table->string('sensor_class', 64);
            $table->string('sensor_type', 64);
            $table->string('sensor_index', 64);
            $table->string('sensor_descr', 255)->default('');
            $table->double('sensor_current')->default(0);
        });
        Schema::create('bgpPeers', function (Blueprint $table): void {
            $table->increments('bgpPeer_id');
            $table->unsignedInteger('device_id');
            $table->text('bgpPeerIdentifier');
            $table->text('bgpPeerRemoteAddr');
            $table->bigInteger('bgpPeerRemoteAs')->default(0);
            $table->text('bgpPeerState');
            $table->integer('bgpPeerFsmEstablishedTime')->default(0);
        });
    }

    private function dropNativeOverlayTables(): void
    {
        Schema::dropIfExists('bgpPeers');
        Schema::dropIfExists('sensors');
        Schema::dropIfExists('links');
        Schema::dropIfExists('ports');
        Schema::dropIfExists('devices');
    }
}
