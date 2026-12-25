<?php

namespace App\Http\Controllers;

use App\Enums\AuditEvent;
use App\Models\Employee;
use App\Models\ForcedLeaveSchedule;
use App\Support\HR\Leave\ForcedLeaveSchedules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The annual forced leave schedule (CSC OM No. 59, s. 2026, V.A), for heads
 * of office, the approving authorities and HRD.
 */
class LeaveScheduleController extends Controller
{
    public function index(Request $request, ForcedLeaveSchedules $schedules): Response
    {
        abort_unless($schedules->canOpen($request->user()), 403);
        $year = (int) ($request->validate(['year' => ['nullable', 'integer', 'between:2027,2100']])['year'] ?? max(2027, today()->year));

        $this->audit()->record(AuditEvent::ForcedLeaveScheduleViewed, "Viewed the {$year} forced leave schedule");

        return Inertia::render('Portal/LeaveSchedule', [
            'year' => $year,
            'rows' => $schedules->rows($request->user(), $year),
        ]);
    }

    /** The running total of the entry form, as the dates change. */
    public function preview(Request $request, Employee $employee, ForcedLeaveSchedules $schedules): JsonResponse
    {
        abort_unless($schedules->canEnter($request->user(), $employee), 403);

        $data = $request->validate(['dates' => ['present', 'array', 'max:'.ForcedLeaveSchedules::MAX_DATES], 'dates.*' => ['required', 'date']]);

        return response()->json($schedules->cost($employee, $data['dates']));
    }

    public function store(Request $request, Employee $employee, ForcedLeaveSchedules $schedules): RedirectResponse
    {
        abort_unless($schedules->canEnter($request->user(), $employee), 403);

        $data = $request->validate([
            'year' => ['required', 'integer', 'between:2027,2100'],
            'dates' => ['present', 'array', 'max:'.ForcedLeaveSchedules::MAX_DATES],
            'dates.*' => ['required', 'date'],
            'coverage' => ['nullable', 'required_with:dates.0', 'string', 'max:300'],
        ], [], ['coverage' => 'service coverage', 'dates.*' => 'date']);
        $schedule = $schedules->save($employee, (int) $data['year'], $data, $request->user());

        $this->audit()->record(AuditEvent::ForcedLeaveScheduleSaved, ($schedule ? 'Saved' : 'Removed')." the {$data['year']} forced leave schedule of {$employee->user->name}", $schedule, ['employee_id' => $employee->id, 'dates' => $data['dates']]);

        return back()->with('status', $schedule ? 'The schedule was saved.' : 'The schedule was removed.');
    }

    public function approve(Request $request, ForcedLeaveSchedule $schedule, ForcedLeaveSchedules $schedules): RedirectResponse
    {
        abort_unless($schedules->canApprove($request->user(), $schedule->employee), 403);

        $schedules->approve($schedule, $request->user());

        $this->audit()->record(AuditEvent::ForcedLeaveScheduleApproved, "Approved the {$schedule->year} forced leave schedule of {$schedule->employee->user->name}", $schedule);

        return back()->with('status', 'The schedule was approved.');
    }
}
