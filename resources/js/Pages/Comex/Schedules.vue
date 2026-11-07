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
import Select from '@/Components/Forms/Select.vue';
import Checkbox from '@/Components/Forms/Checkbox.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import FormGroup from '@/Components/Forms/FormGroup.vue';
import { confirm } from '@/Composables/useDialog';
import { formatDate } from '@/Utils/format.js';

defineProps({
    upcoming: { type: Array, required: true },
    past: { type: Object, required: true },
    types: { type: Array, required: true },
});

// Add or edit, in one modal.
const editing = ref(null);
const formOpen = ref(false);
const form = useForm({ exam_date: '', exam_type: '', total_slots: '', remarks: '' });

const openForm = (schedule = null) => {
    editing.value = schedule;
    form.defaults({
        exam_date: schedule?.exam_date ?? '',
        exam_type: schedule?.exam_type ?? '',
        total_slots: schedule ? String(schedule.total_slots) : '',
        remarks: schedule?.remarks ?? '',
    });
    form.reset();
    form.clearErrors();
    formOpen.value = true;
};

const saveForm = () => {
    const options = { preserveScroll: true, onSuccess: () => (formOpen.value = false) };

    editing.value ? form.put(`/comex/schedules/${editing.value.id}`, options) : form.post('/comex/schedules', options);
};

const setPublished = (schedule, published) => router.patch(`/comex/schedules/${schedule.id}/publish`, { published }, { preserveScroll: true });

const remove = async (schedule) => {
    const confirmed = await confirm({
        title: `Delete the ${formatDate(schedule.exam_date)} schedule?`,
        text: 'Only a date with no examinees can be deleted.',
        confirmText: 'Delete',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`/comex/schedules/${schedule.id}`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="COMEX Management" />

    <StaffLayout>
        <PageHeader
            title="COMEX Management"
            description="Computerized examination dates, their slots and registrations."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'COMEX Schedules' }]"
        >
            <template #actions>
                <Button variant="outline" href="/comex/report">
                    <Icon name="chartBar" size="sm" />
                    Examinees report
                </Button>
                <Button @click="openForm()">
                    <Icon name="plus" size="sm" />
                    Add schedule
                </Button>
            </template>
        </PageHeader>

        <h2 class="mb-2 text-base font-semibold text-text">Upcoming schedules</h2>
        <Table :empty="upcoming.length === 0">
            <template #empty>
                <EmptyState icon="calendar" title="No upcoming schedules" description="Add a COMEX date to open registrations." />
            </template>
            <thead>
                <tr>
                    <th scope="col">Date of exam</th>
                    <th scope="col">Type</th>
                    <th scope="col">Total slots</th>
                    <th scope="col">Paid</th>
                    <th scope="col">Pending</th>
                    <th scope="col">Slots left</th>
                    <th scope="col">Remarks</th>
                    <th scope="col">Published to COMEXAMS</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="schedule in upcoming" :key="schedule.id">
                    <td class="font-medium whitespace-nowrap">{{ formatDate(schedule.exam_date) }}</td>
                    <td>{{ schedule.exam_type_label }}</td>
                    <td>{{ schedule.total_slots }}</td>
                    <td>{{ schedule.paid_count }}</td>
                    <td>{{ schedule.pending_count }}</td>
                    <td><Badge :tone="schedule.available > 0 ? 'success' : 'danger'">{{ schedule.available }}</Badge></td>
                    <td>{{ schedule.remarks }}</td>
                    <td>
                        <Checkbox :id="`published-${schedule.id}`" :model-value="schedule.published" :label="schedule.published ? 'Published' : 'Hidden'" @update:model-value="setPublished(schedule, $event)" />
                    </td>
                    <td class="whitespace-nowrap text-right">
                        <div class="flex items-center justify-end gap-1">
                            <Button variant="ghost" size="sm" :href="`/comex/schedules/${schedule.id}/examinees`">
                                <Icon name="users" size="sm" />
                                Examinees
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

        <h2 class="mt-8 mb-2 text-base font-semibold text-text">Past schedules</h2>
        <Table :empty="past.data.length === 0">
            <template #empty>
                <EmptyState icon="clock" title="No past schedules" />
            </template>
            <thead>
                <tr>
                    <th scope="col">Date of exam</th>
                    <th scope="col">Type</th>
                    <th scope="col">Total slots</th>
                    <th scope="col">Paid</th>
                    <th scope="col">Pending</th>
                    <th scope="col">Slots left</th>
                    <th scope="col">Remarks</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="schedule in past.data" :key="schedule.id">
                    <td class="font-medium whitespace-nowrap">{{ formatDate(schedule.exam_date) }}</td>
                    <td>{{ schedule.exam_type_label }}</td>
                    <td>{{ schedule.total_slots }}</td>
                    <td>{{ schedule.paid_count }}</td>
                    <td>{{ schedule.pending_count }}</td>
                    <td>{{ schedule.available }}</td>
                    <td>{{ schedule.remarks }}</td>
                    <td class="whitespace-nowrap text-right">
                        <div class="flex items-center justify-end gap-1">
                            <Button variant="ghost" size="sm" :href="`/comex/schedules/${schedule.id}/examinees`">
                                <Icon name="users" size="sm" />
                                Examinees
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
        <Pagination :prev-url="past.prev_page_url" :next-url="past.next_page_url" :current-page="past.current_page" :last-page="past.last_page" />

        <Modal :open="formOpen" :title="editing ? 'Edit COMEX schedule' : 'Add COMEX schedule'" :tone="editing ? 'primary' : 'success'" icon="calendar" @close="formOpen = false">
            <form id="comex-schedule-form" class="space-y-4" @submit.prevent="saveForm">
                <div>
                    <TextInput id="comex-date" v-model="form.exam_date" type="date" label="Date of exam" required :invalid="!!form.errors.exam_date" />
                    <p v-if="form.errors.exam_date" class="mt-1 text-sm text-danger">{{ form.errors.exam_date }}</p>
                </div>
                <FormGroup id="comex-type" label="Type of exam" required :error="form.errors.exam_type">
                    <Select id="comex-type" v-model="form.exam_type" :options="types" placeholder="Select type of exam" required />
                </FormGroup>
                <div>
                    <TextInput id="comex-slots" v-model="form.total_slots" type="number" label="Total number of slots" required :invalid="!!form.errors.total_slots" />
                    <p v-if="form.errors.total_slots" class="mt-1 text-sm text-danger">{{ form.errors.total_slots }}</p>
                    <p v-else-if="editing" class="mt-1 text-xs text-text-muted">Slots left are the total minus the examinees who have paid.</p>
                </div>
                <TextInput id="comex-remarks" v-model="form.remarks" label="Remarks" :invalid="!!form.errors.remarks" />
            </form>
            <template #footer>
                <Button variant="secondary" @click="formOpen = false">Cancel</Button>
                <Button type="submit" form="comex-schedule-form" :loading="form.processing">{{ editing ? 'Save changes' : 'Add schedule' }}</Button>
            </template>
        </Modal>
    </StaffLayout>
</template>