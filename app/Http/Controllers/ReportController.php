<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\NotificationSetting;
use App\Services\ActiveRouterResolver;
use App\Services\ReportExporter;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly ReportExporter $exporter,
        private readonly ActiveRouterResolver $routerResolver,
    ) {}

    public function index(Request $request): Response
    {
        $routers = $this->routerResolver->resolveRouters($request);
        $period = in_array($request->query('period'), ['daily', 'weekly', 'custom'], true)
            ? (string) $request->query('period')
            : 'daily';
        $from = $request->query('from') ? (string) $request->query('from') : null;
        $to = $request->query('to') ? (string) $request->query('to') : null;

        $report = $routers->isNotEmpty() ? $this->reports->build($routers, $period, $from, $to) : null;
        $primary = $routers->first();
        $setting = $primary ? NotificationSetting::where('router_id', $primary->id)->first() : null;

        return Inertia::render('Reports/Index', [
            'report' => $report,
            'schedule' => [
                'daily_report_enabled' => $setting?->daily_report_enabled ?? false,
                'daily_report_time' => $setting?->daily_report_time ?? '08:00',
                'weekly_report_enabled' => $setting?->weekly_report_enabled ?? false,
                'weekly_report_day' => $setting?->weekly_report_day ?? 1,
            ],
            'technicianMaxBlockMinutes' => (int) ($routers->min('technician_max_block_minutes') ?? 60),
            'accessProfileOptions' => Device::accessProfileOptions(),
        ]);
    }

    public function exportPdf(Request $request): HttpResponse
    {
        Gate::authorize('export-reports');

        $routers = $this->routerResolver->resolveRouters($request);
        abort_if($routers->isEmpty(), 404);

        $period = in_array($request->query('period'), ['daily', 'weekly', 'custom'], true)
            ? (string) $request->query('period')
            : 'daily';

        $report = $this->reports->build(
            $routers,
            $period,
            $request->query('from') ? (string) $request->query('from') : null,
            $request->query('to') ? (string) $request->query('to') : null,
        );

        return $this->exporter->toPdf($report);
    }

    public function exportExcel(Request $request): HttpResponse
    {
        Gate::authorize('export-reports');

        $routers = $this->routerResolver->resolveRouters($request);
        abort_if($routers->isEmpty(), 404);

        $period = in_array($request->query('period'), ['daily', 'weekly', 'custom'], true)
            ? (string) $request->query('period')
            : 'daily';

        $report = $this->reports->build(
            $routers,
            $period,
            $request->query('from') ? (string) $request->query('from') : null,
            $request->query('to') ? (string) $request->query('to') : null,
        );

        return $this->exporter->toExcel($report);
    }
}
