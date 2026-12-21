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

    // Substring glob wildcard (e.g. *trendmicro* including Akamai edgekey CNAMEs)
    $antivirus = new ServiceCategory(['slug' => 'antivirus', 'name' => 'Antivirus', 'is_active' => true, 'domain_patterns' => ['*trendmicro*']]);
    $withAv = $categories->concat([$antivirus]);
    expect($calc->matchDomainCategory('dsmim.workload.sg-1.cloudone.trendmicro.com', $withAv)?->slug)->toBe('antivirus');
    expect($calc->matchDomainCategory('wildcard-dsa2.gfrbridge.trendmicro.com.edgekey.net', $withAv)?->slug)->toBe('antivirus');
    expect($calc->matchDomainCategory('trendmicro.com', $withAv)?->slug)->toBe('antivirus');
    expect($calc->domainMatchesPattern('google.com', '*trendmicro*'))->toBeFalse();

    // Banking category matches KlikBCA & Indonesian banks without false-matching "webcast" (contains "bca")
    $banking = new ServiceCategory([
        'slug' => 'perbankan',
        'name' => 'Perbankan',
        'is_active' => true,
        'domain_patterns' => ['*.klikbca.com', '*.bca.co.id', '*.bankmandiri.co.id', '*.bri.co.id', '*.bni.co.id'],
    ]);
    $withBank = $withAv->concat([$banking]);
    expect($calc->matchDomainCategory('www.klikbca.com', $withBank)?->slug)->toBe('perbankan');
    expect($calc->matchDomainCategory('ibank.klikbca.com', $withBank)?->slug)->toBe('perbankan');
    expect($calc->matchDomainCategory('kopra.bankmandiri.co.id', $withBank)?->slug)->toBe('perbankan');
    expect($calc->matchDomainCategory('qlola.bri.co.id', $withBank)?->slug)->toBe('perbankan');
    expect($calc->matchDomainCategory('webcast22-normal-c-alisg.tiktokv.com', $withBank)?->slug)->toBe('lainnya');
});

it('detects online game ports while excluding WhatsApp/HTTPS ports and matches known service CIDRs', function () {
    $calc = new BandwidthCalculator;

    expect($calc->isGamePort('udp', 30001))->toBeTrue(); // Mobile Legends
    expect($calc->isGamePort('udp', 10012))->toBeTrue(); // PUBG Mobile
    expect($calc->isGamePort('udp', 27015))->toBeTrue(); // Steam / Valve
    expect($calc->isGamePort('tcp', 5222))->toBeFalse(); // WhatsApp / XMPP
    expect($calc->isGamePort('tcp', 5228))->toBeFalse(); // Google Play / Android FCM
    expect($calc->isGamePort('udp', 5060))->toBeFalse(); // VoIP SIP
    expect($calc->isGamePort('udp', 5242))->toBeFalse(); // Viber / Chat
    expect($calc->isGamePort('tcp', 443))->toBeFalse();

    $categories = collect([
        new ServiceCategory(['slug' => 'sosmed', 'name' => 'Sosmed', 'is_active' => true, 'domain_patterns' => ['*.fbcdn.net']]),
        new ServiceCategory(['slug' => 'lainnya', 'name' => 'Lainnya', 'is_active' => true, 'domain_patterns' => []]),
    ]);
    expect($calc->matchDomainCategory('whatsapp-cdn-shv-01-cgk1.fbcdn.net', $categories)?->slug)->toBe('lainnya');
    expect($calc->matchDomainCategory('instagram.fjog3-1.fna.fbcdn.net', $categories)?->slug)->toBe('sosmed');

    expect($calc->matchKnownServiceCidr('149.154.170.180'))->toBe('telegram.org');
    expect($calc->matchKnownServiceCidr('203.0.113.10'))->toBeNull();

    // Real-time conferencing & messaging ports (Zoom, Google Meet, WhatsApp Call/Chat)
    expect($calc->matchRealtimeAppPort('udp', 8801))->toBe('zoom.us');
    expect($calc->matchRealtimeAppPort('tcp', 8802))->toBe('zoom.us');
    expect($calc->matchRealtimeAppPort('udp', 19305))->toBe('meet.google.com');
    expect($calc->matchRealtimeAppPort('udp', 3478))->toBe('whatsapp.net');
    expect($calc->matchRealtimeAppPort('tcp', 5222))->toBe('whatsapp.net');
    expect($calc->matchRealtimeAppPort('tcp', 443))->toBeNull();

    // Generic "lainnya" appearing earlier in DB order must never shadow specific categories like Meeting & Komunikasi.
    $ordered = collect([
        new ServiceCategory(['slug' => 'lainnya', 'name' => 'Lainnya', 'is_active' => true, 'domain_patterns' => ['*.google.com', '*.zoom.us', '*.telegram.org']]),
        new ServiceCategory(['slug' => 'meeting-komunikasi', 'name' => 'Meeting & Komunikasi', 'is_active' => true, 'domain_patterns' => ['*.zoom.us', 'meet.google.com', '*.telegram.org', '*.telegram.me', '*.telegram.dog']]),
    ]);
    expect($calc->matchDomainCategory('zoom.us', $ordered)?->slug)->toBe('meeting-komunikasi');
    expect($calc->matchDomainCategory('meet.google.com', $ordered)?->slug)->toBe('meeting-komunikasi');
    expect($calc->matchDomainCategory('telegram.org', $ordered)?->slug)->toBe('meeting-komunikasi');
    expect($calc->matchDomainCategory('telegram.me', $ordered)?->slug)->toBe('meeting-komunikasi');
    expect($calc->matchDomainCategory('telegram.dog', $ordered)?->slug)->toBe('meeting-komunikasi');
    expect($calc->matchDomainCategory('docs.google.com', $ordered)?->slug)->toBe('lainnya');
});
