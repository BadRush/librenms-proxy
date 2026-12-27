<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxySubnetScan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Bulk device onboarding service supporting validated CSV batch imports and
 * outbound RFC1918-restricted subnet discovery scans (max /24 per job).
 */
final class BulkDeviceOnboardingService
{
    private const HOSTNAME_REGEX = '/^[A-Za-z0-9](?:[A-Za-z0-9._-]{0,189}[A-Za-z0-9])?$/';

    public function __construct(
        private readonly PollerGroupSyncService $pollerGroupSync,
        private readonly ReverseSnmpRelayService $discoveryRelay,
        private readonly NativeYamlDiscoveryCompiler $yamlCompiler = new NativeYamlDiscoveryCompiler,
    ) {}

    /**
     * Validate that an IPv4 CIDR lies strictly inside RFC1918 private address space
     * (10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16) with prefix /24..32 (max 254 hosts).
     *
     * @return array{cidr: string, host_count: int}
     */
    public function validateRfc1918Cidr(string $rawCidr): array
    {
        $trimmed = trim($rawCidr);
        if (! str_contains($trimmed, '/')) {
            throw new InvalidArgumentException('CIDR must include prefix length (e.g. 192.168.10.0/24).');
        }

        [$ipStr, $prefixStr] = explode('/', $trimmed, 2);
        if (! ctype_digit($prefixStr)) {
            throw new InvalidArgumentException('Invalid CIDR prefix length.');
        }

        $prefix = (int) $prefixStr;
        if ($prefix < 24 || $prefix > 32) {
            throw new InvalidArgumentException('Subnet scan prefix must be between /24 and /32 (max 254 hosts per job).');
        }

        if (filter_var($ipStr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new InvalidArgumentException('Only IPv4 RFC1918 CIDRs are supported for subnet scanning.');
        }

        $ipLong = ip2long($ipStr);
        if ($ipLong === false) {
            throw new InvalidArgumentException('Invalid IPv4 address.');
        }

        $mask = $prefix === 32 ? 0xFFFFFFFF : ((0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF);
        $network = ($ipLong & $mask) & 0xFFFFFFFF;
        $broadcast = ($network | (~$mask & 0xFFFFFFFF)) & 0xFFFFFFFF;

        if (! $this->isRfc1918Unsigned($network) || ! $this->isRfc1918Unsigned($broadcast)) {
            throw new InvalidArgumentException('Subnet scan CIDR must be strictly within RFC1918 private space (10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16).');
        }

        $totalIps = ($broadcast - $network) + 1;
        $hostCount = $prefix >= 31 ? $totalIps : max(1, $totalIps - 2);
        $normalizedCidr = sprintf('%s/%d', long2ip($network), $prefix);

        return [
            'cidr' => $normalizedCidr,
            'host_count' => $hostCount,
        ];
    }

    /**
     * Parse and import branch devices from CSV text.
     * Columns: logical_hostname,target_ip,snmp_version,snmp_port,community_or_v3_user,v3_auth_proto,v3_auth_pass,v3_priv_proto,v3_priv_pass
     *
     * @return array{
     *     created: int,
     *     skipped: int,
     *     errors: list<string>,
     *     preview: list<array{logical_hostname: string, target_ip: string, snmp_version: string, snmp_port: int}>
     * }
     */
    public function importCsv(ProxyNode $node, string $csvContent, bool $dryRun = false): array
    {
        $lines = preg_split('/\R/', trim($csvContent)) ?: [];
        $created = 0;
        $skipped = 0;
        $errors = [];
        $preview = [];

        $existingHosts = ProxyDeviceMap::query()->pluck('logical_hostname')->all();
        $existingHostSet = array_fill_keys(array_map('strtolower', $existingHosts), true);
        $existingBranchIps = ProxyDeviceMap::query()
            ->where('proxy_node_id', $node->id)
            ->pluck('target_ip')
            ->all();
        $existingIpSet = array_fill_keys($existingBranchIps, true);

        $pollerGroupId = ! $dryRun
            ? ($this->pollerGroupSync->ensurePollerGroupForProxy($node) ?? (int) config('librenms-proxy.poller_group_id', 99))
            : null;
        $createdMaps = [];

        foreach ($lines as $idx => $line) {
            $lineNo = $idx + 1;
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            $cols = str_getcsv($trimmed, ',', '"', '');
            $col0 = trim((string) ($cols[0] ?? ''));
            if ($idx === 0 && strtolower($col0) === 'logical_hostname') {
                continue;
            }

            $host = $col0;
            $ip = trim((string) ($cols[1] ?? ''));
            $ver = strtolower(trim((string) ($cols[2] ?? 'v2c'))) ?: 'v2c';
            $portRaw = trim((string) ($cols[3] ?? '161'));
            $port = ctype_digit($portRaw) ? (int) $portRaw : 0;

            if (preg_match(self::HOSTNAME_REGEX, $host) !== 1 || str_contains($host, '..')) {
                $errors[] = "Line {$lineNo}: invalid logical_hostname '{$host}'.";

                continue;
            }
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                $errors[] = "Line {$lineNo}: invalid target_ip '{$ip}'.";

                continue;
            }
            if (! in_array($ver, ['v2c', 'v3'], true)) {
                $errors[] = "Line {$lineNo}: snmp_version must be v2c or v3.";

                continue;
            }
            if ($port < 1 || $port > 65535) {
                $errors[] = "Line {$lineNo}: snmp_port out of range (1-65535).";

                continue;
            }

            $hostKey = strtolower($host);
            if (isset($existingHostSet[$hostKey]) || isset($existingIpSet[$ip])) {
                $skipped++;

                continue;
            }

            $existingHostSet[$hostKey] = true;
            $existingIpSet[$ip] = true;

            $credField = trim((string) ($cols[4] ?? ''));
            $credentials = $ver === 'v3'
                ? array_filter([
                    'username' => $credField,
                    'auth_proto' => strtoupper(trim((string) ($cols[5] ?? 'SHA256'))),
                    'auth_pass' => trim((string) ($cols[6] ?? '')),
                    'priv_proto' => strtoupper(trim((string) ($cols[7] ?? 'AES'))),
                    'priv_pass' => trim((string) ($cols[8] ?? '')),
                ], static fn (string $v): bool => $v !== '')
                : array_filter(['community' => $credField], static fn (string $v): bool => $v !== '');

            $preview[] = [
                'logical_hostname' => $host,
                'target_ip' => $ip,
                'snmp_version' => $ver,
                'snmp_port' => $port,
            ];

            if (! $dryRun) {
                $nativeDeviceId = null;
                if (Schema::hasTable('devices')) {
                    $existingId = DB::table('devices')->where('hostname', $host)->value('device_id');
                    if ($existingId !== null) {
                        $nativeDeviceId = (int) $existingId;
                        DB::table('devices')
                            ->where('device_id', $nativeDeviceId)
                            ->update([
                                'overwrite_ip' => $ip,
                                'poller_group' => $pollerGroupId,
                            ]);
                    }
                }

                $createdMaps[] = ProxyDeviceMap::query()->create([
                    'proxy_node_id' => $node->id,
                    'device_id' => $nativeDeviceId,
                    'logical_hostname' => $host,
                    'target_ip' => $ip,
                    'snmp_port' => $port,
                    'snmp_version' => $ver,
                    'snmp_profile' => [
                        'credentials' => $credentials,
                        'credential_source' => $credentials !== [] ? 'custom' : 'native',
                    ],
                    'icmp_enabled' => true,
                    'os_sn_probe_enabled' => true,
                    'enabled' => true,
                ]);
                $created++;
            }
        }

        if (! $dryRun && $created > 0) {
            ProxyNode::query()->whereKey($node->id)->increment('manifest_version');
            if (config('librenms-proxy.auto_discover_new_devices', true) && Schema::hasTable('proxy_discovery_jobs')) {
                foreach ($createdMaps as $map) {
                    $this->discoveryRelay->enqueueForDevice($map, 'csv_import');
                }
            }
        }

        return [
            'created' => $created,
            'skipped' => $skipped,
            'errors' => $errors,
            'preview' => $preview,
        ];
    }

    /**
     * Queue a bounded RFC1918 outbound subnet scan job for `$node`.
     *
     * @param  array<string, string>  $credentials
     */
    public function queueSubnetScan(
        ProxyNode $node,
        string $cidr,
        string $snmpVersion = 'v2c',
        int $snmpPort = 161,
        array $credentials = [],
    ): ProxySubnetScan {
        $validated = $this->validateRfc1918Cidr($cidr);
        $ver = strtolower(trim($snmpVersion)) === 'v3' ? 'v3' : 'v2c';
        $port = max(1, min(65535, $snmpPort));

        return ProxySubnetScan::query()->create([
            'proxy_node_id' => $node->id,
            'cidr' => $validated['cidr'],
            'snmp_version' => $ver,
            'snmp_port' => $port,
            'snmp_profile' => [
                'credentials' => $credentials,
            ],
            'status' => ProxySubnetScan::STATUS_QUEUED,
            'requested_at' => now(),
        ]);
    }

    /**
     * Atomically claim the next queued subnet scan strictly scoped to `$node`.
     *
     * @return array<string, mixed>|null
     */
    public function claimNextScan(ProxyNode $node): ?array
    {
        return DB::transaction(function () use ($node): ?array {
            ProxySubnetScan::query()
                ->where('proxy_node_id', $node->id)
                ->where('status', ProxySubnetScan::STATUS_DISPATCHED)
                ->where('dispatched_at', '<', now()->subSeconds(300))
                ->update([
                    'status' => ProxySubnetScan::STATUS_FAILED,
                    'completed_at' => now(),
                    'error_message' => 'Subnet scan timed out waiting for proxy result.',
                ]);

            /** @var ProxySubnetScan|null $scan */
            $scan = ProxySubnetScan::query()
                ->where('proxy_node_id', $node->id)
                ->where('status', ProxySubnetScan::STATUS_QUEUED)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($scan === null) {
                return null;
            }

            $scan->forceFill([
                'status' => ProxySubnetScan::STATUS_DISPATCHED,
                'dispatched_at' => now(),
            ])->save();

            $profile = $scan->snmp_profile ?? [];
            $creds = is_array($profile['credentials'] ?? null) ? $profile['credentials'] : [];

            return [
                'scan_id' => $scan->id,
                'cidr' => $scan->cidr,
                'snmp_version' => $scan->snmp_version,
                'snmp_port' => $scan->snmp_port,
                'credentials' => $creds === [] ? (object) [] : $creds,
                'max_workers' => 16,
                'timeout_ms' => 1500,
            ];
        });
    }

    /**
     * Persist verified scan candidates returned by the branch proxy.
     *
     * @param  array<string, mixed>  $payload
     */
    public function applyScanResult(ProxyNode $node, ProxySubnetScan $scan, array $payload): ProxySubnetScan
    {
        $status = strtolower((string) ($payload['status'] ?? 'ok'));
        if ($status !== 'ok') {
            $err = is_string($payload['error'] ?? null) && trim($payload['error']) !== ''
                ? mb_substr(trim($payload['error']), 0, 500)
                : 'Subnet scan failed on branch proxy.';

            $scan->forceFill([
                'status' => ProxySubnetScan::STATUS_FAILED,
                'completed_at' => now(),
                'error_message' => $err,
            ])->save();

            return $scan;
        }

        $rawCandidates = is_array($payload['candidates'] ?? null) ? $payload['candidates'] : [];
        $sanitized = [];

        foreach ($rawCandidates as $cand) {
            if (! is_array($cand)) {
                continue;
            }
            $ip = is_string($cand['ip'] ?? null) ? trim($cand['ip']) : '';
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                continue;
            }
            $sysName = is_string($cand['sys_name'] ?? null) ? mb_substr(trim($cand['sys_name']), 0, 128) : '';
            $sysDescr = is_string($cand['sys_descr'] ?? null) ? mb_substr(trim($cand['sys_descr']), 0, 255) : '';
            $sysOid = is_string($cand['sys_object_id'] ?? null) ? mb_substr(trim($cand['sys_object_id']), 0, 128) : '';
            $detectedOs = $this->yamlCompiler->detectOs($sysOid, $sysDescr)
                ?? (is_string($cand['os'] ?? null) ? mb_substr(trim($cand['os']), 0, 64) : '');

            $sanitized[] = [
                'ip' => $ip,
                'sys_name' => $sysName,
                'sys_descr' => $sysDescr,
                'sys_object_id' => $sysOid,
                'os' => $detectedOs,
            ];
        }

        $scan->forceFill([
            'status' => ProxySubnetScan::STATUS_COMPLETED,
            'results_json' => $sanitized,
            'candidate_count' => count($sanitized),
            'completed_at' => now(),
            'error_message' => null,
        ])->save();

        return $scan;
    }

    /**
     * Enroll admin-selected candidate IPs from a completed scan into `proxy_device_maps`.
     *
     * @param  list<string>  $selectedIps
     * @return array{created: int, skipped: int}
     */
    public function enrollCandidates(ProxyNode $node, ProxySubnetScan $scan, array $selectedIps): array
    {
        $wanted = array_fill_keys(array_map('trim', $selectedIps), true);
        $candidates = $scan->results_json ?? [];
        $profile = $scan->snmp_profile ?? [];
        $credentials = is_array($profile['credentials'] ?? null) ? $profile['credentials'] : [];

        $created = 0;
        $skipped = 0;
        $createdMaps = [];

        foreach ($candidates as $cand) {
            $ip = is_string($cand['ip'] ?? null) ? $cand['ip'] : '';
            if ($ip === '' || ! isset($wanted[$ip])) {
                continue;
            }

            if (ProxyDeviceMap::query()->where('proxy_node_id', $node->id)->where('target_ip', $ip)->exists()) {
                $skipped++;

                continue;
            }

            $sysName = is_string($cand['sys_name'] ?? null) ? trim($cand['sys_name']) : '';
            $logicalHost = $this->buildUniqueLogicalHostname($node->site_code, $sysName, $ip);

            $createdMaps[] = ProxyDeviceMap::query()->create([
                'proxy_node_id' => $node->id,
                'logical_hostname' => $logicalHost,
                'target_ip' => $ip,
                'snmp_port' => $scan->snmp_port,
                'snmp_version' => $scan->snmp_version,
                'snmp_profile' => [
                    'credentials' => $credentials,
                    'credential_source' => $credentials !== [] ? 'custom' : 'native',
                ],
                'detected_os' => is_string($cand['os'] ?? null) && $cand['os'] !== '' ? $cand['os'] : null,
                'icmp_enabled' => true,
                'os_sn_probe_enabled' => true,
                'enabled' => true,
            ]);
            $created++;
        }

        if ($created > 0) {
            ProxyNode::query()->whereKey($node->id)->increment('manifest_version');
            if (config('librenms-proxy.auto_discover_new_devices', true) && Schema::hasTable('proxy_discovery_jobs')) {
                foreach ($createdMaps as $map) {
                    $this->discoveryRelay->enqueueForDevice($map, 'subnet_scan');
                }
            }
        }

        return [
            'created' => $created,
            'skipped' => $skipped,
        ];
    }

    private function buildUniqueLogicalHostname(string $siteCode, string $sysName, string $ip): string
    {
        $slugSource = $sysName !== '' ? $sysName : str_replace('.', '-', $ip);
        $cleanSlug = preg_replace('/[^A-Za-z0-9-]+/', '-', strtolower($slugSource)) ?? '';
        $cleanSlug = trim($cleanSlug, '-');
        if ($cleanSlug === '') {
            $cleanSlug = str_replace('.', '-', $ip);
        }

        $base = mb_substr(strtolower($siteCode).'-'.$cleanSlug, 0, 175);
        $candidate = $base;
        $suffix = 2;

        while (ProxyDeviceMap::query()->where('logical_hostname', $candidate)->exists()) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function isRfc1918Unsigned(int $ip): bool
    {
        // 10.0.0.0/8 (0x0A000000 - 0x0AFFFFFF)
        if ($ip >= 0x0A000000 && $ip <= 0x0AFFFFFF) {
            return true;
        }
        // 172.16.0.0/12 (0xAC100000 - 0xAC1FFFFF)
        if ($ip >= 0xAC100000 && $ip <= 0xAC1FFFFF) {
            return true;
        }
        // 192.168.0.0/16 (0xC0A80000 - 0xC0A8FFFF)
        if ($ip >= 0xC0A80000 && $ip <= 0xC0A8FFFF) {
            return true;
        }

        return false;
    }
}
