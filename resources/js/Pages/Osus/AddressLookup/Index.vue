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

const form = useForm({ master_file: null, subset_file: null, master_name: '', master_address: '', subset_name: '' });
const upload = () => form.post('/osus/address-lookup', { forceFormData: true });

const remove = async (task) => {
    const confirmed = await confirm({
        title: `Delete "${task.label}"?`,
        text: 'Both files are removed. This cannot be undone.',
        confirmText: 'Delete',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`/osus/address-lookup/${task.id}`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Address Lookup" />

    <StaffLayout>
        <PageHeader
            title="Address Lookup"
            description="Add an Address column to a list of names, taken from a master file that has names and addresses."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'OSUS', href: '/osus' }, { label: 'Address Lookup' }]"
        />

        <p v-if="$page.props.errors.task" class="mb-4 rounded-md border border-border bg-warning-bg p-3 text-sm text-text" role="alert">
            {{ $page.props.errors.task }}
            <Link href="/osus" class="font-medium text-primary underline">Go to OSUS</Link>
        </p>

        <form class="mb-6 max-w-2xl space-y-4 rounded-lg border border-border bg-surface p-4" @submit.prevent="upload">
            <FormGroup id="al-master" label="Master Data (names and addresses; .xlsx, .xls or .csv)" :error="form.errors.master_file">
                <FileInput id="al-master" accept=".xlsx,.xls,.csv" required :invalid="!!form.errors.master_file" @update:model-value="form.master_file = $event" />
            </FormGroup>
            <FormGroup id="al-subset" label="Subset (the names to look up)" :error="form.errors.subset_file">
                <FileInput id="al-subset" accept=".xlsx,.xls,.csv" required :invalid="!!form.errors.subset_file" @update:model-value="form.subset_file = $event" />
            </FormGroup>
            <fieldset class="grid gap-3 sm:grid-cols-3">
                <legend class="mb-1 text-sm font-medium text-text">Columns (optional: a header name or a column number)</legend>
                <TextInput id="al-master-name" v-model="form.master_name" label="Master: Name" />
                <TextInput id="al-master-address" v-model="form.master_address" label="Master: Address" />
                <TextInput id="al-subset-name" v-model="form.subset_name" label="Subset: Name" />
            </fieldset>
            <p class="text-sm text-text-muted">Left blank, a column is found by headers such as Name, Full Name, Last Name or Address.</p>
            <Button type="submit" :disabled="form.processing || !form.master_file || !form.subset_file">
                <Icon name="upload" size="sm" />
                Look up addresses
            </Button>
        </form>

        <section aria-labelledby="al-tasks">
            <h2 id="al-tasks" class="mb-2 text-sm font-semibold text-text">Saved lookups</h2>
            <Table :empty="tasks.length === 0">
                <thead>
                    <tr>
                        <th>Lookup</th>
                        <th>Rows</th>
                        <th>Matched</th>
                        <th>Held by</th>
                        <th>Updated</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="task in tasks" :key="task.id">
                        <td>{{ task.label }}</td>
                        <td>{{ task.row_count }}</td>
                        <td>{{ task.matched }}</td>
                        <td>{{ task.holder ?? 'Nobody' }}</td>
                        <td>{{ formatDate(task.updated_at) }}</td>
                        <td class="space-x-2 text-right">
                            <template v-if="task.mine">
                                <Button :href="`/osus/address-lookup/${task.id}`" size="sm">Open</Button>
                                <Button size="sm" variant="danger" @click="remove(task)">Delete</Button>
                            </template>
                            <Badge v-else tone="warning">Held by {{ task.holder }}</Badge>
                        </td>
                    </tr>
                </tbody>
                <template #empty>
                    <EmptyState title="No saved lookups" description="Choose a master and a subset file above to start one." icon="documentText" />
                </template>
            </Table>
        </section>
    </StaffLayout>
</template>
