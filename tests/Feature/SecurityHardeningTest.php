<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Tests\TestCase;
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
}
