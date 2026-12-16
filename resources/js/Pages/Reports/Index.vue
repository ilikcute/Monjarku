<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BarChart from '@/Components/BarChart.vue';
import DeviceControlModals from '@/Components/DeviceControlModals.vue';
import SortableTh from '@/Components/SortableTh.vue';
import { useTableSort } from '@/composables/useTableSort';
import {
    Activity,
    AlertTriangle,
    CheckCircle2,
    Clock,
    Eye,
    FileSpreadsheet,
    FileText,
    Gauge,
    Globe,
    Lightbulb,
    Router as RouterIcon,
    ShieldAlert,
    SlidersHorizontal,
    Trash2,
} from 'lucide-vue-next';

const props = defineProps({
    report: { type: Object, default: null },
    schedule: { type: Object, required: true },
    technicianMaxBlockMinutes: { type: Number, default: 60 },
    accessProfileOptions: { type: Array, default: () => [] },
});

const page = usePage();
const isAdmin = computed(() => Boolean(page.props.auth?.user?.is_admin));

const modalMode = ref(null);
const modalDevice = ref(null);
const duplicateSearch = ref('');

function resolveDuplicate(ip, entry) {
    const tags = (entry.tags || []).join(', ');
    if (
        !confirm(
            `Bersihkan konfigurasi duplikat IP ${ip} di ${entry.router_name} (${tags})?\n\nAksi ini menghapus entri ALLOWED-INTERNET / Pola A-B / Blokir / Queue NetWatch pada router tersebut saja.`
        )
    ) {
        return;
    }
    router.post(`/devices/${entry.device_id}/resolve-duplicate`, {}, { preserveScroll: true });
}

function openCandidateControl(mode, candidate) {
    modalMode.value = mode;
    modalDevice.value = {
        ...candidate,
        id: candidate.device_id,
        recommended_access_profile:
            candidate.recommendation_code === 'block_game_sosmed' || candidate.recommendation_code === 'only_chat_google'
                ? candidate.recommendation_code
                : undefined,
    };
}

const period = ref(props.report?.period || 'daily');
const from = ref(props.report?.from || '');
const to = ref(props.report?.to || '');

function applyPeriod(newPeriod) {
    period.value = newPeriod;
    router.get('/reports', {
        period: newPeriod,
        from: newPeriod === 'custom' ? from.value : undefined,
        to: newPeriod === 'custom' ? to.value : undefined,
    });
}

const exportParams = computed(() => {
    const p = new URLSearchParams({ period: period.value });
    if (period.value === 'custom' && from.value && to.value) {
        p.set('from', from.value);
        p.set('to', to.value);
    }
    return p.toString();
});

const topUsersSort = useTableSort(() => props.report?.top_users ?? [], {
    columns: {
        name: { type: 'string' },
        download_bytes: { type: 'number', defaultDirection: 'desc' },
        upload_bytes: { type: 'number', defaultDirection: 'desc' },
        total_bytes: { type: 'number', defaultDirection: 'desc' },
        non_work_percent: { type: 'number', defaultDirection: 'desc' },
        percent: { type: 'number', defaultDirection: 'desc' },
    },
});
const sortedTopUsers = topUsersSort.sortedRows;

const candidatesSort = useTableSort(() => props.report?.policy_candidates ?? [], {
    columns: {
        severity: {
            getter: (c) => ({ high: 3, medium: 2, low: 1 }[c.severity] ?? 0),
            type: 'number',
            defaultDirection: 'desc',
        },
        name: { type: 'string' },
        total_bytes: { type: 'number', defaultDirection: 'desc' },
        non_work_percent: { type: 'number', defaultDirection: 'desc' },
        dns_bypass_hits: { type: 'number', defaultDirection: 'desc' },
        recommendation_label: { type: 'string' },
    },
});
const sortedCandidates = candidatesSort.sortedRows;

const domainsSort = useTableSort(() => props.report?.top_domains ?? [], {
    columns: {
        domain: { type: 'string' },
        category_name: { type: 'string' },
        device_count: { type: 'number', defaultDirection: 'desc' },
        session_count: { type: 'number', defaultDirection: 'desc' },
        total_bytes: { type: 'number', defaultDirection: 'desc' },
        percent: { type: 'number', defaultDirection: 'desc' },
    },
});
const sortedDomains = domainsSort.sortedRows;

const routerCompSort = useTableSort(() => props.report?.router_comparison ?? [], {
    columns: {
        name: { type: 'string' },
        total_bytes: { type: 'number', defaultDirection: 'desc' },
        peak_utilization_percent: { type: 'number', defaultDirection: 'desc' },
        isp_uptime_percent: { type: 'number', defaultDirection: 'desc' },
        non_work_percent: { type: 'number', defaultDirection: 'desc' },
        active_devices: { type: 'number', defaultDirection: 'desc' },
        dns_bypass_count: { type: 'number', defaultDirection: 'desc' },
        incident_count: { type: 'number', defaultDirection: 'desc' },
    },
});
const sortedRouters = routerCompSort.sortedRows;

const filteredDuplicateIps = computed(() => {
    const list = props.report?.duplicate_ips ?? [];
    const q = duplicateSearch.value.trim().toLowerCase();
    if (!q) return list;
    return list.filter(
        (d) =>
            d.ip_address.toLowerCase().includes(q) ||
            d.conflict_summary.toLowerCase().includes(q) ||
            (d.entries || []).some(
                (e) =>
                    e.router_name.toLowerCase().includes(q) ||
                    e.display_name.toLowerCase().includes(q) ||
                    (e.tags || []).some((t) => t.toLowerCase().includes(q))
            )
    );
});

const duplicateIpsSort = useTableSort(filteredDuplicateIps, {
    columns: {
        severity: {
            getter: (d) => (d.severity === 'high' ? 2 : 1),
            type: 'number',
            defaultDirection: 'desc',
        },
        ip_address: { type: 'ip' },
        router_count: { type: 'number', defaultDirection: 'desc' },
        recommended_router_name: { type: 'string' },
    },
});
const sortedDuplicateIps = duplicateIpsSort.sortedRows;

const hourlyDatasets = computed(() => {
    const pattern = props.report?.hourly_pattern || [];
    return [
        {
            label: 'Rata-rata Download (Mbps)',
            data: pattern.map((h) => Number((h.avg_rx_bps / 1000000).toFixed(2))),
            backgroundColor: pattern.map((h) => (h.is_work_hour ? 'rgba(37, 99, 235, 0.85)' : 'rgba(148, 163, 184, 0.65)')),
            borderRadius: 4,
        },
        {
            label: 'Rata-rata Upload (Mbps)',
            data: pattern.map((h) => Number((h.avg_tx_bps / 1000000).toFixed(2))),
            backgroundColor: 'rgba(16, 185, 129, 0.72)',
            borderRadius: 4,
        },
    ];
});

function recCardClass(level) {
    if (level === 'critical') {
        return 'border-rose-200 bg-rose-50/70 dark:border-rose-900/70 dark:bg-rose-950/30';
    }
    if (level === 'warning') {
        return 'border-amber-200 bg-amber-50/70 dark:border-amber-900/70 dark:bg-amber-950/30';
    }
    return 'border-emerald-200 bg-emerald-50/60 dark:border-emerald-900/60 dark:bg-emerald-950/25';
}

function recBadgeClass(level) {
    if (level === 'critical') return 'bg-rose-100 text-rose-800 dark:bg-rose-900/60 dark:text-rose-200';
    if (level === 'warning') return 'bg-amber-100 text-amber-800 dark:bg-amber-900/60 dark:text-amber-200';
    return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/60 dark:text-emerald-200';
}

function severityBadgeClass(sev) {
    if (sev === 'high') return 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300';
    if (sev === 'medium') return 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300';
    return 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300';
}

function healthBadgeClass(status) {
    if (status === 'critical') return 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300';
    if (status === 'attention') return 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300';
    return 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300';
}

function healthLabel(status) {
    if (status === 'critical') return 'Perlu Tindakan';
    if (status === 'attention') return 'Perlu Evaluasi';
    return 'Sehat';
}
</script>

<template>
    <Head title="Laporan & Analisa Kebijakan" />
    <AppLayout>
        <template #header>
            <h1 class="text-lg font-bold tracking-tight">Laporan Jaringan &amp; Analisa Kebijakan</h1>
        </template>

        <div v-if="!report" class="rounded-xl border border-slate-200 bg-white p-8 text-center text-sm text-slate-500 dark:border-slate-800 dark:bg-slate-900">
            Router belum dikonfigurasi.
        </div>

        <div v-else class="space-y-6">
            <!-- Controls & Export Buttons -->
            <div class="flex flex-col justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900 lg:flex-row lg:items-center">
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        :class="[
                            'rounded-lg px-3.5 py-2 text-sm font-medium',
                            period === 'daily' ? 'bg-blue-600 text-white' : 'border border-slate-200 text-slate-700 dark:border-slate-700 dark:text-slate-300',
                        ]"
                        @click="applyPeriod('daily')"
                    >
                        Harian
                    </button>
                    <button
                        type="button"
                        :class="[
                            'rounded-lg px-3.5 py-2 text-sm font-medium',
                            period === 'weekly' ? 'bg-blue-600 text-white' : 'border border-slate-200 text-slate-700 dark:border-slate-700 dark:text-slate-300',
                        ]"
                        @click="applyPeriod('weekly')"
                    >
                        Mingguan (7 Hari)
                    </button>
                    <div class="flex flex-wrap items-center gap-2">
                        <input
                            v-model="from"
                            type="date"
                            class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm dark:border-slate-700 dark:bg-slate-800"
                        />
                        <span class="text-xs text-slate-500">s/d</span>
                        <input
                            v-model="to"
                            type="date"
                            class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm dark:border-slate-700 dark:bg-slate-800"
                        />
                        <button
                            type="button"
                            class="rounded-lg bg-slate-900 px-3 py-1.5 text-sm font-semibold text-white hover:bg-slate-700 dark:bg-slate-700"
                            @click="applyPeriod('custom')"
                        >
                            Terapkan
                        </button>
                    </div>
                </div>

                <div v-if="isAdmin" class="flex flex-wrap items-center gap-2">
                    <a
                        :href="`/reports/export/pdf?${exportParams}`"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-rose-600 px-3.5 py-2 text-sm font-semibold text-white hover:bg-rose-700"
                    >
                        <FileText class="h-4 w-4" /> Unduh PDF
                    </a>
                    <a
                        :href="`/reports/export/excel?${exportParams}`"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3.5 py-2 text-sm font-semibold text-white hover:bg-emerald-700"
                    >
                        <FileSpreadsheet class="h-4 w-4" /> Unduh Excel (.xlsx)
                    </a>
                </div>
            </div>

            <!-- Executive KPI Grid (6 Cards) -->
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <!-- KPI 1: Total Volume -->
                <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <div class="text-xs font-medium text-slate-500">Total Traffic ({{ report.period_label }})</div>
                    <div class="mt-2 text-2xl font-bold">{{ report.summary.total_formatted }}</div>
                    <div class="mt-1 text-xs text-slate-500">
                        ↓ {{ report.summary.total_download_formatted }} • ↑ {{ report.summary.total_upload_formatted }} •
                        <strong>{{ report.summary.active_devices_count }}</strong> perangkat aktif
                    </div>
                </div>

                <!-- KPI 2: Capacity & P95 -->
                <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-medium text-slate-500">Utilisasi &amp; Kapasitas WAN</span>
                        <span
                            :class="[
                                'rounded-full px-2 py-0.5 text-[10px] font-semibold',
                                report.summary.capacity_status === 'critical'
                                    ? 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300'
                                    : report.summary.capacity_status === 'warning'
                                      ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300'
                                      : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300',
                            ]"
                        >
                            {{ report.summary.capacity_label }}
                        </span>
                    </div>
                    <div class="mt-2 flex items-baseline gap-2">
                        <span class="text-2xl font-bold text-blue-600 dark:text-blue-400">{{ report.summary.peak_utilization_percent }}%</span>
                        <span class="text-xs text-slate-500">puncak {{ report.summary.peak_download_formatted }} / {{ report.router.wan_capacity_mbps }} Mbps</span>
                    </div>
                    <div class="mt-1 text-xs text-slate-500">
                        P95: <strong>{{ report.summary.p95_download_formatted }}</strong> ({{ report.summary.p95_utilization_percent }}%) • Jam tersibuk: <strong>{{ report.summary.busiest_hour }}</strong>
                    </div>
                </div>

                <!-- KPI 3: Productivity Split -->
                <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <div class="text-xs font-medium text-slate-500">Rasio Produktivitas (Kerja vs Non-Kerja)</div>
                    <div class="mt-2 flex items-baseline gap-2">
                        <span class="text-2xl font-bold text-amber-600 dark:text-amber-400">{{ report.summary.non_work_percent }}%</span>
                        <span class="text-xs text-slate-500">Non-Kerja ({{ report.summary.non_work_formatted }})</span>
                    </div>
                    <div class="mt-2 flex h-2 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                        <div class="bg-emerald-500" :style="{ width: `${report.summary.work_percent}%` }" title="Kerja / Lainnya" />
                        <div class="bg-amber-500" :style="{ width: `${report.summary.non_work_percent}%` }" title="Non-Kerja / Hiburan" />
                    </div>
                    <div class="mt-1 text-[11px] text-slate-500">
                        Kerja: {{ report.summary.work_percent }}% ({{ report.summary.work_formatted }}) • Kategori terbesar: <strong>{{ report.summary.top_category }}</strong>
                    </div>
                </div>

                <!-- KPI 4: Work Hours vs Off Hours -->
                <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <div class="flex items-center gap-1.5 text-xs font-medium text-slate-500">
                        <Clock class="h-3.5 w-3.5" /> Non-Kerja di Jam Kerja ({{ report.work_hours_analysis.work_hours_label }})
                    </div>
                    <div class="mt-2 flex items-baseline gap-2">
                        <span class="text-2xl font-bold">{{ report.work_hours_analysis.work_hours_non_work_percent }}%</span>
                        <span class="text-xs text-slate-500">({{ report.work_hours_analysis.work_hours_non_work_formatted }})</span>
                    </div>
                    <div class="mt-1 text-xs text-slate-500">
                        Rata-rata Jam Kerja: <strong>{{ report.work_hours_analysis.work_hours_avg_down_formatted }}</strong> • Luar jam: {{ report.work_hours_analysis.off_hours_avg_down_formatted }}
                    </div>
                </div>

                <!-- KPI 5: ISP SLA -->
                <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <div class="flex items-center gap-1.5 text-xs font-medium text-slate-500">
                        <Activity class="h-3.5 w-3.5" /> SLA &amp; Kestabilan ISP
                    </div>
                    <div class="mt-2 flex items-baseline gap-2">
                        <span
                            :class="[
                                'text-2xl font-bold',
                                report.summary.isp_uptime_percent >= 99
                                    ? 'text-emerald-600 dark:text-emerald-400'
                                    : report.summary.isp_uptime_percent >= 97
                                      ? 'text-amber-600 dark:text-amber-400'
                                      : 'text-rose-600 dark:text-rose-400',
                            ]"
                        >
                            {{ report.summary.isp_uptime_percent }}%
                        </span>
                        <span class="text-xs text-slate-500">Uptime</span>
                    </div>
                    <div class="mt-1 text-xs text-slate-500">
                        Rata-rata Latency: <strong>{{ report.summary.isp_avg_latency_ms !== null ? `${report.summary.isp_avg_latency_ms} ms` : '-' }}</strong> • Cek Down: {{ report.summary.isp_down_checks }}x
                    </div>
                </div>

                <!-- KPI 6: Security & Compliance -->
                <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <div class="flex items-center gap-1.5 text-xs font-medium text-slate-500">
                        <ShieldAlert class="h-3.5 w-3.5" /> Insiden &amp; Kepatuhan Kebijakan
                    </div>
                    <div class="mt-2 flex items-baseline gap-2">
                        <span class="text-2xl font-bold text-rose-600 dark:text-rose-400">{{ report.summary.incident_count }} Alert</span>
                        <span class="text-xs text-slate-500">• {{ report.policy_candidates.length }} kandidat kebijakan</span>
                    </div>
                    <div class="mt-1 text-xs text-slate-500">
                        Bypass DNS: <strong>{{ report.summary.dns_bypass_count }}x</strong> • Dibatasi: <strong>{{ report.summary.restricted_devices_count }}</strong> • Duplikat IP: <strong :class="(report.summary.duplicate_ip_count || 0) > 0 ? 'text-amber-600 dark:text-amber-400' : ''">{{ report.summary.duplicate_ip_count || 0 }}</strong>
                    </div>
                </div>
            </div>

            <!-- 1. Executive Summary & Automatic Policy Recommendations -->
            <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <div class="mb-4 flex items-center justify-between gap-2">
                    <div>
                        <h2 class="flex items-center gap-2 text-base font-semibold">
                            <Lightbulb class="h-4 w-4 text-amber-500" />
                            Ringkasan Eksekutif &amp; Rekomendasi Kebijakan Otomatis
                        </h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Disusun otomatis dari data kapasitas WAN, rasio jam kerja, kestabilan ISP, dan perilaku perangkat periode {{ report.from }} s/d {{ report.to }}.
                        </p>
                    </div>
                </div>
                <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                    <div
                        v-for="(rec, idx) in report.policy_recommendations"
                        :key="idx"
                        :class="['rounded-lg border p-4', recCardClass(rec.level)]"
                    >
                        <div class="mb-1.5 flex items-center justify-between gap-2">
                            <span :class="['inline-flex items-center gap-1 rounded px-2 py-0.5 text-[11px] font-semibold', recBadgeClass(rec.level)]">
                                <AlertTriangle v-if="rec.level !== 'info'" class="h-3 w-3" />
                                <CheckCircle2 v-else class="h-3 w-3" />
                                {{ rec.category }}
                            </span>
                        </div>
                        <div class="text-sm font-bold text-slate-900 dark:text-slate-100">{{ rec.title }}</div>
                        <p class="mt-1 text-xs text-slate-600 dark:text-slate-300">{{ rec.detail }}</p>
                        <div class="mt-2 rounded bg-white/70 px-2.5 py-1.5 text-xs font-medium text-slate-800 dark:bg-slate-900/60 dark:text-slate-200">
                            <span class="text-slate-500 dark:text-slate-400">Rekomendasi:</span> {{ rec.action }}
                        </div>
                    </div>
                </div>
            </div>

            <!-- 2. Multi-Router SLA & Load Comparison -->
            <div
                v-if="report.router_comparison && report.router_comparison.length > 0"
                class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900"
            >
                <div class="border-b border-slate-200 px-5 py-3.5 dark:border-slate-800">
                    <h2 class="flex items-center gap-2 text-base font-semibold">
                        <RouterIcon class="h-4 w-4 text-blue-600 dark:text-blue-400" />
                        Komparasi SLA, Beban &amp; Kepatuhan per Router
                    </h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400">
                        Perbandingan langsung performa link, porsi trafik non-kerja, dan kepatuhan DNS antar lokasi router untuk menentukan prioritas kebijakan.
                    </p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50">
                            <tr>
                                <SortableTh column="name" :sorter="routerCompSort" class="px-4 py-2.5">Router</SortableTh>
                                <SortableTh column="total_bytes" :sorter="routerCompSort" class="px-4 py-2.5">Total Traffic</SortableTh>
                                <SortableTh column="peak_utilization_percent" :sorter="routerCompSort" class="px-4 py-2.5">Puncak &amp; Utilisasi</SortableTh>
                                <SortableTh column="isp_uptime_percent" :sorter="routerCompSort" class="px-4 py-2.5">SLA ISP &amp; Latency</SortableTh>
                                <SortableTh column="non_work_percent" :sorter="routerCompSort" class="px-4 py-2.5">Non-Kerja</SortableTh>
                                <SortableTh column="active_devices" :sorter="routerCompSort" class="px-4 py-2.5">Perangkat</SortableTh>
                                <SortableTh column="dns_bypass_count" :sorter="routerCompSort" class="px-4 py-2.5">Bypass DNS</SortableTh>
                                <SortableTh column="incident_count" :sorter="routerCompSort" class="px-4 py-2.5">Alert</SortableTh>
                                <th class="px-4 py-2.5">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="rc in sortedRouters" :key="rc.id" class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                <td class="px-4 py-2.5">
                                    <div class="font-semibold">{{ rc.name }}</div>
                                    <div class="text-xs text-slate-400">Kapasitas {{ rc.wan_capacity_mbps }} Mbps</div>
                                </td>
                                <td class="px-4 py-2.5 font-semibold">{{ rc.total_formatted }}</td>
                                <td class="px-4 py-2.5 text-xs">
                                    <div class="font-semibold text-blue-600 dark:text-blue-400">{{ rc.peak_rx_formatted }}</div>
                                    <div :class="rc.peak_utilization_percent >= 80 ? 'font-bold text-rose-600' : 'text-slate-500'">
                                        {{ rc.peak_utilization_percent }}% kapasitas
                                    </div>
                                </td>
                                <td class="px-4 py-2.5 text-xs">
                                    <div class="font-semibold">{{ rc.isp_uptime_percent }}% UP</div>
                                    <div class="text-slate-400">{{ rc.isp_avg_latency_ms !== null ? `${rc.isp_avg_latency_ms} ms` : '-' }} • {{ rc.isp_down_checks }}x down</div>
                                </td>
                                <td class="px-4 py-2.5 text-xs">
                                    <div :class="rc.non_work_percent >= 40 ? 'font-bold text-amber-600 dark:text-amber-400' : 'font-semibold'">
                                        {{ rc.non_work_percent }}%
                                    </div>
                                    <div class="text-slate-400">{{ rc.non_work_formatted }}</div>
                                </td>
                                <td class="px-4 py-2.5 text-xs">
                                    <div><strong>{{ rc.active_devices }}</strong> aktif</div>
                                    <div class="text-slate-400">{{ rc.restricted_devices }} dibatasi</div>
                                </td>
                                <td class="px-4 py-2.5 text-xs font-semibold">{{ rc.dns_bypass_count }}x</td>
                                <td class="px-4 py-2.5 text-xs font-semibold">{{ rc.incident_count }}</td>
                                <td class="px-4 py-2.5">
                                    <span :class="['inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold', healthBadgeClass(rc.health_status)]">
                                        {{ healthLabel(rc.health_status) }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- 2b. Cross-Router Duplicate IP Audit (1 IP = 1 Router) -->
            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                <div class="flex flex-col justify-between gap-3 border-b border-slate-200 px-5 py-3.5 sm:flex-row sm:items-center dark:border-slate-800">
                    <div>
                        <h2 class="flex items-center gap-2 text-base font-semibold">
                            <AlertTriangle
                                :class="[
                                    'h-4 w-4',
                                    (report.duplicate_ips?.length || 0) > 0 ? 'text-amber-500' : 'text-emerald-500',
                                ]"
                            />
                            <span>Audit Duplikat IP Lintas Router (1 IP = 1 Router)</span>
                            <span
                                v-if="(report.duplicate_ips?.length || 0) > 0"
                                class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-bold text-amber-800 dark:bg-amber-900/50 dark:text-amber-300"
                            >
                                {{ report.duplicate_ips.length }} IP Konflik
                            </span>
                        </h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Memeriksa IP yang terdaftar pada whitelist ALLOWED-INTERNET, Pola A/B, blokir, atau Simple Queue di lebih dari 1 MikroTik aktif sekaligus.
                        </p>
                    </div>
                    <input
                        v-if="(report.duplicate_ips?.length || 0) > 0"
                        v-model="duplicateSearch"
                        type="text"
                        placeholder="Cari IP / router / tag..."
                        class="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs sm:w-56 dark:border-slate-700 dark:bg-slate-800"
                    />
                </div>
                <div v-if="(report.duplicate_ips?.length || 0) === 0" class="flex items-center gap-2 px-5 py-5 text-sm text-emerald-700 dark:text-emerald-400">
                    <CheckCircle2 class="h-4 w-4 shrink-0" />
                    <span>Tidak ada konflik — seluruh IP terdaftar rapi pada 1 router masing-masing.</span>
                </div>
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50">
                            <tr>
                                <SortableTh column="severity" :sorter="duplicateIpsSort" class="px-4 py-2.5">Prioritas</SortableTh>
                                <SortableTh column="ip_address" :sorter="duplicateIpsSort" class="px-4 py-2.5">Alamat IP</SortableTh>
                                <SortableTh column="router_count" :sorter="duplicateIpsSort" class="px-4 py-2.5">Ringkasan Konflik</SortableTh>
                                <SortableTh column="recommended_router_name" :sorter="duplicateIpsSort" class="px-4 py-2.5">Saran Utama</SortableTh>
                                <th class="px-4 py-2.5">Terdaftar di Router &amp; Aksi Penyesuaian</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="dup in sortedDuplicateIps" :key="dup.ip_address" class="align-top hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                <td class="px-4 py-3">
                                    <span
                                        :class="[
                                            'inline-flex rounded px-2 py-0.5 text-[11px] font-bold uppercase',
                                            dup.severity === 'high'
                                                ? 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300'
                                                : 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300',
                                        ]"
                                    >
                                        {{ dup.severity === 'high' ? 'Tinggi' : 'Sedang' }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 font-mono text-xs font-bold text-slate-800 dark:text-slate-100">
                                    {{ dup.ip_address }}
                                    <div class="mt-0.5 font-sans text-[11px] font-normal text-slate-500">
                                        {{ dup.router_count }} router
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-xs text-slate-600 dark:text-slate-300">
                                    {{ dup.conflict_summary }}
                                </td>
                                <td class="px-4 py-3 text-xs">
                                    <span class="inline-flex rounded bg-emerald-50 px-2 py-0.5 font-semibold text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300">
                                        {{ dup.recommended_router_name }}
                                    </span>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="space-y-1.5">
                                        <div
                                            v-for="entry in dup.entries"
                                            :key="entry.device_id"
                                            class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200/80 bg-slate-50/70 px-2.5 py-1.5 text-xs dark:border-slate-700/70 dark:bg-slate-800/50"
                                        >
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <span class="font-semibold text-slate-800 dark:text-slate-100">{{ entry.router_name }}</span>
                                                <span
                                                    :class="[
                                                        'rounded-full px-1.5 py-0.2 text-[10px] font-semibold',
                                                        entry.is_online
                                                            ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300'
                                                            : 'bg-slate-200 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
                                                    ]"
                                                >
                                                    {{ entry.is_online ? 'Online' : 'Offline' }}
                                                </span>
                                                <span
                                                    v-if="entry.is_recommended_primary"
                                                    class="rounded bg-blue-100 px-1.5 py-0.5 text-[10px] font-semibold text-blue-700 dark:bg-blue-900/50 dark:text-blue-300"
                                                >
                                                    Saran Utama
                                                </span>
                                                <span
                                                    v-for="tag in entry.tags"
                                                    :key="tag"
                                                    class="rounded bg-slate-200/80 px-1.5 py-0.5 font-mono text-[10px] text-slate-700 dark:bg-slate-700 dark:text-slate-200"
                                                >
                                                    {{ tag }}
                                                </span>
                                                <span class="text-[11px] text-slate-400">({{ entry.last_seen_at }})</span>
                                            </div>
                                            <button
                                                v-if="isAdmin && !entry.is_protected"
                                                type="button"
                                                :class="[
                                                    'inline-flex items-center gap-1 rounded px-2 py-1 text-[11px] font-semibold transition-colors',
                                                    entry.is_recommended_primary
                                                        ? 'border border-slate-300 text-slate-600 hover:bg-rose-50 hover:text-rose-700 dark:border-slate-600 dark:text-slate-300 dark:hover:bg-rose-950/50 dark:hover:text-rose-300'
                                                        : 'bg-rose-600 text-white hover:bg-rose-700',
                                                ]"
                                                @click="resolveDuplicate(dup.ip_address, entry)"
                                            >
                                                <Trash2 class="h-3 w-3" />
                                                Hapus dari {{ entry.router_name }}
                                            </button>
                                            <span v-else-if="entry.is_protected" class="text-[11px] font-medium text-blue-600 dark:text-blue-400">
                                                Terproteksi
                                            </span>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- 3. Actionable Device Policy Candidates Matrix -->
            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                <div class="border-b border-slate-200 px-5 py-3.5 dark:border-slate-800">
                    <h2 class="flex items-center gap-2 text-base font-semibold">
                        <SlidersHorizontal class="h-4 w-4 text-indigo-600 dark:text-indigo-400" />
                        Matriks Kandidat Kebijakan per Perangkat (Top 15 Prioritas)
                    </h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400">
                        Perangkat yang terdeteksi mendominasi bandwidth, mengakses hiburan/sosmed tinggi, atau melakukan bypass DNS — siap ditindaklanjuti langsung.
                    </p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50">
                            <tr>
                                <SortableTh column="severity" :sorter="candidatesSort" class="px-4 py-2.5">Prioritas</SortableTh>
                                <SortableTh column="name" :sorter="candidatesSort" class="px-4 py-2.5">Perangkat</SortableTh>
                                <SortableTh column="total_bytes" :sorter="candidatesSort" class="px-4 py-2.5">Total &amp; Porsi</SortableTh>
                                <SortableTh column="non_work_percent" :sorter="candidatesSort" class="px-4 py-2.5">Non-Kerja</SortableTh>
                                <SortableTh column="dns_bypass_hits" :sorter="candidatesSort" class="px-4 py-2.5">Bypass DNS</SortableTh>
                                <SortableTh column="recommendation_label" :sorter="candidatesSort" class="px-4 py-2.5">Rekomendasi &amp; Bukti</SortableTh>
                                <th class="px-4 py-2.5 text-right">Tindak Lanjut</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="c in sortedCandidates" :key="c.device_id" class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                <td class="px-4 py-2.5">
                                    <span :class="['inline-flex rounded px-2 py-0.5 text-[11px] font-bold uppercase', severityBadgeClass(c.severity)]">
                                        {{ c.severity === 'high' ? 'Tinggi' : c.severity === 'medium' ? 'Sedang' : 'Rendah' }}
                                    </span>
                                </td>
                                <td class="px-4 py-2.5">
                                    <div class="font-semibold">{{ c.name }}</div>
                                    <div class="flex flex-wrap items-center gap-1.5 text-xs text-slate-400">
                                        <span class="font-mono">{{ c.ip_address }}</span>
                                        <span
                                            v-if="c.access_profile && c.access_profile !== 'normal'"
                                            class="rounded bg-indigo-100 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-700 dark:bg-indigo-900/50 dark:text-indigo-300"
                                        >
                                            {{ c.access_profile_label }}
                                        </span>
                                        <span
                                            v-if="c.bandwidth_limit_down"
                                            class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800 dark:bg-amber-900/50 dark:text-amber-300"
                                        >
                                            Limit ↓{{ c.bandwidth_limit_down }}
                                        </span>
                                    </div>
                                </td>
                                <td class="px-4 py-2.5 text-xs">
                                    <div class="font-bold">{{ c.total_formatted }}</div>
                                    <div class="text-slate-400">{{ c.router_share_percent }}% router</div>
                                </td>
                                <td class="px-4 py-2.5 text-xs">
                                    <div class="font-semibold">{{ c.non_work_percent }}%</div>
                                    <div class="text-slate-400">{{ c.non_work_formatted }}</div>
                                </td>
                                <td class="px-4 py-2.5 text-xs font-semibold">{{ c.dns_bypass_hits }}x</td>
                                <td class="max-w-md px-4 py-2.5 text-xs">
                                    <div class="font-semibold text-indigo-700 dark:text-indigo-300">{{ c.recommendation_label }}</div>
                                    <div class="mt-0.5 text-slate-500 dark:text-slate-400">{{ c.reason }}</div>
                                </td>
                                <td class="px-4 py-2.5 text-right">
                                    <div class="inline-flex items-center gap-1">
                                        <Link
                                            :href="`/activities/device/${c.device_id}`"
                                            class="inline-flex items-center gap-1 rounded-md border border-slate-200 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
                                            title="Detail aktivitas domain perangkat"
                                        >
                                            <Eye class="h-3.5 w-3.5" /> Detail
                                        </Link>
                                        <button
                                            v-if="isAdmin && !c.is_protected"
                                            type="button"
                                            class="inline-flex items-center gap-1 rounded-md border border-indigo-200 bg-indigo-50 px-2 py-1 text-xs font-semibold text-indigo-700 hover:bg-indigo-100 dark:border-indigo-800 dark:bg-indigo-950/50 dark:text-indigo-300"
                                            title="Terapkan profil akses Pola A / Pola B langsung"
                                            @click="openCandidateControl('profile', c)"
                                        >
                                            <SlidersHorizontal class="h-3.5 w-3.5" /> Profil
                                        </button>
                                        <button
                                            v-if="isAdmin && !c.is_protected"
                                            type="button"
                                            class="inline-flex items-center gap-1 rounded-md border border-amber-200 bg-amber-50 px-2 py-1 text-xs font-semibold text-amber-700 hover:bg-amber-100 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-300"
                                            title="Atur limit bandwidth langsung"
                                            @click="openCandidateControl('limit', c)"
                                        >
                                            <Gauge class="h-3.5 w-3.5" /> Limit
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!report.policy_candidates || report.policy_candidates.length === 0">
                                <td colspan="7" class="px-4 py-6 text-center text-xs text-slate-500">
                                    Tidak ditemukan perangkat yang melampaui ambang batas kebijakan pada periode ini.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- 4. Peak Hours Chart + Work Hours Summary -->
            <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <div class="mb-4 flex flex-col justify-between gap-2 sm:flex-row sm:items-center">
                    <div>
                        <h2 class="text-base font-semibold">Pola Jam Tersibuk (00:00 – 23:00 WIB)</h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Batang biru gelap menandai jam kerja ({{ report.work_hours_analysis.work_hours_label }}); abu-abu menandai luar jam kerja.
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2 text-xs">
                        <span class="rounded-lg bg-blue-50 px-2.5 py-1 font-medium text-blue-800 dark:bg-blue-950/50 dark:text-blue-300">
                            Jam Kerja: {{ report.work_hours_analysis.work_hours_total_formatted }} ({{ report.work_hours_analysis.work_hours_non_work_percent }}% non-kerja)
                        </span>
                        <span class="rounded-lg bg-slate-100 px-2.5 py-1 font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                            Luar Jam Kerja: {{ report.work_hours_analysis.off_hours_total_formatted }} ({{ report.work_hours_analysis.off_hours_non_work_percent }}% non-kerja)
                        </span>
                    </div>
                </div>
                <BarChart
                    type="bar"
                    :labels="report.hourly_pattern.map((h) => h.hour)"
                    :datasets="hourlyDatasets"
                    unit="Mbps"
                />
            </div>

            <!-- 5. Top 15 Domains Analysis -->
            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                <div class="border-b border-slate-200 px-5 py-3.5 dark:border-slate-800">
                    <h2 class="flex items-center gap-2 text-base font-semibold">
                        <Globe class="h-4 w-4 text-emerald-600 dark:text-emerald-400" />
                        Analisa Top 15 Domain (Dasar Whitelist &amp; Blacklist)
                    </h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400">
                        Domain terbesar berdasarkan volume trafik selama periode laporan untuk mengevaluasi daftar blokir Pola A atau whitelist Pola B.
                    </p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50">
                            <tr>
                                <th class="px-4 py-2.5">#</th>
                                <SortableTh column="domain" :sorter="domainsSort" class="px-4 py-2.5">Domain</SortableTh>
                                <SortableTh column="category_name" :sorter="domainsSort" class="px-4 py-2.5">Kategori</SortableTh>
                                <SortableTh column="device_count" :sorter="domainsSort" class="px-4 py-2.5">Perangkat</SortableTh>
                                <SortableTh column="session_count" :sorter="domainsSort" class="px-4 py-2.5">Sesi</SortableTh>
                                <SortableTh column="total_bytes" :sorter="domainsSort" class="px-4 py-2.5">Total Data</SortableTh>
                                <SortableTh column="percent" :sorter="domainsSort" class="px-4 py-2.5">Porsi</SortableTh>
                                <th class="px-4 py-2.5">Saran Kebijakan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="(d, idx) in sortedDomains" :key="d.domain" class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                <td class="px-4 py-2.5 text-slate-400">{{ idx + 1 }}</td>
                                <td class="px-4 py-2.5 font-mono text-xs font-semibold">{{ d.domain }}</td>
                                <td class="px-4 py-2.5 text-xs">
                                    <span class="inline-flex items-center gap-1.5 font-medium">
                                        <span class="h-2 w-2 rounded-full" :style="{ backgroundColor: d.category_color }" />
                                        {{ d.category_name }}
                                    </span>
                                </td>
                                <td class="px-4 py-2.5 text-xs">{{ d.device_count }} IP</td>
                                <td class="px-4 py-2.5 text-xs">{{ d.session_count }}</td>
                                <td class="px-4 py-2.5 font-semibold">{{ d.total_formatted }}</td>
                                <td class="px-4 py-2.5 text-xs">{{ d.percent }}%</td>
                                <td class="px-4 py-2.5 text-xs">
                                    <span
                                        :class="[
                                            'inline-flex rounded px-2 py-0.5 text-[11px] font-semibold',
                                            d.is_unmonitored
                                                ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300'
                                                : d.is_non_work
                                                  ? 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300'
                                                  : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300',
                                        ]"
                                    >
                                        {{ d.policy_hint }}
                                    </span>
                                </td>
                            </tr>
                            <tr v-if="!report.top_domains || report.top_domains.length === 0">
                                <td colspan="8" class="px-4 py-6 text-center text-xs text-slate-500">Belum ada data aktivitas domain pada periode ini.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- 6. Top Users + Categories -->
            <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
                <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900 xl:col-span-2">
                    <div class="border-b border-slate-200 px-5 py-3.5 dark:border-slate-800">
                        <h2 class="text-base font-semibold">Top 10 Pengguna Bandwidth</h2>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50">
                                <tr>
                                    <th class="px-4 py-2.5">#</th>
                                    <SortableTh column="name" :sorter="topUsersSort" class="px-4 py-2.5">Perangkat</SortableTh>
                                    <SortableTh column="download_bytes" :sorter="topUsersSort" class="px-4 py-2.5">Download</SortableTh>
                                    <SortableTh column="upload_bytes" :sorter="topUsersSort" class="px-4 py-2.5">Upload</SortableTh>
                                    <SortableTh column="total_bytes" :sorter="topUsersSort" class="px-4 py-2.5">Total</SortableTh>
                                    <SortableTh column="non_work_percent" :sorter="topUsersSort" class="px-4 py-2.5">Non-Kerja</SortableTh>
                                    <SortableTh column="percent" :sorter="topUsersSort" class="px-4 py-2.5">Porsi</SortableTh>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                <tr v-for="(u, idx) in sortedTopUsers" :key="u.device_id">
                                    <td class="px-4 py-2.5 text-slate-400">{{ idx + 1 }}</td>
                                    <td class="px-4 py-2.5">
                                        <div class="font-semibold">{{ u.name }}</div>
                                        <div class="flex flex-wrap items-center gap-1.5 text-xs text-slate-400">
                                            <span class="font-mono">{{ u.ip_address }}</span>
                                            <span
                                                v-if="u.access_profile && u.access_profile !== 'normal'"
                                                class="rounded bg-indigo-100 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-700 dark:bg-indigo-900/50 dark:text-indigo-300"
                                            >
                                                {{ u.access_profile_label }}
                                            </span>
                                            <span
                                                v-if="u.bandwidth_limit_down"
                                                class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800 dark:bg-amber-900/50 dark:text-amber-300"
                                            >
                                                Limit ↓{{ u.bandwidth_limit_down }}
                                            </span>
                                        </div>
                                    </td>
                                    <td class="px-4 py-2.5 text-blue-600 dark:text-blue-400">{{ u.download_formatted }}</td>
                                    <td class="px-4 py-2.5 text-emerald-600 dark:text-emerald-400">{{ u.upload_formatted }}</td>
                                    <td class="px-4 py-2.5 font-bold">{{ u.total_formatted }}</td>
                                    <td class="px-4 py-2.5 text-xs">{{ u.non_work_percent }}%</td>
                                    <td class="px-4 py-2.5">{{ u.percent }}%</td>
                                </tr>
                                <tr v-if="report.top_users.length === 0">
                                    <td colspan="7" class="px-4 py-6 text-center text-xs text-slate-500">Belum ada data pada periode ini.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <h2 class="mb-3 text-base font-semibold">Kategori Terbesar (Perkiraan)</h2>
                    <div class="space-y-3">
                        <div v-for="c in report.categories" :key="c.id" class="space-y-1">
                            <div class="flex justify-between text-sm">
                                <span class="font-medium">{{ c.name }}</span>
                                <span class="font-semibold">{{ c.total_formatted }} ({{ c.percent }}%)</span>
                            </div>
                            <div class="h-2 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                                <div class="h-full rounded-full" :style="{ width: `${c.percent}%`, backgroundColor: c.color }" />
                            </div>
                        </div>
                        <p v-if="report.categories.length === 0" class="py-6 text-center text-xs text-slate-500">Belum ada data kategori.</p>
                    </div>
                    <div class="mt-5 rounded-lg bg-slate-50 p-3 text-xs text-slate-500 dark:bg-slate-800/60 dark:text-slate-400">
                        Pengiriman otomatis ke Telegram:
                        <strong>{{ schedule.daily_report_enabled ? `Harian (${schedule.daily_report_time})` : 'Harian Nonaktif' }}</strong>,
                        <strong>{{ schedule.weekly_report_enabled ? 'Mingguan Aktif' : 'Mingguan Nonaktif' }}</strong>.
                        Atur di menu <em>Alert &amp; Telegram</em>.
                    </div>
                </div>
            </div>

            <!-- 7. Recent Incidents Log -->
            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                <div class="border-b border-slate-200 px-5 py-3.5 dark:border-slate-800">
                    <h2 class="text-base font-semibold">Riwayat Insiden &amp; Alert ({{ report.summary.incident_count }} Total)</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50">
                            <tr>
                                <th class="px-4 py-2.5">Waktu</th>
                                <th class="px-4 py-2.5">Router</th>
                                <th class="px-4 py-2.5">Tingkat</th>
                                <th class="px-4 py-2.5">Judul</th>
                                <th class="px-4 py-2.5">Nilai</th>
                                <th class="px-4 py-2.5">Keterangan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="(inc, idx) in report.incidents.slice(0, 20)" :key="idx">
                                <td class="px-4 py-2 text-xs whitespace-nowrap text-slate-500">{{ inc.time }}</td>
                                <td class="px-4 py-2 text-xs font-medium">{{ inc.router_name || '-' }}</td>
                                <td class="px-4 py-2">
                                    <span
                                        :class="[
                                            'inline-flex rounded px-1.5 py-0.5 text-[10px] font-bold uppercase',
                                            inc.severity === 'critical'
                                                ? 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300'
                                                : inc.severity === 'warning'
                                                  ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300'
                                                  : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300',
                                        ]"
                                    >
                                        {{ inc.severity }}
                                    </span>
                                </td>
                                <td class="px-4 py-2 text-xs font-semibold">{{ inc.title }}</td>
                                <td class="px-4 py-2 font-mono text-xs">{{ inc.value }}</td>
                                <td class="px-4 py-2 text-xs text-slate-600 dark:text-slate-400">{{ inc.message }}</td>
                            </tr>
                            <tr v-if="!report.incidents || report.incidents.length === 0">
                                <td colspan="6" class="px-4 py-6 text-center text-xs text-slate-500">Tidak ada insiden alert selama periode ini.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <DeviceControlModals
            :mode="modalMode"
            :device="modalDevice"
            :is-admin="isAdmin"
            :technician-max-block-minutes="technicianMaxBlockMinutes"
            :access-profile-options="accessProfileOptions"
            @close="modalMode = null"
        />
    </AppLayout>
</template>
