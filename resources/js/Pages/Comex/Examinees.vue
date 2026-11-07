<script setup>
import { computed, ref } from 'vue';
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
import Select from '@/Components/Forms/Select.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import FormGroup from '@/Components/Forms/FormGroup.vue';
import { confirm } from '@/Composables/useDialog';
import { useListFilters } from '@/Composables/useListFilters';
import { formatDate } from '@/Utils/format.js';

const props = defineProps({
    schedule: { type: Object, required: true },
    examinees: { type: Object, required: true },
    filters: { type: Object, required: true },
    moveTargets: { type: Array, required: true },
    history: { type: Array, default: null },
});

const base = `/comex/schedules/${props.schedule.id}`;
const filters = useListFilters(`${base}/examinees`, props.filters);
const statusOptions = [
    { value: '', label: 'All applicants' },
    { value: 'pending', label: 'Pending applicants (no OR)' },
    { value: 'paid', label: 'Registered examinees (with OR)' },
];

// Add or edit an examinee, in one modal.
const editing = ref(null);
const formOpen = ref(false);
const form = useForm({ name: '', date_birth: '', email: '', mobile_no: '', agency: '', remarks: '' });

const openForm = (examinee = null) => {
    editing.value = examinee;
    form.defaults({
        name: examinee?.name ?? '',
        date_birth: examinee?.date_birth ?? '',
        email: examinee?.email ?? '',
        mobile_no: examinee?.mobile_no ?? '',
        agency: examinee?.agency ?? '',
        remarks: examinee?.remarks ?? '',
    });
    form.reset();
    form.clearErrors();
    formOpen.value = true;
};

const saveForm = () => {
    const options = { preserveScroll: true, onSuccess: () => (formOpen.value = false) };

    editing.value ? form.put(`/comex/examinees/${editing.value.id}`, options) : form.post(`${base}/examinees`, options);
};

// The official receipt, which confirms the slot.
const receiptFor = ref(null);
const receiptForm = useForm({ or_no: '', or_date: '' });

const openReceipt = (examinee) => {
    receiptFor.value = examinee;
    receiptForm.defaults({ or_no: examinee.or_no ?? '', or_date: examinee.or_date ?? '' });
    receiptForm.reset();
    receiptForm.clearErrors();
};

const saveReceipt = () => receiptForm.post(`/comex/examinees/${receiptFor.value.id}/receipt`, { preserveScroll: true, onSuccess: () => (receiptFor.value = null) });

// Moving the ticked examinees to another date.
const selected = ref([]);
const moveOpen = ref(false);
const moveForm = useForm({ examinee_ids: [], to_schedule_id: '' });
const allTicked = computed(() => props.examinees.data.length > 0 && props.examinees.data.every((examinee) => selected.value.includes(examinee.id)));

const toggleAll = () => (selected.value = allTicked.value ? [] : props.examinees.data.map((examinee) => examinee.id));

const openMove = () => {
    moveForm.reset();
    moveForm.clearErrors();
    moveOpen.value = true;
};

const move = () =>
    moveForm
        .transform((data) => ({ ...data, examinee_ids: selected.value }))
        .post(`${base}/move`, { preserveScroll: true, onSuccess: () => ((moveOpen.value = false), (selected.value = [])) });

// The history of one examinee, fetched when asked for.
const historyOf = ref(null);

const openHistory = (examinee) => {
    historyOf.value = examinee;
    router.reload({ only: ['history'], data: { history: examinee.id }, preserveScroll: true });
};

const remove = async (examinee) => {
    const confirmed = await confirm({
        title: `Delete ${examinee.name}?`,
        text: 'The examinee is removed from this date.',
        confirmText: 'Delete',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`/comex/examinees/${examinee.id}`, { preserveScroll: true });
    }
};

const purge = async () => {
    const confirmed = await confirm({
        title: 'Purge unpaid examinees?',
        text: 'Every examinee on this date without an OR number is deleted. This cannot be undone.',
        confirmText: 'Purge',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`${base}/unpaid`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head :title="`COMEX examinees ${formatDate(schedule.exam_date)}`" />

    <StaffLayout>
        <PageHeader
            :title="`${schedule.exam_type_label} examination, ${formatDate(schedule.exam_date)}`"
            :description="`${schedule.paid_count} of ${schedule.total_slots} slots taken by paid examinees; ${schedule.available} left.`"
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'COMEX Schedules', href: '/comex/schedules' }, { label: 'Examinees' }]"
        >
            <template #actions>
                <Button variant="success" @click="openForm()">
                    <Icon name="userPlus" size="sm" />
                    Add examinee
                </Button>
                <Button variant="outline" :href="`${base}/export`" external>
                    <Icon name="download" size="sm" />
                    Export
                </Button>
                <Button variant="outline" :disabled="selected.length === 0" @click="openMove">
                    <Icon name="refresh" size="sm" />
                    Move selected ({{ selected.length }})
                </Button>
                <Button variant="danger" @click="purge">
                    <Icon name="trash" size="sm" />
                    Purge unpaid
                </Button>
            </template>
        </PageHeader>

        <div class="mb-4 flex flex-wrap items-center gap-3 rounded-lg border border-border bg-surface p-4">
            <SearchBox v-model="filters.search" label="Search examinees" placeholder="Search by name, email, agency or OR no." />
            <div class="w-72">
                <label for="status" class="sr-only">Filter applicants</label>
                <Select id="status" v-model="filters.status" :options="statusOptions" />
            </div>
        </div>

        <Table :empty="examinees.data.length === 0">
            <template #empty>
                <EmptyState icon="users" title="No examinees" description="Nothing matches, or no one is registered for this date yet." />
            </template>
            <thead>
                <tr>
                    <th scope="col">
                        <input type="checkbox" :checked="allTicked" aria-label="Select all examinees on this page" class="h-4 w-4 rounded border-border-strong" @change="toggleAll" />
                    </th>
                    <th scope="col">Full name</th>
                    <th scope="col">Date of birth</th>
                    <th scope="col">Age</th>
                    <th scope="col">Email</th>
                    <th scope="col">Contact no.</th>
                    <th scope="col">Agency</th>
                    <th scope="col">OR no.</th>
                    <th scope="col">Date of OR</th>
                    <th scope="col">Action officer</th>
                    <th scope="col">Remarks</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="examinee in examinees.data" :key="examinee.id">
                    <td>
                        <input v-model="selected" type="checkbox" :value="examinee.id" :aria-label="`Select ${examinee.name}`" class="h-4 w-4 rounded border-border-strong" />
                    </td>
                    <td class="font-medium">{{ examinee.name }}</td>
                    <td class="whitespace-nowrap">{{ formatDate(examinee.date_birth) }}</td>
                    <td>{{ examinee.age }}</td>
                    <td class="break-all">{{ examinee.email }}</td>
                    <td class="whitespace-nowrap">{{ examinee.mobile_no }}</td>
                    <td>{{ examinee.agency }}</td>
                    <td>
                        <Badge v-if="examinee.or_no" tone="success">{{ examinee.or_no }}</Badge>
                        <Badge v-else tone="warning">Pending</Badge>
                    </td>
                    <td class="whitespace-nowrap">{{ formatDate(examinee.or_date) }}</td>
                    <td>{{ examinee.action_officer }}</td>
                    <td>{{ examinee.remarks }}</td>
                    <td class="whitespace-nowrap text-right">
                        <div class="flex items-center justify-end gap-1">
                            <Button variant="ghost" size="sm" @click="openReceipt(examinee)">
                                <Icon name="documentText" size="sm" />
                                {{ examinee.or_no ? 'OR' : 'Add OR' }}
                            </Button>
                            <Button variant="ghost" size="sm" @click="openForm(examinee)">
                                <Icon name="pencil" size="sm" />
                                Edit
                            </Button>
                            <Button variant="ghost" size="sm" @click="openHistory(examinee)">
                                <Icon name="clock" size="sm" />
                                History
                            </Button>
                            <Button variant="ghost" size="sm" @click="remove(examinee)">
                                <Icon name="trash" size="sm" />
                                Delete
                            </Button>
                        </div>
                    </td>
                </tr>
            </tbody>
        </Table>

        <p class="mt-3 text-sm text-text-muted">{{ examinees.total }} examinees</p>
        <Pagination :prev-url="examinees.prev_page_url" :next-url="examinees.next_page_url" :current-page="examinees.current_page" :last-page="examinees.last_page" />

        <Modal :open="formOpen" :title="editing ? 'Edit examinee' : 'Add examinee'" :tone="editing ? 'primary' : 'success'" icon="user" @close="formOpen = false">
            <form id="comex-examinee-form" class="space-y-4" @submit.prevent="saveForm">
                <div>
                    <TextInput id="ex-name" v-model="form.name" label="Full name" required :invalid="!!form.errors.name" />
                    <p v-if="form.errors.name" class="mt-1 text-sm text-danger">{{ form.errors.name }}</p>
                </div>
                <div>
                    <TextInput id="ex-dob" v-model="form.date_birth" type="date" label="Date of birth" required :invalid="!!form.errors.date_birth" />
                    <p v-if="form.errors.date_birth" class="mt-1 text-sm text-danger">{{ form.errors.date_birth }}</p>
                </div>
                <div>
                    <TextInput id="ex-email" v-model="form.email" type="email" label="Email" required :invalid="!!form.errors.email" />
                    <p v-if="form.errors.email" class="mt-1 text-sm text-danger">{{ form.errors.email }}</p>
                </div>
                <div>
                    <TextInput id="ex-mobile" v-model="form.mobile_no" label="Contact no." required :invalid="!!form.errors.mobile_no" />
                    <p v-if="form.errors.mobile_no" class="mt-1 text-sm text-danger">{{ form.errors.mobile_no }}</p>
                </div>
                <div>
                    <TextInput id="ex-agency" v-model="form.agency" label="Agency" required :invalid="!!form.errors.agency" />
                    <p v-if="form.errors.agency" class="mt-1 text-sm text-danger">{{ form.errors.agency }}</p>
                </div>
                <TextInput id="ex-remarks" v-model="form.remarks" label="Remarks" :invalid="!!form.errors.remarks" />
            </form>
            <template #footer>
                <Button variant="secondary" @click="formOpen = false">Cancel</Button>
                <Button type="submit" form="comex-examinee-form" :loading="form.processing">{{ editing ? 'Save changes' : 'Add examinee' }}</Button>
            </template>
        </Modal>

        <Modal :open="receiptFor !== null" title="Official receipt" tone="success" icon="documentText" @close="receiptFor = null">
            <form v-if="receiptFor" id="comex-receipt-form" class="space-y-4" @submit.prevent="saveReceipt">
                <p class="text-sm text-text-muted">
                    <strong class="text-text">{{ receiptFor.name }}</strong>
                    <template v-if="!receiptFor.or_no">: recording the receipt confirms the slot and emails the examinee.</template>
                </p>
                <div>
                    <TextInput id="or-no" v-model="receiptForm.or_no" label="OR number" required :invalid="!!receiptForm.errors.or_no" />
                    <p v-if="receiptForm.errors.or_no" class="mt-1 text-sm text-danger">{{ receiptForm.errors.or_no }}</p>
                </div>
                <div>
                    <TextInput id="or-date" v-model="receiptForm.or_date" type="date" label="Date of OR" required :invalid="!!receiptForm.errors.or_date" />
                    <p v-if="receiptForm.errors.or_date" class="mt-1 text-sm text-danger">{{ receiptForm.errors.or_date }}</p>
                </div>
            </form>
            <template #footer>
                <Button variant="secondary" @click="receiptFor = null">Cancel</Button>
                <Button type="submit" form="comex-receipt-form" variant="success" :loading="receiptForm.processing">Save</Button>
            </template>
        </Modal>

        <Modal :open="moveOpen" title="Move examinees to another schedule" tone="primary" icon="refresh" @close="moveOpen = false">
            <form id="comex-move-form" class="space-y-4" @submit.prevent="move">
                <p class="text-sm text-text-muted">{{ selected.length }} examinee(s) selected. Those who have paid need a slot on the new date.</p>
                <FormGroup id="move-to" label="New exam date" required :error="moveForm.errors.to_schedule_id || moveForm.errors.examinee_ids">
                    <Select id="move-to" v-model="moveForm.to_schedule_id" :options="moveTargets" placeholder="Select a new exam date" required />
                </FormGroup>
            </form>
            <template #footer>
                <Button variant="secondary" @click="moveOpen = false">Cancel</Button>
                <Button type="submit" form="comex-move-form" :disabled="!moveForm.to_schedule_id" :loading="moveForm.processing">Move</Button>
            </template>
        </Modal>

        <Modal :open="historyOf !== null" :title="historyOf ? `History of ${historyOf.name}` : 'History'" icon="clock" size="lg" @close="historyOf = null">
            <p v-if="history === null" class="py-6 text-center text-sm text-text-muted">Loading...</p>
            <p v-else-if="history.length === 0" class="py-6 text-center text-sm text-text-muted">No history yet.</p>
            <ul v-else class="divide-y divide-border">
                <li v-for="entry in history" :key="entry.id" class="py-2 text-sm">
                    <p class="text-text"><span class="font-medium">{{ entry.action }}</span> <span class="text-text-muted">by {{ entry.by ?? 'unknown' }}</span></p>
                    <p v-if="entry.detail" class="text-xs break-words text-text-muted">{{ entry.detail }}</p>
                    <p class="text-xs text-text-muted">{{ entry.at }}</p>
                </li>
            </ul>
            <template #footer>
                <Button variant="secondary" @click="historyOf = null">Close</Button>
            </template>
        </Modal>
    </StaffLayout>
</template>