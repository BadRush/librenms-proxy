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
     * Verify HMAC-SHA256 hash-chain, monotonic sequence, chain_generation, and optional
     * signed discontinuity checkpoint (`retention_pruned`) so offline periods exceeding
     * local retention never cause a permanent 409 deadlock while keeping gaps 100% auditable.
     *
     * @param  array<string, mixed>|null  $discontinuity
     * @return array{
     *     valid: bool,
     *     status: 'ok'|'ok_discontinuity'|'duplicate'|'out_of_order'|'invalid_prev_hash'|'invalid_chain_hash'|'invalid_signature'|'chain_generation_mismatch',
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
        ?int $chainGeneration = null,
        ?array $discontinuity = null,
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

        $nodeGen = max(1, (int) ($node->chain_generation ?? 1));
        if ($chainGeneration !== null && $chainGeneration !== $nodeGen) {
            return [
                'valid' => false,
                'status' => 'chain_generation_mismatch',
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

        // Signed discontinuity recovery when local SQLite WAL ring-buffer pruned batches > retention_days
        if ($seq > $node->last_acked_seq + 1 && $this->isValidRetentionDiscontinuity($node, $seq, $discontinuity)) {
            return [
                'valid' => true,
                'status' => 'ok_discontinuity',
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
     * @param  array<string, mixed>|null  $discontinuity
     */
    private function isValidRetentionDiscontinuity(ProxyNode $node, int $seq, ?array $discontinuity): bool
    {
        if (! is_array($discontinuity)) {
            return false;
        }

        $reason = is_string($discontinuity['reason'] ?? null) ? $discontinuity['reason'] : '';
        $droppedTo = is_numeric($discontinuity['dropped_to_seq'] ?? null) ? (int) $discontinuity['dropped_to_seq'] : 0;
        $droppedCount = is_numeric($discontinuity['dropped_count'] ?? null) ? (int) $discontinuity['dropped_count'] : 0;

        return $reason === 'retention_pruned'
            && $droppedCount > 0
            && $droppedTo >= $node->last_acked_seq + 1
            && $droppedTo === $seq - 1;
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
