<?php

namespace App\Models;

use App\Enums\HolidayType;
use App\Enums\UnitType;
use App\Support\HR\Leave\HolidayCalendar;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * HR-6: an official holiday. Entered by HR from the proclamations for each
 * year; regular and special non-working days are skipped when counting
 * leave days.
 *
 * A repeating holiday falls on the same month and day every year. It is
 * entered once and kept under the placeholder year REPEATING_YEAR (a leap
 * year, so February 29 fits); HolidayCalendar places it in each year.
 */
class Holiday extends Model
{
    public const REPEATING_YEAR = 2000;

    protected $fillable = ['date', 'name', 'type', 'repeats_annually', 'proclamation', 'offices'];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d', 'type' => HolidayType::class, 'repeats_annually' => 'boolean', 'offices' => 'array'];
    }

    protected static function booted(): void
    {
        static::saving(function (Holiday $holiday) {
            if ($holiday->repeats_annually && $holiday->date) {
                $holiday->date = self::repeatingDate($holiday->date->format('m-d'));
            }
        });

        $forget = fn () => app(HolidayCalendar::class)->forget();
        static::saved($forget);
        static::deleted($forget);
    }

    /**
     * The stored date of a repeating holiday on the given month and day.
     */
    public static function repeatingDate(string $monthDay): string
    {
        return self::REPEATING_YEAR.'-'.$monthDay;
    }

    public const REGIONAL = 'regional';

    /**
     * Whether the holiday applies in an office. A holiday with no offices
     * applies everywhere; the Regional Office covers every division and
     * unit in it, and a field office covers the offices under it.
     */
    public function appliesToUnit(?int $unitId): bool
    {
        $offices = array_map('strval', $this->offices ?? []);

        if ($offices === []) {
            return true;
        }

        return array_intersect($offices, self::scopeKeysFor($unitId)) !== [];
    }

    /**
     * The office keys a unit answers to: "regional" for the Regional Office
     * and its support units, otherwise its own id and its parent's.
     *
     * @return array<int, string>
     */
    public static function scopeKeysFor(?int $unitId): array
    {
        if ($unitId === null) {
            return [self::REGIONAL];
        }

        $unit = OrganizationalUnit::query()->find($unitId);

        if ($unit === null || in_array($unit->unit_type, [UnitType::RegionalSupportUnit, UnitType::Other], true)) {
            return [self::REGIONAL];
        }

        return array_values(array_filter([(string) $unit->id, $unit->parent_id ? (string) $unit->parent_id : null]));
    }

    /** @return Attribute<string, never> */
    protected function label(): Attribute
    {
        return Attribute::get(fn (): string => $this->repeats_annually
            ? "holiday {$this->name} (every {$this->date?->format('F j')})"
            : "holiday {$this->name} ({$this->date?->toDateString()})");
    }
}
