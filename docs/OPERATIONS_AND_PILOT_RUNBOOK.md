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

# 1. Daftarkan VCS repository secara GLOBAL (~/.config/composer/config.json)
./scripts/composer_wrapper.php config --global repositories.librenms-proxy vcs https://github.com/BadRush/librenms-proxy

# 2. Pasang plugin dan pin ke semver range ^1.0 di composer.plugins.json
./lnms plugin:add badrush/librenms-proxy '^1.0'

# 3. Tambahkan konfigurasi env (lihat .env.example) ke /opt/librenms/.env
#    LIBRENMS_PROXY_POLLER_GROUP=99
#    LIBRENMS_PROXY_RRD_DIR=/opt/librenms/rrd
#    LIBRENMS_PROXY_RRDCACHED=unix:/run/rrdcached.sock   # atau rrdcached:42217

# 4. Jalankan migrasi & bersihkan cache Laravel
./lnms migrate --force
php artisan optimize:clear

# 5. Verifikasi auto-update & kesehatan LibreNMS
./lnms config:get update
./validate.php
```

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

### Opsi A — Bare-Metal / VM Linux (`systemd`, Rekomendasi Branch Besar & Mini-PC)

```bash
# 1. Buat user unprivileged & direktori state
sudo useradd --system --no-create-home --shell /usr/sbin/nologin librenms-proxy
sudo mkdir -p /etc/librenms-proxy /var/lib/librenms-proxy
sudo chown librenms-proxy:librenms-proxy /var/lib/librenms-proxy

# 2. Pasang static binary (pilih amd64 atau arm64 sesuai arsitektur)
sudo install -m 0755 librenms-proxy-agent-linux-amd64 /usr/local/bin/librenms-proxy-agent

# 3. Salin env & isi kredensial dari hasil provisioning UI LibreNMS Central
sudo cp deploy/systemd/librenms-proxy-agent.env.example /etc/librenms-proxy/agent.env
sudo chmod 600 /etc/librenms-proxy/agent.env
sudo chown root:librenms-proxy /etc/librenms-proxy/agent.env
sudo nano /etc/librenms-proxy/agent.env

# 4. Pasang & aktifkan unit systemd hardened
sudo cp deploy/systemd/librenms-proxy-agent.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now librenms-proxy-agent
sudo journalctl -u librenms-proxy-agent -f
```

### Opsi B — Docker Container (Rekomendasi Branch Mikro / Edge Container Host)

```bash
cp deploy/systemd/librenms-proxy-agent.env.example .env
# Edit .env sesuai hasil provisioning Central UI
docker compose -f deploy/docker/compose.branch.yaml --env-file .env up -d
docker compose -f deploy/docker/compose.branch.yaml logs -f
```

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

### 4.1 Rotasi Bearer Token Tanpa Downtime
1. Buka UI LibreNMS Central → **Plugins → Edge Proxies** → pilih Branch Proxy → klik **Rotate Token** (grace window default 24 jam).
2. Salin token baru (ditampilkan sekali).
3. Update `LIBRENMS_PROXY_TOKEN` di `/etc/librenms-proxy/agent.env` (atau `.env` Docker) pada branch, lalu `systemctl restart librenms-proxy-agent`.
4. Verifikasi heartbeat baru masuk di dashboard Central dengan `status = online`.

### 4.2 Troubleshooting Cepat

| Gejala | Penyebab Umum | Langkah Penanganan |
| :--- | :--- | :--- |
| `422 clock_skew_exceeded` | NTP/Chrony di branch tidak sinkron (`> 60s`). | Jalankan `chronyc makestep` & periksa server NTP lokal branch; ingest akan otomatis lanjut begitu skew `<= 60s`. |
| `401 invalid_signature` | `signing_secret` di agent tidak cocok dengan Central, atau `APP_KEY` Central berubah. | Verifikasi `LIBRENMS_PROXY_SIGNING_SECRET` di branch; jangan pernah mengubah `APP_KEY` Central tanpa re-encrypt tabel `proxy_nodes`. |
| `409 out_of_order` | Buffer lokal ter-prune (`> 14 hari` offline) atau DB SQLite lokal terhapus. | Gunakan fitur **Reset Chain / Re-provision** (Fase 1) setelah memverifikasi audit event gap. |
| Grafik RRD masih `NaN` setelah replay | Poller native LibreNMS ternyata masih mem-poll device tersebut (`poller_group` salah). | Pastikan `devices.poller_group = 99` dan tidak ada worker native di grup 99. |
| `ping` gagal dengan `Operation not permitted` | Container/systemd tidak memiliki `CAP_NET_RAW`. | Pastikan `cap_add: [NET_RAW]` pada Docker atau `AmbientCapabilities=CAP_NET_RAW` pada unit systemd. |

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
