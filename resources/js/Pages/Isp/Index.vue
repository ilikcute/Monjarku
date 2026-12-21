<script setup>
import { computed } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BarChart from '@/Components/BarChart.vue';
import InfoTooltip from '@/Components/InfoTooltip.vue';
import SortableTh from '@/Components/SortableTh.vue';
import { useTableSort } from '@/composables/useTableSort';
import { Activity, AlertCircle, AlertTriangle, CheckCircle2, Router as RouterIcon } from 'lucide-vue-next';

const props = defineProps({
    primaryTarget: { type: String, default: '8.8.8.8' },
    selectedChartRouterId: { type: Number, default: null },
    selectedChartTarget: { type: String, default: null },
    targets: { type: Array, default: () => [] },
    chart: { type: Object, default: () => ({ labels: [], latency: [], packet_loss: [] }) },
    outages: { type: Array, default: () => [] },
    pinnedDevices: { type: Array, default: () => [] },
});

function selectChartTarget(routerId, target) {
    router.get('/isp', { chart_router_id: routerId, chart_target: target }, { preserveScroll: true, replace: true });
}

function onSelectChange(e) {
    const [rid, target] = String(e.target.value).split('|');
    if (rid && target) {
        selectChartTarget(Number(rid), target);
    }
}

const selectedTargetKey = computed(() =>
    props.selectedChartRouterId && props.selectedChartTarget
        ? `${props.selectedChartRouterId}|${props.selectedChartTarget}`
        : ''
);

const outagesSort = useTableSort(() => props.outages, {
    columns: {
        checked_at: { type: 'date', defaultDirection: 'desc' },
        router_name: { type: 'string' },
        target: { type: 'ip' },
        severity_label: { type: 'string' },
        packet_loss_percent: { type: 'number', defaultDirection: 'desc' },
        consecutive_failures: { type: 'number', defaultDirection: 'desc' },
    },
});
const sortedOutages = outagesSort.sortedRows;

const latencyDatasets = computed(() => [
    {
        label: 'Latency (ms)',
        data: props.chart.latency,
        backgroundColor: 'rgba(37, 99, 235, 0.7)',
        borderRadius: 4,
    },
    {
        label: 'Packet Loss (%)',
        data: props.chart.packet_loss,
        backgroundColor: 'rgba(239, 68, 68, 0.75)',
        borderRadius: 4,
    },
]);

function targetBadgeClass(t) {
    if (t.health === 'down') {
        return 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300';
    }
    if (t.health === 'unstable') {
        return 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300';
    }
    return 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300';
}

function targetBadgeLabel(t) {
    if (t.health === 'down') return 'PUTUS (DOWN)';
    if (t.health === 'unstable') return 'TIDAK STABIL';
    return t.status === 'up' ? 'STABIL (UP)' : String(t.status || 'UNKNOWN').toUpperCase();
}
</script>

<template>
    <Head title="Pemantauan Link ISP" />
    <AppLayout>
        <template #header>
            <h1 class="text-lg font-bold tracking-tight">Pemantauan Status Link ISP</h1>
        </template>

        <div class="space-y-6">
            <!-- Target Status Cards -->
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <button
                    v-for="t in targets"
                    :key="`${t.router_id}-${t.target}`"
                    type="button"
                    :class="[
                        'rounded-xl border bg-white p-5 text-left transition-colors dark:bg-slate-900',
                        t.router_id === selectedChartRouterId && t.target === selectedChartTarget
                            ? 'border-blue-500 ring-1 ring-blue-500/30 dark:border-blue-500'
                            : 'border-slate-200 hover:border-slate-300 dark:border-slate-800 dark:hover:border-slate-700',
                    ]"
                    @click="selectChartTarget(t.router_id, t.target)"
                >
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <Activity class="h-5 w-5 text-blue-600" />
                            <span class="font-mono text-base font-bold">{{ t.target }}</span>
                            <span
                                v-if="t.router_name"
                                class="rounded bg-blue-50 px-2 py-0.5 text-[11px] font-semibold text-blue-700 dark:bg-blue-950/60 dark:text-blue-300"
                            >
                                {{ t.router_name }}
                            </span>
                        </div>
                        <span :class="['inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-bold uppercase', targetBadgeClass(t)]">
                            <CheckCircle2 v-if="t.health === 'up'" class="h-3.5 w-3.5" />
                            <AlertTriangle v-else-if="t.health === 'unstable'" class="h-3.5 w-3.5" />
                            <AlertCircle v-else class="h-3.5 w-3.5" />
                            {{ targetBadgeLabel(t) }}
                        </span>
                    </div>

                    <div class="mt-4 grid grid-cols-4 gap-3 text-sm">
                        <div>
                            <div class="text-xs text-slate-500">
                                Latency
                                <InfoTooltip text="Waktu tempuh paket ping pulang-pergi (ms). Semakin kecil semakin responsif." />
                            </div>
                            <div class="mt-0.5 text-lg font-bold">{{ t.latency_ms !== null ? `${t.latency_ms} ms` : '-' }}</div>
                        </div>
                        <div>
                            <div class="text-xs text-slate-500">Packet Loss</div>
                            <div :class="['mt-0.5 text-lg font-bold', t.packet_loss_percent > 0 ? 'text-amber-600 dark:text-amber-400' : '']">
                                {{ t.packet_loss_percent }}%
                            </div>
                        </div>
                        <div>
                            <div class="text-xs text-slate-500">
                                Flapping 24j
                                <InfoTooltip text="Jumlah pemeriksaan dalam 24 jam terakhir yang mengalami packet loss atau gagal ping (indikator link tidak stabil untuk Zoom/Meet)." />
                            </div>
                            <div :class="['mt-0.5 text-lg font-bold', t.loss_events_24h >= 3 ? 'text-amber-600 dark:text-amber-400' : '']">
                                {{ t.loss_events_24h }}x
                            </div>
                        </div>
                        <div>
                            <div class="text-xs text-slate-500">Uptime 24 Jam</div>
                            <div class="mt-0.5 text-lg font-bold text-emerald-600 dark:text-emerald-400">
                                {{ t.uptime_24h_percent !== null ? `${t.uptime_24h_percent}%` : '-' }}
                            </div>
                        </div>
                    </div>
                    <p class="mt-3 text-[11px] text-slate-400">
                        Pemeriksaan terakhir: {{ t.checked_at }} •
                        <span class="font-medium text-blue-600 dark:text-blue-400">
                            {{ t.router_id === selectedChartRouterId && t.target === selectedChartTarget ? 'Ditampilkan di grafik' : 'Klik untuk lihat grafik 24 jam' }}
                        </span>
                    </p>
                </button>
            </div>

            <!-- Pinned ISP Devices Summary (e.g. FORCE-GMEDIA / FORCE-ASTINET) -->
            <div v-if="pinnedDevices.length > 0" class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="flex items-center gap-2 text-base font-semibold">
                            <RouterIcon class="h-4 w-4 text-teal-600 dark:text-teal-400" />
                            <span>Perangkat Jalur ISP Khusus / Pin Fiber ({{ pinnedDevices.length }})</span>
                        </h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Daftar IP yang dikunci lewat address-list khusus MikroTik (mis. <code>FORCE-GMEDIA</code>) agar tetap stabil untuk Zoom/Meet/Server meski ISP utama flapping.
                        </p>
                    </div>
                    <Link
                        href="/devices?status=isp_pinned"
                        class="text-xs font-semibold text-blue-600 hover:underline dark:text-blue-400"
                    >
                        Lihat di Daftar Perangkat →
                    </Link>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link
                        v-for="d in pinnedDevices"
                        :key="d.id"
                        :href="`/activities/device/${d.id}`"
                        class="inline-flex items-center gap-2 rounded-lg border border-teal-200 bg-teal-50/70 px-3 py-1.5 text-xs hover:bg-teal-100/70 dark:border-teal-800/70 dark:bg-teal-950/40 dark:hover:bg-teal-950/70"
                    >
                        <span :class="['h-2 w-2 rounded-full', d.is_online ? 'bg-emerald-500' : 'bg-slate-400']" />
                        <span class="font-semibold text-slate-800 dark:text-slate-100">{{ d.display_name }}</span>
                        <span class="font-mono text-[11px] text-slate-500 dark:text-slate-400">{{ d.ip_address }}</span>
                        <span class="rounded bg-teal-600/15 px-1.5 py-0.5 font-mono text-[10px] font-bold text-teal-800 dark:text-teal-200">
                            {{ d.isp_pin_list }}
                        </span>
                    </Link>
                </div>
            </div>

            <!-- Latency & Packet Loss Chart -->
            <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <div class="mb-4 flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                    <div>
                        <h2 class="text-base font-semibold">Grafik Latency &amp; Packet Loss 24 Jam ({{ primaryTarget }})</h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Link dinyatakan PUTUS (DOWN) setelah beberapa kali gagal berturut-turut, dan TIDAK STABIL jika terdeteksi packet loss / flapping berulang.
                        </p>
                    </div>
                    <select
                        v-if="targets.length > 1"
                        :value="selectedTargetKey"
                        aria-label="Pilih router dan target grafik ISP"
                        class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium dark:border-slate-700 dark:bg-slate-800"
                        @change="onSelectChange"
                    >
                        <option v-for="t in targets" :key="`opt-${t.router_id}-${t.target}`" :value="`${t.router_id}|${t.target}`">
                            {{ t.router_name }} — {{ t.target }}
                        </option>
                    </select>
                </div>
                <BarChart v-if="chart.labels.length > 0" type="bar" :labels="chart.labels" :datasets="latencyDatasets" />
                <p v-else class="py-10 text-center text-sm text-slate-500">Belum ada riwayat pemeriksaan ISP.</p>
            </div>

            <!-- Outage & Flapping History Table (Bukti ke ISP) -->
            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                <div class="border-b border-slate-200 px-5 py-4 dark:border-slate-800">
                    <h2 class="text-base font-semibold">Riwayat Gangguan &amp; Ketidakstabilan Link ISP</h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400">
                        Mencatat link putus total (DOWN) maupun packet loss / flapping sebagian sebagai bukti resmi ke penyedia ISP.
                    </p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400">
                            <tr>
                                <SortableTh column="checked_at" :sorter="outagesSort" class="px-4 py-3">Waktu Kejadian</SortableTh>
                                <SortableTh column="router_name" :sorter="outagesSort" class="px-4 py-3">Router</SortableTh>
                                <SortableTh column="target" :sorter="outagesSort" class="px-4 py-3">Target Ping</SortableTh>
                                <SortableTh column="severity_label" :sorter="outagesSort" class="px-4 py-3">Kondisi</SortableTh>
                                <SortableTh column="packet_loss_percent" :sorter="outagesSort" class="px-4 py-3">Packet Loss</SortableTh>
                                <SortableTh column="consecutive_failures" :sorter="outagesSort" class="px-4 py-3">Gagal Berturut-turut</SortableTh>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="o in sortedOutages" :key="o.id">
                                <td class="px-4 py-3 font-medium">{{ o.checked_at }}</td>
                                <td class="px-4 py-3 text-xs font-semibold text-blue-700 dark:text-blue-300">{{ o.router_name }}</td>
                                <td class="px-4 py-3 font-mono text-xs">{{ o.target }}</td>
                                <td class="px-4 py-3">
                                    <span
                                        :class="[
                                            'inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold',
                                            o.status === 'down'
                                                ? 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300'
                                                : 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300',
                                        ]"
                                    >
                                        {{ o.severity_label }}
                                    </span>
                                </td>
                                <td :class="['px-4 py-3 font-semibold', o.status === 'down' ? 'text-rose-600 dark:text-rose-400' : 'text-amber-600 dark:text-amber-400']">
                                    {{ o.packet_loss_percent }}%
                                </td>
                                <td class="px-4 py-3">{{ o.consecutive_failures }}x</td>
                            </tr>
                            <tr v-if="outages.length === 0">
                                <td colspan="6" class="px-4 py-8 text-center text-sm text-slate-500">Tidak ada catatan gangguan atau packet loss ISP.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
