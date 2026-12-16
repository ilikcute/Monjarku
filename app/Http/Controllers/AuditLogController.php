<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Services\ReportExporter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class AuditLogController extends Controller
{
    public function __construct(private readonly ReportExporter $exporter) {}

    public function index(Request $request): Response
    {
        $query = $this->filteredQuery($request);
        $tz = config('netwatch.timezone', 'Asia/Jakarta');

        $logs = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (AuditLog $log) => [
                'id' => $log->id,
                'actor_name' => $log->actor_name,
                'actor_role' => $log->actor_role,
                'action' => $log->action,
                'target_type' => $log->target_type,
                'target_label' => $log->target_label ?? '-',
                'before_state' => $log->before_state,
                'after_state' => $log->after_state,
                'result' => $log->result,
                'notes' => $log->notes,
                'ip_address' => $log->ip_address ?? '-',
                'created_at' => $log->created_at?->timezone($tz)->format('H:i:s, d M Y'),
            ]);

        $actions = AuditLog::query()->distinct()->orderBy('action')->pluck('action')->all();

        return Inertia::render('AuditLogs/Index', [
            'logs' => $logs,
            'actions' => $actions,
            'filters' => [
                'action' => (string) $request->query('action', ''),
                'actor' => (string) $request->query('actor', ''),
                'result' => (string) $request->query('result', ''),
                'from' => (string) $request->query('from', ''),
                'to' => (string) $request->query('to', ''),
            ],
        ]);
    }

    public function export(Request $request): HttpResponse
    {
        Gate::authorize('export-reports');

        $logs = $this->filteredQuery($request)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(2000)
            ->get();

        return $this->exporter->auditLogsToExcel($logs);
    }

    /**
     * @return Builder<AuditLog>
     */
    private function filteredQuery(Request $request)
    {
        $action = trim((string) $request->query('action', ''));
        $actor = trim((string) $request->query('actor', ''));
        $result = trim((string) $request->query('result', ''));
        $from = trim((string) $request->query('from', ''));
        $to = trim((string) $request->query('to', ''));

        $tz = config('netwatch.timezone', 'Asia/Jakarta');
        $fromUtc = $this->parseSafeDate($from, $tz, false);
        $toUtc = $this->parseSafeDate($to, $tz, true);

        return AuditLog::query()
            ->when($action !== '', fn ($q) => $q->where('action', $action))
            ->when($actor !== '', fn ($q) => $q->where('actor_name', 'like', "%{$actor}%"))
            ->when(in_array($result, ['success', 'failed'], true), fn ($q) => $q->where('result', $result))
            ->when($fromUtc !== null, fn ($q) => $q->where('created_at', '>=', $fromUtc))
            ->when($toUtc !== null, fn ($q) => $q->where('created_at', '<=', $toUtc));
    }

    private function parseSafeDate(string $value, string $tz, bool $endOfDay): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $parsed = Carbon::createFromFormat('!Y-m-d', $value, $tz);
            if (! $parsed || $parsed->format('Y-m-d') !== $value) {
                return null;
            }

            return ($endOfDay ? $parsed->endOfDay() : $parsed->startOfDay())->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
