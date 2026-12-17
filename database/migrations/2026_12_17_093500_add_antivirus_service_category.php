<?php

use App\Models\DomainActivity;
use App\Models\ServiceCategory;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $category = ServiceCategory::query()->where('slug', 'antivirus')->first();

        if (! $category) {
            $category = ServiceCategory::create([
                'slug' => 'antivirus',
                'name' => 'Antivirus',
                'color' => '#0ea5e9',
                'domain_patterns' => ['*trendmicro*'],
                'firewall_rule_comment' => 'netwatch-cat-antivirus',
                'is_system' => false,
                'is_active' => true,
            ]);
        } else {
            $patterns = is_array($category->domain_patterns) ? $category->domain_patterns : [];
            if (! in_array('*trendmicro*', $patterns, true)) {
                $patterns[] = '*trendmicro*';
                $category->update(['domain_patterns' => array_values($patterns)]);
            }
        }

        // Reclassify historical Trend Micro sessions so Bandwidth & Reports reflect Antivirus immediately.
        DomainActivity::query()
            ->where('domain', 'like', '%trendmicro%')
            ->update(['service_category_id' => $category->id]);
    }

    public function down(): void
    {
        // Additive data migration; keep custom Antivirus category intact on rollback.
    }
};
