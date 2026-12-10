<?php

use App\Models\ServiceCategory;
use App\Services\BandwidthCalculator;

it('calculates byte delta and ignores counter reset after router reboot', function () {
    $calc = new BandwidthCalculator;

    expect($calc->calculateDeltaBytes(1_000, 3_500))->toBe(2_500);
    expect($calc->calculateDeltaBytes(50_000, 1_200))->toBeNull();
    expect($calc->calculateBps(125_000, 1))->toBe(1_000_000);
});

it('formats rates and byte sizes automatically', function () {
    $calc = new BandwidthCalculator;

    expect($calc->formatRate(500))->toBe('500 bps');
    expect($calc->formatRate(512_000))->toBe('512 Kbps');
    expect($calc->formatRate(25_500_000))->toBe('25.5 Mbps');
    expect($calc->formatBytes(1_048_576))->toBe('1 MB');
    expect($calc->formatBytes(2_147_483_648))->toBe('2 GB');
});

it('matches wildcard domain patterns and flags CDN domains', function () {
    $calc = new BandwidthCalculator;

    $categories = collect([
        new ServiceCategory(['slug' => 'sosmed', 'name' => 'Sosmed', 'is_active' => true, 'domain_patterns' => ['*.tiktok.com', 'instagram.com']]),
        new ServiceCategory(['slug' => 'lainnya', 'name' => 'Lainnya', 'is_active' => true, 'domain_patterns' => []]),
    ]);

    expect($calc->matchDomainCategory('v16.tiktok.com', $categories)?->slug)->toBe('sosmed');
    expect($calc->matchDomainCategory('tiktok.com', $categories)?->slug)->toBe('sosmed');
    expect($calc->matchDomainCategory('example.org', $categories)?->slug)->toBe('lainnya');

    expect($calc->domainMatchesPattern('sub.tiktok.com', '*.tiktok.com'))->toBeTrue();
    expect($calc->domainMatchesPattern('nottiktok.com', '*.tiktok.com'))->toBeFalse();
});
