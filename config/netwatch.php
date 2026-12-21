<?php

return [
    'app_name' => env('NETWATCH_APP_NAME', 'NetWatch'),
    'timezone' => env('NETWATCH_TIMEZONE', 'Asia/Jakarta'),

    // Login throttling: 5 failed attempts = 15-minute lockout (FR-01)
    'login_max_attempts' => (int) env('NETWATCH_LOGIN_MAX_ATTEMPTS', 5),
    'login_decay_minutes' => (int) env('NETWATCH_LOGIN_DECAY_MINUTES', 15),

    // Polling & detection defaults (FR-03, FR-08, FR-09, FR-18)
    'default_polling_interval_seconds' => (int) env('NETWATCH_POLL_INTERVAL', 60),
    'default_connection_read_limit' => (int) env('NETWATCH_CONNECTION_LIMIT', 4000),
    'default_session_timeout_minutes' => (int) env('NETWATCH_SESSION_TIMEOUT', 5),
    'large_download_bytes_threshold' => (int) env('NETWATCH_LARGE_DOWNLOAD_BYTES', 50 * 1024 * 1024),
    'isp_down_consecutive_failures' => (int) env('NETWATCH_ISP_DOWN_FAILURES', 3),
    'polling_stalled_minutes' => (int) env('NETWATCH_POLLING_STALLED_MINUTES', 5),
    'shared_dns_cache_max_entries' => (int) env('NETWATCH_SHARED_DNS_MAX', 10000),
    'unmatched_wan_min_bytes' => (int) env('NETWATCH_UNMATCHED_WAN_MIN_BYTES', 1024 * 1024),
    'ptr_lookup_enabled' => (bool) env('NETWATCH_PTR_LOOKUP_ENABLED', true),
    'ptr_max_lookups_per_poll' => (int) env('NETWATCH_PTR_MAX_PER_POLL', 8),

    // Internal office DNS servers allowed to query upstream port 53 without triggering bypass alerts
    'trusted_dns_servers' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('NETWATCH_TRUSTED_DNS_SERVERS', ''))
    ))),

    // Real-time conferencing & messaging media ports (Zoom, Google Meet, WhatsApp Chat/Call)
    'realtime_app_ports' => [
        'udp' => [
            [8801, 8810, 'zoom.us'],
            [19302, 19309, 'meet.google.com'],
            [3478, 3478, 'whatsapp.net'],
            [4244, 4244, 'whatsapp.net'],
            [5222, 5222, 'whatsapp.net'],
            [5242, 5242, 'whatsapp.net'],
            [50318, 50318, 'whatsapp.net'],
            [59234, 59234, 'whatsapp.net'],
        ],
        'tcp' => [
            [8801, 8802, 'zoom.us'],
            [4244, 4244, 'whatsapp.net'],
            [5222, 5223, 'whatsapp.net'],
            [5242, 5242, 'whatsapp.net'],
        ],
    ],

    // Online game server port ranges (excludes SIP 5060-5061, WhatsApp 5222-5223, Google FCM 5228-5230, Viber 5242)
    'game_ports' => [
        'udp' => [
            [5000, 5059],
            [5062, 5221],
            [5224, 5227],
            [5231, 5241],
            [5243, 5500],
            [7000, 8800],
            [10000, 10500],
            [17000, 18500],
            [27000, 27050],
            [30000, 30200],
        ],
        'tcp' => [
            [5000, 5059],
            [5062, 5221],
            [5224, 5227],
            [5231, 5241],
            [5243, 5500],
            [9000, 9030],
            [10000, 10500],
            [27014, 27050],
            [30000, 30200],
        ],
    ],

    // Direct-IP service CIDRs that bypass DNS (e.g. Telegram MTProto datacenters)
    'known_service_cidrs' => [
        '149.154.160.0/20' => 'telegram.org',
        '91.108.4.0/22' => 'telegram.org',
        '91.108.8.0/22' => 'telegram.org',
        '91.108.56.0/22' => 'telegram.org',
    ],

    // Fallback provider CIDRs used only when DNS cache, TLS-SNI, and PTR all miss
    'known_fallback_cidrs' => [
        '142.250.0.0/15' => 'google-cdn.1e100.net',
        '172.217.0.0/16' => 'google-cdn.1e100.net',
        '173.194.0.0/16' => 'google-cdn.1e100.net',
        '74.125.0.0/16' => 'google-cdn.1e100.net',
        '57.144.0.0/14' => 'meta-cdn.fbcdn.net',
        '157.240.0.0/16' => 'meta-cdn.fbcdn.net',
        '31.13.64.0/18' => 'meta-cdn.fbcdn.net',
        '104.16.0.0/12' => 'cloudflare.net',
        '172.64.0.0/13' => 'cloudflare.net',
    ],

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
