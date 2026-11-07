<script setup>
import { computed, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Badge from '@/Components/UI/Badge.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Icon from '@/Components/UI/Icon.vue';
import Alert from '@/Components/Feedback/Alert.vue';
import Modal from '@/Components/Feedback/Modal.vue';
import Select from '@/Components/Forms/Select.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import { useListFilters } from '@/Composables/useListFilters';
import { formatDate } from '@/Utils/format.js';

const props = defineProps({
    groups: { type: Array, required: true },
    totalGroups: { type: Number, required: true },
    extraCopies: { type: Number, required: true },
    filters: { type: Object, required: true },
    schools: { type: Array, required: true },
    years: { type: Array, required: true },
});

const query = useListFilters('/hge/duplicates', { school_id: props.filters.school_id ?? '', year: props.filters.year ?? '' });

// The first copy of each name is the one kept (a filed application prevails, else the oldest); the rest can go.
const removable = (group, member, index) => index > 0 && !member.has_applied;
const selected = ref(new Set());
const removing = ref(false);
const form = useForm({ ids: [], reason: '' });

const toggle = (id) => {
    const next = new Set(selected.value);
    next.has(id) ? next.delete(id) : next.add(id);
    selected.value = next;
};

const selectedCount = computed(() => selected.value.size);

const openRemove = () => {
    form.reset();
    form.clearErrors();
    removing.value = true;
};

const remove = () => {
    form
        .transform((data) => ({ ...data, ids: [...selected.value] }))
        .delete('/hge/duplicates', {
            preserveScroll: true,
            onSuccess: () => {
                selected.value = new Set();
                removing.value = false;
            },
        });
};
</script>

<template>
    <Head title="Duplicate Records" />

    <StaffLayout>
        <PageHeader
            title="Duplicate Records"
            description="Records with the same name, at any school, course and year. A record with a filed application prevails: it is the one kept. The extra copies you remove go to the recycle bin and can be restored."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'HGE Latin Honor' }, { label: 'Duplicate Records' }]"
        >
            <template #actions>
                <Button variant="danger" :disabled="selectedCount === 0" @click="openRemove">
                    <Icon name="trash" size="sm" />
                    Remove selected ({{ selectedCount }})
                </Button>
            </template>
        </PageHeader>

        <div class="mb-4 grid gap-3 rounded-lg border border-border bg-surface p-4 sm:grid-cols-3">
            <div>
                <label for="hge-dup-school" class="sr-only">School</label>
                <Select id="hge-dup-school" v-model="query.school_id" :options="[{ value: '', label: 'All schools' }, ...schools]" />
            </div>
            <div>
                <label for="hge-dup-year" class="sr-only">Year graduated</label>
                <Select id="hge-dup-year" v-model="query.year" :options="[{ value: '', label: 'All years' }, ...years.map((year) => ({ value: year, label: String(year) }))]" />
            </div>
            <div class="flex items-center gap-2 text-sm text-text-muted">
                <Badge :tone="totalGroups ? 'warning' : 'success'">{{ totalGroups }} name(s)</Badge>
                {{ extraCopies }} extra copy(ies)
            </div>
        </div>

        <Alert v-if="totalGroups > groups.length" tone="info" class="mb-4">Showing the first {{ groups.length }} of {{ totalGroups }} names. Clean these up, then reload for the rest.</Alert>

        <EmptyState v-if="groups.length === 0" icon="checkCircle" title="No duplicates" description="No two saved records share a name." />

        <div v-for="group in groups" :key="group.key" class="mb-4 overflow-hidden rounded-lg border border-border bg-surface">
            <div class="border-b border-border bg-surface-muted px-4 py-2 text-sm font-medium text-text">{{ group.members[0].graduate_name }} <span class="font-normal text-text-muted">· {{ group.members.length }} copies</span></div>
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-text-muted">
                        <th class="w-10 px-4 py-2"><span class="sr-only">Remove</span></th>
                        <th class="px-2 py-2">School</th>
                        <th class="px-2 py-2">Course</th>
                        <th class="px-2 py-2">Latin Honor</th>
                        <th class="px-2 py-2">Graduated</th>
                        <th class="px-2 py-2">From</th>
                        <th class="px-2 py-2">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(member, index) in group.members" :key="member.id" class="border-t border-border" :class="{ 'bg-success-bg/40': index === 0 }">
                        <td class="px-4 py-2">
                            <input
                                type="checkbox"
                                class="h-4 w-4 rounded border-border-strong text-primary"
                                :checked="selected.has(member.id)"
                                :disabled="!removable(group, member, index)"
                                :aria-label="`Remove copy ${index + 1} of ${member.graduate_name}`"
                                @change="toggle(member.id)"
                            />
                        </td>
                        <td class="px-2 py-2">{{ member.school }}</td>
                        <td class="px-2 py-2">{{ member.course || '—' }}</td>
                        <td class="px-2 py-2">{{ member.latin_honor }}</td>
                        <td class="whitespace-nowrap px-2 py-2">{{ formatDate(member.graduation_date) || member.graduation_year }}</td>
                        <td class="px-2 py-2">
                            {{ member.original_filename }}
                            <Badge v-if="member.dup_tag" tone="warning" class="ml-1">{{ member.dup_tag }}</Badge>
                        </td>
                        <td class="px-2 py-2">
                            <Badge v-if="member.has_applied" tone="success">Applied {{ formatDate(member.applied_on) }}</Badge>
                            <Badge v-if="index === 0" tone="success" class="ml-1">Kept</Badge>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Modal :open="removing" title="Remove duplicate copies" tone="danger" icon="trash" @close="removing = false">
            <form id="hge-dup-remove" class="space-y-3" @submit.prevent="remove">
                <p class="text-sm text-text">Move <strong>{{ selectedCount }}</strong> extra copy(ies) to the recycle bin? At least one copy of every name always stays.</p>
                <TextInput id="hge-dup-reason" v-model="form.reason" label="Reason for removal" required :invalid="!!form.errors.reason" />
                <p v-if="form.errors.reason" class="text-sm text-danger">{{ form.errors.reason }}</p>
                <p v-if="form.errors.ids" class="text-sm text-danger">{{ form.errors.ids }}</p>
            </form>
            <template #footer>
                <Button variant="secondary" @click="removing = false">Cancel</Button>
                <Button type="submit" form="hge-dup-remove" variant="danger" :loading="form.processing">Remove</Button>
            </template>
        </Modal>
    </StaffLayout>
</template>
