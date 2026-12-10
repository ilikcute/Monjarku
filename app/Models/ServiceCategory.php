<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceCategory extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'color',
        'domain_patterns',
        'firewall_rule_comment',
        'is_system',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'domain_patterns' => 'array',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function trafficSamples(): HasMany
    {
        return $this->hasMany(CategoryTrafficSample::class);
    }

    public function domainActivities(): HasMany
    {
        return $this->hasMany(DomainActivity::class);
    }
}
