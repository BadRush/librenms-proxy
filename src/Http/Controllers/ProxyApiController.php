<?php

declare(strict_types=1);

namespace BadRush\Proxy\Http\Controllers;

use BadRush\Proxy\Events\ProxyBatchSynced;
use BadRush\Proxy\Http\Middleware\AuthenticateProxy;
use BadRush\Proxy\Jobs\ApplyProxyBatchJob;
use BadRush\Proxy\Models\ProxyIngestBatch;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyOfflineEvent;
use BadRush\Proxy\Services\AlertSuppressionService;
use BadRush\Proxy\Services\FleetUpdatePolicyService;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Services\LibreNmsNativeSyncService;
use BadRush\Proxy\Services\ManifestCompiler;
use BadRush\Proxy\Services\PollerGroupSyncService;
use BadRush\Proxy\Services\ProxyQueueDrainService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ProxyApiController
{
    public function __construct(
        private readonly HmacChainVerifier $verifier,
        private readonly ManifestCompiler $manifestCompiler,
        private readonly LibreNmsNativeSyncService $nativeSync,
        private readonly AlertSuppressionService $alertSuppression,
        private readonly ProxyQueueDrainService $queueDrain,
        private readonly PollerGroupSyncService $pollerGroupSync,
        private readonly FleetUpdatePolicyService $fleetUpdatePolicy,
    ) {}

    public function heartbeat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'agent_epoch' => ['required', 'integer', 'min:0'],
            'queued_batches' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
            'sqlite_bytes' => ['nullable', 'integer', 'min:0'],
            'agent_version' => ['nullable', 'string', 'max:32'],
            'last_poll_duration_ms' => ['nullable', 'integer', 'min:0', 'max:86400000'],
            'last_cycle_delta_sec' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'update_event' => ['nullable', 'array'],
            'update_event.status' => ['required_with:update_event', 'in:succeeded,rolled_back'],
            'update_event.from_version' => ['nullable', 'string', 'max:32'],
            'update_event.to_version' => ['nullable', 'string', 'max:32'],
            'update_event.reason' => ['nullable', 'string', 'max:255'],
        ]);

        $node = $this->resolveNode($request);
        $agentEpoch = (int) $validated['agent_epoch'];

        $skew = $this->verifier->evaluateClockSkew(
            $agentEpoch,
            null,
            (int) config('librenms-proxy.clock_skew_warn_seconds', 5),
            (int) config('librenms-proxy.clock_skew_reject_seconds', 60),
        );

        $nodeUpdate = [
            'queued_batches' => (int) ($validated['queued_batches'] ?? 0),
            'sqlite_bytes' => (int) ($validated['sqlite_bytes'] ?? 0),
            'agent_version' => (string) ($validated['agent_version'] ?? ''),
            'last_clock_skew_sec' => $skew['skew_sec'],
        ];
        $lastPollDurationMs = array_key_exists('last_poll_duration_ms', $validated) && $validated['last_poll_duration_ms'] !== null
            ? (int) $validated['last_poll_duration_ms']
            : null;
        $lastCycleDeltaSec = array_key_exists('last_cycle_delta_sec', $validated) && $validated['last_cycle_delta_sec'] !== null
            ? (int) $validated['last_cycle_delta_sec']
            : null;

        if ($lastPollDurationMs !== null && Schema::hasColumn('proxy_nodes', 'last_poll_duration_ms')) {
            $nodeUpdate['last_poll_duration_ms'] = $lastPollDurationMs;
        }
        if ($lastCycleDeltaSec !== null && Schema::hasColumn('proxy_nodes', 'last_cycle_delta_sec')) {
            $nodeUpdate['last_cycle_delta_sec'] = $lastCycleDeltaSec;
        }

        $node->forceFill($nodeUpdate);

        $recovered = $this->alertSuppression->markRecoveredIfOffline($node);
        $this->alertSuppression->recordSlowPollCycleWarning($node, $lastPollDurationMs, $lastCycleDeltaSec);
        $reconciled = $this->pollerGroupSync->reconcileNativePollerGroups($node);
        if ($reconciled['synced'] > 0 || $reconciled['detached'] > 0) {
            $node->refresh();
        }

        if ($skew['status'] === 'warn' || $skew['status'] === 'reject') {
            ProxyOfflineEvent::query()->create([
                'proxy_node_id' => $node->id,
                'event_type' => 'clock_skew_warning',
                'severity' => $skew['status'] === 'reject' ? 'critical' : 'warning',
                'occurred_at' => time(),
                'message' => sprintf(
                    'Time drift detected on proxy %s (%ds). Check NTP synchronization.',
                    $node->site_code,
                    $skew['skew_sec'],
                ),
                'context' => $skew,
            ]);
        }

        if (is_array($validated['update_event'] ?? null)) {
            /** @var array<string, mixed> $updateEvent */
            $updateEvent = $validated['update_event'];
            $this->alertSuppression->recordAgentUpdateEvent(
                $node,
                (string) $updateEvent['status'],
                (string) ($updateEvent['from_version'] ?? ''),
                (string) ($updateEvent['to_version'] ?? ''),
                is_string($updateEvent['reason'] ?? null) ? $updateEvent['reason'] : null,
            );
        }

        $targetUpdate = $this->fleetUpdatePolicy->resolveTargetForNode($node);

        return response()->json([
            'status' => 'ok',
            'server_epoch' => time(),
            'clock_skew_sec' => $skew['skew_sec'],
            'clock_status' => $skew['status'],
            'recovered' => $recovered,
            'chain_generation' => max(1, (int) ($node->chain_generation ?? 1)),
            'manifest_version' => $node->manifest_version,
            'last_acked_seq' => $node->last_acked_seq,
            'last_chain_hash' => $node->last_chain_hash,
            'target_agent_version' => $targetUpdate['version'],
            'target_agent_sha256' => $targetUpdate['sha256'],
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

        $decodedResult = $this->decodeEnvelope($request);
        if ($decodedResult['error'] === 'payload_too_large') {
            return response()->json(['error' => 'payload_too_large'], 413);
        }
        $envelope = $decodedResult['data'];
        if ($envelope === null) {
            return response()->json(['error' => 'invalid_batch_envelope'], 422);
        }

        $seq = is_numeric($envelope['seq'] ?? null) ? (int) $envelope['seq'] : 0;
        $headerSeqRaw = $request->header('X-Proxy-Seq');
        if ($headerSeqRaw !== null && $headerSeqRaw !== '' && (int) $headerSeqRaw !== $seq) {
            return response()->json(['error' => 'seq_header_mismatch'], 422);
        }

        $chainGenHeader = $request->header('X-Proxy-Chain-Gen');
        $chainGeneration = null;
        if ($chainGenHeader !== null && $chainGenHeader !== '') {
            $chainGeneration = (int) $chainGenHeader;
        } elseif (is_numeric($envelope['chain_generation'] ?? null)) {
            $chainGeneration = (int) $envelope['chain_generation'];
        }

        $collectedAt = is_numeric($envelope['collected_at'] ?? null) ? (int) $envelope['collected_at'] : 0;
        $prevHash = is_string($envelope['prev_hash'] ?? null) ? $envelope['prev_hash'] : '';
        $chainHash = is_string($envelope['chain_hash'] ?? null) ? $envelope['chain_hash'] : '';
        $rawPayloadJson = is_string($envelope['payload_raw'] ?? null) ? $envelope['payload_raw'] : '';
        $signatureHeader = (string) $request->header('X-Proxy-Signature', '');
        /** @var array<string, mixed>|null $discontinuity */
        $discontinuity = is_array($envelope['discontinuity'] ?? null) ? $envelope['discontinuity'] : null;

        if ($seq <= 0 || $collectedAt <= 0 || $rawPayloadJson === '') {
            return response()->json(['error' => 'invalid_batch_envelope'], 422);
        }

        /** @var array<string, mixed>|null $payload */
        $payload = json_decode($rawPayloadJson, true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'malformed_payload_json'], 422);
        }

        // Also allow discontinuity metadata embedded inside the signed raw payload JSON
        if ($discontinuity === null && is_array($payload['discontinuity'] ?? null)) {
            $discontinuity = $payload['discontinuity'];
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
            $chainGeneration,
            $discontinuity,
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
                $chainGeneration,
                $discontinuity,
            );

            if ($verification['status'] === 'duplicate') {
                return response()->json([
                    'status' => 'already_acked',
                    'acked_seq' => $lockedNode->last_acked_seq,
                    'last_chain_hash' => $lockedNode->last_chain_hash,
                    'chain_generation' => max(1, (int) ($lockedNode->chain_generation ?? 1)),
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
                    'expected_chain_generation' => max(1, (int) ($lockedNode->chain_generation ?? 1)),
                ], $httpCode);
            }

            if ($verification['status'] === 'ok_discontinuity' && is_array($discontinuity)) {
                ProxyOfflineEvent::query()->create([
                    'proxy_node_id' => $lockedNode->id,
                    'event_type' => 'buffer_retention_pruned',
                    'severity' => 'critical',
                    'occurred_at' => $collectedAt,
                    'message' => sprintf(
                        'Local buffer pruned %d oldest cycles on proxy %s before seq #%d; sync resumed.',
                        (int) ($discontinuity['dropped_count'] ?? 0),
                        $lockedNode->site_code,
                        $seq,
                    ),
                    'context' => $discontinuity,
                ]);
            }

            /** @var list<array<string, mixed>> $samples */
            $samples = is_array($payload['samples'] ?? null) ? $payload['samples'] : [];
            /** @var list<array<string, mixed>> $events */
            $events = is_array($payload['events'] ?? null) ? $payload['events'] : [];

            $appliedRrdUpdates = 0;
            $appliedEvents = 0;
            $queued = false;
            $pendingPayload = null;
            $batchStatus = ProxyIngestBatch::STATUS_APPLIED;
            $appliedAt = now();

            if (config('librenms-proxy.ingest_mode', 'sync') === 'queue') {
                $pendingPayload = $this->queueDrain->encodePendingPayload($rawPayloadJson);
                $batchStatus = ProxyIngestBatch::STATUS_QUEUED;
                $appliedAt = null;
                $queued = true;
            } else {
                $res = $this->nativeSync->applyBatch($lockedNode, $samples, $events);
                $appliedRrdUpdates = $res['applied_rrd_updates'];
                $appliedEvents = $res['applied_events'];
            }

            ProxyIngestBatch::query()->create([
                'proxy_node_id' => $lockedNode->id,
                'chain_generation' => max(1, (int) ($lockedNode->chain_generation ?? 1)),
                'seq' => $seq,
                'collected_at' => $collectedAt,
                'prev_hash' => $prevHash,
                'chain_hash' => $verification['computed_chain_hash'],
                'payload_sha256' => $verification['computed_payload_sha256'],
                'pending_payload' => $pendingPayload,
                'sample_count' => count($samples),
                'status' => $batchStatus,
                'received_at' => now(),
                'applied_at' => $appliedAt,
            ]);

            if ($queued) {
                ApplyProxyBatchJob::dispatch($lockedNode->id)
                    ->onQueue((string) config('librenms-proxy.queue_name', 'default'))
                    ->afterCommit();
            } else {
                ProxyBatchSynced::dispatch(
                    $lockedNode->id,
                    $lockedNode->site_code,
                    $seq,
                    $appliedRrdUpdates,
                    $appliedEvents,
                    time(),
                );
            }

            if (
                $lockedNode->status === 'offline'
                || $lockedNode->alerts_suppressed
                || $lockedNode->active_alert_schedule_id !== null
            ) {
                $this->alertSuppression->markRecoveredIfOffline($lockedNode);
            }

            $lockedNode->forceFill([
                'last_acked_seq' => $seq,
                'last_chain_hash' => $verification['computed_chain_hash'],
                'last_heartbeat_at' => now(),
                'status' => 'online',
            ])->save();

            return response()->json([
                'status' => $queued ? 'queued' : 'applied',
                'acked_seq' => $seq,
                'last_chain_hash' => $verification['computed_chain_hash'],
                'chain_generation' => max(1, (int) ($lockedNode->chain_generation ?? 1)),
                'applied_rrd_updates' => $appliedRrdUpdates,
                'applied_events' => $appliedEvents,
                'discontinuity_acknowledged' => $verification['status'] === 'ok_discontinuity',
            ], 200);
        });

        return $response;
    }

    /**
     * Decode standard JSON or `Content-Encoding: gzip` compressed JSON request bodies
     * with strict bounded streaming inflation to prevent gzip-bomb OOM attacks.
     *
     * @return array{data: array<string, mixed>|null, error: 'payload_too_large'|'invalid'|null}
     */
    private function decodeEnvelope(Request $request): array
    {
        $maxBytes = max(65536, (int) config('librenms-proxy.max_ingest_bytes', 8 * 1024 * 1024));
        $raw = (string) $request->getContent();

        if (strlen($raw) > $maxBytes) {
            return ['data' => null, 'error' => 'payload_too_large'];
        }

        $encoding = strtolower((string) $request->header('Content-Encoding', ''));
        if ($encoding === 'gzip') {
            if ($raw === '') {
                return ['data' => null, 'error' => 'invalid'];
            }

            $decompressed = $this->boundedGzipInflate($raw, $maxBytes);
            if ($decompressed === false) {
                return ['data' => null, 'error' => 'invalid'];
            }
            if ($decompressed === null) {
                return ['data' => null, 'error' => 'payload_too_large'];
            }

            $decoded = json_decode($decompressed, true);

            return is_array($decoded)
                ? ['data' => $decoded, 'error' => null]
                : ['data' => null, 'error' => 'invalid'];
        }

        $all = $request->all();

        return $all !== []
            ? ['data' => $all, 'error' => null]
            : ['data' => null, 'error' => 'invalid'];
    }

    /**
     * Stream-inflate a gzip payload with an absolute output byte cap (anti gzip-bomb).
     * Returns string on success, null if limit exceeded, or false on corrupt gzip stream.
     */
    private function boundedGzipInflate(string $compressed, int $maxBytes): string|false|null
    {
        $ctx = @inflate_init(ZLIB_ENCODING_GZIP);
        if ($ctx === false) {
            return false;
        }

        $output = '';
        $offset = 0;
        $len = strlen($compressed);
        $chunkSize = 16384;

        while ($offset < $len) {
            $chunk = substr($compressed, $offset, $chunkSize);
            $offset += strlen($chunk);
            $flush = $offset >= $len ? ZLIB_FINISH : ZLIB_NO_FLUSH;

            $part = @inflate_add($ctx, $chunk, $flush);
            if ($part === false) {
                return false;
            }

            $output .= $part;
            if (strlen($output) > $maxBytes) {
                return null;
            }
        }

        return $output;
    }

    private function resolveNode(Request $request): ProxyNode
    {
        /** @var ProxyNode $node */
        $node = $request->attributes->get(AuthenticateProxy::REQUEST_ATTRIBUTE);

        return $node;
    }
}
