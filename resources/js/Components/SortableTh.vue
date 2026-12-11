<script setup>
import { computed, unref } from 'vue';
import { ArrowDown, ArrowUp, ArrowUpDown } from 'lucide-vue-next';

const props = defineProps({
    column: { type: String, required: true },
    sorter: { type: Object, default: null },
    activeKey: { type: String, default: null },
    direction: { type: String, default: 'asc' },
    align: {
        type: String,
        default: 'left',
        validator: (value) => ['left', 'center', 'right'].includes(value),
    },
});

const emit = defineEmits(['sort']);

const currentKey = computed(() => (props.sorter ? unref(props.sorter.sortKey) : props.activeKey));
const currentDir = computed(() => (props.sorter ? unref(props.sorter.sortDirection) : props.direction));
const isActive = computed(() => currentKey.value === props.column);

const ariaSort = computed(() => {
    if (!isActive.value) return 'none';
    return currentDir.value === 'asc' ? 'ascending' : 'descending';
});

const justifyClass = computed(() => {
    if (props.align === 'right') return 'justify-end';
    if (props.align === 'center') return 'justify-center';
    return 'justify-start';
});

function handleSort() {
    if (props.sorter && typeof props.sorter.toggleSort === 'function') {
        props.sorter.toggleSort(props.column);
    }
    emit('sort', props.column);
}
</script>

<template>
    <th :aria-sort="ariaSort" scope="col">
        <button
            type="button"
            :class="[
                'group inline-flex w-full cursor-pointer items-center gap-1 select-none rounded-sm transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500/60',
                justifyClass,
                isActive
                    ? 'font-bold text-blue-600 dark:text-blue-400'
                    : 'hover:text-slate-900 dark:hover:text-slate-200',
            ]"
            :title="
                isActive
                    ? currentDir === 'asc'
                        ? 'Sedang urut naik (klik untuk urut turun)'
                        : 'Sedang urut turun (klik untuk reset/ubah urutan)'
                    : 'Klik untuk mengurutkan kolom ini'
            "
            @click="handleSort"
        >
            <span><slot /></span>
            <ArrowUp v-if="isActive && currentDir === 'asc'" class="h-3.5 w-3.5 shrink-0" />
            <ArrowDown v-else-if="isActive && currentDir === 'desc'" class="h-3.5 w-3.5 shrink-0" />
            <ArrowUpDown
                v-else
                class="h-3.5 w-3.5 shrink-0 opacity-40 transition-opacity group-hover:opacity-90"
            />
        </button>
    </th>
</template>
