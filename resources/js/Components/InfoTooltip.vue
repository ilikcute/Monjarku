<script setup>
import { HelpCircle } from 'lucide-vue-next';

defineProps({
    text: { type: String, required: true },
});
</script>

<template>
    <span class="group relative inline-flex items-center align-middle">
        <button
            type="button"
            class="inline-flex cursor-help rounded text-slate-400 transition-colors hover:text-blue-500 focus:text-blue-500 focus:ring-2 focus:ring-blue-500/40 focus:outline-none"
            :aria-label="text"
        >
            <HelpCircle class="h-3.5 w-3.5" />
        </button>
        <span
            role="tooltip"
            class="pointer-events-none absolute bottom-full left-1/2 z-40 mb-1.5 hidden w-56 -translate-x-1/2 rounded-lg bg-slate-900 px-2.5 py-1.5 text-[11px] leading-snug font-normal text-white shadow-lg group-focus-within:block group-hover:block dark:bg-slate-700"
        >
            {{ text }}
        </span>
    </span>
</template>
