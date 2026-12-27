<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Models\ProxyDiscoveryJob;
use BadRush\Proxy\Models\ProxyIngestBatch;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Chunked database retention & pruning service for plugin operational history tables.
 *
 * Safety invariants:
 * - NEVER prunes `proxy_ingest_batches` with status `queued` or `failed`.
 * - NEVER prunes active `proxy_discovery_jobs` (`queued` / `dispatched`).
 * - Always retains the latest completed discovery job per `proxy_device_map_id`
 *   so the UI's `Last Discovery` summary stays populated.
 */
final class HistoryPruningService
{
    /**
     * @return array{batches: int, events: int, discovery_jobs: int}
     */
    public function prune(
        ?int $batchesDays = null,
        ?int $eventsDays = null,
        ?int $discoveryDays = null,
        bool $dryRun = false,
        int $chunkSize = 1000,
        ?Carbon $now = null,
    ): array {
        $reference = $now ?? now();
        $chunk = max(50, $chunkSize);

        $bDays = max(1, $batchesDays ?? (int) config('librenms-proxy.batch_history_retention_days', 30));
        $eDays = max(1, $eventsDays ?? (int) config('librenms-proxy.event_history_retention_days', 90));
        $dDays = max(1, $discoveryDays ?? (int) config('librenms-proxy.discovery_history_retention_days', 30));

        $batchesCutoff = $reference->copy()->subDays($bDays);
        $eventsCutoffEpoch = $reference->copy()->subDays($eDays)->getTimestamp();
        $discoveryCutoff = $reference->copy()->subDays($dDays);

        $batchesQuery = ProxyIngestBatch::query();
        $batchesQuery
            ->whereIn('status', [ProxyIngestBatch::STATUS_APPLIED, ProxyIngestBatch::STATUS_REJECTED])
            ->where('received_at', '<', $batchesCutoff);

        $eventsQuery = ProxyOfflineEvent::query();
        $eventsQuery->where('occurred_at', '<', $eventsCutoffEpoch);

        // Preserve the single most recent completed discovery job per device map
        $latestCompletedIds = ProxyDiscoveryJob::query()
            ->where('status', ProxyDiscoveryJob::STATUS_COMPLETED)
            ->select(DB::raw('MAX(id) as max_id'))
            ->groupBy('proxy_device_map_id')
            ->pluck('max_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $discoveryQuery = ProxyDiscoveryJob::query();
        $discoveryQuery
            ->whereIn('status', [ProxyDiscoveryJob::STATUS_COMPLETED, ProxyDiscoveryJob::STATUS_FAILED])
            ->whereNotNull('completed_at')
            ->where('completed_at', '<', $discoveryCutoff);

        if ($latestCompletedIds !== []) {
            $discoveryQuery->whereNotIn('id', $latestCompletedIds);
        }

        if ($dryRun) {
            return [
                'batches' => $batchesQuery->count(),
                'events' => $eventsQuery->count(),
                'discovery_jobs' => $discoveryQuery->count(),
            ];
        }

        return [
            'batches' => $this->deleteInChunks($batchesQuery, $chunk),
            'events' => $this->deleteInChunks($eventsQuery, $chunk),
            'discovery_jobs' => $this->deleteInChunks($discoveryQuery, $chunk),
        ];
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $baseQuery
     */
    private function deleteInChunks(Builder $baseQuery, int $chunkSize): int
    {
        $deleted = 0;

        while (true) {
            $ids = (clone $baseQuery)
                ->orderBy('id')
                ->limit($chunkSize)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted += $baseQuery->getModel()->newQuery()->whereIn('id', $ids)->delete();

            if (count($ids) < $chunkSize) {
                break;
            }
        }

        return $deleted;
    }
}
