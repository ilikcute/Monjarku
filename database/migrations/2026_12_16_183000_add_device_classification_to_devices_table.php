<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('device_type', 32)->nullable()->index()->after('custom_label');
            $table->string('device_type_source', 24)->nullable()->after('device_type');
            $table->string('device_model', 120)->nullable()->after('device_type_source');
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropIndex(['device_type']);
            $table->dropColumn(['device_type', 'device_type_source', 'device_model']);
        });
    }
};
