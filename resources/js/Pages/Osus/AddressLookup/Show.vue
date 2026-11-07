<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import TextInput from '@/Components/Forms/TextInput.vue';

const props = defineProps({
    task: { type: Object, required: true },
    files: { type: Object, required: true },
    columns: { type: Object, required: true },
    stats: { type: Object, required: true },
});

const base = `/osus/address-lookup/${props.task.id}`;

const columnsForm = useForm({ ...props.columns });
const rematch = () => columnsForm.put(`${base}/columns`, { preserveScroll: true });

const renameForm = useForm({ label: props.task.label });
const rename = () => renameForm.put(`${base}/label`, { preserveScroll: true });
</script>

<template>
    <Head :title="`Address Lookup - ${task.label}`" />

    <StaffLayout>
        <PageHeader
            :title="task.label"
            :description="`${files.subset} matched against ${files.master}`"
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'OSUS', href: '/osus' }, { label: 'Address Lookup', href: '/osus/address-lookup' }, { label: task.label }]"
        >
            <template #actions>
                <Button :href="`${base}/download`" external>Download .xlsx</Button>
                <Button href="/osus/address-lookup" variant="outline">Close</Button>
            </template>
        </PageHeader>

        <dl class="mb-6 flex flex-wrap gap-6 text-sm">
            <div><dt class="text-text-muted">Rows</dt><dd class="text-lg font-semibold text-text">{{ stats.total }}</dd></div>
            <div><dt class="text-text-muted">Matched</dt><dd class="text-lg font-semibold text-text">{{ stats.matched }}</dd></div>
            <div><dt class="text-text-muted">No address found</dt><dd class="text-lg font-semibold text-text">{{ stats.unmatched }}</dd></div>
        </dl>

        <div class="grid max-w-4xl gap-6 md:grid-cols-2">
            <form class="space-y-3 rounded-lg border border-border bg-surface p-4" @submit.prevent="rematch">
                <h2 class="text-sm font-semibold text-text">Columns used</h2>
                <TextInput id="al-c-master-name" v-model="columnsForm.master_name" label="Master: Name" />
                <TextInput id="al-c-master-address" v-model="columnsForm.master_address" label="Master: Address" />
                <TextInput id="al-c-subset-name" v-model="columnsForm.subset_name" label="Subset: Name" />
                <p v-if="$page.props.errors.columns" class="text-sm text-danger" role="alert">{{ $page.props.errors.columns }}</p>
                <p class="text-sm text-text-muted">A header name or a column number. Blank finds the column by its usual header.</p>
                <Button type="submit" :disabled="columnsForm.processing">Match again</Button>
            </form>

            <form class="space-y-3 rounded-lg border border-border bg-surface p-4" @submit.prevent="rename">
                <TextInput id="al-label" v-model="renameForm.label" label="Name of this lookup" required :invalid="!!renameForm.errors.label" />
                <p v-if="renameForm.errors.label" class="text-sm text-danger" role="alert">{{ renameForm.errors.label }}</p>
                <Button type="submit" variant="outline" :disabled="renameForm.processing">Rename</Button>
            </form>
        </div>
    </StaffLayout>
</template>
