<script setup>
import { computed, ref, watch } from "vue";
import { Head, Link, router, useForm, usePage } from "@inertiajs/vue3";
import AppLayout from "@/Layouts/AppLayout.vue";
import BarChart from "@/Components/BarChart.vue";
import DeviceControlModals from "@/Components/DeviceControlModals.vue";
import InfoTooltip from "@/Components/InfoTooltip.vue";
import SortableTh from "@/Components/SortableTh.vue";
import { useTableSort } from "@/composables/useTableSort";
import {
    Ban,
    CalendarClock,
    ChevronRight,
    Eye,
    Gauge,
    Globe,
    Info,
    Plus,
    RotateCcw,
    ShieldAlert,
    Trash2,
} from "lucide-vue-next";

const props = defineProps({
    range: { type: String, default: "live" },
    limit: { type: Number, default: 10 },
    activeRouterId: { type: Number, default: null },
    activeRouterName: { type: String, default: null },
    customWindow: { type: Object, default: null },
    topUsers: { type: Array, default: () => [] },
    topDomains: { type: Array, default: () => [] },
    categoryUsage: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    dnsBypassEvents: { type: Array, default: () => [] },
    technicianMaxBlockMinutes: { type: Number, default: 60 },
});

const page = usePage();
const isAdmin = computed(() => Boolean(page.props.auth?.user?.is_admin));
const isMultiRouter = computed(() => Boolean(page.props.routerContext?.is_all));

const initialTab =
    new URLSearchParams(window.location.search).get("tab") || "top-users";
const activeTab = ref(initialTab);
const selectedCategoryId = ref(props.categoryUsage[0]?.id ?? null);
const modalMode = ref(null);
const modalDevice = ref(null);
const filterStart = ref(props.customWindow?.start_input || "");
const filterEnd = ref(props.customWindow?.end_input || "");

watch(
    () => props.customWindow,
    (win) => {
        filterStart.value = win?.start_input || "";
        filterEnd.value = win?.end_input || "";
    },
);

watch(
    () => props.categoryUsage,
    (list) => {
        if (!list.some((c) => c.id === selectedCategoryId.value)) {
            selectedCategoryId.value = list[0]?.id ?? null;
        }
    },
);

const selectedCategory = computed(
    () =>
        props.categoryUsage.find((c) => c.id === selectedCategoryId.value) ||
        null,
);

const topUsersSort = useTableSort(() => props.topUsers, {
    columns: {
        name: { type: "string" },
        download_value: { type: "number", defaultDirection: "desc" },
        upload_value: { type: "number", defaultDirection: "desc" },
        total_value: { type: "number", defaultDirection: "desc" },
        percent: { type: "number", defaultDirection: "desc" },
    },
});
const sortedTopUsers = topUsersSort.sortedRows;

const catDevicesSort = useTableSort(
    () => selectedCategory.value?.devices ?? [],
    {
        columns: {
            name: { type: "string" },
            domains: { getter: (d) => d.domains?.[0] || "", type: "string" },
            download_bytes: { type: "number", defaultDirection: "desc" },
            total_bytes: { type: "number", defaultDirection: "desc" },
            last_seen_at: { type: "date", defaultDirection: "desc" },
        },
    },
);
const sortedCategoryDevices = catDevicesSort.sortedRows;

const bypassSort = useTableSort(() => props.dnsBypassEvents, {
    columns: {
        device_name: { type: "string" },
        bypass_label: { type: "string" },
        target_info: { type: "auto" },
        hit_count: { type: "number", defaultDirection: "desc" },
        last_detected_at: { type: "date", defaultDirection: "desc" },
    },
});
const sortedBypassEvents = bypassSort.sortedRows;

const categoryForm = useForm({
    name: "",
    color: "#3b82f6",
    domain_patterns: "",
    firewall_rule_comment: "",
});

const ranges = [
    { id: "live", label: "Live" },
    { id: "1h", label: "1 Jam" },
    { id: "24h", label: "24 Jam" },
    { id: "7d", label: "7 Hari" },
    { id: "30d", label: "30 Hari" },
];

function changeQuery(newRange, newLimit, preserveCustom = false) {
    const query = {
        limit: newLimit,
        tab: activeTab.value,
    };

    if (props.activeRouterId) {
        query.router_id = props.activeRouterId;
    }

    if (
        preserveCustom &&
        props.customWindow?.start &&
        props.customWindow?.end
    ) {
        query.start = props.customWindow.start;
        query.end = props.customWindow.end;
    } else {
        query.range = newRange;
    }

    router.get("/bandwidth", query, { preserveState: true, replace: true });
}

function applyCustomWindow() {
    if (!filterStart.value) return;

    const query = {
        start: filterStart.value,
        end: filterEnd.value || filterStart.value,
        limit: props.limit,
        tab: activeTab.value,
    };
    if (props.activeRouterId) {
        query.router_id = props.activeRouterId;
    }

    router.get("/bandwidth", query, { preserveState: true, replace: true });
}

const categoryChartDatasets = computed(() => [
    {
        label: "Pemakaian (MB)",
        data: props.categoryUsage.map((c) =>
            Number((c.total_bytes / 1048576).toFixed(1)),
        ),
        backgroundColor: props.categoryUsage.map((c) => c.color),
        borderWidth: 0,
    },
]);

function submitNewCategory() {
    categoryForm.post("/categories", {
        preserveScroll: true,
        onSuccess: () => categoryForm.reset(),
    });
}

function saveCategoryPatterns(cat, patternsText) {
    router.patch(
        `/categories/${cat.id}`,
        {
            name: cat.name,
            color: cat.color,
            domain_patterns: patternsText,
            firewall_rule_comment: cat.firewall_rule_comment || "",
            is_active: cat.is_active,
        },
        { preserveScroll: true },
    );
}

function deleteCategory(cat) {
    if (!confirm(`Hapus kategori "${cat.name}"?`)) return;
    router.delete(`/categories/${cat.id}`, { preserveScroll: true });
}
</script>

<template>
    <Head title="Analisis Bandwidth" />
    <AppLayout>
        <template #header>
            <h1 class="text-lg font-bold tracking-tight">
                Analisis Pemakaian Bandwidth
            </h1>
        </template>

        <div class="space-y-5">
            <!-- Tabs + Range Selector -->
            <div
                class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center"
            >
                <div
                    class="inline-flex rounded-xl border border-slate-200 bg-white p-1 dark:border-slate-800 dark:bg-slate-900"
                >
                    <button
                        type="button"
                        :class="[
                            'rounded-lg px-3.5 py-1.5 text-sm font-medium transition-colors',
                            activeTab === 'top-users'
                                ? 'bg-blue-600 text-white'
                                : 'text-slate-600 hover:text-slate-900 dark:text-slate-300',
                        ]"
                        @click="activeTab = 'top-users'"
                    >
                        Top User
                    </button>
                    <button
                        type="button"
                        :class="[
                            'rounded-lg px-3.5 py-1.5 text-sm font-medium transition-colors',
                            activeTab === 'categories'
                                ? 'bg-blue-600 text-white'
                                : 'text-slate-600 hover:text-slate-900 dark:text-slate-300',
                        ]"
                        @click="activeTab = 'categories'"
                    >
                        Kategori Layanan
                    </button>
                    <button
                        type="button"
                        :class="[
                            'flex items-center gap-1.5 rounded-lg px-3.5 py-1.5 text-sm font-medium transition-colors',
                            activeTab === 'bypass'
                                ? 'bg-blue-600 text-white'
                                : 'text-slate-600 hover:text-slate-900 dark:text-slate-300',
                        ]"
                        @click="activeTab = 'bypass'"
                    >
                        <span>Deteksi Bypass DNS</span>
                        <span
                            v-if="dnsBypassEvents.length > 0"
                            class="rounded-full bg-amber-100 px-1.5 text-xs font-bold text-amber-800 dark:bg-amber-900/60 dark:text-amber-300"
                        >
                            {{ dnsBypassEvents.length }}
                        </span>
                    </button>
                </div>

                <div
                    v-if="activeTab !== 'bypass'"
                    class="flex flex-wrap items-center gap-2"
                >
                    <div
                        class="inline-flex rounded-lg border border-slate-200 bg-white p-0.5 dark:border-slate-800 dark:bg-slate-900"
                    >
                        <button
                            v-for="r in ranges"
                            :key="r.id"
                            type="button"
                            :class="[
                                'rounded-md px-2.5 py-1 text-xs font-medium',
                                range === r.id
                                    ? 'bg-blue-600 text-white'
                                    : 'text-slate-600 dark:text-slate-300',
                            ]"
                            @click="changeQuery(r.id, limit)"
                        >
                            {{ r.label }}
                        </button>
                    </div>
                    <select
                        v-if="activeTab === 'top-users'"
                        :value="limit"
                        class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs dark:border-slate-700 dark:bg-slate-800"
                        @change="
                            changeQuery(
                                range === 'custom' ? '24h' : range,
                                Number($event.target.value),
                                Boolean(customWindow),
                            )
                        "
                    >
                        <option :value="10">Top 10</option>
                        <option :value="25">Top 25</option>
                        <option :value="50">Top 50</option>
                    </select>
                </div>
            </div>

            <!-- Custom Time Window Filter Bar -->
            <div
                v-if="activeTab !== 'bypass'"
                class="flex flex-col justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3 lg:flex-row lg:items-center dark:border-slate-800 dark:bg-slate-900"
            >
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <CalendarClock
                        class="h-4 w-4 text-blue-600 dark:text-blue-400"
                    />
                    <template v-if="customWindow">
                        <span
                            class="font-semibold text-blue-700 dark:text-blue-300"
                        >
                            Filter Rentang Jam Aktif: {{ customWindow.label }}
                        </span>
                        <span
                            v-if="activeRouterName"
                            class="rounded bg-blue-50 px-2 py-0.5 font-semibold text-blue-700 dark:bg-blue-950/60 dark:text-blue-300"
                        >
                            {{ activeRouterName }}
                        </span>
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-md border border-slate-300 px-2 py-1 text-[11px] font-medium text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
                            @click="changeQuery('24h', limit, false)"
                        >
                            <RotateCcw class="h-3 w-3" />
                            <span>Reset ke 24 Jam</span>
                        </button>
                    </template>
                    <span v-else class="text-slate-500 dark:text-slate-400">
                        Atau pilih rentang jam spesifik untuk menyelidiki
                        lonjakan trafik:
                    </span>
                </div>

                <form
                    class="flex flex-wrap items-center gap-2"
                    @submit.prevent="applyCustomWindow"
                >
                    <input
                        v-model="filterStart"
                        type="datetime-local"
                        aria-label="Waktu mulai"
                        class="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-xs dark:border-slate-700 dark:bg-slate-800"
                    />
                    <span class="text-xs text-slate-400">s/d</span>
                    <input
                        v-model="filterEnd"
                        type="datetime-local"
                        aria-label="Waktu selesai"
                        class="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-xs dark:border-slate-700 dark:bg-slate-800"
                    />
                    <button
                        type="submit"
                        :disabled="!filterStart"
                        class="rounded-lg bg-blue-600 px-3 py-1 text-xs font-semibold text-white hover:bg-blue-700 disabled:opacity-50"
                    >
                        Terapkan
                    </button>
                </form>
            </div>

            <!-- TAB 1: TOP USER (FR-07) -->
            <div v-if="activeTab === 'top-users'" class="space-y-5">
                <div
                    class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900"
                >
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead
                                class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400"
                            >
                                <tr>
                                    <th class="px-4 py-3">#</th>
                                    <SortableTh
                                        column="name"
                                        :sorter="topUsersSort"
                                        class="px-4 py-3"
                                        >Perangkat / User</SortableTh
                                    >
                                    <SortableTh
                                        column="download_value"
                                        :sorter="topUsersSort"
                                        class="px-4 py-3"
                                        >Download</SortableTh
                                    >
                                    <SortableTh
                                        column="upload_value"
                                        :sorter="topUsersSort"
                                        class="px-4 py-3"
                                        >Upload</SortableTh
                                    >
                                    <SortableTh
                                        column="total_value"
                                        :sorter="topUsersSort"
                                        class="px-4 py-3"
                                        >Total</SortableTh
                                    >
                                    <SortableTh
                                        column="percent"
                                        :sorter="topUsersSort"
                                        class="px-4 py-3"
                                        >Porsi</SortableTh
                                    >
                                    <th class="px-4 py-3 text-right">
                                        Aksi Cepat
                                    </th>
                                </tr>
                            </thead>
                            <tbody
                                class="divide-y divide-slate-100 dark:divide-slate-800"
                            >
                                <tr
                                    v-for="(u, idx) in sortedTopUsers"
                                    :key="u.device_id"
                                    class="hover:bg-slate-50 dark:hover:bg-slate-800/40"
                                >
                                    <td
                                        class="px-4 py-3 font-semibold text-slate-400"
                                    >
                                        {{ idx + 1 }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <div
                                            class="flex flex-wrap items-center gap-1.5 font-semibold"
                                        >
                                            <span>{{ u.name }}</span>
                                            <span
                                                v-if="
                                                    isMultiRouter &&
                                                    u.router_name
                                                "
                                                class="rounded bg-blue-50 px-1.5 py-0.5 text-[10px] font-semibold text-blue-700 dark:bg-blue-950/60 dark:text-blue-300"
                                            >
                                                {{ u.router_name }}
                                            </span>
                                        </div>
                                        <div class="text-xs text-slate-500">
                                            {{ u.ip_address }}
                                        </div>
                                    </td>
                                    <td
                                        class="px-4 py-3 font-medium text-blue-600 dark:text-blue-400"
                                    >
                                        {{ u.download_formatted }}
                                    </td>
                                    <td
                                        class="px-4 py-3 text-emerald-600 dark:text-emerald-400"
                                    >
                                        {{ u.upload_formatted }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="font-bold">
                                            {{ u.total_formatted }}
                                        </div>
                                        <div
                                            v-if="u.peak_formatted"
                                            class="text-[11px] text-slate-400"
                                        >
                                            Peak {{ u.peak_formatted }}
                                        </div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-2">
                                            <div
                                                class="h-1.5 w-20 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-700"
                                            >
                                                <div
                                                    class="h-full rounded-full bg-blue-600"
                                                    :style="{
                                                        width: `${Math.min(100, u.percent)}%`,
                                                    }"
                                                />
                                            </div>
                                            <span class="text-xs font-medium"
                                                >{{ u.percent }}%</span
                                            >
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <div
                                            class="inline-flex items-center gap-1"
                                        >
                                            <Link
                                                :href="`/activities/device/${u.device_id}`"
                                                class="rounded-md border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300"
                                                title="Lihat website diakses"
                                            >
                                                <Eye class="h-3.5 w-3.5" />
                                            </Link>
                                            <button
                                                v-if="
                                                    isAdmin && !u.is_protected
                                                "
                                                type="button"
                                                class="rounded-md border border-amber-200 bg-amber-50 p-1.5 text-amber-700 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-300"
                                                title="Limit bandwidth"
                                                @click="
                                                    modalMode = 'limit';
                                                    modalDevice = {
                                                        ...u,
                                                        id: u.device_id,
                                                    };
                                                "
                                            >
                                                <Gauge class="h-3.5 w-3.5" />
                                            </button>
                                            <button
                                                v-if="
                                                    !u.is_protected &&
                                                    !u.is_blocked
                                                "
                                                type="button"
                                                class="rounded-md border border-rose-200 bg-rose-50 p-1.5 text-rose-700 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-300"
                                                title="Blokir perangkat"
                                                @click="
                                                    modalMode = 'block';
                                                    modalDevice = {
                                                        ...u,
                                                        id: u.device_id,
                                                    };
                                                "
                                            >
                                                <Ban class="h-3.5 w-3.5" />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="topUsers.length === 0">
                                    <td
                                        colspan="7"
                                        class="px-4 py-8 text-center text-sm text-slate-500"
                                    >
                                        Belum ada data pemakaian pada rentang
                                        ini.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Domain Terpantau pada Rentang Jam Kustom -->
                <div
                    v-if="customWindow"
                    class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900"
                >
                    <div
                        class="flex items-center justify-between border-b border-slate-200 px-4 py-3 dark:border-slate-800"
                    >
                        <div class="flex items-center gap-2">
                            <Globe
                                class="h-4 w-4 text-blue-600 dark:text-blue-400"
                            />
                            <h2 class="text-sm font-semibold">
                                Domain & Aktivitas Terpantau ({{
                                    customWindow.label
                                }})
                            </h2>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead
                                class="border-b border-slate-200 bg-slate-50 text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400"
                            >
                                <tr>
                                    <th class="px-4 py-2.5">Domain</th>
                                    <th class="px-4 py-2.5">Perangkat</th>
                                    <th class="px-4 py-2.5">Kategori</th>
                                    <th class="px-4 py-2.5">Download</th>
                                    <th class="px-4 py-2.5">Upload</th>
                                    <th class="px-4 py-2.5">Total</th>
                                    <th class="px-4 py-2.5">Aktif</th>
                                </tr>
                            </thead>
                            <tbody
                                class="divide-y divide-slate-100 dark:divide-slate-800"
                            >
                                <tr
                                    v-for="d in topDomains"
                                    :key="d.id"
                                    class="hover:bg-slate-50 dark:hover:bg-slate-800/40"
                                >
                                    <td
                                        class="px-4 py-2.5 font-semibold text-slate-900 dark:text-white"
                                    >
                                        <Link
                                            :href="`/activities/device/${d.device_id}`"
                                            class="hover:text-blue-600 hover:underline dark:hover:text-blue-400"
                                        >
                                            {{ d.domain }}
                                        </Link>
                                    </td>
                                    <td class="px-4 py-2.5">
                                        <div class="font-medium">
                                            {{ d.device_name }}
                                        </div>
                                        <div class="text-[11px] text-slate-400">
                                            {{ d.ip_address }}
                                        </div>
                                    </td>
                                    <td class="px-4 py-2.5">
                                        <span
                                            class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300"
                                        >
                                            <span
                                                class="h-2 w-2 rounded-full"
                                                :style="{
                                                    backgroundColor:
                                                        d.category_color,
                                                }"
                                            />
                                            {{ d.category_name }}
                                        </span>
                                    </td>
                                    <td
                                        class="px-4 py-2.5 font-medium text-blue-600 dark:text-blue-400"
                                    >
                                        {{ d.download_formatted }}
                                    </td>
                                    <td
                                        class="px-4 py-2.5 text-emerald-600 dark:text-emerald-400"
                                    >
                                        {{ d.upload_formatted }}
                                    </td>
                                    <td class="px-4 py-2.5 font-bold">
                                        {{ d.total_formatted }}
                                    </td>
                                    <td class="px-4 py-2.5 text-slate-500">
                                        {{ d.time_window }}
                                    </td>
                                </tr>
                                <tr v-if="topDomains.length === 0">
                                    <td
                                        colspan="7"
                                        class="px-4 py-6 text-center text-slate-500"
                                    >
                                        Tidak ada aktivitas domain tercatat pada
                                        rentang waktu ini.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- TAB 2: KATEGORI LAYANAN (FR-08) -->
            <div v-if="activeTab === 'categories'" class="space-y-5">
                <div
                    class="flex items-start gap-2.5 rounded-xl border border-amber-200 bg-amber-50 p-3.5 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200"
                >
                    <Info class="mt-0.5 h-4 w-4 shrink-0" />
                    <span>
                        <strong>Catatan Perkiraan:</strong> Klasifikasi
                        pemakaian per kategori (Game Online, Sosmed, Download
                        Besar, dll.) bersifat
                        <strong>perkiraan</strong> berdasarkan DNS cache router,
                        ukuran/durasi koneksi, serta counter firewall MikroTik.
                    </span>
                </div>

                <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
                    <div
                        class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
                    >
                        <h2 class="mb-3 text-base font-semibold">
                            Distribusi Kategori (Perkiraan)
                        </h2>
                        <BarChart
                            v-if="categoryUsage.length > 0"
                            type="doughnut"
                            :labels="categoryUsage.map((c) => c.name)"
                            :datasets="categoryChartDatasets"
                            unit="MB"
                        />
                        <p
                            v-else
                            class="py-12 text-center text-sm text-slate-500"
                        >
                            Belum ada sampel kategori pada rentang ini.
                        </p>
                    </div>

                    <div
                        class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
                    >
                        <div class="mb-3 flex items-center justify-between">
                            <h2 class="text-base font-semibold">
                                Rincian Pemakaian per Kategori
                            </h2>
                            <span class="text-xs text-slate-400"
                                >Klik kategori untuk lihat daftar IP</span
                            >
                        </div>
                        <div class="space-y-2">
                            <button
                                v-for="c in categoryUsage"
                                :key="c.id"
                                type="button"
                                :class="[
                                    'w-full rounded-lg border p-2.5 text-left transition-colors',
                                    selectedCategoryId === c.id
                                        ? 'border-blue-500 bg-blue-50/70 dark:border-blue-500 dark:bg-blue-950/40'
                                        : 'border-transparent hover:bg-slate-50 dark:hover:bg-slate-800/50',
                                ]"
                                @click="selectedCategoryId = c.id"
                            >
                                <div
                                    class="flex items-center justify-between text-sm"
                                >
                                    <span
                                        class="flex items-center gap-2 font-medium"
                                    >
                                        <span
                                            class="h-3 w-3 shrink-0 rounded-full"
                                            :style="{
                                                backgroundColor: c.color,
                                            }"
                                        />
                                        <span>{{ c.name }}</span>
                                        <span
                                            class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-normal text-slate-600 dark:bg-slate-800 dark:text-slate-300"
                                        >
                                            {{ c.device_count }} IP
                                        </span>
                                    </span>
                                    <span
                                        class="flex items-center gap-1 font-semibold"
                                    >
                                        <span
                                            >{{ c.total_formatted }} ({{
                                                c.percent
                                            }}%)</span
                                        >
                                        <ChevronRight
                                            class="h-4 w-4 text-slate-400"
                                        />
                                    </span>
                                </div>
                                <div
                                    class="mt-1.5 h-2 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800"
                                >
                                    <div
                                        class="h-full rounded-full"
                                        :style="{
                                            width: `${c.percent}%`,
                                            backgroundColor: c.color,
                                        }"
                                    />
                                </div>
                            </button>
                            <p
                                v-if="categoryUsage.length === 0"
                                class="py-8 text-center text-sm text-slate-500"
                            >
                                Belum ada sampel kategori pada rentang ini.
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Per-Category IP / Device Drill-Down Table (FR-08) -->
                <div
                    v-if="selectedCategory"
                    class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900"
                >
                    <div
                        class="flex flex-col justify-between gap-3 border-b border-slate-200 px-5 py-4 dark:border-slate-800 md:flex-row md:items-center"
                    >
                        <div>
                            <h2
                                class="flex items-center gap-2 text-base font-semibold"
                            >
                                <span
                                    class="h-3 w-3 rounded-full"
                                    :style="{
                                        backgroundColor: selectedCategory.color,
                                    }"
                                />
                                <span
                                    >Daftar IP / Perangkat Pengakses:
                                    {{ selectedCategory.name }}</span
                                >
                            </h2>
                            <p
                                class="mt-0.5 text-xs text-slate-500 dark:text-slate-400"
                            >
                                Total kategori
                                {{ selectedCategory.total_formatted }} •
                                {{ selectedCategory.device_count }} perangkat
                                terdeteksi pada rentang ini.
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="c in categoryUsage"
                                :key="c.id"
                                type="button"
                                :class="[
                                    'inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-medium transition-colors',
                                    selectedCategoryId === c.id
                                        ? 'border-blue-600 bg-blue-600 text-white'
                                        : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-300',
                                ]"
                                @click="selectedCategoryId = c.id"
                            >
                                <span
                                    class="h-2 w-2 rounded-full"
                                    :style="{
                                        backgroundColor:
                                            selectedCategoryId === c.id
                                                ? '#fff'
                                                : c.color,
                                    }"
                                />
                                {{ c.name }} ({{ c.device_count }})
                            </button>
                        </div>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead
                                class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400"
                            >
                                <tr>
                                    <SortableTh
                                        column="name"
                                        :sorter="catDevicesSort"
                                        class="px-4 py-3"
                                        >Perangkat &amp; IP</SortableTh
                                    >
                                    <SortableTh
                                        column="domains"
                                        :sorter="catDevicesSort"
                                        class="px-4 py-3"
                                        >Domain Diakses</SortableTh
                                    >
                                    <SortableTh
                                        column="download_bytes"
                                        :sorter="catDevicesSort"
                                        class="px-4 py-3"
                                        >Download / Upload</SortableTh
                                    >
                                    <SortableTh
                                        column="total_bytes"
                                        :sorter="catDevicesSort"
                                        class="px-4 py-3"
                                        >Total &amp; Porsi</SortableTh
                                    >
                                    <SortableTh
                                        column="last_seen_at"
                                        :sorter="catDevicesSort"
                                        class="px-4 py-3"
                                        >Terakhir Akses</SortableTh
                                    >
                                    <th class="px-4 py-3 text-right">
                                        Aksi Cepat
                                    </th>
                                </tr>
                            </thead>
                            <tbody
                                class="divide-y divide-slate-100 dark:divide-slate-800"
                            >
                                <tr
                                    v-for="dev in sortedCategoryDevices"
                                    :key="dev.device_id"
                                    class="hover:bg-slate-50 dark:hover:bg-slate-800/40"
                                >
                                    <td class="px-4 py-3">
                                        <div
                                            class="flex flex-wrap items-center gap-1.5 font-semibold"
                                        >
                                            <span>{{ dev.name }}</span>
                                            <span
                                                v-if="
                                                    isMultiRouter &&
                                                    dev.router_name
                                                "
                                                class="rounded bg-blue-50 px-1.5 py-0.5 text-[10px] font-semibold text-blue-700 dark:bg-blue-950/60 dark:text-blue-300"
                                            >
                                                {{ dev.router_name }}
                                            </span>
                                            <span
                                                :class="[
                                                    'h-2 w-2 rounded-full',
                                                    dev.is_online
                                                        ? 'bg-emerald-500'
                                                        : 'bg-slate-300 dark:bg-slate-600',
                                                ]"
                                                :title="
                                                    dev.is_online
                                                        ? 'Online'
                                                        : 'Offline'
                                                "
                                            />
                                        </div>
                                        <div
                                            class="font-mono text-xs text-slate-500"
                                        >
                                            {{ dev.ip_address }}
                                        </div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div
                                            v-if="dev.domains.length > 0"
                                            class="flex flex-wrap gap-1"
                                        >
                                            <span
                                                v-for="dom in dev.domains"
                                                :key="dom"
                                                class="rounded bg-slate-100 px-2 py-0.5 font-mono text-[11px] text-slate-700 dark:bg-slate-800 dark:text-slate-300"
                                            >
                                                {{ dom }}
                                            </span>
                                            <span
                                                v-if="
                                                    dev.more_domains_count > 0
                                                "
                                                class="text-[11px] text-slate-400"
                                            >
                                                +{{
                                                    dev.more_domains_count
                                                }}
                                                lainnya
                                            </span>
                                        </div>
                                        <span
                                            v-else
                                            class="text-xs text-slate-400 italic"
                                            >Berdasarkan ukuran/counter
                                            koneksi</span
                                        >
                                    </td>
                                    <td class="px-4 py-3 text-xs">
                                        <div
                                            class="font-medium text-blue-600 dark:text-blue-400"
                                        >
                                            ↓ {{ dev.download_formatted }}
                                        </div>
                                        <div
                                            class="text-emerald-600 dark:text-emerald-400"
                                        >
                                            ↑ {{ dev.upload_formatted }}
                                        </div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="text-sm font-bold">
                                            {{ dev.total_formatted }}
                                        </div>
                                        <div class="text-xs text-slate-500">
                                            {{ dev.percent }}% dari
                                            {{ selectedCategory.name }}
                                        </div>
                                    </td>
                                    <td
                                        class="px-4 py-3 text-xs text-slate-500"
                                    >
                                        {{ dev.last_seen_at }}
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <div
                                            class="inline-flex items-center gap-1"
                                        >
                                            <Link
                                                :href="`/activities/device/${dev.device_id}?category_id=${selectedCategory.id}`"
                                                class="rounded-md border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300"
                                                title="Detail aktivitas kategori ini"
                                            >
                                                <Eye class="h-3.5 w-3.5" />
                                            </Link>
                                            <button
                                                v-if="
                                                    isAdmin && !dev.is_protected
                                                "
                                                type="button"
                                                class="rounded-md border border-amber-200 bg-amber-50 p-1.5 text-amber-700 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-300"
                                                title="Limit perangkat ini"
                                                @click="
                                                    modalMode = 'limit';
                                                    modalDevice = {
                                                        ...dev,
                                                        id: dev.device_id,
                                                    };
                                                "
                                            >
                                                <Gauge class="h-3.5 w-3.5" />
                                            </button>
                                            <button
                                                v-if="
                                                    !dev.is_protected &&
                                                    !dev.is_blocked
                                                "
                                                type="button"
                                                class="rounded-md border border-rose-200 bg-rose-50 p-1.5 text-rose-700 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-300"
                                                title="Blokir perangkat ini"
                                                @click="
                                                    modalMode = 'block';
                                                    modalDevice = {
                                                        ...dev,
                                                        id: dev.device_id,
                                                    };
                                                "
                                            >
                                                <Ban class="h-3.5 w-3.5" />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <tr
                                    v-if="selectedCategory.devices.length === 0"
                                >
                                    <td
                                        colspan="6"
                                        class="px-4 py-6 text-center text-xs text-slate-500"
                                    >
                                        Belum ada rincian per IP untuk kategori
                                        ini (data berasal dari counter firewall
                                        agregat atau DNS cache router belum
                                        aktif).
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Admin Panel: Kelola Aturan Domain Kategori -->
                <div
                    v-if="isAdmin"
                    class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
                >
                    <h2 class="text-base font-semibold">
                        Kelola Pemetaan Domain &amp; Kategori Layanan (Admin)
                    </h2>
                    <p class="mb-4 text-xs text-slate-500 dark:text-slate-400">
                        Gunakan wildcard seperti <code>*.tiktok.com</code>,
                        pisahkan dengan koma atau baris baru.
                    </p>

                    <div class="space-y-3">
                        <div
                            v-for="cat in categories"
                            :key="cat.id"
                            class="flex flex-col gap-2 rounded-lg border border-slate-200 p-3 dark:border-slate-700 md:flex-row md:items-center"
                        >
                            <div class="flex w-44 shrink-0 items-center gap-2">
                                <span
                                    class="h-3 w-3 rounded-full"
                                    :style="{ backgroundColor: cat.color }"
                                />
                                <span class="text-sm font-semibold">{{
                                    cat.name
                                }}</span>
                            </div>
                            <input
                                :value="(cat.domain_patterns || []).join(', ')"
                                type="text"
                                class="flex-1 rounded-lg border border-slate-300 bg-white px-3 py-1.5 font-mono text-xs dark:border-slate-700 dark:bg-slate-800"
                                @blur="
                                    saveCategoryPatterns(
                                        cat,
                                        $event.target.value,
                                    )
                                "
                            />
                            <button
                                v-if="!cat.is_system"
                                type="button"
                                class="rounded-lg p-2 text-slate-400 hover:bg-rose-50 hover:text-rose-600 dark:hover:bg-rose-950/50"
                                title="Hapus kategori"
                                @click="deleteCategory(cat)"
                            >
                                <Trash2 class="h-4 w-4" />
                            </button>
                        </div>
                    </div>

                    <form
                        class="mt-5 grid grid-cols-1 gap-3 border-t border-slate-200 pt-4 dark:border-slate-800 md:grid-cols-12"
                        @submit.prevent="submitNewCategory"
                    >
                        <input
                            v-model="categoryForm.name"
                            type="text"
                            placeholder="Nama kategori baru..."
                            class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800 md:col-span-3"
                            required
                        />
                        <input
                            v-model="categoryForm.domain_patterns"
                            type="text"
                            placeholder="Pola domain: *.contoh.com, *.app.id"
                            class="rounded-lg border border-slate-300 bg-white px-3 py-2 font-mono text-xs dark:border-slate-700 dark:bg-slate-800 md:col-span-6"
                        />
                        <input
                            v-model="categoryForm.color"
                            type="color"
                            class="h-10 w-full cursor-pointer rounded-lg border border-slate-300 p-1 dark:border-slate-700 md:col-span-1"
                        />
                        <button
                            type="submit"
                            :disabled="categoryForm.processing"
                            class="inline-flex items-center justify-center gap-1 rounded-lg bg-blue-600 px-3 py-2 text-sm font-semibold text-white hover:bg-blue-700 md:col-span-2"
                        >
                            <Plus class="h-4 w-4" /> Tambah
                        </button>
                    </form>
                </div>
            </div>

            <!-- TAB 3: DETEKSI BYPASS DNS (FR-10) -->
            <div v-if="activeTab === 'bypass'" class="space-y-4">
                <div
                    class="flex items-start gap-2.5 rounded-xl border border-blue-200 bg-blue-50 p-3.5 text-xs text-blue-900 dark:border-blue-800 dark:bg-blue-950/40 dark:text-blue-200"
                >
                    <ShieldAlert class="mt-0.5 h-4 w-4 shrink-0" />
                    <span>
                        Daftar perangkat yang terdeteksi mencoba melewati DNS
                        router (DNS publik port 53, DoT port 853, atau DoH).
                        <strong
                            >Hanya bersifat informasi untuk tim IT (tidak
                            diblokir otomatis)</strong
                        >
                        agar celah pemantauan bisa ditinjau secara manual.
                        <InfoTooltip
                            text="DNS-over-HTTPS (DoH) dan DNS-over-TLS (DoT) mengenkripsi permintaan DNS sehingga domain yang diakses perangkat tidak tercatat di DNS cache MikroTik."
                        />
                    </span>
                </div>

                <div
                    class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900"
                >
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead
                                class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400"
                            >
                                <tr>
                                    <SortableTh
                                        column="device_name"
                                        :sorter="bypassSort"
                                        class="px-4 py-3"
                                        >Perangkat</SortableTh
                                    >
                                    <SortableTh
                                        column="bypass_label"
                                        :sorter="bypassSort"
                                        class="px-4 py-3"
                                        >Jenis Bypass</SortableTh
                                    >
                                    <SortableTh
                                        column="target_info"
                                        :sorter="bypassSort"
                                        class="px-4 py-3"
                                        >Target</SortableTh
                                    >
                                    <SortableTh
                                        column="hit_count"
                                        :sorter="bypassSort"
                                        class="px-4 py-3"
                                        >Jumlah Hit</SortableTh
                                    >
                                    <SortableTh
                                        column="last_detected_at"
                                        :sorter="bypassSort"
                                        class="px-4 py-3"
                                        >Terakhir Terdeteksi</SortableTh
                                    >
                                </tr>
                            </thead>
                            <tbody
                                class="divide-y divide-slate-100 dark:divide-slate-800"
                            >
                                <tr v-for="e in sortedBypassEvents" :key="e.id">
                                    <td class="px-4 py-3">
                                        <div class="font-semibold">
                                            {{ e.device_name }}
                                        </div>
                                        <div
                                            class="font-mono text-xs text-slate-500"
                                        >
                                            {{ e.source_ip }}
                                        </div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800 dark:bg-amber-900/50 dark:text-amber-300"
                                        >
                                            {{ e.bypass_label }}
                                        </span>
                                    </td>
                                    <td
                                        class="px-4 py-3 font-mono text-xs text-slate-600 dark:text-slate-300"
                                    >
                                        {{ e.target_info }}
                                    </td>
                                    <td class="px-4 py-3 font-semibold">
                                        {{ e.hit_count }}x
                                    </td>
                                    <td
                                        class="px-4 py-3 text-xs text-slate-500"
                                    >
                                        {{ e.last_detected_at }}
                                    </td>
                                </tr>
                                <tr v-if="dnsBypassEvents.length === 0">
                                    <td
                                        colspan="5"
                                        class="px-4 py-8 text-center text-sm text-slate-500"
                                    >
                                        Tidak ada perangkat yang terdeteksi
                                        menghindari DNS router.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <DeviceControlModals
            :mode="modalMode"
            :device="modalDevice"
            :is-admin="isAdmin"
            :technician-max-block-minutes="technicianMaxBlockMinutes"
            @close="modalMode = null"
        />
    </AppLayout>
</template>
