<script setup>
import { ref, watch } from 'vue';
import { Head, router as inertiaRouter, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { AlertTriangle, Check, CheckCircle2, Copy, Lock, Play, Plug, Plus, Router as RouterIcon, Terminal, Trash2, XCircle } from 'lucide-vue-next';

const props = defineProps({
    routers: { type: Array, default: () => [] },
    router: { type: Object, required: true },
    detectedServerIp: { type: String, default: '' },
    setupScript: { type: String, required: true },
    testResults: { type: Object, default: null },
});

const copied = ref(false);
const creatingNew = ref(false);

function makeFormDefaults(src) {
    return {
        name: src.name || '',
        host: src.host || '',
        port: src.port || 8728,
        use_ssl: Boolean(src.use_ssl),
        is_active: src.is_active !== undefined ? Boolean(src.is_active) : true,
        read_username: '',
        read_password: '',
        write_username: '',
        write_password: '',
        wan_interface: src.wan_interface || 'ether1',
        wan_capacity_mbps: src.wan_capacity_mbps || 100,
        monitored_interfaces: src.monitored_interfaces || 'ether1',
        isp_ping_targets: src.isp_ping_targets || '8.8.8.8, 1.1.1.1',
        connection_read_limit: src.connection_read_limit || 500,
        polling_interval_seconds: src.polling_interval_seconds || 60,
        session_timeout_minutes: src.session_timeout_minutes || 5,
        technician_max_block_minutes: src.technician_max_block_minutes || 60,
        raw_retention_days: src.raw_retention_days || 30,
        aggregate_retention_months: src.aggregate_retention_months || 12,
    };
}

const form = useForm(makeFormDefaults(props.router));

watch(
    () => props.router,
    (next) => {
        creatingNew.value = false;
        Object.assign(form, makeFormDefaults(next));
    }
);

function startCreateNew() {
    creatingNew.value = true;
    Object.assign(
        form,
        makeFormDefaults({
            name: '',
            host: '',
            port: 8728,
            use_ssl: false,
            is_active: true,
            wan_interface: 'ether1',
            wan_capacity_mbps: 100,
            monitored_interfaces: 'ether1',
            isp_ping_targets: '8.8.8.8, 1.1.1.1',
        })
    );
}

function selectRouter(id) {
    creatingNew.value = false;
    inertiaRouter.get('/settings/router', { router_id: id }, { preserveScroll: true });
}

function save() {
    if (creatingNew.value) {
        form.post('/settings/router', {
            preserveScroll: true,
            onSuccess: () => {
                creatingNew.value = false;
            },
        });
        return;
    }

    const url = props.router.id ? `/settings/router/${props.router.id}` : '/settings/router';
    form.put(url, {
        preserveScroll: true,
        onSuccess: () => {
            form.read_username = '';
            form.read_password = '';
            form.write_username = '';
            form.write_password = '';
        },
    });
}

function testConnection(id) {
    const targetId = id || props.router.id;
    inertiaRouter.post(targetId ? `/settings/router/${targetId}/test` : '/settings/router/test', {}, { preserveScroll: true });
}

function pollNow(id) {
    const targetId = id || props.router.id;
    inertiaRouter.post(targetId ? `/settings/router/${targetId}/poll-now` : '/settings/router/poll-now', {}, { preserveScroll: true });
}

function deleteRouter(r) {
    if (!confirm(`Hapus MikroTik "${r.name}" (${r.host}) beserta seluruh data telemetrinya?`)) return;
    inertiaRouter.delete(`/settings/router/${r.id}`, { preserveScroll: true });
}

async function copyScript() {
    await navigator.clipboard.writeText(props.setupScript);
    copied.value = true;
    setTimeout(() => (copied.value = false), 2000);
}
</script>

<template>
    <Head title="Pengaturan Router MikroTik" />
    <AppLayout>
        <template #header>
            <h1 class="text-lg font-bold tracking-tight">Pengaturan Router MikroTik (Multi-RouterOS v6)</h1>
        </template>

        <div class="space-y-6">
            <!-- Registered Routers List -->
            <div class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="flex items-center gap-2 text-base font-semibold">
                            <RouterIcon class="h-4 w-4 text-blue-600" />
                            <span>Daftar MikroTik Terdaftar ({{ routers.length }})</span>
                        </h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Anda dapat menambahkan beberapa MikroTik untuk dipantau bersamaan atau dipilih satu per satu dari topbar.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-blue-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-blue-700"
                        @click="startCreateNew"
                    >
                        <Plus class="h-4 w-4" /> Tambah MikroTik Baru
                    </button>
                </div>

                <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                    <div
                        v-for="r in routers"
                        :key="r.id"
                        :class="[
                            'rounded-xl border p-4 transition-colors',
                            !creatingNew && router.id === r.id
                                ? 'border-blue-500 bg-blue-50/50 dark:border-blue-500 dark:bg-blue-950/30'
                                : 'border-slate-200 bg-slate-50/50 hover:border-slate-300 dark:border-slate-800 dark:bg-slate-800/30',
                        ]"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <button type="button" class="min-w-0 text-left" @click="selectRouter(r.id)">
                                <div class="truncate text-sm font-bold hover:text-blue-600 dark:hover:text-blue-400">{{ r.name }}</div>
                                <div class="font-mono text-xs text-slate-500">{{ r.host }}:{{ r.port }}</div>
                            </button>
                            <div class="flex shrink-0 items-center gap-1">
                                <span
                                    v-if="!r.is_active"
                                    class="rounded-full bg-slate-200 px-2 py-0.5 text-[10px] font-semibold text-slate-600 dark:bg-slate-700 dark:text-slate-300"
                                >
                                    Nonaktif
                                </span>
                                <span
                                    :class="[
                                        'rounded-full px-2 py-0.5 text-[10px] font-bold uppercase',
                                        r.status === 'online'
                                            ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300'
                                            : 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300',
                                    ]"
                                >
                                    {{ r.status }}
                                </span>
                            </div>
                        </div>

                        <div class="mt-2.5 flex flex-wrap items-center gap-2 text-[11px] text-slate-500 dark:text-slate-400">
                            <span>{{ r.online_devices_count }}/{{ r.devices_count }} perangkat</span>
                            <span>•</span>
                            <span :class="r.has_read_credentials ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600'">
                                Baca: {{ r.has_read_credentials ? 'OK' : 'Kosong' }}
                            </span>
                            <span>•</span>
                            <span :class="r.has_write_credentials ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-400'">
                                Tulis: {{ r.has_write_credentials ? 'OK' : 'Kosong' }}
                            </span>
                        </div>

                        <div class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-200/80 pt-2.5 dark:border-slate-700/60">
                            <div class="flex items-center gap-1.5">
                                <button
                                    type="button"
                                    class="rounded-md border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-semibold hover:bg-slate-100 dark:border-slate-700 dark:bg-slate-800"
                                    @click="selectRouter(r.id)"
                                >
                                    Edit
                                </button>
                                <button
                                    type="button"
                                    class="rounded-md border border-slate-300 bg-white px-2 py-1 text-[11px] font-medium hover:bg-slate-100 dark:border-slate-700 dark:bg-slate-800"
                                    @click="testConnection(r.id)"
                                >
                                    Tes
                                </button>
                                <button
                                    type="button"
                                    class="rounded-md border border-blue-200 bg-blue-50 px-2 py-1 text-[11px] font-semibold text-blue-700 hover:bg-blue-100 dark:border-blue-800 dark:bg-blue-950/60 dark:text-blue-300"
                                    @click="pollNow(r.id)"
                                >
                                    Poll
                                </button>
                            </div>
                            <button
                                v-if="routers.length > 1"
                                type="button"
                                class="rounded-md p-1 text-slate-400 hover:bg-rose-50 hover:text-rose-600 dark:hover:bg-rose-950/50"
                                title="Hapus router"
                                @click="deleteRouter(r)"
                            >
                                <Trash2 class="h-3.5 w-3.5" />
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Missing Read Credentials Warning -->
            <div
                v-if="!creatingNew && !router.has_read_credentials"
                class="flex items-start gap-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-200"
            >
                <AlertTriangle class="mt-0.5 h-5 w-5 shrink-0" />
                <div>
                    <div class="font-semibold">Kredensial API Baca (Monitoring) belum diatur untuk {{ router.name }}</div>
                    <p class="mt-0.5 text-xs">
                        Polling perangkat, traffic, dan aktivitas menggunakan <strong>User API Baca</strong>. Isi username &amp; password API Baca di bawah, simpan, lalu klik <strong>Tes Koneksi</strong> dan <strong>Jalankan Polling Sekarang</strong>.
                        <span v-if="detectedServerIp"> IP server aplikasi ini: <code class="font-mono font-semibold">{{ detectedServerIp }}</code> (pastikan diizinkan pada <code>Available From</code> di <code>/ip service api</code> MikroTik).</span>
                    </p>
                </div>
            </div>

            <!-- Connection Test Result Banner -->
            <div v-if="testResults" class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div
                    :class="[
                        'flex items-start gap-3 rounded-xl border p-4 text-sm',
                        testResults.read.ok
                            ? 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-200'
                            : 'border-rose-200 bg-rose-50 text-rose-900 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-200',
                    ]"
                >
                    <CheckCircle2 v-if="testResults.read.ok" class="mt-0.5 h-5 w-5 shrink-0" />
                    <XCircle v-else class="mt-0.5 h-5 w-5 shrink-0" />
                    <div>
                        <div class="font-semibold">Akses API Baca ({{ testResults.router_name }}) — {{ testResults.tested_at }}</div>
                        <p class="mt-0.5 text-xs">{{ testResults.read.message }}</p>
                        <p v-if="testResults.read.version" class="mt-0.5 text-xs opacity-80">
                            Identity: {{ testResults.read.identity }} • RouterOS {{ testResults.read.version }}
                        </p>
                    </div>
                </div>

                <div
                    :class="[
                        'flex items-start gap-3 rounded-xl border p-4 text-sm',
                        testResults.write.ok
                            ? 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-200'
                            : 'border-rose-200 bg-rose-50 text-rose-900 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-200',
                    ]"
                >
                    <CheckCircle2 v-if="testResults.write.ok" class="mt-0.5 h-5 w-5 shrink-0" />
                    <XCircle v-else class="mt-0.5 h-5 w-5 shrink-0" />
                    <div>
                        <div class="font-semibold">Akses API Tulis ({{ testResults.router_name }}) — {{ testResults.tested_at }}</div>
                        <p class="mt-0.5 text-xs">{{ testResults.write.message }}</p>
                    </div>
                </div>
            </div>

            <!-- Configuration Form (Create or Edit) -->
            <form class="space-y-6 rounded-xl border border-slate-200 bg-white p-6 dark:border-slate-800 dark:bg-slate-900" @submit.prevent="save">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-4 dark:border-slate-800">
                    <div>
                        <h2 class="text-base font-semibold">
                            {{ creatingNew ? 'Tambah MikroTik Baru' : `Edit Konfigurasi: ${router.name}` }}
                        </h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Kredensial disimpan terenkripsi dan tidak pernah ditampilkan ulang. Disarankan memakai port 8729 (api-ssl).
                        </p>
                    </div>
                    <div v-if="!creatingNew && router.id" class="flex flex-wrap gap-2">
                        <button
                            type="button"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 px-3.5 py-2 text-xs font-semibold hover:bg-slate-100 dark:border-slate-700 dark:hover:bg-slate-800"
                            @click="testConnection(router.id)"
                        >
                            <Plug class="h-3.5 w-3.5" /> Tes Koneksi
                        </button>
                        <button
                            type="button"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-blue-300 bg-blue-50 px-3.5 py-2 text-xs font-semibold text-blue-700 hover:bg-blue-100 dark:border-blue-800 dark:bg-blue-950/50 dark:text-blue-300"
                            @click="pollNow(router.id)"
                        >
                            <Play class="h-3.5 w-3.5" /> Jalankan Polling Sekarang
                        </button>
                    </div>
                    <button
                        v-else-if="creatingNew && routers.length > 0"
                        type="button"
                        class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium hover:bg-slate-100 dark:border-slate-700"
                        @click="selectRouter(routers[0].id)"
                    >
                        Batal Tambah
                    </button>
                </div>

                <div class="grid grid-cols-1 gap-4 md:grid-cols-4">
                    <div class="md:col-span-2">
                        <label class="mb-1 block text-xs font-medium">Nama Router</label>
                        <input v-model="form.name" type="text" placeholder="Contoh: MikroTik Cabang Jogja" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800" required />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Host / IP Router</label>
                        <input v-model="form.host" type="text" placeholder="172.31.x.x" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-mono text-sm dark:border-slate-700 dark:bg-slate-800" required />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Port API (8728 / 8729)</label>
                        <input v-model.number="form.port" type="number" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-mono text-sm dark:border-slate-700 dark:bg-slate-800" required />
                    </div>
                </div>

                <div class="flex flex-wrap gap-6">
                    <label class="inline-flex items-center gap-2 text-sm font-medium">
                        <input v-model="form.use_ssl" type="checkbox" class="rounded border-slate-300 text-blue-600" />
                        <span>Gunakan koneksi terenkripsi SSL/TLS (<code>api-ssl</code> port 8729)</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-sm font-medium">
                        <input v-model="form.is_active" type="checkbox" class="rounded border-slate-300 text-blue-600" />
                        <span>Router aktif dipantau (masuk jadwal polling &amp; dashboard)</span>
                    </label>
                </div>

                <!-- Separate Read & Write Credentials -->
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div class="space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-4 dark:border-slate-800 dark:bg-slate-800/40">
                        <div class="flex items-center justify-between">
                            <span class="text-sm font-semibold">User API Baca (Read-Only Monitoring)</span>
                            <span v-if="!creatingNew && router.has_read_credentials" class="inline-flex items-center gap-1 text-[11px] font-semibold text-emerald-600 dark:text-emerald-400">
                                <Lock class="h-3 w-3" /> Tersimpan
                            </span>
                        </div>
                        <input
                            v-model="form.read_username"
                            type="text"
                            autocomplete="off"
                            :placeholder="!creatingNew && router.has_read_credentials ? '(kosongkan jika tidak diubah)' : 'nw_read'"
                            class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900"
                        />
                        <input
                            v-model="form.read_password"
                            type="password"
                            autocomplete="new-password"
                            :placeholder="!creatingNew && router.has_read_credentials ? '(password terenkripsi tersimpan)' : 'Password API baca'"
                            class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900"
                        />
                    </div>

                    <div class="space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-4 dark:border-slate-800 dark:bg-slate-800/40">
                        <div class="flex items-center justify-between">
                            <span class="text-sm font-semibold">User API Tulis (Limit &amp; Blokir)</span>
                            <span v-if="!creatingNew && router.has_write_credentials" class="inline-flex items-center gap-1 text-[11px] font-semibold text-emerald-600 dark:text-emerald-400">
                                <Lock class="h-3 w-3" /> Tersimpan
                            </span>
                        </div>
                        <input
                            v-model="form.write_username"
                            type="text"
                            autocomplete="off"
                            :placeholder="!creatingNew && router.has_write_credentials ? '(kosongkan jika tidak diubah)' : 'nw_write'"
                            class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900"
                        />
                        <input
                            v-model="form.write_password"
                            type="password"
                            autocomplete="new-password"
                            :placeholder="!creatingNew && router.has_write_credentials ? '(password terenkripsi tersimpan)' : 'Password API tulis'"
                            class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900"
                        />
                    </div>
                </div>

                <!-- Interface, Polling, Policy & Retention Config -->
                <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                    <div>
                        <label class="mb-1 block text-xs font-medium">Interface WAN Utama (pisahkan koma jika Multi-WAN)</label>
                        <input v-model="form.wan_interface" type="text" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-mono text-sm dark:border-slate-700 dark:bg-slate-800" required />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Kapasitas Paket WAN (Mbps)</label>
                        <input v-model.number="form.wan_capacity_mbps" type="number" min="1" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800" required />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Interface Dipantau (pisahkan koma)</label>
                        <input v-model="form.monitored_interfaces" type="text" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-mono text-sm dark:border-slate-700 dark:bg-slate-800" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Target Ping ISP (pisahkan koma)</label>
                        <input v-model="form.isp_ping_targets" type="text" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-mono text-sm dark:border-slate-700 dark:bg-slate-800" required />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Batas Koneksi Dibaca / Siklus</label>
                        <input v-model.number="form.connection_read_limit" type="number" min="50" max="5000" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800" required />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Maks. Blokir Sementara Teknisi (menit)</label>
                        <input v-model.number="form.technician_max_block_minutes" type="number" min="5" max="1440" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800" required />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Timeout Sesi Domain (menit)</label>
                        <input v-model.number="form.session_timeout_minutes" type="number" min="1" max="60" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800" required />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Retensi Data Mentah &amp; Domain (hari)</label>
                        <input v-model.number="form.raw_retention_days" type="number" min="7" max="365" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800" required />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Retensi Agregat Traffic (bulan)</label>
                        <input v-model.number="form.aggregate_retention_months" type="number" min="1" max="60" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800" required />
                    </div>
                </div>

                <div class="flex justify-end">
                    <button
                        type="submit"
                        :disabled="form.processing"
                        class="rounded-lg bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50"
                    >
                        {{ form.processing ? 'Menyimpan...' : creatingNew ? 'Tambah MikroTik' : 'Simpan Pengaturan Router' }}
                    </button>
                </div>
            </form>

            <!-- Ready-to-Paste MikroTik RouterOS v6 Setup Script -->
            <div v-if="!creatingNew" class="rounded-xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                <div class="mb-3 flex items-center justify-between gap-3">
                    <div>
                        <h2 class="flex items-center gap-2 text-base font-semibold">
                            <Terminal class="h-4 w-4 text-slate-600 dark:text-slate-300" /> Script Persiapan MikroTik RouterOS v6 ({{ router.name }})
                        </h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Tempel script ini di Terminal Winbox/SSH untuk menyiapkan user API terpisah, redirect DNS, deteksi bypass DNS, dan aturan blokir.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold hover:bg-slate-100 dark:border-slate-700 dark:hover:bg-slate-800"
                        @click="copyScript"
                    >
                        <Check v-if="copied" class="h-3.5 w-3.5 text-emerald-600" />
                        <Copy v-else class="h-3.5 w-3.5" />
                        <span>{{ copied ? 'Disalin!' : 'Salin Script' }}</span>
                    </button>
                </div>
                <pre class="max-h-96 overflow-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-relaxed text-slate-100">{{ setupScript }}</pre>
            </div>
        </div>
    </AppLayout>
</template>
