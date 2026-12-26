<div class="panel panel-default" style="margin: 15px;">
    <div class="panel-heading"><strong>Proxy Settings</strong></div>
    <div class="panel-body">
        <table class="table table-condensed" style="margin-bottom: 0;">
            <tr><td class="text-muted">Fallback Poller Group ID</td><td><code>{{ $poller_group_id }}</code></td></tr>
            <tr><td class="text-muted">Time Drift Warning</td><td><code>{{ $clock_skew_warn_seconds }}s</code></td></tr>
            <tr><td class="text-muted">Offline Timeout</td><td><code>{{ $heartbeat_timeout_seconds }}s</code></td></tr>
        </table>
    </div>
</div>
