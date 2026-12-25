<?php

namespace App\Support\HR\Leave;

use App\Enums\PermissionName;
use App\Models\Employee;
use App\Models\ForcedLeaveSchedule;
use App\Models\LeaveType;
use App\Models\User;
use App\Notifications\HrUpdate;
use App\Support\HR\OfficeHeads;
use App\Support\Notifications\NotificationTemplates;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The annual forced leave schedule (CSC OM No. 59, s. 2026, V.A). The head
 * of an office enters their people's dates; the Annex A approver approves,
 * never their own. Where the approver is outside IMIS (the Chairperson),
 * HRD records the signed approval. A schedule never replaces CS Form No. 6.
 */
class ForcedLeaveSchedules
{
    public const MAX_DATES = 5;

    /** @var array<int, ?int> employee id => the approver's user id */
    private array $approvers = [];

    public function __construct(
        private readonly OfficeHeads $officeHeads,
        private readonly Supervisors $supervisors,
        private readonly LeaveApplications $applications,
        private readonly LeaveCredits $credits,
        private readonly LeaveCharge $charge,
        private readonly WorkingDays $workingDays,
    ) {}

    public function canOpen(User $user): bool
    {
        return $this->seesAll($user) || $this->headedUnitIds($user) !== [] || $this->supervisors->headOfAgency()?->id === $user->id;
    }

    /** Whether this person enters (and changes) the employee's line. */
    public function canEnter(User $user, Employee $employee): bool
    {
        return in_array($this->supervisors->officeFor($employee)?->id, $this->headedUnitIds($user), true)
            || $this->approverId($employee) === $user->id;
    }

    public function canApprove(User $user, Employee $employee): bool
    {
        if ($employee->user_id === $user->id) {
            return false;
        }
        $approver = $this->approverId($employee);

        return $approver === null ? $user->hasPermission(PermissionName::LeaveManage->value) : $approver === $user->id;
    }

    /**
     * Everyone this person may see in the year, scheduled or not.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(User $user, int $year): Collection
    {
        $type = $this->type();
        $all = $this->seesAll($user);
        $employees = Employee::query()->with(['user.organizationalUnit', 'immediateSupervisor'])
            ->whereHas('user', fn ($query) => $query->where('status', 'active'))->get()
            ->reject(fn (Employee $employee) => $employee->isSeparated() || ! $this->credits->eligible($employee, $type))
            ->filter(fn (Employee $employee) => $all || $employee->user_id === $user->id || $this->canEnter($user, $employee));

        $schedules = ForcedLeaveSchedule::query()->with('approver:id,name')->where('year', $year)->whereIn('employee_id', $employees->modelKeys())->get()->keyBy('employee_id');
        $balances = $this->credits->balancesOf($employees->modelKeys(), LeaveType::query()->where('code', 'VL')->sole());

        return $employees->map(function (Employee $employee) use ($user, $type, $schedules, $balances) {
            $schedule = $schedules->get($employee->id);
            $dates = $schedule?->dates ?? [];
            $factors = collect($dates)->map(fn (string $date) => $this->charge->factor($employee, $type, Carbon::parse($date)));

            return [
                'employee_id' => $employee->id,
                'schedule_id' => $schedule?->id,
                'name' => $employee->user->name,
                'photo_url' => $employee->user->profile_photo_url,
                'office' => $this->supervisors->officeFor($employee)?->short_name ?: $this->supervisors->officeFor($employee)?->name,
                'vl_balance' => $balances[$employee->id] ?? 0.0,
                'dates' => $dates,
                'arrangement' => $factors->map(fn (float $factor) => $factor > 1 ? '10-hour' : '8-hour')->unique()->implode(' and '),
                'credits' => round($factors->sum(), 3),
                'coverage' => $schedule?->coverage,
                'approving_authority' => $this->applications->signatories($employee, $type)['approver']['name'] ?? null,
                'approved_at' => $schedule?->approved_at?->toIso8601String(),
                'approved_by' => $schedule?->approver?->name,
                'can_enter' => $this->canEnter($user, $employee),
                'can_approve' => $schedule !== null && $schedule->approved_at === null && $this->canApprove($user, $employee),
            ];
        })->sortBy([['office', 'asc'], ['name', 'asc']])->values();
    }

    /**
     * What the dates would cost, against Forced Leave's yearly limit: a
     * 10-hour day is 1.25 credits, so four of them make the five.
     *
     * @param  array<int, string>  $dates
     * @return array{credits: float, limit: float}
     */
    public function cost(Employee $employee, array $dates): array
    {
        $type = $this->type();

        return ['credits' => $this->charge->forDates($employee, $type, array_values(array_unique($dates))), 'limit' => (float) $type->max_days_per_year];
    }

    /**
     * Saves a person's dates for the year; no dates removes the line. A
     * change to an approved line needs approval again.
     *
     * @param  array{dates?: array<int, string>, coverage?: ?string}  $data  validated
     */
    public function save(Employee $employee, int $year, array $data, User $by): ?ForcedLeaveSchedule
    {
        $type = $this->type();
        $dates = collect($data['dates'] ?? [])->map(fn (string $date) => Carbon::parse($date)->toDateString())->unique()->sort()->values();
        $schedule = ForcedLeaveSchedule::query()->where('employee_id', $employee->id)->where('year', $year)->first()
            ?? (new ForcedLeaveSchedule)->forceFill(['employee_id' => $employee->id, 'year' => $year]);

        if ($dates->isEmpty()) {
            $schedule->exists && $schedule->delete();

            return null;
        }
        if ($dates->contains(fn (string $date) => (int) substr($date, 0, 4) !== $year)) {
            throw ValidationException::withMessages(['dates' => "Every date must be in {$year}."]);
        }
        $off = $dates->filter(fn (string $date) => $this->workingDays->count($date, $date, false, false, $employee) <= 0);
        if ($off->isNotEmpty()) {
            throw ValidationException::withMessages(['dates' => LeaveDates::list($off->values()->all()).($off->count() === 1 ? ' isn\'t a working day.' : ' aren\'t working days.')]);
        }
        if (! $this->credits->eligible($employee, $type)) {
            throw ValidationException::withMessages(['dates' => 'Forced leave doesn\'t apply to this employee.']);
        }

        ['credits' => $credits, 'limit' => $limit] = $this->cost($employee, $dates->all());
        if ($credits > $limit) {
            throw ValidationException::withMessages(['dates' => "Those dates cost {$credits} credits; a year's forced leave is {$limit}."]);
        }

        $schedule->forceFill(['dates' => $dates->all(), 'coverage' => trim((string) ($data['coverage'] ?? '')), 'entered_by' => $by->id]);
        if ($schedule->isDirty(['dates', 'coverage'])) {
            $schedule->forceFill(['approved_by' => null, 'approved_at' => null]);
        }
        $schedule->save();

        return $schedule;
    }

    public function approve(ForcedLeaveSchedule $schedule, User $by): void
    {
        if ($schedule->approved_at !== null) {
            throw ValidationException::withMessages(['schedule' => 'This schedule is already approved.']);
        }

        $schedule->forceFill(['approved_by' => $by->id, 'approved_at' => now()])->save();
        $schedule->employee->user->notify(new HrUpdate(...NotificationTemplates::render('leave_schedule_approved', [
            'year' => $schedule->year,
            'dates' => LeaveDates::list($schedule->dates),
        ]), url: '/my/leave/applications'));
    }

    private function type(): LeaveType
    {
        return LeaveType::query()->where('code', 'FL')->sole();
    }

    private function seesAll(User $user): bool
    {
        return $user->hasAnyPermission([PermissionName::LeaveView->value, PermissionName::LeaveManage->value]);
    }

    /** @return array<int, int> */
    private function headedUnitIds(User $user): array
    {
        return collect($this->officeHeads->all())->filter(fn (array $head) => $head['user']->id === $user->id)->keys()->all();
    }

    // shortcut: works out the signatories per employee; cache by office if the region grows past a few hundred.
    private function approverId(Employee $employee): ?int
    {
        if (! array_key_exists($employee->id, $this->approvers)) {
            $this->approvers[$employee->id] = $this->applications->signatories($employee, $this->type())['approver']['id'] ?? null;
        }

        return $this->approvers[$employee->id];
    }
}
