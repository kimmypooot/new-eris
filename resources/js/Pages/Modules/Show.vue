<script setup>
import { Head } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Card from '@/Components/UI/Card.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';

defineProps({
    module: { type: Object, required: true },
});
</script>

<template>
    <Head :title="module.label" />

    <StaffLayout>
        <PageHeader :title="module.label" :description="module.description" />

        <Card>
            <EmptyState icon="cog" title="Not ported yet" description="This page is still on the legacy ERIS. It will move here in its phase of docs/migration-plan.md." />
            <ul v-if="module.legacy.length" class="-mt-6 space-y-1 pb-4 text-center text-xs text-text-muted">
                <li v-for="file in module.legacy" :key="file"><code>{{ file }}</code></li>
            </ul>
        </Card>
    </StaffLayout>
</template>