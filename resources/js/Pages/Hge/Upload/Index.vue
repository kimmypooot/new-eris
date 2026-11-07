<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Badge from '@/Components/UI/Badge.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Icon from '@/Components/UI/Icon.vue';
import Alert from '@/Components/Feedback/Alert.vue';
import Modal from '@/Components/Feedback/Modal.vue';
import Select from '@/Components/Forms/Select.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import FileInput from '@/Components/Forms/FileInput.vue';
import { confirm, toast } from '@/Composables/useDialog';
import { useExtractionPoller } from '@/Composables/useExtractionPoller.js';
import { errorMessage, request } from '@/Utils/http.js';

const props = defineProps({
    schools: { type: Array, required: true },
    recent: { type: Array, required: true },
    ai: { type: Object, required: true },
    tools: { type: Object, default: () => ({ ghostscript: false, tesseract: false }) },
});

const OTHER = 'other';
const tab = ref('list');

// A school's list: a PDF or a JPG/PNG photo.
const list = reactive({ school: '', schoolName: '', year: '', file: null, busy: false, message: '', tone: 'info' });
// An Excel template: the school and year come from the file itself.
const template = reactive({ school: '', file: null, busy: false, message: '', tone: 'info' });
const duplicate = ref(null);

const schoolOptions = computed(() => [{ value: '', label: 'Select a school' }, ...props.schools, { value: OTHER, label: 'Another school (type its name)' }]);
const downloadUrl = computed(() => (template.school ? `/hge/upload/template?school_id=${template.school}` : null));

// Recent uploads, each with its live reading state.
const uploads = ref(props.recent.map((upload) => ({ ...upload, progress: null })));
const { poll: follow } = useExtractionPoller();

const merge = (id, data) => {
    const row = uploads.value.find((upload) => upload.id === id);

    if (row) {
        Object.assign(row, data, { progress: data.state && data.state !== 'idle' ? { state: data.state, percent: data.percent, label: data.label, message: data.message } : null });
    }
};

const poll = (id) => follow(id, (data) => merge(id, data));

onMounted(() => uploads.value.forEach((upload) => (upload.can_extract || upload.can_continue || upload.upload_status === 'draft') && poll(upload.id)));

const addUpload = (summary) => {
    uploads.value = [{ ...summary, progress: null }, ...uploads.value.filter((upload) => upload.id !== summary.id)].slice(0, 10);
};

const submitList = async (confirm = false) => {
    if (!list.file) {
        return Object.assign(list, { message: 'Choose a PDF, JPG or PNG file first.', tone: 'danger' });
    }

    const body = new FormData();
    list.school === OTHER ? body.append('school_name', list.schoolName) : body.append('school_id', list.school);
    body.append('school_year', list.year);
    body.append('file', list.file);
    confirm && body.append('confirm_duplicate', '1');

    list.busy = true;
    const result = await request('POST', '/hge/upload', body);
    list.busy = false;

    if (result.status === 409) {
        return (duplicate.value = { kind: 'list', existing: result.data.existing });
    }

    if (!result.ok) {
        return Object.assign(list, { message: errorMessage(result), tone: 'danger' });
    }

    duplicate.value = null;
    Object.assign(list, { message: `${result.data.message} Start reading it below.`, tone: 'success', file: null, year: '' });
    addUpload(result.data.upload);
};

const submitTemplate = async (confirm = false) => {
    if (!template.file) {
        return Object.assign(template, { message: 'Choose the filled-in template first.', tone: 'danger' });
    }

    const body = new FormData();
    body.append('file', template.file);
    confirm && body.append('confirm_duplicate', '1');

    template.busy = true;
    const result = await request('POST', '/hge/upload/template', body);
    template.busy = false;

    if (result.status === 409) {
        return (duplicate.value = { kind: 'template', existing: result.data.existing });
    }

    if (!result.ok) {
        return Object.assign(template, { message: errorMessage(result), tone: 'danger' });
    }

    duplicate.value = null;
    Object.assign(template, { message: result.data.message, tone: 'success', file: null });
    addUpload(result.data.upload);
};

const confirmDuplicate = () => (duplicate.value.kind === 'list' ? submitList(true) : submitTemplate(true));

const extract = async (upload, resume, mode = 'ai') => {
    const body = new FormData();
    resume && body.append('continue', '1');
    mode !== 'ai' && body.append('mode', mode);

    const result = await request('POST', `/hge/uploads/${upload.id}/extract`, body);

    if (!result.ok) {
        return toast.error(errorMessage(result));
    }

    upload.progress = { state: 'running', percent: 1, label: 'Waiting for a worker…', message: null };
    poll(upload.id);
};

// Text and OCR read the whole list and replace whatever is already staged, so they ask first.
const readWithout = async (upload, mode) => {
    const ocr = mode === 'ocr';
    const staged = upload.upload_status === 'draft' || upload.upload_status === 'extracted';

    const confirmed = await confirm({
        title: ocr ? 'Read this list with OCR?' : 'Read the text of this PDF?',
        text: [
            ocr ? 'OCR is the slowest and least accurate way to read a list; use it when AI could not. It can take several minutes.' : 'This uses the text already inside the PDF. A scanned PDF has none.',
            staged ? 'It replaces the records already staged for this list.' : '',
        ]
            .filter(Boolean)
            .join(' '),
        confirmText: ocr ? 'Read with OCR' : 'Read text',
    });

    confirmed && extract(upload, false, mode);
};

// The no-AI buttons are offered where AI has failed, or cannot run at all.
const offersFallback = (upload) =>
    upload.can_fallback && upload.progress?.state !== 'running' && (upload.progress?.state === 'error' || upload.upload_status === 'failed' || !props.ai.usable);

const statusTone = { reviewed: 'success', failed: 'danger', extracted: 'warning', draft: 'warning', pending: 'neutral' };
const expiryText = (slot) =>
    ({ expired: 'Expired', soon: `Expires in ${slot.days_left} day(s)`, ok: `Expires ${slot.expires}`, none: 'No expiry set' })[slot.expiry_state];
const expiryTone = (slot) => ({ expired: 'danger', soon: 'warning', ok: 'neutral', none: 'neutral' })[slot.expiry_state];
</script>

<template>
    <Head title="Upload Hon Grad List" />

    <StaffLayout>
        <PageHeader
            title="Upload Hon Grad List"
            description="Upload a school's list. A PDF or photo is read by AI; an Excel template is loaded as it is. Nothing is saved until the records are reviewed."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'HGE Latin Honor' }, { label: 'Upload Hon Grad List' }]"
        />

        <Alert v-if="!ai.usable" tone="warning" title="No AI key is set" class="mb-4">
            PDF and photo lists cannot be read until a key is added to the server settings (HGE_AI_KEY_1 to HGE_AI_KEY_5). Excel templates still work.
        </Alert>
        <Alert v-if="!tools.ghostscript" tone="warning" title="Ghostscript was not found" class="mb-4">
            PDFs are read a few pages at a time, and OCR turns pages into images, both of which need Ghostscript on the server (or HGE_GHOSTSCRIPT_PATH). Photos, text reading and Excel templates do not need it.
        </Alert>
        <Alert v-if="!tools.tesseract" tone="info" title="Tesseract (OCR) was not found" class="mb-4">
            OCR is the last resort for scans AI cannot read, and needs Tesseract on the server (or HGE_TESSERACT_PATH). Everything else works without it.
        </Alert>

        <div class="grid gap-4 lg:grid-cols-3">
            <section class="rounded-lg border border-border bg-surface p-4 lg:col-span-2">
                <div class="mb-4 flex gap-2" role="tablist">
                    <Button :variant="tab === 'list' ? 'primary' : 'secondary'" size="sm" role="tab" :aria-selected="tab === 'list'" @click="tab = 'list'">PDF or photo</Button>
                    <Button :variant="tab === 'template' ? 'primary' : 'secondary'" size="sm" role="tab" :aria-selected="tab === 'template'" @click="tab = 'template'">Excel template</Button>
                </div>

                <form v-if="tab === 'list'" class="space-y-4" @submit.prevent="submitList(false)">
                    <div>
                        <label for="hge-up-school" class="mb-1 block text-sm font-medium text-text">School</label>
                        <Select id="hge-up-school" v-model="list.school" :options="schoolOptions" required />
                    </div>
                    <TextInput v-if="list.school === OTHER" id="hge-up-name" v-model="list.schoolName" label="School name" required />
                    <TextInput id="hge-up-year" v-model="list.year" label="School year (for example 2025)" inputmode="numeric" required />
                    <div>
                        <label for="hge-up-file" class="mb-1 block text-sm font-medium text-text">List (PDF, JPG or PNG, up to 20 MB)</label>
                        <FileInput id="hge-up-file" accept=".pdf,.jpg,.jpeg,.png" @update:model-value="list.file = $event" />
                    </div>
                    <Alert v-if="list.message" :tone="list.tone">{{ list.message }}</Alert>
                    <Button type="submit" :loading="list.busy">
                        <Icon name="upload" size="sm" />
                        Upload list
                    </Button>
                </form>

                <form v-else class="space-y-4" @submit.prevent="submitTemplate(false)">
                    <div class="grid gap-3 sm:grid-cols-[1fr_auto] sm:items-end">
                        <div>
                            <label for="hge-tpl-school" class="mb-1 block text-sm font-medium text-text">Download the template for a school</label>
                            <Select id="hge-tpl-school" v-model="template.school" :options="[{ value: '', label: 'Select a school' }, ...schools]" />
                        </div>
                        <Button variant="secondary" :href="downloadUrl" :disabled="!downloadUrl" external>
                            <Icon name="download" size="sm" />
                            Download template
                        </Button>
                    </div>
                    <div>
                        <label for="hge-tpl-file" class="mb-1 block text-sm font-medium text-text">Filled-in template (.xlsx, up to 20 MB)</label>
                        <FileInput id="hge-tpl-file" accept=".xlsx" @update:model-value="template.file = $event" />
                        <p class="mt-1 text-xs text-text-muted">The school must already be in School Management. The school and year are read from the template.</p>
                    </div>
                    <Alert v-if="template.message" :tone="template.tone">{{ template.message }}</Alert>
                    <Button type="submit" :loading="template.busy">
                        <Icon name="upload" size="sm" />
                        Upload template
                    </Button>
                </form>
            </section>

            <section class="rounded-lg border border-border bg-surface p-4">
                <h2 class="mb-3 text-sm font-semibold text-text">AI extraction</h2>
                <template v-if="ai.gemini.configured">
                    <div class="mb-1 flex items-center justify-between text-sm">
                        <span class="text-text-muted">Gemini free usage today</span>
                        <Badge :tone="ai.gemini.tier.tone">{{ ai.gemini.tier.label }}</Badge>
                    </div>
                    <div class="mb-4 h-2 overflow-hidden rounded-full bg-surface-muted" role="img" :aria-label="`${ai.gemini.tier.available_percent}% available`">
                        <div class="h-full rounded-full" :class="{ 'bg-success': ai.gemini.tier.tone === 'success', 'bg-warning': ai.gemini.tier.tone === 'warning', 'bg-danger': ai.gemini.tier.tone === 'danger' }" :style="{ width: `${ai.gemini.tier.available_percent}%` }" />
                    </div>
                </template>
                <ul class="space-y-2 text-sm">
                    <li v-for="slot in ai.slots" :key="slot.slot" class="flex flex-wrap items-center justify-between gap-1">
                        <span class="text-text">Key {{ slot.slot }} · {{ slot.provider === 'claude' ? 'Claude' : 'Gemini' }}</span>
                        <span v-if="slot.configured" class="flex items-center gap-2">
                            <span class="font-mono text-xs text-text-muted">{{ slot.masked }}</span>
                            <Badge :tone="expiryTone(slot)">{{ expiryText(slot) }}</Badge>
                        </span>
                        <span v-else class="text-text-muted">Not set</span>
                    </li>
                </ul>
                <p class="mt-3 text-xs text-text-muted">Keys are set on the server. An expired key is skipped.</p>
            </section>
        </div>

        <h2 class="mb-2 mt-6 text-sm font-semibold text-text">Recent uploads</h2>
        <Table :empty="uploads.length === 0">
            <template #empty>
                <EmptyState icon="upload" title="No uploads yet" description="Upload the first list above." />
            </template>
            <thead>
                <tr>
                    <th scope="col">School</th>
                    <th scope="col">Year</th>
                    <th scope="col">File</th>
                    <th scope="col">Status</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="upload in uploads" :key="upload.id">
                    <td class="font-medium">{{ upload.school }}</td>
                    <td>{{ upload.school_year }}</td>
                    <td class="max-w-xs truncate" :title="upload.original_filename">{{ upload.original_filename }}</td>
                    <td>
                        <div v-if="upload.progress?.state === 'running'" class="w-48">
                            <div class="mb-1 text-xs text-text-muted">{{ upload.progress.label }}</div>
                            <div class="h-2 overflow-hidden rounded-full bg-surface-muted" role="progressbar" :aria-valuenow="upload.progress.percent" aria-valuemin="0" aria-valuemax="100">
                                <div class="h-full rounded-full bg-primary transition-all" :style="{ width: `${upload.progress.percent}%` }" />
                            </div>
                        </div>
                        <template v-else>
                            <Badge :tone="statusTone[upload.upload_status] ?? 'neutral'">{{ upload.upload_status }}</Badge>
                            <span v-if="upload.total_pages" class="ml-2 text-xs text-text-muted">pages {{ upload.extracted_through_page }}/{{ upload.total_pages }}</span>
                            <p v-if="upload.progress?.message" class="mt-1 max-w-sm text-xs" :class="upload.progress.state === 'error' ? 'text-danger' : 'text-text-muted'">{{ upload.progress.message }}</p>
                        </template>
                    </td>
                    <td class="whitespace-nowrap text-right">
                        <div v-if="upload.progress?.state !== 'running'" class="flex flex-wrap items-center justify-end gap-1">
                            <Button v-if="['extracted', 'draft'].includes(upload.upload_status) && !upload.can_continue" size="sm" :href="`/hge/review/${upload.id}`">Review records</Button>
                            <Button variant="ghost" size="sm" :href="`/hge/uploads/${upload.id}`">Details</Button>
                            <Button v-if="upload.can_continue && ai.usable" size="sm" @click="extract(upload, true)">Continue reading</Button>
                            <Button v-else-if="upload.can_extract && ai.usable" size="sm" @click="extract(upload, false)">Start reading</Button>
                            <template v-if="offersFallback(upload)">
                                <Button v-if="!upload.is_image" variant="secondary" size="sm" title="Read the text already inside the PDF (fast; scans have none)" @click="readWithout(upload, 'text')">Read text</Button>
                                <Button variant="secondary" size="sm" title="Slow and less accurate; for scans AI could not read" @click="readWithout(upload, 'ocr')">Read with OCR</Button>
                            </template>
                        </div>
                    </td>
                </tr>
            </tbody>
        </Table>
        <p class="mt-3 text-xs text-text-muted">Reading runs in the background; you can leave this page. Reviewing and saving the staged records comes next.</p>

        <Modal :open="duplicate !== null" title="A list for this school and year exists" tone="primary" icon="documentText" @close="duplicate = null">
            <p class="text-sm text-text">
                There is already a list for this school and school year<template v-if="duplicate?.existing"> ({{ duplicate.existing.original_filename }}, uploaded {{ duplicate.existing.uploaded_at }})</template>.
                Upload this one as an additional list? It is kept next to the first, never over it.
            </p>
            <template #footer>
                <Button variant="secondary" @click="duplicate = null">Cancel</Button>
                <Button @click="confirmDuplicate">Upload as another list</Button>
            </template>
        </Modal>
    </StaffLayout>
</template>
