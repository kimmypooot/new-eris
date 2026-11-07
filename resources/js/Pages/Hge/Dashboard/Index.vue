<script setup>
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Card from '@/Components/UI/Card.vue';
import Button from '@/Components/UI/Button.vue';
import Icon from '@/Components/UI/Icon.vue';
import Table from '@/Components/UI/Table.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Select from '@/Components/Forms/Select.vue';
import Alert from '@/Components/Feedback/Alert.vue';
import { request, errorMessage } from '@/Utils/http.js';

const props = defineProps({
    years: { type: Array, default: () => [] },
    graduationYears: { type: Array, default: () => [] },
    totals: { type: Object, required: true },
    year: { type: Object, required: true },
    uploads: { type: Array, default: () => [] },
    ranges: { type: Array, default: () => [] },
});

const data = ref(props.year);
const loading = ref(false);
const problem = ref('');

const choose = async (year) => {
    if (year === data.value.year || loading.value) {
        return;
    }

    loading.value = true;
    problem.value = '';
    const result = await request('GET', `/hge/dashboard/year?year=${year}`);
    loading.value = false;

    if (result.ok) {
        data.value = result.data;
        schoolsExpanded.value = false;
    } else {
        problem.value = errorMessage(result);
    }
};

const number = (value) => Number(value ?? 0).toLocaleString('en-PH');
const percent = (value) => `${Number(value ?? 0).toFixed(1)}%`;

const split = (total, other) => `${number(total - other)} from ${data.value.year} graduates, ${number(other)} from other years submitted this ${data.value.year}`;

// ------------------------------------------------- the ring: on record, with received split into processing and approved
const INNER = 34;
const OUTER = 52;
const innerLength = 2 * Math.PI * INNER;
const outerLength = 2 * Math.PI * OUTER;

const ring = computed(() => {
    const d = data.value;
    const base = Math.max(d.on_record, d.applied);
    const share = (value) => (base > 0 ? value / base : 0);
    const processing = outerLength * share(d.processing);
    const approved = outerLength * share(d.approved);

    return {
        applied: `${innerLength * share(d.applied)} ${innerLength}`,
        processing: `${processing} ${outerLength - processing}`,
        approved: `${approved} ${outerLength - approved}`,
        approvedOffset: -processing,
    };
});

const tierTotal = computed(() => Object.values(data.value.tiers).reduce((sum, count) => sum + count, 0));
const tierShare = (count) => (tierTotal.value > 0 ? (count / tierTotal.value) * 100 : 0);

// ------------------------------------------------- the trend: twelve months, three lines
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const W = 560;
const H = 220;
const PAD = { left: 36, right: 12, top: 12, bottom: 26 };

const series = computed(() => [
    { key: 'on_record', label: 'Graduated with Latin honors (on record)', color: 'var(--color-primary)' },
    { key: 'processing', label: 'Processing', color: 'var(--color-chart-2)' },
    { key: 'approved', label: 'Approved', color: 'var(--color-success)' },
]);

const top = computed(() => {
    const highest = Math.max(1, ...data.value.trend.months.flatMap((m) => [m.on_record, m.processing, m.approved]));
    // A top that is a multiple of 4, so the four gridlines carry whole numbers.
    return Math.ceil(highest / 4) * 4;
});

const x = (index) => PAD.left + (index * (W - PAD.left - PAD.right)) / 11;
const y = (value) => PAD.top + (1 - value / top.value) * (H - PAD.top - PAD.bottom);
const points = (key) => data.value.trend.months.map((m, i) => `${x(i)},${y(m[key])}`).join(' ');
const gridlines = computed(() => [0, 1, 2, 3, 4].map((n) => ({ value: (top.value * n) / 4, y: y((top.value * n) / 4) })));

// ------------------------------------------------- the school summary
const schoolsExpanded = ref(false);
const shownSchools = computed(() => (schoolsExpanded.value ? data.value.schools : data.value.schools.slice(0, 10)));

// ------------------------------------------------- the report download
const panelOpen = ref(false);
const mode = ref('year');
const pickedYear = ref(props.graduationYears[0] ?? '');
const pickedRange = ref('past3');
const rangeLabels = { past5: 'Past 5 years', past4: 'Past 4 years', past3: 'Past 3 years', past2: 'Past 2 years', all: 'All years' };
const rangeOptions = computed(() => [...props.ranges, 'all'].map((value) => ({ value, label: rangeLabels[value] ?? value })));
const downloadUrl = computed(() => {
    const query = new URLSearchParams({ mode: mode.value });
    query.set(mode.value === 'year' ? 'year' : 'range', mode.value === 'year' ? pickedYear.value : pickedRange.value);

    return `/hge/dashboard/report?${query}`;
});

const when = (value) => (value ? new Date(value).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }) : '');
</script>

<template>
    <Head title="HGE Dashboard" />

    <StaffLayout>
        <PageHeader
            title="HGE Dashboard"
            description="Latin Honor records and Honor Graduate Eligibility filings, one year at a time."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'HGE Latin Honor' }, { label: 'HGE Dashboard' }]"
        >
            <template v-if="graduationYears.length" #actions>
                <Button variant="secondary" @click="panelOpen = !panelOpen"><Icon name="download" size="sm" />Download report</Button>
            </template>
        </PageHeader>

        <Alert v-if="problem" tone="danger" class="mb-4">{{ problem }}</Alert>

        <div v-if="panelOpen" class="mb-4 rounded-lg border border-border bg-surface p-4">
            <p class="mb-3 text-sm font-semibold text-text">Filing report (Excel)</p>
            <div class="flex flex-wrap items-end gap-4">
                <label class="flex items-center gap-2 text-sm text-text">
                    <input v-model="mode" type="radio" value="year" /> Graduation year
                </label>
                <div class="w-36"><Select v-model="pickedYear" :disabled="mode !== 'year'" aria-label="Graduation year" :options="graduationYears.map((y) => ({ value: y, label: String(y) }))" /></div>
                <label class="flex items-center gap-2 text-sm text-text">
                    <input v-model="mode" type="radio" value="range" /> Range of years
                </label>
                <div class="w-44"><Select v-model="pickedRange" :disabled="mode !== 'range'" aria-label="Range of years" :options="rangeOptions" /></div>
                <Button :href="downloadUrl" external><Icon name="download" size="sm" />Download</Button>
            </div>
            <p class="mt-2 text-xs text-text-muted">Counts the graduates of the chosen graduation years against the applications they filed, school by school.</p>
        </div>

        <EmptyState v-if="years.length === 0" icon="chartBar" title="No records yet" description="Upload a school list and the figures will appear here." />

        <template v-else>
            <div class="mb-6 flex flex-wrap gap-2" role="group" aria-label="School year">
                <button
                    v-for="y in years"
                    :key="y"
                    type="button"
                    class="rounded-md border px-3 py-1.5 text-sm font-medium transition-colors"
                    :class="y === data.year ? 'border-primary bg-primary text-white' : 'border-border bg-surface text-text hover:bg-surface-muted'"
                    :aria-pressed="y === data.year"
                    @click="choose(y)"
                >
                    {{ y }}
                </button>
            </div>

            <div :class="{ 'opacity-60 transition-opacity': loading }">
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                    <div class="rounded-lg border border-border bg-surface p-4">
                        <p class="text-xs text-text-muted">Record for the year selected</p>
                        <p class="mt-2 text-2xl font-semibold text-text">{{ number(data.on_record) }}</p>
                    </div>
                    <div class="rounded-lg border border-border bg-surface p-4">
                        <p class="text-xs text-text-muted">HGE applications received</p>
                        <p class="mt-2 text-2xl font-semibold text-text" :title="split(data.applied, data.other_applied)">{{ number(data.applied) }}</p>
                    </div>
                    <div class="rounded-lg border border-border bg-surface p-4">
                        <p class="text-xs text-text-muted">Approved HGE</p>
                        <p class="mt-2 text-2xl font-semibold text-text" :title="split(data.approved, data.other_approved)">{{ number(data.approved) }}</p>
                    </div>
                    <div class="rounded-lg border border-border bg-surface p-4">
                        <p class="text-xs text-text-muted">Schools with records</p>
                        <p class="mt-2 text-2xl font-semibold text-text">{{ number(totals.schools_with_records) }} <span class="text-lg text-text-muted">/ {{ number(totals.active_schools) }}</span></p>
                    </div>
                    <div class="rounded-lg border border-border bg-surface p-4">
                        <p class="text-xs text-text-muted">Total graduates with Latin honor on record</p>
                        <p class="mt-2 text-2xl font-semibold text-text">{{ number(totals.total_graduates) }}</p>
                    </div>
                </div>

                <div class="mt-6 grid gap-4 lg:grid-cols-2">
                    <Card title="Application filing overview" icon="chartBar">
                        <div class="flex flex-wrap items-center gap-6">
                            <svg viewBox="0 0 120 120" class="h-40 w-40 shrink-0 -rotate-90" role="img" :aria-label="`${percent(data.filing_rate)} of the records on file for ${data.year} have an application received`">
                                <circle cx="60" cy="60" :r="INNER" fill="none" stroke="var(--color-border)" stroke-width="12" />
                                <circle cx="60" cy="60" :r="INNER" fill="none" stroke="var(--color-primary)" stroke-width="12" :stroke-dasharray="ring.applied" />
                                <circle cx="60" cy="60" :r="OUTER" fill="none" stroke="var(--color-chart-2)" stroke-width="8" :stroke-dasharray="ring.processing" />
                                <circle cx="60" cy="60" :r="OUTER" fill="none" stroke="var(--color-success)" stroke-width="8" :stroke-dasharray="ring.approved" :stroke-dashoffset="ring.approvedOffset" />
                                <text x="60" y="60" text-anchor="middle" dominant-baseline="central" transform="rotate(90 60 60)" class="fill-text text-[15px] font-semibold">{{ percent(data.filing_rate) }}</text>
                            </svg>
                            <dl class="min-w-48 flex-1 space-y-2 text-sm">
                                <div class="flex justify-between gap-4"><dt class="text-text-muted">On record</dt><dd class="whitespace-nowrap font-medium text-text">{{ number(data.on_record) }}</dd></div>
                                <div class="flex justify-between gap-4" :title="split(data.applied, data.other_applied)"><dt class="flex items-center gap-2 text-text-muted"><span class="h-2.5 w-2.5 rounded-full bg-primary"></span>Application received</dt><dd class="whitespace-nowrap font-medium text-text">{{ number(data.applied) }} · {{ percent(data.filing_rate) }}</dd></div>
                                <div class="flex justify-between gap-4" :title="split(data.processing, data.other_processing)"><dt class="flex items-center gap-2 text-text-muted"><span class="h-2.5 w-2.5 rounded-full bg-chart-2"></span>Processing</dt><dd class="whitespace-nowrap font-medium text-text">{{ number(data.processing) }} · {{ percent(data.processing_rate) }}</dd></div>
                                <div class="flex justify-between gap-4" :title="split(data.approved, data.other_approved)"><dt class="flex items-center gap-2 text-text-muted"><span class="h-2.5 w-2.5 rounded-full bg-success"></span>Approved</dt><dd class="whitespace-nowrap font-medium text-text">{{ number(data.approved) }} · {{ percent(data.approved_rate) }}</dd></div>
                                <div class="flex justify-between gap-4 border-t border-border pt-2"><dt class="text-text-muted">Not yet applied</dt><dd class="whitespace-nowrap font-medium text-text">{{ number(data.not_yet_applied) }} · {{ percent(data.on_record > 0 ? (data.not_yet_applied / data.on_record) * 100 : 0) }}</dd></div>
                            </dl>
                        </div>

                        <div class="mt-6 space-y-3 border-t border-border pt-4">
                            <p class="text-xs font-semibold text-text-muted">Latin honor distribution · {{ data.year }} graduates</p>
                            <div v-for="(count, honor) in data.tiers" :key="honor">
                                <div class="mb-1 flex justify-between text-sm">
                                    <span class="text-text">{{ honor }}</span>
                                    <span class="text-text-muted">{{ number(count) }} · {{ percent(tierShare(count)) }}</span>
                                </div>
                                <div class="h-2 overflow-hidden rounded-full bg-surface-muted">
                                    <div class="h-full rounded-full bg-primary transition-all duration-700" :style="{ width: `${tierShare(count)}%` }"></div>
                                </div>
                            </div>
                        </div>
                    </Card>

                    <Card title="Trend" icon="activity" :description="`Month by month in ${data.year}.`">
                        <div class="mb-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-text-muted">
                            <span v-for="line in series" :key="line.key" class="flex items-center gap-1.5">
                                <span class="h-2 w-2 rounded-full" :style="{ background: line.color }"></span>{{ line.label }}
                            </span>
                        </div>
                        <svg :viewBox="`0 0 ${W} ${H}`" class="w-full" role="img" :aria-label="`Monthly graduates on record, processing and approved applications in ${data.year}`">
                            <g v-for="line in gridlines" :key="line.value">
                                <line :x1="PAD.left" :x2="W - PAD.right" :y1="line.y" :y2="line.y" stroke="var(--color-border)" stroke-width="1" />
                                <text :x="PAD.left - 6" :y="line.y" text-anchor="end" dominant-baseline="central" class="fill-text-muted text-[10px]">{{ line.value }}</text>
                            </g>
                            <text v-for="(label, i) in MONTHS" :key="label" :x="x(i)" :y="H - 8" text-anchor="middle" class="fill-text-muted text-[10px]">{{ label }}</text>
                            <polyline v-for="line in series" :key="line.key" :points="points(line.key)" fill="none" :stroke="line.color" stroke-width="2" stroke-linejoin="round" />
                            <g v-for="line in series" :key="`${line.key}-dots`">
                                <circle v-for="(m, i) in data.trend.months" :key="i" :cx="x(i)" :cy="y(m[line.key])" r="3" :fill="line.color">
                                    <title>{{ MONTHS[i] }} {{ data.year }} · {{ line.label }}: {{ m[line.key] }}</title>
                                </circle>
                            </g>
                        </svg>
                        <p v-if="data.trend.undated" class="mt-2 text-xs text-text-muted">{{ number(data.trend.undated) }} graduate{{ data.trend.undated === 1 ? '' : 's' }} of {{ data.year }} have no graduation date, so they are not on this chart.</p>
                    </Card>
                </div>

                <Card class="mt-6" title="School filing summary" icon="building" :description="`${data.schools.length} school${data.schools.length === 1 ? '' : 's'} with ${data.year} graduates, best filing rate first.`">
                    <Table :empty="data.schools.length === 0">
                        <template #empty>
                            <EmptyState icon="building" title="No records" description="No honor graduate records were found for this year." />
                        </template>
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>School</th>
                                <th>On record</th>
                                <th>Applied</th>
                                <th>Approved</th>
                                <th>Filing rate</th>
                                <th>Approval rate</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(school, index) in shownSchools" :key="school.school_id">
                                <td class="text-text-muted">{{ index + 1 }}</td>
                                <td><Link :href="`/hge/school-records?school_id=${school.school_id}`" class="text-primary hover:underline">{{ school.school_display }}</Link></td>
                                <td>{{ number(school.on_record) }}</td>
                                <td>{{ number(school.applied) }}</td>
                                <td>{{ number(school.approved) }}</td>
                                <td>{{ percent(school.filing_rate) }}</td>
                                <td>{{ percent(school.approval_rate) }}</td>
                            </tr>
                        </tbody>
                    </Table>
                    <div v-if="data.schools.length > 10" class="mt-3 text-center">
                        <Button variant="link" @click="schoolsExpanded = !schoolsExpanded">{{ schoolsExpanded ? 'Show less' : 'Show more' }}</Button>
                    </div>
                </Card>
            </div>

            <Card class="mt-6" title="Latest uploads" icon="upload" description="Lists still waiting for records come first.">
                <Table :empty="uploads.length === 0">
                    <template #empty>
                        <EmptyState icon="upload" title="No uploads yet" description="Uploaded school lists will be listed here." />
                    </template>
                    <thead>
                        <tr>
                            <th>School</th>
                            <th>Year</th>
                            <th>Records extracted</th>
                            <th>Date uploaded</th>
                            <th>File name</th>
                            <th><span class="sr-only">Open</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="upload in uploads" :key="upload.id">
                            <td>{{ upload.school }}</td>
                            <td>{{ upload.school_year }}</td>
                            <td>{{ number(upload.records) }}</td>
                            <td>{{ when(upload.created_at) }}</td>
                            <td class="max-w-64 truncate" :title="upload.filename">{{ upload.filename }}</td>
                            <td class="text-right"><Link :href="`/hge/school-records?school_id=${upload.school_id}`" class="text-primary hover:underline">Open</Link></td>
                        </tr>
                    </tbody>
                </Table>
            </Card>
        </template>
    </StaffLayout>
</template>
