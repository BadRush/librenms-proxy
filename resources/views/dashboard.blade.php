<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>LibreNMS Edge Proxies</title>
</head>
<body>
    <h1>LibreNMS Edge Proxy Control Plane</h1>
    <p>Dedicated Poller Group ID: <strong>{{ $pollerGroupId }}</strong></p>

    @if (session('provisioned_proxy'))
        <div>
            <h2>Proxy Provisioned (Simpan Token & Signing Secret Sekali Ini Saja)</h2>
            <pre>{{ json_encode(session('provisioned_proxy'), JSON_PRETTY_PRINT) }}</pre>
        </div>
    @endif

    <h2>Registered Branch Proxies ({{ $nodes->count() }})</h2>
    <table>
        <thead>
            <tr>
                <th>Site</th>
                <th>Name</th>
                <th>Tier</th>
                <th>Status</th>
                <th>Alerts Suppressed</th>
                <th>Devices</th>
                <th>Queued Batches</th>
                <th>Last Acked Seq</th>
                <th>Clock Skew</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($nodes as $node)
                <tr>
                    <td>{{ $node->site_code }}</td>
                    <td>{{ $node->name }}</td>
                    <td>{{ $node->tier }}</td>
                    <td>{{ $node->status }}</td>
                    <td>{{ $node->alerts_suppressed ? 'YES (WAN DOWN)' : 'NO' }}</td>
                    <td>{{ $node->device_maps_count }}</td>
                    <td>{{ $node->queued_batches }}</td>
                    <td>{{ $node->last_acked_seq }}</td>
                    <td>{{ $node->last_clock_skew_sec }}s</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>Recent Proxy & Replayed Offline Events</h2>
    <ul>
        @foreach ($recentEvents as $event)
            <li>[{{ $event->severity }}] {{ $event->event_type }} — {{ $event->message }}</li>
        @endforeach
    </ul>
</body>
</html>
