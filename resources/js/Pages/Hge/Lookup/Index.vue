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
import ColumnFilter from '@/Components/Hge/ColumnFilter.vue';
import { confirm, toast } from '@/Composables/useDialog';
import { useListFilters } from '@/Composables/useListFilters';
import { formatDate } from '@/Utils/format.js';
import { errorMessage, request } from '@/Utils/http.js';

const props = defineProps({
    records: { type: Object, required: true },
    filters: { type: Object, required: true },
    schools: { type: Array, required: true },
    years: { type: Array, required: true },
    honors: { type: Array, required: true },
    canEdit: { type: Boolean, default: false },
});

// The page's filters live in the query string; the column filters travel as one JSON value.
const query = useListFilters('/hge/lookup', {
    search: props.filters.search ?? '',
    school_id: props.filters.school_id ?? '',
    year: props.filters.year ?? '',
    status: props.filters.status ?? '',
    cf: Object.keys(props.filters.cf ?? {}).length ? JSON.stringify(props.filters.cf) : '',
    sort: props.filters.sort ?? '',
    dir: props.filters.dir === 'desc' ? 'desc' : '',
});

const columnFilters = computed(() => (query.cf ? JSON.parse(query.cf) : {}));

// What the filter boxes send so the values they offer match the other filters.
const otherFilters = (column) => {
    const rest = { ...columnFilters.value };
    delete rest[column];

    return Object.fromEntries(
        Object.entries({ search: query.search, school_id: query.school_id, year: query.year, status: query.status, cf: Object.keys(rest).length ? JSON.stringify(rest) : '' }).filter(([, value]) => value !== ''),
    );
};

const applyColumn = (column, values) => {
    const next = { ...columnFilters.value };
    values.length ? (next[column] = values) : delete next[column];
    query.cf = Object.keys(next).length ? JSON.stringify(next) : '';
};

const sortBy = (column, dir) => {
    query.sort = column;
    query.dir = dir === 'desc' ? 'desc' : '';
};

const sortDirOf = (column) => (query.sort === column ? (query.dir === 'desc' ? 'desc' : 'asc') : null);

const hasFilters = computed(() => query.search || query.school_id || query.year || query.status || query.cf);

const reset = () => {
    Object.assign(query, { search: '', school_id: '', year: '', status: '', cf: '', sort: '', dir: '' });
};

const honorTone = { 'SUMMA CUM LAUDE': 'warning', 'MAGNA CUM LAUDE': 'info', 'CUM LAUDE': 'success' };
const statusMeta = { approved: { tone: 'success', label: 'Approved' }, processing: { tone: 'warning', label: 'Processing' } };

const columns = [
    { key: 'name', label: 'Name' },
    { key: 'course', label: 'Course' },
    { key: 'school', label: 'School' },
    { key: 'honor', label: 'Latin Honor' },
    { key: 'graduated', label: 'Graduated', format: formatDate },
    { key: 'status', label: 'HGE status' },
    { key: 'applied', label: 'Applied', format: formatDate },
    { key: 'approved', label: 'Approved', format: formatDate },
];

// Admin: correct a saved record, or remove it with a reason.
// The duplicates an administrator confirmed and removed against a saved record.
const findings = ref(null);

const showFindings = async (record) => {
    const result = await request('GET', `/hge/lookup/${record.id}/duplicates`);

    result.ok ? (findings.value = result.data) : toast.error(errorMessage(result));
};

const editing = ref(null);
const removing = ref(null);
const editForm = useForm({ graduate_name: '', course: '', latin_honor: '', graduation_date: '', graduation_year: '' });
const removeForm = useForm({ reason: '' });

const openEdit = (record) => {
    editing.value = record;
    editForm.defaults({
        graduate_name: record.graduate_name,
        course: record.course,
        latin_honor: record.latin_honor,
        graduation_date: record.graduation_date ?? '',
        graduation_year: String(record.graduation_year),
    });
    editForm.reset();
    editForm.clearErrors();
};

// The year follows the date whenever there is one.
const effectiveYear = computed(() => (editForm.graduation_date ? editForm.graduation_date.slice(0, 4) : editForm.graduation_year));

const saveEdit = () => {
    editForm
        .transform((data) => ({ ...data, graduation_year: effectiveYear.value }))
        .put(`/hge/lookup/${editing.value.id}`, { preserveScroll: true, onSuccess: () => (editing.value = null) });
};

// The HGE application: filed (anyone), approved (administrator), reverted a step at a time.
const dating = ref(null);
const dateForm = useForm({ application_date: '', approval_date: '' });
const today = () => new Date().toISOString().slice(0, 10);

const openDate = (kind, record) => {
    dating.value = { kind, record };
    dateForm.defaults({ application_date: today(), approval_date: today() });
    dateForm.reset();
    dateForm.clearErrors();
};

const saveDate = () => {
    const { kind, record } = dating.value;
    const options = { preserveScroll: true, onSuccess: () => (dating.value = null) };

    kind === 'apply'
        ? dateForm.transform(({ application_date }) => ({ application_date })).post(`/hge/lookup/${record.id}/application`, options)
        : dateForm.transform(({ approval_date }) => ({ approval_date })).patch(`/hge/lookup/${record.id}/application`, options);
};

const revert = async (record) => {
    const approval = record.status === 'approved';
    const confirmed = await confirm({
        title: approval ? 'Revert the approval?' : 'Revert the application?',
        text: approval ? 'The application goes back to processing, keeping its date of application.' : 'The applicant goes back to "not applied".',
        confirmText: 'Revert',
        tone: 'danger',
    });

    confirmed && router.delete(`/hge/lookup/${record.id}/application`, { preserveScroll: true });
};

// Fill in the date of graduation of a whole school and year at once (lists that never had a date column).
const bulkOpen = ref(false);
const bulkYears = ref([]);
const bulkForm = useForm({ school_id: '', year: '', graduation_date: '' });

const openBulkDate = () => {
    bulkForm.reset();
    bulkForm.clearErrors();
    bulkYears.value = [];
    bulkOpen.value = true;
};

const loadBulkYears = async (schoolId) => {
    bulkForm.year = '';
    bulkYears.value = [];

    if (schoolId) {
        const result = await request('GET', `/hge/lookup/school-years?school_id=${schoolId}`);
        result.ok && (bulkYears.value = result.data.years);
    }
};

const saveBulkDate = () => bulkForm.post('/hge/lookup/bulk-date', { preserveScroll: true, onSuccess: () => (bulkOpen.value = false) });

const openRemove = (record) => {
    removing.value = record;
    removeForm.reset();
    removeForm.clearErrors();
};

const saveRemove = () => {
    removeForm.delete(`/hge/lookup/${removing.value.id}`, { preserveScroll: true, onSuccess: () => (removing.value = null) });
};
</script>

<template>
    <Head title="Honor Grad Look-Up" />

    <StaffLayout>
        <PageHeader
            title="Honor Grad Look-Up"
            description="Check whether an applicant holds a Latin Honor for a school and year."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'HGE Latin Honor' }, { label: 'Honor Grad Look-Up' }]"
        >
            <template v-if="canEdit" #actions>
                <Button variant="outline" @click="openBulkDate">
                    <Icon name="calendar" size="sm" />
                    Bulk update date
                </Button>
            </template>
        </PageHeader>

        <div class="mb-4 grid gap-3 rounded-lg border border-border bg-surface p-4 sm:grid-cols-2 lg:grid-cols-4">
            <SearchBox v-model="query.search" label="Search by name" placeholder="Search by name" />
            <div>
                <label for="hge-school" class="sr-only">School</label>
                <Select id="hge-school" v-model="query.school_id" :options="[{ value: '', label: 'All schools' }, ...schools]" />
            </div>
            <div>
                <label for="hge-year" class="sr-only">Year graduated</label>
                <Select id="hge-year" v-model="query.year" :options="[{ value: '', label: 'All years' }, ...years.map((year) => ({ value: year, label: String(year) }))]" />
            </div>
            <div class="flex gap-2">
                <div class="flex-1">
                    <label for="hge-status" class="sr-only">Application status</label>
                    <Select
                        id="hge-status"
                        v-model="query.status"
                        :options="[{ value: '', label: 'Any status' }, { value: 'pending', label: 'Needs action' }, { value: 'approved', label: 'Approved' }]"
                    />
                </div>
                <Button v-if="hasFilters" variant="secondary" @click="reset">Reset</Button>
            </div>
        </div>

        <Table :empty="records.data.length === 0">
            <template #empty>
                <EmptyState icon="search" title="No matching records" description="Try another name, or clear the filters." />
            </template>
            <thead>
                <tr>
                    <th v-for="column in columns" :key="column.key" scope="col" :aria-sort="sortDirOf(column.key) ? (sortDirOf(column.key) === 'asc' ? 'ascending' : 'descending') : 'none'">
                        <span class="inline-flex items-center gap-1 whitespace-nowrap">
                            {{ column.label }}
                            <ColumnFilter
                                :column="column.key"
                                :label="column.label"
                                :query="otherFilters(column.key)"
                                :selected="columnFilters[column.key] ?? []"
                                :sort-dir="sortDirOf(column.key)"
                                :format="column.format"
                                @apply="applyColumn(column.key, $event)"
                                @sort="sortBy(column.key, $event)"
                            />
                        </span>
                    </th>
                    <th scope="col">Source</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="record in records.data" :key="record.id">
                    <td class="font-medium">
                        {{ record.graduate_name }}
                        <div class="mt-0.5 flex flex-wrap gap-1">
                            <Badge v-if="record.is_duplicate" tone="warning">Duplicate</Badge>
                            <button v-if="record.duplicate_findings > 0" type="button" class="rounded-md focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring" :title="record.duplicate_tooltip" @click="showFindings(record)">
                                <Badge tone="warning">Duplicate found ({{ record.duplicate_findings }})</Badge>
                            </button>
                        </div>
                    </td>
                    <td>{{ record.course }}</td>
                    <td>{{ record.school }}</td>
                    <td><Badge :tone="honorTone[record.latin_honor] ?? 'neutral'">{{ record.latin_honor }}</Badge></td>
                    <td class="whitespace-nowrap">{{ formatDate(record.graduation_date) || record.graduation_year }}</td>
                    <td>
                        <Badge v-if="record.status" :tone="statusMeta[record.status].tone">{{ statusMeta[record.status].label }}</Badge>
                        <span v-else class="text-text-muted">Not applied</span>
                    </td>
                    <td class="whitespace-nowrap">{{ formatDate(record.application_date) }}</td>
                    <td class="whitespace-nowrap">{{ formatDate(record.approved_at) }}</td>
                    <td class="text-xs uppercase text-text-muted">{{ record.source }}</td>
                    <td class="whitespace-nowrap text-right">
                        <div class="flex items-center justify-end gap-1">
                            <Button v-if="!record.status" variant="ghost" size="sm" title="Record that this applicant filed an HGE application" @click="openDate('apply', record)">
                                <Icon name="check" size="sm" />
                                Apply
                            </Button>
                            <Button v-if="canEdit && record.status === 'processing'" variant="ghost" size="sm" title="Record that the application was approved" @click="openDate('approve', record)">
                                <Icon name="checkCircle" size="sm" />
                                Approve
                            </Button>
                            <Button v-if="record.status && (canEdit || record.status === 'processing')" variant="ghost" size="sm" :title="record.status === 'approved' ? 'Revert the approval' : 'Revert the application'" @click="revert(record)">
                                <Icon name="restore" size="sm" />
                                Revert
                            </Button>
                            <Button v-if="canEdit" variant="ghost" size="sm" @click="openEdit(record)">
                                <Icon name="pencil" size="sm" />
                                Edit
                            </Button>
                            <Button v-if="canEdit && !record.status" variant="ghost" size="sm" @click="openRemove(record)">
                                <Icon name="trash" size="sm" />
                                Remove
                            </Button>
                        </div>
                    </td>
                </tr>
            </tbody>
        </Table>

        <p class="mt-3 text-sm text-text-muted">{{ records.total }} records</p>
        <Pagination :prev-url="records.prev_page_url" :next-url="records.next_page_url" :current-page="records.current_page" :last-page="records.last_page" />

        <Modal :open="bulkOpen" title="Bulk update date of graduation" icon="calendar" @close="bulkOpen = false">
            <form id="hge-bulk-date-form" class="space-y-4" @submit.prevent="saveBulkDate">
                <p class="text-sm text-text">Sets the date of graduation of <strong>every</strong> record of one school and year. The date must be in that year.</p>
                <div>
                    <label for="hge-bulk-school" class="mb-1 block text-sm font-medium text-text">School</label>
                    <Select id="hge-bulk-school" v-model="bulkForm.school_id" :options="schools" placeholder="Select a school" required :invalid="!!bulkForm.errors.school_id" @update:model-value="loadBulkYears" />
                    <p v-if="bulkForm.errors.school_id" class="mt-1 text-sm text-danger">{{ bulkForm.errors.school_id }}</p>
                </div>
                <div>
                    <label for="hge-bulk-year" class="mb-1 block text-sm font-medium text-text">Year graduated</label>
                    <Select id="hge-bulk-year" v-model="bulkForm.year" :options="bulkYears.map((year) => ({ value: year, label: String(year) }))" placeholder="Select a year" required :disabled="!bulkYears.length" :invalid="!!bulkForm.errors.year" />
                    <p v-if="bulkForm.errors.year" class="mt-1 text-sm text-danger">{{ bulkForm.errors.year }}</p>
                </div>
                <div>
                    <TextInput id="hge-bulk-date" v-model="bulkForm.graduation_date" type="date" label="Date of graduation" required :invalid="!!bulkForm.errors.graduation_date" />
                    <p v-if="bulkForm.errors.graduation_date" class="mt-1 text-sm text-danger">{{ bulkForm.errors.graduation_date }}</p>
                </div>
            </form>
            <template #footer>
                <Button variant="secondary" @click="bulkOpen = false">Cancel</Button>
                <Button type="submit" form="hge-bulk-date-form" :loading="bulkForm.processing">Update records</Button>
            </template>
        </Modal>

        <Modal :open="dating !== null" :title="dating?.kind === 'apply' ? 'Record an application' : 'Record the approval'" tone="success" icon="check" @close="dating = null">
            <form id="hge-date-form" class="space-y-3" @submit.prevent="saveDate">
                <p class="text-sm text-text">
                    {{ dating?.kind === 'apply' ? 'Record that this applicant filed an HGE application:' : 'Record that this applicant’s HGE application was approved:' }}
                    <strong>{{ dating?.record.graduate_name }}</strong>
                </p>
                <template v-if="dating?.kind === 'apply'">
                    <TextInput id="hge-apply-date" v-model="dateForm.application_date" type="date" label="Date of application" required :invalid="!!dateForm.errors.application_date" />
                    <p v-if="dateForm.errors.application_date" class="text-sm text-danger">{{ dateForm.errors.application_date }}</p>
                </template>
                <template v-else>
                    <TextInput id="hge-approve-date" v-model="dateForm.approval_date" type="date" label="Date of approval" required :invalid="!!dateForm.errors.approval_date" />
                    <p v-if="dateForm.errors.approval_date" class="text-sm text-danger">{{ dateForm.errors.approval_date }}</p>
                </template>
                <p class="text-xs text-text-muted">The date cannot be in a year before the applicant graduated.</p>
            </form>
            <template #footer>
                <Button variant="secondary" @click="dating = null">Cancel</Button>
                <Button type="submit" form="hge-date-form" variant="success" :loading="dateForm.processing">Save</Button>
            </template>
        </Modal>

        <Modal :open="editing !== null" title="Edit record" icon="pencil" @close="editing = null">
            <form id="hge-edit-form" class="space-y-4" @submit.prevent="saveEdit">
                <div>
                    <TextInput id="hge-edit-name" v-model="editForm.graduate_name" label="Name of honor graduate" required :invalid="!!editForm.errors.graduate_name" />
                    <p v-if="editForm.errors.graduate_name" class="mt-1 text-sm text-danger">{{ editForm.errors.graduate_name }}</p>
                </div>
                <TextInput id="hge-edit-course" v-model="editForm.course" label="Course" :invalid="!!editForm.errors.course" />
                <div>
                    <label for="hge-edit-honor" class="mb-1 block text-sm font-medium text-text">Latin Honor</label>
                    <Select id="hge-edit-honor" v-model="editForm.latin_honor" :options="honors.map((honor) => ({ value: honor.value, label: honor.value }))" :invalid="!!editForm.errors.latin_honor" />
                    <p v-if="editForm.errors.latin_honor" class="mt-1 text-sm text-danger">{{ editForm.errors.latin_honor }}</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <TextInput id="hge-edit-date" v-model="editForm.graduation_date" type="date" label="Date of graduation" :invalid="!!editForm.errors.graduation_date" />
                        <p v-if="editForm.errors.graduation_date" class="mt-1 text-sm text-danger">{{ editForm.errors.graduation_date }}</p>
                    </div>
                    <div>
                        <TextInput
                            id="hge-edit-year"
                            :model-value="effectiveYear"
                            label="Year graduated"
                            :disabled="!!editForm.graduation_date"
                            :invalid="!!editForm.errors.graduation_year"
                            @update:model-value="editForm.graduation_year = $event"
                        />
                        <p v-if="editForm.graduation_date" class="mt-1 text-xs text-text-muted">The year follows the date.</p>
                        <p v-if="editForm.errors.graduation_year" class="mt-1 text-sm text-danger">{{ editForm.errors.graduation_year }}</p>
                    </div>
                </div>
            </form>
            <template #footer>
                <Button variant="secondary" @click="editing = null">Cancel</Button>
                <Button type="submit" form="hge-edit-form" :loading="editForm.processing">Save changes</Button>
            </template>
        </Modal>

        <Modal :open="removing !== null" title="Remove record" tone="danger" icon="trash" @close="removing = null">
            <form id="hge-remove-form" class="space-y-3" @submit.prevent="saveRemove">
                <p class="text-sm text-text">
                    Remove <strong>{{ removing?.graduate_name }}</strong>? The record moves to the recycle bin and can be restored from there.
                </p>
                <div>
                    <TextInput id="hge-remove-reason" v-model="removeForm.reason" label="Reason for removal" required :invalid="!!removeForm.errors.reason" />
                    <p v-if="removeForm.errors.reason" class="mt-1 text-sm text-danger">{{ removeForm.errors.reason }}</p>
                </div>
            </form>
            <template #footer>
                <Button variant="secondary" @click="removing = null">Cancel</Button>
                <Button type="submit" form="hge-remove-form" variant="danger" :loading="removeForm.processing">Remove</Button>
            </template>
        </Modal>
        <Modal :open="findings !== null" title="Duplicate found" tone="primary" icon="merge" size="lg" @close="findings = null">
            <div v-if="findings" class="space-y-3 text-sm text-text">
                <div class="rounded-lg border border-success-border bg-success-bg p-3">
                    <div class="font-medium">{{ findings.name }} <Badge tone="success">Saved record</Badge></div>
                    <div class="text-text-muted">{{ findings.original.school }} · {{ findings.original.course || '—' }} · {{ findings.original.latin_honor }} · {{ formatDate(findings.original.graduation_date) || findings.original.graduation_year }} · from {{ findings.original.filename }}</div>
                </div>
                <p class="text-text-muted">Found again in these lists, and removed as duplicates of the record above (newest first):</p>
                <div v-for="(found, index) in findings.findings" :key="index" class="rounded-lg border border-border p-3">
                    <div class="font-medium">{{ found.school }}</div>
                    <div class="text-text-muted">{{ found.course || '—' }} · {{ found.latin_honor }} · {{ formatDate(found.graduation_date) || found.graduation_year }} · from {{ found.filename }}</div>
                </div>
            </div>
            <template #footer><Button variant="secondary" @click="findings = null">Close</Button></template>
        </Modal>
    </StaffLayout>
</template>
