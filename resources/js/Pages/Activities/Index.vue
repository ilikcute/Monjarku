<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import DeviceControlModals from '@/Components/DeviceControlModals.vue';
import InfoTooltip from '@/Components/InfoTooltip.vue';
import Pagination from '@/Components/Pagination.vue';
import SortableTh from '@/Components/SortableTh.vue';
import { useTableSort } from '@/composables/useTableSort';
import { Ban, Gauge, Globe, Info, Search, ShieldAlert } from 'lucide-vue-next';

const props = defineProps({
    activities: { type: Object, required: true },
    devices: { type: Array, default: () => [] },
    selectedDevice: { type: Object, default: null },
    categories: { type: Array, default: () => [] },
    filters: { type: Object, required: true },
    technicianMaxBlockMinutes: { type: Number, default: 60 },
});

const page = usePage();
const isAdmin = computed(() => Boolean(page.props.auth?.user?.is_admin));
const isMultiRouter = computed(() => Boolean(page.props.routerContext?.is_all));

const range = ref(props.filters.range || '24h');
const domain = ref(props.filters.domain || '');
const categoryId = ref(props.filters.category_id || '');

const modalMode = ref(null);
const modalDevice = ref(null);

const activitiesSort = useTableSort(() => props.activities.data, {
    columns: {
        device_name: { type: 'string' },
        domain: { type: 'string' },
        category_name: { type: 'string' },
        total_bytes: { type: 'number', defaultDirection: 'desc' },
        started_at_ts: { type: 'number', defaultDirection: 'desc' },
        status: {
            getter: (a) => (a.status === 'active' ? 1 : 0),
            type: 'number',
            defaultDirection: 'desc',
        },
    },
});
const sortedActivities = activitiesSort.sortedRows;

function basePath() {
    return props.selectedDevice ? `/activities/device/${props.selectedDevice.id}` : '/activities';
}

function applyFilters() {
    router.get(
        basePath(),
        {
            range: range.value,
            domain: domain.value,
            category_id: categoryId.value || undefined,
        },
        { preserveState: true, replace: true }
    );
}

function switchDevice(e) {
    const id = e.target.value;
    router.get(id ? `/activities/device/${id}` : '/activities', { range: range.value });
}
</script>

<template>
    <Head title="Aktivitas Pengguna" />
    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2">
                <h1 class="text-lg font-bold tracking-tight">
                    Aktivitas Website &amp; Layanan Pengguna
                </h1>
                <span v-if="selectedDevice" class="rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-semibold text-blue-700 dark:bg-blue-900/50 dark:text-blue-300">
                    {{ selectedDevice.name }} ({{ selectedDevice.ip_address }})
                </span>
            </div>
        </template>

        <div class="space-y-4">
            <!-- Privacy & Technical Transparency Banner (FR-09) -->
            <div class="flex items-start gap-2.5 rounded-xl border border-slate-200 bg-white p-3.5 text-xs text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
                <Info class="mt-0.5 h-4 w-4 shrink-0 text-blue-500" />
                <span>
                    Hanya <strong>nama domain</strong> yang dicatat (bukan URL lengkap atau isi komunikasi HTTPS). Domain CDN ditandai sebagai <em>Perkiraan CDN</em>. Pembukaan detail aktivitas per perangkat otomatis dicatat di <strong>Audit Log</strong>.
                </span>
            </div>

            <!-- Selected Device Bypass DNS Warning -->
            <div
                v-if="selectedDevice?.dns_bypass_suspected"
                class="flex items-start gap-2.5 rounded-xl border border-amber-300 bg-amber-50 p-3.5 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-200"
            >
                <ShieldAlert class="mt-0.5 h-4 w-4 shrink-0" />
                <span>
                    Perangkat ini terdeteksi menggunakan DNS di luar router (DoH/DoT/DNS Publik). Sebagian lalu lintas ditampilkan sebagai <strong>"domain tidak terpantau"</strong>.
                </span>
            </div>

            <!-- Filters -->
            <form
                class="grid grid-cols-1 gap-3 rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900 md:grid-cols-12"
                @submit.prevent="applyFilters"
            >
                <select
                    :value="selectedDevice?.id || ''"
                    class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800 md:col-span-3"
                    aria-label="Filter perangkat"
                    @change="switchDevice"
                >
                    <option value="">Semua Perangkat</option>
                    <option v-for="d in devices" :key="d.id" :value="d.id">{{ d.label }}</option>
                </select>

                <div class="relative md:col-span-3">
                    <Search class="pointer-events-none absolute top-2.5 left-3 h-4 w-4 text-slate-400" />
                    <input
                        v-model="domain"
                        type="text"
                        placeholder="Cari domain (misal tiktok.com)..."
                        class="w-full rounded-lg border border-slate-300 bg-white py-2 pr-3 pl-9 text-sm dark:border-slate-700 dark:bg-slate-800"
                    />
                </div>

                <select
                    v-model="range"
                    class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800 md:col-span-2"
                    @change="applyFilters"
                >
                    <option value="live">Aktif Saat Ini</option>
                    <option value="1h">1 Jam Terakhir</option>
                    <option value="24h">24 Jam Terakhir</option>
                    <option value="7d">7 Hari Terakhir</option>
                    <option value="30d">30 Hari Terakhir</option>
                </select>

                <select
                    v-model="categoryId"
                    class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800 md:col-span-2"
                    @change="applyFilters"
                >
                    <option value="">Semua Kategori</option>
                    <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>

                <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 md:col-span-2">
                    Terapkan
                </button>
            </form>

            <!-- Activities Table -->
            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400">
                            <tr>
                                <SortableTh column="device_name" :sorter="activitiesSort" class="px-4 py-3">Perangkat</SortableTh>
                                <SortableTh column="domain" :sorter="activitiesSort" class="px-4 py-3">Domain / Layanan</SortableTh>
                                <SortableTh column="category_name" :sorter="activitiesSort" class="px-4 py-3">Kategori</SortableTh>
                                <SortableTh column="total_bytes" :sorter="activitiesSort" class="px-4 py-3">Bandwidth (↓ / ↑ / Total)</SortableTh>
                                <SortableTh column="started_at_ts" :sorter="activitiesSort" class="px-4 py-3">Mulai Sejak &amp; Durasi</SortableTh>
                                <SortableTh column="status" :sorter="activitiesSort" class="px-4 py-3">Status</SortableTh>
                                <th class="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="a in sortedActivities" :key="a.id" class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <Link :href="`/activities/device/${a.device_id}`" class="font-semibold text-blue-600 hover:underline dark:text-blue-400">
                                            {{ a.device_name }}
                                        </Link>
                                        <span
                                            v-if="isMultiRouter && a.router_name"
                                            class="rounded bg-blue-50 px-1.5 py-0.5 text-[10px] font-semibold text-blue-700 dark:bg-blue-950/60 dark:text-blue-300"
                                        >
                                            {{ a.router_name }}
                                        </span>
                                    </div>
                                    <div class="font-mono text-xs text-slate-400">{{ a.device_ip }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex items-center gap-1.5 font-mono text-xs font-semibold">
                                        <Globe class="h-3.5 w-3.5 shrink-0 text-slate-400" />
                                        <span :class="a.is_dns_unmonitored && 'text-amber-700 italic dark:text-amber-300'">{{ a.domain }}</span>
                                    </div>
                                    <div v-if="a.sample_targets" class="mt-0.5 font-mono text-[11px] text-slate-500 dark:text-slate-400">
                                        IP Tujuan: {{ a.sample_targets }}
                                    </div>
                                    <div class="mt-0.5 flex flex-wrap gap-1">
                                        <span
                                            v-if="a.is_cdn_estimate"
                                            class="inline-flex items-center gap-1 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-medium text-slate-600 dark:bg-slate-800 dark:text-slate-300"
                                        >
                                            Perkiraan CDN
                                            <InfoTooltip text="Domain milik jaringan CDN (Content Delivery Network) bisa melayani lebih dari satu aplikasi atau situs." />
                                        </span>
                                        <span
                                            v-if="a.is_dns_unmonitored"
                                            class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800 dark:bg-amber-900/50 dark:text-amber-300"
                                        >
                                            Domain tidak terpantau (Bypass DNS)
                                        </span>
                                    </div>
                                </td>
                                <td class="px-4 py-3">
                                    <span class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 px-2.5 py-0.5 text-xs font-medium dark:border-slate-700">
                                        <span class="h-2 w-2 rounded-full" :style="{ backgroundColor: a.category_color }" />
                                        {{ a.category_name }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-xs">
                                    <div class="font-bold text-slate-800 dark:text-slate-200">{{ a.total_formatted }}</div>
                                    <div class="text-slate-500">↓ {{ a.download_formatted }} • ↑ {{ a.upload_formatted }}</div>
                                    <div v-if="a.status === 'active'" class="font-semibold text-blue-600 dark:text-blue-400">{{ a.rate_formatted }}</div>
                                </td>
                                <td class="px-4 py-3 text-xs">
                                    <div class="font-medium">{{ a.started_at }}</div>
                                    <div class="text-slate-500">Durasi: <strong>{{ a.duration_formatted }}</strong></div>
                                </td>
                                <td class="px-4 py-3">
                                    <span
                                        :class="[
                                            'inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold',
                                            a.status === 'active'
                                                ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300'
                                                : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
                                        ]"
                                    >
                                        {{ a.status === 'active' ? 'Aktif' : 'Selesai' }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-right">
                                    <div class="inline-flex items-center gap-1">
                                        <button
                                            v-if="isAdmin && !a.device_protected"
                                            type="button"
                                            class="rounded-md border border-amber-200 bg-amber-50 p-1.5 text-amber-700 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-300"
                                            title="Limit perangkat ini"
                                            @click="
                                                modalMode = 'limit';
                                                modalDevice = { id: a.device_id, name: a.device_name, ip_address: a.device_ip, is_protected: a.device_protected };
                                            "
                                        >
                                            <Gauge class="h-3.5 w-3.5" />
                                        </button>
                                        <button
                                            v-if="!a.device_protected && !a.device_blocked"
                                            type="button"
                                            class="rounded-md border border-rose-200 bg-rose-50 p-1.5 text-rose-700 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-300"
                                            title="Blokir perangkat ini"
                                            @click="
                                                modalMode = 'block';
                                                modalDevice = { id: a.device_id, name: a.device_name, ip_address: a.device_ip, is_protected: a.device_protected };
                                            "
                                        >
                                            <Ban class="h-3.5 w-3.5" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="activities.data.length === 0">
                                <td colspan="7" class="px-4 py-8 text-center text-sm text-slate-500">Belum ada aktivitas domain pada filter ini.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <Pagination :links="activities.links" />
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
