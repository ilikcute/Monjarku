<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('routers', function (Blueprint $table) {
            $table->string('work_hours_start', 5)->default('08:00')->after('aggregate_retention_months');
            $table->string('work_hours_end', 5)->default('17:00')->after('work_hours_start');
            $table->json('work_hours_days')->nullable()->after('work_hours_end');
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->string('access_profile_schedule', 20)->default('always')->after('access_profile_reason');
            $table->boolean('access_profile_enforced')->default(false)->after('access_profile_schedule');
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['access_profile_schedule', 'access_profile_enforced']);
        });

        Schema::table('routers', function (Blueprint $table) {
            $table->dropColumn(['work_hours_start', 'work_hours_end', 'work_hours_days']);
        });
    }
};
