<?php

namespace App\Support\SystemAccess;

use App\Enums\Status;
use App\Enums\UnitType;
use App\Models\Application;
use App\Models\OrganizationalUnit;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Keeps a person's TRAINS role in step with their office when they move:
 * Field Office in a field or satellite office, Administrator in HRD,
 * Management in the ORD, none anywhere else (config/tims.php).
 *
 * Only a move changes it, so a role an admin set by hand stands until the
 * person's next move. Someone without a TRAINS role is never given one, and
 * a Super Administrator is left alone.
 */
class TrainsRoleFollowsOffice
{
    public function __construct(private readonly SystemAccessManager $access) {}

    public function moved(User $user, ?int $fromUnitId): void
    {
        $units = OrganizationalUnit::query()->get(['id', 'parent_id', 'code', 'name', 'unit_type'])->keyBy('id');
        $office = OrganizationalUnit::officeIn($units, $user->organizational_unit_id);

        // No office is not a move to one, and a section inside the same office is no move.
        if ($office === null || $office->id === OrganizationalUnit::officeIn($units, $fromUnitId)?->id) {
            return;
        }

        $application = Application::query()->with('roles')->where('short_name', config('tims.application'))->first();
        $grant = $application?->accessGrants()->with(['role', 'application', 'user'])->where('user_id', $user->id)->first();

        if ($grant === null || ($grant->role?->code === 'superadmin' && ! $grant->via_designation)) {
            return;
        }

        $code = in_array($office->unit_type, [UnitType::FieldOffice, UnitType::SatelliteOffice], true)
            ? config('tims.field_office_role')
            : ($office->unit_type === UnitType::RegionalSupportUnit ? config("tims.regional_unit_roles.{$office->code}") : null);
        $role = $code === null ? null : $application->roles->where('status', Status::Active)->firstWhere('code', $code);

        if ($code !== null && $role === null) {
            Log::warning('TRAINS has no active role for an office someone moved to; their role was left as it was.', ['role' => $code, 'user_id' => $user->id]);

            return;
        }

        // OfficeAdminAccess takes a designation's grant back after a move; only what it goes back to changes.
        if ($grant->via_designation) {
            if ($grant->designation_previous_role_id !== null) {
                $grant->forceFill(['designation_previous_role_id' => $role?->id])->save();
            }

            return;
        }

        $metadata = ['via' => "Moved to {$office->name}"];

        $role === null ? $this->access->revoke($grant, $metadata) : $this->access->change($grant, $role, $metadata);
    }
}
