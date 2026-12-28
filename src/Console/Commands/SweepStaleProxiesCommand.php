<?php

declare(strict_types=1);

namespace BadRush\Proxy\Console\Commands;

use BadRush\Proxy\Services\AlertSuppressionService;
use BadRush\Proxy\Services\PollerGroupSyncService;
use Illuminate\Console\Command;

final class SweepStaleProxiesCommand extends Command
{
    protected $signature = 'librenms-proxy:sweep-stale {--timeout= : Override offline timeout in seconds}';

    protected $description = 'Mark unreachable proxies offline and mute child device alerts via native alert_schedule.';

    public function handle(AlertSuppressionService $suppression, PollerGroupSyncService $pollerGroupSync): int
    {
        $reconciled = $pollerGroupSync->reconcileNativePollerGroups();
        if ($reconciled['synced'] > 0 || $reconciled['detached'] > 0) {
            $this->info(sprintf(
                'Reconciled native poller_group devices: %d synced, %d detached.',
                $reconciled['synced'],
                $reconciled['detached'],
            ));
        }

        $rawTimeout = $this->option('timeout');
        $timeout = is_numeric($rawTimeout) && (int) $rawTimeout > 0 ? (int) $rawTimeout : null;

        $marked = $suppression->sweepStaleProxies($timeout);

        if ($marked === []) {
            $this->info('All online proxies healthy.');

            return self::SUCCESS;
        }

        foreach ($marked as $node) {
            $this->warn(sprintf('Proxy %s (%s) marked offline; child alerts muted.', $node->name, $node->site_code));
        }

        return self::SUCCESS;
    }
}
