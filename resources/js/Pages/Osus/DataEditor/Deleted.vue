<script setup>
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import { confirm } from '@/Composables/useDialog';
import { formatDate } from '@/Utils/format.js';

const props = defineProps({
    task: { type: Object, required: true },
    headers: { type: Array, required: true },
    rows: { type: Object, required: true },
    deleted_count: { type: Number, required: true },
});

const base = `/osus/data-editor/${props.task.id}`;

const selected = ref([]);
const allTicked = computed(() => props.rows.data.length > 0 && props.rows.data.every((row) => selected.value.includes(row.index)));
const toggleAll = () => (selected.value = allTicked.value ? [] : props.rows.data.map((row) => row.index));

const restore = () => router.post(`${base}/rows/restore`, { rows: selected.value }, { preserveScroll: true, onSuccess: () => (selected.value = []) });

const clear = async () => {
    const confirmed = await confirm({
        title: 'Clear the deleted list?',
        text: `${props.deleted_count} deleted row(s) are removed for good. Download them first if you may need them.`,
        confirmText: 'Clear',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`${base}/deleted`);
    }
};
</script>

<template>
    <Head :title="`Deleted rows - ${task.label}`" />

    <StaffLayout>
        <PageHeader
            title="Deleted rows"
            :description="`${deleted_count} rows deleted from ${task.label}`"
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'OSUS', href: '/osus' }, { label: 'Data Editor', href: '/osus/data-editor' }, { label: task.label, href: base }, { label: 'Deleted' }]"
        >
            <template #actions>
                <Button :href="base" variant="outline">Back to the file</Button>
                <Button :href="`${base}/download-deleted`" external variant="outline" :disabled="deleted_count === 0">Download .xlsx</Button>
            </template>
        </PageHeader>

        <p v-if="$page.props.errors.rows" class="mb-4 rounded-md border border-border bg-warning-bg p-3 text-sm text-text" role="alert">{{ $page.props.errors.rows }}</p>

        <EmptyState v-if="rows.data.length === 0" title="Nothing deleted" description="Rows you delete from the file wait here until you restore or clear them." icon="documentText" />

        <template v-else>
            <div class="mb-3 flex gap-3">
                <Button :disabled="selected.length === 0" @click="restore">Restore selected ({{ selected.length }})</Button>
                <Button variant="danger" @click="clear">Clear the list</Button>
            </div>

            <div class="overflow-x-auto rounded-lg border border-border bg-surface">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-text-muted">
                            <th scope="col" class="px-3 py-2"><input type="checkbox" aria-label="Select every row on this page" :checked="allTicked" @change="toggleAll" /></th>
                            <th scope="col" class="px-3 py-2">Deleted</th>
                            <th v-for="(header, index) in headers" :key="index" scope="col" class="px-3 py-2">{{ header }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in rows.data" :key="row.index" class="border-t border-border">
                            <td class="px-3 py-1"><input v-model="selected" type="checkbox" :value="row.index" :aria-label="`Select deleted row ${row.index + 1}`" /></td>
                            <td class="px-3 py-1 whitespace-nowrap text-text-muted">{{ formatDate(row.deleted_at) }}</td>
                            <td v-for="(_, index) in headers" :key="index" class="px-3 py-1 text-text">{{ row.cells[index] }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pagination :prev-url="rows.prev_page_url" :next-url="rows.next_page_url" :current-page="rows.current_page" :last-page="rows.last_page" />
        </template>
    </StaffLayout>
</template>
