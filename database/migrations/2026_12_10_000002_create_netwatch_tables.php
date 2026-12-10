<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('routers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('host', 255);
            $table->unsignedSmallInteger('port')->default(8728);
            $table->boolean('use_ssl')->default(false);
            $table->text('read_username')->nullable();
            $table->text('read_password')->nullable();
            $table->text('write_username')->nullable();
            $table->text('write_password')->nullable();
            $table->string('wan_interface', 64)->default('ether1');
            $table->unsignedInteger('wan_capacity_mbps')->default(100);
            $table->json('monitored_interfaces')->nullable();
            $table->json('isp_ping_targets')->nullable();
            $table->unsignedInteger('connection_read_limit')->default(500);
            $table->unsignedSmallInteger('polling_interval_seconds')->default(60);
            $table->unsignedSmallInteger('session_timeout_minutes')->default(5);
            $table->unsignedSmallInteger('technician_max_block_minutes')->default(60);
            $table->unsignedSmallInteger('raw_retention_days')->default(30);
            $table->unsignedSmallInteger('aggregate_retention_months')->default(12);
            $table->string('status', 20)->default('unknown');
            $table->unsignedTinyInteger('cpu_load')->default(0);
            $table->unsignedInteger('memory_used_mb')->default(0);
            $table->unsignedInteger('memory_total_mb')->default(0);
            $table->string('uptime', 64)->nullable();
            $table->string('routeros_version', 64)->nullable();
            $table->timestamp('last_polled_at')->nullable();
            $table->text('last_error')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('router_id')->constrained()->cascadeOnDelete();
            $table->string('ip_address', 45);
            $table->string('mac_address', 32)->nullable();
            $table->string('hostname', 255)->nullable();
            $table->string('custom_label', 120)->nullable();
            $table->boolean('is_online')->default(false);
            $table->boolean('is_protected')->default(false);
            $table->boolean('is_blocked')->default(false);
            $table->timestamp('blocked_until')->nullable();
            $table->string('block_reason', 255)->nullable();
            $table->string('bandwidth_limit_up', 32)->nullable();
            $table->string('bandwidth_limit_down', 32)->nullable();
            $table->string('queue_name', 120)->nullable();
            $table->boolean('dns_bypass_suspected')->default(false);
            $table->unsignedBigInteger('last_rx_bytes')->default(0);
            $table->unsignedBigInteger('last_tx_bytes')->default(0);
            $table->unsignedBigInteger('current_rx_bps')->default(0);
            $table->unsignedBigInteger('current_tx_bps')->default(0);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['router_id', 'ip_address'], 'devices_router_ip_unique');
            $table->index(['router_id', 'is_online'], 'devices_router_online_idx');
            $table->index(['router_id', 'is_blocked', 'blocked_until'], 'devices_router_blocked_idx');
        });

        Schema::create('traffic_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('router_id')->constrained()->cascadeOnDelete();
            $table->string('interface_name', 64);
            $table->unsignedBigInteger('rx_bytes_counter')->default(0);
            $table->unsignedBigInteger('tx_bytes_counter')->default(0);
            $table->unsignedBigInteger('rx_bps')->default(0);
            $table->unsignedBigInteger('tx_bps')->default(0);
            $table->timestamp('recorded_at');

            $table->index(['router_id', 'interface_name', 'recorded_at'], 'traffic_router_iface_time_idx');
        });

        Schema::create('traffic_aggregates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('router_id')->constrained()->cascadeOnDelete();
            $table->string('interface_name', 64);
            $table->string('granularity', 16);
            $table->timestamp('bucket_start');
            $table->unsignedBigInteger('avg_rx_bps')->default(0);
            $table->unsignedBigInteger('max_rx_bps')->default(0);
            $table->unsignedBigInteger('avg_tx_bps')->default(0);
            $table->unsignedBigInteger('max_tx_bps')->default(0);
            $table->unsignedBigInteger('total_rx_bytes')->default(0);
            $table->unsignedBigInteger('total_tx_bytes')->default(0);
            $table->unsignedInteger('sample_count')->default(0);
            $table->timestamps();

            $table->unique(
                ['router_id', 'interface_name', 'granularity', 'bucket_start'],
                'traffic_agg_unique'
            );
        });

        Schema::create('device_traffic_samples', function (Blueprint $table) {
            $table->id();
            $table->foreignId('router_id')->constrained()->cascadeOnDelete();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('rx_bytes_delta')->default(0);
            $table->unsignedBigInteger('tx_bytes_delta')->default(0);
            $table->unsignedBigInteger('rx_bps')->default(0);
            $table->unsignedBigInteger('tx_bps')->default(0);
            $table->timestamp('recorded_at');

            $table->index(['router_id', 'recorded_at'], 'dev_traffic_router_time_idx');
            $table->index(['device_id', 'recorded_at'], 'dev_traffic_device_time_idx');
        });

        Schema::create('service_categories', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name', 100);
            $table->string('color', 20)->default('#6366f1');
            $table->json('domain_patterns')->nullable();
            $table->string('firewall_rule_comment', 120)->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('category_traffic_samples', function (Blueprint $table) {
            $table->id();
            $table->foreignId('router_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_category_id')->constrained()->cascadeOnDelete();
            $table->foreignId('device_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('rx_bytes_delta')->default(0);
            $table->unsignedBigInteger('tx_bytes_delta')->default(0);
            $table->timestamp('recorded_at');

            $table->index(['router_id', 'service_category_id', 'recorded_at'], 'cat_traffic_router_cat_time_idx');
        });

        Schema::create('domain_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('router_id')->constrained()->cascadeOnDelete();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('domain', 255);
            $table->boolean('is_cdn_estimate')->default(false);
            $table->boolean('is_dns_unmonitored')->default(false);
            $table->unsignedBigInteger('rx_bytes')->default(0);
            $table->unsignedBigInteger('tx_bytes')->default(0);
            $table->unsignedBigInteger('rx_bps')->default(0);
            $table->unsignedBigInteger('tx_bps')->default(0);
            $table->timestamp('started_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('status', 16)->default('active');
            $table->timestamps();

            $table->index(['router_id', 'device_id', 'status'], 'dom_act_router_dev_status_idx');
            $table->index(['router_id', 'last_seen_at'], 'dom_act_router_seen_idx');
            $table->index(['router_id', 'domain'], 'dom_act_router_domain_idx');
        });

        Schema::create('dns_bypass_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('router_id')->constrained()->cascadeOnDelete();
            $table->foreignId('device_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source_ip', 45);
            $table->string('bypass_type', 20);
            $table->string('target_info', 255)->nullable();
            $table->unsignedBigInteger('hit_count')->default(1);
            $table->timestamp('first_detected_at');
            $table->timestamp('last_detected_at');
            $table->timestamps();

            $table->index(['router_id', 'bypass_type', 'last_detected_at'], 'dns_bypass_router_type_idx');
            $table->index(['router_id', 'source_ip', 'bypass_type'], 'dns_bypass_router_ip_type_idx');
        });

        Schema::create('isp_link_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('router_id')->constrained()->cascadeOnDelete();
            $table->string('target', 100);
            $table->string('status', 16);
            $table->decimal('latency_ms', 8, 2)->nullable();
            $table->unsignedTinyInteger('packet_loss_percent')->default(0);
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->timestamp('checked_at');

            $table->index(['router_id', 'checked_at'], 'isp_checks_router_time_idx');
            $table->index(['router_id', 'status', 'checked_at'], 'isp_checks_router_status_idx');
        });

        Schema::create('alert_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('router_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('metric_type', 40);
            $table->decimal('threshold_value', 10, 2)->nullable();
            $table->unsignedSmallInteger('duration_minutes')->default(1);
            $table->unsignedSmallInteger('cooldown_minutes')->default(15);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_currently_firing')->default(false);
            $table->timestamp('last_triggered_at')->nullable();
            $table->timestamps();

            $table->index(['router_id', 'metric_type', 'is_active'], 'alert_rules_router_metric_idx');
        });

        Schema::create('alert_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('router_id')->constrained()->cascadeOnDelete();
            $table->foreignId('alert_rule_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event_type', 20);
            $table->string('severity', 20)->default('warning');
            $table->string('title', 160);
            $table->text('message');
            $table->string('current_value', 100)->nullable();
            $table->string('telegram_status', 20)->default('pending');
            $table->text('telegram_error')->nullable();
            $table->unsignedTinyInteger('telegram_attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['router_id', 'created_at'], 'alert_events_router_time_idx');
        });

        Schema::create('notification_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('router_id')->nullable()->constrained()->cascadeOnDelete();
            $table->text('telegram_bot_token')->nullable();
            $table->text('telegram_chat_id')->nullable();
            $table->boolean('telegram_enabled')->default(false);
            $table->boolean('daily_report_enabled')->default(false);
            $table->string('daily_report_time', 5)->default('08:00');
            $table->boolean('weekly_report_enabled')->default(false);
            $table->unsignedTinyInteger('weekly_report_day')->default(1);
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor_name', 120);
            $table->string('actor_role', 20);
            $table->string('action', 64);
            $table->string('target_type', 64)->nullable();
            $table->string('target_label', 255)->nullable();
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->string('result', 20)->default('success');
            $table->text('notes')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['action', 'created_at'], 'audit_logs_action_time_idx');
            $table->index(['user_id', 'created_at'], 'audit_logs_user_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('notification_settings');
        Schema::dropIfExists('alert_events');
        Schema::dropIfExists('alert_rules');
        Schema::dropIfExists('isp_link_checks');
        Schema::dropIfExists('dns_bypass_events');
        Schema::dropIfExists('domain_activities');
        Schema::dropIfExists('category_traffic_samples');
        Schema::dropIfExists('service_categories');
        Schema::dropIfExists('device_traffic_samples');
        Schema::dropIfExists('traffic_aggregates');
        Schema::dropIfExists('traffic_metrics');
        Schema::dropIfExists('devices');
        Schema::dropIfExists('routers');
    }
};
