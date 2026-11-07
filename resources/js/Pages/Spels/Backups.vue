<script setup>
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Icon from '@/Components/UI/Icon.vue';
import { confirm } from '@/Composables/useDialog';
import { formatSize } from '@/Utils/format.js';

defineProps({
    backups: { type: Array, required: true },
});

const creating = ref(false);

const create = async () => {
    const confirmed = await confirm({
        title: 'Back up the database?',
        text: 'A zip of every eligibility, one CSV each, is saved here for download.',
        confirmText: 'Back up',
        tone: 'primary',
    });

    if (confirmed) {
        router.post('/spels-database/backup', {}, { preserveScroll: true, onStart: () => (creating.value = true), onFinish: () => (creating.value = false) });
    }
};

const remove = async (backup) => {
    const confirmed = await confirm({ title: `Delete ${backup.name}?`, text: 'This cannot be undone.', confirmText: 'Delete', tone: 'danger' });

    if (confirmed) {
        router.delete(`/spels-database/backup/${backup.name}`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Backup Database" />

    <StaffLayout>
        <PageHeader
            title="Backup Database"
            description="Backups of the special eligibility database. They hold personal data; download and keep them securely."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'SPELS Central Database' }, { label: 'Backup Database' }]"
        >
            <template #actions>
                <Button variant="success" :loading="creating" @click="create">
                    <Icon name="database" size="sm" />
                    Backup database
                </Button>
            </template>
        </PageHeader>

        <Table :empty="backups.length === 0">
            <template #empty>
                <EmptyState icon="archive" title="No backups yet" description="Make the first backup with the button above." />
            </template>
            <thead>
                <tr>
                    <th scope="col">File name</th>
                    <th scope="col">Size</th>
                    <th scope="col">Last modified</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="backup in backups" :key="backup.name">
                    <td class="font-medium">{{ backup.name }}</td>
                    <td class="whitespace-nowrap">{{ formatSize(backup.size) }}</td>
                    <td class="whitespace-nowrap">{{ backup.modified }}</td>
                    <td class="whitespace-nowrap text-right">
                        <div class="flex items-center justify-end gap-1">
                            <Button variant="ghost" size="sm" :href="`/spels-database/backup/${backup.name}`" external>
                                <Icon name="download" size="sm" />
                                Download
                            </Button>
                            <Button variant="ghost" size="sm" @click="remove(backup)">
                                <Icon name="trash" size="sm" />
                                Delete
                            </Button>
                        </div>
                    </td>
                </tr>
            </tbody>
        </Table>
    </StaffLayout>
</template>