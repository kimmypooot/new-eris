<script setup>
import { computed, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Card from '@/Components/UI/Card.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import HelpFigure from '@/Components/Hge/HelpFigure.vue';

const props = defineProps({
    groups: { type: Array, default: () => [] },
});

const search = ref('');

/**
 * Text with [[LABEL]] marks becomes pieces: plain text, or the exact name of a
 * button, tab or field shown highlighted.
 */
const pieces = (text) => text.split(/(\[\[.+?\]\])/g).filter(Boolean).map((part) => (
    part.startsWith('[[') ? { label: part.slice(2, -2) } : { text: part }
));

const plain = (text) => text.replace(/\[\[(.+?)\]\]/g, '$1');

const KINDS = {
    tips: { title: 'Tip', box: 'border-info bg-info-bg' },
    notes: { title: 'Important', box: 'border-warning bg-warning-bg' },
    security: { title: 'Security', box: 'border-success bg-success-bg' },
};

/** Every line of a section, flattened, for the search. */
const haystack = (section) => plain([
    section.title,
    section.intro ?? '',
    ...(section.steps ?? []),
    ...(section.parts ?? []).flatMap((part) => [part.title, ...part.steps]),
    ...(section.items ?? []).map((item) => item.text),
    ...(section.tips ?? []),
    ...(section.notes ?? []),
    ...(section.security ?? []),
].join(' ')).toLowerCase();

const needle = computed(() => search.value.trim().toLowerCase());

const visibleGroups = computed(() => props.groups
    .map((group) => ({ ...group, sections: group.sections.filter((section) => !needle.value || haystack(section).includes(needle.value)) }))
    .filter((group) => group.sections.length > 0));

const matches = computed(() => visibleGroups.value.reduce((sum, group) => sum + group.sections.length, 0));
</script>

<template>
    <Head title="HGE Help Guide" />

    <StaffLayout>
        <PageHeader
            title="HGE Help Guide"
            description="How to use the Latin Honor database, step by step."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'HGE Latin Honor' }, { label: 'Help Guide' }]"
        />

        <div class="grid gap-6 lg:grid-cols-[16rem_1fr]">
            <nav aria-label="Contents" class="space-y-4 lg:sticky lg:top-4 lg:self-start">
                <TextInput id="hge-help-search" v-model="search" type="search" label="Search the guide" placeholder="For example: duplicate, backup, bulk" />
                <div v-for="group in visibleGroups" :key="group.group">
                    <p class="mb-1 text-xs font-semibold uppercase tracking-wide text-text-muted">{{ group.group }}</p>
                    <ul class="space-y-0.5">
                        <li v-for="section in group.sections" :key="section.id">
                            <a :href="`#help-${section.id}`" class="block rounded-md px-2 py-1 text-sm text-text hover:bg-surface-muted">{{ section.title }}</a>
                        </li>
                    </ul>
                </div>
            </nav>

            <div class="space-y-6">
                <EmptyState v-if="matches === 0" icon="search" title="Nothing found" description="No part of the guide mentions that." />

                <template v-for="group in visibleGroups" :key="group.group">
                    <Card v-for="section in group.sections" :id="`help-${section.id}`" :key="section.id" :title="section.title" :description="group.group" class="scroll-mt-4">
                        <p v-if="section.intro" class="mb-4 text-sm text-text">
                            <template v-for="(piece, i) in pieces(section.intro)" :key="i"><kbd v-if="piece.label" class="rounded bg-surface-muted px-1.5 py-0.5 text-xs font-semibold uppercase text-primary">{{ piece.label }}</kbd><template v-else>{{ piece.text }}</template></template>
                        </p>

                        <HelpFigure :figures="section.figures" />

                        <ol v-if="section.steps" class="list-decimal space-y-2 pl-5 text-sm text-text marker:font-semibold marker:text-primary">
                            <li v-for="(step, n) in section.steps" :key="n">
                                <template v-for="(piece, i) in pieces(step)" :key="i"><kbd v-if="piece.label" class="rounded bg-surface-muted px-1.5 py-0.5 text-xs font-semibold uppercase text-primary">{{ piece.label }}</kbd><template v-else>{{ piece.text }}</template></template>
                            </li>
                        </ol>

                        <div v-for="part in section.parts ?? []" :key="part.title" class="mt-5 first:mt-0">
                            <h3 class="mb-2 text-sm font-semibold text-text">{{ part.title }}</h3>
                            <HelpFigure :figures="part.figures" />
                            <ol class="list-decimal space-y-2 pl-5 text-sm text-text marker:font-semibold marker:text-primary">
                                <li v-for="(step, n) in part.steps" :key="n">
                                    <template v-for="(piece, i) in pieces(step)" :key="i"><kbd v-if="piece.label" class="rounded bg-surface-muted px-1.5 py-0.5 text-xs font-semibold uppercase text-primary">{{ piece.label }}</kbd><template v-else>{{ piece.text }}</template></template>
                                </li>
                            </ol>
                        </div>

                        <ul v-if="section.items" class="space-y-2 text-sm text-text">
                            <li v-for="(item, n) in section.items" :key="n" class="flex gap-2">
                                <span class="mt-2 h-1.5 w-1.5 shrink-0 rounded-full bg-primary"></span>
                                <span>
                                    <template v-for="(piece, i) in pieces(item.text)" :key="i"><kbd v-if="piece.label" class="rounded bg-surface-muted px-1.5 py-0.5 text-xs font-semibold uppercase text-primary">{{ piece.label }}</kbd><template v-else>{{ piece.text }}</template></template>
                                    <span v-if="item.admin" class="ml-1 text-xs text-text-muted">(administrators)</span>
                                </span>
                            </li>
                        </ul>

                        <template v-for="(kind, key) in KINDS" :key="key">
                            <div v-if="section[key]?.length" class="mt-4 rounded-md border-l-4 p-3 text-sm text-text" :class="kind.box">
                                <p class="mb-1 text-xs font-semibold uppercase tracking-wide">{{ kind.title }}</p>
                                <ul class="space-y-1">
                                    <li v-for="(note, n) in section[key]" :key="n">
                                        <template v-for="(piece, i) in pieces(note)" :key="i"><kbd v-if="piece.label" class="rounded bg-surface px-1.5 py-0.5 text-xs font-semibold uppercase">{{ piece.label }}</kbd><template v-else>{{ piece.text }}</template></template>
                                    </li>
                                </ul>
                            </div>
                        </template>
                    </Card>
                </template>
            </div>
        </div>
    </StaffLayout>
</template>
