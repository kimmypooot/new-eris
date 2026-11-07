<script setup>
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import StaffLayout from '@/Layouts/StaffLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Button from '@/Components/UI/Button.vue';
import Table from '@/Components/UI/Table.vue';
import Badge from '@/Components/UI/Badge.vue';
import EmptyState from '@/Components/UI/EmptyState.vue';
import Icon from '@/Components/UI/Icon.vue';
import Modal from '@/Components/Feedback/Modal.vue';
import TextInput from '@/Components/Forms/TextInput.vue';
import { confirm } from '@/Composables/useDialog';

defineProps({
    schools: { type: Array, required: true },
});

const editing = ref(null);
const formOpen = ref(false);
const form = useForm({ school_name: '', campus: '', address: '' });

const openForm = (school = null) => {
    editing.value = school;
    form.defaults(school ? { school_name: school.school_name, campus: school.campus, address: school.address } : { school_name: '', campus: '', address: '' });
    form.reset();
    form.clearErrors();
    formOpen.value = true;
};

const saveForm = () => {
    const options = { preserveScroll: true, onSuccess: () => (formOpen.value = false) };

    editing.value ? form.put(`/hge/schools/${editing.value.id}`, options) : form.post('/hge/schools', options);
};

const toggle = (school) => router.patch(`/hge/schools/${school.id}/status`, {}, { preserveScroll: true });

const remove = async (school) => {
    const confirmed = await confirm({
        title: `Remove ${school.school_name}${school.campus ? `-${school.campus}` : ''}?`,
        text: 'It moves to the recycle bin and can be restored from there.',
        confirmText: 'Remove',
        tone: 'danger',
    });

    if (confirmed) {
        router.delete(`/hge/schools/${school.id}`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="HGE School Management" />

    <StaffLayout>
        <PageHeader
            title="School Management"
            description="Schools and campuses that submit Latin Honor lists. A school with uploads cannot be removed."
            :breadcrumbs="[{ label: 'Dashboard', href: '/dashboard' }, { label: 'HGE Latin Honor' }, { label: 'School Management' }]"
        >
            <template #actions>
                <Button @click="openForm()">
                    <Icon name="plus" size="sm" />
                    Add school
                </Button>
            </template>
        </PageHeader>

        <Table :empty="schools.length === 0">
            <template #empty>
                <EmptyState icon="building" title="No schools" description="Add the first school." />
            </template>
            <thead>
                <tr>
                    <th scope="col">School</th>
                    <th scope="col">Campus</th>
                    <th scope="col">Address</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="text-right">Uploads</th>
                    <th scope="col" class="text-right">Graduates</th>
                    <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="school in schools" :key="school.id">
                    <td class="font-medium">{{ school.school_name }}</td>
                    <td>{{ school.campus }}</td>
                    <td>{{ school.address }}</td>
                    <td><Badge :tone="school.status === 'active' ? 'success' : 'neutral'">{{ school.status === 'active' ? 'Active' : 'Disabled' }}</Badge></td>
                    <td class="text-right tabular-nums">{{ school.uploads_count }}</td>
                    <td class="text-right tabular-nums">{{ school.graduates_count }}</td>
                    <td class="whitespace-nowrap text-right">
                        <div class="flex items-center justify-end gap-1">
                            <Button variant="ghost" size="sm" @click="openForm(school)">
                                <Icon name="pencil" size="sm" />
                                Edit
                            </Button>
                            <Button variant="ghost" size="sm" @click="toggle(school)">{{ school.status === 'active' ? 'Disable' : 'Enable' }}</Button>
                            <Button v-if="school.uploads_count === 0 && school.graduates_count === 0" variant="ghost" size="sm" @click="remove(school)">
                                <Icon name="trash" size="sm" />
                                Remove
                            </Button>
                        </div>
                    </td>
                </tr>
            </tbody>
        </Table>

        <p class="mt-3 text-sm text-text-muted">{{ schools.length }} schools</p>

        <Modal :open="formOpen" :title="editing ? 'Edit school' : 'Add school'" :tone="editing ? 'primary' : 'success'" icon="building" @close="formOpen = false">
            <form id="hge-school-form" class="space-y-4" @submit.prevent="saveForm">
                <div>
                    <TextInput id="hge-school-name" v-model="form.school_name" label="School name" required :invalid="!!form.errors.school_name" />
                    <p v-if="form.errors.school_name" class="mt-1 text-sm text-danger">{{ form.errors.school_name }}</p>
                </div>
                <div>
                    <TextInput id="hge-school-campus" v-model="form.campus" label="Campus (leave blank if there is one campus)" :invalid="!!form.errors.campus" />
                    <p v-if="form.errors.campus" class="mt-1 text-sm text-danger">{{ form.errors.campus }}</p>
                </div>
                <div>
                    <TextInput id="hge-school-address" v-model="form.address" label="Address" required :invalid="!!form.errors.address" />
                    <p v-if="form.errors.address" class="mt-1 text-sm text-danger">{{ form.errors.address }}</p>
                </div>
            </form>
            <template #footer>
                <Button variant="secondary" @click="formOpen = false">Cancel</Button>
                <Button type="submit" form="hge-school-form" :loading="form.processing">{{ editing ? 'Save changes' : 'Add school' }}</Button>
            </template>
        </Modal>
    </StaffLayout>
</template>
