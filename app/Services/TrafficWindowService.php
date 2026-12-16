<?php

namespace App\Services;

use App\Models\CategoryTrafficSample;
use App\Models\Device;
use App\Models\DeviceTrafficSample;
use App\Models\DomainActivity;
use App\Models\Router;
use App\Models\ServiceCategory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Aggregates historical device, category, and domain usage within a time window.
 */
class TrafficWindowService
{
    public function __construct(
        private readonly BandwidthCalculator $calculator,
    ) {}

    /**
     * Parse an ISO-8601 or datetime-local string using NetWatch timezone when no offset is present.
     */
    public function parseDateTime(string $value): Carbon
    {
        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        return Carbon::parse($value, $tz)->utc();
    }

    /**
     * Format a UTC/Carbon window into a concise localized human-readable label.
     */
    public function formatWindowLabel(Carbon $start, Carbon $end): string
    {
        $tz = config('netwatch.timezone', 'Asia/Jakarta');
        $s = $start->copy()->timezone($tz);
        $e = $end->copy()->timezone($tz);

        if ($s->isSameDay($e)) {
            return $s->format('d M Y, H:i').'–'.$e->format('H:i').' WIB';
        }

        return $s->format('d M Y H:i').' – '.$e->format('d M Y H:i').' WIB';
    }

    /**
     * @param  Collection<int, Router>  $routers
     * @return array<int, array<string, mixed>>
     */
    public function topUsers(Collection $routers, Carbon $start, ?Carbon $end = null, int $limit = 10): array
    {
        $routerIds = $routers->pluck('id')->all();
        if ($routerIds === []) {
            return [];
        }

        $query = DeviceTrafficSample::query()
            ->selectRaw('device_id, SUM(rx_bytes_delta) as rx_bytes, SUM(tx_bytes_delta) as tx_bytes, MAX(rx_bps) as peak_rx_bps, MAX(tx_bps) as peak_tx_bps')
            ->whereIn('router_id', $routerIds)
            ->where('recorded_at', '>=', $start);

        if ($end !== null) {
            $query->where('recorded_at', '<=', $end);
        }

        $rows = $query
            ->groupBy('device_id')
            ->orderByRaw('(SUM(rx_bytes_delta) + SUM(tx_bytes_delta)) DESC')
            ->limit($limit)
            ->get();

        $devicesMap = Device::with('router:id,name')->whereIn('id', $rows->pluck('device_id'))->get()->keyBy('id');
        $grand = max(1, (int) $rows->sum(fn ($r) => (int) $r->rx_bytes + (int) $r->tx_bytes));

        return $rows->map(function ($row) use ($devicesMap, $grand): array {
            /** @var Device|null $d */
            $d = $devicesMap->get($row->device_id);
            $rx = (int) $row->rx_bytes;
            $tx = (int) $row->tx_bytes;
            $total = $rx + $tx;
            $peakRx = (int) ($row->peak_rx_bps ?? 0);
            $peakTx = (int) ($row->peak_tx_bps ?? 0);
            $peakBps = max($peakRx, $peakTx);

            return [
                'device_id' => $row->device_id,
                'router_id' => $d?->router_id,
                'router_name' => $d?->router?->name ?? '-',
                'name' => $d ? $d->displayName() : "Device #{$row->device_id}",
                'ip_address' => $d?->ip_address ?? '-',
                'is_online' => $d?->is_online ?? false,
                'is_protected' => $d?->is_protected ?? false,
                'is_blocked' => $d?->is_blocked ?? false,
                'access_profile' => $d?->access_profile ?: Device::PROFILE_NORMAL,
                'access_profile_label' => $d ? $d->accessProfileLabel() : 'Normal',
                'access_profile_reason' => $d?->access_profile_reason,
                'access_profile_schedule' => $d?->access_profile_schedule ?: Device::SCHEDULE_ALWAYS,
                'access_profile_enforced' => (bool) ($d?->access_profile_enforced ?? false),
                'bandwidth_limit_up' => $d?->bandwidth_limit_up,
                'bandwidth_limit_down' => $d?->bandwidth_limit_down,
                'simple_queue_group' => $d?->simple_queue_group,
                'download_value' => $rx,
                'upload_value' => $tx,
                'total_value' => $total,
                'peak_bps' => $peakBps,
                'peak_formatted' => $this->calculator->formatRate($peakBps),
                'download_formatted' => $this->calculator->formatBytes($rx),
                'upload_formatted' => $this->calculator->formatBytes($tx),
                'total_formatted' => $this->calculator->formatBytes($total),
                'percent' => round(($total / $grand) * 100, 1),
            ];
        })->all();
    }

    /**
     * @param  Collection<int, Router>  $routers
     * @return array<int, array<string, mixed>>
     */
    public function categories(Collection $routers, Carbon $start, ?Carbon $end = null): array
    {
        $routerIds = $routers->pluck('id')->all();
        if ($routerIds === []) {
            return [];
        }

        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        $catQuery = CategoryTrafficSample::query()
            ->selectRaw('service_category_id, SUM(rx_bytes_delta) as rx_bytes, SUM(tx_bytes_delta) as tx_bytes')
            ->whereIn('router_id', $routerIds)
            ->where('recorded_at', '>=', $start);

        $devSampleQuery = CategoryTrafficSample::query()
            ->selectRaw('service_category_id, device_id, SUM(rx_bytes_delta) as rx_bytes, SUM(tx_bytes_delta) as tx_bytes, MAX(recorded_at) as last_seen_at')
            ->whereIn('router_id', $routerIds)
            ->whereNotNull('device_id')
            ->where('recorded_at', '>=', $start);

        // Aggregate in SQL by (category, device, domain) so 30-day ranges don't hydrate every raw session into PHP RAM.
        $domainQuery = DomainActivity::query()
            ->selectRaw('service_category_id, device_id, domain, SUM(rx_bytes) as rx_bytes, SUM(tx_bytes) as tx_bytes, MAX(last_seen_at) as last_seen_at')
            ->whereIn('router_id', $routerIds)
            ->whereNotNull('service_category_id')
            ->where('last_seen_at', '>=', $start);

        if ($end !== null) {
            $catQuery->where('recorded_at', '<=', $end);
            $devSampleQuery->where('recorded_at', '<=', $end);
            $domainQuery->where('started_at', '<=', $end);
        }

        $rows = $catQuery
            ->groupBy('service_category_id')
            ->orderByRaw('(SUM(rx_bytes_delta) + SUM(tx_bytes_delta)) DESC')
            ->get();

        $deviceSampleRows = $devSampleQuery
            ->groupBy('service_category_id', 'device_id')
            ->orderByRaw('(SUM(rx_bytes_delta) + SUM(tx_bytes_delta)) DESC')
            ->get();

        $domainRows = $domainQuery
            ->groupBy('service_category_id', 'device_id', 'domain')
            ->orderByRaw('MAX(last_seen_at) DESC')
            ->toBase()
            ->get();

        $domainsByCatDev = [];
        $activityTotalsByCatDev = [];
        foreach ($domainRows as $act) {
            $key = "{$act->service_category_id}|{$act->device_id}";
            if (! isset($domainsByCatDev[$key])) {
                $domainsByCatDev[$key] = [];
            }
            $domainsByCatDev[$key][] = (string) $act->domain;
            if (! isset($activityTotalsByCatDev[$key])) {
                $activityTotalsByCatDev[$key] = [
                    'service_category_id' => (int) $act->service_category_id,
                    'device_id' => (int) $act->device_id,
                    'rx_bytes' => 0,
                    'tx_bytes' => 0,
                    'last_seen_at' => $act->last_seen_at ? Carbon::parse((string) $act->last_seen_at) : null,
                ];
            }
            $activityTotalsByCatDev[$key]['rx_bytes'] += (int) $act->rx_bytes;
            $activityTotalsByCatDev[$key]['tx_bytes'] += (int) $act->tx_bytes;
        }

        $mergedPerCat = [];
        $allDeviceIds = [];

        foreach ($deviceSampleRows as $row) {
            $catId = (int) $row->service_category_id;
            $devId = (int) $row->device_id;
            $allDeviceIds[$devId] = true;
            $mergedPerCat[$catId][$devId] = [
                'rx_bytes' => (int) $row->rx_bytes,
                'tx_bytes' => (int) $row->tx_bytes,
                'last_seen_at' => $row->last_seen_at ? Carbon::parse($row->last_seen_at) : null,
            ];
        }

        foreach ($activityTotalsByCatDev as $item) {
            $catId = (int) $item['service_category_id'];
            $devId = (int) $item['device_id'];
            $allDeviceIds[$devId] = true;
            if (! isset($mergedPerCat[$catId][$devId])) {
                $mergedPerCat[$catId][$devId] = [
                    'rx_bytes' => (int) $item['rx_bytes'],
                    'tx_bytes' => (int) $item['tx_bytes'],
                    'last_seen_at' => $item['last_seen_at'],
                ];
            }
        }

        $devicesMap = $allDeviceIds !== []
            ? Device::with('router:id,name')->whereIn('id', array_keys($allDeviceIds))->get()->keyBy('id')
            : collect();

        $catIds = array_values(array_unique(array_merge(
            $rows->pluck('service_category_id')->map(fn ($id) => (int) $id)->all(),
            array_keys($mergedPerCat)
        )));
        $catMap = ServiceCategory::whereIn('id', $catIds)->get()->keyBy('id');

        $totalsByCat = [];
        foreach ($rows as $row) {
            $totalsByCat[(int) $row->service_category_id] = [
                'rx_bytes' => (int) $row->rx_bytes,
                'tx_bytes' => (int) $row->tx_bytes,
            ];
        }
        foreach ($mergedPerCat as $catId => $devList) {
            if (! isset($totalsByCat[$catId])) {
                $totalsByCat[$catId] = [
                    'rx_bytes' => array_sum(array_column($devList, 'rx_bytes')),
                    'tx_bytes' => array_sum(array_column($devList, 'tx_bytes')),
                ];
            }
        }

        uasort($totalsByCat, fn ($a, $b) => ($b['rx_bytes'] + $b['tx_bytes']) <=> ($a['rx_bytes'] + $a['tx_bytes']));
        $grand = max(1, array_sum(array_map(fn ($t) => $t['rx_bytes'] + $t['tx_bytes'], $totalsByCat)));

        $result = [];
        foreach ($totalsByCat as $catId => $totals) {
            $cat = $catMap->get($catId);
            $rx = $totals['rx_bytes'];
            $tx = $totals['tx_bytes'];
            $total = $rx + $tx;

            $catDevicesRaw = $mergedPerCat[$catId] ?? [];
            uasort($catDevicesRaw, fn ($a, $b) => ($b['rx_bytes'] + $b['tx_bytes']) <=> ($a['rx_bytes'] + $a['tx_bytes']));
            $catGrand = max(1, array_sum(array_map(fn ($d) => $d['rx_bytes'] + $d['tx_bytes'], $catDevicesRaw)));

            $devicesList = [];
            foreach ($catDevicesRaw as $devId => $stats) {
                /** @var Device|null $device */
                $device = $devicesMap->get($devId);
                $devTotal = $stats['rx_bytes'] + $stats['tx_bytes'];
                $domains = $domainsByCatDev["{$catId}|{$devId}"] ?? [];

                $devicesList[] = [
                    'device_id' => $devId,
                    'router_name' => $device?->router?->name ?? '-',
                    'name' => $device ? $device->displayName() : "Device #{$devId}",
                    'ip_address' => $device?->ip_address ?? '-',
                    'is_online' => $device?->is_online ?? false,
                    'is_protected' => $device?->is_protected ?? false,
                    'is_blocked' => $device?->is_blocked ?? false,
                    'access_profile' => $device?->access_profile ?: Device::PROFILE_NORMAL,
                    'access_profile_label' => $device ? $device->accessProfileLabel() : 'Normal',
                    'access_profile_reason' => $device?->access_profile_reason,
                    'access_profile_schedule' => $device?->access_profile_schedule ?: Device::SCHEDULE_ALWAYS,
                    'access_profile_enforced' => (bool) ($device?->access_profile_enforced ?? false),
                    'bandwidth_limit_up' => $device?->bandwidth_limit_up,
                    'bandwidth_limit_down' => $device?->bandwidth_limit_down,
                    'simple_queue_group' => $device?->simple_queue_group,
                    'download_bytes' => $stats['rx_bytes'],
                    'upload_bytes' => $stats['tx_bytes'],
                    'total_bytes' => $devTotal,
                    'download_formatted' => $this->calculator->formatBytes($stats['rx_bytes']),
                    'upload_formatted' => $this->calculator->formatBytes($stats['tx_bytes']),
                    'total_formatted' => $this->calculator->formatBytes($devTotal),
                    'percent' => round(($devTotal / $catGrand) * 100, 1),
                    'domains' => array_slice($domains, 0, 5),
                    'more_domains_count' => max(0, count($domains) - 5),
                    'last_seen_at' => $stats['last_seen_at']?->timezone($tz)->format('H:i, d M Y') ?? '-',
                ];
            }

            $result[] = [
                'id' => $catId,
                'name' => $cat?->name ?? 'Lainnya',
                'color' => $cat?->color ?? '#64748b',
                'total_bytes' => $total,
                'download_formatted' => $this->calculator->formatBytes($rx),
                'upload_formatted' => $this->calculator->formatBytes($tx),
                'total_formatted' => $this->calculator->formatBytes($total),
                'percent' => round(($total / $grand) * 100, 1),
                'device_count' => count($devicesList),
                'devices' => $devicesList,
            ];
        }

        return $result;
    }

    /**
     * @param  Collection<int, Router>  $routers
     * @return array<int, array<string, mixed>>
     */
    public function topDomains(Collection $routers, Carbon $start, Carbon $end, int $limit = 10): array
    {
        $routerIds = $routers->pluck('id')->all();
        if ($routerIds === []) {
            return [];
        }

        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        $rows = DomainActivity::query()
            ->with(['device.router:id,name', 'serviceCategory:id,name,color'])
            ->whereIn('router_id', $routerIds)
            ->where('last_seen_at', '>=', $start)
            ->where('started_at', '<=', $end)
            ->orderByRaw('(rx_bytes + tx_bytes) DESC')
            ->limit($limit)
            ->get();

        return $rows->map(function (DomainActivity $act) use ($tz): array {
            $total = $act->rx_bytes + $act->tx_bytes;

            return [
                'id' => $act->id,
                'domain' => $act->domain,
                'sample_targets' => $act->sample_targets,
                'is_dns_unmonitored' => $act->is_dns_unmonitored,
                'device_id' => $act->device_id,
                'device_name' => $act->device ? $act->device->displayName() : "Device #{$act->device_id}",
                'ip_address' => $act->device?->ip_address ?? '-',
                'router_name' => $act->device?->router?->name ?? '-',
                'category_name' => $act->serviceCategory?->name ?? 'Lainnya',
                'category_color' => $act->serviceCategory?->color ?? '#64748b',
                'download_formatted' => $this->calculator->formatBytes($act->rx_bytes),
                'upload_formatted' => $this->calculator->formatBytes($act->tx_bytes),
                'total_formatted' => $this->calculator->formatBytes($total),
                'time_window' => ($act->started_at?->timezone($tz)->format('H:i') ?? '-')
                    .'–'
                    .($act->last_seen_at?->timezone($tz)->format('H:i') ?? '-'),
            ];
        })->all();
    }
}
