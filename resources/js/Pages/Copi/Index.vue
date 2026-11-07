<script setup>
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Badge from '@/Components/UI/Badge.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Icon from '@/Components/UI/Icon.vue';
import Modal from '@/Components/Feedback/Modal.vue';
import SearchBox from '@/Components/Forms/SearchBox.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import FormGroup from '@/Components/Forms/FormGroup.vue';
import FileInput from '@/Components/Forms/FileInput.vue';
import { confirm } from '@/Composables/useDialog';
import { useListFilters } from '@/Composables/useListFilters';
import { formatDate } from '@/Utils/format.js';

const props = defineProps({
    records: { type: Object, required: true },
    search: { type: String, default: '' },
    subjects: { type: Array, required: true },
});

const filters = useListFilters('/copi', { search: props.search });

// Add or edit, in one modal.
const editing = ref(null);
const formOpen = ref(false);
const blank = { name: '', subjects: [], docket_no: '', reso_no: '', date_reso: '', decision: '', error: '', correction: '', remarks: '', resolution_file: null };
const form = useForm({ ...blank });

const openForm = (record = null) => {
    editing.value = record;
    form.defaults(record ? { ...blank, ...record, subjects: [...record.subjects], remarks: record.remarks ?? '' } : { ...blank });
    form.reset();
    form.clearErrors();
    formOpen.value = true;
};

const saveForm = () => {
    const options = { forceFormData: true, preserveScroll: true, onSuccess: () => (formOpen.value = false) };

    // A file can only be sent with POST, so an edit is a POST that says it is a PUT.
    editing.value
        ? form.transform((data) => ({ ...data, _method: 'put' })).post(`/copi/${editing.value.id}`, options)
        : form.post('/copi', options);
};

const remove = async (record) => {
    const confirmed = await confirm({
        title: `Delete the record of ${record.name}?`,
        text: 'The resolution file is deleted with it. This cannot be undone.',
        confirmText: 'Delete',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`/copi/${record.id}`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="COPI Database" />

    <StaffLayout>
        <PageHeader
            title="Correction of Personal Information"
            description="Resolutions that correct an examinee's personal information."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'COPI Database' }]"
        >
            <template #actions>
                <Button @click="openForm()">
                    <Icon name="plus" size="sm" />
                    Add record
                </Button>
            </template>
        </PageHeader>

        <div class="mb-4 flex flex-wrap items-center gap-3 rounded-lg border border-border bg-surface p-4">
            <SearchBox v-model="filters.search" label="Search records" placeholder="Search by name, docket, resolution, error or correction" />
        </div>

        <Table :empty="records.data.length === 0">
            <template #empty>
                <EmptyState icon="documentText" title="No records" description="Add a record, or try another search." />
            </template>
            <thead>
                <tr>
                    <th scope="col">Name</th>
                    <th scope="col">Subject</th>
                    <th scope="col">Docket no.</th>
                    <th scope="col">Resolution no.</th>
                    <th scope="col">Date of resolution</th>
                    <th scope="col">Decision</th>
                    <th scope="col">Error</th>
                    <th scope="col">Correction</th>
                    <th scope="col">Remarks</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="record in records.data" :key="record.id">
                    <td class="font-medium">{{ record.name }}</td>
                    <td>
                        <div class="flex flex-wrap gap-1"><Badge v-for="subject in record.subjects" :key="subject" tone="info">{{ subject }}</Badge></div>
                    </td>
                    <td>{{ record.docket_no }}</td>
                    <td>{{ record.reso_no }}</td>
                    <td class="whitespace-nowrap">{{ formatDate(record.date_reso) }}</td>
                    <td>{{ record.decision }}</td>
                    <td>{{ record.error }}</td>
                    <td>{{ record.correction }}</td>
                    <td>{{ record.remarks }}</td>
                    <td class="whitespace-nowrap text-right">
                        <div class="flex items-center justify-end gap-1">
                            <Button v-if="record.has_file" variant="ghost" size="sm" :href="`/copi/${record.id}/file`" external>
                                <Icon name="download" size="sm" />
                                File
                            </Button>
                            <Button variant="ghost" size="sm" @click="openForm(record)">
                                <Icon name="pencil" size="sm" />
                                Edit
                            </Button>
                            <Button variant="ghost" size="sm" @click="remove(record)">
                                <Icon name="trash" size="sm" />
                                Delete
                            </Button>
                        </div>
                    </td>
                </tr>
            </tbody>
        </Table>

        <p class="mt-3 text-sm text-text-muted">{{ records.total }} records</p>
        <Pagination :prev-url="records.prev_page_url" :next-url="records.next_page_url" :current-page="records.current_page" :last-page="records.last_page" />

        <Modal :open="formOpen" :title="editing ? 'Edit record' : 'Add record'" :tone="editing ? 'primary' : 'success'" icon="documentText" size="lg" @close="formOpen = false">
            <form id="copi-form" class="space-y-4" @submit.prevent="saveForm">
                <TextInput id="copi-name" v-model="form.name" label="Name" required :invalid="!!form.errors.name" />
                <p v-if="form.errors.name" class="text-sm text-danger">{{ form.errors.name }}</p>

                <fieldset>
                    <legend class="mb-1 text-sm font-medium text-text">Subject <span class="text-danger">*</span></legend>
                    <div class="grid grid-cols-2 gap-x-4 gap-y-1 sm:grid-cols-3">
                        <label v-for="subject in subjects" :key="subject" class="flex items-center gap-2 text-sm text-text">
                            <input v-model="form.subjects" type="checkbox" :value="subject" class="h-4 w-4 rounded border-border-strong text-primary focus:ring-focus-ring" />
                            {{ subject }}
                        </label>
                    </div>
                    <p v-if="form.errors.subjects" class="mt-1 text-sm text-danger">{{ form.errors.subjects }}</p>
                </fieldset>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <TextInput id="copi-docket" v-model="form.docket_no" label="Docket no." required :invalid="!!form.errors.docket_no" />
                        <p v-if="form.errors.docket_no" class="mt-1 text-sm text-danger">{{ form.errors.docket_no }}</p>
                    </div>
                    <div>
                        <TextInput id="copi-reso" v-model="form.reso_no" label="Resolution no." required :invalid="!!form.errors.reso_no" />
                        <p v-if="form.errors.reso_no" class="mt-1 text-sm text-danger">{{ form.errors.reso_no }}</p>
                    </div>
                    <div>
                        <TextInput id="copi-date" v-model="form.date_reso" type="date" label="Date of resolution" required :invalid="!!form.errors.date_reso" />
                        <p v-if="form.errors.date_reso" class="mt-1 text-sm text-danger">{{ form.errors.date_reso }}</p>
                    </div>
                    <div>
                        <TextInput id="copi-decision" v-model="form.decision" label="Decision" required :invalid="!!form.errors.decision" />
                        <p v-if="form.errors.decision" class="mt-1 text-sm text-danger">{{ form.errors.decision }}</p>
                    </div>
                    <div>
                        <TextInput id="copi-error" v-model="form.error" label="Error" required :invalid="!!form.errors.error" />
                        <p v-if="form.errors.error" class="mt-1 text-sm text-danger">{{ form.errors.error }}</p>
                    </div>
                    <div>
                        <TextInput id="copi-correction" v-model="form.correction" label="Correction" required :invalid="!!form.errors.correction" />
                        <p v-if="form.errors.correction" class="mt-1 text-sm text-danger">{{ form.errors.correction }}</p>
                    </div>
                </div>

                <TextInput id="copi-remarks" v-model="form.remarks" label="Remarks" :invalid="!!form.errors.remarks" />

                <FormGroup
                    id="copi-file"
                    label="Resolution file"
                    :required="!editing"
                    :helper-text="editing && editing.has_file ? 'A file is on record. Choose another only to replace it. PDF, DOC or DOCX, up to 10 MB.' : 'PDF, DOC or DOCX, up to 10 MB.'"
                    :error="form.errors.resolution_file"
                >
                    <FileInput id="copi-file" accept=".pdf,.doc,.docx" :required="!editing" :invalid="!!form.errors.resolution_file" @update:model-value="form.resolution_file = $event" />
                </FormGroup>
            </form>
            <template #footer>
                <Button variant="secondary" @click="formOpen = false">Cancel</Button>
                <Button type="submit" form="copi-form" :loading="form.processing">{{ editing ? 'Save changes' : 'Add record' }}</Button>
            </template>
        </Modal>
    </StaffLayout>
</template>