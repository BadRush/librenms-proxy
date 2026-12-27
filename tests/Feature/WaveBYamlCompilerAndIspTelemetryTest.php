<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyDiscoveryJob;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Services\ManifestCompiler;
use BadRush\Proxy\Services\NativeYamlDiscoveryCompiler;
use BadRush\Proxy\Services\ReverseSnmpRelayService;
use BadRush\Proxy\Services\RrdReplayService;
use BadRush\Proxy\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

final class WaveBYamlCompilerAndIspTelemetryTest extends TestCase
{
    private string $yamlDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->yamlDir = sys_get_temp_dir().'/librenms-yaml-'.bin2hex(random_bytes(5));
        mkdir($this->yamlDir.'/os_detection', 0775, true);
        mkdir($this->yamlDir.'/os_discovery', 0775, true);

        // Native LibreNMS YAML fixtures (routeros + vrp)
        file_put_contents($this->yamlDir.'/os_detection/routeros.yaml', <<<'YAML'
os: routeros
text: 'Mikrotik RouterOS'
discovery:
    -
        sysObjectID:
            - .1.3.6.1.4.1.14988.1
YAML);

        file_put_contents($this->yamlDir.'/os_detection/vrp.yaml', <<<'YAML'
os: vrp
text: 'Huawei VRP'
discovery:
    -
        sysObjectID:
            - .1.3.6.1.4.1.2011.2
        sysDescr:
            - Huawei
YAML);

        file_put_contents($this->yamlDir.'/os_discovery/routeros.yaml', <<<'YAML'
modules:
    sensors:
        dbm:
            data:
                -
                    oid: MIKROTIK-MIB::mtxrOpticalTable
                    value: MIKROTIK-MIB::mtxrOpticalRxPower
                    num_oid: '.1.3.6.1.4.1.14988.1.1.19.1.1.10.{{ $index }}'
                    descr: 'SFP Rx'
                    divisor: 1000
                -
                    oid: OPTICAL-UW-MIB::rxPowerUw
                    num_oid: '.1.3.6.1.4.1.14988.1.1.19.1.1.99.{{ $index }}'
                    descr: 'SFP Rx uW'
                    user_func: uw_to_dbm
    processors:
        data:
            -
                oid: MIKROTIK-MIB::mtxrCpuLoad
                num_oid: '.1.3.6.1.4.1.14988.1.1.3.14.{{ $index }}'
                descr: 'RouterOS CPU'
YAML);

        NativeYamlDiscoveryCompiler::clearCache();
        config()->set('librenms-proxy.librenms_definitions_dir', $this->yamlDir);
    }

    protected function tearDown(): void
    {
        NativeYamlDiscoveryCompiler::clearCache();
        foreach (glob($this->yamlDir.'/os_detection/*') ?: [] as $f) {
            @unlink($f);
        }
        foreach (glob($this->yamlDir.'/os_discovery/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->yamlDir.'/os_detection');
        @rmdir($this->yamlDir.'/os_discovery');
        @rmdir($this->yamlDir);

        parent::tearDown();
    }

    public function test_adopts_native_librenms_yaml_for_os_detection_optical_dbm_bgp_and_tenant_isolated_lldp(): void
    {
        $this->createNativeIspTables();

        try {
            /** @var NativeYamlDiscoveryCompiler $compiler */
            $compiler = $this->app->make(NativeYamlDiscoveryCompiler::class);

            self::assertSame('routeros', $compiler->detectOs('.1.3.6.1.4.1.14988.1', 'RouterOS CCR2116'));
            self::assertSame('vrp', $compiler->detectOs('.1.3.6.1.4.1.2011.2.239', 'Huawei Versatile Routing Platform Software'));

            $plan = $compiler->compileWalkPlan('routeros');
            self::assertCount(3, $plan);
            self::assertSame('.1.3.6.1.4.1.14988.1.1.19.1.1.10', $plan[0]['oid']);
            self::assertSame('dbm', $plan[0]['class']);
            self::assertSame('uw_to_dbm', $plan[1]['user_func']);

            // Setup Branch A (2 sibling devices) + Branch B (foreign device with overlapping IP)
            $nodeA = ProxyNode::query()->create([
                'proxy_uuid' => (string) Str::uuid(),
                'name' => 'POP Surabaya',
                'site_code' => 'pop-sby',
                'tier' => 'full',
                'token_hash' => hash('sha256', 'tok-sby'),
                'signing_secret' => 'sec-sby',
                'chain_generation' => 1,
                'last_chain_hash' => ProxyNode::GENESIS_HASH,
                'status' => 'online',
            ]);
            $nodeB = ProxyNode::query()->create([
                'proxy_uuid' => (string) Str::uuid(),
                'name' => 'POP Medan',
                'site_code' => 'pop-mdn',
                'tier' => 'micro',
                'token_hash' => hash('sha256', 'tok-mdn'),
                'signing_secret' => 'sec-mdn',
                'chain_generation' => 1,
                'last_chain_hash' => ProxyNode::GENESIS_HASH,
                'status' => 'online',
            ]);

            $devCoreId = DB::table('devices')->insertGetId(['hostname' => 'sby-core01', 'poller_group' => 10]);
            $devDistId = DB::table('devices')->insertGetId(['hostname' => 'sby-dist01', 'poller_group' => 10]);
            $devForeignId = DB::table('devices')->insertGetId(['hostname' => 'mdn-edge01', 'poller_group' => 20]);

            $mapCore = ProxyDeviceMap::query()->create([
                'proxy_node_id' => $nodeA->id,
                'device_id' => $devCoreId,
                'logical_hostname' => 'sby-core01',
                'target_ip' => '10.10.0.1',
            ]);
            ProxyDeviceMap::query()->create([
                'proxy_node_id' => $nodeA->id,
                'device_id' => $devDistId,
                'logical_hostname' => 'sby-dist01',
                'target_ip' => '10.10.0.2',
            ]);
            ProxyDeviceMap::query()->create([
                'proxy_node_id' => $nodeB->id,
                'device_id' => $devForeignId,
                'logical_hostname' => 'mdn-edge01',
                'target_ip' => '10.10.0.2',
            ]);

            /** @var ReverseSnmpRelayService $relay */
            $relay = $this->app->make(ReverseSnmpRelayService::class);
            $job1 = $relay->enqueueForDevice($mapCore, 'manual');
            $claimed1 = $relay->claimNextJob($nodeA);
            self::assertNotNull($claimed1);
            self::assertTrue($claimed1['discover_bgp']);
            self::assertTrue($claimed1['discover_neighbors']);

            // Pass 1: Agent reports sysObjectID + ports + BGP peers + LLDP neighbors (1 sibling, 1 foreign)
            $res1 = $relay->applyResult($nodeA, $job1, [
                'status' => 'ok',
                'system' => [
                    'sys_name' => 'sby-core01',
                    'sys_descr' => 'RouterOS CCR2116-12G-4S+',
                    'sys_object_id' => '.1.3.6.1.4.1.14988.1',
                    'hardware' => 'CCR2116-12G-4S+',
                    'serial' => 'SN-SBY-CORE',
                ],
                'ports' => [
                    ['if_index' => 1, 'if_name' => 'sfp-sfpplus1', 'if_descr' => 'sfp-sfpplus1', 'if_speed' => 10000000000, 'oper_status' => 1, 'admin_status' => 1],
                ],
                'bgp_peers' => [
                    [
                        'peer_ip' => '203.0.113.1',
                        'identifier' => '203.0.113.1',
                        'local_addr' => '203.0.113.2',
                        'remote_as' => 64512,
                        'state' => 'established',
                        'admin_status' => 'start',
                        'in_updates' => 1200,
                        'out_updates' => 300,
                        'in_total_messages' => 5000,
                        'out_total_messages' => 4500,
                        'established_time' => 86400,
                    ],
                ],
                'neighbors' => [
                    ['protocol' => 'lldp', 'local_if_index' => 1, 'remote_hostname' => 'sby-dist01', 'remote_port' => 'sfp1', 'remote_platform' => 'CRS326'],
                    ['protocol' => 'lldp', 'local_if_index' => 1, 'remote_hostname' => 'mdn-edge01', 'remote_port' => 'ether1', 'remote_platform' => 'Foreign'],
                ],
            ]);

            self::assertSame('routeros', $res1['summary']['os']);
            self::assertSame(1, $res1['summary']['bgp_peers']);
            self::assertSame(2, $res1['summary']['links']);

            // Verify tenant-isolated links: sibling linked to $devDistId, foreign branch NEVER linked ($devForeignId -> 0)
            $siblingLink = DB::table('links')->where('remote_hostname', 'sby-dist01')->first();
            $foreignLink = DB::table('links')->where('remote_hostname', 'mdn-edge01')->first();
            self::assertNotNull($siblingLink);
            self::assertSame($devDistId, (int) $siblingLink->remote_device_id);
            self::assertNotNull($foreignLink);
            self::assertSame(0, (int) $foreignLink->remote_device_id);

            // Auto-enqueued yaml_followup job must now include the compiled routeros walk_plan
            $claimed2 = $relay->claimNextJob($nodeA);
            self::assertNotNull($claimed2);
            self::assertNotEmpty($claimed2['walk_plan']);
            /** @var ProxyDiscoveryJob $job2 */
            $job2 = ProxyDiscoveryJob::query()->findOrFail($claimed2['job_id']);
            self::assertSame('yaml_followup', $job2->trigger_source);

            // Pass 2: Agent executes generic walk_plan and submits raw OID rows (optical dBm + uw_to_dbm + CPU)
            $res2 = $relay->applyResult($nodeA, $job2, [
                'status' => 'ok',
                'system' => ['sys_object_id' => '.1.3.6.1.4.1.14988.1', 'sys_descr' => 'RouterOS CCR2116-12G-4S+'],
                'walk_results' => [
                    '.1.3.6.1.4.1.14988.1.1.19.1.1.10' => [
                        ['oid' => '.1.3.6.1.4.1.14988.1.1.19.1.1.10.1', 'index' => '1', 'value' => -4520],
                    ],
                    '.1.3.6.1.4.1.14988.1.1.19.1.1.99' => [
                        ['oid' => '.1.3.6.1.4.1.14988.1.1.19.1.1.99.2', 'index' => '2', 'value' => 500],
                    ],
                    '.1.3.6.1.4.1.14988.1.1.3.14' => [
                        ['oid' => '.1.3.6.1.4.1.14988.1.1.3.14.0', 'index' => '0', 'value' => 37],
                    ],
                ],
            ]);

            self::assertSame(2, $res2['summary']['sensors']);
            self::assertSame(1, $res2['summary']['processors']);

            $dbm1 = DB::table('sensors')->where('device_id', $devCoreId)->where('sensor_index', '1')->first();
            $dbm2 = DB::table('sensors')->where('device_id', $devCoreId)->where('sensor_index', '2')->first();
            self::assertNotNull($dbm1);
            self::assertSame('dbm', $dbm1->sensor_class);
            self::assertEqualsWithDelta(-4.52, (float) $dbm1->sensor_current, 0.01);
            self::assertNotNull($dbm2);
            self::assertSame('uw_to_dbm', $dbm2->user_func);
            self::assertEqualsWithDelta(-3.01, (float) $dbm2->sensor_current, 0.02);

            // ManifestCompiler automatically includes optical sensors (with user_func) & BGP peers
            /** @var ManifestCompiler $manifestCompiler */
            $manifestCompiler = $this->app->make(ManifestCompiler::class);
            $manifest = $manifestCompiler->compile($nodeA);
            self::assertCount(2, $manifest['devices'][0]['sensors']);
            self::assertSame('uw_to_dbm', $manifest['devices'][0]['sensors'][1]['user_func'] ?? null);
            self::assertCount(1, $manifest['devices'][0]['bgp_peers']);
            self::assertSame('203.0.113.1', $manifest['devices'][0]['bgp_peers'][0]['peer_ip']);

            // Replay 4 chronological BGP batches via /api/proxy/v1/ingest -> verify native bgp-203.0.113.1.rrd 0 NaN
            $verifier = new HmacChainVerifier;
            $baseTs = 1766678400;
            $prevHash = ProxyNode::GENESIS_HASH;
            for ($seq = 1; $seq <= 4; $seq++) {
                $ts = $baseTs + (($seq - 1) * 300);
                $rawJson = json_encode([
                    'samples' => [[
                        'logical_hostname' => 'sby-core01',
                        'ts' => $ts,
                        'bgp_peers' => [[
                            'peer_ip' => '203.0.113.1',
                            'identifier' => '203.0.113.1',
                            'state' => 'established',
                            'admin_status' => 'start',
                            'in_updates' => 1200 + ($seq * 10),
                            'out_updates' => 300 + ($seq * 5),
                            'in_total_messages' => 5000 + ($seq * 20),
                            'out_total_messages' => 4500 + ($seq * 15),
                            'established_time' => 86400 + ($seq * 300),
                            'in_update_elapsed_time' => 12,
                        ]],
                    ]],
                    'events' => [],
                ], JSON_THROW_ON_ERROR);

                $pHash = $verifier->computePayloadHash($rawJson);
                $cHash = $verifier->computeChainHash($nodeA->proxy_uuid, $seq, $ts, $prevHash, $pHash);
                $sig = 'sha256='.$verifier->signChainHash('sec-sby', $cHash);

                $this->postJson('/api/proxy/v1/ingest', [
                    'seq' => $seq,
                    'chain_generation' => 1,
                    'collected_at' => $ts,
                    'prev_hash' => $prevHash,
                    'chain_hash' => $cHash,
                    'payload_raw' => $rawJson,
                ], [
                    'Authorization' => 'Bearer tok-sby',
                    'X-Proxy-Id' => $nodeA->proxy_uuid,
                    'X-Proxy-Timestamp' => (string) time(),
                    'X-Proxy-Seq' => (string) $seq,
                    'X-Proxy-Chain-Gen' => '1',
                    'X-Proxy-Signature' => $sig,
                ])->assertOk();

                $prevHash = $cHash;
            }

            /** @var RrdReplayService $rrd */
            $rrd = $this->app->make(RrdReplayService::class);
            $bgpRrd = $rrd->resolveRrdPath('sby-core01', 'bgp-203.0.113.1.rrd');
            self::assertFileExists($bgpRrd);

            $infoProc = new Process(['rrdtool', 'info', $bgpRrd]);
            $infoProc->mustRun();
            self::assertStringContainsString('ds[bgpPeerOutUpdates].type = "COUNTER"', $infoProc->getOutput());
            self::assertStringContainsString('ds[bgpPeerEstablished].type = "GAUGE"', $infoProc->getOutput());

            $fetch = $rrd->fetchRange($bgpRrd, $baseTs + 300, $baseTs + 900, 'AVERAGE', RrdReplayService::BGP_DS);
            self::assertSame(0, $fetch['nan']);
            self::assertGreaterThanOrEqual(2, $fetch['valid']);

            $bgpRow = DB::table('bgpPeers')->where('device_id', $devCoreId)->where('bgpPeerIdentifier', '203.0.113.1')->first();
            self::assertNotNull($bgpRow);
            self::assertSame(1240, (int) $bgpRow->bgpPeerInUpdates);
            self::assertSame(87600, (int) $bgpRow->bgpPeerFsmEstablishedTime);
        } finally {
            $this->dropNativeIspTables();
        }
    }

    private function createNativeIspTables(): void
    {
        Schema::create('devices', function (Blueprint $table): void {
            $table->increments('device_id');
            $table->string('hostname', 191);
            $table->string('sysName', 128)->nullable();
            $table->string('sysDescr', 255)->nullable();
            $table->string('sysObjectID', 128)->nullable();
            $table->string('os', 64)->nullable();
            $table->string('hardware', 191)->nullable();
            $table->string('serial', 191)->nullable();
            $table->unsignedInteger('poller_group')->default(0);
            $table->timestamp('last_polled')->nullable();
            $table->timestamp('last_discovered')->nullable();
        });

        Schema::create('ports', function (Blueprint $table): void {
            $table->increments('port_id');
            $table->unsignedInteger('device_id');
            $table->unsignedInteger('ifIndex');
            $table->string('ifDescr', 255)->default('');
            $table->string('ifName', 255)->default('');
            $table->string('ifAlias', 255)->default('');
            $table->string('ifType', 64)->default('');
            $table->unsignedBigInteger('ifSpeed')->default(0);
            $table->unsignedInteger('ifMtu')->default(1500);
            $table->string('ifOperStatus', 16)->default('up');
            $table->string('ifAdminStatus', 16)->default('up');
            $table->string('ifPhysAddress', 64)->default('');
            $table->boolean('deleted')->default(false);
            $table->boolean('disabled')->default(false);
            $table->boolean('ignore')->default(false);
        });

        Schema::create('processors', function (Blueprint $table): void {
            $table->increments('processor_id');
            $table->unsignedInteger('device_id');
            $table->string('processor_type', 64);
            $table->string('processor_index', 64);
            $table->string('processor_oid', 128);
            $table->string('processor_descr', 255)->default('');
            $table->integer('processor_usage')->default(0);
            $table->integer('processor_precision')->default(1);
        });

        Schema::create('sensors', function (Blueprint $table): void {
            $table->increments('sensor_id');
            $table->unsignedInteger('device_id');
            $table->string('sensor_class', 64);
            $table->string('sensor_type', 64);
            $table->string('sensor_index', 64);
            $table->string('sensor_oid', 255);
            $table->string('sensor_descr', 255)->default('');
            $table->double('sensor_current')->default(0);
            $table->integer('sensor_divisor')->default(1);
            $table->integer('sensor_multiplier')->default(1);
            $table->string('user_func', 64)->nullable();
            $table->boolean('sensor_deleted')->default(false);
        });

        Schema::create('bgpPeers', function (Blueprint $table): void {
            $table->increments('bgpPeer_id');
            $table->unsignedInteger('device_id');
            $table->string('astext')->default('');
            $table->text('bgpPeerIdentifier');
            $table->bigInteger('bgpPeerRemoteAs')->default(0);
            $table->text('bgpPeerState');
            $table->text('bgpPeerAdminStatus');
            $table->text('bgpLocalAddr');
            $table->text('bgpPeerRemoteAddr');
            $table->string('bgpPeerDescr')->default('');
            $table->integer('bgpPeerInUpdates')->default(0);
            $table->integer('bgpPeerOutUpdates')->default(0);
            $table->integer('bgpPeerInTotalMessages')->default(0);
            $table->integer('bgpPeerOutTotalMessages')->default(0);
            $table->integer('bgpPeerFsmEstablishedTime')->default(0);
            $table->integer('bgpPeerInUpdateElapsedTime')->default(0);
        });

        Schema::create('links', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('local_port_id')->nullable();
            $table->unsignedInteger('local_device_id');
            $table->unsignedInteger('remote_port_id')->nullable();
            $table->boolean('active')->default(true);
            $table->string('protocol', 11)->nullable();
            $table->string('remote_hostname', 128);
            $table->unsignedInteger('remote_device_id')->default(0);
            $table->string('remote_port', 128);
            $table->string('remote_platform', 256)->nullable();
            $table->string('remote_version', 256)->default('');
        });
    }

    private function dropNativeIspTables(): void
    {
        Schema::dropIfExists('links');
        Schema::dropIfExists('bgpPeers');
        Schema::dropIfExists('sensors');
        Schema::dropIfExists('processors');
        Schema::dropIfExists('ports');
        Schema::dropIfExists('devices');
    }
}
