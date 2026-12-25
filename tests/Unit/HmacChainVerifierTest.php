<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests\Unit;

use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Services\HmacChainVerifier;
use BadRush\Proxy\Tests\TestCase;

final class HmacChainVerifierTest extends TestCase
{
    public function test_verifies_valid_hash_chain_and_rejects_tampering(): void
    {
        $verifier = new HmacChainVerifier;

        $node = new ProxyNode([
            'proxy_uuid' => '11111111-2222-3333-4444-555555555555',
            'signing_secret' => 'super-secret-signing-key',
            'last_acked_seq' => 0,
            'last_chain_hash' => ProxyNode::GENESIS_HASH,
        ]);

        $rawPayload = '{"samples":[{"logical_hostname":"br-sby-rtr01","ts":1766678400}]}';
        $payloadHash = $verifier->computePayloadHash($rawPayload);
        $chainHash = $verifier->computeChainHash(
            $node->proxy_uuid,
            1,
            1766678400,
            ProxyNode::GENESIS_HASH,
            $payloadHash,
        );
        $sig = 'sha256='.$verifier->signChainHash($node->signing_secret, $chainHash);

        $ok = $verifier->verifyBatch($node, 1, 1766678400, ProxyNode::GENESIS_HASH, $chainHash, $rawPayload, $sig);
        self::assertTrue($ok['valid']);
        self::assertSame('ok', $ok['status']);

        // Tamper 1 byte in payload -> must reject with invalid_signature
        $tampered = '{"samples":[{"logical_hostname":"br-sby-rtr02","ts":1766678400}]}';
        $bad = $verifier->verifyBatch($node, 1, 1766678400, ProxyNode::GENESIS_HASH, $chainHash, $tampered, $sig);
        self::assertFalse($bad['valid']);
        self::assertSame('invalid_signature', $bad['status']);

        // Advance node state and verify idempotent duplicate + out-of-order rejection
        $node->last_acked_seq = 1;
        $node->last_chain_hash = $chainHash;

        $dup = $verifier->verifyBatch($node, 1, 1766678400, ProxyNode::GENESIS_HASH, $chainHash, $rawPayload, $sig);
        self::assertTrue($dup['valid']);
        self::assertSame('duplicate', $dup['status']);

        $seq3Hash = $verifier->computeChainHash($node->proxy_uuid, 3, 1766679000, $chainHash, $payloadHash);
        $seq3Sig = 'sha256='.$verifier->signChainHash($node->signing_secret, $seq3Hash);
        $ooo = $verifier->verifyBatch($node, 3, 1766679000, $chainHash, $seq3Hash, $rawPayload, $seq3Sig);
        self::assertFalse($ooo['valid']);
        self::assertSame('out_of_order', $ooo['status']);
        self::assertSame(2, $ooo['expected_seq']);
    }

    public function test_evaluates_ntp_clock_skew_thresholds(): void
    {
        $verifier = new HmacChainVerifier;
        $now = 1766678400;

        self::assertSame('ok', $verifier->evaluateClockSkew($now + 3, $now)['status']);
        self::assertSame('warn', $verifier->evaluateClockSkew($now + 12, $now)['status']);
        self::assertSame('reject', $verifier->evaluateClockSkew($now - 120, $now)['status']);
    }
}
