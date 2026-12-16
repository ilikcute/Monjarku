<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import SortableTh from '@/Components/SortableTh.vue';
import { useTableSort } from '@/composables/useTableSort';
import { Bell, CheckCircle2, Lock, Send } from 'lucide-vue-next';

const props = defineProps({
    rules: { type: Array, default: () => [] },
    events: { type: Object, required: true },
    telegram: { type: Object, required: true },
});

const page = usePage();
const isAdmin = computed(() => Boolean(page.props.auth?.user?.is_admin));

const editableRules = reactive(props.rules.map((r) => ({ ...r })));

const rulesSort = useTableSort(() => editableRules, {
    columns: {
        name: { type: 'string' },
        threshold_value: { type: 'number', defaultDirection: 'desc' },
        duration_minutes: { type: 'number', defaultDirection: 'desc' },
        cooldown_minutes: { type: 'number', defaultDirection: 'desc' },
        is_active: { type: 'boolean', defaultDirection: 'desc' },
    },
});
const sortedRules = rulesSort.sortedRows;

const eventsSort = useTableSort(() => props.events.data, {
    columns: {
        created_at: { type: 'date', defaultDirection: 'desc' },
        severity: {
            getter: (e) => (e.event_type === 'resolved' ? 0 : e.severity === 'critical' ? 2 : 1),
            type: 'number',
            defaultDirection: 'desc',
        },
        title: { type: 'string' },
        current_value: { type: 'auto', defaultDirection: 'desc' },
        telegram_status: { type: 'string' },
    },
});
const sortedEvents = eventsSort.sortedRows;

watch(
    () => props.rules,
    (next) => {
        editableRules.splice(0, editableRules.length, ...next.map((r) => ({ ...r })));
    }
);

const tgForm = useForm({
    telegram_bot_token: '',
    telegram_chat_id: '',
    telegram_enabled: props.telegram.telegram_enabled,
    daily_report_enabled: props.telegram.daily_report_enabled,
    daily_report_time: props.telegram.daily_report_time || '08:00',
    weekly_report_enabled: props.telegram.weekly_report_enabled,
    weekly_report_day: props.telegram.weekly_report_day || 1,
});

const savingRuleId = ref(null);
const testingTelegram = ref(false);

function saveRule(rule) {
    if (savingRuleId.value !== null) return;
    savingRuleId.value = rule.id;
    router.patch(
        `/alerts/rules/${rule.id}`,
        {
            threshold_value: rule.threshold_value,
            duration_minutes: rule.duration_minutes,
            cooldown_minutes: rule.cooldown_minutes,
            is_active: rule.is_active,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                savingRuleId.value = null;
            },
        }
    );
}

function saveTelegram() {
    tgForm.put('/alerts/telegram', {
        preserveScroll: true,
        onSuccess: () => {
            tgForm.telegram_bot_token = '';
            tgForm.telegram_chat_id = '';
        },
    });
}

function sendTestTelegram() {
    if (testingTelegram.value) return;
    testingTelegram.value = true;
    router.post(
        '/alerts/telegram/test',
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                testingTelegram.value = false;
            },
        }
    );
}

const unitForMetric = {
    wan_bandwidth_percent: '% kapasitas',
    isp_down: 'x gagal',
    router_offline: 'status',
    user_bandwidth_mbps: 'Mbps',
    router_cpu_percent: '% CPU',
    dns_bypass: 'perangkat',
    polling_stalled: 'menit',
};
</script>

<template>
    <Head title="Alert & Telegram" />
    <AppLayout>
        <template #header>
            <h1 class="text-lg font-bold tracking-tight">Aturan Alert &amp; Notifikasi Telegram</h1>
        </template>

        <div class="space-y-6">
            <!-- Telegram Config Card (Admin) -->
            <div v-if="isAdmin" class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="flex items-center gap-2 text-base font-semibold">
                            <Send class="h-4 w-4 text-blue-600" /> Pengaturan Telegram Bot &amp; Laporan Terjadwal
                        </h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Token bot dan Chat ID disimpan terenkripsi dan tidak pernah ditampilkan ulang demi keamanan.
                        </p>
                    </div>
                    <span
                        :class="[
                            'inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-semibold',
                            telegram.is_configured
                                ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300'
                                : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
                        ]"
                    >
                        <Lock class="h-3 w-3" />
                        {{ telegram.is_configured ? 'Kredensial Tersimpan Terenkripsi' : 'Belum Dikonfigurasi' }}
                    </span>
                </div>

                <form class="space-y-4" @submit.prevent="saveTelegram">
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs font-medium text-slate-700 dark:text-slate-300">
                                Token Bot Telegram {{ telegram.is_configured ? '(kosongkan jika tidak ingin mengubah)' : '' }}
                            </label>
                            <input
                                v-model="tgForm.telegram_bot_token"
                                type="password"
                                autocomplete="off"
                                placeholder="123456789:AAH..."
                                class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                            />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-slate-700 dark:text-slate-300">
                                Chat ID Grup / Personal IT {{ telegram.is_configured ? '(kosongkan jika tidak ingin mengubah)' : '' }}
                            </label>
                            <input
                                v-model="tgForm.telegram_chat_id"
                                type="text"
                                autocomplete="off"
                                placeholder="-1001234567890"
                                class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                            />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-4 rounded-lg border border-slate-200 bg-slate-50 p-4 dark:border-slate-800 dark:bg-slate-800/40 md:grid-cols-3">
                        <label class="flex items-center gap-2 text-sm font-medium">
                            <input v-model="tgForm.telegram_enabled" type="checkbox" class="rounded border-slate-300 text-blue-600" />
                            <span>Aktifkan Notifikasi Alert Telegram</span>
                        </label>

                        <div class="space-y-1.5">
                            <label class="flex items-center gap-2 text-sm font-medium">
                                <input v-model="tgForm.daily_report_enabled" type="checkbox" class="rounded border-slate-300 text-blue-600" />
                                <span>Kirim Ringkasan Harian</span>
                            </label>
                            <input
                                v-model="tgForm.daily_report_time"
                                type="time"
                                class="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-xs dark:border-slate-700 dark:bg-slate-900"
                            />
                        </div>

                        <div class="space-y-1.5">
                            <label class="flex items-center gap-2 text-sm font-medium">
                                <input v-model="tgForm.weekly_report_enabled" type="checkbox" class="rounded border-slate-300 text-blue-600" />
                                <span>Kirim Ringkasan Mingguan</span>
                            </label>
                            <select
                                v-model.number="tgForm.weekly_report_day"
                                class="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-xs dark:border-slate-700 dark:bg-slate-900"
                            >
                                <option :value="1">Senin</option>
                                <option :value="2">Selasa</option>
                                <option :value="3">Rabu</option>
                                <option :value="4">Kamis</option>
                                <option :value="5">Jumat</option>
                                <option :value="6">Sabtu</option>
                                <option :value="7">Minggu</option>
                            </select>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="submit"
                            :disabled="tgForm.processing"
                            class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50"
                        >
                            Simpan Pengaturan Telegram
                        </button>
                        <button
                            type="button"
                            :disabled="testingTelegram"
                            class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium hover:bg-slate-100 disabled:opacity-50 dark:border-slate-700 dark:hover:bg-slate-800"
                            @click="sendTestTelegram"
                        >
                            {{ testingTelegram ? 'Mengirim Tes...' : 'Kirim Pesan Tes' }}
                        </button>
                    </div>
                </form>
            </div>

            <!-- Alert Rules Table (FR-16) -->
            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                <div class="border-b border-slate-200 px-5 py-4 dark:border-slate-800">
                    <h2 class="flex items-center gap-2 text-base font-semibold">
                        <Bell class="h-4 w-4 text-amber-600" /> Aturan Peringatan (Alert Rules)
                    </h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400">
                        Atur ambang batas, durasi pemicu, dan masa jeda (cooldown) agar notifikasi tidak berulang-ulang.
                    </p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400">
                            <tr>
                                <SortableTh column="name" :sorter="rulesSort" class="px-4 py-3">Aturan</SortableTh>
                                <SortableTh column="threshold_value" :sorter="rulesSort" class="px-4 py-3">Ambang Batas</SortableTh>
                                <SortableTh column="duration_minutes" :sorter="rulesSort" class="px-4 py-3">Durasi (mnt)</SortableTh>
                                <SortableTh column="cooldown_minutes" :sorter="rulesSort" class="px-4 py-3">Cooldown (mnt)</SortableTh>
                                <SortableTh column="is_active" :sorter="rulesSort" class="px-4 py-3">Status</SortableTh>
                                <th v-if="isAdmin" class="px-4 py-3 text-right">Simpan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="rule in sortedRules" :key="rule.id">
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center gap-1.5 font-semibold">
                                        <span>{{ rule.name }}</span>
                                        <span
                                            v-if="rule.router_name"
                                            class="rounded bg-blue-50 px-1.5 py-0.5 text-[10px] font-semibold text-blue-700 dark:bg-blue-950/60 dark:text-blue-300"
                                        >
                                            {{ rule.router_name }}
                                        </span>
                                    </div>
                                    <div class="text-xs text-slate-400">
                                        {{ rule.last_triggered_at ? `Terakhir picu: ${rule.last_triggered_at}` : 'Belum pernah terpicu' }}
                                    </div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex items-center gap-1.5">
                                        <input
                                            v-model.number="rule.threshold_value"
                                            type="number"
                                            step="1"
                                            :disabled="!isAdmin"
                                            class="w-20 rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs dark:border-slate-700 dark:bg-slate-800"
                                        />
                                        <span class="text-xs text-slate-500">{{ unitForMetric[rule.metric_type] || '' }}</span>
                                    </div>
                                </td>
                                <td class="px-4 py-3">
                                    <input
                                        v-model.number="rule.duration_minutes"
                                        type="number"
                                        min="1"
                                        :disabled="!isAdmin"
                                        class="w-16 rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs dark:border-slate-700 dark:bg-slate-800"
                                    />
                                </td>
                                <td class="px-4 py-3">
                                    <input
                                        v-model.number="rule.cooldown_minutes"
                                        type="number"
                                        min="1"
                                        :disabled="!isAdmin"
                                        class="w-16 rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs dark:border-slate-700 dark:bg-slate-800"
                                    />
                                </td>
                                <td class="px-4 py-3">
                                    <label class="inline-flex items-center gap-1.5 text-xs font-medium">
                                        <input v-model="rule.is_active" type="checkbox" :disabled="!isAdmin" class="rounded border-slate-300 text-blue-600" />
                                        <span>{{ rule.is_active ? 'Aktif' : 'Nonaktif' }}</span>
                                    </label>
                                </td>
                                <td v-if="isAdmin" class="px-4 py-3 text-right">
                                    <button
                                        type="button"
                                        :disabled="savingRuleId === rule.id"
                                        class="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-700 disabled:opacity-50 dark:bg-blue-600 dark:hover:bg-blue-700"
                                        @click="saveRule(rule)"
                                    >
                                        {{ savingRuleId === rule.id ? 'Menyimpan...' : 'Simpan' }}
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Alert Events History -->
            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                <div class="border-b border-slate-200 px-5 py-4 dark:border-slate-800">
                    <h2 class="text-base font-semibold">Riwayat Peringatan &amp; Pengiriman Telegram</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400">
                            <tr>
                                <SortableTh column="created_at" :sorter="eventsSort" class="px-4 py-3">Waktu</SortableTh>
                                <SortableTh column="severity" :sorter="eventsSort" class="px-4 py-3">Tipe</SortableTh>
                                <SortableTh column="title" :sorter="eventsSort" class="px-4 py-3">Peringatan</SortableTh>
                                <SortableTh column="current_value" :sorter="eventsSort" class="px-4 py-3">Nilai</SortableTh>
                                <SortableTh column="telegram_status" :sorter="eventsSort" class="px-4 py-3">Status Telegram</SortableTh>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="e in sortedEvents" :key="e.id">
                                <td class="px-4 py-3 text-xs text-slate-500">{{ e.created_at }}</td>
                                <td class="px-4 py-3">
                                    <span
                                        :class="[
                                            'rounded px-2 py-0.5 text-[11px] font-semibold uppercase',
                                            e.event_type === 'resolved'
                                                ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300'
                                                : e.severity === 'critical'
                                                  ? 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300'
                                                  : 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300',
                                        ]"
                                    >
                                        {{ e.event_type === 'resolved' ? 'Normal' : e.severity }}
                                    </span>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="font-semibold">{{ e.title }}</div>
                                    <div class="text-xs text-slate-500 dark:text-slate-400">{{ e.message }}</div>
                                </td>
                                <td class="px-4 py-3 font-mono text-xs font-semibold">{{ e.current_value }}</td>
                                <td class="px-4 py-3 text-xs">
                                    <span
                                        :class="[
                                            'inline-flex items-center gap-1 rounded px-2 py-0.5 font-medium',
                                            e.telegram_status === 'sent'
                                                ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300'
                                                : e.telegram_status === 'failed'
                                                  ? 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300'
                                                  : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
                                        ]"
                                    >
                                        <CheckCircle2 v-if="e.telegram_status === 'sent'" class="h-3 w-3" />
                                        {{ e.telegram_status }}
                                    </span>
                                    <div v-if="e.telegram_error" class="mt-0.5 text-[11px] text-rose-500">{{ e.telegram_error }}</div>
                                </td>
                            </tr>
                            <tr v-if="events.data.length === 0">
                                <td colspan="5" class="px-4 py-8 text-center text-sm text-slate-500">Belum ada riwayat peringatan.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <Pagination :links="events.links" />
        </div>
    </AppLayout>
</template>
