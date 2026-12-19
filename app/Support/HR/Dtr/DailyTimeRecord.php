<?php

namespace App\Support\HR\Dtr;

use App\Enums\LeaveApplicationStatus;
use App\Models\DtrAdjustment;
use App\Models\DtrSlip;
use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\Holiday;
use App\Models\LeaveApplication;
use App\Models\WorkSchedule;
use App\Support\HR\Leave\HolidayCalendar;
use App\Support\HR\Leave\Supervisors;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * DTR: the daily time record for an employee over a period, one row per
 * day plus the totals the CS Form No. 48 prints. Everything is loaded once
 * for the period, and every amount is in whole minutes.
 *
 * Per day, in this order:
 * 1. An HRD adjustment: `credit` and `travel` credit a full day; `times`
 *    replaces the punches. (An employee's own entry is `times` too, or
 *    `hours`: the hours worked, counted at step 6.)
 * 2. A rest day (weekend, or the schedule's rest weekday): nothing is
 *    required or credited; a punch is shown and flagged `worked_day_off`.
 * 3. No schedule assigned: the punches are shown and nothing is calculated.
 * 4. A holiday that is a day off: credits a full day.
 * 5. Approved leave: a full day credits a full day (leave without pay,
 *    nothing); half-day leave credits half and the punches are judged for
 *    the other half.
 * 6. A working day, by Rule B (DayCalculator). A day that has not happened
 *    yet, or today before anyone has punched, is `upcoming`, not absent.
 *    Entered hours (`hours`) count up to the schedule's requirement for the
 *    day, never more; the rest is undertime, and nothing is late.
 */
class DailyTimeRecord
{
    public function __construct(
        private readonly EmployeePunches $punches = new EmployeePunches,
        private readonly DayCalculator $calculator = new DayCalculator,
    ) {}

    /**
     * @param  array<string, DtrAdjustment>  $overrides  unsaved adjustments by Y-m-d that stand in for the stored ones (a preview of times being entered)
     * @return array{days: Collection<int, array<string, mixed>>, totals: array<string, mixed>}
     */
    public function build(Employee $employee, Carbon $from, Carbon $to, array $overrides = []): array
    {
        return $this->buildMany(collect([$employee]), $from, $to, [$employee->id => $overrides])[$employee->id];
    }

    /**
     * Several employees' records over the same period: the punches, HRD
     * adjustments, approved leave and schedules are read once for all of
     * them (holidays once in all), then each record is worked out the same
     * way build() does.
     *
     * @param  Collection<int, Employee>  $employees
     * @param  array<int, array<string, DtrAdjustment>>  $overrides  per employee id, as build()'s
     * @return array<int, array{days: Collection<int, array<string, mixed>>, totals: array<string, mixed>}> keyed by employee id
     */
    public function buildMany(Collection $employees, Carbon $from, Carbon $to, array $overrides = []): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();
        $ids = $employees->pluck('id')->unique()->values()->all();

        $punches = $this->punches->byDayForMany($employees, $from, $to);
        $allHolidays = app(HolidayCalendar::class)->between($from, $to);
        $scoped = $allHolidays->contains(fn (Holiday $holiday) => ! empty($holiday->offices));

        if ($scoped && method_exists($employees, 'loadMissing')) {
            $employees->loadMissing('user');
        }

        $adjustments = $this->forEach($ids, fn (array $chunk) => DtrAdjustment::query()->whereIn('employee_id', $chunk)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->get())
            ->groupBy('employee_id');
        $leave = $this->leaveByDay($ids, $from, $to);
        $pending = $this->pendingLeaveByDay($ids, $from, $to);
        $slips = new DtrSlips(app(Supervisors::class));
        $official = $slips->officialByDay($ids, $from, $to);
        $personal = $slips->personalByDay($ids, $from, $to);
        $assignments = $this->forEach($ids, fn (array $chunk) => EmployeeWorkSchedule::query()->with('schedule.fallback')->whereIn('employee_id', $chunk)
            ->where('valid_from', '<=', $to->toDateString())
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $from->toDateString()))
            ->get())
            ->groupBy('employee_id');

        $weeks = (new WorkArrangementCalendar)->weeks($from, $to);

        $records = [];
        foreach ($employees as $employee) {
            $own = ($adjustments->get($employee->id) ?? collect())
                ->keyBy(fn (DtrAdjustment $adjustment) => $adjustment->date->toDateString())
                ->toBase()->merge($overrides[$employee->id] ?? []);
            $schedules = $assignments->get($employee->id) ?? collect();
            $unitId = $employee->user?->organizational_unit_id ? (int) $employee->user->organizational_unit_id : null;
            $holidays = ($scoped ? $allHolidays->filter(fn (Holiday $holiday) => $holiday->appliesToUnit($unitId)) : $allHolidays)
                ->keyBy(fn (Holiday $holiday) => $holiday->date->toDateString());
            $days = collect(CarbonPeriod::create($from, $to))->map(fn (Carbon $day) => $this->day(
                $day,
                $punches[$employee->id]->get($day->toDateString()),
                $this->scheduleOn($schedules, $day, $weeks),
                $holidays->get($day->toDateString()),
                $leave[$employee->id][$day->toDateString()] ?? null,
                $own->get($day->toDateString()),
                $pending[$employee->id][$day->toDateString()] ?? null,
                $official[$employee->id][$day->toDateString()] ?? [],
                $personal[$employee->id][$day->toDateString()] ?? [],
            ))->values();

            $records[$employee->id] = ['days' => $days, 'totals' => $this->totals($days, $holidays)];
        }

        return $records;
    }

    /**
     * Runs a whereIn query over the ids a few hundred at a time.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  array<int, int>  $ids
     * @param  callable(array<int, int>): \Illuminate\Database\Eloquent\Collection<int, TModel>  $query
     * @return Collection<int, TModel>
     */
    private function forEach(array $ids, callable $query): Collection
    {
        return collect(array_chunk($ids, 500))->flatMap(fn (array $chunk) => $query($chunk)->all())->values();
    }

    /**
     * @param  array{in: Carbon, out: Carbon, count: int}|null  $punch
     * @param  array{fraction: float, name: string, without_pay: bool}|null  $leave
     * @return array<string, mixed>
     */
    private function day(Carbon $day, ?array $punch, ?WorkSchedule $schedule, ?Holiday $holiday, ?array $leave, ?DtrAdjustment $adjustment, ?string $pendingLeave = null, array $officialBusiness = [], array $personalPassSlips = []): array
    {
        $in = $punch['in'] ?? null;
        $out = $punch['out'] ?? null;
        $count = $punch['count'] ?? 0;
        $flags = [];

        if ($adjustment?->kind === 'times') {
            // Whichever time HRD leaves empty stays as punched.
            $rawOut = $count > 1 ? $out : null;
            $lone = $count === 1 ? $in : null;
            $in = $adjustment->time_in ? $day->copy()->setTimeFromTimeString($adjustment->time_in) : $in;
            // A single punch is the time out when HRD supplies the missing time in.
            $out = $adjustment->time_out
                ? $day->copy()->setTimeFromTimeString($adjustment->time_out)
                : ($rawOut ?? ($adjustment->time_in && $lone && $lone->gt($in) ? $lone : null));
            $count = $in && $out ? 2 : ($in ? 1 : 0);
        }
        if ($adjustment) {
            $flags[] = 'adjusted';
        }

        // Four punches mean the break was punched: the second and third are its out and in.
        $times = $adjustment ? [] : ($punch['times'] ?? []);
        $breakOut = count($times) === 4 ? $times[1]->format('H:i') : null;
        $breakIn = count($times) === 4 ? $times[2]->format('H:i') : null;

        $row = function (string $status, int $minutes = 0, string $remark = '', int $late = 0, int $undertime = 0, int $absent = 0) use ($day, &$in, &$out, &$count, &$flags, $breakOut, $breakIn, $adjustment): array {
            return [
                'date' => $day->toDateString(),
                'weekday' => $day->isoWeekday(),
                'in' => $in?->format('H:i'),
                'break_out' => $breakOut,
                'break_in' => $breakIn,
                'adjustment_id' => $adjustment?->id,
                'adjustment' => $adjustment ? [
                    'id' => $adjustment->id,
                    'kind' => $adjustment->kind,
                    'time_in' => $adjustment->time_in ? substr($adjustment->time_in, 0, 5) : null,
                    'time_out' => $adjustment->time_out ? substr($adjustment->time_out, 0, 5) : null,
                    // The hours worked an employee entered instead of times: 8, or 7.5.
                    'hours' => $adjustment->hours(),
                    'remark' => $adjustment->remark,
                    'by_employee' => (bool) $adjustment->entered_by_employee,
                    'verified' => $adjustment->verified_at !== null,
                ] : null,
                'out' => $out && $count > 1 ? $out->format('H:i') : null,
                'minutes' => $minutes,
                'late_minutes' => $late,
                'undertime_minutes' => $undertime,
                // The unworked half of a half-day leave: an absence, not undertime.
                'absent_minutes' => $absent,
                'status' => $status,
                'remark' => $remark,
                'flags' => $flags,
            ];
        };

        $required = $schedule?->required_minutes ?? 0;

        if ($adjustment && in_array($adjustment->kind, ['credit', 'travel'], true)) {
            return $row($adjustment->kind, $required, $adjustment->remark);
        }

        $restDay = $day->isWeekend() || ($schedule?->isRestWeekday($day) ?? false);
        if ($restDay) {
            if ($punch) {
                $flags[] = 'worked_day_off';
            }

            return $row($day->isWeekend() ? 'weekend' : 'rest_day', 0, $day->isWeekend() ? 'Weekend' : $this->restLabel($schedule));
        }

        if ($schedule === null) {
            return $row('no_schedule', 0, $holiday?->name ?? '');
        }

        if ($holiday?->type->isDayOff() && ! $adjustment) {
            return $row('holiday', $required, $holiday->name);
        }

        if ($leave && $leave['fraction'] >= 1 && ! $adjustment) {
            return $row('leave', $leave['without_pay'] ? 0 : $required, $leave['name']);
        }

        if ($day->gt(today()) || ($day->isToday() && ! $punch && ! $adjustment)) {
            return $row('upcoming');
        }

        // A leave filed for the day that nobody has decided yet: not credited, and not final until HRD records the decision.
        if ($pendingLeave !== null && ! $punch && ! $adjustment && $officialBusiness === []) {
            $flags[] = 'leave_pending';

            return $row('absent', 0, "Leave filed, awaiting decision ({$pendingLeave})");
        }

        if ($adjustment?->kind === 'hours') {
            $counted = min((int) $adjustment->worked_minutes, $required);

            return $row($counted < $required ? 'undertime' : 'present', $counted, $adjustment->remark, 0, $required - $counted);
        }

        // Official business (an OBAS, or a pass slip for official business) is time rendered. HRD's own times replace it.
        $windows = $adjustment ? [] : array_map(fn (array $entry) => [$entry[0], $entry[1]], $officialBusiness);
        $result = $this->calculator->forWorkingDay($schedule, $day, $in, $out, $count, $leave && ! $adjustment ? $leave['fraction'] : 0.0, $windows);
        if ($windows !== []) {
            $flags[] = 'official_business';
            if (collect($officialBusiness)->contains(fn (array $entry) => $entry[2]->verified_at === null)) {
                $flags[] = 'slip_unverified';
            }
        }
        $ob = collect($officialBusiness)->map(fn (array $entry) => $entry[0]->format('H:i').'–'.$entry[1]->format('H:i'))->implode(', ');

        if ($leave && ! $adjustment) {
            $credit = $leave['without_pay'] ? 0 : (int) round($required * $leave['fraction']);

            // Nothing (or one punch) for the other half is an absence, which is without pay; only a short half is undertime.
            $missing = in_array($result['status'], ['absent', 'incomplete'], true) ? $result['undertime_minutes'] : 0;

            return $row('leave', $result['minutes'] + $credit, 'Half-day '.$leave['name'], 0, $result['undertime_minutes'] - $missing, $missing);
        }

        // HRD's reason shows instead of the usual remark, so a correction is never mistaken for a punch.
        $remark = $adjustment?->kind === 'times'
            ? $adjustment->remark
            : $this->remark($result['status']);

        if ($windows !== [] && $ob !== '') {
            $remark = $result['status'] === 'present' ? "Official business {$ob}" : trim($remark.' · Official business '.$ob, ' ·');
        }

        // A personal pass slip is time out of the office, deducted as undertime; the lunch hour is not. What is deducted is the
        // time the Security Guard wrote on the signed slip, which HRD record: the employee's own time is only a reference.
        $recorded = array_values(array_filter($personalPassSlips, fn (array $entry) => $entry[2]->hasGuardTimes()));
        if (! $adjustment && count($recorded) < count($personalPassSlips)) {
            $flags[] = 'guard_time_pending';
            $remark = trim($remark === 'OK' ? 'Pass slip: guard\'s time not recorded yet' : $remark.' · Pass slip: guard\'s time not recorded yet', ' ·');
        }
        $away = $adjustment || $recorded === [] ? 0 : $this->personalPassSlipMinutes($schedule, $day, $recorded, $in, $count > 1 ? $out : null);
        if ($away > 0) {
            $flags[] = 'personal_pass_slip';
            if (collect($personalPassSlips)->contains(fn (array $entry) => $entry[2]->verified_at === null)) {
                $flags[] = 'slip_unverified';
            }
            $status = $result['status'] === 'present' ? 'undertime' : $result['status'];
            $remark = trim($remark === 'OK' ? 'Personal pass slip' : $remark.' · Personal pass slip', ' ·');

            return $row($status, max(0, $result['minutes'] - $away), $remark, $result['late_minutes'], $result['undertime_minutes'] + $away);
        }

        return $row($result['status'], $result['minutes'], $remark, $result['late_minutes'], $result['undertime_minutes']);
    }

    /**
     * Minutes of personal pass slips spent out of the office while on site
     * (between the first and last punch), less any that fall in the lunch
     * hour, which is not worked time anyway.
     *
     * @param  array<int, array{0: Carbon, 1: Carbon, 2: DtrSlip}>  $slips
     */
    private function personalPassSlipMinutes(WorkSchedule $schedule, Carbon $day, array $slips, ?Carbon $in, ?Carbon $out): int
    {
        if ($in === null || $out === null) {
            return 0;
        }

        $lunch = $schedule->breakWindow($day);
        $minutes = 0;

        foreach ($slips as [$from, $to]) {
            $start = $from->copy()->max($in);
            $end = $to->copy()->min($out);
            if ($end->lte($start)) {
                continue;
            }

            $away = intdiv($end->timestamp - $start->timestamp, 60);
            if ($lunch !== null) {
                $overlapStart = $start->copy()->max($lunch[0]);
                $overlapEnd = $end->copy()->min($lunch[1]);
                $away -= $overlapEnd->gt($overlapStart) ? intdiv($overlapEnd->timestamp - $overlapStart->timestamp, 60) : 0;
            }

            $minutes += max(0, $away);
        }

        return $minutes;
    }

    /**
     * The usual remark for a day with this status (an employee or HRD reason replaces it on the sheet).
     */
    public function remark(string $status): string
    {
        return match ($status) {
            'present' => 'OK',
            'late' => 'Late',
            'undertime' => 'Undertime',
            'incomplete' => 'Incomplete punches',
            'absent' => 'Absent',
            default => '',
        };
    }

    private function restLabel(?WorkSchedule $schedule): string
    {
        return $schedule && str_contains(strtolower($schedule->name), 'compressed') ? 'Compressed Work Week' : 'Rest day';
    }

    /**
     * The schedule followed on a day: the assigned one, or its fallback in a
     * week the work arrangement calendar makes 8-hour.
     *
     * @param  Collection<int, EmployeeWorkSchedule>  $assignments
     * @param  Collection<string, array{arrangement: string}>  $weeks
     */
    private function scheduleOn(Collection $assignments, Carbon $day, Collection $weeks): ?WorkSchedule
    {
        $assigned = $assignments->first(fn (EmployeeWorkSchedule $assignment) => $assignment->valid_from->lte($day)
            && ($assignment->valid_to === null || $assignment->valid_to->gte($day)))?->schedule;

        return (new WorkArrangementCalendar)->scheduleFor($assigned, $weeks->get($day->copy()->startOfWeek()->toDateString())['arrangement'] ?? 'cww');
    }

    /**
     * Approved leave by date: a full day, or half a day when the leave is
     * a single half day. Per employee id.
     *
     * @param  array<int, int>  $employeeIds
     * @return array<int, array<string, array{fraction: float, name: string, without_pay: bool}>>
     */
    private function leaveByDay(array $employeeIds, Carbon $from, Carbon $to): array
    {
        $byDay = [];

        $this->forEach($employeeIds, fn (array $chunk) => LeaveApplication::query()
            ->with('leaveType')
            ->whereIn('employee_id', $chunk)
            ->where('status', LeaveApplicationStatus::Approved)
            ->whereDate('date_from', '<=', $to)->whereDate('date_to', '>=', $from)
            ->orderBy('date_from')->orderBy('id')->get())
            ->sortBy(fn (LeaveApplication $application) => [$application->date_from->toDateString(), $application->id])
            ->each(function (LeaveApplication $application) use (&$byDay, $from, $to) {
                foreach ($application->coveredDates() as $date) {
                    $day = Carbon::parse($date);
                    if ($day->lt($from) || $day->gt($to) || isset($byDay[$application->employee_id][$day->toDateString()])) {
                        continue;
                    }

                    $byDay[$application->employee_id][$day->toDateString()] = [
                        'fraction' => $application->is_half_day && $application->date_from->equalTo($application->date_to) ? 0.5 : 1.0,
                        'name' => $application->leaveType->name,
                        'without_pay' => $application->leaveType->code === 'LWOP',
                    ];
                }
            });

        return $byDay;
    }

    /**
     * Leave filed and not decided yet (printed and awaiting HRD, or in the
     * approval chain), by date, for whole days only. Per employee id.
     *
     * @param  array<int, int>  $employeeIds
     * @return array<int, array<string, string>>
     */
    private function pendingLeaveByDay(array $employeeIds, Carbon $from, Carbon $to): array
    {
        $byDay = [];

        $this->forEach($employeeIds, fn (array $chunk) => LeaveApplication::query()
            ->with('leaveType')
            ->whereIn('employee_id', $chunk)
            ->where('status', LeaveApplicationStatus::ForReview)
            ->where('is_half_day', false)
            ->whereDate('date_from', '<=', $to)->whereDate('date_to', '>=', $from)
            ->orderBy('id')->get())
            ->each(function (LeaveApplication $application) use (&$byDay, $from, $to) {
                foreach ($application->coveredDates() as $date) {
                    $day = Carbon::parse($date);
                    if ($day->between($from, $to)) {
                        $byDay[$application->employee_id][$day->toDateString()] ??= $application->leaveType->name;
                    }
                }
            });

        return $byDay;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $days
     * @param  Collection<string, Holiday>  $holidays
     * @return array<string, mixed>
     */
    private function totals(Collection $days, Collection $holidays): array
    {
        $weekdays = $days->filter(fn (array $day) => $day['weekday'] < 6);

        return [
            'minutes' => $days->sum('minutes'),
            'late_minutes' => $days->sum('late_minutes'),
            'undertime_minutes' => $days->sum('undertime_minutes'),
            'absences' => $days->where('status', 'absent')->count(),
            'late_count' => $days->where('late_minutes', '>', 0)->count(),
            'undertime_count' => $days->where('undertime_minutes', '>', 0)->count(),
            'half_day_absences' => $days->where('absent_minutes', '>', 0)->count(),
            'official_business_days' => $days->filter(fn (array $day) => in_array('official_business', $day['flags'], true))->count(),
            'guard_times_pending' => $days->filter(fn (array $day) => in_array('guard_time_pending', $day['flags'], true))->count(),
            'slips_to_verify' => $days->filter(fn (array $day) => in_array('slip_unverified', $day['flags'], true))->count(),
            'pending_leave_days' => $days->filter(fn (array $day) => in_array('leave_pending', $day['flags'], true))->count(),
            'leave_days' => (float) $days->filter(fn (array $day) => $day['status'] === 'leave')
                ->sum(fn (array $day) => str_starts_with($day['remark'], 'Half-day') ? 0.5 : 1.0),
            'travel_days' => $days->where('status', 'travel')->count(),
            'regular_days' => $weekdays->count(),
            'weekend_days' => $days->count() - $weekdays->count(),
            'holiday_days' => $weekdays->filter(fn (array $day) => $holidays->get($day['date'])?->type->isDayOff() ?? false)->count(),
        ];
    }
}
