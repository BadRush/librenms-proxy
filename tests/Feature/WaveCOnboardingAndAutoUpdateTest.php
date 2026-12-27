<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Casts\EncryptedSnmpProfileCast;
use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyDiscoveryJob;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxySubnetScan;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class WaveCOnboardingAndAutoUpdateTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('librenms-proxy.web_middleware', ['web']);
    }

    public function test_bulk_csv_import_dry_run_commit_validation_and_encrypted_credentials(): void
    {
        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => 'Bulk Branch',
            'site_code' => 'br-bulk',
            'tier' => 'full',
            'token_hash' => hash('sha256', 'tok-bulk'),
            'signing_secret' => 'sec-bulk',
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'status' => 'online',
        ]);

        $csv = implode("\n", [
            'logical_hostname,target_ip,snmp_version,snmp_port,community_or_v3_user,v3_auth_proto,v3_auth_pass,v3_priv_proto,v3_priv_pass',
            'br-bulk-rtr01,192.168.50.1,v2c,161,BulkSecretComm!',
            'br-bulk-sw01,192.168.50.2,v3,161,v3user,SHA256,AuthSecret#1,AES,PrivSecret#2',
            '../bad-host,192.168.50.3,v2c,161,public',
            'br-bulk-badip,not-an-ip,v2c,161,public',
            'br-bulk-dup,192.168.50.1,v2c,161,public',
        ]);

        // 1. Dry-run previews valid rows without writing to DB
        $this->post('/plugins/librenms-proxy/devices/import-csv', [
            'proxy_node_id' => $node->id,
            'csv_content' => $csv,
            'dry_run' => '1',
        ])
            ->assertRedirect('/plugins/librenms-proxy?tab=devices')
            ->assertSessionHas('proxy_notice', '[Dry-Run] CSV import on br-bulk: 2 valid row(s), 1 skipped, 2 error(s).');

        self::assertSame(0, ProxyDeviceMap::query()->count());

        // 2. Real import creates the 2 valid rows, encrypts credentials at rest, bumps manifest, queues discovery
        $this->post('/plugins/librenms-proxy/devices/import-csv', [
            'proxy_node_id' => $node->id,
            'csv_content' => $csv,
        ])
            ->assertRedirect('/plugins/librenms-proxy?tab=devices')
            ->assertSessionHas('proxy_notice', 'CSV import on br-bulk: 2 created, 1 skipped, 2 error(s).');

        self::assertSame(2, ProxyDeviceMap::query()->where('proxy_node_id', $node->id)->count());
        self::assertSame(2, ProxyDiscoveryJob::query()->where('proxy_node_id', $node->id)->where('trigger_source', 'csv_import')->count());

        $rawV2 = (string) DB::table('proxy_device_maps')->where('logical_hostname', 'br-bulk-rtr01')->value('snmp_profile');
        $rawV3 = (string) DB::table('proxy_device_maps')->where('logical_hostname', 'br-bulk-sw01')->value('snmp_profile');
        self::assertStringNotContainsString('BulkSecretComm!', $rawV2);
        self::assertStringContainsString(EncryptedSnmpProfileCast::ENCRYPTED_PREFIX, $rawV2);
        self::assertStringNotContainsString('AuthSecret#1', $rawV3);
        self::assertStringNotContainsString('PrivSecret#2', $rawV3);
    }

    public function test_rfc1918_subnet_scan_guard_signed_relay_and_selective_candidate_enrollment(): void
    {
        $token = 'lnp_scan_tok';
        $secret = 'scan_signing_secret_xyz';

        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => 'Scan Branch',
            'site_code' => 'br-scan',
            'tier' => 'micro',
            'token_hash' => hash('sha256', $token),
            'signing_secret' => $secret,
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'status' => 'online',
        ]);

        // 1. Non-RFC1918 and oversized CIDRs must be rejected strictly
        foreach (['8.8.8.0/24', '169.254.169.0/24', '127.0.0.0/24', '10.0.0.0/16'] as $badCidr) {
            $this->post('/plugins/librenms-proxy/scans', [
                'proxy_node_id' => $node->id,
                'cidr' => $badCidr,
                'snmp_version' => 'v2c',
                'community' => 'ro-scan',
            ])->assertSessionHasErrors('cidr');
        }
        self::assertSame(0, ProxySubnetScan::query()->count());

        // 2. Valid RFC1918 /24 scan queues with encrypted credentials
        $this->post('/plugins/librenms-proxy/scans', [
            'proxy_node_id' => $node->id,
            'cidr' => '192.168.88.5/24',
            'snmp_version' => 'v2c',
            'snmp_port' => 161,
            'community' => 'ScanCommSecret!',
        ])->assertRedirect('/plugins/librenms-proxy?tab=devices');

        /** @var ProxySubnetScan $scan */
        $scan = ProxySubnetScan::query()->firstOrFail();
        self::assertSame('192.168.88.0/24', $scan->cidr);
        $rawProfile = (string) DB::table('proxy_subnet_scans')->where('id', $scan->id)->value('snmp_profile');
        self::assertStringNotContainsString('ScanCommSecret!', $rawProfile);
        self::assertStringContainsString(EncryptedSnmpProfileCast::ENCRYPTED_PREFIX, $rawProfile);

        // 3. Agent polls /api/proxy/v1/scans/poll and receives decrypted job
        $authHeaders = [
            'Authorization' => 'Bearer '.$token,
            'X-Proxy-Id' => $node->proxy_uuid,
        ];
        $poll = $this->postJson('/api/proxy/v1/scans/poll', [], $authHeaders)
            ->assertOk()
            ->assertJsonPath('status', 'scan_assigned')
            ->assertJsonPath('scan.cidr', '192.168.88.0/24')
            ->assertJsonPath('scan.credentials.community', 'ScanCommSecret!');

        // Second poll returns 204 (no duplicate dispatch)
        $this->postJson('/api/proxy/v1/scans/poll', [], $authHeaders)->assertStatus(204);

        // 4. Agent posts HMAC-signed scan result back to /api/proxy/v1/scans/result
        $resultBody = json_encode([
            'scan_id' => $scan->id,
            'status' => 'ok',
            'candidates' => [
                ['ip' => '192.168.88.1', 'sys_name' => 'gw-branch', 'sys_descr' => 'RouterOS RB5009', 'os' => 'routeros'],
                ['ip' => '192.168.88.2', 'sys_name' => 'sw-access', 'sys_descr' => 'Cisco IOS', 'os' => 'ios'],
            ],
        ], JSON_THROW_ON_ERROR);

        $verifier = new HmacChainVerifier;
        $sig = 'sha256='.$verifier->signChainHash($secret, $verifier->computePayloadHash($resultBody));

        // Unsigned/bad signature rejected with 401
        $this->call('POST', '/api/proxy/v1/scans/result', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_X_PROXY_ID' => $node->proxy_uuid,
            'HTTP_X_PROXY_SIGNATURE' => 'sha256='.str_repeat('0', 64),
        ], $resultBody)->assertStatus(401);

        // Valid signed result persists candidates
        $this->call('POST', '/api/proxy/v1/scans/result', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_X_PROXY_ID' => $node->proxy_uuid,
            'HTTP_X_PROXY_SIGNATURE' => $sig,
        ], $resultBody)
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('candidate_count', 2);

        // 5. Admin selectively enrolls ONLY 192.168.88.1 (zero blind auto-enroll!)
        $this->post("/plugins/librenms-proxy/scans/{$scan->id}/enroll", [
            'selected_ips' => ['192.168.88.1'],
        ])->assertRedirect('/plugins/librenms-proxy?tab=devices');

        self::assertSame(1, ProxyDeviceMap::query()->where('proxy_node_id', $node->id)->count());
        $enrolled = ProxyDeviceMap::query()->where('target_ip', '192.168.88.1')->firstOrFail();
        self::assertSame('br-scan-gw-branch', $enrolled->logical_hostname);
        self::assertSame('ScanCommSecret!', $enrolled->snmp_profile['credentials']['community'] ?? null);
        self::assertSame(1, ProxyDiscoveryJob::query()->where('proxy_device_map_id', $enrolled->id)->where('trigger_source', 'subnet_scan')->count());

        // 6. Heartbeat exposes opt-in auto_update target version & sha256 when configured
        config()->set('librenms-proxy.auto_update_target_version', '0.7.0');
        config()->set('librenms-proxy.auto_update_target_sha256', str_repeat('a', 64));

        $this->postJson('/api/proxy/v1/heartbeat', [
            'agent_epoch' => time(),
            'agent_version' => '0.6.0',
        ], $authHeaders)
            ->assertOk()
            ->assertJsonPath('target_agent_version', '0.7.0')
            ->assertJsonPath('target_agent_sha256', str_repeat('a', 64));
    }
}
