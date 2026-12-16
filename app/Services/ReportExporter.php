<?php

namespace App\Services;

use App\Models\AuditLog;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

class ReportExporter
{
    /**
     * Export executive policy & network report to PDF using DomPDF (FR-20).
     *
     * @param  array<string, mixed>  $report
     */
    public function toPdf(array $report): Response
    {
        $filename = sprintf('netwatch-laporan-%s-%s.pdf', $report['period'], $report['to']);

        return Pdf::loadView('reports.summary-pdf', ['report' => $report])
            ->setPaper('a4', 'portrait')
            ->download($filename);
    }

    /**
     * Export multi-sheet Excel (.xlsx) workbook with policy analytics using OpenSpout (FR-20).
     *
     * @param  array<string, mixed>  $report
     */
    public function toExcel(array $report): Response
    {
        $filename = sprintf('netwatch-laporan-%s-%s.xlsx', $report['period'], $report['to']);

        return $this->buildXlsxResponse($filename, function (Writer $writer) use ($report): void {
            // Sheet 1: Ringkasan & Kebijakan
            $writer->getCurrentSheet()->setName('Ringkasan & Kebijakan');
            $writer->addRow(Row::fromValues(['Laporan Jaringan & Analisa Kebijakan — NetWatch']));
            $writer->addRow(Row::fromValues(['Router', $report['router']['name']]));
            $writer->addRow(Row::fromValues(['Kapasitas WAN', ($report['router']['wan_capacity_mbps'] ?? 0).' Mbps']));
            $writer->addRow(Row::fromValues(['Periode', "{$report['period_label']} ({$report['from']} s/d {$report['to']})"]));
            $writer->addRow(Row::fromValues(['Dibuat Pada', $report['generated_at']]));
            $writer->addRow(Row::fromValues([]));

            $writer->addRow(Row::fromValues(['Metrik Utama', 'Nilai']));
            $writer->addRow(Row::fromValues(['Total Traffic', $report['summary']['total_formatted']]));
            $writer->addRow(Row::fromValues(['Total Download', $report['summary']['total_download_formatted']]));
            $writer->addRow(Row::fromValues(['Total Upload', $report['summary']['total_upload_formatted']]));
            $writer->addRow(Row::fromValues(['Puncak Download WAN', $report['summary']['peak_download_formatted'].' ('.($report['summary']['peak_utilization_percent'] ?? 0).'% kapasitas)']));
            $writer->addRow(Row::fromValues(['Persentil P95 Download', ($report['summary']['p95_download_formatted'] ?? '-').' ('.($report['summary']['p95_utilization_percent'] ?? 0).'%)']));
            $writer->addRow(Row::fromValues(['Status Kapasitas', $report['summary']['capacity_label'] ?? '-']));
            $writer->addRow(Row::fromValues(['Jam Tersibuk', $report['summary']['busiest_hour']]));
            $writer->addRow(Row::fromValues(['Trafik Non-Kerja (Total)', ($report['summary']['non_work_formatted'] ?? '-').' ('.($report['summary']['non_work_percent'] ?? 0).'%)']));
            $writer->addRow(Row::fromValues(['Trafik Non-Kerja (Jam Kerja '.($report['work_hours_analysis']['work_hours_label'] ?? '08:00-17:00').')', ($report['work_hours_analysis']['work_hours_non_work_formatted'] ?? '-').' ('.($report['work_hours_analysis']['work_hours_non_work_percent'] ?? 0).'%)']));
            $writer->addRow(Row::fromValues(['SLA Uptime ISP', ($report['summary']['isp_uptime_percent'] ?? 100).'% (Latency avg: '.(($report['summary']['isp_avg_latency_ms'] ?? null) !== null ? $report['summary']['isp_avg_latency_ms'].' ms' : '-').')']));
            $writer->addRow(Row::fromValues(['Perangkat Aktif / Dibatasi', ($report['summary']['active_devices_count'] ?? 0).' aktif / '.($report['summary']['restricted_devices_count'] ?? 0).' dibatasi']));
            $writer->addRow(Row::fromValues(['Upaya Bypass DNS', ($report['summary']['dns_bypass_count'] ?? 0).'x']));
            $writer->addRow(Row::fromValues(['Jumlah Insiden Alert', $report['summary']['incident_count']]));
            $writer->addRow(Row::fromValues(['Jumlah Pengecekan ISP Down', $report['summary']['isp_down_checks']]));
            $writer->addRow(Row::fromValues([]));

            $writer->addRow(Row::fromValues(['Rekomendasi Kebijakan Otomatis']));
            $writer->addRow(Row::fromValues(['Tingkat', 'Bidang', 'Temuan', 'Detail', 'Rekomendasi Tindakan']));
            foreach ($report['policy_recommendations'] ?? [] as $rec) {
                $writer->addRow(Row::fromValues([
                    strtoupper((string) $rec['level']),
                    $rec['category'],
                    $rec['title'],
                    $rec['detail'],
                    $rec['action'],
                ]));
            }

            // Sheet 2: Komparasi Router
            $writer->addNewSheetAndMakeItCurrent()->setName('Komparasi Router');
            $writer->addRow(Row::fromValues([
                'Router', 'Kapasitas (Mbps)', 'Total Traffic', 'Puncak Download', 'Utilisasi (%)',
                'Uptime ISP (%)', 'Avg Latency (ms)', 'Cek Down', 'Non-Kerja (%)', 'Volume Non-Kerja',
                'IP Aktif', 'IP Dibatasi', 'Bypass DNS', 'Alert', 'Status',
            ]));
            foreach ($report['router_comparison'] ?? [] as $rc) {
                $writer->addRow(Row::fromValues([
                    $rc['name'],
                    $rc['wan_capacity_mbps'],
                    $rc['total_formatted'],
                    $rc['peak_rx_formatted'],
                    $rc['peak_utilization_percent'],
                    $rc['isp_uptime_percent'],
                    $rc['isp_avg_latency_ms'] ?? '-',
                    $rc['isp_down_checks'],
                    $rc['non_work_percent'],
                    $rc['non_work_formatted'],
                    $rc['active_devices'],
                    $rc['restricted_devices'],
                    $rc['dns_bypass_count'],
                    $rc['incident_count'],
                    strtoupper((string) $rc['health_status']),
                ]));
            }

            // Sheet 3: Kandidat Kebijakan
            $writer->addNewSheetAndMakeItCurrent()->setName('Kandidat Kebijakan');
            $writer->addRow(Row::fromValues([
                'Prioritas', 'Perangkat', 'IP', 'Profil Saat Ini', 'Total Traffic', 'Porsi Router (%)',
                'Non-Kerja (%)', 'Volume Non-Kerja', 'Bypass DNS', 'Rekomendasi Kebijakan', 'Bukti Analisa',
            ]));
            foreach ($report['policy_candidates'] ?? [] as $c) {
                $writer->addRow(Row::fromValues([
                    strtoupper((string) $c['severity']),
                    $c['name'],
                    $c['ip_address'],
                    $c['access_profile_label'] ?? 'Normal',
                    $c['total_formatted'],
                    $c['router_share_percent'],
                    $c['non_work_percent'],
                    $c['non_work_formatted'],
                    $c['dns_bypass_hits'],
                    $c['recommendation_label'],
                    $c['reason'],
                ]));
            }

            // Sheet 4: Top Domain
            $writer->addNewSheetAndMakeItCurrent()->setName('Top Domain');
            $writer->addRow(Row::fromValues(['Peringkat', 'Domain', 'Kategori', 'Jumlah IP', 'Sesi', 'Total Data', 'Porsi (%)', 'Saran Kebijakan']));
            foreach ($report['top_domains'] ?? [] as $idx => $dom) {
                $writer->addRow(Row::fromValues([
                    $idx + 1,
                    $dom['domain'],
                    $dom['category_name'],
                    $dom['device_count'],
                    $dom['session_count'],
                    $dom['total_formatted'],
                    $dom['percent'],
                    $dom['policy_hint'],
                ]));
            }

            // Sheet 5: Top User
            $writer->addNewSheetAndMakeItCurrent()->setName('Top User');
            $writer->addRow(Row::fromValues(['Peringkat', 'Nama / Label', 'Alamat IP', 'Profil Akses', 'Limit Down', 'Download', 'Upload', 'Total', 'Non-Kerja (%)', 'Porsi (%)']));
            foreach ($report['top_users'] as $idx => $user) {
                $writer->addRow(Row::fromValues([
                    $idx + 1,
                    $user['name'],
                    $user['ip_address'],
                    $user['access_profile_label'] ?? 'Normal',
                    $user['bandwidth_limit_down'] ?? '-',
                    $user['download_formatted'],
                    $user['upload_formatted'],
                    $user['total_formatted'],
                    $user['non_work_percent'] ?? 0,
                    $user['percent'],
                ]));
            }

            // Sheet 6: Kategori & Pola Jam
            $writer->addNewSheetAndMakeItCurrent()->setName('Kategori & Pola Jam');
            $writer->addRow(Row::fromValues(['Kategori (Perkiraan)', 'Klasifikasi', 'Total Pemakaian', 'Persentase (%)']));
            foreach ($report['categories'] as $cat) {
                $writer->addRow(Row::fromValues([
                    $cat['name'],
                    ! empty($cat['is_non_work']) ? 'Non-Kerja / Berat' : 'Kerja / Umum',
                    $cat['total_formatted'],
                    $cat['percent'],
                ]));
            }
            $writer->addRow(Row::fromValues([]));
            $writer->addRow(Row::fromValues(['Jam (WIB)', 'Periode', 'Avg Download (Mbps)', 'Avg Upload (Mbps)']));
            foreach ($report['hourly_pattern'] ?? [] as $h) {
                $writer->addRow(Row::fromValues([
                    $h['hour'],
                    ! empty($h['is_work_hour']) ? 'Jam Kerja' : 'Luar Jam Kerja',
                    round(((int) $h['avg_rx_bps']) / 1_000_000, 2),
                    round(((int) $h['avg_tx_bps']) / 1_000_000, 2),
                ]));
            }

            // Sheet 7: Insiden Alert
            $writer->addNewSheetAndMakeItCurrent()->setName('Insiden Alert');
            $writer->addRow(Row::fromValues(['Waktu', 'Router', 'Tingkat', 'Judul', 'Nilai', 'Detail']));
            foreach ($report['incidents'] as $inc) {
                $writer->addRow(Row::fromValues([
                    $inc['time'],
                    $inc['router_name'] ?? '-',
                    strtoupper((string) $inc['severity']),
                    $inc['title'],
                    $inc['value'],
                    $inc['message'],
                ]));
            }

            // Sheet 8: Duplikat IP Lintas Router
            $writer->addNewSheetAndMakeItCurrent()->setName('Duplikat IP Router');
            $writer->addRow(Row::fromValues(['Prioritas', 'Alamat IP', 'Jumlah Router', 'Ringkasan Konflik', 'Saran Router Utama', 'Detail Konfigurasi per Router']));
            foreach ($report['duplicate_ips'] ?? [] as $dup) {
                $detailParts = [];
                foreach ($dup['entries'] ?? [] as $entry) {
                    $statusText = ! empty($entry['is_online']) ? 'Online' : 'Offline';
                    $tagsText = implode(', ', $entry['tags'] ?? []);
                    $detailParts[] = "{$entry['router_name']} ({$statusText}): {$tagsText}";
                }
                $writer->addRow(Row::fromValues([
                    strtoupper((string) $dup['severity']),
                    $dup['ip_address'],
                    $dup['router_count'],
                    $dup['conflict_summary'],
                    $dup['recommended_router_name'],
                    implode(' | ', $detailParts),
                ]));
            }
        });
    }

    /**
     * Export Audit Logs to Excel (.xlsx) (FR-14).
     *
     * @param  iterable<int, AuditLog>  $logs
     */
    public function auditLogsToExcel(iterable $logs): Response
    {
        $filename = 'netwatch-audit-log-'.now()->format('Y-m-d').'.xlsx';

        return $this->buildXlsxResponse($filename, function (Writer $writer) use ($logs): void {
            $writer->getCurrentSheet()->setName('Audit Log');
            $writer->addRow(Row::fromValues(['Waktu', 'Aktor', 'Peran', 'Aksi', 'Target', 'Hasil', 'Catatan', 'IP']));

            foreach ($logs as $log) {
                $writer->addRow(Row::fromValues([
                    $log->created_at?->timezone(config('netwatch.timezone', 'Asia/Jakarta'))->format('Y-m-d H:i:s'),
                    $log->actor_name,
                    $log->actor_role,
                    $log->action,
                    $log->target_label ?? '-',
                    $log->result,
                    $log->notes ?? '-',
                    $log->ip_address ?? '-',
                ]));
            }
        });
    }

    /**
     * Build an XLSX download response and always unlink the temp file in finally so disk never leaks.
     */
    private function buildXlsxResponse(string $filename, callable $populate): Response
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'nw_xlsx_');
        if ($tmpPath === false) {
            throw new RuntimeException('Gagal membuat file sementara untuk ekspor Excel.');
        }

        $xlsxPath = $tmpPath.'.xlsx';
        @unlink($tmpPath);

        try {
            $writer = new Writer;
            $writer->openToFile($xlsxPath);
            $populate($writer);
            $writer->close();

            $binary = file_get_contents($xlsxPath);

            return response($binary === false ? '' : $binary, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            ]);
        } finally {
            if (is_file($xlsxPath)) {
                @unlink($xlsxPath);
            }
        }
    }
}
