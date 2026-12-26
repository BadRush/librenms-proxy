<?php

declare(strict_types=1);

namespace BadRush\Proxy\Jobs;

use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Services\LibreNmsNativeSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * Applies a verified chronological telemetry batch asynchronously while preserving
 * strict per-proxy ordering via Laravel's WithoutOverlapping lock.
 */
final class ApplyProxyBatchJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param  list<array<string, mixed>>  $samples
     * @param  list<array<string, mixed>>  $events
     */
    public function __construct(
        public readonly int $proxyNodeId,
        public readonly int $seq,
        public readonly array $samples,
        public readonly array $events = [],
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("librenms-proxy:replay:{$this->proxyNodeId}"))->releaseAfter(5),
        ];
    }

    public function handle(LibreNmsNativeSyncService $syncService): void
    {
        /** @var ProxyNode|null $node */
        $node = ProxyNode::query()->find($this->proxyNodeId);
        if ($node === null) {
            return;
        }

        $syncService->applyBatch($node, $this->samples, $this->events);
    }
}
