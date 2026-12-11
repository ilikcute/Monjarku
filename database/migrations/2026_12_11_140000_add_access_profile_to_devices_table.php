<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('access_profile', 32)->default('normal')->index()->after('block_reason');
            $table->string('access_profile_reason', 200)->nullable()->after('access_profile');
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropIndex(['access_profile']);
            $table->dropColumn(['access_profile', 'access_profile_reason']);
        });
    }
};
