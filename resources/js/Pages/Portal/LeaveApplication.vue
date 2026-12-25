<script setup>
import DatePicker from '@cscro8/ui/Components/Forms/DatePicker.vue';
import InputLabel from '@cscro8/ui/Components/Forms/InputLabel.vue';
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import PortalLayout from '../../Layouts/PortalLayout.vue';
import PageHeader from '@cscro8/ui/Components/UI/PageHeader.vue';
import Card from '@cscro8/ui/Components/UI/Card.vue';
import StatusBadge from '@cscro8/ui/Components/UI/StatusBadge.vue';
import Button from '@cscro8/ui/Components/UI/Button.vue';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';
import Textarea from '@cscro8/ui/Components/Forms/Textarea.vue';
import FileInput from '@cscro8/ui/Components/Forms/FileInput.vue';
import InputError from '@cscro8/ui/Components/Forms/InputError.vue';
import HelperText from '@cscro8/ui/Components/Forms/HelperText.vue';
import ApprovalTrail from '@cscro8/ui/Components/UI/ApprovalTrail.vue';
import Modal from '@cscro8/ui/Components/Feedback/Modal.vue';
import { confirm } from '@cscro8/ui/Composables/useDialog.js';
import RecallOrderFields from '../../Components/HR/RecallOrderFields.vue';
import { formatCalendarDate, formatDateTime } from '../../Utils/datetime';
import { leaveActionTones, leaveDates, leaveStatusTones } from '../../Components/HR/leaveStatus';

defineOptions({ layout: PortalLayout });

/**
 * HR-6b: one leave application — for the employee, its approvers and HR.
 * Shows the details, every step of the approval chain (all rounds), and,
 * when the waiting step is yours, what you can do with it.
 */
const props = defineProps({
    application: { type: Object, required: true },
    steps: { type: Array, required: true },
    isOwn: { type: Boolean, required: true },
    canUpdate: { type: Boolean, required: true },
    canRequestCancellation: { type: Boolean, default: false },
    canRecall: { type: Boolean, default: false },
    action: { type: Object, default: null },
    trail: { type: Object, required: true },
});

const rounds = computed(() => [...new Set(props.steps.map((step) => step.round))].sort((a, b) => b - a));
const stepsOf = (round) => props.steps.filter((step) => step.round === round);

const form = useForm({ action: props.action?.options[0]?.value ?? '', remarks: '', days_with_pay: '' });
const chosen = computed(() => props.action?.options.find((option) => option.value === form.action) ?? null);
const submit = () => form.post(`/leave/approvals/steps/${props.action.step_id}`, { preserveScroll: true, });

const cancel = async () => {
    if (await confirm({ title: `Cancel ${props.application.reference_number}?`, text: 'It is withdrawn; you can file a new one.', tone: 'danger', confirmText: 'Cancel application' })) {
        router.post(`/my/leave/applications/${props.application.id}/cancel`, {}, { preserveScroll: true });
    }
};

// HRD recall an approved leave from a date: the days from then on go back to the credits.
const recallOpen = ref(false);
const recall = useForm({ effective_date: '', reason: '', scan: null, service_exigency: false, required_work: '', why_not_deferred: '', issuing_authority: '' });
const openRecall = () => {
    recall.reset();
    recall.clearErrors();
    recall.effective_date = new Date().toISOString().slice(0, 10);
    recallOpen.value = true;
};
const submitRecall = () => recall.post(`/admin/hr/leave/applications/${props.application.id}/recall`, { forceFormData: true, preserveScroll: true, onSuccess: () => (recallOpen.value = false) });

// An approved leave can be cancelled only if HRD agree: the request says from when and why.
const cancelOpen = ref(false);
const cancellation = useForm({ effective_date: '', reason: '' });
const openCancellation = () => {
    cancellation.reset();
    cancellation.clearErrors();
    cancellation.effective_date = new Date().toISOString().slice(0, 10) > props.application.date_from ? new Date().toISOString().slice(0, 10) : props.application.date_from;
    cancelOpen.value = true;
};
const sendCancellation = () => cancellation.post(`/my/leave/applications/${props.application.id}/cancellation`, { preserveScroll: true, onSuccess: () => (cancelOpen.value = false) });
const withdrawCancellation = async () => {
    if (await confirm({ title: 'Withdraw your request?', text: 'The leave stands as approved.', confirmText: 'Withdraw request' })) {
        router.post(`/my/leave/cancellations/${props.application.cancellation_request.id}/withdraw`, {}, { preserveScroll: true });
    }
};

const days = (value) => Number(value ?? 0).toLocaleString(undefined, { maximumFractionDigits: 3 });
</script>

<template>
    <Head :title="`Leave ${application.reference_number}`" />

    <PageHeader
        :title="`${application.type_name} — ${application.reference_number}`"
        :breadcrumbs="isOwn ? [{ label: 'Home', href: '/dashboard' }, { label: 'My Leave Applications', href: '/my/leave/applications' }, { label: application.reference_number }] : [{ label: 'Home', href: '/dashboard' }, ...(application.on_paper ? [] : [{ label: 'Leave Approvals', href: '/leave/approvals' }]), { label: application.reference_number }]"
    >
        <template #actions>
            <Button :variant="application.on_paper && application.status === 'for_review' ? 'primary' : 'secondary'" :href="`/leave/applications/${application.id}/form`" external>
                <Icon name="printer" size="sm" />{{ application.on_paper && application.status === 'for_review' ? 'Print CS Form No. 6' : 'CS Form No. 6' }}
            </Button>
            <Button variant="secondary" :href="`/leave/applications/${application.id}/form.xlsx`" external>
                <Icon name="download" size="sm" />Excel
            </Button>
            <Button v-if="canUpdate && application.status === 'returned'" :href="`/my/leave/apply?resubmit=${application.id}`">
                <Icon name="pencil" size="sm" />Correct and resubmit
            </Button>
            <Button v-if="canRecall" variant="danger" icon="restore" @click="openRecall">Recall</Button>
            <!-- One cancel button: before a decision it withdraws the application; once approved it asks HRD to cancel. -->
            <Button v-if="canUpdate || canRequestCancellation" variant="danger" icon="close" @click="canUpdate ? cancel() : openCancellation()">Cancel application</Button>
        </template>
    </PageHeader>

    <!-- Where it is now: filed, each approver in turn, the decision. -->
    <Card class="mb-3" title="Where it is" icon="activity">
        <ApprovalTrail :trail="trail" label="Approval progress" />
    </Card>

    <div class="grid gap-3 xl:grid-cols-3">
        <div class="space-y-3 xl:col-span-2">
            <p v-if="application.deemed_approved" class="rounded-md border border-warning-border bg-warning-bg px-3 py-2 text-sm text-text">
                <strong>Deemed approved:</strong> this application has waited {{ application.waiting_working_days }} working days without action. Under Sec. 49, Rule XVI of the
                Omnibus Rules on Leave, an application not acted on within 5 working days is deemed approved. Act on it now.
            </p>
            <div v-if="application.cancellation_request" class="rounded-md border border-warning-border bg-warning-bg px-3 py-3 text-sm text-text" role="status">
                <p><strong>Cancellation requested</strong> from {{ formatCalendarDate(application.cancellation_request.effective_date) }}. The leave stands until HRD approve it.</p>
                <p class="mt-1 whitespace-pre-line text-text-muted">{{ application.cancellation_request.reason }}</p>
                <Button v-if="isOwn" class="mt-2" size="sm" variant="secondary" @click="withdrawCancellation">Withdraw the request</Button>
            </div>
            <Card title="Application" icon="clipboard">
                <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                    <div><dt class="text-text-muted">Employee</dt><dd class="mt-0.5 font-medium text-text">{{ application.name }}<span v-if="application.office" class="font-normal text-text-muted"> · {{ application.office }}</span></dd></div>
                    <div><dt class="text-text-muted">Status</dt><dd class="mt-0.5"><StatusBadge :status="leaveStatusTones[application.status]" :label="application.status_label" /></dd></div>
                    <div><dt class="text-text-muted">Type of leave</dt><dd class="mt-0.5 font-medium text-text">{{ application.type_name }}</dd></div>
                    <div><dt class="text-text-muted">Dates</dt><dd class="mt-0.5 text-text">{{ leaveDates(application, formatCalendarDate) }}</dd></div>
                    <div v-if="application.detail_label"><dt class="text-text-muted">Details</dt><dd class="mt-0.5 text-text">{{ application.detail_label }}<template v-if="application.detail_text">: {{ application.detail_text }}</template></dd></div>
                    <div v-if="application.is_emergency"><dt class="text-text-muted">Filing</dt><dd class="mt-0.5 text-text">Emergency: filed upon return</dd></div>
                    <div v-if="application.event_date"><dt class="text-text-muted">{{ application.event_label || 'Date' }}</dt><dd class="mt-0.5 text-text">{{ formatCalendarDate(application.event_date) }}</dd></div>
                    <div v-if="application.late_reason" class="sm:col-span-2"><dt class="text-text-muted">Why it was filed late</dt><dd class="mt-0.5 whitespace-pre-line text-text">{{ application.late_reason }}</dd></div>
                    <div><dt class="text-text-muted">Commutation</dt><dd class="mt-0.5 text-text">{{ application.commutation_requested ? 'Requested' : 'Not requested' }}</dd></div>
                    <div v-if="application.status === 'approved'" class="sm:col-span-2">
                        <dt class="text-text-muted">Approved for</dt>
                        <dd class="mt-0.5 text-text">{{ days(application.days_with_pay) }} day(s) with pay<template v-if="application.days_without_pay > 0">, {{ days(application.days_without_pay) }} without pay</template><template v-if="application.charges && Object.keys(application.charges).length > 1"> (charged to {{ Object.entries(application.charges).map(([code, charged]) => code + ' ' + days(charged)).join(', ') }})</template></dd>
                    </div>
                    <div v-if="application.remarks" class="sm:col-span-2"><dt class="text-text-muted">Remarks</dt><dd class="mt-0.5 whitespace-pre-line text-text">{{ application.remarks }}</dd></div>
                    <div v-if="application.recalled_at" class="sm:col-span-2">
                        <dt class="text-text-muted">Recalled</dt>
                        <dd class="mt-0.5 text-text">
                            From {{ formatCalendarDate(application.recall_from) }}, recorded by {{ application.recalled_by }} on {{ formatDateTime(application.recalled_at) }}.
                            <span class="block whitespace-pre-line">{{ application.recall_reason }}</span>
                            <span v-if="application.recall_order" class="block whitespace-pre-line text-sm text-text-muted">Service exigency, ordered by {{ application.recall_order.issuing_authority }}. Required work: {{ application.recall_order.required_work }} Why not deferred: {{ application.recall_order.why_not_deferred }}</span>
                            <span v-if="application.recalled_days" class="block text-sm text-text-muted">{{ days(application.recalled_days) }} credit(s) given back.</span>
                            <a v-if="application.has_recall_scan" :href="`/leave/applications/${application.id}/recall-scan`" target="_blank" rel="noopener" class="block text-link hover:underline">{{ application.recall_scan_name }}</a>
                        </dd>
                    </div>
                    <div v-if="application.has_scan" class="sm:col-span-2">
                        <dt class="text-text-muted">Signed form</dt>
                        <dd class="mt-0.5"><a :href="`/leave/applications/${application.id}/scan`" target="_blank" rel="noopener" class="text-link hover:underline">{{ application.scan_name }}</a></dd>
                    </div>
                    <div v-if="application.has_attachment" class="sm:col-span-2">
                        <dt class="text-text-muted">Supporting document</dt>
                        <dd class="mt-0.5"><a :href="`/leave/applications/${application.id}/attachment`" target="_blank" rel="noopener" class="text-link hover:underline">{{ application.attachment_name }}</a></dd>
                    </div>
                    <div v-if="application.has_clearance" class="sm:col-span-2">
                        <dt class="text-text-muted">Clearance (money, property and work accountabilities)</dt>
                        <dd class="mt-0.5"><a :href="`/leave/applications/${application.id}/clearance`" target="_blank" rel="noopener" class="text-link hover:underline">{{ application.clearance_name }}</a></dd>
                    </div>
                    <div><dt class="text-text-muted">Submitted</dt><dd class="mt-0.5 text-text">{{ application.submitted_at ? formatDateTime(application.submitted_at) : '—' }}<span v-if="application.signed_at" class="mt-1 block text-xs font-medium text-success-fg">Signed electronically by the applicant · {{ formatDateTime(application.signed_at) }}</span></dd></div>
                    <div v-if="application.decided_at"><dt class="text-text-muted">Decided</dt><dd class="mt-0.5 text-text">{{ formatDateTime(application.decided_at) }}</dd></div>
                </dl>
            </Card>

            <Card v-if="action" :title="`Your action — ${action.role_label}`" icon="checkCircle" :description="action.acting_for ? `As officer-in-charge for ${action.acting_for}` : null">
                <form class="space-y-4" @submit.prevent="submit">
                    <fieldset>
                        <legend class="sr-only">Action</legend>
                        <div class="flex flex-wrap gap-x-5 gap-y-2">
                            <label v-for="option in action.options" :key="option.value" class="inline-flex items-center gap-2 text-sm text-text">
                                <input v-model="form.action" type="radio" :value="option.value" class="h-4 w-4 border-border-strong text-link focus:ring-2 focus:ring-focus-ring" />
                                {{ option.label }}
                            </label>
                        </div>
                        <InputError :message="form.errors.action" />
                    </fieldset>
                    <div v-if="form.action === 'approved'">
                        <InputLabel for="act-with-pay">Days with pay (optional)</InputLabel>
                        <input
                            id="act-with-pay"
                            aria-describedby="act-with-pay-hint"
                            v-model="form.days_with_pay"
                            type="number"
                            step="0.5"
                            min="0"
                            :max="application.days"
                            class="form-control mt-1 block w-40 px-3 py-2"
                        />
                        <HelperText id="act-with-pay-hint">Leave empty to approve as many days with pay as the credits allow; the rest is without pay.</HelperText>
                        <InputError :message="form.errors.days_with_pay" />
                    </div>
                    <div>
                        <InputLabel for="act-remarks">Remarks{{ chosen?.needs_remarks ? '' : ' (optional)' }}</InputLabel>
                        <Textarea id="act-remarks" v-model="form.remarks" class="mt-1" :required="chosen?.needs_remarks" :invalid="!!form.errors.remarks" />
                        <InputError :message="form.errors.remarks" />
                    </div>
                    <div class="flex justify-end">
                        <Button type="submit" :variant="['disapproved', 'insufficient_credits', 'returned', 'not_recommended'].includes(form.action) ? 'danger' : 'success'" :loading="form.processing">
                            Record: {{ chosen?.label }}
                        </Button>
                    </div>
                </form>
            </Card>
        </div>

        <Card v-if="!application.on_paper || steps.length" :title="application.on_paper ? 'Decision' : 'Approval'" icon="activity" :description="application.on_paper ? 'Recorded by HRD from the signed form.' : 'CS Form No. 6, Section 7.'">
            <div v-for="round in rounds" :key="round" class="mb-4 last:mb-0">
                <p v-if="rounds.length > 1" class="mb-2 text-xs font-semibold uppercase tracking-wide text-text-muted">{{ round === rounds[0] ? 'Current submission' : `Submission ${round}` }}</p>
                <ol class="space-y-3">
                    <li v-for="step in stepsOf(round)" :key="step.id" class="rounded-md border border-border p-3">
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-sm font-medium text-text">{{ application.on_paper ? 'Authorized official' : `Part ${step.part} · ${step.role_label}` }}</p>
                            <StatusBadge :status="leaveActionTones[step.action]" :label="step.action_label" />
                        </div>
                        <p v-if="step.assigned_to && step.action === 'pending'" class="mt-1 text-xs text-text-muted">Waiting for {{ step.assigned_to }}</p>
                        <p v-if="step.acted_by" class="mt-1 text-xs text-text-muted">
                            {{ application.on_paper ? 'Recorded by ' : '' }}{{ step.acted_by }}<template v-if="step.acted_for"> (OIC for {{ step.acted_for }})</template> · {{ formatDateTime(step.acted_at) }}
                        </p>
                        <p v-if="step.signed_at" class="mt-1 text-xs font-medium text-success-fg">Signed electronically · {{ formatDateTime(step.signed_at) }}</p>
                        <p v-if="step.remarks" class="mt-1 whitespace-pre-line text-sm text-text">{{ step.remarks }}</p>
                        <p v-if="step.certified_credits" class="mt-1 text-xs text-text-muted">
                            Credits certified: <span v-for="(balance, code) in step.certified_credits" :key="code" class="mr-2">{{ code }} {{ days(balance) }}</span>
                        </p>
                    </li>
                </ol>
            </div>
        </Card>
    </div>
    <Modal :open="recallOpen" title="Recall an approved leave" tone="danger" @close="recallOpen = false">
        <form id="leave-recall-form" class="space-y-3" @submit.prevent="submitRecall">
            <p class="text-sm text-text">{{ application.reference_number }}: {{ application.type_name }}.</p>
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
            <Button variant="secondary" icon="close" @click="recallOpen = false">Cancel</Button>
            <Button type="submit" form="leave-recall-form" variant="danger" :loading="recall.processing">Recall the leave</Button>
        </template>
    </Modal>

    <Modal :open="cancelOpen" title="Request to cancel this leave" tone="danger" @close="cancelOpen = false">
        <form id="cancel-request-form" class="space-y-3" @submit.prevent="sendCancellation">
            <p class="rounded-md bg-surface-muted px-3 py-2 text-xs text-text-muted">HRD decide on your request. Your leave stands until they approve it. If they do, the days from the date you choose are taken off the leave and their credits go back to your card; the days already taken stay.</p>
            <div>
                <InputLabel for="cancel-from" required>Cancel from</InputLabel>
                <DatePicker id="cancel-from" v-model="cancellation.effective_date" type="date" required :min="new Date().toISOString().slice(0, 10)" :max="application.date_to" class="w-48" />
                <InputError :message="cancellation.errors.effective_date" />
            </div>
            <div>
                <InputLabel for="cancel-reason" required>Why do you need to cancel?</InputLabel>
                <Textarea id="cancel-reason" v-model="cancellation.reason" class="mt-1" required :invalid="!!cancellation.errors.reason" />
                <InputError :message="cancellation.errors.reason" />
            </div>
        </form>
        <template #footer>
            <Button variant="secondary" icon="close" @click="cancelOpen = false">Not now</Button>
            <Button type="submit" form="cancel-request-form" variant="danger" :loading="cancellation.processing">Send request</Button>
        </template>
    </Modal>
</template>
