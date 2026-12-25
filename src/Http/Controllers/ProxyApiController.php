<?php

declare(strict_types=1);

namespace BadRush\Proxy\Http\Controllers;

use BadRush\Proxy\Http\Middleware\AuthenticateProxy;
use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyIngestBatch;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use BadRush\Proxy\Services\AlertSuppressionService;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Services\ManifestCompiler;
use BadRush\Proxy\Services\RrdReplayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProxyApiController
{
    public function __construct(
        private readonly HmacChainVerifier $verifier,
        private readonly ManifestCompiler $manifestCompiler,
        private readonly RrdReplayService $rrdReplay,
        private readonly AlertSuppressionService $alertSuppression,
    ) {}

    public function heartbeat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'agent_epoch' => ['required', 'integer', 'min:0'],
            'queued_batches' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
            'sqlite_bytes' => ['nullable', 'integer', 'min:0'],
            'agent_version' => ['nullable', 'string', 'max:32'],
        ]);

        $node = $this->resolveNode($request);
        $agentEpoch = (int) $validated['agent_epoch'];

        $skew = $this->verifier->evaluateClockSkew(
            $agentEpoch,
            null,
            (int) config('librenms-proxy.clock_skew_warn_seconds', 5),
            (int) config('librenms-proxy.clock_skew_reject_seconds', 60),
        );

        $node->forceFill([
            'queued_batches' => (int) ($validated['queued_batches'] ?? 0),
            'sqlite_bytes' => (int) ($validated['sqlite_bytes'] ?? 0),
            'agent_version' => (string) ($validated['agent_version'] ?? ''),
            'last_clock_skew_sec' => $skew['skew_sec'],
        ]);

        $recovered = $this->alertSuppression->markRecoveredIfOffline($node);

        if ($skew['status'] === 'warn' || $skew['status'] === 'reject') {
            ProxyOfflineEvent::query()->create([
                'proxy_node_id' => $node->id,
                'event_type' => 'clock_skew_warning',
                'severity' => $skew['status'] === 'reject' ? 'critical' : 'warning',
                'occurred_at' => time(),
                'message' => sprintf(
                    'Clock skew detected on proxy %s (%ds). Check NTP/Chrony synchronization.',
                    $node->site_code,
                    $skew['skew_sec'],
                ),
                'context' => $skew,
            ]);
        }

        return response()->json([
            'status' => 'ok',
            'server_epoch' => time(),
            'clock_skew_sec' => $skew['skew_sec'],
            'clock_status' => $skew['status'],
            'recovered' => $recovered,
            'manifest_version' => $node->manifest_version,
            'last_acked_seq' => $node->last_acked_seq,
            'last_chain_hash' => $node->last_chain_hash,
        ]);
    }

    public function manifest(Request $request): JsonResponse
    {
        $node = $this->resolveNode($request);
        $etag = sprintf('"v%d"', $node->manifest_version);

        if ($request->header('If-None-Match') === $etag) {
            return response()->json(null, 304, ['ETag' => $etag]);
        }

        return response()->json($this->manifestCompiler->compile($node), 200, ['ETag' => $etag]);
    }

    public function ingest(Request $request): JsonResponse
    {
        $node = $this->resolveNode($request);

        $agentTimestamp = (int) $request->header('X-Proxy-Timestamp', '0');
        $skew = $this->verifier->evaluateClockSkew(
            $agentTimestamp,
            null,
            (int) config('librenms-proxy.clock_skew_warn_seconds', 5),
            (int) config('librenms-proxy.clock_skew_reject_seconds', 60),
        );

        if ($skew['status'] === 'reject') {
            return response()->json([
                'error' => 'clock_skew_exceeded',
                'clock_skew_sec' => $skew['skew_sec'],
                'server_epoch' => time(),
            ], 422);
        }

        $seq = (int) $request->input('seq', 0);
        $headerSeqRaw = $request->header('X-Proxy-Seq');
        if ($headerSeqRaw !== null && $headerSeqRaw !== '' && (int) $headerSeqRaw !== $seq) {
            return response()->json(['error' => 'seq_header_mismatch'], 422);
        }

        $collectedAt = (int) $request->input('collected_at', 0);
        $prevHash = (string) $request->input('prev_hash', '');
        $chainHash = (string) $request->input('chain_hash', '');
        $rawPayloadJson = (string) $request->input('payload_raw', '');
        $signatureHeader = (string) $request->header('X-Proxy-Signature', '');

        if ($seq <= 0 || $collectedAt <= 0 || $rawPayloadJson === '') {
            return response()->json(['error' => 'invalid_batch_envelope'], 422);
        }

        /** @var array<string, mixed>|null $payload */
        $payload = json_decode($rawPayloadJson, true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'malformed_payload_json'], 422);
        }

        /** @var JsonResponse $response */
        $response = DB::transaction(function () use (
            $node,
            $seq,
            $collectedAt,
            $prevHash,
            $chainHash,
            $rawPayloadJson,
            $signatureHeader,
            $payload,
        ): JsonResponse {
            /** @var ProxyNode $lockedNode */
            $lockedNode = ProxyNode::query()->whereKey($node->id)->lockForUpdate()->firstOrFail();

            $verification = $this->verifier->verifyBatch(
                $lockedNode,
                $seq,
                $collectedAt,
                $prevHash,
                $chainHash,
                $rawPayloadJson,
                $signatureHeader,
            );

            if ($verification['status'] === 'duplicate') {
                return response()->json([
                    'status' => 'already_acked',
                    'acked_seq' => $lockedNode->last_acked_seq,
                    'last_chain_hash' => $lockedNode->last_chain_hash,
                ], 200);
            }

            if (! $verification['valid']) {
                $httpCode = in_array($verification['status'], ['invalid_signature', 'invalid_chain_hash'], true)
                    ? 401
                    : 409;

                return response()->json([
                    'error' => $verification['status'],
                    'expected_seq' => $verification['expected_seq'],
                    'expected_prev_hash' => $lockedNode->last_chain_hash,
                ], $httpCode);
            }

            /** @var list<array<string, mixed>> $samples */
            $samples = is_array($payload['samples'] ?? null) ? $payload['samples'] : [];

            $appliedRrdUpdates = $this->applyTelemetrySamples($lockedNode, $samples);

            /** @var list<array{device_map_id?: int|null, event_type: string, severity?: string, occurred_at: int, message: string, context?: array<string, mixed>}> $events */
            $events = is_array($payload['events'] ?? null) ? $payload['events'] : [];
            $appliedEvents = $events !== []
                ? $this->alertSuppression->recordReplayedEvents($lockedNode, $events)
                : 0;

            ProxyIngestBatch::query()->create([
                'proxy_node_id' => $lockedNode->id,
                'seq' => $seq,
                'collected_at' => $collectedAt,
                'prev_hash' => $prevHash,
                'chain_hash' => $verification['computed_chain_hash'],
                'payload_sha256' => $verification['computed_payload_sha256'],
                'sample_count' => count($samples),
                'status' => 'applied',
                'received_at' => now(),
            ]);

            $lockedNode->forceFill([
                'last_acked_seq' => $seq,
                'last_chain_hash' => $verification['computed_chain_hash'],
                'last_heartbeat_at' => now(),
                'status' => 'online',
            ])->save();

            return response()->json([
                'status' => 'applied',
                'acked_seq' => $seq,
                'last_chain_hash' => $verification['computed_chain_hash'],
                'applied_rrd_updates' => $appliedRrdUpdates,
                'applied_events' => $appliedEvents,
            ], 200);
        });

        return $response;
    }

    /**
     * @param  list<array<string, mixed>>  $samples
     */
    private function applyTelemetrySamples(ProxyNode $node, array $samples): int
    {
        $applied = 0;
        $step = max(60, $node->poll_interval_sec);

        /** @var array<string, bool> $allowedHosts */
        $allowedHosts = array_fill_keys(
            ProxyDeviceMap::query()
                ->where('proxy_node_id', $node->id)
                ->where('enabled', true)
                ->pluck('logical_hostname')
                ->all(),
            true,
        );

        foreach ($samples as $sample) {
            $logicalHost = (string) ($sample['logical_hostname'] ?? '');
            $ts = (int) ($sample['ts'] ?? 0);

            // Strict branch tenant isolation: never allow a proxy to write RRD/inventory for another branch's device
            if ($logicalHost === '' || $ts <= 0 || ! isset($allowedHosts[$logicalHost])) {
                continue;
            }

            // Update detected OS / hardware / serial number if reported by edge agent
            if (isset($sample['inventory']) && is_array($sample['inventory'])) {
                $inv = $sample['inventory'];
                ProxyDeviceMap::query()
                    ->where('proxy_node_id', $node->id)
                    ->where('logical_hostname', $logicalHost)
                    ->update([
                        'detected_os' => $inv['os'] ?? null,
                        'detected_hardware' => $inv['hardware'] ?? null,
                        'detected_serial' => $inv['serial'] ?? null,
                    ]);
            }

            // Apply native LibreNMS 26.x ICMP perf RRD update (`icmp-perf.rrd`)
            if (isset($sample['icmp']) && is_array($sample['icmp']) && array_key_exists('rtt_avg_ms', $sample['icmp'])) {
                $avg = (float) $sample['icmp']['rtt_avg_ms'];
                $min = (float) ($sample['icmp']['rtt_min_ms'] ?? $avg);
                $max = (float) ($sample['icmp']['rtt_max_ms'] ?? $avg);
                $xmt = (int) ($sample['icmp']['xmt'] ?? 2);
                $lossPct = (float) ($sample['icmp']['packet_loss_pct'] ?? 0.0);
                $rcv = isset($sample['icmp']['rcv'])
                    ? (int) $sample['icmp']['rcv']
                    : (int) round($xmt * max(0.0, min(100.0, 100.0 - $lossPct)) / 100.0);

                $rrdPath = $this->rrdReplay->resolveRrdPath($logicalHost, 'icmp-perf.rrd');
                $this->rrdReplay->ensureIcmpPerfRrd($rrdPath, $ts, $step, $step * 2);
                $res = $this->rrdReplay->replaySamples(
                    $rrdPath,
                    [['ts' => $ts, 'values' => [$avg, $xmt, $rcv, $min, $max]]],
                    RrdReplayService::ICMP_PERF_DS,
                );
                $applied += $res['applied'];
            }

            // Apply native LibreNMS 26.x IF-MIB 64-bit port counter updates via --template
            if (isset($sample['ports']) && is_array($sample['ports'])) {
                foreach ($sample['ports'] as $port) {
                    if (! is_array($port) || ! isset($port['port_id'], $port['in_octets'], $port['out_octets'])) {
                        continue;
                    }

                    $rrdFile = sprintf('port-id%d.rrd', (int) $port['port_id']);
                    $rrdPath = $this->rrdReplay->resolveRrdPath($logicalHost, $rrdFile);
                    $this->rrdReplay->ensurePortRrd($rrdPath, $ts, $step, $step * 2);
                    $res = $this->rrdReplay->replaySamples(
                        $rrdPath,
                        [['ts' => $ts, 'values' => [(int) $port['in_octets'], (int) $port['out_octets']]]],
                        ['INOCTETS', 'OUTOCTETS'],
                    );
                    $applied += $res['applied'];
                }
            }
        }

        return $applied;
    }

    private function resolveNode(Request $request): ProxyNode
    {
        /** @var ProxyNode $node */
        $node = $request->attributes->get(AuthenticateProxy::REQUEST_ATTRIBUTE);

        return $node;
    }
}
