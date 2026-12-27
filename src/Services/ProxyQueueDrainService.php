<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Events\ProxyBatchSynced;
use BadRush\Proxy\Jobs\ApplyProxyBatchJob;
use BadRush\Proxy\Models\ProxyIngestBatch;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use RuntimeException;
use Throwable;

/**
 * Transactional Outbox FIFO drainer for `LIBRENMS_PROXY_INGEST_MODE=queue`.
 *
 * Guarantees strict chronological per-proxy replay (`ORDER BY chain_generation ASC, seq ASC`)
 * even under multi-worker Redis queues and survives Redis restarts without losing payloads.
 */
final class ProxyQueueDrainService
{
    private const PAYLOAD_PREFIX = 'gzb64:';

    public function __construct(
        private readonly LibreNmsNativeSyncService $nativeSync,
    ) {}

    public function encodePendingPayload(string $rawPayloadJson): string
    {
        $compressed = gzencode($rawPayloadJson, 6);
        if ($compressed === false) {
            throw new RuntimeException('Failed to gzip-compress pending proxy batch payload.');
        }

        return self::PAYLOAD_PREFIX.base64_encode($compressed);
    }

    /**
     * @return array{samples: list<array<string, mixed>>, events: list<array<string, mixed>>}
     */
    public function decodePendingPayload(string $encoded): array
    {
        if (str_starts_with($encoded, self::PAYLOAD_PREFIX)) {
            $b64 = substr($encoded, strlen(self::PAYLOAD_PREFIX));
            $binary = base64_decode($b64, true);
            if ($binary === false) {
                throw new RuntimeException('Corrupt base64 encoding in pending_payload.');
            }

            $rawJson = @gzdecode($binary);
            if ($rawJson === false) {
                throw new RuntimeException('Corrupt gzip stream in pending_payload.');
            }
        } else {
            $rawJson = $encoded;
        }

        $decoded = json_decode($rawJson, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Malformed JSON in pending_payload.');
        }

        /** @var list<array<string, mixed>> $samples */
        $samples = is_array($decoded['samples'] ?? null) ? array_values($decoded['samples']) : [];
        /** @var list<array<string, mixed>> $events */
        $events = is_array($decoded['events'] ?? null) ? array_values($decoded['events']) : [];

        return [
            'samples' => $samples,
            'events' => $events,
        ];
    }

    /**
     * Drain up to `$maxBatches` queued batches for `$node` in strict FIFO order.
     *
     * Corrupt payloads are marked `failed` and isolated with an audit event so they do
     * not permanently block subsequent batches. Transient runtime errors (e.g. rrdtool
     * or DB I/O failures) record `error_message` and rethrow so the worker retries the
     * exact oldest batch before advancing to `seq + 1`.
     *
     * @return array{processed: int, failed: int, remaining: int, applied_rrd_updates: int, applied_events: int}
     */
    public function drainForProxy(ProxyNode $node, ?int $maxBatches = null): array
    {
        $limit = max(1, $maxBatches ?? (int) config('librenms-proxy.queue_drain_batch_limit', 100));
        $processed = 0;
        $failed = 0;
        $appliedRrd = 0;
        $appliedEvents = 0;

        for ($i = 0; $i < $limit; $i++) {
            /** @var ProxyIngestBatch|null $batch */
            $batch = ProxyIngestBatch::query()
                ->where('proxy_node_id', $node->id)
                ->where('status', ProxyIngestBatch::STATUS_QUEUED)
                ->orderBy('chain_generation')
                ->orderBy('seq')
                ->first();

            if ($batch === null) {
                break;
            }

            $rawPending = $batch->pending_payload;
            if (! is_string($rawPending) || $rawPending === '') {
                $this->markPermanentlyFailed($node, $batch, 'Missing pending_payload for queued batch.');
                $failed++;

                continue;
            }

            try {
                $decoded = $this->decodePendingPayload($rawPending);
            } catch (RuntimeException $e) {
                $this->markPermanentlyFailed($node, $batch, $e->getMessage());
                $failed++;

                continue;
            }

            try {
                $res = $this->nativeSync->applyBatch($node, $decoded['samples'], $decoded['events']);
                $appliedRrd += $res['applied_rrd_updates'];
                $appliedEvents += $res['applied_events'];

                $batch->forceFill([
                    'status' => ProxyIngestBatch::STATUS_APPLIED,
                    'pending_payload' => null,
                    'applied_at' => now(),
                    'error_message' => null,
                ])->save();

                ProxyBatchSynced::dispatch(
                    $node->id,
                    $node->site_code,
                    $batch->seq,
                    $res['applied_rrd_updates'],
                    $res['applied_events'],
                    time(),
                );

                $processed++;
            } catch (Throwable $e) {
                $batch->forceFill([
                    'error_message' => mb_substr($e->getMessage(), 0, 1000),
                ])->save();

                throw $e;
            }
        }

        $remaining = ProxyIngestBatch::query()
            ->where('proxy_node_id', $node->id)
            ->where('status', ProxyIngestBatch::STATUS_QUEUED)
            ->count();

        return [
            'processed' => $processed,
            'failed' => $failed,
            'remaining' => $remaining,
            'applied_rrd_updates' => $appliedRrd,
            'applied_events' => $appliedEvents,
        ];
    }

    /**
     * Dispatch one lightweight drainer job per proxy that currently has queued batches.
     * Used as a self-healing safety sweep in case Redis was restarted or flushed.
     */
    public function dispatchPendingProxies(?ProxyNode $onlyNode = null): int
    {
        $query = ProxyIngestBatch::query()
            ->where('status', ProxyIngestBatch::STATUS_QUEUED)
            ->select('proxy_node_id')
            ->distinct();

        if ($onlyNode !== null) {
            $query->where('proxy_node_id', $onlyNode->id);
        }

        $nodeIds = $query->pluck('proxy_node_id')->all();
        $queueName = (string) config('librenms-proxy.queue_name', 'default');

        $dispatched = 0;
        foreach ($nodeIds as $nodeId) {
            ApplyProxyBatchJob::dispatch((int) $nodeId)->onQueue($queueName);
            $dispatched++;
        }

        return $dispatched;
    }

    private function markPermanentlyFailed(ProxyNode $node, ProxyIngestBatch $batch, string $reason): void
    {
        $truncated = mb_substr($reason, 0, 1000);

        $batch->forceFill([
            'status' => ProxyIngestBatch::STATUS_FAILED,
            'pending_payload' => null,
            'error_message' => $truncated,
        ])->save();

        ProxyOfflineEvent::query()->create([
            'proxy_node_id' => $node->id,
            'event_type' => 'ingest_batch_failed',
            'severity' => 'critical',
            'occurred_at' => $batch->collected_at > 0 ? $batch->collected_at : time(),
            'message' => sprintf(
                'Queued batch seq #%d (gen %d) on proxy %s failed permanently: %s',
                $batch->seq,
                $batch->chain_generation,
                $node->site_code,
                $truncated,
            ),
            'context' => [
                'batch_id' => $batch->id,
                'seq' => $batch->seq,
                'chain_generation' => $batch->chain_generation,
            ],
        ]);
    }
}
