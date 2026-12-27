<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Feature;

use BadRush\Proxy\Tests\TestCase;

final class ProxyInstallerTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('librenms-proxy.web_middleware', ['web']);
    }

    public function test_serves_pnp_install_script_and_mirrored_agent_binary_with_checksum(): void
    {
        $scriptResp = $this->get('/api/proxy/v1/install.sh');
        $scriptResp->assertOk();
        $this->assertStringContainsString('text/x-shellscript', (string) $scriptResp->headers->get('Content-Type'));
        $scriptResp->assertSee('#!/usr/bin/env sh', false);
        $scriptResp->assertSee('librenms-proxy-agent', false);
        $scriptResp->assertSee('BIN_DIR="${DATA_DIR}/bin"', false);
        $scriptResp->assertSee('ln -sfn "$BIN_PATH" "$BIN_SYMLINK"', false);
        $scriptResp->assertSee('Restart=always', false);

        // Create temporary fake binary mirror directory to test mirror + checksum
        $tmpDir = sys_get_temp_dir().'/lnp_mirror_'.uniqid();
        mkdir($tmpDir, 0755, true);
        $fakeBin = $tmpDir.'/librenms-proxy-agent-linux-amd64';
        file_put_contents($fakeBin, 'fake-elf-binary-payload-v0.3.0');
        config()->set('librenms-proxy.agent_binary_dir', $tmpDir);

        try {
            $binResp = $this->get('/api/proxy/v1/agent-binary/amd64');
            $binResp->assertOk();

            $shaResp = $this->get('/api/proxy/v1/agent-binary/amd64.sha256');
            $shaResp->assertOk();
            $expectedSha = hash('sha256', 'fake-elf-binary-payload-v0.3.0');
            $this->assertSame($expectedSha."  librenms-proxy-agent-linux-amd64\n", $shaResp->getContent());

            // Unsupported architecture or traversal rejected
            $this->get('/api/proxy/v1/agent-binary/mips')->assertNotFound();
            $this->get('/api/proxy/v1/agent-binary/..%2Fcomposer.json')->assertNotFound();
        } finally {
            @unlink($fakeBin);
            @rmdir($tmpDir);
        }
    }

    public function test_ui_provisioning_renders_true_pnp_systemd_and_docker_blocks(): void
    {
        $create = $this->followingRedirects()->post('https://nms.isp.local/plugins/librenms-proxy/nodes', [
            'name' => 'Surabaya Probe',
            'site_code' => 'br-sby-vps',
            'tier' => 'micro',
            'poll_interval_sec' => 300,
            'retention_days' => 14,
            'max_disk_mb' => 1024,
        ]);

        $create->assertOk();
        $create->assertSee('Copy Script', false);
        $create->assertSee('https://nms.isp.local/api/proxy/v1/install.sh', false);
        $create->assertSee('cat > compose.yaml');
        $create->assertSee('net.ipv4.ping_group_range: "0 2147483647"', false);
        $create->assertSee('docker compose up -d', false);
    }
}
