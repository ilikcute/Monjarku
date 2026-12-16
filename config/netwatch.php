<?php

return [
    'app_name' => env('NETWATCH_APP_NAME', 'NetWatch'),
    'timezone' => env('NETWATCH_TIMEZONE', 'Asia/Jakarta'),

    // Login throttling: 5 failed attempts = 15-minute lockout (FR-01)
    'login_max_attempts' => (int) env('NETWATCH_LOGIN_MAX_ATTEMPTS', 5),
    'login_decay_minutes' => (int) env('NETWATCH_LOGIN_DECAY_MINUTES', 15),

    // Polling & detection defaults (FR-03, FR-08, FR-09, FR-18)
    'default_polling_interval_seconds' => (int) env('NETWATCH_POLL_INTERVAL', 60),
    'default_connection_read_limit' => (int) env('NETWATCH_CONNECTION_LIMIT', 500),
    'default_session_timeout_minutes' => (int) env('NETWATCH_SESSION_TIMEOUT', 5),
    'large_download_bytes_threshold' => (int) env('NETWATCH_LARGE_DOWNLOAD_BYTES', 50 * 1024 * 1024),
    'isp_down_consecutive_failures' => (int) env('NETWATCH_ISP_DOWN_FAILURES', 3),
    'polling_stalled_minutes' => (int) env('NETWATCH_POLLING_STALLED_MINUTES', 5),

    // Known public DoH resolver IPs for DNS bypass detection & MikroTik setup script (FR-10)
    'doh_server_ips' => [
        '1.1.1.1',
        '1.0.0.1',
        '8.8.8.8',
        '8.8.4.4',
        '9.9.9.9',
        '149.112.112.112',
    ],

    // Known CDN suffixes flagged as estimate in domain activity UI (FR-09)
    'cdn_domain_suffixes' => [
        'cloudfront.net',
        'akamaiedge.net',
        'akamaihd.net',
        'fastly.net',
        'edgecastcdn.net',
        'cloudflare.net',
        'fbcdn.net',
        'googlevideo.com',
        '1e100.net',
        'cdninstagram.com',
        'tiktokcdn.com',
    ],
];
