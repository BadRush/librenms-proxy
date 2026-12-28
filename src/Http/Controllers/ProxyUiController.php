<?php

declare(strict_types=1);

namespace BadRush\Proxy\Http\Controllers;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyIngestBatch;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use BadRush\Proxy\Models\ProxySubnetScan;
use BadRush\Proxy\Services\BulkDeviceOnboardingService;
use BadRush\Proxy\Services\FleetUpdatePolicyService;
use BadRush\Proxy\Services\NativeSnmpCredentialResolver;
use BadRush\Proxy\Services\PollerGroupSyncService;
use BadRush\Proxy\Services\RecommendedAlertRuleService;
use BadRush\Proxy\Services\ReverseSnmpRelayService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ProxyUiController
{
    public function __construct(
        private readonly PollerGroupSyncService $pollerGroupSync,
        private readonly ReverseSnmpRelayService $discoveryRelay,
        private readonly NativeSnmpCredentialResolver $credentialResolver,
        private readonly RecommendedAlertRuleService $alertRuleService,
        private readonly BulkDeviceOnboardingService $bulkOnboarding,
        private readonly FleetUpdatePolicyService $fleetUpdatePolicy,
    ) {}

    public function index(Request $request): View
    {
        $activeTab = (string) $request->query('tab', 'overview');
        if (! in_array($activeTab, ['overview', 'proxies', 'devices', 'events', 'settings'], true)) {
            $activeTab = 'overview';
        }

        /** @var Collection<int, ProxyNode> $nodes */
        $nodes = ProxyNode::query()
            ->withCount('deviceMaps')
            ->orderBy('site_code')
            ->get();

        /** @var Collection<int, ProxyDeviceMap> $deviceMaps */
        $deviceMaps = ProxyDeviceMap::query()
            ->with(['proxyNode', 'latestDiscoveryJob'])
            ->orderBy('logical_hostname')
            ->get();

        // Detect shared/overlapping private IPs across branches & credential sources
        $ipCounts = [];
        $credSources = [];
        foreach ($deviceMaps as $map) {
            $ipCounts[$map->target_ip] = ($ipCounts[$map->target_ip] ?? 0) + 1;
            $credSources[$map->id] = $this->credentialResolver->resolveForDeviceMap($map)['source'];
        }

        $recentEvents = ProxyOfflineEvent::query()
            ->with('proxyNode')
            ->orderByDesc('occurred_at')
            ->limit(30)
            ->get();

        $latestBatchIds = ProxyIngestBatch::query()
            ->selectRaw('MAX(id) as max_id')
            ->groupBy('proxy_node_id')
            ->pluck('max_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $latestBatchesByNode = $latestBatchIds !== []
            ? ProxyIngestBatch::query()->whereIn('id', $latestBatchIds)->get()->keyBy('proxy_node_id')
            : collect();

        /** @var array<int, int> $cycles24hByNode */
        $cycles24hByNode = ProxyIngestBatch::query()
            ->where('received_at', '>=', now()->subDay())
            ->selectRaw('proxy_node_id, COUNT(*) as cnt')
            ->groupBy('proxy_node_id')
            ->pluck('cnt', 'proxy_node_id')
            ->map(static fn (mixed $cnt): int => (int) $cnt)
            ->all();

        $syncSummaries = [];
        foreach ($nodes as $n) {
            /** @var ProxyIngestBatch|null $latest */
            $latest = $latestBatchesByNode->get($n->id);
            $syncSummaries[] = [
                'site_code' => $n->site_code,
                'name' => $n->name,
                'last_collected_at' => $latest?->collected_at,
                'sample_count' => $latest !== null ? (int) $latest->sample_count : (int) ($n->device_maps_count ?? 0),
                'cycles_24h' => $cycles24hByNode[$n->id] ?? 0,
                'status' => $latest !== null ? $latest->status : 'idle',
            ];
        }

        $problemBatches = ProxyIngestBatch::query()
            ->with('proxyNode')
            ->whereIn('status', [
                ProxyIngestBatch::STATUS_QUEUED,
                ProxyIngestBatch::STATUS_FAILED,
                ProxyIngestBatch::STATUS_REJECTED,
            ])
            ->orderByDesc('received_at')
            ->limit(10)
            ->get();

        $resolvedRrdDir = config('librenms-proxy.rrd_dir');
        if (! is_string($resolvedRrdDir) || trim($resolvedRrdDir) === '') {
            $nativeConfigClass = 'App\\Facades\\LibrenmsConfig';
            if (class_exists($nativeConfigClass)) {
                $detected = $nativeConfigClass::get('rrd_dir');
                if (is_string($detected) && trim($detected) !== '') {
                    $resolvedRrdDir = $detected;
                }
            }
        }
        $rrdDir = is_string($resolvedRrdDir) && trim($resolvedRrdDir) !== ''
            ? $resolvedRrdDir
            : '/opt/librenms/rrd';

        $recentScans = Schema::hasTable('proxy_subnet_scans')
            ? ProxySubnetScan::query()
                ->with('proxyNode')
                ->orderByDesc('id')
                ->limit(10)
                ->get()
            : collect();

        $offlineNodes = $nodes->filter(static fn (ProxyNode $n): bool => $n->status === 'offline')->values();
        $driftThreshold = (int) config('librenms-proxy.clock_skew_warn_seconds', 5);
        $fleetPolicy = $this->fleetUpdatePolicy->getGlobalPolicy();
        $installedPluginVersion = $fleetPolicy['installed_version'];
        $recommendedAgentVersion = $installedPluginVersion;
        $outdatedProxiesCount = $nodes->filter(
            static fn (ProxyNode $n): bool => $n->isAgentOutdated($recommendedAgentVersion)
        )->count();
        $upToDateProxiesCount = $nodes->filter(
            static fn (ProxyNode $n): bool => trim((string) ($n->agent_version ?? '')) !== ''
                && ! $n->isAgentOutdated($recommendedAgentVersion)
        )->count();

        $nodeUpdateTargets = [];
        foreach ($nodes as $n) {
            $nodeUpdateTargets[$n->id] = $this->fleetUpdatePolicy->resolveTargetForNode($n);
        }

        $stats = [
            'proxies_total' => $nodes->count(),
            'proxies_online' => $nodes->where('status', 'online')->count(),
            'proxies_offline' => $offlineNodes->count(),
            'devices_total' => $deviceMaps->count(),
            'pending_cycles' => (int) $nodes->sum('queued_batches'),
            'time_drift_count' => $nodes->filter(
                static fn (ProxyNode $n): bool => abs((int) $n->last_clock_skew_sec) > $driftThreshold
            )->count(),
            'outdated_proxies' => $outdatedProxiesCount,
        ];

        return view('librenms-proxy::dashboard', [
            'activeTab' => $activeTab,
            'nodes' => $nodes,
            'offlineNodes' => $offlineNodes,
            'deviceMaps' => $deviceMaps,
            'ipCounts' => $ipCounts,
            'credSources' => $credSources,
            'recentEvents' => $recentEvents,
            'syncSummaries' => $syncSummaries,
            'problemBatches' => $problemBatches,
            'stats' => $stats,
            'driftWarnSeconds' => $driftThreshold,
            'driftRejectSeconds' => (int) config('librenms-proxy.clock_skew_reject_seconds', 60),
            'offlineTimeoutSeconds' => (int) config('librenms-proxy.heartbeat_timeout_seconds', 180),
            'defaultRetentionDays' => (int) config('librenms-proxy.default_retention_days', 14),
            'defaultMaxDiskMb' => (int) config('librenms-proxy.default_max_disk_mb', 2048),
            'apiRateLimit' => (int) config('librenms-proxy.api_rate_limit_per_minute', 120),
            'rrdDir' => $rrdDir,
            'rrdcachedAddress' => (string) (config('librenms-proxy.rrdcached_address') ?: 'direct rrdtool'),
            'autoPollerGroup' => (bool) config('librenms-proxy.auto_poller_group', true),
            'autoAlertSchedule' => (bool) config('librenms-proxy.auto_alert_schedule', true),
            'centralUrl' => rtrim($request->getSchemeAndHttpHost() ?: (string) config('app.url', 'https://librenms.example.com'), '/'),
            'agentDockerImage' => (string) config('librenms-proxy.agent_docker_image', 'ghcr.io/badrush/librenms-proxy-agent:latest'),
            'recommendedAgentVersion' => $recommendedAgentVersion,
            'installedPluginVersion' => $installedPluginVersion,
            'fleetPolicy' => $fleetPolicy,
            'nodeUpdateTargets' => $nodeUpdateTargets,
            'upToDateProxiesCount' => $upToDateProxiesCount,
            'outdatedProxiesCount' => $outdatedProxiesCount,
            'recommendedAlertRules' => $this->alertRuleService->inspectStatus(),
            'alertRulesTableAvailable' => $this->alertRuleService->isNativeAlertRulesAvailable(),
            'recentScans' => $recentScans,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'site_code' => ['required', 'string', 'max:64', 'alpha_dash', 'unique:proxy_nodes,site_code'],
            'tier' => ['required', 'in:micro,full'],
            'poll_interval_sec' => ['nullable', 'integer', 'min:60', 'max:3600'],
            'retention_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'max_disk_mb' => ['nullable', 'integer', 'min:128', 'max:65536'],
        ]);

        $plainToken = 'lnp_'.bin2hex(random_bytes(24));
        $signingSecret = bin2hex(random_bytes(32));

        $node = ProxyNode::query()->create([
            'proxy_uuid' => (string) Str::uuid(),
            'name' => $validated['name'],
            'site_code' => $validated['site_code'],
            'tier' => $validated['tier'],
            'token_hash' => hash('sha256', $plainToken),
            'signing_secret' => $signingSecret,
            'chain_generation' => 1,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'poll_interval_sec' => (int) ($validated['poll_interval_sec'] ?? config('librenms-proxy.default_poll_interval_seconds', 300)),
            'retention_days' => (int) ($validated['retention_days'] ?? config('librenms-proxy.default_retention_days', 14)),
            'max_disk_mb' => (int) ($validated['max_disk_mb'] ?? config('librenms-proxy.default_max_disk_mb', 2048)),
            'status' => 'pending',
        ]);

        $this->pollerGroupSync->ensurePollerGroupForProxy($node);

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'proxies'])
            ->with('provisioned_proxy', [
                'proxy_uuid' => $node->proxy_uuid,
                'name' => $node->name,
                'site_code' => $node->site_code,
                'poller_group_id' => $node->poller_group_id,
                'bearer_token' => $plainToken,
                'signing_secret' => $signingSecret,
                'retention_days' => $node->retention_days,
                'max_disk_mb' => $node->max_disk_mb,
            ]);
    }

    public function update(Request $request, ProxyNode $proxyNode): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'tier' => ['required', 'in:micro,full'],
            'poll_interval_sec' => ['required', 'integer', 'min:60', 'max:3600'],
            'retention_days' => ['required', 'integer', 'min:1', 'max:90'],
            'max_disk_mb' => ['required', 'integer', 'min:128', 'max:65536'],
            'status' => ['nullable', 'in:pending,online,offline,disabled'],
        ]);

        $proxyNode->forceFill([
            'name' => $validated['name'],
            'tier' => $validated['tier'],
            'poll_interval_sec' => (int) $validated['poll_interval_sec'],
            'retention_days' => (int) $validated['retention_days'],
            'max_disk_mb' => (int) $validated['max_disk_mb'],
            'status' => $validated['status'] ?? $proxyNode->status,
            'manifest_version' => $proxyNode->manifest_version + 1,
        ])->save();

        $this->pollerGroupSync->ensurePollerGroupForProxy($proxyNode);

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'proxies'])
            ->with('proxy_notice', sprintf('Updated proxy %s (%s).', $proxyNode->name, $proxyNode->site_code));
    }

    public function updateNodePolicy(Request $request, ProxyNode $proxyNode): RedirectResponse
    {
        $validated = $request->validate([
            'update_policy' => ['required', 'in:auto,canary,paused'],
        ]);

        $proxyNode->forceFill([
            'update_policy' => $validated['update_policy'],
        ])->save();

        $label = match ($validated['update_policy']) {
            ProxyNode::UPDATE_POLICY_CANARY => 'Test First (Canary)',
            ProxyNode::UPDATE_POLICY_PAUSED => 'Off (Manual)',
            default => 'Auto',
        };

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'proxies'])
            ->with('proxy_notice', sprintf('Updated auto-update policy for %s (%s) to %s.', $proxyNode->name, $proxyNode->site_code, $label));
    }

    public function updateFleetAutoUpdate(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'mode' => ['required', 'in:paused,canary,follow_plugin,pinned'],
            'pinned_version' => ['nullable', 'required_if:mode,pinned', 'string', 'max:32', 'regex:/^v?\d+\.\d+\.\d+$/'],
            'pinned_sha256' => ['nullable', 'string', 'regex:/^[a-fA-F0-9]{64}$/'],
        ]);

        $mode = (string) $validated['mode'];
        $pinnedVersion = is_string($validated['pinned_version'] ?? null) ? $validated['pinned_version'] : null;
        $pinnedSha256 = is_string($validated['pinned_sha256'] ?? null) ? $validated['pinned_sha256'] : null;

        $this->fleetUpdatePolicy->saveGlobalPolicy($mode, $pinnedVersion, $pinnedSha256);

        $policy = $this->fleetUpdatePolicy->getGlobalPolicy();
        $notice = match ($policy['mode']) {
            FleetUpdatePolicyService::MODE_CANARY => sprintf('Agent auto-update set to Test Group Only (Canary) — target v%s.', $policy['effective_version']),
            FleetUpdatePolicyService::MODE_FOLLOW_PLUGIN => sprintf('Agent auto-update set to Auto (Follow LibreNMS Plugin) — target v%s.', $policy['effective_version']),
            FleetUpdatePolicyService::MODE_PINNED => sprintf('Agent auto-update pinned to v%s.', $policy['effective_version']),
            default => 'Agent auto-update paused (Off / Manual only).',
        };

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'settings'])
            ->with('proxy_notice', $notice);
    }

    public function rotateToken(Request $request, ProxyNode $proxyNode): RedirectResponse
    {
        $validated = $request->validate([
            'grace_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
        ]);

        $graceHours = (int) ($validated['grace_hours'] ?? 24);
        $newPlainToken = 'lnp_'.bin2hex(random_bytes(24));

        $proxyNode->forceFill([
            'previous_token_hash' => $proxyNode->token_hash,
            'token_grace_until' => now()->addHours($graceHours),
            'token_hash' => hash('sha256', $newPlainToken),
        ])->save();

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'proxies'])
            ->with('rotated_proxy_token', [
                'proxy_uuid' => $proxyNode->proxy_uuid,
                'site_code' => $proxyNode->site_code,
                'bearer_token' => $newPlainToken,
                'grace_until' => $proxyNode->token_grace_until?->toDateTimeString(),
            ]);
    }

    public function resetChain(ProxyNode $proxyNode): RedirectResponse
    {
        $newGeneration = max(1, (int) ($proxyNode->chain_generation ?? 1)) + 1;

        $proxyNode->forceFill([
            'chain_generation' => $newGeneration,
            'last_acked_seq' => 0,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'manifest_version' => $proxyNode->manifest_version + 1,
        ])->save();

        ProxyOfflineEvent::query()->create([
            'proxy_node_id' => $proxyNode->id,
            'event_type' => 'chain_reset',
            'severity' => 'warning',
            'occurred_at' => time(),
            'message' => sprintf('Proxy %s (%s) re-synced for clean local buffer start.', $proxyNode->name, $proxyNode->site_code),
            'context' => ['chain_generation' => $newGeneration],
        ]);

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'proxies'])
            ->with('proxy_notice', sprintf('Proxy %s (%s) re-sync initialized.', $proxyNode->name, $proxyNode->site_code));
    }

    public function destroy(ProxyNode $proxyNode): RedirectResponse
    {
        $siteCode = $proxyNode->site_code;
        $this->pollerGroupSync->cleanupPollerGroupForProxy($proxyNode);
        $proxyNode->delete();

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'proxies'])
            ->with('proxy_notice', sprintf('Removed proxy %s and returned devices to Master.', $siteCode));
    }

    /**
     * Shortcut for adding a shared/overlapping private IP branch device (e.g. 192.168.1.1)
     * with a globally unique logical hostname. Normal non-overlapping devices can be added
     * directly from native LibreNMS `Devices -> Add Device` by selecting the Proxy's Poller Group.
     */
    public function storeSharedIpDevice(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'proxy_node_id' => ['required', 'integer', 'exists:proxy_nodes,id'],
            'logical_hostname' => [
                'required',
                'string',
                'max:191',
                'regex:/^[A-Za-z0-9](?:[A-Za-z0-9._-]{0,189}[A-Za-z0-9])?$/',
                'not_regex:/\.\./',
                'unique:proxy_device_maps,logical_hostname',
            ],
            'target_ip' => ['required', 'string', 'max:64'],
            'snmp_version' => ['required', 'in:v2c,v3'],
            'snmp_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'community' => ['nullable', 'string', 'max:128'],
            'v3_username' => ['nullable', 'string', 'max:128'],
            'v3_auth_proto' => ['nullable', 'in:MD5,SHA,SHA256'],
            'v3_auth_pass' => ['nullable', 'string', 'max:128'],
            'v3_priv_proto' => ['nullable', 'in:DES,AES,AES128,AES256'],
            'v3_priv_pass' => ['nullable', 'string', 'max:128'],
        ]);

        /** @var ProxyNode $node */
        $node = ProxyNode::query()->findOrFail((int) $validated['proxy_node_id']);
        $nativeDeviceId = $this->pollerGroupSync->ensureNativeDeviceForProxy(
            $node,
            $validated['logical_hostname'],
            $validated['target_ip'],
        );

        $credentials = $validated['snmp_version'] === 'v3'
            ? array_filter([
                'username' => (string) ($validated['v3_username'] ?? ''),
                'auth_proto' => (string) ($validated['v3_auth_proto'] ?? 'SHA256'),
                'auth_pass' => (string) ($validated['v3_auth_pass'] ?? ''),
                'priv_proto' => (string) ($validated['v3_priv_proto'] ?? 'AES'),
                'priv_pass' => (string) ($validated['v3_priv_pass'] ?? ''),
            ], static fn (string $v): bool => $v !== '')
            : array_filter([
                'community' => (string) ($validated['community'] ?? ''),
            ], static fn (string $v): bool => $v !== '');

        $map = ProxyDeviceMap::query()->create([
            'proxy_node_id' => $node->id,
            'device_id' => $nativeDeviceId,
            'logical_hostname' => $validated['logical_hostname'],
            'target_ip' => $validated['target_ip'],
            'snmp_port' => (int) ($validated['snmp_port'] ?? 161),
            'snmp_version' => $validated['snmp_version'],
            'snmp_profile' => [
                'credentials' => $credentials,
                'credential_source' => $credentials !== [] ? 'custom' : 'native',
            ],
            'icmp_enabled' => true,
            'os_sn_probe_enabled' => true,
            'enabled' => true,
        ]);

        ProxyNode::query()->whereKey($node->id)->increment('manifest_version');

        if (config('librenms-proxy.auto_discover_new_devices', true) && Schema::hasTable('proxy_discovery_jobs')) {
            $this->discoveryRelay->enqueueForDevice($map, 'auto_new');
        }

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'devices'])
            ->with('proxy_notice', sprintf('Added %s (%s) to %s and queued discovery.', $validated['logical_hostname'], $validated['target_ip'], $node->site_code));
    }

    public function discoverProxy(ProxyNode $proxyNode): RedirectResponse
    {
        $queued = $this->discoveryRelay->enqueueForProxy($proxyNode, 'manual');

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'proxies'])
            ->with('proxy_notice', sprintf('Queued discovery for %d device(s) on %s.', $queued, $proxyNode->site_code));
    }

    public function discoverDevice(ProxyDeviceMap $deviceMap): RedirectResponse
    {
        $this->discoveryRelay->enqueueForDevice($deviceMap, 'manual');

        return redirect()
            ->back()
            ->with('proxy_notice', sprintf('Queued discovery for %s.', $deviceMap->logical_hostname));
    }

    public function destroyDevice(ProxyDeviceMap $deviceMap): RedirectResponse
    {
        $proxyId = $deviceMap->proxy_node_id;
        $deviceId = $deviceMap->device_id;
        $host = $deviceMap->logical_hostname;

        $deviceMap->delete();

        if ($deviceId !== null && Schema::hasTable('devices')) {
            DB::table('devices')->where('device_id', $deviceId)->update(['poller_group' => 0]);
        }

        ProxyNode::query()->whereKey($proxyId)->increment('manifest_version');

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'devices'])
            ->with('proxy_notice', sprintf('Detached %s and returned to Master.', $host));
    }

    public function installRecommendedAlertRules(): RedirectResponse
    {
        $res = $this->alertRuleService->installNativeRules();

        if (! $res['available']) {
            return redirect()
                ->route('librenms-proxy.dashboard', ['tab' => 'settings'])
                ->with('proxy_notice', 'Native LibreNMS alert_rules table not found in this environment.');
        }

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'settings'])
            ->with('proxy_notice', sprintf(
                'Recommended alert rules synced: %d created, %d already installed.',
                $res['created'],
                $res['existing'],
            ));
    }

    public function importDevicesCsv(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'proxy_node_id' => ['required', 'integer', 'exists:proxy_nodes,id'],
            'csv_content' => ['required', 'string', 'max:262144'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        /** @var ProxyNode $node */
        $node = ProxyNode::query()->findOrFail((int) $validated['proxy_node_id']);
        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $res = $this->bulkOnboarding->importCsv($node, $validated['csv_content'], $dryRun);

        $prefix = $dryRun ? '[Dry-Run] ' : '';
        $msg = sprintf(
            '%sCSV import on %s: %d %s, %d skipped, %d error(s).',
            $prefix,
            $node->site_code,
            $dryRun ? count($res['preview']) : $res['created'],
            $dryRun ? 'valid row(s)' : 'created',
            $res['skipped'],
            count($res['errors']),
        );

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'devices'])
            ->with('proxy_notice', $msg)
            ->with('csv_import_result', $res);
    }

    public function storeSubnetScan(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'proxy_node_id' => ['required', 'integer', 'exists:proxy_nodes,id'],
            'cidr' => ['required', 'string', 'max:32'],
            'snmp_version' => ['required', 'in:v2c,v3'],
            'snmp_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'community' => ['nullable', 'string', 'max:128'],
            'v3_username' => ['nullable', 'string', 'max:128'],
            'v3_auth_proto' => ['nullable', 'in:MD5,SHA,SHA256'],
            'v3_auth_pass' => ['nullable', 'string', 'max:128'],
            'v3_priv_proto' => ['nullable', 'in:DES,AES,AES128,AES256'],
            'v3_priv_pass' => ['nullable', 'string', 'max:128'],
        ]);

        /** @var ProxyNode $node */
        $node = ProxyNode::query()->findOrFail((int) $validated['proxy_node_id']);
        $credentials = $validated['snmp_version'] === 'v3'
            ? array_filter([
                'username' => (string) ($validated['v3_username'] ?? ''),
                'auth_proto' => (string) ($validated['v3_auth_proto'] ?? 'SHA256'),
                'auth_pass' => (string) ($validated['v3_auth_pass'] ?? ''),
                'priv_proto' => (string) ($validated['v3_priv_proto'] ?? 'AES'),
                'priv_pass' => (string) ($validated['v3_priv_pass'] ?? ''),
            ], static fn (string $v): bool => $v !== '')
            : array_filter([
                'community' => (string) ($validated['community'] ?? ''),
            ], static fn (string $v): bool => $v !== '');

        try {
            $scan = $this->bulkOnboarding->queueSubnetScan(
                $node,
                $validated['cidr'],
                $validated['snmp_version'],
                (int) ($validated['snmp_port'] ?? 161),
                $credentials,
            );
        } catch (InvalidArgumentException $e) {
            return redirect()
                ->route('librenms-proxy.dashboard', ['tab' => 'devices'])
                ->withErrors(['cidr' => $e->getMessage()])
                ->withInput();
        }

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'devices'])
            ->with('proxy_notice', sprintf('Queued RFC1918 subnet scan #%d (%s) on %s.', $scan->id, $scan->cidr, $node->site_code));
    }

    public function enrollScanCandidates(Request $request, ProxySubnetScan $subnetScan): RedirectResponse
    {
        $validated = $request->validate([
            'selected_ips' => ['required', 'array', 'min:1'],
            'selected_ips.*' => ['required', 'ip'],
        ]);

        /** @var ProxyNode $node */
        $node = ProxyNode::query()->findOrFail($subnetScan->proxy_node_id);
        /** @var list<string> $ips */
        $ips = array_values(array_map('strval', $validated['selected_ips']));
        $res = $this->bulkOnboarding->enrollCandidates($node, $subnetScan, $ips);

        return redirect()
            ->route('librenms-proxy.dashboard', ['tab' => 'devices'])
            ->with('proxy_notice', sprintf(
                'Enrolled %d device(s) from scan #%d (%d skipped) and queued discovery.',
                $res['created'],
                $subnetScan->id,
                $res['skipped'],
            ));
    }
}
