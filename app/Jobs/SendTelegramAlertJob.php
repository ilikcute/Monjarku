<?php

namespace App\Jobs;

use App\Models\AlertEvent;
use App\Models\NotificationSetting;
use App\Services\TelegramNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SendTelegramAlertJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function __construct(public readonly int $alertEventId) {}

    public function handle(TelegramNotifier $notifier): void
    {
        $event = AlertEvent::with('router')->find($this->alertEventId);
        if (! $event) {
            return;
        }

        $setting = NotificationSetting::query()
            ->where('router_id', $event->router_id)
            ->first()
            ?? NotificationSetting::query()->whereNull('router_id')->first();

        if (! $setting || ! $setting->telegram_enabled || ! $setting->isConfigured()) {
            $event->update([
                'telegram_status' => 'skipped',
                'telegram_error' => 'Notifikasi Telegram tidak aktif atau belum dikonfigurasi.',
            ]);

            return;
        }

        $event->increment('telegram_attempts');

        $icon = match ($event->event_type) {
            'resolved' => '✅',
            default => $event->severity === 'critical' ? '🚨' : '⚠️',
        };

        $dashboardUrl = rtrim((string) config('app.url'), '/');
        $time = $event->created_at?->timezone(config('netwatch.timezone', 'Asia/Jakarta'))->format('d/m/Y H:i:s');
        $routerName = e($event->router?->name ?? 'Router');
        $title = e($event->title);
        $message = e($event->message);
        $value = e((string) ($event->current_value ?? '-'));

        $payload = "{$icon} <b>[NetWatch] {$title}</b>\n"
            ."Router: {$routerName}\n"
            ."Waktu: {$time} WIB\n"
            ."Nilai: <code>{$value}</code>\n"
            ."Detail: {$message}\n"
            ."Dashboard: {$dashboardUrl}";

        $notifier->send($setting, $payload);

        $event->update([
            'telegram_status' => 'sent',
            'telegram_error' => null,
            'sent_at' => now(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        AlertEvent::where('id', $this->alertEventId)->update([
            'telegram_status' => 'failed',
            'telegram_error' => $exception ? mb_substr($exception->getMessage(), 0, 500) : 'Gagal setelah 3 kali percobaan.',
        ]);
    }
}
