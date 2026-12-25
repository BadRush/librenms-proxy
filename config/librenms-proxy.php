<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Dedicated Poller Group for Proxy-Managed Devices
    |--------------------------------------------------------------------------
    | Devices assigned to an edge proxy are isolated in this poller group so
    | native LibreNMS pollers never write live timestamps during WAN outages.
    */
    'poller_group_id' => (int) env('LIBRENMS_PROXY_POLLER_GROUP', 99),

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
    'default_poll_interval_seconds' => (int) env('LIBRENMS_PROXY_POLL_INTERVAL', 300),
    'default_retention_days' => (int) env('LIBRENMS_PROXY_RETENTION_DAYS', 14),
    'default_max_disk_mb' => (int) env('LIBRENMS_PROXY_MAX_DISK_MB', 2048),

    /*
    |--------------------------------------------------------------------------
    | Control Plane Web UI Middleware & API Rate Limiting
    |--------------------------------------------------------------------------
    | In production LibreNMS, protect Control Plane routes with `auth` and
    | `can:plugin.admin` so proxy provisioning and token viewing require admin.
    */
    'web_middleware' => ['web', 'auth', 'can:plugin.admin'],
    'api_rate_limit_per_minute' => (int) env('LIBRENMS_PROXY_API_RATE_LIMIT', 120),

    /*
    |--------------------------------------------------------------------------
    | Native RRD Storage & RRDCached Integration
    |--------------------------------------------------------------------------
    */
    'rrd_dir' => env('LIBRENMS_PROXY_RRD_DIR', '/opt/librenms/rrd'),
    'rrdtool_binary' => env('LIBRENMS_PROXY_RRDTOOL', 'rrdtool'),
    'rrdcached_address' => env('LIBRENMS_PROXY_RRDCACHED', null),
];
