package crypto

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"strings"
)

// GenesisHash is the initial prev_hash for seq=1 on a freshly provisioned proxy.
var GenesisHash = strings.Repeat("0", 64)

// ComputePayloadHash returns lowercase hex SHA-256 of the raw canonical payload JSON.
func ComputePayloadHash(rawPayload []byte) string {
	sum := sha256.Sum256(rawPayload)
	return hex.EncodeToString(sum[:])
}

// ComputeChainHash builds the tamper-evident hash chain link matching PHP HmacChainVerifier.
func ComputeChainHash(proxyUUID string, seq uint64, collectedAt int64, prevHash, payloadSHA256 string) string {
	material := fmt.Sprintf("%s|%d|%d|%s|%s", proxyUUID, seq, collectedAt, strings.ToLower(prevHash), strings.ToLower(payloadSHA256))
	sum := sha256.Sum256([]byte(material))
	return hex.EncodeToString(sum[:])
}

// SignChainHash returns the lowercase hex HMAC-SHA256 signature of chainHash using signingSecret.
func SignChainHash(signingSecret, chainHash string) string {
	mac := hmac.New(sha256.New, []byte(signingSecret))
	mac.Write([]byte(strings.ToLower(chainHash)))
	return hex.EncodeToString(mac.Sum(nil))
}

// SignatureHeader formats the X-Proxy-Signature header value.
func SignatureHeader(signingSecret, chainHash string) string {
	return "sha256=" + SignChainHash(signingSecret, chainHash)
}
