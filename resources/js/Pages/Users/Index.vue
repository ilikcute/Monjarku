<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import SortableTh from '@/Components/SortableTh.vue';
import { useTableSort } from '@/composables/useTableSort';
import { Pencil, Plus, Trash2, X } from 'lucide-vue-next';

const props = defineProps({
    users: { type: Array, default: () => [] },
});

const usersSort = useTableSort(() => props.users, {
    columns: {
        name: { type: 'string' },
        email: { type: 'string' },
        role: { type: 'string' },
        is_active: { type: 'boolean', defaultDirection: 'desc' },
        last_login_at: { type: 'date', defaultDirection: 'desc' },
    },
});
const sortedUsers = usersSort.sortedRows;

const modalOpen = ref(false);
const editingUser = ref(null);

const form = useForm({
    name: '',
    username: '',
    email: '',
    password: '',
    role: 'teknisi',
    is_active: true,
});

function openCreate() {
    editingUser.value = null;
    form.reset();
    form.role = 'teknisi';
    form.is_active = true;
    modalOpen.value = true;
}

function openEdit(u) {
    editingUser.value = u;
    form.name = u.name;
    form.username = u.username || '';
    form.email = u.email;
    form.password = '';
    form.role = u.role;
    form.is_active = u.is_active;
    modalOpen.value = true;
}

function submit() {
    if (editingUser.value) {
        form.patch(`/users/${editingUser.value.id}`, {
            preserveScroll: true,
            onSuccess: () => (modalOpen.value = false),
        });
    } else {
        form.post('/users', {
            preserveScroll: true,
            onSuccess: () => (modalOpen.value = false),
        });
    }
}

function deleteUser(u) {
    if (!confirm(`Hapus akun pengguna "${u.name}"?`)) return;
    router.delete(`/users/${u.id}`, { preserveScroll: true });
}

function onKeydown(e) {
    if (e.key === 'Escape' && modalOpen.value) {
        modalOpen.value = false;
    }
}

onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
    <Head title="Manajemen Pengguna" />
    <AppLayout>
        <template #header>
            <div class="flex items-center justify-between gap-4">
                <h1 class="text-lg font-bold tracking-tight">Manajemen Pengguna &amp; Hak Akses</h1>
            </div>
        </template>

        <div class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-xs text-slate-500 dark:text-slate-400">
                    Admin memiliki akses penuh termasuk pengaturan MikroTik; Teknisi dapat memantau dashboard &amp; melakukan blokir sementara terbatas. Minimal 1 Admin aktif wajib tersedia.
                </p>
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700"
                    @click="openCreate"
                >
                    <Plus class="h-4 w-4" /> Tambah Pengguna
                </button>
            </div>

            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500 uppercase dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-400">
                            <tr>
                                <SortableTh column="name" :sorter="usersSort" class="px-4 py-3">Nama &amp; Username</SortableTh>
                                <SortableTh column="email" :sorter="usersSort" class="px-4 py-3">Email</SortableTh>
                                <SortableTh column="role" :sorter="usersSort" class="px-4 py-3">Peran</SortableTh>
                                <SortableTh column="is_active" :sorter="usersSort" class="px-4 py-3">Status</SortableTh>
                                <SortableTh column="last_login_at" :sorter="usersSort" class="px-4 py-3">Login Terakhir</SortableTh>
                                <th class="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="u in sortedUsers" :key="u.id">
                                <td class="px-4 py-3">
                                    <div class="font-semibold">{{ u.name }}</div>
                                    <div class="font-mono text-xs text-slate-400">@{{ u.username }}</div>
                                </td>
                                <td class="px-4 py-3 text-xs">{{ u.email }}</td>
                                <td class="px-4 py-3">
                                    <span
                                        :class="[
                                            'rounded-full px-2.5 py-0.5 text-xs font-semibold uppercase',
                                            u.role === 'admin'
                                                ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/50 dark:text-blue-300'
                                                : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300',
                                        ]"
                                    >
                                        {{ u.role }}
                                    </span>
                                </td>
                                <td class="px-4 py-3">
                                    <span
                                        :class="[
                                            'rounded-full px-2 py-0.5 text-xs font-semibold',
                                            u.is_active
                                                ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300'
                                                : 'bg-rose-100 text-rose-700 dark:bg-rose-900/50 dark:text-rose-300',
                                        ]"
                                    >
                                        {{ u.is_active ? 'Aktif' : 'Nonaktif' }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-xs text-slate-500">{{ u.last_login_at }}</td>
                                <td class="px-4 py-3 text-right">
                                    <div class="inline-flex items-center gap-1">
                                        <button
                                            type="button"
                                            class="rounded-md border border-slate-200 p-1.5 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300"
                                            title="Ubah pengguna"
                                            @click="openEdit(u)"
                                        >
                                            <Pencil class="h-3.5 w-3.5" />
                                        </button>
                                        <button
                                            type="button"
                                            class="rounded-md border border-rose-200 p-1.5 text-rose-600 hover:bg-rose-50 dark:border-rose-800 dark:hover:bg-rose-950/50"
                                            title="Hapus pengguna"
                                            @click="deleteUser(u)"
                                        >
                                            <Trash2 class="h-3.5 w-3.5" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Create / Edit User Modal -->
        <div
            v-if="modalOpen"
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4 backdrop-blur-xs"
            role="dialog"
            aria-modal="true"
            @click.self="modalOpen = false"
        >
            <div class="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-xl dark:border-slate-700 dark:bg-slate-900">
                <div class="mb-4 flex items-center justify-between">
                    <h3 class="text-base font-semibold">{{ editingUser ? 'Ubah Pengguna' : 'Tambah Pengguna Baru' }}</h3>
                    <button type="button" class="rounded p-1 text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-800" aria-label="Tutup dialog" @click="modalOpen = false">
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <form class="space-y-3.5" @submit.prevent="submit">
                    <div>
                        <label class="mb-1 block text-xs font-medium">Nama Lengkap</label>
                        <input v-model="form.name" type="text" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800" required />
                        <p v-if="form.errors.name" class="mt-1 text-xs text-rose-600">{{ form.errors.name }}</p>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="mb-1 block text-xs font-medium">Username</label>
                            <input v-model="form.username" type="text" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800" required />
                            <p v-if="form.errors.username" class="mt-1 text-xs text-rose-600">{{ form.errors.username }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium">Peran</label>
                            <select v-model="form.role" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800">
                                <option value="admin">Admin</option>
                                <option value="teknisi">Teknisi</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">Email</label>
                        <input v-model="form.email" type="email" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800" required />
                        <p v-if="form.errors.email" class="mt-1 text-xs text-rose-600">{{ form.errors.email }}</p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium">
                            Kata Sandi {{ editingUser ? '(kosongkan jika tidak diubah)' : '(min. 8 karakter)' }}
                        </label>
                        <input
                            v-model="form.password"
                            type="password"
                            :required="!editingUser"
                            class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800"
                        />
                        <p v-if="form.errors.password" class="mt-1 text-xs text-rose-600">{{ form.errors.password }}</p>
                    </div>
                    <label class="flex items-center gap-2 text-sm">
                        <input v-model="form.is_active" type="checkbox" class="rounded border-slate-300 text-blue-600" />
                        <span>Akun aktif (diizinkan login)</span>
                    </label>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm dark:border-slate-700" @click="modalOpen = false">Batal</button>
                        <button type="submit" :disabled="form.processing" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">
                            Simpan
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
