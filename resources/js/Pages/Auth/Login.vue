<script setup>
import { computed } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { Lock, Shield, User } from 'lucide-vue-next';

const page = usePage();
const flashWarning = computed(() => page.props.flash?.warning);

const form = useForm({
    login: '',
    password: '',
    remember: true,
});

function submit() {
    form.post('/login', {
        onFinish: () => form.reset('password'),
    });
}
</script>

<template>
    <Head title="Masuk" />
    <div class="flex min-h-screen items-center justify-center bg-slate-100 px-4 py-12 dark:bg-slate-950">
        <div class="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-8 shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <div class="mb-6 flex flex-col items-center text-center">
                <div class="mb-3 flex h-12 w-12 items-center justify-center rounded-xl bg-blue-600 text-white shadow-sm">
                    <Shield class="h-6 w-6" />
                </div>
                <h1 class="text-2xl font-bold tracking-tight">NetWatch</h1>
                <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                    Monitoring &amp; Kontrol Jaringan MikroTik Internal
                </p>
            </div>

            <div
                v-if="flashWarning"
                class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-200"
            >
                {{ flashWarning }}
            </div>

            <div
                v-if="form.errors.login"
                class="mb-4 rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-sm text-rose-700 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-200"
            >
                {{ form.errors.login }}
            </div>

            <form class="space-y-4" @submit.prevent="submit">
                <div>
                    <label for="login" class="mb-1 block text-sm font-medium text-slate-700 dark:text-slate-300">
                        Email atau Username
                    </label>
                    <div class="relative">
                        <User class="pointer-events-none absolute top-2.5 left-3 h-4 w-4 text-slate-400" />
                        <input
                            id="login"
                            v-model="form.login"
                            type="text"
                            autocomplete="username"
                            placeholder="admin atau admin@netwatch.local"
                            class="w-full rounded-lg border border-slate-300 bg-white py-2 pr-3 pl-9 text-sm focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 focus:outline-none dark:border-slate-700 dark:bg-slate-800"
                            required
                        />
                    </div>
                </div>

                <div>
                    <label for="password" class="mb-1 block text-sm font-medium text-slate-700 dark:text-slate-300">
                        Kata Sandi
                    </label>
                    <div class="relative">
                        <Lock class="pointer-events-none absolute top-2.5 left-3 h-4 w-4 text-slate-400" />
                        <input
                            id="password"
                            v-model="form.password"
                            type="password"
                            autocomplete="current-password"
                            placeholder="••••••••"
                            class="w-full rounded-lg border border-slate-300 bg-white py-2 pr-3 pl-9 text-sm focus:border-blue-500 focus:ring-2 focus:ring-blue-500/20 focus:outline-none dark:border-slate-700 dark:bg-slate-800"
                            required
                        />
                    </div>
                    <p v-if="form.errors.password" class="mt-1 text-xs text-rose-600">{{ form.errors.password }}</p>
                </div>

                <label class="flex items-center gap-2 text-sm text-slate-600 dark:text-slate-400">
                    <input v-model="form.remember" type="checkbox" class="rounded border-slate-300 text-blue-600" />
                    <span>Ingat sesi saya di perangkat ini</span>
                </label>

                <button
                    type="submit"
                    :disabled="form.processing"
                    class="w-full rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white shadow-xs transition-colors hover:bg-blue-700 disabled:opacity-60"
                >
                    {{ form.processing ? 'Memverifikasi...' : 'Masuk ke Dashboard' }}
                </button>
            </form>

            <p class="mt-6 text-center text-xs text-slate-500 dark:text-slate-400">
                Akses terbatas khusus tim IT. Registrasi publik dinonaktifkan; akun dibuat oleh Administrator.
            </p>
        </div>
    </div>
</template>
