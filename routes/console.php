<?php

use App\Models\AlertRule;
use App\Models\NotificationSetting;
use App\Models\Router;
use App\Services\AlertEvaluatorService;
use App\Services\DataRetentionService;
use App\Services\PollingService;
use App\Services\ReportService;
use App\Services\RouterControlService;
use App\Services\TelegramNotifier;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('netwatch:poll', function (PollingService $polling, RouterControlService $control): void {
    $routers = Router::query()->where('is_active', true)->get();

    foreach ($routers as $router) {
        $result = $polling->pollRouter($router);
        $unblocked = $control->expireTemporaryBlocks($router);
        $scheduled = $control->syncScheduledAccessProfiles($router);

        $status = $result['ok'] ? 'OK' : ($result['skipped'] ?? false ? 'SKIPPED' : 'OFFLINE: '.($result['error'] ?? ''));
        $this->line("[{$router->name}] Poll: {$status} | Auto-unblock: {$unblocked} | Auto-jadwal: {$scheduled}");
    }
})->purpose('Ambil metrik traffic, perangkat, koneksi, DNS, dan ISP dari MikroTik (FR-03).');

Artisan::command('netwatch:check-health', function (AlertEvaluatorService $alerts): void {
    $routers = Router::query()->where('is_active', true)->get();

    foreach ($routers as $router) {
        $events = $alerts->evaluate($router, [AlertRule::METRIC_POLLING_STALLED]);
        $this->line("[{$router->name}] Self-health check selesai, alert baru: ".count($events));
    }
})->purpose('Periksa kesehatan polling NetWatch (peringatan bila berhenti > 5 menit).');

Artisan::command('netwatch:aggregate', function (DataRetentionService $retention): void {
    $routers = Router::query()->where('is_active', true)->get();

    foreach ($routers as $router) {
        $buckets = $retention->aggregate($router);
        $pruned = $retention->prune($router);
        $this->line("[{$router->name}] Agregasi: {$buckets} bucket | Pruned: ".json_encode($pruned));
    }
})->purpose('Agregasi data traffic per jam/hari dan hapus data melewati masa retensi (FR-11).');

Artisan::command('netwatch:send-scheduled-report', function (ReportService $reports, TelegramNotifier $telegram): void {
    $tz = config('netwatch.timezone', 'Asia/Jakarta');
    $now = now()->timezone($tz);
    $currentHour = $now->format('H:00');
    $currentDow = (int) $now->dayOfWeekIso; // 1 = Monday .. 7 = Sunday

    $settings = NotificationSetting::query()
        ->with('router')
        ->where('telegram_enabled', true)
        ->get();

    foreach ($settings as $setting) {
        if (! $setting->router || ! $setting->isConfigured()) {
            continue;
        }

        $dailyHour = substr($setting->daily_report_time, 0, 2).':00';
        $dailyKey = "netwatch:scheduled-report:{$setting->id}:daily:{$now->toDateString()}";
        if ($setting->daily_report_enabled && $dailyHour === $currentHour && ! Cache::has($dailyKey)) {
            try {
                $report = $reports->build($setting->router, 'daily');
                $telegram->send($setting, $reports->formatTelegramSummary($report));
                Cache::put($dailyKey, true, now()->addHours(25));
                $this->line("[{$setting->router->name}] Laporan harian terkirim ke Telegram.");
            } catch (Throwable $e) {
                Log::warning("Scheduled daily Telegram report failed for {$setting->router->name}: {$e->getMessage()}");
                $this->error("[{$setting->router->name}] Gagal kirim laporan harian: {$e->getMessage()}");
            }
        }

        $weeklyKey = "netwatch:scheduled-report:{$setting->id}:weekly:{$now->format('o-W')}";
        if ($setting->weekly_report_enabled && $setting->weekly_report_day === $currentDow && $dailyHour === $currentHour && ! Cache::has($weeklyKey)) {
            try {
                $report = $reports->build($setting->router, 'weekly');
                $telegram->send($setting, $reports->formatTelegramSummary($report));
                Cache::put($weeklyKey, true, now()->addDays(8));
                $this->line("[{$setting->router->name}] Laporan mingguan terkirim ke Telegram.");
            } catch (Throwable $e) {
                Log::warning("Scheduled weekly Telegram report failed for {$setting->router->name}: {$e->getMessage()}");
                $this->error("[{$setting->router->name}] Gagal kirim laporan mingguan: {$e->getMessage()}");
            }
        }
    }
})->purpose('Kirim ringkasan laporan harian/mingguan otomatis ke Telegram (FR-19).');

// Scheduled jobs with overlap protection (FR-03, FR-11, FR-19, NFR Keandalan).
Schedule::command('netwatch:poll')->everyMinute()->withoutOverlapping(5);
Schedule::command('netwatch:check-health')->everyMinute()->withoutOverlapping(2);
Schedule::command('queue:work --stop-when-empty --max-time=45 --tries=3')->everyMinute()->withoutOverlapping(2);
Schedule::command('netwatch:aggregate')->hourly()->withoutOverlapping(30);
Schedule::command('netwatch:send-scheduled-report')->hourly()->withoutOverlapping(10);
