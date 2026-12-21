<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Services\ActiveRouterResolver;
use App\Services\AuditLogger;
use App\Services\BandwidthCalculator;
use App\Services\ReportService;
use App\Services\RouterControlService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class DeviceController extends Controller
{
    public function __construct(
        private readonly BandwidthCalculator $calculator,
        private readonly RouterControlService $control,
        private readonly AuditLogger $audit,
        private readonly ActiveRouterResolver $routerResolver,
        private readonly ReportService $reports,
    ) {}

    public function index(Request $request): Response
    {
        $routers = $this->routerResolver->resolveRouters($request);
        $routerIds = $routers->pluck('id')->all();
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', 'all');
        $deviceType = (string) $request->query('device_type', 'all');
        $sortBy = (string) $request->query('sort', 'bandwidth');
        $direction = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $duplicateAudit = $this->reports->duplicateIpAudit();
        $duplicatesByIp = collect($duplicateAudit)->keyBy('ip_address');
        $duplicateIps = $duplicatesByIp->keys()->all();

        $query = Device::query()
            ->with('router:id,name')
            ->when($routerIds !== [], fn ($q) => $q->whereIn('router_id', $routerIds));

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('ip_address', 'like', "%{$search}%")
                    ->orWhere('mac_address', 'like', "%{$search}%")
                    ->orWhere('hostname', 'like', "%{$search}%")
                    ->orWhere('custom_label', 'like', "%{$search}%")
                    ->orWhere('device_model', 'like', "%{$search}%")
                    ->orWhere('simple_queue_group', 'like', "%{$search}%")
                    ->orWhere('isp_pin_list', 'like', "%{$search}%");
            });
        }

        if ($deviceType === 'unknown') {
            $query->whereNull('device_type');
        } elseif (in_array($deviceType, Device::deviceTypeValues(), true)) {
            $query->where('device_type', $deviceType);
        }

        match ($status) {
            'online' => $query->where('is_online', true),
            'offline' => $query->where('is_online', false),
            'blocked' => $query->where('is_blocked', true),
            'limited' => $query->whereNotNull('bandwidth_limit_down'),
            'queued_group' => $query->whereNotNull('simple_queue_group'),
            'isp_pinned' => $query->whereNotNull('isp_pin_list'),
            'protected' => $query->where('is_protected', true),
            'duplicate_router' => $query
                ->whereIn('ip_address', $duplicateIps ?: ['__none__'])
                ->where(function ($q) {
                    $q->where('is_internet_allowed', true)
                        ->orWhere('is_blocked', true)
                        ->orWhere('access_profile', '!=', Device::PROFILE_NORMAL)
                        ->orWhereNotNull('simple_queue_group')
                        ->orWhereNotNull('isp_pin_list')
                        ->orWhereNotNull('queue_name');
                }),
            'block_game_sosmed' => $query->where('access_profile', Device::PROFILE_BLOCK_GAME_SOSMED),
            'only_chat_google' => $query->where('access_profile', Device::PROFILE_ONLY_CHAT_GOOGLE),
            'restricted' => $query->where('access_profile', '!=', Device::PROFILE_NORMAL),
            default => null,
        };

        // Explicit allow-list for ORDER BY to prevent SQL injection.
        match ($sortBy) {
            'ip' => $query->orderBy('ip_address', $direction),
            'hostname' => $query->orderBy('hostname', $direction),
            'last_seen' => $query->orderBy('last_seen_at', $direction),
            default => $query->orderByRaw("(current_rx_bps + current_tx_bps) {$direction}"),
        };

        $devices = $query->orderBy('id')->paginate(20)->withQueryString();

        return Inertia::render('Devices/Index', [
            'devices' => $devices->through(function (Device $d) use ($duplicatesByIp): array {
                $dupGroup = $duplicatesByIp->get($d->ip_address);
                $otherRouters = $dupGroup
                    ? array_values(array_filter(
                        $dupGroup['entries'] ?? [],
                        fn (array $e) => (int) $e['router_id'] !== (int) $d->router_id
                    ))
                    : [];

                return [
                    'id' => $d->id,
                    'router_id' => $d->router_id,
                    'router_name' => $d->router?->name ?? '-',
                    'ip_address' => $d->ip_address,
                    'mac_address' => $d->mac_address ?? '-',
                    'hostname' => $d->hostname ?? '-',
                    'custom_label' => $d->custom_label,
                    'display_name' => $d->displayName(),
                    'device_type' => $d->device_type,
                    'device_type_label' => $d->deviceTypeLabel(),
                    'device_type_source' => $d->device_type_source,
                    'device_type_source_label' => $d->deviceTypeSourceLabel(),
                    'device_model' => $d->device_model,
                    'is_online' => $d->is_online,
                    'is_protected' => $d->is_protected,
                    'is_internet_allowed' => (bool) $d->is_internet_allowed,
                    'is_blocked' => $d->is_blocked,
                    'blocked_until' => $d->blocked_until?->timezone(config('netwatch.timezone', 'Asia/Jakarta'))->format('H:i, d M Y'),
                    'block_reason' => $d->block_reason,
                    'access_profile' => $d->access_profile ?: Device::PROFILE_NORMAL,
                    'access_profile_label' => $d->accessProfileLabel(),
                    'access_profile_reason' => $d->access_profile_reason,
                    'access_profile_schedule' => $d->access_profile_schedule ?: Device::SCHEDULE_ALWAYS,
                    'access_profile_enforced' => (bool) $d->access_profile_enforced,
                    'bandwidth_limit_up' => $d->bandwidth_limit_up,
                    'bandwidth_limit_down' => $d->bandwidth_limit_down,
                    'queue_name' => $d->queue_name,
                    'simple_queue_group' => $d->simple_queue_group,
                    'isp_pin_list' => $d->isp_pin_list,
                    'duplicate_routers' => $otherRouters,
                    'dns_bypass_suspected' => $d->dns_bypass_suspected,
                    'download_formatted' => $this->calculator->formatRate($d->current_rx_bps),
                    'upload_formatted' => $this->calculator->formatRate($d->current_tx_bps),
                    'total_bps' => $d->current_rx_bps + $d->current_tx_bps,
                    'last_seen_at' => $d->last_seen_at?->timezone(config('netwatch.timezone', 'Asia/Jakarta'))->format('H:i, d M Y') ?? '-',
                ];
            }),
            'duplicateIpCount' => count($duplicateIps),
            'filters' => [
                'search' => $search,
                'status' => $status,
                'device_type' => $deviceType,
                'sort' => $sortBy,
                'dir' => $direction,
            ],
            'technicianMaxBlockMinutes' => (int) ($routers->min('technician_max_block_minutes') ?? 60),
            'accessProfileOptions' => Device::accessProfileOptions(),
            'deviceTypeOptions' => Device::deviceTypeOptions(),
        ]);
    }

    public function update(Request $request, Device $device): RedirectResponse
    {
        Gate::authorize('label-devices');

        $data = $request->validate([
            'custom_label' => ['nullable', 'string', 'max:120'],
            'is_protected' => ['required', 'boolean'],
            'device_type' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', Device::deviceTypeValues())],
        ]);

        $before = [
            'custom_label' => $device->custom_label,
            'is_protected' => $device->is_protected,
            'device_type' => $device->device_type,
        ];

        $updates = [
            'custom_label' => $data['custom_label'] ?: null,
            'is_protected' => $data['is_protected'],
        ];
        if ($request->exists('device_type')) {
            $chosenType = $data['device_type'] ?: null;
            $updates['device_type'] = $chosenType;
            $updates['device_type_source'] = $chosenType !== null ? Device::TYPE_SOURCE_MANUAL : null;
        }
        if ($data['is_protected']) {
            $updates['dns_bypass_suspected'] = false;
        }
        $device->update($updates);

        $this->audit->record(
            actor: $request->user(),
            action: 'update_device_label',
            targetType: 'device',
            targetLabel: "{$device->displayName()} [{$device->ip_address}]",
            beforeState: $before,
            afterState: [
                'custom_label' => $device->custom_label,
                'is_protected' => $device->is_protected,
                'device_type' => $device->device_type,
            ],
        );

        return back()->with('success', "Perangkat {$device->displayName()} berhasil diperbarui.");
    }

    public function limit(Request $request, Device $device): RedirectResponse
    {
        Gate::authorize('limit-bandwidth');

        $data = $request->validate([
            'max_limit_up' => ['required', 'string', 'regex:/^\d{1,5}[kMG]?$/'],
            'max_limit_down' => ['required', 'string', 'regex:/^\d{1,5}[kMG]?$/'],
            'reason' => ['nullable', 'string', 'max:200'],
        ], [
            'max_limit_up.regex' => 'Format limit upload harus seperti 2M, 5M, atau 512k.',
            'max_limit_down.regex' => 'Format limit download harus seperti 5M, 10M, atau 1024k.',
        ]);

        try {
            $this->control->applyBandwidthLimit(
                $request->user(),
                $device,
                $data['max_limit_up'],
                $data['max_limit_down'],
                $data['reason'] ?? null
            );

            return back()->with('success', "Limit bandwidth {$data['max_limit_up']}/{$data['max_limit_down']} berhasil diterapkan ke {$device->displayName()}.");
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function removeLimit(Request $request, Device $device): RedirectResponse
    {
        Gate::authorize('limit-bandwidth');

        try {
            $this->control->removeBandwidthLimit($request->user(), $device);

            return back()->with('success', "Limit bandwidth pada {$device->displayName()} berhasil dihapus.");
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function block(Request $request, Device $device): RedirectResponse
    {
        Gate::authorize('block-device');

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:200'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
        ], [
            'reason.required' => 'Alasan pemblokiran wajib diisi.',
        ]);

        try {
            $this->control->blockDevice(
                $request->user(),
                $device,
                $data['reason'],
                isset($data['duration_minutes']) ? (int) $data['duration_minutes'] : null
            );

            return back()->with('success', "Perangkat {$device->displayName()} berhasil diblokir.");
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function unblock(Request $request, Device $device): RedirectResponse
    {
        Gate::authorize('unblock-device');

        try {
            $this->control->unblockDevice($request->user(), $device);

            return back()->with('success', "Blokir perangkat {$device->displayName()} berhasil dibuka.");
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function setAccessProfile(Request $request, Device $device): RedirectResponse
    {
        Gate::authorize('manage-access-profile');

        $data = $request->validate([
            'access_profile' => [
                'required',
                'string',
                'in:'.implode(',', [
                    Device::PROFILE_NORMAL,
                    Device::PROFILE_BLOCK_GAME_SOSMED,
                    Device::PROFILE_ONLY_CHAT_GOOGLE,
                ]),
            ],
            'access_profile_schedule' => ['nullable', 'string', 'in:'.Device::SCHEDULE_ALWAYS.','.Device::SCHEDULE_WORK_HOURS],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $updated = $this->control->applyAccessProfile(
                $request->user(),
                $device,
                $data['access_profile'],
                $data['reason'] ?? null,
                $data['access_profile_schedule'] ?? Device::SCHEDULE_ALWAYS,
            );

            $schedSuffix = $updated->access_profile !== Device::PROFILE_NORMAL && $updated->access_profile_schedule === Device::SCHEDULE_WORK_HOURS
                ? ($updated->access_profile_enforced ? ' (Jadwal jam kerja: aktif)' : ' (Jadwal jam kerja: otomatis aktif di jam kerja)')
                : '';

            return back()->with('success', "Profil akses {$updated->displayName()} diubah ke {$updated->accessProfileLabel()}{$schedSuffix}.");
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function resolveDuplicate(Request $request, Device $device): RedirectResponse
    {
        Gate::authorize('manage-router');

        try {
            $routerName = $device->router?->name ?? 'router';
            $ip = $device->ip_address;
            $updated = $this->control->removeDuplicateRegistration($request->user(), $device);
            $manualNote = filled($updated->simple_queue_group)
                ? " Grup queue manual \"{$updated->simple_queue_group}\" perlu dihapus di Winbox bila tidak digunakan."
                : '';

            return back()->with('success', "Konfigurasi duplikat IP {$ip} di {$routerName} berhasil dibersihkan.{$manualNote}");
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
