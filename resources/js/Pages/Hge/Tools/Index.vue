<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Badge from '@/Components/UI/Badge.vue';
import Icon from '@/Components/UI/Icon.vue';
import Alert from '@/Components/Feedback/Alert.vue';
import FileInput from '@/Components/Forms/FileInput.vue';
import { confirm, toast } from '@/Composables/useDialog';
import { formatDate, formatSize } from '@/Utils/format.js';
import { errorMessage, request, requestJson } from '@/Utils/http.js';

const props = defineProps({
    pending: { type: Number, default: 0 },
    backups: { type: Array, default: () => [] },
    limits: { type: Object, required: true },
});

// ------------------------------------------------- bulk filing: upload, preview, confirm
const file = ref(null);
const fileKey = ref(0);
const busy = ref(false);
const preview = ref(null);
const outcome = ref(null);
const problem = ref('');

const runPreview = async () => {
    if (!file.value) {
        return (problem.value = 'Choose an .xls, .xlsx or .csv file first.');
    }

    const body = new FormData();
    body.append('file', file.value);
    busy.value = true;
    problem.value = '';
    outcome.value = null;
    const result = await request('POST', '/hge/tools/bulk/preview', body);
    busy.value = false;

    result.ok ? (preview.value = result.data) : (problem.value = errorMessage(result));
};

const cancelPreview = () => {
    preview.value = null;
    file.value = null;
    fileKey.value++;
};

const apply = async () => {
    const { counts } = preview.value;
    const confirmed = await confirm({
        title: 'File these applications?',
        text: `${counts.to_file} application(s) will be filed or approved on the dates in the file${counts.review ? `, and ${counts.review} uncertain applicant(s) saved for review` : ''}. Nothing else changes.`,
        confirmText: 'Confirm and file',
    });

    if (!confirmed) {
        return;
    }

    busy.value = true;
    const result = await requestJson('POST', '/hge/tools/bulk/apply', { token: preview.value.token });
    busy.value = false;

    if (!result.ok) {
        return (problem.value = errorMessage(result));
    }

    outcome.value = result.data;
    cancelPreview();
    await loadReview();
    result.data.review_added + result.data.review_updated > 0 && goToReview();
};

const goToReview = () => document.getElementById('hge-needs-review')?.scrollIntoView({ behavior: 'smooth' });

const cards = computed(() => {
    const c = preview.value.counts;

    return [
        { label: 'Will be filed or approved', value: c.to_file, tone: 'success' },
        { label: 'Already approved', value: c.already_approved, tone: 'neutral' },
        { label: 'Need review', value: c.review, tone: c.review ? 'warning' : 'neutral' },
        { label: 'Not a Latin Honor graduate here', value: c.not_found, tone: 'neutral' },
        { label: 'Rows not read', value: c.invalid, tone: c.invalid ? 'danger' : 'neutral' },
    ];
});

// ---------------------------------------------------------------------- needs review
const review = reactive({ total: props.pending, items: [], loaded: false });

const loadReview = async () => {
    const result = await request('GET', '/hge/tools/bulk/review');

    if (result.ok) {
        Object.assign(review, { total: result.data.total, items: result.data.items, loaded: true });
    }
};

onMounted(loadReview);

const resolve = async (item, action, graduate = null) => {
    if (action === 'dismiss' && !(await confirm({ title: 'Dismiss this applicant?', text: 'Nothing is filed, and the applicant is not raised again by a later upload.', confirmText: 'Dismiss' }))) {
        return;
    }

    const result = await requestJson('POST', `/hge/tools/bulk/review/${item.id}`, { action, graduate_id: graduate?.id });

    if (!result.ok) {
        return toast.error(errorMessage(result));
    }

    toast.success(result.data.message);
    await loadReview();
};

const reasonTone = { loose: 'info', ambiguous: 'warning', claimed: 'danger' };

// ------------------------------------------------------------------------- backups
const makeBackup = () => router.post('/hge/tools/backups', {}, { preserveScroll: true });

const removeBackup = async (backup) => {
    const confirmed = await confirm({ title: `Delete ${backup.name}?`, text: 'This backup file is removed for good.', confirmText: 'Delete', tone: 'danger' });

    confirmed && router.delete(`/hge/tools/backups/${backup.name}`, { preserveScroll: true });
};
</script>

<template>
    <Head title="Admin Tools" />

    <StaffLayout>
        <PageHeader
            title="Admin Tools"
            description="File many HGE applications at once from a spreadsheet, and keep backups of the HGE data."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'HGE Latin Honor' }, { label: 'Admin Tools' }]"
        />

        <!-- Bulk update -->
        <section class="mb-6 rounded-lg border border-border bg-surface p-4">
            <div class="mb-1 flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-base font-semibold text-text">Bulk update of HGE applications</h2>
                <Button v-if="review.total" variant="outline" size="sm" @click="goToReview">Go to needs review ({{ review.total }})</Button>
            </div>
            <p class="mb-4 text-sm text-text-muted">
                Upload a spreadsheet of applicants (<strong>CoEIssueDate</strong>, <strong>LName</strong>, <strong>FName</strong>, <strong>MI</strong>, <strong>MName</strong>, <strong>ExtName</strong>). You see a preview first and nothing is filed until you confirm.
                The date in the file is the date applied and approved. Up to {{ limits.rows.toLocaleString() }} rows and {{ limits.megabytes }} MB; .xls, .xlsx or .csv.
            </p>

            <Alert v-if="outcome" tone="success" class="mb-4">
                {{ outcome.message }}
                <template v-if="outcome.review_added || outcome.review_updated">{{ outcome.review_added + outcome.review_updated }} uncertain applicant(s) saved for review below.</template>
                <template v-if="outcome.invalid_date">{{ outcome.invalid_date }} row(s) left out because the date is before the applicant graduated.</template>
                <template v-if="outcome.skipped">{{ outcome.skipped }} skipped (the record was removed meanwhile).</template>
            </Alert>
            <Alert v-if="problem" tone="danger" class="mb-4">{{ problem }}</Alert>

            <div v-if="!preview" class="space-y-3">
                <FileInput :key="fileKey" id="hge-bulk-file" accept=".xls,.xlsx,.csv" @update:model-value="file = $event" />
                <div class="flex flex-wrap gap-2">
                    <Button :loading="busy" @click="runPreview"><Icon name="search" size="sm" />Preview</Button>
                    <Button variant="secondary" href="/hge/tools/bulk/template" external><Icon name="download" size="sm" />Download template</Button>
                </div>
            </div>

            <div v-else class="space-y-4">
                <p class="text-sm text-text-muted">
                    <strong>{{ preview.filename }}</strong>: {{ preview.rows_read.toLocaleString() }} row(s) read, {{ preview.counts.people.toLocaleString() }} different people<template v-if="preview.duplicate_rows">, {{ preview.duplicate_rows }} repeated row(s) merged (earliest date kept)</template><template v-if="preview.counts.handled">, {{ preview.counts.handled }} uncertain applicant(s) already handled earlier</template>.
                </p>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                    <div v-for="card in cards" :key="card.label" class="rounded-lg border border-border p-3">
                        <div class="text-2xl font-semibold tabular-nums text-text">{{ card.value.toLocaleString() }}</div>
                        <Badge :tone="card.tone" class="mt-1">{{ card.label }}</Badge>
                    </div>
                </div>

                <div v-if="preview.invalid.length" class="overflow-hidden rounded-lg border border-border">
                    <div class="bg-danger-bg px-3 py-2 text-sm font-medium text-danger">Rows that could not be used: fix them in the file and upload again</div>
                    <ul class="max-h-56 divide-y divide-border overflow-y-auto text-sm">
                        <li v-for="row in preview.invalid" :key="row.row" class="px-3 py-1.5"><span class="tabular-nums text-text-muted">Row {{ row.row }}</span> · {{ row.name || '—' }} · {{ row.message }}</li>
                    </ul>
                    <div v-if="preview.counts.invalid > preview.invalid.length" class="border-t border-border px-3 py-1.5 text-xs text-text-muted">The first {{ preview.invalid.length }} are shown; the review file has all of them.</div>
                </div>

                <div class="flex flex-wrap gap-2">
                    <Button variant="success" :loading="busy" :disabled="!preview.counts.to_file && !preview.counts.review" @click="apply"><Icon name="check" size="sm" />Confirm and file</Button>
                    <Button v-if="preview.counts.review || preview.counts.invalid" variant="outline" :href="`/hge/tools/bulk/report?token=${preview.token}`" external><Icon name="download" size="sm" />Download review file</Button>
                    <Button variant="secondary" @click="cancelPreview">Cancel</Button>
                </div>
            </div>
        </section>

        <!-- Needs review -->
        <section id="hge-needs-review" class="mb-6 rounded-lg border border-border bg-surface p-4">
            <h2 class="mb-1 text-base font-semibold text-text">Needs review <Badge :tone="review.total ? 'warning' : 'success'" class="ml-1">{{ review.total }}</Badge></h2>
            <p class="mb-4 text-sm text-text-muted">Applicants from a bulk update that were <strong>not</strong> filed because the match is not certain. File the application against the right saved record, or dismiss the applicant.</p>

            <p v-if="review.loaded && !review.items.length" class="text-sm text-text-muted">Nothing is waiting.</p>

            <div v-for="item in review.items" :key="item.id" class="mb-3 rounded-lg border border-border p-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <span class="font-medium text-text">{{ item.name }}</span>
                        <span class="ml-2 text-sm text-text-muted">applied {{ formatDate(item.date) }} · {{ item.source_filename }} row {{ item.file_row }}</span>
                    </div>
                    <Badge :tone="reasonTone[item.reason] ?? 'neutral'" :title="item.reason_hint">{{ item.reason_label }}</Badge>
                </div>
                <p class="mt-1 text-xs text-text-muted">{{ item.reason_hint }}</p>

                <ul class="mt-2 space-y-1">
                    <li v-for="candidate in item.candidates" :key="candidate.id" class="flex flex-wrap items-center justify-between gap-2 rounded bg-surface-muted px-2 py-1.5 text-sm">
                        <span>
                            <strong>{{ candidate.name }}</strong> · {{ candidate.school || '—' }} · {{ candidate.course || '—' }} · {{ candidate.honor }} · {{ candidate.year }}
                            <Badge v-if="candidate.applied_on" :tone="candidate.approved ? 'success' : 'warning'" class="ml-1">{{ candidate.approved ? 'Approved' : `Filed ${formatDate(candidate.applied_on)}` }}</Badge>
                        </span>
                        <span>
                            <Button v-if="!candidate.applied_on" size="sm" variant="success" @click="resolve(item, 'file', candidate)">File application</Button>
                            <Button v-else-if="!candidate.approved" size="sm" variant="success" @click="resolve(item, 'approve', candidate)">Approve this record</Button>
                        </span>
                    </li>
                    <li v-if="!item.candidates.length" class="text-sm text-text-muted">The possible records were removed since. Dismiss this applicant.</li>
                </ul>

                <div class="mt-2 text-right"><Button size="sm" variant="ghost" @click="resolve(item, 'dismiss')">Dismiss: none of these</Button></div>
            </div>
        </section>

        <!-- Backups -->
        <section class="rounded-lg border border-border bg-surface p-4">
            <div class="mb-1 flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-base font-semibold text-text">Backups of the HGE data</h2>
                <Button @click="makeBackup"><Icon name="archive" size="sm" />Create backup</Button>
            </div>
            <p class="mb-4 text-sm text-text-muted">A zip with one CSV for each HGE table (schools, uploads, graduates, applications and the rest). It holds personal data, so it is kept on the server and downloaded only from here, never emailed. A backup of the whole database stays with the server's own routine.</p>

            <p v-if="!backups.length" class="text-sm text-text-muted">No backups yet.</p>
            <ul v-else class="divide-y divide-border text-sm">
                <li v-for="backup in backups" :key="backup.name" class="flex flex-wrap items-center justify-between gap-2 py-2">
                    <span><span class="font-medium text-text">{{ backup.name }}</span> <span class="text-text-muted">· {{ formatSize(backup.size) }} · {{ backup.modified }}</span></span>
                    <span class="flex gap-1">
                        <Button size="sm" variant="secondary" :href="`/hge/tools/backups/${backup.name}`" external><Icon name="download" size="sm" />Download</Button>
                        <Button size="sm" variant="ghost" @click="removeBackup(backup)"><Icon name="trash" size="sm" />Delete</Button>
                    </span>
                </li>
            </ul>
        </section>
    </StaffLayout>
</template>
