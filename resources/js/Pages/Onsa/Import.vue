<script setup>
import { ref } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Icon from '@/Components/UI/Icon.vue';
import Modal from '@/Components/Feedback/Modal.vue';
import ImportReport from '@/Components/Feedback/ImportReport.vue';
import FormGroup from '@/Components/Forms/FormGroup.vue';
import FileInput from '@/Components/Forms/FileInput.vue';

defineProps({
    exams: { type: Array, required: true },
    counts: { type: Object, required: true },
});

const page = usePage();
const importing = ref(null);
const form = useForm({ csv_file: null });

const open = (exam) => {
    importing.value = exam;
    form.reset();
    form.clearErrors();
};

const run = () =>
    form.post(`/onsa/import/${importing.value.value}`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => (importing.value = null),
    });
</script>

<template>
    <Head title="ONSA: Import Examinees" />

    <StaffLayout>
        <PageHeader
            title="Import Examinees"
            description="Load the examinees of an examination from a CSV."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'ONSA' }, { label: 'Import Examinees' }]"
        />

        <ImportReport :report="page.props.flash.import" />

        <Table>
            <thead>
                <tr>
                    <th scope="col">Type of examination</th>
                    <th scope="col">Examinees</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="exam in exams" :key="exam.value">
                    <td class="font-medium">{{ exam.label }}</td>
                    <td>{{ counts[exam.value] ?? 0 }}</td>
                    <td class="text-right">
                        <Button variant="success" size="sm" @click="open(exam)">
                            <Icon name="upload" size="sm" />
                            Import CSV
                        </Button>
                    </td>
                </tr>
            </tbody>
        </Table>

        <Modal :open="importing !== null" title="Import CSV" tone="success" icon="upload" @close="importing = null">
            <form v-if="importing" id="onsa-import-form" class="space-y-4" @submit.prevent="run">
                <p class="text-sm text-text-muted">
                    For <strong class="text-text">{{ importing.label }}</strong>. No header row is needed; the columns are, in order:
                    examinee no., last name, first name, extension, middle name, middle initial, school, room no., birth date, place of birth, sex.
                    An examinee number that is already listed is updated. Up to 5 MB.
                </p>
                <FormGroup id="onsa-csv" label="CSV file" required :error="form.errors.csv_file">
                    <FileInput id="onsa-csv" accept=".csv" required :invalid="!!form.errors.csv_file" @update:model-value="form.csv_file = $event" />
                </FormGroup>
            </form>
            <template #footer>
                <Button variant="secondary" @click="importing = null">Cancel</Button>
                <Button type="submit" form="onsa-import-form" :disabled="!form.csv_file" :loading="form.processing">Import</Button>
            </template>
        </Modal>
    </StaffLayout>
</template>