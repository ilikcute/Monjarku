<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router as inertiaRouter, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import TrafficChart from '@/Components/TrafficChart.vue';
import TrafficSpikeModal from '@/Components/TrafficSpikeModal.vue';
import DeviceControlModals from '@/Components/DeviceControlModals.vue';
import InfoTooltip from '@/Components/InfoTooltip.vue';
import SortableTh from '@/Components/SortableTh.vue';
import { useTableSort } from '@/composables/useTableSort';
import { useUiStore } from '@/stores/ui';
import {
    Activity,
    AlertTriangle,
    ArrowDown,
    ArrowRight,
    ArrowUp,
    Ban,
    CheckCircle2,
    Cpu,
    Eye,
    Gauge,
    Laptop,
    LayoutGrid,
    Pause,
    Play,
    RefreshCw,
    Router as RouterIcon,
    Rows3,
    ShieldAlert,
    SlidersHorizontal,
} from 'lucide-vue-next';

const props = defineProps({
    initialData: { type: Object, default: null },
    selectedRange: { type: String, default: 'live' },
    selectedInterface: { type: String, default: null },
});

const page = usePage();
const ui = useUiStore();
const isAdmin = computed(() => Boolean(page.props.auth?.user?.is_admin));

const data = ref(props.initialData);
const activeRange = ref(props.selectedRange);
const activeInterface = ref(props.selectedInterface || props.initialData?.active_interface);
const routerInterfaces = ref({});
const multiChartLayout = ref('grid');
const kpiScope = ref('combined'); // 'combined' | 'all' | router.id
const refreshing = ref(false);
const syncError = ref(null);
const modalMode = ref(null);
const modalDevice = ref(null);
const spikeModalOpen = ref(false);
const spikeModalLoading = ref(false);
const spikeModalError = ref(null);
const spikeRouterId = ref(null);
const spikeRouterName = ref('');
const spikePointInfo = ref(null);
const spikePayload = ref(null);
let timerId = null;

function syncRouterInterfaces(payload) {
    const nextMap = { ...routerInterfaces.value };
    for (const r of payload?.routers_overview || []) {
        if (!nextMap[r.id] && r.active_interface) {
            nextMap[r.id] = r.active_interface;
        }
    }
    routerInterfaces.value = nextMap;
}

syncRouterInterfaces(props.initialData);

watch(
    () => props.initialData,
    (next) => {
        data.value = next;
        activeInterface.value = next?.active_interface || null;
        routerInterfaces.value = {};
        syncRouterInterfaces(next);
        if (!next?.is_multi_mode || (next?.routers_overview?.length || 0) <= 1) {
            kpiScope.value = 'combined';
        }
    }
);

const hasMultiKpi = computed(() => Boolean(data.value?.is_multi_mode && (data.value?.routers_overview?.length || 0) > 1));

const kpiSections = computed(() => {
    const d = data.value;
    if (!d) return [];

    const combinedSection = {
        key: 'combined',
        label: hasMultiKpi.value ? `Gabungan (${d.routers_overview.length} Router)` : d.router.name,
        subtitle: d.router.host,
        isCombined: true,
        wanLabel: d.router.wan_interface,
        wanCapacity: d.router.wan_capacity_mbps,
        rxFormatted: d.wan.rx_formatted,
        txFormatted: d.wan.tx_formatted,
        utilization: d.wan.utilization_percent,
        cpuLoad: d.router.cpu_load,
        memoryPercent: d.router.memory_percent,
        uptime: d.router.uptime,
        memoryUsedMb: d.router.memory_used_mb,
        memoryTotalMb: d.router.memory_total_mb,
        version: d.router.routeros_version,
        ispStatus: d.isp.status,
        ispMaxLoss: d.isp.max_loss_percent ?? 0,
        ispLatency: d.isp.latency_ms,
        ispTargetsCount: d.isp.targets.length,
        devicesOnline: d.devices.online,
        devicesTotal: d.devices.total,
        devicesBlocked: d.devices.blocked,
        dnsBypass24h: d.devices.dns_bypass_24h,
    };

    if (!hasMultiKpi.value) {
        return [combinedSection];
    }

    const perRouterSections = d.routers_overview.map((r) => ({
        key: String(r.id),
        routerId: r.id,
        label: r.name,
        subtitle: `${r.host} • ${r.status === 'online' ? r.health_status.toUpperCase() : 'OFFLINE'}`,
        isCombined: false,
        wanLabel: r.wan_interface,
        wanCapacity: r.wan_capacity_mbps,
        rxFormatted: r.wan_rx_formatted,
        txFormatted: r.wan_tx_formatted,
        utilization: r.wan_utilization_percent,
        cpuLoad: r.cpu_load,
        memoryPercent: r.memory_percent,
        uptime: r.uptime,
        memoryUsedMb: r.memory_used_mb,
        memoryTotalMb: r.memory_total_mb,
        version: r.routeros_version,
        ispStatus: r.isp_status,
        ispMaxLoss: r.isp_max_loss_percent ?? 0,
        ispLatency: r.isp_latency_ms,
        ispTargetsCount: r.isp_targets_count ?? 0,
        devicesOnline: r.devices_online,
        devicesTotal: r.devices_total,
        devicesBlocked: r.devices_blocked,
        dnsBypass24h: r.dns_bypass_24h ?? 0,
    }));

    if (kpiScope.value === 'all') {
        return [combinedSection, ...perRouterSections];
    }

    if (kpiScope.value === 'combined') {
        return [combinedSection];
    }

    const matched = perRouterSections.find((s) => s.key === String(kpiScope.value));
    return matched ? [matched] : [combinedSection];
});

function focusRouter(selection) {
    inertiaRouter.post('/routers/switch', { selection: String(selection) }, { preserveScroll: true });
}

const ranges = [
    { id: 'live', label: 'Live (30 mnt)' },
    { id: '1h', label: '1 Jam' },
    { id: '24h', label: '24 Jam' },
    { id: '7d', label: '7 Hari' },
    { id: '30d', label: '30 Hari' },
];

async function fetchMetrics(isAuto = false) {
    if (isAuto === true && (refreshing.value || document.hidden)) {
        return;
    }
    refreshing.value = true;
    try {
        const params = new URLSearchParams({
            range: activeRange.value,
            interface: activeInterface.value || '',
        });
        for (const [routerId, iface] of Object.entries(routerInterfaces.value)) {
            if (iface) {
                params.set(`router_interfaces[${routerId}]`, iface);
            }
        }
        const res = await fetch(`/api/dashboard/metrics?${params.toString()}`, {
            headers: { Accept: 'application/json' },
        });
        if (res.status === 401 || res.status === 419) {
            syncError.value = 'Sesi login telah berakhir. Memuat ulang halaman login...';
            window.location.href = '/login';
            return;
        }
        if (res.ok) {
            const json = await res.json();
            if (json.data) {
                data.value = json.data;
                syncRouterInterfaces(json.data);
                syncError.value = null;
            }
        } else {
            syncError.value = `Gagal menyinkronkan data (HTTP ${res.status}). Menampilkan data terakhir.`;
        }
    } catch {
        syncError.value = 'Koneksi ke server terputus saat pembaruan otomatis — menampilkan data terakhir.';
    } finally {
        refreshing.value = false;
    }
}

function restartTimer() {
    if (timerId) clearInterval(timerId);
    if (ui.autoRefreshEnabled) {
        timerId = setInterval(() => fetchMetrics(true), ui.refreshIntervalSeconds * 1000);
    }
}

function changeRange(r) {
    activeRange.value = r;
    fetchMetrics();
}

function changeInterface(e) {
    activeInterface.value = e.target.value;
    fetchMetrics();
}

function changeRouterInterface(routerId, iface) {
    routerInterfaces.value = {
        ...routerInterfaces.value,
        [routerId]: iface,
    };
    fetchMetrics();
}

function openControl(mode, userRow) {
    modalMode.value = mode;
    modalDevice.value = userRow;
}

async function openTrafficSpike(routerId, routerName, point) {
    if (!point?.bucket?.start || !point?.bucket?.end) return;

    spikeModalOpen.value = true;
    spikeModalLoading.value = true;
    spikeModalError.value = null;
    spikeRouterId.value = routerId || null;
    spikeRouterName.value = routerName || '';
    spikePointInfo.value = point;
    spikePayload.value = null;

    try {
        const params = new URLSearchParams({
            start: point.bucket.start,
            end: point.bucket.end,
        });
        if (routerId) {
            params.set('router_id', String(routerId));
        }

        const res = await fetch(`/api/dashboard/traffic-window?${params.toString()}`, {
            headers: { Accept: 'application/json' },
        });
        if (!res.ok) {
            throw new Error('Gagal memuat detail pemakaian trafik.');
        }

        const json = await res.json();
        spikePayload.value = json.data;
    } catch (err) {
        spikeModalError.value = err?.message || 'Gagal memuat detail pemakaian trafik.';
    } finally {
        spikeModalLoading.value = false;
    }
}

function handleSpikeControl(mode, deviceRow) {
    spikeModalOpen.value = false;
    openControl(mode, deviceRow);
}

onMounted(restartTimer);
watch(() => [ui.autoRefreshEnabled, ui.refreshIntervalSeconds], restartTimer);
onBeforeUnmount(() => timerId && clearInterval(timerId));

const topUsersSort = useTableSort(() => data.value?.top_users ?? [], {
    columns: {
        name: { type: 'string' },
        download_bps: { type: 'number', defaultDirection: 'desc' },
        upload_bps: { type: 'number', defaultDirection: 'desc' },
        percent: { type: 'number', defaultDirection: 'desc' },
    },
});
const sortedTopUsers = topUsersSort.sortedRows;

const statusClasses = computed(() => {
    const s = data.value?.health?.status;
    if (s === 'kritis') {
        return 'border-rose-300 bg-rose-50 text-rose-900 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-100';
    }
    if (s === 'waspada') {
        return 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-100';
    }
    return 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-100';
});
</script>

<template>
    <Head title="Dashboard" />
    <AppLayout>
        <template #header>
            <div class="flex flex-wrap items-center gap-3">
                <h1 class="text-lg font-bold tracking-tight">Dashboard Ringkasan Jaringan</h1>
                <span v-if="data?.router?.last_polled_at" class="text-xs text-slate-500 dark:text-slate-400">
                    Pembaruan terakhir: {{ data.router.last_polled_at }}
                </span>
            </div>
        </template>

        <div v-if="!data" class="rounded-xl border border-slate-200 bg-white p-8 text-center dark:border-slate-800 dark:bg-slate-900">
            <p class="text-sm text-slate-600 dark:text-slate-300">Belum ada router MikroTik aktif yang dikonfigurasi.</p>
            <Link
                v-if="isAdmin"
                href="/settings/router"
                class="mt-4 inline-flex rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700"
            >
                Atur Koneksi Router
            </Link>
        </div>

        <div v-else class="space-y-6">
            <div
                v-if="syncError"
                class="flex items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-2.5 text-xs font-medium text-amber-900 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-200"
            >
                <span class="flex items-center gap-2">
                    <AlertTriangle class="h-4 w-4 shrink-0" />
                    {{ syncError }}
                </span>
                <button type="button" class="rounded border border-amber-400/50 px-2 py-0.5 text-[11px] font-semibold hover:bg-amber-100 dark:hover:bg-amber-900/40" @click="fetchMetrics">
                    Coba Lagi
                </button>
            </div>

            <!-- Status Banner + Auto Refresh Controls -->
            <div :class="['flex flex-col justify-between gap-4 rounded-xl border p-4 sm:flex-row sm:items-center', statusClasses]">
                <div class="flex items-start gap-3">
                    <CheckCircle2 v-if="data.health.status === 'normal'" class="mt-0.5 h-5 w-5 shrink-0" />
                    <AlertTriangle v-else class="mt-0.5 h-5 w-5 shrink-0" />
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="text-xs font-bold tracking-wider uppercase">
                                Status: {{ data.health.status }}
                            </span>
                            <span class="text-xs opacity-75">• {{ data.router.name }} ({{ data.router.host }})</span>
                        </div>
                        <p class="mt-0.5 text-sm font-medium">{{ data.health.headline }}</p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <select
                        :value="ui.refreshIntervalSeconds"
                        class="rounded-lg border border-current/20 bg-white/80 px-2.5 py-1.5 text-xs font-medium text-slate-800 dark:bg-slate-900/80 dark:text-slate-200"
                        aria-label="Interval pembaruan otomatis"
                        @change="ui.setRefreshInterval(Number($event.target.value))"
                    >
                        <option :value="10">Tiap 10 detik</option>
                        <option :value="15">Tiap 15 detik</option>
                        <option :value="30">Tiap 30 detik</option>
                    </select>
                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-current/20 bg-white/80 px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-white dark:bg-slate-900/80 dark:text-slate-200"
                        @click="ui.autoRefreshEnabled = !ui.autoRefreshEnabled"
                    >
                        <Pause v-if="ui.autoRefreshEnabled" class="h-3.5 w-3.5" />
                        <Play v-else class="h-3.5 w-3.5" />
                        <span>{{ ui.autoRefreshEnabled ? 'Auto' : 'Dijeda' }}</span>
                    </button>
                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-current/20 bg-white/80 px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-white dark:bg-slate-900/80 dark:text-slate-200"
                        @click="fetchMetrics"
                    >
                        <RefreshCw :class="['h-3.5 w-3.5', refreshing && 'animate-spin']" />
                        <span>Segarkan</span>
                    </button>
                </div>
            </div>

            <!-- Simultaneous Multi-MikroTik Overview & Live Realtime Charts Grid -->
            <div v-if="data.is_multi_mode && data.routers_overview?.length > 1" class="space-y-4">
                <div class="flex flex-col justify-between gap-3 lg:flex-row lg:items-center">
                    <div>
                        <h2 class="flex items-center gap-2 text-base font-semibold">
                            <RouterIcon class="h-4 w-4 text-blue-600" />
                            <span>Pantauan &amp; Grafik Realtime Semua MikroTik ({{ data.routers_overview.length }} Router)</span>
                        </h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Grafik traffic seluruh router aktif ditampilkan bersamaan secara realtime. Pilih rentang waktu untuk memperbarui semua grafik sekaligus.
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <div class="inline-flex rounded-lg border border-slate-200 bg-slate-100 p-0.5 dark:border-slate-700 dark:bg-slate-800">
                            <button
                                v-for="r in ranges"
                                :key="r.id"
                                type="button"
                                :class="[
                                    'rounded-md px-2.5 py-1 text-xs font-medium transition-colors',
                                    activeRange === r.id
                                        ? 'bg-white text-blue-700 shadow-2xs dark:bg-slate-700 dark:text-blue-300'
                                        : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white',
                                ]"
                                @click="changeRange(r.id)"
                            >
                                {{ r.label }}
                            </button>
                        </div>

                        <div
                            class="hidden rounded-lg border border-slate-200 bg-slate-100 p-0.5 dark:border-slate-700 dark:bg-slate-800 xl:inline-flex"
                            role="group"
                            aria-label="Mode tampilan grafik multi-router"
                        >
                            <button
                                type="button"
                                :class="[
                                    'inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-medium transition-colors',
                                    multiChartLayout === 'grid'
                                        ? 'bg-white text-blue-700 shadow-2xs dark:bg-slate-700 dark:text-blue-300'
                                        : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white',
                                ]"
                                title="Tampilan sejajar 3 kolom"
                                @click="multiChartLayout = 'grid'"
                            >
                                <LayoutGrid class="h-3.5 w-3.5" />
                                <span>Grid</span>
                            </button>
                            <button
                                type="button"
                                :class="[
                                    'inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-medium transition-colors',
                                    multiChartLayout === 'wide'
                                        ? 'bg-white text-blue-700 shadow-2xs dark:bg-slate-700 dark:text-blue-300'
                                        : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white',
                                ]"
                                title="Tampilan lebar bertumpuk"
                                @click="multiChartLayout = 'wide'"
                            >
                                <Rows3 class="h-3.5 w-3.5" />
                                <span>Lebar</span>
                            </button>
                        </div>
                    </div>
                </div>

                <div
                    :class="[
                        'grid gap-4',
                        multiChartLayout === 'wide' ? 'grid-cols-1' : 'grid-cols-1 xl:grid-cols-3',
                    ]"
                >
                    <div
                        v-for="r in data.routers_overview"
                        :key="r.id"
                        class="flex flex-col justify-between rounded-xl border border-slate-200 bg-white p-4 shadow-2xs transition-colors hover:border-blue-300 dark:border-slate-800 dark:bg-slate-900 dark:hover:border-blue-700"
                    >
                        <div>
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2">
                                        <span class="truncate text-sm font-bold">{{ r.name }}</span>
                                        <span
                                            :class="[
                                                'shrink-0 rounded-full px-2 py-0.5 text-[10px] font-bold uppercase',
                                                r.status !== 'online' || r.health_status === 'kritis'
                                                    ? 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300'
                                                    : r.health_status === 'waspada'
                                                      ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300'
                                                      : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300',
                                            ]"
                                        >
                                            {{ r.status === 'online' ? r.health_status : 'Offline' }}
                                        </span>
                                    </div>
                                    <div class="font-mono text-[11px] text-slate-500 dark:text-slate-400">
                                        {{ r.host }} • {{ r.routeros_version }}
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    class="inline-flex shrink-0 items-center gap-1 rounded-md border border-blue-200 bg-blue-50 px-2 py-1 text-[11px] font-semibold text-blue-700 hover:bg-blue-100 dark:border-blue-800 dark:bg-blue-950/50 dark:text-blue-300 dark:hover:bg-blue-900/60"
                                    @click="focusRouter(r.id)"
                                >
                                    <span>Fokus</span>
                                    <ArrowRight class="h-3 w-3" />
                                </button>
                            </div>

                            <div class="mt-3 grid grid-cols-2 gap-2.5 rounded-lg bg-slate-50 p-2.5 text-xs dark:bg-slate-800/60">
                                <div>
                                    <div class="text-[11px] text-slate-500">Traffic WAN ({{ r.wan_utilization_percent }}%)</div>
                                    <div class="mt-0.5 font-semibold text-blue-600 dark:text-blue-400">↓ {{ r.wan_rx_formatted }}</div>
                                    <div class="text-[11px] text-emerald-600 dark:text-emerald-400">↑ {{ r.wan_tx_formatted }}</div>
                                </div>
                                <div>
                                    <div class="text-[11px] text-slate-500">CPU / RAM &amp; ISP</div>
                                    <div class="mt-0.5 font-semibold">CPU {{ r.cpu_load }}% • RAM {{ r.memory_percent }}%</div>
                                    <div class="text-[11px]">
                                        ISP:
                                        <span
                                            :class="
                                                r.isp_status === 'up'
                                                    ? 'font-semibold text-emerald-600 dark:text-emerald-400'
                                                    : r.isp_status === 'degraded'
                                                      ? 'font-semibold text-amber-600 dark:text-amber-400'
                                                      : 'font-semibold text-rose-600'
                                            "
                                        >
                                            {{ r.isp_status === 'degraded' ? 'FLAPPING' : r.isp_status.toUpperCase() }}
                                        </span>
                                        <span v-if="r.isp_max_loss_percent > 0" class="text-amber-600 dark:text-amber-400">
                                            ({{ r.isp_max_loss_percent }}% loss)
                                        </span>
                                        <span v-else-if="r.isp_latency_ms !== null" class="text-slate-500"> ({{ r.isp_latency_ms }} ms)</span>
                                    </div>
                                </div>
                            </div>

                            <div class="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                                <div
                                    :class="[
                                        'h-full rounded-full transition-all',
                                        r.wan_utilization_percent >= 85 ? 'bg-rose-500' : r.wan_utilization_percent >= 65 ? 'bg-amber-500' : 'bg-blue-600',
                                    ]"
                                    :style="{ width: `${Math.min(100, r.wan_utilization_percent)}%` }"
                                />
                            </div>

                            <!-- Inline Realtime Traffic Chart for this Router -->
                            <div class="mt-3 border-t border-slate-100 pt-3 dark:border-slate-800">
                                <div class="mb-2 flex items-center justify-between gap-2">
                                    <span class="text-[11px] font-semibold text-slate-600 dark:text-slate-300">
                                        Grafik Traffic ({{ r.chart?.unit || 'Mbps' }})
                                    </span>
                                    <select
                                        v-if="r.interfaces?.length"
                                        :value="routerInterfaces[r.id] || r.active_interface"
                                        class="max-w-44 truncate rounded-md border border-slate-200 bg-white px-2 py-1 text-[11px] font-medium text-slate-700 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                                        :aria-label="`Pilih interface grafik ${r.name}`"
                                        @change="changeRouterInterface(r.id, $event.target.value)"
                                    >
                                        <option v-for="iface in r.interfaces" :key="iface.value" :value="iface.value">
                                            {{ iface.label }}
                                        </option>
                                    </select>
                                </div>

                                <TrafficChart
                                    v-if="r.chart?.labels?.length > 0"
                                    :labels="r.chart.labels"
                                    :rx-bps="r.chart.rx_bps"
                                    :tx-bps="r.chart.tx_bps"
                                    :buckets="r.chart.buckets || []"
                                    :unit="r.chart.unit"
                                    :divisor="r.chart.divisor"
                                    :height-class="multiChartLayout === 'wide' ? 'h-64' : 'h-52'"
                                    :compact="multiChartLayout === 'grid'"
                                    @select-point="(point) => openTrafficSpike(r.id, r.name, point)"
                                />
                                <div
                                    v-else
                                    :class="[
                                        'flex items-center justify-center rounded-lg border border-dashed border-slate-200 text-xs text-slate-400 dark:border-slate-800',
                                        multiChartLayout === 'wide' ? 'h-64' : 'h-52',
                                    ]"
                                >
                                    Belum ada data grafik pada rentang ini.
                                </div>
                            </div>
                        </div>

                        <div class="mt-3 flex items-center justify-between border-t border-slate-100 pt-2.5 text-xs dark:border-slate-800">
                            <span class="text-slate-500 dark:text-slate-400">
                                <strong class="text-slate-800 dark:text-slate-200">{{ r.devices_online }}</strong>/{{ r.devices_total }} perangkat online
                            </span>
                            <span class="text-[11px] text-slate-400">
                                Kapasitas {{ r.wan_capacity_mbps }} Mbps
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- KPI Cards (Gabungan + Per Masing-Masing Router) -->
            <div class="space-y-4">
                <div v-if="hasMultiKpi" class="flex flex-col justify-between gap-2 sm:flex-row sm:items-center">
                    <h2 class="text-sm font-semibold text-slate-700 dark:text-slate-200">
                        Ringkasan Metrik ({{ data.routers_overview.length }} Router &amp; Gabungan)
                    </h2>
                    <div
                        class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-white p-1 dark:border-slate-800 dark:bg-slate-900"
                        role="tablist"
                        aria-label="Filter tampilan KPI per router atau gabungan"
                    >
                        <button
                            type="button"
                            role="tab"
                            :aria-selected="kpiScope === 'combined'"
                            :class="[
                                'rounded-md px-2.5 py-1 text-xs font-medium transition-colors',
                                kpiScope === 'combined'
                                    ? 'bg-blue-600 text-white'
                                    : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800',
                            ]"
                            @click="kpiScope = 'combined'"
                        >
                            Gabungan ({{ data.routers_overview.length }})
                        </button>
                        <button
                            v-for="r in data.routers_overview"
                            :key="`kpi-tab-${r.id}`"
                            type="button"
                            role="tab"
                            :aria-selected="kpiScope === String(r.id)"
                            :class="[
                                'rounded-md px-2.5 py-1 text-xs font-medium transition-colors',
                                kpiScope === String(r.id)
                                    ? 'bg-blue-600 text-white'
                                    : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800',
                            ]"
                            @click="kpiScope = String(r.id)"
                        >
                            {{ r.name }}
                        </button>
                        <button
                            type="button"
                            role="tab"
                            :aria-selected="kpiScope === 'all'"
                            :class="[
                                'rounded-md px-2.5 py-1 text-xs font-medium transition-colors',
                                kpiScope === 'all'
                                    ? 'bg-blue-600 text-white'
                                    : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800',
                            ]"
                            @click="kpiScope = 'all'"
                        >
                            Tampil Semua
                        </button>
                    </div>
                </div>

                <div v-for="sec in kpiSections" :key="`kpi-sec-${sec.key}`" class="space-y-2.5">
                    <div v-if="kpiScope === 'all'" class="flex items-center justify-between text-xs">
                        <span class="font-bold text-slate-800 dark:text-slate-100">{{ sec.label }}</span>
                        <span class="font-mono text-[11px] text-slate-500 dark:text-slate-400">{{ sec.subtitle }}</span>
                    </div>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        <!-- Traffic WAN -->
                        <div class="flex flex-col justify-between rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                            <div>
                                <div class="flex items-center justify-between gap-2 text-xs font-medium text-slate-500 dark:text-slate-400">
                                    <span class="flex min-w-0 items-center gap-1">
                                        <span class="truncate">Traffic WAN ({{ sec.wanLabel }})</span>
                                        <InfoTooltip text="Kecepatan lalu lintas internet masuk (Download) dan keluar (Upload) pada port ISP utama." />
                                    </span>
                                    <span
                                        :class="[
                                            'shrink-0 rounded-full px-2 py-0.5 text-[11px] font-semibold',
                                            sec.utilization >= 85
                                                ? 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300'
                                                : sec.utilization >= 65
                                                  ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/50 dark:text-amber-300'
                                                  : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300',
                                        ]"
                                    >
                                        {{ sec.utilization }}%
                                    </span>
                                </div>
                                <div class="mt-3 flex items-baseline gap-4">
                                    <div class="flex items-center gap-1 text-xl font-bold text-blue-600 dark:text-blue-400">
                                        <ArrowDown class="h-4 w-4" />
                                        <span>{{ sec.rxFormatted }}</span>
                                    </div>
                                    <div class="flex items-center gap-1 text-sm font-semibold text-emerald-600 dark:text-emerald-400">
                                        <ArrowUp class="h-3.5 w-3.5" />
                                        <span>{{ sec.txFormatted }}</span>
                                    </div>
                                </div>
                                <div class="mt-3 h-1.5 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                                    <div
                                        :class="[
                                            'h-full rounded-full transition-all',
                                            sec.utilization >= 85 ? 'bg-rose-500' : sec.utilization >= 65 ? 'bg-amber-500' : 'bg-blue-600',
                                        ]"
                                        :style="{ width: `${Math.min(100, sec.utilization)}%` }"
                                    />
                                </div>
                                <p class="mt-1.5 text-[11px] text-slate-500 dark:text-slate-400">Kapasitas paket: {{ sec.wanCapacity }} Mbps</p>
                            </div>

                            <div
                                v-if="sec.isCombined && hasMultiKpi && kpiScope === 'combined'"
                                class="mt-3 space-y-1 border-t border-slate-100 pt-2.5 text-[11px] dark:border-slate-800"
                            >
                                <button
                                    v-for="r in data.routers_overview"
                                    :key="`wan-row-${r.id}`"
                                    type="button"
                                    class="flex w-full items-center justify-between gap-2 rounded px-1 py-0.5 text-left hover:bg-slate-50 dark:hover:bg-slate-800/60"
                                    @click="kpiScope = String(r.id)"
                                >
                                    <span class="truncate font-medium text-slate-600 dark:text-slate-300">{{ r.name }}</span>
                                    <span class="shrink-0 font-mono">
                                        <span class="text-blue-600 dark:text-blue-400">↓{{ r.wan_rx_formatted }}</span>
                                        <span class="mx-1 text-slate-400">/</span>
                                        <span class="text-emerald-600 dark:text-emerald-400">↑{{ r.wan_tx_formatted }}</span>
                                        <span class="ml-1 text-slate-400">({{ r.wan_utilization_percent }}%)</span>
                                    </span>
                                </button>
                            </div>
                        </div>

                        <!-- CPU & RAM Router -->
                        <div class="flex flex-col justify-between rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                            <div>
                                <div class="flex items-center justify-between text-xs font-medium text-slate-500 dark:text-slate-400">
                                    <span class="flex items-center gap-1">
                                        Kesehatan Router
                                        <InfoTooltip text="Beban prosesor (CPU) dan memori MikroTik. Jika CPU > 80%, koneksi bisa melambat meski bandwidth belum penuh." />
                                    </span>
                                    <Cpu class="h-4 w-4 text-slate-400" />
                                </div>
                                <div class="mt-3 flex items-baseline gap-4">
                                    <div>
                                        <span class="text-xl font-bold">{{ sec.cpuLoad }}%</span>
                                        <span class="ml-1 text-xs text-slate-500">CPU</span>
                                    </div>
                                    <div>
                                        <span class="text-lg font-semibold text-slate-700 dark:text-slate-300">{{ sec.memoryPercent }}%</span>
                                        <span class="ml-1 text-xs text-slate-500">RAM</span>
                                    </div>
                                </div>
                                <p class="mt-3 text-xs text-slate-500 dark:text-slate-400">
                                    Uptime: <strong class="text-slate-700 dark:text-slate-200">{{ sec.uptime }}</strong>
                                </p>
                                <p class="text-[11px] text-slate-400">
                                    {{ sec.memoryUsedMb }} / {{ sec.memoryTotalMb }} MB • {{ sec.version }}
                                </p>
                            </div>

                            <div
                                v-if="sec.isCombined && hasMultiKpi && kpiScope === 'combined'"
                                class="mt-3 space-y-1 border-t border-slate-100 pt-2.5 text-[11px] dark:border-slate-800"
                            >
                                <button
                                    v-for="r in data.routers_overview"
                                    :key="`health-row-${r.id}`"
                                    type="button"
                                    class="flex w-full items-center justify-between gap-2 rounded px-1 py-0.5 text-left hover:bg-slate-50 dark:hover:bg-slate-800/60"
                                    @click="kpiScope = String(r.id)"
                                >
                                    <span class="truncate font-medium text-slate-600 dark:text-slate-300">{{ r.name }}</span>
                                    <span class="shrink-0 font-mono text-slate-500 dark:text-slate-400">
                                        CPU <strong class="text-slate-800 dark:text-slate-200">{{ r.cpu_load }}%</strong> • RAM {{ r.memory_percent }}%
                                    </span>
                                </button>
                            </div>
                        </div>

                        <!-- Status Link ISP -->
                        <div class="flex flex-col justify-between rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                            <div>
                                <div class="flex items-center justify-between text-xs font-medium text-slate-500 dark:text-slate-400">
                                    <span class="flex items-center gap-1">
                                        Status Link ISP
                                        <InfoTooltip text="Hasil uji ping berkala dari MikroTik ke server internet. Dianggap putus bila gagal beberapa kali berturut-turut." />
                                    </span>
                                    <Activity class="h-4 w-4 text-slate-400" />
                                </div>
                                <div class="mt-3 flex flex-wrap items-center gap-2.5">
                                    <span
                                        :class="[
                                            'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-bold uppercase',
                                            sec.ispStatus === 'up'
                                                ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300'
                                                : sec.ispStatus === 'degraded'
                                                  ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300'
                                                  : 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300',
                                        ]"
                                    >
                                        <span
                                            :class="[
                                                'h-2 w-2 rounded-full',
                                                sec.ispStatus === 'up' ? 'bg-emerald-500' : sec.ispStatus === 'degraded' ? 'bg-amber-500' : 'bg-rose-500',
                                            ]"
                                        />
                                        {{
                                            sec.ispStatus === 'up'
                                                ? 'Terhubung (UP)'
                                                : sec.ispStatus === 'degraded'
                                                  ? `Tidak Stabil${sec.ispMaxLoss > 0 ? ` (${sec.ispMaxLoss}% Loss)` : ''}`
                                                  : 'Putus (DOWN)'
                                        }}
                                    </span>
                                    <span v-if="sec.ispLatency !== null" class="text-sm font-semibold">
                                        {{ sec.ispLatency }} ms
                                    </span>
                                </div>
                                <div class="mt-3 flex items-center justify-between text-xs text-slate-500 dark:text-slate-400">
                                    <span>{{ sec.ispTargetsCount }} target dipantau</span>
                                    <Link href="/isp" class="font-medium text-blue-600 hover:underline dark:text-blue-400">Riwayat →</Link>
                                </div>
                            </div>

                            <div
                                v-if="sec.isCombined && hasMultiKpi && kpiScope === 'combined'"
                                class="mt-3 space-y-1 border-t border-slate-100 pt-2.5 text-[11px] dark:border-slate-800"
                            >
                                <button
                                    v-for="r in data.routers_overview"
                                    :key="`isp-row-${r.id}`"
                                    type="button"
                                    class="flex w-full items-center justify-between gap-2 rounded px-1 py-0.5 text-left hover:bg-slate-50 dark:hover:bg-slate-800/60"
                                    @click="kpiScope = String(r.id)"
                                >
                                    <span class="truncate font-medium text-slate-600 dark:text-slate-300">{{ r.name }}</span>
                                    <span class="inline-flex shrink-0 items-center gap-1.5 font-mono">
                                        <span
                                            :class="[
                                                'h-1.5 w-1.5 rounded-full',
                                                r.isp_status === 'up' ? 'bg-emerald-500' : r.isp_status === 'degraded' ? 'bg-amber-500' : 'bg-rose-500',
                                            ]"
                                        />
                                        <span
                                            :class="
                                                r.isp_status === 'up'
                                                    ? 'font-semibold text-emerald-600 dark:text-emerald-400'
                                                    : r.isp_status === 'degraded'
                                                      ? 'font-semibold text-amber-600 dark:text-amber-400'
                                                      : 'font-semibold text-rose-600'
                                            "
                                        >
                                            {{ r.isp_status === 'degraded' ? 'FLAPPING' : r.isp_status.toUpperCase() }}
                                        </span>
                                        <span class="text-slate-400">{{ r.isp_latency_ms !== null ? `${r.isp_latency_ms} ms` : '-' }}</span>
                                    </span>
                                </button>
                            </div>
                        </div>

                        <!-- Perangkat Aktif -->
                        <div class="flex flex-col justify-between rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                            <div>
                                <div class="flex items-center justify-between text-xs font-medium text-slate-500 dark:text-slate-400">
                                    <span>Perangkat Terhubung</span>
                                    <Laptop class="h-4 w-4 text-slate-400" />
                                </div>
                                <div class="mt-3 flex items-baseline gap-2">
                                    <span class="text-2xl font-bold">{{ sec.devicesOnline }}</span>
                                    <span class="text-xs text-slate-500">aktif dari {{ sec.devicesTotal }} tercatat</span>
                                </div>
                                <div class="mt-3 flex flex-wrap gap-2 text-[11px]">
                                    <span class="rounded bg-rose-50 px-2 py-0.5 font-medium text-rose-700 dark:bg-rose-950/60 dark:text-rose-300">
                                        {{ sec.devicesBlocked }} diblokir
                                    </span>
                                    <Link
                                        v-if="sec.dnsBypass24h > 0"
                                        href="/bandwidth?tab=bypass"
                                        class="inline-flex items-center gap-1 rounded bg-amber-50 px-2 py-0.5 font-medium text-amber-800 hover:underline dark:bg-amber-950/60 dark:text-amber-300"
                                    >
                                        <ShieldAlert class="h-3 w-3" />
                                        {{ sec.dnsBypass24h }} bypass DNS
                                    </Link>
                                </div>
                            </div>

                            <div
                                v-if="sec.isCombined && hasMultiKpi && kpiScope === 'combined'"
                                class="mt-3 space-y-1 border-t border-slate-100 pt-2.5 text-[11px] dark:border-slate-800"
                            >
                                <button
                                    v-for="r in data.routers_overview"
                                    :key="`dev-row-${r.id}`"
                                    type="button"
                                    class="flex w-full items-center justify-between gap-2 rounded px-1 py-0.5 text-left hover:bg-slate-50 dark:hover:bg-slate-800/60"
                                    @click="kpiScope = String(r.id)"
                                >
                                    <span class="truncate font-medium text-slate-600 dark:text-slate-300">{{ r.name }}</span>
                                    <span class="shrink-0 font-mono text-slate-500 dark:text-slate-400">
                                        <strong class="text-slate-800 dark:text-slate-200">{{ r.devices_online }}</strong>/{{ r.devices_total }}
                                        <span v-if="r.devices_blocked > 0" class="ml-1 text-rose-500">• {{ r.devices_blocked }} blk</span>
                                    </span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Grafik Traffic Interface (Single-Router Focus Mode, FR-05) -->
            <div v-if="!data.is_multi_mode || (data.routers_overview?.length || 0) <= 1" class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <div class="mb-4 flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                    <div>
                        <h2 class="text-base font-semibold">Grafik Traffic Interface</h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Satuan otomatis ({{ data.chart.unit }}). Klik titik grafik untuk lihat penyebab lonjakan atau filter ke <code class="text-[11px]">/bandwidth</code>.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <select
                            :value="activeInterface"
                            class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium dark:border-slate-700 dark:bg-slate-800"
                            aria-label="Pilih interface router"
                            @change="changeInterface"
                        >
                            <option v-for="iface in data.interfaces" :key="iface.value" :value="iface.value">{{ iface.label }}</option>
                        </select>
                        <div class="inline-flex rounded-lg border border-slate-200 bg-slate-100 p-0.5 dark:border-slate-700 dark:bg-slate-800">
                            <button
                                v-for="r in ranges"
                                :key="r.id"
                                type="button"
                                :class="[
                                    'rounded-md px-2.5 py-1 text-xs font-medium transition-colors',
                                    activeRange === r.id
                                        ? 'bg-white text-blue-700 shadow-2xs dark:bg-slate-700 dark:text-blue-300'
                                        : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white',
                                ]"
                                @click="changeRange(r.id)"
                            >
                                {{ r.label }}
                            </button>
                        </div>
                    </div>
                </div>

                <TrafficChart
                    :labels="data.chart.labels"
                    :rx-bps="data.chart.rx_bps"
                    :tx-bps="data.chart.tx_bps"
                    :buckets="data.chart.buckets || []"
                    :unit="data.chart.unit"
                    :divisor="data.chart.divisor"
                    @select-point="(point) => openTrafficSpike(data.router?.id, data.router?.name, point)"
                />
            </div>

            <!-- Bottom Grid: 5 Top User + Recent Alerts -->
            <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
                <!-- 5 Top User (FR-04, FR-07) -->
                <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900 xl:col-span-2">
                    <div class="mb-4 flex items-center justify-between">
                        <div>
                            <h2 class="text-base font-semibold">5 Top User Pemakai Bandwidth Saat Ini</h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400">
                                Identifikasi cepat perangkat penyedot bandwidth dan ambil tindakan langsung.
                            </p>
                        </div>
                        <Link href="/bandwidth" class="text-xs font-semibold text-blue-600 hover:underline dark:text-blue-400">
                            Lihat semua →
                        </Link>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="border-b border-slate-200 text-xs text-slate-500 uppercase dark:border-slate-800 dark:text-slate-400">
                                <tr>
                                    <SortableTh column="name" :sorter="topUsersSort" class="pb-2.5 pr-3">Perangkat</SortableTh>
                                    <SortableTh column="download_bps" :sorter="topUsersSort" class="pb-2.5 pr-3">Download</SortableTh>
                                    <SortableTh column="upload_bps" :sorter="topUsersSort" class="pb-2.5 pr-3">Upload</SortableTh>
                                    <SortableTh column="percent" :sorter="topUsersSort" class="pb-2.5 pr-3">Porsi</SortableTh>
                                    <th class="pb-2.5 text-right">Aksi Cepat</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                <tr v-for="u in sortedTopUsers" :key="u.id" class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                    <td class="py-3 pr-3">
                                        <div class="flex flex-wrap items-center gap-1.5 font-medium">
                                            <span>{{ u.name }}</span>
                                            <span
                                                v-if="data.is_multi_mode && u.router_name"
                                                class="rounded bg-blue-50 px-1.5 py-0.5 text-[10px] font-semibold text-blue-700 dark:bg-blue-950/60 dark:text-blue-300"
                                            >
                                                {{ u.router_name }}
                                            </span>
                                        </div>
                                        <div class="flex items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400">
                                            <span>{{ u.ip_address }}</span>
                                            <span v-if="u.bandwidth_limit_down" class="rounded bg-amber-100 px-1.5 text-[10px] font-semibold text-amber-800 dark:bg-amber-900/50 dark:text-amber-300">
                                                Limit {{ u.bandwidth_limit_up }}/{{ u.bandwidth_limit_down }}
                                            </span>
                                            <span v-if="u.dns_bypass_suspected" class="rounded bg-rose-100 px-1.5 text-[10px] font-semibold text-rose-700 dark:bg-rose-900/50 dark:text-rose-300">
                                                Bypass DNS
                                            </span>
                                        </div>
                                    </td>
                                    <td class="py-3 pr-3 font-semibold text-blue-600 dark:text-blue-400">{{ u.download_formatted }}</td>
                                    <td class="py-3 pr-3 text-emerald-600 dark:text-emerald-400">{{ u.upload_formatted }}</td>
                                    <td class="py-3 pr-3">
                                        <div class="flex items-center gap-2">
                                            <div class="h-1.5 w-16 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-700">
                                                <div class="h-full rounded-full bg-blue-600" :style="{ width: `${Math.min(100, u.percent)}%` }" />
                                            </div>
                                            <span class="text-xs font-medium">{{ u.percent }}%</span>
                                        </div>
                                    </td>
                                    <td class="py-3 text-right">
                                        <div class="inline-flex items-center gap-1">
                                            <Link
                                                :href="`/activities/device/${u.id}`"
                                                class="rounded-md border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
                                                title="Lihat website yang diakses"
                                            >
                                                <Eye class="h-3.5 w-3.5" />
                                            </Link>
                                            <button
                                                v-if="isAdmin && !u.is_protected"
                                                type="button"
                                                class="rounded-md border border-indigo-200 bg-indigo-50 p-1.5 text-indigo-700 hover:bg-indigo-100 dark:border-indigo-800 dark:bg-indigo-950/50 dark:text-indigo-300"
                                                title="Atur profil akses (Pola A / Pola B)"
                                                @click="openControl('profile', u)"
                                            >
                                                <SlidersHorizontal class="h-3.5 w-3.5" />
                                            </button>
                                            <button
                                                v-if="isAdmin && !u.is_protected"
                                                type="button"
                                                class="rounded-md border border-amber-200 bg-amber-50 p-1.5 text-amber-700 hover:bg-amber-100 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-300"
                                                title="Atur batas bandwidth"
                                                @click="openControl('limit', u)"
                                            >
                                                <Gauge class="h-3.5 w-3.5" />
                                            </button>
                                            <button
                                                v-if="!u.is_protected && !u.is_blocked"
                                                type="button"
                                                class="rounded-md border border-rose-200 bg-rose-50 p-1.5 text-rose-700 hover:bg-rose-100 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-300"
                                                title="Blokir perangkat"
                                                @click="openControl('block', u)"
                                            >
                                                <Ban class="h-3.5 w-3.5" />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="data.top_users.length === 0">
                                    <td colspan="5" class="py-6 text-center text-xs text-slate-500">Belum ada aktivitas perangkat aktif.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Alert Terbaru -->
                <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                    <div class="mb-4 flex items-center justify-between">
                        <h2 class="text-base font-semibold">Peringatan Terbaru</h2>
                        <Link href="/alerts" class="text-xs font-semibold text-blue-600 hover:underline dark:text-blue-400">
                            Kelola →
                        </Link>
                    </div>
                    <div class="space-y-3">
                        <div
                            v-for="alert in data.recent_alerts"
                            :key="alert.id"
                            class="rounded-lg border border-slate-100 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-800/50"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span
                                    :class="[
                                        'rounded px-1.5 py-0.5 text-[10px] font-bold uppercase',
                                        alert.event_type === 'resolved'
                                            ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300'
                                            : alert.severity === 'critical'
                                              ? 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300'
                                              : 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300',
                                    ]"
                                >
                                    {{ alert.event_type === 'resolved' ? 'Pulih' : alert.severity }}
                                </span>
                                <span class="text-[11px] text-slate-400">{{ alert.time }}</span>
                            </div>
                            <div class="mt-1 flex flex-wrap items-center gap-1.5 text-sm font-semibold">
                                <span>{{ alert.title }}</span>
                                <span
                                    v-if="data.is_multi_mode && alert.router_name"
                                    class="rounded bg-slate-200 px-1.5 py-0.5 text-[10px] font-medium text-slate-700 dark:bg-slate-700 dark:text-slate-200"
                                >
                                    {{ alert.router_name }}
                                </span>
                            </div>
                            <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-400">{{ alert.message }}</p>
                        </div>
                        <p v-if="data.recent_alerts.length === 0" class="py-6 text-center text-xs text-slate-500">
                            Belum ada peringatan tercatat.
                        </p>
                    </div>
                </div>
            </div>
        </div>

        <TrafficSpikeModal
            :open="spikeModalOpen"
            :loading="spikeModalLoading"
            :error="spikeModalError"
            :router-id="spikeRouterId"
            :router-name="spikeRouterName"
            :point-info="spikePointInfo"
            :payload="spikePayload"
            :is-admin="isAdmin"
            @close="spikeModalOpen = false"
            @control="handleSpikeControl"
        />

        <DeviceControlModals
            :mode="modalMode"
            :device="modalDevice"
            :is-admin="isAdmin"
            :technician-max-block-minutes="data?.router?.technician_max_block_minutes || 60"
            @close="modalMode = null"
        />
    </AppLayout>
</template>
