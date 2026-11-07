<script setup>
import { ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import SortableTh from '@/Components/UI/SortableTh.vue';
import Spinner from '@/Components/UI/Spinner.vue';
import Icon from '@/Components/UI/Icon.vue';
import Modal from '@/Components/Feedback/Modal.vue';
import SearchBox from '@/Components/Forms/SearchBox.vue';
import { useListFilters } from '@/Composables/useListFilters';

const props = defineProps({
    cards: { type: Object, required: true },
    filters: { type: Object, required: true },
});

const filters = useListFilters('/greencard', props.filters);

const sortBy = (column) => {
    filters.dir = filters.sort === column && filters.dir === 'asc' ? 'desc' : 'asc';
    filters.sort = column;
};

// The card being viewed; the image is requested through the app, one at a time.
const viewing = ref(null);
const loaded = ref(false);
const failed = ref(false);

const open = (card) => {
    loaded.value = false;
    failed.value = false;
    viewing.value = card;
};

const imageUrl = (card, download = false) => `/greencard/file?name=${encodeURIComponent(card.file)}${download ? '&download=1' : ''}`;
</script>

<template>
    <Head title="Database of Green Card" />

    <StaffLayout>
        <PageHeader
            title="Database of Green Card"
            description="Scanned Green Cards of special eligibles."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'Database of Green Card' }]"
        />

        <div class="mb-4 flex flex-wrap items-center gap-3 rounded-lg border border-border bg-surface p-4">
            <SearchBox v-model="filters.search" label="Search Green Cards" placeholder="Search by name" />
        </div>

        <Table :empty="cards.data.length === 0">
            <template #empty>
                <EmptyState icon="clipboard" title="No Green Cards" description="Nothing matches, or no cards have been imported yet (php artisan eris:import-greencards)." />
            </template>
            <thead>
                <tr>
                    <SortableTh column="person" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Name</SortableTh>
                    <SortableTh column="modified" :sort="filters.sort" :dir="filters.dir" @sort="sortBy">Last modified</SortableTh>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="card in cards.data" :key="card.file">
                    <td class="font-medium">{{ card.person }}</td>
                    <td class="whitespace-nowrap">{{ card.modified }}</td>
                    <td class="text-right">
                        <Button variant="success" size="sm" @click="open(card)">
                            <Icon name="eye" size="sm" />
                            View Green Card
                        </Button>
                    </td>
                </tr>
            </tbody>
        </Table>

        <p class="mt-3 text-sm text-text-muted">{{ cards.total }} Green Cards</p>
        <Pagination :prev-url="cards.prev_page_url" :next-url="cards.next_page_url" :current-page="cards.current_page" :last-page="cards.last_page" />

        <Modal :open="viewing !== null" :title="viewing ? `Green Card: ${viewing.person}` : 'Green Card'" icon="clipboard" size="xl" @close="viewing = null">
            <div v-if="viewing" class="flex min-h-48 items-center justify-center">
                <Spinner v-if="!loaded && !failed" />
                <p v-if="failed" class="text-sm text-danger">The image could not be loaded.</p>
                <img
                    v-show="loaded"
                    :src="imageUrl(viewing)"
                    :alt="`Scanned Green Card of ${viewing.person}`"
                    class="max-h-[70vh] w-auto max-w-full rounded border border-border"
                    @load="loaded = true"
                    @error="failed = true"
                />
            </div>
            <template #footer>
                <Button v-if="viewing" variant="outline" :href="imageUrl(viewing, true)" external>
                    <Icon name="download" size="sm" />
                    Download
                </Button>
                <Button variant="secondary" @click="viewing = null">Close</Button>
            </template>
        </Modal>
    </StaffLayout>
</template>