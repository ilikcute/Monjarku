<?php

namespace App\Services;

use App\Contracts\MikroTikClient;
use App\Models\CategoryTrafficSample;
use App\Models\Device;
use App\Models\DeviceTrafficSample;
use App\Models\DnsBypassEvent;
use App\Models\DomainActivity;
use App\Models\IspLinkCheck;
use App\Models\Router;
use App\Models\ServiceCategory;
use App\Models\TrafficMetric;
use App\Services\MikroTik\RouterOsV6Client;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class PollingService
{
    public function __construct(
        private readonly MikroTikClient $client,
        private readonly BandwidthCalculator $calculator,
        private readonly AlertEvaluatorService $alerts,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Poll a single router safely without overlap.
     *
     * @return array{ok: bool, skipped?: bool, error?: string}
     */
    public function pollRouter(Router $router): array
    {
        $lock = Cache::lock("netwatch:poll:{$router->id}", 55);
        if (! $lock->get()) {
            return ['ok' => false, 'skipped' => true, 'error' => 'Siklus polling sebelumnya masih berjalan.'];
        }

        try {
            $runPoll = function () use ($router): array {
                $now = Carbon::now();

                $resource = $this->client->fetchResource($router);
                $interfaces = $this->client->fetchInterfaces($router);
                // Sub-collectors fail gracefully so device discovery still works even if a RouterOS feature isn't configured yet.
                $dhcpLeases = $this->safeFetch($router, 'dhcp_leases', fn () => $this->client->fetchDhcpLeases($router));
                $arpEntries = $this->safeFetch($router, 'arp_entries', fn () => $this->client->fetchArpEntries($router));
                $queues = $this->safeFetchSimpleQueues($router);
                $connections = $this->safeFetchActiveConnections($router);
                $dnsCache = $this->safeFetch($router, 'dns_cache', fn () => $this->client->fetchDnsCache($router));
                $fwCounters = $this->safeFetch($router, 'firewall_counters', fn () => $this->client->fetchFirewallCounters($router));
                $addressLists = $this->safeFetchAddressLists($router);

                $router->update([
                    'status' => 'online',
                    'cpu_load' => $resource['cpu_load'],
                    'memory_used_mb' => $resource['memory_used_mb'],
                    'memory_total_mb' => $resource['memory_total_mb'],
                    'uptime' => $resource['uptime'],
                    'routeros_version' => $resource['version'],
                    'last_polled_at' => $now,
                    'last_error' => null,
                ]);

                $this->recordInterfaceMetrics($router, $interfaces, $now);
                $devicesByIp = $this->syncDevices($router, $dhcpLeases, $arpEntries, $queues ?? [], $connections ?? [], $now, markMissingOffline: $connections !== null);
                if ($addressLists !== null) {
                    $this->syncAddressListStates($router, $addressLists, $devicesByIp);
                }
                if ($queues !== null) {
                    $this->recordDeviceQueueMetrics($router, $queues, $devicesByIp, $now);
                }
                $queueGroups = $this->client instanceof RouterOsV6Client ? $this->client->lastQueueGroups($router) : null;
                if ($queueGroups !== null) {
                    $this->syncSimpleQueueGroups($router, $queueGroups, $devicesByIp);
                }
                if ($connections !== null) {
                    $this->recordActiveConnectionBandwidthFallback($router, $connections, $queues ?? [], $devicesByIp, $now);
                }
                // Detect DNS bypass before domain mapping so unmonitored traffic is flagged in the same cycle.
                $this->processFirewallCounters($router, $fwCounters, $devicesByIp, $now);
                if ($connections !== null) {
                    $this->detectConnectionDnsBypass($router, $connections, $devicesByIp, $now);
                }
                if ($addressLists !== null) {
                    $this->syncAddressListDnsBypass($router, $addressLists, $devicesByIp, $now);
                }
                $this->clearStaleDnsBypassFlags($router, $addressLists, $devicesByIp, $now);
                $mergedDnsCache = $this->mergeSharedDnsCache($dnsCache);
                $categoryIpMap = $this->mergeSharedCategoryIps($addressLists);
                if ($connections !== null) {
                    $this->syncDomainActivities($router, $connections, $mergedDnsCache, $categoryIpMap, $devicesByIp, $now);
                }
                $allowedComments = $this->client instanceof RouterOsV6Client ? ($this->client->lastAllowedComments($router) ?? []) : [];
                $neighbors = $this->safeFetchNeighbors($router);
                $this->syncDeviceIdentitiesAndTypes($router, $neighbors, $allowedComments, $connections ?? [], $devicesByIp, $now);
                $this->pollIspTargets($router, $now);

                $this->alerts->evaluate($router->fresh());

                return ['ok' => true];
            };

            return $this->client instanceof RouterOsV6Client
                ? $this->client->withReadSession($router, $runPoll)
                : $runPoll();
        } catch (Throwable $e) {
            $router->update([
                'status' => 'offline',
                'last_error' => mb_substr($e->getMessage(), 0, 500),
            ]);

            $this->alerts->evaluate($router->fresh());

            return ['ok' => false, 'error' => $e->getMessage()];
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<int, array{name: string, rx_bytes: int, tx_bytes: int, running: bool}>  $interfaces
     */
    private function recordInterfaceMetrics(Router $router, array $interfaces, Carbon $now): void
    {
        $monitored = $router->monitored_interfaces ?: [];
        $wanInterfaces = $router->wanInterfaces();

        foreach ($interfaces as $iface) {
            if ($monitored !== [] && ! in_array($iface['name'], $monitored, true) && ! in_array($iface['name'], $wanInterfaces, true)) {
                continue;
            }

            $previous = TrafficMetric::query()
                ->where('router_id', $router->id)
                ->where('interface_name', $iface['name'])
                ->orderByDesc('recorded_at')
                ->orderByDesc('id')
                ->first();

            $rxBps = 0;
            $txBps = 0;

            if ($previous) {
                $elapsed = max(1, (int) $previous->recorded_at->diffInSeconds($now));
                $rxDelta = $this->calculator->calculateDeltaBytes($previous->rx_bytes_counter, $iface['rx_bytes']);
                $txDelta = $this->calculator->calculateDeltaBytes($previous->tx_bytes_counter, $iface['tx_bytes']);

                // Counter reset (router reboot) returns null -> skip rate spike per FR-03.
                if ($rxDelta !== null && $txDelta !== null) {
                    $rxBps = $this->calculator->calculateBps($rxDelta, $elapsed);
                    $txBps = $this->calculator->calculateBps($txDelta, $elapsed);
                }
            }

            TrafficMetric::create([
                'router_id' => $router->id,
                'interface_name' => $iface['name'],
                'rx_bytes_counter' => $iface['rx_bytes'],
                'tx_bytes_counter' => $iface['tx_bytes'],
                'rx_bps' => $rxBps,
                'tx_bps' => $txBps,
                'recorded_at' => $now,
            ]);
        }
    }

    /**
     * @param  array<int, array{ip: string, mac: ?string, hostname: ?string, active: bool}>  $dhcpLeases
     * @param  array<int, array{ip: string, mac: ?string, complete: bool}>  $arpEntries
     * @param  array<int, array{name: string, target_ip: string, rx_bytes: int, tx_bytes: int, max_limit_up: ?string, max_limit_down: ?string}>  $queues
     * @param  array<int, array{src_ip: string, dst_ip: string, dst_port: int, protocol: string, rx_bytes: int, tx_bytes: int, tls_host?: ?string}>  $connections
     * @return array<string, Device>
     */
    private function syncDevices(
        Router $router,
        array $dhcpLeases,
        array $arpEntries,
        array $queues,
        array $connections,
        Carbon $now,
        bool $markMissingOffline = true,
    ): array {
        $merged = [];

        foreach ($dhcpLeases as $lease) {
            $merged[$lease['ip']] = [
                'mac' => $lease['mac'],
                'hostname' => $lease['hostname'],
                'online' => $lease['active'],
            ];
        }

        foreach ($arpEntries as $arp) {
            $ip = $arp['ip'];
            $merged[$ip] = [
                'mac' => $merged[$ip]['mac'] ?? $arp['mac'],
                'hostname' => $merged[$ip]['hostname'] ?? null,
                'online' => ($merged[$ip]['online'] ?? false) || $arp['complete'],
            ];
        }

        // Routed/core MikroTik routers often have clients behind L3 switches (no DHCP/ARP on core).
        // Discover host Simple Queues (/32) and active private LAN src_ips so all active office clients appear.
        foreach ($queues as $queue) {
            $ip = $queue['target_ip'];
            $queueHost = str_starts_with(strtolower($queue['name']), 'netwatch-') ? null : $queue['name'];
            $merged[$ip] = [
                'mac' => $merged[$ip]['mac'] ?? null,
                'hostname' => $merged[$ip]['hostname'] ?? $queueHost,
                'online' => ($merged[$ip]['online'] ?? false) || ($queue['rx_bytes'] > 0 || $queue['tx_bytes'] > 0),
            ];
        }

        foreach ($connections as $conn) {
            $ip = $conn['src_ip'];
            if (! $this->isPrivateLanIp($ip)) {
                continue;
            }
            $merged[$ip] = [
                'mac' => $merged[$ip]['mac'] ?? null,
                'hostname' => $merged[$ip]['hostname'] ?? null,
                'online' => true,
            ];
        }

        $existingDevices = Device::where('router_id', $router->id)->get()->keyBy('ip_address');
        $onlineIps = [];
        $devicesByIp = [];

        foreach ($merged as $ip => $info) {
            if ($info['online']) {
                $onlineIps[] = $ip;
            }

            /** @var Device|null $existing */
            $existing = $existingDevices->get($ip);
            $attrs = [
                'is_online' => $info['online'],
            ];
            if ($info['mac']) {
                $attrs['mac_address'] = $info['mac'];
            }
            if ($info['hostname'] && (! $existing || blank($existing->hostname))) {
                $attrs['hostname'] = $info['hostname'];
            }
            if ($info['online']) {
                $attrs['last_seen_at'] = $now;
            }

            $device = $existing
                ? tap($existing)->update($attrs)
                : Device::create($attrs + [
                    'router_id' => $router->id,
                    'ip_address' => $ip,
                    'mac_address' => $info['mac'],
                    'hostname' => $info['hostname'],
                    'last_seen_at' => $info['online'] ? $now : null,
                ]);

            $devicesByIp[$ip] = $device;
        }

        // Mark previously online devices that disappeared from DHCP/ARP/Queues/Connections as offline.
        if ($markMissingOffline) {
            Device::query()
                ->where('router_id', $router->id)
                ->where('is_online', true)
                ->when($onlineIps !== [], fn ($q) => $q->whereNotIn('ip_address', $onlineIps))
                ->update([
                    'is_online' => false,
                    'current_rx_bps' => 0,
                    'current_tx_bps' => 0,
                ]);
        }

        return $devicesByIp;
    }

    /**
     * Estimate live bandwidth from active firewall connections for devices that have no Simple Queue counter.
     *
     * @param  array<int, array{src_ip: string, dst_ip: string, dst_port: int, protocol: string, rx_bytes: int, tx_bytes: int, tls_host?: ?string}>  $connections
     * @param  array<int, array{name: string, target_ip: string, rx_bytes: int, tx_bytes: int, max_limit_up: ?string, max_limit_down: ?string}>  $queues
     * @param  array<string, Device>  $devicesByIp
     */
    private function recordActiveConnectionBandwidthFallback(
        Router $router,
        array $connections,
        array $queues,
        array $devicesByIp,
        Carbon $now,
    ): void {
        $queuedIps = array_fill_keys(array_column($queues, 'target_ip'), true);
        $interval = max(1, $router->polling_interval_seconds);
        $totalsByIp = [];

        foreach ($connections as $conn) {
            $ip = $conn['src_ip'];
            if (isset($queuedIps[$ip]) || ! isset($devicesByIp[$ip])) {
                continue;
            }
            $totalsByIp[$ip] = [
                'rx' => ($totalsByIp[$ip]['rx'] ?? 0) + $conn['rx_bytes'],
                'tx' => ($totalsByIp[$ip]['tx'] ?? 0) + $conn['tx_bytes'],
            ];
        }

        foreach ($totalsByIp as $ip => $totals) {
            $device = $devicesByIp[$ip];
            // Treat first fallback reading as baseline so already-open long connections do not create a false Mbps spike.
            $prevRx = (int) ($device->last_rx_bytes ?? 0);
            $prevTx = (int) ($device->last_tx_bytes ?? 0);
            $hasBaseline = $prevRx > 0 || $prevTx > 0;
            // When active connections close, the summed counter drops; treat negative deltas as 0 to avoid 3x-10x phantom inflation.
            $rxDelta = $hasBaseline ? ($this->calculator->calculateDeltaBytes($prevRx, $totals['rx']) ?? 0) : 0;
            $txDelta = $hasBaseline ? ($this->calculator->calculateDeltaBytes($prevTx, $totals['tx']) ?? 0) : 0;
            $rxBps = $this->calculator->calculateBps($rxDelta, $interval);
            $txBps = $this->calculator->calculateBps($txDelta, $interval);

            $device->update([
                'last_rx_bytes' => $totals['rx'],
                'last_tx_bytes' => $totals['tx'],
                'current_rx_bps' => $rxBps,
                'current_tx_bps' => $txBps,
                'last_seen_at' => $now,
            ]);

            if ($rxDelta > 0 || $txDelta > 0) {
                DeviceTrafficSample::create([
                    'router_id' => $router->id,
                    'device_id' => $device->id,
                    'rx_bytes_delta' => $rxDelta,
                    'tx_bytes_delta' => $txDelta,
                    'rx_bps' => $rxBps,
                    'tx_bps' => $txBps,
                    'recorded_at' => $now,
                ]);
            }
        }
    }

    private function isPrivateLanIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        // Exclude unspecified (0.0.0.0), network (.0), and broadcast (.255) addresses.
        $lastOctet = (int) substr($ip, strrpos($ip, '.') + 1);
        if ($ip === '0.0.0.0' || $lastOctet === 0 || $lastOctet === 255) {
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /**
     * @param  array<int, array{name: string, target_ip: string, rx_bytes: int, tx_bytes: int, max_limit_up: ?string, max_limit_down: ?string}>  $queues
     * @param  array<string, Device>  $devicesByIp
     */
    private function recordDeviceQueueMetrics(Router $router, array $queues, array &$devicesByIp, Carbon $now): void
    {
        $interval = max(1, $router->polling_interval_seconds);

        foreach ($queues as $queue) {
            $ip = $queue['target_ip'];
            $device = $devicesByIp[$ip] ?? Device::firstOrCreate(
                ['router_id' => $router->id, 'ip_address' => $ip],
                ['is_online' => true, 'last_seen_at' => $now]
            );
            $devicesByIp[$ip] = $device;

            $prevRx = (int) ($device->last_rx_bytes ?? 0);
            $prevTx = (int) ($device->last_tx_bytes ?? 0);
            $hasBaseline = $prevRx > 0 || $prevTx > 0;

            // Treat first reading of a queue as counter baseline so weeks of router uptime do not create a false Gbps spike.
            $rxDelta = $hasBaseline ? $this->calculator->calculateDeltaBytes($prevRx, $queue['rx_bytes']) : 0;
            $txDelta = $hasBaseline ? $this->calculator->calculateDeltaBytes($prevTx, $queue['tx_bytes']) : 0;

            $rxBps = $rxDelta !== null ? $this->calculator->calculateBps($rxDelta, $interval) : 0;
            $txBps = $txDelta !== null ? $this->calculator->calculateBps($txDelta, $interval) : 0;

            $device->update([
                'queue_name' => $queue['name'],
                'bandwidth_limit_up' => $queue['max_limit_up'],
                'bandwidth_limit_down' => $queue['max_limit_down'],
                'last_rx_bytes' => $queue['rx_bytes'],
                'last_tx_bytes' => $queue['tx_bytes'],
                'current_rx_bps' => $rxBps,
                'current_tx_bps' => $txBps,
                'last_seen_at' => $now,
            ]);

            if (($rxDelta ?? 0) > 0 || ($txDelta ?? 0) > 0) {
                DeviceTrafficSample::create([
                    'router_id' => $router->id,
                    'device_id' => $device->id,
                    'rx_bytes_delta' => $rxDelta ?? 0,
                    'tx_bytes_delta' => $txDelta ?? 0,
                    'rx_bps' => $rxBps,
                    'tx_bps' => $txBps,
                    'recorded_at' => $now,
                ]);
            }
        }

        // Clear stale single-host Simple Queue limits removed directly on MikroTik.
        $activeQueuedIps = array_values(array_unique(array_column($queues, 'target_ip')));

        Device::query()
            ->where('router_id', $router->id)
            ->when($activeQueuedIps !== [], fn ($q) => $q->whereNotIn('ip_address', $activeQueuedIps))
            ->where(fn ($q) => $q
                ->whereNotNull('queue_name')
                ->orWhereNotNull('bandwidth_limit_up')
                ->orWhereNotNull('bandwidth_limit_down'))
            ->update([
                'queue_name' => null,
                'bandwidth_limit_up' => null,
                'bandwidth_limit_down' => null,
            ]);
    }

    private function isPublicIpv4(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * @param  array<int, array{src_ip: string, dst_ip: string, dst_port: int, reply_src_ip?: ?string, protocol: string, rx_bytes: int, tx_bytes: int, tls_host?: ?string}>  $connections
     * @param  array<string, string>  $dnsCache
     * @param  array<string, string>  $categoryIpMap
     * @param  array<string, Device>  $devicesByIp
     */
    private function syncDomainActivities(
        Router $router,
        array $connections,
        array $dnsCache,
        array $categoryIpMap,
        array $devicesByIp,
        Carbon $now,
    ): void {
        /** @var Collection<int, ServiceCategory> $categories */
        $categories = ServiceCategory::query()->where('is_active', true)->get();
        $categoriesBySlug = $categories->keyBy('slug');
        /** @var ServiceCategory|null $largeDownloadCategory */
        $largeDownloadCategory = $categoriesBySlug->get('download-besar');
        $largeBytesThreshold = (int) config('netwatch.large_download_bytes_threshold', 50 * 1024 * 1024);
        $interval = max(1, $router->polling_interval_seconds);
        $tz = (string) config('netwatch.timezone', 'Asia/Jakarta');
        $todayDate = $now->copy()->timezone($tz)->toDateString();

        $grouped = $this->groupConnectionsByDomain($connections, $dnsCache, $categoryIpMap, $devicesByIp);

        // Preload active sessions in a single query; roll over prior-day sessions at midnight so daily totals stay accurate.
        /** @var Collection<int, DomainActivity> $activeSessionRows */
        $activeSessionRows = DomainActivity::query()
            ->where('router_id', $router->id)
            ->where('status', 'active')
            ->get();

        $activeSessions = collect();
        $rolledSnapshots = [];
        foreach ($activeSessionRows as $row) {
            $rowKey = "{$row->device_id}|{$row->domain}";
            if ($row->started_at->copy()->timezone($tz)->toDateString() !== $todayDate) {
                $hasSnap = $row->last_snapshot_rx_bytes > 0 || $row->last_snapshot_tx_bytes > 0;
                $rolledSnapshots[$rowKey] = [
                    'rx' => $hasSnap ? $row->last_snapshot_rx_bytes : $row->rx_bytes,
                    'tx' => $hasSnap ? $row->last_snapshot_tx_bytes : $row->tx_bytes,
                ];
                $row->update([
                    'status' => 'ended',
                    'ended_at' => $row->last_seen_at,
                    'rx_bps' => 0,
                    'tx_bps' => 0,
                ]);

                continue;
            }
            $activeSessions->put($rowKey, $row);
        }

        foreach ($grouped as $key => $item) {
            $device = $item['device'];
            $domain = $item['domain'];

            /** @var DomainActivity|null $session */
            $session = $activeSessions->get($key);

            if ($session) {
                $hasSnap = $session->last_snapshot_rx_bytes > 0 || $session->last_snapshot_tx_bytes > 0;
                $prevSnapRx = $hasSnap ? $session->last_snapshot_rx_bytes : $session->rx_bytes;
                $prevSnapTx = $hasSnap ? $session->last_snapshot_tx_bytes : $session->tx_bytes;
                $rxDelta = $this->calculator->calculateDeltaBytes($prevSnapRx, $item['rx_bytes']) ?? 0;
                $txDelta = $this->calculator->calculateDeltaBytes($prevSnapTx, $item['tx_bytes']) ?? 0;
                $elapsed = max($interval, (int) $session->last_seen_at->diffInSeconds($now));
                $newRxBytes = $session->rx_bytes + $rxDelta;
                $newTxBytes = $session->tx_bytes + $txDelta;
            } elseif (isset($rolledSnapshots[$key])) {
                // After midnight rollover, count only incremental bytes on connections that stayed open overnight.
                $rxDelta = $this->calculator->calculateDeltaBytes($rolledSnapshots[$key]['rx'], $item['rx_bytes']) ?? 0;
                $txDelta = $this->calculator->calculateDeltaBytes($rolledSnapshots[$key]['tx'], $item['tx_bytes']) ?? 0;
                $elapsed = $interval;
                $newRxBytes = $rxDelta;
                $newTxBytes = $txDelta;
            } else {
                $rxDelta = $item['rx_bytes'];
                $txDelta = $item['tx_bytes'];
                $elapsed = $interval;
                $newRxBytes = $item['rx_bytes'];
                $newTxBytes = $item['tx_bytes'];
            }

            $rxBps = $this->calculator->calculateBps($rxDelta, $elapsed);
            $txBps = $this->calculator->calculateBps($txDelta, $elapsed);

            // Match explicit service category first; only promote generic/unclassified traffic to "Download Besar" (FR-08).
            $totalBytes = $newRxBytes + $newTxBytes;
            $matchedCategory = $item['forced_slug'] !== null
                ? ($categoriesBySlug->get($item['forced_slug']) ?? $this->calculator->matchDomainCategory($domain, $categories))
                : $this->calculator->matchDomainCategory($domain, $categories);

            $isGenericCategory = $matchedCategory === null || $matchedCategory->slug === 'lainnya';
            $category = ($largeDownloadCategory && $isGenericCategory && ($totalBytes >= $largeBytesThreshold || $rxBps >= 20_000_000))
                ? $largeDownloadCategory
                : $matchedCategory;

            if ($session) {
                $session->update([
                    'service_category_id' => $category?->id,
                    'sample_targets' => $item['sample_targets'] ?? $session->sample_targets,
                    'rx_bytes' => $newRxBytes,
                    'tx_bytes' => $newTxBytes,
                    'last_snapshot_rx_bytes' => $item['rx_bytes'],
                    'last_snapshot_tx_bytes' => $item['tx_bytes'],
                    'rx_bps' => $rxBps,
                    'tx_bps' => $txBps,
                    'last_seen_at' => $now,
                ]);
            } else {
                DomainActivity::create([
                    'router_id' => $router->id,
                    'device_id' => $device->id,
                    'service_category_id' => $category?->id,
                    'domain' => $domain,
                    'sample_targets' => $item['sample_targets'],
                    'is_cdn_estimate' => ! $item['unmonitored'] && $this->calculator->isCdnDomain($domain),
                    'is_dns_unmonitored' => $item['unmonitored'],
                    'rx_bytes' => $newRxBytes,
                    'tx_bytes' => $newTxBytes,
                    'last_snapshot_rx_bytes' => $item['rx_bytes'],
                    'last_snapshot_tx_bytes' => $item['tx_bytes'],
                    'rx_bps' => $rxBps,
                    'tx_bps' => $txBps,
                    'started_at' => $now,
                    'last_seen_at' => $now,
                    'status' => 'active',
                ]);
            }

            if ($category && ($rxDelta > 0 || $txDelta > 0)) {
                CategoryTrafficSample::create([
                    'router_id' => $router->id,
                    'service_category_id' => $category->id,
                    'device_id' => $device->id,
                    'rx_bytes_delta' => $rxDelta,
                    'tx_bytes_delta' => $txDelta,
                    'recorded_at' => $now,
                ]);
            }
        }

        $this->endStaleDomainSessions($router, $now);
    }

    /**
     * Resolve each active connection's domain/category via DNS, TLS address-list, game ports, CIDR, or optional PTR
     * and aggregate bytes per [device_id, domain] (FR-09).
     *
     * @param  array<int, array{src_ip: string, dst_ip: string, dst_port: int, reply_src_ip?: ?string, protocol: string, rx_bytes: int, tx_bytes: int, tls_host?: ?string}>  $connections
     * @param  array<string, string>  $dnsCache
     * @param  array<string, string>  $categoryIpMap
     * @param  array<string, Device>  $devicesByIp
     * @return array<string, array{device: Device, domain: string, forced_slug: ?string, unmonitored: bool, sample_targets: ?string, rx_bytes: int, tx_bytes: int}>
     */
    private function groupConnectionsByDomain(
        array $connections,
        array $dnsCache,
        array $categoryIpMap,
        array $devicesByIp,
    ): array {
        $unmatchedMinBytes = (int) config('netwatch.unmatched_wan_min_bytes', 1024 * 1024);
        $ptrEnabled = (bool) config('netwatch.ptr_lookup_enabled', true) && ! app()->runningUnitTests();
        $ptrMaxLookups = max(0, (int) config('netwatch.ptr_max_lookups_per_poll', 8));
        $ptrCache = $ptrEnabled ? (array) Cache::get('netwatch:ptr_cache', []) : [];
        $ptrDirty = false;
        $ptrLookups = 0;
        $ptrDeadline = microtime(true) + 2.5;

        $grouped = [];
        $targetBytesByKey = [];
        foreach ($connections as $conn) {
            $device = $devicesByIp[$conn['src_ip']] ?? null;
            if (! $device) {
                continue;
            }

            $dstIp = $conn['dst_ip'];
            $dstPort = (int) $conn['dst_port'];
            $proto = strtolower((string) ($conn['protocol'] ?? 'tcp'));
            $isPublicDst = $this->isPublicIpv4($dstIp);
            $connTotalBytes = $conn['rx_bytes'] + $conn['tx_bytes'];

            // Skip dropped/blocked WAN attempts (0 reply bytes, or short TCP 443 handshake+ClientHello rejected by Pola A/B).
            if ($isPublicDst && ($conn['rx_bytes'] <= 0 || ($proto === 'tcp' && $dstPort === 443 && $conn['rx_bytes'] < 2048))) {
                continue;
            }

            $isPolaB = $device->access_profile === Device::PROFILE_ONLY_CHAT_GOOGLE && (bool) $device->access_profile_enforced;
            $providerFallback = $isPublicDst ? $this->calculator->matchProviderFallbackCidr($dstIp) : null;
            $isMetaSharedIp = $providerFallback === 'meta-cdn.fbcdn.net';

            $domain = null;
            $forcedSlug = null;
            $unmonitored = false;
            $recordTargetSample = false;

            // Dedicated real-time meeting/messaging ports (WhatsApp 5222/3478, Zoom 8801, Meet 19302) beat shared CDN DNS/category caches.
            if ($isPublicDst && $dstPort !== 443) {
                $domain = $this->calculator->matchRealtimeAppPort($proto, $dstPort);
            }

            if ($domain === null) {
                $domain = ($conn['tls_host'] ?? null) ?: ($dnsCache[$dstIp] ?? null);
            }

            // On enforced Pola B devices (which block FB/IG and allow WhatsApp), shared Meta IPs cached from other users' FB/IG belong to WhatsApp.
            if ($domain === null && isset($categoryIpMap[$dstIp])) {
                if ($isPolaB && $isMetaSharedIp && $categoryIpMap[$dstIp] === 'sosmed') {
                    $domain = 'whatsapp-media.meta';
                    $recordTargetSample = true;
                } else {
                    $forcedSlug = $categoryIpMap[$dstIp];
                    $domain = match ($forcedSlug) {
                        'game-online' => '(game-https)',
                        'streaming' => '(streaming-https)',
                        'sosmed' => '(sosmed-https)',
                        default => '(layanan-https)',
                    };
                    $recordTargetSample = true;
                }
            }

            if ($domain === null && $isPublicDst && $connTotalBytes >= 100 * 1024 && $this->calculator->isGamePort($proto, $dstPort)) {
                $forcedSlug = 'game-online';
                $domain = "game-{$proto}:{$dstPort}";
            }

            if ($domain === null && $isPublicDst) {
                $domain = $this->calculator->matchKnownServiceCidr($dstIp);
            }

            if ($domain === null && $ptrEnabled && $isPublicDst && $connTotalBytes >= 256 * 1024) {
                if (array_key_exists($dstIp, $ptrCache)) {
                    $domain = $ptrCache[$dstIp] ?: null;
                } elseif ($ptrLookups < $ptrMaxLookups && microtime(true) < $ptrDeadline) {
                    $ptrLookups++;
                    $resolved = @gethostbyaddr($dstIp);
                    $host = (is_string($resolved) && $resolved !== '' && $resolved !== $dstIp)
                        ? strtolower(rtrim($resolved, '.'))
                        : '';
                    $ptrCache[$dstIp] = $host;
                    $ptrDirty = true;
                    $domain = $host !== '' ? $host : null;
                }
            }

            if ($domain === null && $providerFallback !== null) {
                $domain = ($isPolaB && $isMetaSharedIp) ? 'whatsapp-media.meta' : $providerFallback;
                $recordTargetSample = true;
            }

            if ($domain === null) {
                if (! $isPublicDst || $connTotalBytes <= 0) {
                    continue;
                }

                if ($device->dns_bypass_suspected) {
                    $domain = '(domain tidak terpantau)';
                    $unmonitored = true;
                    $recordTargetSample = true;
                } elseif ($connTotalBytes >= $unmatchedMinBytes) {
                    $domain = '(trafik-ip-langsung)';
                    $recordTargetSample = true;
                } else {
                    continue;
                }
            }

            // Record only domain host, never URL path/query (FR-09 privacy).
            $domain = strtolower(trim(explode('/', $domain)[0]));
            $key = "{$device->id}|{$domain}";

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'device' => $device,
                    'domain' => $domain,
                    'forced_slug' => $forcedSlug,
                    'unmonitored' => $unmonitored,
                    'sample_targets' => null,
                    'rx_bytes' => 0,
                    'tx_bytes' => 0,
                ];
            } elseif ($grouped[$key]['forced_slug'] === null && $forcedSlug !== null) {
                $grouped[$key]['forced_slug'] = $forcedSlug;
            }
            $grouped[$key]['rx_bytes'] += $conn['rx_bytes'];
            $grouped[$key]['tx_bytes'] += $conn['tx_bytes'];

            if ($recordTargetSample) {
                $endpoint = $dstPort > 0 ? "{$dstIp}:{$dstPort}" : $dstIp;
                $targetBytesByKey[$key][$endpoint] = ($targetBytesByKey[$key][$endpoint] ?? 0) + $connTotalBytes;
            }
        }

        foreach ($targetBytesByKey as $key => $endpoints) {
            arsort($endpoints);
            $grouped[$key]['sample_targets'] = mb_substr(implode(', ', array_slice(array_keys($endpoints), 0, 3)), 0, 250);
        }

        if ($ptrDirty) {
            // shortcut: cap PTR cache at 4000 IPs in Laravel cache; move to DB table if >20 routers.
            if (count($ptrCache) > 4000) {
                $ptrCache = array_slice($ptrCache, -4000, null, true);
            }
            Cache::put('netwatch:ptr_cache', $ptrCache, Carbon::now()->addHours(24));
        }

        return $grouped;
    }

    /**
     * End active domain sessions not seen for more than N minutes (default 5 min per FR-09).
     */
    private function endStaleDomainSessions(Router $router, Carbon $now): void
    {
        $cutoff = $now->copy()->subMinutes(max(1, $router->session_timeout_minutes));
        /** @var Collection<int, DomainActivity> $staleSessions */
        $staleSessions = DomainActivity::query()
            ->where('router_id', $router->id)
            ->where('status', 'active')
            ->where('last_seen_at', '<', $cutoff)
            ->get();

        foreach ($staleSessions as $stale) {
            $stale->update([
                'status' => 'ended',
                'ended_at' => $stale->last_seen_at,
                'rx_bps' => 0,
                'tx_bps' => 0,
            ]);
        }
    }

    /**
     * @param  array<int, array{comment: string, bytes: int, packets: int, src_ip: ?string, dst_address: ?string}>  $counters
     * @param  array<string, Device>  $devicesByIp
     */
    private function processFirewallCounters(
        Router $router,
        array $counters,
        array $devicesByIp,
        Carbon $now,
    ): void {
        $categoriesByComment = ServiceCategory::query()
            ->whereNotNull('firewall_rule_comment')
            ->get()
            ->keyBy('firewall_rule_comment');

        foreach ($counters as $counter) {
            $comment = $counter['comment'];

            // DNS Bypass detection (FR-10)
            $bypassType = match (true) {
                str_contains($comment, 'bypass-dot') => DnsBypassEvent::TYPE_DOT,
                str_contains($comment, 'bypass-doh') => DnsBypassEvent::TYPE_DOH,
                str_contains($comment, 'bypass-public-dns') => DnsBypassEvent::TYPE_PUBLIC_DNS,
                default => null,
            };

            if ($bypassType !== null && $counter['packets'] > 0 && $counter['src_ip']) {
                $device = $devicesByIp[$counter['src_ip']] ?? Device::where('router_id', $router->id)
                    ->where('ip_address', $counter['src_ip'])
                    ->first();

                $this->recordDnsBypass(
                    $router,
                    $device,
                    $counter['src_ip'],
                    $bypassType,
                    $counter['dst_address'],
                    $counter['packets'],
                    $now,
                );

                continue;
            }

            // Firewall counter per category (FR-08) — ignore catch-all rules without a matcher (dst-address-list/tls-host/dst-port).
            $category = $categoriesByComment->get($comment);
            if ($category && $counter['bytes'] > 0 && ($counter['has_matcher'] ?? true)) {
                $cacheKey = "netwatch:fw_counter:{$router->id}:{$comment}";
                $prevBytes = (int) Cache::get($cacheKey, 0);
                Cache::put($cacheKey, $counter['bytes'], now()->addDay());

                $delta = $prevBytes > 0 ? $this->calculator->calculateDeltaBytes($prevBytes, $counter['bytes']) : null;
                if ($delta !== null && $delta > 0) {
                    CategoryTrafficSample::create([
                        'router_id' => $router->id,
                        'service_category_id' => $category->id,
                        'device_id' => null,
                        'rx_bytes_delta' => $delta,
                        'tx_bytes_delta' => 0,
                        'recorded_at' => $now,
                    ]);
                }
            }
        }
    }

    /**
     * Detect per-device DNS bypass directly from active connection destinations (Port 53/853/known DoH).
     *
     * @param  array<int, array{src_ip: string, dst_ip: string, dst_port: int, reply_src_ip?: ?string, protocol: string, rx_bytes: int, tx_bytes: int, tls_host?: ?string}>  $connections
     * @param  array<string, Device>  $devicesByIp
     */
    private function detectConnectionDnsBypass(
        Router $router,
        array $connections,
        array $devicesByIp,
        Carbon $now,
    ): void {
        $knownDohIps = config('netwatch.doh_server_ips', ['1.1.1.1', '1.0.0.1', '8.8.8.8', '8.8.4.4', '9.9.9.9', '149.112.112.112']);
        $trustedDns = array_fill_keys(config('netwatch.trusted_dns_servers', []), true);

        foreach ($connections as $conn) {
            // Skip router's own upstream DNS queries and non-LAN source IPs.
            if ($conn['src_ip'] === $router->host || ! $this->isPrivateLanIp($conn['src_ip'])) {
                continue;
            }

            // Internal/private DNS servers (e.g. office AD DNS) are never public DNS bypasses.
            if (! $this->isPublicIpv4($conn['dst_ip'])) {
                continue;
            }

            $device = $devicesByIp[$conn['src_ip']] ?? null;
            $isTrustedDnsResolver = isset($trustedDns[$conn['src_ip']]) || ($device !== null && $device->is_protected);
            $replySrcIp = $conn['reply_src_ip'] ?? null;
            // MikroTik dstnat redirect answers port 53 locally (reply-src-address is the router/private IP).
            $redirectedLocally = is_string($replySrcIp) && $replySrcIp !== '' && ! $this->isPublicIpv4($replySrcIp);
            $hasReply = $conn['rx_bytes'] > 0;

            $bypassType = match (true) {
                $conn['dst_port'] === 853 && $hasReply => DnsBypassEvent::TYPE_DOT,
                $conn['dst_port'] === 53 && $conn['dst_ip'] !== $router->host && ! $redirectedLocally && ! isset($trustedDns[$conn['dst_ip']]) && ! $isTrustedDnsResolver => DnsBypassEvent::TYPE_PUBLIC_DNS,
                $conn['dst_port'] === 443 && $hasReply && in_array($conn['dst_ip'], $knownDohIps, true) => DnsBypassEvent::TYPE_DOH,
                default => null,
            };

            if ($bypassType === null) {
                continue;
            }

            $this->recordDnsBypass(
                $router,
                $device,
                $conn['src_ip'],
                $bypassType,
                "{$conn['dst_ip']}:{$conn['dst_port']}",
                1,
                $now,
                increment: true,
            );
        }
    }

    /**
     * Record per-device DoH/DoT bypass offenders captured by MikroTik firewall address-list (nw-dns-bypass).
     *
     * @param  array<string, array<int, string>>  $addressLists
     * @param  array<string, Device>  $devicesByIp
     */
    private function syncAddressListDnsBypass(
        Router $router,
        array $addressLists,
        array $devicesByIp,
        Carbon $now,
    ): void {
        $trustedDns = array_fill_keys(config('netwatch.trusted_dns_servers', []), true);

        foreach ($addressLists[RouterOsV6Client::DNS_BYPASS_LIST_NAME] ?? [] as $ip) {
            if ($ip === $router->host || isset($trustedDns[$ip]) || ! $this->isPrivateLanIp($ip)) {
                continue;
            }

            $device = $devicesByIp[$ip] ?? null;
            if ($device !== null && $device->is_protected) {
                continue;
            }

            $this->recordDnsBypass(
                $router,
                $device,
                $ip,
                DnsBypassEvent::TYPE_DOH,
                'MikroTik DoH/DoT Filter (nw-dns-bypass)',
                1,
                $now,
                increment: false,
                refreshHourly: true,
            );
        }
    }

    /**
     * Automatically clear dns_bypass_suspected on protected devices or devices with no bypass activity in 24h.
     *
     * @param  array<string, array<int, string>>|null  $addressLists
     * @param  array<string, Device>  $devicesByIp
     */
    private function clearStaleDnsBypassFlags(
        Router $router,
        ?array $addressLists,
        array &$devicesByIp,
        Carbon $now,
    ): void {
        $liveBypassSet = array_fill_keys($addressLists[RouterOsV6Client::DNS_BYPASS_LIST_NAME] ?? [], true);
        $recentBypassIps = array_fill_keys(
            DnsBypassEvent::query()
                ->where('router_id', $router->id)
                ->where('last_detected_at', '>=', $now->copy()->subHours(24))
                ->pluck('source_ip')
                ->all(),
            true
        );

        /** @var Collection<int, Device> $flaggedDevices */
        $flaggedDevices = Device::query()
            ->where('router_id', $router->id)
            ->where('dns_bypass_suspected', true)
            ->get();

        foreach ($flaggedDevices as $device) {
            $stillActive = ! $device->is_protected
                && (isset($liveBypassSet[$device->ip_address]) || isset($recentBypassIps[$device->ip_address]));

            if (! $stillActive) {
                $device->update(['dns_bypass_suspected' => false]);
                if (isset($devicesByIp[$device->ip_address])) {
                    $devicesByIp[$device->ip_address]->dns_bypass_suspected = false;
                }
            }
        }
    }

    /**
     * Maintain a shared 24h rolling IP -> domain cache across all routers so short-TTL DNS records
     * and lookups resolved through a central office DNS server remain visible on every router.
     *
     * @param  array<string, string>  $freshDnsCache
     * @return array<string, string>
     */
    private function mergeSharedDnsCache(array $freshDnsCache): array
    {
        $nowTs = time();
        $cutoff = $nowTs - 86400;
        $maxEntries = max(500, (int) config('netwatch.shared_dns_cache_max_entries', 10000));

        /** @var array<string, array{d: string, t: int}> $stored */
        $stored = (array) Cache::get('netwatch:shared_dns_cache', []);
        $dirty = false;

        foreach ($stored as $ip => $entry) {
            if (! is_array($entry) || ($entry['t'] ?? 0) < $cutoff) {
                unset($stored[$ip]);
                $dirty = true;
            }
        }

        foreach ($freshDnsCache as $ip => $domain) {
            if ($ip === '' || $domain === '') {
                continue;
            }
            $stored[$ip] = ['d' => $domain, 't' => $nowTs];
            $dirty = true;
        }

        if ($dirty) {
            // shortcut: single rolling Laravel cache entry capped at 10k IPs; move to Redis/DB table if >20 routers.
            if (count($stored) > $maxEntries) {
                uasort($stored, static fn (array $a, array $b): int => ($b['t'] ?? 0) <=> ($a['t'] ?? 0));
                $stored = array_slice($stored, 0, $maxEntries, true);
            }
            Cache::put('netwatch:shared_dns_cache', $stored, now()->addHours(24));
        }

        $flat = [];
        foreach ($stored as $ip => $entry) {
            $flat[$ip] = (string) $entry['d'];
        }

        return $flat;
    }

    /**
     * Merge MikroTik TLS-SNI category address-lists (nw-cat-game/streaming/sosmed) across routers with a 2h rolling TTL.
     *
     * @param  array<string, array<int, string>>|null  $addressLists
     * @return array<string, string>
     */
    private function mergeSharedCategoryIps(?array $addressLists): array
    {
        $nowTs = time();
        $cutoff = $nowTs - 7200;

        /** @var array<string, array{s: string, t: int}> $stored */
        $stored = (array) Cache::get('netwatch:shared_cat_ips', []);
        $dirty = false;

        foreach ($stored as $ip => $entry) {
            if (! is_array($entry) || ($entry['t'] ?? 0) < $cutoff) {
                unset($stored[$ip]);
                $dirty = true;
            }
        }

        if ($addressLists !== null) {
            // Apply reverse priority so game-online > streaming > sosmed when an IP matches multiple lists.
            foreach (array_reverse(RouterOsV6Client::CATEGORY_LISTS, true) as $slug => $listName) {
                foreach ($addressLists[$listName] ?? [] as $ip) {
                    if ($ip === '') {
                        continue;
                    }
                    $stored[$ip] = ['s' => $slug, 't' => $nowTs];
                    $dirty = true;
                }
            }
        }

        if ($dirty) {
            if (count($stored) > 5000) {
                uasort($stored, static fn (array $a, array $b): int => ($b['t'] ?? 0) <=> ($a['t'] ?? 0));
                $stored = array_slice($stored, 0, 5000, true);
            }
            Cache::put('netwatch:shared_cat_ips', $stored, now()->addHours(2));
        }

        $flat = [];
        foreach ($stored as $ip => $entry) {
            $flat[$ip] = (string) $entry['s'];
        }

        return $flat;
    }

    private function recordDnsBypass(
        Router $router,
        ?Device $device,
        string $sourceIp,
        string $bypassType,
        ?string $targetInfo,
        int $hits,
        Carbon $now,
        bool $increment = false,
        bool $refreshHourly = false,
    ): void {
        $existing = DnsBypassEvent::query()
            ->where('router_id', $router->id)
            ->where('source_ip', $sourceIp)
            ->where('bypass_type', $bypassType)
            ->first();

        if ($existing) {
            $hourlyDue = $refreshHourly
                && ($existing->last_detected_at === null || $existing->last_detected_at->lte($now->copy()->subMinutes(55)));
            $newCount = ($increment || $hourlyDue) ? ($existing->hit_count + $hits) : max($existing->hit_count, $hits);

            if ($newCount > $existing->hit_count) {
                $existing->update([
                    'hit_count' => $newCount,
                    'target_info' => $targetInfo ?: $existing->target_info,
                    'last_detected_at' => $now,
                ]);
            }
        } else {
            DnsBypassEvent::create([
                'router_id' => $router->id,
                'device_id' => $device?->id,
                'source_ip' => $sourceIp,
                'bypass_type' => $bypassType,
                'target_info' => $targetInfo,
                'hit_count' => $hits,
                'first_detected_at' => $now,
                'last_detected_at' => $now,
            ]);

            $this->audit->record(
                actor: null,
                action: 'detect_dns_bypass',
                targetType: 'device',
                targetLabel: $device ? "{$device->displayName()} [{$sourceIp}]" : $sourceIp,
                afterState: ['bypass_type' => $bypassType, 'target' => $targetInfo],
                notes: 'Terdeteksi perangkat menghindari DNS router (informasional, tidak diblokir otomatis).'
            );
        }

        if ($device && ! $device->dns_bypass_suspected) {
            $device->update(['dns_bypass_suspected' => true]);
        }
    }

    /**
     * @template T of array
     *
     * @param  callable(): T  $fetcher
     * @return array<mixed>
     */
    private function safeFetch(Router $router, string $label, callable $fetcher): array
    {
        try {
            return $fetcher();
        } catch (Throwable $e) {
            Log::warning("NetWatch polling sub-collector [{$label}] gagal untuk router {$router->name}: {$e->getMessage()}");

            return [];
        }
    }

    /**
     * Retry once on transient RouterOS v6 conntrack race ("no such item (4)") and return null on failure
     * so devices are never falsely marked offline during a partial collector glitch.
     *
     * @return array<int, array{src_ip: string, dst_ip: string, dst_port: int, reply_src_ip?: ?string, protocol: string, rx_bytes: int, tx_bytes: int, tls_host?: ?string}>|null
     */
    private function safeFetchActiveConnections(Router $router): ?array
    {
        $limit = max(1, (int) ($router->connection_read_limit ?: config('netwatch.default_connection_read_limit', 4000)));

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                return $this->client->fetchActiveConnections($router, $limit);
            } catch (Throwable $e) {
                if ($attempt === 0 && str_contains(strtolower($e->getMessage()), 'no such item')) {
                    continue;
                }
                Log::warning("NetWatch polling sub-collector [active_connections] gagal untuk router {$router->name}: {$e->getMessage()}");

                return null;
            }
        }

        return null;
    }

    /**
     * Returns null on error so two-way sync never clears DB queue limits when RouterOS read fails.
     *
     * @return array<int, array{name: string, target_ip: string, rx_bytes: int, tx_bytes: int, max_limit_up: ?string, max_limit_down: ?string}>|null
     */
    private function safeFetchSimpleQueues(Router $router): ?array
    {
        try {
            return $this->client->fetchSimpleQueues($router);
        } catch (Throwable $e) {
            Log::warning("NetWatch polling sub-collector [simple_queues] gagal untuk router {$router->name}: {$e->getMessage()}");

            return null;
        }
    }

    /**
     * Returns null on error so two-way sync never clears DB state when RouterOS read fails.
     *
     * @return array<string, array<int, string>>|null
     */
    private function safeFetchAddressLists(Router $router): ?array
    {
        $lists = array_merge(
            [
                RouterOsV6Client::BLOCK_LIST_NAME,
                RouterOsV6Client::ALLOWED_INTERNET_LIST_NAME,
                RouterOsV6Client::DNS_BYPASS_LIST_NAME,
            ],
            array_values(RouterOsV6Client::PROFILE_LISTS),
            array_values(RouterOsV6Client::CATEGORY_LISTS),
            RouterOsV6Client::ISP_PIN_LISTS,
        );

        try {
            return $this->client->fetchAddressListIps($router, $lists);
        } catch (Throwable $e) {
            Log::warning("NetWatch polling sub-collector [address_lists] gagal untuk router {$router->name}: {$e->getMessage()}");

            return null;
        }
    }

    /**
     * Reconcile DB blocked & access_profile flags with live MikroTik firewall address-lists (two-way sync).
     *
     * @param  array<string, array<int, string>>  $addressLists
     * @param  array<string, Device>  $devicesByIp
     */
    private function syncAddressListStates(Router $router, array $addressLists, array &$devicesByIp): void
    {
        $blockedSet = array_fill_keys($addressLists[RouterOsV6Client::BLOCK_LIST_NAME] ?? [], true);
        $allowedSet = array_fill_keys($addressLists[RouterOsV6Client::ALLOWED_INTERNET_LIST_NAME] ?? [], true);
        $polaASet = array_fill_keys($addressLists[RouterOsV6Client::PROFILE_LISTS[Device::PROFILE_BLOCK_GAME_SOSMED]] ?? [], true);
        $polaBSet = array_fill_keys($addressLists[RouterOsV6Client::PROFILE_LISTS[Device::PROFILE_ONLY_CHAT_GOOGLE]] ?? [], true);
        $ispPinByIp = [];
        foreach (RouterOsV6Client::ISP_PIN_LISTS as $pinList) {
            foreach ($addressLists[$pinList] ?? [] as $pinnedIp) {
                $ispPinByIp[$pinnedIp] ??= $pinList;
            }
        }

        $devices = Device::query()->where('router_id', $router->id)->get()->keyBy('ip_address');

        // Also register offline IPs that exist in router whitelist/profile/block/pin lists so cross-router duplicates are never missed.
        $configuredIps = array_keys($allowedSet + $blockedSet + $polaASet + $polaBSet + $ispPinByIp);
        foreach ($configuredIps as $ip) {
            if (! $devices->has($ip) && $this->isPrivateLanIp($ip)) {
                $created = Device::create([
                    'router_id' => $router->id,
                    'ip_address' => $ip,
                    'is_online' => false,
                ]);
                $devices->put($ip, $created);
                $devicesByIp[$ip] = $created;
            }
        }

        foreach ($devices as $device) {
            $ip = $device->ip_address;
            $updates = [];

            $liveAllowed = isset($allowedSet[$ip]);
            if ($liveAllowed !== (bool) $device->is_internet_allowed) {
                $updates['is_internet_allowed'] = $liveAllowed;
            }

            $livePinList = $ispPinByIp[$ip] ?? null;
            if ($livePinList !== $device->isp_pin_list) {
                $updates['isp_pin_list'] = $livePinList;
            }

            $liveBlocked = isset($blockedSet[$ip]);
            if ($liveBlocked !== (bool) $device->is_blocked) {
                $updates['is_blocked'] = $liveBlocked;
                if ($liveBlocked) {
                    $updates['block_reason'] = $device->block_reason ?: 'Sinkron dari address-list MikroTik';
                } else {
                    $updates['blocked_until'] = null;
                    $updates['block_reason'] = null;
                }
            }

            $liveProfile = isset($polaBSet[$ip])
                ? Device::PROFILE_ONLY_CHAT_GOOGLE
                : (isset($polaASet[$ip]) ? Device::PROFILE_BLOCK_GAME_SOSMED : Device::PROFILE_NORMAL);

            if ($liveProfile !== Device::PROFILE_NORMAL) {
                if ($device->access_profile !== $liveProfile || ! $device->access_profile_enforced) {
                    $updates['access_profile'] = $liveProfile;
                    $updates['access_profile_enforced'] = true;
                    if ($device->access_profile !== $liveProfile && blank($device->access_profile_reason)) {
                        $updates['access_profile_reason'] = 'Sinkron dari address-list MikroTik';
                    }
                }
            } elseif (
                $device->access_profile !== Device::PROFILE_NORMAL
                && ($device->access_profile_schedule !== Device::SCHEDULE_WORK_HOURS || $device->access_profile_enforced)
            ) {
                // Keep scheduled work-hours profiles intact while intentionally relaxed outside work hours.
                $updates['access_profile'] = Device::PROFILE_NORMAL;
                $updates['access_profile_schedule'] = Device::SCHEDULE_ALWAYS;
                $updates['access_profile_enforced'] = false;
                $updates['access_profile_reason'] = null;
            }

            if ($updates !== []) {
                $device->update($updates);
                if (isset($devicesByIp[$ip])) {
                    $devicesByIp[$ip]->fill($updates);
                }
            }
        }
    }

    /**
     * Sync manual MikroTik Simple Queue group membership (e.g. "1.1 VIP & Server") onto devices.
     *
     * @param  array<string, string>  $queueGroups
     * @param  array<string, Device>  $devicesByIp
     */
    private function syncSimpleQueueGroups(Router $router, array $queueGroups, array &$devicesByIp): void
    {
        foreach (Device::query()->where('router_id', $router->id)->get() as $device) {
            $liveGroup = $queueGroups[$device->ip_address] ?? null;
            if ($device->simple_queue_group !== $liveGroup) {
                $device->update(['simple_queue_group' => $liveGroup]);
                if (isset($devicesByIp[$device->ip_address])) {
                    $devicesByIp[$device->ip_address]->simple_queue_group = $liveGroup;
                }
            }
        }
    }

    /**
     * @return array<int, array{ip: string, mac: ?string, identity: ?string, platform: ?string, board: ?string, system_description: ?string}>
     */
    private function safeFetchNeighbors(Router $router): array
    {
        if (! $this->client instanceof RouterOsV6Client) {
            return [];
        }

        try {
            return $this->client->fetchNeighbors($router);
        } catch (Throwable $e) {
            Log::warning("NetWatch polling sub-collector [neighbors] gagal untuk router {$router->name}: {$e->getMessage()}");

            return [];
        }
    }

    /**
     * Enrich device hostnames/MAC/models and classify device types using priority:
     * Manual Admin (preserved) > L2 Neighbor (LLDP/CDP/MNDP) > MikroTik ALLOWED-INTERNET comment > Strict OS domain estimate.
     *
     * @param  array<int, array{ip: string, mac: ?string, identity: ?string, platform: ?string, board: ?string, system_description: ?string}>  $neighbors
     * @param  array<string, string>  $allowedComments
     * @param  array<int, array{src_ip: string, dst_ip: string, dst_port: int, reply_src_ip?: ?string, protocol: string, rx_bytes: int, tx_bytes: int, tls_host?: ?string}>  $connections
     * @param  array<string, Device>  $devicesByIp
     */
    private function syncDeviceIdentitiesAndTypes(
        Router $router,
        array $neighbors,
        array $allowedComments,
        array $connections,
        array &$devicesByIp,
        Carbon $now,
    ): void {
        /** @var Collection<string, Device> $devices */
        $devices = Device::query()->where('router_id', $router->id)->get()->keyBy('ip_address');

        // Priority 2: Live L2 Neighbors (Managed Switch, Router, MikroTik AP, and LLDP MAC enrichment).
        if ($neighbors !== []) {
            $otherRouterIps = array_fill_keys(
                Device::query()->where('router_id', '!=', $router->id)->pluck('ip_address')->all(),
                true
            );

            foreach ($neighbors as $neighbor) {
                $ip = $neighbor['ip'];
                if ($ip === $router->host || ! $this->isPrivateLanIp($ip)) {
                    continue;
                }

                [$type, $model] = $this->classifyNeighbor($neighbor);
                /** @var Device|null $device */
                $device = $devices->get($ip);

                if (! $device) {
                    // Only register an unseen L2 neighbor once (avoid triplicating shared switches across all 3 routers).
                    if ($type === null || isset($otherRouterIps[$ip])) {
                        continue;
                    }
                    $device = Device::create([
                        'router_id' => $router->id,
                        'ip_address' => $ip,
                        'mac_address' => $neighbor['mac'],
                        'hostname' => $neighbor['identity'],
                        'device_type' => $type,
                        'device_type_source' => Device::TYPE_SOURCE_NEIGHBOR,
                        'device_model' => $model,
                        'is_online' => true,
                        'last_seen_at' => $now,
                    ]);
                    $devices->put($ip, $device);
                    $devicesByIp[$ip] = $device;

                    continue;
                }

                $updates = [];
                if (blank($device->mac_address) && filled($neighbor['mac'])) {
                    $updates['mac_address'] = $neighbor['mac'];
                }
                if (blank($device->hostname) && filled($neighbor['identity'])) {
                    $updates['hostname'] = $neighbor['identity'];
                }
                if (filled($model) && $device->device_model !== $model) {
                    $updates['device_model'] = $model;
                }
                if ($type !== null && $device->device_type_source !== Device::TYPE_SOURCE_MANUAL) {
                    if ($device->device_type !== $type || $device->device_type_source !== Device::TYPE_SOURCE_NEIGHBOR) {
                        $updates['device_type'] = $type;
                        $updates['device_type_source'] = Device::TYPE_SOURCE_NEIGHBOR;
                    }
                }
                if ($updates !== []) {
                    $device->update($updates);
                    if (isset($devicesByIp[$ip])) {
                        $devicesByIp[$ip]->fill($updates);
                    }
                }
            }
        }

        // Priority 3: ALLOWED-INTERNET comments from MikroTik (hostname backfill + deterministic keyword classification).
        foreach ($devices as $ip => $device) {
            $comment = $allowedComments[$ip] ?? null;
            $updates = [];

            if ($comment !== null && blank($device->hostname)) {
                $updates['hostname'] = $comment;
            }

            $lockedSource = in_array($device->device_type_source, [Device::TYPE_SOURCE_MANUAL, Device::TYPE_SOURCE_NEIGHBOR], true);
            if (! $lockedSource) {
                $labelSource = $comment ?? $device->hostname;
                $commentType = $this->classifyFromLabel($labelSource, $device->simple_queue_group);
                if ($commentType !== null && ($device->device_type !== $commentType || $device->device_type_source !== Device::TYPE_SOURCE_COMMENT)) {
                    $updates['device_type'] = $commentType;
                    $updates['device_type_source'] = Device::TYPE_SOURCE_COMMENT;
                } elseif ($commentType === null && $device->device_type_source === Device::TYPE_SOURCE_COMMENT) {
                    $updates['device_type'] = null;
                    $updates['device_type_source'] = null;
                }
            }

            if ($updates !== []) {
                $device->update($updates);
                if (isset($devicesByIp[$ip])) {
                    $devicesByIp[$ip]->fill($updates);
                }
            }
        }

        // Priority 4: Strict OS/IoT domain fingerprint estimate (single batch query, never overwrites higher sources).
        $eligible = $devices->filter(fn (Device $d) => $d->device_type_source === null || $d->device_type_source === Device::TYPE_SOURCE_DOMAIN);
        if ($eligible->isEmpty()) {
            return;
        }

        $connCountByIp = [];
        foreach ($connections as $conn) {
            $src = $conn['src_ip'];
            $connCountByIp[$src] = ($connCountByIp[$src] ?? 0) + 1;
        }

        $domainsByDeviceId = [];
        $rows = DomainActivity::query()
            ->where('router_id', $router->id)
            ->whereIn('device_id', $eligible->pluck('id')->all())
            ->where('last_seen_at', '>=', $now->copy()->subDays(7))
            ->select(['device_id', 'domain'])
            ->distinct()
            ->get();

        foreach ($rows as $row) {
            $domainsByDeviceId[(int) $row->device_id][] = strtolower((string) $row->domain);
        }

        foreach ($eligible as $device) {
            $domains = $domainsByDeviceId[(int) $device->id] ?? [];
            $connCount = $connCountByIp[$device->ip_address] ?? 0;
            $estimated = $this->classifyFromDomains($domains, $connCount);

            if ($estimated !== null && ($device->device_type !== $estimated || $device->device_type_source !== Device::TYPE_SOURCE_DOMAIN)) {
                $device->update([
                    'device_type' => $estimated,
                    'device_type_source' => Device::TYPE_SOURCE_DOMAIN,
                ]);
                if (isset($devicesByIp[$device->ip_address])) {
                    $devicesByIp[$device->ip_address]->fill([
                        'device_type' => $estimated,
                        'device_type_source' => Device::TYPE_SOURCE_DOMAIN,
                    ]);
                }
            } elseif ($estimated === null && $device->device_type_source === Device::TYPE_SOURCE_DOMAIN) {
                $device->update([
                    'device_type' => null,
                    'device_type_source' => null,
                ]);
                if (isset($devicesByIp[$device->ip_address])) {
                    $devicesByIp[$device->ip_address]->fill([
                        'device_type' => null,
                        'device_type_source' => null,
                    ]);
                }
            }
        }
    }

    /**
     * @param  array{ip: string, mac: ?string, identity: ?string, platform: ?string, board: ?string, system_description: ?string}  $neighbor
     * @return array{0: ?string, 1: ?string}
     */
    private function classifyNeighbor(array $neighbor): array
    {
        $platform = (string) ($neighbor['platform'] ?? '');
        $board = (string) ($neighbor['board'] ?? '');
        $identity = (string) ($neighbor['identity'] ?? '');
        $sysDesc = (string) ($neighbor['system_description'] ?? '');

        $model = null;
        if (strcasecmp($platform, 'MikroTik') === 0 && $board !== '') {
            $model = "MikroTik {$board}";
        } elseif ($sysDesc !== '') {
            $cleanDesc = preg_replace('/(,?\s*revision\b.*|\s*Software Version\b.*|\s*Copyright\b.*)$/i', '', $sysDesc) ?? $sysDesc;
            $model = mb_substr(trim($cleanDesc), 0, 120) ?: null;
        } elseif ($board !== '') {
            $model = mb_substr($board, 0, 120);
        }

        $haystack = strtolower(trim("{$platform} {$board} {$identity} {$sysDesc}"));
        if ($haystack === '') {
            return [null, $model];
        }

        $type = match (true) {
            (bool) preg_match('/\b(switch|sw[_-]|crs\d|css\d|catalyst|procurve|disti)\b/i', $haystack) => Device::TYPE_SWITCH,
            (bool) preg_match('/\b(rb951|rb941|hap|cap|wap|audience|unifi|uap|eap\d|wifi|2hnd|5ac)\b/i', $haystack) => Device::TYPE_ACCESS_POINT,
            str_contains($haystack, 'mikrotik') || (bool) preg_match('/\b(router|ccr\d|rb\d{3,4}|gateway)\b/i', $haystack) => Device::TYPE_ROUTER,
            default => null,
        };

        return [$type, $model];
    }

    private function classifyFromLabel(?string $label, ?string $queueGroup): ?string
    {
        $text = trim((string) $label);
        $group = strtolower(trim((string) $queueGroup));

        if ($text !== '') {
            $isStaffWorkstation = (bool) preg_match('/\b(adm|spv|mgr|pc|laptop|komputer|desktop|nb|notebook|staff|staf)\b/i', $text);
            $matched = match (true) {
                (bool) preg_match('/\b(dvr|nvr)\b/i', $text) => Device::TYPE_CCTV,
                (bool) preg_match('/\b(server|svr|nas|iis|virtual|vm|esxi|proxmox|erp|db|dns|backup)\b/i', $text) => Device::TYPE_SERVER,
                (bool) preg_match('/\b(switch|switch\s*hub)\b/i', $text) => Device::TYPE_SWITCH,
                (bool) preg_match('/\b(wifi|ap|access\s*point|hotspot|ruang\s+met+ing|rb)\b/i', $text) => Device::TYPE_ACCESS_POINT,
                (bool) preg_match('/\b(pc|laptop|komputer|desktop|nb|notebook)\b/i', $text) => Device::TYPE_COMPUTER,
                ! $isStaffWorkstation && (bool) preg_match('/\b(cctv|kamera|ipcam)\b/i', $text) => Device::TYPE_CCTV,
                (bool) preg_match('/\b(router|mikrotik|gateway)\b/i', $text) => Device::TYPE_ROUTER,
                (bool) preg_match('/\b(hp|iphone|android|ipad|tab|phone|mobile)\b/i', $text) => Device::TYPE_PHONE,
                default => null,
            };

            if ($matched !== null) {
                return $matched;
            }
        }

        if ($group !== '' && str_contains($group, 'wifi')) {
            return Device::TYPE_ACCESS_POINT;
        }

        return null;
    }

    /**
     * Strict OS/IoT domain heuristics (excludes shared Google anycast domains like android.clients.google.com).
     *
     * @param  array<int, string>  $domains
     */
    private function classifyFromDomains(array $domains, int $concurrentConnections): ?string
    {
        if ($domains === []) {
            return null;
        }

        $joined = implode(' ', $domains);

        $hasCctv = (bool) preg_match('/(ezvizlife\.com|hik-connect\.com|dahuasecurity\.com|imoulife\.com|tuyaus\.com|tuyaeu\.com)/i', $joined);
        if ($hasCctv) {
            return Device::TYPE_CCTV;
        }

        $hasWindows = (bool) preg_match('/(windowsupdate\.com|msftconnecttest\.com|msftncsi\.com|update\.microsoft\.com|wdcp\.microsoft\.com|smartscreen\.microsoft\.com|windows\.com|winatp)/i', $joined);
        $hasMobile = (bool) preg_match('/(miui\.com|xiaomi\.(com|net)|heytap(dl|mobile)?\.com|oppo(mobile)?\.com|vivo(\.com\.cn|global\.com)|samsung(cloud|apps|osp)\.com|hicloud\.com|iphone-ld\.apple\.com|iosapps\.itunes\.apple\.com|gspe1-ssl\.ls\.apple\.com|mesu\.apple\.com|push\.apple\.com)/i', $joined);

        if (($hasWindows && $hasMobile) || ($concurrentConnections >= 150 && ($hasWindows || $hasMobile))) {
            return Device::TYPE_ACCESS_POINT;
        }
        if ($hasWindows) {
            return Device::TYPE_COMPUTER;
        }
        if ($hasMobile) {
            return Device::TYPE_PHONE;
        }

        return null;
    }

    private function pollIspTargets(Router $router, Carbon $now): void
    {
        $targets = $router->isp_ping_targets ?: ['8.8.8.8'];
        $requiredFailures = max(1, (int) config('netwatch.isp_down_consecutive_failures', 3));

        foreach ($targets as $target) {
            try {
                $ping = $this->client->pingHost($router, (string) $target, 4);
            } catch (Throwable $e) {
                Log::warning("NetWatch ping target [{$target}] gagal di router {$router->name}: {$e->getMessage()}");

                continue;
            }

            $previous = IspLinkCheck::query()
                ->where('router_id', $router->id)
                ->where('target', $target)
                ->orderByDesc('checked_at')
                ->orderByDesc('id')
                ->first();

            $failures = $ping['reachable'] ? 0 : (($previous?->consecutive_failures ?? 0) + 1);
            // Only declare DOWN after N consecutive failures per FR-18.
            $status = $failures >= $requiredFailures ? 'down' : 'up';

            IspLinkCheck::create([
                'router_id' => $router->id,
                'target' => (string) $target,
                'status' => $status,
                'latency_ms' => $ping['latency_ms'],
                'packet_loss_percent' => $ping['packet_loss_percent'],
                'consecutive_failures' => $failures,
                'checked_at' => $now,
            ]);
        }
    }
}
