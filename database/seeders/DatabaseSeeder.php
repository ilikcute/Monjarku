<?php

namespace Database\Seeders;

use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\AuditLog;
use App\Models\CategoryTrafficSample;
use App\Models\Device;
use App\Models\DeviceTrafficSample;
use App\Models\DnsBypassEvent;
use App\Models\DomainActivity;
use App\Models\IspLinkCheck;
use App\Models\NotificationSetting;
use App\Models\Router;
use App\Models\ServiceCategory;
use App\Models\TrafficAggregate;
use App\Models\TrafficMetric;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::updateOrCreate(
            ['email' => 'admin@netwatch.local'],
            [
                'name' => 'Rahmad (Admin Jaringan)',
                'username' => 'admin',
                'password' => Hash::make('password'),
                'role' => User::ROLE_ADMIN,
                'is_active' => true,
            ]
        );

        User::updateOrCreate(
            ['email' => 'dimas@netwatch.local'],
            [
                'name' => 'Dimas (Teknisi IT)',
                'username' => 'dimas',
                'password' => Hash::make('password'),
                'role' => User::ROLE_TEKNISI,
                'is_active' => true,
            ]
        );

        $router = Router::updateOrCreate(
            ['host' => '192.168.88.1'],
            [
                'name' => 'MikroTik Utama Kantor',
                'port' => 8728,
                'use_ssl' => false,
                'wan_interface' => 'ether1-isp',
                'wan_capacity_mbps' => 100,
                'monitored_interfaces' => ['ether1-isp', 'ether2-lan', 'bridge-office'],
                'isp_ping_targets' => ['8.8.8.8', '1.1.1.1'],
                'connection_read_limit' => 500,
                'polling_interval_seconds' => 60,
                'session_timeout_minutes' => 5,
                'technician_max_block_minutes' => 60,
                'raw_retention_days' => 30,
                'aggregate_retention_months' => 12,
                'status' => 'online',
                'cpu_load' => 24,
                'memory_used_mb' => 148,
                'memory_total_mb' => 512,
                'uptime' => '14d 06h 32m',
                'routeros_version' => '6.49.15 (stable)',
                'last_polled_at' => now()->subSeconds(20),
                'last_error' => null,
                'is_active' => true,
            ]
        );

        NotificationSetting::firstOrCreate(
            ['router_id' => $router->id],
            [
                'telegram_enabled' => false,
                'daily_report_enabled' => false,
                'daily_report_time' => '08:00',
                'weekly_report_enabled' => false,
                'weekly_report_day' => 1,
            ]
        );

        $categories = $this->seedCategories();
        $this->seedAlertRules($router);

        // Only populate demo telemetry once so re-seeding stays idempotent.
        if (Device::where('router_id', $router->id)->exists()) {
            return;
        }

        $devices = $this->seedDevices($router);
        $this->seedTrafficHistory($router, $devices, $categories);
        $this->seedDomainActivities($router, $devices, $categories);
        $this->seedDnsBypassAndIsp($router, $devices);
        $this->seedAlertsAndAuditLogs($router, $admin);
    }

    /**
     * Canonical default service category definitions (shared by seeder and migrations).
     *
     * @return array<int, array{slug: string, name: string, color: string, domain_patterns: array<int, string>, firewall_rule_comment: string, is_system: bool}>
     */
    public static function defaultCategoryDefinitions(): array
    {
        return [
            [
                'slug' => 'game-online',
                'name' => 'Game Online',
                'color' => '#ef4444',
                'domain_patterns' => [
                    '*.steampowered.com',
                    '*.steamcontent.com',
                    '*.steamstatic.com',
                    '*.steamcommunity.com',
                    '*.valvesoftware.com',
                    '*.mobilelegends.com',
                    '*.moonton.com',
                    '*.youngjoygame.com',
                    '*.mlbb.com',
                    '*.garena.com',
                    '*.garenanow.com',
                    '*.freefiremobile.com',
                    '*.pubgmobile.com',
                    '*.igamecj.com',
                    '*.proximabeta.com',
                    '*.intlgame.com',
                    '*.gcloudcs.com',
                    '*.levelinfinite.com',
                    '*.riotgames.com',
                    '*.pvp.net',
                    '*.riotcdn.net',
                    '*.leagueoflegends.com',
                    '*.roblox.com',
                    '*.rbxcdn.com',
                    '*.robloxlabs.com',
                    '*.hoyoverse.com',
                    '*.mihoyo.com',
                    '*.yuanshen.com',
                    '*.starrails.com',
                    '*.epicgames.com',
                    '*.unrealengine.com',
                    '*.supercell.com',
                    '*.clashroyale.com',
                    '*.clashofclans.com',
                    '*.minecraft.net',
                    '*.mojang.com',
                    '*.battlenet.com',
                    '*.blizzard.com',
                    '*.ea.com',
                ],
                'firewall_rule_comment' => 'netwatch-cat-game',
                'is_system' => true,
            ],
            [
                'slug' => 'sosmed',
                'name' => 'Media Sosial',
                'color' => '#f59e0b',
                'domain_patterns' => [
                    '*.tiktok.com',
                    '*.tiktokv.com',
                    '*.tiktokcdn.com',
                    '*.tiktokcdn-us.com',
                    '*.byteoversea.com',
                    '*.muscdn.com',
                    '*.ibytedtos.com',
                    '*.instagram.com',
                    '*.cdninstagram.com',
                    '*.threads.net',
                    '*.facebook.com',
                    '*.fbcdn.net',
                    '*.fbsbx.com',
                    '*.fb.com',
                    '*.x.com',
                    '*.twitter.com',
                    '*.twimg.com',
                ],
                'firewall_rule_comment' => 'netwatch-cat-sosmed',
                'is_system' => true,
            ],
            [
                'slug' => 'download-besar',
                'name' => 'Download Besar',
                'color' => '#8b5cf6',
                'domain_patterns' => [
                    '*.drive.google.com',
                    '*.mega.nz',
                    '*.mediafire.com',
                    '*.releases.ubuntu.com',
                    '*.windowsupdate.com',
                ],
                'firewall_rule_comment' => 'netwatch-cat-download',
                'is_system' => true,
            ],
            [
                'slug' => 'streaming',
                'name' => 'Streaming Video',
                'color' => '#06b6d4',
                'domain_patterns' => [
                    '*.youtube.com',
                    '*.googlevideo.com',
                    'youtubei.googleapis.com',
                    '*.ytimg.com',
                    '*.youtu.be',
                    '*.netflix.com',
                    '*.nflxvideo.net',
                    '*.twitch.tv',
                    '*.ttvnw.net',
                    '*.vidio.com',
                    '*.bilibili.tv',
                    '*.disneyplus.com',
                    '*.wetv.vip',
                    '*.iq.com',
                ],
                'firewall_rule_comment' => 'netwatch-cat-streaming',
                'is_system' => true,
            ],
            [
                'slug' => 'antivirus',
                'name' => 'Antivirus',
                'color' => '#0ea5e9',
                'domain_patterns' => [
                    '*trendmicro*',
                ],
                'firewall_rule_comment' => 'netwatch-cat-antivirus',
                'is_system' => false,
            ],
            [
                'slug' => 'perbankan',
                'name' => 'Perbankan',
                'color' => '#14b8a6',
                'domain_patterns' => [
                    '*.klikbca.com',
                    '*.bca.co.id',
                    '*.bankmandiri.co.id',
                    '*.koprabymandiri.com',
                    '*.bri.co.id',
                    '*.bni.co.id',
                    '*.bnidirect.co.id',
                    '*.bankbsi.co.id',
                    '*.cimbniaga.co.id',
                    '*.octoclicks.co.id',
                    '*.permatabank.com',
                    '*.permatanet.com',
                    '*.danamon.co.id',
                    '*.ocbc.id',
                    '*.btn.co.id',
                    '*.maybank.co.id',
                    '*.bpddiy.co.id',
                    '*.bankjateng.co.id',
                    '*.bankbjb.co.id',
                    '*.panin.co.id',
                    '*.uob.co.id',
                    '*.dbs.com',
                    '*.bi.go.id',
                ],
                'firewall_rule_comment' => 'netwatch-cat-banking',
                'is_system' => false,
            ],
            [
                'slug' => 'meeting-komunikasi',
                'name' => 'Meeting & Komunikasi',
                'color' => '#3b82f6',
                'domain_patterns' => [
                    '*.zoom.us',
                    '*.zoomgov.com',
                    'meet.google.com',
                    '*.teams.microsoft.com',
                    '*.webex.com',
                    '*.whatsapp.net',
                    '*.whatsapp.com',
                    '*.telegram.org',
                    '*.telegram.me',
                    '*.telegram.dog',
                    '*.t.me',
                ],
                'firewall_rule_comment' => 'netwatch-cat-meeting',
                'is_system' => false,
            ],
            [
                'slug' => 'lainnya',
                'name' => 'Lainnya / Kerja',
                'color' => '#10b981',
                'domain_patterns' => [
                    '*.google.com',
                    '*.github.com',
                    '*.slack.com',
                ],
                'firewall_rule_comment' => 'netwatch-cat-other',
                'is_system' => true,
            ],
        ];
    }

    /**
     * @return array<string, ServiceCategory>
     */
    private function seedCategories(): array
    {
        $result = [];
        foreach (self::defaultCategoryDefinitions() as $def) {
            $result[$def['slug']] = ServiceCategory::updateOrCreate(['slug' => $def['slug']], $def);
        }

        return $result;
    }

    private function seedAlertRules(Router $router): void
    {
        foreach (AlertRule::defaultDefinitions() as $rule) {
            AlertRule::firstOrCreate(
                ['router_id' => $router->id, 'metric_type' => $rule['metric_type']],
                $rule + ['is_active' => true]
            );
        }
    }

    /**
     * @return array<int, Device>
     */
    private function seedDevices(Router $router): array
    {
        $items = [
            ['ip_address' => '192.168.88.1', 'mac_address' => 'D4:CA:6D:01:00:01', 'hostname' => 'mikrotik-gw', 'custom_label' => 'Gateway Router Utama', 'is_online' => true, 'is_protected' => true, 'current_rx_bps' => 450_000, 'current_tx_bps' => 320_000],
            ['ip_address' => '192.168.88.10', 'mac_address' => '00:1B:44:11:3A:B7', 'hostname' => 'srv-erp-01', 'custom_label' => 'Server ERP Internal', 'is_online' => true, 'is_protected' => true, 'current_rx_bps' => 4_200_000, 'current_tx_bps' => 2_800_000],
            ['ip_address' => '192.168.88.21', 'mac_address' => 'AC:DE:48:23:45:67', 'hostname' => 'DESKTOP-RIAN', 'custom_label' => 'PC Rian (Desain)', 'is_online' => true, 'is_protected' => false, 'current_rx_bps' => 31_400_000, 'current_tx_bps' => 3_800_000],
            ['ip_address' => '192.168.88.24', 'mac_address' => 'B8:27:EB:9A:11:22', 'hostname' => 'LAPTOP-ANI', 'custom_label' => 'Laptop Bu Ani (Keuangan)', 'is_online' => true, 'is_protected' => false, 'current_rx_bps' => 8_600_000, 'current_tx_bps' => 1_900_000],
            ['ip_address' => '192.168.88.35', 'mac_address' => '4C:CC:6A:55:44:33', 'hostname' => 'MSI-BIMA', 'custom_label' => 'Laptop Bima (Marketing)', 'is_online' => true, 'is_protected' => false, 'dns_bypass_suspected' => true, 'current_rx_bps' => 18_500_000, 'current_tx_bps' => 2_400_000],
            ['ip_address' => '192.168.88.42', 'mac_address' => '90:2B:34:77:88:99', 'hostname' => 'IPHONE-SARI', 'custom_label' => 'HP Sari (Admin Sales)', 'is_online' => true, 'is_protected' => false, 'current_rx_bps' => 12_200_000, 'current_tx_bps' => 1_100_000, 'bandwidth_limit_up' => '5M', 'bandwidth_limit_down' => '10M', 'queue_name' => 'netwatch-192.168.88.42'],
            ['ip_address' => '192.168.88.51', 'mac_address' => 'F4:8E:38:10:20:30', 'hostname' => 'PC-BUDI-OPS', 'custom_label' => 'PC Budi (Operasional)', 'is_online' => true, 'is_protected' => false, 'current_rx_bps' => 5_100_000, 'current_tx_bps' => 1_400_000],
            ['ip_address' => '192.168.88.63', 'mac_address' => '7C:D1:C3:40:50:60', 'hostname' => 'ANDROID-TAMU', 'custom_label' => 'HP Tamu Ruang Rapat', 'is_online' => false, 'is_protected' => false, 'is_blocked' => true, 'blocked_until' => now()->addMinutes(40), 'block_reason' => 'Unduhan P2P berlebihan', 'current_rx_bps' => 0, 'current_tx_bps' => 0],
            ['ip_address' => '192.168.88.70', 'mac_address' => '3C:97:0E:91:82:73', 'hostname' => 'THINKPAD-HRD', 'custom_label' => 'Laptop HRD', 'is_online' => true, 'is_protected' => false, 'current_rx_bps' => 3_400_000, 'current_tx_bps' => 950_000],
            ['ip_address' => '192.168.88.88', 'mac_address' => 'A4:5E:60:12:34:56', 'hostname' => 'MACBOOK-RAHMAD', 'custom_label' => 'Laptop IT Rahmad', 'is_online' => true, 'is_protected' => true, 'current_rx_bps' => 2_900_000, 'current_tx_bps' => 1_200_000],
        ];

        $devices = [];
        foreach ($items as $item) {
            $devices[] = Device::create($item + [
                'router_id' => $router->id,
                'last_seen_at' => $item['is_online'] ? now()->subSeconds(15) : now()->subMinutes(25),
            ]);
        }

        return $devices;
    }

    /**
     * @param  array<int, Device>  $devices
     * @param  array<string, ServiceCategory>  $categories
     */
    private function seedTrafficHistory(Router $router, array $devices, array $categories): void
    {
        // Last 60 minutes (every 2 minutes) for smooth Live & 1-hour charts.
        $rxCounter = 500_000_000_000;
        $txCounter = 120_000_000_000;
        $metrics = [];

        for ($i = 60; $i >= 0; $i--) {
            $time = now()->subMinutes($i);
            $wave = sin($i / 7) * 14_000_000;
            $rxBps = max(8_000_000, (int) (58_000_000 + $wave + ($i < 10 ? 14_000_000 : 0)));
            $txBps = max(3_000_000, (int) (14_000_000 + ($wave / 4)));
            $rxCounter += (int) (($rxBps / 8) * 60);
            $txCounter += (int) (($txBps / 8) * 60);

            foreach (['ether1-isp', 'ether2-lan', 'bridge-office'] as $idx => $iface) {
                $factor = $idx === 0 ? 1.0 : ($idx === 1 ? 0.72 : 0.45);
                $metrics[] = [
                    'router_id' => $router->id,
                    'interface_name' => $iface,
                    'rx_bytes_counter' => (int) ($rxCounter * $factor),
                    'tx_bytes_counter' => (int) ($txCounter * $factor),
                    'rx_bps' => (int) ($rxBps * $factor),
                    'tx_bps' => (int) ($txBps * $factor),
                    'recorded_at' => $time,
                ];
            }
        }
        TrafficMetric::insert($metrics);

        // Hourly aggregates for the past 7 days (supports 24h, 7d, 30d & Reports peak hours).
        $aggregates = [];
        for ($h = 168; $h >= 1; $h--) {
            $bucket = now()->subHours($h)->startOfHour();
            $hour = (int) $bucket->format('G');
            $officePeak = ($hour >= 9 && $hour <= 17) ? 1.6 : 0.45;
            $avgRx = (int) (36_000_000 * $officePeak + (($h * 971_113) % 9_000_000));
            $avgTx = (int) (10_000_000 * $officePeak + (($h * 317_113) % 3_000_000));

            $aggregates[] = [
                'router_id' => $router->id,
                'interface_name' => 'ether1-isp',
                'granularity' => 'hourly',
                'bucket_start' => $bucket,
                'avg_rx_bps' => $avgRx,
                'max_rx_bps' => (int) ($avgRx * 1.35),
                'avg_tx_bps' => $avgTx,
                'max_tx_bps' => (int) ($avgTx * 1.3),
                'total_rx_bytes' => (int) (($avgRx / 8) * 3600),
                'total_tx_bytes' => (int) (($avgTx / 8) * 3600),
                'sample_count' => 60,
                'created_at' => $bucket,
                'updated_at' => $bucket,
            ];
        }
        TrafficAggregate::insert($aggregates);

        // Per-device and per-category samples for Top Users & Reports.
        $devSamples = [];
        $catSamples = [];
        $catList = array_values($categories);

        foreach ($devices as $idx => $device) {
            if ($device->current_rx_bps === 0) {
                continue;
            }
            for ($h = 24; $h >= 0; $h -= 2) {
                $at = now()->subHours($h);
                $rxDelta = (int) (($device->current_rx_bps / 8) * 1800 * (0.7 + (($idx + $h) % 5) * 0.12));
                $txDelta = (int) (($device->current_tx_bps / 8) * 1800 * (0.7 + (($idx + $h) % 4) * 0.1));
                $devSamples[] = [
                    'router_id' => $router->id,
                    'device_id' => $device->id,
                    'rx_bytes_delta' => $rxDelta,
                    'tx_bytes_delta' => $txDelta,
                    'rx_bps' => $device->current_rx_bps,
                    'tx_bps' => $device->current_tx_bps,
                    'recorded_at' => $at,
                ];

                $cat = $catList[$idx % count($catList)];
                $catSamples[] = [
                    'router_id' => $router->id,
                    'service_category_id' => $cat->id,
                    'device_id' => $device->id,
                    'rx_bytes_delta' => $rxDelta,
                    'tx_bytes_delta' => $txDelta,
                    'recorded_at' => $at,
                ];
            }
        }
        DeviceTrafficSample::insert($devSamples);
        CategoryTrafficSample::insert($catSamples);
    }

    /**
     * @param  array<int, Device>  $devices
     * @param  array<string, ServiceCategory>  $categories
     */
    private function seedDomainActivities(Router $router, array $devices, array $categories): void
    {
        $rows = [
            [$devices[2], $categories['download-besar'], 'drive.google.com', false, false, 1_450_000_000, 120_000_000, 24_800_000, 1_800_000, 42, 'active'],
            [$devices[2], $categories['streaming'], 'rr3---sn-2uuxa3vh-jb3e.googlevideo.com', true, false, 480_000_000, 18_000_000, 6_600_000, 320_000, 28, 'active'],
            [$devices[4], $categories['game-online'], 'steamcontent.com', false, false, 920_000_000, 45_000_000, 14_200_000, 900_000, 35, 'active'],
            [$devices[4], $categories['lainnya'], '(domain tidak terpantau)', false, true, 310_000_000, 42_000_000, 4_300_000, 650_000, 19, 'active'],
            [$devices[5], $categories['sosmed'], 'v16-webapp.tiktokcdn.com', true, false, 640_000_000, 34_000_000, 9_800_000, 620_000, 51, 'active'],
            [$devices[3], $categories['lainnya'], 'docs.google.com', false, false, 88_000_000, 24_000_000, 2_100_000, 540_000, 95, 'active'],
            [$devices[6], $categories['streaming'], 'youtube.com', false, false, 315_000_000, 14_000_000, 0, 0, 130, 'ended'],
            [$devices[8], $categories['sosmed'], 'instagram.com', false, false, 175_000_000, 19_000_000, 0, 0, 80, 'ended'],
        ];

        foreach ($rows as [$device, $cat, $domain, $isCdn, $unmonitored, $rx, $tx, $rxBps, $txBps, $minsAgo, $status]) {
            DomainActivity::create([
                'router_id' => $router->id,
                'device_id' => $device->id,
                'service_category_id' => $cat->id,
                'domain' => $domain,
                'is_cdn_estimate' => $isCdn,
                'is_dns_unmonitored' => $unmonitored,
                'rx_bytes' => $rx,
                'tx_bytes' => $tx,
                'rx_bps' => $rxBps,
                'tx_bps' => $txBps,
                'started_at' => now()->subMinutes($minsAgo),
                'last_seen_at' => $status === 'active' ? now()->subSeconds(25) : now()->subMinutes(18),
                'ended_at' => $status === 'ended' ? now()->subMinutes(18) : null,
                'status' => $status,
            ]);
        }
    }

    /**
     * @param  array<int, Device>  $devices
     */
    private function seedDnsBypassAndIsp(Router $router, array $devices): void
    {
        DnsBypassEvent::create([
            'router_id' => $router->id,
            'device_id' => $devices[4]->id,
            'source_ip' => $devices[4]->ip_address,
            'bypass_type' => DnsBypassEvent::TYPE_DOH,
            'target_info' => '1.1.1.1:443 (Cloudflare DoH)',
            'hit_count' => 47,
            'first_detected_at' => now()->subHours(2),
            'last_detected_at' => now()->subMinutes(3),
        ]);

        DnsBypassEvent::create([
            'router_id' => $router->id,
            'device_id' => $devices[5]->id,
            'source_ip' => $devices[5]->ip_address,
            'bypass_type' => DnsBypassEvent::TYPE_PUBLIC_DNS,
            'target_info' => '8.8.8.8:53 (DNS Publik)',
            'hit_count' => 12,
            'first_detected_at' => now()->subHours(5),
            'last_detected_at' => now()->subMinutes(45),
        ]);

        // ISP ping history including one brief outage for proof-to-ISP demo.
        $checks = [];
        for ($i = 24; $i >= 0; $i--) {
            $isOutage = $i >= 14 && $i <= 15;
            foreach (['8.8.8.8', '1.1.1.1'] as $target) {
                $checks[] = [
                    'router_id' => $router->id,
                    'target' => $target,
                    'status' => $isOutage ? 'down' : 'up',
                    'latency_ms' => $isOutage ? null : round(14.5 + (($i * 3) % 12) + ($target === '1.1.1.1' ? 2.1 : 0), 2),
                    'packet_loss_percent' => $isOutage ? 100 : 0,
                    'consecutive_failures' => $isOutage ? 3 : 0,
                    'checked_at' => now()->subMinutes($i * 15),
                ];
            }
        }
        IspLinkCheck::insert($checks);
    }

    private function seedAlertsAndAuditLogs(Router $router, User $admin): void
    {
        $wanRule = AlertRule::where('router_id', $router->id)->where('metric_type', AlertRule::METRIC_WAN_BANDWIDTH)->first();
        $ispRule = AlertRule::where('router_id', $router->id)->where('metric_type', AlertRule::METRIC_ISP_DOWN)->first();

        AlertEvent::insert([
            [
                'router_id' => $router->id,
                'alert_rule_id' => $ispRule?->id,
                'event_type' => 'triggered',
                'severity' => 'critical',
                'title' => 'Link ISP Terputus',
                'message' => 'Target ping 8.8.8.8 dan 1.1.1.1 gagal 3x berturut-turut (packet loss 100%).',
                'current_value' => '100% loss',
                'telegram_status' => 'skipped',
                'telegram_error' => 'Bot Telegram belum dikonfigurasi.',
                'telegram_attempts' => 0,
                'sent_at' => null,
                'created_at' => now()->subHours(3)->subMinutes(45),
            ],
            [
                'router_id' => $router->id,
                'alert_rule_id' => $ispRule?->id,
                'event_type' => 'resolved',
                'severity' => 'info',
                'title' => 'Link ISP Kembali Normal',
                'message' => 'Koneksi ISP pulih dengan latency 16.4 ms.',
                'current_value' => '16.4 ms',
                'telegram_status' => 'skipped',
                'telegram_error' => null,
                'telegram_attempts' => 0,
                'sent_at' => null,
                'created_at' => now()->subHours(3)->subMinutes(30),
            ],
            [
                'router_id' => $router->id,
                'alert_rule_id' => $wanRule?->id,
                'event_type' => 'triggered',
                'severity' => 'warning',
                'title' => 'Bandwidth WAN Melewati Ambang',
                'message' => 'Traffic WAN ether1-isp mencapai 88% kapasitas (88 Mbps dari 100 Mbps).',
                'current_value' => '88%',
                'telegram_status' => 'skipped',
                'telegram_error' => null,
                'telegram_attempts' => 0,
                'sent_at' => null,
                'created_at' => now()->subMinutes(50),
            ],
        ]);

        AuditLog::create([
            'user_id' => $admin->id,
            'actor_name' => $admin->name,
            'actor_role' => $admin->role,
            'action' => 'limit_bandwidth',
            'target_type' => 'device',
            'target_label' => 'HP Sari (Admin Sales) [192.168.88.42]',
            'before_state' => ['up' => null, 'down' => null],
            'after_state' => ['up' => '5M', 'down' => '10M'],
            'result' => 'success',
            'notes' => 'Batas pemakaian streaming sosmed saat jam kerja.',
            'ip_address' => '127.0.0.1',
            'created_at' => now()->subHours(2),
        ]);

        AuditLog::create([
            'user_id' => $admin->id,
            'actor_name' => $admin->name,
            'actor_role' => $admin->role,
            'action' => 'block_device',
            'target_type' => 'device',
            'target_label' => 'HP Tamu Ruang Rapat [192.168.88.63]',
            'before_state' => ['is_blocked' => false],
            'after_state' => ['is_blocked' => true, 'duration_minutes' => 60],
            'result' => 'success',
            'notes' => 'Unduhan P2P berlebihan.',
            'ip_address' => '127.0.0.1',
            'created_at' => now()->subMinutes(20),
        ]);
    }
}
