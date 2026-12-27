<?php

declare(strict_types=1);

namespace BadRush\Proxy\Http\Controllers;

use BadRush\Proxy\Http\Middleware\AuthenticateProxy;
use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxySubnetScan;
use BadRush\Proxy\Services\BulkDeviceOnboardingService;
use BadRush\Proxy\Services\HmacChainVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * Outbound-only RFC1918 Subnet Scan Relay endpoints (`/api/proxy/v1/scans/poll` & `/result`).
 */
final class SubnetScanRelayController extends Controller
{
    public function __construct(
        private readonly BulkDeviceOnboardingService $onboarding,
        private readonly HmacChainVerifier $hmacVerifier,
    ) {}

    public function poll(Request $request): JsonResponse|Response
    {
        /** @var ProxyNode $node */
        $node = $request->attributes->get(AuthenticateProxy::REQUEST_ATTRIBUTE);

        $job = $this->onboarding->claimNextScan($node);
        if ($job === null) {
            return response()->noContent();
        }

        return response()->json([
            'status' => 'scan_assigned',
            'scan' => $job,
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
            return response()->json(['error' => 'invalid_signature'], 401);
        }

        $decoded = json_decode($rawBody, true);
        if (! is_array($decoded)) {
            return response()->json(['error' => 'malformed_payload_json'], 422);
        }

        $scanId = is_numeric($decoded['scan_id'] ?? null) ? (int) $decoded['scan_id'] : 0;
        if ($scanId <= 0) {
            return response()->json(['error' => 'invalid_scan_id'], 422);
        }

        /** @var ProxySubnetScan|null $scan */
        $scan = ProxySubnetScan::query()
            ->whereKey($scanId)
            ->where('proxy_node_id', $node->id)
            ->first();

        if ($scan === null) {
            return response()->json(['error' => 'scan_not_found'], 404);
        }

        $updated = $this->onboarding->applyScanResult($node, $scan, $decoded);

        return response()->json([
            'status' => $updated->status,
            'scan_id' => $updated->id,
            'candidate_count' => $updated->candidate_count,
        ]);
    }
}
