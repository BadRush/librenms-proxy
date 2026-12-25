<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Proxy-Aware Alert Suppression & Audit Replay Service.
 *
 * When a branch WAN link drops, Central fires a SINGLE `proxy_unreachable` event
 * and sets `alerts_suppressed = true` on the ProxyNode, suppressing alert storms
 * for all devices behind that proxy. Once WAN recovers, suppression is lifted and
 * authentic local device outage events captured by the edge proxy are replayed.
 */
final class AlertSuppressionService
{
    /**
     * Evaluate all online proxies and mark stale nodes offline with alert suppression.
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
            $node->forceFill([
                'status' => 'offline',
                'alerts_suppressed' => true,
                'offline_since' => $reference,
            ])->save();

            ProxyOfflineEvent::query()->create([
                'proxy_node_id' => $node->id,
                'event_type' => 'proxy_unreachable',
                'severity' => 'critical',
                'occurred_at' => $reference->getTimestamp(),
                'message' => sprintf(
                    'Branch Proxy %s (%s) unreachable for > %ds; child device alerts suppressed.',
                    $node->name,
                    $node->site_code,
                    $timeout,
                ),
                'context' => [
                    'last_heartbeat_at' => $node->last_heartbeat_at?->toIso8601String(),
                    'timeout_seconds' => $timeout,
                ],
            ]);

            $marked[] = $node;
        }

        return $marked;
    }

    /**
     * Lift suppression when an offline proxy resumes heartbeats.
     */
    public function markRecoveredIfOffline(ProxyNode $node, ?Carbon $now = null): bool
    {
        $reference = $now ?? now();
        $wasOffline = $node->status === 'offline' || $node->alerts_suppressed;

        $downtimeSec = $node->offline_since !== null
            ? max(0, $reference->getTimestamp() - $node->offline_since->getTimestamp())
            : 0;

        $node->forceFill([
            'status' => 'online',
            'alerts_suppressed' => false,
            'offline_since' => null,
            'last_heartbeat_at' => $reference,
        ])->save();

        if ($wasOffline) {
            ProxyOfflineEvent::query()->create([
                'proxy_node_id' => $node->id,
                'event_type' => 'proxy_recovered',
                'severity' => 'info',
                'occurred_at' => $reference->getTimestamp(),
                'message' => sprintf(
                    'Branch Proxy %s (%s) recovered after %ds; chronological replay active.',
                    $node->name,
                    $node->site_code,
                    $downtimeSec,
                ),
                'context' => [
                    'downtime_seconds' => $downtimeSec,
                    'queued_batches' => $node->queued_batches,
                ],
            ]);
        }

        return $wasOffline;
    }

    /**
     * Persist authentic local device outage events replayed from an edge proxy batch.
     * Enforces branch tenant isolation on `device_map_id` and whitelists severity.
     *
     * @param  list<array<string, mixed>>  $events
     */
    public function recordReplayedEvents(ProxyNode $node, array $events): int
    {
        /** @var array<int, bool> $allowedDeviceMapIds */
        $allowedDeviceMapIds = array_fill_keys(
            array_map('intval', $node->deviceMaps()->pluck('id')->all()),
            true,
        );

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
            $deviceMapId = is_numeric($rawDeviceMapId) && isset($allowedDeviceMapIds[(int) $rawDeviceMapId])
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
            $inserted++;
        }

        return $inserted;
    }
}
