<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import Card from '@cscro8/ui/Components/UI/Card.vue';
import DataTable from '@cscro8/ui/Components/UI/DataTable.vue';
import Button from '@cscro8/ui/Components/UI/Button.vue';
import ActionButton from '@cscro8/ui/Components/UI/ActionButton.vue';
import StatusBadge from '@cscro8/ui/Components/UI/StatusBadge.vue';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';
import Select from '@cscro8/ui/Components/Forms/Select.vue';
import TextInput from '@cscro8/ui/Components/Forms/TextInput.vue';
import Checkbox from '@cscro8/ui/Components/Forms/Checkbox.vue';
import RecordModal from '../Admin/RecordModal.vue';
import { confirm } from '@cscro8/ui/Composables/useDialog.js';


/**
 * Directory of Government Agencies in Region VIII: each agency with its
 * head and HRMO contacts. Add / Edit in a modal (contacts are a repeater).
 */
const props = defineProps({
    agencies: { type: Array, required: true },
    fieldOffices: { type: Array, required: true },
    sectors: { type: Array, required: true },
    statusOptions: { type: Array, required: true },
    canManage: { type: Boolean, required: true },
    /** The office a field-office editor keeps (null for everyone else). */
    ownOfficeId: { type: Number, default: null },
});

const canAdd = computed(() => props.canManage || props.ownOfficeId !== null);
const canEdit = (agency) => props.canManage || (props.ownOfficeId !== null && agency.organizational_unit_id === props.ownOfficeId);

const officeFilter = ref('');
const sectorFilter = ref('');

const officeName = (agency) => agency.organizational_unit?.short_name ?? agency.organizational_unit?.name ?? '';
const contactsOf = (agency, role) => agency.contacts.filter((contact) => contact.role === role && contact.is_current);
const contactText = (contact) => [contact.name, contact.position_title, contact.contact_nos, contact.emails].filter(Boolean).join(' ');

const rows = computed(() =>
    props.agencies.filter(
        (agency) =>
            (!officeFilter.value || String(agency.organizational_unit_id) === officeFilter.value) &&
            (!sectorFilter.value || agency.sector === sectorFilter.value),
    ),
);


const columns = [
    { key: 'actions', label: 'Action', sortable: false, export: false, width: '6rem' },
    { key: 'office', label: 'FO/SO', value: officeName, hidden: true },
    { key: 'sector', label: 'Sector', hidden: true },
    { key: 'name', label: 'Agency' },
    { key: 'contact_no', label: 'Agency Contact No.', value: (agency) => agency.contact_no ?? '' },
    { key: 'head', label: 'Agency Head', value: (agency) => contactsOf(agency, 'head').map(contactText).join('; ') },
    { key: 'hrmo', label: 'HRMO', value: (agency) => contactsOf(agency, 'hrmo').map(contactText).join('; ') },
];

const fields = computed(() => [
    { key: 'organizational_unit_id', label: 'CSC Field Office', type: 'select', options: [...(props.canManage ? [{ value: '', label: '—' }] : []), ...props.fieldOffices.filter((o) => props.canManage || o.id === props.ownOfficeId).map((o) => ({ value: o.id, label: o.name }))] },
    { key: 'sector', label: 'Sector', type: 'select', required: true, options: props.sectors },
    { key: 'name', label: 'Agency', required: true, span: 'full' },
    { key: 'contact_no', label: 'Agency contact no.' },
    { key: 'status', label: 'Status', type: 'select', required: true, options: props.statusOptions },
]);
const defaults = { organizational_unit_id: props.ownOfficeId ?? '', sector: props.sectors[0].value, name: '', contact_no: '', status: 'active', contacts: [] };
const nullable = ['organizational_unit_id', 'contact_no'];
const blankContact = (role) => ({ role, name: '', position_title: '', contact_nos: '', emails: '', is_current: true });
const roleOptions = [{ value: 'head', label: 'Agency Head' }, { value: 'hrmo', label: 'HRMO' }];

const modalOpen = ref(false);
const editing = ref(null);

const openAdd = () => {
    editing.value = null;
    modalOpen.value = true;
};
const openEdit = (agency) => {
    editing.value = JSON.parse(JSON.stringify(agency));
    modalOpen.value = true;
};
const remove = async (agency) => {
    const confirmed = await confirm({
        title: `Delete ${agency.name}?`,
        text: 'The agency and all of its contacts are removed. This cannot be undone.',
        tone: 'danger',
        confirmText: 'Delete',
    });

    if (confirmed) router.delete(`/admin/agencies/${agency.id}`, { preserveScroll: true });
};
</script>

<template>
    <div>

    <Card title="Directory of Government Agencies in Region VIII" icon="building">
        <template v-if="canAdd" #actions>
            <Button variant="success" class="rounded-full" @click="openAdd"><Icon name="plus" size="sm" />Add Government Agency</Button>
        </template>

        <div class="mb-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <Select id="agency-filter-office" v-model="officeFilter" aria-label="Filter by CSC field office" :options="[{ value: '', label: 'All CSC field offices' }, ...fieldOffices.map((o) => ({ value: String(o.id), label: o.name }))]" />
            <Select id="agency-filter-sector" v-model="sectorFilter" aria-label="Filter by sector" :options="[{ value: '', label: 'All sectors' }, ...sectors]" />
        </div>

        <DataTable :columns="columns" :rows="rows" caption="Government agencies" export-name="imis-agency-directory">
            <template #cell-actions="{ row }">
                <div class="flex gap-1">
                    <ActionButton v-if="canEdit(row)" icon="pencil" :label="`Edit ${row.name}`" @click="openEdit(row)" />
                    <ActionButton v-if="canManage" icon="trash" tone="danger" :label="`Delete ${row.name}`" @click="remove(row)" />
                </div>
            </template>
            <template #cell-name="{ row }">
                <span class="break-words font-medium">{{ row.name }}</span>
                <StatusBadge v-if="row.status !== 'active'" :status="row.status" class="ml-1" />
                <div class="text-xs text-text-muted">{{ [officeName(row), row.sector].filter(Boolean).join(" · ") }}</div>
            </template>
            <template #cell-contact_no="{ row }"><span class="break-words">{{ row.contact_no || '—' }}</span></template>
            <template v-for="role in ['head', 'hrmo']" :key="role" #[`cell-${role}`]="{ row }">
                <div v-for="contact in contactsOf(row, role)" :key="contact.id" class="mb-1">
                    <div>{{ contact.name }}</div>
                    <div class="break-all text-xs text-text-muted">{{ [contact.position_title, contact.contact_nos, contact.emails].filter(Boolean).join(' · ') }}</div>
                </div>
                <span v-if="!contactsOf(row, role).length" class="text-text-muted">—</span>
            </template>
        </DataTable>
    </Card>

    <RecordModal
        :open="modalOpen"
        noun="Government Agency"
        :record="editing"
        :fields="fields"
        :defaults="defaults"
        :nullable="nullable"
        store-url="/agencies"
        :update-url="(agency) => `/agencies/${agency.id}`"
        size="xl"
        @close="modalOpen = false"
    >
        <template #default="{ form }">
            <h3 class="mt-4 text-sm font-semibold">Contacts</h3>
            <div v-for="(contact, index) in form.contacts" :key="index" class="mt-2 rounded-lg border border-border p-3">
                <div class="grid gap-3 sm:grid-cols-3">
                    <Select :id="`agency-contact-${index}-role`" v-model="contact.role" :aria-label="`Contact ${index + 1} role`" :options="roleOptions" />
                    <TextInput :id="`agency-contact-${index}-name`" v-model="contact.name" :aria-label="`Contact ${index + 1} name`" placeholder="Name" />
                    <TextInput :id="`agency-contact-${index}-position_title`" v-model="contact.position_title" :aria-label="`Contact ${index + 1} position`" placeholder="Position title" />
                    <TextInput :id="`agency-contact-${index}-contact_nos`" v-model="contact.contact_nos" :aria-label="`Contact ${index + 1} phone`" placeholder="Contact no(s)." />
                    <TextInput :id="`agency-contact-${index}-emails`" v-model="contact.emails" :aria-label="`Contact ${index + 1} emails`" placeholder="Email(s), separated by ;" class="sm:col-span-2" />
                </div>
                <p v-if="form.errors[`contacts.${index}.name`]" class="mt-1 text-sm text-danger-fg">{{ form.errors[`contacts.${index}.name`] }}</p>
                <div class="mt-2 flex items-center justify-between">
                    <Checkbox :id="`agency-contact-${index}-current`" v-model="contact.is_current" label="Current (untick to keep as history)" />
                    <Button variant="secondary" type="button" @click="form.contacts.splice(index, 1)">Remove</Button>
                </div>
            </div>
            <div class="mt-3 flex gap-2">
                <Button variant="secondary" type="button" @click="form.contacts.push(blankContact('head'))">+ Head</Button>
                <Button variant="secondary" type="button" @click="form.contacts.push(blankContact('hrmo'))">+ HRMO</Button>
            </div>
        </template>
    </RecordModal>
    </div>
</template>
