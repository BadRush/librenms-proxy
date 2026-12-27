<?php

declare(strict_types=1);

namespace BadRush\Proxy\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when an offline branch proxy restores connectivity to LibreNMS Central.
 */
final class ProxyRecovered
{
    use Dispatchable;

    public function __construct(
        public readonly int $proxyNodeId,
        public readonly string $proxyUuid,
        public readonly string $siteCode,
        public readonly string $name,
        public readonly int $downtimeSeconds,
        public readonly int $queuedBatches,
        public readonly int $recoveredAt,
    ) {}
}
