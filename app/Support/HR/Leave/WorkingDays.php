<?php

namespace App\Support\HR\Leave;

use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\FwaArrangement;
use App\Models\Holiday;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * HR-6: counts leave days as the legacy WorkingDayService did — weekdays
 * between two dates (inclusive), skipping regular and special non-working
 * holidays; a half day on a single working day counts 0.5. Leave counted
 * in calendar days (maternity) counts every day.
 *
 * Given the employee, an approved compressed work week's rest days are
 * skipped too (HR-6c), and so is the rest weekday of the work schedule
 * they follow (CSC OM No. 26, s. 2026: Friday is a non-working day).
 */
class WorkingDays
{
    public function count(Carbon|string $from, Carbon|string $to, bool $halfDay = false, bool $calendarDays = false, ?Employee $employee = null): float
    {
        $from = Carbon::parse($from)->startOfDay();
        $to = Carbon::parse($to)->startOfDay();

        if ($from->gt($to)) {
            return 0.0;
        }

        if ($calendarDays) {
            return (float) ($from->diffInDays($to) + 1);
        }

        $daysOff = $this->holidaysBetween($from, $to, $employee);
        $restDays = $employee ? $this->restDays($employee, $from, $to) : [];
        $scheduled = $employee ? $this->scheduleRestDays($employee, $from, $to) : collect();
        $working = collect(CarbonPeriod::create($from, $to))
            ->filter(fn (Carbon $day) => ! $day->isWeekend() && ! isset($daysOff[$day->toDateString()]) && ! in_array($day->isoWeekday(), $restDays, true)
                && ! $scheduled->contains(fn (EmployeeWorkSchedule $assignment) => $assignment->valid_from->lte($day) && ($assignment->valid_to === null || $assignment->valid_to->gte($day))
                    && in_array($day->isoWeekday(), $assignment->schedule->rest_weekdays ?? [], true)))
            ->count();

        if ($halfDay) {
            return $from->equalTo($to) && $working === 1 ? 0.5 : 0.0;
        }

        return (float) $working;
    }

    public function isWorkingDay(Carbon|string $date): bool
    {
        return $this->count($date, $date) === 1.0;
    }

    /**
     * Weekdays in a month, holidays not subtracted — the denominator the
     * legacy LMS used to pro-rate accrual for leave without pay.
     */
    public function weekdaysInMonth(int $year, int $month): int
    {
        $start = Carbon::create($year, $month, 1);

        return collect(CarbonPeriod::create($start, $start->copy()->endOfMonth()))
            ->reject(fn (Carbon $day) => $day->isWeekend())
            ->count();
    }

    /**
     * HR-6c: the rest days of an approved compressed work week running in
     * the period (the latest one), as the legacy WorkingDayService did.
     *
     * @return array<int, int> ISO weekdays
     */
    private function restDays(Employee $employee, Carbon $from, Carbon $to): array
    {
        return FwaArrangement::query()->where('employee_id', $employee->id)->where('type', 'cww')
            ->inEffect($from, $to)->latest('effective_from')->first()?->restDays() ?? [];
    }

    /**
     * The schedules the employee follows in the period that have a rest
     * weekday (a compressed workweek's Friday), which is not a working day.
     *
     * @return Collection<int, EmployeeWorkSchedule>
     */
    private function scheduleRestDays(Employee $employee, Carbon $from, Carbon $to): Collection
    {
        return EmployeeWorkSchedule::query()->with('schedule')->where('employee_id', $employee->id)
            ->where('valid_from', '<=', $to->toDateString())
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $from->toDateString()))
            ->get()->filter(fn (EmployeeWorkSchedule $assignment) => ($assignment->schedule->rest_weekdays ?? []) !== []);
    }

    /**
     * @return array<string, true> days off (date => true)
     */
    private function holidaysBetween(Carbon $from, Carbon $to, ?Employee $employee = null): array
    {
        $unitId = $employee?->user?->organizational_unit_id;

        return app(HolidayCalendar::class)->between($from, $to, $unitId ? (int) $unitId : null, $employee !== null)
            ->filter(fn (Holiday $holiday) => $holiday->type->isDayOff())
            ->mapWithKeys(fn (Holiday $holiday) => [$holiday->date->toDateString() => true])
            ->all();
    }
}
