package crypto

import "testing"

func TestCrossLanguageHashChainVector(t *testing.T) {
	proxyUUID := "11111111-2222-3333-4444-555555555555"
	secret := "super-secret-signing-key"
	raw := []byte(`{"samples":[{"logical_hostname":"br-sby-rtr01","ts":1766678400}]}`)

	payloadHash := ComputePayloadHash(raw)
	chainHash := ComputeChainHash(proxyUUID, 1, 1766678400, GenesisHash, payloadHash)
	sig := SignChainHash(secret, chainHash)

	const (
		wantPayloadHash = "84ed340840a098623faa13a1edd80900817291d2e0ceff16deba0f3069ded93e"
		wantChainHash   = "80388af3e4380b41cf7ef98e6cd992297085c8dc45f4fdf4db442da2649c33b4"
		wantSig         = "9e232d7e6f926a190299ce751587f6dc7c312c5035ea052d6956806e929e65b5"
	)

	if payloadHash != wantPayloadHash {
		t.Fatalf("payload hash mismatch vs PHP vector: got %s want %s", payloadHash, wantPayloadHash)
	}
	if chainHash != wantChainHash {
		t.Fatalf("chain hash mismatch vs PHP vector: got %s want %s", chainHash, wantChainHash)
	}
	if sig != wantSig {
		t.Fatalf("HMAC signature mismatch vs PHP vector: got %s want %s", sig, wantSig)
	}

	// Deterministic re-computation check
	chainHash2 := ComputeChainHash(proxyUUID, 1, 1766678400, GenesisHash, payloadHash)
	if chainHash != chainHash2 {
		t.Fatalf("non-deterministic chain hash: %s != %s", chainHash, chainHash2)
	}

	// Tampering 1 byte must alter both payloadHash and chainHash
	tampered := []byte(`{"samples":[{"logical_hostname":"br-sby-rtr02","ts":1766678400}]}`)
	tamperedChain := ComputeChainHash(proxyUUID, 1, 1766678400, GenesisHash, ComputePayloadHash(tampered))
	if tamperedChain == chainHash {
		t.Fatal("tampered payload produced identical chain hash")
	}

	if got := SignatureHeader(secret, chainHash); got != "sha256="+sig {
		t.Fatalf("unexpected header format: %s", got)
	}
}
