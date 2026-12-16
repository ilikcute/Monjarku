<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('category_traffic_samples', function (Blueprint $table) {
            $table->index(['router_id', 'recorded_at'], 'cat_traffic_router_time_idx');
        });

        Schema::table('isp_link_checks', function (Blueprint $table) {
            $table->index(['router_id', 'target', 'id'], 'isp_checks_router_target_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('category_traffic_samples', function (Blueprint $table) {
            $table->dropIndex('cat_traffic_router_time_idx');
        });

        Schema::table('isp_link_checks', function (Blueprint $table) {
            $table->dropIndex('isp_checks_router_target_id_idx');
        });
    }
};
