<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Models\ProxyIngestBatch;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use BadRush\Proxy\Services\FleetUpdatePolicyService;
use BadRush\Proxy\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

final class FleetAutoUpdateControlPlaneTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('librenms-proxy.web_middleware', ['web']);
        $app['config']->set('librenms-proxy.recommended_agent_version', '0.9.0');
        $app['config']->set('librenms-proxy.auto_update_target_version', '');
        $app['config']->set('librenms-proxy.auto_update_target_sha256', '');
    }

    public function test_fleet_policy_matrix_canary_follow_plugin_pinned_and_kill_switch(): void
    {
        $canary = $this->createProxy('Canary Branch', 'br-canary', 'tok-canary', '0.8.2', ProxyNode::UPDATE_POLICY_CANARY);
        $auto = $this->createProxy('Auto Branch', 'br-auto', 'tok-auto', '0.8.2', ProxyNode::UPDATE_POLICY_AUTO);
        $paused = $this->createProxy('Manual Branch', 'br-manual', 'tok-manual', '0.8.2', ProxyNode::UPDATE_POLICY_PAUSED);

        // 1. Default global policy is Off (paused) -> nobody receives target_agent_version
        $this->heartbeatTarget($canary, 'tok-canary')->assertJsonPath('target_agent_version', '');
        $this->heartbeatTarget($auto, 'tok-auto')->assertJsonPath('target_agent_version', '');
        $this->heartbeatTarget($paused, 'tok-manual')->assertJsonPath('target_agent_version', '');

        // 2. Test Group Only (canary) -> ONLY canary node receives installed plugin version
        $this->post('/plugins/librenms-proxy/settings/auto-update', [
            'mode' => FleetUpdatePolicyService::MODE_CANARY,
        ])
            ->assertRedirect('/plugins/librenms-proxy?tab=settings')
            ->assertSessionHas('proxy_notice');

        $expectedPluginVer = app(FleetUpdatePolicyService::class)->installedPluginVersion();

        $this->heartbeatTarget($canary, 'tok-canary')
            ->assertJsonPath('target_agent_version', $expectedPluginVer)
            ->assertJsonPath('target_agent_sha256', '');
        $this->heartbeatTarget($auto, 'tok-auto')->assertJsonPath('target_agent_version', '');
        $this->heartbeatTarget($paused, 'tok-manual')->assertJsonPath('target_agent_version', '');

        // 3. Auto (follow_plugin) -> canary + auto receive installed plugin version, paused stays manual
        $this->post('/plugins/librenms-proxy/settings/auto-update', [
            'mode' => FleetUpdatePolicyService::MODE_FOLLOW_PLUGIN,
        ])->assertRedirect('/plugins/librenms-proxy?tab=settings');

        $this->heartbeatTarget($canary, 'tok-canary')->assertJsonPath('target_agent_version', $expectedPluginVer);
        $this->heartbeatTarget($auto, 'tok-auto')->assertJsonPath('target_agent_version', $expectedPluginVer);
        $this->heartbeatTarget($paused, 'tok-manual')->assertJsonPath('target_agent_version', '');

        // 4. Pin Specific Version -> honors version & optional SHA-256, rejects invalid inputs
        $pinSha = str_repeat('b', 64);
        $this->post('/plugins/librenms-proxy/settings/auto-update', [
            'mode' => FleetUpdatePolicyService::MODE_PINNED,
            'pinned_version' => 'not-semver',
        ])->assertSessionHasErrors('pinned_version');

        $this->post('/plugins/librenms-proxy/settings/auto-update', [
            'mode' => FleetUpdatePolicyService::MODE_PINNED,
            'pinned_version' => '0.9.5',
            'pinned_sha256' => $pinSha,
        ])->assertRedirect('/plugins/librenms-proxy?tab=settings');

        $this->heartbeatTarget($auto, 'tok-auto')
            ->assertJsonPath('target_agent_version', '0.9.5')
            ->assertJsonPath('target_agent_sha256', $pinSha);
        $this->heartbeatTarget($paused, 'tok-manual')->assertJsonPath('target_agent_version', '');

        // 5. Per-proxy inline policy toggle via PATCH
        $this->patch("/plugins/librenms-proxy/nodes/{$paused->id}/update-policy", [
            'update_policy' => ProxyNode::UPDATE_POLICY_AUTO,
        ])->assertRedirect('/plugins/librenms-proxy?tab=proxies');

        $this->heartbeatTarget($paused->fresh(), 'tok-manual')
            ->assertJsonPath('target_agent_version', '0.9.5')
            ->assertJsonPath('target_agent_sha256', $pinSha);

        // 6. Pause Updates kill switch immediately halts fleet updates
        $this->post('/plugins/librenms-proxy/settings/auto-update', [
            'mode' => FleetUpdatePolicyService::MODE_PAUSED,
        ])->assertRedirect('/plugins/librenms-proxy?tab=settings');

        $this->heartbeatTarget($canary, 'tok-canary')->assertJsonPath('target_agent_version', '');
        $this->heartbeatTarget($auto, 'tok-auto')->assertJsonPath('target_agent_version', '');
        $this->heartbeatTarget($paused->fresh(), 'tok-manual')->assertJsonPath('target_agent_version', '');
    }

    public function test_heartbeat_records_update_succeeded_and_rolled_back_events_and_mirrors_eventlog(): void
    {
        if (! Schema::hasTable('eventlog')) {
            Schema::create('eventlog', function (Blueprint $table): void {
                $table->increments('event_id');
                $table->dateTime('datetime');
                $table->unsignedInteger('device_id')->default(0);
                $table->text('message');
                $table->string('type', 64)->nullable();
                $table->string('reference', 64)->nullable();
                $table->string('username', 64)->nullable();
                $table->tinyInteger('severity')->default(1);
            });
        }

        $node = $this->createProxy('Jakarta Branch', 'br-jkt', 'tok-jkt', '0.9.0', ProxyNode::UPDATE_POLICY_AUTO);
        $headers = [
            'Authorization' => 'Bearer tok-jkt',
            'X-Proxy-Id' => $node->proxy_uuid,
        ];

        // 1. Report succeeded update
        $this->postJson('/api/proxy/v1/heartbeat', [
            'agent_epoch' => time(),
            'agent_version' => '0.9.0',
            'update_event' => [
                'status' => 'succeeded',
                'from_version' => '0.8.2',
                'to_version' => '0.9.0',
            ],
        ], $headers)->assertOk();

        $okEvent = ProxyOfflineEvent::query()
            ->where('proxy_node_id', $node->id)
            ->where('event_type', 'agent_update_succeeded')
            ->first();
        self::assertNotNull($okEvent);
        self::assertSame('info', $okEvent->severity);
        self::assertStringContainsString('v0.8.2 -> v0.9.0', $okEvent->message);

        // 2. Report automatic rollback
        $this->postJson('/api/proxy/v1/heartbeat', [
            'agent_epoch' => time(),
            'agent_version' => '0.8.2',
            'update_event' => [
                'status' => 'rolled_back',
                'from_version' => '0.8.2',
                'to_version' => '0.9.0',
                'reason' => 'heartbeat_timeout_60s',
            ],
        ], $headers)->assertOk();

        $rbEvent = ProxyOfflineEvent::query()
            ->where('proxy_node_id', $node->id)
            ->where('event_type', 'agent_update_rolled_back')
            ->first();
        self::assertNotNull($rbEvent);
        self::assertSame('critical', $rbEvent->severity);
        self::assertStringContainsString('heartbeat_timeout_60s', $rbEvent->message);

        // Native LibreNMS eventlog mirror check
        $nativeOk = DB::table('eventlog')
            ->where('type', 'proxy')
            ->where('severity', 1)
            ->where('message', 'like', '%Agent updated on proxy Jakarta Branch%')
            ->exists();
        $nativeRb = DB::table('eventlog')
            ->where('type', 'proxy')
            ->where('severity', 5)
            ->where('message', 'like', '%Agent update rolled back on proxy Jakarta Branch%')
            ->exists();
        self::assertTrue($nativeOk);
        self::assertTrue($nativeRb);
    }

    public function test_dashboard_renders_natural_auto_update_controls_on_settings_and_proxies_tabs(): void
    {
        config()->set('librenms-proxy.rrd_dir', null);
        $this->createProxy('Bandung Branch', 'br-bdg', 'tok-bdg', '0.8.2', ProxyNode::UPDATE_POLICY_CANARY);

        $this->post('/plugins/librenms-proxy/settings/auto-update', [
            'mode' => FleetUpdatePolicyService::MODE_CANARY,
        ])->assertRedirect('/plugins/librenms-proxy?tab=settings');

        $this->get('/plugins/librenms-proxy?tab=settings')
            ->assertOk()
            ->assertSee('Agent Auto-Update')
            ->assertSee('Pause Updates')
            ->assertSee('Test Group Only (Canary)')
            ->assertSee('Auto &mdash; Follow LibreNMS Plugin', false)
            ->assertSee('Updates automatically whenever LibreNMS updates this plugin')
            ->assertSee('Plugin Version')
            ->assertSee('Agent Versions')
            ->assertSee('/opt/librenms/rrd')
            ->assertSee('#librenms-proxy-root code', false);

        $this->get('/plugins/librenms-proxy?tab=proxies')
            ->assertOk()
            ->assertSee('Auto-Update')
            ->assertSee('Test First (Canary)')
            ->assertSee('Off (Manual)')
            ->assertSee('Updating to v');
    }

    public function test_events_tab_summarizes_sync_status_per_branch_and_formats_event_labels(): void
    {
        $node = $this->createProxy('Jakarta Core', 'jkt-cyber-1', 'tok-jkt2', '0.9.0', ProxyNode::UPDATE_POLICY_AUTO);

        ProxyOfflineEvent::query()->create([
            'proxy_node_id' => $node->id,
            'event_type' => 'bgp_peer_down_offline',
            'severity' => 'critical',
            'occurred_at' => time(),
            'message' => 'BGP peer 172.24.72.33 changed established -> idle',
        ]);
        ProxyOfflineEvent::query()->create([
            'proxy_node_id' => $node->id,
            'event_type' => 'agent_update_succeeded',
            'severity' => 'info',
            'occurred_at' => time(),
            'message' => 'Agent updated on proxy Jakarta Core: v0.8.2 -> v0.9.0.',
        ]);

        foreach ([1, 2, 3] as $seq) {
            ProxyIngestBatch::query()->create([
                'proxy_node_id' => $node->id,
                'chain_generation' => 1,
                'seq' => $seq,
                'collected_at' => time() - (300 * (3 - $seq)),
                'prev_hash' => ProxyNode::GENESIS_HASH,
                'chain_hash' => str_repeat((string) $seq, 64),
                'payload_sha256' => str_repeat((string) $seq, 64),
                'sample_count' => 4,
                'status' => ProxyIngestBatch::STATUS_APPLIED,
                'received_at' => now()->subMinutes(5 * (3 - $seq)),
            ]);
        }

        $this->get('/plugins/librenms-proxy?tab=events')
            ->assertOk()
            ->assertSee('Sync Status')
            ->assertSee('Last 24h summary per branch')
            ->assertSee('BGP Down')
            ->assertSee('Agent Updated')
            ->assertDontSee('bgp_peer_down_offline')
            ->assertDontSee('Pending / Failed Batches');

        // When a failed batch exists, the problem table surfaces automatically
        ProxyIngestBatch::query()->create([
            'proxy_node_id' => $node->id,
            'chain_generation' => 1,
            'seq' => 4,
            'collected_at' => time(),
            'prev_hash' => ProxyNode::GENESIS_HASH,
            'chain_hash' => str_repeat('4', 64),
            'payload_sha256' => str_repeat('4', 64),
            'sample_count' => 4,
            'status' => ProxyIngestBatch::STATUS_FAILED,
            'received_at' => now(),
        ]);

        $this->get('/plugins/librenms-proxy?tab=events')
            ->assertOk()
            ->assertSee('Pending / Failed Batches');
    }

    private function createProxy(string $name, string $siteCode, string $token, string $agentVersion, string $updatePolicy): ProxyNode
    {
        return ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => $name,
            'site_code' => $siteCode,
            'tier' => 'micro',
            'token_hash' => hash('sha256', $token),
            'signing_secret' => 'sec-'.$siteCode,
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'status' => 'online',
            'agent_version' => $agentVersion,
            'update_policy' => $updatePolicy,
        ]);
    }

    private function heartbeatTarget(ProxyNode $node, string $token): TestResponse
    {
        return $this->postJson('/api/proxy/v1/heartbeat', [
            'agent_epoch' => time(),
            'agent_version' => $node->agent_version,
        ], [
            'Authorization' => 'Bearer '.$token,
            'X-Proxy-Id' => $node->proxy_uuid,
        ])->assertOk();
    }
}
