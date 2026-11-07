<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import SearchBox from '@/Components/Forms/SearchBox.vue';
import { confirm } from '@/Composables/useDialog';
import { useListFilters } from '@/Composables/useListFilters';

const props = defineProps({
    task: { type: Object, required: true },
    headers: { type: Array, required: true },
    rows: { type: Object, required: true },
    total_rows: { type: Number, required: true },
    deleted_count: { type: Number, required: true },
    search: { type: String, default: '' },
});

const base = `/osus/data-editor/${props.task.id}`;
const filters = useListFilters(base, { search: props.search });

// Edits wait here, keyed "row:column", until Save sends them together.
const pending = reactive({});
const pendingCount = computed(() => Object.keys(pending).length);
const shown = (row, column) => pending[`${row.index}:${column}`] ?? row.cells[column];

const edit = (row, column, value) => {
    const key = `${row.index}:${column}`;

    value === row.cells[column] ? delete pending[key] : (pending[key] = value);
};

const busy = ref(false);
const options = {
    preserveScroll: true,
    onStart: () => (busy.value = true),
    onFinish: () => (busy.value = false),
};

const save = () => {
    const cells = Object.entries(pending).map(([key, value]) => {
        const [row, column] = key.split(':').map(Number);

        return { row, column, value };
    });

    router.put(`${base}/cells`, { cells }, { ...options, onSuccess: () => Object.keys(pending).forEach((key) => delete pending[key]) });
};

// Rows ticked for deletion; the page's header box ticks them all.
const selected = ref([]);
const allTicked = computed(() => props.rows.data.length > 0 && props.rows.data.every((row) => selected.value.includes(row.index)));
const toggleAll = () => (selected.value = allTicked.value ? [] : props.rows.data.map((row) => row.index));

const deleteRows = async (indexes) => {
    const confirmed = await confirm({
        title: `Delete ${indexes.length} row${indexes.length === 1 ? '' : 's'}?`,
        text: 'They move to the deleted list, where you can restore them.',
        confirmText: 'Delete',
        tone: 'danger',
    });

    if (confirmed) {
        router.post(`${base}/rows/delete`, { rows: indexes }, { ...options, onSuccess: () => (selected.value = []) });
    }
};
</script>

<template>
    <Head :title="`Data Editor - ${task.label}`" />

    <StaffLayout>
        <PageHeader
            :title="task.label"
            :description="`${total_rows} rows, ${headers.length} columns`"
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'OSUS', href: '/osus' }, { label: 'Data Editor', href: '/osus/data-editor' }, { label: task.label }]"
        >
            <template #actions>
                <Button :href="`${base}/deleted`" variant="outline">Deleted ({{ deleted_count }})</Button>
                <Button :href="`${base}/download`" external variant="outline">Download .xlsx</Button>
                <Button href="/osus/data-editor" variant="outline">Close</Button>
            </template>
        </PageHeader>

        <p v-if="$page.props.errors.rows || $page.props.errors.cells" class="mb-4 rounded-md border border-border bg-warning-bg p-3 text-sm text-text" role="alert">
            {{ $page.props.errors.rows || $page.props.errors.cells }}
        </p>

        <div class="mb-3 flex flex-wrap items-center gap-3">
            <SearchBox v-model="filters.search" label="Search rows" placeholder="Search every column" />
            <Button :disabled="pendingCount === 0 || busy" @click="save">Save changes ({{ pendingCount }})</Button>
            <Button variant="danger" :disabled="selected.length === 0 || pendingCount > 0 || busy" @click="deleteRows(selected)">Delete selected ({{ selected.length }})</Button>
        </div>
        <p class="mb-3 text-sm text-text-muted">
            Edit any cell, then save. Save before you search, change page or delete rows.
        </p>

        <EmptyState v-if="rows.data.length === 0" :title="search ? 'No rows match' : 'No rows left'" :description="search ? 'Try a different search.' : 'Every row was deleted. Restore some from the deleted list.'" icon="documentText" />

        <div v-else class="overflow-x-auto rounded-lg border border-border bg-surface">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-text-muted">
                        <th scope="col" class="px-3 py-2"><input type="checkbox" aria-label="Select every row on this page" :checked="allTicked" @change="toggleAll" /></th>
                        <th scope="col" class="px-3 py-2">#</th>
                        <th v-for="(header, index) in headers" :key="index" scope="col" class="px-3 py-2">{{ header }}</th>
                        <th scope="col" class="px-3 py-2"><span class="sr-only">Delete</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows.data" :key="row.index" class="border-t border-border">
                        <td class="px-3 py-1"><input v-model="selected" type="checkbox" :value="row.index" :aria-label="`Select row ${row.index + 1}`" /></td>
                        <td class="px-3 py-1 text-text-muted">{{ row.index + 1 }}</td>
                        <td v-for="(_, index) in headers" :key="index" class="px-1 py-1">
                            <input
                                :value="shown(row, index)"
                                :aria-label="`${headers[index]}, row ${row.index + 1}`"
                                class="w-full min-w-28 rounded border border-transparent bg-transparent px-2 py-1 text-text hover:border-border focus:border-primary focus:outline-none"
                                :class="pending[`${row.index}:${index}`] !== undefined && 'bg-warning-bg'"
                                @input="edit(row, index, $event.target.value)"
                            />
                        </td>
                        <td class="px-3 py-1 text-right">
                            <Button size="sm" variant="outline" :disabled="pendingCount > 0 || busy" @click="deleteRows([row.index])">Delete</Button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :prev-url="rows.prev_page_url" :next-url="rows.next_page_url" :current-page="rows.current_page" :last-page="rows.last_page" />
    </StaffLayout>
</template>
