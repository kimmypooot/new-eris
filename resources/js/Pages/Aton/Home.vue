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
import Modal from '@/Components/Feedback/Modal.vue';
import SearchBox from '@/Components/Forms/SearchBox.vue';
import Select from '@/Components/Forms/Select.vue';
import FormGroup from '@/Components/Forms/FormGroup.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import { confirm } from '@/Composables/useDialog';
import { useListFilters } from '@/Composables/useListFilters';
import { formatDate, formatSize } from '@/Utils/format.js';

const props = defineProps({
    splits: { type: Object, required: true },
    filters: { type: Object, required: true },
    stats: { type: Object, required: true },
    signatories: { type: Array, required: true },
});

const filters = useListFilters('/aton', { search: props.filters.search, status: props.filters.status === 'all' ? '' : props.filters.status });

const statusOptions = [
    { value: '', label: 'All certificates' },
    { value: 'needs_review', label: 'Needs review' },
    { value: 'signed', label: 'Signed' },
    { value: 'printed', label: 'Printed' },
];

// Preview: the stored certificate, or the signed copy, in a frame.
const preview = ref(null);
const openPreview = (split, signed = false) => (preview.value = { title: split.name, url: `/aton/splits/${split.id}/${signed ? 'signed' : 'file'}` });

// Rename: the three parts of the file name.
const renaming = ref(null);
const renameForm = useForm({ cseppt: '', name: '', exam_no: '' });
const openRename = (split) => {
    renaming.value = split;
    renameForm.defaults({ cseppt: split.cseppt, name: split.name, exam_no: split.exam_no });
    renameForm.reset();
    renameForm.clearErrors();
};
const rename = () => renameForm.put(`/aton/splits/${renaming.value.id}/rename`, { preserveScroll: true, onSuccess: () => (renaming.value = null) });

// Sign: pick a saved signatory or type one.
const signing = ref(null);
const signForm = useForm({ signatory_name: '', signatory_title: '' });
const chosen = ref('');
const presetOptions = computed(() => [{ value: '', label: 'Type a name below' }, ...props.signatories.map((s) => ({ value: String(s.id), label: `${s.name} - ${s.title}` }))]);
const openSign = (split) => {
    signing.value = split;
    chosen.value = '';
    signForm.defaults({ signatory_name: split.signatory_name ?? '', signatory_title: split.signatory_title ?? '' });
    signForm.reset();
    signForm.clearErrors();
};
const pickPreset = (id) => {
    chosen.value = id;
    const preset = props.signatories.find((s) => String(s.id) === id);
    if (preset) {
        signForm.signatory_name = preset.name;
        signForm.signatory_title = preset.title;
    }
};
const sign = () =>
    signForm.post(`/aton/splits/${signing.value.id}/sign`, {
        preserveScroll: true,
        onSuccess: () => {
            const id = signing.value.id;
            signing.value = null;
            preview.value = { title: 'Signed copy', url: `/aton/splits/${id}/signed` };
        },
    });

const unsign = async (split) => {
    const confirmed = await confirm({ title: `Remove the signatory from ${split.name}?`, text: 'The certificate itself is not changed.', confirmText: 'Remove', tone: 'danger' });

    if (confirmed) {
        router.delete(`/aton/splits/${split.id}/sign`, { preserveScroll: true });
    }
};

// Print: open the signed copy (or the plain one) in a new tab and note it.
const print = (split) => {
    window.open(`/aton/splits/${split.id}/${split.signatory ? 'signed' : 'file'}`, '_blank', 'noopener');
    router.post(`/aton/splits/${split.id}/printed`, {}, { preserveScroll: true });
};

// Saved signatories.
const managing = ref(false);
const presetForm = useForm({ name: '', title: '' });
const addPreset = () => presetForm.post('/aton/signatories', { preserveScroll: true, onSuccess: () => presetForm.reset() });
const removePreset = async (preset) => {
    if (await confirm({ title: `Delete ${preset.name}?`, text: 'Certificates already signed keep their signatory.', confirmText: 'Delete', tone: 'danger' })) {
        router.delete(`/aton/signatories/${preset.id}`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="ATON Certificates" />

    <StaffLayout>
        <PageHeader
            title="Certificates"
            description="Search the certificates split from the uploaded PDFs, then sign, rename, preview and print them."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'ATON', href: '/aton' }, { label: 'Certificates' }]"
        >
            <template #actions>
                <Button variant="outline" @click="managing = true">Signatories</Button>
                <Button href="/aton/files">Upload PDFs</Button>
            </template>
        </PageHeader>

        <dl class="mb-5 grid grid-cols-2 gap-4 text-sm md:grid-cols-5">
            <div><dt class="text-text-muted">Uploads</dt><dd class="text-lg font-semibold text-text">{{ stats.uploads }}</dd></div>
            <div><dt class="text-text-muted">Certificates</dt><dd class="text-lg font-semibold text-text">{{ stats.splits }}</dd></div>
            <div><dt class="text-text-muted">Uploaded today</dt><dd class="text-lg font-semibold text-text">{{ stats.uploads_today }}</dd></div>
            <div><dt class="text-text-muted">Pages split</dt><dd class="text-lg font-semibold text-text">{{ stats.success_rate === null ? '-' : `${stats.success_rate}%` }}</dd></div>
            <div><dt class="text-text-muted">Stored</dt><dd class="text-lg font-semibold text-text">{{ formatSize(stats.storage_bytes) }}</dd></div>
        </dl>

        <div class="mb-3 flex flex-wrap items-end gap-3">
            <SearchBox v-model="filters.search" label="Search certificates" placeholder="Name, examinee no., CSEPPT or file name" />
            <div class="w-52">
                <Select id="aton-status" v-model="filters.status" :options="statusOptions" />
            </div>
        </div>

        <Table :empty="splits.data.length === 0">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Examinee no.</th>
                    <th>CSEPPT</th>
                    <th>Status</th>
                    <th>Split</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="split in splits.data" :key="split.id">
                    <td>
                        {{ split.name }}
                        <p v-if="split.signatory" class="text-xs text-text-muted">Signed: {{ split.signatory }}</p>
                    </td>
                    <td>{{ split.exam_no }}</td>
                    <td>{{ split.cseppt }}</td>
                    <td class="space-x-1">
                        <Badge v-if="split.needs_review" tone="warning">{{ split.review_reason === 'duplicate_key' ? 'Duplicate name' : 'Check name' }}</Badge>
                        <Badge v-if="split.signatory" tone="info">Signed</Badge>
                        <Badge v-if="split.printed_at" tone="success">Printed</Badge>
                    </td>
                    <td>{{ formatDate(split.created_at) }}</td>
                    <td class="space-x-1 text-right whitespace-nowrap">
                        <Button size="sm" variant="outline" @click="openPreview(split, !!split.signatory)">Preview</Button>
                        <Button size="sm" variant="outline" @click="openSign(split)">{{ split.signatory ? 'Re-sign' : 'Sign' }}</Button>
                        <Button v-if="split.signatory" size="sm" variant="outline" @click="unsign(split)">Unsign</Button>
                        <Button size="sm" variant="outline" @click="openRename(split)">Rename</Button>
                        <Button size="sm" @click="print(split)">Print</Button>
                    </td>
                </tr>
            </tbody>
            <template #empty>
                <EmptyState title="No certificates found" description="Upload a certificate PDF under Upload PDFs, or change the search." icon="documentText" />
            </template>
        </Table>

        <Pagination :prev-url="splits.prev_page_url" :next-url="splits.next_page_url" :current-page="splits.current_page" :last-page="splits.last_page" />

        <Modal :open="preview !== null" :title="preview?.title ?? ''" size="xl" @close="preview = null">
            <iframe v-if="preview" :src="preview.url" title="Certificate preview" class="h-[70vh] w-full rounded border border-border"></iframe>
        </Modal>

        <Modal :open="renaming !== null" title="Rename certificate" @close="renaming = null">
            <form class="space-y-3" @submit.prevent="rename">
                <TextInput id="aton-r-cseppt" v-model="renameForm.cseppt" label="CSEPPT" required />
                <TextInput id="aton-r-name" v-model="renameForm.name" label="Name" required :invalid="!!renameForm.errors.name" />
                <TextInput id="aton-r-exam" v-model="renameForm.exam_no" label="Examinee no." required />
                <p v-if="renameForm.errors.name" class="text-sm text-danger" role="alert">{{ renameForm.errors.name }}</p>
                <p class="text-sm text-text-muted">Letters and numbers only; spaces become underscores and hyphens are dropped.</p>
                <div class="flex justify-end gap-2">
                    <Button variant="outline" type="button" @click="renaming = null">Cancel</Button>
                    <Button type="submit" :disabled="renameForm.processing">Rename</Button>
                </div>
            </form>
        </Modal>

        <Modal :open="signing !== null" title="Sign certificate" @close="signing = null">
            <form class="space-y-3" @submit.prevent="sign">
                <FormGroup id="aton-preset" label="Saved signatory">
                    <Select id="aton-preset" :model-value="chosen" :options="presetOptions" @update:model-value="pickPreset" />
                </FormGroup>
                <TextInput id="aton-s-name" v-model="signForm.signatory_name" label="Name" required :invalid="!!signForm.errors.signatory_name" />
                <TextInput id="aton-s-title" v-model="signForm.signatory_title" label="Title" required :invalid="!!signForm.errors.signatory_title" />
                <p class="text-sm text-text-muted">The name and title are printed at the lower right of the certificate when you preview or print it.</p>
                <div class="flex justify-end gap-2">
                    <Button variant="outline" type="button" @click="signing = null">Cancel</Button>
                    <Button type="submit" :disabled="signForm.processing">Save and preview</Button>
                </div>
            </form>
        </Modal>

        <Modal :open="managing" title="Saved signatories" @close="managing = false">
            <ul class="mb-4 divide-y divide-border text-sm">
                <li v-for="preset in signatories" :key="preset.id" class="flex items-center justify-between gap-3 py-2">
                    <span>{{ preset.name }} - {{ preset.title }}</span>
                    <Button size="sm" variant="outline" @click="removePreset(preset)">Delete</Button>
                </li>
                <li v-if="signatories.length === 0" class="py-2 text-text-muted">None saved yet.</li>
            </ul>
            <form class="space-y-3" @submit.prevent="addPreset">
                <TextInput id="aton-p-name" v-model="presetForm.name" label="Name" required :invalid="!!presetForm.errors.name" />
                <TextInput id="aton-p-title" v-model="presetForm.title" label="Title" required :invalid="!!presetForm.errors.title" />
                <Button type="submit" :disabled="presetForm.processing">Add signatory</Button>
            </form>
        </Modal>
    </StaffLayout>
</template>
