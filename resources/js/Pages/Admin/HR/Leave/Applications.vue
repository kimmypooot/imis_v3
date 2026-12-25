<script setup>
import DatePicker from '@cscro8/ui/Components/Forms/DatePicker.vue';
import { ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../../Layouts/AdminLayout.vue';
import PageHeader from '@cscro8/ui/Components/UI/PageHeader.vue';
import Card from '@cscro8/ui/Components/UI/Card.vue';
import DataTable from '@cscro8/ui/Components/UI/DataTable.vue';
import StatusBadge from '@cscro8/ui/Components/UI/StatusBadge.vue';
import PersonCell from '@cscro8/ui/Components/UI/PersonCell.vue';
import ActionButton from '@cscro8/ui/Components/UI/ActionButton.vue';
import Button from '@cscro8/ui/Components/UI/Button.vue';
import Modal from '@cscro8/ui/Components/Feedback/Modal.vue';
import InputLabel from '@cscro8/ui/Components/Forms/InputLabel.vue';
import InputError from '@cscro8/ui/Components/Forms/InputError.vue';
import HelperText from '@cscro8/ui/Components/Forms/HelperText.vue';
import FileInput from '@cscro8/ui/Components/Forms/FileInput.vue';
import Textarea from '@cscro8/ui/Components/Forms/Textarea.vue';
import RecallOrderFields from '../../../../Components/HR/RecallOrderFields.vue';
import { formatCalendarDate } from '../../../../Utils/datetime';
import { leaveDates, leaveStatusTones } from '../../../../Components/HR/leaveStatus';

defineOptions({ layout: AdminLayout });

/**
 * HR-6b: every leave application (legacy hrd/applications.php), by year
 * and status. Each opens its own page (opening one is on the access trail).
 */
const props = defineProps({
    filters: { type: Object, required: true },
    statusOptions: { type: Array, required: true },
    applications: { type: Array, required: true },
    canDecide: { type: Boolean, default: false },
    canRecall: { type: Boolean, default: false },
});

// Leave decided on paper: HRD records what the authorized official decided on the returned form.
const deciding = ref(null);
const decision = useForm({ decision: 'approved', remarks: '', days_with_pay: '', scan: null });
const openDecision = (row) => {
    deciding.value = row;
    decision.reset();
    decision.clearErrors();
};
const submitDecision = () => decision.post(`/admin/hr/leave/applications/${deciding.value.id}/decision`, { forceFormData: true, preserveScroll: true, onSuccess: () => (deciding.value = null) });
const awaiting = (row) => row.on_paper && row.status === 'for_review';

// An approved leave can be recalled from a date: the days from then on are given back to the credits.
const recalling = ref(null);
const recall = useForm({ effective_date: '', reason: '', scan: null, service_exigency: false, required_work: '', why_not_deferred: '', issuing_authority: '' });
const openRecall = (row) => {
    recalling.value = row;
    recall.reset();
    recall.clearErrors();
    recall.effective_date = new Date().toISOString().slice(0, 10);
};
const submitRecall = () => recall.post(`/admin/hr/leave/applications/${recalling.value.id}/recall`, { forceFormData: true, preserveScroll: true, onSuccess: () => (recalling.value = null) });
const recallable = (row) => row.status === 'approved';

// An employee's request to cancel an approved leave: HRD approve (from the date, which they can change) or reject it.
const deciding2 = ref(null);
const cancelDecision = useForm({ decision: 'approved', effective_date: '', remarks: '' });
const openCancellation = (row) => {
    deciding2.value = row;
    cancelDecision.reset();
    cancelDecision.clearErrors();
    cancelDecision.effective_date = row.cancellation_request.effective_date;
};
const submitCancellation = () => cancelDecision.post(`/admin/hr/leave/cancellations/${deciding2.value.cancellation_request.id}/decision`, { preserveScroll: true, onSuccess: () => (deciding2.value = null) });

const apply = (changes) => {
    const query = { ...props.filters, ...changes };
    router.get('/admin/hr/leave/applications', Object.fromEntries(Object.entries(query).filter(([, value]) => value !== null && value !== '')), { preserveScroll: true });
};

const years = Array.from({ length: 6 }, (_, index) => new Date().getFullYear() + 1 - index);

const columns = [
    { key: 'reference_number', label: 'Reference' },
    { key: 'name', label: 'Employee' },
    { key: 'type_name', label: 'Type of leave' },
    { key: 'date_from', label: 'Dates', value: (row) => leaveDates(row, formatCalendarDate) },
    { key: 'days', label: 'Credits', align: 'right' },
    { key: 'status_label', label: 'Status' },
    { key: 'actions', label: '', sortable: false },
];

</script>

<template>
    <Head title="Leave Applications" />

    <PageHeader title="Leave Applications" :breadcrumbs="[{ label: 'Human Resources', href: '/admin/hr' }, { label: 'Leave Applications' }]">
        <template #actions>
            <label class="sr-only" for="apps-year">Year</label>
            <select id="apps-year" :value="filters.year" class="filter-control" @change="apply({ year: $event.target.value })">
                <option value="all">All years</option>
                <option v-for="year in years" :key="year" :value="year">{{ year }}</option>
            </select>
            <label class="sr-only" for="apps-status">Status</label>
            <select id="apps-status" :value="filters.status ?? ''" class="filter-control" @change="apply({ status: $event.target.value || null })">
                <option value="">All statuses</option>
                <option v-for="option in statusOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
            </select>
        </template>
    </PageHeader>

    <Card :title="filters.year === 'all' ? 'Applications — all years' : `Applications — ${filters.year}`" icon="clipboard">
        <DataTable :columns="columns" :rows="applications" caption="Leave applications" :export-name="`imis-leave-applications-${filters.year}`" empty-text="No applications.">
            <template #cell-reference_number="{ row }">
                <Link :href="`/leave/applications/${row.id}`" class="font-medium text-link hover:underline">{{ row.reference_number }}</Link>
            </template>
            <template #cell-name="{ row }">
                <PersonCell :name="row.name" :photo-url="row.photo_url" :subtitle="row.office" />
            </template>
            <template #cell-date_from="{ row }">{{ leaveDates(row, formatCalendarDate) }}</template>
            <template #cell-status_label="{ row }">
                <StatusBadge :status="leaveStatusTones[row.status]" :label="row.status_label" />
                <span v-if="row.cancellation_request" class="mt-1 block text-xs font-medium text-warning-fg">Cancellation requested</span>
            </template>
            <template #cell-actions="{ row }">
                <ActionButton v-if="canDecide && awaiting(row)" icon="checkCircle" :label="`Record the decision on ${row.reference_number}`" @click="openDecision(row)" />
                <ActionButton v-if="canDecide && row.cancellation_request" icon="clock" :label="`Decide the cancellation of ${row.reference_number}`" @click="openCancellation(row)" />
                <ActionButton v-if="canRecall && recallable(row)" icon="restore" :label="`Recall ${row.reference_number}`" @click="openRecall(row)" />
            </template>
        </DataTable>
    </Card>

    <Modal :open="deciding2 !== null" title="Cancellation request" tone="danger" @close="deciding2 = null">
        <form id="cancel-decision-form" class="space-y-3" @submit.prevent="submitCancellation">
            <p v-if="deciding2" class="text-sm text-text">{{ deciding2.reference_number }}, {{ deciding2.name }}: {{ deciding2.type_name }}, {{ leaveDates(deciding2, formatCalendarDate) }}.</p>
            <p v-if="deciding2" class="rounded-md bg-surface-muted px-3 py-2 text-sm text-text"><strong>Asks to cancel from {{ formatCalendarDate(deciding2.cancellation_request.effective_date) }}:</strong> {{ deciding2.cancellation_request.reason }}</p>
            <fieldset>
                <legend class="sr-only">Decision</legend>
                <div class="flex gap-x-5">
                    <label class="inline-flex items-center gap-2 text-sm text-text"><input v-model="cancelDecision.decision" type="radio" value="approved" class="h-4 w-4 border-border-strong text-link focus:ring-2 focus:ring-focus-ring" />Approve</label>
                    <label class="inline-flex items-center gap-2 text-sm text-text"><input v-model="cancelDecision.decision" type="radio" value="rejected" class="h-4 w-4 border-border-strong text-link focus:ring-2 focus:ring-focus-ring" />Reject</label>
                </div>
                <InputError :message="cancelDecision.errors.decision" />
            </fieldset>
            <div v-if="cancelDecision.decision === 'approved'">
                <InputLabel for="cancel-decision-date">Cancel from</InputLabel>
                <DatePicker id="cancel-decision-date" v-model="cancelDecision.effective_date" type="date" clearable class="w-48" />
                <HelperText>The days from this date are taken off the leave and their credits go back to the employee.</HelperText>
                <InputError :message="cancelDecision.errors.effective_date" />
            </div>
            <div>
                <InputLabel for="cancel-decision-remarks">{{ cancelDecision.decision === 'rejected' ? 'Reason' : 'Remarks (optional)' }}</InputLabel>
                <Textarea id="cancel-decision-remarks" v-model="cancelDecision.remarks" class="mt-1" :required="cancelDecision.decision === 'rejected'" />
                <InputError :message="cancelDecision.errors.remarks" />
            </div>
        </form>
        <template #footer>
            <Button variant="secondary" icon="close" @click="deciding2 = null">Cancel</Button>
            <Button type="submit" form="cancel-decision-form" :variant="cancelDecision.decision === 'approved' ? 'success' : 'danger'" :loading="cancelDecision.processing">{{ cancelDecision.decision === 'approved' ? 'Approve the cancellation' : 'Reject' }}</Button>
        </template>
    </Modal>

    <Modal :open="recalling !== null" title="Recall an approved leave" tone="danger" @close="recalling = null">
        <form id="leave-recall-form" class="space-y-3" @submit.prevent="submitRecall">
            <p v-if="recalling" class="text-sm text-text">{{ recalling.reference_number }}, {{ recalling.name }}: {{ recalling.type_name }}, {{ leaveDates(recalling, formatCalendarDate) }}.</p>
            <p class="rounded-md bg-surface-muted px-3 py-2 text-xs text-text-muted">The days from the recall date on come off the leave and their credits go back to the employee's card. The days already taken stay. Recalled from the first day, the whole leave is recalled. Without pay days are given up first.</p>
            <div>
                <InputLabel for="recall-date" required>Recalled from</InputLabel>
                <DatePicker id="recall-date" v-model="recall.effective_date" type="date" required class="w-48" />
                <InputError :message="recall.errors.effective_date" />
            </div>
            <div>
                <InputLabel for="recall-reason" required>Reason</InputLabel>
                <Textarea id="recall-reason" v-model="recall.reason" class="mt-1" required />
                <InputError :message="recall.errors.reason" />
            </div>
            <RecallOrderFields :form="recall" />
            <div>
                <InputLabel for="recall-scan">Scan of the signed recall (optional)</InputLabel>
                <FileInput id="recall-scan" v-model="recall.scan" class="mt-1" accept="application/pdf,image/jpeg,image/png" :max-size-mb="10" :invalid="!!recall.errors.scan" hint="PDF, JPG or PNG, up to 10 MB." />
                <InputError :message="recall.errors.scan" />
            </div>
        </form>
        <template #footer>
            <Button variant="secondary" icon="close" @click="recalling = null">Cancel</Button>
            <Button type="submit" form="leave-recall-form" variant="danger" :loading="recall.processing">Recall the leave</Button>
        </template>
    </Modal>

    <Modal :open="deciding !== null" title="Record the decision" tone="success" @close="deciding = null">
        <form id="leave-decision-form" class="space-y-3" @submit.prevent="submitDecision">
            <p v-if="deciding" class="text-sm text-text">{{ deciding.reference_number }}, {{ deciding.name }}: {{ deciding.type_name }}, {{ deciding.working_days }} working day(s), {{ deciding.days }} credit(s) to charge.</p>
            <fieldset>
                <legend class="sr-only">What the authorized official decided</legend>
                <div class="flex flex-wrap gap-x-5 gap-y-2">
                    <label v-for="option in [['approved', 'Approved'], ['disapproved', 'Disapproved'], ['cancelled', 'Withdrawn by the employee']]" :key="option[0]" class="inline-flex items-center gap-2 text-sm text-text">
                        <input v-model="decision.decision" type="radio" :value="option[0]" class="h-4 w-4 border-border-strong text-link focus:ring-2 focus:ring-focus-ring" />
                        {{ option[1] }}
                    </label>
                </div>
                <InputError :message="decision.errors.decision" />
            </fieldset>
            <div v-if="decision.decision === 'approved'">
                <InputLabel for="decision-with-pay">Days with pay (optional)</InputLabel>
                <input id="decision-with-pay" v-model="decision.days_with_pay" type="number" step="0.001" min="0" :max="deciding?.days" class="form-control mt-1 block w-40 px-3 py-2" aria-describedby="decision-with-pay-hint" />
                <HelperText id="decision-with-pay-hint">As written in 7.C of the form. Leave empty for as many as the credits allow; the rest is without pay. Credits are charged now.</HelperText>
                <InputError :message="decision.errors.days_with_pay" />
            </div>
            <div v-if="decision.decision !== 'cancelled'">
                <InputLabel for="decision-remarks">{{ decision.decision === 'disapproved' ? 'Reason written on the form' : 'Remarks (optional)' }}</InputLabel>
                <Textarea id="decision-remarks" v-model="decision.remarks" class="mt-1" :required="decision.decision === 'disapproved'" />
                <InputError :message="decision.errors.remarks" />
            </div>
            <div>
                <InputLabel for="decision-scan">Scan of the signed form (optional)</InputLabel>
                <FileInput id="decision-scan" v-model="decision.scan" class="mt-1" accept="application/pdf,image/jpeg,image/png" :max-size-mb="10" :invalid="!!decision.errors.scan" hint="PDF, JPG or PNG, up to 10 MB. The employee and HR can open it." />
                <InputError :message="decision.errors.scan" />
            </div>
        </form>
        <template #footer>
            <Button variant="secondary" icon="close" @click="deciding = null">Cancel</Button>
            <Button type="submit" form="leave-decision-form" :variant="decision.decision === 'approved' ? 'success' : 'danger'" :loading="decision.processing">Record</Button>
        </template>
    </Modal>
</template>
