<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Events\ProxyRecovered;
use BadRush\Proxy\Events\ProxyWentOffline;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Proxy-Aware Alert Suppression & Audit Replay Service.
 *
 * When a branch WAN link drops, Central fires a SINGLE `proxy_unreachable` event,
 * creates a native LibreNMS `alert_schedule` maintenance window covering all child
 * devices (zero changes needed to existing NOC alert rules), and lifts it upon recovery.
 */
final class AlertSuppressionService
{
    /**
     * Evaluate all online proxies and mark stale nodes offline with native alert suppression.
     *
     * @return list<ProxyNode> Newly marked offline proxies
     */
    public function sweepStaleProxies(?int $timeoutSeconds = null, ?Carbon $now = null): array
    {
        $timeout = $timeoutSeconds ?? (int) config('librenms-proxy.heartbeat_timeout_seconds', 180);
        $reference = $now ?? now();
        $cutoff = $reference->copy()->subSeconds($timeout);

        /** @var Collection<int, ProxyNode> $staleNodes */
        $staleNodes = ProxyNode::query()
            ->where('status', 'online')
            ->whereNotNull('last_heartbeat_at')
            ->where('last_heartbeat_at', '<', $cutoff)
            ->get();

        $marked = [];
        foreach ($staleNodes as $node) {
            $scheduleId = $this->openNativeMaintenanceWindow($node, $reference);

            $node->forceFill([
                'status' => 'offline',
                'alerts_suppressed' => true,
                'active_alert_schedule_id' => $scheduleId,
                'offline_since' => $reference,
            ])->save();

            $message = sprintf(
                'Proxy %s (%s) unreachable for > %ds; child device alerts muted.',
                $node->name,
                $node->site_code,
                $timeout,
            );

            ProxyOfflineEvent::query()->create([
                'proxy_node_id' => $node->id,
                'event_type' => 'proxy_unreachable',
                'severity' => 'critical',
                'occurred_at' => $reference->getTimestamp(),
                'message' => $message,
                'context' => [
                    'last_heartbeat_at' => $node->last_heartbeat_at?->toIso8601String(),
                    'timeout_seconds' => $timeout,
                    'alert_schedule_id' => $scheduleId,
                ],
            ]);

            $this->writeNativeEventlog(null, $message, 'proxy', 5, $reference);

            $affectedDeviceIds = $node->deviceMaps()
                ->whereNotNull('device_id')
                ->pluck('device_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            ProxyWentOffline::dispatch(
                $node->id,
                $node->proxy_uuid,
                $node->site_code,
                $node->name,
                $reference->getTimestamp(),
                $scheduleId,
                $affectedDeviceIds,
            );

            $marked[] = $node;
        }

        return $marked;
    }

    /**
     * Lift suppression and close any active native `alert_schedule` when a proxy recovers.
     */
    public function markRecoveredIfOffline(ProxyNode $node, ?Carbon $now = null): bool
    {
        $reference = $now ?? now();
        $wasOffline = $node->status === 'offline' || $node->alerts_suppressed;

        $downtimeSec = $node->offline_since !== null
            ? max(0, $reference->getTimestamp() - $node->offline_since->getTimestamp())
            : 0;

        if ($node->active_alert_schedule_id !== null) {
            $this->closeNativeMaintenanceWindow($node->active_alert_schedule_id, $reference);
        }

        $node->forceFill([
            'status' => 'online',
            'alerts_suppressed' => false,
            'active_alert_schedule_id' => null,
            'offline_since' => null,
            'last_heartbeat_at' => $reference,
        ])->save();

        if ($wasOffline) {
            $message = sprintf(
                'Proxy %s (%s) restored after %ds; syncing buffered data.',
                $node->name,
                $node->site_code,
                $downtimeSec,
            );

            ProxyOfflineEvent::query()->create([
                'proxy_node_id' => $node->id,
                'event_type' => 'proxy_recovered',
                'severity' => 'info',
                'occurred_at' => $reference->getTimestamp(),
                'message' => $message,
                'context' => [
                    'downtime_seconds' => $downtimeSec,
                    'queued_batches' => $node->queued_batches,
                ],
            ]);

            $this->writeNativeEventlog(null, $message, 'proxy', 1, $reference);

            ProxyRecovered::dispatch(
                $node->id,
                $node->proxy_uuid,
                $node->site_code,
                $node->name,
                $downtimeSec,
                (int) $node->queued_batches,
                $reference->getTimestamp(),
            );
        }

        return $wasOffline;
    }

    /**
     * Persist authentic local device outage events replayed from a proxy batch.
     * Enforces branch tenant isolation on `device_map_id`, whitelists severity,
     * and mirrors authentic device outages into native LibreNMS `eventlog`.
     *
     * @param  list<array<string, mixed>>  $events
     */
    public function recordReplayedEvents(ProxyNode $node, array $events): int
    {
        /** @var array<int, int|null> $allowedDeviceMapToNativeId */
        $allowedDeviceMapToNativeId = [];
        foreach ($node->deviceMaps()->get(['id', 'device_id']) as $map) {
            $allowedDeviceMapToNativeId[(int) $map->id] = $map->device_id !== null ? (int) $map->device_id : null;
        }

        $inserted = 0;

        foreach ($events as $event) {
            if (! is_array($event)) {
                continue;
            }

            $eventType = is_string($event['event_type'] ?? null) ? trim($event['event_type']) : '';
            $message = is_string($event['message'] ?? null) ? trim($event['message']) : '';
            $occurredAt = is_numeric($event['occurred_at'] ?? null) ? (int) $event['occurred_at'] : 0;

            if ($eventType === '' || $message === '' || $occurredAt <= 0) {
                continue;
            }

            $rawDeviceMapId = $event['device_map_id'] ?? null;
            $deviceMapId = is_numeric($rawDeviceMapId) && array_key_exists((int) $rawDeviceMapId, $allowedDeviceMapToNativeId)
                ? (int) $rawDeviceMapId
                : null;

            $rawSeverity = is_string($event['severity'] ?? null) ? strtolower($event['severity']) : 'warning';
            $severity = in_array($rawSeverity, ['info', 'warning', 'critical'], true)
                ? $rawSeverity
                : 'warning';

            $context = is_array($event['context'] ?? null) ? $event['context'] : null;

            ProxyOfflineEvent::query()->create([
                'proxy_node_id' => $node->id,
                'proxy_device_map_id' => $deviceMapId,
                'event_type' => mb_substr($eventType, 0, 48),
                'severity' => $severity,
                'occurred_at' => $occurredAt,
                'message' => $message,
                'context' => $context,
            ]);

            $nativeDeviceId = $deviceMapId !== null ? $allowedDeviceMapToNativeId[$deviceMapId] : null;
            $nativeSev = match ($severity) {
                'critical' => 5,
                'warning' => 4,
                default => 1,
            };
            $this->writeNativeEventlog(
                $nativeDeviceId,
                $message,
                'proxy',
                $nativeSev,
                Carbon::createFromTimestamp($occurredAt, (string) (config('app.timezone') ?: date_default_timezone_get())),
            );

            $inserted++;
        }

        return $inserted;
    }

    /**
     * Record a self-update outcome (succeeded or rolled_back) reported by a branch agent
     * into both `proxy_offline_events` and native LibreNMS `eventlog`.
     */
    public function recordAgentUpdateEvent(
        ProxyNode $node,
        string $status,
        string $fromVersion,
        string $toVersion,
        ?string $reason = null,
        ?Carbon $now = null,
    ): void {
        $reference = $now ?? now();
        $cleanFrom = ltrim(trim($fromVersion), 'vV') ?: 'unknown';
        $cleanTo = ltrim(trim($toVersion), 'vV') ?: 'unknown';
        $cleanReason = trim((string) ($reason ?? ''));

        if ($status === 'rolled_back') {
            $eventType = 'agent_update_rolled_back';
            $severity = 'critical';
            $nativeSev = 5;
            $message = sprintf(
                'Agent update rolled back on proxy %s (%s): v%s -> v%s failed%s.',
                $node->name,
                $node->site_code,
                $cleanFrom,
                $cleanTo,
                $cleanReason !== '' ? ' ('.$cleanReason.')' : '',
            );
        } else {
            $eventType = 'agent_update_succeeded';
            $severity = 'info';
            $nativeSev = 1;
            $message = sprintf(
                'Agent updated on proxy %s (%s): v%s -> v%s.',
                $node->name,
                $node->site_code,
                $cleanFrom,
                $cleanTo,
            );
        }

        ProxyOfflineEvent::query()->create([
            'proxy_node_id' => $node->id,
            'event_type' => $eventType,
            'severity' => $severity,
            'occurred_at' => $reference->getTimestamp(),
            'message' => $message,
            'context' => array_filter([
                'status' => $status,
                'from_version' => $cleanFrom,
                'to_version' => $cleanTo,
                'reason' => $cleanReason !== '' ? $cleanReason : null,
            ], static fn (mixed $v): bool => $v !== null),
        ]);

        $this->writeNativeEventlog(null, $message, 'proxy', $nativeSev, $reference);
    }

    /**
     * Record a heartbeat-danger warning when an edge proxy poll cycle approaches the
     * 600s LibreNMS RRD heartbeat (poll_took > 120s or cycle_delta > 450s), deduplicated
     * with a 15-minute cooldown per proxy so 30s heartbeats do not spam event tables.
     */
    public function recordSlowPollCycleWarning(
        ProxyNode $node,
        ?int $pollDurationMs,
        ?int $cycleDeltaSec,
        ?Carbon $now = null,
    ): bool {
        $pollWarnMs = max(1000, (int) config('librenms-proxy.poll_duration_warn_ms', 120000));
        $deltaWarnSec = max(60, (int) config('librenms-proxy.cycle_delta_warn_seconds', 450));

        $slowPoll = $pollDurationMs !== null && $pollDurationMs > $pollWarnMs;
        $slowDelta = $cycleDeltaSec !== null && $cycleDeltaSec > $deltaWarnSec;
        if (! $slowPoll && ! $slowDelta) {
            return false;
        }

        $reference = $now ?? now();
        $cooldownCutoff = $reference->getTimestamp() - 900;

        $recentlyLogged = ProxyOfflineEvent::query()
            ->where('proxy_node_id', $node->id)
            ->where('event_type', 'poll_cycle_slow')
            ->where('occurred_at', '>=', $cooldownCutoff)
            ->exists();

        if ($recentlyLogged) {
            return false;
        }

        $pollSec = $pollDurationMs !== null ? round($pollDurationMs / 1000, 1) : 0.0;
        $deltaSec = $cycleDeltaSec ?? 0;

        $message = sprintf(
            'Slow poll cycle on proxy %s (%s): poll_took=%.1fs, cycle_delta=%ds (approaching 600s RRD heartbeat).',
            $node->name,
            $node->site_code,
            $pollSec,
            $deltaSec,
        );

        ProxyOfflineEvent::query()->create([
            'proxy_node_id' => $node->id,
            'event_type' => 'poll_cycle_slow',
            'severity' => 'warning',
            'occurred_at' => $reference->getTimestamp(),
            'message' => $message,
            'context' => [
                'last_poll_duration_ms' => $pollDurationMs,
                'last_cycle_delta_sec' => $cycleDeltaSec,
                'poll_duration_warn_ms' => $pollWarnMs,
                'cycle_delta_warn_seconds' => $deltaWarnSec,
            ],
        ]);

        $this->writeNativeEventlog(null, $message, 'proxy', 4, $reference);

        return true;
    }

    private function openNativeMaintenanceWindow(ProxyNode $node, CarbonInterface $reference): ?int
    {
        if (
            ! config('librenms-proxy.auto_alert_schedule', true)
            || ! Schema::hasTable('alert_schedule')
            || ! Schema::hasTable('alert_schedulables')
        ) {
            return null;
        }

        /** @var list<int> $nativeDeviceIds */
        $nativeDeviceIds = array_values(array_filter(
            array_map(
                static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
                $node->deviceMaps()->whereNotNull('device_id')->pluck('device_id')->all(),
            ),
            static fn (int $id): bool => $id > 0,
        ));

        if ($nativeDeviceIds === []) {
            return null;
        }

        // LibreNMS 26.11 AlertSchedule::scopeIsActive() compares start/end against CarbonImmutable::now('UTC')
        $startUtc = $reference->copy()->utc()->toDateTimeString();
        $endUtc = $reference->copy()->addDays(max(1, $node->retention_days))->utc()->toDateTimeString();

        $scheduleId = (int) DB::table('alert_schedule')->insertGetId([
            'recurring' => 0,
            'start' => $startUtc,
            'end' => $endUtc,
            'title' => sprintf('Proxy WAN Down: %s (%s)', $node->name, $node->site_code),
            'notes' => 'Auto-managed by librenms-proxy while branch WAN link is unreachable.',
            'behavior' => 1, // Skip alerts (LibreNMS MaintenanceBehavior::SKIP_ALERTS)
        ]);

        $rows = [];
        foreach ($nativeDeviceIds as $deviceId) {
            $rows[] = [
                'schedule_id' => $scheduleId,
                'alert_schedulable_id' => $deviceId,
                'alert_schedulable_type' => 'device',
            ];
        }
        DB::table('alert_schedulables')->insert($rows);

        return $scheduleId;
    }

    private function closeNativeMaintenanceWindow(int $scheduleId, CarbonInterface $reference): void
    {
        if (! Schema::hasTable('alert_schedule')) {
            return;
        }

        // Subtract 1s because LibreNMS AlertSchedule::scopeIsActive() uses inclusive `end >= now('UTC')`
        DB::table('alert_schedule')
            ->where('schedule_id', $scheduleId)
            ->update(['end' => $reference->copy()->subSecond()->utc()->toDateTimeString()]);
    }

    private function writeNativeEventlog(?int $deviceId, string $message, string $type, int $severity, CarbonInterface $timestamp): void
    {
        if (! Schema::hasTable('eventlog')) {
            return;
        }

        DB::table('eventlog')->insert([
            'datetime' => $this->formatNativeTimestamp($timestamp),
            'device_id' => $deviceId ?? 0,
            'message' => $message,
            'type' => $type,
            'reference' => null,
            'username' => 'librenms-proxy',
            'severity' => $severity,
        ]);
    }

    private function formatNativeTimestamp(CarbonInterface $timestamp): mixed
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return DB::raw(sprintf('FROM_UNIXTIME(%d)', $timestamp->getTimestamp()));
        }

        return $timestamp->toDateTimeString();
    }
}
