<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyDiscoveryJob;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Services\ManifestCompiler;
use BadRush\Proxy\Services\PollerGroupSyncService;
use BadRush\Proxy\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class DiscoveryRelayTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('librenms-proxy.web_middleware', ['web']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createNativeLibreNmsDiscoveryTables();
    }

    public function test_outbound_discovery_poll_and_hmac_signed_result_populates_native_tables_and_manifest(): void
    {
        [$node, $token] = $this->createProxyNode('br-bdg', 'Bandung Core');

        $deviceId = (int) DB::table('devices')->insertGetId([
            'hostname' => 'br-bdg-rtr01',
            'sysName' => 'br-bdg-rtr01',
            'overwrite_ip' => '172.30.10.10',
            'poller_group' => $node->poller_group_id ?? 1,
            'status' => 1,
            'status_reason' => '',
        ]);

        // Attach LibreNMS 26.11 native SNMP v2c secret
        $secretId = (int) DB::table('secrets')->insertGetId([
            'description' => 'SNMP br-bdg-rtr01',
            'secret_type' => 'snmp-community',
            'data' => Crypt::encrypt(json_encode(['community' => 'ro-branch-2611'])),
        ]);
        DB::table('device_polling_methods')->insert([
            'device_id' => $deviceId,
            'method_type' => 'snmp',
            'enabled' => 1,
            'secret_id' => $secretId,
            'settings' => json_encode(['port' => 1161, 'version' => 'v2c']),
        ]);

        $map = ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'device_id' => $deviceId,
            'logical_hostname' => 'br-bdg-rtr01',
            'target_ip' => '172.30.10.10',
            'snmp_port' => 161,
            'snmp_version' => 'v2c',
            'icmp_enabled' => true,
            'enabled' => true,
        ]);

        $headers = [
            'Authorization' => 'Bearer '.$token,
            'X-Proxy-Id' => $node->proxy_uuid,
        ];

        // 1. No jobs queued -> 204 No Content
        $this->withHeaders($headers)
            ->postJson('/api/proxy/v1/discovery/poll')
            ->assertNoContent();

        // 2. Trigger discovery via UI route
        $this->post(route('librenms-proxy.devices.discover', $map))
            ->assertRedirect();

        // 3. Agent polls -> gets job with decrypted native LibreNMS 26.11 credentials + port 1161
        $pollResp = $this->withHeaders($headers)
            ->postJson('/api/proxy/v1/discovery/poll')
            ->assertOk()
            ->assertJsonPath('status', 'job_assigned')
            ->assertJsonPath('job.logical_hostname', 'br-bdg-rtr01')
            ->assertJsonPath('job.target_ip', '172.30.10.10')
            ->assertJsonPath('job.snmp_port', 1161)
            ->assertJsonPath('job.snmp_version', 'v2c')
            ->assertJsonPath('job.credentials.community', 'ro-branch-2611');

        $jobId = (int) $pollResp->json('job.job_id');
        $this->assertGreaterThan(0, $jobId);

        // 4. Submit HMAC-signed discovery result
        $resultBody = json_encode([
            'job_id' => $jobId,
            'status' => 'ok',
            'system' => [
                'sys_name' => 'br-bdg-rtr01.isp.local',
                'sys_descr' => 'RouterOS CCR2116-12G-4S+ 7.16',
                'sys_object_id' => '.1.3.6.1.4.1.14988.1',
                'os' => 'routeros',
                'hardware' => 'CCR2116-12G-4S+',
                'serial' => 'HDE0812A1B',
            ],
            'ports' => [
                [
                    'if_index' => 1,
                    'if_descr' => 'sfp-sfpplus1',
                    'if_name' => 'sfp-sfpplus1',
                    'if_alias' => 'UPLINK-CORE',
                    'if_type' => 'ethernetCsmacd',
                    'if_speed' => 10000000000,
                    'if_mtu' => 1500,
                    'oper_status' => 1,
                    'admin_status' => 1,
                    'phys_address' => '48:8f:5a:11:22:33',
                ],
                [
                    'if_index' => 2,
                    'if_descr' => 'ether1',
                    'if_name' => 'ether1',
                    'if_alias' => 'LAN-MGMT',
                    'if_speed' => 1000000000,
                    'oper_status' => 1,
                    'admin_status' => 1,
                ],
            ],
            'processors' => [
                [
                    'type' => 'hr',
                    'index' => '1',
                    'oid' => '.1.3.6.1.2.1.25.3.3.1.2.1',
                    'descr' => 'CPU 1',
                    'usage' => 24,
                    'precision' => 1,
                ],
            ],
            'mempools' => [
                [
                    'type' => 'hrstorage',
                    'class' => 'system',
                    'index' => '65536',
                    'descr' => 'main memory',
                    'precision' => 1024,
                    'total' => 16777216,
                    'used' => 4194304,
                    'free' => 12582912,
                ],
            ],
            'sensors' => [
                [
                    'class' => 'temperature',
                    'type' => 'routeros',
                    'index' => '1',
                    'oid' => '.1.3.6.1.4.1.14988.1.1.3.10.0',
                    'descr' => 'System Temperature',
                    'value' => 41.5,
                    'divisor' => 10,
                    'multiplier' => 1,
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $verifier = app(HmacChainVerifier::class);
        $sig = 'sha256='.$verifier->signChainHash($node->signing_secret, $verifier->computePayloadHash($resultBody));

        $this->call(
            'POST',
            '/api/proxy/v1/discovery/result',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'HTTP_X_PROXY_ID' => $node->proxy_uuid,
                'HTTP_X_PROXY_SIGNATURE' => $sig,
            ],
            $resultBody
        )
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('summary.ports', 2)
            ->assertJsonPath('summary.processors', 1)
            ->assertJsonPath('summary.mempools', 1)
            ->assertJsonPath('summary.sensors', 1);

        // Verify native LibreNMS tables populated
        $this->assertDatabaseHas('devices', [
            'device_id' => $deviceId,
            'os' => 'routeros',
            'hardware' => 'CCR2116-12G-4S+',
            'serial' => 'HDE0812A1B',
        ]);
        $this->assertDatabaseHas('ports', [
            'device_id' => $deviceId,
            'ifIndex' => 1,
            'ifName' => 'sfp-sfpplus1',
            'ifAlias' => 'UPLINK-CORE',
            'ifOperStatus' => 'up',
        ]);
        $this->assertDatabaseHas('processors', [
            'device_id' => $deviceId,
            'processor_index' => '1',
            'processor_usage' => 24,
        ]);
        $this->assertDatabaseHas('mempools', [
            'device_id' => $deviceId,
            'mempool_index' => '65536',
            'mempool_perc' => 25,
        ]);
        $this->assertDatabaseHas('sensors', [
            'device_id' => $deviceId,
            'sensor_class' => 'temperature',
            'sensor_index' => '1',
        ]);

        $map->refresh();
        $this->assertNotNull($map->last_discovered_at);
        $this->assertSame('routeros', $map->detected_os);

        // Verify compiled manifest now exposes all discovered entities + native credentials
        $node->refresh();
        $manifest = app(ManifestCompiler::class)->compile($node);
        $this->assertCount(2, $manifest['devices'][0]['ports']);
        $this->assertCount(1, $manifest['devices'][0]['processors']);
        $this->assertCount(1, $manifest['devices'][0]['mempools']);
        $this->assertCount(1, $manifest['devices'][0]['sensors']);
        $this->assertSame('ro-branch-2611', $manifest['devices'][0]['credentials']['community']);
    }

    public function test_discovery_result_rejects_bad_signature_and_cross_tenant_job(): void
    {
        [$nodeA, $tokenA] = $this->createProxyNode('br-a', 'Branch A');
        [$nodeB, $tokenB] = $this->createProxyNode('br-b', 'Branch B');

        $mapA = ProxyDeviceMap::query()->create([
            'proxy_node_id' => $nodeA->id,
            'logical_hostname' => 'br-a-rtr01',
            'target_ip' => '192.168.1.1',
            'enabled' => true,
        ]);

        $jobA = ProxyDiscoveryJob::query()->create([
            'proxy_node_id' => $nodeA->id,
            'proxy_device_map_id' => $mapA->id,
            'status' => ProxyDiscoveryJob::STATUS_DISPATCHED,
            'trigger_source' => 'manual',
            'dispatched_at' => now(),
        ]);

        $body = json_encode(['job_id' => $jobA->id, 'status' => 'ok'], JSON_THROW_ON_ERROR);

        // Bad HMAC signature -> 401
        $this->call(
            'POST',
            '/api/proxy/v1/discovery/result',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$tokenA,
                'HTTP_X_PROXY_ID' => $nodeA->proxy_uuid,
                'HTTP_X_PROXY_SIGNATURE' => 'sha256='.str_repeat('a', 64),
            ],
            $body
        )->assertStatus(401);

        // Valid signature for Branch B, trying to overwrite Branch A's job -> 404
        $verifier = app(HmacChainVerifier::class);
        $sigB = 'sha256='.$verifier->signChainHash($nodeB->signing_secret, $verifier->computePayloadHash($body));

        $this->call(
            'POST',
            '/api/proxy/v1/discovery/result',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$tokenB,
                'HTTP_X_PROXY_ID' => $nodeB->proxy_uuid,
                'HTTP_X_PROXY_SIGNATURE' => $sigB,
            ],
            $body
        )->assertStatus(404);
    }

    public function test_auto_discovery_on_new_device_snmpv3_native_secret_and_scheduled_command(): void
    {
        [$node] = $this->createProxyNode('br-sby', 'Surabaya');
        $pgSync = app(PollerGroupSyncService::class);
        $pgId = $pgSync->ensurePollerGroupForProxy($node);

        $deviceId = (int) DB::table('devices')->insertGetId([
            'hostname' => 'br-sby-sw01',
            'sysName' => 'br-sby-sw01',
            'overwrite_ip' => '10.20.1.5',
            'poller_group' => $pgId ?? 1,
            'status' => 1,
            'status_reason' => '',
        ]);

        $secretId = (int) DB::table('secrets')->insertGetId([
            'description' => 'SNMPv3 br-sby-sw01',
            'secret_type' => 'snmp-v3',
            'data' => Crypt::encrypt(json_encode([
                'authname' => 'noc-ro',
                'authlevel' => 'authPriv',
                'authalgo' => 'SHA256',
                'authpass' => 'AuthPass123!',
                'cryptoalgo' => 'AES',
                'cryptopass' => 'PrivPass123!',
            ])),
        ]);
        DB::table('device_polling_methods')->insert([
            'device_id' => $deviceId,
            'method_type' => 'snmp',
            'enabled' => 1,
            'secret_id' => $secretId,
            'settings' => json_encode(['port' => 161, 'version' => 'v3']),
        ]);

        // Syncing a brand-new native device auto-reads 26.11 SNMPv3 secret AND auto-enqueues discovery
        $map = $pgSync->syncFromNativeDevice([
            'device_id' => $deviceId,
            'hostname' => 'br-sby-sw01',
            'overwrite_ip' => '10.20.1.5',
            'poller_group' => $pgId,
        ]);

        $this->assertNotNull($map);
        $this->assertSame('v3', $map->snmp_version);
        $this->assertSame('noc-ro', $map->snmp_profile['credentials']['username'] ?? null);
        $this->assertSame('native', $map->snmp_profile['credential_source'] ?? null);

        $this->assertDatabaseHas('proxy_discovery_jobs', [
            'proxy_node_id' => $node->id,
            'proxy_device_map_id' => $map->id,
            'status' => ProxyDiscoveryJob::STATUS_QUEUED,
            'trigger_source' => 'auto_new',
        ]);

        // Mark completed > 25h ago -> periodic scheduler enqueues a new scheduled job
        ProxyDiscoveryJob::query()->update(['status' => ProxyDiscoveryJob::STATUS_COMPLETED]);
        $map->forceFill(['last_discovered_at' => now()->subHours(25)])->save();

        $this->artisan('librenms-proxy:schedule-discovery')
            ->assertExitCode(0);

        $this->assertDatabaseHas('proxy_discovery_jobs', [
            'proxy_device_map_id' => $map->id,
            'status' => ProxyDiscoveryJob::STATUS_QUEUED,
            'trigger_source' => 'scheduled',
        ]);
    }

    /**
     * @return array{0: ProxyNode, 1: string}
     */
    private function createProxyNode(string $siteCode, string $name): array
    {
        $token = 'lnp_test_'.$siteCode.'_token';
        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => $name,
            'site_code' => $siteCode,
            'tier' => 'full',
            'token_hash' => hash('sha256', $token),
            'signing_secret' => 'signing_secret_'.$siteCode,
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'status' => 'online',
        ]);

        return [$node, $token];
    }

    private function createNativeLibreNmsDiscoveryTables(): void
    {
        if (! Schema::hasTable('poller_groups')) {
            Schema::create('poller_groups', static function (Blueprint $table): void {
                $table->id();
                $table->string('group_name');
                $table->string('descr');
            });
        }

        if (! Schema::hasTable('devices')) {
            Schema::create('devices', static function (Blueprint $table): void {
                $table->increments('device_id');
                $table->string('hostname', 128);
                $table->string('sysName', 128)->nullable();
                $table->string('sysDescr', 255)->nullable();
                $table->string('sysObjectID', 128)->nullable();
                $table->string('overwrite_ip', 64)->nullable();
                $table->unsignedInteger('poller_group')->default(0);
                $table->tinyInteger('status')->default(1);
                $table->string('status_reason', 255)->default('');
                $table->string('os', 64)->nullable();
                $table->string('hardware', 191)->nullable();
                $table->string('serial', 191)->nullable();
                $table->timestamp('last_discovered')->nullable();
                $table->timestamp('last_polled')->nullable();
            });
        }

        if (! Schema::hasTable('secrets')) {
            Schema::create('secrets', static function (Blueprint $table): void {
                $table->id();
                $table->string('description');
                $table->string('secret_type');
                $table->text('data');
            });
        }

        if (! Schema::hasTable('device_polling_methods')) {
            Schema::create('device_polling_methods', static function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('device_id');
                $table->string('method_type');
                $table->boolean('enabled')->default(true);
                $table->unsignedBigInteger('secret_id')->nullable();
                $table->text('settings')->nullable();
            });
        }

        if (! Schema::hasTable('ports')) {
            Schema::create('ports', static function (Blueprint $table): void {
                $table->increments('port_id');
                $table->unsignedInteger('device_id');
                $table->unsignedInteger('ifIndex');
                $table->string('ifDescr')->nullable();
                $table->string('ifName')->nullable();
                $table->string('ifAlias')->nullable();
                $table->string('ifType')->nullable();
                $table->unsignedBigInteger('ifSpeed')->default(0);
                $table->unsignedInteger('ifMtu')->default(1500);
                $table->string('ifOperStatus', 16)->default('up');
                $table->string('ifAdminStatus', 16)->default('up');
                $table->string('ifPhysAddress', 64)->nullable();
                $table->tinyInteger('disabled')->default(0);
                $table->tinyInteger('ignore')->default(0);
                $table->tinyInteger('deleted')->default(0);
            });
        }

        if (! Schema::hasTable('processors')) {
            Schema::create('processors', static function (Blueprint $table): void {
                $table->increments('processor_id');
                $table->unsignedInteger('device_id');
                $table->string('processor_oid', 128);
                $table->string('processor_index', 32);
                $table->string('processor_type', 16);
                $table->string('processor_descr', 64);
                $table->integer('processor_usage')->default(0);
                $table->integer('processor_precision')->default(1);
            });
        }

        if (! Schema::hasTable('mempools')) {
            Schema::create('mempools', static function (Blueprint $table): void {
                $table->increments('mempool_id');
                $table->unsignedInteger('device_id');
                $table->string('mempool_index', 16);
                $table->string('mempool_type', 32);
                $table->string('mempool_class', 32)->default('system');
                $table->string('mempool_descr', 128);
                $table->integer('mempool_precision')->default(1);
                $table->integer('mempool_perc')->default(0);
                $table->string('mempool_used_oid', 128)->nullable();
                $table->string('mempool_free_oid', 128)->nullable();
                $table->string('mempool_total_oid', 128)->nullable();
                $table->unsignedBigInteger('mempool_used')->default(0);
                $table->unsignedBigInteger('mempool_free')->default(0);
                $table->unsignedBigInteger('mempool_total')->default(0);
                $table->tinyInteger('mempool_deleted')->default(0);
            });
        }

        if (! Schema::hasTable('sensors')) {
            Schema::create('sensors', static function (Blueprint $table): void {
                $table->increments('sensor_id');
                $table->unsignedInteger('device_id');
                $table->string('sensor_class', 64);
                $table->string('sensor_oid', 255);
                $table->string('sensor_type', 255);
                $table->string('sensor_index', 64)->default('0');
                $table->string('sensor_descr', 255)->nullable();
                $table->double('sensor_current')->default(0);
                $table->integer('sensor_divisor')->default(1);
                $table->integer('sensor_multiplier')->default(1);
                $table->tinyInteger('sensor_deleted')->default(0);
            });
        }

        if (! Schema::hasTable('eventlog')) {
            Schema::create('eventlog', static function (Blueprint $table): void {
                $table->increments('event_id');
                $table->unsignedInteger('device_id')->nullable();
                $table->timestamp('datetime')->nullable();
                $table->string('message')->nullable();
                $table->string('type', 64)->nullable();
                $table->string('reference', 64)->nullable();
                $table->string('username', 64)->nullable();
                $table->tinyInteger('severity')->default(1);
            });
        }
    }
}
