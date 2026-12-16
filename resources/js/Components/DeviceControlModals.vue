<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { AlertTriangle, Ban, Clock, Gauge, ShieldAlert, SlidersHorizontal, X } from 'lucide-vue-next';

const props = defineProps({
    mode: { type: String, default: null }, // 'limit' | 'block' | 'profile' | null
    device: { type: Object, default: null },
    isAdmin: { type: Boolean, default: false },
    technicianMaxBlockMinutes: { type: Number, default: 60 },
    accessProfileOptions: {
        type: Array,
        default: () => [
            {
                value: 'normal',
                label: 'Normal (Sesuai Kebijakan Router)',
                short_label: 'Normal',
                description: 'Tidak ada pembatasan aplikasi/situs tambahan dari NetWatch.',
            },
            {
                value: 'block_game_sosmed',
                label: 'Pola A: Blokir Game & Sosmed',
                short_label: 'Blokir Game & Sosmed',
                description: 'WhatsApp, Telegram, Google, & web kerja tetap lancar; YouTube, TikTok, Instagram, Facebook, & Game Online diblokir.',
            },
            {
                value: 'only_chat_google',
                label: 'Pola B: Hanya WA, Telegram & Google',
                short_label: 'Hanya WA/TG/Google',
                description: 'Hanya boleh LAN/HO, WhatsApp, Telegram, & Google (tanpa YouTube); semua situs, sosmed, game, & VPN lain diblokir total.',
            },
        ],
    },
});

const emit = defineEmits(['close']);
const confirmed = ref(false);

const limitForm = useForm({
    max_limit_up: '5M',
    max_limit_down: '10M',
    reason: '',
});

const blockForm = useForm({
    reason: '',
    duration_minutes: 30,
});

const profileForm = useForm({
    access_profile: 'normal',
    access_profile_schedule: 'always',
    reason: '',
});

watch(
    () => [props.mode, props.device],
    () => {
        confirmed.value = false;
        if (props.device) {
            limitForm.max_limit_up = props.device.bandwidth_limit_up || '5M';
            limitForm.max_limit_down = props.device.bandwidth_limit_down || '10M';
            limitForm.reason = '';
            blockForm.reason = '';
            blockForm.duration_minutes = props.isAdmin ? null : Math.min(30, props.technicianMaxBlockMinutes);
            profileForm.access_profile = props.device.recommended_access_profile || props.device.access_profile || 'normal';
            profileForm.access_profile_schedule = props.device.access_profile_schedule || 'always';
            profileForm.reason = props.device.access_profile_reason || '';
        }
    }
);

function onKeydown(e) {
    if (e.key === 'Escape' && props.mode && props.device) {
        emit('close');
    }
}

onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));

function submitLimit() {
    if (!props.device || !confirmed.value) return;
    limitForm.post(`/devices/${props.device.id}/limit`, {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}

function submitBlock() {
    if (!props.device || !confirmed.value) return;
    blockForm.post(`/devices/${props.device.id}/block`, {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}

function submitProfile() {
    if (!props.device || !confirmed.value) return;
    profileForm.post(`/devices/${props.device.id}/access-profile`, {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}
</script>

<template>
    <div
        v-if="mode && device"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4 backdrop-blur-xs"
        role="dialog"
        aria-modal="true"
        @click.self="emit('close')"
    >
        <div class="w-full max-w-lg rounded-xl border border-slate-200 bg-white p-6 shadow-xl dark:border-slate-700 dark:bg-slate-900">
            <div class="mb-4 flex items-start justify-between gap-3">
                <div class="flex items-center gap-2.5">
                    <div
                        :class="[
                            'flex h-10 w-10 items-center justify-center rounded-lg',
                            mode === 'limit'
                                ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/50 dark:text-amber-300'
                                : mode === 'profile'
                                  ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/50 dark:text-indigo-300'
                                  : 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300',
                        ]"
                    >
                        <Gauge v-if="mode === 'limit'" class="h-5 w-5" />
                        <SlidersHorizontal v-else-if="mode === 'profile'" class="h-5 w-5" />
                        <Ban v-else class="h-5 w-5" />
                    </div>
                    <div>
                        <h3 class="text-base font-semibold">
                            {{
                                mode === 'limit'
                                    ? 'Atur Batas Bandwidth (Simple Queue)'
                                    : mode === 'profile'
                                      ? 'Atur Profil Akses Aplikasi & Situs'
                                      : 'Blokir Akses Perangkat'
                            }}
                        </h3>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            {{ device.display_name || device.name }} ({{ device.ip_address }})
                        </p>
                    </div>
                </div>
                <button
                    type="button"
                    class="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-slate-800"
                    aria-label="Tutup dialog"
                    @click="emit('close')"
                >
                    <X class="h-5 w-5" />
                </button>
            </div>

            <div
                v-if="device.is_protected"
                class="mb-4 flex items-start gap-2.5 rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs text-rose-800 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-200"
            >
                <ShieldAlert class="mt-0.5 h-4 w-4 shrink-0" />
                <span>Perangkat ini berada dalam <strong>Daftar Proteksi</strong> (gateway/server/perangkat IT) sehingga tidak dapat dilimit atau diblokir.</span>
            </div>

            <template v-else>
                <div
                    v-if="device.simple_queue_group"
                    class="mb-4 flex items-start gap-2.5 rounded-lg border border-purple-200 bg-purple-50 p-3 text-xs text-purple-900 dark:border-purple-800/80 dark:bg-purple-950/50 dark:text-purple-200"
                >
                    <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0 text-purple-600 dark:text-purple-400" />
                    <span>
                        Perhatian: Perangkat ini terdaftar di Simple Queue MikroTik <strong>{{ device.simple_queue_group }}</strong>.
                        Pastikan pembatasan memang diperlukan agar tidak mengganggu perangkat VIP / prioritas.
                    </span>
                </div>

                <div
                    v-if="device.duplicate_routers && device.duplicate_routers.length > 0"
                    class="mb-4 flex items-start gap-2.5 rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-800/80 dark:bg-amber-950/50 dark:text-amber-200"
                >
                    <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400" />
                    <span>
                        Peringatan Duplikat IP: <strong>{{ device.ip_address }}</strong> juga terdaftar di
                        <strong>{{ device.duplicate_routers.map((r) => `${r.router_name} (${r.is_online ? 'Online' : 'Offline'})`).join(', ') }}</strong>.
                        Pastikan Anda menerapkan kontrol pada router utama yang benar (bisa dibersihkan di menu Laporan).
                    </span>
                </div>

                <!-- Limit Form -->
                <form v-if="mode === 'limit'" class="space-y-4" @submit.prevent="submitLimit">
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-700 dark:text-slate-300">Batas Upload</label>
                        <input
                            v-model="limitForm.max_limit_up"
                            type="text"
                            placeholder="contoh: 5M"
                            class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                            required
                        />
                        <p v-if="limitForm.errors.max_limit_up" class="mt-1 text-xs text-rose-600">{{ limitForm.errors.max_limit_up }}</p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-700 dark:text-slate-300">Batas Download</label>
                        <input
                            v-model="limitForm.max_limit_down"
                            type="text"
                            placeholder="contoh: 10M"
                            class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                            required
                        />
                        <p v-if="limitForm.errors.max_limit_down" class="mt-1 text-xs text-rose-600">{{ limitForm.errors.max_limit_down }}</p>
                    </div>
                </div>
                <p class="text-[11px] text-slate-500 dark:text-slate-400">Gunakan satuan MikroTik seperti <code>512k</code>, <code>2M</code>, atau <code>10M</code>.</p>

                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-700 dark:text-slate-300">Alasan / Catatan Audit</label>
                    <input
                        v-model="limitForm.reason"
                        type="text"
                        placeholder="Misal: Mengunduh file besar saat jam sibuk"
                        class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                    />
                </div>

                <label class="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                    <input v-model="confirmed" type="checkbox" class="mt-0.5 rounded border-amber-400" />
                    <span>Saya mengonfirmasi penerapan Simple Queue ke MikroTik. Perubahan ini akan tercatat di Audit Log permanen.</span>
                </label>

                <div class="flex justify-end gap-2 pt-2">
                    <button
                        type="button"
                        class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium hover:bg-slate-100 dark:border-slate-700 dark:hover:bg-slate-800"
                        @click="emit('close')"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        :disabled="!confirmed || limitForm.processing"
                        class="rounded-lg bg-amber-600 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-700 disabled:opacity-50"
                    >
                        {{ limitForm.processing ? 'Menerapkan...' : 'Terapkan Limit' }}
                    </button>
                </div>
            </form>

            <!-- Access Profile Form -->
            <form v-else-if="mode === 'profile'" class="space-y-4" @submit.prevent="submitProfile">
                <div class="space-y-2.5">
                    <label
                        v-for="opt in accessProfileOptions"
                        :key="opt.value"
                        :class="[
                            'flex cursor-pointer items-start gap-3 rounded-lg border p-3 transition',
                            profileForm.access_profile === opt.value
                                ? opt.value === 'only_chat_google'
                                    ? 'border-cyan-500 bg-cyan-50/70 dark:border-cyan-500 dark:bg-cyan-950/40'
                                    : opt.value === 'block_game_sosmed'
                                      ? 'border-indigo-500 bg-indigo-50/70 dark:border-indigo-500 dark:bg-indigo-950/40'
                                      : 'border-slate-500 bg-slate-50 dark:border-slate-500 dark:bg-slate-800/70'
                                : 'border-slate-200 hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800/40',
                        ]"
                    >
                        <input
                            v-model="profileForm.access_profile"
                            type="radio"
                            name="access_profile"
                            :value="opt.value"
                            class="mt-1 text-indigo-600 focus:ring-indigo-500"
                        />
                        <div class="min-w-0 flex-1">
                            <div class="text-sm font-semibold text-slate-800 dark:text-slate-100">{{ opt.label }}</div>
                            <p class="mt-0.5 text-xs text-slate-600 dark:text-slate-400">{{ opt.description }}</p>
                        </div>
                    </label>
                    <p v-if="profileForm.errors.access_profile" class="text-xs text-rose-600">{{ profileForm.errors.access_profile }}</p>
                </div>

                <!-- Work-hours automatic schedule toggle -->
                <div
                    v-if="profileForm.access_profile !== 'normal'"
                    class="rounded-lg border border-slate-200 bg-slate-50 p-3 dark:border-slate-700 dark:bg-slate-800/50"
                >
                    <div class="mb-2 flex items-center gap-1.5 text-xs font-semibold text-slate-700 dark:text-slate-200">
                        <Clock class="h-3.5 w-3.5 text-indigo-600 dark:text-indigo-400" />
                        <span>Jadwal Pemberlakuan Profil</span>
                    </div>
                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                        <label
                            :class="[
                                'flex cursor-pointer items-start gap-2 rounded-lg border px-2.5 py-2 text-xs transition',
                                profileForm.access_profile_schedule === 'always'
                                    ? 'border-indigo-500 bg-white dark:bg-slate-900'
                                    : 'border-slate-200 dark:border-slate-700',
                            ]"
                        >
                            <input v-model="profileForm.access_profile_schedule" type="radio" value="always" class="mt-0.5 text-indigo-600" />
                            <span>
                                <strong class="block">Selalu Aktif (24 Jam)</strong>
                                <span class="text-[11px] text-slate-500">Pembatasan berlaku terus-menerus.</span>
                            </span>
                        </label>
                        <label
                            :class="[
                                'flex cursor-pointer items-start gap-2 rounded-lg border px-2.5 py-2 text-xs transition',
                                profileForm.access_profile_schedule === 'work_hours'
                                    ? 'border-indigo-500 bg-white dark:bg-slate-900'
                                    : 'border-slate-200 dark:border-slate-700',
                            ]"
                        >
                            <input v-model="profileForm.access_profile_schedule" type="radio" value="work_hours" class="mt-0.5 text-indigo-600" />
                            <span>
                                <strong class="block">Otomatis Jam Kerja</strong>
                                <span class="text-[11px] text-slate-500">Aktif saat jam kerja router, longgar di luar jam kerja.</span>
                            </span>
                        </label>
                    </div>
                </div>

                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-700 dark:text-slate-300">Catatan / Alasan Audit (Opsional)</label>
                    <input
                        v-model="profileForm.reason"
                        type="text"
                        placeholder="Misal: PC Operasional gudang — cukup WA, Telegram, & Google"
                        class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                    />
                    <p v-if="profileForm.errors.reason" class="mt-1 text-xs text-rose-600">{{ profileForm.errors.reason }}</p>
                </div>

                <label class="flex items-start gap-2 rounded-lg border border-indigo-200 bg-indigo-50 p-3 text-xs text-indigo-900 dark:border-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-200">
                    <input v-model="confirmed" type="checkbox" class="mt-0.5 rounded border-indigo-400" />
                    <span>Saya mengonfirmasi pembaruan address-list profil akses di MikroTik. Perubahan ini akan tercatat di Audit Log permanen.</span>
                </label>

                <div class="flex justify-end gap-2 pt-2">
                    <button
                        type="button"
                        class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium hover:bg-slate-100 dark:border-slate-700 dark:hover:bg-slate-800"
                        @click="emit('close')"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        :disabled="!confirmed || profileForm.processing"
                        class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
                    >
                        {{ profileForm.processing ? 'Menerapkan...' : 'Terapkan Profil' }}
                    </button>
                </div>
            </form>

            <!-- Block Form -->
            <form v-else class="space-y-4" @submit.prevent="submitBlock">
                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-700 dark:text-slate-300">Alasan Pemblokiran *</label>
                    <input
                        v-model="blockForm.reason"
                        type="text"
                        placeholder="Misal: Penyalahgunaan bandwidth / game saat jam kerja"
                        class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                        required
                    />
                    <p v-if="blockForm.errors.reason" class="mt-1 text-xs text-rose-600">{{ blockForm.errors.reason }}</p>
                </div>

                <div>
                    <label class="mb-1 block text-xs font-medium text-slate-700 dark:text-slate-300">
                        Durasi Blokir (menit)
                        <span v-if="!isAdmin" class="text-rose-600">*Maks. {{ technicianMaxBlockMinutes }} menit (Teknisi)</span>
                        <span v-else class="text-slate-400">(kosongkan untuk permanen)</span>
                    </label>
                    <input
                        v-model.number="blockForm.duration_minutes"
                        type="number"
                        min="1"
                        :max="isAdmin ? 10080 : technicianMaxBlockMinutes"
                        :required="!isAdmin"
                        placeholder="Contoh: 30"
                        class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                    />
                    <p v-if="blockForm.errors.duration_minutes" class="mt-1 text-xs text-rose-600">{{ blockForm.errors.duration_minutes }}</p>
                </div>

                <label class="flex items-start gap-2 rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200">
                    <input v-model="confirmed" type="checkbox" class="mt-0.5 rounded border-rose-400" />
                    <span class="flex items-start gap-1.5">
                        <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                        <span>Perangkat akan langsung ditambahkan ke address-list blokir MikroTik dan dicatat di Audit Log.</span>
                    </span>
                </label>

                <div class="flex justify-end gap-2 pt-2">
                    <button
                        type="button"
                        class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium hover:bg-slate-100 dark:border-slate-700 dark:hover:bg-slate-800"
                        @click="emit('close')"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        :disabled="!confirmed || blockForm.processing"
                        class="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-700 disabled:opacity-50"
                    >
                        {{ blockForm.processing ? 'Memblokir...' : 'Blokir Perangkat' }}
                    </button>
                </div>
            </form>
            </template>
        </div>
    </div>
</template>
