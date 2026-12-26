<?php

declare(strict_types=1);

namespace BadRush\Proxy\Console\Commands;

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Services\ReverseSnmpRelayService;
use Illuminate\Console\Command;

final class ScheduleProxyDiscoveryCommand extends Command
{
    protected $signature = 'librenms-proxy:schedule-discovery
        {--proxy= : Limit discovery scheduling to a specific proxy site_code}
        {--device= : Queue discovery for a specific logical_hostname}
        {--force : Queue discovery even if device was recently discovered}';

    protected $description = 'Queue periodic or on-demand outbound Reverse SNMP discovery jobs for proxy-managed devices.';

    public function handle(ReverseSnmpRelayService $relayService): int
    {
        $deviceHost = $this->option('device');
        if (is_string($deviceHost) && trim($deviceHost) !== '') {
            /** @var ProxyDeviceMap|null $map */
            $map = ProxyDeviceMap::query()
                ->where('logical_hostname', trim($deviceHost))
                ->where('enabled', true)
                ->first();

            if ($map === null) {
                $this->error("Enabled proxy device '{$deviceHost}' not found.");

                return self::FAILURE;
            }

            $job = $relayService->enqueueForDevice($map, 'manual');
            $this->info(sprintf('Queued discovery job #%d for %s.', $job->id, $map->logical_hostname));

            return self::SUCCESS;
        }

        $node = null;
        $siteCode = $this->option('proxy');
        if (is_string($siteCode) && trim($siteCode) !== '') {
            /** @var ProxyNode|null $node */
            $node = ProxyNode::query()->where('site_code', trim($siteCode))->first();
            if ($node === null) {
                $this->error("Proxy site_code '{$siteCode}' not found.");

                return self::FAILURE;
            }
        }

        $force = (bool) $this->option('force');
        $queued = $relayService->enqueueStaleDevices($node, $force);

        $this->info(sprintf('Queued %d proxy discovery job(s).', $queued));

        return self::SUCCESS;
    }
}
