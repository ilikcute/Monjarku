<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Device extends Model
{
    public const PROFILE_NORMAL = 'normal';

    public const PROFILE_BLOCK_GAME_SOSMED = 'block_game_sosmed';

    public const PROFILE_ONLY_CHAT_GOOGLE = 'only_chat_google';

    public const SCHEDULE_ALWAYS = 'always';

    public const SCHEDULE_WORK_HOURS = 'work_hours';

    public const TYPE_COMPUTER = 'computer';

    public const TYPE_PHONE = 'phone';

    public const TYPE_ACCESS_POINT = 'access_point';

    public const TYPE_SWITCH = 'switch';

    public const TYPE_ROUTER = 'router';

    public const TYPE_SERVER = 'server';

    public const TYPE_CCTV = 'cctv';

    public const TYPE_OTHER = 'other';

    public const TYPE_SOURCE_MANUAL = 'manual';

    public const TYPE_SOURCE_NEIGHBOR = 'neighbor';

    public const TYPE_SOURCE_COMMENT = 'mikrotik_comment';

    public const TYPE_SOURCE_DOMAIN = 'domain_estimate';

    protected $attributes = [
        'is_online' => false,
        'is_protected' => false,
        'is_internet_allowed' => false,
        'is_blocked' => false,
        'access_profile' => self::PROFILE_NORMAL,
        'access_profile_schedule' => self::SCHEDULE_ALWAYS,
        'access_profile_enforced' => false,
        'dns_bypass_suspected' => false,
        'last_rx_bytes' => 0,
        'last_tx_bytes' => 0,
        'current_rx_bps' => 0,
        'current_tx_bps' => 0,
    ];

    protected $fillable = [
        'router_id',
        'ip_address',
        'mac_address',
        'hostname',
        'custom_label',
        'device_type',
        'device_type_source',
        'device_model',
        'is_online',
        'is_protected',
        'is_internet_allowed',
        'is_blocked',
        'blocked_until',
        'block_reason',
        'access_profile',
        'access_profile_reason',
        'access_profile_schedule',
        'access_profile_enforced',
        'bandwidth_limit_up',
        'bandwidth_limit_down',
        'queue_name',
        'simple_queue_group',
        'isp_pin_list',
        'dns_bypass_suspected',
        'last_rx_bytes',
        'last_tx_bytes',
        'current_rx_bps',
        'current_tx_bps',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'is_online' => 'boolean',
            'is_protected' => 'boolean',
            'is_internet_allowed' => 'boolean',
            'is_blocked' => 'boolean',
            'blocked_until' => 'datetime',
            'access_profile_enforced' => 'boolean',
            'dns_bypass_suspected' => 'boolean',
            'last_rx_bytes' => 'integer',
            'last_tx_bytes' => 'integer',
            'current_rx_bps' => 'integer',
            'current_tx_bps' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    public function trafficSamples(): HasMany
    {
        return $this->hasMany(DeviceTrafficSample::class);
    }

    public function domainActivities(): HasMany
    {
        return $this->hasMany(DomainActivity::class);
    }

    public function dnsBypassEvents(): HasMany
    {
        return $this->hasMany(DnsBypassEvent::class);
    }

    public function displayName(): string
    {
        return $this->custom_label ?: ($this->hostname ?: $this->ip_address);
    }

    /**
     * @return array<int, array{value: string, label: string, short_label: string, description: string, list_name: ?string}>
     */
    public static function accessProfileOptions(): array
    {
        return [
            [
                'value' => self::PROFILE_NORMAL,
                'label' => 'Normal (Sesuai Kebijakan Router)',
                'short_label' => 'Normal',
                'description' => 'Tidak ada pembatasan aplikasi/situs tambahan dari NetWatch.',
                'list_name' => null,
            ],
            [
                'value' => self::PROFILE_BLOCK_GAME_SOSMED,
                'label' => 'Pola A: Blokir Game & Sosmed',
                'short_label' => 'Blokir Game & Sosmed',
                'description' => 'WhatsApp, Telegram, Google, & web kerja tetap lancar; YouTube, TikTok, Instagram, Facebook, & Game Online diblokir.',
                'list_name' => 'netwatch-block-game-sosmed',
            ],
            [
                'value' => self::PROFILE_ONLY_CHAT_GOOGLE,
                'label' => 'Pola B: Hanya WA, Telegram & Google',
                'short_label' => 'Hanya WA/TG/Google',
                'description' => 'Hanya boleh LAN/HO, WhatsApp, Telegram, & Google (tanpa YouTube); semua situs, sosmed, game, & VPN lain diblokir total.',
                'list_name' => 'netwatch-only-chat-google',
            ],
        ];
    }

    public function accessProfileLabel(): string
    {
        return match ($this->access_profile) {
            self::PROFILE_BLOCK_GAME_SOSMED => 'Blokir Game & Sosmed',
            self::PROFILE_ONLY_CHAT_GOOGLE => 'Hanya WA/TG/Google',
            default => 'Normal',
        };
    }

    /**
     * Config tags registered for this device on its MikroTik router (used for cross-router duplicate audit).
     *
     * @return array<int, string>
     */
    public function routerRegistrationTags(): array
    {
        $tags = [];
        if ($this->is_internet_allowed) {
            $tags[] = 'ALLOWED-INTERNET';
        }
        if ($this->access_profile === self::PROFILE_ONLY_CHAT_GOOGLE) {
            $tags[] = 'Pola B';
        } elseif ($this->access_profile === self::PROFILE_BLOCK_GAME_SOSMED) {
            $tags[] = 'Pola A';
        }
        if ($this->is_blocked) {
            $tags[] = 'Diblokir';
        }
        if (filled($this->simple_queue_group)) {
            $tags[] = 'Queue: '.$this->simple_queue_group;
        } elseif (filled($this->queue_name)) {
            $tags[] = 'Queue: '.$this->queue_name;
        }
        if (filled($this->isp_pin_list)) {
            $tags[] = 'Pin: '.$this->isp_pin_list;
        }

        return $tags;
    }

    public function hasRouterRegistration(): bool
    {
        return $this->routerRegistrationTags() !== [];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function deviceTypeOptions(): array
    {
        return [
            ['value' => self::TYPE_COMPUTER, 'label' => 'Komputer / PC'],
            ['value' => self::TYPE_PHONE, 'label' => 'Handphone'],
            ['value' => self::TYPE_ACCESS_POINT, 'label' => 'Access Point / WiFi'],
            ['value' => self::TYPE_SWITCH, 'label' => 'Switch'],
            ['value' => self::TYPE_ROUTER, 'label' => 'Router'],
            ['value' => self::TYPE_SERVER, 'label' => 'Server / VM'],
            ['value' => self::TYPE_CCTV, 'label' => 'CCTV / DVR'],
            ['value' => self::TYPE_OTHER, 'label' => 'Lainnya'],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function deviceTypeValues(): array
    {
        return array_column(self::deviceTypeOptions(), 'value');
    }

    public function deviceTypeLabel(): ?string
    {
        return match ($this->device_type) {
            self::TYPE_COMPUTER => 'Komputer / PC',
            self::TYPE_PHONE => 'Handphone',
            self::TYPE_ACCESS_POINT => 'Access Point / WiFi',
            self::TYPE_SWITCH => 'Switch',
            self::TYPE_ROUTER => 'Router',
            self::TYPE_SERVER => 'Server / VM',
            self::TYPE_CCTV => 'CCTV / DVR',
            self::TYPE_OTHER => 'Lainnya',
            default => null,
        };
    }

    public function deviceTypeSourceLabel(): ?string
    {
        return match ($this->device_type_source) {
            self::TYPE_SOURCE_MANUAL => 'Manual Admin',
            self::TYPE_SOURCE_NEIGHBOR => 'Deteksi LLDP/MNDP',
            self::TYPE_SOURCE_COMMENT => 'Label MikroTik',
            self::TYPE_SOURCE_DOMAIN => 'Perkiraan Domain',
            default => null,
        };
    }
}
