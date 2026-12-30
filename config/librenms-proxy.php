<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Dedicated Poller Group Isolation (1 Proxy = 1 Poller Group)
    |--------------------------------------------------------------------------
    | When `auto_poller_group` is enabled, each ProxyNode automatically creates
    | its own native LibreNMS `poller_groups` entry so NOC engineers can select
    | a Proxy directly in native `Devices -> Add Device` (default 0 = Master).
    */
    'auto_poller_group' => (bool) env('LIBRENMS_PROXY_AUTO_POLLER_GROUP', true),
    'poller_group_id' => (int) env('LIBRENMS_PROXY_POLLER_GROUP', 99),
    'auto_alert_schedule' => (bool) env('LIBRENMS_PROXY_AUTO_ALERT_SCHEDULE', true),

    /*
    |--------------------------------------------------------------------------
    | Ingest Execution Mode (`sync` | `queue`)
    |--------------------------------------------------------------------------
    | Use `queue` with Redis workers in multi-branch production so RRD/DB replay
    | runs ordered per-proxy via WithoutOverlapping without blocking PHP-FPM.
    */
    'ingest_mode' => env('LIBRENMS_PROXY_INGEST_MODE', 'sync'),
    'queue_name' => env('LIBRENMS_PROXY_QUEUE', 'default'),
    'queue_drain_batch_limit' => (int) env('LIBRENMS_PROXY_QUEUE_DRAIN_BATCH_LIMIT', 100),

    /*
    |--------------------------------------------------------------------------
    | Operational History Retention (Days — Scheduled Daily Pruning)
    |--------------------------------------------------------------------------
    */
    'batch_history_retention_days' => (int) env('LIBRENMS_PROXY_BATCH_RETENTION_DAYS', 7),
    'event_history_retention_days' => (int) env('LIBRENMS_PROXY_EVENT_RETENTION_DAYS', 90),
    'discovery_history_retention_days' => (int) env('LIBRENMS_PROXY_DISCOVERY_RETENTION_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | NTP Clock-Skew Guard (Seconds)
    |--------------------------------------------------------------------------
    */
    'clock_skew_warn_seconds' => (int) env('LIBRENMS_PROXY_CLOCK_SKEW_WARN', 5),
    'clock_skew_reject_seconds' => (int) env('LIBRENMS_PROXY_CLOCK_SKEW_REJECT', 60),

    /*
    |--------------------------------------------------------------------------
    | Heartbeat & Proxy-Aware Alert Suppression
    |--------------------------------------------------------------------------
    */
    'heartbeat_timeout_seconds' => (int) env('LIBRENMS_PROXY_HEARTBEAT_TIMEOUT', 180),
    'poll_duration_warn_ms' => (int) env('LIBRENMS_PROXY_POLL_DURATION_WARN_MS', 120000),
    'cycle_delta_warn_seconds' => (int) env('LIBRENMS_PROXY_CYCLE_DELTA_WARN_SECONDS', 450),
    'default_poll_interval_seconds' => (int) env('LIBRENMS_PROXY_POLL_INTERVAL', 300),
    'default_retention_days' => (int) env('LIBRENMS_PROXY_RETENTION_DAYS', 14),
    'default_max_disk_mb' => (int) env('LIBRENMS_PROXY_MAX_DISK_MB', 2048),

    /*
    |--------------------------------------------------------------------------
    | Outbound Reverse SNMP Discovery Relay
    |--------------------------------------------------------------------------
    */
    'auto_discover_new_devices' => (bool) env('LIBRENMS_PROXY_AUTO_DISCOVER_NEW', true),
    'discovery_interval_hours' => (int) env('LIBRENMS_PROXY_DISCOVERY_INTERVAL_HOURS', 24),
    'discovery_job_timeout_seconds' => (int) env('LIBRENMS_PROXY_DISCOVERY_TIMEOUT_SECONDS', 180),
    'librenms_definitions_dir' => env('LIBRENMS_PROXY_DEFINITIONS_DIR'),

    /*
    |--------------------------------------------------------------------------
    | Control Plane Web UI Middleware & API Rate Limiting
    |--------------------------------------------------------------------------
    | In production LibreNMS, protect Control Plane routes with `auth` and
    | `can:plugin.admin` so proxy provisioning and token viewing require admin.
    */
    'web_middleware' => ['web', 'auth', 'can:plugin.admin'],
    'show_in_topbar' => (bool) env('LIBRENMS_PROXY_TOPBAR_MENU', true),
    'api_rate_limit_per_minute' => (int) env('LIBRENMS_PROXY_API_RATE_LIMIT', 120),
    'max_ingest_bytes' => (int) env('LIBRENMS_PROXY_MAX_INGEST_BYTES', 8 * 1024 * 1024),

    /*
    |--------------------------------------------------------------------------
    | Native RRD Storage & RRDCached Integration
    |--------------------------------------------------------------------------
    */
    'rrd_dir' => env('LIBRENMS_PROXY_RRD_DIR'),
    'rrdtool_binary' => env('LIBRENMS_PROXY_RRDTOOL', 'rrdtool'),
    'rrdcached_address' => env('LIBRENMS_PROXY_RRDCACHED', null),
    'rrd_rra' => env('LIBRENMS_PROXY_RRD_RRA'),

    /*
    |--------------------------------------------------------------------------
    | Optional Self-Hosted Agent Binary Mirror (for Air-Gapped Branches)
    |--------------------------------------------------------------------------
    */
    'agent_binary_dir' => env('LIBRENMS_PROXY_AGENT_BINARY_DIR'),
    'agent_docker_image' => env('LIBRENMS_PROXY_AGENT_IMAGE', 'ghcr.io/badrush/librenms-proxy-agent:latest'),
    'recommended_agent_version' => env('LIBRENMS_PROXY_RECOMMENDED_AGENT_VERSION', '0.9.4'),
    // Opt-in remote self-update target announced on /heartbeat (empty = disabled)
    'auto_update_target_version' => env('LIBRENMS_PROXY_AUTO_UPDATE_TARGET_VERSION', ''),
    'auto_update_target_sha256' => env('LIBRENMS_PROXY_AUTO_UPDATE_TARGET_SHA256', ''),

    /*
    |--------------------------------------------------------------------------
    | Cross-Plugin Ecosystem Read-Only API Token (Optional Kiosk / NOC TV)
    |--------------------------------------------------------------------------
    | Allows sibling plugins (`badrush/weathermap-v2`, `badrush/librenms-grapher`)
    | to read `/plugins/librenms-proxy/api/ecosystem/*` in Kiosk/TV mode without
    | an interactive session via `X-Ecosystem-Token` or `Authorization: Bearer`.
    */
    'ecosystem_api_token' => env('LIBRENMS_PROXY_ECOSYSTEM_TOKEN', ''),
];
