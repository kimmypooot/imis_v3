<script setup>
import { computed, ref } from 'vue';
import Card from '@cscro8/ui/Components/UI/Card.vue';
import FilterButtons from '@cscro8/ui/Components/UI/FilterButtons.vue';
import StatusBadge from '@cscro8/ui/Components/UI/StatusBadge.vue';
import ActionButton from '@cscro8/ui/Components/UI/ActionButton.vue';
import EmptyState from '@cscro8/ui/Components/UI/EmptyState.vue';
import { formatCalendarDate, formatDateTime } from '../../Utils/datetime';

/**
 * HR-6: a leave card — today's balances, then the year's ledger, oldest
 * first, each line with the running balance of its type (balances brought
 * forward from the year before). Shared by HR's page and "My Leave". With
 * `canReverse` (HR), ledger lines offer correct and reverse actions, and
 * months on the card can be corrected and "system" months typed in.
 */
const props = defineProps({
    year: { type: Number, required: true },
    years: { type: Array, required: true },
    balances: { type: Array, required: true },
    // { name, left, limit } for those eligible for the Family Visit Privilege.
    familyVisit: { type: Object, default: null },
    card: { type: Object, required: true },
    // The year laid out like the paper card (LeaveCredits::monthlyCard).
    monthly: { type: Object, default: null },
    canReverse: { type: Boolean, default: false },
    // The employee's own view: everyday words, and days reserved by open applications taken off.
    plain: { type: Boolean, default: false },
    // HR's page: where an entry's supporting document opens from.
    documentBase: { type: String, default: '' },
});

const emit = defineEmits(['year', 'reverse', 'correct', 'correct-month']);

// A corrected imported month: what it read before, for the tooltip.
const figureNames = { vl_earned: 'VL earned', vl_used: 'VL used', vl_balance: 'VL balance', sl_earned: 'SL earned', sl_used: 'SL used', sl_balance: 'SL balance', particulars: 'Particulars' };
const correctionNote = (correction) => {
    const imported = Object.entries(correction.imported ?? {})
        .filter(([, value]) => value !== null && value !== '')
        .map(([key, value]) => `${figureNames[key] ?? key} ${typeof value === 'number' ? days(value) : value}`)
        .join(', ');
    return `Corrected${correction.by ? ` by ${correction.by}` : ''} on ${formatDateTime(correction.at)}: ${correction.reason}.${imported ? ` As imported: ${imported}.` : ''}`;
};

const days = (value) => Number(value).toLocaleString(undefined, { minimumFractionDigits: 3, maximumFractionDigits: 3 });
const signed = (value) => (value > 0 ? '+' : '') + days(value);

// Filter the ledger to one type (VL and SL first, as the paper card does).
const filter = ref('');
const lines = computed(() => (filter.value ? props.card.lines.filter((line) => line.type_id === Number(filter.value)) : props.card.lines));
// Nothing at all on this year's card (neither paper months nor ledger lines).
const isEmpty = computed(() => props.card.lines.length === 0 && !hasMonthly.value);
const forwardOf = (typeId) => props.card.forward[typeId] ?? 0;

// Monthly (the paper card's layout) by default; the ledger is the audit trail.
const hasMonthly = computed(() => (props.monthly?.months?.length ?? 0) > 0);
const view = ref('monthly');
const showing = computed(() => (hasMonthly.value ? view.value : 'ledger'));
const views = [
    { value: 'monthly', label: props.plain ? 'By month' : 'Monthly card' },
    { value: 'ledger', label: props.plain ? 'All entries' : 'Ledger' },
];
const forwardLabel = computed(() => `${props.plain ? 'Left over' : 'Brought forward'} from ${props.year - 1}`);
const figure = (value) => (value === null || value === undefined ? '—' : days(value));
// A month with nothing used shows a dash, so the real deductions stand out.
const usedFigure = (value) => (!value ? '—' : days(value));
// Months not imported from the paper card ("system") show what is posted in the ledger: nothing is assumed,
// so a month whose accrual hasn't run shows no earned figure.
const isSystem = (month) => month.source === 'ledger';
const total = (key, field) => props.monthly.months.reduce((sum, month) => sum + (month[key]?.[field] ?? 0), 0);
</script>

<template>
    <div class="space-y-3">
        <h2 v-if="plain" class="text-sm font-semibold text-text">Days you can still use</h2>
        <!-- On wide screens the cards share one row edge to edge (up to six), whatever their number. -->
        <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:[grid-template-columns:repeat(var(--cols),minmax(0,1fr))]" :style="{ '--cols': Math.min(Math.max(balances.length + (familyVisit ? 1 : 0), 1), 6) }">
            <div v-for="balance in balances" :key="balance.type_id" class="relative overflow-hidden rounded-lg border border-border bg-surface p-4 transition-colors hover:border-primary/40">
                <span class="absolute inset-x-0 top-0 h-0.5" :class="balance.balance > 0 ? 'bg-primary' : 'bg-border-strong'" aria-hidden="true" />
                <dt class="text-xs font-medium text-text-muted" :title="balance.name">{{ plain ? balance.name : `${balance.code} · ${balance.name}` }}</dt>
                <dd class="mt-1 flex items-baseline gap-1.5 text-2xl font-bold tabular-nums text-text">{{ days(plain ? balance.available : balance.balance) }}<span class="text-xs font-normal text-text-muted">days</span></dd>
                <dd v-if="plain && balance.reserved > 0" class="mt-1 text-xs text-text-muted">You have {{ days(balance.balance) }}. {{ days(balance.reserved) }} reserved for leave you filed.</dd>
            </div>
            <div v-if="familyVisit" class="relative overflow-hidden rounded-lg border border-border bg-surface p-4">
                <span class="absolute inset-x-0 top-0 h-0.5" :class="familyVisit.left > 0 ? 'bg-primary' : 'bg-border-strong'" aria-hidden="true" />
                <dt class="text-xs font-medium text-text-muted">{{ familyVisit.name }}</dt>
                <dd class="mt-1 flex items-baseline gap-1.5 text-2xl font-bold tabular-nums text-text">{{ familyVisit.left }}<span class="text-xs font-normal text-text-muted">of {{ familyVisit.limit }} days this month</span></dd>
            </div>
        </dl>

        <slot />

        <Card
            :title="plain ? `Leave record, ${year}` : `Leave card — ${year}`"
            icon="clipboard"
            :description="showing === 'monthly' ? 'Month by month, as on the paper leave card: Vacation and Sick Leave earned, used and left.' : plain ? 'Every day added or used, and what was left after each.' : 'Every credit and deduction, with the running balance of its leave type.'"
        >
            <template #actions>
                <FilterButtons v-if="hasMonthly" :model-value="showing" variant="segmented" label="Card view" :options="views" @update:model-value="(value) => (view = value)" />
                <label v-if="showing === 'ledger'" class="sr-only" for="leave-card-type">Leave type</label>
                <select v-if="showing === 'ledger'" id="leave-card-type" v-model="filter" class="form-control px-3 py-2">
                    <option value="">All leave types</option>
                    <option v-for="balance in balances" :key="balance.type_id" :value="balance.type_id">{{ balance.code }} · {{ balance.name }}</option>
                </select>
                <label class="sr-only" for="leave-card-year">Year</label>
                <select
                    id="leave-card-year"
                    :value="year"
                    class="form-control px-3 py-2"
                    @change="emit('year', $event.target.value)"
                >
                    <option v-for="option in years" :key="option" :value="option">{{ option }}</option>
                </select>
            </template>

            <template v-if="showing === 'monthly'">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <caption class="sr-only">Monthly leave card for {{ year }}</caption>
                        <thead class="text-xs text-text-muted">
                            <tr class="border-b border-border">
                                <th scope="col" rowspan="2" class="py-2 pr-4 text-left font-medium">Period</th>
                                <th scope="col" rowspan="2" class="py-2 pr-4 text-left font-medium">Particulars</th>
                                <th scope="colgroup" colspan="3" class="border-l border-border px-3 py-2 text-center font-medium">Vacation leave</th>
                                <th scope="colgroup" colspan="3" class="border-l border-border px-3 py-2 text-center font-medium">Sick leave</th>
                                <th scope="col" rowspan="2" class="border-l border-border py-2 pl-3 text-left font-medium" title="Listed where HR noted them on the card, which is not always the month the leave was taken">Applications noted</th>
                                <th v-if="canReverse" scope="col" rowspan="2" class="py-2 pl-3 font-medium"><span class="sr-only">Actions</span></th>
                            </tr>
                            <tr class="border-b border-border">
                                <template v-for="group in ['vl', 'sl']" :key="group">
                                    <th scope="col" class="border-l border-border px-3 py-1.5 text-right font-medium">Earned</th>
                                    <th scope="col" class="px-3 py-1.5 text-right font-medium" title="Absences, undertime and leave taken, with pay">Used</th>
                                    <th scope="col" class="px-3 py-1.5 text-right font-medium">Balance</th>
                                </template>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            <tr v-if="monthly.forward">
                                <td class="py-2 pr-4 align-top font-medium" colspan="2">
                                    {{ plain ? forwardLabel : `Balance brought forward from ${year - 1}` }}
                                    <div v-if="monthly.forward.correction" class="text-xs font-normal text-warning-fg" :title="correctionNote(monthly.forward.correction)">
                                        Corrected<span class="sr-only">. {{ correctionNote(monthly.forward.correction) }}</span>
                                    </div>
                                </td>
                                <td class="border-l border-border px-3 py-2" colspan="2" />
                                <td class="px-3 py-2 text-right align-top font-medium tabular-nums">{{ figure(monthly.forward.vl) }}</td>
                                <td class="border-l border-border px-3 py-2" colspan="2" />
                                <td class="px-3 py-2 text-right align-top font-medium tabular-nums">{{ figure(monthly.forward.sl) }}</td>
                                <td class="border-l border-border py-2 pl-3 text-xs text-text-muted">{{ monthly.forward.source === 'card' ? 'From the leave card' : 'From the system' }}</td>
                                <td v-if="canReverse" class="py-2 pl-3 text-right align-top">
                                    <ActionButton v-if="monthly.forward.source === 'card'" icon="pencil" :label="`Correct the balance brought forward from ${year - 1}`" @click="emit('correct-month', { ...monthly.forward, month: 0, label: `Balance brought forward from ${year - 1}` })" />
                                </td>
                            </tr>
                            <tr v-for="month in monthly.months" :key="month.month">
                                <td class="whitespace-nowrap py-2 pr-4 align-top">
                                    {{ month.label }}
                                    <div v-if="month.correction" class="text-xs text-warning-fg" :title="correctionNote(month.correction)">
                                        {{ month.entered ? 'Entered in IMIS' : 'Corrected' }}<span class="sr-only">. {{ correctionNote(month.correction) }}</span>
                                    </div>
                                </td>
                                <td class="py-2 pr-4 align-top text-text-muted">{{ month.particulars }}</td>
                                <template v-for="group in ['vl', 'sl']" :key="group">
                                    <td class="border-l border-border px-3 py-2 text-right align-top tabular-nums">{{ isSystem(month) ? usedFigure(month[group].earned) : figure(month[group].earned) }}</td>
                                    <td class="px-3 py-2 text-right align-top tabular-nums" :class="month[group].used > 0 ? 'text-danger-fg' : 'text-text-muted'">{{ usedFigure(month[group].used) }}</td>
                                    <td class="px-3 py-2 text-right align-top font-medium tabular-nums">
                                        {{ figure(month[group].balance) }}
                                        <div v-if="month[group].adjusted && month.source === 'card'" class="text-xs font-normal text-text-muted" title="Posted by HR in IMIS; not in the card's balance, but in today's balances">
                                            {{ signed(month[group].adjusted) }} adjusted in IMIS
                                        </div>
                                        <div v-else-if="month[group].adjusted" class="text-xs font-normal text-text-muted">{{ signed(month[group].adjusted) }} adjusted</div>
                                    </td>
                                </template>
                                <td class="border-l border-border py-2 pl-3 align-top text-xs text-text-muted">{{ month.applications }}</td>
                                <td v-if="canReverse" class="py-2 pl-3 text-right align-top">
                                    <ActionButton icon="pencil" :label="`${isSystem(month) ? 'Enter' : 'Correct'} ${month.label} ${year}`" @click="emit('correct-month', month)" />
                                </td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr class="border-t border-border-strong font-medium">
                                <td class="py-2 pr-4" colspan="2">{{ year }} totals</td>
                                <template v-for="group in ['vl', 'sl']" :key="group">
                                    <td class="border-l border-border px-3 py-2 text-right tabular-nums">{{ days(total(group, 'earned')) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ days(total(group, 'used')) }}</td>
                                    <td class="px-3 py-2" />
                                </template>
                                <td class="border-l border-border" />
                                <td v-if="canReverse" />
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <p v-if="!plain" class="mt-3 text-xs text-text-muted">
                    Imported months are shown as HR recorded them. Balances always come from the credit ledger. Used includes absences and undertime with pay.
                    Applications are listed where HR noted them on the card, which is not always the month the leave was taken.
                </p>
            </template>

            <!-- Nothing on the card this year: a blank card, not a bare line of text. -->
            <EmptyState
                v-else-if="isEmpty"
                icon="calendar"
                :title="`No leave entries for ${year} yet`"
                :description="canReverse ? 'Credits earned, leave taken and adjustments will show here once they’re posted for this year.' : 'Your monthly credits and the leave you take will show here as HR posts them. Pick another year to see earlier cards.'"
            >
                <ul v-if="balances.length" class="flex flex-wrap justify-center gap-2" :aria-label="forwardLabel">
                    <li class="self-center text-xs text-text-muted">{{ forwardLabel }}:</li>
                    <li v-for="balance in balances" :key="balance.type_id" class="rounded-full border border-border bg-surface-muted px-3 py-1 text-xs">
                        <span class="font-medium text-text">{{ balance.code }}</span>
                        <span class="ml-1 tabular-nums text-text-muted">{{ days(forwardOf(balance.type_id)) }}</span>
                    </li>
                </ul>
            </EmptyState>

            <template v-else>
            <p class="mb-3 text-sm text-text-muted">
                {{ forwardLabel }}:
                <template v-for="(balance, index) in balances" :key="balance.type_id">
                    <span class="font-medium text-text">{{ balance.code }} {{ days(forwardOf(balance.type_id)) }}</span><template v-if="index < balances.length - 1"> · </template>
                </template>
            </p>

            <EmptyState
                v-if="lines.length === 0"
                icon="search"
                :title="filter ? 'No entries of this type' : 'No ledger entries'"
                :description="filter ? `Nothing was credited or deducted under this leave type in ${year}.` : `${year} comes from the paper leave card only; see the Monthly card view.`"
            />
            <div v-else class="overflow-x-auto">
                <table class="w-full text-sm">
                    <caption class="sr-only">Leave card for {{ year }}</caption>
                    <thead class="text-left text-xs text-text-muted">
                        <tr>
                            <th scope="col" class="py-2 pr-4 font-medium">Date</th>
                            <th scope="col" class="py-2 pr-4 font-medium">Type</th>
                            <th scope="col" class="py-2 pr-4 font-medium">Particulars</th>
                            <th scope="col" class="py-2 pr-4 text-right font-medium">Days</th>
                            <th scope="col" class="py-2 pr-4 text-right font-medium">Balance</th>
                            <th v-if="canReverse" scope="col" class="py-2 font-medium"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        <tr v-for="line in lines" :key="line.id" :class="line.reversed ? 'text-text-muted line-through' : ''">
                            <td class="whitespace-nowrap py-2 pr-4 align-top">{{ formatCalendarDate(line.date) }}</td>
                            <td class="py-2 pr-4 align-top"><span class="font-medium">{{ line.code }}</span></td>
                            <td class="py-2 pr-4 align-top">
                                {{ line.particulars }}
                                <a v-if="documentBase && line.document_name" :href="`${documentBase}/${line.id}/document`" class="block text-xs text-link hover:underline">{{ line.document_name }}</a>
                                <div class="text-xs text-text-muted no-underline">
                                    {{ line.kind_label }}<template v-if="line.recorded_by"> · {{ line.recorded_by }}</template>
                                </div>
                            </td>
                            <td class="whitespace-nowrap py-2 pr-4 text-right align-top tabular-nums" :class="line.amount < 0 ? 'text-danger-fg' : 'text-success-fg'">{{ signed(line.amount) }}</td>
                            <td class="whitespace-nowrap py-2 pr-4 text-right align-top tabular-nums">{{ days(line.balance) }}</td>
                            <td v-if="canReverse" class="py-2 text-right align-top">
                                <StatusBadge v-if="line.reversed" status="logged_out" label="Reversed" />
                                <div v-else-if="!line.reverses_id" class="inline-flex gap-1.5 no-underline">
                                    <ActionButton icon="pencil" :label="`Correct the ${line.code} entry of ${formatCalendarDate(line.date)}`" @click="emit('correct', line)" />
                                    <ActionButton icon="refresh" tone="danger" :label="`Reverse the ${line.code} entry of ${formatCalendarDate(line.date)}`" @click="emit('reverse', line)" />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            </template>
        </Card>
    </div>
</template>
