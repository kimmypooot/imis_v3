<?php

namespace App\Models;

use App\Enums\AgencySector;
use App\Enums\Status;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A government agency in Region VIII, listed under the CSC field office
 * that serves it, with its head and HRMO contacts.
 */
#[Fillable(['organizational_unit_id', 'sector', 'name', 'contact_no', 'status'])]
class Agency extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sector' => AgencySector::class,
            'status' => Status::class,
        ];
    }

    public function organizationalUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(AgencyContact::class)->orderBy('id');
    }
}
