import { computed, ref, unref } from 'vue';
import { compareTableValues, sortTableRows } from '@/utils/tableSort';

export { compareTableValues, sortTableRows };

/**
 * Reusable Vue 3 composable for sorting table data (client-side or server-side).
 *
 * Example:
 *   const tableSort = useTableSort(() => props.users, {
 *       columns: {
 *           name: { type: 'string' },
 *           last_login_at: { type: 'date', defaultDirection: 'desc' },
 *       },
 *   });
 *
 * @param {import('vue').Ref<Array> | import('vue').ComputedRef<Array> | (() => Array)} source
 * @param {{
 *   initialKey?: string | null,
 *   initialDirection?: 'asc' | 'desc',
 *   allowReset?: boolean,
 *   columns?: Record<string, { getter?: (row: any) => any, type?: string, defaultDirection?: 'asc' | 'desc' }>,
 *   serverSide?: boolean,
 *   onSort?: (key: string | null, direction: 'asc' | 'desc') => void,
 * }} options
 */
export function useTableSort(source, options = {}) {
    const {
        initialKey = null,
        initialDirection = 'asc',
        allowReset = initialKey === null,
        columns = {},
        serverSide = false,
        onSort = null,
    } = options;

    const sortKey = ref(initialKey);
    const sortDirection = ref(initialDirection);

    const rawRows = computed(() => {
        const list = typeof source === 'function' ? source() : unref(source);
        return Array.isArray(list) ? list : [];
    });

    const sortedRows = computed(() => {
        if (serverSide || !sortKey.value) {
            return rawRows.value;
        }

        const colConfig = columns[sortKey.value] || {};
        return sortTableRows(rawRows.value, {
            key: sortKey.value,
            direction: sortDirection.value,
            getter: colConfig.getter || null,
            type: colConfig.type || 'auto',
        });
    });

    function toggleSort(columnKey) {
        const colConfig = columns[columnKey] || {};
        const defaultDir = colConfig.defaultDirection || 'asc';
        const oppositeDir = defaultDir === 'asc' ? 'desc' : 'asc';

        if (sortKey.value !== columnKey) {
            sortKey.value = columnKey;
            sortDirection.value = defaultDir;
        } else if (sortDirection.value === defaultDir) {
            sortDirection.value = oppositeDir;
        } else if (allowReset) {
            sortKey.value = null;
            sortDirection.value = initialDirection;
        } else {
            sortDirection.value = defaultDir;
        }

        if (typeof onSort === 'function') {
            onSort(sortKey.value, sortDirection.value);
        }
    }

    function setSort(columnKey, direction = 'asc') {
        sortKey.value = columnKey;
        sortDirection.value = direction === 'desc' ? 'desc' : 'asc';
    }

    function resetSort() {
        sortKey.value = initialKey;
        sortDirection.value = initialDirection;
    }

    function getAriaSort(columnKey) {
        if (sortKey.value !== columnKey) return 'none';
        return sortDirection.value === 'asc' ? 'ascending' : 'descending';
    }

    return {
        sortedRows,
        sortKey,
        sortDirection,
        toggleSort,
        setSort,
        resetSort,
        getAriaSort,
    };
}
