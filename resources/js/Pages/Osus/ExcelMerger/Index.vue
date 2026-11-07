<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Badge from '@/Components/UI/Badge.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Icon from '@/Components/UI/Icon.vue';
import FormGroup from '@/Components/Forms/FormGroup.vue';
import { confirm } from '@/Composables/useDialog';
import { formatDate } from '@/Utils/format.js';

const props = defineProps({
    tasks: { type: Array, required: true },
    max_files: { type: Number, required: true },
});

const form = useForm({ files: [] });

const pick = (event) => (form.files = Array.from(event.target.files ?? []));
const upload = () => form.post('/osus/excel-merger', { forceFormData: true });

const remove = async (task) => {
    const confirmed = await confirm({
        title: `Delete "${task.label}"?`,
        text: 'Its stored files are removed. This cannot be undone.',
        confirmText: 'Delete',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`/osus/excel-merger/${task.id}`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Excel Merger" />

    <StaffLayout>
        <PageHeader
            title="Excel Merger"
            description="Join the rows of several spreadsheets that share the same header into one workbook."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'OSUS', href: '/osus' }, { label: 'Excel Merger' }]"
        />

        <p v-if="$page.props.errors.task" class="mb-4 rounded-md border border-border bg-warning-bg p-3 text-sm text-text" role="alert">
            {{ $page.props.errors.task }}
            <Link href="/osus" class="font-medium text-primary underline">Go to OSUS</Link>
        </p>

        <form class="mb-6 max-w-xl space-y-3 rounded-lg border border-border bg-surface p-4" @submit.prevent="upload">
            <FormGroup id="em-files" :label="`Spreadsheets to merge (2 to ${props.max_files}; .xlsx, .xls or .csv)`" :error="form.errors.files || form.errors['files.0']">
                <input
                    id="em-files"
                    type="file"
                    multiple
                    required
                    accept=".xlsx,.xls,.csv"
                    class="block w-full text-sm text-text file:mr-3 file:rounded-md file:border file:border-border file:bg-surface-muted file:px-3 file:py-1.5 file:text-sm"
                    @change="pick"
                />
            </FormGroup>
            <p class="text-sm text-text-muted">The first file sets the header. A file whose header differs is skipped, and you will be told.</p>
            <Button type="submit" :disabled="form.processing || form.files.length < 2">
                <Icon name="upload" size="sm" />
                Merge {{ form.files.length || '' }} files
            </Button>
        </form>

        <section aria-labelledby="em-tasks">
            <h2 id="em-tasks" class="mb-2 text-sm font-semibold text-text">Saved merges</h2>
            <Table :empty="tasks.length === 0">
                <thead>
                    <tr>
                        <th>Merge</th>
                        <th>Files</th>
                        <th>Rows</th>
                        <th>Held by</th>
                        <th>Updated</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="task in tasks" :key="task.id">
                        <td>{{ task.label }}</td>
                        <td>{{ task.file_count }}</td>
                        <td>{{ task.row_count }}</td>
                        <td>{{ task.holder ?? 'Nobody' }}</td>
                        <td>{{ formatDate(task.updated_at) }}</td>
                        <td class="space-x-2 text-right">
                            <template v-if="task.mine">
                                <Button :href="`/osus/excel-merger/${task.id}`" size="sm">Open</Button>
                                <Button size="sm" variant="danger" @click="remove(task)">Delete</Button>
                            </template>
                            <Badge v-else tone="warning">Held by {{ task.holder }}</Badge>
                        </td>
                    </tr>
                </tbody>
                <template #empty>
                    <EmptyState title="No saved merges" description="Choose two or more files above to start one." icon="documentText" />
                </template>
            </Table>
        </section>
    </StaffLayout>
</template>
