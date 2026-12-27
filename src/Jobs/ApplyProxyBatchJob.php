<?php

declare(strict_types=1);

namespace BadRush\Proxy\Jobs;

use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Services\LibreNmsNativeSyncService;
use BadRush\Proxy\Services\ProxyQueueDrainService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * Drains verified chronological telemetry batches for a single proxy strictly FIFO
 * (`ORDER BY chain_generation ASC, seq ASC`) from the transactional outbox in
 * `proxy_ingest_batches`, serialized per proxy via Laravel's WithoutOverlapping lock.
 */
final class ApplyProxyBatchJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param  list<array<string, mixed>>  $samples  Legacy inline payload fallback (empty for outbox mode)
     * @param  list<array<string, mixed>>  $events  Legacy inline events fallback (empty for outbox mode)
     */
    public function __construct(
        public readonly int $proxyNodeId,
        public readonly ?int $seq = null,
        public readonly array $samples = [],
        public readonly array $events = [],
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("librenms-proxy:replay:{$this->proxyNodeId}"))
                ->expireAfter(300)
                ->releaseAfter(2),
        ];
    }

    public function handle(
        ProxyQueueDrainService $drainService,
        LibreNmsNativeSyncService $syncService,
    ): void {
        /** @var ProxyNode|null $node */
        $node = ProxyNode::query()->find($this->proxyNodeId);
        if ($node === null) {
            return;
        }

        // Legacy compatibility path if a caller directly dispatched inline samples
        if ($this->seq !== null && ($this->samples !== [] || $this->events !== [])) {
            $syncService->applyBatch($node, $this->samples, $this->events);

            return;
        }

        $result = $drainService->drainForProxy($node);

        // If burst backlog exceeds queue_drain_batch_limit, chain another lightweight drainer job
        if ($result['remaining'] > 0) {
            self::dispatch($node->id)
                ->onQueue((string) config('librenms-proxy.queue_name', 'default'));
        }
    }
}
