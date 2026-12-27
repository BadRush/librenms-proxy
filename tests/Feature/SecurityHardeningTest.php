<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Casts\EncryptedSnmpProfileCast;
use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Services\ManifestCompiler;
use BadRush\Proxy\Services\NativeSnmpCredentialResolver;
use BadRush\Proxy\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SecurityHardeningTest extends TestCase
{
    public function test_rejects_gzip_bomb_with_413_payload_too_large(): void
    {
        $token = 'lnp_gzip_bomb_token';
        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => 'Security Lab',
            'site_code' => 'br-sec-lab',
            'tier' => 'micro',
            'token_hash' => hash('sha256', $token),
            'signing_secret' => 'sec-signing-secret',
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'status' => 'online',
        ]);

        // Set cap to 64 KiB and send a ~300-byte gzip payload expanding to 200 KiB
        config()->set('librenms-proxy.max_ingest_bytes', 65536);
        $hugePayload = str_repeat('A', 200 * 1024);
        $compressed = gzencode($hugePayload);
        $this->assertIsString($compressed);
        $this->assertLessThan(4096, strlen($compressed));

        $this->call(
            'POST',
            '/api/proxy/v1/ingest',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_CONTENT_ENCODING' => 'gzip',
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'HTTP_X_PROXY_ID' => $node->proxy_uuid,
                'HTTP_X_PROXY_TIMESTAMP' => (string) time(),
                'HTTP_X_PROXY_SEQ' => '1',
                'HTTP_X_PROXY_SIGNATURE' => 'sha256='.str_repeat('0', 64),
            ],
            $compressed
        )
            ->assertStatus(413)
            ->assertJsonPath('error', 'payload_too_large');
    }

    public function test_auto_revokes_previous_token_after_first_request_with_new_rotated_token(): void
    {
        $oldToken = 'lnp_old_token_before_rotation';
        $newToken = 'lnp_new_token_after_rotation';

        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => 'Rotation Branch',
            'site_code' => 'br-rot',
            'tier' => 'micro',
            'token_hash' => hash('sha256', $newToken),
            'previous_token_hash' => hash('sha256', $oldToken),
            'token_grace_until' => now()->addHours(24),
            'signing_secret' => 'rot-secret',
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'status' => 'online',
        ]);

        // 1. Old token still accepted during grace window before agent upgrades
        $this->withHeaders([
            'Authorization' => 'Bearer '.$oldToken,
            'X-Proxy-Id' => $node->proxy_uuid,
        ])
            ->postJson('/api/proxy/v1/heartbeat', ['agent_epoch' => time()])
            ->assertOk();

        $node->refresh();
        $this->assertNotNull($node->previous_token_hash);

        // 2. First request using NEW token succeeds AND auto-revokes previous_token_hash
        $this->withHeaders([
            'Authorization' => 'Bearer '.$newToken,
            'X-Proxy-Id' => $node->proxy_uuid,
        ])
            ->postJson('/api/proxy/v1/heartbeat', ['agent_epoch' => time()])
            ->assertOk();

        $node->refresh();
        $this->assertNull($node->previous_token_hash);
        $this->assertNull($node->token_grace_until);
        $this->assertDatabaseHas('proxy_offline_events', [
            'proxy_node_id' => $node->id,
            'event_type' => 'token_rotation_completed',
        ]);

        // 3. Old token is immediately rejected with 401
        $this->withHeaders([
            'Authorization' => 'Bearer '.$oldToken,
            'X-Proxy-Id' => $node->proxy_uuid,
        ])
            ->postJson('/api/proxy/v1/heartbeat', ['agent_epoch' => time()])
            ->assertStatus(401);
    }

    public function test_health_check_command_and_topbar_fallback_view(): void
    {
        $this->assertTrue(view()->exists('menu.custom'));

        $this->artisan('librenms-proxy:health', ['--json' => true])
            ->expectsOutputToContain('"tables_ready": true')
            ->assertExitCode(0);
    }

    public function test_encrypts_custom_snmp_credentials_at_rest_and_reads_legacy_plaintext_compatibly(): void
    {
        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => 'SNMP Encryption Branch',
            'site_code' => 'br-snmp-enc',
            'tier' => 'micro',
            'token_hash' => hash('sha256', 'lnp_enc_token'),
            'signing_secret' => 'enc-signing-secret',
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'status' => 'online',
        ]);

        // 1. SNMPv2c custom community must be encrypted inside JSON at rest
        $v2Map = ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'logical_hostname' => 'br-enc-v2',
            'target_ip' => '192.168.10.1',
            'snmp_version' => 'v2c',
            'snmp_profile' => [
                'credential_source' => 'custom',
                'credentials' => [
                    'community' => 'SuperSecretComm!2026',
                ],
            ],
        ]);

        // 2. SNMPv3 auth_pass and priv_pass must be encrypted while non-sensitive fields stay readable
        $v3Map = ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'logical_hostname' => 'br-enc-v3',
            'target_ip' => '192.168.10.2',
            'snmp_version' => 'v3',
            'snmp_profile' => [
                'credential_source' => 'custom',
                'credentials' => [
                    'username' => 'noc-v3-user',
                    'auth_proto' => 'SHA256',
                    'auth_pass' => 'AuthPass#Secret99',
                    'priv_proto' => 'AES',
                    'priv_pass' => 'PrivPass#Secret88',
                ],
            ],
        ]);

        $rawV2 = (string) DB::table('proxy_device_maps')->where('id', $v2Map->id)->value('snmp_profile');
        $rawV3 = (string) DB::table('proxy_device_maps')->where('id', $v3Map->id)->value('snmp_profile');

        $this->assertStringNotContainsString('SuperSecretComm!2026', $rawV2);
        $this->assertStringContainsString(EncryptedSnmpProfileCast::ENCRYPTED_PREFIX, $rawV2);
        $this->assertStringContainsString('"credential_source":"custom"', $rawV2);

        $this->assertStringNotContainsString('AuthPass#Secret99', $rawV3);
        $this->assertStringNotContainsString('PrivPass#Secret88', $rawV3);
        $this->assertStringContainsString('noc-v3-user', $rawV3);
        $this->assertStringContainsString(EncryptedSnmpProfileCast::ENCRYPTED_PREFIX, $rawV3);

        // Decryption works transparently through Eloquent, NativeSnmpCredentialResolver, and ManifestCompiler
        /** @var NativeSnmpCredentialResolver $resolver */
        $resolver = $this->app->make(NativeSnmpCredentialResolver::class);
        $resolvedV2 = $resolver->resolveForDeviceMap($v2Map->fresh() ?? $v2Map);
        $resolvedV3 = $resolver->resolveForDeviceMap($v3Map->fresh() ?? $v3Map);

        $this->assertSame('SuperSecretComm!2026', $resolvedV2['credentials']['community'] ?? null);
        $this->assertSame('AuthPass#Secret99', $resolvedV3['credentials']['auth_pass'] ?? null);
        $this->assertSame('PrivPass#Secret88', $resolvedV3['credentials']['priv_pass'] ?? null);

        /** @var ManifestCompiler $compiler */
        $compiler = $this->app->make(ManifestCompiler::class);
        $manifest = $compiler->compile($node);
        $this->assertSame('SuperSecretComm!2026', $manifest['devices'][0]['credentials']['community'] ?? null);
        $this->assertSame('AuthPass#Secret99', $manifest['devices'][1]['credentials']['auth_pass'] ?? null);

        // 3. Backward compatibility: legacy v0.4.0 plaintext JSON rows remain readable
        $legacyId = DB::table('proxy_device_maps')->insertGetId([
            'proxy_node_id' => $node->id,
            'logical_hostname' => 'br-enc-legacy',
            'target_ip' => '192.168.10.3',
            'snmp_port' => 161,
            'snmp_version' => 'v2c',
            'snmp_profile' => json_encode([
                'credential_source' => 'custom',
                'credentials' => ['community' => 'legacy-plain-comm'],
            ], JSON_THROW_ON_ERROR),
            'icmp_enabled' => true,
            'os_sn_probe_enabled' => true,
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $legacyMap = ProxyDeviceMap::query()->findOrFail($legacyId);
        $resolvedLegacy = $resolver->resolveForDeviceMap($legacyMap);
        $this->assertSame('legacy-plain-comm', $resolvedLegacy['credentials']['community'] ?? null);
    }
}
