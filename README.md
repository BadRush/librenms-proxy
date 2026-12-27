# `librenms-proxy`

[![CI](https://github.com/BadRush/librenms-proxy/actions/workflows/ci.yml/badge.svg)](https://github.com/BadRush/librenms-proxy/actions/workflows/ci.yml)
[![Latest Release](https://img.shields.io/github/v/release/BadRush/librenms-proxy)](https://github.com/BadRush/librenms-proxy/releases)
[![Packagist Version](https://img.shields.io/packagist/v/badrush/librenms-proxy)](https://packagist.org/packages/badrush/librenms-proxy)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](./LICENSE)

**Lightweight HA Store-and-Forward Edge Proxy Plugin & Agent for LibreNMS 26.x+**

`librenms-proxy` brings Zabbix Proxy-style **offline buffering**, **outbound-only reverse SNMP discovery**, and **zero-gap chronological native RRD replay** directly into **LibreNMS Central** — managed 100% from the LibreNMS Web UI while keeping edge branch probes ultra-lightweight (`~25–50 MB RAM`, single static Go binary + Pure-Go SQLite WAL, zero MariaDB/PHP/Redis on branch sites).

---

## Why `librenms-proxy`?

Native LibreNMS Distributed Pollers require persistent real-time TCP connections to central MariaDB (`3306`), Redis (`6379`), and RRDCached (`42217`). When a branch WAN link drops, polling stops and central `.rrd` graphs suffer `NaN` gaps.

`librenms-proxy` solves this cleanly without touching LibreNMS core files:
- **Zero-Gap Native RRD Replay:** Edge agents write every poll cycle to a crash-safe local **SQLite WAL FIFO ring buffer** (default 14 days / 2 GB) and drain strictly in chronological order (`ORDER BY seq ASC`) upon WAN recovery — writing directly to native multi-tier 12-RRA LibreNMS RRD files (`icmp-perf.rrd`, 15-DS `port-id*.rrd`, `uptime.rrd`, `processor-*.rrd`, `mempool-*.rrd`, `sensor-*.rrd`, `bgp-*.rrd`).
- **Outbound-Only HTTPS/TLS 1.3 & Overlapping Private IP Safe:** Branches only need outbound TCP `443` to Central (works behind NAT/CGNAT/firewalls without inbound port forwarding or VPN mesh) and safely monitor overlapping RFC1918 subnets (`192.168.1.1` across multiple sites).
- **100% Upgrade-Safe (`daily.sh` Safe):** Packaged as a standard LibreNMS v2 Plugin (`badrush/librenms-proxy`) installed via `./lnms plugin:add`.

---

## Key Features (`v0.7.0`)

### Central Control Plane (`badrush/librenms-proxy` — PHP 8.4+ / Laravel 12–13)
- **1 Proxy = 1 Isolated Poller Group:** Assign devices directly from native `Devices -> Add Device` (Poller Group dropdown; default `0` remains Master) or onboard overlapping-IP devices via the **Proxies** topbar UI.
- **Native 500+ Vendor YAML Discovery Compiler (`v0.6.0`):** Reads LibreNMS Master's native `resources/definitions/os_detection/*.yaml` and `os_discovery/*.yaml` read-only (`daily.sh` safe) to compile bounded SNMP walk plans automatically — zero vendor hardcoding in the Go agent.
- **ISP & Core Telemetry (`v0.6.0`):**
  - ICMP latency/loss (`icmp-perf.rrd`), 64-bit `IF-MIB` interfaces (`port-id*.rrd`), CPU, Memory, Uptime, and Health Sensors.
  - **Optical SFP/DOM (`dbm`)** with automatic `uW`/`mW` to `dBm` conversion.
  - **BGP4-MIB Monitoring** (`bgpPeers` table + native 5-DS `bgp-*.rrd` + offline session transition events).
  - **Tenant-Isolated LLDP/CDP Topology** (`links` table for native LibreNMS network maps).
- **Proxy-Aware Alert Suppression & One-Click Alert Rules (`v0.5.0`):** Automatically opens/closes native LibreNMS `alert_schedule` maintenance windows during branch WAN outages to prevent alert storms, plus 1-click installer for recommended native alert rules (`Proxy WAN Unreachable`, `Proxy Ingest Batch Failed`) and outdated-agent fleet badges.
- **Auto-Sync Native SNMP Credentials (LibreNMS 26.11+):** Reads encrypted `device_polling_methods` & `secrets` (`SNMPv2c` & `SNMPv3`) with encrypted at-rest per-device overrides (`EncryptedSnmpProfileCast`).
- **Fleet Onboarding (`v0.7.0`):** Bulk **CSV Device Import** (with dry-run preview) and **Outbound RFC1918 Subnet Discovery Scan** (strictly bounded to private RFC1918 CIDRs, max `/24`, anti-SSRF).
- **High-Scale Ingest & Maintenance (`v0.4.1`):** Transactional Outbox **Strict FIFO `queue` mode** (`LIBRENMS_PROXY_INGEST_MODE=queue`), bounded anti-gzip-bomb decompression (`413`), and daily chunked DB history pruning (`librenms-proxy:prune-history`).

### Edge Proxy Agent (`librenms-proxy-agent` — Go 1.24 Static Binary)
- **Single Static Binary (`CGO_ENABLED=0`):** Native builds for `linux/amd64` and `linux/arm64` (`< 25 MB` binary, `~25–50 MB RAM`, multi-arch Docker image on GHCR `ghcr.io/badrush/librenms-proxy-agent`).
- **Cryptographic Integrity & Enterprise TLS (`v0.5.0`):** Strict TLS 1.3 (`MinVersion: tls.VersionTLS13`), optional Private/Internal CA (`--ca-cert`) & **mTLS** (`--client-cert`, `--client-key`), zero-downtime Bearer token rotation with auto-revoke, cross-language **HMAC-SHA256 hash-chain**, NTP clock-skew guard, and signed discontinuity checkpoints.
- **Opt-In Remote Self-Update (`v0.7.0`):** Disabled by default; when enabled via `--auto-update`, verifies `SHA256SUMS` + binary `--version` self-test with atomic swap and automatic rollback while preserving the SQLite WAL buffer untouched.
- **Resilient Sync & Observability:** Respects `429 Retry-After` with jitter, quarantines permanently corrupt batches (`422`) without deadlocking FIFO, and exposes optional local `/healthz` & Prometheus `/metrics` (`--metrics-addr`).

---

## Architecture

```mermaid
flowchart LR
    subgraph Branch["Remote Branch (Behind NAT / Overlapping IP)"]
        DEV["Routers / Switches / OLTs"]
        AG["librenms-proxy-agent\n(Go Static Binary ~30 MB RAM)"]
        WAL[("SQLite WAL\nFIFO Ring Buffer\n(14d / 2 GB)")]
        DEV <-->|"Local ICMP + SNMP v2c/v3"| AG
        AG <--> WAL
    end

    subgraph Central["Central LibreNMS 26.x+"]
        TLS["Reverse Proxy (TLS 1.3 :443)"]
        PLG["badrush/librenms-proxy\n(v2 Plugin Control Plane & Ingest)"]
        DB[("MariaDB + Redis Outbox")]
        RRD[("RRDCached / Native .rrd")]
        TLS --> PLG
        PLG <--> DB
        PLG -->|"Strict Chronological Replay"| RRD
    end

    AG -->|"Outbound-Only HTTPS/TLS 1.3\nBearer + HMAC-SHA256 Chain"| TLS
```

See [docs/ARCHITECTURE.md](./docs/ARCHITECTURE.md) for detailed topology diagrams, replay sequence flows, and hardware sizing guidelines.

---

## Installation

### 1. Central LibreNMS Server (26.x+, Packagist — `daily.sh` Safe)

> **Important:** Always run as the `librenms` user inside `/opt/librenms` using `./lnms plugin:add` (never raw `/usr/bin/composer` or `composer require`) so the plugin persists across nightly `daily.sh` updates.

```bash
sudo su - librenms
cd /opt/librenms

# 1. Install directly from Packagist (automatically recorded in composer.plugins.json)
./lnms plugin:add badrush/librenms-proxy '^0.7'

# 2. Run migrations, enable native Poller Group dropdown, & clear Laravel caches
./lnms migrate --force
./lnms config:set distributed_poller true
./lnms config:set distributed_poller_group 0
./lnms plugin:enable librenms-proxy
php artisan optimize:clear

# 3. Verify plugin & LibreNMS health
php artisan librenms-proxy:health
./validate.php
```

*(Alternatively, run `sudo -u librenms sh deploy/install-central-plugin.sh '^0.7'`.)*

### 2. Branch Edge Proxy Agent (1-Paste Plug-and-Play)

1. Open LibreNMS Central → Topbar **Proxies** → **+ Add Proxy**.
2. Choose **Linux VM (`systemd`)** or **Docker** in the **Setup Proxy** panel, copy the generated snippet, and paste it on the branch host:
   - **Linux VM (`systemd`):** Writes `/etc/librenms-proxy/agent.env` (`chmod 600`), downloads the verified static binary (`amd64`/`arm64`, `SHA256SUMS` checked), and starts a hardened non-root `systemd` service (`CAP_NET_RAW` only).
   - **Docker:** Generates a self-contained `.env` (`chmod 600`) and non-root `read_only` Compose stack pulling `ghcr.io/badrush/librenms-proxy-agent:latest`.
3. Add or assign branch devices to `Poller Group = Proxy: <Branch>` via native `Devices -> Add Device` (or use **CSV Import** / **Subnet Scan** / **+ Shared IP Device** in the Proxies UI), then click **Discover All**.

---

## Operational CLI Commands

```bash
# Check proxy fleet health, clock skew, queue depth, outdated agents, & outbox status
php artisan librenms-proxy:health
php artisan librenms-proxy:health --json

# Manually drain queued FIFO outbox batches (when LIBRENMS_PROXY_INGEST_MODE=queue)
php artisan librenms-proxy:drain-queue --sync

# Preview or execute chunked retention pruning of old batches, discovery jobs, & events
php artisan librenms-proxy:prune-history --dry-run
php artisan librenms-proxy:prune-history
```

Deployment templates included in this repository:
- Central environment variables: [.env.example](./.env.example)
- Central Packagist installer: [deploy/install-central-plugin.sh](./deploy/install-central-plugin.sh)
- Branch PnP installer: [deploy/install-proxy.sh](./deploy/install-proxy.sh)
- Hardened `systemd` unit: [deploy/systemd/librenms-proxy-agent.service](./deploy/systemd/librenms-proxy-agent.service)
- Branch Docker Compose: [deploy/docker/compose.branch.yaml](./deploy/docker/compose.branch.yaml)
- Nginx TLS 1.3 ingress snippet: [deploy/nginx/librenms-proxy-tls13.conf](./deploy/nginx/librenms-proxy-tls13.conf)

---

## Developer Quick Start & Live E2E

```bash
# 1. Run full verification suite (PHPUnit + real rrdtool zero-gap + PHPStan L6 + Pint + Go vet/test + Compose)
make verify-all

# 2. Cross-compile static Go binaries for linux/amd64 and linux/arm64
make build-agent

# 3. Boot full Live E2E stack (LibreNMS 26.11 + plugin + NAT snmpd simulator + live Go agent)
make e2e-up

# 4. Simulate live branch WAN outage & chronological zero-gap replay recovery
make e2e-wan-cut
make e2e-wan-restore
```

---

## Documentation

- [Architecture & Resource Sizing](./docs/ARCHITECTURE.md)
- [API & Wire Protocol Contract (v1)](./docs/API_CONTRACT.md)
- [Architecture Decision Records (ADR)](./docs/ADR.md)
- [Operations, Deployment, & Pilot Runbook](./docs/OPERATIONS_AND_PILOT_RUNBOOK.md)
- [Security Audit, Burst Replay Load Test, & HA Failover Report](./docs/SECURITY_AND_LOADTEST_REPORT.md)
- [Production Rollout Checklist](./docs/PRODUCTION_ROLLOUT_CHECKLIST.md)
- [Feature Roadmap (`v0.5.0`–`v1.0.0`)](./docs/ROADMAP_V05_V10_BREAKDOWN.md)

---

## License

Released under the [MIT License](./LICENSE).
