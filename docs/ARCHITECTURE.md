# Architecture Overview: `librenms-proxy`

**Package:** `badrush/librenms-proxy` (LibreNMS v2 Plugin) + `librenms-proxy-agent` (Go Static Binary)  
**Target Platform:** LibreNMS 26.x+ (verified against `librenms/librenms:26.11.0`, PHP 8.4+, Laravel 12/13, MariaDB 11.4+, Redis 7+, RRDCached) & Edge Linux (`amd64` / `arm64`)  
**Related Docs:** [API & Wire Contract](./API_CONTRACT.md) · [ADR](./ADR.md) · [Operations & Pilot Runbook](./OPERATIONS_AND_PILOT_RUNBOOK.md) · [Security & Load Test Report](./SECURITY_AND_LOADTEST_REPORT.md)

---

## 1. Problem Statement & Motivation

**LibreNMS** excels at *SNMP auto-discovery* (500+ network OS definitions, 64-bit interface counters, optical DOM/health sensors, BGP peers, LLDP/CDP topology, and hardware/serial inventory). However, native LibreNMS **Distributed Pollers** are designed for horizontal scaling over a stable LAN — not as store-and-forward edge proxies over unreliable WAN links:
- Native pollers require **real-time connectivity** to central MariaDB (`3306`), Redis (`6379`), and RRDCached (`42217`).
- There is no local disk queue; if the WAN link drops, polling stops and central `.rrd` graphs immediately suffer `NaN` gaps.

`librenms-proxy` solves this with a **lightweight store-and-forward HA proxy architecture**:
1. **Offload polling to remote sites/branches** to reduce CPU and WAN traffic on the central LibreNMS server.
2. **Preserve data authenticity**, executing ICMP/SNMP polling directly inside the local site LAN with cryptographic integrity (`HMAC-SHA256` hash-chain) and NTP clock-skew validation.
3. **Zero-gap native RRD graphs across WAN outages**, buffering samples locally in SQLite WAL and replaying them in strict chronological order when connectivity returns.
4. **Minimal edge footprint**, running as a single static Go binary (`~25–50 MB RAM`, `CGO_ENABLED=0`) on both full branch VMs (`amd64`) and micro-branch appliances (`arm64` / `< 2 GB RAM` / containers).

---

## 2. Design Targets

| Area | Target Specification |
| :--- | :--- |
| Central control in LibreNMS UI | 100% managed via LibreNMS v2 Plugin `badrush/librenms-proxy` (`./lnms plugin:add`, `daily.sh` safe). |
| Edge resource footprint | Static Go binary + Pure-Go SQLite WAL (`< 50 MB RAM` micro-branch, `< 150 MB RAM` large branch; no MariaDB/PHP/Redis on edge). |
| Zero-gap native RRD graphs | `0` `NaN` gaps on native LibreNMS RRD graphs across WAN outages up to local buffer retention (default 14 days / 2 GB). |
| Transport & data integrity | Outbound-only HTTPS/TLS 1.3 (optional custom CA / mTLS) + per-proxy rotatable Bearer token + HMAC-SHA256 hash-chain + NTP clock-skew guard (`<= 5s`). |
| Anti-alert storm | When a branch WAN drops, Central opens a native `alert_schedule` maintenance window and fires a single proxy-unreachable alert instead of flooding alerts for every downstream device. |
| NAT & overlapping private IP | Outbound TCP `443` only (no inbound firewall ports/VPN required) with per-branch overlapping RFC1918 IP isolation. |

---

## 3. Solution Comparison

| Capability | `librenms-proxy` (v2 Plugin + Go Agent) | Native LibreNMS Distributed Poller | Zabbix Server + Zabbix Proxy | Autonomous LibreNMS + `vmagent` + Grafana |
| :--- | :--- | :--- | :--- | :--- |
| Offline Buffering (WAN Down) | **Yes (SQLite WAL FIFO, 14+ days)** | **No (`NaN` gaps)** | Yes (SQLite/MySQL) | Yes (`vmagent` disk queue) |
| Zero-Gap in Native LibreNMS RRD | **Yes (Chronological RRD Replay)** | No | N/A (Zabbix UI) | No (Grafana only) |
| Single-Pane Control in LibreNMS UI | **Yes (v2 Plugin)** | Yes | N/A | Partial (per instance) |
| Micro-Branch Footprint | **Very Light (~25–50 MB RAM)** | Heavy (PHP + LibreNMS) | Moderate (Proxy + DB) | Heavy (full) / Light (Telegraf) |
| Central Server Overhead | **Low** | Moderate–High | **High** | Low |
| Outbound-Only NAT & Overlapping IP | **Yes (Native)** | Hard (requires VPN + DB/Redis ports) | Yes | Yes |
| Ecosystem Model | **Open-source plugin & agent** | Upstream | Upstream | Multi-tool |

---

## 4. End-to-End Architecture

### 4.1 System Topology

```mermaid
flowchart LR
    subgraph BR1["Large Branch (VM / Server)"]
        DEV1["Core Router / Switch / OLT\n(Local IP: 10.10.1.x)"]
        AG1["librenms-proxy-agent\n(Go Static Binary ~40 MB RAM)\nICMP + SNMP + Discovery Relay"]
        DB1[("SQLite WAL\nFIFO Ring Buffer\n(14 Days / 2 GB)")]
        DEV1 <-->|"Local SNMP / ICMP"| AG1
        AG1 <--> DB1
    end

    subgraph BR2["Micro Branch (< 2 GB RAM / SBC / Container)"]
        DEV2["Router / Access Switch\n(Overlap IP: 192.168.1.1)"]
        AG2["librenms-proxy-agent\n(Go Static Binary ~25 MB RAM)\nARM64 / AMD64"]
        DB2[("SQLite WAL\nFIFO Ring Buffer")]
        DEV2 <-->|"Local SNMP / ICMP"| AG2
        AG2 <--> DB2
    end

    subgraph HQ["Central HQ — LibreNMS 26.x+"]
        RP["Reverse Proxy / TLS 1.3\n(HTTPS :443)"]
        PLG["LibreNMS v2 Plugin\nbadrush/librenms-proxy\n(Control Plane + Ingest API + UI)"]
        Q["Redis Queue Worker\n(Strict FIFO Outbox Replay)"]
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

### 4.2 Offline Buffering & Chronological Zero-Gap RRD Replay Flow

```mermaid
sequenceDiagram
    participant Dev as Branch Device
    participant Agent as Go Edge Proxy
    participant WAL as SQLite WAL (FIFO)
    participant API as Central Plugin API
    participant RRD as RRDCached (Native .rrd)

    Note over Agent,API: Normal Operation (WAN Online)
    Dev-->>Agent: Poll T=10:00 (ICMP, IF-MIB, CPU/RAM, Sensors, BGP)
    Agent->>WAL: INSERT seq=100, ts=10:00, chain_hash, hmac
    Agent->>API: POST /api/proxy/v1/ingest (seq=100)
    API->>RRD: rrdtool update 10:00:<values>
    API-->>Agent: 200 OK (acked_seq=100)
    Agent->>WAL: DELETE seq <= 100

    Note over Agent,API: WAN OUTAGE (10:05 to 11:55 — 2 Hours)
    API->>API: Heartbeat timeout (>180s) -> Open alert_schedule<br/>Suppress child device alerts (1 proxy alert)
    loop Every 5 minutes while WAN is down
        Dev-->>Agent: Local Poll (T=10:05 .. 11:55)
        Agent->>WAL: INSERT seq=101..123 + HMAC Hash-Chain
        Agent--xAPI: Push fails -> Exponential Backoff (safely queued on disk)
    end

    Note over Agent,API: WAN RESTORED (12:00)
    Dev-->>Agent: Local Poll T=12:00
    Agent->>WAL: INSERT seq=124 (appended to FIFO tail, NEVER skips ahead)
    Agent->>API: POST /api/proxy/v1/heartbeat (clock skew OK, queued=24)
    loop Strict FIFO Replay (seq=101 -> 124)
        Agent->>API: POST /api/proxy/v1/ingest (chronological + HMAC)
        API->>API: Verify Token + HMAC + prev_hash + seq
        API->>RRD: Ordered UPDATE 10:05, 10:10, ..., 12:00
        API-->>Agent: 200 OK (acked_seq)
        Agent->>WAL: Prune ACKed rows
    end
    Note over RRD: Result: Native LibreNMS RRD Graphs 100% Intact, ZERO NaN Gaps!
```

---

## 5. Resource Sizing & Capacity Guidelines

| Node Tier | Minimum Hardware | Target Capacity | `librenms-proxy` Footprint |
| :--- | :--- | :--- | :--- |
| **Micro Branch** | 1 vCPU, 512 MB–1 GB RAM, 4 GB Storage (Mini-PC / SBC / Container) | 5–50 devices | `~25–45 MB RAM`, SQLite buffer max `512 MB–1 GB` |
| **Large Branch** | 2 vCPU, 2–4 GB RAM, 20 GB SSD (VM / Server) | 50–500 devices | `~45–120 MB RAM`, SQLite buffer max `2–5 GB` (14+ days) |
| **Central HQ (Std)** | 4 vCPU, 8–16 GB RAM, NVMe SSD | 10–30 branches / 2,000 devices | LibreNMS 26.x + MariaDB + Redis + RRDCached |
| **Central HQ (HA)** | 2x App/Worker + MariaDB Galera/Repl + Redis Sentinel + HA RRD | 30–100+ branches / 10,000+ devices | Active-Active Ingest & Queue Workers (`LIBRENMS_PROXY_INGEST_MODE=queue`) |

---

## 6. Central Plugin Installation (`daily.sh` Safe)

```bash
sudo su - librenms
cd /opt/librenms

# 1. Install directly from Packagist via lnms (persists across nightly daily.sh)
./lnms plugin:add badrush/librenms-proxy '^0.7'

# 2. Run migrations, enable Poller Group selection, and clear Laravel cache
./lnms migrate --force
./lnms config:set distributed_poller true
./lnms config:set distributed_poller_group 0
./lnms plugin:enable librenms-proxy
php artisan optimize:clear

# 3. Validate plugin & LibreNMS health
php artisan librenms-proxy:health
./validate.php
```
