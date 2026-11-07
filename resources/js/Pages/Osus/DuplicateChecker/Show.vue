<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Badge from '@/Components/UI/Badge.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import Select from '@/Components/Forms/Select.vue';
import FormGroup from '@/Components/Forms/FormGroup.vue';

const props = defineProps({
    task: { type: Object, required: true },
    headers: { type: Array, required: true },
    column: { type: String, default: null },
    total_rows: { type: Number, required: true },
    summary: { type: Object, default: null },
    groups: { type: Object, required: true },
});

const base = `/osus/duplicate-checker/${props.task.id}`;

const scanForm = useForm({ column: props.column ?? '' });
const scan = () => scanForm.put(`${base}/column`);

// Edits wait here, keyed "row:column", until Save sends them together.
const pending = reactive({});
const pendingCount = computed(() => Object.keys(pending).length);
const shown = (row, column) => pending[`${row.index}:${column}`] ?? row.cells[column];

const edit = (row, column, value) => {
    const key = `${row.index}:${column}`;

    value === row.cells[column] ? delete pending[key] : (pending[key] = value);
};

const saving = ref(false);
const save = () => {
    const cells = Object.entries(pending).map(([key, value]) => {
        const [rowIndex, columnIndex] = key.split(':').map(Number);

        return { row: rowIndex, column: columnIndex, value };
    });

    router.put(`${base}/cells`, { cells }, {
        preserveScroll: true,
        onStart: () => (saving.value = true),
        onFinish: () => (saving.value = false),
        onSuccess: () => Object.keys(pending).forEach((key) => delete pending[key]),
    });
};

const headerOptions = computed(() => props.headers.map((header) => ({ value: header, label: header })));
const columnIndex = computed(() => props.headers.indexOf(props.column));
</script>

<template>
    <Head :title="`Duplicate Checker - ${task.label}`" />

    <StaffLayout>
        <PageHeader
            :title="task.label"
            :description="`${task.filename} - ${total_rows} rows`"
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'OSUS', href: '/osus' }, { label: 'Duplicate Checker', href: '/osus/duplicate-checker' }, { label: task.label }]"
        >
            <template #actions>
                <Button :href="`${base}/download`" external variant="outline">Download .xlsx</Button>
                <Button href="/osus/duplicate-checker" variant="outline">Close</Button>
            </template>
        </PageHeader>

        <form class="mb-6 flex max-w-xl items-end gap-3" @submit.prevent="scan">
            <div class="flex-1">
                <FormGroup id="dc-column" label="Column to check" :error="scanForm.errors.column">
                    <Select id="dc-column" v-model="scanForm.column" :options="headerOptions" placeholder="Choose a column" :invalid="!!scanForm.errors.column" />
                </FormGroup>
            </div>
            <Button type="submit" :disabled="scanForm.processing || !scanForm.column">Scan</Button>
        </form>

        <template v-if="summary">
            <dl class="mb-4 flex flex-wrap gap-6 text-sm">
                <div><dt class="text-text-muted">Duplicate groups</dt><dd class="text-lg font-semibold text-text">{{ summary.groups }}</dd></div>
                <div><dt class="text-text-muted">Rows involved</dt><dd class="text-lg font-semibold text-text">{{ summary.duplicate_rows }}</dd></div>
                <div><dt class="text-text-muted">Unique rows</dt><dd class="text-lg font-semibold text-text">{{ summary.unique_rows }}</dd></div>
            </dl>

            <EmptyState v-if="summary.groups === 0" :title="`No duplicates in ${column}`" description="Every filled value in this column appears once." icon="documentText" />

            <template v-else>
                <div class="mb-3 flex items-center gap-3">
                    <Button :disabled="pendingCount === 0 || saving" @click="save">Save changes ({{ pendingCount }})</Button>
                    <span class="text-sm text-text-muted">Edit any cell. Saving runs the check again.</span>
                </div>

                <article v-for="group in groups.data" :key="group.value" class="mb-4 rounded-lg border border-border bg-surface">
                    <header class="flex items-center justify-between border-b border-border px-4 py-2">
                        <h2 class="text-sm font-semibold text-text">{{ group.value }}</h2>
                        <Badge tone="danger">{{ group.count }}x duplicate</Badge>
                    </header>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-left text-text-muted">
                                    <th scope="col" class="px-3 py-2">Row</th>
                                    <th v-for="(header, index) in headers" :key="index" scope="col" class="px-3 py-2" :class="index === columnIndex && 'text-danger'">{{ header }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in group.rows" :key="row.index" class="border-t border-border">
                                    <td class="px-3 py-1 text-text-muted">{{ row.number }}</td>
                                    <td v-for="(_, index) in headers" :key="index" class="px-1 py-1">
                                        <input
                                            :value="shown(row, index)"
                                            :aria-label="`${headers[index]}, row ${row.number}`"
                                            class="w-full min-w-28 rounded border border-transparent bg-transparent px-2 py-1 text-text hover:border-border focus:border-primary focus:outline-none"
                                            :class="pending[`${row.index}:${index}`] !== undefined && 'bg-warning-bg'"
                                            @input="edit(row, index, $event.target.value)"
                                        />
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </article>

                <Pagination :prev-url="groups.prev_page_url" :next-url="groups.next_page_url" :current-page="groups.current_page" :last-page="groups.last_page" />
            </template>
        </template>
        <EmptyState v-else title="Choose a column to check" description="Pick the column whose values should be unique, then press Scan." icon="documentText" />
    </StaffLayout>
</template>
