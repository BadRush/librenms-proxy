<div class="panel panel-default">
    <div class="panel-heading"><strong>{{ $title }}</strong></div>
    <div class="panel-body">
        @if ($mapping && $mapping->proxyNode)
            <p><strong>Branch Proxy:</strong> {{ $mapping->proxyNode->name }} ({{ $mapping->proxyNode->site_code }})</p>
            <p><strong>Status:</strong> {{ strtoupper($mapping->proxyNode->status) }} | <strong>Queued Batches:</strong> {{ $mapping->proxyNode->queued_batches }}</p>
            <p><strong>Local Target IP:</strong> {{ $mapping->target_ip }} | <strong>Detected OS/SN:</strong> {{ $mapping->detected_os ?? '-' }} / {{ $mapping->detected_serial ?? '-' }}</p>
        @else
            <p class="text-muted">Device ini dipantau langsung oleh poller LibreNMS (tidak ditugaskan ke Edge Proxy).</p>
        @endif
    </div>
</div>
