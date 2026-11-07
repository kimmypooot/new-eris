<script setup>
import { ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Icon from '@/Components/UI/Icon.vue';
import Modal from '@/Components/Feedback/Modal.vue';
import ImportReport from '@/Components/Feedback/ImportReport.vue';
import FormGroup from '@/Components/Forms/FormGroup.vue';
import FileInput from '@/Components/Forms/FileInput.vue';
import { confirm } from '@/Composables/useDialog';

defineProps({
    eligibilities: { type: Array, required: true },
    canDelete: { type: Boolean, default: false },
});

const page = usePage();
const importing = ref(null);
const form = useForm({ csv_file: null });

const open = (eligibility) => {
    importing.value = eligibility;
    form.reset();
    form.clearErrors();
};

const run = () =>
    form.post(`/spels-database/import/${importing.value.value}`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => (importing.value = null),
    });

const removeAll = async (eligibility) => {
    const confirmed = await confirm({
        title: `Delete all ${eligibility.count} records of ${eligibility.label}?`,
        text: 'Every eligible of this eligibility is removed. This cannot be undone; make a backup first.',
        confirmText: 'Delete all',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`/spels-database/import/${eligibility.value}`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Import/Delete Data" />

    <StaffLayout>
        <PageHeader
            title="Import/Delete Data"
            description="Load eligibles from a CSV, or clear an eligibility to load it again."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'SPELS Central Database' }, { label: 'Import/Delete Data' }]"
        />

        <ImportReport :report="page.props.flash.import" />

        <Table>
            <thead>
                <tr>
                    <th scope="col">Type of eligibility</th>
                    <th scope="col">Eligibles</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="eligibility in eligibilities" :key="eligibility.value">
                    <td class="font-medium">{{ eligibility.label }}</td>
                    <td>{{ eligibility.count.toLocaleString() }}</td>
                    <td class="whitespace-nowrap text-right">
                        <div class="flex items-center justify-end gap-1">
                            <Button variant="success" size="sm" @click="open(eligibility)">
                                <Icon name="upload" size="sm" />
                                Import CSV
                            </Button>
                            <Button v-if="canDelete" variant="ghost" size="sm" :disabled="eligibility.count === 0" @click="removeAll(eligibility)">
                                <Icon name="trash" size="sm" />
                                Delete all
                            </Button>
                        </div>
                    </td>
                </tr>
            </tbody>
        </Table>

        <Modal :open="importing !== null" title="Import CSV" tone="success" icon="upload" @close="importing = null">
            <form v-if="importing" id="spels-import-form" class="space-y-4" @submit.prevent="run">
                <p class="text-sm text-text-muted">
                    For <strong class="text-text">{{ importing.label }}</strong>. No header row is needed; the columns are, in order: certificate number, date granted,
                    date of effectivity, last name, first name, middle name, extension, date of birth, place of birth. Dates are <code>YYYY-MM-DD</code> or
                    <code>MM/DD/YYYY</code>. A certificate number that is already listed is updated. Up to 20 MB.
                </p>
                <FormGroup id="spels-csv" label="CSV file" required :error="form.errors.csv_file">
                    <FileInput id="spels-csv" accept=".csv" required :invalid="!!form.errors.csv_file" @update:model-value="form.csv_file = $event" />
                </FormGroup>
            </form>
            <template #footer>
                <Button variant="secondary" @click="importing = null">Cancel</Button>
                <Button type="submit" form="spels-import-form" :disabled="!form.csv_file" :loading="form.processing">Import</Button>
            </template>
        </Modal>
    </StaffLayout>
</template>