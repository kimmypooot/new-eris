<script setup>
import { Head } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Table from '@/Components/UI/Table.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import SortableTh from '@/Components/UI/SortableTh.vue';
import SearchBox from '@/Components/Forms/SearchBox.vue';
import Select from '@/Components/Forms/Select.vue';
import { useListFilters } from '@/Composables/useListFilters';
import { formatDate } from '@/Utils/format.js';

const props = defineProps({
    eligibilities: { type: Array, required: true },
    filters: { type: Object, required: true },
    eligibles: { type: Object, default: null },
});

const filters = useListFilters('/spels-database', props.filters);

const sortBy = (column) => {
    filters.dir = filters.sort === column && filters.dir === 'asc' ? 'desc' : 'asc';
    filters.sort = column;
};
</script>

<template>
    <Head title="List of Eligibles" />

    <StaffLayout>
        <PageHeader
            title="List of Eligibles"
            description="People granted a special eligibility, by eligibility."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'SPELS Central Database' }, { label: 'List of Eligibles' }]"
        />

        <div class="mb-4 flex flex-wrap items-center gap-3 rounded-lg border border-border bg-surface p-4">
            <div class="w-full max-w-xl">
                <label for="eligibility" class="sr-only">Database of special eligibility</label>
                <Select id="eligibility" v-model="filters.eligibility" :options="eligibilities" placeholder="Select database of special eligibility" />
            </div>
            <SearchBox v-if="eligibles" v-model="filters.search" label="Search eligibles" placeholder="Search by certificate number or name" />
        </div>

        <EmptyState v-if="!eligibles" icon="database" title="Select a database" description="Choose a special eligibility above to list its eligibles." />

        <template v-else>
            <Table :empty="eligibles.data.length === 0">
                <template #empty>
                    <EmptyState icon="users" title="No eligibles" description="Nothing matches, or nothing has been imported for this eligibility yet." />
                </template>
                <thead>
                    <tr>
                        <SortableTh column="certno" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Certificate number</SortableTh>
                        <SortableTh column="issue_date" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Date granted</SortableTh>
                        <SortableTh column="eff_date" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Date effectivity</SortableTh>
                        <SortableTh column="lname" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Last name</SortableTh>
                        <SortableTh column="fname" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">First name</SortableTh>
                        <th scope="col">Middle name</th>
                        <th scope="col">Ext.</th>
                        <SortableTh column="birth_date" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Date of birth</SortableTh>
                        <th scope="col">Place of birth</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in eligibles.data" :key="row.id">
                        <td class="whitespace-nowrap">{{ row.certno }}</td>
                        <td class="whitespace-nowrap">{{ formatDate(row.issue_date) }}</td>
                        <td class="whitespace-nowrap">{{ formatDate(row.eff_date) }}</td>
                        <td>{{ row.lname }}</td>
                        <td>{{ row.fname }}</td>
                        <td>{{ row.mname }}</td>
                        <td>{{ row.extname }}</td>
                        <td class="whitespace-nowrap">{{ formatDate(row.birth_date) }}</td>
                        <td>{{ row.birth_place }}</td>
                    </tr>
                </tbody>
            </Table>

            <p class="mt-3 text-sm text-text-muted">{{ eligibles.total }} eligibles</p>
            <Pagination :prev-url="eligibles.prev_page_url" :next-url="eligibles.next_page_url" :current-page="eligibles.current_page" :last-page="eligibles.last_page" />
        </template>
    </StaffLayout>
</template>