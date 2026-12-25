# Blueprint Arsitektur & Breakdown Implementasi: `librenms-proxy`

**Codename:** `librenms-proxy`  
**Package:** `badrush/librenms-proxy` (LibreNMS v2 Plugin) + `librenms-proxy-agent` (Go Static Binary)  
**Target Platform:** LibreNMS 26.x+ (verified against `librenms/librenms:26.11.0`, PHP 8.4+, Laravel 12/13, MariaDB 11.4+, Redis 7+, RRDCached) & Edge Linux (`amd64` / `arm64`)  
**Dokumen Terkait:** [API & Wire Contract](./API_CONTRACT.md) · [ADR](./ADR.md) · [Operations & Pilot Runbook](./OPERATIONS_AND_PILOT_RUNBOOK.md)

---

## 1. Latar Belakang

**LibreNMS** unggul sebagai platform monitoring jaringan berkat *SNMP auto-discovery* (400+ OS jaringan, deteksi port 64-bit, sensor kesehatan/optik DOM, deteksi OS & Serial Number). `librenms-proxy` melengkapinya dengan kapabilitas **High Availability (HA) store-and-forward setara Zabbix Proxy**:
1. **Distribusi beban poller ke tiap branch/fasilitas** untuk meringankan beban CPU/network server LibreNMS utama.
2. **Keaslian data (*data authenticity*)**, dengan polling dieksekusi langsung di LAN lokal tiap branch (bebas *packet loss* & jitter WAN) serta verifikasi kriptografis + timestamp asli.
3. **Zero-Gap saat koneksi Central ↔ Branch down**, yaitu data tetap terkumpul lokal selama gangguan WAN dan mengalir utuh tanpa kekosongan grafik setelah jaringan pulih.
4. **Ringan untuk Branch Besar & Branch Mikro**, termasuk perangkat `< 2 GB RAM` (Mini-PC/SBC/container), tanpa bobot resource seberat Zabbix Server/Proxy.

### Keterbatasan Fitur Bawaan LibreNMS
*Distributed Poller* bawaan LibreNMS dirancang untuk *horizontal scaling* di LAN yang stabil, bukan *store-and-forward proxy* lintas WAN:
- Setiap poller native **wajib terhubung *real-time*** ke MariaDB (`3306`), Redis (`6379`), dan RRDCached (`42217`) pusat.
- Tidak memiliki *offline disk buffer*. Saat WAN putus, polling gagal dan grafik `.rrd` di pusat langsung bolong (`NaN`).

---

## 2. Tujuan & Target KPI

| Tujuan | Target KPI / Kriteria Keberhasilan |
| :--- | :--- |
| Kontrol terpusat 100% di UI LibreNMS Central | Seluruh proxy dikelola lewat v2 Plugin `badrush/librenms-proxy` (`lnms plugin:add`), bertahan dari `daily.sh`. |
| Ringan di Branch Besar & Branch Mikro | Edge binary Go + SQLite WAL `< 50 MB RAM` (Branch Mikro) & `< 150 MB RAM` (Branch Besar), tanpa MariaDB/PHP/Redis di branch. |
| Zero-Gap grafik native RRD | `0` titik `NaN` pada grafik native RRD untuk putus WAN hingga 14 hari (default buffer 2 GB). |
| Keaslian data & keamanan standar terbaru | Outbound-only HTTPS/TLS 1.3 + Per-Proxy Rotatable Bearer Token + HMAC-SHA256 Hash-Chain + NTP Clock-Skew Guard (`<= 5s`). |
| Anti Alert Storm | Saat WAN branch putus, Central hanya kirim **1 alert `Branch Proxy Unreachable`** dan menahan alert palsu device anak. |
| Offload beban server utama | Penurunan beban CPU polling di server LibreNMS Central `>= 60%`. |

---

## 3. Kelebihan dan Kekurangan

### Matriks Perbandingan Solusi

| Kriteria | `librenms-proxy` (v2 Plugin + Go Agent) | Native LibreNMS Distributed Poller | Zabbix Server + Zabbix Proxy | Autonomous LibreNMS + `vmagent` + Grafana |
| :--- | :--- | :--- | :--- | :--- |
| Offline Buffering (WAN Down) | **Ya (SQLite WAL FIFO, 14+ hari)** | **Tidak (Grafik bolong)** | Ya (SQLite/MySQL) | Ya (`vmagent` disk queue) |
| Zero-Gap di Grafik Native LibreNMS | **Ya (Chronological RRD Replay)** | Tidak | N/A (UI Zabbix) | Tidak (di Grafana) |
| Kontrol 100% di UI LibreNMS Central | **Ya (v2 Plugin)** | Ya | N/A | Parsial (per instance) |
| Footprint di Branch Mikro | **Sangat Ringan (~25–50 MB RAM)** | Berat (PHP + LibreNMS) | Sedang (Proxy + DB) | Berat (full) / Ringan (Telegraf) |
| Beban Server Central | **Ringan** | Sedang–Tinggi | **Berat** | Ringan |
| NAT Outbound-Only & Overlapping IP | **Ya (Native)** | Sulit (butuh VPN + port DB/Redis) | Ya | Ya |
| Ownership & Maintenance | **Open-source plugin & agent** | Upstream | Upstream | Multi-tool |

### Ringkasan Kelebihan & Kekurangan `librenms-proxy`
- **Kelebihan:** Kontrol tunggal di LibreNMS Central; satu agent Go statis seragam untuk Branch Besar (`amd64`) dan Branch Mikro (`arm64`/`amd64`); grafik native RRD benar-benar *zero-gap*; aman di belakang NAT/firewall (outbound port `443`); mendukung *overlapping private IP*; verifikasi integritas *HMAC-SHA256 hash-chain*; aman dari `daily.sh`.
- **Kekurangan:** Merupakan plugin ekosistem komunitas (bukan fitur bawaan upstream LibreNMS); cakupan modul SNMP kompleks khusus vendor ditambahkan bertahap setelah Fase 1 MVP (Fase 1 fokus pada ICMP, IF-MIB 64-bit, CPU/RAM/Uptime, Health Sensors, OS/Hardware/SN); membutuhkan NTP/Chrony yang sehat di setiap branch.

---

## 4. Arsitektur Teknis End-to-End

### 4.1 Topologi Sistem

```mermaid
flowchart LR
    subgraph BR1["Branch Besar (VM / Server)"]
        DEV1["Core Router / Switch / OLT\n(IP Lokal: 10.10.1.x)"]
        AG1["librenms-proxy-agent\n(Go Static Binary ~40 MB RAM)\nICMP + SNMP + OS/SN"]
        DB1[("SQLite WAL\nFIFO Ring Buffer\n(14 Hari / 2 GB)")]
        DEV1 <-->|"SNMP / ICMP Lokal"| AG1
        AG1 <--> DB1
    end

    subgraph BR2["Branch Mikro (< 2 GB RAM / SBC / Container)"]
        DEV2["Router / Access Switch\n(Overlap IP: 192.168.1.1)"]
        AG2["librenms-proxy-agent\n(Go Static Binary ~25 MB RAM)\nARM64 / AMD64"]
        DB2[("SQLite WAL\nFIFO Ring Buffer")]
        DEV2 <-->|"SNMP / ICMP Lokal"| AG2
        AG2 <--> DB2
    end

    subgraph HQ["Central HQ — LibreNMS 26.x+"]
        RP["Reverse Proxy / TLS 1.3\n(HTTPS :443)"]
        PLG["LibreNMS v2 Plugin\nbadrush/librenms-proxy\n(Control Plane + Ingest API + UI)"]
        Q["Redis Queue Worker\n(Ordered Per-Proxy Replay)"]
        SQL[("MariaDB 11.4+\nLibreNMS + Proxy Tables")]
        RRD[("RRDCached :42217\nNative .rrd Files")]
        UI["LibreNMS Web UI & Alerts\n(Single Pane of Glass)"]

        RP --> PLG
        PLG --> Q
        PLG <--> SQL
        Q -->|"Chronological Update\nts_1 < ts_2 < ts_3"| RRD
        Q --> SQL
        UI <--> SQL
        UI <--> RRD
    end

    AG1 -->|"Outbound-Only HTTPS/TLS 1.3\nToken + HMAC-SHA256 Hash-Chain"| RP
    AG2 -->|"Outbound-Only HTTPS/TLS 1.3\nToken + HMAC-SHA256 Hash-Chain"| RP
```

### 4.2 Alur Offline Buffering & Chronological Zero-Gap RRD Replay

```mermaid
sequenceDiagram
    participant Dev as Branch Device
    participant Agent as Go Edge Proxy
    participant WAL as SQLite WAL (FIFO)
    participant API as Central Plugin API
    participant RRD as RRDCached (Native .rrd)

    Note over Agent,API: Kondisi Normal (WAN Online)
    Dev-->>Agent: Poll T=10:00 (ICMP, IF-MIB, CPU/RAM, Sensor, OS/SN)
    Agent->>WAL: INSERT seq=100, ts=10:00, chain_hash, hmac
    Agent->>API: POST /api/proxy/v1/ingest (seq=100)
    API->>RRD: rrdtool update 10:00:<values>
    API-->>Agent: 200 OK (acked_seq=100)
    Agent->>WAL: DELETE seq <= 100

    Note over Agent,API: WAN PUTUS (10:05 s/d 11:55 — 2 Jam)
    API->>API: Heartbeat timeout (>180s) -> 1 Alert "Proxy WAN Down"<br/>Suppress alert device anak
    loop Setiap 5 menit saat WAN mati
        Dev-->>Agent: Poll Lokal (T=10:05 .. 11:55)
        Agent->>WAL: INSERT seq=101..123 + HMAC Hash-Chain
        Agent--xAPI: Push gagal -> Exponential Backoff (data aman di disk)
    end

    Note over Agent,API: WAN PULIH (12:00)
    Dev-->>Agent: Poll Lokal T=12:00
    Agent->>WAL: INSERT seq=124 (masuk ekor antrean, TIDAK lompat!)
    Agent->>API: POST /api/proxy/v1/heartbeat (clock skew OK, queued=24)
    loop Strict FIFO Replay (seq=101 -> 124)
        Agent->>API: POST /api/proxy/v1/ingest (kronologis + HMAC)
        API->>API: Verifikasi Token + HMAC + prev_hash + seq
        API->>RRD: UPDATE berurutan 10:05, 10:10, ..., 12:00
        API-->>Agent: 200 OK (acked_seq)
        Agent->>WAL: Prune ACKed rows
    end
    Note over RRD: Hasil: Grafik Native LibreNMS 100% Utuh, ZERO NaN Gap!
```

---

## 5. Sizing Resource & Kapasitas

| Node | Spesifikasi Minimum | Kapasitas Target | Footprint `librenms-proxy` |
| :--- | :--- | :--- | :--- |
| **Branch Mikro** | 1 vCPU, 512 MB–1 GB RAM, 4 GB Storage (Mini-PC / SBC / Container) | 5–50 device | `~25–45 MB RAM`, buffer SQLite max `512 MB–1 GB` |
| **Branch Besar** | 2 vCPU, 2–4 GB RAM, 20 GB SSD (VM / Server) | 50–500 device | `~45–120 MB RAM`, buffer SQLite max `2–5 GB` (14+ hari) |
| **Central HQ (Std)** | 4 vCPU, 8–16 GB RAM, SSD NVMe | 10–30 branch / 2.000 device | LibreNMS 26.x + MariaDB + Redis + RRDCached |
| **Central HQ (HA)** | 2x App/Worker + MariaDB Galera/Repl + Redis Sentinel + HA RRD | 30–100+ branch / 10.000+ device | Active-Active Ingest & Queue Worker |

---

## 6. Breakdown Pekerjaan (WBS) & Timeline Deployment (12 Minggu)

### Fase 0 — PoC, Setup Matang, & Validasi Teknis (Minggu 1–2)
- [x] Finalisasi API Contract (`docs/API_CONTRACT.md`), ADR (`docs/ADR.md`), dan Operations & Pilot Runbook (`docs/OPERATIONS_AND_PILOT_RUNBOOK.md`).
- [x] Scaffold & verifikasi LibreNMS v2 Plugin (`badrush/librenms-proxy`, PHP 8.4+, Laravel 12/13, `librenms/plugin-interfaces ^1.0`) langsung terhadap kontrak hook `librenms/librenms:26.11.0` (`MenuEntryHook`, `DeviceOverviewHook`, `SettingsHook`), enkripsi `signing_secret` at-rest, row-lock transaksi, dan strict branch tenant isolation.
- [x] Scaffold Go Edge Proxy Agent (`agent/`, SQLite WAL FIFO ring buffer, HMAC-SHA256 hash-chain, ICMP min/avg/max/loss + SNMP v2c poller, outbound-only HTTPS/TLS 1.3 client) + template produksi `Makefile`, CI/CD (`.github/workflows/ci.yml`), `deploy/systemd/*`, `deploy/docker/compose.branch.yaml`, dan `deploy/nginx/librenms-proxy-tls13.conf`.
- [x] Implementasi & verifikasi test otomatis: *HMAC hash-chain cross-language*, *NTP clock-skew guard*, *overlapping private IP manifest*, *cross-branch tenant isolation*, *LibreNMS 26.11 hook contracts*, *Proxy-Aware Alert Suppression*, dan *real `rrdtool` chronological zero-gap replay* pada schema native `icmp-perf.rrd` (5-DS) & `port-id*.rrd` (15-DS via `--template`).

### Fase 1 — Core MVP Implementation (Minggu 3–5)
- [ ] Lengkapi SNMP v3 (`authPriv` SHA256/AES128) & concurrent worker pool pada `agent/internal/poller`.
- [ ] Lengkapi integrasi penulisan tabel LibreNMS native (`devices.last_polled`, `ports` counters, `sensors.sensor_current`, `processors`, `mempools`, `eventlog`) dari `ProxyApiController` lewat Laravel Queue worker terurut per-proxy.
- [ ] Lengkapi UI manajemen di LibreNMS Central (CRUD ProxyNode, rotasi token dengan grace window, mapping device + otomatis set `poller_group = 99`, tampilan grafik backlog & clock skew).
- [ ] Soak test 72 jam pada `docker/compose.yaml` (LibreNMS 26.11.0 + MariaDB 11.4 + Redis 7 + RRDCached) termasuk simulasi cabut link WAN 6 jam.

### Fase 2 — Pilot Deployment Branch Besar & Mikro (Minggu 6–8)
- [ ] Implementasi *Outbound Reverse SNMP Discovery Relay* (agar `./lnms device:discover` native berjalan mulus lewat proxy untuk branch di belakang NAT & overlapping IP).
- [ ] Packaging release binary statis `linux/amd64` & `linux/arm64`, unit `systemd`, dan Docker image ringan (`docker/Dockerfile.agent`).
- [ ] Pilot produksi terbatas di **1 Branch Besar** dan **1 Branch Mikro** nyata.
- [ ] Validasi uji cabut WAN 4 jam di lapangan: verifikasi `0` gap RRD, `1` alert `Branch Proxy Unreachable`, dan akurasi trafik/CPU/RAM/ICMP/OS/SN `>= 99.9%`.

### Fase 3 — Hardening, Security, & Central HA (Minggu 9–10)
- [ ] Load test replay burst (simulasi 100+ device offline 24 jam pulih bersamaan dengan jitter reconnect 5–60s).
- [ ] Hardening keamanan: rotasi token berkala, rate-limiting API, TLS 1.3 strict cipher suite, dan audit log immutable.
- [ ] Validasi Central HA (failover Redis/Queue worker & RRDCached write tuning).
- [ ] Penyusunan SOP Operasional NOC & Runbook Troubleshooting.

### Fase 4 — Production Rollout (Minggu 11–12)
- [ ] Instalasi plugin produksi di Central sesuai standar LibreNMS v2 Plugin (`--global` VCS repo + `./lnms plugin:add badrush/librenms-proxy '^1.0'`).
- [ ] Rollout bertahap: Gelombang 1 (25% branch) → Gelombang 2 (50% branch) → Gelombang 3 (100% branch).
- [ ] Verifikasi penurunan beban CPU Central (`>= 60%`) & stabilitas operasional penuh.

---

## 7. Standar Operasional Plugin (`daily.sh` Safe)

```bash
sudo su - librenms
cd /opt/librenms

# 1. Daftarkan VCS repository secara GLOBAL agar tidak terhapus daily.sh
./scripts/composer_wrapper.php config --global repositories.librenms-proxy vcs https://github.com/BadRush/librenms-proxy

# 2. Install plugin melalui lnms (bukan /usr/bin/composer atau raw composer require)
./lnms plugin:add badrush/librenms-proxy '^1.0'

# 3. Jalankan migrasi & bersihkan cache
./lnms migrate --force
php artisan optimize:clear

# 4. Validasi kesehatan LibreNMS
./lnms config:get update
./validate.php
```
