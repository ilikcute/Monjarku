<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceTrafficSample extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'router_id',
        'device_id',
        'rx_bytes_delta',
        'tx_bytes_delta',
        'rx_bps',
        'tx_bps',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'rx_bytes_delta' => 'integer',
            'tx_bytes_delta' => 'integer',
            'rx_bps' => 'integer',
            'tx_bps' => 'integer',
            'recorded_at' => 'datetime',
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
