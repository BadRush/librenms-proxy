# Cross-Plugin Ecosystem Integration (`badrush/librenms-proxy` ↔ `weathermap-v2` & `librenms-grapher`)

Dokumen ini menjelaskan kontrak integrasi resmi **Hybrid 3-Layer** (*zero hard-coupling*) agar plugin saudara di ekosistem `badrush/*` — khususnya **`badrush/weathermap-v2`** dan **`badrush/librenms-grapher`** — dapat menampilkan overlay status proxy, topologi LLDP/CDP cabang, serta metrik optik SFP/DOM & BGP secara langsung tanpa ketergantungan wajib antar-package.

---

## 1. Keamanan & Autentikasi Read-Only

Seluruh endpoint ekosistem bersifat **read-only** dan **tidak pernah** membocorkan Bearer token, signing secret, maupun kredensial SNMP.

Akses endpoint `/plugins/librenms-proxy/api/ecosystem/*` dilindungi oleh [`AuthenticateEcosystemRead`](../src/Http/Middleware/AuthenticateEcosystemRead.php) dengan 2 jalur:
1. **Sesi LibreNMS Read-Only (Default):** User yang login dengan izin `global-read` atau `plugin.admin` langsung dapat mengakses endpoint dari browser/dashboard.
2. **Mode Kiosk / NOC TV (Opsional):** Set `LIBRENMS_PROXY_ECOSYSTEM_TOKEN=<random-64-hex>` pada `/opt/librenms/.env`, lalu kirimkan token melalui header:
   - `X-Ecosystem-Token: <token>`, atau
   - `Authorization: Bearer <token>`.

---

## 2. Endpoint Read-Only JSON API (`X-Proxy-Ecosystem-Version: 1`)

| Endpoint | Query Params | Kegunaan Utama |
| :--- | :--- | :--- |
| `GET /plugins/librenms-proxy/api/ecosystem/summary` | — | KPI global + ringkasan seluruh POP/branch (`proxies_offline`, `proxies_buffering`, `failed_outbox_batches`, `branches[]`) |
| `GET /plugins/librenms-proxy/api/ecosystem/branches` | `site_code` | Status badge tiap POP (`online` / `wan_down` / `buffering` / `pending` / `disabled`), `device_ids`, `queued_batches`, `offline_since` |
| `GET /plugins/librenms-proxy/api/ecosystem/devices` | `site_code`, `device_ids=1,2,3` | Overlay status per `device_id` (`badge`, `is_buffering`, `alerts_suppressed`, `optical_sensors_count`, `bgp_peers_count`) |
| `GET /plugins/librenms-proxy/api/ecosystem/devices/{deviceId}` | — | Status proxy 1 perangkat (HTTP `404` bila device dikelola Master langsung) |
| `GET /plugins/librenms-proxy/api/ecosystem/topology` | `site_code` | Daftar link LLDP/CDP hasil discovery proxy (`local_device_id`, `local_port_name`, `remote_device_id`, `remote_hostname`, `remote_port`, `proxy_badge`) |
| `GET /plugins/librenms-proxy/api/ecosystem/grapher` | `site_code`, `device_id` | Daftar sensor optik `dbm` (`rrd_file: sensor-dbm-*.rrd`) dan `bgp_peers` (`rrd_file: bgp-*.rrd`) siap pilih |

---

## 3. Contoh Integrasi `badrush/weathermap-v2`

### A. In-Process PHP (Server-Side SVG/PNG Renderer — Zero HTTP Overhead)
```php
if (app()->bound(\BadRush\Proxy\Services\ProxyEcosystemService::class)) {
    /** @var \BadRush\Proxy\Services\ProxyEcosystemService $proxyEco */
    $proxyEco = app(\BadRush\Proxy\Services\ProxyEcosystemService::class);

    // 1. Cek status WAN/Buffering untuk node device di peta
    $overlay = $proxyEco->getDeviceStatus($deviceId);
    if ($overlay !== null && $overlay['badge'] === 'wan_down') {
        // Render badge "WAN DOWN (MUTED)" di atas node POP/branch
    } elseif ($overlay !== null && $overlay['badge'] === 'buffering') {
        // Render badge "SYNCING ({$overlay['queued_batches']} cycles)"
    }

    // 2. Auto-suggest link di Weathermap Editor dari LLDP/CDP hasil discovery proxy
    $suggestedLinks = $proxyEco->getTopologyLinks($siteCode);
}
```

### B. Live SVG / Kiosk Viewer (JavaScript)
```js
const resp = await fetch('/plugins/librenms-proxy/api/ecosystem/devices?device_ids=10,11,12', {
  headers: kioskToken ? { 'X-Ecosystem-Token': kioskToken } : {},
});
const { devices } = await resp.json();
// Warnai badge node berdasarkan `d.badge` ('online' | 'buffering' | 'wan_down')
```

---

## 4. Contoh Integrasi `badrush/librenms-grapher` (NOC TV & Graph Builder)

```php
if (app()->bound('librenms-proxy.ecosystem')) {
    $proxyEco = app('librenms-proxy.ecosystem');

    // 1. Grouping board NOC TV per POP / site_code + indikator freshness replay
    $branches = $proxyEco->getBranches();

    // 2. Quick-add optical SFP dBm & BGP peer graphs untuk 1 cabang
    $metrics = $proxyEco->getGrapherMetrics(siteCode: 'pop-sby');
    // $metrics['optical_sensors'] -> sensor-dbm-*.rrd
    // $metrics['bgp_peers']       -> bgp-*.rrd
}
```

---

## 5. Laravel Domain Events (Real-Time Hooks)

Plugin lain dapat memasang event listener Laravel standar tanpa menyentuh kode `librenms-proxy`:
- `\BadRush\Proxy\Events\ProxyWentOffline` (`proxyNodeId`, `siteCode`, `name`, `occurredAt`, `alertScheduleId`, `affectedDeviceIds`)
- `\BadRush\Proxy\Events\ProxyRecovered` (`proxyNodeId`, `siteCode`, `name`, `downtimeSeconds`, `queuedBatches`, `recoveredAt`)
- `\BadRush\Proxy\Events\ProxyBatchSynced` (`proxyNodeId`, `siteCode`, `seq`, `appliedRrdUpdates`, `appliedEvents`, `syncedAt`)
