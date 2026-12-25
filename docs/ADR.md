# Architecture Decision Records (ADR) — `librenms-proxy`

Dokumen ini merekam keputusan arsitektur kunci, alternatif yang dipertimbangkan, trade-off, dan hasil verifikasi langsung terhadap codebase **LibreNMS 26.11.0** (`librenms/librenms:26.11.0`).

---

## ADR-001: Edge Proxy Menggunakan Go Static Binary + Pure-Go SQLite WAL

- **Status:** Accepted
- **Context:** Branch terdiri dari dua kelas: Branch Besar (VM/Server) dan Branch Mikro (`< 2 GB RAM`, Mini-PC/SBC ARM64, atau container). Solusi harus mendukung *store-and-forward* offline selama 14 hari tanpa membutuhkan MariaDB, PHP, atau Redis di lokasi branch.
- **Options Considered:**
  1. **Native LibreNMS Distributed Poller di tiap branch:** Ditolak — tidak memiliki antrean disk lokal; wajib koneksi live TCP ke MariaDB (`3306`), Redis (`6379`), dan RRDCached (`42217`); berat di branch mikro.
  2. **Zabbix Server + Zabbix Proxy:** Ditolak — beban operasional dan DB server pusat terlalu berat; kehilangan *SNMP auto-discovery* 400+ OS jaringan khas LibreNMS.
  3. **Go Static Binary (`CGO_ENABLED=0`) + Pure-Go SQLite WAL (`modernc.org/sqlite`):** **Dipilih.**
- **Decision & Consequences:**
  - Satu binary statis `< 25 MB` untuk `linux/amd64` dan `linux/arm64`, RSS `~25–50 MB` di branch mikro.
  - SQLite dengan `PRAGMA journal_mode=WAL`, `synchronous=FULL`, `MaxOpenConns(1)` memberikan ketahanan crash/mati listrik tanpa daemon DB terpisah.
  - Trade-off: menambahkan komponen binary Go terpisah di samping codebase PHP LibreNMS.

---

## ADR-002: Isolasi `poller_group` Khusus Proxy (Zero-Gap RRD Invariant)

- **Status:** Accepted
- **Context:** RRDtool menolak keras setiap `update` dengan timestamp `<= last_update` pada file `.rrd`. Jika poller native LibreNMS sempat menulis timestamp `T_live` saat WAN terputus atau baru pulih, seluruh backfill historis `T_offline < T_live` akan ditolak oleh RRDtool dan grafik tetap bolong (`NaN`).
- **Decision:**
  - Setiap device yang ditugaskan ke `ProxyNode` **wajib** dipindahkan ke `poller_group` khusus (`LIBRENMS_PROXY_POLLER_GROUP=99`, dibuat pada tabel `poller_groups`) yang **tidak memiliki** native LibreNMS poller worker.
  - Edge Agent selalu memasukkan sampel lokal ke ekor SQLite WAL terlebih dahulu dan menguras secara **strict FIFO (`ORDER BY seq ASC`)** — sampel live tidak pernah boleh mendahului sampel historis.
  - Dengan interval polling `<= 300s` dan RRD heartbeat `600s`, seluruh rentang WAN putus terisi dengan **0 nilai `NaN`**.

---

## ADR-003: Kompatibilitas Penuh Native RRD LibreNMS 26.x (`icmp-perf.rrd` & 15-DS `PortRrd`)

- **Status:** Accepted (Verified against `librenms/librenms:26.11.0`)
- **Context:** Inspeksi langsung terhadap `librenms/librenms:26.11.0` menemukan dua fakta krusial:
  1. Grafik ICMP native (`includes/html/graphs/device/icmp_perf.inc.php` & `LibreNMS/Data/Source/Icmp/FpingResponse.php`) membaca `icmp-perf.rrd` dengan 5 dataset: `avg`, `xmt`, `rcv`, `min`, `max` (bukan hanya `ping-perf.rrd` 1-DS).
  2. File RRD port native (`LibreNMS/RRD/PortRrd.php`) memiliki **15 dataset** (`INOCTETS`, `OUTOCTETS`, `INERRORS`, `OUTERRORS`, `INUCASTPKTS`, `OUTUCASTPKTS`, `INNUCASTPKTS`, `OUTNUCASTPKTS`, `INDISCARDS`, `OUTDISCARDS`, `INUNKNOWNPROTOS`, `INBROADCASTPKTS`, `OUTBROADCASTPKTS`, `INMULTICASTPKTS`, `OUTMULTICASTPKTS`). Menjalankan `rrdtool update` hanya dengan 2 nilai tanpa `--template` akan gagal pada file `.rrd` native yang sudah ada!
- **Decision:**
  - `RrdReplayService` mendukung parameter `$template` (`rrdtool update --template DS1:DS2:...`) agar update parsial (mis. `INOCTETS:OUTOCTETS` atau `avg:xmt:rcv:min:max`) selalu kompatibel 100% dengan file `.rrd` yang dibuat oleh discovery/poller native LibreNMS 26.x.
  - `ensureIcmpPerfRrd()` dan `ensurePortRrd()` membuat struktur DS identik dengan LibreNMS 26.x (`ICMP_PERF_DS` 5-DS dan `PORT_COUNTERS` 15-DS).
  - `fetchRange()` juga meneruskan `--daemon` ke `rrdcached` saat dikonfigurasi agar data buffer di memori `rrdcached` ikut terbaca.

---

## ADR-004: Keaslian Data via HMAC-SHA256 Hash-Chain + Concurrency Lock + Discontinuity Protocol

- **Status:** Accepted
- **Context:** Diperlukan jaminan keaslian data (*data authenticity*) agar data historis yang di-replay dari branch tidak bisa dipalsukan, diubah di tengah jalan, atau diacak urutannya, sekaligus tidak boleh deadlock saat retensi 14 hari terlampaui.
- **Decision:**
  - Transport wajib **TLS 1.3**, autentikasi per-proxy **Bearer Token** (disimpan hash `SHA-256`, mendukung rotasi dengan grace window `previous_token_hash` / `token_grace_until`), dan `signing_secret` dienkripsi at-rest via Laravel `encrypted` cast (`APP_KEY`).
  - Setiap batch ditautkan ke `prev_hash` → `chain_hash` dan ditandatangani `HMAC-SHA256`.
  - Endpoint `/ingest` membungkus verifikasi + pembaruan `last_acked_seq` dalam `DB::transaction()` dengan `lockForUpdate()` untuk menghilangkan race condition antar retry konkuren.
  - Skenario pruning retensi (`>14 hari`) dan penggantian hardware ditangani secara eksplisit dan teraudit lewat **Discontinuity Checkpoint & `chain_generation`** (lihat `docs/API_CONTRACT.md` Bagian 5) agar tidak terjadi `409` deadlock permanen.

---

## ADR-005: Overlapping Private IP & Strict Branch Tenant Isolation

- **Status:** Accepted
- **Context:** Banyak cabang memakai segmen IP privat identik (mis. `192.168.1.1` untuk gateway di cabang Surabaya dan Bandung). Di saat yang sama, satu branch proxy yang terkompromi tidak boleh bisa menulis RRD milik branch lain.
- **Decision:**
  - Setiap device diberi `logical_hostname` unik global di LibreNMS (mis. `br-sby-rtr01`, `br-bdg-rtr01`), sedangkan `target_ip` disimpan di `proxy_device_maps` dengan constraint `UNIQUE(proxy_node_id, target_ip)`.
  - Pada `/ingest`, `ProxyApiController::applyTelemetrySamples()` memuat daftar `logical_hostname` aktif milik `proxy_node_id` pengirim dan mengabaikan setiap sampel untuk host di luar daftar tersebut (anti cross-branch BOLA/IDOR).

---

## ADR-006: LibreNMS 26.x v2 Plugin Hook Contracts & `daily.sh` Persistence

- **Status:** Accepted (Verified against `librenms/librenms:26.11.0`)
- **Context:** Inspeksi langsung terhadap `app/Plugins/PluginManager.php`, `app/Plugins/Hooks/*`, `PluginSettingsController.php`, dan `resources/views/layouts/menu.blade.php` pada LibreNMS 26.11.0 memverifikasi kontrak hook yang ketat:
  - `MenuEntryHook::handle()` → `[viewName, data]`, dan view **tanpa** tag `<li>` luar (karena `layouts/menu.blade.php` sudah membungkus `<li>@include(...)</li>`).
  - `DeviceOverviewHook::handle()` → wajib mengembalikan instance `\Illuminate\Contracts\View\View` (dirender via `{{ $pluginView }}`).
  - `SettingsHook::handle()` → wajib mengembalikan array asosiatif `['content_view' => 'librenms-proxy::settings', ...]` (digabung di `PluginSettingsController`).
  - Route UI Control Plane (`/plugins/librenms-proxy`) dilindungi middleware `['web', 'auth', 'can:plugin.admin']`.
- **Decision:**
  - Seluruh hook diuji otomatis via `tests/Feature/PluginHooksTest.php` terhadap kontrak LibreNMS 26.11.
  - Instalasi produksi mengikuti standar LibreNMS v2 Plugin (`daily.sh` safe): selalu sebagai user `librenms` di `/opt/librenms`, memakai `./scripts/composer_wrapper.php config --global repositories.librenms-proxy vcs ...` dan `./lnms plugin:add badrush/librenms-proxy '^1.0'` agar bertahan 100% dari `daily.sh`.

---

## ADR-007: Outbound Reverse SNMP Relay untuk Native Auto-Discovery (Fase 2)

- **Status:** Proposed (Scheduled for Fase 2)
- **Context:** Menulis ulang seluruh 400+ modul discovery OS LibreNMS ke Go pada Fase 1 tidak efisien dan rawan tertinggal dari upstream.
- **Decision:**
  - Fase 1 menyediakan *Fast Probe* OS/Hardware/Serial (`sysDescr`, `sysObjectID`, `ENTITY-MIB`, MikroTik OID) dan polling metrik inti (ICMP, IF-MIB 64-bit, CPU/RAM/Uptime, Sensors).
  - Fase 2 menambahkan *Outbound Reverse SNMP Relay* (`/api/proxy/v1/discovery/poll`) agar admin dapat memicu `./lnms device:discover` native dari Central terhadap perangkat di balik NAT/overlapping IP, lalu `ManifestCompiler` otomatis mengekspor hasil tabel `ports`, `sensors`, `processors`, dan `mempools` ke manifest branch.
