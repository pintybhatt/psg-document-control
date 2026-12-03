import { computed, ref } from 'vue';

export function useTableSort() {
    let requestSequence = 0;
    const sort = ref({ key: null, direction: 'asc' });
    const sortParams = computed(() => ({
        sort_by: sort.value.key,
        sort_direction: sort.value.key ? sort.value.direction : null,
    }));
    const resetSort = () => { sort.value = { key: null, direction: 'asc' }; };

    function trackRequest(signal) {
        const sequence = ++requestSequence;
        return () => sequence === requestSequence && !signal?.aborted;
    }

    return { sort, sortParams, resetSort, trackRequest };
}
