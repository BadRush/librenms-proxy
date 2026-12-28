# LibreNMS Proxy — Store-and-Forward HA Edge Proxy Plugin & Agent

[![CI](https://github.com/BadRush/librenms-proxy/actions/workflows/ci.yml/badge.svg)](https://github.com/BadRush/librenms-proxy/actions/workflows/ci.yml)
[![GitHub Release](https://img.shields.io/github/v/release/BadRush/librenms-proxy?label=Release)](https://github.com/BadRush/librenms-proxy/releases)
[![Packagist Version](https://img.shields.io/packagist/v/badrush/librenms-proxy?label=Packagist)](https://packagist.org/packages/badrush/librenms-proxy)
[![Commits Since Release](https://img.shields.io/github/commits-since/BadRush/librenms-proxy/latest)](https://github.com/BadRush/librenms-proxy/commits/main)
[![Packagist Downloads](https://img.shields.io/packagist/dt/badrush/librenms-proxy?label=Downloads)](https://packagist.org/packages/badrush/librenms-proxy)
[![Last Commit](https://img.shields.io/github/last-commit/BadRush/librenms-proxy)](https://github.com/BadRush/librenms-proxy/commits/main)

[![Composer Deps](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/BadRush/librenms-proxy/badges/composer-deps.json)](https://github.com/BadRush/librenms-proxy/actions/workflows/deps.yml)
[![Go Deps](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/BadRush/librenms-proxy/badges/go-deps.json)](https://github.com/BadRush/librenms-proxy/actions/workflows/deps.yml)
[![Security Audit](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/BadRush/librenms-proxy/badges/security-audit.json)](https://github.com/BadRush/librenms-proxy/actions/workflows/deps.yml)
[![PHP Version](https://img.shields.io/packagist/php-v/badrush/librenms-proxy?logo=php&logoColor=white&color=777BB4)](https://packagist.org/packages/badrush/librenms-proxy)
[![Go Version](https://img.shields.io/github/go-mod/go-version/BadRush/librenms-proxy?filename=agent%2Fgo.mod&logo=go&logoColor=white&color=00ADD8)](./agent/go.mod)
[![LibreNMS](https://img.shields.io/badge/LibreNMS-26.x%2B%20Plugin%20v2-38bdf8)](https://docs.librenms.org/Extensions/Plugin-System/)
[![License: MIT](https://img.shields.io/badge/License-MIT-22c55e.svg)](./LICENSE)

**LibreNMS Proxy** (`badrush/librenms-proxy`) is a native **LibreNMS Plugin v2** Composer package paired with a lightweight **Go edge agent** (`librenms-proxy-agent`) for **multi-site ISP POPs and remote branch networks**.

It brings Zabbix Proxy-style **offline store-and-forward buffering**, **outbound-only reverse SNMP discovery**, **central fleet auto-update**, and **zero-gap chronological native RRD replay** directly into **LibreNMS Central** — managed 100% from the LibreNMS Web UI while keeping branch probes ultra-lightweight (`~25–50 MB RAM`, single static Go binary + Pure-Go SQLite WAL, zero MariaDB/PHP/Redis on branch sites).

---

## Preview

### Fleet Overview — Dark Theme (`Branch Status` • `WAN-Down Alert Suppression`)

![Fleet Overview — Dark Theme](./docs/images/preview-overview-dark.png)

| Fleet Auto-Update Control Plane — Dark Theme | Events & Per-Branch Sync Status — Light Theme |
| :---: | :---: |
| ![Agent Auto-Update Control Plane — Dark Theme](./docs/images/preview-autoupdate-dark.png) | ![Events & Per-Branch Sync Status — Light Theme](./docs/images/preview-events-light.png) |

---

## Why `librenms-proxy`?

Native LibreNMS Distributed Pollers require persistent real-time TCP connections to central MariaDB (`3306`), Redis (`6379`), and RRDCached (`42217`). When a branch WAN link drops, polling stops and central `.rrd` graphs suffer `NaN` gaps.

`librenms-proxy` solves this cleanly without touching LibreNMS core files:
- **Zero-Gap Native RRD Replay:** Edge agents write every poll cycle to a crash-safe local **SQLite WAL FIFO ring buffer** (default 14 days / 1–2 GB) and drain strictly in chronological order (`ORDER BY seq ASC`) upon WAN recovery — writing directly to native multi-tier 12-RRA LibreNMS RRD files (`icmp-perf.rrd`, 15-DS `port-id*.rrd`, `uptime.rrd`, `processor-*.rrd`, `mempool-*.rrd`, `sensor-*.rrd`, `bgp-*.rrd`).
- **Outbound-Only HTTPS/TLS 1.3 & Overlapping Private IP Safe:** Branches only need outbound TCP `443` to Central (works behind NAT/CGNAT/firewalls without inbound port forwarding or VPN mesh) and safely monitor overlapping RFC1918 subnets (`192.168.1.1` across multiple sites).
- **Zero-Touch Fleet Updates:** Upgrade the plugin on LibreNMS Central and safely roll out matching Go binaries across Linux VM (`systemd`) and hardened `read_only` Docker branches with SHA-256 verification, staggered jitter, and 60-second automatic rollback.
- **100% Upgrade-Safe (`daily.sh` Safe):** Packaged as a standard LibreNMS v2 Plugin (`badrush/librenms-proxy`) installed via `./lnms plugin:add`.

---

## Key Features

### Central Control Plane (`badrush/librenms-proxy` — PHP 8.4+ / Laravel 12–13)
- **Fleet Auto-Update Control Plane (`v0.9.0`):**
  - Manage edge agent upgrades centrally from **Proxies → Settings → Agent Auto-Update** with four modes: **`Off (Manual)`**, **`Test Group Only (Canary)`**, **`Auto — Follow LibreNMS Plugin`** (auto-detects installed SemVer via Composer), and **`Pin Specific Version`**.
  - Per-branch inline policy selector (**`Test First (Canary)`** / **`Auto`** / **`Off (Manual)`**) in the Proxies tab, instant **Pause Updates** kill-switch, and audit telemetry recorded in both `proxy_offline_events` and native LibreNMS `eventlog`.
- **1 Proxy = 1 Isolated Poller Group:**
  - Assign devices directly from native **`Devices → Add Device`** (Poller Group dropdown; default `0` remains Master) or onboard overlapping-IP devices via the **Proxies** topbar UI.
  - Uses DB-native `FROM_UNIXTIME` `last_polled` timestamps and app timezone alignment so proxied devices never trigger false 15-minute unpolled notifications.
- **Native 500+ Vendor YAML Discovery Compiler (`v0.6.0`–`v0.8.1`):**
  - Reads LibreNMS Master's native `resources/definitions/os_detection/*.yaml` and `os_discovery/*.yaml` read-only (`daily.sh` safe) to compile bounded SNMP walk plans automatically — including `skip_values`, clean vendor sensor descriptions, deduplication, and stale-sensor pruning with zero vendor hardcoding in the Go agent.
- **ISP & Core Telemetry:**
  - ICMP latency/loss (`icmp-perf.rrd`), 64-bit `IF-MIB` interfaces & port rates (`port-id*.rrd`), CPU, Memory, Uptime, and Health Sensors (`sensor_prev` delta tracking).
  - **Optical SFP/DOM (`dBm`)** with automatic `uW`/`mW` to `dBm` conversion.
  - **BGP4-MIB Monitoring** (`bgpPeers` table + native 5-DS `bgp-*.rrd` + offline session transition events).
  - **Tenant-Isolated LLDP/CDP Topology** (`links` table for native LibreNMS network maps).
- **Proxy-Aware Alert Suppression & One-Click Alert Rules:**
  - Automatically opens/closes UTC-aligned native LibreNMS `alert_schedule` maintenance windows during branch WAN outages to prevent alert storms, plus 1-click installer for recommended native alert rules (`Proxy WAN Unreachable`, `Proxy Ingest Batch Failed`).
- **Auto-Sync Native SNMP Credentials (LibreNMS 26.11+):**
  - Reads encrypted `device_polling_methods` & `secrets` (`SNMPv2c` & `SNMPv3`) with encrypted at-rest per-device overrides (`EncryptedSnmpProfileCast`).
- **Fleet Onboarding & Ecosystem Integration (`v0.7.0`–`v0.8.0`):**
  - Bulk **CSV Device Import** (with dry-run preview) and **Outbound RFC1918 Subnet Discovery Scan** (strictly bounded to private RFC1918 CIDRs, max `/24`, anti-SSRF).
  - Full RRD & port-rate parity plus integration endpoints for **`librenms-grapher`** and **`weathermap-v2`**.
- **Theme-Harmonized UI & Low-Noise Storage (`v0.9.1`):**
  - Harmonized for both **LibreNMS Dark & Light themes** with clean topbar navigation, compact per-branch **Sync Status** (24h cycle summary instead of noisy per-batch tables), conditional failure table, and configurable chunked DB pruning (default 7-day batch retention via `librenms-proxy:prune-history`).

### Edge Proxy Agent (`librenms-proxy-agent` — Go 1.24 Static Binary)
- **Single Static Binary (`CGO_ENABLED=0`):**
  - Native builds for `linux/amd64` and `linux/arm64` (`< 25 MB` binary, `~25–50 MB RAM`, multi-arch Docker image on GHCR `ghcr.io/badrush/librenms-proxy-agent`).
  - LXC/container-safe unprivileged ICMP via `net.ipv4.ping_group_range` and fast initial startup poll.
- **Safe Self-Update with 60s Watchdog & Docker Built-In Volume Launcher (`v0.9.0`):**
  - Verifies release `SHA256SUMS` + binary `--version` self-test, applies random 0–3 min staggered rollout jitter, performs atomic binary swap, and automatically rolls back to `.prev` on crash loops or if no healthy heartbeat arrives within **60 seconds** — leaving the SQLite WAL buffer untouched.
  - Docker container runs hardened as non-root (`uid=10001`), `read_only: true`, `no-new-privileges:true`, and **zero `docker.sock` mount** — supporting both central self-updates and `docker compose pull` seamlessly.
- **Cryptographic Integrity & Enterprise TLS:**
  - Strict TLS 1.3 (`MinVersion: tls.VersionTLS13`), optional Private/Internal CA (`--ca-cert`) & **mTLS** (`--client-cert`, `--client-key`), zero-downtime Bearer token rotation with auto-revoke, cross-language **HMAC-SHA256 hash-chain**, NTP clock-skew guard, and signed discontinuity checkpoints.
- **Resilient Sync & Observability:**
  - Respects `429 Retry-After` with jitter, quarantines permanently corrupt batches (`422`) without deadlocking FIFO, and exposes optional local `/healthz` & Prometheus `/metrics` (`--metrics-addr`).

---

## Architecture

```mermaid
flowchart LR
    subgraph Branch["Remote Branch (Behind NAT / Overlapping IP)"]
        DEV["Routers / Switches / OLTs"]
        AG["librenms-proxy-agent\n(Go Static Binary ~30 MB RAM)"]
        WAL[("SQLite WAL\nFIFO Ring Buffer\n(14d / 1–2 GB)")]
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

## Quick Start (LibreNMS 26.x+)

### 1. Central LibreNMS Server (Packagist — `daily.sh` Safe)

> **Important:** Always run as the `librenms` user inside `/opt/librenms` using `./lnms plugin:add` / `./lnms plugin:sync` (never raw `/usr/bin/composer` or `composer require`) so the plugin persists across nightly `daily.sh` updates.

```bash
su - librenms
cd /opt/librenms

# 1. Install directly from Packagist (automatically recorded in composer.plugins.json)
./lnms plugin:add badrush/librenms-proxy '^0.9'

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

*(Alternatively, run `sudo -u librenms sh deploy/install-central-plugin.sh '^0.9'`.)*

<details>
<summary>Upgrade, Enable/Disable &amp; Uninstall</summary>

```bash
su - librenms
cd /opt/librenms

# Upgrade to the latest compatible release
./lnms plugin:sync
./lnms migrate --force
php artisan optimize:clear

# Enable or disable via CLI (also available in Overview → Plugins → Plugin Admin)
./lnms plugin:enable librenms-proxy
./lnms plugin:disable librenms-proxy

# Uninstall
./lnms plugin:remove badrush/librenms-proxy
php artisan optimize:clear
```

</details>

### 2. Branch Edge Proxy Agent (1-Paste Plug-and-Play)

1. Open LibreNMS Central → Topbar **Proxies** → **+ Add Proxy**.
2. Choose **Linux VM (`systemd`)** or **Docker** in the **Setup Proxy** panel, copy the generated snippet, and paste it on the branch host:
   - **Linux VM (`systemd`):** Writes `/etc/librenms-proxy/agent.env` (`chmod 600`), downloads the verified static binary (`amd64`/`arm64`, `SHA256SUMS` checked), and starts a hardened non-root `systemd` service (`CAP_NET_RAW` only).
   - **Docker:** Generates a self-contained `.env` (`chmod 600`) and non-root `read_only` Compose stack pulling `ghcr.io/badrush/librenms-proxy-agent:latest` (with built-in Volume Launcher for safe central auto-updates).
3. Add or assign branch devices to `Poller Group = Proxy: <Branch>` via native `Devices → Add Device` (or use **Import CSV** / **Subnet Scan** / **+ Shared IP Device** in the Proxies UI), then click **Discover All**.
4. *(Optional)* Enable fleet-wide upgrades in **Proxies → Settings → Agent Auto-Update** (`Test Group Only (Canary)` first, then `Auto — Follow LibreNMS Plugin`).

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
- [Ecosystem Integration (`librenms-grapher` & `weathermap-v2`)](./docs/ECOSYSTEM_INTEGRATION.md)
- [Architecture Decision Records (ADR)](./docs/ADR.md)
- [Operations, Deployment, & Pilot Runbook](./docs/OPERATIONS_AND_PILOT_RUNBOOK.md)
- [Security Audit, Burst Replay Load Test, & HA Failover Report](./docs/SECURITY_AND_LOADTEST_REPORT.md)
- [Production Rollout Checklist](./docs/PRODUCTION_ROLLOUT_CHECKLIST.md)
- [Feature Roadmap (`v0.5.0`–`v1.0.0`)](./docs/ROADMAP_V05_V10_BREAKDOWN.md)

---

## License

Released under the [MIT License](./LICENSE).
