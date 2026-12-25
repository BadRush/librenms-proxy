<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Unit;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Services\ManifestCompiler;
use BadRush\Proxy\Tests\TestCase;

final class ManifestCompilerTest extends TestCase
{
    public function test_compiles_manifest_with_overlapping_private_ips_across_branches(): void
    {
        $sby = ProxyNode::query()->create([
            'proxy_uuid' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
            'name' => 'Branch Surabaya',
            'site_code' => 'br-sby',
            'tier' => 'full',
            'token_hash' => hash('sha256', 'tok-sby'),
            'signing_secret' => 'sec-sby',
        ]);

        $bdg = ProxyNode::query()->create([
            'proxy_uuid' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
            'name' => 'Branch Bandung Mikro',
            'site_code' => 'br-bdg',
            'tier' => 'micro',
            'token_hash' => hash('sha256', 'tok-bdg'),
            'signing_secret' => 'sec-bdg',
        ]);

        // Both branches monitor 192.168.1.1 locally with unique logical hostnames!
        ProxyDeviceMap::query()->create([
            'proxy_node_id' => $sby->id,
            'logical_hostname' => 'br-sby-rtr01',
            'target_ip' => '192.168.1.1',
            'snmp_version' => 'v2c',
            'icmp_enabled' => true,
            'os_sn_probe_enabled' => true,
            'snmp_profile' => ['ports' => [['port_id' => 101, 'if_index' => 1]]],
        ]);

        ProxyDeviceMap::query()->create([
            'proxy_node_id' => $bdg->id,
            'logical_hostname' => 'br-bdg-rtr01',
            'target_ip' => '192.168.1.1',
            'snmp_version' => 'v2c',
            'icmp_enabled' => true,
            'os_sn_probe_enabled' => true,
            'snmp_profile' => ['ports' => [['port_id' => 201, 'if_index' => 1]]],
        ]);

        $compiler = new ManifestCompiler;
        $sbyManifest = $compiler->compile($sby);
        $bdgManifest = $compiler->compile($bdg);

        self::assertSame('br-sby', $sbyManifest['site_code']);
        self::assertCount(1, $sbyManifest['devices']);
        self::assertSame('br-sby-rtr01', $sbyManifest['devices'][0]['logical_hostname']);
        self::assertSame('192.168.1.1', $sbyManifest['devices'][0]['target_ip']);

        self::assertSame('br-bdg', $bdgManifest['site_code']);
        self::assertCount(1, $bdgManifest['devices']);
        self::assertSame('br-bdg-rtr01', $bdgManifest['devices'][0]['logical_hostname']);
        self::assertSame('192.168.1.1', $bdgManifest['devices'][0]['target_ip']);
        self::assertArrayHasKey('inventory_sn', $bdgManifest['oid_catalog']);
        self::assertArrayHasKey('if_mib_64', $bdgManifest['oid_catalog']);
    }
}
