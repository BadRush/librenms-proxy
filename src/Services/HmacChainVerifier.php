<?php

declare(strict_types=1);

namespace BadRush\Proxy\Services;

use BadRush\Proxy\Models\ProxyNode;

final class HmacChainVerifier
{
    public function computePayloadHash(string $rawPayloadJson): string
    {
        return hash('sha256', $rawPayloadJson);
    }

    public function computeChainHash(
        string $proxyUuid,
        int $seq,
        int $collectedAt,
        string $prevHash,
        string $payloadSha256,
    ): string {
        $material = sprintf('%s|%d|%d|%s|%s', $proxyUuid, $seq, $collectedAt, $prevHash, $payloadSha256);

        return hash('sha256', $material);
    }

    public function signChainHash(string $signingSecret, string $chainHash): string
    {
        return hash_hmac('sha256', $chainHash, $signingSecret);
    }

    /**
     * @return array{
     *     valid: bool,
     *     status: 'ok'|'duplicate'|'out_of_order'|'invalid_prev_hash'|'invalid_chain_hash'|'invalid_signature',
     *     expected_seq: int,
     *     computed_payload_sha256: string,
     *     computed_chain_hash: string
     * }
     */
    public function verifyBatch(
        ProxyNode $node,
        int $seq,
        int $collectedAt,
        string $prevHash,
        string $providedChainHash,
        string $rawPayloadJson,
        string $providedSignatureHeader,
    ): array {
        $payloadSha256 = $this->computePayloadHash($rawPayloadJson);
        $computedChainHash = $this->computeChainHash(
            $node->proxy_uuid,
            $seq,
            $collectedAt,
            $prevHash,
            $payloadSha256,
        );

        $normalizedSig = str_starts_with($providedSignatureHeader, 'sha256=')
            ? substr($providedSignatureHeader, 7)
            : $providedSignatureHeader;

        $expectedSig = $this->signChainHash($node->signing_secret, $computedChainHash);

        if (! hash_equals($expectedSig, strtolower($normalizedSig))) {
            return [
                'valid' => false,
                'status' => 'invalid_signature',
                'expected_seq' => $node->last_acked_seq + 1,
                'computed_payload_sha256' => $payloadSha256,
                'computed_chain_hash' => $computedChainHash,
            ];
        }

        if (! hash_equals($computedChainHash, strtolower($providedChainHash))) {
            return [
                'valid' => false,
                'status' => 'invalid_chain_hash',
                'expected_seq' => $node->last_acked_seq + 1,
                'computed_payload_sha256' => $payloadSha256,
                'computed_chain_hash' => $computedChainHash,
            ];
        }

        if ($seq <= $node->last_acked_seq) {
            return [
                'valid' => true,
                'status' => 'duplicate',
                'expected_seq' => $node->last_acked_seq + 1,
                'computed_payload_sha256' => $payloadSha256,
                'computed_chain_hash' => $computedChainHash,
            ];
        }

        if ($seq !== $node->last_acked_seq + 1) {
            return [
                'valid' => false,
                'status' => 'out_of_order',
                'expected_seq' => $node->last_acked_seq + 1,
                'computed_payload_sha256' => $payloadSha256,
                'computed_chain_hash' => $computedChainHash,
            ];
        }

        if (! hash_equals($node->last_chain_hash, strtolower($prevHash))) {
            return [
                'valid' => false,
                'status' => 'invalid_prev_hash',
                'expected_seq' => $node->last_acked_seq + 1,
                'computed_payload_sha256' => $payloadSha256,
                'computed_chain_hash' => $computedChainHash,
            ];
        }

        return [
            'valid' => true,
            'status' => 'ok',
            'expected_seq' => $node->last_acked_seq + 1,
            'computed_payload_sha256' => $payloadSha256,
            'computed_chain_hash' => $computedChainHash,
        ];
    }

    /**
     * @return array{skew_sec: int, status: 'ok'|'warn'|'reject'}
     */
    public function evaluateClockSkew(
        int $agentEpoch,
        ?int $serverEpoch = null,
        int $warnSeconds = 5,
        int $rejectSeconds = 60,
    ): array {
        $now = $serverEpoch ?? time();
        $skew = abs($now - $agentEpoch);

        if ($skew > $rejectSeconds) {
            return ['skew_sec' => $skew, 'status' => 'reject'];
        }

        if ($skew > $warnSeconds) {
            return ['skew_sec' => $skew, 'status' => 'warn'];
        }

        return ['skew_sec' => $skew, 'status' => 'ok'];
    }
}
