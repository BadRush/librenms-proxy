@if(auth()->check() && (auth()->user()->can('plugin.admin') || auth()->user()->can('global-read')))
    @php
        $proxyOfflineCount = 0;
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('proxy_nodes')) {
                $proxyOfflineCount = \BadRush\Proxy\Models\ProxyNode::query()
                    ->where('status', 'offline')
                    ->count();
            }
        } catch (\Throwable) {
            $proxyOfflineCount = 0;
        }
    @endphp
    <li class="dropdown {{ request()->is('plugins/librenms-proxy*') ? 'active' : '' }}">
        <a href="{{ route('librenms-proxy.dashboard') }}" class="dropdown-toggle" data-hover="dropdown" data-toggle="dropdown">
            <i class="fa fa-sitemap fa-fw fa-lg fa-nav-icons" aria-hidden="true"></i>
            <span class="tw:md:hidden tw:lg:inline-block">Proxies</span>
            @if($proxyOfflineCount > 0)
                <span class="badge" style="background-color:#d9534f;margin-left:3px;">{{ $proxyOfflineCount }}</span>
            @endif
        </a>
        <ul class="dropdown-menu">
            <li><a href="{{ route('librenms-proxy.dashboard', ['tab' => 'overview']) }}"><i class="fa fa-tachometer fa-fw fa-lg" aria-hidden="true"></i> Overview</a></li>
            <li><a href="{{ route('librenms-proxy.dashboard', ['tab' => 'proxies']) }}"><i class="fa fa-sitemap fa-fw fa-lg" aria-hidden="true"></i> Proxies</a></li>
            <li><a href="{{ route('librenms-proxy.dashboard', ['tab' => 'devices']) }}"><i class="fa fa-server fa-fw fa-lg" aria-hidden="true"></i> Devices</a></li>
            <li><a href="{{ route('librenms-proxy.dashboard', ['tab' => 'events']) }}"><i class="fa fa-exchange fa-fw fa-lg" aria-hidden="true"></i> Events &amp; Sync</a></li>
            <li role="presentation" class="divider"></li>
            <li><a href="{{ route('librenms-proxy.dashboard', ['tab' => 'settings']) }}"><i class="fa fa-cog fa-fw fa-lg" aria-hidden="true"></i> Settings</a></li>
        </ul>
    </li>
@endif
