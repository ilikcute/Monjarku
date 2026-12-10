<script setup>
import { Link } from '@inertiajs/vue3';

defineProps({
    links: { type: Array, default: () => [] },
});
</script>

<template>
    <div v-if="links.length > 3" class="mt-4 flex flex-wrap items-center justify-end gap-1">
        <template v-for="(link, idx) in links" :key="idx">
            <span
                v-if="!link.url"
                class="rounded-lg px-3 py-1.5 text-xs text-slate-400 dark:text-slate-600"
                v-html="link.label"
            />
            <Link
                v-else
                :href="link.url"
                preserve-scroll
                :class="[
                    'rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors',
                    link.active
                        ? 'border-blue-600 bg-blue-600 text-white'
                        : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300 dark:hover:bg-slate-800',
                ]"
                v-html="link.label"
            />
        </template>
    </div>
</template>
