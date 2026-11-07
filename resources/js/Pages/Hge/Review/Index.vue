<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Badge from '@/Components/UI/Badge.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Icon from '@/Components/UI/Icon.vue';
import Alert from '@/Components/Feedback/Alert.vue';
import Modal from '@/Components/Feedback/Modal.vue';
import SearchBox from '@/Components/Forms/SearchBox.vue';
import Select from '@/Components/Forms/Select.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import FileInput from '@/Components/Forms/FileInput.vue';
import ColumnFilter from '@/Components/Hge/ColumnFilter.vue';
import { confirm, toast } from '@/Composables/useDialog';
import { formatDate } from '@/Utils/format.js';
import { errorMessage, request, requestJson } from '@/Utils/http.js';

const props = defineProps({
    upload: { type: Object, required: true },
    rows: { type: Array, required: true },
    removals: { type: Array, default: () => [] },
    source: { type: String, default: null },
    resumedAt: { type: String, default: null },
    honors: { type: Array, required: true },
});

const PAGE_SIZE = 50;

// ---------------------------------------------------------------- the rows
// The rows live here while they are reviewed and go to the server whole, as a draft or the final save.
let nextUid = 1;
const toRow = (row) => ({ uid: nextUid++, ...row });
const rows = ref(props.rows.map(toRow));
const removals = ref([...props.removals]);
const dirty = ref(false);
const touch = () => (dirty.value = true);

const errorsOf = (row) => {
    const errors = [];
    const year = Number(row.graduation_year);

    !row.graduate_name?.trim() && errors.push('The graduate name is required.');
    row.graduate_name?.length > 255 && errors.push('The graduate name is too long.');
    !props.honors.includes(row.latin_honor) && errors.push('Choose one of the three Latin Honors.');
    (!Number.isInteger(year) || year < 1901 || year > 2155) && errors.push('Year graduated must be a valid 4-digit year.');
    row.graduation_date && Number.isNaN(Date.parse(row.graduation_date)) && errors.push('Date of graduation must be a valid date.');

    return errors;
};

const statusOf = (row) => (row.locked ? 'APPLIED' : errorsOf(row).length ? 'INCOMPLETE' : 'VALID');
const lockedCount = computed(() => rows.value.filter((row) => row.locked).length);
const payloadRows = (list = rows.value) =>
    list.map(({ id, graduate_name, course, latin_honor, graduation_date, graduation_year, source, locked, applied_on }) => ({ id, graduate_name, course, latin_honor, graduation_date, graduation_year, source, locked, applied_on }));

// ------------------------------------------------- search, filters and sort
const search = ref('');
const course = ref('');
const columnFilters = reactive({});
const sort = reactive({ column: '', dir: 'asc' });
const page = ref(1);

const courses = computed(() => [...new Set(rows.value.map((row) => row.course?.trim()).filter(Boolean))].sort());

const columns = [
    { key: 'no', label: 'No.' },
    { key: 'name', label: 'Graduate name' },
    { key: 'course', label: 'Degree / course' },
    { key: 'honor', label: 'Latin Honor' },
    { key: 'graduated', label: 'Date of graduation', format: formatDate },
    { key: 'year', label: 'Year' },
    { key: 'status', label: 'Status' },
];

// The value a column shows for a row (null is blank), the same one its filter box lists.
const valueOf = (key, row, index) =>
    ({
        no: String(index + 1),
        name: row.graduate_name?.trim().toUpperCase() || null,
        course: row.course?.trim().toUpperCase() || null,
        honor: row.latin_honor || null,
        graduated: row.graduation_date || null,
        year: row.graduation_year ? String(row.graduation_year) : null,
        status: statusOf(row) + (row.duplicate ? ' — DUPLICATE' : ''),
    })[key];

const matches = (row, index, except = null) =>
    (!search.value.trim() || row.graduate_name?.toUpperCase().includes(search.value.trim().toUpperCase())) &&
    (!course.value || row.course?.trim() === course.value) &&
    Object.entries(columnFilters).every(([key, ticked]) => key === except || !ticked.length || ticked.includes(valueOf(key, row, index)));

const visible = computed(() => {
    const list = rows.value.map((row, index) => ({ row, index })).filter(({ row, index }) => matches(row, index));

    if (sort.column) {
        const direction = sort.dir === 'desc' ? -1 : 1;
        list.sort((a, b) => direction * String(valueOf(sort.column, a.row, a.index) ?? '').localeCompare(String(valueOf(sort.column, b.row, b.index) ?? ''), undefined, { numeric: true }) || a.index - b.index);
    }

    return list;
});

const pageCount = computed(() => Math.max(1, Math.ceil(visible.value.length / PAGE_SIZE)));
const shown = computed(() => visible.value.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE));
watch([search, course, () => ({ ...columnFilters }), () => ({ ...sort })], () => (page.value = 1));
watch(pageCount, (count) => page.value > count && (page.value = count));

const loaderFor = (key) => (needle) => {
    const counts = new Map();
    let blank = 0;

    rows.value.forEach((row, index) => {
        if (!matches(row, index, key)) {
            return;
        }

        const value = valueOf(key, row, index);
        value === null ? blank++ : counts.set(value, (counts.get(value) ?? 0) + 1);
    });

    const values = [...counts].map(([value, count]) => ({ value, count })).filter(({ value }) => !needle.trim() || value.toUpperCase().includes(needle.trim().toUpperCase())).sort((a, b) => a.value.localeCompare(b.value, undefined, { numeric: true }));

    return { values: values.slice(0, 200), blank_count: needle.trim() ? 0 : blank, truncated: values.length > 200 };
};

const applyColumn = (key, values) => (values.length ? (columnFilters[key] = values) : delete columnFilters[key]);
const sortBy = (key, dir) => Object.assign(sort, { column: key, dir });
const sortDirOf = (key) => (sort.column === key ? sort.dir : null);
const hasFilters = computed(() => search.value || course.value || Object.keys(columnFilters).length);
const resetFilters = () => {
    search.value = '';
    course.value = '';
    Object.keys(columnFilters).forEach((key) => delete columnFilters[key]);
    Object.assign(sort, { column: '', dir: 'asc' });
};

// ---------------------------------------------------------------- selection
const selected = ref(new Set());
const selectableOnPage = computed(() => shown.value.filter(({ row }) => !row.locked));
const allOnPageSelected = computed(() => selectableOnPage.value.length > 0 && selectableOnPage.value.every(({ row }) => selected.value.has(row.uid)));
const toggleRow = (row) => {
    const next = new Set(selected.value);
    next.has(row.uid) ? next.delete(row.uid) : next.add(row.uid);
    selected.value = next;
};
const toggleAllOnPage = () => {
    const next = new Set(selected.value);
    selectableOnPage.value.forEach(({ row }) => (allOnPageSelected.value ? next.delete(row.uid) : next.add(row.uid)));
    selected.value = next;
};

// ------------------------------------------------------------ add and edit
const editing = ref(null);
const form = reactive({ graduate_name: '', course: '', latin_honor: '', graduation_date: '', graduation_year: '' });
const formErrors = ref([]);

const openForm = (row = null) => {
    editing.value = row ?? 'new';
    Object.assign(form, row ? { graduate_name: row.graduate_name, course: row.course ?? '', latin_honor: row.latin_honor, graduation_date: row.graduation_date ?? '', graduation_year: String(row.graduation_year ?? '') } : { graduate_name: '', course: '', latin_honor: '', graduation_date: '', graduation_year: String(props.upload.school_year) });
    formErrors.value = [];
};

const effectiveYear = computed(() => (form.graduation_date ? form.graduation_date.slice(0, 4) : form.graduation_year));

const saveForm = () => {
    const next = { graduate_name: form.graduate_name.trim(), course: form.course.trim(), latin_honor: form.latin_honor, graduation_date: form.graduation_date || null, graduation_year: Number(effectiveYear.value), source: 'manual' };
    formErrors.value = errorsOf(next);

    if (formErrors.value.length) {
        return;
    }

    if (editing.value === 'new') {
        rows.value.push(toRow(next));
        page.value = pageCount.value;
    } else {
        // An edited row is no longer plain AI or OCR output, and it keeps the record it came from.
        Object.assign(editing.value, next);
    }

    editing.value = null;
    touch();
};

// ----------------------------------------------------------------- removal
const removing = ref(null);
const removalReason = ref('');
const reasonError = ref('');
const reasonOk = (text) => /^[A-Za-z0-9 ]+$/.test(text.trim()) && /[A-Za-z]/.test(text);

const openRemove = (list) => {
    const removable = list.filter((row) => !row.locked);

    if (!removable.length) {
        return toast.error('A record with a filed application cannot be removed here.');
    }

    removing.value = removable;
    removalReason.value = '';
    reasonError.value = '';
};

const takeOut = (list, reason) => {
    const uids = new Set(list.map((row) => row.uid));

    list.forEach((row) => removals.value.push({ id: row.id ?? null, name: row.graduate_name, reason }));
    rows.value = rows.value.filter((row) => !uids.has(row.uid));
    selected.value = new Set([...selected.value].filter((uid) => !uids.has(uid)));
    touch();
};

const confirmRemove = () => {
    if (!reasonOk(removalReason.value)) {
        return (reasonError.value = 'Give a reason in plain text (letters and numbers only), not "N/A", "-" or special characters.');
    }

    takeOut(removing.value, removalReason.value.trim());
    removing.value = null;
};

// ------------------------------------------------------------ mass update
const massDate = ref(null);
const massDateError = ref('');

const applyMassDate = () => {
    if (!massDate.value || Number.isNaN(Date.parse(massDate.value))) {
        return (massDateError.value = 'Pick a valid date.');
    }

    // A record with a filed application keeps its own date.
    rows.value.filter((row) => !row.locked).forEach((row) => Object.assign(row, { graduation_date: massDate.value, graduation_year: Number(massDate.value.slice(0, 4)) }));
    massDate.value = null;
    touch();
};

// -------------------------------------------------------------- excel import
const importOpen = ref(false);
const importFile = ref(null);
const importBusy = ref(false);
const importResult = ref(null);
const importError = ref('');

const runImport = async () => {
    if (!importFile.value) {
        return (importError.value = 'Choose a file first.');
    }

    const body = new FormData();
    body.append('file', importFile.value);
    importBusy.value = true;
    const result = await request('POST', `/hge/review/${props.upload.id}/import`, body);
    importBusy.value = false;

    if (!result.ok) {
        return (importError.value = errorMessage(result));
    }

    result.data.rows.forEach((row) => rows.value.push(toRow(row)));
    importResult.value = result.data;
    importError.value = '';
    importFile.value = null;
    touch();
};

// ---------------------------------------------------------------- the file
const fileOpen = ref(false);

// ------------------------------------------------------------ draft and save
const busy = ref(false);
const duplicateGroups = ref(null);
const duplicateRemoval = reactive({ ticked: new Set(), reason: '', reviewed: false, error: '', busy: false });

const saveDraft = async () => {
    busy.value = true;
    const result = await requestJson('PUT', `/hge/review/${props.upload.id}/draft`, { rows: payloadRows(), removals: removals.value });
    busy.value = false;

    if (!result.ok) {
        return toast.error(errorMessage(result));
    }

    dirty.value = false;
    toast.success(result.data.message);
};

const saveRecords = async () => {
    const incomplete = rows.value.map((row, index) => (!row.locked && errorsOf(row).length ? index + 1 : null)).filter(Boolean);

    if (!rows.value.length) {
        return toast.error('There are no records to save.');
    }

    if (incomplete.length) {
        return toast.error(`Record(s) ${incomplete.slice(0, 15).join(', ')}${incomplete.length > 15 ? '…' : ''} are incomplete. Fix them before saving.`);
    }

    busy.value = true;
    const check = await requestJson('POST', `/hge/review/${props.upload.id}/duplicates`, { rows: payloadRows() });
    busy.value = false;

    if (check.ok && check.data.groups.length) {
        return openDuplicates(check.data.groups);
    }

    await doSave();
};

const doSave = async () => {
    busy.value = true;
    const result = await requestJson('POST', `/hge/review/${props.upload.id}/save`, { rows: payloadRows(), removals: removals.value });
    busy.value = false;

    if (!result.ok) {
        return toast.error(errorMessage(result));
    }

    dirty.value = false;
    duplicateGroups.value = null;
    toast.success(result.data.message + (result.data.duplicate_count ? ` ${result.data.duplicate_count} may be duplicates of records saved elsewhere.` : ''));
    router.visit(result.data.redirect);
};

const openDuplicates = (groups) => {
    duplicateGroups.value = groups;
    // Pre-tick what a person would drop: every review copy of a name already saved elsewhere,
    // and all but the first of a name that appears twice in the list.
    duplicateRemoval.ticked = new Set(groups.flatMap((group) => group.staged.filter((copy, i) => !copy.locked && (group.saved.length > 0 || i > 0)).map((copy) => copy.row_index)));
    Object.assign(duplicateRemoval, { reason: '', reviewed: false, error: '', busy: false });
};

const toggleDuplicate = (index) => {
    const next = new Set(duplicateRemoval.ticked);
    next.has(index) ? next.delete(index) : next.add(index);
    duplicateRemoval.ticked = next;
};

const removeDuplicates = async () => {
    const chosen = [...duplicateRemoval.ticked].map((index) => rows.value[index]).filter(Boolean);

    if (!chosen.length) {
        return (duplicateRemoval.error = 'Tick the copies to remove first.');
    }

    if (!reasonOk(duplicateRemoval.reason)) {
        return (duplicateRemoval.error = 'Give a reason in plain text (letters and numbers only).');
    }

    if (!duplicateRemoval.reviewed) {
        return (duplicateRemoval.error = 'Tick the box to confirm a person reviewed these.');
    }

    duplicateRemoval.busy = true;
    const result = await requestJson('POST', `/hge/review/${props.upload.id}/confirm-duplicates`, { rows: payloadRows(chosen), reason: duplicateRemoval.reason.trim() });
    duplicateRemoval.busy = false;

    if (!result.ok) {
        return (duplicateRemoval.error = errorMessage(result));
    }

    takeOut(chosen, duplicateRemoval.reason.trim());
    duplicateGroups.value = null;
    toast.success(`${chosen.length} copy(ies) removed. ${result.data.tagged} recorded against the saved original.`);
};

// -------------------------------------------------------------- leaving
const leave = async () => {
    const proceed = !dirty.value || (await confirm({ title: 'Leave this review?', text: 'Changes since you last saved are lost. Save as a draft first to keep them.', confirmText: 'Leave', tone: 'danger' }));

    proceed && router.visit(`/hge/uploads/${props.upload.id}`);
};

const warnBeforeUnload = (event) => dirty.value && event.preventDefault();
onMounted(() => window.addEventListener('beforeunload', warnBeforeUnload));
onBeforeUnmount(() => window.removeEventListener('beforeunload', warnBeforeUnload));

const honorTone = { 'SUMMA CUM LAUDE': 'warning', 'MAGNA CUM LAUDE': 'info', 'CUM LAUDE': 'success' };
const statusTone = { VALID: 'success', INCOMPLETE: 'warning', APPLIED: 'success' };
const verify = { ai: 'AI — verify', ocr: 'OCR — verify' };
const duplicateLabel = (duplicate) => (duplicate.has_applied ? 'Duplicate of an applied record' : duplicate.exact ? 'Likely duplicate' : 'Possible duplicate');
const duplicateTitle = (duplicate) =>
    `On file at ${duplicate.school || '—'} from ${duplicate.original_filename} (uploaded ${duplicate.uploaded_at}) — ${duplicate.course}, ${duplicate.latin_honor}${duplicate.has_applied ? ` — applied ${duplicate.applied_on} (that record prevails)` : ''}`;
</script>

<template>
    <Head title="Review records" />

    <StaffLayout>
        <PageHeader
            title="Review records"
            :description="`${upload.school} · school year ${upload.school_year} · ${upload.original_filename}`"
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'HGE Latin Honor' }, { label: 'School Records', href: '/hge/school-records' }, { label: 'Review' }]"
        />

        <Alert v-if="upload.upload_status === 'failed' && !rows.length" tone="warning" class="mb-4">The list could not be read reliably. Add the records by hand below, or upload them from Excel.</Alert>
        <Alert v-if="source === 'saved'" tone="info" class="mb-4">You are editing records that are already saved. Nothing changes until you save; a record you remove goes to the recycle bin.</Alert>
        <Alert v-if="resumedAt" tone="info" class="mb-4">Resumed from your saved draft (last saved {{ new Date(resumedAt).toLocaleString('en-PH') }}). The draft is not part of the official records until you save the records.</Alert>
        <Alert v-if="lockedCount" tone="success" class="mb-4">
            This is a re-reading of saved records. <strong>{{ lockedCount }}</strong> record(s) with a filed application (marked Applied and locked) are kept exactly as they are; new rows with the same name are left out. The other saved records are replaced by this review when you save, and any left out go to the recycle bin.
        </Alert>

        <div class="mb-4 space-y-3 rounded-lg border border-border bg-surface p-4">
            <div class="grid gap-3 sm:grid-cols-3">
                <div class="sm:col-span-2"><SearchBox v-model="search" label="Search graduate name" placeholder="Search by name" /></div>
                <div>
                    <label for="hge-rev-course" class="sr-only">Course</label>
                    <Select id="hge-rev-course" v-model="course" :options="[{ value: '', label: 'All courses' }, ...courses.map((value) => ({ value, label: value }))]" />
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2 border-t border-border pt-3">
                <Button variant="outline" size="sm" @click="openForm()"><Icon name="plus" size="sm" />Add record</Button>
                <Button variant="outline" size="sm" :disabled="!rows.length" @click="massDate = ''; massDateError = ''">Mass update date</Button>
                <Button variant="outline" size="sm" :disabled="selected.size === 0" @click="openRemove(rows.filter((row) => selected.has(row.uid)))"><Icon name="trash" size="sm" />Remove selected ({{ selected.size }})</Button>
                <Button variant="outline" size="sm" @click="importOpen = true; importResult = null; importError = ''"><Icon name="upload" size="sm" />Upload Excel</Button>
                <Button variant="ghost" size="sm" href="/hge/review/template" external><Icon name="download" size="sm" />Download template</Button>
                <Button variant="outline" size="sm" @click="upload.is_template ? null : (fileOpen = true)" :href="upload.is_template ? upload.file_url : null" :external="upload.is_template">
                    <Icon name="eye" size="sm" />{{ upload.is_template ? 'Download uploaded template' : `View uploaded ${upload.is_image ? 'image' : 'PDF'}` }}
                </Button>
                <span class="ml-auto flex flex-wrap gap-2">
                    <Button variant="secondary" size="sm" @click="leave">Cancel</Button>
                    <Button variant="secondary" size="sm" :loading="busy" @click="saveDraft">Save as draft</Button>
                    <Button variant="success" size="sm" :loading="busy" @click="saveRecords">Save records</Button>
                </span>
            </div>
        </div>

        <div v-if="hasFilters" class="mb-3 flex items-center gap-3 text-sm text-text-muted">
            Showing {{ visible.length }} of {{ rows.length }} records
            <Button variant="link" size="sm" @click="resetFilters">Clear filters</Button>
        </div>

        <Table :empty="shown.length === 0">
            <template #empty>
                <EmptyState icon="documentText" :title="rows.length ? 'No records match' : 'No records yet'" :description="rows.length ? 'Clear the search or the filters.' : 'Add a record, or upload them from Excel.'" />
            </template>
            <thead>
                <tr>
                    <th scope="col" class="w-10"><input type="checkbox" class="h-4 w-4 rounded border-border-strong text-primary" aria-label="Select all records on this page" :checked="allOnPageSelected" @change="toggleAllOnPage" /></th>
                    <th v-for="column in columns" :key="column.key" scope="col" :aria-sort="sortDirOf(column.key) ? (sortDirOf(column.key) === 'asc' ? 'ascending' : 'descending') : 'none'">
                        <span class="inline-flex items-center gap-1 whitespace-nowrap">
                            {{ column.label }}
                            <ColumnFilter :column="column.key" :label="column.label" :loader="loaderFor(column.key)" :selected="columnFilters[column.key] ?? []" :sort-dir="sortDirOf(column.key)" :format="column.format" @apply="applyColumn(column.key, $event)" @sort="sortBy(column.key, $event)" />
                        </span>
                    </th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="{ row, index } in shown" :key="row.uid" :class="{ 'bg-warning-bg/40': row.duplicate }">
                    <td><input type="checkbox" class="h-4 w-4 rounded border-border-strong text-primary" aria-label="Select record" :checked="selected.has(row.uid)" :disabled="row.locked" :title="row.locked ? 'Has a filed application; kept as saved' : undefined" @change="toggleRow(row)" /></td>
                    <td class="tabular-nums">{{ index + 1 }}</td>
                    <td class="font-medium">{{ row.graduate_name }}</td>
                    <td>{{ row.course || '—' }}</td>
                    <td>
                        <Badge :tone="honorTone[row.latin_honor] ?? 'neutral'">{{ row.latin_honor || '—' }}</Badge>
                        <Badge v-if="verify[row.source]" tone="warning" class="ml-1">{{ verify[row.source] }}</Badge>
                    </td>
                    <td class="whitespace-nowrap">{{ formatDate(row.graduation_date) || '—' }}</td>
                    <td class="tabular-nums">{{ row.graduation_year }}</td>
                    <td>
                        <Badge :tone="statusTone[statusOf(row)]">{{ row.locked ? `Applied · ${formatDate(row.applied_on)}` : statusOf(row) }}</Badge>
                        <div v-if="row.locked" class="mt-1 text-xs text-text-muted">Kept exactly as saved</div>
                        <div v-if="row.duplicate" class="mt-1"><Badge tone="warning" :title="duplicateTitle(row.duplicate)">⚠ {{ duplicateLabel(row.duplicate) }}</Badge></div>
                    </td>
                    <td class="whitespace-nowrap text-right">
                        <span v-if="row.locked" class="text-text-muted" title="Has a filed application; it cannot be changed or removed here"><Icon name="lock" size="sm" /></span>
                        <template v-else>
                            <Button variant="ghost" size="sm" aria-label="Edit record" @click="openForm(row)"><Icon name="pencil" size="sm" /></Button>
                            <Button variant="ghost" size="sm" aria-label="Remove record" @click="openRemove([row])"><Icon name="trash" size="sm" /></Button>
                        </template>
                    </td>
                </tr>
            </tbody>
        </Table>

        <div class="mt-3 flex items-center justify-between text-sm text-text-muted">
            <span>Total records: {{ rows.length }}</span>
            <span v-if="pageCount > 1" class="flex items-center gap-2">
                <Button variant="secondary" size="sm" :disabled="page === 1" @click="page--">Previous</Button>
                Page {{ page }} of {{ pageCount }}
                <Button variant="secondary" size="sm" :disabled="page === pageCount" @click="page++">Next</Button>
            </span>
        </div>

        <!-- Add or edit a record -->
        <Modal :open="editing !== null" :title="editing === 'new' ? 'Add record' : 'Edit record'" :tone="editing === 'new' ? 'success' : 'primary'" icon="pencil" @close="editing = null">
            <form id="hge-rev-form" class="space-y-4" @submit.prevent="saveForm">
                <TextInput id="hge-rev-name" v-model="form.graduate_name" label="Name of honor graduate" required />
                <div>
                    <TextInput id="hge-rev-course" v-model="form.course" label="Degree / course" list="hge-rev-courses" />
                    <datalist id="hge-rev-courses"><option v-for="value in courses" :key="value" :value="value" /></datalist>
                </div>
                <div>
                    <label for="hge-rev-honor" class="mb-1 block text-sm font-medium text-text">Latin Honor</label>
                    <Select id="hge-rev-honor" v-model="form.latin_honor" :options="honors.map((value) => ({ value, label: value }))" placeholder="Select a Latin Honor" required />
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <TextInput id="hge-rev-date" v-model="form.graduation_date" type="date" label="Date of graduation" />
                    <div>
                        <TextInput id="hge-rev-year" :model-value="effectiveYear" label="Year graduated" :disabled="!!form.graduation_date" @update:model-value="form.graduation_year = $event" />
                        <p v-if="form.graduation_date" class="mt-1 text-xs text-text-muted">The year follows the date.</p>
                    </div>
                </div>
                <Alert v-if="formErrors.length" tone="danger"><ul class="list-inside list-disc"><li v-for="error in formErrors" :key="error">{{ error }}</li></ul></Alert>
            </form>
            <template #footer>
                <Button variant="secondary" @click="editing = null">Cancel</Button>
                <Button type="submit" form="hge-rev-form">{{ editing === 'new' ? 'Add record' : 'Save changes' }}</Button>
            </template>
        </Modal>

        <!-- Remove, with a reason -->
        <Modal :open="removing !== null" title="Remove records" tone="danger" icon="trash" @close="removing = null">
            <form id="hge-rev-remove" class="space-y-3" @submit.prevent="confirmRemove">
                <p class="text-sm text-text">
                    Remove <strong>{{ removing?.length }}</strong> record(s) from this review?
                    <template v-if="removing?.some((row) => row.id)">Records that were already saved go to the recycle bin when you save the review.</template>
                </p>
                <TextInput id="hge-rev-reason" v-model="removalReason" label="Reason for removal" required :invalid="!!reasonError" />
                <p v-if="reasonError" class="text-sm text-danger">{{ reasonError }}</p>
            </form>
            <template #footer>
                <Button variant="secondary" @click="removing = null">Cancel</Button>
                <Button type="submit" form="hge-rev-remove" variant="danger">Remove</Button>
            </template>
        </Modal>

        <!-- Mass update date -->
        <Modal :open="massDate !== null" title="Mass update date" icon="calendar" @close="massDate = null">
            <form id="hge-rev-mass" class="space-y-3" @submit.prevent="applyMassDate">
                <p class="text-sm text-text">Sets the date of graduation, and the year it gives, on every record in this review{{ lockedCount ? ' except those with a filed application' : '' }}. Use it when the list never had a date column.</p>
                <TextInput id="hge-rev-massdate" v-model="massDate" type="date" label="Date of graduation" required :invalid="!!massDateError" />
                <p v-if="massDateError" class="text-sm text-danger">{{ massDateError }}</p>
            </form>
            <template #footer>
                <Button variant="secondary" @click="massDate = null">Cancel</Button>
                <Button type="submit" form="hge-rev-mass">Update {{ rows.length - lockedCount }} record(s)</Button>
            </template>
        </Modal>

        <!-- Upload Excel -->
        <Modal :open="importOpen" title="Upload Excel" icon="upload" size="lg" @close="importOpen = false">
            <div class="space-y-3 text-sm text-text">
                <p>Adds graduates from a spreadsheet to this review. Columns: <strong>Name of Honor Graduate</strong>, <strong>Course</strong>, <strong>Honors Received</strong>, <strong>Date of Graduation</strong>. Nothing is saved until you save the records.</p>
                <FileInput id="hge-rev-import" accept=".xlsx,.xls,.csv" @update:model-value="importFile = $event" />
                <Alert v-if="importError" tone="danger">{{ importError }}</Alert>
                <Alert v-if="importResult" :tone="importResult.skipped.length ? 'warning' : 'success'">
                    <strong>{{ importResult.rows.length }}</strong> row(s) added<template v-if="importResult.undated">, {{ importResult.undated }} without a readable date</template>.
                    <ul v-if="importResult.skipped.length" class="mt-2 list-inside list-disc">
                        <li v-for="skip in importResult.skipped.slice(0, 20)" :key="skip.row">Row {{ skip.row }} skipped: {{ skip.reason }}</li>
                    </ul>
                </Alert>
            </div>
            <template #footer>
                <Button variant="secondary" @click="importOpen = false">Close</Button>
                <Button :loading="importBusy" @click="runImport">Add rows</Button>
            </template>
        </Modal>

        <!-- The uploaded file -->
        <Modal :open="fileOpen" :title="upload.original_filename" icon="eye" size="xl" @close="fileOpen = false">
            <img v-if="upload.is_image" :src="upload.file_url" :alt="upload.original_filename" class="mx-auto max-h-[70vh]" />
            <iframe v-else :src="upload.file_url" :title="upload.original_filename" class="h-[70vh] w-full rounded border border-border" />
            <template #footer><Button variant="secondary" :href="upload.file_url" external>Open in a new tab</Button><Button variant="secondary" @click="fileOpen = false">Close</Button></template>
        </Modal>

        <!-- Possible duplicates, asked before saving -->
        <Modal :open="duplicateGroups !== null" title="Possible duplicates" tone="primary" icon="merge" size="xl" @close="duplicateGroups = null">
            <div v-if="duplicateGroups" class="space-y-4 text-sm">
                <p class="text-text">These names appear more than once in this review, or are already saved. A record that already has a filed application prevails. Tick the review copies to remove; nothing is removed until you confirm.</p>
                <div v-for="group in duplicateGroups" :key="group.name" class="rounded-lg border border-border p-3">
                    <div class="mb-2 font-medium text-text">{{ group.name }}</div>
                    <ul class="space-y-1">
                        <li v-for="saved in group.saved" :key="saved.original_filename + saved.course" class="rounded px-2 py-1" :class="saved.has_applied ? 'bg-success-bg text-success' : 'bg-surface-muted text-text-muted'">
                            Saved at {{ saved.school || '—' }} · {{ saved.course }} · {{ saved.latin_honor }} · {{ saved.graduation_year }}
                            <strong v-if="saved.has_applied"> · This record prevails (applied {{ formatDate(saved.applied_on) }})</strong>
                        </li>
                        <li v-for="copy in group.staged" :key="copy.row_index">
                            <label class="flex items-center gap-2 rounded px-2 py-1 hover:bg-surface-muted">
                                <input type="checkbox" class="h-4 w-4 rounded border-border-strong text-primary" :checked="duplicateRemoval.ticked.has(copy.row_index)" :disabled="copy.locked" @change="toggleDuplicate(copy.row_index)" />
                                <span>In this review, row {{ copy.row_number }} · {{ copy.course || '—' }} · {{ copy.latin_honor }} · {{ copy.graduation_year }}</span>
                            </label>
                        </li>
                    </ul>
                </div>
                <div class="space-y-2 rounded-lg border border-border p-3">
                    <TextInput id="hge-rev-dupreason" v-model="duplicateRemoval.reason" label="Reason for removing the ticked copies" />
                    <label class="flex items-center gap-2 text-text"><input v-model="duplicateRemoval.reviewed" type="checkbox" class="h-4 w-4 rounded border-border-strong text-primary" /> A person has reviewed these and they are duplicates.</label>
                    <p v-if="duplicateRemoval.error" class="text-danger">{{ duplicateRemoval.error }}</p>
                </div>
            </div>
            <template #footer>
                <Button variant="secondary" @click="duplicateGroups = null">Back to the review</Button>
                <Button variant="danger" :loading="duplicateRemoval.busy" @click="removeDuplicates">Confirm and remove ticked ({{ duplicateRemoval.ticked.size }})</Button>
                <Button variant="success" :loading="busy" @click="doSave">Save anyway</Button>
            </template>
        </Modal>
    </StaffLayout>
</template>
