<?php

// Application specific defaults. Most values can be overridden per firewall or via the
// "settings" table (Settings UI); these are the fallbacks.
return [
    'reference_opnsense_version' => '26.7',

    // Only used by "php artisan ogm:install" when no options are given.
    'admin' => [
        'email' => env('OGM_ADMIN_EMAIL'),
        'password' => env('OGM_ADMIN_PASSWORD'),
    ],

    // Versions explicitly verified against fixtures/tests. Others are shown as "untested".
    'tested_opnsense_versions' => ['26.7'],

    'intervals' => [
        'gateway_status' => (int) env('OGM_INTERVAL_STATUS', 30),
        'routes' => (int) env('OGM_INTERVAL_ROUTES', 30),
        'gateway_log' => (int) env('OGM_INTERVAL_GATEWAY_LOG', 60),
        'system_log' => (int) env('OGM_INTERVAL_SYSTEM_LOG', 60),
        'gateway_config' => (int) env('OGM_INTERVAL_CONFIG', 900),
        'routing_settings' => (int) env('OGM_INTERVAL_CONFIG', 900),
        'group_config' => (int) env('OGM_INTERVAL_CONFIG', 900),
        'collector_heartbeat' => (int) env('OGM_COLLECTOR_HEARTBEAT', 30),
        'collector_config_check' => (int) env('OGM_COLLECTOR_CONFIG_CHECK', 60),
    ],

    'http' => [
        'connect_timeout' => (float) env('OGM_HTTP_CONNECT_TIMEOUT', 5),
        'timeout' => (float) env('OGM_HTTP_TIMEOUT', 15),
        'max_response_bytes' => (int) env('OGM_HTTP_MAX_RESPONSE_BYTES', 16 * 1024 * 1024),
        'backoff_base_seconds' => 5,
        'backoff_max_seconds' => 600,
    ],

    'logs' => [
        // Streams imported per firewall: [log_type, searchPhrase].
        'streams' => [
            ['gateways', 'ALERT'],
            ['gateways', 'MONITOR'],
            ['system', 'ROUTING:'],
        ],
        'page_size' => (int) env('OGM_LOG_PAGE_SIZE', 500),
        'max_page_size' => 1000,
        'overlap_seconds' => (int) env('OGM_LOG_OVERLAP_SECONDS', 4500), // 75 min, see ADR-0004
        'max_pages_incremental' => (int) env('OGM_LOG_MAX_PAGES_INCREMENTAL', 20),
        'max_pages_initial' => (int) env('OGM_LOG_MAX_PAGES_INITIAL', 200),
        'initial_lookback_days' => (int) env('OGM_LOG_INITIAL_LOOKBACK_DAYS', 30),
    ],

    'state' => [
        // A gateway reading older than factor * status interval is "stale".
        'stale_factor' => 3,
        // Gaps between status observations longer than this create a data gap.
        'data_gap_factor' => 4,
        'firewall_unreachable_after_failures' => 2,
        'collector_offline_factor' => 4,
        // Events older than this when received are flagged historical (no alert flood).
        'historical_threshold_seconds' => (int) env('OGM_HISTORICAL_THRESHOLD', 900),
        // Window to correlate gateway alarms / "ignoring down gateways" with route changes.
        'failover_correlation_seconds' => 180,
    ],

    'retention' => [
        'measurements_days' => (int) env('OGM_RETENTION_MEASUREMENTS_DAYS', 90),
        'hourly_months' => (int) env('OGM_RETENTION_HOURLY_MONTHS', 24),
        'daily_years' => (int) env('OGM_RETENTION_DAILY_YEARS', 5),
        'raw_logs_days' => (int) env('OGM_RETENTION_RAW_LOGS_DAYS', 180),
        'heartbeats_days' => (int) env('OGM_RETENTION_HEARTBEATS_DAYS', 30),
        'monitoring_runs_days' => (int) env('OGM_RETENTION_MONITORING_RUNS_DAYS', 30),
        'batch_size' => 5000,
    ],

    'collector' => [
        'protocol_versions' => [1],
        'registration_token_ttl_hours' => (int) env('OGM_COLLECTOR_REGISTRATION_TTL_HOURS', 24),
        'max_batch_records' => (int) env('OGM_COLLECTOR_MAX_BATCH_RECORDS', 2000),
        'max_batch_bytes' => (int) env('OGM_COLLECTOR_MAX_BATCH_BYTES', 32 * 1024 * 1024),
        'buffer_days' => 30,
        'buffer_max_mb' => 2048,
        'image' => env('OGM_COLLECTOR_IMAGE', 'ghcr.io/dodomoep/opnsense-gateway-monitor-collector'),
    ],

    // Collector problem thresholds (notifications).
    'collector_alerts' => [
        'buffer_warn_pct' => 80,
        'buffer_full_pct' => 98,
        'disk_low_bytes' => 1024 * 1024 * 1024,
        'sync_stuck_minutes' => 30,
        'config_lag_minutes' => 15,
        // Collectors older than this version are reported as outdated (empty = protocol check only).
        'minimum_version' => env('OGM_COLLECTOR_MINIMUM_VERSION', ''),
    ],

    'security' => [
        // Destinations that are never allowed for firewall/webhook targets (SSRF protection).
        'blocked_cidrs' => [
            '169.254.0.0/16',   // link-local incl. cloud metadata 169.254.169.254
            '100.100.100.200/32', // Alibaba metadata
            'fd00:ec2::254/128',  // AWS IPv6 metadata
            'fe80::/10',
            '0.0.0.0/8',
            '127.0.0.0/8',
            '::1/128',
            '224.0.0.0/4',
            'ff00::/8',
        ],
        // Private networks are allowed for firewall API targets (authorized admins only),
        // webhook targets may be restricted further.
        'webhook_allow_private' => (bool) env('OGM_WEBHOOK_ALLOW_PRIVATE', false),
        'login_max_attempts' => 5,
    ],

    'notifications' => [
        'default_min_duration_seconds' => 60,
        'default_repeat_seconds' => 0,
        // Send attempts per delivery and pauses between them (exponential backoff, seconds).
        'max_attempts' => (int) env('OGM_NOTIFY_MAX_ATTEMPTS', 6),
        'backoff_seconds' => [30, 120, 600, 1800, 3600],
        // Events of the same customer/firewall within this window form one message (seconds).
        'correlation_window_seconds' => (int) env('OGM_NOTIFY_CORRELATION_SECONDS', 30),
        // Offline review: wait for quiet period without late events and an empty collector backlog.
        'offline_review_quiet_seconds' => 300,
        'offline_review_max_wait_seconds' => 1800,
        // Full message bodies in the delivery log (off by default) and retention.
        'store_bodies' => (bool) env('OGM_NOTIFY_STORE_BODIES', false),
        'body_retention_days' => 30,
        'delivery_retention_days' => 365,
        // Default per-profile send rate (messages per minute) and test sends per user and hour.
        'rate_limit_per_minute' => 60,
        'test_limit_per_hour' => 20,
        // SMTP/webhook targets in private networks: global profiles (internal relays) / customer profiles.
        'global_allow_private' => (bool) env('OGM_NOTIFY_GLOBAL_ALLOW_PRIVATE', true),
        'customer_allow_private' => (bool) env('OGM_NOTIFY_CUSTOMER_ALLOW_PRIVATE', false),
        'smtp_timeout_seconds' => 20,
        'graph' => [
            'authority' => env('OGM_GRAPH_AUTHORITY', 'https://login.microsoftonline.com'),
            'endpoint' => env('OGM_GRAPH_ENDPOINT', 'https://graph.microsoft.com/v1.0'),
            // Graph sendMail accepts inline attachments up to ~3 MB per request.
            'max_inline_bytes' => 3 * 1024 * 1024,
            'timeout_seconds' => 30,
        ],
    ],

    'reports' => [
        'file_retention_days' => 7,
        'max_rows' => 5000,
    ],

    'statistics' => [
        'sla_exclude_maintenance' => (bool) env('OGM_SLA_EXCLUDE_MAINTENANCE', true),
    ],
];
