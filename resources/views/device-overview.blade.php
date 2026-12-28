<div class="tw:mb-5 tw:rounded-lg tw:border tw:border-gray-300 tw:shadow-sm tw:dark:border-dark-gray-200">
    <div class="tw:px-4 tw:py-2.5 tw:bg-neutral-100 tw:border-b tw:border-gray-300 tw:text-neutral-700 tw:dark:bg-dark-gray-200 tw:dark:border-zinc-800 tw:dark:text-dark-white-200 tw:flex tw:items-center tw:justify-between">
        <strong>{{ $title }}</strong>
        @if ($mapping && $mapping->proxyNode)
            <span class="label {{ $mapping->proxyNode->status === 'online' ? 'label-success' : ($mapping->proxyNode->status === 'offline' ? 'label-danger' : 'label-default') }}">
                {{ $mapping->proxyNode->status === 'offline' ? 'WAN Down' : ucfirst($mapping->proxyNode->status) }}
            </span>
        @endif
    </div>
    <div class="tw:flex tw:min-w-0 tw:flex-col tw:bg-white tw:dark:bg-dark-gray-400">
        <div class="tw:px-4 tw:py-3">
            @if ($mapping && $mapping->proxyNode)
                <table class="table table-condensed" style="margin-bottom: 0;">
                    <tr><td class="text-muted">Branch</td><td><strong>{{ $mapping->proxyNode->name }}</strong> ({{ $mapping->proxyNode->site_code }})</td></tr>
                    <tr><td class="text-muted">Local IP</td><td><code style="color:inherit;background-color:rgba(128,128,128,0.16);border:1px solid rgba(128,128,128,0.24);padding:1px 6px;border-radius:3px;">{{ $mapping->target_ip }}</code></td></tr>
                    <tr><td class="text-muted">Pending Sync</td><td>{{ $mapping->proxyNode->queued_batches > 0 ? $mapping->proxyNode->queued_batches.' cycles' : '0' }}</td></tr>
                    <tr><td class="text-muted">Last Seen</td><td>{{ $mapping->proxyNode->last_heartbeat_at ? $mapping->proxyNode->last_heartbeat_at->diffForHumans() : 'Never' }}</td></tr>
                    <tr>
                        <td class="text-muted">Last Discovery</td>
                        <td>
                            @php
                                $job = $mapping->latestDiscoveryJob;
                            @endphp
                            @if ($job && in_array($job->status, ['queued', 'dispatched'], true))
                                <span class="label label-warning">{{ ucfirst($job->status) }}</span>
                            @elseif ($mapping->last_discovered_at)
                                {{ $mapping->last_discovered_at->diffForHumans() }}
                            @else
                                Never
                            @endif
                            <form method="post" action="{{ route('librenms-proxy.devices.discover', $mapping) }}" style="display:inline-block; float:right;">
                                @csrf
                                <button type="submit" class="btn btn-primary btn-xs">Discover</button>
                            </form>
                        </td>
                    </tr>
                </table>
            @else
                <p class="text-muted" style="margin-bottom: 0;">Polled directly by Master.</p>
            @endif
        </div>
    </div>
</div>
