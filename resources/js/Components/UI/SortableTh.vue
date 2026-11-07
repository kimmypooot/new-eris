<script setup>
import Icon from './Icon.vue';

/**
 * A column header that sorts the list: click to sort by it, again to reverse.
 * `sort` and `dir` are the list's current sort.
 */
const props = defineProps({
    column: { type: String, required: true },
    sort: { type: String, required: true },
    dir: { type: String, required: true },
});

defineEmits(['sort']);

const active = () => props.sort === props.column;
</script>

<template>
    <th scope="col" :aria-sort="active() ? (dir === 'asc' ? 'ascending' : 'descending') : 'none'">
        <button type="button" class="inline-flex items-center gap-1 font-semibold hover:text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring" @click="$emit('sort', column)">
            <slot />
            <Icon v-if="active()" :name="dir === 'asc' ? 'chevronUp' : 'chevronDown'" size="xs" />
        </button>
    </th>
</template>