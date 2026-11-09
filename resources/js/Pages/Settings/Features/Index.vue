<script setup>
import { Head, router } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Card from '@/Components/UI/Card.vue';
import Badge from '@/Components/UI/Badge.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Checkbox from '@/Components/Forms/Checkbox.vue';
import { confirm } from '@/Composables/useDialog';

defineProps({
    features: { type: Array, required: true },
});

const change = async (feature, enabled) => {
    const confirmed = await confirm({
        title: `${enabled ? 'Switch on' : 'Switch off'} ${feature.label}?`,
        text: enabled
            ? 'It appears in the sidebar and dashboard again for the roles that use it.'
            : 'It disappears from the sidebar and dashboard and its pages close for everyone. Nothing is deleted.',
        confirmText: enabled ? 'Switch on' : 'Switch off',
        tone: enabled ? 'primary' : 'danger',
    });

    if (confirmed) {
        router.patch(`/settings/features/${feature.key}`, { enabled }, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Feature Settings" />

    <StaffLayout>
        <PageHeader
            title="Feature Settings"
            description="Switch a feature on or off for everyone. A feature that is off is hidden and its pages are closed; its data is kept."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'Feature Settings' }]"
        />

        <EmptyState v-if="features.length === 0" icon="cog" title="No switchable features" description="Features appear here once they are registered." />

        <div v-else class="space-y-4">
            <Card v-for="feature in features" :key="feature.key" :title="feature.label" icon="cog" :description="feature.description">
                <template #actions>
                    <Badge :tone="feature.enabled ? 'success' : 'neutral'">{{ feature.enabled ? 'On' : 'Off' }}</Badge>
                </template>
                <Checkbox
                    :id="`feature-${feature.key}`"
                    :model-value="feature.enabled"
                    :label="`${feature.label} is on`"
                    @update:model-value="change(feature, $event)"
                />
            </Card>
        </div>
    </StaffLayout>
</template>
