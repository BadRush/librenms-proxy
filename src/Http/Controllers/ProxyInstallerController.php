<?php

declare(strict_types=1);

namespace BadRush\Proxy\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves the idempotent Plug-and-Play (PnP) branch installer script and optional
 * Central-hosted static agent binaries (for intranet / air-gapped branch VPS).
 */
final class ProxyInstallerController extends Controller
{
    public function installScript(): Response
    {
        $path = dirname(__DIR__, 3).'/deploy/install-proxy.sh';
        if (! is_file($path)) {
            abort(404, 'Installer script not found.');
        }

        $content = file_get_contents($path);
        if ($content === false) {
            abort(500, 'Unable to read installer script.');
        }

        return response($content, 200, [
            'Content-Type' => 'text/x-shellscript; charset=utf-8',
            'Cache-Control' => 'no-cache',
        ]);
    }

    public function agentBinary(string $artifact): BinaryFileResponse|Response
    {
        $isChecksum = false;
        $arch = $artifact;

        if (str_ends_with($artifact, '.sha256')) {
            $isChecksum = true;
            $arch = substr($artifact, 0, -7);
        }

        if (! in_array($arch, ['amd64', 'arm64'], true)) {
            abort(404, 'Unsupported architecture.');
        }

        $filename = 'librenms-proxy-agent-linux-'.$arch;
        $filePath = $this->resolveBinaryPath($filename);

        if ($filePath === null) {
            abort(404, 'Agent binary not mirrored on Central.');
        }

        if ($isChecksum) {
            $sha = hash_file('sha256', $filePath);
            if ($sha === false) {
                abort(500, 'Failed to compute binary checksum.');
            }

            return response(sprintf("%s  %s\n", $sha, $filename), 200, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Cache-Control' => 'no-cache',
            ]);
        }

        return response()->file($filePath, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    private function resolveBinaryPath(string $filename): ?string
    {
        $candidates = [];

        $configured = config('librenms-proxy.agent_binary_dir');
        if (is_string($configured) && trim($configured) !== '') {
            $candidates[] = rtrim($configured, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$filename;
        }

        // Plugin local build directory (useful in Live E2E and self-hosted VCS installs)
        $candidates[] = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'agent'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.$filename;

        // LibreNMS persistent storage mirror directory
        $candidates[] = storage_path('app/librenms-proxy/bin/'.$filename);

        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }
}
