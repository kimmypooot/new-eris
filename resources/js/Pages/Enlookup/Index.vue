<script setup>
import { ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Badge from '@/Components/UI/Badge.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import SortableTh from '@/Components/UI/SortableTh.vue';
import Icon from '@/Components/UI/Icon.vue';
import Modal from '@/Components/Feedback/Modal.vue';
import ImportReport from '@/Components/Feedback/ImportReport.vue';
import SearchBox from '@/Components/Forms/SearchBox.vue';
import Select from '@/Components/Forms/Select.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import FormGroup from '@/Components/Forms/FormGroup.vue';
import FileInput from '@/Components/Forms/FileInput.vue';
import { confirm } from '@/Composables/useDialog';
import { useListFilters } from '@/Composables/useListFilters';
import { formatDate } from '@/Utils/format.js';

const props = defineProps({
    schedules: { type: Object, required: true },
    filters: { type: Object, required: true },
    statuses: { type: Array, required: true },
});

const page = usePage();
const filters = useListFilters('/enlookup', props.filters);

const sortBy = (column) => {
    filters.dir = filters.sort === column && filters.dir === 'asc' ? 'desc' : 'asc';
    filters.sort = column;
};

// Add or edit, in one modal.
const editing = ref(null);
const formOpen = ref(false);
const form = useForm({ exam_title: '', exam_date: '', status: 'active' });

const openForm = (schedule = null) => {
    editing.value = schedule;
    form.defaults({
        exam_title: schedule?.exam_title ?? '',
        exam_date: schedule?.exam_date ?? '',
        status: schedule?.status ?? 'active',
    });
    form.reset();
    form.clearErrors();
    formOpen.value = true;
};

const saveForm = () => {
    const options = { preserveScroll: true, onSuccess: () => (formOpen.value = false) };

    editing.value ? form.put(`/enlookup/${editing.value.id}`, options) : form.post('/enlookup', options);
};

const remove = async (schedule) => {
    const confirmed = await confirm({
        title: `Delete "${schedule.exam_title}"?`,
        text: `Its ${schedule.examinees_count} examinee(s) and import history are deleted with it. This cannot be undone.`,
        confirmText: 'Delete',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`/enlookup/${schedule.id}`, { preserveScroll: true });
    }
};

// Import a CSV of examinees into a schedule.
const importing = ref(null);
const importForm = useForm({ csv_file: null });

const openImport = (schedule) => {
    importing.value = schedule;
    importForm.reset();
    importForm.clearErrors();
};

const runImport = () =>
    importForm.post(`/enlookup/${importing.value.id}/import`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => (importing.value = null),
    });
</script>

<template>
    <Head title="ENLOOKUP Management" />

    <StaffLayout>
        <PageHeader
            title="ENLOOKUP Management"
            description="Examination schedules and the examinees that the public lookup can find."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'ENLOOKUP' }]"
        >
            <template #actions>
                <Button @click="openForm()">
                    <Icon name="plus" size="sm" />
                    Add schedule
                </Button>
            </template>
        </PageHeader>

        <ImportReport :report="page.props.flash.import" />

        <div class="mb-4 flex flex-wrap items-center gap-3 rounded-lg border border-border bg-surface p-4">
            <SearchBox v-model="filters.search" label="Search schedules" placeholder="Search by title or status" />
        </div>

        <Table :empty="schedules.data.length === 0">
            <template #empty>
                <EmptyState icon="calendar" title="No schedules" description="Add an examination schedule, then import its examinees from a CSV." />
            </template>
            <thead>
                <tr>
                    <SortableTh column="exam_title" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Exam title</SortableTh>
                    <SortableTh column="exam_date" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Exam date</SortableTh>
                    <SortableTh column="created_at" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Date uploaded</SortableTh>
                    <SortableTh column="status" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Status</SortableTh>
                    <SortableTh column="examinees_count" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Examinees</SortableTh>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="schedule in schedules.data" :key="schedule.id">
                    <td class="font-medium">{{ schedule.exam_title }}</td>
                    <td class="whitespace-nowrap">{{ formatDate(schedule.exam_date) }}</td>
                    <td class="whitespace-nowrap">{{ formatDate(schedule.uploaded) }}</td>
                    <td><Badge :tone="schedule.status_tone">{{ schedule.status_label }}</Badge></td>
                    <td class="font-semibold">{{ schedule.examinees_count }}</td>
                    <td class="whitespace-nowrap text-right">
                        <div class="flex items-center justify-end gap-1">
                            <Button variant="ghost" size="sm" :href="`/enlookup/${schedule.id}/examinees`">
                                <Icon name="users" size="sm" />
                                Examinees
                            </Button>
                            <Button variant="ghost" size="sm" @click="openImport(schedule)">
                                <Icon name="upload" size="sm" />
                                Import
                            </Button>
                            <Button variant="ghost" size="sm" @click="openForm(schedule)">
                                <Icon name="pencil" size="sm" />
                                Edit
                            </Button>
                            <Button variant="ghost" size="sm" @click="remove(schedule)">
                                <Icon name="trash" size="sm" />
                                Delete
                            </Button>
                        </div>
                    </td>
                </tr>
            </tbody>
        </Table>

        <p class="mt-3 text-sm text-text-muted">{{ schedules.total }} schedules</p>
        <Pagination :prev-url="schedules.prev_page_url" :next-url="schedules.next_page_url" :current-page="schedules.current_page" :last-page="schedules.last_page" />

        <Modal :open="formOpen" :title="editing ? 'Edit schedule' : 'Add schedule'" :tone="editing ? 'primary' : 'success'" icon="calendar" @close="formOpen = false">
            <form id="schedule-form" class="space-y-4" @submit.prevent="saveForm">
                <TextInput id="exam-title" v-model="form.exam_title" label="Exam title" required :invalid="!!form.errors.exam_title" />
                <p v-if="form.errors.exam_title" class="text-sm text-danger">{{ form.errors.exam_title }}</p>
                <TextInput id="exam-date" v-model="form.exam_date" type="date" label="Exam date" required :invalid="!!form.errors.exam_date" />
                <p v-if="form.errors.exam_date" class="text-sm text-danger">{{ form.errors.exam_date }}</p>
                <FormGroup id="exam-status" label="Status" required :error="form.errors.status">
                    <Select id="exam-status" v-model="form.status" :options="statuses" />
                </FormGroup>
            </form>
            <template #footer>
                <Button variant="secondary" @click="formOpen = false">Cancel</Button>
                <Button type="submit" form="schedule-form" :loading="form.processing">{{ editing ? 'Save changes' : 'Add schedule' }}</Button>
            </template>
        </Modal>

        <Modal :open="importing !== null" title="Import examinees" tone="success" icon="upload" @close="importing = null">
            <form v-if="importing" id="import-form" class="space-y-4" @submit.prevent="runImport">
                <p class="text-sm text-text-muted">
                    Into <strong class="text-text">{{ importing.exam_title }}</strong>. The CSV needs a header row with
                    <code>lname, fname, mname, date_birth, examinee_no</code>; dates are <code>YYYY-MM-DD</code>. An examinee number that is already on
                    the schedule is updated. Up to 5 MB.
                </p>
                <FormGroup id="csv-file" label="CSV file" required :error="importForm.errors.csv_file">
                    <FileInput id="csv-file" accept=".csv" required :invalid="!!importForm.errors.csv_file" @update:model-value="importForm.csv_file = $event" />
                </FormGroup>
            </form>
            <template #footer>
                <Button variant="secondary" @click="importing = null">Cancel</Button>
                <Button type="submit" form="import-form" :disabled="!importForm.csv_file" :loading="importForm.processing">Import</Button>
            </template>
        </Modal>
    </StaffLayout>
</template>