<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * DTR: an Official Business Authorization Slip (`obas`) or a DTR
 * Adjustment/Pass Slip (`pass_slip`). Official business time (an OBAS, or a
 * pass slip for official business) is time rendered in the DTR.
 */
class DtrSlip extends Model
{
    use HasFactory;

    public const OBAS = 'obas';

    public const PASS_SLIP = 'pass_slip';

    public const FILED = 'filed';

    public const CANCELLED = 'cancelled';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'date_from' => 'date:Y-m-d',
            'date_to' => 'date:Y-m-d',
            'is_official' => 'boolean',
            'approver' => 'array',
            'verified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<User, $this> */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function isObas(): bool
    {
        return $this->type === self::OBAS;
    }

    /** Whether the time is official business, which the DTR credits. */
    public function countsAsRendered(): bool
    {
        return $this->status === self::FILED && ($this->isObas() || $this->is_official);
    }

    /** Whether the Security Guard's time out and in are recorded (a pass slip's actual time). */
    public function hasGuardTimes(): bool
    {
        return $this->actual_time_out !== null && $this->actual_time_in !== null;
    }

    public function typeLabel(): string
    {
        return $this->isObas() ? 'Official Business Authorization Slip' : 'DTR Adjustment/Pass Slip';
    }

    /** "10:00AM to 01:00PM", as the printed form words it. */
    public function timeLabel(): string
    {
        return Carbon::parse($this->time_from)->format('h:iA').' to '.Carbon::parse($this->time_to)->format('h:iA');
    }

    /**
     * Slips touching a period.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOverlapping(Builder $query, Carbon $from, Carbon $to): void
    {
        $query->where('date_from', '<=', $to->toDateString())->where('date_to', '>=', $from->toDateString());
    }
}
