<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use BadRush\Proxy\Tests\TestCase;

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
}
