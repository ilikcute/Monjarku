<?php

use App\Models\DomainActivity;
use App\Models\ServiceCategory;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $def = collect(DatabaseSeeder::defaultCategoryDefinitions())->firstWhere('slug', 'perbankan');
        $patterns = $def['domain_patterns'] ?? ['*.klikbca.com', '*.bca.co.id'];

        $category = ServiceCategory::query()->where('slug', 'perbankan')->first();
        if (! $category) {
            $category = ServiceCategory::create([
                'slug' => 'perbankan',
                'name' => 'Perbankan',
                'color' => '#14b8a6',
                'domain_patterns' => $patterns,
                'firewall_rule_comment' => 'netwatch-cat-banking',
                'is_system' => false,
                'is_active' => true,
            ]);
        } else {
            $merged = array_values(array_unique(array_merge(
                is_array($category->domain_patterns) ? $category->domain_patterns : [],
                $patterns,
            )));
            $category->update(['domain_patterns' => $merged]);
        }

        // Reclassify historical banking domain activities using exact apex/subdomain match (never loose %bca%).
        DomainActivity::query()
            ->where(function ($q) use ($patterns) {
                foreach ($patterns as $pattern) {
                    $base = str_starts_with($pattern, '*.') ? substr($pattern, 2) : $pattern;
                    $q->orWhere('domain', $base)
                        ->orWhere('domain', 'like', "%.{$base}");
                }
            })
            ->update(['service_category_id' => $category->id]);
    }

    public function down(): void
    {
        // Additive data migration; keep custom Perbankan category intact on rollback.
    }
};
