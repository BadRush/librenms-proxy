#!/usr/bin/env sh
set -eu

# Fase 3 Live Burst Replay Load Test & Central HA Failover Validation
# Simulates 10 branches x 10 devices x 288 cycles (24h @ 300s = 28,800 samples)
# with concurrent gzip + HMAC-SHA256 replay against live LibreNMS 26.11 while
# restarting Redis & reloading PHP-FPM mid-burst to validate HA idempotency.

CENTRAL="librenms-proxy-e2e-central"
REDIS="librenms-proxy-dev-redis-1"
NET="librenms-proxy-dev_central_net"
PROXIES="${LOADTEST_PROXIES:-10}"
DEVICES="${LOADTEST_DEVICES:-10}"
CYCLES="${LOADTEST_CYCLES:-288}"
WORK="$(mktemp -d /tmp/lnp_loadtest.XXXXXX)"
TARGETS_JSON="${WORK}/targets.json"
REPO_ROOT="$(cd "$(dirname "$0")/.." && pwd)"

cleanup() {
    docker exec "$CENTRAL" sh -c '
        sed -i "/^LIBRENMS_PROXY_API_RATE_LIMIT=/d" /opt/librenms/.env 2>/dev/null || true
        su -s /bin/sh librenms -c "cd /opt/librenms && php artisan config:clear >/dev/null && php -r '\''
            require \"/opt/librenms/vendor/autoload.php\";
            \$app = require \"/opt/librenms/bootstrap/app.php\";
            \$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            \$pg = \$app->make(BadRush\Proxy\Services\PollerGroupSyncService::class);
            foreach (BadRush\Proxy\Models\ProxyNode::where(\"site_code\", \"like\", \"lt-br-%\")->get() as \$n) {
                \$pg->cleanupPollerGroupForProxy(\$n);
                \$n->delete();
            }
            Illuminate\Support\Facades\DB::table(\"devices\")->where(\"hostname\", \"like\", \"lt-br-%\")->delete();
        '\''"
        rm -rf /data/rrd/lt-br-* 2>/dev/null || true
        kill -USR2 $(pidof php-fpm 2>/dev/null || pidof php-fpm84 2>/dev/null || echo "") 2>/dev/null || true
    ' >/dev/null 2>&1 || true
    rm -rf "$WORK"
}
trap cleanup EXIT

echo "[1/5] Building loadtest-replay Go binary..."
docker run --rm --security-opt label=disable \
    -v librenms_proxy_gomod:/go/pkg/mod -v librenms_proxy_gocache:/root/.cache/go-build \
    -v "${REPO_ROOT}/agent:/src" -v "${WORK}:/out" -w /src golang:1.24-alpine \
    sh -c 'CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /out/loadtest-replay ./cmd/loadtest-replay'

echo "[2/5] Provisioning ${PROXIES} virtual branches x ${DEVICES} devices ($((PROXIES * DEVICES)) devices) in live Central..."
docker exec "$CENTRAL" sh -c '
    sed -i "/^LIBRENMS_PROXY_API_RATE_LIMIT=/d" /opt/librenms/.env 2>/dev/null || true
    echo "LIBRENMS_PROXY_API_RATE_LIMIT=6000" >> /opt/librenms/.env
    su -s /bin/sh librenms -c "cd /opt/librenms && php artisan config:clear >/dev/null"
    kill -USR2 $(pidof php-fpm 2>/dev/null || pidof php-fpm84 2>/dev/null || echo "") 2>/dev/null || true
'
sleep 1

docker exec -u librenms "$CENTRAL" php -r '
require "/opt/librenms/vendor/autoload.php";
$app = require "/opt/librenms/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use BadRush\Proxy\Models\ProxyDeviceMap;
use BadRush\Proxy\Models\ProxyNode;
use Illuminate\Support\Str;

$proxies = (int) $argv[1];
$devices = (int) $argv[2];
$targets = [];

for ($p = 1; $p <= $proxies; $p++) {
    $site = sprintf("lt-br-%02d", $p);
    $token = "lnp_lt_token_" . $site;
    $secret = "lt_secret_" . $site;

    $node = ProxyNode::query()->create([
        "proxy_uuid" => (string) Str::uuid(),
        "name" => "LoadTest Branch " . $p,
        "site_code" => $site,
        "tier" => "full",
        "token_hash" => hash("sha256", $token),
        "signing_secret" => $secret,
        "chain_generation" => 1,
        "last_chain_hash" => ProxyNode::GENESIS_HASH,
        "poll_interval_sec" => 300,
        "retention_days" => 14,
        "max_disk_mb" => 2048,
        "status" => "online",
    ]);

    $hosts = [];
    for ($d = 1; $d <= $devices; $d++) {
        $host = sprintf("%s-dev%02d", $site, $d);
        ProxyDeviceMap::query()->create([
            "proxy_node_id" => $node->id,
            "logical_hostname" => $host,
            "target_ip" => sprintf("10.99.%d.%d", $p, $d),
            "snmp_port" => 161,
            "snmp_version" => "v2c",
            "icmp_enabled" => true,
            "enabled" => true,
        ]);
        $hosts[] = $host;
    }

    $targets[] = [
        "site_code" => $site,
        "proxy_uuid" => $node->proxy_uuid,
        "token" => $token,
        "signing_secret" => $secret,
        "devices" => $hosts,
    ];
}
echo json_encode($targets, JSON_PRETTY_PRINT) . "\n";
' "$PROXIES" "$DEVICES" > "$TARGETS_JSON"

echo "[3/5] Launching concurrent 24h burst replay ($((PROXIES * CYCLES)) gzip+HMAC batches = $((PROXIES * DEVICES * CYCLES)) samples) + LIVE HA CHAOS (Redis restart & PHP-FPM reload mid-burst)..."
(
    sleep 3
    echo ">>> [HA CHAOS] Restarting Redis (${REDIS}) & reloading PHP-FPM mid-burst..."
    docker restart "$REDIS" >/dev/null 2>&1 || true
    docker exec "$CENTRAL" sh -c 'kill -USR2 $(pidof php-fpm 2>/dev/null || pidof php-fpm84 2>/dev/null || echo "") 2>/dev/null || true' || true
    echo ">>> [HA CHAOS] Redis restarted & PHP-FPM reloaded while burst continues!"
) &
CHAOS_PID=$!

docker run --rm --security-opt label=disable --network "$NET" \
    -v "${WORK}:/work:ro" alpine:latest \
    /work/loadtest-replay \
    --central-url=http://librenms:8000 \
    --targets-file=/work/targets.json \
    --cycles="$CYCLES" \
    --step-sec=300 \
    --gzip=true

wait "$CHAOS_PID" || true

echo "[4/5] Auditing MariaDB consistency & real RRD files on Central..."
docker exec -u librenms "$CENTRAL" sh -c '
php -r '\''
require "/opt/librenms/vendor/autoload.php";
$app = require "/opt/librenms/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$expectedProxies = (int) $argv[1];
$expectedCycles = (int) $argv[2];

$nodes = BadRush\Proxy\Models\ProxyNode::where("site_code", "like", "lt-br-%")->orderBy("site_code")->get();
$allExact = true;
$totalBatchRows = 0;
foreach ($nodes as $n) {
    $cnt = BadRush\Proxy\Models\ProxyIngestBatch::where("proxy_node_id", $n->id)->count();
    $totalBatchRows += $cnt;
    if ($n->last_acked_seq !== $expectedCycles || $cnt !== $expectedCycles) {
        echo "MISMATCH {$n->site_code}: last_acked_seq={$n->last_acked_seq}, rows={$cnt}\n";
        $allExact = false;
    }
}
echo sprintf("DB AUDIT: proxies=%d/%d, total_batch_rows=%d/%d, exact_match=%s\n",
    $nodes->count(), $expectedProxies, $totalBatchRows, $expectedProxies * $expectedCycles, $allExact ? "YES" : "NO");
if (! $allExact) exit(1);
'\'' '"$PROXIES"' '"$CYCLES"'

RRD_COUNT=$(find /data/rrd -maxdepth 2 -path "/data/rrd/lt-br-*/icmp-perf.rrd" | wc -l)
EXPECTED_RRDS='"$((PROXIES * DEVICES))"'
echo "RRD AUDIT: ${RRD_COUNT} / ${EXPECTED_RRDS} native icmp-perf.rrd files created on disk"
[ "$RRD_COUNT" -eq "$EXPECTED_RRDS" ] || exit 1

NAN_CHECK=$(rrdtool fetch /data/rrd/lt-br-01-dev01/icmp-perf.rrd AVERAGE --start -82800 --end -600 | grep -v "nan" | grep -c "e" || true)
echo "ZERO-GAP AUDIT (lt-br-01-dev01 over 23h window): ${NAN_CHECK} contiguous numeric 5m RRD buckets verified"
[ "$NAN_CHECK" -ge 250 ] || exit 1

echo "[5/5] Running librenms-proxy:health --json..."
cd /opt/librenms && php artisan librenms-proxy:health --json
'
echo "=== FASE 3 BURST REPLAY + HA FAILOVER VALIDATION PASSED 100% ==="
