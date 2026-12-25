<script setup>
import DatePicker from '@cscro8/ui/Components/Forms/DatePicker.vue';
import { computed } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AdminLayout from '../../../../Layouts/AdminLayout.vue';
import PageHeader from '@cscro8/ui/Components/UI/PageHeader.vue';
import Card from '@cscro8/ui/Components/UI/Card.vue';
import DataTable from '@cscro8/ui/Components/UI/DataTable.vue';
import PersonCell from '@cscro8/ui/Components/UI/PersonCell.vue';
import CellFacts from '@cscro8/ui/Components/UI/CellFacts.vue';
import { formatCalendarDate, formatDateTime } from '../../../../Utils/datetime';

defineOptions({ layout: AdminLayout });

/**
 * HR-6c: leave reports (legacy hrd/reports.php). The balance summary is
 * Leave Cards and the applications register is Leave Applications.
 */
const props = defineProps({
    reports: { type: Array, required: true },
    filters: { type: Object, required: true },
    rows: { type: Array, required: true },
});

const apply = (changes) => router.get('/admin/hr/leave/reports', { ...props.filters, ...changes }, { preserveScroll: true });
const years = Array.from({ length: 6 }, (_, index) => new Date().getFullYear() + 1 - index);
const days = (value) => Number(value ?? 0).toLocaleString(undefined, { maximumFractionDigits: 3 });
const range = (row) => (row.dates_label && row.date_from !== row.date_to ? row.dates_label : row.date_from === row.date_to ? formatCalendarDate(row.date_from) : `${formatCalendarDate(row.date_from)} – ${formatCalendarDate(row.date_to)}`);

const columns = computed(() => ({
    on_leave: [
        { key: 'name', label: 'Employee' },
        { key: 'office', label: 'Office', value: (row) => row.office ?? '', hidden: true },
        { key: 'type', label: 'Leave' },
        { key: 'date_from', label: 'Dates', value: range },
        { key: 'reference_number', label: 'Reference' },
    ],
    // Counts and days share a cell each; the hidden columns keep every figure in the CSV.
    utilization: [
        { key: 'type', label: 'Leave type' },
        { key: 'filed', label: 'Applications', export: false },
        { key: 'days_with_pay', label: 'Days approved', export: false },
        { key: 'filed_count', label: 'Filed', value: (row) => row.filed, hidden: true },
        { key: 'approved', label: 'Approved', hidden: true },
        { key: 'disapproved', label: 'Disapproved', hidden: true },
        { key: 'pending', label: 'Open', hidden: true },
        { key: 'with_pay', label: 'Days with pay', value: (row) => row.days_with_pay, hidden: true },
        { key: 'days_without_pay', label: 'Days without pay', hidden: true },
    ],
    forced_leave: [
        { key: 'name', label: 'Employee' },
        { key: 'office', label: 'Office', value: (row) => row.office ?? '', hidden: true },
        { key: 'vl_balance', label: 'VL balance', align: 'right' },
        { key: 'monetized', label: 'VL monetized this year', align: 'right' },
        { key: 'taken', label: 'VL/FL taken this year', align: 'right' },
        { key: 'short', label: 'Still to take', align: 'right' },
        { key: 'protected', label: 'Kept (service exigency)', align: 'right' },
        { key: 'to_forfeit', label: 'To forfeit', align: 'right' },
    ],
    without_pay: [
        { key: 'name', label: 'Employee' },
        { key: 'type', label: 'Leave' },
        { key: 'date_from', label: 'Dates', value: range },
        { key: 'days_without_pay', label: 'Days without pay', align: 'right' },
        { key: 'reference_number', label: 'Reference' },
    ],
    adjustments: [
        { key: 'posted_at', label: 'Posted' },
        { key: 'name', label: 'Employee' },
        { key: 'code', label: 'Type', value: (row) => `${row.code} ${row.kind}`, export: false },
        { key: 'amount', label: 'Days', align: 'right' },
        { key: 'particulars', label: 'Particulars' },
        { key: 'leave_type', label: 'Type', value: (row) => row.code, hidden: true },
        { key: 'kind', label: 'Kind', hidden: true },
        { key: 'recorded_by', label: 'By', value: (row) => row.recorded_by ?? '', hidden: true },
    ],
})[props.filters.report]);

const title = computed(() => props.reports.find((report) => report.value === props.filters.report)?.label);
const subtitle = computed(() => (props.filters.report === 'on_leave' ? formatCalendarDate(props.filters.day) : String(props.filters.year)));
</script>

<template>
    <Head title="Leave Reports" />

    <PageHeader title="Leave Reports" :breadcrumbs="[{ label: 'Human Resources', href: '/admin/hr' }, { label: 'Leave Reports' }]">
        <template #actions>
            <label class="sr-only" for="report-kind">Report</label>
            <select id="report-kind" :value="filters.report" class="filter-control" @change="apply({ report: $event.target.value })">
                <option v-for="report in reports" :key="report.value" :value="report.value">{{ report.label }}</option>
            </select>
            <template v-if="filters.report === 'on_leave'">
                <label class="sr-only" for="report-day">Day</label>
                <DatePicker id="report-day" :model-value="filters.day" @update:model-value="apply({ day: $event })" type="date" clearable class="w-44" />
            </template>
            <template v-else>
                <label class="sr-only" for="report-year">Year</label>
                <select id="report-year" :value="filters.year" class="filter-control" @change="apply({ year: $event.target.value })">
                    <option v-for="year in years" :key="year" :value="year">{{ year }}</option>
                </select>
            </template>
        </template>
    </PageHeader>

    <p class="mb-4 text-sm text-text-muted">
        Also: the balance summary is <Link href="/admin/hr/leave" class="text-link hover:underline">Leave Cards</Link>,
        and the applications register is <Link href="/admin/hr/leave/applications" class="text-link hover:underline">Leave Applications</Link>.
    </p>

    <Card :title="title" icon="printer" :description="subtitle">
        <DataTable :key="filters.report" :columns="columns" :rows="rows" :caption="`${title}, ${subtitle}`" :export-name="`imis-leave-${filters.report}`" :numbered="false" empty-text="Nothing to report.">
            <template #cell-name="{ row }">
                <PersonCell :name="row.name" :photo-url="row.photo_url" :href="row.employee_id ? `/admin/hr/employees/${row.employee_id}` : null" :subtitle="row.office" />
            </template>
            <template #cell-filed="{ row }">
                <CellFacts :facts="[{ label: 'Filed', value: row.filed }, { label: 'Approved', value: row.approved }, { label: 'Disapproved', value: row.disapproved || null }, { label: 'Open', value: row.pending || null }]" />
            </template>
            <template #cell-days_with_pay="{ row }">
                <CellFacts :facts="[{ label: 'With pay', value: days(row.days_with_pay) }, { label: 'Without pay', value: row.days_without_pay ? days(row.days_without_pay) : null }]" />
            </template>
            <template #cell-code="{ row }">
                {{ row.code }}
                <div class="text-xs text-text-muted">{{ row.kind }}</div>
            </template>
            <template #cell-date_from="{ row }"><span class="whitespace-nowrap">{{ range(row) }}</span></template>
            <template #cell-posted_at="{ row }">
                <span class="whitespace-nowrap">{{ formatDateTime(row.posted_at) }}</span>
                <div v-if="row.recorded_by" class="text-xs text-text-muted">by {{ row.recorded_by }}</div>
            </template>
            <template v-for="key in ['vl_balance', 'monetized', 'taken', 'short', 'days_without_pay', 'amount']" :key="key" #[`cell-${key}`]="{ row }">
                <span class="tabular-nums">{{ days(row[key]) }}</span>
            </template>
        </DataTable>
    </Card>
</template>
