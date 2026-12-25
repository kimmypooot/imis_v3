<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuditEvent;
use App\Enums\LeaveApplicationStatus;
use App\Http\Controllers\Controller;
use App\Models\LeaveApplication;
use App\Models\LeaveCancellationRequest;
use App\Models\LeaveDesignation;
use App\Models\User;
use App\Support\HR\Leave\LeaveApplications;
use App\Support\HR\Leave\Supervisors;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * HR-6b: every leave application, for HR (legacy hrd/applications.php) —
 * by year and status, each linking to its page.
 */
class LeaveApplicationController extends Controller
{
    public function index(Request $request, LeaveApplications $applications): Response
    {
        $this->authorize('viewAny', LeaveApplication::class);

        $filters = $request->validate([
            'year' => ['nullable', 'regex:/^(all|\d{4})$/'],
            'status' => ['nullable', Rule::enum(LeaveApplicationStatus::class)],
        ]);
        // Leave awaiting a decision can be for next year, so that list isn't cut to one year unless asked.
        $year = $filters['year'] ?? ($request->query('status') === LeaveApplicationStatus::ForReview->value ? 'all' : (string) today()->year);

        return Inertia::render('Admin/HR/Leave/Applications', [
            'filters' => ['year' => $year === 'all' ? 'all' : (int) $year, 'status' => $filters['status'] ?? null],
            'statusOptions' => LeaveApplicationStatus::options(),
            'applications' => LeaveApplication::query()
                ->when($year !== 'all', fn ($query) => $query->whereYear('date_from', (int) $year))
                ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
                ->with(['leaveType', 'employee.user.organizationalUnit'])
                ->latest('date_from')->latest('id')->get()
                ->map(fn (LeaveApplication $application) => $applications->present($application)),
            'canDecide' => $request->user()->hasPermission('leave.manage'),
            'canRecall' => $request->user()->hasPermission('leave.manage') || $this->isHeadOfAgencyOrOic($request->user()),
        ]);
    }

    private function isHeadOfAgencyOrOic(User $user): bool
    {
        $supervisors = app(Supervisors::class);

        // Director IV (Head of Agency)
        if ($supervisors->headOfAgency()?->id === $user->id) {
            return true;
        }

        // Officer-in-charge acting for the Head of Agency
        return LeaveDesignation::query()->activeOn()->where('designee_id', $user->id)->exists();
    }

    /** HRD approve or reject an employee's request to cancel an approved leave. */
    public function decideCancellation(Request $request, LeaveCancellationRequest $cancellation, LeaveApplications $applications): RedirectResponse
    {
        $this->authorize('view', $cancellation->application);

        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'effective_date' => ['nullable', 'date', 'after:1990-01-01'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ], [], ['effective_date' => 'cancel from']);

        $cancellation = $applications->decideCancellation($cancellation, $request->user(), $data);
        $application = $cancellation->application;

        $this->audit()->record(AuditEvent::LeaveCancellationDecided, ucfirst($cancellation->status)." the cancellation of {$application->label}", $application, [
            'decision' => $cancellation->status,
            'from' => $cancellation->effective_date->toDateString(),
        ]);

        return back()->with('status', "**{$application->reference_number}**: the cancellation was **".$cancellation->status.'**.');
    }

    /**
     * HRD, Head of Agency (Director IV), or their OIC record that an approved
     * leave was recalled from a date: the days from then on are taken off the
     * leave and their credits given back.
     */
    public function recall(Request $request, LeaveApplication $application, LeaveApplications $applications): RedirectResponse
    {
        $this->authorize('recall', $application);

        $data = $request->validate([
            'effective_date' => ['required', 'date', 'after:1990-01-01'],
            'reason' => ['required', 'string', 'max:1000'],
            'scan' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.LeaveApplications::ATTACHMENT_KILOBYTES],
        ], ['reason.required' => 'Give the reason for the recall.'], ['effective_date' => 'recall date', 'scan' => 'signed recall']);

        $application = $applications->recall($application, $request->user(), $data);

        $this->audit()->record(AuditEvent::LeaveApplicationRecalled, "Recalled {$application->label} from {$application->recall_from->toDateString()}", $application, [
            'from' => $application->recall_from->toDateString(),
            'credits_restored' => (float) $application->recalled_days,
            'whole' => $application->status === LeaveApplicationStatus::Recalled,
        ]);

        return back()->with('status', "**{$application->reference_number}** was recalled from **".$application->recall_from->format('M j, Y').'**; '.((float) $application->recalled_days > 0 ? '**'.number_format((float) $application->recalled_days, 3).'** credit(s) given back.' : 'no credits to give back.'));
    }

    /**
     * HRD records what the authorized official decided on the returned paper
     * form: approved (with the days with pay), disapproved with the reason
     * written on it, or cancelled. A scan of the signed form can go with it.
     */
    public function decide(Request $request, LeaveApplication $application, LeaveApplications $applications): RedirectResponse
    {
        $this->authorize('view', $application);
        abort_unless($application->signatories !== null, 409, 'This application is decided in IMIS, not on paper.');

        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'disapproved', 'cancelled'])],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'days_with_pay' => ['nullable', 'numeric', 'min:0', 'max:999'],
            'scan' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.LeaveApplications::ATTACHMENT_KILOBYTES],
        ], [], ['days_with_pay' => 'days with pay', 'scan' => 'signed form']);

        $application = $applications->record($application, $request->user(), $data);

        $this->audit()->record(AuditEvent::LeaveApplicationActed, "Recorded the decision on {$application->label}: {$application->status->label()}", $application, array_filter([
            'on_paper' => true,
            'decision' => $data['decision'],
            'scan' => $application->scan_path !== null ? true : null,
        ]));

        return back()->with('status', "**{$application->reference_number}**: **{$application->status->label()}**.");
    }
}
