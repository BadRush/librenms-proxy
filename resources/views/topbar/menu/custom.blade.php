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
    <style>
        .navbar-nav > li.lnp-topbar-item > a:focus,
        .navbar-nav > li.lnp-topbar-item > a:active {
            outline: 0;
            box-shadow: none;
        }
    </style>
    <li class="lnp-topbar-item">
        <a href="{{ route('librenms-proxy.dashboard') }}">
            <i class="fa fa-sitemap fa-fw fa-lg fa-nav-icons" aria-hidden="true"></i>
            <span class="tw:md:hidden tw:lg:inline-block">Proxies</span>
            @if($proxyOfflineCount > 0)
                <span class="badge" style="background-color:#d9534f;margin-left:3px;">{{ $proxyOfflineCount }}</span>
            @endif
        </a>
    </li>
@endif
