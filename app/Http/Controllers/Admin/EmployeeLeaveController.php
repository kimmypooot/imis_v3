<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuditEvent;
use App\Enums\LedgerEntryKind;
use App\Http\Controllers\Controller;
use App\Models\CtoCertificate;
use App\Models\Employee;
use App\Models\LeaveCardMonth;
use App\Models\LeaveLedgerEntry;
use App\Models\User;
use App\Notifications\HrUpdate;
use App\Support\HR\Leave\CtoCertificates;
use App\Support\HR\Leave\LeaveApplications;
use App\Support\HR\Leave\LeaveCredits;
use App\Support\HR\Leave\Supervisors;
use App\Support\Notifications\NotificationTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * HR-6a: one person's leave card for HR — balances, the year's ledger
 * with running balances, opening balances and adjustments, reversals,
 * and their leave settings (immediate supervisor, solo parent). Opening
 * someone else's card is audited.
 */
class EmployeeLeaveController extends Controller
{
    public function show(Request $request, Employee $employee, LeaveCredits $credits, Supervisors $supervisors, CtoCertificates $cto): Response
    {
        $this->authorize('viewLeave', $employee);
        $employee->load(['user', 'immediateSupervisor:id,name,position']);
        $supervisor = $supervisors->for($employee);
        $rule = $supervisors->byRule($employee);

        $year = $request->integer('year', (int) today()->year);
        $year = $year >= 1990 && $year <= 2100 ? $year : (int) today()->year;

        if ($employee->user_id !== $request->user()->id) {
            $this->audit()->record(AuditEvent::LeaveCardViewed, "Viewed the leave card of {$employee->user->name}", $employee, ['year' => $year]);
        }

        $canManage = $request->user()->can('editLeaveCard', $employee);

        return Inertia::render('Admin/HR/Employees/Leave', [
            'employee' => ['id' => $employee->id, 'name' => $employee->user->name, 'status' => $employee->employment_status?->label() ?? 'Not Set'],
            ...$credits->cardPage($employee, $year),
            'settings' => [
                'immediate_supervisor_id' => $employee->immediate_supervisor_id,
                'supervisor' => $supervisor['name'],
                'supervisor_position' => $supervisor['position'],
                'supervisor_source' => $supervisor['source'],
                'supervisor_by_rule' => $rule ? trim($rule['name'].', '.$rule['position'], ', ') : null,
                'is_solo_parent' => $employee->is_solo_parent,
                'family_visit_eligible' => $employee->family_visit_eligible,
                // The ID number itself only reaches those who may edit it.
                'solo_parent_id_number' => $canManage ? $employee->solo_parent_id_number : null,
                'solo_parent_id_expiry' => $employee->solo_parent_id_expiry?->toDateString(),
                'solo_parent_valid' => $employee->hasValidSoloParentId(),
                'pds_solo_parent' => $canManage && $credits->pdsSaysSoloParent($employee),
            ],
            'cto' => $cto->rows($employee),
            'canManage' => $canManage,
            'manageOptions' => $canManage ? [
                'kindOptions' => LedgerEntryKind::manualOptions(),
                'supervisorOptions' => User::query()->whereKeyNot($employee->user_id)->where('status', 'active')->orderBy('name')->get(['id', 'name'])
                    ->map(fn (User $user) => ['value' => $user->id, 'label' => $user->name]),
            ] : null,
        ]);
    }

    public function store(Request $request, Employee $employee, LeaveCredits $credits): RedirectResponse
    {
        $this->authorize('editLeaveCard', $employee);

        $entry = $credits->postManual($employee, $request->validate($credits->manualRules(), [], ['leave_type_id' => 'leave type', 'entry_date' => 'date']), $request->user());

        $this->audit()->record(AuditEvent::LeaveCreditPosted, "Posted a {$entry->kind->label()} to the leave card of {$employee->user->name}", $entry, [
            'kind' => $entry->kind->value, 'type' => $entry->leaveType->code, 'amount' => (float) $entry->amount,
        ]);

        if ($entry->kind === LedgerEntryKind::Adjustment) {
            $this->tellAdjusted($employee, $entry);
        }

        return back()->with('status', "**{$entry->kind->label()}** posted.");
    }

    public function document(Employee $employee, LeaveLedgerEntry $entry): StreamedResponse
    {
        $this->authorize('viewLeave', $employee);
        abort_unless($entry->document_path !== null, 404);

        $this->audit()->record(AuditEvent::LeaveCreditDocumentViewed, "Opened the supporting document of a leave credit entry of {$employee->user->name}", $entry);

        return Storage::disk(LeaveApplications::DISK)->download($entry->document_path, $entry->document_name);
    }

    /** CSC OM No. 59, s. 2026, V.D: the employee is told of a change to their leave record. */
    private function tellAdjusted(Employee $employee, LeaveLedgerEntry $entry): void
    {
        $employee->user->notify(new HrUpdate(...NotificationTemplates::render('leave_adjusted', [
            'leave_type' => $entry->leaveType->name,
            'amount' => ($entry->amount > 0 ? '+' : '').((float) $entry->amount),
            'particulars' => $entry->particulars,
        ]), url: '/my/leave/card'));
    }

    public function storeCto(Request $request, Employee $employee, CtoCertificates $certificates): RedirectResponse
    {
        $this->authorize('editLeaveCard', $employee);

        $certificate = $certificates->record($employee, $request->validate($certificates->rules(), [], ['issued_on' => 'date issued', 'valid_until' => 'valid until']), $request->user());

        $this->audit()->record(AuditEvent::LeaveCreditPosted, 'Credited '.CtoCertificates::hours($certificate->minutes)." of compensatory time off to {$employee->user->name}", $certificate, [
            'minutes' => $certificate->minutes, 'valid_until' => $certificate->valid_until->toDateString(),
        ]);

        return back()->with('status', 'The certificate was credited.');
    }

    public function voidCto(Request $request, Employee $employee, CtoCertificate $certificate, CtoCertificates $certificates): RedirectResponse
    {
        $this->authorize('editLeaveCard', $employee);
        abort_unless($certificate->employee_id === $employee->id, 404);

        $data = $request->validate(['reason' => ['required', 'string', 'max:300']]);
        $certificates->void($certificate, $data['reason'], $request->user());

        $this->audit()->record(AuditEvent::LeaveCreditReversed, "Voided a CTO certificate of {$employee->user->name}", $certificate, ['reason' => $data['reason']]);

        return back()->with('status', 'The certificate was voided.');
    }

    public function reverse(Request $request, Employee $employee, LeaveLedgerEntry $entry, LeaveCredits $credits): RedirectResponse
    {
        $this->authorize('editLeaveCard', $employee);

        $data = $request->validate(['reason' => ['required', 'string', 'max:300']]);
        $reversal = $credits->reverse($entry, $data['reason'], $request->user());

        $this->audit()->record(AuditEvent::LeaveCreditReversed, "Reversed a leave credit entry of {$employee->user->name}", $reversal, ['reversed_entry' => $entry->id, 'reason' => $data['reason']]);

        $this->tellAdjusted($employee, $reversal);

        return back()->with('status', 'The entry was reversed.');
    }

    public function correct(Request $request, Employee $employee, LeaveLedgerEntry $entry, LeaveCredits $credits): RedirectResponse
    {
        $this->authorize('editLeaveCard', $employee);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'between:-999,999'],
            'reason' => ['required', 'string', 'max:300'],
        ]);
        $result = $credits->correct($entry, (float) $data['amount'], $data['reason'], $request->user());

        $this->audit()->record(AuditEvent::LeaveCreditCorrected, "Corrected a leave credit entry of {$employee->user->name}", $result['corrected'], [
            'corrected_entry' => $entry->id, 'reversal' => $result['reversal']->id, 'from' => (float) $entry->amount, 'to' => (float) $result['corrected']->amount, 'reason' => $data['reason'],
        ]);

        $this->tellAdjusted($employee, $result['corrected']);

        return back()->with('status', 'The entry was corrected.');
    }

    public function correctMonth(Request $request, Employee $employee, LeaveCardMonth $cardMonth, LeaveCredits $credits): RedirectResponse
    {
        $this->authorize('editLeaveCard', $employee);

        $changed = $credits->correctMonth($cardMonth, $request->validate($credits->monthCorrectionRules()), $request->user());

        $label = $cardMonth->month === 0 ? "the {$cardMonth->year} brought-forward balance" : Carbon::create($cardMonth->year, $cardMonth->month, 1)->format('F Y');
        $this->audit()->record(AuditEvent::LeaveCardMonthCorrected, "Corrected {$label} on the leave card of {$employee->user->name}", $cardMonth, [
            'year' => $cardMonth->year, 'month' => $cardMonth->month, 'fields' => $changed, 'reason' => $cardMonth->correction_reason,
        ]);

        return back()->with('status', 'The leave card month was corrected.');
    }

    public function storeMonth(Request $request, Employee $employee, LeaveCredits $credits): RedirectResponse
    {
        $this->authorize('editLeaveCard', $employee);

        $data = $request->validate([
            'year' => ['required', 'integer', 'between:1990,'.today()->year],
            'month' => ['required', 'integer', 'between:1,12'],
            ...$credits->monthCorrectionRules(),
        ]);
        $row = $credits->enterMonth($employee, (int) $data['year'], (int) $data['month'], $data, $request->user());

        $label = Carbon::create($row->year, $row->month, 1)->format('F Y');
        $this->audit()->record(AuditEvent::LeaveCardMonthCorrected, "Entered {$label} on the leave card of {$employee->user->name}", $row, [
            'year' => $row->year, 'month' => $row->month, 'reason' => $row->correction_reason,
        ]);

        return back()->with('status', 'The leave card month was saved.');
    }

    public function updateSettings(Request $request, Employee $employee, LeaveCredits $credits): RedirectResponse
    {
        $this->authorize('editLeaveCard', $employee);

        $changed = $credits->updateSettings($employee, $request->validate($credits->settingsRules(), [], [
            'immediate_supervisor_id' => 'immediate supervisor', 'solo_parent_id_number' => 'Solo Parent ID number', 'solo_parent_id_expiry' => 'ID expiry',
        ]));

        if ($changed !== []) {
            // Field names only — never the ID number.
            $this->audit()->record(AuditEvent::LeaveSettingsUpdated, "Updated the leave settings of {$employee->user->name}", $employee, ['fields' => $changed]);
        }

        return back()->with('status', 'Leave settings saved.');
    }
}
