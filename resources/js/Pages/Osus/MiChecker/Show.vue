<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Pagination from '@/Components/UI/Pagination.vue';

const props = defineProps({
    task: { type: Object, required: true },
    headers: { type: Array, required: true },
    mi_column: { type: Number, required: true },
    mname_column: { type: Number, required: true },
    total_rows: { type: Number, required: true },
    violation_count: { type: Number, required: true },
    violations: { type: Object, required: true },
});

const base = `/osus/mi-checker/${props.task.id}`;

// Edits wait here, keyed "row:column", until Save sends them together.
const pending = reactive({});
const pendingCount = computed(() => Object.keys(pending).length);
const shown = (row, column) => pending[`${row.index}:${column}`] ?? row.cells[column];

const edit = (row, column, value) => {
    const key = `${row.index}:${column}`;

    value === row.cells[column] ? delete pending[key] : (pending[key] = value);
};

const busy = ref(false);
const save = () => {
    const cells = Object.entries(pending).map(([key, value]) => {
        const [row, column] = key.split(':').map(Number);

        return { row, column, value };
    });

    router.put(`${base}/cells`, { cells }, {
        preserveScroll: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
        onSuccess: () => Object.keys(pending).forEach((key) => delete pending[key]),
    });
};
</script>

<template>
    <Head :title="`MI Checker - ${task.label}`" />

    <StaffLayout>
        <PageHeader
            :title="task.label"
            :description="`${total_rows} rows checked`"
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'OSUS', href: '/osus' }, { label: 'MI Checker', href: '/osus/mi-checker' }, { label: task.label }]"
        >
            <template #actions>
                <Button :href="`${base}/download`" external variant="outline">Download .xlsx</Button>
                <Button href="/osus/mi-checker" variant="outline">Close</Button>
            </template>
        </PageHeader>

        <p v-if="$page.props.errors.cells" class="mb-4 rounded-md border border-border bg-warning-bg p-3 text-sm text-text" role="alert">{{ $page.props.errors.cells }}</p>

        <dl class="mb-4 flex flex-wrap gap-6 text-sm">
            <div><dt class="text-text-muted">Rows</dt><dd class="text-lg font-semibold text-text">{{ total_rows }}</dd></div>
            <div><dt class="text-text-muted">Violations</dt><dd class="text-lg font-semibold text-text">{{ violation_count }}</dd></div>
            <div><dt class="text-text-muted">Compliant</dt><dd class="text-lg font-semibold text-text">{{ total_rows - violation_count }}</dd></div>
        </dl>

        <EmptyState v-if="violation_count === 0" title="Every MI agrees with its MName" description="No row breaks the rule. You can download the file as it is." icon="documentText" />

        <template v-else>
            <div class="mb-3 flex items-center gap-3">
                <Button :disabled="pendingCount === 0 || busy" @click="save">Save changes ({{ pendingCount }})</Button>
                <span class="text-sm text-text-muted">Edit a cell or pick an accepted initial. Saving runs the check again. Save before you change page.</span>
            </div>

            <article v-for="row in violations.data" :key="row.index" class="mb-3 rounded-lg border border-border bg-surface">
                <header class="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-2">
                    <p class="text-sm text-text"><span class="font-semibold">Row {{ row.number }}:</span> {{ row.issue }}</p>
                    <p v-if="row.accepted.length" class="flex items-center gap-1 text-sm text-text-muted">
                        Accepted MI:
                        <Button v-for="initial in row.accepted" :key="initial" size="sm" variant="outline" @click="edit(row, mi_column, initial)">{{ initial }}</Button>
                    </p>
                </header>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-text-muted">
                                <th v-for="(header, index) in headers" :key="index" scope="col" class="px-3 py-2" :class="(index === mi_column || index === mname_column) && 'text-danger'">{{ header }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td v-for="(_, index) in headers" :key="index" class="px-1 py-1">
                                    <input
                                        :value="shown(row, index)"
                                        :aria-label="`${headers[index]}, row ${row.number}`"
                                        class="w-full min-w-24 rounded border border-transparent bg-transparent px-2 py-1 text-text hover:border-border focus:border-primary focus:outline-none"
                                        :class="pending[`${row.index}:${index}`] !== undefined && 'bg-warning-bg'"
                                        @input="edit(row, index, $event.target.value)"
                                    />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </article>

            <Pagination :prev-url="violations.prev_page_url" :next-url="violations.next_page_url" :current-page="violations.current_page" :last-page="violations.last_page" />
        </template>
    </StaffLayout>
</template>
