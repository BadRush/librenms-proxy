<?php

declare(strict_types=1);

namespace BadRush\Proxy\Console\Commands;

use BadRush\Proxy\Models\ProxyIngestBatch;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Services\ProxyQueueDrainService;
use Illuminate\Console\Command;

final class DrainProxyQueueCommand extends Command
{
    protected $signature = 'librenms-proxy:drain-queue
        {--proxy= : Limit draining to a specific proxy site_code}
        {--sync : Drain queued batches synchronously in the foreground instead of dispatching queue jobs}
        {--limit= : Maximum batches to drain per proxy in --sync mode}';

    protected $description = 'Dispatch or synchronously drain queued proxy ingest batches in strict FIFO order.';

    public function handle(ProxyQueueDrainService $drainService): int
    {
        $onlyNode = null;
        $siteCode = $this->option('proxy');
        if (is_string($siteCode) && trim($siteCode) !== '') {
            /** @var ProxyNode|null $onlyNode */
            $onlyNode = ProxyNode::query()->where('site_code', trim($siteCode))->first();
            if ($onlyNode === null) {
                $this->error("Proxy site_code '{$siteCode}' not found.");

                return self::FAILURE;
            }
        }

        if ((bool) $this->option('sync')) {
            $rawLimit = $this->option('limit');
            $limit = is_numeric($rawLimit) && (int) $rawLimit > 0 ? (int) $rawLimit : null;

            $nodes = $onlyNode !== null
                ? [$onlyNode]
                : ProxyNode::query()
                    ->whereIn(
                        'id',
                        ProxyIngestBatch::query()
                            ->where('status', ProxyIngestBatch::STATUS_QUEUED)
                            ->select('proxy_node_id')
                            ->distinct(),
                    )
                    ->get()
                    ->all();

            $totalProcessed = 0;
            $totalFailed = 0;
            $totalRemaining = 0;

            foreach ($nodes as $node) {
                $res = $drainService->drainForProxy($node, $limit);
                $totalProcessed += $res['processed'];
                $totalFailed += $res['failed'];
                $totalRemaining += $res['remaining'];
            }

            $this->info(sprintf(
                'Drained %d batch(es) synchronously (%d failed, %d remaining).',
                $totalProcessed,
                $totalFailed,
                $totalRemaining,
            ));

            return self::SUCCESS;
        }

        $dispatched = $drainService->dispatchPendingProxies($onlyNode);
        $this->info(sprintf('Dispatched FIFO drain job(s) for %d proxy node(s).', $dispatched));

        return self::SUCCESS;
    }
}
