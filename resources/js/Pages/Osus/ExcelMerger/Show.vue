<script setup>
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Badge from '@/Components/UI/Badge.vue';
import FormGroup from '@/Components/Forms/FormGroup.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import { confirm } from '@/Composables/useDialog';

const props = defineProps({
    task: { type: Object, required: true },
    files: { type: Array, required: true },
    total_rows: { type: Number, required: true },
    max_files: { type: Number, required: true },
});

const base = `/osus/excel-merger/${props.task.id}`;

const addForm = useForm({ files: [] });
const picker = ref(null);

const pick = (event) => (addForm.files = Array.from(event.target.files ?? []));
const add = () =>
    addForm.post(`${base}/files`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            addForm.reset();
            if (picker.value) picker.value.value = '';
        },
    });

const removeFile = async (file) => {
    const confirmed = await confirm({
        title: `Remove "${file.name}"?`,
        text: 'It is left out of the merge and deleted.',
        confirmText: 'Remove',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`${base}/files/${file.upload_key}`, { preserveScroll: true });
    }
};

const renameForm = useForm({ label: props.task.label });
const rename = () => renameForm.put(`${base}/label`, { preserveScroll: true });
</script>

<template>
    <Head :title="`Excel Merger - ${task.label}`" />

    <StaffLayout>
        <PageHeader
            :title="task.label"
            :description="`${files.length} files, ${total_rows} rows merged`"
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'OSUS', href: '/osus' }, { label: 'Excel Merger', href: '/osus/excel-merger' }, { label: task.label }]"
        >
            <template #actions>
                <Button :href="`${base}/download`" external>Download merged .xlsx</Button>
                <Button href="/osus/excel-merger" variant="outline">Close</Button>
            </template>
        </PageHeader>

        <p v-if="$page.props.errors.files" class="mb-4 rounded-md border border-border bg-warning-bg p-3 text-sm text-text" role="alert">{{ $page.props.errors.files }}</p>

        <Table class="mb-6">
            <thead>
                <tr>
                    <th>#</th>
                    <th>File</th>
                    <th>Rows</th>
                    <th>Result</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(file, index) in files" :key="file.upload_key">
                    <td>{{ index + 1 }}</td>
                    <td>{{ file.name }}</td>
                    <td>{{ file.rows }}</td>
                    <td>
                        <Badge :tone="file.ok ? 'success' : 'warning'">{{ file.ok ? (index === 0 ? 'Sets the header' : 'Merged') : file.note }}</Badge>
                    </td>
                    <td class="text-right">
                        <Button size="sm" variant="outline" :disabled="files.length <= 2" @click="removeFile(file)">Remove</Button>
                    </td>
                </tr>
            </tbody>
        </Table>

        <div class="grid max-w-3xl gap-6 md:grid-cols-2">
            <form class="space-y-3 rounded-lg border border-border bg-surface p-4" @submit.prevent="add">
                <FormGroup id="em-add" label="Add more files" :error="addForm.errors.files">
                    <input
                        id="em-add"
                        ref="picker"
                        type="file"
                        multiple
                        required
                        accept=".xlsx,.xls,.csv"
                        class="block w-full text-sm text-text file:mr-3 file:rounded-md file:border file:border-border file:bg-surface-muted file:px-3 file:py-1.5 file:text-sm"
                        @change="pick"
                    />
                </FormGroup>
                <Button type="submit" :disabled="addForm.processing || addForm.files.length === 0 || files.length + addForm.files.length > max_files">Add and merge again</Button>
            </form>

            <form class="space-y-3 rounded-lg border border-border bg-surface p-4" @submit.prevent="rename">
                <TextInput id="em-label" v-model="renameForm.label" label="Name of this merge" required :invalid="!!renameForm.errors.label" />
                <p v-if="renameForm.errors.label" class="text-sm text-danger" role="alert">{{ renameForm.errors.label }}</p>
                <Button type="submit" variant="outline" :disabled="renameForm.processing">Rename</Button>
            </form>
        </div>
    </StaffLayout>
</template>
