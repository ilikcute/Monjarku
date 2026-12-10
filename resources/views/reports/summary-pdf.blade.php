<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan NetWatch — {{ $report['period_label'] }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1e293b; line-height: 1.45; }
        h1 { font-size: 18px; margin: 0 0 4px 0; color: #0f172a; }
        h2 { font-size: 13px; margin: 18px 0 6px 0; padding-bottom: 4px; border-bottom: 1px solid #cbd5e1; color: #0f172a; }
        .meta { color: #475569; font-size: 10px; margin-bottom: 14px; }
        .kpi-table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .kpi-table td { width: 25%; border: 1px solid #e2e8f0; padding: 8px; background: #f8fafc; }
        .kpi-label { font-size: 9px; text-transform: uppercase; color: #64748b; }
        .kpi-value { font-size: 14px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        table.data { width: 100%; border-collapse: collapse; margin-top: 6px; }
        table.data th { background: #1e293b; color: #fff; text-align: left; padding: 6px 8px; font-size: 10px; }
        table.data td { border-bottom: 1px solid #e2e8f0; padding: 6px 8px; }
        .note { font-size: 9px; color: #64748b; font-style: italic; margin-top: 4px; }
        .badge { display: inline-block; padding: 2px 6px; border-radius: 3px; font-size: 9px; font-weight: bold; }
        .critical { background: #fee2e2; color: #991b1b; }
        .warning { background: #fef3c7; color: #92400e; }
        .info { background: #dcfce7; color: #166534; }
    </style>
</head>
<body>
    <h1>Laporan Pemakaian Jaringan — NetWatch</h1>
    <div class="meta">
        Router: <strong>{{ $report['router']['name'] }}</strong> ({{ $report['router']['wan_interface'] }}, Kapasitas {{ $report['router']['wan_capacity_mbps'] }} Mbps)<br>
        Periode: <strong>{{ $report['period_label'] }}</strong> ({{ $report['from'] }} s/d {{ $report['to'] }}) &bull; Dicetak: {{ $report['generated_at'] }}
    </div>

    <table class="kpi-table">
        <tr>
            <td>
                <div class="kpi-label">Total Traffic</div>
                <div class="kpi-value">{{ $report['summary']['total_formatted'] }}</div>
                <div class="note">↓ {{ $report['summary']['total_download_formatted'] }} / ↑ {{ $report['summary']['total_upload_formatted'] }}</div>
            </td>
            <td>
                <div class="kpi-label">Puncak Download WAN</div>
                <div class="kpi-value">{{ $report['summary']['peak_download_formatted'] }}</div>
                <div class="note">Jam tersibuk: {{ $report['summary']['busiest_hour'] }}</div>
            </td>
            <td>
                <div class="kpi-label">Kategori Terbesar</div>
                <div class="kpi-value">{{ $report['summary']['top_category'] }}</div>
                <div class="note">*Data kategori bersifat perkiraan</div>
            </td>
            <td>
                <div class="kpi-label">Insiden &amp; Gangguan</div>
                <div class="kpi-value">{{ $report['summary']['incident_count'] }} Alert</div>
                <div class="note">Cek ISP Down: {{ $report['summary']['isp_down_checks'] }}x</div>
            </td>
        </tr>
    </table>

    <h2>Top 10 Pengguna Bandwidth</h2>
    <table class="data">
        <thead>
            <tr>
                <th>#</th>
                <th>Perangkat / Label</th>
                <th>IP</th>
                <th>Download</th>
                <th>Upload</th>
                <th>Total</th>
                <th>Porsi</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['top_users'] as $idx => $user)
                <tr>
                    <td>{{ $idx + 1 }}</td>
                    <td>{{ $user['name'] }}</td>
                    <td>{{ $user['ip_address'] }}</td>
                    <td>{{ $user['download_formatted'] }}</td>
                    <td>{{ $user['upload_formatted'] }}</td>
                    <td><strong>{{ $user['total_formatted'] }}</strong></td>
                    <td>{{ $user['percent'] }}%</td>
                </tr>
            @empty
                <tr><td colspan="7">Belum ada data pemakaian perangkat pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Pemakaian per Kategori Layanan (Perkiraan)</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Kategori</th>
                <th>Total Pemakaian</th>
                <th>Persentase</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['categories'] as $cat)
                <tr>
                    <td>{{ $cat['name'] }}</td>
                    <td>{{ $cat['total_formatted'] }}</td>
                    <td>{{ $cat['percent'] }}%</td>
                </tr>
            @empty
                <tr><td colspan="3">Belum ada data kategori pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>
    <div class="note">Catatan: Klasifikasi kategori layanan dan pemetaan domain merupakan perkiraan berbasis DNS cache router dan counter firewall.</div>

    <h2>Ringkasan Insiden &amp; Peringatan</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Waktu</th>
                <th>Tingkat</th>
                <th>Judul</th>
                <th>Nilai</th>
                <th>Keterangan</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['incidents'] as $inc)
                <tr>
                    <td>{{ $inc['time'] }}</td>
                    <td><span class="badge {{ $inc['severity'] }}">{{ strtoupper($inc['severity']) }}</span></td>
                    <td>{{ $inc['title'] }}</td>
                    <td>{{ $inc['value'] }}</td>
                    <td>{{ $inc['message'] }}</td>
                </tr>
            @empty
                <tr><td colspan="5">Tidak ada insiden alert selama periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
