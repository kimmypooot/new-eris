<script setup>
import { Head, router } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Icon from '@/Components/UI/Icon.vue';
import Select from '@/Components/Forms/Select.vue';
import { formatDate } from '@/Utils/format.js';

const props = defineProps({
    year: { type: Number, required: true },
    years: { type: Array, required: true },
    rows: { type: Array, required: true },
    totals: { type: Object, required: true },
});

const print = () => window.print();

const changeYear = (year) => router.get('/comex/report', { year }, { preserveState: true, replace: true });
</script>

<template>
    <Head :title="`COMEX report ${year}`" />

    <StaffLayout>
        <PageHeader
            :title="`COMEX examinees report, ${year}`"
            description="Slots, registrations and payments per exam date."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'COMEX Schedules', href: '/comex/schedules' }, { label: 'Report' }]"
        >
            <template #actions>
                <div class="w-32 print:hidden">
                    <label for="report-year" class="sr-only">Year</label>
                    <Select id="report-year" :model-value="String(year)" :options="years.map((y) => ({ value: String(y), label: String(y) }))" @update:model-value="changeYear" />
                </div>
                <Button variant="outline" class="print:hidden" @click="print">
                    <Icon name="printer" size="sm" />
                    Print
                </Button>
            </template>
        </PageHeader>

        <div class="mb-4 grid gap-3 sm:grid-cols-5">
            <div v-for="[label, value] in [['Schedules', totals.schedules], ['Total slots', totals.total_slots], ['Registered', totals.registered], ['Paid (with OR)', totals.paid], ['Unpaid (no OR)', totals.unpaid]]" :key="label" class="rounded-lg border border-border bg-surface p-4">
                <p class="text-xs text-text-muted">{{ label }}</p>
                <p class="text-2xl font-semibold text-text">{{ value }}</p>
            </div>
        </div>

        <Table :empty="rows.length === 0">
            <template #empty>
                <EmptyState icon="chartBar" title="No schedules in this year" />
            </template>
            <thead>
                <tr>
                    <th scope="col">Date of exam</th>
                    <th scope="col">Type</th>
                    <th scope="col">Total slots</th>
                    <th scope="col">Registered</th>
                    <th scope="col">Paid (with OR)</th>
                    <th scope="col">Unpaid (no OR)</th>
                    <th scope="col">Slots left</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in rows" :key="row.id">
                    <td class="whitespace-nowrap">{{ formatDate(row.exam_date) }}</td>
                    <td>{{ row.exam_type_label }}</td>
                    <td>{{ row.total_slots }}</td>
                    <td>{{ row.registered_count }}</td>
                    <td>{{ row.paid_count }}</td>
                    <td>{{ row.unpaid_count }}</td>
                    <td>{{ row.available }}</td>
                </tr>
            </tbody>
        </Table>
    </StaffLayout>
</template>