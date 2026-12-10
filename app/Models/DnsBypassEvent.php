<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DnsBypassEvent extends Model
{
    public const TYPE_PUBLIC_DNS = 'public_dns';

    public const TYPE_DOT = 'dot';

    public const TYPE_DOH = 'doh';

    protected $fillable = [
        'router_id',
        'device_id',
        'source_ip',
        'bypass_type',
        'target_info',
        'hit_count',
        'first_detected_at',
        'last_detected_at',
    ];

    protected function casts(): array
    {
        return [
            'hit_count' => 'integer',
            'first_detected_at' => 'datetime',
            'last_detected_at' => 'datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
