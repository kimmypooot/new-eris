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
import FileInput from '@/Components/Forms/FileInput.vue';
import { confirm } from '@/Composables/useDialog';
import { formatDate } from '@/Utils/format.js';

defineProps({
    tasks: { type: Array, required: true },
});

const form = useForm({ file: null });

const upload = () => form.post('/osus/duplicate-checker', { forceFormData: true });

const remove = async (task) => {
    const confirmed = await confirm({
        title: `Delete "${task.label}"?`,
        text: 'The file and your edits are removed. This cannot be undone.',
        confirmText: 'Delete',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`/osus/duplicate-checker/${task.id}`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Duplicate Checker" />

    <StaffLayout>
        <PageHeader
            title="Duplicate Checker"
            description="Upload a spreadsheet, choose a column, fix the values that repeat and download the result. Your work is saved, so you can leave and resume."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'OSUS', href: '/osus' }, { label: 'Duplicate Checker' }]"
        />

        <p v-if="$page.props.errors.task" class="mb-4 rounded-md border border-border bg-warning-bg p-3 text-sm text-text" role="alert">
            {{ $page.props.errors.task }}
            <Link href="/osus" class="font-medium text-primary underline">Go to OSUS</Link>
        </p>

        <form class="mb-6 max-w-xl space-y-3 rounded-lg border border-border bg-surface p-4" @submit.prevent="upload">
            <FormGroup id="dc-file" label="Spreadsheet (.xlsx, .xls or .csv, first row is the header)" :error="form.errors.file">
                <FileInput id="dc-file" accept=".xlsx,.xls,.csv" required :invalid="!!form.errors.file" @update:model-value="form.file = $event" />
            </FormGroup>
            <Button type="submit" :disabled="form.processing || !form.file">
                <Icon name="upload" size="sm" />
                Upload and open
            </Button>
        </form>

        <section aria-labelledby="dc-tasks">
            <h2 id="dc-tasks" class="mb-2 text-sm font-semibold text-text">Saved tasks</h2>
            <Table :empty="tasks.length === 0">
                <thead>
                    <tr>
                        <th>Task</th>
                        <th>Rows</th>
                        <th>Held by</th>
                        <th>Updated</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="task in tasks" :key="task.id">
                        <td>{{ task.label }}</td>
                        <td>{{ task.row_count }}</td>
                        <td>{{ task.holder ?? 'Nobody' }}</td>
                        <td>{{ formatDate(task.updated_at) }}</td>
                        <td class="space-x-2 text-right">
                            <template v-if="task.mine">
                                <Button :href="`/osus/duplicate-checker/${task.id}`" size="sm">Resume</Button>
                                <Button size="sm" variant="danger" @click="remove(task)">Delete</Button>
                            </template>
                            <Badge v-else tone="warning">Held by {{ task.holder }}</Badge>
                        </td>
                    </tr>
                </tbody>
                <template #empty>
                    <EmptyState title="No saved tasks" description="Upload a file above to start one." icon="documentText" />
                </template>
            </Table>
        </section>
    </StaffLayout>
</template>
