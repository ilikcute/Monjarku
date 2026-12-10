<?php

namespace App\Services;

use App\Models\ServiceCategory;
use Illuminate\Support\Collection;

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
        foreach (config('netwatch.cdn_domain_suffixes', []) as $suffix) {
            $suffix = strtolower($suffix);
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

        foreach ($categories as $category) {
            if (! $category->is_active || empty($category->domain_patterns)) {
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

        if (str_starts_with($pattern, '*.')) {
            $base = substr($pattern, 2);

            return $domain === $base || str_ends_with($domain, '.'.$base);
        }

        return $domain === $pattern;
    }
}
