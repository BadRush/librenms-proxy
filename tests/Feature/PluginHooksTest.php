<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Hooks\DeviceOverview;
use BadRush\Proxy\Hooks\Menu;
use BadRush\Proxy\Hooks\Settings;
use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\ProxyServiceProvider;
use BadRush\Proxy\Tests\TestCase;
use Illuminate\Contracts\View\View;

/**
 * Verifies hook return contracts directly against LibreNMS 26.x PluginManager & Controllers:
 * - MenuEntryHook -> [viewName, data], template has NO outer <li> (layouts/menu wraps <li>)
 * - DeviceOverviewHook -> Illuminate\Contracts\View\View (rendered via {{ $pluginView }})
 * - SettingsHook -> associative array with `content_view` key (merged by PluginSettingsController)
 */
final class PluginHooksTest extends TestCase
{
    public function test_menu_hook_matches_librenms_26_contract(): void
    {
        $hook = new Menu;
        self::assertTrue($hook->authorize());

        [$viewName, $data] = $hook->handle(ProxyServiceProvider::PLUGIN_NAME, []);
        self::assertSame('librenms-proxy::menu', $viewName);
        self::assertSame('Edge Proxies', $data['title']);
        self::assertIsString($data['url']);

        $rendered = trim(view($viewName, $data)->render());
        self::assertStringStartsWith('<a ', $rendered);
        self::assertStringNotContainsString('<li', $rendered);
    }

    public function test_device_overview_hook_returns_renderable_view_instance(): void
    {
        $node = ProxyNode::query()->create([
            'proxy_uuid' => '33333333-4444-5555-6666-777777777777',
            'name' => 'Branch Medan Micro',
            'site_code' => 'br-mdn',
            'tier' => 'micro',
            'token_hash' => hash('sha256', 'tok-mdn'),
            'signing_secret' => 'sec-mdn',
            'status' => 'online',
        ]);

        ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'device_id' => 42,
            'logical_hostname' => 'br-mdn-rtr01',
            'target_ip' => '192.168.1.1',
            'detected_os' => 'routeros',
            'detected_serial' => 'SN-MDN-42',
        ]);

        $hook = new DeviceOverview;
        self::assertTrue($hook->authorize());

        $view = $hook->handle(ProxyServiceProvider::PLUGIN_NAME, [], (object) ['device_id' => 42]);
        self::assertInstanceOf(View::class, $view);

        $html = $view->render();
        self::assertStringContainsString('Branch Medan Micro', $html);
        self::assertStringContainsString('SN-MDN-42', $html);
    }

    public function test_settings_hook_returns_content_view_associative_array(): void
    {
        $hook = new Settings;
        self::assertTrue($hook->authorize());

        $data = $hook->handle(ProxyServiceProvider::PLUGIN_NAME, ['example' => true]);
        self::assertSame('librenms-proxy::settings', $data['content_view']);
        self::assertSame(99, $data['poller_group_id']);
        self::assertSame(5, $data['clock_skew_warn_seconds']);
        self::assertSame(180, $data['heartbeat_timeout_seconds']);

        $html = view((string) $data['content_view'], $data)->render();
        self::assertStringContainsString('Dedicated Poller Group ID', $html);
    }

    public function test_control_plane_web_routes_require_authentication_by_default(): void
    {
        $response = $this->get('/plugins/librenms-proxy');

        // Without an authenticated user, Laravel's `auth` middleware blocks access (302 redirect or 401/500 if no login route)
        self::assertNotSame(200, $response->getStatusCode());
    }
}
