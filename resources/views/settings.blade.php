<div class="panel panel-default" style="margin: 15px;">
    <div class="panel-heading"><strong>Proxy Settings</strong></div>
    <div class="panel-body">
        <table class="table table-condensed" style="margin-bottom: 0;">
            <tr><td class="text-muted">Fallback Poller Group ID</td><td><code style="color:inherit;background-color:rgba(128,128,128,0.16);border:1px solid rgba(128,128,128,0.24);padding:1px 6px;border-radius:3px;">{{ $poller_group_id }}</code></td></tr>
            <tr><td class="text-muted">Time Drift Warning</td><td><code style="color:inherit;background-color:rgba(128,128,128,0.16);border:1px solid rgba(128,128,128,0.24);padding:1px 6px;border-radius:3px;">{{ $clock_skew_warn_seconds }}s</code></td></tr>
            <tr><td class="text-muted">Offline Timeout</td><td><code style="color:inherit;background-color:rgba(128,128,128,0.16);border:1px solid rgba(128,128,128,0.24);padding:1px 6px;border-radius:3px;">{{ $heartbeat_timeout_seconds }}s</code></td></tr>
        </table>
    </div>
</div>
