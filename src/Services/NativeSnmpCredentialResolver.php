<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Models\ProxyDeviceMap;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Resolves effective SNMP credentials, version, and port for a proxy-managed device.
 *
 * Resolution priority:
 * 1. Explicit custom override stored in `proxy_device_maps.snmp_profile['credentials']`
 *    (used for Shared IP / NAT devices configured directly in the plugin UI).
 * 2. Native LibreNMS 26.11+ `device_polling_methods` (`method_type = 'snmp'`) +
 *    encrypted `secrets` table (`snmp-community` / `snmp-v3`).
 * 3. Legacy LibreNMS `devices` columns (`community`, `snmpver`, `port`, `authname`, etc.).
 */
final class NativeSnmpCredentialResolver
{
    /**
     * @return array{
     *     snmp_version: string,
     *     snmp_port: int,
     *     credentials: array<string, string>,
     *     source: 'custom'|'native'|'none'
     * }
     */
    public function resolveForDeviceMap(ProxyDeviceMap $map): array
    {
        $profile = $map->snmp_profile ?? [];
        $overrideSource = is_string($profile['credential_source'] ?? null) ? $profile['credential_source'] : null;
        $customCreds = $this->normalizeCredentials(
            is_array($profile['credentials'] ?? null) ? $profile['credentials'] : []
        );

        // If custom credentials were explicitly stored (e.g. Shared IP modal or custom override),
        // prefer them unless the map is explicitly marked native-synced without override.
        if ($customCreds !== [] && ($overrideSource === 'custom' || $map->device_id === null)) {
            return [
                'snmp_version' => $this->normalizeVersion($map->snmp_version),
                'snmp_port' => max(1, $map->snmp_port),
                'credentials' => $customCreds,
                'source' => 'custom',
            ];
        }

        if ($map->device_id !== null) {
            $native = $this->resolveFromNativeLibreNms($map->device_id);
            if ($native !== null && $native['credentials'] !== []) {
                return [
                    'snmp_version' => $native['snmp_version'],
                    'snmp_port' => $native['snmp_port'],
                    'credentials' => $native['credentials'],
                    'source' => 'native',
                ];
            }
        }

        if ($customCreds !== []) {
            return [
                'snmp_version' => $this->normalizeVersion($map->snmp_version),
                'snmp_port' => max(1, $map->snmp_port),
                'credentials' => $customCreds,
                'source' => $overrideSource === 'native' ? 'native' : 'custom',
            ];
        }

        return [
            'snmp_version' => $this->normalizeVersion($map->snmp_version),
            'snmp_port' => max(1, $map->snmp_port),
            'credentials' => [],
            'source' => 'none',
        ];
    }

    /**
     * Read SNMP configuration & decrypted credentials for a native LibreNMS device_id.
     *
     * @return array{
     *     snmp_version: string,
     *     snmp_port: int,
     *     credentials: array<string, string>
     * }|null
     */
    public function resolveFromNativeLibreNms(int $deviceId): ?array
    {
        // 1. LibreNMS 26.11+ (`device_polling_methods` + `secrets`)
        if (Schema::hasTable('device_polling_methods') && Schema::hasTable('secrets')) {
            $method = DB::table('device_polling_methods')
                ->where('device_id', $deviceId)
                ->where('method_type', 'snmp')
                ->where('enabled', 1)
                ->first();

            if ($method !== null) {
                $settings = is_string($method->settings ?? null)
                    ? json_decode($method->settings, true)
                    : (is_array($method->settings ?? null) ? $method->settings : []);
                if (! is_array($settings)) {
                    $settings = [];
                }

                $port = is_numeric($settings['port'] ?? null) ? max(1, (int) $settings['port']) : 161;
                $version = $this->normalizeVersion(is_string($settings['version'] ?? null) ? $settings['version'] : 'v2c');
                $credentials = [];

                $secretId = is_numeric($method->secret_id ?? null) ? (int) $method->secret_id : null;
                if ($secretId !== null && $secretId > 0) {
                    $secretRow = DB::table('secrets')->where('id', $secretId)->first();
                    if ($secretRow !== null) {
                        $secretType = is_string($secretRow->secret_type ?? null) ? $secretRow->secret_type : '';
                        $decoded = $this->decodeSecretData($secretRow->data ?? null);

                        if ($secretType === 'snmp-v3') {
                            $version = 'v3';
                            $credentials = $this->extractV3Credentials($decoded);
                        } elseif ($secretType === 'snmp-community') {
                            if ($version === 'v3') {
                                $version = 'v2c';
                            }
                            $community = is_string($decoded['community'] ?? null) ? trim($decoded['community']) : '';
                            if ($community !== '') {
                                $credentials = ['community' => $community];
                            }
                        }
                    }
                }

                return [
                    'snmp_version' => $version,
                    'snmp_port' => $port,
                    'credentials' => $credentials,
                ];
            }
        }

        // 2. Legacy LibreNMS `devices` columns fallback (25.x / 26.0-26.8 / legacy test schemas)
        if (Schema::hasTable('devices') && Schema::hasColumn('devices', 'snmpver')) {
            $row = DB::table('devices')->where('device_id', $deviceId)->first();
            if ($row !== null) {
                $version = $this->normalizeVersion(is_string($row->snmpver ?? null) ? $row->snmpver : 'v2c');
                $port = is_numeric($row->port ?? null) ? max(1, (int) $row->port) : 161;
                $credentials = $version === 'v3'
                    ? $this->extractV3Credentials([
                        'authname' => $row->authname ?? null,
                        'authlevel' => $row->authlevel ?? null,
                        'authalgo' => $row->authalgo ?? null,
                        'authpass' => $row->authpass ?? null,
                        'cryptoalgo' => $row->cryptoalgo ?? null,
                        'cryptopass' => $row->cryptopass ?? null,
                    ])
                    : array_filter([
                        'community' => is_string($row->community ?? null) ? trim($row->community) : '',
                    ], static fn (string $v): bool => $v !== '');

                return [
                    'snmp_version' => $version,
                    'snmp_port' => $port,
                    'credentials' => $credentials,
                ];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeSecretData(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        // Native LibreNMS `EncryptedSecret` uses Laravel `encrypt(json_encode($data))`
        try {
            $decrypted = Crypt::decrypt($raw);
            if (is_string($decrypted)) {
                $parsed = json_decode($decrypted, true);
                if (is_array($parsed)) {
                    return $parsed;
                }
            }
            if (is_array($decrypted)) {
                return $decrypted;
            }
        } catch (Throwable) {
            // Fall through to plain JSON check for unencrypted test fixtures
        }

        $plain = json_decode($raw, true);

        return is_array($plain) ? $plain : [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function extractV3Credentials(array $data): array
    {
        return array_filter([
            'username' => is_string($data['authname'] ?? null) ? trim($data['authname']) : '',
            'auth_level' => is_string($data['authlevel'] ?? null) ? trim($data['authlevel']) : '',
            'auth_proto' => is_string($data['authalgo'] ?? null) ? trim($data['authalgo']) : '',
            'auth_pass' => is_string($data['authpass'] ?? null) ? (string) $data['authpass'] : '',
            'priv_proto' => is_string($data['cryptoalgo'] ?? null) ? trim($data['cryptoalgo']) : '',
            'priv_pass' => is_string($data['cryptopass'] ?? null) ? (string) $data['cryptopass'] : '',
        ], static fn (string $v): bool => $v !== '');
    }

    /**
     * @param  array<mixed, mixed>  $raw
     * @return array<string, string>
     */
    private function normalizeCredentials(array $raw): array
    {
        $out = [];
        foreach ($raw as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $str = (string) $v;
                if ($str !== '') {
                    $out[$k] = $str;
                }
            }
        }

        return $out;
    }

    private function normalizeVersion(string $version): string
    {
        $v = strtolower(trim($version));

        return $v === 'v3' ? 'v3' : 'v2c';
    }
}
