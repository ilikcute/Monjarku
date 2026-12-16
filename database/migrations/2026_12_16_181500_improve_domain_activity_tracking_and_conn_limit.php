<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domain_activities', function (Blueprint $table) {
            $table->unsignedBigInteger('last_snapshot_rx_bytes')->default(0)->after('tx_bytes');
            $table->unsignedBigInteger('last_snapshot_tx_bytes')->default(0)->after('last_snapshot_rx_bytes');
            $table->string('sample_targets', 255)->nullable()->after('domain');
        });

        // Raise legacy 2000-connection caps so busy routers (3.5k-5k conntrack) don't truncate active flows.
        DB::table('routers')
            ->where('connection_read_limit', '<', 4000)
            ->update(['connection_read_limit' => 4000]);

        // Close pre-existing multi-day zombie sessions cleanly so daily tracking starts fresh.
        $todayStartUtc = now(config('netwatch.timezone', 'Asia/Jakarta'))->startOfDay()->utc();
        DB::table('domain_activities')
            ->where('status', 'active')
            ->where('started_at', '<', $todayStartUtc)
            ->update([
                'status' => 'ended',
                'ended_at' => DB::raw('last_seen_at'),
                'rx_bps' => 0,
                'tx_bps' => 0,
            ]);
    }

    public function down(): void
    {
        Schema::table('domain_activities', function (Blueprint $table) {
            $table->dropColumn(['last_snapshot_rx_bytes', 'last_snapshot_tx_bytes', 'sample_targets']);
        });
    }
};
