<script setup>
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Activity, ArrowRight, Ban, Clock, ExternalLink, Eye, Gauge, Globe, Layers, SlidersHorizontal, X } from 'lucide-vue-next';

const props = defineProps({
    open: { type: Boolean, default: false },
    loading: { type: Boolean, default: false },
    error: { type: String, default: null },
    routerId: { type: Number, default: null },
    routerName: { type: String, default: '' },
    pointInfo: { type: Object, default: null },
    payload: { type: Object, default: null },
    isAdmin: { type: Boolean, default: false },
});

const emit = defineEmits(['close', 'control']);

function onKeydown(e) {
    if (e.key === 'Escape' && props.open) {
        emit('close');
    }
}

onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));

const bandwidthUrl = computed(() => {
    const start = props.payload?.window?.start || props.pointInfo?.bucket?.start;
    const end = props.payload?.window?.end || props.pointInfo?.bucket?.end;
    if (!start || !end) return '/bandwidth';

    const params = new URLSearchParams({ start, end });
    if (props.routerId) {
        params.set('router_id', String(props.routerId));
    }

    return `/bandwidth?${params.toString()}`;
});

const categoriesBandwidthUrl = computed(() => `${bandwidthUrl.value}&tab=categories`);

function formatPointRate(bps) {
    const val = Number(bps || 0);
    if (val >= 1_000_000_000) return `${(val / 1_000_000_000).toFixed(2)} Gbps`;
    if (val >= 1_000_000) return `${(val / 1_000_000).toFixed(2)} Mbps`;
    if (val >= 1_000) return `${(val / 1_000).toFixed(1)} Kbps`;

    return `${val} bps`;
}
</script>

<template>
    <div
        v-if="open"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4 backdrop-blur-xs"
        role="dialog"
        aria-modal="true"
        @click.self="emit('close')"
    >
        <div class="flex max-h-[90vh] w-full max-w-4xl flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl dark:border-slate-700 dark:bg-slate-900">
            <!-- Header -->
            <div class="flex items-start justify-between gap-3 border-b border-slate-200 px-5 py-4 dark:border-slate-800">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <Activity class="h-5 w-5 text-blue-600 dark:text-blue-400" />
                        <h3 class="text-base font-bold text-slate-900 dark:text-white">
                            Detail Pemakaian Grafik
                        </h3>
                        <span
                            v-if="payload?.router?.name || routerName"
                            class="rounded-md bg-blue-50 px-2 py-0.5 text-xs font-semibold text-blue-700 dark:bg-blue-950/60 dark:text-blue-300"
                        >
                            {{ payload?.router?.name || routerName }}
                        </span>
                    </div>
                    <div class="mt-1 flex flex-wrap items-center gap-3 text-xs text-slate-500 dark:text-slate-400">
                        <span class="inline-flex items-center gap-1 font-medium text-slate-700 dark:text-slate-200">
                            <Clock class="h-3.5 w-3.5 text-slate-400" />
                            {{ payload?.window?.label || pointInfo?.bucket?.range_label || pointInfo?.label }}
                        </span>
                        <span v-if="pointInfo">
                            Download: <strong class="text-blue-600 dark:text-blue-400">{{ formatPointRate(pointInfo.rxBps) }}</strong>
                            • Upload: <strong class="text-emerald-600 dark:text-emerald-400">{{ formatPointRate(pointInfo.txBps) }}</strong>
                        </span>
                    </div>
                </div>
                <button
                    type="button"
                    class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-slate-800"
                    aria-label="Tutup detail grafik"
                    @click="emit('close')"
                >
                    <X class="h-4 w-4" />
                </button>
            </div>

            <!-- Body -->
            <div class="flex-1 space-y-5 overflow-y-auto p-5">
                <div v-if="loading" class="flex items-center justify-center py-12 text-sm text-slate-500 dark:text-slate-400">
                    Memuat rincian perangkat dan domain pada rentang waktu ini...
                </div>

                <div
                    v-else-if="error"
                    class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-300"
                >
                    {{ error }}
                </div>

                <template v-else-if="payload">
                    <!-- Ringkasan Kategori Layanan -->
                    <div>
                        <div class="mb-2 flex items-center gap-1.5 text-xs font-semibold tracking-wide text-slate-500 uppercase dark:text-slate-400">
                            <Layers class="h-3.5 w-3.5" />
                            <span>Kategori Layanan di Jam Ini</span>
                        </div>
                        <div v-if="payload.categories?.length" class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-4">
                            <div
                                v-for="cat in payload.categories"
                                :key="cat.id"
                                class="rounded-xl border border-slate-200 bg-slate-50 p-3 dark:border-slate-800 dark:bg-slate-800/40"
                            >
                                <div class="flex items-center justify-between gap-2">
                                    <span class="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-800 dark:text-slate-200">
                                        <span class="h-2.5 w-2.5 shrink-0 rounded-full" :style="{ backgroundColor: cat.color }" />
                                        {{ cat.name }}
                                    </span>
                                    <span class="text-[11px] font-bold text-slate-500 dark:text-slate-400">{{ cat.percent }}%</span>
                                </div>
                                <div class="mt-1 text-sm font-bold text-slate-900 dark:text-white">{{ cat.total_formatted }}</div>
                                <div class="text-[11px] text-slate-500 dark:text-slate-400">{{ cat.device_count }} perangkat</div>
                            </div>
                        </div>
                        <p v-else class="rounded-lg border border-dashed border-slate-200 px-3 py-2.5 text-xs text-slate-500 dark:border-slate-800">
                            Tidak ada sampel kategori layanan pada rentang waktu ini.
                        </p>
                    </div>

                    <!-- Top Perangkat Penyumbang Trafik -->
                    <div>
                        <div class="mb-2 flex items-center justify-between">
                            <span class="text-xs font-semibold tracking-wide text-slate-500 uppercase dark:text-slate-400">
                                Perangkat Penyumbang Trafik Tertinggi
                            </span>
                            <span class="text-[11px] text-slate-400">Berdasarkan total data delta di jendela waktu ini</span>
                        </div>
                        <div class="overflow-x-auto rounded-xl border border-slate-200 dark:border-slate-800">
                            <table class="w-full text-left text-xs">
                                <thead class="border-b border-slate-200 bg-slate-50 text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/60 dark:text-slate-400">
                                    <tr>
                                        <th class="px-3 py-2.5">#</th>
                                        <th class="px-3 py-2.5">Perangkat</th>
                                        <th class="px-3 py-2.5">Download</th>
                                        <th class="px-3 py-2.5">Upload</th>
                                        <th class="px-3 py-2.5">Total (Peak)</th>
                                        <th class="px-3 py-2.5">Porsi</th>
                                        <th class="px-3 py-2.5 text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                    <tr v-for="(u, idx) in payload.top_users" :key="u.device_id" class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                        <td class="px-3 py-2.5 font-semibold text-slate-400">{{ idx + 1 }}</td>
                                        <td class="px-3 py-2.5">
                                            <div class="font-semibold text-slate-900 dark:text-white">{{ u.name }}</div>
                                            <div class="text-[11px] text-slate-500">{{ u.ip_address }}</div>
                                        </td>
                                        <td class="px-3 py-2.5 font-semibold text-blue-600 dark:text-blue-400">{{ u.download_formatted }}</td>
                                        <td class="px-3 py-2.5 text-emerald-600 dark:text-emerald-400">{{ u.upload_formatted }}</td>
                                        <td class="px-3 py-2.5">
                                            <div class="font-bold text-slate-900 dark:text-white">{{ u.total_formatted }}</div>
                                            <div class="text-[10px] text-slate-400">Peak {{ u.peak_formatted }}</div>
                                        </td>
                                        <td class="px-3 py-2.5">
                                            <div class="flex items-center gap-1.5">
                                                <div class="h-1.5 w-14 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-700">
                                                    <div class="h-full rounded-full bg-blue-600" :style="{ width: `${Math.min(100, u.percent)}%` }" />
                                                </div>
                                                <span class="font-medium">{{ u.percent }}%</span>
                                            </div>
                                        </td>
                                        <td class="px-3 py-2.5 text-right">
                                            <div class="inline-flex items-center gap-1">
                                                <Link
                                                    :href="`/activities/device/${u.device_id}`"
                                                    class="rounded border border-slate-200 p-1 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300"
                                                    title="Lihat aktivitas domain perangkat"
                                                >
                                                    <Eye class="h-3.5 w-3.5" />
                                                </Link>
                                                <button
                                                    v-if="isAdmin && !u.is_protected"
                                                    type="button"
                                                    class="rounded border border-indigo-200 bg-indigo-50 p-1 text-indigo-700 hover:bg-indigo-100 dark:border-indigo-800 dark:bg-indigo-950/50 dark:text-indigo-300"
                                                    title="Atur profil akses (Pola A / Pola B)"
                                                    @click="emit('control', 'profile', { ...u, id: u.device_id })"
                                                >
                                                    <SlidersHorizontal class="h-3.5 w-3.5" />
                                                </button>
                                                <button
                                                    v-if="isAdmin && !u.is_protected"
                                                    type="button"
                                                    class="rounded border border-amber-200 bg-amber-50 p-1 text-amber-700 hover:bg-amber-100 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-300"
                                                    title="Atur batas bandwidth"
                                                    @click="emit('control', 'limit', { ...u, id: u.device_id })"
                                                >
                                                    <Gauge class="h-3.5 w-3.5" />
                                                </button>
                                                <button
                                                    v-if="!u.is_protected && !u.is_blocked"
                                                    type="button"
                                                    class="rounded border border-rose-200 bg-rose-50 p-1 text-rose-700 hover:bg-rose-100 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-300"
                                                    title="Blokir perangkat"
                                                    @click="emit('control', 'block', { ...u, id: u.device_id })"
                                                >
                                                    <Ban class="h-3.5 w-3.5" />
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr v-if="!payload.top_users?.length">
                                        <td colspan="7" class="px-3 py-6 text-center text-xs text-slate-500">
                                            Belum ada sampel pemakaian perangkat pada rentang waktu ini (atau data raw sudah melewati masa retensi).
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Top Domain Terpantau -->
                    <div>
                        <div class="mb-2 flex items-center gap-1.5 text-xs font-semibold tracking-wide text-slate-500 uppercase dark:text-slate-400">
                            <Globe class="h-3.5 w-3.5" />
                            <span>Domain & Aktivitas Terpantau pada Rentang Ini</span>
                        </div>
                        <div class="overflow-x-auto rounded-xl border border-slate-200 dark:border-slate-800">
                            <table class="w-full text-left text-xs">
                                <thead class="border-b border-slate-200 bg-slate-50 text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/60 dark:text-slate-400">
                                    <tr>
                                        <th class="px-3 py-2.5">Domain</th>
                                        <th class="px-3 py-2.5">Perangkat</th>
                                        <th class="px-3 py-2.5">Kategori</th>
                                        <th class="px-3 py-2.5">Total</th>
                                        <th class="px-3 py-2.5">Aktif</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                    <tr v-for="d in payload.top_domains" :key="d.id" class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                        <td class="px-3 py-2 font-medium text-slate-900 dark:text-white">
                                            <Link :href="`/activities/device/${d.device_id}`" class="hover:text-blue-600 hover:underline dark:hover:text-blue-400">
                                                {{ d.domain }}
                                            </Link>
                                            <div v-if="d.sample_targets" class="mt-0.5 font-mono text-[10px] font-normal text-slate-500 dark:text-slate-400">
                                                IP: {{ d.sample_targets }}
                                            </div>
                                        </td>
                                        <td class="px-3 py-2 text-slate-600 dark:text-slate-300">
                                            {{ d.device_name }} <span class="text-slate-400">({{ d.ip_address }})</span>
                                        </td>
                                        <td class="px-3 py-2">
                                            <span class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                                                <span class="h-2 w-2 rounded-full" :style="{ backgroundColor: d.category_color }" />
                                                {{ d.category_name }}
                                            </span>
                                        </td>
                                        <td class="px-3 py-2 font-semibold text-slate-900 dark:text-white">{{ d.total_formatted }}</td>
                                        <td class="px-3 py-2 text-slate-500">{{ d.time_window }}</td>
                                    </tr>
                                    <tr v-if="!payload.top_domains?.length">
                                        <td colspan="5" class="px-3 py-5 text-center text-xs text-slate-500">
                                            Tidak ada aktivitas domain tercatat pada rentang waktu ini.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </template>
            </div>

            <!-- Footer -->
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 bg-slate-50 px-5 py-3 dark:border-slate-800 dark:bg-slate-900/80">
                <button
                    type="button"
                    class="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                    @click="emit('close')"
                >
                    Tutup
                </button>
                <div class="flex flex-wrap items-center gap-2">
                    <Link
                        :href="categoriesBandwidthUrl"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-100 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                    >
                        <span>Lihat Kategori Layanan</span>
                        <ExternalLink class="h-3.5 w-3.5" />
                    </Link>
                    <Link
                        :href="bandwidthUrl"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-blue-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-blue-700"
                    >
                        <span>Filter ke /bandwidth</span>
                        <ArrowRight class="h-3.5 w-3.5" />
                    </Link>
                </div>
            </div>
        </div>
    </div>
</template>

