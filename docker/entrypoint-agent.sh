#!/bin/sh
# Built-in Volume Launcher for LibreNMS Proxy Agent Docker containers.
# Enables safe SHA-256 verified self-updates inside `read_only: true` non-root containers
# without mounting docker.sock or running Watchtower.
set -eu

BAKED_BIN="/usr/local/bin/librenms-proxy-agent"
VOL_DIR="/var/lib/librenms-proxy/bin"
VOL_BIN="${VOL_DIR}/librenms-proxy-agent"
PREV_BIN="${VOL_BIN}.prev"

extract_ver() {
    if [ ! -x "$1" ]; then
        return 0
    fi
    "$1" --version 2>/dev/null | sed -n 's/.*v\([0-9][0-9]*\.[0-9][0-9]*\.[0-9][0-9]*\).*/\1/p' | head -n 1 || true
}

# Returns 0 if semver $1 > $2, else 1
ver_gt() {
    a1=$(printf '%s' "$1" | cut -d. -f1)
    a2=$(printf '%s' "$1" | cut -d. -f2)
    a3=$(printf '%s' "$1" | cut -d. -f3)
    b1=$(printf '%s' "$2" | cut -d. -f1)
    b2=$(printf '%s' "$2" | cut -d. -f2)
    b3=$(printf '%s' "$2" | cut -d. -f3)

    if [ "$a1" -ne "$b1" ]; then
        [ "$a1" -gt "$b1" ]
        return
    fi
    if [ "$a2" -ne "$b2" ]; then
        [ "$a2" -gt "$b2" ]
        return
    fi
    [ "$a3" -gt "$b3" ]
}

seed_from_baked() {
    cp -f "$BAKED_BIN" "${VOL_BIN}.seed"
    chmod 0755 "${VOL_BIN}.seed"
    mv -f "${VOL_BIN}.seed" "$VOL_BIN"
    rm -f "${VOL_BIN}.pending.json"
}

mkdir -p "$VOL_DIR"

if [ ! -x "$VOL_BIN" ]; then
    if [ -x "$PREV_BIN" ] && [ -n "$(extract_ver "$PREV_BIN")" ]; then
        mv -f "$PREV_BIN" "$VOL_BIN"
    else
        seed_from_baked
    fi
fi

BAKED_VER="$(extract_ver "$BAKED_BIN")"
VOL_VER="$(extract_ver "$VOL_BIN")"

if [ -z "$VOL_VER" ]; then
    if [ -x "$PREV_BIN" ] && [ -n "$(extract_ver "$PREV_BIN")" ]; then
        mv -f "$PREV_BIN" "$VOL_BIN"
        rm -f "${VOL_BIN}.pending.json"
    else
        seed_from_baked
    fi
elif [ -n "$BAKED_VER" ] && ver_gt "$BAKED_VER" "$VOL_VER"; then
    # Image was updated via `docker compose pull` — promote newer baked binary
    seed_from_baked
fi

exec "$VOL_BIN" "$@"
