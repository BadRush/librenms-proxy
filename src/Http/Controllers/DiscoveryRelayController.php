<?php

declare(strict_types=1);

namespace BadRush\Proxy\Http\Controllers;

use BadRush\Proxy\Http\Middleware\AuthenticateProxy;
use BadRush\Proxy\Models\ProxyDiscoveryJob;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Services\ReverseSnmpRelayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * Outbound-only Reverse SNMP Discovery Relay API endpoints.
 *
 * Agents poll `/api/proxy/v1/discovery/poll` when online & idle, execute bounded
 * local SNMP walks against branch devices behind NAT, and submit HMAC-signed results
 * to `/api/proxy/v1/discovery/result`.
 */
final class DiscoveryRelayController extends Controller
{
    public function __construct(
        private readonly ReverseSnmpRelayService $relayService,
        private readonly HmacChainVerifier $hmacVerifier,
    ) {}

    public function poll(Request $request): JsonResponse|Response
    {
        /** @var ProxyNode $node */
        $node = $request->attributes->get(AuthenticateProxy::REQUEST_ATTRIBUTE);

        $job = $this->relayService->claimNextJob($node);
        if ($job === null) {
            return response()->noContent();
        }

        return response()->json([
            'status' => 'job_assigned',
            'job' => $job,
        ]);
    }

    public function result(Request $request): JsonResponse
    {
        /** @var ProxyNode $node */
        $node = $request->attributes->get(AuthenticateProxy::REQUEST_ATTRIBUTE);

        $rawBody = (string) $request->getContent();
        $signatureHeader = (string) $request->header('X-Proxy-Signature', '');
        $normalizedSig = str_starts_with($signatureHeader, 'sha256=')
            ? substr($signatureHeader, 7)
            : $signatureHeader;

        $bodyHash = $this->hmacVerifier->computePayloadHash($rawBody);
        $expectedSig = $this->hmacVerifier->signChainHash($node->signing_secret, $bodyHash);

        if ($normalizedSig === '' || ! hash_equals($expectedSig, strtolower($normalizedSig))) {
            return response()->json([
                'error' => 'invalid_signature',
                'message' => 'Discovery result HMAC-SHA256 signature verification failed.',
            ], 401);
        }

        $decoded = json_decode($rawBody, true);
        if (! is_array($decoded)) {
            return response()->json([
                'error' => 'malformed_payload_json',
                'message' => 'Discovery result body must be a valid JSON object.',
            ], 422);
        }

        $jobId = is_numeric($decoded['job_id'] ?? null) ? (int) $decoded['job_id'] : 0;
        if ($jobId <= 0) {
            return response()->json([
                'error' => 'invalid_job_id',
                'message' => 'job_id is required.',
            ], 422);
        }

        // Strict tenant ownership isolation: proxy may only submit results for its own job
        /** @var ProxyDiscoveryJob|null $job */
        $job = ProxyDiscoveryJob::query()
            ->whereKey($jobId)
            ->where('proxy_node_id', $node->id)
            ->first();

        if ($job === null) {
            return response()->json([
                'error' => 'job_not_found',
                'message' => 'Discovery job not found for this proxy.',
            ], 404);
        }

        if ($job->status === ProxyDiscoveryJob::STATUS_COMPLETED) {
            return response()->json([
                'status' => 'already_completed',
                'job_id' => $job->id,
                'manifest_version' => $node->manifest_version,
                'summary' => $job->summary_json ?? [],
            ]);
        }

        $applied = $this->relayService->applyResult($node, $job, $decoded);

        return response()->json([
            'status' => $applied['status'],
            'job_id' => $job->id,
            'manifest_version' => $applied['manifest_version'],
            'summary' => $applied['summary'],
        ]);
    }
}
