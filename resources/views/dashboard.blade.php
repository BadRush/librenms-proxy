@extends(view()->exists('layouts.librenmsv1') ? 'layouts.librenmsv1' : 'librenms-proxy::layouts.standalone')

@section('title', 'Proxies')

@section('content')
<style>
    #librenms-proxy-root code {
        color: inherit;
        background-color: rgba(128, 128, 128, 0.16);
        border: 1px solid rgba(128, 128, 128, 0.24);
        padding: 1px 6px;
        border-radius: 3px;
        font-size: 90%;
    }
    #librenms-proxy-root .lnp-safety-box {
        background-color: rgba(128, 128, 128, 0.09);
        border: 1px solid rgba(128, 128, 128, 0.25);
        border-radius: 3px;
        padding: 8px 10px;
        font-size: 12px;
    }
    .dark #librenms-proxy-root .form-control {
        background-color: #1f2327;
        color: #e5e9ef;
        border-color: #464e57;
    }
    .dark #librenms-proxy-root .form-control[readonly] {
        background-color: #262b30;
        color: #a9b2bc;
    }
</style>
<div id="librenms-proxy-root" class="container-fluid" style="padding: 15px 20px;">

    @if ($errors->any())
        <div class="alert alert-danger" style="margin-bottom: 14px;">
            <ul style="margin: 0; padding-left: 18px;">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (session('proxy_notice'))
        <div class="alert alert-success" style="margin-bottom: 14px;">
            {{ session('proxy_notice') }}
        </div>
    @endif

    @if (session('provisioned_proxy'))
        @php
            $prov = session('provisioned_proxy');
        @endphp
        <div class="panel panel-warning" style="margin-bottom: 16px;">
            <div class="panel-heading clearfix">
                <strong>Setup Proxy &mdash; {{ $prov['site_code'] }}</strong>
                <span class="pull-right text-muted">Shown once &mdash; save securely</span>
            </div>
            <div class="panel-body">
                <div class="clearfix" style="margin-bottom: 10px;">
                    <ul class="nav nav-pills pull-left">
                        <li class="active"><a href="#prov-systemd" data-toggle="tab">Linux VM (systemd)</a></li>
                        <li><a href="#prov-docker" data-toggle="tab">Docker</a></li>
                    </ul>
                    <button type="button" class="btn btn-default btn-sm pull-right" id="btn-copy-pnp" onclick="(function(btn){var pre=document.querySelector('#prov-tabs-content .tab-pane.active pre');if(!pre){return;}var txt=pre.innerText;if(navigator.clipboard){navigator.clipboard.writeText(txt);}else{var t=document.createElement('textarea');t.value=txt;document.body.appendChild(t);t.select();document.execCommand('copy');document.body.removeChild(t);}btn.innerText='Copied';setTimeout(function(){btn.innerText='Copy Script';},1500);})(this)">Copy Script</button>
                </div>
                <div class="tab-content" id="prov-tabs-content">
                    <div class="tab-pane active" id="prov-systemd">
<pre style="margin: 0;">sudo install -d -m 750 /etc/librenms-proxy
sudo tee /etc/librenms-proxy/agent.env &gt;/dev/null &lt;&lt;'EOF'
LIBRENMS_PROXY_CENTRAL_URL={{ $centralUrl }}
LIBRENMS_PROXY_UUID={{ $prov['proxy_uuid'] }}
LIBRENMS_PROXY_TOKEN={{ $prov['bearer_token'] }}
LIBRENMS_PROXY_SIGNING_SECRET={{ $prov['signing_secret'] }}
LIBRENMS_PROXY_RETENTION_DAYS={{ $prov['retention_days'] }}
LIBRENMS_PROXY_MAX_DISK_MB={{ $prov['max_disk_mb'] }}
LIBRENMS_PROXY_WORKERS=0
LIBRENMS_PROXY_AUTO_UPDATE=true
EOF
sudo chmod 600 /etc/librenms-proxy/agent.env
(command -v curl >/dev/null 2>&1 && curl -fsSL {{ $centralUrl }}/api/proxy/v1/install.sh || wget -qO- {{ $centralUrl }}/api/proxy/v1/install.sh) | sudo sh</pre>
                    </div>
                    <div class="tab-pane" id="prov-docker">
<pre style="margin: 0;">mkdir -p /opt/librenms-proxy &amp;&amp; cd /opt/librenms-proxy
cat &gt; .env &lt;&lt;'EOF'
LIBRENMS_PROXY_CENTRAL_URL={{ $centralUrl }}
LIBRENMS_PROXY_UUID={{ $prov['proxy_uuid'] }}
LIBRENMS_PROXY_TOKEN={{ $prov['bearer_token'] }}
LIBRENMS_PROXY_SIGNING_SECRET={{ $prov['signing_secret'] }}
LIBRENMS_PROXY_RETENTION_DAYS={{ $prov['retention_days'] }}
LIBRENMS_PROXY_MAX_DISK_MB={{ $prov['max_disk_mb'] }}
LIBRENMS_PROXY_AUTO_UPDATE=true
EOF
chmod 600 .env
cat &gt; compose.yaml &lt;&lt;'EOF'
services:
  librenms-proxy-agent:
    image: {{ $agentDockerImage }}
    container_name: librenms-proxy-agent
    restart: unless-stopped
    cap_add: [NET_RAW]
    sysctls:
      net.ipv4.ping_group_range: "0 65534"
    read_only: true
    security_opt: [no-new-privileges:true]
    env_file: [.env]
    environment:
      LIBRENMS_PROXY_DB: /var/lib/librenms-proxy/buffer.db
    command:
      - --retention-days=${LIBRENMS_PROXY_RETENTION_DAYS:-14}
      - --max-disk-mb=${LIBRENMS_PROXY_MAX_DISK_MB:-1024}
    volumes:
      - proxy_buffer:/var/lib/librenms-proxy
volumes:
  proxy_buffer:
EOF
docker compose up -d</pre>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if (session('rotated_proxy_token'))
        @php
            $rot = session('rotated_proxy_token');
        @endphp
        <div class="panel panel-info" style="margin-bottom: 16px;">
            <div class="panel-heading">
                <strong>New Key — {{ $rot['site_code'] }}</strong>
                <span class="pull-right">Previous key valid until {{ $rot['grace_until'] }}</span>
            </div>
            <div class="panel-body">
<pre style="margin: 0;">LIBRENMS_PROXY_UUID={{ $rot['proxy_uuid'] }}
LIBRENMS_PROXY_TOKEN={{ $rot['bearer_token'] }}</pre>
            </div>
        </div>
    @endif

    {{-- Header & Tabs --}}
    <div class="panel panel-default" style="margin-bottom: 16px;">
        <div class="panel-body" style="padding: 12px 16px 0 16px;">
            <div class="clearfix" style="margin-bottom: 10px;">
                <h4 class="pull-left" style="margin: 4px 0; font-weight: 600;">Proxies</h4>
                <div class="pull-right">
                    <a href="{{ url('addhost') }}" class="btn btn-default btn-sm">+ Add Device</a>
                    <button type="button" class="btn btn-primary btn-sm" data-toggle="modal" data-target="#modal-add-proxy">+ Add Proxy</button>
                </div>
            </div>

            <ul class="nav nav-tabs" style="border-bottom: none;">
                <li class="{{ $activeTab === 'overview' ? 'active' : '' }}">
                    <a href="{{ route('librenms-proxy.dashboard', ['tab' => 'overview']) }}">Overview</a>
                </li>
                <li class="{{ $activeTab === 'proxies' ? 'active' : '' }}">
                    <a href="{{ route('librenms-proxy.dashboard', ['tab' => 'proxies']) }}">Proxies ({{ $stats['proxies_total'] }})</a>
                </li>
                <li class="{{ $activeTab === 'devices' ? 'active' : '' }}">
                    <a href="{{ route('librenms-proxy.dashboard', ['tab' => 'devices']) }}">Devices ({{ $stats['devices_total'] }})</a>
                </li>
                <li class="{{ $activeTab === 'events' ? 'active' : '' }}">
                    <a href="{{ route('librenms-proxy.dashboard', ['tab' => 'events']) }}">Events &amp; Sync</a>
                </li>
                <li class="{{ $activeTab === 'settings' ? 'active' : '' }}">
                    <a href="{{ route('librenms-proxy.dashboard', ['tab' => 'settings']) }}">Settings</a>
                </li>
            </ul>
        </div>
    </div>

    {{-- TAB 1: OVERVIEW --}}
    @if ($activeTab === 'overview')
        @foreach ($offlineNodes as $offNode)
            <div class="alert alert-danger" style="padding: 10px 14px; margin-bottom: 12px;">
                <span class="label label-danger" style="margin-right: 6px;">WAN Down</span>
                <strong>{{ $offNode->name }} ({{ $offNode->site_code }})</strong>
                &mdash;
                {{ $offNode->offline_since ? 'Offline '.$offNode->offline_since->diffForHumans(null, true) : 'Offline' }}
                &bull; {{ $offNode->device_maps_count }} device alerts muted
                <a href="{{ route('librenms-proxy.dashboard', ['tab' => 'events']) }}" class="btn btn-default btn-xs pull-right">View Events</a>
            </div>
        @endforeach

        <div class="row" style="margin-bottom: 14px;">
            <div class="col-xs-6 col-md-3">
                <div class="panel panel-default" style="margin-bottom: 10px;">
                    <div class="panel-body" style="padding: 12px 14px;">
                        <div class="text-muted" style="font-size: 12px;">Proxies Online</div>
                        <div style="font-size: 22px; font-weight: 700;">{{ $stats['proxies_online'] }} <small class="text-muted">/ {{ $stats['proxies_total'] }}</small></div>
                    </div>
                </div>
            </div>
            <div class="col-xs-6 col-md-3">
                <div class="panel panel-default" style="margin-bottom: 10px;">
                    <div class="panel-body" style="padding: 12px 14px;">
                        <div class="text-muted" style="font-size: 12px;">Monitored Devices</div>
                        <div style="font-size: 22px; font-weight: 700;">{{ $stats['devices_total'] }}</div>
                    </div>
                </div>
            </div>
            <div class="col-xs-6 col-md-3">
                <div class="panel panel-default" style="margin-bottom: 10px;">
                    <div class="panel-body" style="padding: 12px 14px;">
                        <div class="text-muted" style="font-size: 12px;">Pending Sync</div>
                        <div style="font-size: 22px; font-weight: 700;">{{ $stats['pending_cycles'] }} <small class="text-muted">cycles</small></div>
                    </div>
                </div>
            </div>
            <div class="col-xs-6 col-md-3">
                <div class="panel panel-default" style="margin-bottom: 10px;">
                    <div class="panel-body" style="padding: 12px 14px;">
                        <div class="text-muted" style="font-size: 12px;">Time Sync</div>
                        <div style="font-size: 22px; font-weight: 700;">{{ $stats['time_drift_count'] }} <small class="text-muted">drift</small></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default">
            <div class="panel-heading"><strong>Branch Status</strong></div>
            <div class="table-responsive">
                <table class="table table-hover table-condensed" style="margin-bottom: 0;">
                    <thead>
                        <tr>
                            <th>Branch</th>
                            <th>Tier</th>
                            <th>Status</th>
                            <th>Devices</th>
                            <th>Pending Sync</th>
                            <th>Local Buffer</th>
                            <th>Time Sync</th>
                            <th>Last Seen</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($nodes as $node)
                            <tr>
                                <td>
                                    <strong>{{ $node->name }}</strong> <span class="text-muted">{{ $node->site_code }}</span>
                                    @if ($node->agent_version)
                                        <br><small class="text-muted">v{{ ltrim($node->agent_version, 'vV') }}</small>
                                        @if ($node->isAgentOutdated($recommendedAgentVersion))
                                            <span class="label label-warning" title="Recommended: v{{ ltrim($recommendedAgentVersion, 'vV') }}">Update available</span>
                                        @endif
                                    @endif
                                </td>
                                <td><span class="label {{ $node->tier === 'full' ? 'label-info' : 'label-default' }}">{{ ucfirst($node->tier) }}</span></td>
                                <td>
                                    @if ($node->status === 'online')
                                        <span class="label label-success">Online</span>
                                    @elseif ($node->status === 'offline')
                                        <span class="label label-danger">WAN Down (Muted)</span>
                                    @else
                                        <span class="label label-default">{{ ucfirst($node->status) }}</span>
                                    @endif
                                </td>
                                <td>{{ $node->device_maps_count }}</td>
                                <td>{{ $node->queued_batches > 0 ? $node->queued_batches.' cycles' : '0' }}</td>
                                <td>{{ round($node->sqlite_bytes / 1048576, 1) }} MB / {{ $node->max_disk_mb }} MB</td>
                                <td>
                                    @if (abs($node->last_clock_skew_sec) > $driftWarnSeconds)
                                        <span class="label label-warning">+{{ abs($node->last_clock_skew_sec) }}s Drift</span>
                                    @else
                                        <span class="label label-success">Synced</span>
                                    @endif
                                </td>
                                <td>{{ $node->last_heartbeat_at ? $node->last_heartbeat_at->diffForHumans() : 'Never' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="text-muted text-center">No proxies configured yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- TAB 2: PROXIES --}}
    @if ($activeTab === 'proxies')
        <div class="panel panel-default">
            <div class="panel-heading clearfix">
                <strong>Proxies</strong>
                <button type="button" class="btn btn-primary btn-xs pull-right" data-toggle="modal" data-target="#modal-add-proxy">+ Add Proxy</button>
            </div>
            <div class="table-responsive">
                <table class="table table-hover table-condensed" style="margin-bottom: 0;">
                    <thead>
                        <tr>
                            <th>Branch</th>
                            <th>Poller Group</th>
                            <th>Tier</th>
                            <th>Poll / Retention</th>
                            <th>Status</th>
                            <th>Last Seen</th>
                            <th>Auto-Update</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($nodes as $node)
                            @php
                                $nodePolicy = $node->update_policy ?: 'auto';
                                $nodeTarget = $nodeUpdateTargets[$node->id]['version'] ?? '';
                                $isUpdatingToTarget = $nodeTarget !== '' && $node->isAgentOutdated($nodeTarget);
                            @endphp
                            <tr>
                                <td>
                                    <strong>{{ $node->name }}</strong> <span class="text-muted">{{ $node->site_code }}</span>
                                    @if ($node->agent_version)
                                        <br><small class="text-muted">v{{ ltrim($node->agent_version, 'vV') }}</small>
                                        @if ($nodePolicy === 'paused' && $node->isAgentOutdated($recommendedAgentVersion))
                                            <span class="label label-default">Manual only</span>
                                        @elseif ($isUpdatingToTarget)
                                            <span class="label label-info">Updating to v{{ ltrim($nodeTarget, 'vV') }}...</span>
                                        @elseif ($node->isAgentOutdated($recommendedAgentVersion))
                                            <span class="label label-warning" title="Latest plugin: v{{ ltrim($recommendedAgentVersion, 'vV') }}">Update available</span>
                                        @else
                                            <span class="label label-success">Up to date</span>
                                        @endif
                                    @endif
                                </td>
                                <td><code>{{ $node->poller_group_id !== null ? 'PG #'.$node->poller_group_id : '-' }}</code></td>
                                <td><span class="label {{ $node->tier === 'full' ? 'label-info' : 'label-default' }}">{{ ucfirst($node->tier) }}</span></td>
                                <td>{{ (int) round($node->poll_interval_sec / 60) }}m &bull; {{ $node->retention_days }}d / {{ $node->max_disk_mb }} MB</td>
                                <td>
                                    @if ($node->status === 'online')
                                        <span class="label label-success">Online</span>
                                    @elseif ($node->status === 'offline')
                                        <span class="label label-danger">WAN Down (Muted)</span>
                                    @else
                                        <span class="label label-default">{{ ucfirst($node->status) }}</span>
                                    @endif
                                </td>
                                <td>{{ $node->last_heartbeat_at ? $node->last_heartbeat_at->diffForHumans() : 'Never' }}</td>
                                <td>
                                    <form method="post" action="{{ route('librenms-proxy.nodes.update-policy', $node) }}" style="margin: 0; min-width: 148px;">
                                        @csrf
                                        @method('PATCH')
                                        <select name="update_policy" class="form-control input-sm" onchange="this.form.submit()" aria-label="Auto-update policy for {{ $node->site_code }}">
                                            <option value="canary" @if ($nodePolicy === 'canary') selected @endif>Test First (Canary)</option>
                                            <option value="auto" @if ($nodePolicy === 'auto') selected @endif>Auto</option>
                                            <option value="paused" @if ($nodePolicy === 'paused') selected @endif>Off (Manual)</option>
                                        </select>
                                    </form>
                                </td>
                                <td>
                                    <form method="post" action="{{ route('librenms-proxy.nodes.discover', $node) }}" style="display:inline-block;">
                                        @csrf
                                        <button type="submit" class="btn btn-primary btn-xs">Discover All</button>
                                    </form>
                                    <form method="post" action="{{ route('librenms-proxy.nodes.rotate-token', $node) }}" style="display:inline-block;">
                                        @csrf
                                        <input type="hidden" name="grace_hours" value="24">
                                        <button type="submit" class="btn btn-default btn-xs">Rotate Key</button>
                                    </form>
                                    <form method="post" action="{{ route('librenms-proxy.nodes.reset-chain', $node) }}" style="display:inline-block;">
                                        @csrf
                                        <button type="submit" class="btn btn-default btn-xs">Re-sync</button>
                                    </form>
                                    <form method="post" action="{{ route('librenms-proxy.nodes.destroy', $node) }}" style="display:inline-block;" onsubmit="return confirm('Remove proxy {{ $node->site_code }} and return devices to Master?');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-danger btn-xs">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="text-muted text-center">No proxies configured yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- TAB 3: DEVICES --}}
    @if ($activeTab === 'devices')
        <div class="panel panel-default">
            <div class="panel-heading clearfix">
                <strong>Monitored Devices</strong>
                <div class="pull-right">
                    <button type="button" class="btn btn-default btn-xs" data-toggle="modal" data-target="#modal-import-csv">Import CSV</button>
                    <button type="button" class="btn btn-default btn-xs" data-toggle="modal" data-target="#modal-subnet-scan">Subnet Scan</button>
                    <button type="button" class="btn btn-default btn-xs" data-toggle="modal" data-target="#modal-shared-ip">+ Shared IP Device</button>
                    <a href="{{ url('addhost') }}" class="btn btn-primary btn-xs">+ Add Device</a>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-hover table-condensed" style="margin-bottom: 0;">
                    <thead>
                        <tr>
                            <th>Device Name</th>
                            <th>Branch</th>
                            <th>Local IP</th>
                            <th>SNMP / Ping</th>
                            <th>OS / Model / SN</th>
                            <th>Discovery</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($deviceMaps as $map)
                            @php
                                $latestJob = $map->latestDiscoveryJob;
                                $credSource = $credSources[$map->id] ?? 'none';
                            @endphp
                            <tr>
                                <td>
                                    @if ($map->device_id)
                                        <a href="{{ url('device/device='.$map->device_id) }}"><strong>{{ $map->logical_hostname }}</strong></a>
                                    @else
                                        <strong>{{ $map->logical_hostname }}</strong>
                                    @endif
                                </td>
                                <td><code>{{ $map->proxyNode?->site_code ?? '-' }}</code></td>
                                <td>
                                    <code>{{ $map->target_ip }}</code>
                                    @if (($ipCounts[$map->target_ip] ?? 0) > 1)
                                        <span class="label label-warning">Shared IP</span>
                                    @endif
                                </td>
                                <td>
                                    {{ strtoupper($map->snmp_version) }}{{ $map->icmp_enabled ? ' • Ping' : '' }}
                                    @if ($credSource === 'native')
                                        <span class="label label-info">Native</span>
                                    @elseif ($credSource === 'custom')
                                        <span class="label label-default">Custom</span>
                                    @endif
                                </td>
                                <td>{{ $map->detected_os ?? '-' }} &bull; {{ $map->detected_hardware ?? '-' }} &bull; <code>{{ $map->detected_serial ?? '-' }}</code></td>
                                <td>
                                    @if ($latestJob && in_array($latestJob->status, ['queued', 'dispatched'], true))
                                        <span class="label label-warning">{{ ucfirst($latestJob->status) }}</span>
                                    @elseif ($latestJob && $latestJob->status === 'failed')
                                        <span class="label label-danger" title="{{ $latestJob->error_message }}">Failed</span>
                                    @elseif ($map->last_discovered_at)
                                        @php
                                            $sum = is_array($latestJob?->summary_json) ? $latestJob->summary_json : [];
                                        @endphp
                                        <span class="label label-success">Synced</span>
                                        <span class="text-muted" style="font-size:12px;">
                                            {{ $map->last_discovered_at->diffForHumans() }}
                                            @if (isset($sum['ports']) || isset($sum['processors']))
                                                &bull; {{ (int) ($sum['ports'] ?? 0) }}p / {{ (int) ($sum['processors'] ?? 0) }}c
                                            @endif
                                        </span>
                                    @else
                                        <span class="label label-default">Pending</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($map->proxyNode?->alerts_suppressed)
                                        <span class="label label-warning">WAN Muted</span>
                                    @elseif ($map->enabled)
                                        <span class="label label-success">Active</span>
                                    @else
                                        <span class="label label-default">Disabled</span>
                                    @endif
                                </td>
                                <td>
                                    <form method="post" action="{{ route('librenms-proxy.devices.discover', $map) }}" style="display:inline-block;">
                                        @csrf
                                        <button type="submit" class="btn btn-primary btn-xs">Discover</button>
                                    </form>
                                    <form method="post" action="{{ route('librenms-proxy.devices.destroy', $map) }}" style="display:inline-block;">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-default btn-xs">Detach</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="text-muted text-center">No devices assigned to a proxy yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        @if ($recentScans->isNotEmpty())
            <div class="panel panel-default" style="margin-top: 15px;">
                <div class="panel-heading"><strong>Recent Outbound Subnet Scans (RFC1918)</strong></div>
                <div class="panel-body">
                    @foreach ($recentScans as $scan)
                        <div style="margin-bottom: 12px; padding-bottom: 12px; border-bottom: 1px solid #eee;">
                            <strong>#{{ $scan->id }} &bull; {{ $scan->proxyNode?->site_code ?? '-' }} &bull; <code>{{ $scan->cidr }}</code></strong>
                            <span class="label {{ $scan->status === 'completed' ? 'label-success' : ($scan->status === 'failed' ? 'label-danger' : 'label-info') }}">{{ ucfirst($scan->status) }}</span>
                            <span class="text-muted">({{ $scan->candidate_count }} candidates)</span>
                            @if ($scan->status === 'completed' && ! empty($scan->results_json))
                                <form method="post" action="{{ route('librenms-proxy.scans.enroll', $scan) }}" style="margin-top: 8px;">
                                    @csrf
                                    <table class="table table-condensed table-bordered" style="margin-bottom: 8px;">
                                        <thead><tr><th style="width:30px;"></th><th>IP</th><th>sysName</th><th>Detected OS</th><th>sysDescr</th></tr></thead>
                                        <tbody>
                                            @foreach ($scan->results_json as $cand)
                                                <tr>
                                                    <td><input type="checkbox" name="selected_ips[]" value="{{ $cand['ip'] ?? '' }}" checked></td>
                                                    <td><code>{{ $cand['ip'] ?? '-' }}</code></td>
                                                    <td>{{ $cand['sys_name'] ?? '-' }}</td>
                                                    <td><code>{{ ($cand['os'] ?? '') !== '' ? $cand['os'] : 'generic' }}</code></td>
                                                    <td class="text-muted">{{ \Illuminate\Support\Str::limit((string) ($cand['sys_descr'] ?? ''), 80) }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                    <button type="submit" class="btn btn-primary btn-xs">Enroll Selected Candidates</button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    @endif

    {{-- TAB 4: EVENTS & SYNC --}}
    @if ($activeTab === 'events')
        <div class="row">
            <div class="col-md-7">
                <div class="panel panel-default">
                    <div class="panel-heading"><strong>Recent Events</strong></div>
                    <div class="table-responsive">
                        <table class="table table-hover table-condensed" style="margin-bottom: 0;">
                            <thead>
                                <tr>
                                    <th>Time</th>
                                    <th>Branch</th>
                                    <th>Event</th>
                                    <th>Detail</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($recentEvents as $event)
                                    @php
                                        $eventLabel = match ($event->event_type) {
                                            'proxy_unreachable' => 'WAN Down',
                                            'proxy_recovered' => 'WAN Restored',
                                            'clock_skew_warning' => 'Time Drift',
                                            'device_down_offline' => 'Device Down',
                                            'device_up_offline' => 'Device Up',
                                            'bgp_peer_down_offline' => 'BGP Down',
                                            'bgp_peer_up_offline' => 'BGP Up',
                                            'agent_update_succeeded' => 'Agent Updated',
                                            'agent_update_rolled_back' => 'Update Rolled Back',
                                            'poll_cycle_slow' => 'Slow Poll',
                                            'buffer_retention_pruned' => 'Buffer Pruned',
                                            'chain_reset' => 'Re-sync',
                                            default => $event->event_type,
                                        };
                                        $badgeClass = match ($event->severity) {
                                            'critical' => 'label-danger',
                                            'warning' => 'label-warning',
                                            default => 'label-success',
                                        };
                                    @endphp
                                    <tr>
                                        <td style="white-space:nowrap;">{{ \Illuminate\Support\Carbon::createFromTimestamp($event->occurred_at)->format('Y-m-d H:i') }}</td>
                                        <td><code>{{ $event->proxyNode?->site_code ?? '-' }}</code></td>
                                        <td><span class="label {{ $badgeClass }}">{{ $eventLabel }}</span></td>
                                        <td>{{ $event->message }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="text-muted text-center">No events recorded.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="col-md-5">
                <div class="panel panel-default">
                    <div class="panel-heading clearfix">
                        <strong>Sync Status</strong>
                        <span class="pull-right text-muted" style="font-size: 12px;">Last 24h summary per branch</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover table-condensed" style="margin-bottom: 0;">
                            <thead>
                                <tr>
                                    <th>Branch</th>
                                    <th>Last Sync</th>
                                    <th>Devices</th>
                                    <th>24h Cycles</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($syncSummaries as $summary)
                                    @php
                                        $summaryBadgeClass = match ($summary['status']) {
                                            'applied' => 'label-success',
                                            'queued' => 'label-info',
                                            'idle' => 'label-default',
                                            default => 'label-danger',
                                        };
                                        $summaryLabel = match ($summary['status']) {
                                            'applied' => 'Synced',
                                            'idle' => 'Waiting',
                                            default => ucfirst((string) $summary['status']),
                                        };
                                    @endphp
                                    <tr>
                                        <td><code>{{ $summary['site_code'] }}</code></td>
                                        <td style="white-space:nowrap;">{{ $summary['last_collected_at'] ? \Illuminate\Support\Carbon::createFromTimestamp($summary['last_collected_at'])->format('Y-m-d H:i') : 'Never' }}</td>
                                        <td>{{ $summary['sample_count'] }}</td>
                                        <td>{{ $summary['cycles_24h'] }}</td>
                                        <td><span class="label {{ $summaryBadgeClass }}">{{ $summaryLabel }}</span></td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="text-muted text-center">No proxies configured yet.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                @if ($problemBatches->isNotEmpty())
                    <div class="panel panel-default" style="margin-top: 15px;">
                        <div class="panel-heading"><strong>Pending / Failed Batches</strong></div>
                        <div class="table-responsive">
                            <table class="table table-hover table-condensed" style="margin-bottom: 0;">
                                <thead>
                                    <tr>
                                        <th>Branch</th>
                                        <th>Data Time</th>
                                        <th>Devices</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($problemBatches as $batch)
                                        @php
                                            $batchBadgeClass = $batch->status === 'queued' ? 'label-info' : 'label-danger';
                                        @endphp
                                        <tr>
                                            <td><code>{{ $batch->proxyNode?->site_code ?? '-' }}</code></td>
                                            <td style="white-space:nowrap;">{{ \Illuminate\Support\Carbon::createFromTimestamp($batch->collected_at)->format('Y-m-d H:i') }}</td>
                                            <td>{{ $batch->sample_count }}</td>
                                            <td><span class="label {{ $batchBadgeClass }}">{{ ucfirst($batch->status) }}</span></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    @endif

    {{-- TAB 5: SETTINGS --}}
    @if ($activeTab === 'settings')
        @php
            $policyMode = $fleetPolicy['mode'] ?? 'paused';
            $effectiveVer = $fleetPolicy['effective_version'] ?? '';
            $policyBadgeClass = match ($policyMode) {
                'follow_plugin' => 'label-success',
                'canary' => 'label-info',
                'pinned' => 'label-warning',
                default => 'label-default',
            };
            $policyBadgeText = match ($policyMode) {
                'follow_plugin' => 'Auto (v'.$effectiveVer.')',
                'canary' => 'Test Group Only (v'.$effectiveVer.')',
                'pinned' => 'Pinned (v'.$effectiveVer.')',
                default => 'Off (Manual)',
            };
        @endphp
        <div class="panel panel-default" style="margin-bottom: 15px;">
            <div class="panel-heading clearfix">
                <strong>Agent Auto-Update</strong>
                <span class="label {{ $policyBadgeClass }}" style="margin-left: 6px;">{{ $policyBadgeText }}</span>
                <div class="pull-right">
                    <form method="post" action="{{ route('librenms-proxy.settings.auto-update') }}" style="display: inline-block; margin: 0;">
                        @csrf
                        <input type="hidden" name="mode" value="paused">
                        <button type="submit" class="btn btn-default btn-xs">Pause Updates</button>
                    </form>
                    <button type="submit" form="form-fleet-auto-update" class="btn btn-primary btn-xs">Save</button>
                </div>
            </div>
            <div class="panel-body">
                <form id="form-fleet-auto-update" method="post" action="{{ route('librenms-proxy.settings.auto-update') }}">
                    @csrf
                    <div class="row">
                        <div class="col-md-4 form-group" style="margin-bottom: 10px;">
                            <label for="fleet-update-mode">Update Mode</label>
                            <select id="fleet-update-mode" name="mode" class="form-control input-sm" onchange="(function(sel){var pinned=sel.value==='pinned';var pWrap=document.getElementById('fleet-pinned-wrap');var aWrap=document.getElementById('fleet-auto-wrap');if(pWrap){pWrap.style.display=pinned?'':'none';}if(aWrap){aWrap.style.display=pinned?'none':'';}})(this)">
                                <option value="paused" @if ($policyMode === 'paused') selected @endif>Off (Manual update only)</option>
                                <option value="canary" @if ($policyMode === 'canary') selected @endif>Test Group Only (Canary)</option>
                                <option value="follow_plugin" @if ($policyMode === 'follow_plugin') selected @endif>Auto &mdash; Follow LibreNMS Plugin</option>
                                <option value="pinned" @if ($policyMode === 'pinned') selected @endif>Pin Specific Version</option>
                            </select>
                            <p class="help-block" style="margin: 5px 0 0 0; font-size: 12px;">
                                Controls remote updates for both Linux VM (systemd) and Docker proxies.
                            </p>
                        </div>
                        <div class="col-md-4 form-group" style="margin-bottom: 10px;">
                            <label for="fleet-pinned-version">Target Version</label>
                            <div id="fleet-auto-wrap" style="{{ $policyMode === 'pinned' ? 'display:none;' : '' }}">
                                <input type="text" class="form-control input-sm" readonly value="v{{ $installedPluginVersion }} (matches plugin)">
                                <p class="help-block" style="margin: 5px 0 0 0; font-size: 12px;">
                                    Updates automatically whenever LibreNMS updates this plugin
                                </p>
                            </div>
                            <div id="fleet-pinned-wrap" style="{{ $policyMode === 'pinned' ? '' : 'display:none;' }}">
                                <input id="fleet-pinned-version" type="text" name="pinned_version" class="form-control input-sm" value="{{ old('pinned_version', $fleetPolicy['pinned_version'] ?: $installedPluginVersion) }}" placeholder="0.9.0" style="margin-bottom: 6px;">
                                <input type="text" name="pinned_sha256" class="form-control input-sm" value="{{ old('pinned_sha256', $fleetPolicy['pinned_sha256']) }}" placeholder="Optional SHA-256 (64 hex chars)">
                                <p class="help-block" style="margin: 5px 0 0 0; font-size: 12px;">
                                    Leave SHA-256 blank to verify against release SHA256SUMS automatically.
                                </p>
                            </div>
                        </div>
                        <div class="col-md-4 form-group" style="margin-bottom: 10px;">
                            <label>Safety Checks</label>
                            <div class="lnp-safety-box">
                                <div>Checksum (SHA-256): <strong>Always On</strong></div>
                                <div>Auto-Rollback: <strong>60s if offline</strong></div>
                                <div>Update Delay: <strong>Random 0&ndash;3 min</strong></div>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div class="row">
            <div class="col-md-6">
                <div class="panel panel-default">
                    <div class="panel-heading"><strong>Monitoring &amp; Alerts</strong></div>
                    <div class="panel-body">
                        <table class="table table-condensed" style="margin-bottom: 0;">
                            <tr><td class="text-muted">Offline Timeout</td><td><code>{{ $offlineTimeoutSeconds }}s</code></td></tr>
                            <tr><td class="text-muted">Time Drift Warn / Block</td><td><code>{{ $driftWarnSeconds }}s / {{ $driftRejectSeconds }}s</code></td></tr>
                            <tr><td class="text-muted">Default Retention</td><td><code>{{ $defaultRetentionDays }} days</code></td></tr>
                            <tr><td class="text-muted">Max Local Buffer</td><td><code>{{ $defaultMaxDiskMb }} MB</code></td></tr>
                            <tr><td class="text-muted">Auto Poller Group per Proxy</td><td><span class="label {{ $autoPollerGroup ? 'label-success' : 'label-default' }}">{{ $autoPollerGroup ? 'Enabled' : 'Disabled' }}</span></td></tr>
                            <tr><td class="text-muted">Auto-mute Child Alerts on WAN Down</td><td><span class="label {{ $autoAlertSchedule ? 'label-success' : 'label-default' }}">{{ $autoAlertSchedule ? 'Enabled' : 'Disabled' }}</span></td></tr>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="panel panel-default">
                    <div class="panel-heading"><strong>System</strong></div>
                    <div class="panel-body">
                        <table class="table table-condensed" style="margin-bottom: 0;">
                            <tr><td class="text-muted">Master Poller Group</td><td><code>0 (Default)</code></td></tr>
                            <tr><td class="text-muted">RRD Directory</td><td><code>{{ $rrdDir }}</code></td></tr>
                            <tr><td class="text-muted">RRDCached</td><td><code>{{ $rrdcachedAddress }}</code></td></tr>
                            <tr><td class="text-muted">API Rate Limit</td><td><code>{{ $apiRateLimit }} req/min</code></td></tr>
                            <tr><td class="text-muted">Plugin Version</td><td><code>v{{ $installedPluginVersion }}</code></td></tr>
                            <tr>
                                <td class="text-muted">Agent Versions</td>
                                <td>
                                    <span class="label label-success">{{ $upToDateProxiesCount }} up to date</span>
                                    @if ($outdatedProxiesCount > 0)
                                        <span class="label label-warning">{{ $outdatedProxiesCount }} pending</span>
                                    @endif
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" style="margin-top: 15px;">
            <div class="panel-heading clearfix">
                <strong>Recommended Native Alert Rules</strong>
                <form method="post" action="{{ route('librenms-proxy.alert-rules.install') }}" class="pull-right" style="margin: 0;">
                    @csrf
                    <button type="submit" class="btn btn-primary btn-xs" @if (! $alertRulesTableAvailable) disabled title="Native LibreNMS alert_rules table unavailable" @endif>
                        Install Recommended Alert Rules
                    </button>
                </form>
            </div>
            <div class="table-responsive">
                <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                    <thead>
                        <tr>
                            <th>Rule Name</th>
                            <th>Severity</th>
                            <th>Status</th>
                            <th>Description</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($recommendedAlertRules as $rule)
                            <tr>
                                <td><strong>{{ $rule['name'] }}</strong></td>
                                <td><span class="label {{ $rule['severity'] === 'critical' ? 'label-danger' : 'label-warning' }}">{{ ucfirst($rule['severity']) }}</span></td>
                                <td>
                                    @if ($rule['installed'])
                                        <span class="label label-success">Installed</span>
                                    @else
                                        <span class="label label-default">Not installed</span>
                                    @endif
                                </td>
                                <td class="text-muted">{{ $rule['notes'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- MODAL: ADD PROXY --}}
    <div class="modal fade" id="modal-add-proxy" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <form method="post" action="{{ route('librenms-proxy.nodes.store') }}" class="modal-content">
                @csrf
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal">&times;</button>
                    <h4 class="modal-title">Add Proxy</h4>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-sm-6 form-group">
                            <label>Branch Name</label>
                            <input type="text" name="name" class="form-control" required placeholder="Jakarta Core">
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>Site Code</label>
                            <input type="text" name="site_code" class="form-control" required placeholder="br-jkt">
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>Tier</label>
                            <select name="tier" class="form-control">
                                <option value="micro">Micro (&lt; 2 GB RAM)</option>
                                <option value="full">Full (VM / Server)</option>
                            </select>
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>Poll Interval (sec)</label>
                            <input type="number" name="poll_interval_sec" class="form-control" value="300" min="60" max="3600">
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>Retention (days)</label>
                            <input type="number" name="retention_days" class="form-control" value="{{ $defaultRetentionDays }}" min="1" max="90">
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>Max Buffer (MB)</label>
                            <input type="number" name="max_disk_mb" class="form-control" value="{{ $defaultMaxDiskMb }}" min="128" max="65536">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Create</button>
                </div>
            </form>
        </div>
    </div>

    {{-- MODAL: ADD SHARED-IP DEVICE --}}
    <div class="modal fade" id="modal-shared-ip" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <form method="post" action="{{ route('librenms-proxy.devices.store') }}" class="modal-content">
                @csrf
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal">&times;</button>
                    <h4 class="modal-title">Add Shared-IP Device</h4>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-sm-6 form-group">
                            <label>Device Name (Unique)</label>
                            <input type="text" name="logical_hostname" class="form-control" required placeholder="br-bdg-rtr01">
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>Local IP</label>
                            <input type="text" name="target_ip" class="form-control" required placeholder="192.168.1.1">
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>Proxy</label>
                            <select name="proxy_node_id" class="form-control" required>
                                @foreach ($nodes as $node)
                                    <option value="{{ $node->id }}">{{ $node->name }} ({{ $node->site_code }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>SNMP Version</label>
                            <select name="snmp_version" class="form-control">
                                <option value="v2c">SNMPv2c</option>
                                <option value="v3">SNMPv3</option>
                            </select>
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>SNMP Community (v2c)</label>
                            <input type="text" name="community" class="form-control" placeholder="public">
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>SNMP Port</label>
                            <input type="number" name="snmp_port" class="form-control" value="161" min="1" max="65535">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save</button>
                </div>
            </form>
        </div>
    </div>

    {{-- MODAL: IMPORT CSV --}}
    <div class="modal fade" id="modal-import-csv" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <form method="post" action="{{ route('librenms-proxy.devices.import-csv') }}" class="modal-content">
                @csrf
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal">&times;</button>
                    <h4 class="modal-title">Bulk Import Devices (CSV)</h4>
                </div>
                <div class="modal-body">
                    <div class="form-group">
                        <label>Proxy</label>
                        <select name="proxy_node_id" class="form-control" required>
                            @foreach ($nodes as $node)
                                <option value="{{ $node->id }}">{{ $node->name }} ({{ $node->site_code }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                        <label>CSV Rows (<code>logical_hostname,target_ip,snmp_version,snmp_port,community_or_v3_user,...</code>)</label>
                        <textarea name="csv_content" class="form-control" rows="6" required placeholder="br-sby-rtr01,192.168.10.1,v2c,161,public&#10;br-sby-sw01,192.168.10.2,v2c,161,public"></textarea>
                    </div>
                    <div class="checkbox">
                        <label><input type="checkbox" name="dry_run" value="1"> Dry-run preview only (do not save)</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Import</button>
                </div>
            </form>
        </div>
    </div>

    {{-- MODAL: OUTBOUND SUBNET SCAN (RFC1918 MAX /24) --}}
    <div class="modal fade" id="modal-subnet-scan" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <form method="post" action="{{ route('librenms-proxy.scans.store') }}" class="modal-content">
                @csrf
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal">&times;</button>
                    <h4 class="modal-title">Outbound Subnet Scan (RFC1918, max /24)</h4>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-sm-6 form-group">
                            <label>Proxy</label>
                            <select name="proxy_node_id" class="form-control" required>
                                @foreach ($nodes as $node)
                                    <option value="{{ $node->id }}">{{ $node->name }} ({{ $node->site_code }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-sm-6 form-group">
                            <label>RFC1918 CIDR (e.g. 192.168.10.0/24)</label>
                            <input type="text" name="cidr" class="form-control" required placeholder="192.168.10.0/24">
                        </div>
                        <div class="col-sm-4 form-group">
                            <label>SNMP Version</label>
                            <select name="snmp_version" class="form-control">
                                <option value="v2c">SNMPv2c</option>
                                <option value="v3">SNMPv3</option>
                            </select>
                        </div>
                        <div class="col-sm-4 form-group">
                            <label>SNMP Community</label>
                            <input type="text" name="community" class="form-control" placeholder="public">
                        </div>
                        <div class="col-sm-4 form-group">
                            <label>SNMP Port</label>
                            <input type="number" name="snmp_port" class="form-control" value="161" min="1" max="65535">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Queue Scan</button>
                </div>
            </form>
        </div>
    </div>

</div>
@endsection
