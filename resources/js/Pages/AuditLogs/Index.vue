<script setup>
import { computed, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import SortableTh from '@/Components/SortableTh.vue';
import { useTableSort } from '@/composables/useTableSort';
import { Download, Lock } from 'lucide-vue-next';

const props = defineProps({
    logs: { type: Object, required: true },
    actions: { type: Array, default: () => [] },
    filters: { type: Object, required: true },
});

const page = usePage();
const isAdmin = computed(() => Boolean(page.props.auth?.user?.is_admin));

const action = ref(props.filters.action || '');
const actor = ref(props.filters.actor || '');
const result = ref(props.filters.result || '');
const from = ref(props.filters.from || '');
const to = ref(props.filters.to || '');

const logsSort = useTableSort(() => props.logs.data, {
    columns: {
        created_at: { type: 'date', defaultDirection: 'desc' },
        actor_name: { type: 'string' },
        action: { type: 'string' },
        result: { type: 'string' },
    },
});
const sortedLogs = logsSort.sortedRows;

function applyFilters() {
    logsSort.resetSort();
    router.get(
        '/audit-logs',
        {
            action: action.value || undefined,
            actor: actor.value || undefined,
            result: result.value || undefined,
            from: from.value || undefined,
            to: to.value || undefined,
        },
        { preserveState: true, replace: true }
    );
}

const exportQuery = computed(() => {
    const p = new URLSearchParams();
    if (action.value) p.set('action', action.value);
    if (actor.value) p.set('actor', actor.value);
    if (result.value) p.set('result', result.value);
    if (from.value) p.set('from', from.value);
    if (to.value) p.set('to', to.value);
    return p.toString();
});
</script>

<template>
    <Head title="Audit Log" />
    <AppLayout>
        <template #header>
            <div class="flex items-center gap-2">
                <h1 class="text-lg font-bold tracking-tight">Audit Log Perubahan &amp; Akses</h1>
                <span class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                    <Lock class="h-3 w-3" /> Permanen (Read-Only)
                </span>
            </div>
        </template>

        <div class="space-y-4">
            <form
                class="grid grid-cols-1 gap-3 rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900 md:grid-cols-12"
                @submit.prevent="applyFilters"
            >
                <input
                    v-model="actor"
                    type="text"
                    placeholder="Cari nama aktor..."
                    aria-label="Cari nama aktor"
                    class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800 md:col-span-2"
                />
                <select
                    v-model="action"
                    aria-label="Filter aksi"
                    class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800 md:col-span-2"
                >
                    <option value="">Semua Aksi</option>
                    <option v-for="act in actions" :key="act" :value="act">{{ act }}</option>
                </select>
                <select
                    v-model="result"
                    aria-label="Filter hasil"
                    class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800 md:col-span-2"
                >
                    <option value="">Semua Hasil</option>
                    <option value="success">Berhasil</option>
                    <option value="failed">Gagal</option>
                </select>
                <input
                    v-model="from"
                    type="date"
                    aria-label="Tanggal mulai"
                    title="Dari tanggal (WIB)"
                    class="rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-sm dark:border-slate-700 dark:bg-slate-800 md:col-span-2"
                />
                <input
                    v-model="to"
                    type="date"
                    aria-label="Tanggal akhir"
                    title="Sampai tanggal (WIB)"
                    class="rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-sm dark:border-slate-700 dark:bg-slate-800 md:col-span-2"
                />
                <div class="flex gap-2 md:col-span-2">
                    <button type="submit" class="flex-1 rounded-lg bg-blue-600 px-3 py-2 text-sm font-semibold text-white hover:bg-blue-700">
                        Filter
                    </button>
                    <a
                        v-if="isAdmin"
                        :href="`/audit-logs/export?${exportQuery}`"
                        class="inline-flex items-center gap-1 rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-100 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300"
                    >
                        <Download class="h-4 w-4" /> Excel
                    </a>
                </div>
            </form>

            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400">
                            <tr>
                                <SortableTh column="created_at" :sorter="logsSort" class="px-4 py-3">Waktu</SortableTh>
                                <SortableTh column="actor_name" :sorter="logsSort" class="px-4 py-3">Aktor</SortableTh>
                                <SortableTh column="action" :sorter="logsSort" class="px-4 py-3">Aksi &amp; Target</SortableTh>
                                <th class="px-4 py-3">Perubahan</th>
                                <SortableTh column="result" :sorter="logsSort" class="px-4 py-3">Hasil</SortableTh>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="log in sortedLogs" :key="log.id">
                                <td class="px-4 py-3 text-xs text-slate-500">
                                    <div>{{ log.created_at }}</div>
                                    <div class="font-mono text-[11px] text-slate-400">{{ log.ip_address }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="font-semibold">{{ log.actor_name }}</div>
                                    <div class="text-xs text-slate-400 uppercase">{{ log.actor_role }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    <span class="rounded bg-slate-100 px-2 py-0.5 font-mono text-xs font-semibold dark:bg-slate-800">
                                        {{ log.action }}
                                    </span>
                                    <div class="mt-1 text-xs font-medium">{{ log.target_label }}</div>
                                    <div v-if="log.notes" class="mt-0.5 text-xs text-slate-500">{{ log.notes }}</div>
                                </td>
                                <td class="px-4 py-3 font-mono text-[11px] text-slate-600 dark:text-slate-300">
                                    <div v-if="log.before_state"><span class="text-slate-400">Sebelum:</span> {{ JSON.stringify(log.before_state) }}</div>
                                    <div v-if="log.after_state"><span class="text-slate-400">Sesudah:</span> {{ JSON.stringify(log.after_state) }}</div>
                                    <span v-if="!log.before_state && !log.after_state" class="text-slate-400">-</span>
                                </td>
                                <td class="px-4 py-3">
                                    <span
                                        :class="[
                                            'rounded-full px-2 py-0.5 text-[11px] font-semibold',
                                            log.result === 'success'
                                                ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300'
                                                : 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300',
                                        ]"
                                    >
                                        {{ log.result === 'success' ? 'Berhasil' : 'Gagal' }}
                                    </span>
                                </td>
                            </tr>
                            <tr v-if="logs.data.length === 0">
                                <td colspan="5" class="px-4 py-8 text-center text-sm text-slate-500">Belum ada catatan audit log.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <Pagination :links="logs.links" />
        </div>
    </AppLayout>
</template>
