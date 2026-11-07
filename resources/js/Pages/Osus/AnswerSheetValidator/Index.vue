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
import TextInput from '@/Components/Forms/TextInput.vue';
import { confirm } from '@/Composables/useDialog';
import { formatDate } from '@/Utils/format.js';

defineProps({
    tasks: { type: Array, required: true },
});

const form = useForm({ file: null, total_items: '', ansno_digits: '', col_adf: 'ADF', col_edq: 'EDQ', col_ansno: 'AnsNo' });
const upload = () => form.post('/osus/answer-sheet-validator', { forceFormData: true });

const remove = async (task) => {
    const confirmed = await confirm({
        title: `Delete "${task.label}"?`,
        text: 'The file and your AnsNo edits are removed. This cannot be undone.',
        confirmText: 'Delete',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`/osus/answer-sheet-validator/${task.id}`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Answer Sheet Validator" />

    <StaffLayout>
        <PageHeader
            title="Answer Sheet Validator"
            description="Check that ADF and EDQ together hold the right number of digits and that AnsNo has the right length. Correct AnsNo in place and download the result."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'OSUS', href: '/osus' }, { label: 'Answer Sheet Validator' }]"
        />

        <p v-if="$page.props.errors.task" class="mb-4 rounded-md border border-border bg-warning-bg p-3 text-sm text-text" role="alert">
            {{ $page.props.errors.task }}
            <Link href="/osus" class="font-medium text-primary underline">Go to OSUS</Link>
        </p>

        <form class="mb-6 max-w-2xl space-y-4 rounded-lg border border-border bg-surface p-4" @submit.prevent="upload">
            <FormGroup id="av-file" label="Spreadsheet (.xlsx, .xls or .csv)" :error="form.errors.file">
                <FileInput id="av-file" accept=".xlsx,.xls,.csv" required :invalid="!!form.errors.file" @update:model-value="form.file = $event" />
            </FormGroup>
            <div class="grid gap-3 sm:grid-cols-2">
                <TextInput id="av-items" v-model="form.total_items" type="number" label="Total items (ADF + EDQ digits)" />
                <TextInput id="av-digits" v-model="form.ansno_digits" type="number" label="AnsNo digits" />
            </div>
            <p class="-mt-2 text-sm text-text-muted">Leave a number blank, or 0, to skip that check.</p>
            <fieldset class="grid gap-3 sm:grid-cols-3">
                <legend class="mb-1 text-sm font-medium text-text">Column names</legend>
                <TextInput id="av-adf" v-model="form.col_adf" label="ADF" />
                <TextInput id="av-edq" v-model="form.col_edq" label="EDQ" />
                <TextInput id="av-ansno" v-model="form.col_ansno" label="AnsNo" />
            </fieldset>
            <Button type="submit" :disabled="form.processing || !form.file">
                <Icon name="upload" size="sm" />
                Upload and validate
            </Button>
        </form>

        <section aria-labelledby="av-tasks">
            <h2 id="av-tasks" class="mb-2 text-sm font-semibold text-text">Saved files</h2>
            <Table :empty="tasks.length === 0">
                <thead>
                    <tr>
                        <th>File</th>
                        <th>Rows</th>
                        <th>Edited</th>
                        <th>Held by</th>
                        <th>Updated</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="task in tasks" :key="task.id">
                        <td>{{ task.label }}</td>
                        <td>{{ task.row_count }}</td>
                        <td>{{ task.edited_count }}</td>
                        <td>{{ task.holder ?? 'Nobody' }}</td>
                        <td>{{ formatDate(task.updated_at) }}</td>
                        <td class="space-x-2 text-right">
                            <template v-if="task.mine">
                                <Button :href="`/osus/answer-sheet-validator/${task.id}`" size="sm">Resume</Button>
                                <Button size="sm" variant="danger" @click="remove(task)">Delete</Button>
                            </template>
                            <Badge v-else tone="warning">Held by {{ task.holder }}</Badge>
                        </td>
                    </tr>
                </tbody>
                <template #empty>
                    <EmptyState title="No saved files" description="Upload a file above to start one." icon="documentText" />
                </template>
            </Table>
        </section>
    </StaffLayout>
</template>
