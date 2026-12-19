<?php

namespace App\Support\HR\Dtr;

use App\Models\Holiday;
use App\Models\WorkArrangementWeek;
use App\Models\WorkSchedule;
use App\Support\HR\Leave\HolidayCalendar;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * DTR: which work arrangement a week follows (CSC OM No. 26, s. 2026, II).
 *
 * A week is `cww` (10-hour days Monday to Thursday) unless its Friday is a
 * holiday or work suspension, when it is `regular` (8-hour days Monday to
 * Thursday). The holidays decide it, and HRD can set any week by hand, for
 * a suspension or a calendar from the Central Office. An employee on a
 * compressed schedule follows that schedule's fallback in a regular week.
 */
class WorkArrangementCalendar
{
    /**
     * The weeks touching a period, keyed by their Monday.
     *
     * @return Collection<string, array{week_start: string, arrangement: string, source: string, reason: ?string}>
     */
    public function weeks(Carbon $from, Carbon $to): Collection
    {
        $first = $from->copy()->startOfWeek();
        $last = $to->copy()->startOfWeek();

        $fridays = app(HolidayCalendar::class)->everywhere($first, $last->copy()->addDays(4))
            ->filter(fn (Holiday $holiday) => $holiday->type->isDayOff() && $holiday->date->isFriday())
            ->keyBy(fn (Holiday $holiday) => $holiday->date->toDateString());
        $set = WorkArrangementWeek::query()->whereBetween('week_start', [$first->toDateString(), $last->toDateString()])->get()
            ->keyBy(fn (WorkArrangementWeek $week) => $week->week_start->toDateString());

        return collect(CarbonPeriod::create($first, '1 week', $last))->mapWithKeys(function (Carbon $monday) use ($fridays, $set) {
            $key = $monday->toDateString();

            if ($week = $set->get($key)) {
                return [$key => ['week_start' => $key, 'arrangement' => $week->arrangement, 'source' => 'set', 'reason' => $week->reason]];
            }

            $friday = $fridays->get($monday->copy()->addDays(4)->toDateString());

            return [$key => [
                'week_start' => $key,
                'arrangement' => $friday ? WorkArrangementWeek::REGULAR : WorkArrangementWeek::CWW,
                'source' => 'holidays',
                'reason' => $friday ? "{$friday->name} falls on a Friday" : null,
            ]];
        });
    }

    public function arrangementOn(Carbon $day): string
    {
        return $this->weeks($day, $day)->first()['arrangement'];
    }

    /**
     * The schedule an employee follows on a day of the given arrangement:
     * their own, or its fallback in a regular week. The fallback keeps the
     * assigned schedule's name and rest weekdays, so a Friday stays a non-working day
     * and still reads "CWW".
     */
    public function scheduleFor(?WorkSchedule $assigned, string $arrangement): ?WorkSchedule
    {
        if ($assigned === null || $arrangement !== WorkArrangementWeek::REGULAR || $assigned->fallback === null) {
            return $assigned;
        }

        return $assigned->fallback->replicate()->forceFill(['id' => $assigned->fallback->id, 'name' => $assigned->name, 'rest_weekdays' => $assigned->rest_weekdays]);
    }

    /**
     * A year as the Central Office annex lays it out: each week from Monday
     * to Friday, with its arrangement, hours and the holidays on its days.
     *
     * @return array<int, array{week_start: string, label: string, month: int, year: int, arrangement: string, source: string, reason: ?string, days: array<int, array{date: string, weekday: string, kind: string, hours: ?int, holiday: ?string}>}>
     */
    public function year(int $year): array
    {
        $from = Carbon::create($year, 1, 1)->startOfDay();
        $to = Carbon::create($year, 12, 31)->startOfDay();
        $weeks = $this->weeks($from, $to);
        $holidays = app(HolidayCalendar::class)->everywhere($from->copy()->startOfWeek(), $to->copy()->endOfWeek())
            ->filter(fn (Holiday $holiday) => $holiday->type->isDayOff())
            ->keyBy(fn (Holiday $holiday) => $holiday->date->toDateString());

        return $weeks->map(function (array $week) use ($holidays) {
            $monday = Carbon::parse($week['week_start']);
            $cww = $week['arrangement'] === WorkArrangementWeek::CWW;
            $friday = $monday->copy()->addDays(4);

            $days = collect(range(0, 4))->map(function (int $offset) use ($monday, $holidays, $cww) {
                $date = $monday->copy()->addDays($offset);
                $holiday = $holidays->get($date->toDateString())?->name;

                return [
                    'date' => $date->toDateString(),
                    'weekday' => $date->format('D'),
                    'kind' => $holiday ? 'holiday' : ($offset === 4 && $cww ? 'non_working' : ($cww ? 'cww' : 'regular')),
                    'hours' => $holiday || ($offset === 4 && $cww) ? null : ($cww ? 10 : 8),
                    'holiday' => $holiday,
                ];
            })->all();

            return $week + [
                'label' => $monday->month === $friday->month
                    ? $monday->format('M j').'–'.$friday->format('j')
                    : $monday->format('M j').' – '.$friday->format('M j'),
                // Listed under the month and year of its Thursday, so a week across a year end sits where the annex puts it.
                'month' => $monday->copy()->addDays(3)->month,
                'year' => $monday->copy()->addDays(3)->year,
                'days' => $days,
            ];
        })->values()->all();
    }
}
