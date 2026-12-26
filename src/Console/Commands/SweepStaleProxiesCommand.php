<?php

declare(strict_types=1);

namespace BadRush\Proxy\Console\Commands;

use BadRush\Proxy\Services\AlertSuppressionService;
use Illuminate\Console\Command;

final class SweepStaleProxiesCommand extends Command
{
    protected $signature = 'librenms-proxy:sweep-stale {--timeout= : Override offline timeout in seconds}';

    protected $description = 'Mark unreachable proxies offline and mute child device alerts via native alert_schedule.';

    public function handle(AlertSuppressionService $suppression): int
    {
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
