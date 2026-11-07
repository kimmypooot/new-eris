<script setup>
import { computed } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Badge from '@/Components/UI/Badge.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Icon from '@/Components/UI/Icon.vue';
import Select from '@/Components/Forms/Select.vue';
import ColumnFilter from '@/Components/Hge/ColumnFilter.vue';
import { confirm } from '@/Composables/useDialog';
import { useListFilters } from '@/Composables/useListFilters';
import { formatDate } from '@/Utils/format.js';

const props = defineProps({
    uploads: { type: Object, required: true },
    filters: { type: Object, required: true },
    schools: { type: Array, required: true },
    years: { type: Array, required: true },
    summary: { type: Object, required: true },
    isAdmin: { type: Boolean, default: false },
});

const query = useListFilters('/hge/school-records', {
    school_id: props.filters.school_id ?? '',
    school_year: props.filters.school_year ?? '',
    cf: Object.keys(props.filters.cf ?? {}).length ? JSON.stringify(props.filters.cf) : '',
    sort: props.filters.sort ?? '',
    dir: props.filters.dir === 'desc' ? 'desc' : '',
});

const columnFilters = computed(() => (query.cf ? JSON.parse(query.cf) : {}));

// What a filter box sends so the values it offers match the other filters.
const otherFilters = (column) => {
    const rest = { ...columnFilters.value };
    delete rest[column];

    return Object.fromEntries(
        Object.entries({ school_id: query.school_id, school_year: query.school_year, cf: Object.keys(rest).length ? JSON.stringify(rest) : '' }).filter(([, value]) => value !== ''),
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
const hasFilters = computed(() => query.school_id || query.school_year || query.cf);
const reset = () => Object.assign(query, { school_id: '', school_year: '', cf: '', sort: '', dir: '' });

const reportUrl = computed(() => {
    const params = new URLSearchParams(Object.entries({ school_id: query.school_id, school_year: query.school_year }).filter(([, value]) => value !== ''));

    return `/hge/school-records/report${params.size ? `?${params}` : ''}`;
});

const columns = [
    { key: 'school', label: 'School' },
    { key: 'year', label: 'School year' },
    { key: 'records', label: 'Records' },
    { key: 'uploaded', label: 'Uploaded', format: formatDate },
    { key: 'status', label: 'Status' },
    { key: 'file', label: 'File' },
];

const statusTone = { reviewed: 'success', failed: 'danger', extracted: 'warning', draft: 'warning', pending: 'neutral' };

// How long an unfinished list has waited, so a neglected one stands out.
const waitingDays = (upload) => (upload.status === 'reviewed' ? 0 : Math.floor((Date.now() - new Date(`${upload.uploaded_at}T00:00:00`)) / 86400000));

const remove = async (upload) => {
    const confirmed = await confirm({
        title: `Remove ${upload.original_filename}?`,
        text: 'The upload and its file move to the recycle bin and can be restored from there.',
        confirmText: 'Remove',
        tone: 'danger',
    });

    confirmed && router.delete(`/hge/uploads/${upload.id}`, { preserveScroll: true });
};
</script>

<template>
    <Head title="School Records" />

    <StaffLayout>
        <PageHeader
            title="School Records"
            description="Every uploaded list by school and school year, and where it stands."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'HGE Latin Honor' }, { label: 'School Records' }]"
        >
            <template #actions>
                <Button variant="outline" :href="reportUrl" external>
                    <Icon name="download" size="sm" />
                    Download summary
                </Button>
                <Button v-if="isAdmin" href="/hge/upload">
                    <Icon name="upload" size="sm" />
                    Upload list
                </Button>
            </template>
        </PageHeader>

        <div class="mb-4 grid gap-3 rounded-lg border border-border bg-surface p-4 sm:grid-cols-2 lg:grid-cols-4">
            <div>
                <label for="hge-rec-school" class="sr-only">School</label>
                <Select id="hge-rec-school" v-model="query.school_id" :options="[{ value: '', label: 'All schools' }, ...schools]" />
            </div>
            <div>
                <label for="hge-rec-year" class="sr-only">School year</label>
                <Select id="hge-rec-year" v-model="query.school_year" :options="[{ value: '', label: 'All school years' }, ...years.map((year) => ({ value: year, label: year }))]" />
            </div>
            <div class="flex items-center gap-3 text-sm lg:col-span-2 lg:justify-end">
                <Badge tone="success">{{ summary.completed }} completed</Badge>
                <Badge :tone="summary.pending ? 'warning' : 'neutral'">{{ summary.pending }} need action</Badge>
                <Button v-if="hasFilters" variant="secondary" size="sm" @click="reset">Reset</Button>
            </div>
        </div>

        <Table :empty="uploads.data.length === 0">
            <template #empty>
                <EmptyState icon="documentText" title="No uploads match" description="Try another school or school year, or clear the filters." />
            </template>
            <thead>
                <tr>
                    <th v-for="column in columns" :key="column.key" scope="col" :aria-sort="sortDirOf(column.key) ? (sortDirOf(column.key) === 'asc' ? 'ascending' : 'descending') : 'none'">
                        <span class="inline-flex items-center gap-1 whitespace-nowrap">
                            {{ column.label }}
                            <ColumnFilter
                                :column="column.key"
                                :label="column.label"
                                url="/hge/school-records/column-values"
                                :query="otherFilters(column.key)"
                                :selected="columnFilters[column.key] ?? []"
                                :sort-dir="sortDirOf(column.key)"
                                :format="column.format"
                                @apply="applyColumn(column.key, $event)"
                                @sort="sortBy(column.key, $event)"
                            />
                        </span>
                    </th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="upload in uploads.data" :key="upload.id">
                    <td class="font-medium">{{ upload.school }}</td>
                    <td>{{ upload.school_year }}</td>
                    <td class="tabular-nums">{{ upload.records }}</td>
                    <td class="whitespace-nowrap">{{ formatDate(upload.uploaded_at) }}</td>
                    <td>
                        <Badge :tone="statusTone[upload.status] ?? 'neutral'">{{ upload.status }}</Badge>
                        <span v-if="waitingDays(upload) >= 7" class="ml-2 text-xs text-warning">waiting {{ waitingDays(upload) }} days</span>
                    </td>
                    <td class="max-w-xs truncate" :title="upload.original_filename">{{ upload.original_filename }}</td>
                    <td class="whitespace-nowrap text-right">
                        <div class="flex items-center justify-end gap-1">
                            <Button variant="ghost" size="sm" :href="`/hge/uploads/${upload.id}`">Details</Button>
                            <Button v-if="isAdmin && ['extracted', 'draft', 'reviewed'].includes(upload.status)" variant="ghost" size="sm" :href="`/hge/review/${upload.id}`">
                                <Icon name="pencil" size="sm" />
                                {{ upload.status === 'reviewed' ? 'Edit records' : 'Review' }}
                            </Button>
                            <Button v-if="isAdmin && upload.records === 0" variant="ghost" size="sm" @click="remove(upload)">
                                <Icon name="trash" size="sm" />
                                Remove
                            </Button>
                        </div>
                    </td>
                </tr>
            </tbody>
        </Table>

        <p class="mt-3 text-sm text-text-muted">{{ uploads.total }} uploads</p>
        <Pagination :prev-url="uploads.prev_page_url" :next-url="uploads.next_page_url" :current-page="uploads.current_page" :last-page="uploads.last_page" />
    </StaffLayout>
</template>
