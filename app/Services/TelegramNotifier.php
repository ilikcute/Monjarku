<?php

namespace App\Services;

use App\Models\NotificationSetting;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TelegramNotifier
{
    public function send(NotificationSetting $setting, string $text): void
    {
        if (! $setting->isConfigured()) {
            throw new RuntimeException('Token Bot Telegram atau Chat ID belum dikonfigurasi.');
        }

        $url = "https://api.telegram.org/bot{$setting->telegram_bot_token}/sendMessage";

        $response = Http::timeout(10)
            ->asJson()
            ->post($url, [
                'chat_id' => $setting->telegram_chat_id,
                'text' => $text,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]);

        if (! $response->successful() || ! ($response->json('ok') === true)) {
            $desc = (string) ($response->json('description') ?? "HTTP {$response->status()}");
            throw new RuntimeException("Gagal mengirim Telegram: {$desc}");
        }
    }
}
