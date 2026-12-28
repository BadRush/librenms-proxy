<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use BadRush\Proxy\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ProxyUiTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        // Disable auth middleware in isolated Testbench to exercise controller CRUD flows directly
        $app['config']->set('librenms-proxy.web_middleware', ['web']);
    }

    public function test_renders_all_five_noc_tabs_and_manages_proxy_lifecycle_and_shared_ip_devices(): void
    {
        // 1. Create Proxy Node via UI
        $create = $this->post('/plugins/librenms-proxy/nodes', [
            'name' => 'Bandung',
            'site_code' => 'br-bdg',
            'tier' => 'micro',
            'poll_interval_sec' => 300,
            'retention_days' => 14,
            'max_disk_mb' => 1024,
        ]);

        $create->assertRedirect('/plugins/librenms-proxy?tab=proxies');
        $create->assertSessionHas('provisioned_proxy');

        /** @var ProxyNode $node */
        $node = ProxyNode::query()->where('site_code', 'br-bdg')->firstOrFail();
        self::assertSame(1, $node->chain_generation);

        // 2. Render all 5 tabs cleanly with NOC terminology
        foreach (['overview', 'proxies', 'devices', 'events', 'settings'] as $tab) {
            $resp = $this->get("/plugins/librenms-proxy?tab={$tab}");
            $resp->assertOk()->assertSee('Proxies');
        }

        // 3. Rotate Key with 24h grace window
        $oldHash = $node->token_hash;
        $rot = $this->post("/plugins/librenms-proxy/nodes/{$node->id}/rotate-token", ['grace_hours' => 24]);
        $rot->assertRedirect('/plugins/librenms-proxy?tab=proxies')
            ->assertSessionHas('rotated_proxy_token');

        $node->refresh();
        self::assertSame($oldHash, $node->previous_token_hash);
        self::assertNotSame($oldHash, $node->token_hash);
        self::assertNotNull($node->token_grace_until);

        // 4. Re-sync Proxy (bumps chain_generation and logs event)
        $node->forceFill(['last_acked_seq' => 55])->save();
        $this->post("/plugins/librenms-proxy/nodes/{$node->id}/reset-chain")
            ->assertRedirect('/plugins/librenms-proxy?tab=proxies');

        $node->refresh();
        self::assertSame(2, $node->chain_generation);
        self::assertSame(0, $node->last_acked_seq);
        self::assertSame(1, ProxyOfflineEvent::query()->where('event_type', 'chain_reset')->count());

        // 5. Reject path-traversal logical_hostname payloads on Shared-IP Device endpoint
        foreach (['..', '.', '../etc', 'bad..host', 'bad/host'] as $badHost) {
            $this->post('/plugins/librenms-proxy/devices', [
                'proxy_node_id' => $node->id,
                'logical_hostname' => $badHost,
                'target_ip' => '192.168.1.1',
                'snmp_version' => 'v2c',
                'community' => 'ro-branch',
                'snmp_port' => 161,
            ])->assertSessionHasErrors('logical_hostname');
        }

        // 6. Add Shared-IP Device shortcut
        $this->post('/plugins/librenms-proxy/devices', [
            'proxy_node_id' => $node->id,
            'logical_hostname' => 'br-bdg-rtr01',
            'target_ip' => '192.168.1.1',
            'snmp_version' => 'v2c',
            'community' => 'ro-branch',
            'snmp_port' => 161,
        ])->assertRedirect('/plugins/librenms-proxy?tab=devices');

        $map = ProxyDeviceMap::query()->where('logical_hostname', 'br-bdg-rtr01')->firstOrFail();
        self::assertSame('192.168.1.1', $map->target_ip);
        self::assertSame('ro-branch', $map->snmp_profile['credentials']['community'] ?? null);

        // 7. Detach device & remove proxy
        $this->delete("/plugins/librenms-proxy/devices/{$map->id}")
            ->assertRedirect('/plugins/librenms-proxy?tab=devices');
        self::assertNull(ProxyDeviceMap::query()->find($map->id));

        $this->delete("/plugins/librenms-proxy/nodes/{$node->id}")
            ->assertRedirect('/plugins/librenms-proxy?tab=proxies');
        self::assertNull(ProxyNode::query()->find($node->id));
    }

    public function test_displays_outdated_agent_badge_and_installs_recommended_native_alert_rules_idempotently(): void
    {
        config()->set('librenms-proxy.recommended_agent_version', '0.5.0');

        $oldNode = ProxyNode::query()->create([
            'proxy_uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'name' => 'Legacy Branch',
            'site_code' => 'br-old',
            'tier' => 'micro',
            'token_hash' => hash('sha256', 'tok-old'),
            'signing_secret' => 'sec-old',
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'agent_version' => '0.4.1',
            'status' => 'online',
        ]);

        $freshNode = ProxyNode::query()->create([
            'proxy_uuid' => 'bbbbbbbb-cccc-dddd-eeee-ffffffffffff',
            'name' => 'Current Branch',
            'site_code' => 'br-new',
            'tier' => 'full',
            'token_hash' => hash('sha256', 'tok-new'),
            'signing_secret' => 'sec-new',
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'agent_version' => '0.5.0',
            'status' => 'online',
        ]);

        self::assertTrue($oldNode->isAgentOutdated('0.5.0'));
        self::assertFalse($freshNode->isAgentOutdated('0.5.0'));

        // Proxies tab shows Update available badge & health CLI reports outdated_proxies = 1
        $this->get('/plugins/librenms-proxy?tab=proxies')
            ->assertOk()
            ->assertSee('v0.4.1')
            ->assertSee('Update available')
            ->assertSee('v0.5.0');

        $this->artisan('librenms-proxy:health', ['--json' => true])
            ->expectsOutputToContain('"recommended_agent_version": "0.5.0"')
            ->expectsOutputToContain('"outdated_proxies": 1')
            ->assertExitCode(0);

        // Without native alert_rules table, POST handles gracefully without error
        $this->post('/plugins/librenms-proxy/alert-rules/install')
            ->assertRedirect('/plugins/librenms-proxy?tab=settings')
            ->assertSessionHas('proxy_notice');

        // With native LibreNMS alert_rules table present, install is idempotent
        Schema::create('alert_rules', function (Blueprint $table): void {
            $table->id();
            $table->text('rule')->nullable();
            $table->string('severity', 32);
            $table->string('extra', 255);
            $table->boolean('disabled')->default(false);
            $table->string('name', 255)->unique();
            $table->text('query');
            $table->text('builder')->nullable();
            $table->string('proc', 80)->nullable();
            $table->boolean('invert_map')->default(false);
            $table->text('notes')->nullable();
        });

        try {
            $this->post('/plugins/librenms-proxy/alert-rules/install')
                ->assertRedirect('/plugins/librenms-proxy?tab=settings')
                ->assertSessionHas('proxy_notice', 'Recommended alert rules synced: 2 created, 0 already installed.');

            self::assertSame(2, DB::table('alert_rules')->count());
            // Verify Master-anchored queries (zero self-deadlock on muted branch poller_group)
            $wanRule = DB::table('alert_rules')->where('name', 'Proxy WAN Unreachable')->first();
            self::assertNotNull($wanRule);
            self::assertStringContainsString('devices.poller_group = 0', (string) $wanRule->query);
            self::assertStringNotContainsString('devices.poller_group = proxy_nodes.poller_group_id', (string) $wanRule->query);

            // Legacy branch-anchored rule is automatically upgraded in-place on re-install
            DB::table('alert_rules')->where('name', 'Proxy WAN Unreachable')->update([
                'query' => "SELECT * FROM proxy_nodes,devices WHERE (devices.device_id = ? AND devices.poller_group = proxy_nodes.poller_group_id) AND proxy_nodes.status = 'offline'",
            ]);

            // Calling a second time must be 100% idempotent (0 created, 2 already installed) and heal legacy query
            $this->post('/plugins/librenms-proxy/alert-rules/install')
                ->assertRedirect('/plugins/librenms-proxy?tab=settings')
                ->assertSessionHas('proxy_notice', 'Recommended alert rules synced: 0 created, 2 already installed.');

            $healedWanRule = DB::table('alert_rules')->where('name', 'Proxy WAN Unreachable')->first();
            self::assertNotNull($healedWanRule);
            self::assertStringContainsString('devices.poller_group = 0', (string) $healedWanRule->query);

            self::assertSame(2, DB::table('alert_rules')->count());

            $this->get('/plugins/librenms-proxy?tab=settings')
                ->assertOk()
                ->assertSee('Proxy WAN Unreachable')
                ->assertSee('Proxy Ingest Batch Failed')
                ->assertSee('Installed');
        } finally {
            Schema::dropIfExists('alert_rules');
        }
    }
}
