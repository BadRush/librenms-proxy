#!/usr/bin/env sh
set -eu

# Live E2E Bootstrap for LibreNMS 26.11 + badrush/librenms-proxy + Go Proxy Agent
# Installs the locally mounted plugin cleanly inside the running LibreNMS container,
# enables distributed_poller (for native Devices -> Add Device Poller Group dropdown),
# creates a demo admin user, provisions a demo Branch Proxy ("Bandung Lab"), and
# writes docker/.env.e2e so the live Go agent starts polling immediately.

CONTAINER="librenms-proxy-e2e-central"
ENV_FILE="$(cd "$(dirname "$0")" && pwd)/.env.e2e"

echo "[1/5] Waiting for ${CONTAINER} to be healthy..."
i=0
while [ "$i" -lt 45 ]; do
    STATUS="$(docker inspect -f '{{.State.Health.Status}}' "$CONTAINER" 2>/dev/null || echo starting)"
    if [ "$STATUS" = "healthy" ]; then
        break
    fi
    i=$((i + 1))
    sleep 2
done
if [ "$STATUS" != "healthy" ]; then
    echo "ERROR: ${CONTAINER} did not become healthy (status=${STATUS})"
    exit 1
fi

echo "[2/5] Wiring local badrush/librenms-proxy plugin into /opt/librenms (offline-safe)..."
docker exec "$CONTAINER" sh -c '
set -eu
mkdir -p /opt/librenms/vendor/badrush
ln -sfn /opt/librenms-proxy-plugin /opt/librenms/vendor/badrush/librenms-proxy

php -r '\''
$composerFile = "/opt/librenms/composer.json";
$composer = json_decode(file_get_contents($composerFile), true);
$composer["autoload"]["psr-4"]["BadRush\\Proxy\\"] = "vendor/badrush/librenms-proxy/src/";
file_put_contents($composerFile, json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

$instFile = "/opt/librenms/vendor/composer/installed.json";
$inst = json_decode(file_get_contents($instFile), true);
$packages = $inst["packages"] ?? $inst;
$packages = array_values(array_filter($packages, fn ($p) => ($p["name"] ?? "") !== "badrush/librenms-proxy"));
$packages[] = [
    "name" => "badrush/librenms-proxy",
    "version" => "0.2.0-dev",
    "version_normalized" => "0.2.0.0-dev",
    "type" => "library",
    "install-path" => "../badrush/librenms-proxy",
    "autoload" => [
        "psr-4" => [
            "BadRush\\Proxy\\" => "src/",
        ],
    ],
    "extra" => [
        "laravel" => [
            "providers" => ["BadRush\\Proxy\\ProxyServiceProvider"],
        ],
    ],
];
if (isset($inst["packages"])) {
    $inst["packages"] = $packages;
} else {
    $inst = $packages;
}
file_put_contents($instFile, json_encode($inst, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
'\''
chown -R librenms:librenms /opt/librenms/bootstrap/cache /opt/librenms/vendor/badrush /opt/librenms/vendor/composer
'

echo "[3/5] Running composer dump-autoload, package discovery, migrations, enabling distributed_poller & plugin..."
docker exec -u librenms "$CONTAINER" sh -c '
set -eu
cd /opt/librenms
composer dump-autoload --no-scripts --no-interaction
php artisan optimize:clear
php artisan package:discover --ansi
lnms migrate --force
lnms config:set distributed_poller true
lnms config:set distributed_poller_group 0
lnms plugin:enable librenms-proxy || true
'

echo "[4/5] Ensuring demo admin login (admin / LibreProxy#2026!Demo) and demo Branch Proxy..."
docker exec -u librenms "$CONTAINER" sh -c '
cd /opt/librenms
lnms user:add admin -p "LibreProxy#2026!Demo" -r admin -e admin@librenms.local 2>/dev/null || true
sed -i "/^INSTALL=/d" /opt/librenms/.env 2>/dev/null || true
'

docker exec -u librenms "$CONTAINER" php -r '
require "/opt/librenms/vendor/autoload.php";
$app = require "/opt/librenms/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use BadRush\Proxy\Models\ProxyNode;
use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Services\PollerGroupSyncService;
use BadRush\Proxy\Services\ReverseSnmpRelayService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$pgSync = $app->make(PollerGroupSyncService::class);
$relay = $app->make(ReverseSnmpRelayService::class);
$node = ProxyNode::query()->where("site_code", "br-bdg-lab")->first();
$plainToken = "lnp_e2e_demo_token_bandung_0001";
$signingSecret = "e2e_demo_signing_secret_bandung_0001";

if ($node === null) {
    $node = ProxyNode::query()->create([
        "proxy_uuid" => (string) Str::uuid(),
        "name" => "Bandung Lab",
        "site_code" => "br-bdg-lab",
        "tier" => "micro",
        "token_hash" => hash("sha256", $plainToken),
        "signing_secret" => $signingSecret,
        "chain_generation" => 1,
        "last_chain_hash" => ProxyNode::GENESIS_HASH,
        "poll_interval_sec" => 60,
        "retention_days" => 14,
        "max_disk_mb" => 512,
        "status" => "pending",
    ]);
}
$pgId = $pgSync->ensurePollerGroupForProxy($node);

$devId = DB::table("devices")->where("hostname", "br-bdg-rtr01")->value("device_id");
if ($devId === null) {
    $devId = DB::table("devices")->insertGetId([
        "hostname" => "br-bdg-rtr01",
        "sysName" => "br-bdg-rtr01",
        "overwrite_ip" => "172.30.10.10",
        "poller_group" => $pgId ?? 0,
        "status" => 1,
        "status_reason" => "",
        "os" => "linux",
        "hardware" => "Branch Router Sim (NAT)",
    ]);
}

// Wire native LibreNMS 26.11 encrypted SNMPv2c secret (community=public)
if (Illuminate\Support\Facades\Schema::hasTable("secrets") && Illuminate\Support\Facades\Schema::hasTable("device_polling_methods")) {
    $secretId = DB::table("secrets")->where("description", "SNMP br-bdg-rtr01 (E2E)")->value("id");
    if ($secretId === null) {
        $secretId = DB::table("secrets")->insertGetId([
            "description" => "SNMP br-bdg-rtr01 (E2E)",
            "secret_type" => "snmp-community",
            "data" => Crypt::encrypt(json_encode(["community" => "public"])),
            "created_at" => now(),
            "updated_at" => now(),
        ]);
    }
    $hasMethod = DB::table("device_polling_methods")
        ->where("device_id", (int) $devId)
        ->where("method_type", "snmp")
        ->exists();
    if (! $hasMethod) {
        DB::table("device_polling_methods")->insert([
            "device_id" => (int) $devId,
            "method_type" => "snmp",
            "enabled" => 1,
            "affects_availability" => 1,
            "secret_id" => (int) $secretId,
            "settings" => json_encode(["port" => 161, "version" => "v2c"]),
            "created_at" => now(),
            "updated_at" => now(),
        ]);
    }
}

$map = ProxyDeviceMap::query()->updateOrCreate(
    ["logical_hostname" => "br-bdg-rtr01"],
    [
        "proxy_node_id" => $node->id,
        "device_id" => (int) $devId,
        "target_ip" => "172.30.10.10",
        "snmp_port" => 161,
        "snmp_version" => "v2c",
        "icmp_enabled" => true,
        "os_sn_probe_enabled" => true,
        "enabled" => true,
    ]
);

if ($map->last_discovered_at === null) {
    $relay->enqueueForDevice($map, "auto_new");
}

echo "LIBRENMS_PROXY_UUID=" . $node->proxy_uuid . "\n";
echo "LIBRENMS_PROXY_TOKEN=" . $plainToken . "\n";
echo "LIBRENMS_PROXY_SIGNING_SECRET=" . $signingSecret . "\n";
' > "$ENV_FILE"

# Reload PHP-FPM so opcache/web workers immediately pick up the new autoload & plugin routes
docker exec "$CONTAINER" sh -c 'kill -USR2 $(pidof php-fpm 2>/dev/null || pidof php-fpm84 2>/dev/null || echo "") 2>/dev/null || true'

echo "[5/5] Starting live Go Proxy Agent against isolated branch device (172.30.10.10)..."
docker compose -f "$(cd "$(dirname "$0")" && pwd)/compose.yaml" --env-file "$ENV_FILE" --profile edge up -d edge-agent

echo ""
echo "=== LIVE E2E STACK READY ==="
echo "Web UI:        http://localhost:8002"
echo "Login:         admin / LibreProxy#2026!Demo"
echo "Proxies Page:  http://localhost:8002/plugins/librenms-proxy"
echo "Add Device:    http://localhost:8002/addhost  (Poller Group dropdown includes 'Proxy: Bandung Lab (br-bdg-lab)')"
echo "Agent Logs:    docker logs -f librenms-proxy-e2e-agent"
echo "Simulate WAN:  make e2e-wan-cut  /  make e2e-wan-restore"
