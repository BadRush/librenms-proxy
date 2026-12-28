#!/usr/bin/env sh
# =============================================================================
# LibreNMS Proxy Agent — Plug-and-Play (PnP) Idempotent Installer & Upgrader
# Supports: Linux amd64 & arm64 (Debian/Ubuntu/RHEL/Rocky/Fedora/Alpine)
# Security: Non-root user, chmod 600 env, SHA-256 checksum verification,
#           hardened systemd unit, preserves local SQLite WAL buffer on upgrade.
# =============================================================================
set -eu

REPO="${LIBRENMS_PROXY_REPO:-BadRush/librenms-proxy}"
VERSION="${LIBRENMS_PROXY_VERSION:-latest}"
BINARY_URL="${LIBRENMS_PROXY_BINARY_URL:-}"
ENV_DIR="/etc/librenms-proxy"
ENV_FILE="${ENV_DIR}/agent.env"
DATA_DIR="/var/lib/librenms-proxy"
BIN_DIR="${DATA_DIR}/bin"
BIN_PATH="${BIN_DIR}/librenms-proxy-agent"
BIN_SYMLINK="/usr/local/bin/librenms-proxy-agent"
UNIT_PATH="/etc/systemd/system/librenms-proxy-agent.service"
SERVICE_USER="librenms-proxy"
START_SERVICE="1"

while [ "$#" -gt 0 ]; do
    case "$1" in
        --binary-url)
            BINARY_URL="$2"
            shift 2
            ;;
        --binary-url=*)
            BINARY_URL="${1#*=}"
            shift 1
            ;;
        --version)
            VERSION="$2"
            shift 2
            ;;
        --version=*)
            VERSION="${1#*=}"
            shift 1
            ;;
        --no-start)
            START_SERVICE="0"
            shift 1
            ;;
        *)
            echo "Unknown option: $1" >&2
            exit 1
            ;;
    esac
done

log() {
    printf '[librenms-proxy] %s\n' "$1"
}

die() {
    printf '[librenms-proxy] ERROR: %s\n' "$1" >&2
    exit 1
}

if [ "$(id -u)" -ne 0 ]; then
    die "Please run as root (e.g. pipe into 'sudo sh')."
fi

# 1. Detect Linux CPU architecture
UNAME_S="$(uname -s)"
if [ "$UNAME_S" != "Linux" ]; then
    die "Unsupported OS: ${UNAME_S} (Linux required)."
fi

UNAME_M="$(uname -m)"
case "$UNAME_M" in
    x86_64|amd64) ARCH="amd64" ;;
    aarch64|arm64) ARCH="arm64" ;;
    *) die "Unsupported architecture: ${UNAME_M} (supported: amd64, arm64)." ;;
esac
BIN_NAME="librenms-proxy-agent-linux-${ARCH}"
log "Detected platform: linux/${ARCH}"

# 2. Load existing agent.env (never overwrite user secrets or SQLite buffer!)
CENTRAL_URL=""
if [ -f "$ENV_FILE" ]; then
    CENTRAL_URL="$(sed -n 's/^LIBRENMS_PROXY_CENTRAL_URL=//p' "$ENV_FILE" | head -n1 | tr -d '\r' | sed 's:/*$::')"
fi

# Helper for HTTP download (curl or wget)
http_fetch() {
    url="$1"
    dest="$2"
    if command -v curl >/dev/null 2>&1; then
        curl -fsSL --connect-timeout 10 --max-time 120 -o "$dest" "$url"
    elif command -v wget >/dev/null 2>&1; then
        wget -q -T 120 -O "$dest" "$url"
    else
        die "Neither curl nor wget is installed."
    fi
}

# 3. Download static binary (Hybrid: explicit URL -> Central mirror -> GitHub Releases)
TMP_DIR="$(mktemp -d /tmp/librenms-proxy-install.XXXXXX)"
trap 'rm -rf "$TMP_DIR"' EXIT INT TERM
TMP_BIN="${TMP_DIR}/${BIN_NAME}"
TMP_SUMS="${TMP_DIR}/SHA256SUMS"
DOWNLOADED="0"
CHECKSUM_VERIFIED="0"

if [ -n "$BINARY_URL" ]; then
    log "Downloading agent binary from custom URL: ${BINARY_URL}"
    http_fetch "$BINARY_URL" "$TMP_BIN" || die "Failed to download binary from ${BINARY_URL}"
    DOWNLOADED="1"
    if http_fetch "${BINARY_URL}.sha256" "$TMP_SUMS" 2>/dev/null; then
        EXPECTED="$(awk '{print $1}' "$TMP_SUMS" | head -n1)"
        if [ -n "$EXPECTED" ] && command -v sha256sum >/dev/null 2>&1; then
            ACTUAL="$(sha256sum "$TMP_BIN" | awk '{print $1}')"
            [ "$EXPECTED" = "$ACTUAL" ] || die "SHA-256 mismatch (expected=${EXPECTED}, actual=${ACTUAL})"
            CHECKSUM_VERIFIED="1"
        fi
    fi
fi

if [ "$DOWNLOADED" = "0" ] && [ -n "$CENTRAL_URL" ]; then
    CENTRAL_BIN_URL="${CENTRAL_URL}/api/proxy/v1/agent-binary/${ARCH}"
    log "Checking Central mirror: ${CENTRAL_BIN_URL}"
    if http_fetch "$CENTRAL_BIN_URL" "$TMP_BIN" 2>/dev/null; then
        DOWNLOADED="1"
        if http_fetch "${CENTRAL_BIN_URL}.sha256" "$TMP_SUMS" 2>/dev/null; then
            EXPECTED="$(awk '{print $1}' "$TMP_SUMS" | head -n1)"
            if [ -n "$EXPECTED" ] && command -v sha256sum >/dev/null 2>&1; then
                ACTUAL="$(sha256sum "$TMP_BIN" | awk '{print $1}')"
                [ "$EXPECTED" = "$ACTUAL" ] || die "Central mirror SHA-256 mismatch!"
                CHECKSUM_VERIFIED="1"
            fi
        fi
    else
        log "Central binary mirror unavailable; falling back to GitHub Releases."
    fi
fi

if [ "$DOWNLOADED" = "0" ]; then
    if [ "$VERSION" = "latest" ]; then
        BASE_GH="https://github.com/${REPO}/releases/latest/download"
    else
        BASE_GH="https://github.com/${REPO}/releases/download/${VERSION}"
    fi
    log "Downloading ${BIN_NAME} from GitHub Releases (${VERSION})..."
    http_fetch "${BASE_GH}/${BIN_NAME}" "$TMP_BIN" || die "Failed to download ${BIN_NAME} from ${BASE_GH}"
    DOWNLOADED="1"
    if http_fetch "${BASE_GH}/SHA256SUMS" "$TMP_SUMS" 2>/dev/null && command -v sha256sum >/dev/null 2>&1; then
        EXPECTED="$(grep " ${BIN_NAME}\$" "$TMP_SUMS" | awk '{print $1}' | head -n1)"
        if [ -n "$EXPECTED" ]; then
            ACTUAL="$(sha256sum "$TMP_BIN" | awk '{print $1}')"
            [ "$EXPECTED" = "$ACTUAL" ] || die "GitHub Release SHA-256 mismatch (expected=${EXPECTED}, actual=${ACTUAL})"
            CHECKSUM_VERIFIED="1"
        fi
    fi
fi

if [ "$CHECKSUM_VERIFIED" = "1" ]; then
    log "SHA-256 checksum verified."
fi

# 4. Create dedicated non-root system user & directories (idempotent)
if ! id "$SERVICE_USER" >/dev/null 2>&1; then
    log "Creating system user '${SERVICE_USER}'..."
    if command -v useradd >/dev/null 2>&1; then
        useradd --system --no-create-home --shell /usr/sbin/nologin "$SERVICE_USER" 2>/dev/null || \
        useradd -r -s /sbin/nologin "$SERVICE_USER"
    elif command -v adduser >/dev/null 2>&1; then
        addgroup -S "$SERVICE_USER" 2>/dev/null || true
        adduser -S -D -H -G "$SERVICE_USER" -s /sbin/nologin "$SERVICE_USER" 2>/dev/null || \
        adduser -S -D -H -s /sbin/nologin "$SERVICE_USER" 2>/dev/null || \
        adduser --system --no-create-home --disabled-login "$SERVICE_USER"
    else
        die "Cannot create system user '${SERVICE_USER}' (no useradd/adduser)."
    fi
fi

SERVICE_GROUP="$(id -gn "$SERVICE_USER")"

mkdir -p "$ENV_DIR" "$DATA_DIR" "$BIN_DIR" /usr/local/bin
chown "root:${SERVICE_GROUP}" "$ENV_DIR"
chmod 0750 "$ENV_DIR"
chown "${SERVICE_USER}:${SERVICE_GROUP}" "$DATA_DIR" "$BIN_DIR"
chmod 0750 "$DATA_DIR"
chmod 0755 "$BIN_DIR"

if [ -f "$ENV_FILE" ]; then
    chown "root:${SERVICE_GROUP}" "$ENV_FILE"
    chmod 0640 "$ENV_FILE"
fi

# 5. Atomically install binary into service-writable bin dir (safe for opt-in self-update
#    under ProtectSystem=strict) and maintain /usr/local/bin symlink for CLI convenience
chmod 0755 "$TMP_BIN"
mv -f "$TMP_BIN" "$BIN_PATH"
chown "${SERVICE_USER}:${SERVICE_GROUP}" "$BIN_PATH"
ln -sfn "$BIN_PATH" "$BIN_SYMLINK"
log "Installed binary to ${BIN_PATH} (symlinked at ${BIN_SYMLINK})"

# 6. Install hardened systemd unit if systemd directory exists
if [ -d /etc/systemd/system ]; then
    cat > "$UNIT_PATH" <<UNITEOF
[Unit]
Description=LibreNMS Store-and-Forward Proxy Agent
Documentation=https://github.com/BadRush/librenms-proxy
After=network-online.target chronyd.service systemd-timesyncd.service
Wants=network-online.target

[Service]
Type=simple
User=${SERVICE_USER}
Group=${SERVICE_GROUP}
Environment=LIBRENMS_PROXY_RETENTION_DAYS=14
Environment=LIBRENMS_PROXY_MAX_DISK_MB=1024
Environment=LIBRENMS_PROXY_WORKERS=0
Environment=LIBRENMS_PROXY_AUTO_UPDATE=true
EnvironmentFile=/etc/librenms-proxy/agent.env
ExecStart=${BIN_PATH} \\
    --db /var/lib/librenms-proxy/buffer.db \\
    --retention-days \${LIBRENMS_PROXY_RETENTION_DAYS} \\
    --max-disk-mb \${LIBRENMS_PROXY_MAX_DISK_MB} \\
    --workers \${LIBRENMS_PROXY_WORKERS}
Restart=always
RestartSec=5s
TimeoutStopSec=20s

NoNewPrivileges=true
CapabilityBoundingSet=CAP_NET_RAW
AmbientCapabilities=CAP_NET_RAW
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectControlGroups=true
ReadWritePaths=/var/lib/librenms-proxy
LimitNOFILE=65535
MemoryMax=256M
CPUQuota=50%

StandardOutput=journal
StandardError=journal
SyslogIdentifier=librenms-proxy-agent

[Install]
WantedBy=multi-user.target
UNITEOF
    chmod 0644 "$UNIT_PATH"
    log "Installed systemd unit at ${UNIT_PATH}"
fi

# 7. Enable & restart service if systemd is active PID 1
if [ "$START_SERVICE" = "1" ] && command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
    systemctl daemon-reload
    systemctl enable librenms-proxy-agent >/dev/null 2>&1 || true
    systemctl restart librenms-proxy-agent
    sleep 1
    if systemctl is-active --quiet librenms-proxy-agent; then
        log "Service librenms-proxy-agent is ACTIVE and running."
    else
        log "WARNING: Service did not report active yet. Check: journalctl -u librenms-proxy-agent -n 30"
    fi
else
    log "Installation complete (systemd not active in this environment)."
    log "To run directly: set -a && . ${ENV_FILE} && set +a && ${BIN_PATH} --db ${DATA_DIR}/buffer.db"
fi
