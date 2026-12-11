<script setup>
import { computed, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BarChart from '@/Components/BarChart.vue';
import SortableTh from '@/Components/SortableTh.vue';
import { useTableSort } from '@/composables/useTableSort';
import { FileSpreadsheet, FileText } from 'lucide-vue-next';

const props = defineProps({
    report: { type: Object, default: null },
    schedule: { type: Object, required: true },
});

const page = usePage();
const isAdmin = computed(() => Boolean(page.props.auth?.user?.is_admin));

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
        percent: { type: 'number', defaultDirection: 'desc' },
    },
});
const sortedTopUsers = topUsersSort.sortedRows;

const hourlyDatasets = computed(() => {
    const pattern = props.report?.hourly_pattern || [];
    return [
        {
            label: 'Rata-rata Download (Mbps)',
            data: pattern.map((h) => Number((h.avg_rx_bps / 1000000).toFixed(2))),
            backgroundColor: 'rgba(37, 99, 235, 0.78)',
            borderRadius: 4,
        },
        {
            label: 'Rata-rata Upload (Mbps)',
            data: pattern.map((h) => Number((h.avg_tx_bps / 1000000).toFixed(2))),
            backgroundColor: 'rgba(16, 185, 129, 0.75)',
            borderRadius: 4,
        },
    ];
});
</script>

<template>
    <Head title="Laporan & Ekspor" />
    <AppLayout>
        <template #header>
            <h1 class="text-lg font-bold tracking-tight">Laporan Jaringan &amp; Ekspor</h1>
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

            <!-- Summary KPIs -->
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <div class="text-xs font-medium text-slate-500">Total Traffic ({{ report.period_label }})</div>
                    <div class="mt-2 text-2xl font-bold">{{ report.summary.total_formatted }}</div>
                    <div class="mt-1 text-xs text-slate-500">↓ {{ report.summary.total_download_formatted }} • ↑ {{ report.summary.total_upload_formatted }}</div>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <div class="text-xs font-medium text-slate-500">Jam Tersibuk &amp; Puncak</div>
                    <div class="mt-2 text-2xl font-bold text-blue-600 dark:text-blue-400">{{ report.summary.busiest_hour }}</div>
                    <div class="mt-1 text-xs text-slate-500">Puncak Download: {{ report.summary.peak_download_formatted }}</div>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <div class="text-xs font-medium text-slate-500">Kategori Terbesar (Perkiraan)</div>
                    <div class="mt-2 text-2xl font-bold">{{ report.summary.top_category }}</div>
                    <div class="mt-1 text-xs text-slate-500">Periode {{ report.from }} s/d {{ report.to }}</div>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <div class="text-xs font-medium text-slate-500">Insiden &amp; Gangguan</div>
                    <div class="mt-2 text-2xl font-bold text-rose-600 dark:text-rose-400">{{ report.summary.incident_count }} Alert</div>
                    <div class="mt-1 text-xs text-slate-500">Cek ISP Down: {{ report.summary.isp_down_checks }}x</div>
                </div>
            </div>

            <!-- Peak Hours Chart -->
            <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <h2 class="text-base font-semibold">Pola Jam Tersibuk (00:00 – 23:00 WIB)</h2>
                <p class="mb-4 text-xs text-slate-500 dark:text-slate-400">
                    Membantu mengevaluasi kebutuhan upgrade paket ISP berdasarkan jam puncak kerja kantor.
                </p>
                <BarChart
                    type="bar"
                    :labels="report.hourly_pattern.map((h) => h.hour)"
                    :datasets="hourlyDatasets"
                    unit="Mbps"
                />
            </div>

            <!-- Top Users + Categories -->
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
                                    <SortableTh column="percent" :sorter="topUsersSort" class="px-4 py-2.5">Porsi</SortableTh>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                <tr v-for="(u, idx) in sortedTopUsers" :key="u.device_id">
                                    <td class="px-4 py-2.5 text-slate-400">{{ idx + 1 }}</td>
                                    <td class="px-4 py-2.5">
                                        <div class="font-semibold">{{ u.name }}</div>
                                        <div class="font-mono text-xs text-slate-400">{{ u.ip_address }}</div>
                                    </td>
                                    <td class="px-4 py-2.5 text-blue-600 dark:text-blue-400">{{ u.download_formatted }}</td>
                                    <td class="px-4 py-2.5 text-emerald-600 dark:text-emerald-400">{{ u.upload_formatted }}</td>
                                    <td class="px-4 py-2.5 font-bold">{{ u.total_formatted }}</td>
                                    <td class="px-4 py-2.5">{{ u.percent }}%</td>
                                </tr>
                                <tr v-if="report.top_users.length === 0">
                                    <td colspan="6" class="px-4 py-6 text-center text-xs text-slate-500">Belum ada data pada periode ini.</td>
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
        </div>
    </AppLayout>
</template>
