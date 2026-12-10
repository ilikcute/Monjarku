<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrafficAggregate extends Model
{
    protected $fillable = [
        'router_id',
        'interface_name',
        'granularity',
        'bucket_start',
        'avg_rx_bps',
        'max_rx_bps',
        'avg_tx_bps',
        'max_tx_bps',
        'total_rx_bytes',
        'total_tx_bytes',
        'sample_count',
    ];

    protected function casts(): array
    {
        return [
            'bucket_start' => 'datetime',
            'avg_rx_bps' => 'integer',
            'max_rx_bps' => 'integer',
            'avg_tx_bps' => 'integer',
            'max_tx_bps' => 'integer',
            'total_rx_bytes' => 'integer',
            'total_tx_bytes' => 'integer',
            'sample_count' => 'integer',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }
}
