<script setup>
import { Head } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Table from '@/Components/UI/Table.vue';
import Badge from '@/Components/UI/Badge.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import SortableTh from '@/Components/UI/SortableTh.vue';
import SearchBox from '@/Components/Forms/SearchBox.vue';
import { useListFilters } from '@/Composables/useListFilters';
import { formatDate } from '@/Utils/format.js';

const props = defineProps({
    schedule: { type: Object, required: true },
    examinees: { type: Object, required: true },
    filters: { type: Object, required: true },
});

const filters = useListFilters(`/enlookup/${props.schedule.id}/examinees`, props.filters);

const sortBy = (column) => {
    filters.dir = filters.sort === column && filters.dir === 'asc' ? 'desc' : 'asc';
    filters.sort = column;
};

// Examinee numbers are shown zero-padded to six digits, as on the legacy list.
const padded = (number) => number.padStart(6, '0');
</script>

<template>
    <Head :title="`Examinees: ${schedule.exam_title}`" />

    <StaffLayout>
        <PageHeader
            :title="schedule.exam_title"
            :description="`Examination on ${formatDate(schedule.exam_date)}`"
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'ENLOOKUP', href: '/enlookup' }, { label: 'Examinees' }]"
        >
            <template #actions>
                <Badge :tone="schedule.status_tone">{{ schedule.status_label }}</Badge>
            </template>
        </PageHeader>

        <div class="mb-4 flex flex-wrap items-center gap-3 rounded-lg border border-border bg-surface p-4">
            <SearchBox v-model="filters.search" label="Search examinees" placeholder="Search by number or name" />
        </div>

        <Table :empty="examinees.data.length === 0">
            <template #empty>
                <EmptyState icon="users" title="No examinees" description="Nothing matches, or no CSV has been imported into this schedule yet." />
            </template>
            <thead>
                <tr>
                    <SortableTh column="examinee_no" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Examinee no.</SortableTh>
                    <SortableTh column="lname" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Last name</SortableTh>
                    <SortableTh column="fname" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">First name</SortableTh>
                    <SortableTh column="mname" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Middle name</SortableTh>
                    <SortableTh column="date_birth" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Date of birth</SortableTh>
                </tr>
            </thead>
            <tbody>
                <tr v-for="examinee in examinees.data" :key="examinee.id">
                    <td class="whitespace-nowrap">{{ padded(examinee.examinee_no) }}</td>
                    <td>{{ examinee.lname }}</td>
                    <td>{{ examinee.fname }}</td>
                    <td>{{ examinee.mname }}</td>
                    <td class="whitespace-nowrap">{{ formatDate(examinee.date_birth) }}</td>
                </tr>
            </tbody>
        </Table>

        <p class="mt-3 text-sm text-text-muted">{{ examinees.total }} examinees</p>
        <Pagination :prev-url="examinees.prev_page_url" :next-url="examinees.next_page_url" :current-page="examinees.current_page" :last-page="examinees.last_page" />
    </StaffLayout>
</template>