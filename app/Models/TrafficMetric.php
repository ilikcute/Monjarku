<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrafficMetric extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'router_id',
        'interface_name',
        'rx_bytes_counter',
        'tx_bytes_counter',
        'rx_bps',
        'tx_bps',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'rx_bytes_counter' => 'integer',
            'tx_bytes_counter' => 'integer',
            'rx_bps' => 'integer',
            'tx_bps' => 'integer',
            'recorded_at' => 'datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }
}
