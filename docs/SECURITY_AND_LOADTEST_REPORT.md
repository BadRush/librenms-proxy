# Security Audit, Burst Replay Load Test & HA Failover Report (`librenms-proxy` v0.4.0 / `v1.0.0-rc.1`)

Dokumen ini mencatat hasil verifikasi **Fase 3** secara nyata terhadap stack produksi-identik **`librenms/librenms:26.11.0`** + MariaDB 11.4 + Redis 7 + RRDCached + Go Proxy Agent `v0.4.0`.

---

## 1. Burst Replay Load Test (10 Branch × 100 Device Offline 24 Jam)

**Skenario:** 10 Proxy Agent paralel menyalurkan backlog offline 24 jam (`288` siklus @ `300s` × `10` device = **`28.800` sampel**, `2.880` batch terkompresi `gzip` + tanda tangan `HMAC-SHA256` hash-chain) secara bersamaan ke LibreNMS Central (`make loadtest-replay` / [`docker/e2e-loadtest-ha.sh`](../docker/e2e-loadtest-ha.sh)).

| Metrik | Target SLA Fase 3 | Hasil Nyata Terukur | Status |
| :--- | :--- | :--- | :--- |
| **Total Branch / Device Paralel** | `10 branch` / `100+ device` | `10 branch` / `100 device` | **PASS** |
| **Total Batch / Sampel** | `2.880` batch / `28.800` sampel | `2.880` batch / `28.800` sampel | **PASS** |
| **Total Durasi Replay 24 Jam** | `< 300s` (`< 5 menit`) | **`44.43 s`** (`6.7×` lebih cepat dari SLA) | **PASS** |
| **Throughput** | — | **`64.82 batches/s`** (`648.17 samples/s`) | **PASS** |
| **Latency `p50` / `p95` / `p99`** | Responsif selama burst | **`137.22 ms`** / **`238.22 ms`** / **`422.18 ms`** | **PASS** |
| **Data Loss / Corruption / `409` Deadlock** | `0` | **`0` errors** (`proxies=10/10`, `rows=2880/2880`) | **PASS** |
| **Native RRD Files Created** | `100 / 100` | **`100 / 100`** `icmp-perf.rrd` | **PASS** |
| **Zero-Gap RRD Audit (23h window)** | `0 NaN` gap | **`275`** contiguous numeric 5m RRD buckets | **PASS** |
| **Go Proxy Agent RAM RSS (Live)** | `< 50 MiB` (Branch Mikro) | **`5.31 MiB`** (`0.16%` CPU) | **PASS** |

---

## 2. Live Central HA Failover Validation

Di tengah-tengah burst replay (`t = +3s` saat 10 branch menembak `/api/proxy/v1/ingest` secara bersamaan):
1. **Chaos Injected:** Container **Redis (`librenms-proxy-dev-redis-1`) di-restart paksa** dan **PHP-FPM di-reload (`SIGUSR2`)** serentak.
2. **Perilaku Sistem:**
   - Load generator mencatat **`transient_retries = 5`** selama jendela restart, lalu otomatis mengulang batch yang terputus.
   - Row lock transaksional (`SELECT ... FOR UPDATE`) + idempotensi `seq <= last_acked_seq` memastikan **0 duplikasi baris**, **0 `409 out_of_order` deadlock**, dan **0 korupsi RRD**.
   - Audit akhir MariaDB mengonfirmasi tepat **`2880 / 2880`** batch (`last_acked_seq = 288` pada seluruh 10 branch) dan **`100 / 100`** RRD lengkap tanpa gap.

---

## 3. Security Hardening Audit Matrix

| Kontrol Keamanan | Implementasi | Bukti Verifikasi |
| :--- | :--- | :--- |
| **Outbound-Only TLS 1.3** | `MinVersion: tls.VersionTLS13` pada Go HTTP client; template Nginx TLS 1.3 strict (`deploy/nginx/librenms-proxy-tls13.conf`); 0 port inbound di cabang. | Verified (`client.go`, Nginx config) |
| **Auth & Zero-Downtime Key Auto-Revoke** | Bearer token disimpan `SHA-256` + `hash_equals`; saat agent check-in pertama dengan key baru pasca `Rotate Key`, `previous_token_hash` langsung dicabut + audit `token_rotation_completed`. | `SecurityHardeningTest::test_auto_revokes_previous_token_after_first_request_with_new_rotated_token` PASS |
| **Encrypted Secrets at Rest** | `proxy_nodes.signing_secret` memakai Laravel `encrypted` cast; kredensial SNMP LibreNMS 26.11 dibaca dari `secrets` terenkripsi (`EncryptedSecret`). | `ProxyApiTest`, `DiscoveryRelayTest` PASS |
| **Tamper-Evident HMAC-SHA256 Chain** | Cross-language verified golden vector (Go ↔ PHP) untuk `/ingest` + `X-Proxy-Signature` pada `/discovery/result` + `X-Proxy-Seq` & `X-Proxy-Chain-Gen` check. | `HmacChainVerifierTest`, `TestCrossLanguageHashChainVector`, `DiscoveryRelayTest` PASS |
| **Anti Gzip-Bomb & Oversized Payload (`413`)** | Bounded streaming `inflate_init` / `inflate_add` dengan batas keras `LIBRENMS_PROXY_MAX_INGEST_BYTES` (`8 MiB`), mencegah OOM PHP-FPM. | `SecurityHardeningTest::test_rejects_gzip_bomb_with_413_payload_too_large` PASS |
| **Tenant Isolation (Anti-BOLA / Anti-SSRF)** | `/ingest` hanya menerapkan sampel untuk `proxy_device_maps` milik `proxy_node_id` pengirim; `/discovery/poll` & `/result` strictly scoped ke job milik proxy pengirim. | `ProxyApiTest`, `DiscoveryRelayTest` PASS |
| **Rate Limit & Resilient Backoff (`429` / `422`)** | Per-proxy `throttle:librenms-proxy-api`; Go Agent v0.4.0 menghormati `Retry-After` + jitter dan mengkarantina batch permanen korup (`quarantine_batches`) tanpa memblokir FIFO. | `TestRateLimit429RetryAfterAnd422QuarantineResilience` PASS |
| **Least-Privilege Runtime & Installer** | Non-root user (`librenms-proxy` systemd / `uid=10001` Docker `read_only: true`), hanya `CAP_NET_RAW`, `agent.env` `0640` tanpa secret di argumen CLI (`ps aux`), verifikasi `SHA256SUMS`. | Live `docker:dind` PnP Test A & B PASS |
| **Web UI RBAC & CSRF** | Seluruh route web dilindungi `['web', 'auth', 'can:plugin.admin']` + CSRF; Topbar menu memakai fallback `@includeIf('menu.custom')` tanpa menyentuh core LibreNMS. | `ProxyUiTest`, `ProxyInstallerTest`, Live E2E PASS |

---

## 4. Ringkasan Quality Gate (`make verify-all`)

- **PHPUnit 13.4.8:** `21 tests, 221 assertions` — **PASS**
- **PHPStan Level 6:** `28/28 files, 0 errors` — **PASS**
- **Laravel Pint:** `45/45 files` — **PASS**
- **Go 1.24 `go vet` & `go test`:** `6/6 packages` (`crypto`, `metrics`, `poller`, `relay`, `storage`, `sync`) — **PASS**
- **Go Static Cross-Compile (`v0.4.0`):** `linux/amd64` & `linux/arm64` (`CGO_ENABLED=0`) — **PASS**
- **Live PnP Installer (`docker:dind`):** Linux VM + Idempotent Upgrade + Nested Docker Compose — **PASS**
- **Live 10-Branch 24h Burst Replay + Redis/PHP-FPM HA Failover:** `28,800 samples` in `44.43s`, `0 errors`, `0 NaN` — **PASS**

**Kesimpulan:** Seluruh exit criteria **Fase 0 – Fase 3** telah terpenuhi 100%. Sistem **siap untuk rilis `v1.0.0-rc.1` dan Pilot Lapangan / Production Rollout (Fase 4)**.
