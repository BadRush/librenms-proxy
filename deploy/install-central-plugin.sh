#!/usr/bin/env sh
# =============================================================================
# LibreNMS Central Plugin — Production Installer (daily.sh Safe)
# Installs `badrush/librenms-proxy` directly from Packagist into /opt/librenms
# in a 100% `daily.sh` auto-update-safe manner.
#
# Usage (as root or librenms user):
#   sudo -u librenms sh deploy/install-central-plugin.sh
#   sudo -u librenms sh deploy/install-central-plugin.sh '^0.8'
# =============================================================================
set -eu

LIBRENMS_DIR="${LIBRENMS_DIR:-/opt/librenms}"
VERSION_CONSTRAINT="${1:-^0.8}"

log() {
    printf '[librenms-proxy-central] %s\n' "$1"
}

die() {
    printf '[librenms-proxy-central] ERROR: %s\n' "$1" >&2
    exit 1
}

if [ "$(id -un)" = "root" ]; then
    die "Do NOT run as root. Execute as user 'librenms': sudo -u librenms sh $0"
fi

if [ ! -x "${LIBRENMS_DIR}/lnms" ]; then
    die "LibreNMS CLI not found at ${LIBRENMS_DIR}/lnms"
fi

cd "$LIBRENMS_DIR"

log "Installing badrush/librenms-proxy (${VERSION_CONSTRAINT}) from Packagist via ./lnms plugin:add..."
./lnms plugin:add badrush/librenms-proxy "$VERSION_CONSTRAINT"

log "Running database migrations..."
./lnms migrate --force

log "Enabling distributed_poller (for native Devices -> Add Device Poller Group selection)..."
./lnms config:set distributed_poller true
./lnms config:set distributed_poller_group 0

log "Enabling librenms-proxy plugin..."
./lnms plugin:enable librenms-proxy || true

log "Clearing Laravel bootstrap caches..."
php artisan optimize:clear

log "Verifying plugin health..."
php artisan librenms-proxy:health

log "Installation complete! Open Topbar -> Proxies to add your first branch proxy."
log "Run './validate.php' to confirm overall LibreNMS health."
