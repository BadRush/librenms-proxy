<div class="panel panel-default">
    <div class="panel-heading"><strong>LibreNMS Edge Proxy Settings</strong></div>
    <div class="panel-body">
        <ul>
            <li>Dedicated Poller Group ID: <code>{{ $poller_group_id }}</code></li>
            <li>NTP Clock-Skew Warning Threshold: <code>{{ $clock_skew_warn_seconds }}s</code></li>
            <li>Heartbeat Offline Suppression Timeout: <code>{{ $heartbeat_timeout_seconds }}s</code></li>
        </ul>
    </div>
</div>
