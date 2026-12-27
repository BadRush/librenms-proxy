<?php

declare(strict_types=1);

namespace BadRush\Proxy\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when a branch proxy misses its heartbeat window and enters WAN Down (Muted) state.
 */
final class ProxyWentOffline
{
    use Dispatchable;

    /**
     * @param  list<int>  $affectedDeviceIds
     */
    public function __construct(
        public readonly int $proxyNodeId,
        public readonly string $proxyUuid,
        public readonly string $siteCode,
        public readonly string $name,
        public readonly int $occurredAt,
        public readonly ?int $alertScheduleId = null,
        public readonly array $affectedDeviceIds = [],
    ) {}
}
