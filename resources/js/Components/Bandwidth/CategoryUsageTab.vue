<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import BarChart from '@/Components/BarChart.vue';
import SortableTh from '@/Components/SortableTh.vue';
import { useTableSort } from '@/composables/useTableSort';
import { Ban, ChevronRight, Eye, Gauge, Info, Plus, SlidersHorizontal, Trash2 } from 'lucide-vue-next';

const props = defineProps({
    categoryUsage: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    isAdmin: { type: Boolean, default: false },
    isMultiRouter: { type: Boolean, default: false },
});

const emit = defineEmits(['control']);

const selectedCategoryId = ref(props.categoryUsage[0]?.id ?? null);
const savingCategoryId = ref(null);

watch(
    () => props.categoryUsage,
    (list) => {
        if (!list.some((c) => c.id === selectedCategoryId.value)) {
            selectedCategoryId.value = list[0]?.id ?? null;
        }
    }
);

const selectedCategory = computed(() => props.categoryUsage.find((c) => c.id === selectedCategoryId.value) || null);

const catDevicesSort = useTableSort(() => selectedCategory.value?.devices ?? [], {
    columns: {
        name: { type: 'string' },
        domains: { getter: (d) => d.domains?.[0] || '', type: 'string' },
        download_bytes: { type: 'number', defaultDirection: 'desc' },
        total_bytes: { type: 'number', defaultDirection: 'desc' },
        last_seen_at: { type: 'date', defaultDirection: 'desc' },
    },
});
const sortedCategoryDevices = catDevicesSort.sortedRows;

const categoryChartDatasets = computed(() => [
    {
        label: 'Pemakaian (MB)',
        data: props.categoryUsage.map((c) => Number((c.total_bytes / 1048576).toFixed(1))),
        backgroundColor: props.categoryUsage.map((c) => c.color),
        borderWidth: 0,
    },
]);

const categoryForm = useForm({
    name: '',
    color: '#3b82f6',
    domain_patterns: '',
    firewall_rule_comment: '',
});

function submitNewCategory() {
    categoryForm.post('/categories', {
        preserveScroll: true,
        onSuccess: () => categoryForm.reset(),
    });
}

function saveCategoryPatterns(cat, patternsText) {
    if (savingCategoryId.value === cat.id) return;
    savingCategoryId.value = cat.id;
    router.patch(
        `/categories/${cat.id}`,
        {
            name: cat.name,
            color: cat.color,
            domain_patterns: patternsText,
            firewall_rule_comment: cat.firewall_rule_comment || '',
            is_active: cat.is_active,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                savingCategoryId.value = null;
            },
        }
    );
}

function deleteCategory(cat) {
    if (!confirm(`Hapus kategori "${cat.name}"?`)) return;
    router.delete(`/categories/${cat.id}`, { preserveScroll: true });
}
</script>

<template>
    <div class="space-y-5">
        <div class="flex items-start gap-2.5 rounded-xl border border-amber-200 bg-amber-50 p-3.5 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
            <Info class="mt-0.5 h-4 w-4 shrink-0" />
            <span>
                <strong>Catatan Perkiraan:</strong> Klasifikasi pemakaian per kategori (Game Online, Sosmed, Download Besar, dll.) bersifat
                <strong>perkiraan</strong> berdasarkan DNS cache router, ukuran/durasi koneksi, serta counter firewall MikroTik.
            </span>
        </div>

        <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
            <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <h2 class="mb-3 text-base font-semibold">Distribusi Kategori (Perkiraan)</h2>
                <BarChart
                    v-if="categoryUsage.length > 0"
                    type="doughnut"
                    :labels="categoryUsage.map((c) => c.name)"
                    :datasets="categoryChartDatasets"
                    unit="MB"
                />
                <p v-else class="py-12 text-center text-sm text-slate-500">Belum ada sampel kategori pada rentang ini.</p>
            </div>

            <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="text-base font-semibold">Rincian Pemakaian per Kategori</h2>
                    <span class="text-xs text-slate-400">Klik kategori untuk lihat daftar IP</span>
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
                        <div class="flex items-center justify-between text-sm">
                            <span class="flex items-center gap-2 font-medium">
                                <span class="h-3 w-3 shrink-0 rounded-full" :style="{ backgroundColor: c.color }" />
                                <span>{{ c.name }}</span>
                                <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-normal text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                                    {{ c.device_count }} IP
                                </span>
                            </span>
                            <span class="flex items-center gap-1 font-semibold">
                                <span>{{ c.total_formatted }} ({{ c.percent }}%)</span>
                                <ChevronRight class="h-4 w-4 text-slate-400" />
                            </span>
                        </div>
                        <div class="mt-1.5 h-2 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                            <div class="h-full rounded-full" :style="{ width: `${c.percent}%`, backgroundColor: c.color }" />
                        </div>
                    </button>
                    <p v-if="categoryUsage.length === 0" class="py-8 text-center text-sm text-slate-500">Belum ada sampel kategori pada rentang ini.</p>
                </div>
            </div>
        </div>

        <!-- Per-Category IP / Device Drill-Down Table (FR-08) -->
        <div v-if="selectedCategory" class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
            <div class="flex flex-col justify-between gap-3 border-b border-slate-200 px-5 py-4 dark:border-slate-800 md:flex-row md:items-center">
                <div>
                    <h2 class="flex items-center gap-2 text-base font-semibold">
                        <span class="h-3 w-3 rounded-full" :style="{ backgroundColor: selectedCategory.color }" />
                        <span>Daftar IP / Perangkat Pengakses: {{ selectedCategory.name }}</span>
                    </h2>
                    <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">
                        Total kategori {{ selectedCategory.total_formatted }} • {{ selectedCategory.device_count }} perangkat terdeteksi pada rentang ini.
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
                        <span class="h-2 w-2 rounded-full" :style="{ backgroundColor: selectedCategoryId === c.id ? '#fff' : c.color }" />
                        {{ c.name }} ({{ c.device_count }})
                    </button>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400">
                        <tr>
                            <SortableTh column="name" :sorter="catDevicesSort" class="px-4 py-3">Perangkat &amp; IP</SortableTh>
                            <SortableTh column="domains" :sorter="catDevicesSort" class="px-4 py-3">Domain Diakses</SortableTh>
                            <SortableTh column="download_bytes" :sorter="catDevicesSort" class="px-4 py-3">Download / Upload</SortableTh>
                            <SortableTh column="total_bytes" :sorter="catDevicesSort" class="px-4 py-3">Total &amp; Porsi</SortableTh>
                            <SortableTh column="last_seen_at" :sorter="catDevicesSort" class="px-4 py-3">Terakhir Akses</SortableTh>
                            <th class="px-4 py-3 text-right">Aksi Cepat</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="dev in sortedCategoryDevices" :key="dev.device_id" class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                            <td class="px-4 py-3">
                                <div class="flex flex-wrap items-center gap-1.5 font-semibold">
                                    <span>{{ dev.name }}</span>
                                    <span
                                        v-if="isMultiRouter && dev.router_name"
                                        class="rounded bg-blue-50 px-1.5 py-0.5 text-[10px] font-semibold text-blue-700 dark:bg-blue-950/60 dark:text-blue-300"
                                    >
                                        {{ dev.router_name }}
                                    </span>
                                    <span
                                        :class="['h-2 w-2 rounded-full', dev.is_online ? 'bg-emerald-500' : 'bg-slate-300 dark:bg-slate-600']"
                                        :title="dev.is_online ? 'Online' : 'Offline'"
                                    />
                                </div>
                                <div class="font-mono text-xs text-slate-500">{{ dev.ip_address }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div v-if="dev.domains.length > 0" class="flex flex-wrap gap-1">
                                    <span
                                        v-for="dom in dev.domains"
                                        :key="dom"
                                        class="rounded bg-slate-100 px-2 py-0.5 font-mono text-[11px] text-slate-700 dark:bg-slate-800 dark:text-slate-300"
                                    >
                                        {{ dom }}
                                    </span>
                                    <span v-if="dev.more_domains_count > 0" class="text-[11px] text-slate-400">+{{ dev.more_domains_count }} lainnya</span>
                                </div>
                                <span v-else class="text-xs text-slate-400 italic">Berdasarkan ukuran/counter koneksi</span>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <div class="font-medium text-blue-600 dark:text-blue-400">↓ {{ dev.download_formatted }}</div>
                                <div class="text-emerald-600 dark:text-emerald-400">↑ {{ dev.upload_formatted }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="text-sm font-bold">{{ dev.total_formatted }}</div>
                                <div class="text-xs text-slate-500">{{ dev.percent }}% dari {{ selectedCategory.name }}</div>
                            </td>
                            <td class="px-4 py-3 text-xs text-slate-500">{{ dev.last_seen_at }}</td>
                            <td class="px-4 py-3 text-right">
                                <div class="inline-flex items-center gap-1">
                                    <Link
                                        :href="`/activities/device/${dev.device_id}?category_id=${selectedCategory.id}`"
                                        class="rounded-md border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300"
                                        title="Detail aktivitas kategori ini"
                                    >
                                        <Eye class="h-3.5 w-3.5" />
                                    </Link>
                                    <button
                                        v-if="isAdmin && !dev.is_protected"
                                        type="button"
                                        class="rounded-md border border-indigo-200 bg-indigo-50 p-1.5 text-indigo-700 hover:bg-indigo-100 dark:border-indigo-800 dark:bg-indigo-950/50 dark:text-indigo-300"
                                        title="Atur profil akses (Pola A / Pola B)"
                                        @click="emit('control', 'profile', { ...dev, id: dev.device_id })"
                                    >
                                        <SlidersHorizontal class="h-3.5 w-3.5" />
                                    </button>
                                    <button
                                        v-if="isAdmin && !dev.is_protected"
                                        type="button"
                                        class="rounded-md border border-amber-200 bg-amber-50 p-1.5 text-amber-700 hover:bg-amber-100 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-300"
                                        title="Limit perangkat ini"
                                        @click="emit('control', 'limit', { ...dev, id: dev.device_id })"
                                    >
                                        <Gauge class="h-3.5 w-3.5" />
                                    </button>
                                    <button
                                        v-if="!dev.is_protected && !dev.is_blocked"
                                        type="button"
                                        class="rounded-md border border-rose-200 bg-rose-50 p-1.5 text-rose-700 hover:bg-rose-100 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-300"
                                        title="Blokir perangkat ini"
                                        @click="emit('control', 'block', { ...dev, id: dev.device_id })"
                                    >
                                        <Ban class="h-3.5 w-3.5" />
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="selectedCategory.devices.length === 0">
                            <td colspan="6" class="px-4 py-6 text-center text-xs text-slate-500">
                                Belum ada rincian per IP untuk kategori ini (data berasal dari counter firewall agregat atau DNS cache router belum aktif).
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Admin Panel: Kelola Aturan Domain Kategori -->
        <div v-if="isAdmin" class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
            <h2 class="text-base font-semibold">Kelola Pemetaan Domain &amp; Kategori Layanan (Admin)</h2>
            <p class="mb-4 text-xs text-slate-500 dark:text-slate-400">
                Gunakan wildcard seperti <code>*.tiktok.com</code>, pisahkan dengan koma atau baris baru.
            </p>

            <div class="space-y-3">
                <div
                    v-for="cat in categories"
                    :key="cat.id"
                    class="flex flex-col gap-2 rounded-lg border border-slate-200 p-3 dark:border-slate-700 md:flex-row md:items-center"
                >
                    <div class="flex w-44 shrink-0 items-center gap-2">
                        <span class="h-3 w-3 rounded-full" :style="{ backgroundColor: cat.color }" />
                        <span class="text-sm font-semibold">{{ cat.name }}</span>
                    </div>
                    <input
                        :value="(cat.domain_patterns || []).join(', ')"
                        type="text"
                        :disabled="savingCategoryId === cat.id"
                        class="flex-1 rounded-lg border border-slate-300 bg-white px-3 py-1.5 font-mono text-xs disabled:opacity-50 dark:border-slate-700 dark:bg-slate-800"
                        @blur="saveCategoryPatterns(cat, $event.target.value)"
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

            <form class="mt-5 grid grid-cols-1 gap-3 border-t border-slate-200 pt-4 dark:border-slate-800 md:grid-cols-12" @submit.prevent="submitNewCategory">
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
                    class="inline-flex items-center justify-center gap-1 rounded-lg bg-blue-600 px-3 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50 md:col-span-2"
                >
                    <Plus class="h-4 w-4" /> Tambah
                </button>
            </form>
        </div>
    </div>
</template>
