<?php

use App\Models\DomainActivity;
use App\Models\ServiceCategory;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('isp_pin_list', 64)->nullable()->index()->after('simple_queue_group');
        });

        $def = collect(DatabaseSeeder::defaultCategoryDefinitions())->firstWhere('slug', 'meeting-komunikasi');
        $patterns = $def['domain_patterns'] ?? [
            '*.zoom.us',
            '*.zoomgov.com',
            'meet.google.com',
            '*.teams.microsoft.com',
            '*.webex.com',
            '*.whatsapp.net',
            '*.whatsapp.com',
            '*.telegram.org',
            '*.t.me',
        ];

        $category = ServiceCategory::query()->where('slug', 'meeting-komunikasi')->first();
        if (! $category) {
            $category = ServiceCategory::create([
                'slug' => 'meeting-komunikasi',
                'name' => 'Meeting & Komunikasi',
                'color' => '#3b82f6',
                'domain_patterns' => $patterns,
                'firewall_rule_comment' => 'netwatch-cat-meeting',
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

        // Reclassify historical Zoom, Meet, WhatsApp, & Telegram sessions into Meeting & Komunikasi.
        DomainActivity::query()
            ->where(function ($q) use ($patterns) {
                foreach ($patterns as $pattern) {
                    $base = str_starts_with($pattern, '*.') ? substr($pattern, 2) : $pattern;
                    $q->orWhere('domain', $base)
                        ->orWhere('domain', 'like', "%.{$base}");
                }
                $q->orWhere('domain', 'like', 'whatsapp%');
            })
            ->update(['service_category_id' => $category->id]);
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropIndex(['isp_pin_list']);
            $table->dropColumn('isp_pin_list');
        });
    }
};
