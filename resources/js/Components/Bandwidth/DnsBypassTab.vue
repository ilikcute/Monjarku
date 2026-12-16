<script setup>
import InfoTooltip from '@/Components/InfoTooltip.vue';
import SortableTh from '@/Components/SortableTh.vue';
import { useTableSort } from '@/composables/useTableSort';
import { ShieldAlert } from 'lucide-vue-next';

const props = defineProps({
    dnsBypassEvents: { type: Array, default: () => [] },
});

const bypassSort = useTableSort(() => props.dnsBypassEvents, {
    columns: {
        device_name: { type: 'string' },
        bypass_label: { type: 'string' },
        target_info: { type: 'auto' },
        hit_count: { type: 'number', defaultDirection: 'desc' },
        last_detected_at: { type: 'date', defaultDirection: 'desc' },
    },
});
const sortedBypassEvents = bypassSort.sortedRows;
</script>

<template>
    <div class="space-y-4">
        <div class="flex items-start gap-2.5 rounded-xl border border-blue-200 bg-blue-50 p-3.5 text-xs text-blue-900 dark:border-blue-800 dark:bg-blue-950/40 dark:text-blue-200">
            <ShieldAlert class="mt-0.5 h-4 w-4 shrink-0" />
            <span>
                Daftar perangkat yang terdeteksi mencoba melewati DNS router (DNS publik port 53, DoT port 853, atau DoH).
                <strong>Hanya bersifat informasi untuk tim IT (tidak diblokir otomatis)</strong> agar celah pemantauan bisa ditinjau secara manual.
                <InfoTooltip text="DNS-over-HTTPS (DoH) dan DNS-over-TLS (DoT) mengenkripsi permintaan DNS sehingga domain yang diakses perangkat tidak tercatat di DNS cache MikroTik." />
            </span>
        </div>

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400">
                        <tr>
                            <SortableTh column="device_name" :sorter="bypassSort" class="px-4 py-3">Perangkat</SortableTh>
                            <SortableTh column="bypass_label" :sorter="bypassSort" class="px-4 py-3">Jenis Bypass</SortableTh>
                            <SortableTh column="target_info" :sorter="bypassSort" class="px-4 py-3">Target</SortableTh>
                            <SortableTh column="hit_count" :sorter="bypassSort" class="px-4 py-3">Jumlah Hit</SortableTh>
                            <SortableTh column="last_detected_at" :sorter="bypassSort" class="px-4 py-3">Terakhir Terdeteksi</SortableTh>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="e in sortedBypassEvents" :key="e.id">
                            <td class="px-4 py-3">
                                <div class="font-semibold">{{ e.device_name }}</div>
                                <div class="font-mono text-xs text-slate-500">{{ e.source_ip }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800 dark:bg-amber-900/50 dark:text-amber-300">
                                    {{ e.bypass_label }}
                                </span>
                            </td>
                            <td class="px-4 py-3 font-mono text-xs text-slate-600 dark:text-slate-300">{{ e.target_info }}</td>
                            <td class="px-4 py-3 font-semibold">{{ e.hit_count }}x</td>
                            <td class="px-4 py-3 text-xs text-slate-500">{{ e.last_detected_at }}</td>
                        </tr>
                        <tr v-if="dnsBypassEvents.length === 0">
                            <td colspan="5" class="px-4 py-8 text-center text-sm text-slate-500">Tidak ada perangkat yang terdeteksi menghindari DNS router.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>
