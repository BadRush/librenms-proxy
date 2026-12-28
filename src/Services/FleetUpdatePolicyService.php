<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Models\ProxyNode;
use Composer\InstalledVersions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Centralized Agent Auto-Update Policy Engine.
 *
 * Resolves the effective target agent version per ProxyNode using the
 * global fleet policy stored in `proxy_settings` combined with each
 * proxy's individual `update_policy` (`auto`, `canary`, or `paused`).
 */
final class FleetUpdatePolicyService
{
    public const MODE_PAUSED = 'paused';

    public const MODE_CANARY = 'canary';

    public const MODE_FOLLOW_PLUGIN = 'follow_plugin';

    public const MODE_PINNED = 'pinned';

    public const KEY_MODE = 'fleet_update_mode';

    public const KEY_PINNED_VERSION = 'fleet_pinned_version';

    public const KEY_PINNED_SHA256 = 'fleet_pinned_sha256';

    /**
     * @var list<string>
     */
    public const VALID_MODES = [
        self::MODE_PAUSED,
        self::MODE_CANARY,
        self::MODE_FOLLOW_PLUGIN,
        self::MODE_PINNED,
    ];

    /**
     * Detect the currently installed `badrush/librenms-proxy` SemVer version.
     *
     * Uses Composer's InstalledVersions in production LibreNMS installs (so
     * nightly `daily.sh` updates are detected automatically) and falls back
     * to `recommended_agent_version` in standalone/dev environments.
     */
    public function installedPluginVersion(): string
    {
        if (
            class_exists(InstalledVersions::class)
            && InstalledVersions::isInstalled('badrush/librenms-proxy')
        ) {
            $pretty = InstalledVersions::getPrettyVersion('badrush/librenms-proxy');
            if (is_string($pretty)) {
                $normalized = $this->normalizeSemver($pretty);
                if ($normalized !== '') {
                    return $normalized;
                }
            }
        }

        $fallback = $this->normalizeSemver((string) config('librenms-proxy.recommended_agent_version', '0.9.1'));

        return $fallback !== '' ? $fallback : '0.9.1';
    }

    /**
     * Read the active global agent auto-update policy.
     *
     * @return array{
     *     mode: string,
     *     pinned_version: string,
     *     pinned_sha256: string,
     *     installed_version: string,
     *     effective_version: string,
     *     source: 'database'|'env'|'default'
     * }
     */
    public function getGlobalPolicy(): array
    {
        $installed = $this->installedPluginVersion();

        $dbValues = $this->readSettings([
            self::KEY_MODE,
            self::KEY_PINNED_VERSION,
            self::KEY_PINNED_SHA256,
        ]);

        if (array_key_exists(self::KEY_MODE, $dbValues) && $dbValues[self::KEY_MODE] !== null) {
            $mode = in_array($dbValues[self::KEY_MODE], self::VALID_MODES, true)
                ? $dbValues[self::KEY_MODE]
                : self::MODE_PAUSED;
            $pinnedVersion = $this->normalizeSemver((string) ($dbValues[self::KEY_PINNED_VERSION] ?? ''));
            $pinnedSha256 = $this->normalizeSha256((string) ($dbValues[self::KEY_PINNED_SHA256] ?? ''));

            return [
                'mode' => $mode,
                'pinned_version' => $pinnedVersion,
                'pinned_sha256' => $pinnedSha256,
                'installed_version' => $installed,
                'effective_version' => $this->computeEffectiveVersion($mode, $installed, $pinnedVersion),
                'source' => 'database',
            ];
        }

        // Backward compatibility: honor explicit .env target when DB has no setting yet
        $envTarget = $this->normalizeSemver((string) config('librenms-proxy.auto_update_target_version', ''));
        if ($envTarget !== '') {
            $envSha = $this->normalizeSha256((string) config('librenms-proxy.auto_update_target_sha256', ''));

            return [
                'mode' => self::MODE_PINNED,
                'pinned_version' => $envTarget,
                'pinned_sha256' => $envSha,
                'installed_version' => $installed,
                'effective_version' => $envTarget,
                'source' => 'env',
            ];
        }

        return [
            'mode' => self::MODE_PAUSED,
            'pinned_version' => '',
            'pinned_sha256' => '',
            'installed_version' => $installed,
            'effective_version' => '',
            'source' => 'default',
        ];
    }

    /**
     * Persist the global agent auto-update policy into `proxy_settings`.
     */
    public function saveGlobalPolicy(string $mode, ?string $pinnedVersion = null, ?string $pinnedSha256 = null): void
    {
        if (! Schema::hasTable('proxy_settings')) {
            return;
        }

        $safeMode = in_array($mode, self::VALID_MODES, true) ? $mode : self::MODE_PAUSED;
        $cleanVersion = $this->normalizeSemver((string) ($pinnedVersion ?? ''));
        $cleanSha = $this->normalizeSha256((string) ($pinnedSha256 ?? ''));

        $now = now();
        $rows = [
            ['key' => self::KEY_MODE, 'value' => $safeMode, 'created_at' => $now, 'updated_at' => $now],
            ['key' => self::KEY_PINNED_VERSION, 'value' => $cleanVersion, 'created_at' => $now, 'updated_at' => $now],
            ['key' => self::KEY_PINNED_SHA256, 'value' => $cleanSha, 'created_at' => $now, 'updated_at' => $now],
        ];

        DB::table('proxy_settings')->upsert($rows, ['key'], ['value', 'updated_at']);
    }

    /**
     * Resolve the target agent version & optional SHA-256 to announce on `/heartbeat` for a node.
     *
     * @return array{version: string, sha256: string}
     */
    public function resolveTargetForNode(ProxyNode $node): array
    {
        $policy = $this->getGlobalPolicy();
        $nodePolicy = $this->normalizeNodePolicy($node->update_policy ?? null);

        if ($policy['mode'] === self::MODE_PAUSED || $nodePolicy === ProxyNode::UPDATE_POLICY_PAUSED) {
            return ['version' => '', 'sha256' => ''];
        }

        if ($policy['mode'] === self::MODE_CANARY && $nodePolicy !== ProxyNode::UPDATE_POLICY_CANARY) {
            return ['version' => '', 'sha256' => ''];
        }

        if ($policy['mode'] === self::MODE_PINNED) {
            return [
                'version' => $policy['pinned_version'],
                'sha256' => $policy['pinned_sha256'],
            ];
        }

        // follow_plugin (for auto/canary nodes) or canary (for canary nodes)
        return [
            'version' => $policy['installed_version'],
            'sha256' => '',
        ];
    }

    public function normalizeNodePolicy(?string $policy): string
    {
        $val = strtolower(trim((string) ($policy ?? '')));

        return in_array($val, ProxyNode::VALID_UPDATE_POLICIES, true)
            ? $val
            : ProxyNode::UPDATE_POLICY_AUTO;
    }

    public function normalizeSemver(string $raw): string
    {
        $clean = ltrim(trim($raw), 'vV');
        if (preg_match('/^\d+\.\d+\.\d+$/', $clean) !== 1) {
            return '';
        }

        return $clean;
    }

    private function normalizeSha256(string $raw): string
    {
        $clean = strtolower(trim($raw));
        if (preg_match('/^[a-f0-9]{64}$/', $clean) !== 1) {
            return '';
        }

        return $clean;
    }

    private function computeEffectiveVersion(string $mode, string $installed, string $pinned): string
    {
        return match ($mode) {
            self::MODE_CANARY, self::MODE_FOLLOW_PLUGIN => $installed,
            self::MODE_PINNED => $pinned,
            default => '',
        };
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string|null>
     */
    private function readSettings(array $keys): array
    {
        if (! Schema::hasTable('proxy_settings')) {
            return [];
        }

        $result = [];
        $rows = DB::table('proxy_settings')->whereIn('key', $keys)->get(['key', 'value']);
        foreach ($rows as $row) {
            $result[(string) $row->key] = $row->value !== null ? (string) $row->value : null;
        }

        return $result;
    }
}
