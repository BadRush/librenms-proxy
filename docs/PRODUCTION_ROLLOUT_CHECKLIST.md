# Production Rollout Checklist (`librenms-proxy` `v0.4.0` / Fase 4)

Dokumen ini memandu rollout produksi bertahap (`25% → 50% → 100%` branch) setelah seluruh gerbang teknis **Fase 0 – Fase 3** dan publikasi rilis **Packagist (`badrush/librenms-proxy`)**, **GitHub Releases (`v0.4.0`)**, serta **GHCR (`ghcr.io/badrush/librenms-proxy-agent:latest`)** lulus verifikasi nyata.

---

## 1. Pre-Flight Production Readiness Gate

- [x] **Packagist Published & Verified:** `badrush/librenms-proxy` (`^0.4`) terverifikasi terpasang bersih lewat `./lnms plugin:add badrush/librenms-proxy '^0.4'` di `librenms/librenms:26.11.0`.
- [x] **GitHub Releases Verified:** Binary statis `linux/amd64` + `linux/arm64` + `SHA256SUMS` terbit di `v0.4.0` dan terverifikasi lewat `deploy/install-proxy.sh`.
- [x] **GHCR Public Image Verified:** `ghcr.io/badrush/librenms-proxy-agent:latest` & `:0.4.0` bisa di-pull publik tanpa auth dan berjalan non-root `uid=10001(proxyagent)`.
- [x] **Security & Load Test Gate Passed:** `28.800` sampel (10 branch × 100 device × 24h) replay dalam `44.43s` (`0 errors`, `0 NaN` gap) di tengah restart Redis & reload PHP-FPM ([SECURITY_AND_LOADTEST_REPORT.md](./SECURITY_AND_LOADTEST_REPORT.md)).
- [x] **Pre-v0.4.1 Code Audit Hardening Blockers (Seluruh 6/6 item audit kritis, tinggi, & skalabilitas selesai dan terverifikasi; lihat Bagian 1.1)**
- [ ] **Central Server Prerequisites:**
  - [ ] Backup MariaDB LibreNMS Central sebelum instalasi.
  - [ ] Nginx TLS 1.3 ingress aktif untuk `/api/proxy/v1/` ([deploy/nginx/librenms-proxy-tls13.conf](../deploy/nginx/librenms-proxy-tls13.conf)).
  - [ ] Redis queue worker aktif jika memakai `LIBRENMS_PROXY_INGEST_MODE=queue` untuk skala multi-branch besar.
  - [ ] Chrony / NTP sinkron (`offset < 1s`) di Central dan seluruh VPS branch.

### 1.1 Catatan Audit Produksi (2026-12-26 – 2026-12-27 — Selesai di `v0.4.1`)

Seluruh temuan audit produksi & skalabilitas sudah diselesaikan dan terverifikasi untuk **`v0.4.1`** (siap naik ke `v1.0.0` pasca pilot lapangan):

- [x] **[KRITIS] Fix crash HTTP 500 saat *Re-sync* (`resetChain`):**
  - Migrasi `2026_01_04_000001_add_chain_generation_to_proxy_ingest_batches_table.php` (`chain_generation` + unique index `['proxy_node_id', 'chain_generation', 'seq']`), update `ProxyIngestBatch` & `ProxyApiController::ingest()`, plus regression test di `ProxyApiTest`.
- [x] **[KRITIS] Perluas RRA RRD dari 7 hari ke standar multi-tier LibreNMS:**
  - Seluruh `ensure*Rrd()` di `src/Services/RrdReplayService.php` memakai RRA multi-tier native LibreNMS (5m/7h, 30m/30h, 2j/120h, 1h/4th untuk `AVERAGE`/`MIN`/`MAX`, menghormati `rrd_rra` native/config) dan batas atas counter port `U`, terverifikasi lewat `rrdtool info` di `RrdZeroGapReplayTest`.
- [x] **[TINGGI] Enkripsi kredensial SNMP custom di `proxy_device_maps.snmp_profile`:**
  - `src/Casts/EncryptedSnmpProfileCast.php` mengenkripsi field sensitif (`community`, `auth_pass`, `priv_pass`) dengan prefix `enc:` + Laravel `Crypt::encryptString()` dan backward-compatible membaca plaintext lama, terverifikasi di `SecurityHardeningTest`.
- [x] **[TINGGI] Hardening path traversal di `RrdReplayService::resolveRrdPath()`:**
  - Penolakan eksplisit `.` / `..` / separator path + containment check `realpath($rrdDir)` serta regex ketat `logical_hostname` di `ProxyUiController::storeSharedIpDevice()`, terverifikasi di `RrdZeroGapReplayTest` & `ProxyUiTest`.
- [x] **[MENENGAH] Strict FIFO per-proxy pada mode `LIBRENMS_PROXY_INGEST_MODE=queue`:**
  - Migrasi `2026_01_05_000001_add_fifo_queue_columns_to_proxy_ingest_batches_table.php` (Transactional Outbox `pending_payload` gzip+base64 + index `proxy_ingest_batches_fifo_idx`), `ProxyQueueDrainService`, `ApplyProxyBatchJob`, safety sweep `librenms-proxy:drain-queue`, dan diagnostik `queued_ingest_batches`/`failed_ingest_batches` di `librenms-proxy:health`, terverifikasi zero-gap di `QueueFifoAndPruningTest`.
- [x] **[MENENGAH] Scheduled DB Retention & Chunked Pruning:**
  - `HistoryPruningService` + `librenms-proxy:prune-history` (default 30h batches/discovery, 90h events, harian `02:30`, chunked `1000` baris, tidak pernah menghapus batch `queued`/`failed` maupun discovery terakhir per device), terverifikasi di `QueueFifoAndPruningTest`.
- [x] **[VERIFIKASI] Full suite `make verify-all` lulus** dan `agentVersion` diselaraskan ke `0.4.1`.

---

## 2. Instalasi di LibreNMS Central Produksi (Packagist — `daily.sh` Safe)

Jalankan sebagai user `librenms` di `/opt/librenms` (atau gunakan [`deploy/install-central-plugin.sh`](../deploy/install-central-plugin.sh)):

```bash
sudo su - librenms
cd /opt/librenms

# 1. Pasang langsung dari Packagist (otomatis tercatat di composer.plugins.json)
./lnms plugin:add badrush/librenms-proxy '^0.8'

# 2. Migrasi DB & aktifkan dropdown Poller Group pada native Devices -> Add Device
./lnms migrate --force
./lnms config:set distributed_poller true
./lnms config:set distributed_poller_group 0
./lnms config:set rrdcached unix:/run/rrdcached.sock
./lnms plugin:enable librenms-proxy
php artisan config:clear

# 3. Verifikasi kesehatan plugin & core LibreNMS
php artisan librenms-proxy:health
./validate.php
```

**Verifikasi Nightly `daily.sh` (H+1 pagi):**
- [ ] Pastikan `composer.plugins.json` masih memuat `"badrush/librenms-proxy": "^0.8"`.
- [ ] Pastikan menu Topbar **Proxies** dan `php artisan librenms-proxy:health` tetap `HEALTHY` setelah `daily.sh` selesai.

---

## 3. Rollout Bertahap per Gelombang (Wave 1 → Wave 3)

### Wave 1 — Pilot & 25% Branch (72 Jam Evaluasi)
- [ ] Daftarkan branch pilot di Topbar **Proxies → + Add Proxy**.
- [ ] Copy & paste blok **Setup Proxy** (**Linux VM (`systemd`)** atau **Docker**) ke VPS probe cabang.
- [ ] Pindahkan device branch ke `Poller Group = Proxy: <Branch>` lewat native `Devices → Edit Device` (atau tambah baru via `Devices → Add Device`).
- [ ] Klik **Discover All** dan verifikasi tabel `ports`, `processors`, `mempools`, `sensors` terisi otomatis.
- [ ] Jalankan **Uji Cabut WAN** (minimal 1–4 jam pada 1 branch pilot):
  - [ ] `alert_schedule` native terbuka otomatis (`WAN Down (Muted)`), 0 alert storm device anak.
  - [ ] Setelah WAN pulih, `Pending Sync` kembali `0` dan grafik RRD bebas `NaN`.
- [ ] Evaluasi 72 jam: RAM branch mikro `< 50 MiB`, `Time Sync = Synced`, 0 error di `Events & Sync`.

### Wave 2 — Ekspansi 50% Branch
- [ ] Aktifkan `LIBRENMS_PROXY_INGEST_MODE=queue` (dengan Laravel queue worker Redis) bila total branch `>= 10`.
- [ ] Onboard gelombang 50% branch + aktifkan scraping Prometheus (`--metrics-addr 127.0.0.1:9199`) bila tersedia stack monitoring internal.
- [ ] Catat perbandingan CPU & load average LibreNMS Central sebelum vs sesudah Wave 2.

### Wave 3 — Full Production 100% Branch
- [ ] Onboard seluruh sisa branch (termasuk branch dengan overlapping private IP via `+ Shared IP Device`).
- [ ] Uji 1× prosedur **Rotate Key** tanpa downtime pada branch produksi dan verifikasi event `token_rotation_completed`.
- [ ] Verifikasi penurunan beban CPU polling LibreNMS Central `>= 60%` dan `./validate.php` 100% hijau.

---

## 4. Rollback Darurat (Per-Branch / Full)

- **Per-Branch (< 1 menit):** Ubah `Poller Group` device cabang kembali ke `0 (Default poller group / Master)` dan hentikan `librenms-proxy-agent` di branch.
- **Full Central:** `./lnms plugin:remove badrush/librenms-proxy && php artisan optimize:clear`.

---

## 5. Post-Rollout Verification Checklist

- [ ] All branch proxies report `ONLINE`, `Time Sync = Synced`, and `Pending Sync = 0` on normal WAN operation.
- [ ] Nightly `daily.sh` completed without removing `badrush/librenms-proxy` from `composer.plugins.json`.
- [ ] `php artisan librenms-proxy:health` reports `HEALTHY` and `./validate.php` reports zero errors.
- [ ] One controlled WAN-disconnect test verified native `alert_schedule` suppression and zero-gap RRD replay upon recovery.
