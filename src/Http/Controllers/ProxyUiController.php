<?php

declare(strict_types=1);

namespace BadRush\Proxy\Http\Controllers;

use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class ProxyUiController
{
    public function index(): View
    {
        $nodes = ProxyNode::query()
            ->withCount('deviceMaps')
            ->orderBy('site_code')
            ->get();

        $recentEvents = ProxyOfflineEvent::query()
            ->with('proxyNode')
            ->orderByDesc('occurred_at')
            ->limit(25)
            ->get();

        return view('librenms-proxy::dashboard', [
            'nodes' => $nodes,
            'recentEvents' => $recentEvents,
            'pollerGroupId' => (int) config('librenms-proxy.poller_group_id', 99),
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
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
            'poll_interval_sec' => (int) ($validated['poll_interval_sec'] ?? config('librenms-proxy.default_poll_interval_seconds', 300)),
            'retention_days' => (int) ($validated['retention_days'] ?? config('librenms-proxy.default_retention_days', 14)),
            'max_disk_mb' => (int) ($validated['max_disk_mb'] ?? config('librenms-proxy.default_max_disk_mb', 2048)),
            'status' => 'pending',
        ]);

        return redirect()
            ->route('librenms-proxy.dashboard')
            ->with('provisioned_proxy', [
                'proxy_uuid' => $node->proxy_uuid,
                'site_code' => $node->site_code,
                'bearer_token' => $plainToken,
                'signing_secret' => $signingSecret,
            ]);
    }
}
