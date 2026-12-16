<script setup>
import { Link } from '@inertiajs/vue3';
import SortableTh from '@/Components/SortableTh.vue';
import { useTableSort } from '@/composables/useTableSort';
import { Ban, Eye, Gauge, Globe, SlidersHorizontal } from 'lucide-vue-next';

const props = defineProps({
    topUsers: { type: Array, default: () => [] },
    topDomains: { type: Array, default: () => [] },
    customWindow: { type: Object, default: null },
    isAdmin: { type: Boolean, default: false },
    isMultiRouter: { type: Boolean, default: false },
});

const emit = defineEmits(['control']);

const topUsersSort = useTableSort(() => props.topUsers, {
    columns: {
        name: { type: 'string' },
        download_value: { type: 'number', defaultDirection: 'desc' },
        upload_value: { type: 'number', defaultDirection: 'desc' },
        total_value: { type: 'number', defaultDirection: 'desc' },
        percent: { type: 'number', defaultDirection: 'desc' },
    },
});
const sortedTopUsers = topUsersSort.sortedRows;
</script>

<template>
    <div class="space-y-5">
        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400">
                        <tr>
                            <th class="px-4 py-3">#</th>
                            <SortableTh column="name" :sorter="topUsersSort" class="px-4 py-3">Perangkat / User</SortableTh>
                            <SortableTh column="download_value" :sorter="topUsersSort" class="px-4 py-3">Download</SortableTh>
                            <SortableTh column="upload_value" :sorter="topUsersSort" class="px-4 py-3">Upload</SortableTh>
                            <SortableTh column="total_value" :sorter="topUsersSort" class="px-4 py-3">Total</SortableTh>
                            <SortableTh column="percent" :sorter="topUsersSort" class="px-4 py-3">Porsi</SortableTh>
                            <th class="px-4 py-3 text-right">Aksi Cepat</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="(u, idx) in sortedTopUsers" :key="u.device_id" class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                            <td class="px-4 py-3 font-semibold text-slate-400">{{ idx + 1 }}</td>
                            <td class="px-4 py-3">
                                <div class="flex flex-wrap items-center gap-1.5 font-semibold">
                                    <span>{{ u.name }}</span>
                                    <span
                                        v-if="isMultiRouter && u.router_name"
                                        class="rounded bg-blue-50 px-1.5 py-0.5 text-[10px] font-semibold text-blue-700 dark:bg-blue-950/60 dark:text-blue-300"
                                    >
                                        {{ u.router_name }}
                                    </span>
                                    <span
                                        v-if="u.access_profile && u.access_profile !== 'normal'"
                                        class="rounded bg-indigo-100 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-700 dark:bg-indigo-900/50 dark:text-indigo-300"
                                    >
                                        {{ u.access_profile_label }}
                                    </span>
                                </div>
                                <div class="font-mono text-xs text-slate-500">{{ u.ip_address }}</div>
                            </td>
                            <td class="px-4 py-3 font-medium text-blue-600 dark:text-blue-400">{{ u.download_formatted }}</td>
                            <td class="px-4 py-3 text-emerald-600 dark:text-emerald-400">{{ u.upload_formatted }}</td>
                            <td class="px-4 py-3">
                                <div class="font-bold">{{ u.total_formatted }}</div>
                                <div v-if="u.peak_formatted" class="text-[11px] text-slate-400">Peak {{ u.peak_formatted }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex items-center gap-2">
                                    <div class="h-1.5 w-20 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-700">
                                        <div class="h-full rounded-full bg-blue-600" :style="{ width: `${Math.min(100, u.percent)}%` }" />
                                    </div>
                                    <span class="text-xs font-medium">{{ u.percent }}%</span>
                                </div>
                            </td>
                            <td class="px-4 py-3 text-right">
                                <div class="inline-flex items-center gap-1">
                                    <Link
                                        :href="`/activities/device/${u.device_id}`"
                                        class="rounded-md border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300"
                                        title="Lihat website diakses"
                                    >
                                        <Eye class="h-3.5 w-3.5" />
                                    </Link>
                                    <button
                                        v-if="isAdmin && !u.is_protected"
                                        type="button"
                                        class="rounded-md border border-indigo-200 bg-indigo-50 p-1.5 text-indigo-700 hover:bg-indigo-100 dark:border-indigo-800 dark:bg-indigo-950/50 dark:text-indigo-300"
                                        title="Atur profil akses (Pola A / Pola B)"
                                        @click="emit('control', 'profile', { ...u, id: u.device_id })"
                                    >
                                        <SlidersHorizontal class="h-3.5 w-3.5" />
                                    </button>
                                    <button
                                        v-if="isAdmin && !u.is_protected"
                                        type="button"
                                        class="rounded-md border border-amber-200 bg-amber-50 p-1.5 text-amber-700 hover:bg-amber-100 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-300"
                                        title="Limit bandwidth"
                                        @click="emit('control', 'limit', { ...u, id: u.device_id })"
                                    >
                                        <Gauge class="h-3.5 w-3.5" />
                                    </button>
                                    <button
                                        v-if="!u.is_protected && !u.is_blocked"
                                        type="button"
                                        class="rounded-md border border-rose-200 bg-rose-50 p-1.5 text-rose-700 hover:bg-rose-100 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-300"
                                        title="Blokir perangkat"
                                        @click="emit('control', 'block', { ...u, id: u.device_id })"
                                    >
                                        <Ban class="h-3.5 w-3.5" />
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="topUsers.length === 0">
                            <td colspan="7" class="px-4 py-8 text-center text-sm text-slate-500">Belum ada data pemakaian pada rentang ini.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Domain Terpantau pada Rentang Jam Kustom -->
        <div v-if="customWindow" class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
            <div class="flex items-center justify-between border-b border-slate-200 px-4 py-3 dark:border-slate-800">
                <div class="flex items-center gap-2">
                    <Globe class="h-4 w-4 text-blue-600 dark:text-blue-400" />
                    <h2 class="text-sm font-semibold">Domain &amp; Aktivitas Terpantau ({{ customWindow.label }})</h2>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-slate-200 bg-slate-50 text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400">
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
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="d in topDomains" :key="d.id" class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                            <td class="px-4 py-2.5 font-semibold text-slate-900 dark:text-white">
                                <Link :href="`/activities/device/${d.device_id}`" class="hover:text-blue-600 hover:underline dark:hover:text-blue-400">
                                    {{ d.domain }}
                                </Link>
                                <div v-if="d.sample_targets" class="mt-0.5 font-mono text-[10px] font-normal text-slate-500 dark:text-slate-400">
                                    IP: {{ d.sample_targets }}
                                </div>
                            </td>
                            <td class="px-4 py-2.5">
                                <div class="font-medium">{{ d.device_name }}</div>
                                <div class="text-[11px] text-slate-400">{{ d.ip_address }}</div>
                            </td>
                            <td class="px-4 py-2.5">
                                <span class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                                    <span class="h-2 w-2 rounded-full" :style="{ backgroundColor: d.category_color }" />
                                    {{ d.category_name }}
                                </span>
                            </td>
                            <td class="px-4 py-2.5 font-medium text-blue-600 dark:text-blue-400">{{ d.download_formatted }}</td>
                            <td class="px-4 py-2.5 text-emerald-600 dark:text-emerald-400">{{ d.upload_formatted }}</td>
                            <td class="px-4 py-2.5 font-bold">{{ d.total_formatted }}</td>
                            <td class="px-4 py-2.5 text-slate-500">{{ d.time_window }}</td>
                        </tr>
                        <tr v-if="topDomains.length === 0">
                            <td colspan="7" class="px-4 py-6 text-center text-slate-500">Tidak ada aktivitas domain tercatat pada rentang waktu ini.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>
