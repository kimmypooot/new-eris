<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Badge from '@/Components/UI/Badge.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import TextInput from '@/Components/Forms/TextInput.vue';

const props = defineProps({
    task: { type: Object, required: true },
    settings: { type: Object, required: true },
    summary: { type: Object, required: true },
    adf_failures: { type: Object, required: true },
    ansno_rows: { type: Object, required: true },
});

const base = `/osus/answer-sheet-validator/${props.task.id}`;

const limits = useForm({ ...props.settings });
const saveLimits = () => limits.put(`${base}/settings`, { preserveScroll: true });

// AnsNo edits wait here, keyed by row place, until Save sends them together.
const pending = reactive({});
const pendingCount = computed(() => Object.keys(pending).length);
const shown = (row) => pending[row.index] ?? row.value;

const edit = (row, value) => {
    value === row.value ? delete pending[row.index] : (pending[row.index] = value);
};

const busy = ref(false);
const save = () => {
    const edits = Object.entries(pending).map(([row, value]) => ({ row: Number(row), value }));

    router.put(`${base}/edits`, { edits }, {
        preserveScroll: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
        onSuccess: () => Object.keys(pending).forEach((key) => delete pending[key]),
    });
};
</script>

<template>
    <Head :title="`Answer Sheet Validator - ${task.label}`" />

    <StaffLayout>
        <PageHeader
            :title="task.label"
            :description="`${summary.rows} rows`"
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'OSUS', href: '/osus' }, { label: 'Answer Sheet Validator', href: '/osus/answer-sheet-validator' }, { label: task.label }]"
        >
            <template #actions>
                <Button :href="`${base}/download/audit`" external variant="outline">Download audit</Button>
                <Button :href="`${base}/download/processed`" external>Download processed</Button>
                <Button href="/osus/answer-sheet-validator" variant="outline">Close</Button>
            </template>
        </PageHeader>

        <p v-if="$page.props.errors.edits" class="mb-4 rounded-md border border-border bg-warning-bg p-3 text-sm text-text" role="alert">{{ $page.props.errors.edits }}</p>

        <dl class="mb-4 flex flex-wrap gap-6 text-sm">
            <div><dt class="text-text-muted">ADF + EDQ passing</dt><dd class="text-lg font-semibold text-text">{{ summary.adf_pass }} / {{ summary.rows }}</dd></div>
            <div><dt class="text-text-muted">AnsNo passing</dt><dd class="text-lg font-semibold text-text">{{ summary.ansno_pass }} / {{ summary.rows }}</dd></div>
            <div><dt class="text-text-muted">AnsNo edited</dt><dd class="text-lg font-semibold text-text">{{ summary.edited }}</dd></div>
        </dl>

        <form class="mb-6 flex max-w-xl flex-wrap items-end gap-3" @submit.prevent="saveLimits">
            <TextInput id="av-s-items" v-model="limits.total_items" type="number" label="Total items" />
            <TextInput id="av-s-digits" v-model="limits.ansno_digits" type="number" label="AnsNo digits" />
            <Button type="submit" variant="outline" :disabled="limits.processing">Check again</Button>
        </form>

        <section class="mb-8" aria-labelledby="av-adf">
            <h2 id="av-adf" class="mb-2 text-sm font-semibold text-text">ADF + EDQ digit count ({{ summary.adf_fail }} failing)</h2>
            <EmptyState v-if="adf_failures.data.length === 0" title="All rows pass" description="Every row's ADF and EDQ digits add up to the total items, or this check is off." icon="documentText" />
            <template v-else>
                <div class="overflow-x-auto rounded-lg border border-border bg-surface">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-text-muted">
                                <th class="px-3 py-2">Row</th>
                                <th class="px-3 py-2">ADF</th>
                                <th class="px-3 py-2">EDQ</th>
                                <th class="px-3 py-2">Digits</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in adf_failures.data" :key="row.index" class="border-t border-border">
                                <td class="px-3 py-1 text-text-muted">{{ row.number }}</td>
                                <td class="px-3 py-1 text-text">{{ row.adf }}</td>
                                <td class="px-3 py-1 text-text">{{ row.edq }}</td>
                                <td class="px-3 py-1"><Badge tone="danger">{{ row.digits }} of {{ settings.total_items }}</Badge></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <Pagination :prev-url="adf_failures.prev_page_url" :next-url="adf_failures.next_page_url" :current-page="adf_failures.current_page" :last-page="adf_failures.last_page" />
            </template>
        </section>

        <section aria-labelledby="av-ans">
            <h2 id="av-ans" class="mb-2 text-sm font-semibold text-text">AnsNo ({{ summary.ansno_fail }} failing, {{ summary.edited }} edited)</h2>
            <EmptyState v-if="ansno_rows.data.length === 0" title="All AnsNo values pass" description="No AnsNo has the wrong number of digits, or this check is off." icon="documentText" />
            <template v-else>
                <div class="mb-3 flex items-center gap-3">
                    <Button :disabled="pendingCount === 0 || busy" @click="save">Save edits ({{ pendingCount }})</Button>
                    <span class="text-sm text-text-muted">The original AnsNo is kept. Save before you change page.</span>
                </div>
                <div class="overflow-x-auto rounded-lg border border-border bg-surface">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-text-muted">
                                <th class="px-3 py-2">Row</th>
                                <th class="px-3 py-2">Original</th>
                                <th class="px-3 py-2">AnsNo</th>
                                <th class="px-3 py-2">Result</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in ansno_rows.data" :key="row.index" class="border-t border-border">
                                <td class="px-3 py-1 text-text-muted">{{ row.number }}</td>
                                <td class="px-3 py-1 text-text">{{ row.original }}</td>
                                <td class="px-1 py-1">
                                    <input
                                        :value="shown(row)"
                                        :aria-label="`AnsNo, row ${row.number}`"
                                        class="w-full min-w-32 rounded border border-transparent bg-transparent px-2 py-1 text-text hover:border-border focus:border-primary focus:outline-none"
                                        :class="pending[row.index] !== undefined && 'bg-warning-bg'"
                                        @input="edit(row, $event.target.value)"
                                    />
                                </td>
                                <td class="px-3 py-1">
                                    <Badge :tone="row.pass ? 'success' : 'danger'">{{ row.pass ? 'Pass' : `${row.digits} of ${settings.ansno_digits} digits` }}</Badge>
                                    <Badge v-if="row.edited" tone="info" class="ml-1">Edited</Badge>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <Pagination :prev-url="ansno_rows.prev_page_url" :next-url="ansno_rows.next_page_url" :current-page="ansno_rows.current_page" :last-page="ansno_rows.last_page" />
            </template>
        </section>
    </StaffLayout>
</template>
