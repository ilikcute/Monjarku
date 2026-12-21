<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import DeviceControlModals from '@/Components/DeviceControlModals.vue';
import Pagination from '@/Components/Pagination.vue';
import SortableTh from '@/Components/SortableTh.vue';
import { useTableSort } from '@/composables/useTableSort';
import { Ban, Camera, CheckCircle, Cpu, Eye, Gauge, Layers, Monitor, Network, Pencil, Router as RouterIcon, Search, Server, Shield, ShieldAlert, SlidersHorizontal, Smartphone, Trash2, Wifi, X } from 'lucide-vue-next';

const props = defineProps({
    devices: { type: Object, required: true },
    duplicateIpCount: { type: Number, default: 0 },
    filters: { type: Object, required: true },
    technicianMaxBlockMinutes: { type: Number, default: 60 },
    accessProfileOptions: { type: Array, default: () => [] },
    deviceTypeOptions: { type: Array, default: () => [] },
});

const page = usePage();
const isAdmin = computed(() => Boolean(page.props.auth?.user?.is_admin));
const isMultiRouter = computed(() => Boolean(page.props.routerContext?.is_all));

const search = ref(props.filters.search || '');
const status = ref(props.filters.status || 'all');
const deviceType = ref(props.filters.device_type || 'all');
const sort = ref(props.filters.sort || 'bandwidth');

const modalMode = ref(null);
const modalDevice = ref(null);
const editingDevice = ref(null);

const editForm = useForm({
    custom_label: '',
    device_type: '',
    is_protected: false,
});

const devicesSort = useTableSort(() => props.devices.data, {
    columns: {
        display_name: { type: 'string' },
        ip_address: { type: 'ip' },
        is_online: { type: 'boolean', defaultDirection: 'desc' },
        total_bps: { type: 'number', defaultDirection: 'desc' },
        control: {
            getter: (d) => {
                if (d.is_blocked) return 4;
                if (d.access_profile === 'only_chat_google') return 3;
                if (d.access_profile === 'block_game_sosmed') return 2;
                return d.bandwidth_limit_down ? 1 : 0;
            },
            type: 'number',
            defaultDirection: 'desc',
        },
        last_seen_at: { type: 'date', defaultDirection: 'desc' },
    },
});
const sortedDevices = devicesSort.sortedRows;

function queueGroupBadgeClass(groupName) {
    const lower = String(groupName || '').toLowerCase();
    if (lower.includes('vip') || lower.includes('manager') || lower.includes('server') || lower.includes('prioritas')) {
        return 'border border-purple-200 bg-purple-50 text-purple-800 dark:border-purple-800/80 dark:bg-purple-950/60 dark:text-purple-200';
    }
    return 'border border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800/80 dark:bg-sky-950/60 dark:text-sky-200';
}

function isNetWatchManagedQueue(device) {
    return !device.queue_name || String(device.queue_name).toLowerCase().startsWith('netwatch-');
}

function deviceTypeIcon(type) {
    return (
        {
            computer: Monitor,
            phone: Smartphone,
            access_point: Wifi,
            switch: Network,
            router: RouterIcon,
            server: Server,
            cctv: Camera,
        }[type] || Cpu
    );
}

function deviceTypeBadgeClass(type, source) {
    const isEst = source === 'domain_estimate';
    const border = isEst ? 'border border-dashed' : 'border';
    const colors = {
        computer: 'border-slate-300 bg-slate-100 text-slate-700 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200',
        phone: 'border-teal-200 bg-teal-50 text-teal-800 dark:border-teal-800/80 dark:bg-teal-950/60 dark:text-teal-200',
        access_point: 'border-cyan-200 bg-cyan-50 text-cyan-800 dark:border-cyan-800/80 dark:bg-cyan-950/60 dark:text-cyan-200',
        switch: 'border-violet-200 bg-violet-50 text-violet-800 dark:border-violet-800/80 dark:bg-violet-950/60 dark:text-violet-200',
        router: 'border-indigo-200 bg-indigo-50 text-indigo-800 dark:border-indigo-800/80 dark:bg-indigo-950/60 dark:text-indigo-200',
        server: 'border-blue-200 bg-blue-50 text-blue-800 dark:border-blue-800/80 dark:bg-blue-950/60 dark:text-blue-200',
        cctv: 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/80 dark:bg-amber-950/60 dark:text-amber-200',
    };

    return `${border} ${colors[type] || 'border-slate-200 bg-slate-50 text-slate-600 dark:border-slate-700 dark:bg-slate-800/80 dark:text-slate-300'}`;
}

function applyFilters() {
    devicesSort.resetSort();
    router.get(
        '/devices',
        { search: search.value, status: status.value, device_type: deviceType.value, sort: sort.value },
        { preserveState: true, replace: true }
    );
}

function openEdit(device) {
    editingDevice.value = device;
    editForm.custom_label = device.custom_label || '';
    editForm.device_type = device.device_type_source === 'manual' ? device.device_type || '' : '';
    editForm.is_protected = device.is_protected;
}

function submitEdit() {
    if (!editingDevice.value) return;
    editForm.patch(`/devices/${editingDevice.value.id}`, {
        preserveScroll: true,
        onSuccess: () => {
            editingDevice.value = null;
        },
    });
}

function removeLimit(device) {
    if (!confirm(`Hapus batas bandwidth pada ${device.display_name} (${device.ip_address})?`)) return;
    router.delete(`/devices/${device.id}/limit`, { preserveScroll: true });
}

function unblock(device) {
    if (!confirm(`Izinkan kembali akses jaringan untuk ${device.display_name} (${device.ip_address})?`)) return;
    router.post(`/devices/${device.id}/unblock`, {}, { preserveScroll: true });
}

function onKeydown(e) {
    if (e.key === 'Escape' && editingDevice.value) {
        editingDevice.value = null;
    }
}

onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
    <Head title="Perangkat Terhubung" />
    <AppLayout>
        <template #header>
            <h1 class="text-lg font-bold tracking-tight">Daftar Perangkat Terhubung</h1>
        </template>

        <div class="space-y-4">
            <!-- Filter Bar -->
            <form
                class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900 md:flex-row md:items-center"
                @submit.prevent="applyFilters"
            >
                <div class="relative flex-1">
                    <Search class="pointer-events-none absolute top-2.5 left-3 h-4 w-4 text-slate-400" />
                    <input
                        v-model="search"
                        type="text"
                        placeholder="Cari IP, MAC, hostname, label, model, atau Simple Queue..."
                        class="w-full rounded-lg border border-slate-300 bg-white py-2 pr-3 pl-9 text-sm dark:border-slate-700 dark:bg-slate-800"
                    />
                </div>
                <select
                    v-model="deviceType"
                    class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                    aria-label="Filter jenis perangkat"
                    @change="applyFilters"
                >
                    <option value="all">Semua Jenis</option>
                    <option v-for="opt in deviceTypeOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
                    <option value="unknown">Belum Terdeteksi</option>
                </select>
                <select
                    v-model="status"
                    class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                    @change="applyFilters"
                >
                    <option value="all">Semua Status</option>
                    <option value="online">Online</option>
                    <option value="offline">Offline</option>
                    <option value="limited">Dilimit</option>
                    <option value="queued_group">Terdaftar di Simple Queue (VIP / Prioritas)</option>
                    <option value="isp_pinned">Pin Jalur ISP Khusus (FORCE-GMEDIA / ASTINET)</option>
                    <option value="duplicate_router">Duplikat Lintas Router ({{ duplicateIpCount }})</option>
                    <option value="restricted">Profil Akses Dibatasi (Pola A/B)</option>
                    <option value="block_game_sosmed">Pola A: Blokir Game &amp; Sosmed</option>
                    <option value="only_chat_google">Pola B: Hanya WA, Telegram &amp; Google</option>
                    <option value="blocked">Diblokir</option>
                    <option value="protected">Daftar Proteksi</option>
                </select>
                <select
                    v-model="sort"
                    class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                    @change="applyFilters"
                >
                    <option value="bandwidth">Urutkan: Bandwidth Terbesar</option>
                    <option value="ip">Urutkan: Alamat IP</option>
                    <option value="hostname">Urutkan: Hostname</option>
                    <option value="last_seen">Urutkan: Terakhir Terlihat</option>
                </select>
                <button
                    type="submit"
                    class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700"
                >
                    Filter
                </button>
            </form>

            <!-- Devices Table -->
            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400">
                            <tr>
                                <SortableTh column="display_name" :sorter="devicesSort" class="px-4 py-3">Perangkat / Label</SortableTh>
                                <SortableTh column="ip_address" :sorter="devicesSort" class="px-4 py-3">IP &amp; MAC</SortableTh>
                                <SortableTh column="is_online" :sorter="devicesSort" class="px-4 py-3">Status</SortableTh>
                                <SortableTh column="total_bps" :sorter="devicesSort" class="px-4 py-3">Traffic Saat Ini</SortableTh>
                                <SortableTh column="control" :sorter="devicesSort" class="px-4 py-3">Kontrol &amp; Profil Akses</SortableTh>
                                <SortableTh column="last_seen_at" :sorter="devicesSort" class="px-4 py-3">Terakhir Terlihat</SortableTh>
                                <th class="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="d in sortedDevices" :key="d.id" class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center gap-1.5 font-semibold">
                                        <span>{{ d.display_name }}</span>
                                        <span
                                            v-if="isMultiRouter && d.router_name"
                                            class="rounded bg-blue-50 px-1.5 py-0.5 text-[10px] font-semibold text-blue-700 dark:bg-blue-950/60 dark:text-blue-300"
                                        >
                                            {{ d.router_name }}
                                        </span>
                                        <Shield
                                            v-if="d.is_protected"
                                            class="h-3.5 w-3.5 text-blue-600 dark:text-blue-400"
                                            title="Perangkat dilindungi (tidak bisa diblokir/dilimit)"
                                        />
                                    </div>
                                    <div class="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400">
                                        <span
                                            v-if="d.device_type_label"
                                            :class="['inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-[10px] font-semibold', deviceTypeBadgeClass(d.device_type, d.device_type_source)]"
                                            :title="`Sumber: ${d.device_type_source_label || '-'}${d.device_model ? ` • Model: ${d.device_model}` : ''}`"
                                        >
                                            <component :is="deviceTypeIcon(d.device_type)" class="h-3 w-3 shrink-0" />
                                            {{ d.device_type_source === 'domain_estimate' ? `~${d.device_type_label}` : d.device_type_label }}
                                        </span>
                                        <span
                                            v-if="d.device_model"
                                            class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[10px] text-slate-600 dark:bg-slate-800 dark:text-slate-300"
                                            :title="`Model perangkat (LLDP/MNDP): ${d.device_model}`"
                                        >
                                            {{ d.device_model }}
                                        </span>
                                        <span>Hostname: {{ d.hostname }}</span>
                                        <span
                                            v-if="d.simple_queue_group"
                                            :class="['inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-[10px] font-semibold', queueGroupBadgeClass(d.simple_queue_group)]"
                                            :title="`Terdaftar di Simple Queue MikroTik: ${d.simple_queue_group}`"
                                        >
                                            <Layers class="h-3 w-3 shrink-0" /> {{ d.simple_queue_group }}
                                        </span>
                                        <span
                                            v-if="d.isp_pin_list"
                                            class="inline-flex items-center gap-1 rounded border border-teal-200 bg-teal-50 px-1.5 py-0.5 text-[10px] font-semibold text-teal-800 dark:border-teal-800/80 dark:bg-teal-950/60 dark:text-teal-200"
                                            :title="`Jalur internet di-pin khusus lewat address-list MikroTik: ${d.isp_pin_list}`"
                                        >
                                            <RouterIcon class="h-3 w-3 shrink-0" /> {{ d.isp_pin_list }}
                                        </span>
                                    </div>
                                </td>
                                <td class="px-4 py-3 font-mono text-xs">
                                    <div class="flex flex-wrap items-center gap-1.5 font-semibold text-slate-800 dark:text-slate-200">
                                        <span>{{ d.ip_address }}</span>
                                        <span
                                            v-if="d.duplicate_routers && d.duplicate_routers.length > 0"
                                            class="inline-flex rounded bg-amber-100 px-1.5 py-0.5 font-sans text-[10px] font-semibold text-amber-800 dark:bg-amber-900/60 dark:text-amber-200"
                                            :title="`Juga terdaftar di: ${d.duplicate_routers.map((r) => `${r.router_name} (${r.is_online ? 'Online' : 'Offline'}: ${(r.tags || []).join(', ')})`).join('; ')}`"
                                        >
                                            Duplikat ({{ d.duplicate_routers.length + 1 }} router)
                                        </span>
                                    </div>
                                    <div class="text-slate-400">{{ d.mac_address }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap items-center gap-1">
                                        <span
                                            :class="[
                                                'inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold',
                                                d.is_online
                                                    ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300'
                                                    : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
                                            ]"
                                        >
                                            {{ d.is_online ? 'Online' : 'Offline' }}
                                        </span>
                                        <span
                                            v-if="d.dns_bypass_suspected"
                                            class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-800 dark:bg-amber-900/50 dark:text-amber-300"
                                        >
                                            <ShieldAlert class="h-3 w-3" /> Bypass DNS
                                        </span>
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-xs">
                                    <div class="font-semibold text-blue-600 dark:text-blue-400">↓ {{ d.download_formatted }}</div>
                                    <div class="text-emerald-600 dark:text-emerald-400">↑ {{ d.upload_formatted }}</div>
                                </td>
                                <td class="px-4 py-3 text-xs">
                                    <div class="space-y-1">
                                        <div v-if="d.is_blocked" class="space-y-0.5">
                                            <span class="inline-flex rounded bg-rose-100 px-1.5 py-0.5 font-semibold text-rose-700 dark:bg-rose-900/50 dark:text-rose-300">
                                                Diblokir
                                            </span>
                                            <div v-if="d.blocked_until" class="text-[11px] text-slate-500">s/d {{ d.blocked_until }}</div>
                                            <div v-if="d.block_reason" class="text-[11px] text-slate-400">{{ d.block_reason }}</div>
                                        </div>

                                        <div v-if="d.access_profile && d.access_profile !== 'normal'" class="space-y-0.5">
                                            <span
                                                :class="[
                                                    'inline-flex rounded px-1.5 py-0.5 font-semibold',
                                                    d.access_profile === 'only_chat_google'
                                                        ? 'bg-cyan-100 text-cyan-800 dark:bg-cyan-900/50 dark:text-cyan-300'
                                                        : 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900/50 dark:text-indigo-300',
                                                ]"
                                                :title="d.access_profile_reason || d.access_profile_label"
                                            >
                                                {{ d.access_profile_label }}
                                            </span>
                                            <div v-if="d.access_profile_schedule === 'work_hours'" class="text-[11px] font-medium text-indigo-600 dark:text-indigo-400">
                                                Jam Kerja • {{ d.access_profile_enforced ? 'Aktif' : 'Longgar (Luar Jam)' }}
                                            </div>
                                            <div v-if="d.access_profile_reason" class="text-[11px] text-slate-400">{{ d.access_profile_reason }}</div>
                                        </div>

                                        <div v-if="d.simple_queue_group" class="flex items-center gap-1">
                                            <span
                                                :class="['inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-[11px] font-semibold', queueGroupBadgeClass(d.simple_queue_group)]"
                                                title="Grup Simple Queue aktif di MikroTik"
                                            >
                                                <Layers class="h-3 w-3 shrink-0" /> {{ d.simple_queue_group }}
                                            </span>
                                        </div>

                                        <div v-if="d.bandwidth_limit_down" class="flex items-center gap-1.5">
                                            <span class="rounded bg-amber-100 px-1.5 py-0.5 font-semibold text-amber-800 dark:bg-amber-900/50 dark:text-amber-300">
                                                ↑{{ d.bandwidth_limit_up }} / ↓{{ d.bandwidth_limit_down }}
                                            </span>
                                            <button
                                                v-if="isAdmin && isNetWatchManagedQueue(d)"
                                                type="button"
                                                class="text-slate-400 hover:text-rose-600"
                                                title="Hapus limit"
                                                @click="removeLimit(d)"
                                            >
                                                <Trash2 class="h-3.5 w-3.5" />
                                            </button>
                                        </div>

                                        <div v-if="d.isp_pin_list" class="flex items-center gap-1">
                                            <span
                                                class="inline-flex items-center gap-1 rounded border border-teal-200 bg-teal-50 px-1.5 py-0.5 text-[11px] font-semibold text-teal-800 dark:border-teal-800/80 dark:bg-teal-950/60 dark:text-teal-200"
                                                :title="`Trafik keluar dikunci ke ISP khusus (${d.isp_pin_list}) dengan failover otomatis`"
                                            >
                                                <RouterIcon class="h-3 w-3 shrink-0" /> Pin: {{ d.isp_pin_list }}
                                            </span>
                                        </div>

                                        <span
                                            v-if="!d.is_blocked && (!d.access_profile || d.access_profile === 'normal') && !d.bandwidth_limit_down && !d.simple_queue_group && !d.isp_pin_list"
                                            class="text-slate-400"
                                        >
                                            Tanpa batas
                                        </span>
                                    </div>
                                </td>
                                <td class="px-4 py-3 text-xs text-slate-500 dark:text-slate-400">{{ d.last_seen_at }}</td>
                                <td class="px-4 py-3 text-right">
                                    <div class="inline-flex items-center gap-1">
                                        <Link
                                            :href="`/activities/device/${d.id}`"
                                            class="rounded-md border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
                                            title="Aktivitas domain perangkat"
                                        >
                                            <Eye class="h-3.5 w-3.5" />
                                        </Link>
                                        <button
                                            v-if="isAdmin"
                                            type="button"
                                            class="rounded-md border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
                                            title="Beri label / proteksi"
                                            @click="openEdit(d)"
                                        >
                                            <Pencil class="h-3.5 w-3.5" />
                                        </button>
                                        <button
                                            v-if="isAdmin && !d.is_protected"
                                            type="button"
                                            class="rounded-md border border-indigo-200 bg-indigo-50 p-1.5 text-indigo-700 hover:bg-indigo-100 dark:border-indigo-800 dark:bg-indigo-950/50 dark:text-indigo-300"
                                            title="Atur profil akses (Pola A / Pola B)"
                                            @click="
                                                modalMode = 'profile';
                                                modalDevice = d;
                                            "
                                        >
                                            <SlidersHorizontal class="h-3.5 w-3.5" />
                                        </button>
                                        <button
                                            v-if="isAdmin && !d.is_protected"
                                            type="button"
                                            class="rounded-md border border-amber-200 bg-amber-50 p-1.5 text-amber-700 hover:bg-amber-100 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-300"
                                            title="Limit bandwidth"
                                            @click="
                                                modalMode = 'limit';
                                                modalDevice = d;
                                            "
                                        >
                                            <Gauge class="h-3.5 w-3.5" />
                                        </button>
                                        <button
                                            v-if="!d.is_blocked && !d.is_protected"
                                            type="button"
                                            class="rounded-md border border-rose-200 bg-rose-50 p-1.5 text-rose-700 hover:bg-rose-100 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-300"
                                            title="Blokir perangkat"
                                            @click="
                                                modalMode = 'block';
                                                modalDevice = d;
                                            "
                                        >
                                            <Ban class="h-3.5 w-3.5" />
                                        </button>
                                        <button
                                            v-if="d.is_blocked && isAdmin"
                                            type="button"
                                            class="rounded-md border border-emerald-200 bg-emerald-50 p-1.5 text-emerald-700 hover:bg-emerald-100 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300"
                                            title="Izinkan kembali"
                                            @click="unblock(d)"
                                        >
                                            <CheckCircle class="h-3.5 w-3.5" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="devices.data.length === 0">
                                <td colspan="7" class="px-4 py-8 text-center text-sm text-slate-500">Tidak ada perangkat yang cocok dengan filter.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <Pagination :links="devices.links" />
        </div>

        <!-- Edit Label & Protection Modal (Admin) -->
        <div
            v-if="editingDevice"
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4 backdrop-blur-xs"
            role="dialog"
            aria-modal="true"
            @click.self="editingDevice = null"
        >
            <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-xl dark:border-slate-700 dark:bg-slate-900">
                <div class="mb-4 flex items-center justify-between">
                    <h3 class="text-base font-semibold">Edit Label &amp; Proteksi Perangkat</h3>
                    <button type="button" class="rounded p-1 text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-800" aria-label="Tutup dialog" @click="editingDevice = null">
                        <X class="h-5 w-5" />
                    </button>
                </div>
                <form class="space-y-4" @submit.prevent="submitEdit">
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-700 dark:text-slate-300">Label / Nama Perangkat</label>
                        <input
                            v-model="editForm.custom_label"
                            type="text"
                            placeholder="Contoh: Laptop Bu Ani (Keuangan)"
                            class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                        />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-700 dark:text-slate-300">Jenis Perangkat</label>
                        <select
                            v-model="editForm.device_type"
                            class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                        >
                            <option value="">Otomatis (Deteksi Neighbor / Label MikroTik / Domain)</option>
                            <option v-for="opt in deviceTypeOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
                        </select>
                        <p class="mt-1 text-[11px] text-slate-500 dark:text-slate-400">
                            Pilihan manual tidak akan ditimpa saat polling otomatis.
                        </p>
                    </div>
                    <label class="flex items-start gap-2.5 rounded-lg border border-blue-200 bg-blue-50 p-3 text-xs text-blue-900 dark:border-blue-800 dark:bg-blue-950/40 dark:text-blue-200">
                        <input v-model="editForm.is_protected" type="checkbox" class="mt-0.5 rounded border-blue-400" />
                        <span>Masukkan ke <strong>Daftar Proteksi</strong> (gateway, server penting, atau perangkat IT agar tidak bisa diblokir/dilimit secara tidak sengaja).</span>
                    </label>
                    <div class="flex justify-end gap-2">
                        <button type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm dark:border-slate-700" @click="editingDevice = null">Batal</button>
                        <button type="submit" :disabled="editForm.processing" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">
                            Simpan
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <DeviceControlModals
            :mode="modalMode"
            :device="modalDevice"
            :is-admin="isAdmin"
            :technician-max-block-minutes="technicianMaxBlockMinutes"
            :access-profile-options="accessProfileOptions"
            @close="modalMode = null"
        />
    </AppLayout>
</template>
