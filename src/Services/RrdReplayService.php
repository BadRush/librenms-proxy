<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Applies chronologically ordered historical telemetry to native LibreNMS RRD files.
 *
 * Zero-Gap Invariant:
 * Because proxy-managed devices are isolated in a dedicated poller_group and
 * edge proxies drain their SQLite WAL queue strictly FIFO (ORDER BY seq ASC),
 * updates arrive with monotonically increasing timestamps (last_update < ts_1 < ts_2 ...).
 * As long as step <= heartbeat (e.g. 300s <= 600s), RRDtool accepts the entire
 * offline backlog cleanly with ZERO NaN gaps.
 */
final class RrdReplayService
{
    /**
     * Exact native LibreNMS 26.x `LibreNMS\RRD\PortRrd::COUNTERS` dataset list.
     *
     * @var list<string>
     */
    public const PORT_COUNTERS = [
        'INOCTETS',
        'OUTOCTETS',
        'INERRORS',
        'OUTERRORS',
        'INUCASTPKTS',
        'OUTUCASTPKTS',
        'INNUCASTPKTS',
        'OUTNUCASTPKTS',
        'INDISCARDS',
        'OUTDISCARDS',
        'INUNKNOWNPROTOS',
        'INBROADCASTPKTS',
        'OUTBROADCASTPKTS',
        'INMULTICASTPKTS',
        'OUTMULTICASTPKTS',
    ];

    /**
     * Exact native LibreNMS 26.x `icmp-perf.rrd` dataset list (`FpingResponse::saveStats`).
     *
     * @var list<string>
     */
    public const ICMP_PERF_DS = ['avg', 'xmt', 'rcv', 'min', 'max'];

    public function __construct(
        private readonly string $rrdDir,
        private readonly string $rrdtoolBinary = 'rrdtool',
        private readonly ?string $rrdcachedAddress = null,
    ) {}

    /**
     * Resolve and validate an RRD file path strictly inside $rrdDir.
     */
    public function resolveRrdPath(string $logicalHostname, string $rrdFilename): string
    {
        $safeHost = preg_replace('/[^A-Za-z0-9._-]/', '_', $logicalHostname) ?? '';
        $safeFile = preg_replace('/[^A-Za-z0-9._-]/', '_', $rrdFilename) ?? '';

        if ($safeHost === '' || $safeFile === '' || ! str_ends_with($safeFile, '.rrd')) {
            throw new RuntimeException('Invalid RRD hostname or filename.');
        }

        $hostDir = rtrim($this->rrdDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$safeHost;
        if (! is_dir($hostDir) && ! @mkdir($hostDir, 0775, true) && ! is_dir($hostDir)) {
            throw new RuntimeException("Failed to create RRD host directory: {$hostDir}");
        }

        return $hostDir.DIRECTORY_SEPARATOR.$safeFile;
    }

    /**
     * Ensure a native LibreNMS 26.x `icmp-perf.rrd` exists (`avg:xmt:rcv:min:max`).
     */
    public function ensureIcmpPerfRrd(string $rrdPath, int $startEpoch, int $step = 300, int $heartbeat = 600): void
    {
        if (is_file($rrdPath)) {
            return;
        }

        $cmd = [
            $this->rrdtoolBinary,
            'create',
            $rrdPath,
            '--start',
            (string) ($startEpoch - $step),
            '--step',
            (string) $step,
        ];

        foreach (self::ICMP_PERF_DS as $ds) {
            $cmd[] = "DS:{$ds}:GAUGE:{$heartbeat}:0:65535";
        }

        $cmd[] = 'RRA:AVERAGE:0.5:1:2016';
        $cmd[] = 'RRA:MIN:0.5:1:2016';
        $cmd[] = 'RRA:MAX:0.5:1:2016';

        $this->runProcess($cmd);
    }

    /**
     * Ensure a legacy `ping-perf.rrd` exists (kept for backward compatibility).
     */
    public function ensurePingRrd(string $rrdPath, int $startEpoch, int $step = 300, int $heartbeat = 600): void
    {
        if (is_file($rrdPath)) {
            return;
        }

        $cmd = [
            $this->rrdtoolBinary,
            'create',
            $rrdPath,
            '--start',
            (string) ($startEpoch - $step),
            '--step',
            (string) $step,
            "DS:ping:GAUGE:{$heartbeat}:0:65535",
            'RRA:AVERAGE:0.5:1:2016',
            'RRA:MIN:0.5:1:2016',
            'RRA:MAX:0.5:1:2016',
        ];

        $this->runProcess($cmd);
    }

    /**
     * Ensure a native LibreNMS 26.x 15-DS port traffic RRD exists (`PortRrd::COUNTERS`).
     */
    public function ensurePortRrd(string $rrdPath, int $startEpoch, int $step = 300, int $heartbeat = 600): void
    {
        if (is_file($rrdPath)) {
            return;
        }

        $cmd = [
            $this->rrdtoolBinary,
            'create',
            $rrdPath,
            '--start',
            (string) ($startEpoch - $step),
            '--step',
            (string) $step,
        ];

        foreach (self::PORT_COUNTERS as $ds) {
            $cmd[] = "DS:{$ds}:DERIVE:{$heartbeat}:0:12500000000";
        }

        $cmd[] = 'RRA:AVERAGE:0.5:1:2016';
        $cmd[] = 'RRA:MAX:0.5:1:2016';

        $this->runProcess($cmd);
    }

    /**
     * Ensure a native LibreNMS 26.x `uptime.rrd` exists (`DS:uptime:GAUGE`).
     */
    public function ensureUptimeRrd(string $rrdPath, int $startEpoch, int $step = 300, int $heartbeat = 600): void
    {
        if (is_file($rrdPath)) {
            return;
        }

        $this->runProcess([
            $this->rrdtoolBinary,
            'create',
            $rrdPath,
            '--start',
            (string) ($startEpoch - $step),
            '--step',
            (string) $step,
            "DS:uptime:GAUGE:{$heartbeat}:0:U",
            'RRA:AVERAGE:0.5:1:2016',
            'RRA:MAX:0.5:1:2016',
        ]);
    }

    /**
     * Ensure a native LibreNMS 26.x `processor-*.rrd` exists (`DS:usage:GAUGE:-273:1000`).
     */
    public function ensureProcessorRrd(string $rrdPath, int $startEpoch, int $step = 300, int $heartbeat = 600): void
    {
        if (is_file($rrdPath)) {
            return;
        }

        $this->runProcess([
            $this->rrdtoolBinary,
            'create',
            $rrdPath,
            '--start',
            (string) ($startEpoch - $step),
            '--step',
            (string) $step,
            "DS:usage:GAUGE:{$heartbeat}:-273:1000",
            'RRA:AVERAGE:0.5:1:2016',
            'RRA:MAX:0.5:1:2016',
        ]);
    }

    /**
     * Ensure a native LibreNMS 26.x `mempool-*.rrd` exists (`DS:used:GAUGE`, `DS:free:GAUGE`).
     */
    public function ensureMempoolRrd(string $rrdPath, int $startEpoch, int $step = 300, int $heartbeat = 600): void
    {
        if (is_file($rrdPath)) {
            return;
        }

        $this->runProcess([
            $this->rrdtoolBinary,
            'create',
            $rrdPath,
            '--start',
            (string) ($startEpoch - $step),
            '--step',
            (string) $step,
            "DS:used:GAUGE:{$heartbeat}:0:U",
            "DS:free:GAUGE:{$heartbeat}:0:U",
            'RRA:AVERAGE:0.5:1:2016',
            'RRA:MAX:0.5:1:2016',
        ]);
    }

    /**
     * Ensure a native LibreNMS 26.x `sensor-*.rrd` exists (`DS:sensor:GAUGE:U:U`).
     */
    public function ensureSensorRrd(string $rrdPath, int $startEpoch, int $step = 300, int $heartbeat = 600): void
    {
        if (is_file($rrdPath)) {
            return;
        }

        $this->runProcess([
            $this->rrdtoolBinary,
            'create',
            $rrdPath,
            '--start',
            (string) ($startEpoch - $step),
            '--step',
            (string) $step,
            "DS:sensor:GAUGE:{$heartbeat}:U:U",
            'RRA:AVERAGE:0.5:1:2016',
            'RRA:MIN:0.5:1:2016',
            'RRA:MAX:0.5:1:2016',
        ]);
    }

    public function lastUpdate(string $rrdPath): int
    {
        if (! is_file($rrdPath)) {
            return 0;
        }

        $cmd = [$this->rrdtoolBinary, 'last'];
        if ($this->rrdcachedAddress !== null && $this->rrdcachedAddress !== '') {
            $cmd[] = '--daemon';
            $cmd[] = $this->rrdcachedAddress;
        }
        $cmd[] = $rrdPath;

        return (int) trim($this->runProcess($cmd));
    }

    /**
     * Apply a chronological batch of samples to an RRD file.
     * Skips timestamps <= last_update (idempotent replay safety) and enforces strict ordering.
     * Passing `$template` (e.g. `['INOCTETS', 'OUTOCTETS']`) uses `rrdtool update --template`
     * so partial counter updates work cleanly against existing 15-DS native LibreNMS RRD files.
     *
     * @param  list<array{ts: int, values: list<int|float|string>}>  $samples
     * @param  list<string>|null  $template
     * @return array{applied: int, skipped: int, last_ts: int}
     */
    public function replaySamples(string $rrdPath, array $samples, ?array $template = null): array
    {
        if ($samples === []) {
            return ['applied' => 0, 'skipped' => 0, 'last_ts' => $this->lastUpdate($rrdPath)];
        }

        usort($samples, static fn (array $a, array $b): int => $a['ts'] <=> $b['ts']);

        $lastTs = $this->lastUpdate($rrdPath);
        $updateArgs = [];
        $skipped = 0;

        foreach ($samples as $sample) {
            $ts = $sample['ts'];
            if ($ts <= $lastTs) {
                $skipped++;

                continue;
            }

            $encodedValues = array_map(
                static fn (int|float|string $v): string => (string) $v,
                $sample['values'],
            );
            $updateArgs[] = $ts.':'.implode(':', $encodedValues);
            $lastTs = $ts;
        }

        if ($updateArgs === []) {
            return ['applied' => 0, 'skipped' => $skipped, 'last_ts' => $lastTs];
        }

        $cmd = [$this->rrdtoolBinary, 'update', $rrdPath];
        if ($this->rrdcachedAddress !== null && $this->rrdcachedAddress !== '') {
            $cmd[] = '--daemon';
            $cmd[] = $this->rrdcachedAddress;
        }
        if ($template !== null && $template !== []) {
            $cmd[] = '--template';
            $cmd[] = implode(':', $template);
        }
        foreach ($updateArgs as $arg) {
            $cmd[] = $arg;
        }

        $this->runProcess($cmd);

        return [
            'applied' => count($updateArgs),
            'skipped' => $skipped,
            'last_ts' => $lastTs,
        ];
    }

    /**
     * Fetch RRD values over a time range and count valid vs NaN buckets (for verification).
     * When `$dsNames` is provided, only those dataset columns are checked for NaN.
     *
     * @param  list<string>|null  $dsNames
     * @return array{total: int, valid: int, nan: int, rows: array<int, list<string>>}
     */
    public function fetchRange(
        string $rrdPath,
        int $startEpoch,
        int $endEpoch,
        string $cf = 'AVERAGE',
        ?array $dsNames = null,
    ): array {
        $cmd = [
            $this->rrdtoolBinary,
            'fetch',
            $rrdPath,
            $cf,
            '--start',
            (string) $startEpoch,
            '--end',
            (string) $endEpoch,
        ];
        if ($this->rrdcachedAddress !== null && $this->rrdcachedAddress !== '') {
            $cmd[] = '--daemon';
            $cmd[] = $this->rrdcachedAddress;
        }

        $output = $this->runProcess($cmd);
        $lines = preg_split('/\R/', trim($output)) ?: [];

        $targetIndices = null;
        if ($dsNames !== null && $dsNames !== [] && isset($lines[0])) {
            $headers = preg_split('/\s+/', trim($lines[0])) ?: [];
            $targetIndices = [];
            foreach ($headers as $idx => $headerName) {
                if (in_array($headerName, $dsNames, true)) {
                    $targetIndices[] = $idx;
                }
            }
        }

        $rows = [];
        $valid = 0;
        $nan = 0;

        foreach ($lines as $line) {
            if (! preg_match('/^(\d+):\s+(.+)$/', trim($line), $matches)) {
                continue;
            }

            $ts = (int) $matches[1];
            if ($ts < $startEpoch || $ts > $endEpoch) {
                continue;
            }

            $cols = preg_split('/\s+/', trim($matches[2])) ?: [];
            $rows[$ts] = $cols;

            $colsToCheck = $cols;
            if ($targetIndices !== null && $targetIndices !== []) {
                $colsToCheck = [];
                foreach ($targetIndices as $idx) {
                    $colsToCheck[] = $cols[$idx] ?? 'nan';
                }
            }

            $hasNan = false;
            foreach ($colsToCheck as $col) {
                if (strtolower($col) === 'nan' || strtolower($col) === '-nan') {
                    $hasNan = true;
                    break;
                }
            }

            if ($hasNan) {
                $nan++;
            } else {
                $valid++;
            }
        }

        return [
            'total' => $valid + $nan,
            'valid' => $valid,
            'nan' => $nan,
            'rows' => $rows,
        ];
    }

    /**
     * @param  list<string>  $command
     */
    private function runProcess(array $command): string
    {
        $process = new Process($command);
        $process->setTimeout(30);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                'rrdtool command failed (%d): %s',
                $process->getExitCode() ?? -1,
                trim($process->getErrorOutput() ?: $process->getOutput()),
            ));
        }

        return $process->getOutput();
    }
}
