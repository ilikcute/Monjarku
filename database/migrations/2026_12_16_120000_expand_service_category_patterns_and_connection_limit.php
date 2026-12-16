<?php

use App\Models\Router;
use App\Models\ServiceCategory;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        foreach (DatabaseSeeder::defaultCategoryDefinitions() as $def) {
            $existing = ServiceCategory::query()->where('slug', $def['slug'])->first();
            if (! $existing) {
                continue;
            }

            $merged = array_values(array_unique(array_merge(
                is_array($existing->domain_patterns) ? $existing->domain_patterns : [],
                $def['domain_patterns'],
            )));

            $existing->update(['domain_patterns' => $merged]);
        }

        // Upgrade routers still on the legacy 500-connection slice limit so high-traffic WAN flows are not truncated.
        Router::query()
            ->where('connection_read_limit', '<=', 500)
            ->update(['connection_read_limit' => 2000]);
    }

    public function down(): void
    {
        // Additive data migration; keep custom/expanded patterns intact on rollback.
    }
};
