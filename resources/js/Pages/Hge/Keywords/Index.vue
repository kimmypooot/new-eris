<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Icon from '@/Components/UI/Icon.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import { confirm } from '@/Composables/useDialog';
import { formatDate } from '@/Utils/format.js';

defineProps({
    keywords: { type: Array, required: true },
});

const form = useForm({ keyword: '' });

const add = () => form.post('/hge/ocr-keywords', { preserveScroll: true, onSuccess: () => form.reset() });

const remove = async (keyword) => {
    const confirmed = await confirm({
        title: `Remove ${keyword.keyword}?`,
        text: 'It moves to the recycle bin and can be restored from there.',
        confirmText: 'Remove',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`/hge/ocr-keywords/${keyword.id}`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="OCR Course Keywords" />

    <StaffLayout>
        <PageHeader
            title="OCR Course Keywords"
            description="Course abbreviations the text and OCR readers recognise. Add one when a row silently disappears from a list."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'HGE Latin Honor' }, { label: 'OCR Course Keywords' }]"
        />

        <form class="mb-4 flex flex-wrap items-start gap-3 rounded-lg border border-border bg-surface p-4" @submit.prevent="add">
            <div class="w-full max-w-sm">
                <TextInput id="hge-keyword" v-model="form.keyword" label="Course or degree keyword" placeholder="BSAB" :invalid="!!form.errors.keyword" />
                <p v-if="form.errors.keyword" class="mt-1 text-sm text-danger">{{ form.errors.keyword }}</p>
            </div>
            <Button type="submit" class="mt-6" :loading="form.processing">
                <Icon name="plus" size="sm" />
                Add keyword
            </Button>
        </form>

        <Table :empty="keywords.length === 0">
            <template #empty>
                <EmptyState icon="tag" title="No keywords yet" description="The built-in course list covers most lists." />
            </template>
            <thead>
                <tr>
                    <th scope="col">Keyword</th>
                    <th scope="col">Added</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="keyword in keywords" :key="keyword.id">
                    <td class="font-medium">{{ keyword.keyword }}</td>
                    <td class="whitespace-nowrap">{{ formatDate(keyword.created_at) }}</td>
                    <td class="text-right">
                        <Button variant="ghost" size="sm" @click="remove(keyword)">
                            <Icon name="trash" size="sm" />
                            Remove
                        </Button>
                    </td>
                </tr>
            </tbody>
        </Table>
    </StaffLayout>
</template>
