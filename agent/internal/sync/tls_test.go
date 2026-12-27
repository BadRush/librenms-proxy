package sync

import (
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"encoding/pem"
	"math/big"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/storage"
)

func generateTestPKI(t *testing.T) (caFile, clientCertFile, clientKeyFile string, serverCert tls.Certificate, caPool *x509.CertPool) {
	t.Helper()
	dir := t.TempDir()

	// 1. Ephemeral Private CA
	caKey, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatalf("generate CA key: %v", err)
	}
	caTmpl := &x509.Certificate{
		SerialNumber:          big.NewInt(1),
		Subject:               pkix.Name{CommonName: "LibreNMS Proxy Test Private CA"},
		NotBefore:             time.Now().Add(-time.Hour),
		NotAfter:              time.Now().Add(24 * time.Hour),
		KeyUsage:              x509.KeyUsageCertSign | x509.KeyUsageCRLSign,
		BasicConstraintsValid: true,
		IsCA:                  true,
	}
	caDER, err := x509.CreateCertificate(rand.Reader, caTmpl, caTmpl, &caKey.PublicKey, caKey)
	if err != nil {
		t.Fatalf("create CA cert: %v", err)
	}
	caPEM := pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: caDER})
	caFile = filepath.Join(dir, "ca.pem")
	if err := os.WriteFile(caFile, caPEM, 0o600); err != nil {
		t.Fatalf("write CA pem: %v", err)
	}
	caCertParsed, err := x509.ParseCertificate(caDER)
	if err != nil {
		t.Fatalf("parse CA cert: %v", err)
	}
	caPool = x509.NewCertPool()
	caPool.AddCert(caCertParsed)

	// 2. Server cert signed by Private CA (SAN 127.0.0.1)
	srvKey, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatalf("generate server key: %v", err)
	}
	srvTmpl := &x509.Certificate{
		SerialNumber: big.NewInt(2),
		Subject:      pkix.Name{CommonName: "127.0.0.1"},
		IPAddresses:  []net.IP{net.ParseIP("127.0.0.1")},
		NotBefore:    time.Now().Add(-time.Hour),
		NotAfter:     time.Now().Add(24 * time.Hour),
		KeyUsage:     x509.KeyUsageDigitalSignature,
		ExtKeyUsage:  []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
	}
	srvDER, err := x509.CreateCertificate(rand.Reader, srvTmpl, caCertParsed, &srvKey.PublicKey, caKey)
	if err != nil {
		t.Fatalf("create server cert: %v", err)
	}
	srvKeyDER, err := x509.MarshalECPrivateKey(srvKey)
	if err != nil {
		t.Fatalf("marshal server key: %v", err)
	}
	serverCert, err = tls.X509KeyPair(
		pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: srvDER}),
		pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: srvKeyDER}),
	)
	if err != nil {
		t.Fatalf("load server keypair: %v", err)
	}

	// 3. Client cert signed by Private CA (for mTLS)
	cliKey, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatalf("generate client key: %v", err)
	}
	cliTmpl := &x509.Certificate{
		SerialNumber: big.NewInt(3),
		Subject:      pkix.Name{CommonName: "br-mtls-agent"},
		NotBefore:    time.Now().Add(-time.Hour),
		NotAfter:     time.Now().Add(24 * time.Hour),
		KeyUsage:     x509.KeyUsageDigitalSignature,
		ExtKeyUsage:  []x509.ExtKeyUsage{x509.ExtKeyUsageClientAuth},
	}
	cliDER, err := x509.CreateCertificate(rand.Reader, cliTmpl, caCertParsed, &cliKey.PublicKey, caKey)
	if err != nil {
		t.Fatalf("create client cert: %v", err)
	}
	cliKeyDER, err := x509.MarshalECPrivateKey(cliKey)
	if err != nil {
		t.Fatalf("marshal client key: %v", err)
	}
	clientCertFile = filepath.Join(dir, "client.pem")
	clientKeyFile = filepath.Join(dir, "client.key")
	if err := os.WriteFile(clientCertFile, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: cliDER}), 0o600); err != nil {
		t.Fatalf("write client cert: %v", err)
	}
	if err := os.WriteFile(clientKeyFile, pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: cliKeyDER}), 0o600); err != nil {
		t.Fatalf("write client key: %v", err)
	}

	return caFile, clientCertFile, clientKeyFile, serverCert, caPool
}

func TestCustomCAAndMutualTLSTLS13(t *testing.T) {
	caFile, clientCertFile, clientKeyFile, serverCert, caPool := generateTestPKI(t)

	q, err := storage.Open(filepath.Join(t.TempDir(), "tls.db"), "uuid-tls", "secret-tls", 14, 128)
	if err != nil {
		t.Fatalf("open queue: %v", err)
	}
	defer q.Close()

	// 1. Validate fail-fast errors on misconfigured TLS options
	if _, err := BuildTLSConfig(TLSOptions{ClientCertPath: clientCertFile}); err == nil {
		t.Fatal("expected error when --client-cert is provided without --client-key")
	}
	badCA := filepath.Join(t.TempDir(), "bad.pem")
	_ = os.WriteFile(badCA, []byte("not-a-valid-pem"), 0o600)
	if _, err := BuildTLSConfig(TLSOptions{CACertPath: badCA}); err == nil {
		t.Fatal("expected error for invalid CA PEM file")
	}

	handler := http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(HeartbeatResponse{
			Status:          "ok",
			ServerEpoch:     time.Now().Unix(),
			ClockStatus:     "ok",
			ChainGeneration: 1,
		})
	})

	// 2. Private CA HTTPS server (TLS 1.3)
	caSrv := httptest.NewUnstartedServer(handler)
	caSrv.TLS = &tls.Config{
		MinVersion:   tls.VersionTLS13,
		Certificates: []tls.Certificate{serverCert},
	}
	caSrv.StartTLS()
	defer caSrv.Close()

	// Default system-CA client must fail against private CA
	defaultClient := NewClient(caSrv.URL, "uuid-tls", "tok-tls", "0.5.0", q)
	if _, err := defaultClient.Heartbeat(context.Background()); err == nil {
		t.Fatal("expected default client to reject untrusted private CA")
	}

	// Custom CA client must succeed over TLS 1.3
	caClient, err := NewClientWithTLS(caSrv.URL, "uuid-tls", "tok-tls", "0.5.0", q, TLSOptions{
		CACertPath: caFile,
	})
	if err != nil {
		t.Fatalf("NewClientWithTLS(CA): %v", err)
	}
	hb, err := caClient.Heartbeat(context.Background())
	if err != nil || hb.Status != "ok" {
		t.Fatalf("expected custom CA heartbeat OK, got hb=%+v err=%v", hb, err)
	}

	// 3. Mutual TLS (mTLS) server requiring client certificate signed by Private CA
	mtlsSrv := httptest.NewUnstartedServer(handler)
	mtlsSrv.TLS = &tls.Config{
		MinVersion:   tls.VersionTLS13,
		Certificates: []tls.Certificate{serverCert},
		ClientCAs:    caPool,
		ClientAuth:   tls.RequireAndVerifyClientCert,
	}
	mtlsSrv.StartTLS()
	defer mtlsSrv.Close()

	// CA-only client without client certificate must be rejected by mTLS server
	noCertClient, err := NewClientWithTLS(mtlsSrv.URL, "uuid-tls", "tok-tls", "0.5.0", q, TLSOptions{
		CACertPath: caFile,
	})
	if err != nil {
		t.Fatalf("NewClientWithTLS(noCert): %v", err)
	}
	if _, err := noCertClient.Heartbeat(context.Background()); err == nil {
		t.Fatal("expected mTLS server to reject client without client certificate")
	}

	// Full mTLS client with CA + client cert + client key must succeed
	mtlsClient, err := NewClientWithTLS(mtlsSrv.URL, "uuid-tls", "tok-tls", "0.5.0", q, TLSOptions{
		CACertPath:     caFile,
		ClientCertPath: clientCertFile,
		ClientKeyPath:  clientKeyFile,
	})
	if err != nil {
		t.Fatalf("NewClientWithTLS(mTLS): %v", err)
	}
	hb2, err := mtlsClient.Heartbeat(context.Background())
	if err != nil || hb2.Status != "ok" {
		t.Fatalf("expected mTLS heartbeat OK, got hb=%+v err=%v", hb2, err)
	}
}
