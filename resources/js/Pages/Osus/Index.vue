<script setup>
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Badge from '@/Components/UI/Badge.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Modal from '@/Components/Feedback/Modal.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import { confirm } from '@/Composables/useDialog';
import { formatDate } from '@/Utils/format.js';

const props = defineProps({
    tasks: { type: Array, required: true },
    incoming: { type: Array, required: true },
    answers: { type: Array, required: true },
    transfers: { type: Array, required: true },
    takeovers: { type: Array, required: true },
});

const stageTone = { ready: 'info', working: 'success', idle: 'neutral' };
const hasNotices = () => props.answers.length + props.transfers.length + props.takeovers.length > 0;

// Asking for a task: one modal for the reason.
const asking = ref(null);
const askForm = useForm({ reason: '' });

const openAsk = (task) => {
    asking.value = task;
    askForm.reset();
    askForm.clearErrors();
};

const sendAsk = () =>
    askForm.post(`/osus/tasks/${asking.value.id}/request`, { preserveScroll: true, onSuccess: () => (asking.value = null) });

const decide = (request, decision) => router.post(`/osus/requests/${request.id}/decide`, { decision }, { preserveScroll: true });

const takeOver = async (task) => {
    const confirmed = await confirm({
        title: `Take over "${task.label}"?`,
        text: task.owner ? `${task.owner} will be told that you took it.` : 'Nobody holds it now.',
        confirmText: 'Take over',
        tone: 'danger',
    });

    if (confirmed) {
        router.post(`/osus/tasks/${task.id}/take-over`, {}, { preserveScroll: true });
    }
};

const markIdle = (task) => router.post(`/osus/tasks/${task.id}/idle`, {}, { preserveScroll: true });
const acknowledge = () => router.post('/osus/notices/acknowledge', {}, { preserveScroll: true });
</script>

<template>
    <Head title="OSUS" />

    <StaffLayout>
        <PageHeader
            title="OSUS"
            description="Tasks of the data tools, who holds each, and requests to take one over."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'OSUS' }]"
        />

        <section v-if="hasNotices()" class="mb-6 rounded-lg border border-border bg-info-bg p-4" aria-label="Notices">
            <ul class="space-y-1 text-sm text-text">
                <li v-for="row in answers" :key="`a${row.id}`">
                    <template v-if="row.status === 'approved'">{{ row.by }} gave you access to "{{ row.task }}".</template>
                    <template v-else>{{ row.by }} denied your request for "{{ row.task }}": {{ row.reason }}</template>
                </li>
                <li v-for="row in transfers" :key="`t${row.id}`">"{{ row.task }}" was handed over to {{ row.to }}.</li>
                <li v-for="row in takeovers" :key="`o${row.id}`">{{ row.by }} took over "{{ row.task }}".</li>
            </ul>
            <Button class="mt-3" size="sm" variant="outline" @click="acknowledge">Dismiss</Button>
        </section>

        <section v-if="incoming.length" class="mb-6" aria-labelledby="incoming-heading">
            <h2 id="incoming-heading" class="mb-2 text-sm font-semibold text-text">Requests waiting for you</h2>
            <Table>
                <thead>
                    <tr>
                        <th>Task</th>
                        <th>From</th>
                        <th>Reason</th>
                        <th>Asked</th>
                        <th class="text-right">Answer</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in incoming" :key="row.id">
                        <td>{{ row.task }}</td>
                        <td>{{ row.requester }}</td>
                        <td>{{ row.reason }}</td>
                        <td>{{ formatDate(row.requested_at) }}</td>
                        <td class="space-x-2 text-right">
                            <Button size="sm" @click="decide(row, 'grant')">Grant</Button>
                            <Button size="sm" variant="outline" @click="decide(row, 'deny')">Deny</Button>
                        </td>
                    </tr>
                </tbody>
            </Table>
        </section>

        <section aria-labelledby="tasks-heading">
            <h2 id="tasks-heading" class="mb-2 text-sm font-semibold text-text">Tasks</h2>
            <Table :empty="tasks.length === 0">
                <thead>
                    <tr>
                        <th>Task</th>
                        <th>Tool</th>
                        <th>Stage</th>
                        <th>Rows</th>
                        <th>Held by</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="task in tasks" :key="task.id">
                        <td>{{ task.label }}</td>
                        <td>{{ task.module }}</td>
                        <td><Badge :tone="stageTone[task.stage] ?? 'neutral'">{{ task.stage }}</Badge></td>
                        <td>{{ task.row_count }}</td>
                        <td>{{ task.owner ?? task.editor ?? 'Nobody' }}</td>
                        <td class="space-x-2 text-right">
                            <Button v-if="task.mine" size="sm" variant="outline" @click="markIdle(task)">Mark idle</Button>
                            <template v-else>
                                <Badge v-if="task.has_pending_request" tone="warning">Request sent</Badge>
                                <Button v-else-if="task.owner || task.editor" size="sm" variant="outline" @click="openAsk(task)">Request access</Button>
                                <Button size="sm" variant="danger" @click="takeOver(task)">Take over</Button>
                            </template>
                        </td>
                    </tr>
                </tbody>
                <template #empty>
                    <EmptyState title="No tasks yet" description="A task appears here when someone opens a file in one of the OSUS tools." icon="clipboard" />
                </template>
            </Table>
        </section>

        <Modal :open="asking !== null" title="Request access" @close="asking = null">
            <form class="space-y-4" @submit.prevent="sendAsk">
                <p class="text-sm text-text-muted">
                    {{ asking?.owner ?? asking?.editor }} holds "{{ asking?.label }}". They decide whether to hand it over.
                </p>
                <TextInput id="osus-reason" v-model="askForm.reason" label="Why do you need it?" required :invalid="!!(askForm.errors.reason || askForm.errors.task)" />
                <p v-if="askForm.errors.reason || askForm.errors.task" class="text-sm text-danger" role="alert">
                    {{ askForm.errors.reason || askForm.errors.task }}
                </p>
                <div class="flex justify-end gap-2">
                    <Button variant="outline" type="button" @click="asking = null">Cancel</Button>
                    <Button type="submit" :disabled="askForm.processing">Send request</Button>
                </div>
            </form>
        </Modal>
    </StaffLayout>
</template>
