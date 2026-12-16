<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useUiStore } from '@/stores/ui';
import {
    Activity,
    BarChart3,
    Bell,
    FileSpreadsheet,
    Globe,
    Laptop,
    LayoutDashboard,
    LogOut,
    Menu,
    Moon,
    Router as RouterIcon,
    ScrollText,
    Shield,
    Sun,
    Users,
    Wifi,
    WifiOff,
    X,
} from 'lucide-vue-next';

const page = usePage();
const ui = useUiStore();

const user = computed(() => page.props.auth?.user);
const isAdmin = computed(() => Boolean(user.value?.is_admin));
const routerContext = computed(() => page.props.routerContext);
const flash = computed(() => page.props.flash || {});
const dismissedFlash = ref(false);
watch(flash, () => {
    dismissedFlash.value = false;
});
const currentPath = computed(() => page.url.split('?')[0]);

function switchRouter(e) {
    router.post('/routers/switch', { selection: String(e.target.value) }, { preserveScroll: true });
}

const navGroups = computed(() => [
    {
        label: 'Pemantauan',
        items: [
            { name: 'Dashboard', href: '/', icon: LayoutDashboard },
            { name: 'Perangkat Terhubung', href: '/devices', icon: Laptop },
            { name: 'Analisis Bandwidth', href: '/bandwidth', icon: BarChart3 },
            { name: 'Aktivitas Pengguna', href: '/activities', icon: Globe },
            { name: 'Pemantauan ISP', href: '/isp', icon: Activity },
        ],
    },
    {
        label: 'Operasional & Laporan',
        items: [
            { name: 'Alert & Telegram', href: '/alerts', icon: Bell, badge: routerContext.value?.recent_alerts_24h || 0 },
            { name: 'Laporan & Ekspor', href: '/reports', icon: FileSpreadsheet },
            { name: 'Audit Log', href: '/audit-logs', icon: ScrollText },
        ],
    },
    ...(isAdmin.value
        ? [
              {
                  label: 'Administrasi',
                  items: [
                      { name: 'Pengaturan Router', href: '/settings/router', icon: RouterIcon },
                      { name: 'Manajemen Pengguna', href: '/users', icon: Users },
                  ],
              },
          ]
        : []),
]);

function isActive(href) {
    if (href === '/') {
        return currentPath.value === '/';
    }
    return currentPath.value === href || currentPath.value.startsWith(`${href}/`);
}

function logout() {
    router.post('/logout');
}
</script>

<template>
    <div class="min-h-screen bg-slate-50 text-slate-900 dark:bg-slate-950 dark:text-slate-100">
        <!-- Mobile backdrop -->
        <div
            v-if="ui.sidebarOpen"
            class="fixed inset-0 z-40 bg-slate-900/60 backdrop-blur-xs lg:hidden"
            @click="ui.sidebarOpen = false"
        />

        <!-- Sidebar -->
        <aside
            :class="[
                'fixed inset-y-0 left-0 z-50 flex w-64 flex-col border-r border-slate-200 bg-white transition-transform duration-200 dark:border-slate-800 dark:bg-slate-900 lg:translate-x-0',
                ui.sidebarOpen ? 'translate-x-0' : '-translate-x-full',
            ]"
        >
            <div class="flex h-16 items-center justify-between border-b border-slate-200 px-5 dark:border-slate-800">
                <Link href="/" class="flex items-center gap-2.5">
                    <div class="flex h-9 w-9 items-center justify-center rounded-lg bg-blue-600 text-white shadow-xs">
                        <Shield class="h-5 w-5" />
                    </div>
                    <div>
                        <div class="text-base font-bold tracking-tight">NetWatch</div>
                        <div class="text-[11px] text-slate-500 dark:text-slate-400">Kontrol Jaringan MikroTik</div>
                    </div>
                </Link>
                <button
                    type="button"
                    class="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800 lg:hidden"
                    aria-label="Tutup menu"
                    @click="ui.sidebarOpen = false"
                >
                    <X class="h-5 w-5" />
                </button>
            </div>

            <nav class="flex-1 space-y-5 overflow-y-auto px-3 py-4">
                <div v-for="group in navGroups" :key="group.label">
                    <div class="mb-1.5 px-3 text-[11px] font-semibold tracking-wider text-slate-400 uppercase dark:text-slate-500">
                        {{ group.label }}
                    </div>
                    <div class="space-y-0.5">
                        <Link
                            v-for="item in group.items"
                            :key="item.href"
                            :href="item.href"
                            :class="[
                                'flex items-center justify-between rounded-lg px-3 py-2 text-sm font-medium transition-colors',
                                isActive(item.href)
                                    ? 'bg-blue-50 text-blue-700 dark:bg-blue-950/60 dark:text-blue-300'
                                    : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-300 dark:hover:bg-slate-800 dark:hover:text-white',
                            ]"
                            @click="ui.sidebarOpen = false"
                        >
                            <span class="flex items-center gap-2.5">
                                <component :is="item.icon" class="h-4 w-4 shrink-0" />
                                <span>{{ item.name }}</span>
                            </span>
                            <span
                                v-if="item.badge > 0"
                                class="rounded-full bg-rose-100 px-2 py-0.5 text-[11px] font-semibold text-rose-700 dark:bg-rose-900/50 dark:text-rose-300"
                            >
                                {{ item.badge }}
                            </span>
                        </Link>
                    </div>
                </div>
            </nav>

            <!-- User Footer -->
            <div class="border-t border-slate-200 p-3 dark:border-slate-800">
                <div class="flex items-center justify-between gap-2 rounded-lg bg-slate-50 p-2.5 dark:bg-slate-800/60">
                    <div class="min-w-0">
                        <div class="truncate text-sm font-semibold">{{ user?.name }}</div>
                        <div class="flex items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400">
                            <span
                                :class="[
                                    'inline-flex rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase',
                                    isAdmin
                                        ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/60 dark:text-blue-300'
                                        : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/60 dark:text-emerald-300',
                                ]"
                            >
                                {{ isAdmin ? 'Admin' : 'Teknisi' }}
                            </span>
                        </div>
                    </div>
                    <button
                        type="button"
                        class="rounded-lg p-2 text-slate-500 hover:bg-rose-50 hover:text-rose-600 dark:hover:bg-rose-950/50 dark:hover:text-rose-400"
                        title="Keluar"
                        aria-label="Keluar"
                        @click="logout"
                    >
                        <LogOut class="h-4 w-4" />
                    </button>
                </div>
            </div>
        </aside>

        <!-- Main Column -->
        <div class="flex min-h-screen flex-col lg:pl-64">
            <!-- Topbar -->
            <header class="sticky top-0 z-30 flex h-16 items-center justify-between gap-4 border-b border-slate-200 bg-white/90 px-4 backdrop-blur-sm dark:border-slate-800 dark:bg-slate-900/90 sm:px-6">
                <div class="flex items-center gap-3">
                    <button
                        type="button"
                        class="rounded-lg p-2 text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800 lg:hidden"
                        aria-label="Buka menu"
                        @click="ui.sidebarOpen = true"
                    >
                        <Menu class="h-5 w-5" />
                    </button>
                    <slot name="header">
                        <h1 class="text-lg font-semibold">NetWatch</h1>
                    </slot>
                </div>

                <div class="flex items-center gap-2.5">
                    <!-- Multi-MikroTik Context Switcher -->
                    <div v-if="routerContext && routerContext.total_count > 0" class="flex items-center gap-2">
                        <div
                            v-if="routerContext.total_count > 1"
                            class="flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 dark:border-slate-700 dark:bg-slate-800"
                        >
                            <Wifi
                                v-if="routerContext.online_count === routerContext.total_count"
                                class="h-3.5 w-3.5 shrink-0 text-emerald-600 dark:text-emerald-400"
                            />
                            <WifiOff v-else class="h-3.5 w-3.5 shrink-0 text-rose-600 dark:text-rose-400" />
                            <select
                                :value="String(routerContext.selection)"
                                class="max-w-52 bg-transparent text-xs font-semibold text-slate-800 focus:outline-none dark:text-slate-100"
                                aria-label="Pilih MikroTik yang dipantau"
                                @change="switchRouter"
                            >
                                <option value="all" class="bg-white text-slate-900 dark:bg-slate-900 dark:text-slate-100">
                                    Semua MikroTik ({{ routerContext.online_count }}/{{ routerContext.total_count }} Online)
                                </option>
                                <option
                                    v-for="r in routerContext.routers"
                                    :key="r.id"
                                    :value="String(r.id)"
                                    class="bg-white text-slate-900 dark:bg-slate-900 dark:text-slate-100"
                                >
                                    {{ r.name }} ({{ r.status === 'online' ? 'Online' : 'Offline' }})
                                </option>
                            </select>
                        </div>

                        <div
                            v-else
                            :class="[
                                'hidden items-center gap-2 rounded-full border px-3 py-1 text-xs font-medium sm:flex',
                                routerContext.routers[0]?.status === 'online'
                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300'
                                    : 'border-rose-200 bg-rose-50 text-rose-700 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-300',
                            ]"
                        >
                            <Wifi v-if="routerContext.routers[0]?.status === 'online'" class="h-3.5 w-3.5" />
                            <WifiOff v-else class="h-3.5 w-3.5" />
                            <span>
                                {{ routerContext.routers[0]?.name }}:
                                {{ routerContext.routers[0]?.status === 'online' ? 'Online' : 'Offline' }}
                            </span>
                        </div>
                    </div>

                    <button
                        type="button"
                        class="rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-100 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
                        :title="ui.darkMode ? 'Mode Terang' : 'Mode Gelap'"
                        aria-label="Ganti tema tampilan"
                        @click="ui.toggleDarkMode()"
                    >
                        <Sun v-if="ui.darkMode" class="h-4 w-4" />
                        <Moon v-else class="h-4 w-4" />
                    </button>
                </div>
            </header>

            <!-- Flash Notifications -->
            <div v-if="!dismissedFlash && (flash.success || flash.error || flash.warning)" class="space-y-2 px-4 pt-4 sm:px-6">
                <div
                    v-if="flash.success"
                    class="flex items-start justify-between gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-200"
                >
                    <span>{{ flash.success }}</span>
                    <button type="button" class="shrink-0 rounded p-0.5 opacity-70 hover:opacity-100" aria-label="Tutup notifikasi" @click="dismissedFlash = true">
                        <X class="h-4 w-4" />
                    </button>
                </div>
                <div
                    v-if="flash.error"
                    class="flex items-start justify-between gap-3 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-200"
                >
                    <span>{{ flash.error }}</span>
                    <button type="button" class="shrink-0 rounded p-0.5 opacity-70 hover:opacity-100" aria-label="Tutup notifikasi" @click="dismissedFlash = true">
                        <X class="h-4 w-4" />
                    </button>
                </div>
                <div
                    v-if="flash.warning"
                    class="flex items-start justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-200"
                >
                    <span>{{ flash.warning }}</span>
                    <button type="button" class="shrink-0 rounded p-0.5 opacity-70 hover:opacity-100" aria-label="Tutup notifikasi" @click="dismissedFlash = true">
                        <X class="h-4 w-4" />
                    </button>
                </div>
            </div>

            <!-- Page Content -->
            <main class="flex-1 p-4 sm:p-6">
                <slot />
            </main>
        </div>
    </div>
</template>
