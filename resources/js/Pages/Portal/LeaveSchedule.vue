<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, useForm, useHttp } from '@inertiajs/vue3';
import PortalLayout from '../../Layouts/PortalLayout.vue';
import PageHeader from '@cscro8/ui/Components/UI/PageHeader.vue';
import Card from '@cscro8/ui/Components/UI/Card.vue';
import DataTable from '@cscro8/ui/Components/UI/DataTable.vue';
import PersonCell from '@cscro8/ui/Components/UI/PersonCell.vue';
import StatusBadge from '@cscro8/ui/Components/UI/StatusBadge.vue';
import ActionButton from '@cscro8/ui/Components/UI/ActionButton.vue';
import Button from '@cscro8/ui/Components/UI/Button.vue';
import Modal from '@cscro8/ui/Components/Feedback/Modal.vue';
import DatePicker from '@cscro8/ui/Components/Forms/DatePicker.vue';
import InputLabel from '@cscro8/ui/Components/Forms/InputLabel.vue';
import InputError from '@cscro8/ui/Components/Forms/InputError.vue';
import Textarea from '@cscro8/ui/Components/Forms/Textarea.vue';
import { confirm } from '@cscro8/ui/Composables/useDialog.js';

// CSC OM No. 59, s. 2026, V.A: each office's forced leave schedule for the year.
const props = defineProps({
    year: { type: Number, required: true },
    rows: { type: Array, required: true },
});

// "Jan 19, 20, 28 · Feb 17, 24": the year is picked above.
const monthNames = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const dates = (row) => {
    const months = new Map();
    for (const date of row.dates) {
        const month = monthNames[Number(date.slice(5, 7)) - 1];
        months.set(month, [...(months.get(month) ?? []), Number(date.slice(8, 10))]);
    }
    return [...months].map(([month, days]) => `${month} ${days.join(', ')}`).join(' · ');
};const status = (row) => (row.approved_at ? 'Approved' : row.schedule_id ? 'For approval' : 'Not scheduled');

// Related details share a cell, so the table wraps instead of scrolling; the hidden columns keep every field in the print and CSV.
const columns = [
    { key: 'employee', label: 'Employee', value: (row) => row.name, hidden: true },
    { key: 'name', label: 'Employee', export: false },
    { key: 'dates', label: 'Proposed dates', value: dates },
    { key: 'coverage', label: 'Service coverage', value: (row) => row.coverage ?? '' },
    { key: 'status', label: 'Status', value: status },
    { key: 'actions', label: '', sortable: false, export: false },
    { key: 'office', label: 'Office', value: (row) => row.office ?? '', hidden: true },
    { key: 'vl_balance', label: 'VL balance', hidden: true },
    { key: 'arrangement', label: 'Work arrangement', value: (row) => (row.arrangement ? `${row.arrangement} days` : ''), hidden: true },
    { key: 'credits', label: 'Credit equivalent', hidden: true },
    { key: 'approving_authority', label: 'Approving authority', value: (row) => row.approving_authority ?? '', hidden: true },
];
// Filters on screen; print and CSV then hold what is shown.
const office = ref('');
const offices = computed(() => [...new Set(props.rows.map((row) => row.office).filter(Boolean))].sort());
const shown = computed(() => (office.value ? props.rows.filter((row) => row.office === office.value) : props.rows));
const changeYear = (value) => router.get('/leave/schedule', { year: value }, { preserveScroll: true });
// The schedule starts in 2027 (OM 59); next year's can be prepared ahead.
const years = computed(() => Array.from({ length: Math.max(props.year, new Date().getFullYear() + 1) - 2026 }, (_, index) => 2027 + index).reverse());

const editing = ref(null);
const form = useForm({ year: props.year, dates: [], coverage: '' });
const open = (row) => {
    editing.value = row;
    form.clearErrors();
    form.year = props.year;
    form.dates = row.dates.length ? [...row.dates] : [''];
    form.coverage = row.coverage ?? '';
};
// The server prices the dates: a day is 1 or 1.25 credits, by its work arrangement.
const http = useHttp({});
const cost = ref(null);
let asked = 0;
watch(
    () => (editing.value ? form.dates.filter(Boolean).join(',') : null),
    async (picked) => {
        const request = ++asked;
        cost.value = null;
        if (picked === null) return;
        const response = await http.transform(() => ({ dates: picked ? picked.split(',') : [] })).post(`/leave/schedule/${editing.value.employee_id}/preview`);
        if (request === asked) cost.value = response;
    },
);
const overLimit = computed(() => cost.value !== null && cost.value.credits > cost.value.limit);
const canAdd = computed(() => form.dates.length < 5 && (cost.value === null || cost.value.credits < cost.value.limit));
const submit = () =>
    form
        .transform((data) => ({ ...data, dates: data.dates.filter(Boolean) }))
        .post(`/leave/schedule/${editing.value.employee_id}`, { preserveScroll: true, onSuccess: () => (editing.value = null) });

const approve = async (row) => {
    if (await confirm({ title: 'Approve this schedule?', text: `${row.name}: ${dates(row)}. They still file CS Form No. 6 for these dates.`, confirmText: 'Approve' })) {
        router.post(`/leave/schedule/entries/${row.schedule_id}/approve`, {}, { preserveScroll: true });
    }
};
const dateError = () => Object.entries(form.errors).find(([key]) => key.startsWith('dates'))?.[1];
</script>

<template>
    <Head title="Forced Leave Schedule" />
    <PortalLayout>
        <div class="space-y-3">
            <PageHeader title="Forced Leave Schedule" description="Plan your office's forced leave for the year. Each employee still files CS Form No. 6 for the scheduled dates.">
                <template #actions>
                    <label class="sr-only" for="schedule-year">Year</label>
                    <select id="schedule-year" :value="year" class="filter-control" @change="changeYear($event.target.value)">
                        <option v-for="option in years" :key="option" :value="option">{{ option }}</option>
                    </select>
                </template>
            </PageHeader>
            <Card>
                <DataTable :key="year" :columns="columns" :rows="shown" :caption="`Forced leave schedule, ${year}`" row-key="employee_id" :export-name="`imis-forced-leave-schedule-${year}`" :numbered="false" empty-text="No one to schedule.">
                    <template v-if="offices.length > 1" #toolbar>
                        <label class="sr-only" for="schedule-office">Office</label>
                        <select id="schedule-office" v-model="office" class="filter-control">
                            <option value="">All offices</option>
                            <option v-for="name in offices" :key="name" :value="name">{{ name }}</option>
                        </select>
                    </template>
                    <template #cell-name="{ row }">
                        <PersonCell :name="row.name" :photo-url="row.photo_url" />
                        <span class="mt-1 block text-xs text-text-muted">{{ [row.office, `VL ${row.vl_balance}`].filter(Boolean).join(' · ') }}</span>
                    </template>
                    <template #cell-dates="{ row }">
                        {{ dates(row) }}
                        <span v-if="row.dates.length" class="block text-xs text-text-muted">{{ row.credits }} {{ row.credits === 1 ? 'credit' : 'credits' }} · {{ row.arrangement }} days</span>
                    </template>
                    <template #cell-status="{ row }">
                        <StatusBadge :status="row.approved_at ? 'active' : row.schedule_id ? 'warning' : 'draft'" :label="status(row)" />
                        <span v-if="row.approving_authority" class="mt-1 block text-xs text-text-muted">Approver: {{ row.approving_authority }}</span>
                    </template>
                    <template #cell-actions="{ row }">
                        <ActionButton v-if="row.can_enter" icon="pencil" :label="`Schedule ${row.name}`" @click="open(row)" />
                        <ActionButton v-if="row.can_approve" icon="check" tone="success" :label="`Approve ${row.name}'s schedule`" @click="approve(row)" />
                    </template>
                </DataTable>
            </Card>
        </div>

        <Modal :open="editing !== null" title="Forced leave dates" icon="calendar" @close="editing = null">
            <form id="forced-leave-form" class="space-y-3" @submit.prevent="submit">
                <p v-if="editing" class="text-sm text-text">{{ editing.name }}, {{ year }}. Clear every date to remove the schedule.</p>
                <fieldset class="space-y-2">
                    <legend class="text-sm font-medium text-text">Proposed dates</legend>
                    <div v-for="(date, index) in form.dates" :key="index" class="flex items-center gap-2">
                        <DatePicker :id="`forced-date-${index}`" v-model="form.dates[index]" type="date" :aria-label="`Date ${index + 1}`" class="w-48" />
                        <ActionButton icon="close" tone="danger" :label="`Remove date ${index + 1}`" @click="form.dates.splice(index, 1)" />
                    </div>
                    <p v-if="cost" class="text-sm tabular-nums" :class="overLimit ? 'text-danger-fg' : 'text-text-muted'" role="status">
                        {{ cost.credits }} of {{ cost.limit }} credits<template v-if="overLimit">: remove a date</template>
                    </p>
                    <Button v-if="canAdd" variant="secondary" icon="plus" @click="form.dates.push('')">Add a date</Button>
                    <InputError :message="dateError()" />
                </fieldset>
                <div>
                    <InputLabel for="forced-coverage">Service coverage (who covers the work)</InputLabel>
                    <Textarea id="forced-coverage" v-model="form.coverage" class="mt-1" />
                    <InputError :message="form.errors.coverage" />
                </div>
            </form>
            <template #footer>
                <Button variant="secondary" icon="close" @click="editing = null">Cancel</Button>
                <Button type="submit" form="forced-leave-form" :loading="form.processing" :disabled="overLimit">Save</Button>
            </template>
        </Modal>
    </PortalLayout>
</template>
