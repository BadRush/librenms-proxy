# Roadmap & Technical Breakdown: Fitur 1–7 (`v0.5.0` → `v0.7.0` → `v1.0.0`)

Dokumen ini memecah **7 fitur pengembangan strategis** untuk **`badrush/librenms-proxy`** menjadi 3 gelombang rilis terukur (**Wave A → Wave C**) beserta arsitektur teknis, perubahan schema/API, target file, invarian keamanan, dan *Definition of Done (DoD)*.

---

## Ringkasan 3 Wave Rilis

| Wave | Target Versi | Fitur Cakupan | Fokus Nilai Bisnis / NOC |
| :--- | :---: | :--- | :--- |
| **Wave A** | **`v0.5.0`** | **#1** Custom CA & Opsional mTLS<br>**#2** Outdated Agent Badge & One-Click Alert Rules<br>**#3** Fast Native Multi-Arch Docker Buildx (`Dockerfile.agent`) | Adopsi PKI/CA internal enterprise, visibilitas versi armada cabang, alerting NOC instan, & rilis GHCR 10× lebih cepat (`< 1 menit`) |
| **Wave B** | **`v0.6.0`** | **#6** Central Native LibreNMS YAML Compiler (500+ vendor otomatis)<br>**#5** Telemetry ISP: Optical SFP/DOM (`dbm`), BGP Peers (`bgpPeers`), & LLDP/CDP (`links`) | Otomatis mewarisi 500+ definisi vendor LibreNMS Master (100% aman dari `daily.sh`), monitoring redaman FO, sesi BGP POP, & topologi NAT |
| **Wave C** | **`v0.7.0`** | **#4** Remote Self-Update Agent (opt-in `--auto-update` + SHA-256 + auto-rollback)<br>**#7** Bulk Onboarding (CSV Import + Outbound Subnet Scan RFC1918 max `/24`) | Operasional puluhan/ratusan cabang tanpa SSH manual dan onboarding cabang besar dalam hitungan menit |
| **GA** | **`v1.0.0`** | Pilot lapangan 72 jam Wave 1–3 + validasi stabilitas produksi | Full production cutover `100%` branch |

---

## Wave A (`v0.5.0`) — Quick Wins Enterprise & Ops Visibility

### Fitur #1 — Custom CA Certificate (`--ca-cert`) & Opsional mTLS (`--client-cert`, `--client-key`)

- **Latar Belakang:** Banyak instalasi LibreNMS internal menggunakan *Private PKI / Self-Signed CA*. Tanpa opsi CA kustom, admin harus memodifikasi *system trust store* OS pada setiap VPS cabang. Dukungan opsional **mTLS** juga memperkuat autentikasi transport selain Bearer Token + HMAC-SHA256.
- **Arsitektur & Perubahan:**
  - `agent/internal/sync/client.go`:
    - Tambah struct `TLSOptions { CACertPath, ClientCertPath, ClientKeyPath string }` dan konstruktor `NewClientWithTLS(...)` (tetap mempertahankan `NewClient(...)` yang kompatibel mundur).
    - Jika `CACertPath` diisi: muat `x509.SystemCertPool()` (fallback `x509.NewCertPool()`), `AppendCertsFromPEM()`, pasang ke `tls.Config.RootCAs` dengan `MinVersion: tls.VersionTLS13`.
    - Jika `ClientCertPath` & `ClientKeyPath` diisi (wajib berpasangan; jika hanya salah satu → fail fast saat startup): muat `tls.LoadX509KeyPair()` ke `tls.Config.Certificates`.
  - `agent/cmd/librenms-proxy-agent/main.go`:
    - Flag CLI & env:
      - `--ca-cert` / `LIBRENMS_PROXY_CA_CERT`
      - `--client-cert` / `LIBRENMS_PROXY_CLIENT_CERT`
      - `--client-key` / `LIBRENMS_PROXY_CLIENT_KEY`
  - `deploy/systemd/librenms-proxy-agent.service` & `.env.example` & `deploy/docker/compose.branch.yaml`:
    - Dokumentasikan env opsional untuk Custom CA & mTLS (tanpa mengganggu instalasi standar).
- **Invarian Keamanan:**
  - **Tidak pernah** menyediakan flag `InsecureSkipVerify=true` di jalur produksi (tetap wajib verifikasi rantai CA + `MinVersion: tls.VersionTLS13`).
  - Gagal cepat (*fail-fast*) bila file PEM tidak valid atau pasangan cert/key mTLS tidak lengkap.
- **DoD:** Unit test Go dengan server TLS 1.3 *self-signed CA* nyata (verifikasi: gagal tanpa `--ca-cert`, sukses dengan `--ca-cert`, serta mTLS `tls.RequireAndVerifyClientCert` gagal tanpa client cert dan sukses dengan client cert).

---

### Fitur #2 — Agent Outdated Badge & One-Click Recommended Alert Rules

- **Latar Belakang:**
  1. Ketika versi agent baru dirilis, admin NOC perlu langsung melihat cabang mana yang masih menjalankan versi lama tanpa mengecek VPS satu per satu.
  2. Event `proxy_unreachable` dan `ingest_batch_failed` sudah tercatat di `proxy_offline_events` & `eventlog`, namun admin sering lupa membuat Alert Rule native LibreNMS agar notifikasi masuk ke Telegram/Slack/Email.
- **Arsitektur & Perubahan:**
  - `config/librenms-proxy.php` & `.env.example`:
    - Tambah `recommended_agent_version` (`LIBRENMS_PROXY_RECOMMENDED_AGENT_VERSION`, default `'0.5.0'`).
  - `src/Services/RecommendedAlertRuleService.php` *(NEW)*:
    - Menyediakan definisi 2 native LibreNMS Alert Rules siap pakai (berbasis query tabel plugin `proxy_nodes` & `proxy_ingest_batches`):
      1. **`Proxy WAN Unreachable`** — memicu alert `critical` ketika `proxy_nodes.status = 'offline'` (menggantikan ratusan alert perangkat anak yang otomatis di-mute via `alert_schedule`).
      2. **`Proxy Ingest Batch Failed`** — memicu alert `warning` ketika terdapat baris `proxy_ingest_batches.status = 'failed'`.
    - Method `installNativeRules()`: secara **idempoten** (cek `name` unik) memasukkan/memperbarui aturan ke tabel native `alert_rules` LibreNMS (hanya bila tabel `alert_rules` tersedia; mengembalikan status `created`/`existing`/`unavailable`).
    - Method `definitions()`: mengembalikan ringkasan rule + SQL query siap salin untuk inspeksi admin di UI Settings.
  - `src/Http/Controllers/ProxyUiController.php` & `routes/web.php`:
    - Hitung status outdated per `ProxyNode` memakai `version_compare(ltrim($node->agent_version, 'v'), $recommended, '<')` + kirim `$outdatedCount` & `$recommendedAlertRules` ke view.
    - Tambah route `POST /plugins/librenms-proxy/alert-rules/install` (`librenms-proxy.alert-rules.install`, dilindungi `web`, `auth`, `can:plugin.admin`).
  - `resources/views/dashboard.blade.php`:
    - Di tab **Proxies**: tampilkan versi agent (`v0.5.0`) dan badge kuning **`Update available`** bila `agent_version` tertinggal dari `recommended_agent_version`.
    - Di tab **Settings**: tambahkan panel **Recommended Alert Rules** dengan tombol 1-klik **Install Recommended Alert Rules** dan status apakah rule sudah terpasang di LibreNMS.
  - `src/Console/Commands/ProxyHealthCheckCommand.php`:
    - Tambah metrik `recommended_agent_version` dan `outdated_proxies` di output JSON & tabel `librenms-proxy:health`.
- **DoD:** Feature test memverifikasi deteksi `outdated_proxies` (termasuk perbandingan semver `0.4.0 < 0.5.0`, `0.5.0 == 0.5.0`), instalasi idempoten ke skema native `alert_rules` (dipanggil 2× tidak menduplikasi baris), dan proteksi middleware admin.

---

### Fitur #3 — Fast Native Multi-Arch Docker Build (`docker/Dockerfile.agent`)

- **Latar Belakang:** Build multi-arch `linux/amd64` + `linux/arm64` di GitHub Actions sebelumnya memakan waktu ~7 menit karena stage `golang:1.24-alpine` untuk `arm64` dieksekusi di atas emulasi QEMU.
- **Perubahan:**
  - `docker/Dockerfile.agent`:
    ```dockerfile
    FROM --platform=$BUILDPLATFORM golang:1.24-alpine AS builder
    ARG TARGETOS
    ARG TARGETARCH
    ...
    RUN CGO_ENABLED=0 GOOS=${TARGETOS:-linux} GOARCH=${TARGETARCH:-amd64} \
        go build -trimpath -ldflags="-s -w" -o /out/librenms-proxy-agent ./cmd/librenms-proxy-agent
    ```
  - Stage runtime (`FROM alpine:3.21`) tetap menggunakan target platform masing-masing (`amd64`/`arm64`) dengan binary statis hasil cross-compile native dari host builder `amd64`.
- **DoD:** `docker build -f docker/Dockerfile.agent` lulus bersih, image tetap non-root `uid=10001(proxyagent)`, dan build GHCR multi-arch turun ke **< 1 menit**.

---

## Wave B (`v0.6.0`) — Native LibreNMS 500+ Vendor YAML Compiler & ISP Telemetry

### Arsitektur Inti: Adopsi Otomatis Database Vendor LibreNMS Master (Zero Vendor Hardcode di Go)

```mermaid
flowchart LR
    Agent["Go Edge Agent (Generic OID Executor)"] -->|"1. Fast Probe: sysObjectID + sysDescr"| Central["Central ReverseSnmpRelayService"]
    MasterYAML["LibreNMS Master YAML<br/>resources/definitions/os_detection/*.yaml<br/>resources/definitions/os_discovery/*.yaml"] -->|"Read-Only Parse & Cache"| Compiler["NativeYamlDiscoveryCompiler (PHP)"]
    Central --> Compiler
    Compiler -->|"2. Compiled Discovery Plan<br/>(Exact OIDs: Sensors/DOM, CPU, RAM, BGP, LLDP/CDP)"| Agent
    Agent -->|"3. Bounded Generic SNMP Walks (gzip + HMAC)"| Central
    Central -->|"4. Evaluate YAML divisor/multiplier/index"| NativeDB["LibreNMS Native Tables<br/>(sensors, processors, mempools, bgpPeers, links)"]
    NativeDB -->|"5. Automatic Polling via Existing ManifestCompiler"| Agent
```

> **Mengapa arsitektur ini unggul:**
> - **Otomatis mendukung 500+ vendor** (MikroTik, Cisco, Huawei, ZTE OLT, Juniper, Ruijie, BDCOM, Arista, Ubiquiti, dll.) mengikuti update harian `daily.sh` LibreNMS Master tanpa hardcode OID di Go Agent.
> - **100% aman dari `daily.sh`** karena hanya membaca (`read-only`) direktori `resources/definitions/` milik LibreNMS tanpa memodifikasi satu baris pun file core LibreNMS.
> - **Go Agent tetap ringan (`< 50 MB RAM`)** karena tidak perlu memuat/parsing ratusan file YAML di perangkat cabang.

### Fitur #6 — Central Native LibreNMS YAML Compiler

- **Komponen Baru (Central PHP):**
  - `src/Services/NativeOsDefinitionLocator.php`: Mendeteksi lokasi `resources/definitions/` milik LibreNMS (`/opt/librenms/resources/definitions` atau via `base_path('resources/definitions')`) + fallback built-in minimal saat berjalan standalone di Testbench.
  - `src/Services/NativeOsDetector.php`: Mencocokkan `sysObjectID` & `sysDescr` terhadap `os_detection/*.yaml` (di-cache di Laravel Cache berdasarkan hash mtime direktori agar respons `< 5ms`).
  - `src/Services/NativeYamlDiscoveryCompiler.php`: Membaca `os_discovery/{os}.yaml` untuk mengekstrak daftar OID walk terstruktur:
    - `modules.sensors.*` (`dbm`, `temperature`, `voltage`, `current`, `power`, `fanspeed`, `state`) termasuk `oid`, `num_oid`, `value`, `descr`, `divisor`, `multiplier`, `skip_values`.
    - `modules.processors.data` & `modules.mempools.data`.
    - Flag modul opsional `bgp` (`BGP4-MIB` + vendor BGP MIB seperti Cisco/Juniper/Huawei) & `lldp_cdp` (`LLDP-MIB`, `CISCO-CDP-MIB`).
- **Perubahan Kontrak Relay (`/api/proxy/v1/discovery/poll` & `/result`):**
  - Tambah tahapan opsional `phase = 'os_probe'` → `phase = 'full_walk'` (atau 1-pass bila `detected_os` sudah diketahui di `proxy_device_maps`, sehingga re-discovery harian tetap 1 round-trip!).
  - Payload `job` membawa `walk_plan`: array terbatasi (`max_oids = 64`, `max_rows_per_oid = 512`) berisi daftar OID numerik yang akan di-walk secara generik oleh Go Agent.
- **Perubahan Go Agent (`agent/internal/relay/`):**
  - Tambah `GenericOIDWalker` pada `relay.go` yang menerima `walk_plan` dari Central, mengeksekusi bounded `BulkWalk` (dengan timeout per-OID & proteksi loop OID non-monotonik), lalu mengembalikan map `oid -> [{index, raw_value, type}]` terkompresi gzip + HMAC-SHA256.

### Fitur #5 — Telemetry ISP: Optical SFP/DOM, BGP Peers, & LLDP/CDP Neighbors

1. **Optical SFP/DOM (`sensors` class `dbm`, `current`, `temperature`, `voltage`):**
   - Begitu `NativeYamlDiscoveryCompiler` memasukkan sensor kelas `dbm` ke tabel native `sensors` LibreNMS (`sensor_oid`, `sensor_divisor`, `sensor_multiplier`), [`ManifestCompiler`](../src/Services/ManifestCompiler.php#L147-L162) dan [`LibreNmsNativeSyncService`](../src/Services/LibreNmsNativeSyncService.php#L282-L308) **sudah otomatis mem-poll dan menulis `sensor-dbm-*.rrd`** tanpa perlu schema baru!
   - Tambah dukungan konversi khusus dBm (`mW -> dBm` untuk perangkat yang melaporkan microwatt sesuai flag YAML LibreNMS) di `poller.go` / `LibreNmsNativeSyncService`.
2. **BGP Peer Monitoring (`bgpPeers` + `bgpPeer-ip.rrd`):**
   - Discovery: walk `BGP4-MIB` (`1.3.6.1.2.1.15.3.1`: `bgpPeerState`, `bgpPeerAdminStatus`, `bgpPeerRemoteAs`, `bgpPeerInUpdates`, `bgpPeerOutUpdates`, `bgpPeerFsmEstablishedTime`) + upsert ke tabel native `bgpPeers`.
   - Polling berkala: tambahkan array `bgp_peers` di manifest & batch telemetry; Central menulis `bgp-{peerIp}.rrd` (updates/established time) + update kolom `bgpPeerState`, `bgpPeerFsmEstablishedTime`, serta catat event `bgp_peer_down_offline` saat transisi `established -> idle/active` selama WAN putus!
3. **LLDP / CDP Neighbor Relay (`links` table):**
   - Discovery: walk `LLDP-MIB` (`1.0.8802.1.1.2.1.4.1.1`) & `CISCO-CDP-MIB` (`1.3.6.1.4.1.9.9.23.1.2.1.1`).
   - Central mencocokkan `remote_hostname` / `remote_port` dengan perangkat lain dalam `proxy_node_id` yang sama (menjaga isolasi tenant & overlapping IP!) lalu upsert ke tabel native `links` LibreNMS — otomatis muncul di Native Network Map & siap dikonsumsi `badrush/weathermap-v2`.

- **DoD Wave B:** Test dengan fixture YAML asli LibreNMS (MikroTik, Cisco IOS-XE, Huawei VRP, ZTE OLT) membuktikan 0 hardcode vendor di Go, `sensors` (`dbm`), `bgpPeers`, dan `links` terisi akurat dan grafik RRD bebas `NaN`.

---

## Wave C (`v0.7.0`) — Fleet Scale Automation (Self-Update & Bulk Onboarding)

### Fitur #4 — Remote Self-Update Agent (Opt-In + SHA-256 + Auto-Rollback)

- **Kebijakan Keamanan (Security Policy):**
  - **Opt-in ketat:** Nonaktif secara default; hanya aktif bila agent dijalankan dengan `--auto-update` (`LIBRENMS_PROXY_AUTO_UPDATE=true`).
  - **Otorisasi berlapis:** Central hanya mengumumkan `target_agent_version` + `target_agent_sha256` (opsional per-proxy atau global via config/UI) di response `/heartbeat` yang dilindungi TLS 1.3 + Bearer Token.
  - **Verifikasi Integritas Wajib:** Agent mengunduh binary dari Central Mirror → GitHub Releases, **wajib** memverifikasi `SHA256SUMS` (dan `target_agent_sha256` jika disediakan Central); menolak mutlak jika checksum tidak cocok atau tidak tersedia.
  - **Atomic Replace & Auto-Rollback:**
    1. Tulis binary baru ke `/usr/local/bin/librenms-proxy-agent.new` (`chmod 0755`).
    2. Jalankan self-test cepat `librenms-proxy-agent.new --version` (verifikasi binary valid & cocok arsitektur CPU).
    3. Backup binary lama ke `.prev`, lakukan atomic `rename()` ke path aktif, lalu `exit(0)` agar `systemd` (`Restart=always` / `on-failure` atau helper wrapper) menjalankan binary baru.
    4. Jika binary baru gagal melakukan heartbeat pertama dalam 60 detik atau crash saat startup, mekanisme rollback otomatis mengembalikan `.prev` dan mencatat event `agent_update_rolled_back`.
    5. **Buffer SQLite WAL tidak pernah disentuh/dihapus** sepanjang proses upgrade.
- **Target File:**
  - `agent/internal/updater/updater.go` *(NEW)* + `updater_test.go`
  - `src/Http/Controllers/ProxyApiController.php` (field `target_agent_version` di `/heartbeat`)
  - `deploy/systemd/librenms-proxy-agent.service` (opsi `ReadWritePaths` khusus bila `--auto-update` diaktifkan, tetap *least-privilege* secara default!)

---

### Fitur #7 — Bulk Device Onboarding (CSV Import + Outbound Subnet Scan RFC1918)

1. **CSV Import & Batch Assign di UI Central (`POST /plugins/librenms-proxy/devices/import-csv`):**
   - Format kolom: `logical_hostname,target_ip,snmp_version,snmp_port,community_or_v3_user,v3_auth_proto,v3_auth_pass,v3_priv_proto,v3_priv_pass`.
   - Validasi ketat per-baris (termasuk regex hostname anti-traversal, validasi IP, unik `logical_hostname` & `(proxy_node_id, target_ip)`), mode **Preview / Dry-Run** sebelum commit, enkripsi otomatis via `EncryptedSnmpProfileCast`, dan langsung menaikkan `manifest_version` 1× di akhir batch + enqueue discovery.
2. **Outbound Subnet Discovery Scan (RFC1918 Max `/24`):**
   - Tabel baru `proxy_subnet_scans` (`proxy_node_id`, `cidr`, `snmp_version`, `encrypted_credentials`, `status`, `results_json`).
   - **Guard Keamanan Ketat (Anti-SSRF & Anti-Flood):**
     - Central & Go Agent sama-sama menolak CIDR di luar **RFC1918** (`10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`) atau `CGNAT` opsional jika di-whitelist eksplisit, menolak loopback (`127.0.0.0/8`), link-local/cloud metadata (`169.254.0.0/16`), dan menolak prefix lebih besar dari **`/24`** (maksimal 254 host per job!).
     - Eksekusi rate-limited (`max 16` probe paralel, timeout `1.5s`) di Go Agent saat antrean buffer kosong (`pending == 0`).
     - Hasil scan ditampilkan di UI sebagai **daftar kandidat** (IP, `sysName`, `sysDescr`, ping RTT) agar admin mencentang perangkat mana saja yang ingin dimasukkan ke `proxy_device_maps` (tidak auto-enroll membabi buta!).

---

## Fitur #9 (`v0.8.0`) — Cross-Plugin Ecosystem Integration (Hybrid 3-Layer Zero-Coupling)

- **Status:** Implementasi selesai & terverifikasi lokal (menunggu penyelesaian Core Production Fixes #1–#9 sebelum rilis `v0.8.0`).
- **Komponen:**
  - Layer 1 (Laravel Domain Events): `ProxyWentOffline`, `ProxyRecovered`, `ProxyBatchSynced`.
  - Layer 2 (Read-Only PHP Contract): `ProxyEcosystemService` (alias `'librenms-proxy.ecosystem'`).
  - Layer 3 (Read-Only JSON API): `/plugins/librenms-proxy/api/ecosystem/{summary,branches,devices,devices/{deviceId},topology,grapher}` dengan dual-mode auth (sesi LibreNMS + optional token Kiosk/NOC `LIBRENMS_PROXY_ECOSYSTEM_TOKEN`).
  - Panduan integrasi untuk `badrush/weathermap-v2` & `badrush/librenms-grapher`: [ECOSYSTEM_INTEGRATION.md](./ECOSYSTEM_INTEGRATION.md).

---

## Core Production Audit Fixes (Target Pre-`v0.8.0`)

Hasil audit kode PHP/Go terhadap schema & source code **`librenms/librenms:26.11.0`** mengidentifikasi 9 perbaikan inti yang perlu diselesaikan + dilengkapi regression tests sebelum rilis `v0.8.0`:

### CRITICAL
- [ ] **#1 Timezone `alert_schedule` UTC (`src/Services/AlertSuppressionService.php`):**
  LibreNMS 26.11 `AlertSchedule::scopeIsActive()` membandingkan `start`/`end` terhadap `CarbonImmutable::now('UTC')`. Ubah penulisan `start` & `end` (saat open & close maintenance) ke `->copy()->utc()->toDateTimeString()` agar server non-UTC tidak mengalami keterlambatan aktivasi.
- [ ] **#2 Self-deadlock Alert Rule `'Proxy WAN Unreachable'` (`src/Services/RecommendedAlertRuleService.php`):**
  LibreNMS `AlertRules::run()` men-skip seluruh rule pada device yang sedang masuk `alert_schedule` (`MaintenanceBehavior::SkipAlerts`). Arahkan anchor evaluasi `'Proxy WAN Unreachable'` & `'Proxy Ingest Batch Failed'` ke device Master (`poller_group = 0`, tidak pernah masuk maintenance window cabang).
- [ ] **#3 Auto-create row native `devices` untuk onboarding Shared-IP, CSV Import, & Subnet Scan (`src/Http/Controllers/ProxyUiController.php`, `src/Services/BulkDeviceOnboardingService.php`):**
  Saat `devices.hostname` belum ada, otomatis buat row minimal di tabel native `devices` (kompatibel STRICT mode LibreNMS 26.11: `hostname = logical_hostname`, `overwrite_ip = target_ip`, `poller_group = $pollerGroupId`, `status_reason = ''`, tanpa kolom SNMP legacy yang sudah di-drop di 26.11) lalu ikat `device_id` ke `ProxyDeviceMap`.
- [ ] **#4 Hitung kolom rate/delta bandwidth pada tabel native `ports` (`src/Services/LibreNmsNativeSyncService.php`):**
  Selain `ifInOctets`/`ifOutOctets`/`poll_time`, hitung dan perbarui `ifInOctets_prev`, `ifInOctets_delta`, `ifInOctets_rate`, `ifOutOctets_prev`, `ifOutOctets_delta`, `ifOutOctets_rate`, `ifInErrors_rate`, `ifOutErrors_rate`, `poll_prev`, dan `poll_period` (aman terhadap counter wrap/reset) agar kolom traffic bps UI LibreNMS & alert utilisasi port berfungsi.

### HIGH
- [ ] **#5 Go Agent Poller (`agent/internal/poller/poller.go` & `src/Services/LibreNmsNativeSyncService.php`):**
  - Deteksi DOWN untuk device SNMP-only (`icmp_enabled = false`) saat SNMP gagal total + sinkronkan `devices.status` / `status_reason = 'snmp'` di Central.
  - Guard `NoSuchObject` / `NoSuchInstance` / `Null` pada polling port, CPU, mempool, dan sensor agar tidak menulis `0` palsu ke RRD/DB.
  - Fallback 32-bit `ifInOctets` (`.1.3.6.1.2.1.2.2.1.10`) / `ifOutOctets` (`.1.3.6.1.2.1.2.2.1.16`) ketika 64-bit `ifHC*` tidak tersedia.
  - Parse nilai sensor OctetString float (mis. `"-18.42"`) selain integer/gauge.
- [ ] **#6 Go Agent Discovery (`agent/internal/relay/relay.go`):**
  - `executeGenericWalkPlan()`: fallback ke `client.Get([]string{base})` jika `BulkWalk` kosong agar scalar OID berakhiran `.0` dari `os_discovery/*.yaml` tertangkap.
  - `discoverSensors()`: gunakan nilai signed `Int64` (bukan `pduUint64`) agar nilai sensor negatif tidak rusak.
- [ ] **#7 Pisahkan Heartbeat loop dari Poll/Discovery/Scan (`agent/cmd/librenms-proxy-agent/main.go`):**
  Jalankan `heartbeatTicker` (30s) secara non-blocking / terpisah dari `pollTicker` dan `discoveryTicker` (termasuk subnet scan `/24`) agar Central tidak salah menandai proxy `offline` saat beban polling tinggi.
- [ ] **#8 Perbaiki Opt-In Auto-Update (`agent/internal/updater/updater.go`, `agent/cmd/librenms-proxy-agent/main.go`, `deploy/install-proxy.sh`):**
  - Gunakan HTTP client khusus updater dengan timeout memadai (`180s`, bukan `15s` dari `client.HTTP`).
  - Dukung fallback `CentralBaseURL` (`/api/proxy/v1/agent-binary/{arch}` + `.sha256`) sebelum GitHub Releases untuk cabang intranet/air-gapped.
  - Sesuaikan path/izin systemd di `install-proxy.sh` agar mode opt-in `--auto-update` tidak terblokir `ProtectSystem=strict` pada `/usr/local/bin`.

### MEDIUM
- [ ] **#9 Konsistensi recovery state pada `POST /ingest` (`src/Http/Controllers/ProxyApiController.php`):**
  Panggil `AlertSuppressionService::markRecoveredIfOffline($lockedNode)` ketika `ingest()` menerima batch dari proxy yang masih berstatus `offline` / `alerts_suppressed = true` agar `alert_schedule` langsung ditutup dan `ProxyRecovered` ter-dispatch tanpa menunggu heartbeat berikutnya.

---

## Urutan Eksekusi

1. **Wave A (`v0.5.0`)** — **Selesai & Rilis Live** (GitHub Releases + GHCR + Packagist `v0.5.0`).
2. **Wave B (`v0.6.0`)** — **Selesai & Rilis Live** (GitHub Releases + GHCR + Packagist `v0.6.0`).
3. **Wave C (`v0.7.0`)** — **Selesai & Rilis Live** (GitHub Releases + GHCR + Packagist `v0.7.0`).
4. **Fitur #9 (`v0.8.0`) + Core Production Fixes (#1–#9)** — Fitur #9 selesai lokal; lanjutkan Core Production Fixes #1–#9 + regression tests sebelum rilis `v0.8.0`.
5. **`v1.0.0` GA** — Setelah uji pilot lapangan Wave 1–3 lulus checklist [PRODUCTION_ROLLOUT_CHECKLIST.md](./PRODUCTION_ROLLOUT_CHECKLIST.md).
