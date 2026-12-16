<?php

namespace App\Http\Controllers;

use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\NotificationSetting;
use App\Services\ActiveRouterResolver;
use App\Services\AuditLogger;
use App\Services\TelegramNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class AlertController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TelegramNotifier $telegram,
        private readonly ActiveRouterResolver $routerResolver,
    ) {}

    public function index(Request $request): Response
    {
        $routers = $this->routerResolver->resolveRouters($request);
        $routerIds = $routers->pluck('id')->all();
        $primaryRouter = $routers->first();
        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        $rules = $routerIds !== []
            ? AlertRule::with('router:id,name')
                ->whereIn('router_id', $routerIds)
                ->orderBy('router_id')
                ->orderBy('id')
                ->get()
                ->map(fn (AlertRule $r) => [
                    'id' => $r->id,
                    'router_name' => $r->router?->name ?? '-',
                    'name' => $r->name,
                    'metric_type' => $r->metric_type,
                    'threshold_value' => $r->threshold_value,
                    'duration_minutes' => $r->duration_minutes,
                    'cooldown_minutes' => $r->cooldown_minutes,
                    'is_active' => $r->is_active,
                    'is_currently_firing' => $r->is_currently_firing,
                    'last_triggered_at' => $r->last_triggered_at?->timezone($tz)->format('H:i, d M Y'),
                ])->all()
            : [];

        $events = AlertEvent::query()
            ->with('router:id,name')
            ->when($routerIds !== [], fn ($q) => $q->whereIn('router_id', $routerIds))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->through(fn (AlertEvent $e) => [
                'id' => $e->id,
                'router_name' => $e->router?->name ?? '-',
                'event_type' => $e->event_type,
                'severity' => $e->severity,
                'title' => $e->title,
                'message' => $e->message,
                'current_value' => $e->current_value ?? '-',
                'telegram_status' => $e->telegram_status,
                'telegram_error' => $e->telegram_error,
                'telegram_attempts' => $e->telegram_attempts,
                'created_at' => $e->created_at?->timezone($tz)->format('H:i:s, d M Y'),
            ]);

        $setting = $primaryRouter ? NotificationSetting::where('router_id', $primaryRouter->id)->first() : null;

        return Inertia::render('Alerts/Index', [
            'rules' => $rules,
            'events' => $events,
            'telegram' => [
                'telegram_enabled' => $setting?->telegram_enabled ?? false,
                'is_configured' => $setting?->isConfigured() ?? false,
                'daily_report_enabled' => $setting?->daily_report_enabled ?? false,
                'daily_report_time' => $setting?->daily_report_time ?? '08:00',
                'weekly_report_enabled' => $setting?->weekly_report_enabled ?? false,
                'weekly_report_day' => $setting?->weekly_report_day ?? 1,
            ],
        ]);
    }

    public function updateRule(Request $request, AlertRule $alertRule): RedirectResponse
    {
        Gate::authorize('manage-alerts');

        $data = $request->validate([
            'threshold_value' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:120'],
            'cooldown_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'is_active' => ['required', 'boolean'],
        ]);

        $before = [
            'threshold_value' => $alertRule->threshold_value,
            'duration_minutes' => $alertRule->duration_minutes,
            'cooldown_minutes' => $alertRule->cooldown_minutes,
            'is_active' => $alertRule->is_active,
        ];

        $alertRule->update($data);

        $this->audit->record(
            actor: $request->user(),
            action: 'update_alert_rule',
            targetType: 'alert_rule',
            targetLabel: $alertRule->name,
            beforeState: $before,
            afterState: $data,
        );

        return back()->with('success', "Aturan alert \"{$alertRule->name}\" berhasil diperbarui.");
    }

    public function updateTelegram(Request $request): RedirectResponse
    {
        Gate::authorize('manage-alerts');

        $data = $request->validate([
            'telegram_bot_token' => ['nullable', 'string', 'max:255'],
            'telegram_chat_id' => ['nullable', 'string', 'max:100'],
            'telegram_enabled' => ['required', 'boolean'],
            'daily_report_enabled' => ['required', 'boolean'],
            'daily_report_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'weekly_report_enabled' => ['required', 'boolean'],
            'weekly_report_day' => ['required', 'integer', 'min:1', 'max:7'],
        ]);

        $routers = $this->routerResolver->resolveRouters($request);
        $update = [
            'telegram_enabled' => $data['telegram_enabled'],
            'daily_report_enabled' => $data['daily_report_enabled'],
            'daily_report_time' => $data['daily_report_time'],
            'weekly_report_enabled' => $data['weekly_report_enabled'],
            'weekly_report_day' => $data['weekly_report_day'],
        ];

        if (filled($data['telegram_bot_token'])) {
            $update['telegram_bot_token'] = trim($data['telegram_bot_token']);
        }
        if (filled($data['telegram_chat_id'])) {
            $update['telegram_chat_id'] = trim($data['telegram_chat_id']);
        }

        // Apply Telegram configuration to all currently monitored routers (1 router or all routers).
        foreach ($routers as $router) {
            $setting = NotificationSetting::firstOrNew(['router_id' => $router->id]);
            $setting->fill($update)->save();
        }

        // Never store raw bot tokens or chat IDs in audit logs.
        $this->audit->record(
            actor: $request->user(),
            action: 'update_telegram_settings',
            targetType: 'notification_setting',
            targetLabel: $routers->count() > 1
                ? "Pengaturan Notifikasi Telegram ({$routers->count()} Router)"
                : 'Pengaturan Notifikasi Telegram',
            afterState: [
                'telegram_enabled' => $data['telegram_enabled'],
                'credentials_updated' => filled($data['telegram_bot_token']) || filled($data['telegram_chat_id']),
                'daily_report_enabled' => $data['daily_report_enabled'],
                'weekly_report_enabled' => $data['weekly_report_enabled'],
            ],
        );

        return back()->with('success', 'Pengaturan notifikasi Telegram berhasil disimpan.');
    }

    public function testTelegram(Request $request): RedirectResponse
    {
        Gate::authorize('manage-alerts');

        $router = $this->routerResolver->resolveSingle($request);
        $setting = $router ? NotificationSetting::where('router_id', $router->id)->first() : null;

        if (! $setting || ! $setting->isConfigured()) {
            return back()->with('error', 'Simpan Token Bot dan Chat ID Telegram terlebih dahulu sebelum mengirim pesan tes.');
        }

        try {
            $this->telegram->send(
                $setting,
                "✅ <b>[NetWatch] Tes Koneksi Telegram Berhasil</b>\n"
                .'Dikirim oleh: '.e($request->user()->name)."\n"
                .'Waktu: '.now()->timezone(config('netwatch.timezone', 'Asia/Jakarta'))->format('d/m/Y H:i:s').' WIB'
            );

            return back()->with('success', 'Pesan tes berhasil dikirim ke Telegram!');
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
