# `librenms-proxy`

**Lightweight HA Store-and-Forward Proxy Plugin & Agent for LibreNMS 26.x+**  
Menghadirkan kapabilitas *offline buffering*, *outbound reverse SNMP discovery*, & *zero-gap chronological replay* setara **Zabbix Proxy** yang 100% dikontrol dari UI **LibreNMS Central**, ringan untuk **Branch Besar (VM)** maupun **Branch Mikro (`< 2 GB RAM` / ARM64 / Container)**.

## Paket Dokumen Perencanaan & Operasional
- **Blueprint Arsitektur & WBS/Timeline:** [docs/ARCHITECTURE_AND_BREAKDOWN.md](./docs/ARCHITECTURE_AND_BREAKDOWN.md)
- **API & Wire Protocol Contract (v1):** [docs/API_CONTRACT.md](./docs/API_CONTRACT.md)
- **Architecture Decision Records (ADR):** [docs/ADR.md](./docs/ADR.md)
- **Operations, Deployment, & Pilot Runbook:** [docs/OPERATIONS_AND_PILOT_RUNBOOK.md](./docs/OPERATIONS_AND_PILOT_RUNBOOK.md)

## Arsitektur Komponen
1. **Central LibreNMS v2 Plugin (`badrush/librenms-proxy` — PHP 8.4+ / Laravel 12/13):**
   - **1 Proxy = 1 Poller Group:** Tambah device langsung dari native `Devices -> Add Device` (pilih Proxy pada dropdown Poller Group; default `0` tetap Master) + shortcut khusus **Shared IP Device** di UI `Plugins -> Proxies`.
   - **Auto-Sync Kredensial SNMP LibreNMS 26.11+:** Membaca otomatis `device_polling_methods` & `secrets` terenkripsi (`SNMPv2c` & `SNMPv3`) dengan opsi override per-device.
   - **Outbound Reverse SNMP Discovery Relay:** Endpoint `/api/proxy/v1/discovery/poll` & `/result` (HMAC-SHA256 signed, anti-SSRF whitelist) untuk auto-discover `ports`, `processors`, `mempools`, `sensors`, OS/hardware/serial perangkat di balik NAT tanpa membuka port inbound.
   - Endpoint telemetry `/api/proxy/v1/heartbeat`, `/manifest`, dan `/ingest` (`Content-Encoding: gzip`, TLS 1.3, Bearer SHA-256, HMAC-SHA256 Hash-Chain, Time Drift Guard, Discontinuity Checkpoint).
   - **Chronological Native RRD Replay Engine** (kompatibel 100% dengan `icmp-perf.rrd`, `port-id*.rrd` 15-DS, `uptime.rrd`, `processor-*.rrd`, `mempool-*.rrd`, `sensor-*.rrd`).
   - **Proxy-Aware Alert Suppression** (otomatis membuka/menutup native LibreNMS `alert_schedule` + `alert_schedulables` saat WAN branch putus/pulih).
2. **Branch Proxy Agent (`agent/` — Go 1.24 Static Binary v0.3.0 + Pure-Go SQLite WAL):**
   - Single static binary (`CGO_ENABLED=0`, ~25–50 MB RAM, tanpa MariaDB/PHP/Redis di branch) untuk `linux/amd64` & `linux/arm64`.
   - Outbound-only HTTPS/TLS 1.3 (aman di belakang NAT/firewall) & mendukung **Overlapping Private IP**.
   - Bounded concurrent SNMPv2c/v3 + ICMP poller, outbound reverse SNMP discovery executor, & **SQLite WAL FIFO Ring Buffer** (default 14 hari / 2 GB) untuk zero-gap replay pasca WAN outage.

---

## Quick Start Developer & Live E2E (`Makefile` & Docker)

```bash
# 1. Jalankan seluruh verifikasi (PHPUnit + real rrdtool zero-gap + PHPStan L6 + Pint + Go vet/test + Compose)
make verify-all

# 2. Cross-compile static binary Go untuk Branch Besar (amd64) & Branch Mikro (arm64)
make build-agent

# 3. Jalankan Live E2E Stack (LibreNMS 26.11 + plugin + snmpd NAT branch simulator + live Go Proxy Agent)
make e2e-up

# 4. Simulasi WAN branch putus & pulih secara live (uji buffering SQLite WAL + zero-gap replay)
make e2e-wan-cut
make e2e-wan-restore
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
