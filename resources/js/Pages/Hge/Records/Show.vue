<script setup>
import { computed, onMounted, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Badge from '@/Components/UI/Badge.vue';
import Icon from '@/Components/UI/Icon.vue';
import Alert from '@/Components/Feedback/Alert.vue';
import Modal from '@/Components/Feedback/Modal.vue';
import Select from '@/Components/Forms/Select.vue';
import { confirm, toast } from '@/Composables/useDialog';
import { useExtractionPoller } from '@/Composables/useExtractionPoller.js';
import { formatDate, formatSize } from '@/Utils/format.js';
import { errorMessage, request } from '@/Utils/http.js';

const props = defineProps({
    upload: { type: Object, required: true },
    isAdmin: { type: Boolean, default: false },
    canRemove: { type: Boolean, default: false },
    canReextract: { type: Boolean, default: false },
    hasAi: { type: Boolean, default: false },
    campuses: { type: Array, default: () => [] },
    targets: { type: Array, default: () => [] },
});

// The upload as the live progress poll last described it.
const live = ref({ ...props.upload });
const progress = ref(null);
const { poll } = useExtractionPoller();

const follow = () =>
    poll(props.upload.id, (data) => {
        Object.assign(live.value, data);
        progress.value = data.state && data.state !== 'idle' ? { state: data.state, percent: data.percent, label: data.label, message: data.message } : null;

        // A finished reading changes what the page offers (review, counts), so refresh it once.
        data.state === 'done' && router.reload({ only: ['upload', 'canReextract', 'canRemove'], onSuccess: () => (live.value = { ...props.upload }) });
    });

onMounted(() => props.isAdmin && live.value.upload_status !== 'reviewed' && follow());

const running = computed(() => progress.value?.state === 'running');

const banner = computed(
    () =>
        ({
            pending: 'This list has been uploaded and is ready to be read.',
            extracted: 'This list has been read and is ready for review.',
            draft: 'A review of this list is saved as a draft. Resume it when you are ready to finish.',
            reviewed: 'This list has been reviewed and its records are saved.',
            failed: 'The list could not be read reliably. Add the records by hand in the review.',
        })[live.value.upload_status] ?? 'This list has been uploaded.',
);

const statusTone = { reviewed: 'success', failed: 'danger', extracted: 'warning', draft: 'warning', pending: 'neutral' };

const start = async ({ mode = 'ai', resume = false, reextract = false } = {}) => {
    const body = new FormData();
    mode !== 'ai' && body.append('mode', mode);
    resume && body.append('continue', '1');
    reextract && body.append('reextract', '1');

    const result = await request('POST', `/hge/uploads/${props.upload.id}/extract`, body);

    if (!result.ok) {
        return toast.error(errorMessage(result));
    }

    progress.value = { state: 'running', percent: 1, label: 'Waiting for a worker…', message: null };
    follow();
};

const warnOcr = 'OCR is the slowest and least accurate way to read a list; use it when AI could not. It can take several minutes.';

const readWith = async (mode) => {
    const staged = ['draft', 'extracted'].includes(live.value.upload_status);
    const confirmed = await confirm({
        title: mode === 'ocr' ? 'Read this list with OCR?' : 'Read the text of this PDF?',
        text: [mode === 'ocr' ? warnOcr : 'This uses the text already inside the PDF. A scanned PDF has none.', staged ? 'It replaces the records already staged for this list.' : ''].filter(Boolean).join(' '),
        confirmText: mode === 'ocr' ? 'Read with OCR' : 'Read text',
    });

    confirmed && start({ mode });
};

// A saved list is read again only on purpose; the confirmation says what stays and what is replaced.
const reextractText = computed(
    () =>
        `${props.upload.saved_count} saved record(s) are kept for now. ${props.upload.applied_count} with a filed application stay exactly as they are and cannot be changed; new rows with their names are left out. ` +
        'The others are replaced by the new reading when you save the review, and any it does not reproduce go to the recycle bin. Nothing changes until you save.',
);

const reextract = async (mode) => {
    const confirmed = await confirm({
        title: 'Read this saved list again?',
        text: `${reextractText.value}${mode === 'ocr' ? ` ${warnOcr}` : ''}`,
        confirmText: 'Read again',
    });

    confirmed && start({ mode, reextract: true });
};

const rereadTemplate = async () => {
    const confirmed = await confirm({ title: 'Read the template again?', text: reextractText.value, confirmText: 'Read again' });

    if (!confirmed) {
        return;
    }

    const result = await request('POST', `/hge/uploads/${props.upload.id}/reread`);

    result.ok ? router.visit(`/hge/review/${props.upload.id}`) : toast.error(errorMessage(result));
};

const remove = async () => {
    const confirmed = await confirm({
        title: `Remove ${props.upload.original_filename}?`,
        text: 'The upload and its file move to the recycle bin and can be restored from there.',
        confirmText: 'Remove',
        tone: 'danger',
    });

    confirmed && router.delete(`/hge/uploads/${props.upload.id}`);
};

// Moving a list filed under the wrong campus, or the wrong school.
const moving = ref(null);
const targetId = ref('');
const targetOptions = computed(() => (moving.value === 'campus' ? props.campuses.map((campus) => ({ value: campus.id, label: campus.campus || '(no campus)' })) : props.targets.map((target) => ({ value: target.id, label: target.display }))));
const chosenTarget = computed(() => props.targets.find((target) => target.id === Number(targetId.value)));

const openMove = (kind) => {
    moving.value = kind;
    targetId.value = '';
};

const move = () =>
    router.post(`/hge/uploads/${props.upload.id}/${moving.value === 'campus' ? 'campus' : 'transfer'}`, { school_id: targetId.value }, { preserveScroll: true, onSuccess: () => (moving.value = null) });

const canReview = computed(() => props.isAdmin && ['extracted', 'draft', 'reviewed'].includes(live.value.upload_status) && !live.value.can_continue);
</script>

<template>
    <Head :title="upload.original_filename" />

    <StaffLayout>
        <PageHeader
            :title="upload.original_filename"
            :description="`${upload.school} · school year ${upload.school_year}`"
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'HGE Latin Honor' }, { label: 'School Records', href: '/hge/school-records' }, { label: 'Upload details' }]"
        >
            <template #actions>
                <Button variant="outline" :href="upload.file_url" external>
                    <Icon name="eye" size="sm" />
                    {{ upload.is_template ? 'Download template' : `View ${upload.is_image ? 'image' : 'PDF'}` }}
                </Button>
                <Button v-if="canReview" :href="`/hge/review/${upload.id}`">
                    <Icon name="pencil" size="sm" />
                    {{ live.upload_status === 'reviewed' ? 'Edit records' : 'Review records' }}
                </Button>
            </template>
        </PageHeader>

        <Alert :tone="live.upload_status === 'reviewed' ? 'success' : live.upload_status === 'failed' ? 'warning' : 'info'" class="mb-4">{{ banner }}</Alert>

        <div class="grid gap-4 lg:grid-cols-3">
            <section class="rounded-lg border border-border bg-surface p-4 lg:col-span-2">
                <h2 class="mb-3 text-sm font-semibold text-text">Details</h2>
                <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                    <div><dt class="text-text-muted">School</dt><dd class="font-medium text-text">{{ upload.school }}</dd></div>
                    <div><dt class="text-text-muted">School year</dt><dd class="font-medium text-text">{{ upload.school_year }} (upload #{{ upload.upload_number }})</dd></div>
                    <div><dt class="text-text-muted">File</dt><dd class="font-medium text-text">{{ upload.original_filename }} · {{ upload.file_format }} · {{ formatSize(upload.file_size) }}</dd></div>
                    <div><dt class="text-text-muted">Uploaded</dt><dd class="font-medium text-text">{{ formatDate(upload.uploaded_at) }}<template v-if="upload.uploaded_by"> by {{ upload.uploaded_by }}</template></dd></div>
                    <div>
                        <dt class="text-text-muted">Status</dt>
                        <dd><Badge :tone="statusTone[live.upload_status] ?? 'neutral'">{{ live.upload_status }}</Badge></dd>
                    </div>
                    <div v-if="upload.total_pages"><dt class="text-text-muted">Pages read</dt><dd class="font-medium text-text">{{ live.extracted_through_page }} of {{ upload.total_pages }}</dd></div>
                </dl>
            </section>

            <section class="rounded-lg border border-border bg-surface p-4">
                <h2 class="mb-3 text-sm font-semibold text-text">Records</h2>
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between"><dt class="text-text-muted">Saved</dt><dd class="font-medium tabular-nums text-text">{{ upload.saved_count }}</dd></div>
                    <div class="flex justify-between"><dt class="text-text-muted">With a filed application</dt><dd class="font-medium tabular-nums text-text">{{ upload.applied_count }}</dd></div>
                    <div class="flex justify-between"><dt class="text-text-muted">Staged for review</dt><dd class="font-medium tabular-nums text-text">{{ upload.staged_count }}</dd></div>
                </dl>
            </section>
        </div>

        <section v-if="isAdmin" class="mt-4 rounded-lg border border-border bg-surface p-4">
            <h2 class="mb-3 text-sm font-semibold text-text">Actions</h2>

            <div v-if="running" class="mb-3 max-w-md">
                <div class="mb-1 text-sm text-text-muted">{{ progress.label }}</div>
                <div class="h-2 overflow-hidden rounded-full bg-surface-muted" role="progressbar" :aria-valuenow="progress.percent" aria-valuemin="0" aria-valuemax="100">
                    <div class="h-full rounded-full bg-primary transition-all" :style="{ width: `${progress.percent}%` }" />
                </div>
            </div>
            <Alert v-else-if="progress?.state === 'error'" tone="danger" class="mb-3">{{ progress.message }}</Alert>
            <Alert v-else-if="progress?.state === 'done'" tone="success" class="mb-3">{{ progress.message }}</Alert>

            <div v-if="!running" class="flex flex-wrap gap-2">
                <template v-if="live.upload_status !== 'reviewed' && !upload.is_template">
                    <Button v-if="live.can_continue && hasAi" @click="start({ resume: true })">Continue reading</Button>
                    <Button v-else-if="live.can_extract && hasAi" @click="start()">Start reading with AI</Button>
                    <template v-if="live.can_fallback">
                        <Button v-if="!upload.is_image" variant="secondary" @click="readWith('text')">Read text</Button>
                        <Button variant="secondary" @click="readWith('ocr')">Read with OCR</Button>
                    </template>
                </template>

                <template v-if="canReextract">
                    <Button v-if="upload.is_template" variant="secondary" @click="rereadTemplate">Read the template again</Button>
                    <template v-else>
                        <Button v-if="hasAi" variant="secondary" @click="reextract('ai')">Read again with AI</Button>
                        <Button v-if="!upload.is_image" variant="secondary" @click="reextract('text')">Read again from text</Button>
                        <Button variant="secondary" @click="reextract('ocr')">Read again with OCR</Button>
                    </template>
                </template>

                <Button v-if="campuses.length" variant="secondary" @click="openMove('campus')">Change campus</Button>
                <Button v-if="targets.length" variant="secondary" @click="openMove('school')">Move to another school</Button>
                <Button v-if="canRemove" variant="danger" @click="remove">
                    <Icon name="trash" size="sm" />
                    Remove upload
                </Button>
            </div>
        </section>
        <Modal :open="moving !== null" :title="moving === 'campus' ? 'Change campus' : 'Move to another school'" icon="building" @close="moving = null">
            <form id="hge-move-form" class="space-y-3" @submit.prevent="move">
                <p class="text-sm text-text">
                    {{ moving === 'campus' ? 'Moves this list, its saved records and its file to another campus of the same school.' : 'Moves this list, its saved records and its file to a different school. Use it for a list filed under the wrong school.' }}
                    Applications and record data are not changed.
                </p>
                <div>
                    <label for="hge-move-target" class="mb-1 block text-sm font-medium text-text">{{ moving === 'campus' ? 'New campus' : 'New school' }}</label>
                    <Select id="hge-move-target" v-model="targetId" :options="targetOptions" placeholder="Choose one" required />
                </div>
                <Alert v-if="moving === 'school' && chosenTarget?.same_year_uploads" tone="warning">
                    That school already has {{ chosenTarget.same_year_uploads }} list(s) for school year {{ upload.school_year }}. This one becomes upload #{{ chosenTarget.next_number }} and shows as a possible duplicate.
                </Alert>
            </form>
            <template #footer>
                <Button variant="secondary" @click="moving = null">Cancel</Button>
                <Button type="submit" form="hge-move-form" :disabled="!targetId">Move</Button>
            </template>
        </Modal>
    </StaffLayout>
</template>
