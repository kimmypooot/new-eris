<script setup>
import { Head } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Table from '@/Components/UI/Table.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import { formatDate } from '@/Utils/format.js';

defineProps({
    log: { type: Object, required: true },
});

const label = (action) => action.replaceAll('_', ' ');
</script>

<template>
    <Head title="ATON Activity Logs" />

    <StaffLayout>
        <PageHeader
            title="Activity Logs"
            description="What staff did to the uploads and certificates, newest first."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'ATON', href: '/aton' }, { label: 'Activity Logs' }]"
        />

        <Table :empty="log.data.length === 0">
            <thead>
                <tr>
                    <th>When</th>
                    <th>Who</th>
                    <th>Action</th>
                    <th>File</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="entry in log.data" :key="entry.id">
                    <td class="whitespace-nowrap">{{ formatDate(entry.created_at) }}</td>
                    <td>{{ entry.user ?? 'Unknown' }}</td>
                    <td>{{ label(entry.action) }}</td>
                    <td>{{ entry.detail }}</td>
                </tr>
            </tbody>
            <template #empty>
                <EmptyState title="Nothing yet" description="Uploads, signing, renaming and printing appear here." icon="activity" />
            </template>
        </Table>

        <Pagination :prev-url="log.prev_page_url" :next-url="log.next_page_url" :current-page="log.current_page" :last-page="log.last_page" />
    </StaffLayout>
</template>
