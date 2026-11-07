<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import DashboardBanner from '@/Components/Admin/DashboardBanner.vue';
import MetricCard from '@/Components/Admin/MetricCard.vue';
import SplitBar from '@/Components/Charts/SplitBar.vue';
import Card from '@/Components/UI/Card.vue';
import Icon from '@/Components/UI/Icon.vue';
import { formatDate } from '@/Utils/format.js';

defineProps({
    generatedAt: { type: String, required: true },
    quickActions: { type: Array, required: true },
    metrics: { type: Array, required: true },
    comex: { type: Array, required: true },
    sections: { type: Array, required: true },
    backupHref: { type: String, default: null },
});

const page = usePage();
const roleLabel = computed(() => page.props.auth.user.role_label);

const refreshing = ref(false);
const refresh = () => {
    refreshing.value = true;
    router.reload({ only: ['generatedAt', 'metrics', 'comex'], onFinish: () => (refreshing.value = false) });
};

// MetricCard has four tones; the figures that call for attention take "warning".
const cardTone = (tone) => ({ danger: 'warning', warning: 'warning', success: 'success', info: 'info' })[tone] ?? 'primary';

const slotSegments = (schedule) => [
    { label: 'Paid', value: schedule.paid, color: 'chart-1' },
    { label: 'Awaiting payment', value: schedule.pending, color: 'chart-2' },
    { label: 'Slots left', value: schedule.available, color: 'chart-neutral' },
];
</script>

<template>
    <Head title="Dashboard" />

    <StaffLayout>
        <DashboardBanner :badge="roleLabel" badge-icon="clipboard" :actions="quickActions" :generated-at="generatedAt" :refreshing="refreshing" @refresh="refresh">
            <template v-if="backupHref" #actions>
                <Link
                    :href="backupHref"
                    class="inline-flex items-center gap-1.5 rounded-md bg-white/15 px-3 py-2 text-sm font-medium transition-colors hover:bg-white/25 focus:outline-none focus-visible:ring-2 focus-visible:ring-white"
                >
                    <Icon name="archive" size="sm" />
                    Backup Database
                </Link>
            </template>
        </DashboardBanner>

        <div class="space-y-4">
            <!-- Key figures; each opens its page -->
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <Link
                    v-for="metric in metrics"
                    :key="metric.key"
                    :href="metric.href"
                    class="block rounded-lg transition-shadow hover:ring-2 hover:ring-primary/40 focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring"
                >
                    <MetricCard :label="metric.label" :value="metric.value.toLocaleString('en-PH')" :icon="metric.icon" :tone="cardTone(metric.tone)">
                        <span class="font-medium text-primary">View</span>
                    </MetricCard>
                </Link>
            </div>

            <div v-if="comex.length">
                <Card title="Upcoming COMEX Slots" description="Paid, awaiting payment and slots left, for the next dates" icon="calendar">
                    <ul class="space-y-5">
                        <li v-for="schedule in comex" :key="schedule.id">
                            <div class="mb-2 flex items-baseline justify-between gap-2 text-sm">
                                <Link :href="`/comex/schedules/${schedule.id}/examinees`" class="font-medium text-text hover:text-primary">{{ formatDate(schedule.exam_date) }}</Link>
                                <span class="text-xs text-text-muted">{{ schedule.exam_type }} · {{ schedule.total_slots }} slots</span>
                            </div>
                            <SplitBar
                                :segments="slotSegments(schedule)"
                                label="Examinees"
                                :summary="`${schedule.paid} paid, ${schedule.pending} awaiting payment and ${schedule.available} slots left of ${schedule.total_slots} on ${formatDate(schedule.exam_date)}.`"
                            />
                        </li>
                    </ul>
                </Card>
            </div>

            <!-- Modules, under the sidebar's headings -->
            <section v-for="section in sections" :key="section.heading ?? 'modules'" :aria-label="section.heading ?? 'Modules'">
                <h2 v-if="section.heading" class="mb-3 text-xs font-semibold tracking-wide text-text-muted uppercase">{{ section.heading }}</h2>
                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    <component
                        :is="card.external ? 'a' : Link"
                        v-for="card in section.cards"
                        :key="card.title"
                        :href="card.href"
                        :target="card.external ? '_blank' : undefined"
                        :rel="card.external ? 'noopener' : undefined"
                        class="group flex items-start gap-3 rounded-lg border border-border bg-surface p-4 transition-colors hover:border-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring"
                    >
                        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg bg-info-bg text-primary" aria-hidden="true"><Icon :name="card.icon" /></span>
                        <span class="min-w-0">
                            <span class="block text-sm font-semibold text-text group-hover:text-primary">
                                {{ card.title }}
                                <Icon v-if="card.external" name="externalLink" size="xs" class="inline" />
                                <span v-if="card.external" class="sr-only">(opens in a new tab)</span>
                            </span>
                            <span class="mt-1 block text-xs leading-relaxed text-text-muted">{{ card.description }}</span>
                        </span>
                    </component>
                </div>
            </section>
        </div>
    </StaffLayout>
</template>