<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CategoryTrafficSample extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'router_id',
        'service_category_id',
        'device_id',
        'rx_bytes_delta',
        'tx_bytes_delta',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'rx_bytes_delta' => 'integer',
            'tx_bytes_delta' => 'integer',
            'recorded_at' => 'datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    public function serviceCategory(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
