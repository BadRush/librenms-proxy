# `librenms-proxy`

**Lightweight HA Store-and-Forward Edge Proxy Plugin & Agent for LibreNMS 26.x+**  
Menghadirkan kapabilitas *offline buffering* & *zero-gap chronological replay* setara **Zabbix Proxy** yang 100% dikontrol dari UI **LibreNMS Central**, ringan untuk **Branch Besar (VM)** maupun **Branch Mikro (`< 2 GB RAM` / ARM64 / Container)**.

## Paket Dokumen Perencanaan & Operasional
- **Blueprint Arsitektur & WBS/Timeline:** [docs/ARCHITECTURE_AND_BREAKDOWN.md](./docs/ARCHITECTURE_AND_BREAKDOWN.md)
- **API & Wire Protocol Contract (v1):** [docs/API_CONTRACT.md](./docs/API_CONTRACT.md)
- **Architecture Decision Records (ADR):** [docs/ADR.md](./docs/ADR.md)
- **Operations, Deployment, & Pilot Runbook:** [docs/OPERATIONS_AND_PILOT_RUNBOOK.md](./docs/OPERATIONS_AND_PILOT_RUNBOOK.md)

## Arsitektur Komponen
1. **Central LibreNMS v2 Plugin (`badrush/librenms-proxy` — PHP 8.4+ / Laravel 12/13):**
   - Manajemen Branch Proxy, rotasi token dengan grace window, *device assignment*, dan isolasi `poller_group` langsung dari UI LibreNMS Central (terverifikasi terhadap `librenms/librenms:26.11.0`).
   - Endpoint API `/api/proxy/v1/heartbeat`, `/manifest`, dan `/ingest`.
   - Verifikasi keaslian data (**TLS 1.3 + Bearer Token SHA-256 + Encrypted `signing_secret` + HMAC-SHA256 Hash-Chain + NTP Clock-Skew Guard + Strict Branch Tenant Isolation**).
   - **Chronological Native RRD Replay Engine** (kompatibel 100% dengan `icmp-perf.rrd` 5-DS & `port-id*.rrd` 15-DS `PortRrd::COUNTERS` via `rrdtool update --template` / `rrdcached`).
   - **Proxy-Aware Alert Suppression** (1 alert `Branch Proxy Unreachable` saat WAN putus, anti *alert storm*).
2. **Branch Edge Poller (`agent/` — Go 1.24 Static Binary + Pure-Go SQLite WAL):**
   - Single static binary (`CGO_ENABLED=0`, ~25–50 MB RAM, tanpa MariaDB/PHP/Redis di branch).
   - Outbound-only HTTPS/TLS 1.3 (aman di belakang NAT/firewall) & mendukung **Overlapping Private IP**.
   - Fase 1 Polling: ICMP (min/avg/max RTT, loss, up/down), `IF-MIB` 64-bit, CPU/RAM/Uptime, Health Sensors, dan deteksi OS/Hardware/Serial Number.
   - **SQLite WAL FIFO Ring Buffer** (default 14 hari / 2 GB) — seluruh data offline ter-replay kronologis begitu WAN pulih.

---

## Quick Start Developer (`Makefile` & Docker)

```bash
# 1. Bangun image test PHP 8.4 + rrdtool & install dependency Composer
make build-php-image
make composer-install

# 2. Jalankan seluruh verifikasi (PHPUnit + real rrdtool zero-gap + PHPStan + Pint + Go vet/test + Compose)
make verify-all

# 3. Cross-compile static binary Go untuk Branch Besar (amd64) & Branch Mikro (arm64)
make build-agent

# 4. Jalankan local dev stack LibreNMS 26.11 + MariaDB 11.4 + Redis 7 + RRDCached
make dev-up
```

Template konfigurasi & deployment produksi tersedia pada:
- Environment variables: [.env.example](./.env.example)
- Hardened `systemd` service: [deploy/systemd/librenms-proxy-agent.service](./deploy/systemd/librenms-proxy-agent.service)
- Branch Docker Compose: [deploy/docker/compose.branch.yaml](./deploy/docker/compose.branch.yaml)
- Nginx TLS 1.3 ingress snippet: [deploy/nginx/librenms-proxy-tls13.conf](./deploy/nginx/librenms-proxy-tls13.conf)

---

## Instalasi Produksi di LibreNMS 26.x+ (`daily.sh` Safe)

> **Penting:** Selalu jalankan sebagai user `librenms` di `/opt/librenms`, gunakan `./scripts/composer_wrapper.php` dan `./lnms plugin:add` (jangan pernah memakai `/usr/bin/composer` atau raw `composer require`), serta daftarkan VCS repository dengan `--global` agar tidak terhapus saat nightly `daily.sh`.

```bash
sudo su - librenms
cd /opt/librenms

# 1. Daftarkan VCS repository secara GLOBAL (aman dari daily.sh git checkout)
./scripts/composer_wrapper.php config --global repositories.librenms-proxy vcs https://github.com/BadRush/librenms-proxy

# 2. Install plugin dan pin ke semver range ^1.0 di composer.plugins.json
./lnms plugin:add badrush/librenms-proxy '^1.0'

# 3. Jalankan migrasi database & bersihkan cache Laravel
./lnms migrate --force
php artisan optimize:clear

# 4. Pastikan validasi & auto-update LibreNMS sehat
./lnms config:get update
./validate.php
```

Panduan operasional lengkap, uji pilot cabut WAN 4 jam, rotasi token, dan prosedur rollback tersedia pada [docs/OPERATIONS_AND_PILOT_RUNBOOK.md](./docs/OPERATIONS_AND_PILOT_RUNBOOK.md).
