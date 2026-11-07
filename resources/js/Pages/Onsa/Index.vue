<script setup>
import { Head } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Table from '@/Components/UI/Table.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import SearchBox from '@/Components/Forms/SearchBox.vue';
import Select from '@/Components/Forms/Select.vue';
import { useListFilters } from '@/Composables/useListFilters';

const props = defineProps({
    exams: { type: Array, required: true },
    exam: { type: String, default: null },
    search: { type: String, default: '' },
    examinees: { type: Object, default: null },
});

const filters = useListFilters('/onsa', { exam: props.exam ?? '', search: props.search });
</script>

<template>
    <Head title="ONSA: List of Examinees" />

    <StaffLayout>
        <PageHeader
            title="List of Examinees"
            description="Examinees with a Notice of School Assignment, by examination."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'ONSA' }, { label: 'List of Examinees' }]"
        />

        <div class="mb-4 flex flex-wrap items-center gap-3 rounded-lg border border-border bg-surface p-4">
            <div class="w-full max-w-xl">
                <label for="exam" class="sr-only">Type of examination</label>
                <Select id="exam" v-model="filters.exam" :options="exams" placeholder="Select type of examination" />
            </div>
            <SearchBox v-if="exam" v-model="filters.search" label="Search examinees" placeholder="Search by number, name or school" />
        </div>

        <EmptyState v-if="!examinees" icon="users" title="Select a type of examination" description="Choose an examination above to list its examinees." />

        <template v-else>
            <Table :empty="examinees.data.length === 0">
                <template #empty>
                    <EmptyState icon="users" title="No examinees" description="Nothing matches, or no CSV has been imported for this examination yet." />
                </template>
                <thead>
                    <tr>
                        <th scope="col">Examinee #</th>
                        <th scope="col">Last name</th>
                        <th scope="col">First name</th>
                        <th scope="col">Ext.</th>
                        <th scope="col">Middle name</th>
                        <th scope="col">M.I.</th>
                        <th scope="col">School</th>
                        <th scope="col">Room #</th>
                        <th scope="col">Birthday</th>
                        <th scope="col">Place of birth</th>
                        <th scope="col">Sex</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in examinees.data" :key="row.id">
                        <td class="whitespace-nowrap">{{ row.examinee_no }}</td>
                        <td>{{ row.lname }}</td>
                        <td>{{ row.fname }}</td>
                        <td>{{ row.ext_name }}</td>
                        <td>{{ row.mname }}</td>
                        <td class="text-center">{{ row.minitial }}</td>
                        <td>{{ row.school }}</td>
                        <td class="text-center">{{ row.room_no }}</td>
                        <td class="whitespace-nowrap">{{ row.birth_date }}</td>
                        <td>{{ row.birth_place }}</td>
                        <td class="text-center">{{ row.pwd_status }}</td>
                    </tr>
                </tbody>
            </Table>

            <p class="mt-3 text-sm text-text-muted">{{ examinees.total }} examinees</p>
            <Pagination :prev-url="examinees.prev_page_url" :next-url="examinees.next_page_url" :current-page="examinees.current_page" :last-page="examinees.last_page" />
        </template>
    </StaffLayout>
</template>