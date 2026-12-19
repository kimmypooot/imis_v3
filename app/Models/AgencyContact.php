<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['agency_id', 'role', 'name', 'position_title', 'contact_nos', 'emails', 'is_current'])]
class AgencyContact extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_current' => 'boolean'];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }
}
