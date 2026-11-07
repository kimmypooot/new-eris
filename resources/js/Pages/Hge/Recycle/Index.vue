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
import { confirm } from '@/Composables/useDialog';
import { useListFilters } from '@/Composables/useListFilters';
import { formatDate } from '@/Utils/format.js';

const props = defineProps({
    items: { type: Object, required: true },
    filters: { type: Object, required: true },
    types: { type: Array, required: true },
});

const query = useListFilters('/hge/recycle-bin', { search: props.filters.name ?? '', type: props.filters.type ?? '', via: props.filters.via ?? '' });

const selected = ref(new Set());
const purging = ref(false);
const form = useForm({ items: [], reason: '' });

const rows = computed(() => props.items.data);
const allSelected = computed(() => rows.value.length > 0 && rows.value.every((row) => selected.value.has(row.token)));

const toggle = (token) => {
    const next = new Set(selected.value);
    next.has(token) ? next.delete(token) : next.add(token);
    selected.value = next;
};
const toggleAll = () => (selected.value = allSelected.value ? new Set() : new Set(rows.value.map((row) => row.token)));

const done = () => (selected.value = new Set());

const restore = async (tokens) => {
    const confirmed = await confirm({ title: `Restore ${tokens.length} item(s)?`, text: 'They come back under their original ids, if nothing now clashes with them.', confirmText: 'Restore' });

    confirmed && router.post('/hge/recycle-bin/restore', { items: tokens }, { preserveScroll: true, onSuccess: done });
};

const openPurge = () => {
    form.reset();
    form.clearErrors();
    purging.value = true;
};

const purge = () => {
    form
        .transform((data) => ({ ...data, items: [...selected.value] }))
        .delete('/hge/recycle-bin', { preserveScroll: true, onSuccess: () => { done(); purging.value = false; } });
};

const viaLabel = { manual: 'Removed', duplicate_cleanup: 'Duplicate cleanup', review_edit: 'Review edit' };
const typeTone = { Record: 'info', Upload: 'warning', School: 'success', Keyword: 'neutral', User: 'neutral' };
</script>

<template>
    <Head title="Recycle Bin" />

    <StaffLayout>
        <PageHeader
            title="Recycle Bin"
            description="Everything removed from the HGE module waits here. Restore it, or delete it permanently."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'HGE Latin Honor' }, { label: 'Recycle Bin' }]"
        >
            <template #actions>
                <Button variant="secondary" :disabled="selected.size === 0" @click="restore([...selected])"><Icon name="restore" size="sm" />Restore selected ({{ selected.size }})</Button>
                <Button variant="danger" :disabled="selected.size === 0" @click="openPurge"><Icon name="trash" size="sm" />Delete permanently</Button>
            </template>
        </PageHeader>

        <div class="mb-4 grid gap-3 rounded-lg border border-border bg-surface p-4 sm:grid-cols-3">
            <SearchBox v-model="query.search" label="Search by name" placeholder="Search by name or file" />
            <div>
                <label for="hge-bin-type" class="sr-only">Type</label>
                <Select id="hge-bin-type" v-model="query.type" :options="[{ value: '', label: 'All types' }, ...types]" />
            </div>
            <div>
                <label for="hge-bin-via" class="sr-only">How it was removed</label>
                <Select id="hge-bin-via" v-model="query.via" :options="[{ value: '', label: 'Any way of removal' }, { value: 'manual', label: 'Removed by hand' }, { value: 'duplicate_cleanup', label: 'Duplicate cleanup' }, { value: 'review_edit', label: 'Review edit' }]" />
            </div>
        </div>

        <Table :empty="rows.length === 0">
            <template #empty>
                <EmptyState icon="trash" title="The recycle bin is empty" description="Nothing has been removed, or nothing matches the filters." />
            </template>
            <thead>
                <tr>
                    <th scope="col" class="w-10"><input type="checkbox" class="h-4 w-4 rounded border-border-strong text-primary" aria-label="Select all on this page" :checked="allSelected" @change="toggleAll" /></th>
                    <th scope="col">Type</th>
                    <th scope="col">Item</th>
                    <th scope="col">Details</th>
                    <th scope="col">Removed</th>
                    <th scope="col">Why</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in rows" :key="row.token">
                    <td><input type="checkbox" class="h-4 w-4 rounded border-border-strong text-primary" :aria-label="`Select ${row.title}`" :checked="selected.has(row.token)" @change="toggle(row.token)" /></td>
                    <td><Badge :tone="typeTone[row.type] ?? 'neutral'">{{ row.type }}</Badge></td>
                    <td class="font-medium">{{ row.title }}</td>
                    <td class="text-sm text-text-muted">
                        <template v-if="row.kind === 'record'">{{ row.school || '—' }} · {{ row.course || '—' }} · {{ row.latin_honor }} · {{ row.graduation_year }}</template>
                        <template v-else>{{ row.details }}</template>
                    </td>
                    <td class="whitespace-nowrap text-sm">
                        {{ formatDate(row.deleted_at?.slice(0, 10)) }}
                        <div class="text-xs text-text-muted">{{ row.deleted_by || '—' }}</div>
                    </td>
                    <td class="max-w-xs text-sm">
                        {{ row.deleted_reason || '—' }}
                        <Badge v-if="row.via && row.via !== 'manual'" tone="neutral" class="ml-1">{{ viaLabel[row.via] }}</Badge>
                    </td>
                    <td class="whitespace-nowrap text-right"><Button variant="ghost" size="sm" @click="restore([row.token])"><Icon name="restore" size="sm" />Restore</Button></td>
                </tr>
            </tbody>
        </Table>

        <p class="mt-3 text-sm text-text-muted">{{ items.total }} items</p>
        <Pagination :prev-url="items.prev_page_url" :next-url="items.next_page_url" :current-page="items.current_page" :last-page="items.last_page" />

        <Modal :open="purging" title="Delete permanently" tone="danger" icon="trash" @close="purging = false">
            <form id="hge-bin-purge" class="space-y-3" @submit.prevent="purge">
                <p class="text-sm text-text">Delete <strong>{{ selected.size }}</strong> item(s) for good? An upload's file is deleted with it. This cannot be undone.</p>
                <TextInput id="hge-bin-reason" v-model="form.reason" label="Reason" required :invalid="!!form.errors.reason" />
                <p v-if="form.errors.reason" class="text-sm text-danger">{{ form.errors.reason }}</p>
            </form>
            <template #footer>
                <Button variant="secondary" @click="purging = false">Cancel</Button>
                <Button type="submit" form="hge-bin-purge" variant="danger" :loading="form.processing">Delete permanently</Button>
            </template>
        </Modal>
    </StaffLayout>
</template>
