<script setup>
import InputLabel from '@cscro8/ui/Components/Forms/InputLabel.vue';
import { computed, onMounted, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AdminLayout from '../../../../Layouts/AdminLayout.vue';
import PageHeader from '@cscro8/ui/Components/UI/PageHeader.vue';
import Card from '@cscro8/ui/Components/UI/Card.vue';
import StatusBadge from '@cscro8/ui/Components/UI/StatusBadge.vue';
import Button from '@cscro8/ui/Components/UI/Button.vue';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';
import Modal from '@cscro8/ui/Components/Feedback/Modal.vue';
import Select from '@cscro8/ui/Components/Forms/Select.vue';
import TextInput from '@cscro8/ui/Components/Forms/TextInput.vue';
import Checkbox from '@cscro8/ui/Components/Forms/Checkbox.vue';
import InputError from '@cscro8/ui/Components/Forms/InputError.vue';
import FileInput from '@cscro8/ui/Components/Forms/FileInput.vue';
import LeaveCard from '../../../../Components/HR/LeaveCard.vue';
import { formatCalendarDate } from '../../../../Utils/datetime';

defineOptions({ layout: AdminLayout });

/**
 * HR-6a: one person's leave card for HR — balances and the year's ledger,
 * opening balances / adjustments, reversals, and their leave settings
 * (immediate supervisor for HR-6b's approvals, solo parent). Never on
 * your own card.
 */
const props = defineProps({
    employee: { type: Object, required: true },
    year: { type: Number, required: true },
    years: { type: Array, required: true },
    balances: { type: Array, required: true },
    familyVisit: { type: Object, default: null },
    card: { type: Object, required: true },
    monthly: { type: Object, default: null },
    settings: { type: Object, required: true },
    cto: { type: Array, default: () => [] },
    canManage: { type: Boolean, required: true },
    manageOptions: { type: Object, default: null },
});

const base = computed(() => `/admin/hr/employees/${props.employee.id}/leave`);
const changeYear = (value) => router.get(base.value, { year: value }, { preserveScroll: true });
const typeOptions = computed(() => props.balances.map((balance) => ({ value: balance.type_id, label: `${balance.code} · ${balance.name}` })));

// ── Opening balance / adjustment ─────────────────────────────────────
const entryOpen = ref(false);
const entry = useForm({ leave_type_id: '', kind: 'opening', entry_date: '', amount: '', particulars: '', document: null });
const openEntry = () => {
    entry.reset();
    entry.clearErrors();
    entry.entry_date = new Date().toISOString().slice(0, 10);
    entryOpen.value = true;
};
const submitEntry = () => entry.post(`${base.value}/entries`, { preserveScroll: true, onSuccess: () => (entryOpen.value = false) });

// ── Reversal ──────────────────────────────────────────────────────────
const reversing = ref(null);
const reversal = useForm({ reason: '' });
const openReverse = (line) => {
    reversal.reset();
    reversal.clearErrors();
    reversing.value = line;
};
const submitReverse = () => reversal.post(`${base.value}/entries/${reversing.value.id}/reverse`, { preserveScroll: true, onSuccess: () => (reversing.value = null) });

// ── Correcting a ledger entry (reverse + post the right amount) ───────
const correcting = ref(null);
const correction = useForm({ amount: '', reason: '' });
const openCorrect = (line) => {
    correction.defaults({ amount: line.amount, reason: '' });
    correction.reset();
    correction.clearErrors();
    correcting.value = line;
};
const submitCorrect = () => correction.post(`${base.value}/entries/${correcting.value.id}/correct`, { preserveScroll: true, onSuccess: () => (correcting.value = null) });

// ── Correcting a month imported from the leave card file ──────────────
const monthFields = [
    { key: 'earned', label: 'Earned' },
    { key: 'used', label: 'Used' },
    { key: 'balance', label: 'Balance' },
];
const fixingMonth = ref(null);
const monthForm = useForm({});
const isForward = computed(() => fixingMonth.value?.month === 0);
const openCorrectMonth = (row) => {
    // The brought-forward row carries balances only; a month row has all three figures and particulars.
    const values = row.month === 0
        ? { vl_balance: row.vl ?? '', sl_balance: row.sl ?? '' }
        : {
              ...Object.fromEntries(['vl', 'sl'].flatMap((group) => monthFields.map(({ key }) => [`${group}_${key}`, row[group]?.[key] ?? '']))),
              particulars: row.particulars ?? '',
          };
    monthForm.defaults({ ...values, reason: '' });
    monthForm.reset();
    monthForm.clearErrors();
    fixingMonth.value = row;
};
const entering = computed(() => !!fixingMonth.value && !fixingMonth.value.id);
const submitCorrectMonth = () => {
    const options = { preserveScroll: true, onSuccess: () => (fixingMonth.value = null) };
    const period = entering.value ? { year: props.year, month: fixingMonth.value.month } : {};

    monthForm
        .transform((data) => ({ ...Object.fromEntries(Object.entries(data).map(([key, value]) => [key, value === '' ? null : value])), ...period }))
        .submit(entering.value ? 'post' : 'put', entering.value ? `${base.value}/card-months` : `${base.value}/card-months/${fixingMonth.value.id}`, options);
};

// ── Compensatory Time Off certificates ──────────────────────────────
const ctoOpen = ref(false);
const ctoForm = useForm({ hours: '', minutes: 0, issued_on: '', valid_until: '', remarks: '' });
const openCto = () => {
    ctoForm.reset();
    ctoForm.clearErrors();
    ctoForm.issued_on = new Date().toISOString().slice(0, 10);
    ctoOpen.value = true;
};
const submitCto = () => ctoForm.post(`${base.value}/cto`, { preserveScroll: true, onSuccess: () => (ctoOpen.value = false) });
const voidingCto = ref(null);
const voidForm = useForm({ reason: '' });
const openVoidCto = (certificate) => {
    voidForm.reset();
    voidForm.clearErrors();
    voidingCto.value = certificate;
};
const submitVoidCto = () => voidForm.post(`${base.value}/cto/${voidingCto.value.id}/void`, { preserveScroll: true, onSuccess: () => (voidingCto.value = null) });
const ctoTones = { valid: 'active', used: 'draft', expired: 'expired', lapsed: 'expired', voided: 'draft' };
const ctoLabels = { valid: 'Valid', used: 'Used up', expired: 'Expired', lapsed: 'Lapsed', voided: 'Voided' };

// ── Leave settings ────────────────────────────────────────────────────
const settingsOpen = ref(false);
const settingsForm = useForm({ immediate_supervisor_id: '', is_solo_parent: false, family_visit_eligible: false, solo_parent_id_number: '', solo_parent_id_expiry: '' });
const openSettings = () => {
    settingsForm.defaults({
        immediate_supervisor_id: props.settings.immediate_supervisor_id ?? '',
        is_solo_parent: props.settings.is_solo_parent,
        family_visit_eligible: props.settings.family_visit_eligible,
        solo_parent_id_number: props.settings.solo_parent_id_number ?? '',
        solo_parent_id_expiry: props.settings.solo_parent_id_expiry ?? '',
    });
    settingsForm.reset();
    settingsForm.clearErrors();
    settingsOpen.value = true;
};
// Opened from Leave Cards' "set the supervisor" links (?settings=1): the dialog opens
// straight away, and saving goes back to the list for the next person.
const fromCards = new URLSearchParams(window.location.search).get('settings') === '1';
onMounted(() => {
    if (fromCards && props.canManage) {
        openSettings();
    }
});
const submitSettings = () =>
    settingsForm
        .transform((data) => Object.fromEntries(Object.entries(data).map(([key, value]) => [key, value === '' ? null : value])))
        .put(`${base.value}/settings`, {
            preserveScroll: true,
            onSuccess: () => {
                settingsOpen.value = false;
                if (fromCards) {
                    router.visit('/admin/hr/leave');
                }
            },
        });

const field = 'mt-1 block w-full';
</script>

<template>
    <Head :title="`Leave — ${employee.name}`" />

    <PageHeader
        :title="`Leave — ${employee.name}`"
        :breadcrumbs="[
            { label: 'Human Resources', href: '/admin/hr' },
            { label: 'Leave Cards', href: '/admin/hr/leave' },
            { label: employee.name, href: `/admin/hr/employees/${employee.id}` },
            { label: 'Leave' },
        ]"
    >
        <template v-if="canManage" #actions>
            <Button variant="success" @click="openEntry"><Icon name="plus" size="sm" />Opening balance / adjustment</Button>
        </template>
    </PageHeader>

    <div class="space-y-3">
        <Card title="Leave settings" icon="cog">
            <template v-if="canManage" #actions>
                <Button variant="secondary" @click="openSettings"><Icon name="pencil" size="sm" />Edit</Button>
            </template>
            <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <dt class="text-text-muted">Immediate supervisor</dt>
                    <dd class="mt-0.5 font-medium text-text">
                        {{ settings.supervisor || 'Not set' }}
                        <p v-if="settings.supervisor_position" class="text-xs font-normal text-text-muted">
                            {{ settings.supervisor_position }} · {{ settings.supervisor_source === 'set' ? 'set by HR' : settings.supervisor_source === 'detail' ? 'head of the office they are detailed to' : 'by position and office' }}
                        </p>
                        <p v-if="!settings.supervisor" class="text-xs font-normal text-warning-fg">Needed before they can file leave (supervisor's recommendation).</p>
                    </dd>
                </div>
                <div>
                    <dt class="text-text-muted">Employment status</dt>
                    <dd class="mt-0.5 font-medium text-text">{{ employee.status }}</dd>
                </div>
                <div>
                    <dt class="text-text-muted">Family Visit Privilege</dt>
                    <dd class="mt-0.5 text-text"><StatusBadge v-if="settings.family_visit_eligible" status="active" label="Eligible" /><template v-else>Not eligible</template></dd>
                </div>
                <div>
                    <dt class="text-text-muted">Solo parent</dt>
                    <dd class="mt-0.5 text-text">
                        <template v-if="settings.is_solo_parent">
                            <StatusBadge :status="settings.solo_parent_valid ? 'active' : 'expired'" :label="settings.solo_parent_valid ? 'Valid ID' : 'ID Expired'" />
                            <span v-if="settings.solo_parent_id_expiry" class="ml-2 text-xs text-text-muted">until {{ formatCalendarDate(settings.solo_parent_id_expiry) }}</span>
                        </template>
                        <template v-else>No</template>
                        <p v-if="settings.pds_solo_parent" class="text-xs text-warning-fg">
                            Answered "yes" to "Are you a solo parent?" on the PDS (item 40c). Check their Solo Parent ID, then mark them here.
                        </p>
                    </dd>
                </div>
            </dl>
        </Card>

        <Card v-if="cto.length || canManage" title="Compensatory Time Off" icon="clock" description="Credits from the signed Certificate of Compensatory Overtime Credits kept by HRD. 8 hours is 1 day on the leave card; what is unused when a certificate expires lapses.">
            <template v-if="canManage" #actions>
                <Button variant="success" size="sm" @click="openCto"><Icon name="plus" size="sm" />Add certificate</Button>
            </template>
            <p v-if="!cto.length" class="text-sm text-text-muted">No certificates yet.</p>
            <div v-else class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-xs text-text-muted">
                        <tr>
                            <th class="px-2 py-1.5 text-left">Issued</th>
                            <th class="px-2 py-1.5 text-left">Valid until</th>
                            <th class="px-2 py-1.5 text-right">Credited</th>
                            <th class="px-2 py-1.5 text-right">Left</th>
                            <th class="px-2 py-1.5 text-left">Status</th>
                            <th v-if="canManage" class="px-2 py-1.5"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <tr v-for="certificate in cto" :key="certificate.id">
                            <td class="px-2 py-1.5 whitespace-nowrap">{{ formatCalendarDate(certificate.issued_on) }}<span v-if="certificate.remarks" class="block text-xs text-text-muted">{{ certificate.remarks }}</span></td>
                            <td class="px-2 py-1.5 whitespace-nowrap">{{ formatCalendarDate(certificate.valid_until) }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums">{{ certificate.credited }}<span class="block text-xs text-text-muted">{{ certificate.credited_days }} day(s)</span></td>
                            <td class="px-2 py-1.5 text-right tabular-nums">
                                <template v-if="['valid', 'expired'].includes(certificate.status)">{{ certificate.remaining }}<span class="block text-xs text-text-muted">{{ certificate.remaining_days }} day(s)</span></template>
                                <template v-else-if="certificate.status === 'lapsed'"><span class="text-xs text-text-muted">{{ certificate.lapsed_days }} day(s) lapsed</span></template>
                                <template v-else>—</template>
                            </td>
                            <td class="px-2 py-1.5"><StatusBadge :status="ctoTones[certificate.status]" :label="ctoLabels[certificate.status]" /></td>
                            <td v-if="canManage" class="px-2 py-1.5 text-right">
                                <Button v-if="['valid', 'used', 'expired'].includes(certificate.status)" variant="secondary" size="sm" @click="openVoidCto(certificate)">Void</Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </Card>

        <LeaveCard :year="year" :years="years" :balances="balances" :family-visit="familyVisit" :card="card" :monthly="monthly" :can-reverse="canManage" :document-base="`${base}/entries`" @year="changeYear" @reverse="openReverse" @correct="openCorrect" @correct-month="openCorrectMonth" />
    </div>

    <Modal :open="ctoOpen" title="Add a CTO certificate" icon="plus" tone="success" @close="ctoOpen = false">
        <form id="cto-form" class="grid gap-4 sm:grid-cols-2" @submit.prevent="submitCto">
            <p class="rounded-md bg-surface-muted px-3 py-2 text-xs text-text-muted sm:col-span-2">Enter what the signed Certificate of Compensatory Overtime Credits says. The hours are credited to the leave card as days (8 hours is 1 day) and lapse after the valid-until date. Keep the paper with HRD.</p>
            <div>
                <TextInput id="cto-hours" v-model="ctoForm.hours" type="number" label="Hours" required :error="ctoForm.errors.hours" />
            </div>
            <div>
                <TextInput id="cto-minutes" v-model="ctoForm.minutes" type="number" label="Minutes" required :error="ctoForm.errors.minutes" />
            </div>
            <div>
                <TextInput id="cto-issued" v-model="ctoForm.issued_on" type="date" label="Date issued" required :error="ctoForm.errors.issued_on" />
            </div>
            <div>
                <TextInput id="cto-valid" v-model="ctoForm.valid_until" type="date" label="Valid until" required :error="ctoForm.errors.valid_until" />
            </div>
            <div class="sm:col-span-2">
                <TextInput id="cto-remarks" v-model="ctoForm.remarks" label="Remarks (optional)" :error="ctoForm.errors.remarks" />
            </div>
        </form>
        <template #footer>
            <Button variant="secondary" icon="close" @click="ctoOpen = false">Cancel</Button>
            <Button type="submit" form="cto-form" variant="success" :loading="ctoForm.processing">Credit the hours</Button>
        </template>
    </Modal>

    <Modal :open="voidingCto !== null" title="Void this certificate?" tone="danger" @close="voidingCto = null">
        <form id="cto-void-form" class="space-y-3" @submit.prevent="submitVoidCto">
            <p class="text-sm text-text">Its credits come off the leave card (the entry is reversed, not deleted). Use this for a certificate entered by mistake.</p>
            <TextInput id="cto-void-reason" v-model="voidForm.reason" label="Reason" required :error="voidForm.errors.reason" />
        </form>
        <template #footer>
            <Button variant="secondary" icon="close" @click="voidingCto = null">Cancel</Button>
            <Button type="submit" form="cto-void-form" variant="danger" :loading="voidForm.processing">Void the certificate</Button>
        </template>
    </Modal>

    <Modal :open="entryOpen" title="Opening balance or adjustment" icon="plus" tone="success" size="lg" @close="entryOpen = false">
        <form id="leave-entry-form" class="grid gap-4 sm:grid-cols-2" @submit.prevent="submitEntry">
            <div>
                <InputLabel for="entry-type" required>Leave type</InputLabel>
                <Select id="entry-type" v-model="entry.leave_type_id" :class="field" :options="typeOptions" placeholder="— Select —" required :invalid="!!entry.errors.leave_type_id" />
                <InputError :message="entry.errors.leave_type_id" />
            </div>
            <div>
                <InputLabel for="entry-kind" required>Kind</InputLabel>
                <Select id="entry-kind" v-model="entry.kind" :class="field" :options="manageOptions?.kindOptions ?? []" required :invalid="!!entry.errors.kind" />
                <InputError :message="entry.errors.kind" />
            </div>
            <div>
                <TextInput id="entry-date" v-model="entry.entry_date" type="date" label="As of" required :error="entry.errors.entry_date" />
            </div>
            <TextInput id="entry-amount" v-model="entry.amount" type="number" step="0.001" label="Days" required helper-text="An adjustment can be negative (a deduction)." :error="entry.errors.amount" />
            <div class="sm:col-span-2">
                <TextInput id="entry-particulars" v-model="entry.particulars" label="Particulars (e.g. Balance carried over from the paper leave card)" required :error="entry.errors.particulars" />
            </div>
            <div class="sm:col-span-2">
                <InputLabel for="entry-document">Supporting document (optional)</InputLabel>
                <FileInput id="entry-document" v-model="entry.document" class="mt-1" accept="application/pdf,image/jpeg,image/png" :max-size-mb="10" :invalid="!!entry.errors.document" hint="PDF, JPG or PNG, up to 10 MB." />
                <InputError :message="entry.errors.document" />
            </div>
        </form>
        <template #footer>
            <Button variant="secondary" @click="entryOpen = false" icon="close">Cancel</Button>
            <Button type="submit" form="leave-entry-form" variant="success" :loading="entry.processing">Post</Button>
        </template>
    </Modal>

    <Modal :open="reversing !== null" title="Reverse this entry?" tone="danger" @close="reversing = null">
        <form id="leave-reverse-form" class="space-y-3" @submit.prevent="submitReverse">
            <p v-if="reversing" class="text-sm text-text">
                {{ reversing.code }} {{ reversing.amount > 0 ? '+' : '' }}{{ reversing.amount }} on {{ formatCalendarDate(reversing.date) }} — {{ reversing.particulars }}.
                An equal and opposite entry is posted today; the original stays on the card.
            </p>
            <TextInput id="reverse-reason" v-model="reversal.reason" label="Reason" required :error="reversal.errors.reason" />
        </form>
        <template #footer>
            <Button variant="secondary" @click="reversing = null" icon="close">Cancel</Button>
            <Button type="submit" form="leave-reverse-form" variant="danger" :loading="reversal.processing">Reverse</Button>
        </template>
    </Modal>

    <Modal :open="correcting !== null" title="Correct this entry" icon="pencil" tone="primary" @close="correcting = null">
        <form id="leave-correct-form" class="space-y-3" @submit.prevent="submitCorrect">
            <p v-if="correcting" class="text-sm text-text">
                {{ correcting.code }} {{ correcting.amount > 0 ? '+' : '' }}{{ correcting.amount }} on {{ formatCalendarDate(correcting.date) }} — {{ correcting.particulars }}.
                The entry is reversed and the right amount posted, both dated today; the original stays on the card.
            </p>
            <TextInput id="correct-amount" v-model="correction.amount" type="number" step="0.001" label="Right amount (days)" required helper-text="Negative for a deduction, as on the card." :error="correction.errors.amount" />
            <TextInput id="correct-reason" v-model="correction.reason" label="Reason" required :error="correction.errors.reason" />
        </form>
        <template #footer>
            <Button variant="secondary" @click="correcting = null" icon="close">Cancel</Button>
            <Button type="submit" form="leave-correct-form" :loading="correction.processing" icon="check">Correct</Button>
        </template>
    </Modal>

    <Modal :open="fixingMonth !== null" :title="fixingMonth ? `${entering ? 'Enter' : 'Correct'} ${isForward ? fixingMonth.label : `${fixingMonth.label} ${year}`}` : ''" icon="pencil" tone="primary" size="lg" @close="fixingMonth = null">
        <form id="leave-month-form" class="space-y-4" @submit.prevent="submitCorrectMonth">
            <p v-if="entering" class="text-sm text-text-muted">
                This types the month onto the card. A later import of the leave card file leaves it alone. It does not change anyone's balance: if the
                balance is wrong, post an adjustment.
            </p>
            <p v-else class="text-sm text-text-muted">
                This fixes the month as it was imported from the leave card file; the imported figures are kept, and a later import of the file leaves
                this month alone. It does not change anyone's balance: if the balance is wrong too, post an adjustment.
            </p>
            <div v-for="group in [{ key: 'vl', label: 'Vacation leave' }, { key: 'sl', label: 'Sick leave' }]" :key="group.key">
                <p class="text-sm font-medium text-text">{{ group.label }}</p>
                <div class="mt-1 grid gap-3" :class="isForward ? 'sm:grid-cols-1' : 'sm:grid-cols-3'">
                    <TextInput
                        v-for="figureField in isForward ? monthFields.filter((item) => item.key === 'balance') : monthFields"
                        :id="`month-${group.key}-${figureField.key}`"
                        :key="figureField.key"
                        v-model="monthForm[`${group.key}_${figureField.key}`]"
                        type="number"
                        step="0.001"
                        :label="figureField.label"
                        :error="monthForm.errors[`${group.key}_${figureField.key}`]"
                    />
                </div>
            </div>
            <TextInput v-if="!isForward" id="month-particulars" v-model="monthForm.particulars" label="Particulars" :error="monthForm.errors.particulars" />
            <TextInput id="month-reason" v-model="monthForm.reason" :label="entering ? 'Reason' : 'Reason for the correction'" required :error="monthForm.errors.reason" />
        </form>
        <template #footer>
            <Button variant="secondary" @click="fixingMonth = null" icon="close">Cancel</Button>
            <Button type="submit" form="leave-month-form" :loading="monthForm.processing" icon="check">{{ entering ? 'Save month' : 'Save correction' }}</Button>
        </template>
    </Modal>

    <Modal :open="settingsOpen" title="Leave settings" icon="cog" tone="primary" size="lg" @close="settingsOpen = false">
        <form id="leave-settings-form" class="grid gap-4 sm:grid-cols-2" @submit.prevent="submitSettings">
            <div class="sm:col-span-2">
                <InputLabel for="settings-supervisor">Immediate supervisor</InputLabel>
                <Select id="settings-supervisor" v-model="settingsForm.immediate_supervisor_id" :class="field" :options="manageOptions?.supervisorOptions ?? []" :placeholder="settings.supervisor_by_rule ? `— By position: ${settings.supervisor_by_rule} —` : '— Not set —'" :invalid="!!settingsForm.errors.immediate_supervisor_id" />
                <p class="mt-1 text-xs text-text-muted">
                    Recommends their leave applications (CS Form No. 6, Part B). Leave it empty to follow position and office: the Chief Personnel Specialist for Regional Support Unit staff, the Director II for Field Office staff, the Director IV for ORD staff, the Director III, the Chief Personnel Specialists and the Attorney VI, and the CSC Chairperson for the Director IV.
                </p>
                <InputError :message="settingsForm.errors.immediate_supervisor_id" />
            </div>
            <div class="sm:col-span-2">
                <Checkbox id="settings-solo-parent" v-model="settingsForm.is_solo_parent" label="Solo parent (for Solo Parent Leave)" />
            </div>
            <div class="sm:col-span-2">
                <Checkbox id="settings-family-visit" v-model="settingsForm.family_visit_eligible" label="Eligible for the Family Visit Privilege (Director II and above)" />
            </div>
            <template v-if="settingsForm.is_solo_parent">
                <div>
                    <TextInput id="settings-solo-id" v-model="settingsForm.solo_parent_id_number" label="Solo Parent ID number" required :error="settingsForm.errors.solo_parent_id_number" />
                </div>
                <div>
                    <TextInput id="settings-solo-expiry" v-model="settingsForm.solo_parent_id_expiry" type="date" label="ID valid until" :error="settingsForm.errors.solo_parent_id_expiry" />
                </div>
            </template>
        </form>
        <template #footer>
            <Button variant="secondary" @click="settingsOpen = false" icon="close">Cancel</Button>
            <Button type="submit" form="leave-settings-form" :loading="settingsForm.processing" icon="check">Save</Button>
        </template>
    </Modal>
</template>
