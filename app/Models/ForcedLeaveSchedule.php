<?php

namespace App\Models;

use Database\Factories\ForcedLeaveScheduleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's line in their office's annual forced leave schedule.
 * Written only by App\Support\HR\Leave\ForcedLeaveSchedules.
 */
class ForcedLeaveSchedule extends Model
{
    /** @use HasFactory<ForcedLeaveScheduleFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['year' => 'integer', 'dates' => 'array', 'approved_at' => 'datetime'];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
