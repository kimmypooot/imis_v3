<?php

namespace App\Http\Controllers;

use App\Enums\AuditEvent;
use App\Enums\LeaveDetail;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveCancellationRequest;
use App\Models\LeaveType;
use App\Support\HR\Leave\LeaveApplications;
use App\Support\HR\Leave\LeaveCredits;
use App\Support\HR\Leave\Supervisors;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * HR-6b self-service: filing leave on CS Form No. 6 (legacy leave/apply.php),
 * your applications (my-applications.php), and correcting a returned one.
 * The form previews the days and credits as you fill it (a partial
 * reload of `preview`).
 */
class MyLeaveApplicationController extends Controller
{
    public function index(Request $request, LeaveApplications $applications): Response
    {
        $employee = $this->employee($request);
        $list = LeaveApplication::query()->where('employee_id', $employee->id)
            ->with(['leaveType', 'employee.user'])->latest('date_from')->latest('id')->get();
        // Who each one under review is with now, and since when.
        $waiting = $applications->waitingFor($list);

        return Inertia::render('Portal/MyLeaveApplications', [
            'applications' => $list->map(fn (LeaveApplication $application) => [
                ...$applications->present($application),
                'waiting_for' => $waiting[$application->id] ?? null,
            ]),
            'inProgress' => $applications->inProgress($employee),
        ]);
    }

    public function create(Request $request, LeaveApplications $applications, LeaveCredits $credits): Response
    {
        $employee = $this->employee($request);
        $returned = $request->filled('resubmit')
            ? LeaveApplication::query()->where('employee_id', $employee->id)->findOrFail($request->integer('resubmit'))
            : null;

        abort_if($returned && $request->user()->cannot('update', $returned), 403);

        // Types that don't concern this person (Solo Parent Leave for non-solo parents, a leave for
        // the other sex) aren't offered; the type of an application being resubmitted always is.
        // The rest they can't file yet are listed apart, with a short reason.
        $types = LeaveType::query()->active()->ordered()->get();
        $shown = $credits->shownTypeIds($employee, $types);
        $reasons = $types->mapWithKeys(fn (LeaveType $type) => [$type->id => $credits->shortReason($employee, $type)]);
        $shown = array_values(array_filter($shown, fn (int $id) => ! ($reasons[$id]['permanent'] ?? false)));

        $prefill = $request->filled('date_from') && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('date_from'))
            ? ['date_from' => $request->query('date_from'), 'date_to' => $request->query('date_from')]
            : null;

        return Inertia::render('Portal/LeaveApply', [
            'prefill' => $prefill,
            'types' => $types->filter(fn (LeaveType $type) => in_array($type->id, $shown, true) || $type->id === $returned?->leave_type_id)->values()->map(fn (LeaveType $type) => [
                'id' => $type->id,
                'code' => $type->code,
                'name' => $type->name,
                'allows_half_day' => $type->allows_half_day,
                'counts_calendar_days' => $type->counts_calendar_days,
                'advance_filing_days' => $type->advance_filing_days,
                'allows_emergency_filing' => $type->allows_emergency_filing,
                'description' => $type->description,
                'medical_certificate_after_days' => $type->medical_certificate_after_days,
                'supporting_documents' => $type->supporting_documents,
                'requires_attachment' => $type->requires_attachment,
                'event_label' => $type->event_label,
                'event_window_days' => $type->event_window_days,
                'ineligible' => $credits->ineligibilityReasons($employee, $type),
                'unavailable' => $reasons[$type->id]['label'] ?? null,
            ]),
            'detailOptions' => LeaveDetail::optionsByCode(),
            'maxChosenDates' => LeaveApplications::MAX_CHOSEN_DATES,
            'balances' => $credits->visibleBalances($employee),
            'allowances' => $credits->yearlyAllowances($employee, $shown),
            'familyVisit' => $credits->familyVisit($employee),
            'supervisor' => app(Supervisors::class)->for($employee)['name'],
            // Whether a saved signature image will go on the form when they sign.
            'resubmitting' => $returned ? [
                ...$applications->present($returned),
                'returned_remarks' => $returned->steps()->where('action', 'returned')->latest('acted_at')->value('remarks'),
            ] : null,
            // Recomputed as the dates change (partial reload of `preview`): a
            // from–to range, or dates chosen one by one.
            'preview' => fn () => $request->filled('leave_type_id') && ($request->filled('date_from') || $request->filled('dates'))
                ? $applications->preview($employee, $request->only(['leave_type_id', 'date_from', 'date_to', 'dates', 'is_half_day', 'is_emergency', 'detail', 'detail_text', 'late_reason', 'event_date']), $returned)
                : null,
            'attachmentKilobytes' => LeaveApplications::ATTACHMENT_KILOBYTES,
        ]);
    }

    public function store(Request $request, LeaveApplications $applications): RedirectResponse
    {
        $employee = $this->employee($request);
        $application = $applications->file($employee, $this->validated($request, $applications), $request->user());

        $this->audit()->record(AuditEvent::LeaveApplicationFiled, "Filed {$application->label}", $application, [
            'type' => $application->leaveType->code, 'days' => (float) $application->days, 'e_signed' => $application->signed_at ? true : null,
        ]);

        return to_route('leave.applications.show', $application)->with('status', $applications->onPaper()
            ? "Application **{$application->reference_number}** is ready. Print CS Form No. 6, have it signed, and submit it to HRD."
            : "Application **{$application->reference_number}** was submitted.");
    }

    /** Correcting and resubmitting a returned application (a new round). */
    public function update(Request $request, LeaveApplication $application, LeaveApplications $applications): RedirectResponse
    {
        $this->authorize('update', $application);
        abort_unless($application->status->value === 'returned', 409);

        $applications->file($application->employee, $this->validated($request, $applications), $request->user(), $application);
        $this->audit()->record(AuditEvent::LeaveApplicationResubmitted, "Resubmitted {$application->label}", $application);

        return to_route('leave.applications.show', $application)->with('status', "Application **{$application->reference_number}** was resubmitted.");
    }

    /** Asking HRD to cancel an approved leave from a date, with the reason. */
    public function requestCancellation(Request $request, LeaveApplication $application, LeaveApplications $applications): RedirectResponse
    {
        $this->authorize('requestCancellation', $application);

        $data = $request->validate([
            'effective_date' => ['required', 'date', 'after_or_equal:today'],
            'reason' => ['required', 'string', 'max:1000'],
        ], ['effective_date.after_or_equal' => 'Days that have passed were taken: choose today or a later date.', 'reason.required' => 'Say why you are cancelling, so HRD can decide.'], ['effective_date' => 'date']);

        $cancellation = $applications->requestCancellation($application, $request->user(), $data);
        $this->audit()->record(AuditEvent::LeaveCancellationRequested, "Asked to cancel {$application->label} from {$cancellation->effective_date->toDateString()}", $application, ['from' => $cancellation->effective_date->toDateString()]);

        return back()->with('status', 'Your request to cancel **'.$application->reference_number.'** was sent to HRD. The leave stands until they approve it.');
    }

    /** Taking back a cancellation request HRD have not decided yet. */
    public function withdrawCancellation(Request $request, LeaveCancellationRequest $cancellation, LeaveApplications $applications): RedirectResponse
    {
        abort_unless($cancellation->requested_by === $request->user()->id, 403);

        $applications->withdrawCancellation($cancellation);

        return back()->with('status', 'Your request to cancel the leave was withdrawn.');
    }

    public function cancel(Request $request, LeaveApplication $application, LeaveApplications $applications): RedirectResponse
    {
        $this->authorize('update', $application);

        $applications->cancel($application);
        $this->audit()->record(AuditEvent::LeaveApplicationCancelled, "Cancelled {$application->label}", $application);

        return back()->with('status', "Application **{$application->reference_number}** was cancelled.");
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, LeaveApplications $applications): array
    {
        // No e-signature: COA requires a wet signature on the printed CS Form No. 6.
        return $request->validate($applications->rules(), [], LeaveApplications::attributes());
    }

    private function employee(Request $request): Employee
    {
        $employee = $request->user()->employee;
        abort_unless($employee, 403, 'HR hasn\'t set up your employee record yet.');

        return $employee->load(['user', 'immediateSupervisor:id,name,position']);
    }
}
