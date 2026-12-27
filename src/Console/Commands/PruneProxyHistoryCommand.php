<?php

declare(strict_types=1);

namespace BadRush\Proxy\Console\Commands;

use BadRush\Proxy\Services\HistoryPruningService;
use Illuminate\Console\Command;

final class PruneProxyHistoryCommand extends Command
{
    protected $signature = 'librenms-proxy:prune-history
        {--batches-days= : Override retention days for applied/rejected ingest batches}
        {--events-days= : Override retention days for offline/audit events}
        {--discovery-days= : Override retention days for completed/failed discovery jobs}
        {--dry-run : Report how many rows would be pruned without deleting}';

    protected $description = 'Prune old applied ingest batches, offline events, and completed discovery jobs safely in chunks.';

    public function handle(HistoryPruningService $pruner): int
    {
        $batchesDays = $this->parsePositiveIntOption('batches-days');
        $eventsDays = $this->parsePositiveIntOption('events-days');
        $discoveryDays = $this->parsePositiveIntOption('discovery-days');
        $dryRun = (bool) $this->option('dry-run');

        $counts = $pruner->prune($batchesDays, $eventsDays, $discoveryDays, $dryRun);

        $prefix = $dryRun ? '[DRY-RUN] Would prune' : 'Pruned';
        $this->info(sprintf(
            '%s %d ingest batch(es), %d offline event(s), and %d discovery job(s).',
            $prefix,
            $counts['batches'],
            $counts['events'],
            $counts['discovery_jobs'],
        ));

        return self::SUCCESS;
    }

    private function parsePositiveIntOption(string $name): ?int
    {
        $raw = $this->option($name);

        return is_numeric($raw) && (int) $raw > 0 ? (int) $raw : null;
    }
}
