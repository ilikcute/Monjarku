<?php

namespace App\Services;

use App\Models\ServiceCategory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;

class BandwidthCalculator
{
    /**
     * Calculate byte delta between two polling counters.
     * Returns null if router rebooted or counter wrapped (current < previous) per FR-03.
     */
    public function calculateDeltaBytes(int $previous, int $current): ?int
    {
        if ($current < $previous) {
            return null;
        }

        return $current - $previous;
    }

    /**
     * Convert byte delta over elapsed seconds into bits per second (bps).
     */
    public function calculateBps(int $deltaBytes, int $elapsedSeconds): int
    {
        if ($deltaBytes <= 0) {
            return 0;
        }

        return (int) round(($deltaBytes * 8) / max(1, $elapsedSeconds));
    }

    public function formatRate(int $bps): string
    {
        if ($bps >= 1_000_000_000) {
            return round($bps / 1_000_000_000, 2).' Gbps';
        }
        if ($bps >= 1_000_000) {
            return round($bps / 1_000_000, 2).' Mbps';
        }
        if ($bps >= 1_000) {
            return round($bps / 1_000, 1).' Kbps';
        }

        return $bps.' bps';
    }

    public function formatBytes(int $bytes): string
    {
        if ($bytes >= 1_099_511_627_776) {
            return round($bytes / 1_099_511_627_776, 2).' TB';
        }
        if ($bytes >= 1_073_741_824) {
            return round($bytes / 1_073_741_824, 2).' GB';
        }
        if ($bytes >= 1_048_576) {
            return round($bytes / 1_048_576, 1).' MB';
        }
        if ($bytes >= 1_024) {
            return round($bytes / 1_024, 1).' KB';
        }

        return $bytes.' B';
    }

    public function isCdnDomain(string $domain): bool
    {
        $normalized = strtolower(trim($domain));
        foreach ($this->configArray('netwatch.cdn_domain_suffixes', []) as $suffix) {
            $suffix = strtolower((string) $suffix);
            if ($normalized === $suffix || str_ends_with($normalized, '.'.$suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Match a domain name against active ServiceCategory wildcard patterns (e.g. *.tiktok.com).
     *
     * @param  Collection<int, ServiceCategory>  $categories
     */
    public function matchDomainCategory(string $domain, Collection $categories): ?ServiceCategory
    {
        $normalized = strtolower(trim($domain));
        if ($normalized === '') {
            return null;
        }

        // WhatsApp media CDN runs on *.fbcdn.net; keep WhatsApp under Meeting & Komunikasi (or Lainnya fallback) instead of Media Sosial.
        if (str_starts_with($normalized, 'whatsapp')) {
            return $categories->firstWhere('slug', 'meeting-komunikasi')
                ?? $categories->firstWhere('slug', 'lainnya');
        }

        // Evaluate specific categories before falling back to the generic "lainnya" catch-all, regardless of DB ID order.
        foreach ($categories as $category) {
            if (! $category->is_active || $category->slug === 'lainnya' || empty($category->domain_patterns)) {
                continue;
            }

            foreach ($category->domain_patterns as $pattern) {
                if ($this->domainMatchesPattern($normalized, strtolower(trim((string) $pattern)))) {
                    return $category;
                }
            }
        }

        return $categories->firstWhere('slug', 'lainnya');
    }

    public function domainMatchesPattern(string $domain, string $pattern): bool
    {
        if ($pattern === '') {
            return false;
        }

        if (str_starts_with($pattern, '*.') && substr_count($pattern, '*') === 1) {
            $base = substr($pattern, 2);

            return $domain === $base || str_ends_with($domain, '.'.$base);
        }

        if (str_contains($pattern, '*')) {
            $regex = '/^'.str_replace('\*', '.*', preg_quote($pattern, '/')).'$/i';

            return preg_match($regex, $domain) === 1;
        }

        return $domain === $pattern;
    }

    /** @var array<string, array<int, array{0: int, 1: int}>> */
    public const DEFAULT_GAME_PORTS = [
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
    ];

    /** @var array<string, string> */
    public const DEFAULT_SERVICE_CIDRS = [
        '149.154.160.0/20' => 'telegram.org',
        '91.108.4.0/22' => 'telegram.org',
        '91.108.8.0/22' => 'telegram.org',
        '91.108.56.0/22' => 'telegram.org',
    ];

    /** @var array<string, string> */
    public const DEFAULT_FALLBACK_CIDRS = [
        '142.250.0.0/15' => 'google-cdn.1e100.net',
        '172.217.0.0/16' => 'google-cdn.1e100.net',
        '173.194.0.0/16' => 'google-cdn.1e100.net',
        '74.125.0.0/16' => 'google-cdn.1e100.net',
        '57.144.0.0/14' => 'meta-cdn.fbcdn.net',
        '157.240.0.0/16' => 'meta-cdn.fbcdn.net',
        '31.13.64.0/18' => 'meta-cdn.fbcdn.net',
        '104.16.0.0/12' => 'cloudflare.net',
        '172.64.0.0/13' => 'cloudflare.net',
    ];

    /** @var array<string, array<int, array{0: int, 1: int, 2: string}>> */
    public const DEFAULT_REALTIME_APP_PORTS = [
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
    ];

    /**
     * Identify real-time meeting/messaging media connections (Zoom, Google Meet, WhatsApp Call/Chat) by port.
     */
    public function matchRealtimeAppPort(string $protocol, int $port): ?string
    {
        if ($port <= 0) {
            return null;
        }

        $proto = strtolower(trim($protocol));
        $defaults = self::DEFAULT_REALTIME_APP_PORTS[$proto] ?? [];
        $ranges = $this->configArray("netwatch.realtime_app_ports.{$proto}", $defaults);

        foreach ($ranges as $range) {
            if (is_array($range) && count($range) >= 3 && $port >= (int) $range[0] && $port <= (int) $range[1]) {
                return (string) $range[2];
            }
        }

        return null;
    }

    /**
     * Check whether a connection protocol + destination port belongs to known online game server port ranges.
     */
    public function isGamePort(string $protocol, int $port): bool
    {
        if ($port <= 0) {
            return false;
        }

        $proto = strtolower(trim($protocol));
        $defaultRanges = self::DEFAULT_GAME_PORTS[$proto] ?? [];
        $ranges = $this->configArray("netwatch.game_ports.{$proto}", $defaultRanges);

        foreach ($ranges as $range) {
            if (is_array($range) && count($range) === 2 && $port >= (int) $range[0] && $port <= (int) $range[1]) {
                return true;
            }
        }

        return false;
    }

    /**
     * Match a public IPv4 address against configured direct-IP service CIDRs (e.g. Telegram datacenters).
     */
    public function matchKnownServiceCidr(string $ip): ?string
    {
        $cidrs = $this->configArray('netwatch.known_service_cidrs', self::DEFAULT_SERVICE_CIDRS);

        return $this->matchCidrMap($ip, $cidrs);
    }

    /**
     * Fallback provider CIDR lookup used only after DNS cache, TLS-SNI, and PTR return no domain.
     */
    public function matchProviderFallbackCidr(string $ip): ?string
    {
        $cidrs = $this->configArray('netwatch.known_fallback_cidrs', self::DEFAULT_FALLBACK_CIDRS);

        return $this->matchCidrMap($ip, $cidrs);
    }

    /**
     * Read an array config key safely even in isolated unit tests without a booted Laravel app.
     *
     * @param  array<int|string, mixed>  $default
     * @return array<int|string, mixed>
     */
    private function configArray(string $key, array $default): array
    {
        $config = Config::getFacadeRoot();
        if (! $config instanceof ConfigRepository) {
            return $default;
        }

        $value = $config->get($key, $default);

        return is_array($value) ? $value : $default;
    }

    /**
     * @param  array<string, string>  $cidrs
     */
    private function matchCidrMap(string $ip, array $cidrs): ?string
    {
        $ipLong = ip2long($ip);
        if ($ipLong === false) {
            return null;
        }

        foreach ($cidrs as $cidr => $label) {
            [$subnet, $bits] = array_pad(explode('/', (string) $cidr), 2, '32');
            $subnetLong = ip2long($subnet);
            $prefix = (int) $bits;

            if ($subnetLong === false || $prefix < 0 || $prefix > 32) {
                continue;
            }

            $mask = $prefix === 0 ? 0 : (~((1 << (32 - $prefix)) - 1));
            if (($ipLong & $mask) === ($subnetLong & $mask)) {
                return (string) $label;
            }
        }

        return null;
    }
}
