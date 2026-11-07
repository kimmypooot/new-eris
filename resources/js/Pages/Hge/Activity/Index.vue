<script setup>
import { computed } from 'vue';
import { Head } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Select from '@/Components/Forms/Select.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import { useListFilters } from '@/Composables/useListFilters';

const props = defineProps({
    entries: { type: Object, required: true },
    filters: { type: Object, required: true },
    actions: { type: Array, required: true },
    users: { type: Array, required: true },
});

const query = useListFilters('/hge/activity-log', {
    user_id: props.filters.user_id ?? '',
    action: props.filters.action ?? '',
    date_from: props.filters.date_from ?? '',
    date_to: props.filters.date_to ?? '',
});

const hasFilters = computed(() => Object.values(query).some((value) => value !== ''));
const reset = () => Object.assign(query, { user_id: '', action: '', date_from: '', date_to: '' });
const when = (value) => (value ? new Date(value.replace(' ', 'T')).toLocaleString('en-PH', { dateStyle: 'medium', timeStyle: 'short' }) : '');
</script>

<template>
    <Head title="Activity Log" />

    <StaffLayout>
        <PageHeader
            title="Activity Log"
            description="What was done in the HGE module, by whom, newest first."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'HGE Latin Honor' }, { label: 'Activity Log' }]"
        />

        <div class="mb-4 grid gap-3 rounded-lg border border-border bg-surface p-4 sm:grid-cols-2 lg:grid-cols-5">
            <div>
                <label for="hge-act-user" class="sr-only">Person</label>
                <Select id="hge-act-user" v-model="query.user_id" :options="[{ value: '', label: 'Everyone' }, ...users]" />
            </div>
            <div>
                <label for="hge-act-action" class="sr-only">Action</label>
                <Select id="hge-act-action" v-model="query.action" :options="[{ value: '', label: 'Every action' }, ...actions]" />
            </div>
            <TextInput id="hge-act-from" v-model="query.date_from" type="date" label="From" />
            <TextInput id="hge-act-to" v-model="query.date_to" type="date" label="To" />
            <div class="flex items-end"><Button v-if="hasFilters" variant="secondary" @click="reset">Reset</Button></div>
        </div>

        <Table :empty="entries.data.length === 0">
            <template #empty>
                <EmptyState icon="activity" title="No activity" description="Nothing matches these filters." />
            </template>
            <thead>
                <tr>
                    <th scope="col">When</th>
                    <th scope="col">Who</th>
                    <th scope="col">Action</th>
                    <th scope="col">Details</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="entry in entries.data" :key="entry.id">
                    <td class="whitespace-nowrap text-sm">{{ when(entry.created_at) }}</td>
                    <td class="whitespace-nowrap">{{ entry.user || '—' }}</td>
                    <td class="whitespace-nowrap font-medium">{{ entry.label }}</td>
                    <td class="max-w-xl break-words text-sm text-text-muted">{{ entry.details || '—' }}</td>
                </tr>
            </tbody>
        </Table>

        <p class="mt-3 text-sm text-text-muted">{{ entries.total }} entries</p>
        <Pagination :prev-url="entries.prev_page_url" :next-url="entries.next_page_url" :current-page="entries.current_page" :last-page="entries.last_page" />
    </StaffLayout>
</template>
