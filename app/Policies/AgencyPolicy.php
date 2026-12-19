<?php

namespace App\Policies;

use App\Enums\PermissionName;
use App\Models\User;

/**
 * Agency Directory: heads' and HRMOs' names and contact details are
 * personal data (RA 10173), so viewing and keeping them are permissions.
 */
class AgencyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission([PermissionName::AgencyDirectoryView->value, PermissionName::AgencyDirectoryManage->value]);
    }

    /**
     * The field or satellite office the person is assigned to, if any: they
     * keep that office's agencies without needing a role.
     */
    public function ownOfficeId(User $user): ?int
    {
        return $user->organizationalUnit?->unit_type?->isOffice() ? $user->organizational_unit_id : null;
    }

    /**
     * Whether the person may keep an agency in this office: `manage` any
     * office's, a field office's staff exactly their own.
     */
    public function saveIn(User $user, ?int $officeId): bool
    {
        return $this->manage($user) || ($officeId !== null && $this->ownOfficeId($user) === $officeId);
    }

    public function manage(User $user): bool
    {
        return $user->hasPermission(PermissionName::AgencyDirectoryManage->value);
    }
}
