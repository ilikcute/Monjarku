<?php

namespace App\Services;

use App\Contracts\MikroTikClient;
use App\Models\Device;
use App\Models\Router;
use App\Models\User;
use DomainException;
use Throwable;

class RouterControlService
{
    public function __construct(
        private readonly MikroTikClient $client,
        private readonly AuditLogger $audit,
    ) {}

    public function applyBandwidthLimit(
        User $actor,
        Device $device,
        string $maxLimitUp,
        string $maxLimitDown,
        ?string $reason = null,
    ): Device {
        if (! $actor->isAdmin()) {
            throw new DomainException('Hanya Administrator yang diizinkan mengatur batas bandwidth.');
        }

        if ($device->is_protected) {
            throw new DomainException("Perangkat {$device->displayName()} masuk daftar proteksi dan tidak dapat dilimit.");
        }

        $router = $device->router;
        $queueName = $device->queue_name ?: "netwatch-{$device->ip_address}";
        $before = [
            'bandwidth_limit_up' => $device->bandwidth_limit_up,
            'bandwidth_limit_down' => $device->bandwidth_limit_down,
        ];
        $after = [
            'bandwidth_limit_up' => $maxLimitUp,
            'bandwidth_limit_down' => $maxLimitDown,
            'queue_name' => $queueName,
        ];

        try {
            $this->client->setSimpleQueueLimit($router, $device->ip_address, $queueName, $maxLimitUp, $maxLimitDown);

            $device->update([
                'queue_name' => $queueName,
                'bandwidth_limit_up' => $maxLimitUp,
                'bandwidth_limit_down' => $maxLimitDown,
            ]);

            $this->audit->record(
                actor: $actor,
                action: 'limit_bandwidth',
                targetType: 'device',
                targetLabel: "{$device->displayName()} [{$device->ip_address}]",
                beforeState: $before,
                afterState: $after,
                result: 'success',
                notes: $reason,
            );

            return $device->fresh();
        } catch (Throwable $e) {
            $this->audit->record(
                actor: $actor,
                action: 'limit_bandwidth',
                targetType: 'device',
                targetLabel: "{$device->displayName()} [{$device->ip_address}]",
                beforeState: $before,
                afterState: $after,
                result: 'failed',
                notes: $e->getMessage(),
            );

            throw new DomainException('Gagal menerapkan limit ke MikroTik: '.$e->getMessage(), previous: $e);
        }
    }

    public function removeBandwidthLimit(User $actor, Device $device): Device
    {
        if (! $actor->isAdmin()) {
            throw new DomainException('Hanya Administrator yang diizinkan menghapus batas bandwidth.');
        }

        if ($device->queue_name && ! str_starts_with(strtolower($device->queue_name), 'netwatch-')) {
            throw new DomainException("Queue \"{$device->queue_name}\" dibuat manual di MikroTik. Ubah atau hapus langsung di Winbox agar grup VIP/prioritas tidak ikut terhapus.");
        }

        $before = [
            'bandwidth_limit_up' => $device->bandwidth_limit_up,
            'bandwidth_limit_down' => $device->bandwidth_limit_down,
        ];

        try {
            if ($device->queue_name) {
                $this->client->removeSimpleQueue($device->router, $device->queue_name);
            }

            $device->update([
                'queue_name' => null,
                'bandwidth_limit_up' => null,
                'bandwidth_limit_down' => null,
            ]);

            $this->audit->record(
                actor: $actor,
                action: 'remove_bandwidth_limit',
                targetType: 'device',
                targetLabel: "{$device->displayName()} [{$device->ip_address}]",
                beforeState: $before,
                afterState: ['bandwidth_limit_up' => null, 'bandwidth_limit_down' => null],
            );

            return $device->fresh();
        } catch (Throwable $e) {
            $this->audit->record(
                actor: $actor,
                action: 'remove_bandwidth_limit',
                targetType: 'device',
                targetLabel: "{$device->displayName()} [{$device->ip_address}]",
                beforeState: $before,
                result: 'failed',
                notes: $e->getMessage(),
            );

            throw new DomainException('Gagal menghapus limit dari MikroTik: '.$e->getMessage(), previous: $e);
        }
    }

    public function blockDevice(
        User $actor,
        Device $device,
        string $reason,
        ?int $durationMinutes = null,
    ): Device {
        if ($device->is_protected) {
            throw new DomainException("Perangkat {$device->displayName()} masuk daftar proteksi dan tidak dapat diblokir.");
        }

        $router = $device->router;
        $maxTechMinutes = max(5, $router->technician_max_block_minutes);

        if (! $actor->isAdmin()) {
            if ($durationMinutes === null || $durationMinutes < 1 || $durationMinutes > $maxTechMinutes) {
                throw new DomainException("Teknisi hanya dapat memblokir sementara dengan durasi 1–{$maxTechMinutes} menit.");
            }
        }

        $before = ['is_blocked' => $device->is_blocked, 'blocked_until' => $device->blocked_until?->toIso8601String()];
        $blockedUntil = $durationMinutes ? now()->addMinutes($durationMinutes) : null;
        $after = [
            'is_blocked' => true,
            'duration_minutes' => $durationMinutes,
            'blocked_until' => $blockedUntil?->toIso8601String(),
        ];

        try {
            $comment = "NetWatch ({$actor->name}): {$reason}";
            $this->client->addBlockedAddress($router, $device->ip_address, $comment, $durationMinutes);

            $device->update([
                'is_blocked' => true,
                'blocked_until' => $blockedUntil,
                'block_reason' => $reason,
            ]);

            $this->audit->record(
                actor: $actor,
                action: 'block_device',
                targetType: 'device',
                targetLabel: "{$device->displayName()} [{$device->ip_address}]",
                beforeState: $before,
                afterState: $after,
                notes: $reason,
            );

            return $device->fresh();
        } catch (Throwable $e) {
            $this->audit->record(
                actor: $actor,
                action: 'block_device',
                targetType: 'device',
                targetLabel: "{$device->displayName()} [{$device->ip_address}]",
                beforeState: $before,
                afterState: $after,
                result: 'failed',
                notes: $e->getMessage(),
            );

            throw new DomainException('Gagal memblokir perangkat di MikroTik: '.$e->getMessage(), previous: $e);
        }
    }

    public function unblockDevice(?User $actor, Device $device, ?string $reason = null): Device
    {
        if ($actor && ! $actor->isAdmin()) {
            throw new DomainException('Hanya Administrator yang dapat membuka blokir perangkat.');
        }

        $before = [
            'is_blocked' => $device->is_blocked,
            'blocked_until' => $device->blocked_until?->toIso8601String(),
            'block_reason' => $device->block_reason,
        ];

        try {
            $this->client->removeBlockedAddress($device->router, $device->ip_address);

            $device->update([
                'is_blocked' => false,
                'blocked_until' => null,
                'block_reason' => null,
            ]);

            $this->audit->record(
                actor: $actor,
                action: 'unblock_device',
                targetType: 'device',
                targetLabel: "{$device->displayName()} [{$device->ip_address}]",
                beforeState: $before,
                afterState: ['is_blocked' => false],
                notes: $reason ?? ($actor ? 'Diizinkan kembali oleh admin.' : 'Durasi blokir sementara telah berakhir.'),
            );

            return $device->fresh();
        } catch (Throwable $e) {
            $this->audit->record(
                actor: $actor,
                action: 'unblock_device',
                targetType: 'device',
                targetLabel: "{$device->displayName()} [{$device->ip_address}]",
                beforeState: $before,
                result: 'failed',
                notes: $e->getMessage(),
            );

            throw new DomainException('Gagal membuka blokir di MikroTik: '.$e->getMessage(), previous: $e);
        }
    }

    /**
     * Automatically unblock devices whose temporary block window has expired.
     */
    public function expireTemporaryBlocks(Router $router): int
    {
        $expired = Device::query()
            ->where('router_id', $router->id)
            ->where('is_blocked', true)
            ->whereNotNull('blocked_until')
            ->where('blocked_until', '<=', now())
            ->get();

        $count = 0;
        foreach ($expired as $device) {
            try {
                $this->unblockDevice(null, $device);
                $count++;
            } catch (Throwable) {
                // Keep blocked state in DB if router is unreachable; will retry next cycle.
            }
        }

        return $count;
    }

    public function applyAccessProfile(
        User $actor,
        Device $device,
        string $profile,
        ?string $reason = null,
        string $schedule = Device::SCHEDULE_ALWAYS,
    ): Device {
        if (! $actor->isAdmin()) {
            throw new DomainException('Hanya Administrator yang diizinkan mengatur profil akses perangkat.');
        }

        $allowed = [
            Device::PROFILE_NORMAL,
            Device::PROFILE_BLOCK_GAME_SOSMED,
            Device::PROFILE_ONLY_CHAT_GOOGLE,
        ];
        if (! in_array($profile, $allowed, true)) {
            throw new DomainException('Profil akses yang dipilih tidak valid.');
        }

        if ($device->is_protected && $profile !== Device::PROFILE_NORMAL) {
            throw new DomainException("Perangkat {$device->displayName()} masuk daftar proteksi dan tidak dapat dibatasi profil aksesnya.");
        }

        $router = $device->router;
        $cleanSchedule = ($profile !== Device::PROFILE_NORMAL && $schedule === Device::SCHEDULE_WORK_HOURS)
            ? Device::SCHEDULE_WORK_HOURS
            : Device::SCHEDULE_ALWAYS;
        $shouldEnforceNow = $profile !== Device::PROFILE_NORMAL
            && ($cleanSchedule === Device::SCHEDULE_ALWAYS || $router->isWithinWorkHours());
        $routerProfile = $shouldEnforceNow ? $profile : Device::PROFILE_NORMAL;

        $cleanReason = $profile === Device::PROFILE_NORMAL ? null : (trim((string) $reason) ?: null);
        $before = [
            'access_profile' => $device->access_profile ?: Device::PROFILE_NORMAL,
            'access_profile_schedule' => $device->access_profile_schedule ?: Device::SCHEDULE_ALWAYS,
            'access_profile_enforced' => (bool) $device->access_profile_enforced,
            'access_profile_reason' => $device->access_profile_reason,
        ];
        $after = [
            'access_profile' => $profile,
            'access_profile_schedule' => $cleanSchedule,
            'access_profile_enforced' => $shouldEnforceNow,
            'access_profile_reason' => $cleanReason,
        ];

        try {
            $comment = $cleanReason
                ? "NetWatch ({$actor->name}): {$cleanReason}"
                : "NetWatch ({$actor->name}): {$profile}";

            $this->client->setAccessProfileAddress($router, $device->ip_address, $routerProfile, $comment);

            $device->update([
                'access_profile' => $profile,
                'access_profile_schedule' => $cleanSchedule,
                'access_profile_enforced' => $shouldEnforceNow,
                'access_profile_reason' => $cleanReason,
            ]);

            $scheduleNote = $cleanSchedule === Device::SCHEDULE_WORK_HOURS
                ? ($shouldEnforceNow ? ' (Jadwal jam kerja: aktif sekarang)' : ' (Jadwal jam kerja: menunggu jam kerja)')
                : '';

            $this->audit->record(
                actor: $actor,
                action: 'set_access_profile',
                targetType: 'device',
                targetLabel: "{$device->displayName()} [{$device->ip_address}]",
                beforeState: $before,
                afterState: $after,
                result: 'success',
                notes: ($cleanReason ?? "Profil akses diubah menjadi {$device->accessProfileLabel()}.").$scheduleNote,
            );

            return $device->fresh();
        } catch (Throwable $e) {
            $this->audit->record(
                actor: $actor,
                action: 'set_access_profile',
                targetType: 'device',
                targetLabel: "{$device->displayName()} [{$device->ip_address}]",
                beforeState: $before,
                afterState: $after,
                result: 'failed',
                notes: $e->getMessage(),
            );

            throw new DomainException('Gagal menerapkan profil akses ke MikroTik: '.$e->getMessage(), previous: $e);
        }
    }

    /**
     * Automatically enforce or relax work-hours access profiles according to router schedule.
     */
    public function syncScheduledAccessProfiles(Router $router): int
    {
        if (! $router->hasWriteCredentials()) {
            return 0;
        }

        $withinWorkHours = $router->isWithinWorkHours();
        $devices = Device::query()
            ->where('router_id', $router->id)
            ->where('is_protected', false)
            ->where('access_profile', '!=', Device::PROFILE_NORMAL)
            ->where('access_profile_schedule', Device::SCHEDULE_WORK_HOURS)
            ->where('access_profile_enforced', '!=', $withinWorkHours)
            ->get();

        $toggled = 0;
        foreach ($devices as $device) {
            $targetProfile = $withinWorkHours ? $device->access_profile : Device::PROFILE_NORMAL;
            $comment = $withinWorkHours
                ? "NetWatch Auto Jam Kerja: {$device->access_profile}"
                : 'NetWatch Auto Di Luar Jam Kerja';

            try {
                $this->client->setAccessProfileAddress($router, $device->ip_address, $targetProfile, $comment);
                $device->update(['access_profile_enforced' => $withinWorkHours]);

                $this->audit->record(
                    actor: null,
                    action: 'sync_scheduled_access_profile',
                    targetType: 'device',
                    targetLabel: "{$device->displayName()} [{$device->ip_address}]",
                    beforeState: ['access_profile_enforced' => ! $withinWorkHours],
                    afterState: ['access_profile' => $device->access_profile, 'access_profile_enforced' => $withinWorkHours],
                    notes: $withinWorkHours ? 'Profil akses diaktifkan otomatis sesuai jadwal jam kerja.' : 'Profil akses dilonggarkan otomatis di luar jam kerja.',
                );
                $toggled++;
            } catch (Throwable) {
                // Retry automatically on next polling cycle if router is temporarily unreachable.
            }
        }

        return $toggled;
    }

    /**
     * Remove stray whitelist/profile/block/netwatch-queue registrations for an IP duplicated on another active router.
     */
    public function removeDuplicateRegistration(User $actor, Device $device): Device
    {
        if (! $actor->isAdmin()) {
            throw new DomainException('Hanya Administrator yang diizinkan membersihkan duplikat IP lintas router.');
        }

        if ($device->is_protected) {
            throw new DomainException("Perangkat {$device->displayName()} di {$device->router->name} masuk Daftar Proteksi dan tidak dapat dihapus konfigurasinya.");
        }

        $existsElsewhere = Device::query()
            ->where('ip_address', $device->ip_address)
            ->where('router_id', '!=', $device->router_id)
            ->whereHas('router', fn ($q) => $q->where('is_active', true))
            ->where(function ($q) {
                $q->where('is_internet_allowed', true)
                    ->orWhere('is_blocked', true)
                    ->orWhere('access_profile', '!=', Device::PROFILE_NORMAL)
                    ->orWhereNotNull('simple_queue_group')
                    ->orWhereNotNull('queue_name');
            })
            ->exists();

        if (! $existsElsewhere) {
            throw new DomainException("IP {$device->ip_address} tidak terdaftar di router aktif lain — tidak ada duplikat yang perlu dibersihkan.");
        }

        $router = $device->router;
        $before = [
            'router' => $router->name,
            'is_internet_allowed' => (bool) $device->is_internet_allowed,
            'access_profile' => $device->access_profile ?: Device::PROFILE_NORMAL,
            'is_blocked' => (bool) $device->is_blocked,
            'queue_name' => $device->queue_name,
            'simple_queue_group' => $device->simple_queue_group,
        ];

        $removed = [];
        try {
            if ($device->is_internet_allowed) {
                $this->client->removeAllowedInternetAddress($router, $device->ip_address);
                $removed[] = 'ALLOWED-INTERNET';
            }

            if (($device->access_profile && $device->access_profile !== Device::PROFILE_NORMAL) || $device->access_profile_enforced) {
                $this->client->setAccessProfileAddress(
                    $router,
                    $device->ip_address,
                    Device::PROFILE_NORMAL,
                    "NetWatch ({$actor->name}): hapus duplikat lintas router"
                );
                $removed[] = $device->accessProfileLabel();
            }

            if ($device->is_blocked) {
                $this->client->removeBlockedAddress($router, $device->ip_address);
                $removed[] = 'netwatch-blocked';
            }

            $clearQueue = false;
            if ($device->queue_name && str_starts_with(strtolower($device->queue_name), 'netwatch-')) {
                $this->client->removeSimpleQueue($router, $device->queue_name);
                $removed[] = "Queue {$device->queue_name}";
                $clearQueue = true;
            }

            $updates = [
                'is_internet_allowed' => false,
                'access_profile' => Device::PROFILE_NORMAL,
                'access_profile_schedule' => Device::SCHEDULE_ALWAYS,
                'access_profile_enforced' => false,
                'access_profile_reason' => null,
                'is_blocked' => false,
                'blocked_until' => null,
                'block_reason' => null,
            ];
            if ($clearQueue) {
                $updates['queue_name'] = null;
                $updates['bandwidth_limit_up'] = null;
                $updates['bandwidth_limit_down'] = null;
            }

            $device->update($updates);

            $manualNote = filled($device->simple_queue_group)
                ? " Catatan: grup queue manual \"{$device->simple_queue_group}\" perlu dihapus manual di Winbox jika tidak dipakai."
                : '';

            $this->audit->record(
                actor: $actor,
                action: 'resolve_duplicate_ip',
                targetType: 'device',
                targetLabel: "{$device->displayName()} [{$device->ip_address}] @ {$router->name}",
                beforeState: $before,
                afterState: ['removed' => $removed],
                notes: 'Pembersihan duplikat IP lintas router ('.implode(', ', $removed ?: ['sinkron DB']).').'.$manualNote,
            );

            return $device->fresh();
        } catch (Throwable $e) {
            $this->audit->record(
                actor: $actor,
                action: 'resolve_duplicate_ip',
                targetType: 'device',
                targetLabel: "{$device->displayName()} [{$device->ip_address}] @ {$router->name}",
                beforeState: $before,
                result: 'failed',
                notes: $e->getMessage(),
            );

            throw new DomainException('Gagal membersihkan duplikat IP di MikroTik: '.$e->getMessage(), previous: $e);
        }
    }
}
