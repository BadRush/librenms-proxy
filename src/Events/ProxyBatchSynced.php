<?php

declare(strict_types=1);

namespace BadRush\Proxy\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when a chronological telemetry batch is applied to native LibreNMS RRD/DB tables.
 */
final class ProxyBatchSynced
{
    use Dispatchable;

    public function __construct(
        public readonly int $proxyNodeId,
        public readonly string $siteCode,
        public readonly int $seq,
        public readonly int $appliedRrdUpdates,
        public readonly int $appliedEvents,
        public readonly int $syncedAt,
    ) {}
}
