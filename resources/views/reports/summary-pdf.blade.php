<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan NetWatch — {{ $report['period_label'] }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1e293b; line-height: 1.4; }
        h1 { font-size: 17px; margin: 0 0 4px 0; color: #0f172a; }
        h2 { font-size: 12px; margin: 16px 0 6px 0; padding-bottom: 3px; border-bottom: 1.5px solid #cbd5e1; color: #0f172a; page-break-after: avoid; }
        .meta { color: #475569; font-size: 9.5px; margin-bottom: 12px; }
        .kpi-table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .kpi-table td { width: 33.33%; border: 1px solid #e2e8f0; padding: 7px; background: #f8fafc; vertical-align: top; }
        .kpi-label { font-size: 8.5px; text-transform: uppercase; color: #64748b; }
        .kpi-value { font-size: 13px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        table.data { width: 100%; border-collapse: collapse; margin-top: 5px; }
        table.data th { background: #1e293b; color: #fff; text-align: left; padding: 5px 6px; font-size: 9px; }
        table.data td { border-bottom: 1px solid #e2e8f0; padding: 5px 6px; vertical-align: top; font-size: 9px; }
        .note { font-size: 8.5px; color: #64748b; font-style: italic; margin-top: 3px; }
        .badge { display: inline-block; padding: 1.5px 5px; border-radius: 3px; font-size: 8px; font-weight: bold; }
        .critical, .high { background: #fee2e2; color: #991b1b; }
        .warning, .medium, .attention { background: #fef3c7; color: #92400e; }
        .info, .low, .good { background: #dcfce7; color: #166534; }
        .rec-box { border: 1px solid #cbd5e1; border-left: 4px solid #3b82f6; background: #f8fafc; padding: 7px 9px; margin-bottom: 6px; page-break-inside: avoid; }
        .rec-critical { border-left-color: #dc2626; background: #fef2f2; }
        .rec-warning { border-left-color: #d97706; background: #fffbeb; }
        .rec-info { border-left-color: #059669; background: #ecfdf5; }
        .rec-title { font-weight: bold; font-size: 10px; color: #0f172a; margin-bottom: 2px; }
        .rec-action { margin-top: 3px; font-size: 9px; color: #1e293b; }
        .page-break { page-break-before: always; }
    </style>
</head>
<body>
    <h1>Laporan Pemakaian Jaringan &amp; Analisa Kebijakan — NetWatch</h1>
    <div class="meta">
        Router: <strong>{{ $report['router']['name'] }}</strong> (Kapasitas WAN: {{ $report['router']['wan_capacity_mbps'] }} Mbps)<br>
        Periode: <strong>{{ $report['period_label'] }}</strong> ({{ $report['from'] }} s/d {{ $report['to'] }}) &bull; Dicetak: {{ $report['generated_at'] }}
    </div>

    <table class="kpi-table">
        <tr>
            <td>
                <div class="kpi-label">Total Traffic</div>
                <div class="kpi-value">{{ $report['summary']['total_formatted'] }}</div>
                <div class="note">↓ {{ $report['summary']['total_download_formatted'] }} / ↑ {{ $report['summary']['total_upload_formatted'] }} &bull; {{ $report['summary']['active_devices_count'] ?? 0 }} IP aktif</div>
            </td>
            <td>
                <div class="kpi-label">Kapasitas &amp; Puncak WAN</div>
                <div class="kpi-value">{{ $report['summary']['peak_utilization_percent'] ?? 0 }}% ({{ $report['summary']['peak_download_formatted'] }})</div>
                <div class="note">P95: {{ $report['summary']['p95_download_formatted'] ?? '-' }} &bull; Jam sibuk: {{ $report['summary']['busiest_hour'] }}</div>
            </td>
            <td>
                <div class="kpi-label">Produktivitas (Non-Kerja)</div>
                <div class="kpi-value">{{ $report['summary']['non_work_percent'] ?? 0 }}% ({{ $report['summary']['non_work_formatted'] ?? '-' }})</div>
                <div class="note">Kerja: {{ $report['summary']['work_percent'] ?? 0 }}% &bull; Terbesar: {{ $report['summary']['top_category'] }}</div>
            </td>
        </tr>
        <tr>
            <td>
                <div class="kpi-label">Jam Kerja ({{ $report['work_hours_analysis']['work_hours_label'] ?? '08:00-17:00' }})</div>
                <div class="kpi-value">{{ $report['work_hours_analysis']['work_hours_non_work_percent'] ?? 0 }}% Non-Kerja</div>
                <div class="note">Avg jam kerja: {{ $report['work_hours_analysis']['work_hours_avg_down_formatted'] ?? '-' }} vs luar jam: {{ $report['work_hours_analysis']['off_hours_avg_down_formatted'] ?? '-' }}</div>
            </td>
            <td>
                <div class="kpi-label">SLA &amp; Kestabilan ISP</div>
                <div class="kpi-value">{{ $report['summary']['isp_uptime_percent'] ?? 100 }}% Uptime</div>
                <div class="note">Avg latency: {{ ($report['summary']['isp_avg_latency_ms'] ?? null) !== null ? $report['summary']['isp_avg_latency_ms'].' ms' : '-' }} &bull; Down: {{ $report['summary']['isp_down_checks'] }}x</div>
            </td>
            <td>
                <div class="kpi-label">Insiden &amp; Kepatuhan</div>
                <div class="kpi-value">{{ $report['summary']['incident_count'] }} Alert &bull; {{ $report['summary']['dns_bypass_count'] ?? 0 }}x Bypass DNS</div>
                <div class="note">{{ count($report['policy_candidates'] ?? []) }} kandidat kebijakan &bull; {{ $report['summary']['restricted_devices_count'] ?? 0 }} dibatasi</div>
            </td>
        </tr>
    </table>

    <h2>1. Ringkasan Eksekutif &amp; Rekomendasi Kebijakan</h2>
    @forelse ($report['policy_recommendations'] ?? [] as $rec)
        <div class="rec-box rec-{{ $rec['level'] }}">
            <div class="rec-title">[{{ strtoupper($rec['category']) }}] {{ $rec['title'] }}</div>
            <div>{{ $rec['detail'] }}</div>
            <div class="rec-action"><strong>Rekomendasi:</strong> {{ $rec['action'] }}</div>
        </div>
    @empty
        <div class="note">Belum cukup data untuk menyusun rekomendasi kebijakan pada periode ini.</div>
    @endforelse

    @if (!empty($report['router_comparison']))
        <h2>2. Komparasi SLA &amp; Beban per Router</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Router</th>
                    <th>Total Traffic</th>
                    <th>Puncak &amp; Utilisasi</th>
                    <th>Uptime / Latency</th>
                    <th>Non-Kerja</th>
                    <th>IP Aktif</th>
                    <th>Bypass DNS</th>
                    <th>Alert</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report['router_comparison'] as $rc)
                    <tr>
                        <td><strong>{{ $rc['name'] }}</strong><br><span class="note">Kap. {{ $rc['wan_capacity_mbps'] }} Mbps</span></td>
                        <td>{{ $rc['total_formatted'] }}</td>
                        <td>{{ $rc['peak_rx_formatted'] }}<br>({{ $rc['peak_utilization_percent'] }}%)</td>
                        <td>{{ $rc['isp_uptime_percent'] }}%<br>{{ $rc['isp_avg_latency_ms'] !== null ? $rc['isp_avg_latency_ms'].' ms' : '-' }}</td>
                        <td>{{ $rc['non_work_percent'] }}%<br>({{ $rc['non_work_formatted'] }})</td>
                        <td>{{ $rc['active_devices'] }}</td>
                        <td>{{ $rc['dns_bypass_count'] }}x</td>
                        <td>{{ $rc['incident_count'] }}</td>
                        <td><span class="badge {{ $rc['health_status'] }}">{{ strtoupper($rc['health_status']) }}</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>3. Matriks Kandidat Kebijakan per Perangkat</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Prioritas</th>
                <th>Perangkat / IP</th>
                <th>Total (Porsi)</th>
                <th>Non-Kerja</th>
                <th>Bypass</th>
                <th>Rekomendasi &amp; Bukti</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['policy_candidates'] ?? [] as $c)
                <tr>
                    <td><span class="badge {{ $c['severity'] }}">{{ strtoupper($c['severity']) }}</span></td>
                    <td><strong>{{ $c['name'] }}</strong><br>{{ $c['ip_address'] }}</td>
                    <td>{{ $c['total_formatted'] }}<br>({{ $c['router_share_percent'] }}%)</td>
                    <td>{{ $c['non_work_percent'] }}%<br>({{ $c['non_work_formatted'] }})</td>
                    <td>{{ $c['dns_bypass_hits'] }}x</td>
                    <td><strong>{{ $c['recommendation_label'] }}</strong><br>{{ $c['reason'] }}</td>
                </tr>
            @empty
                <tr><td colspan="6">Tidak ditemukan perangkat yang melampaui ambang batas kebijakan pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="page-break"></div>

    <h2>4. Analisa Top 15 Domain (Dasar Whitelist &amp; Blacklist)</h2>
    <table class="data">
        <thead>
            <tr>
                <th>#</th>
                <th>Domain</th>
                <th>Kategori</th>
                <th>IP</th>
                <th>Sesi</th>
                <th>Total</th>
                <th>Saran Kebijakan</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['top_domains'] ?? [] as $idx => $dom)
                <tr>
                    <td>{{ $idx + 1 }}</td>
                    <td><strong>{{ $dom['domain'] }}</strong></td>
                    <td>{{ $dom['category_name'] }}</td>
                    <td>{{ $dom['device_count'] }}</td>
                    <td>{{ $dom['session_count'] }}</td>
                    <td>{{ $dom['total_formatted'] }} ({{ $dom['percent'] }}%)</td>
                    <td>{{ $dom['policy_hint'] }}</td>
                </tr>
            @empty
                <tr><td colspan="7">Belum ada data aktivitas domain pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>5. Top 10 Pengguna Bandwidth</h2>
    <table class="data">
        <thead>
            <tr>
                <th>#</th>
                <th>Perangkat / Label</th>
                <th>IP</th>
                <th>Profil</th>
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
                    <td>{{ $user['access_profile_label'] ?? 'Normal' }}</td>
                    <td>{{ $user['download_formatted'] }}</td>
                    <td>{{ $user['upload_formatted'] }}</td>
                    <td><strong>{{ $user['total_formatted'] }}</strong></td>
                    <td>{{ $user['percent'] }}%</td>
                </tr>
            @empty
                <tr><td colspan="8">Belum ada data pemakaian perangkat pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>6. Pemakaian per Kategori Layanan (Perkiraan)</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Kategori</th>
                <th>Klasifikasi</th>
                <th>Total Pemakaian</th>
                <th>Persentase</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['categories'] as $cat)
                <tr>
                    <td>{{ $cat['name'] }}</td>
                    <td>{{ !empty($cat['is_non_work']) ? 'Non-Kerja / Berat' : 'Kerja / Umum' }}</td>
                    <td>{{ $cat['total_formatted'] }}</td>
                    <td>{{ $cat['percent'] }}%</td>
                </tr>
            @empty
                <tr><td colspan="4">Belum ada data kategori pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>
    <div class="note">Catatan: Klasifikasi kategori layanan dan pemetaan domain merupakan perkiraan berbasis DNS cache router, TLS SNI, dan counter firewall.</div>

    <h2>7. Ringkasan Insiden &amp; Peringatan Terbaru</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Waktu</th>
                <th>Router</th>
                <th>Tingkat</th>
                <th>Judul</th>
                <th>Nilai</th>
                <th>Keterangan</th>
            </tr>
        </thead>
        <tbody>
            @forelse (array_slice($report['incidents'], 0, 25) as $inc)
                <tr>
                    <td>{{ $inc['time'] }}</td>
                    <td>{{ $inc['router_name'] ?? '-' }}</td>
                    <td><span class="badge {{ $inc['severity'] }}">{{ strtoupper($inc['severity']) }}</span></td>
                    <td>{{ $inc['title'] }}</td>
                    <td>{{ $inc['value'] }}</td>
                    <td>{{ $inc['message'] }}</td>
                </tr>
            @empty
                <tr><td colspan="6">Tidak ada insiden alert selama periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if (!empty($report['duplicate_ips']))
        <h2>8. Audit Duplikat IP Lintas Router ({{ count($report['duplicate_ips']) }} IP)</h2>
        <table class="data">
            <thead>
                <tr>
                    <th>Prioritas</th>
                    <th>Alamat IP</th>
                    <th>Konflik</th>
                    <th>Saran Utama</th>
                    <th>Terdaftar di Router</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report['duplicate_ips'] as $dup)
                    <tr>
                        <td><span class="badge {{ $dup['severity'] }}">{{ strtoupper($dup['severity']) }}</span></td>
                        <td><strong>{{ $dup['ip_address'] }}</strong></td>
                        <td>{{ $dup['conflict_summary'] }}</td>
                        <td>{{ $dup['recommended_router_name'] }}</td>
                        <td>
                            @foreach ($dup['entries'] as $entry)
                                <div>
                                    <strong>{{ $entry['router_name'] }}</strong> ({{ !empty($entry['is_online']) ? 'Online' : 'Offline' }}):
                                    {{ implode(', ', $entry['tags'] ?? []) }}
                                </div>
                            @endforeach
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
