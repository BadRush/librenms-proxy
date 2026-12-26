# API & Wire Protocol Contract (`librenms-proxy` v1)

Dokumen ini adalah spesifikasi normatif komunikasi **outbound-only HTTPS/TLS 1.3** antara Branch Edge Proxy Agent (`librenms-proxy-agent`) dan Central LibreNMS v2 Plugin (`badrush/librenms-proxy`).

---

## 1. Transport, Auth, & Mandatory Headers

- **Base URL:** `https://<central-librenms-host>/api/proxy/v1`
- **Transport:** Wajib **TLS 1.3** di produksi (`MinVersion: tls.VersionTLS13`, validasi sertifikat penuh, tanpa `InsecureSkipVerify`).
- **Direction:** 100% **Outbound-only** dari Branch ke Central (TCP `443`). Tidak ada port masuk di sisi Branch.
- **Content-Type:** `application/json` (dukungan `Content-Encoding: gzip` untuk `/ingest` dijadwalkan aktif di Fase 1).

### Header Standar

| Header | Wajib Pada | Format / Contoh | Fungsi |
| :--- | :--- | :--- | :--- |
| `Authorization` | Semua endpoint | `Bearer lnp_<48-hex>` | Per-proxy rotatable bearer token (disimpan SHA-256 di DB Central). |
| `X-Proxy-Id` | Semua endpoint | UUID v4 (`11111111-...`) | Identitas unik `proxy_nodes.proxy_uuid`. |
| `X-Proxy-Timestamp` | `/ingest` | Unix epoch UTC (`1766678400`) | Diperiksa oleh **NTP Clock-Skew Guard** (`<= 5s` OK, `6..60s` Warn, `> 60s` Reject `422`). |
| `X-Proxy-Seq` | `/ingest` | `uint64` monotonik (`1`, `2`, ...) | Harus identik dengan field body `seq` (mismatch → `422 seq_header_mismatch`). |
| `X-Proxy-Signature` | `/ingest` | `sha256=<64-hex-lowercase>` | `HMAC-SHA256(signing_secret, chain_hash)` untuk bukti keaslian data. |
| `If-None-Match` | `/manifest` (opsional) | `"v<manifest_version>"` | Conditional GET; mengembalikan `304 Not Modified` jika manifest tidak berubah. |

---

## 2. Endpoint Specifications

### 2.1 `POST /api/proxy/v1/heartbeat`

Dilaporkan oleh Edge Agent setiap `30s` (default) untuk menjaga status *liveness*, memantau clock skew NTP, mengecek versi manifest terbaru, dan memicu pemulihan *alert suppression* saat WAN pulih.

**Request Body:**
```json
{
  "agent_epoch": 1766678400,
  "queued_batches": 24,
  "sqlite_bytes": 1048576,
  "agent_version": "0.1.0"
}
```

**Response `200 OK`:**
```json
{
  "status": "ok",
  "server_epoch": 1766678400,
  "clock_skew_sec": 0,
  "clock_status": "ok",
  "recovered": true,
  "manifest_version": 7,
  "last_acked_seq": 100,
  "last_chain_hash": "80388af3e4380b41cf7ef98e6cd992297085c8dc45f4fdf4db442da2649c33b4"
}
```

| Field `clock_status` | Kondisi | Dampak |
| :--- | :--- | :--- |
| `ok` | `\|server_epoch - agent_epoch\| <= 5s` | Normal. |
| `warn` | `5s < skew <= 60s` | Tetap menerima ingest; mencatat event `clock_skew_warning` (`warning`). |
| `reject` | `skew > 60s` | Mencatat `clock_skew_warning` (`critical`); `/ingest` ditolak (`422`) sampai NTP sinkron. |

---

### 2.2 `GET /api/proxy/v1/manifest`

Mengembalikan daftar target perangkat lokal branch beserta kebijakan buffer dan katalog OID. Mendukung **Overlapping Private IP**: `logical_hostname` unik secara global di LibreNMS Central, sedangkan `target_ip` hanya berlaku di LAN branch terkait.

**Response `200 OK` (Header: `ETag: "v7"`):**
```json
{
  "schema_version": 1,
  "proxy_uuid": "aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa",
  "site_code": "br-sby",
  "tier": "full",
  "manifest_version": 7,
  "poll_interval_sec": 300,
  "buffer_policy": {
    "retention_days": 14,
    "max_disk_mb": 2048
  },
  "oid_catalog": {
    "system": {
      "sysDescr": "1.3.6.1.2.1.1.1.0",
      "sysObjectID": "1.3.6.1.2.1.1.2.0",
      "sysUpTime": "1.3.6.1.2.1.1.3.0"
    },
    "inventory_sn": {
      "entPhysicalSerialNum": "1.3.6.1.2.1.47.1.1.1.1.11.1",
      "entPhysicalModelName": "1.3.6.1.2.1.47.1.1.1.1.13.1",
      "mikrotikSerial": "1.3.6.1.4.1.14988.1.1.7.3.0"
    },
    "if_mib_64": {
      "ifHCInOctets": "1.3.6.1.2.1.31.1.1.1.6",
      "ifHCOutOctets": "1.3.6.1.2.1.31.1.1.1.10"
    },
    "cpu_mem": {
      "hrProcessorLoad": "1.3.6.1.2.1.25.3.3.1.2",
      "hrMemorySize": "1.3.6.1.2.1.25.2.2.0"
    }
  },
  "devices": [
    {
      "device_map_id": 12,
      "device_id": 105,
      "logical_hostname": "br-sby-rtr01",
      "target_ip": "192.168.1.1",
      "snmp_port": 161,
      "snmp_version": "v2c",
      "icmp_enabled": true,
      "os_sn_probe_enabled": true,
      "credentials": { "community": "ro-branch" },
      "ports": [{ "port_id": 501, "if_index": 1 }],
      "processors": [],
      "mempools": [],
      "sensors": []
    }
  ]
}
```

**Response `304 Not Modified`:** Jika `If-None-Match` cocok dengan `ETag` aktif; Edge Agent memakai cache SQLite lokal.

---

### 2.3 `POST /api/proxy/v1/ingest`

Mengirim satu batch sampel kronologis dari ekor FIFO SQLite WAL (`ORDER BY seq ASC`). Seluruh pengecekan `seq`, `prev_hash`, `chain_hash`, dan pembaruan state `ProxyNode` dieksekusi dalam **database transaction dengan row lock (`SELECT ... FOR UPDATE`)** untuk mencegah race condition antar retry paralel.

**Request Envelope:**
```json
{
  "seq": 1,
  "collected_at": 1766678400,
  "prev_hash": "0000000000000000000000000000000000000000000000000000000000000000",
  "chain_hash": "80388af3e4380b41cf7ef98e6cd992297085c8dc45f4fdf4db442da2649c33b4",
  "payload_raw": "{\"samples\":[{\"logical_hostname\":\"br-sby-rtr01\",\"ts\":1766678400,\"icmp\":{\"status\":1,\"rtt_min_ms\":4.1,\"rtt_avg_ms\":4.5,\"rtt_max_ms\":4.9,\"xmt\":2,\"rcv\":2,\"packet_loss_pct\":0},\"ports\":[{\"port_id\":501,\"if_index\":1,\"in_octets\":5000000,\"out_octets\":2000000,\"oper_status\":1}],\"inventory\":{\"os\":\"routeros\",\"hardware\":\"CCR2116-12G-4S+\",\"serial\":\"SN-001\"}}],\"events\":[]}"
}
```

> **Tenant Isolation Rule:** Central HANYA menerapkan sampel yang `logical_hostname`-nya terdaftar aktif (`enabled = true`) di `proxy_device_maps` milik `proxy_node_id` pengirim. Sampel untuk host milik branch lain diabaikan (anti cross-branch RRD poisoning / BOLA).

**Response `200 OK` (Applied):**
```json
{
  "status": "applied",
  "acked_seq": 1,
  "last_chain_hash": "80388af3e4380b41cf7ef98e6cd992297085c8dc45f4fdf4db442da2649c33b4",
  "applied_rrd_updates": 2,
  "applied_events": 0
}
```

**Response `200 OK` (Idempotent Duplicate — `seq <= last_acked_seq`):**
```json
{
  "status": "already_acked",
  "acked_seq": 1,
  "last_chain_hash": "80388af3e4380b41cf7ef98e6cd992297085c8dc45f4fdf4db442da2649c33b4"
}
```

---

### 2.4 `POST /api/proxy/v1/discovery/poll` & `POST /api/proxy/v1/discovery/result` (Reverse SNMP Discovery Relay)

Channel outbound HTTPS untuk menjalankan SNMP discovery terhadap perangkat di belakang NAT/overlapping IP tanpa membuka port inbound di branch.

- **Poll (`POST /api/proxy/v1/discovery/poll`):** Dipanggil oleh Agent saat online dan antrean FIFO kosong (`204 No Content` jika tidak ada job; `200 OK` dengan objek `job` berisi `job_id`, `target_ip`, `snmp_port`, `snmp_version`, `credentials` yang sudah di-resolve dari LibreNMS 26.11 `device_polling_methods`+`secrets` atau override Shared IP, `timeout_sec <= 10`, dan `max_interfaces`). Target dibatasi ketat hanya pada `proxy_device_maps` milik proxy terkait (anti-SSRF).
- **Result (`POST /api/proxy/v1/discovery/result`):** Agent melakukan bounded SNMP walk lokal (`system`, `ports`, `processors`, `mempools`, `sensors`) dan mengirim payload JSON dengan header `X-Proxy-Signature: sha256=<HMAC_SHA256(signing_secret, SHA256(raw_body))>`. Central memverifikasi tanda tangan & kepemilikan job, meng-upsert tabel native LibreNMS (`devices`, `ports`, `processors`, `mempools`, `sensors`), mencatat `eventlog`, dan menaikkan `manifest_version`.

---

## 3. Canonical Cross-Language HMAC-SHA256 Test Vector

Rumus identik antara Go (`agent/internal/crypto/hmac.go`) dan PHP (`src/Services/HmacChainVerifier.php`):

1. `payload_sha256 = lowercase_hex(SHA256(raw_payload_utf8_bytes))`
2. `material = "{proxy_uuid}|{seq}|{collected_at}|{lowercase(prev_hash)}|{payload_sha256}"`
3. `chain_hash = lowercase_hex(SHA256(material))`
4. `signature = lowercase_hex(HMAC_SHA256(key = signing_secret, msg = chain_hash))`
5. `X-Proxy-Signature = "sha256=" + signature`

**Verified Golden Vector (diuji di `TestCrossLanguageHashChainVector` & `HmacChainVerifierTest`):**
- `proxy_uuid`: `11111111-2222-3333-4444-555555555555`
- `signing_secret`: `super-secret-signing-key`
- `seq`: `1`
- `collected_at`: `1766678400`
- `prev_hash`: `0000000000000000000000000000000000000000000000000000000000000000`
- `payload_raw`: `{"samples":[{"logical_hostname":"br-sby-rtr01","ts":1766678400}]}`
- `payload_sha256`: `84ed340840a098623faa13a1edd80900817291d2e0ceff16deba0f3069ded93e`
- `chain_hash`: `80388af3e4380b41cf7ef98e6cd992297085c8dc45f4fdf4db442da2649c33b4`
- `signature`: `9e232d7e6f926a190299ce751587f6dc7c312c5035ea052d6956806e929e65b5`

---

## 4. HTTP Status & Error Recovery Matrix

| HTTP | Error Code | Penyebab | Tindakan Edge Agent |
| :--- | :--- | :--- | :--- |
| `200` | `applied` / `already_acked` | Batch diterima atau sudah pernah di-ACK. | `Queue.Ack(acked_seq)` → hapus dari SQLite WAL; lanjut batch berikutnya. |
| `304` | — | Manifest tidak berubah (`ETag` cocok). | Gunakan manifest dari cache SQLite lokal. |
| `401` | `missing_proxy_credentials` / `invalid_proxy_credentials` | Token salah, dicabut, atau proxy `disabled`. | Stop drain, exponential backoff, log `ERROR` untuk operator. |
| `401` | `invalid_signature` / `invalid_chain_hash` | Tampering payload atau `signing_secret` tidak cocok. | Stop drain, pertahankan batch di SQLite (jangan hapus), eskalasi audit. |
| `409` | `out_of_order` / `invalid_prev_hash` | `seq != last_acked_seq + 1` atau `prev_hash` tidak cocok (mis. ring buffer ter-prune >14 hari atau disk agent di-reset). | Jalankan **Discontinuity Recovery Protocol** (Bagian 5). |
| `422` | `clock_skew_exceeded` | NTP skew `> 60s`. | Pause `/ingest`, tetap buffer lokal di SQLite, retry setelah Chrony sinkron. |
| `422` | `seq_header_mismatch` / `invalid_batch_envelope` / `malformed_payload_json` | Bug serializer / payload korup. | Log detail error & quarantine batch bermasalah (Fase 1). |
| `429` | `rate_limited` | Burst replay melebihi batas per-proxy. | Hormati `Retry-After` + jitter 5–30s. |
| `5xx` / Timeout | Network error | Central sedang restart atau WAN putus. | Pertahankan antrean SQLite utuh; exponential backoff + jitter (5–60s). |

---

## 5. Edge-Case Recovery State Machine (Fase 1 Design)

Dua skenario operasional nyata yang WAJIB ditangani tanpa deadlock rantai hash:

### 5.1 Ring-Buffer Pruning (`WAN Down > retention_days` atau `> max_disk_mb`)
- **Masalah:** Jika WAN putus 20 hari (batas 14 hari), SQLite `enforceRetention()` menghapus `seq 101..150`. Saat WAN pulih, batch tertua di agent adalah `seq 151`, sedangkan Central mengharapkan `seq 101` → Central membalas `409 out_of_order`.
- **Solusi Fase 1 (Explicit Signed Discontinuity Checkpoint):**
  1. Saat `enforceRetention()` menghapus baris, SQLite mencatat `pruned_up_to_seq` dan `pruned_count` pada `proxy_state`.
  2. Ketika mengirim batch pertama setelah pruning (`seq = 151`), agent menyertakan objek bertanda-tangan `discontinuity: { reason: "retention_pruned", dropped_from_seq: 101, dropped_to_seq: 150, dropped_count: 50 }`.
  3. Central memverifikasi tanda-tangan HMAC, mencatat event `critical` permanen `buffer_retention_pruned` ke `proxy_offline_events` & `eventlog` (audit 100% transparan bahwa ada gap karena retensi terlampaui), lalu mengizinkan chain anchor berpindah ke `seq 151` dan melanjutkan zero-gap replay untuk seluruh 14 hari terakhir yang tersimpan.

### 5.2 Penggantian Hardware / Disk Branch Rusak (`chain_generation` Reset)
- **Masalah:** Jika Mini-PC/SD card branch diganti baru, SQLite mulai dari `seq = 1, prev_hash = GENESIS_HASH`, sedangkan Central masih menyimpan `last_acked_seq = 50000`. Tanpa mekanisme reset, Central akan membalas `already_acked` untuk `seq 1..50000` sehingga data hilang diam-diam!
- **Solusi Fase 1 (`chain_generation` Epoch):**
  1. Tambah kolom `chain_generation` (integer, default `1`) pada `proxy_nodes` dan `proxy_state`.
  2. Admin klik **"Reset Chain / Re-provision Agent"** di UI LibreNMS Central → `chain_generation` naik (`1 → 2`), `last_acked_seq = 0`, `last_chain_hash = GENESIS_HASH`, token baru diterbitkan, dan tercatat audit log `chain_reset`.
  3. Material hash menyertakan `chain_generation` (atau proxy baru mulai bersih dari `seq = 1` pada generasi baru) sehingga tidak pernah terjadi silent drop.

### 5.3 Zero-Downtime Bearer Token Rotation
1. Admin klik **"Rotate Token"** di UI Central → Central memindahkan `token_hash` lama ke `previous_token_hash`, mengatur `token_grace_until = now() + 24h`, menyimpan `token_hash` baru, dan menampilkan token baru **satu kali saja**.
2. Selama 24 jam grace window, `ProxyNode::verifyBearerToken()` menerima token baru maupun lama (`hash_equals`).
3. Operator memperbarui `/etc/librenms-proxy/agent.env` di branch dan restart agent; setelah request pertama memakai token baru, `previous_token_hash` otomatis dicabut.
