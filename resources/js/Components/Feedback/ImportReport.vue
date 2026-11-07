<script setup>
import Alert from './Alert.vue';

/**
 * What the last CSV import did, from the `import` flash: how many rows were
 * kept, and the rows that were refused with the reason.
 */
defineProps({
    report: { type: Object, default: null },
});
</script>

<template>
    <Alert v-if="report" :tone="report.skipped ? 'warning' : 'success'" class="mb-4">
        <p>{{ report.imported }} row(s) imported<template v-if="report.skipped">, {{ report.skipped }} skipped</template>.</p>
        <ul v-if="report.errors.length" class="mt-2 max-h-40 list-disc space-y-0.5 overflow-y-auto pl-5 text-xs">
            <li v-for="error in report.errors" :key="error">{{ error }}</li>
        </ul>
    </Alert>
</template>