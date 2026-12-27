# Operations, Deployment, & Pilot Runbook (`librenms-proxy`)

Panduan operasional standar untuk instalasi Central Plugin pada **LibreNMS 26.x+**, deployment Edge Agent pada **Branch Besar (VM)** dan **Branch Mikro (`< 2 GB RAM` / ARM64 / Container)**, rotasi token tanpa downtime, eksekusi Pilot Uji Cabut WAN, dan prosedur rollback.

---

## 1. Instalasi Central Plugin di LibreNMS 26.x+ (`daily.sh` Safe)

> **ATURAN WAJIB (Mencegah Plugin Hilang Setelah Nightly `daily.sh`):**
> 1. Selalu jalankan sebagai user `librenms` di `/opt/librenms`.
> 2. **JANGAN PERNAH** memakai `/usr/bin/composer` sistem (rusak di PHP 8.4/8.5) — selalu gunakan `./scripts/composer_wrapper.php`.
> 3. **JANGAN PERNAH** menjalankan raw `composer require` / `composer update` — selalu gunakan `./lnms plugin:add` dan `./lnms plugin:sync`.
> 4. **JANGAN PERNAH** menyimpan VCS `repositories.*` di `/opt/librenms/composer.json` lokal karena `daily.sh` menjalankan `git checkout -- composer.json composer.lock` setiap malam — selalu gunakan `--global`.

```bash
sudo su - librenms
cd /opt/librenms

# 1. Pasang langsung dari Packagist (otomatis aman dari daily.sh, tercatat di composer.plugins.json)
./lnms plugin:add badrush/librenms-proxy '^0.8'

# 2. Tambahkan konfigurasi env opsional (lihat .env.example) ke /opt/librenms/.env
#    LIBRENMS_PROXY_INGEST_MODE=queue              # rekomendasi multi-branch besar (dengan Redis worker)
#    LIBRENMS_PROXY_TOPBAR_MENU=true               # tampilkan menu Proxies di Topbar sebelah Alerts
#    LIBRENMS_PROXY_RRDCACHED=unix:/run/rrdcached.sock  # samakan dengan config rrdcached LibreNMS

# 3. Jalankan migrasi, aktifkan Poller Group native, & bersihkan cache Laravel
./lnms migrate --force
./lnms config:set distributed_poller true
./lnms config:set distributed_poller_group 0
./lnms plugin:enable librenms-proxy
php artisan config:clear

# 4. Verifikasi kesehatan plugin & LibreNMS
php artisan librenms-proxy:health
./validate.php
```

> **Tip Operasional (`rrdcached` & Scheduler):**
> - Karena `distributed_poller = true` diaktifkan, `./validate.php` mewajibkan `rrdcached` aktif. Gunakan **local Unix socket** (`unix:/run/rrdcached.sock` dengan `rrdcached -s librenms -m 660 -U librenms -G librenms -B -R -l unix:/run/rrdcached.sock -b /opt/librenms/rrd/`), lalu set `./lnms config:set rrdcached unix:/run/rrdcached.sock` **dan** `LIBRENMS_PROXY_RRDCACHED=unix:/run/rrdcached.sock` di `/opt/librenms/.env` (socket lokal mendukung path absolut milik `RrdReplayService` tanpa error TCP `-B`).
> - Setelah mengubah `.env`, gunakan `php artisan config:clear` (bukan `optimize:clear`) agar cache timestamp `librenms-scheduler.timer` tidak ikut ter-reset sementara.

*(Alternatif offline/staging VCS: `./scripts/composer_wrapper.php config --global repositories.librenms-proxy vcs https://github.com/BadRush/librenms-proxy`.)*

### Isolasi `poller_group` Khusus Proxy (Wajib)
1. Buka LibreNMS UI → **Settings → Poller → Poller Groups**, buat grup bernama **`Edge Proxy Managed`** (catat ID-nya, cocokkan dengan `LIBRENMS_PROXY_POLLER_GROUP`, default `99`).
2. Pastikan **tidak ada** service `librenms-service.py` / `poller-wrapper.py` native yang dikonfigurasi mem-poll `poller_group` tersebut.
3. Aktifkan konfigurasi Nginx TLS 1.3 dari [deploy/nginx/librenms-proxy-tls13.conf](../deploy/nginx/librenms-proxy-tls13.conf) untuk endpoint `/api/proxy/v1/`.

### Upgrade Manual & Auto-Update Malam (`daily.sh`)
```bash
sudo su - librenms
cd /opt/librenms
./lnms plugin:sync
./lnms migrate --force
php artisan optimize:clear
```

---

## 2. Deployment Branch Edge Proxy Agent

### Prasyarat Wajib di Setiap Branch
- **Sinkronisasi Waktu (NTP/Chrony):** Pastikan `chronyc tracking` atau `timedatectl status` menunjukkan `System clock synchronized: yes` dan offset `< 1s` (NTP Clock-Skew Guard akan memberi warning di `> 5s` dan menolak ingest di `> 60s`).
- **Konektivitas:** Cukup akses **outbound HTTPS TCP `443`** ke URL LibreNMS Central + akses lokal LAN ICMP & SNMP UDP `161` ke perangkat branch. Tidak perlu port masuk (*inbound*) atau port forwarding.

### Opsi A — Bare-Metal / VM Linux (`systemd`, Plug-and-Play 1-Paste dari UI)

Buka **Plugins → Proxies → + Add Proxy**, lalu klik **Copy Script** pada tab **Linux VM (systemd)** dan paste langsung ke terminal VPS cabang. Script otomatis:
1. Menulis `/etc/librenms-proxy/agent.env` (`chmod 600`, tanpa secret di argumen CLI `ps aux`).
2. Menjalankan `curl -fsSL https://<central>/api/proxy/v1/install.sh | sudo sh` yang otomatis mendeteksi `amd64`/`arm64`, mengunduh binary (Central mirror → GitHub Releases) + verifikasi `SHA256SUMS`, membuat user non-root `librenms-proxy`, memasang unit `systemd` hardened, dan menyalakan service.
3. **Idempotent Upgrade:** Jalankan ulang `curl -fsSL https://<central>/api/proxy/v1/install.sh | sudo sh` untuk upgrade binary & restart service tanpa menghapus buffer SQLite WAL (`/var/lib/librenms-proxy/buffer.db`).

### Opsi B — Docker Container (Self-Contained 1-Paste dari UI)

Pilih tab **Docker** pada panel **Setup Proxy** setelah klik **+ Add Proxy**, lalu klik **Copy Script** dan paste langsung ke terminal VPS cabang (tidak perlu clone repo; otomatis membuat `.env` `chmod 600`, `compose.yaml` non-root `read_only`, dan menjalankan `docker compose up -d`).

---

## 3. Protokol Uji Pilot Lapangan (Branch Besar & Branch Mikro)

Sebelum masuk produksi penuh, jalankan checklist pilot ini pada **1 Branch Besar** dan **1 Branch Mikro**:

| No | Skenario Uji | Prosedur | Kriteria Lulus (Pass Criteria) |
| :--- | :--- | :--- | :--- |
| **P-01** | **Baseline Footprint** | Pantau `ps -o rss,vsz,comm -p $(pidof librenms-proxy-agent)` / `docker stats` selama 24 jam. | Branch Mikro RSS `< 50 MB`; Branch Besar RSS `< 150 MB`. |
| **P-02** | **Overlapping Private IP** | Tugaskan 2 device dari 2 branch berbeda yang sama-sama ber-IP lokal `192.168.1.1` dengan `logical_hostname` berbeda (`br-sby-rtr01`, `br-bdg-rtr01`). | Keduanya muncul terpisah dan akurat di Central tanpa konflik RRD/inventory. |
| **P-03** | **Uji Cabut Link WAN (4 Jam)** | Blokir outbound TCP `443` dari Edge Proxy ke Central selama 4 jam (48 siklus @ 300s). Biarkan jaringan LAN branch tetap aktif. | 1) Setelah `> 180s`, Central memicu **tepat 1 alert `proxy_unreachable`** (0 alert storm perangkat anak). 2) `queued_batches` di SQLite naik stabil ke `48`. |
| **P-04** | **Zero-Gap Replay Setelah WAN Pulih** | Buka kembali blokir outbound TCP `443`. Tunggu drain selesai. | 1) Status proxy kembali `ONLINE`, `queued_batches` turun ke `0`. 2) `rrdtool fetch` & UI grafik LibreNMS menunjukkan **0 nilai `NaN`** sepanjang jendela 4 jam outage. |
| **P-05** | **Restart / Power Cycle Saat Offline** | Saat WAN sedang terputus dan antrean berisi `>= 10` batch, restart service/reboot Mini-PC branch. | Seluruh batch sebelum reboot bertahan utuh di SQLite WAL dan ter-replay saat WAN pulih. |
| **P-06** | **NTP Skew Guard** | Geser jam agent simulasi `+15s` lalu `+120s`. | `+15s` mencatat `clock_skew_warning`; `+120s` menolak `/ingest` (`422`) tanpa membuang antrean SQLite. |
| **P-07** | **Akurasi vs Poller Referensi** | Bandingkan rata-rata traffic port 64-bit, RTT ICMP, CPU, RAM, & OS/SN terhadap poller referensi selama 24 jam. | Selisih akurasi `< 0.1%` (`>= 99.9%` akurat). |

---

## 4. Prosedur Operasional Harian & Incident Response

### 4.1 Rotasi Key Tanpa Downtime (`Rotate Key`)
1. Buka Topbar LibreNMS Central → **Proxies** → tab **Proxies** → klik **Rotate Key** (grace window default 24 jam).
2. Salin key baru (ditampilkan sekali).
3. Update `LIBRENMS_PROXY_TOKEN` di `/etc/librenms-proxy/agent.env` (atau `.env` Docker) pada branch, lalu `systemctl restart librenms-proxy-agent`.
4. Begitu agent berhasil check-in pertama kali dengan key baru, Central **otomatis mencabut key lama** dan mencatat audit event `token_rotation_completed`.

### 4.2 Health Check Central & Observability Agent (Prometheus)
- **Central Diagnostics & Maintenance CLI:**
  ```bash
  sudo -u librenms php /opt/librenms/artisan librenms-proxy:health
  sudo -u librenms php /opt/librenms/artisan librenms-proxy:health --json
  sudo -u librenms php /opt/librenms/artisan librenms-proxy:drain-queue --sync
  sudo -u librenms php /opt/librenms/artisan librenms-proxy:prune-history --dry-run
  ```
- **Agent Local Metrics & Health (Opsional):** Tambahkan `LIBRENMS_PROXY_METRICS_ADDR=127.0.0.1:9199` pada `agent.env` (atau `--metrics-addr 127.0.0.1:9199`) untuk mengaktifkan `GET /healthz` (JSON) dan `GET /metrics` (Prometheus exposition format: `librenms_proxy_queued_batches`, `librenms_proxy_quarantined_batches`, `librenms_proxy_sqlite_bytes`, `librenms_proxy_synced_cycles_total`, `librenms_proxy_rate_limited_total`, `librenms_proxy_wan_errors_total`).

### 4.3 Playbook Troubleshooting NOC

| Gejala | Penyebab Umum | Langkah Penanganan |
| :--- | :--- | :--- |
| Badge merah **WAN Down (Muted)** | Heartbeat branch terputus `> heartbeat_timeout_seconds`. | Cek link ISP/WAN cabang. Alert device anak otomatis di-mute via native `alert_schedule` (1 alert saja). Begitu WAN pulih, agent otomatis replay FIFO & menutup maintenance window. |
| `Time Drift` (`422 clock_skew_exceeded`) | NTP/Chrony di branch tidak sinkron (`> 60s`). | Jalankan `chronyc makestep` & periksa server NTP lokal branch; ingest otomatis lanjut begitu drift `<= 60s`. |
| `401 invalid_signature` | `signing_secret` di agent tidak cocok dengan Central, atau `APP_KEY` Central berubah. | Verifikasi `LIBRENMS_PROXY_SIGNING_SECRET` di branch; jangan mengubah `APP_KEY` Central tanpa re-encrypt `proxy_nodes`. |
| `409 out_of_order` / ganti hardware VPS | Buffer lokal terhapus atau pindah ke VPS baru. | Klik **Re-sync** pada tab **Proxies** (`chain_generation++`, `last_acked_seq=0`). Agent otomatis mendeteksi generasi baru saat check-in berikutnya. |
| `429 rate_limited` saat burst recovery | Banyak batch offline di-replay bersamaan melebihi `LIBRENMS_PROXY_API_RATE_LIMIT`. | Agent v0.4.0 otomatis menghormati header `Retry-After` + jitter. Untuk cabang sangat besar, naikkan `LIBRENMS_PROXY_API_RATE_LIMIT` dan aktifkan `LIBRENMS_PROXY_INGEST_MODE=queue`. |
| `422` / `413` payload korup atau terlalu besar | Batch melebihi batas `LIBRENMS_PROXY_MAX_INGEST_BYTES` (`8 MiB`) atau payload rusak. | Agent v0.4.0 otomatis memindahkan batch tersebut ke tabel SQLite `quarantine_batches` dan melanjutkan `seq` berikutnya via signed discontinuity checkpoint agar antrean tidak macet. |
| Grafik RRD masih `NaN` setelah replay | Poller native LibreNMS ternyata ikut mem-poll `poller_group` milik Proxy. | Pastikan setiap `Proxy: <Branch>` memiliki `poller_group_id` terisolasi yang tidak di-poll oleh worker native. |
| `ping` gagal (`Operation not permitted`) | Container non-root (`uid=10001`) dengan `no-new-privileges:true` memblokir file capability `/bin/ping`, atau unit systemd tidak memiliki `CAP_NET_RAW`. | Pada Docker Compose, pastikan `cap_add: [NET_RAW]` **dan** `sysctls: { net.ipv4.ping_group_range: "0 65534" }` terpasang (aman untuk VM biasa maupun unprivileged Proxmox/LXC; lepas `sysctls` jika memakai `network_mode: host`). Pada systemd, pastikan `AmbientCapabilities=CAP_NET_RAW`. |

---

## 5. Prosedur Rollback (Emergency Revert ke Polling Native)

Jika sebuah branch perlu dikembalikan ke polling native sementara:
1. Hentikan service `librenms-proxy-agent` di branch (`systemctl stop librenms-proxy-agent`).
2. Di UI LibreNMS Central, ubah `devices.poller_group` perangkat branch tersebut kembali ke `0` (default poller group) dan nonaktifkan `ProxyNode` (`status = disabled`).
3. Untuk melepas plugin sepenuhnya dari LibreNMS Central (opsional):
   ```bash
   sudo su - librenms
   cd /opt/librenms
   ./lnms plugin:remove badrush/librenms-proxy
   php artisan optimize:clear
   ```
   *(Tabel `proxy_*` dapat dibiarkan untuk arsip audit atau di-drop manual setelah backup DB.)*
