<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import Button from '@/Components/UI/Button.vue';
import Icon from '@/Components/UI/Icon.vue';

/**
 * An Excel-style filter for one column header: a box of the values the other
 * filters still allow (with counts, and BLANKS), ticked to keep, plus sort
 * A→Z / Z→A. `query` is the page's other filters, sent so the offered values
 * match what is on screen. The values come from `url` (a JSON endpoint taking
 * `column` and `q`) or, for a table held in the browser, from `loader(search)`.
 */
const props = defineProps({
    column: { type: String, required: true },
    label: { type: String, required: true },
    url: { type: String, default: '/hge/lookup/column-values' },
    loader: { type: Function, default: null },
    query: { type: Object, default: () => ({}) },
    selected: { type: Array, default: () => [] },
    sortDir: { type: String, default: null },
    format: { type: Function, default: (value) => value },
});

const emit = defineEmits(['apply', 'sort']);

const open = ref(false);
const search = ref('');
const loading = ref(false);
const values = ref([]);
const blankCount = ref(0);
const truncated = ref(false);
const ticked = ref(new Set());
const root = ref(null);
let timer;

const BLANK = '\u0000blank';

const load = async () => {
    loading.value = true;

    try {
        let data;

        if (props.loader) {
            data = props.loader(search.value);
        } else {
            const params = new URLSearchParams({ ...props.query, column: props.column, q: search.value });
            const response = await fetch(`${props.url}?${params}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            data = await response.json();
        }

        values.value = data.values;
        blankCount.value = data.blank_count;
        truncated.value = data.truncated;
    } finally {
        loading.value = false;
    }
};

const toggle = () => {
    open.value = !open.value;

    if (open.value) {
        search.value = '';
        ticked.value = new Set(props.selected.map((value) => (value === null ? BLANK : value)));
        load();
    }
};

watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(load, 250);
});

const flip = (value) => {
    const next = new Set(ticked.value);
    next.has(value) ? next.delete(value) : next.add(value);
    ticked.value = next;
};

const apply = () => {
    emit('apply', [...ticked.value].map((value) => (value === BLANK ? null : value)));
    open.value = false;
};

const clear = () => {
    emit('apply', []);
    open.value = false;
};

const sort = (dir) => {
    emit('sort', dir);
    open.value = false;
};

const outside = (event) => {
    if (open.value && root.value && !root.value.contains(event.target)) {
        open.value = false;
    }
};

document.addEventListener('mousedown', outside);
onBeforeUnmount(() => document.removeEventListener('mousedown', outside));
</script>

<template>
    <span ref="root" class="relative inline-block">
        <button
            type="button"
            class="rounded p-1 text-text-muted hover:bg-surface-muted hover:text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring"
            :class="{ 'text-primary': selected.length > 0 || sortDir }"
            :aria-label="`Filter or sort ${label}`"
            :aria-expanded="open"
            @click="toggle"
        >
            <Icon name="funnel" size="sm" />
        </button>

        <div v-if="open" class="absolute left-0 z-30 mt-1 w-64 rounded-lg border border-border bg-surface p-3 text-left font-normal shadow-lg">
            <div class="mb-2 flex gap-1">
                <Button variant="secondary" size="sm" :class="{ 'ring-2 ring-primary': sortDir === 'asc' }" @click="sort('asc')">A → Z</Button>
                <Button variant="secondary" size="sm" :class="{ 'ring-2 ring-primary': sortDir === 'desc' }" @click="sort('desc')">Z → A</Button>
            </div>

            <input
                v-model="search"
                type="search"
                :aria-label="`Search ${label} values`"
                placeholder="Search values"
                class="mb-2 block w-full rounded-md border border-border-strong bg-surface px-2 py-1.5 text-sm text-text focus:border-primary focus:outline-none focus:ring-2 focus:ring-focus-ring"
            />

            <ul class="max-h-56 space-y-0.5 overflow-y-auto text-sm" role="listbox" :aria-label="`${label} values`">
                <li v-if="loading" class="px-1 py-2 text-text-muted">Loading…</li>
                <template v-else>
                    <li v-if="blankCount > 0 && search === ''">
                        <label class="flex items-center gap-2 rounded px-1 py-0.5 hover:bg-surface-muted">
                            <input type="checkbox" class="h-4 w-4 rounded border-border-strong text-primary" :checked="ticked.has(BLANK)" @change="flip(BLANK)" />
                            <span class="flex-1 italic text-text-muted">(Blanks)</span>
                            <span class="text-xs text-text-muted">{{ blankCount }}</span>
                        </label>
                    </li>
                    <li v-for="item in values" :key="item.value">
                        <label class="flex items-center gap-2 rounded px-1 py-0.5 hover:bg-surface-muted">
                            <input type="checkbox" class="h-4 w-4 rounded border-border-strong text-primary" :checked="ticked.has(item.value)" @change="flip(item.value)" />
                            <span class="flex-1 truncate" :title="item.value">{{ format(item.value) }}</span>
                            <span class="text-xs text-text-muted">{{ item.count }}</span>
                        </label>
                    </li>
                    <li v-if="values.length === 0 && blankCount === 0" class="px-1 py-2 text-text-muted">No values</li>
                    <li v-if="truncated" class="px-1 py-1 text-xs text-text-muted">More values exist; search to narrow the list.</li>
                </template>
            </ul>

            <div class="mt-3 flex justify-end gap-2">
                <Button variant="secondary" size="sm" @click="clear">Clear</Button>
                <Button size="sm" @click="apply">Apply</Button>
            </div>
        </div>
    </span>
</template>
