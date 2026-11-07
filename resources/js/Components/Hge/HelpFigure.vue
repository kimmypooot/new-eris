<script setup>
/**
 * The screenshots of a Help Guide section or part: [file, alt text, caption]
 * entries. The pictures are in public/images/help and show made-up data. A
 * click opens the picture at full size in a new tab.
 */
defineProps({
    figures: { type: Array, default: () => [] },
});
</script>

<template>
    <div v-if="figures.length" class="my-4 space-y-4">
        <figure v-for="[file, alt, caption] in figures" :key="file" class="overflow-hidden rounded-lg border border-border bg-surface-muted">
            <a :href="`/images/help/${file}.webp`" target="_blank" rel="noopener" class="block focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring">
                <img :src="`/images/help/${file}.webp`" :alt="alt" loading="lazy" class="block h-auto w-full" />
            </a>
            <figcaption class="border-t border-border bg-surface px-3 py-2 text-xs text-text-muted">{{ caption }}</figcaption>
        </figure>
    </div>
</template>
