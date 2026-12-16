<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import DeviceControlModals from '@/Components/DeviceControlModals.vue';
import TopUsersTab from '@/Components/Bandwidth/TopUsersTab.vue';
import CategoryUsageTab from '@/Components/Bandwidth/CategoryUsageTab.vue';
import DnsBypassTab from '@/Components/Bandwidth/DnsBypassTab.vue';
import { CalendarClock, RotateCcw } from 'lucide-vue-next';

const props = defineProps({
    range: { type: String, default: 'live' },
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

function tabFromUrl(url) {
    const query = String(url || '').split('?')[1] || '';
    const tab = new URLSearchParams(query).get('tab');
    return ['top-users', 'categories', 'bypass'].includes(tab) ? tab : 'top-users';
}

const activeTab = ref(tabFromUrl(page.url));
const modalMode = ref(null);
const modalDevice = ref(null);
const filterStart = ref(props.customWindow?.start_input || '');
const filterEnd = ref(props.customWindow?.end_input || '');

watch(
    () => page.url,
    (url) => {
        const query = String(url || '').split('?')[1] || '';
        if (new URLSearchParams(query).has('tab')) {
            activeTab.value = tabFromUrl(url);
        }
    }
);

watch(
    () => props.customWindow,
    (win) => {
        filterStart.value = win?.start_input || '';
        filterEnd.value = win?.end_input || '';
    }
);

const ranges = [
    { id: 'live', label: 'Live' },
    { id: '1h', label: '1 Jam' },
    { id: '24h', label: '24 Jam' },
    { id: '7d', label: '7 Hari' },
    { id: '30d', label: '30 Hari' },
];

function changeQuery(newRange, newLimit, preserveCustom = false) {
    const query = { limit: newLimit, tab: activeTab.value };

    if (props.activeRouterId) {
        query.router_id = props.activeRouterId;
    }

    if (preserveCustom && props.customWindow?.start && props.customWindow?.end) {
        query.start = props.customWindow.start;
        query.end = props.customWindow.end;
    } else {
        query.range = newRange;
    }

    router.get('/bandwidth', query, { preserveState: true, replace: true });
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

    router.get('/bandwidth', query, { preserveState: true, replace: true });
}

function openControl(mode, device) {
    modalMode.value = mode;
    modalDevice.value = device;
}
</script>

<template>
    <Head title="Analisis Bandwidth" />
    <AppLayout>
        <template #header>
            <h1 class="text-lg font-bold tracking-tight">Analisis Pemakaian Bandwidth</h1>
        </template>

        <div class="space-y-5">
            <!-- Tabs + Range Selector -->
            <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                <div class="inline-flex rounded-xl border border-slate-200 bg-white p-1 dark:border-slate-800 dark:bg-slate-900">
                    <button
                        type="button"
                        :class="[
                            'rounded-lg px-3.5 py-1.5 text-sm font-medium transition-colors',
                            activeTab === 'top-users' ? 'bg-blue-600 text-white' : 'text-slate-600 hover:text-slate-900 dark:text-slate-300',
                        ]"
                        @click="activeTab = 'top-users'"
                    >
                        Top User
                    </button>
                    <button
                        type="button"
                        :class="[
                            'rounded-lg px-3.5 py-1.5 text-sm font-medium transition-colors',
                            activeTab === 'categories' ? 'bg-blue-600 text-white' : 'text-slate-600 hover:text-slate-900 dark:text-slate-300',
                        ]"
                        @click="activeTab = 'categories'"
                    >
                        Kategori Layanan
                    </button>
                    <button
                        type="button"
                        :class="[
                            'flex items-center gap-1.5 rounded-lg px-3.5 py-1.5 text-sm font-medium transition-colors',
                            activeTab === 'bypass' ? 'bg-blue-600 text-white' : 'text-slate-600 hover:text-slate-900 dark:text-slate-300',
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

                <div v-if="activeTab !== 'bypass'" class="flex flex-wrap items-center gap-2">
                    <div class="inline-flex rounded-lg border border-slate-200 bg-white p-0.5 dark:border-slate-800 dark:bg-slate-900">
                        <button
                            v-for="r in ranges"
                            :key="r.id"
                            type="button"
                            :class="[
                                'rounded-md px-2.5 py-1 text-xs font-medium',
                                range === r.id ? 'bg-blue-600 text-white' : 'text-slate-600 dark:text-slate-300',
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
                        @change="changeQuery(range === 'custom' ? '24h' : range, Number($event.target.value), Boolean(customWindow))"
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
                    <CalendarClock class="h-4 w-4 text-blue-600 dark:text-blue-400" />
                    <template v-if="customWindow">
                        <span class="font-semibold text-blue-700 dark:text-blue-300">Filter Rentang Jam Aktif: {{ customWindow.label }}</span>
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
                    <span v-else class="text-slate-500 dark:text-slate-400">Atau pilih rentang jam spesifik untuk menyelidiki lonjakan trafik:</span>
                </div>

                <form class="flex flex-wrap items-center gap-2" @submit.prevent="applyCustomWindow">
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

            <TopUsersTab
                v-if="activeTab === 'top-users'"
                :top-users="topUsers"
                :top-domains="topDomains"
                :custom-window="customWindow"
                :is-admin="isAdmin"
                :is-multi-router="isMultiRouter"
                @control="openControl"
            />

            <CategoryUsageTab
                v-if="activeTab === 'categories'"
                :category-usage="categoryUsage"
                :categories="categories"
                :is-admin="isAdmin"
                :is-multi-router="isMultiRouter"
                @control="openControl"
            />

            <DnsBypassTab v-if="activeTab === 'bypass'" :dns-bypass-events="dnsBypassEvents" />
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
