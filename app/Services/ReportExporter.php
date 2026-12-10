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
     * Export report summary to PDF using DomPDF (FR-20).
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
     * Export multi-sheet Excel (.xlsx) workbook using OpenSpout (FR-20).
     *
     * @param  array<string, mixed>  $report
     */
    public function toExcel(array $report): Response
    {
        $filename = sprintf('netwatch-laporan-%s-%s.xlsx', $report['period'], $report['to']);

        return $this->buildXlsxResponse($filename, function (Writer $writer) use ($report): void {
            // Sheet 1: Ringkasan
            $writer->getCurrentSheet()->setName('Ringkasan');
            $writer->addRow(Row::fromValues(['Laporan Jaringan NetWatch']));
            $writer->addRow(Row::fromValues(['Router', $report['router']['name']]));
            $writer->addRow(Row::fromValues(['Periode', "{$report['period_label']} ({$report['from']} s/d {$report['to']})"]));
            $writer->addRow(Row::fromValues(['Dibuat Pada', $report['generated_at']]));
            $writer->addRow(Row::fromValues([]));
            $writer->addRow(Row::fromValues(['Metrik', 'Nilai']));
            $writer->addRow(Row::fromValues(['Total Traffic', $report['summary']['total_formatted']]));
            $writer->addRow(Row::fromValues(['Total Download', $report['summary']['total_download_formatted']]));
            $writer->addRow(Row::fromValues(['Total Upload', $report['summary']['total_upload_formatted']]));
            $writer->addRow(Row::fromValues(['Puncak Download WAN', $report['summary']['peak_download_formatted']]));
            $writer->addRow(Row::fromValues(['Jam Tersibuk', $report['summary']['busiest_hour']]));
            $writer->addRow(Row::fromValues(['Kategori Terbesar (Perkiraan)', $report['summary']['top_category']]));
            $writer->addRow(Row::fromValues(['Jumlah Insiden Alert', $report['summary']['incident_count']]));
            $writer->addRow(Row::fromValues(['Jumlah Pengecekan ISP Down', $report['summary']['isp_down_checks']]));

            // Sheet 2: Top User
            $writer->addNewSheetAndMakeItCurrent()->setName('Top User');
            $writer->addRow(Row::fromValues(['Peringkat', 'Nama / Label', 'Alamat IP', 'Download', 'Upload', 'Total', 'Persentase (%)']));
            foreach ($report['top_users'] as $idx => $user) {
                $writer->addRow(Row::fromValues([
                    $idx + 1,
                    $user['name'],
                    $user['ip_address'],
                    $user['download_formatted'],
                    $user['upload_formatted'],
                    $user['total_formatted'],
                    $user['percent'],
                ]));
            }

            // Sheet 3: Kategori Layanan
            $writer->addNewSheetAndMakeItCurrent()->setName('Kategori Layanan');
            $writer->addRow(Row::fromValues(['Kategori (Perkiraan)', 'Total Pemakaian', 'Persentase (%)']));
            foreach ($report['categories'] as $cat) {
                $writer->addRow(Row::fromValues([$cat['name'], $cat['total_formatted'], $cat['percent']]));
            }

            // Sheet 4: Insiden Alert
            $writer->addNewSheetAndMakeItCurrent()->setName('Insiden Alert');
            $writer->addRow(Row::fromValues(['Waktu', 'Tingkat', 'Judul', 'Nilai', 'Detail']));
            foreach ($report['incidents'] as $inc) {
                $writer->addRow(Row::fromValues([
                    $inc['time'],
                    strtoupper((string) $inc['severity']),
                    $inc['title'],
                    $inc['value'],
                    $inc['message'],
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
