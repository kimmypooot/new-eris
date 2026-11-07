<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Badge from '@/Components/UI/Badge.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Icon from '@/Components/UI/Icon.vue';
import FormGroup from '@/Components/Forms/FormGroup.vue';
import { confirm } from '@/Composables/useDialog';
import { formatDate, formatSize } from '@/Utils/format.js';

const props = defineProps({
    uploads: { type: Object, required: true },
});

const form = useForm({ files: [] });
const picker = ref(null);
const pick = (event) => (form.files = Array.from(event.target.files ?? []));
const upload = () =>
    form.post('/aton/files', {
        forceFormData: true,
        onSuccess: () => {
            form.reset();
            if (picker.value) picker.value.value = '';
        },
    });

const tone = { queued: 'neutral', processing: 'info', done: 'success', failed: 'danger' };
const percent = (row) => (row.total_pages ? Math.round((row.pages_done / row.total_pages) * 100) : 0);

// While anything is being split, look again every few seconds.
const working = computed(() => props.uploads.data.some((row) => row.status === 'queued' || row.status === 'processing'));
let timer;
onMounted(() => {
    timer = setInterval(() => working.value && router.reload({ only: ['uploads'] }), 3000);
});
onBeforeUnmount(() => clearInterval(timer));

const resplit = async (row) => {
    if (await confirm({ title: `Split ${row.original_name} again?`, text: 'Its certificates are rebuilt. Signatories and print marks are kept.', confirmText: 'Split again' })) {
        router.post(`/aton/files/${row.id}/resplit`, {}, { preserveScroll: true });
    }
};

const remove = async (row) => {
    if (await confirm({ title: `Delete ${row.original_name}?`, text: `The original and its ${row.written} certificate(s) are removed. This cannot be undone.`, confirmText: 'Delete', tone: 'danger' })) {
        router.delete(`/aton/files/${row.id}`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="ATON File Management" />

    <StaffLayout>
        <PageHeader
            title="File Management"
            description="Upload certificate PDFs. Each is split into one PDF per examinee in the background."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'ATON', href: '/aton' }, { label: 'File Management' }]"
        />

        <p v-if="$page.props.errors.upload" class="mb-4 rounded-md border border-border bg-warning-bg p-3 text-sm text-text" role="alert">{{ $page.props.errors.upload }}</p>

        <form class="mb-6 max-w-xl space-y-3 rounded-lg border border-border bg-surface p-4" @submit.prevent="upload">
            <FormGroup id="aton-files" label="Certificate PDFs (up to 20 files, 50 MB each)" :error="form.errors.files || form.errors['files.0']">
                <input
                    id="aton-files"
                    ref="picker"
                    type="file"
                    multiple
                    required
                    accept=".pdf,application/pdf"
                    class="block w-full text-sm text-text file:mr-3 file:rounded-md file:border file:border-border file:bg-surface-muted file:px-3 file:py-1.5 file:text-sm"
                    @change="pick"
                />
            </FormGroup>
            <Button type="submit" :disabled="form.processing || form.files.length === 0">
                <Icon name="upload" size="sm" />
                Upload {{ form.files.length || '' }} file{{ form.files.length === 1 ? '' : 's' }}
            </Button>
        </form>

        <Table :empty="uploads.data.length === 0">
            <thead>
                <tr>
                    <th>File</th>
                    <th>Status</th>
                    <th>Certificates</th>
                    <th>Uploaded</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in uploads.data" :key="row.id">
                    <td>
                        {{ row.original_name }}
                        <p class="text-xs text-text-muted">{{ formatSize(row.size) }}<template v-if="row.uploader"> - {{ row.uploader }}</template></p>
                    </td>
                    <td>
                        <Badge :tone="tone[row.status]">{{ row.status }}</Badge>
                        <p v-if="row.status === 'processing' || row.status === 'queued'" class="text-xs text-text-muted">{{ row.pages_done }} of {{ row.total_pages || '?' }} pages ({{ percent(row) }}%)</p>
                        <p v-if="row.error_message" class="text-xs text-danger">{{ row.error_message }}</p>
                    </td>
                    <td>
                        {{ row.written }}
                        <p v-if="row.flagged || row.failed" class="text-xs text-text-muted">{{ row.flagged }} to review, {{ row.failed }} failed</p>
                    </td>
                    <td>{{ formatDate(row.created_at) }}</td>
                    <td class="space-x-1 text-right whitespace-nowrap">
                        <Button :href="`/aton/files/${row.id}/original`" external size="sm" variant="outline">Original</Button>
                        <Button :href="`/aton/files/${row.id}/download`" external size="sm" variant="outline" :disabled="!row.written">Zip</Button>
                        <Button size="sm" variant="outline" :disabled="row.status === 'queued' || row.status === 'processing'" @click="resplit(row)">Split again</Button>
                        <Button size="sm" variant="danger" :disabled="row.status === 'queued' || row.status === 'processing'" @click="remove(row)">Delete</Button>
                    </td>
                </tr>
            </tbody>
            <template #empty>
                <EmptyState title="No uploads yet" description="Choose certificate PDFs above to start." icon="documentText" />
            </template>
        </Table>

        <Pagination :prev-url="uploads.prev_page_url" :next-url="uploads.next_page_url" :current-page="uploads.current_page" :last-page="uploads.last_page" />
    </StaffLayout>
</template>
