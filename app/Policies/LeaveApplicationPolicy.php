<?php

namespace App\Policies;

use App\Enums\LeaveApplicationStatus;
use App\Enums\PermissionName;
use App\Models\ApprovalDelegation;
use App\Models\LeaveApplication;
use App\Models\LeaveDesignation;
use App\Models\User;

/**
 * HR-6b: who can see a leave application (and its form and attachment) —
 * the employee; anyone on its approval chain (named, or who acted); while
 * it's under review, HR certifiers, the Head and an officer-in-charge on
 * duty; and HR with `leave.view` or `leave.manage`. Acting on it is
 * LeaveApplications::authority().
 */
class LeaveApplicationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission([PermissionName::LeaveView->value, PermissionName::LeaveManage->value]);
    }

    public function view(User $user, LeaveApplication $application): bool
    {
        if ($this->owns($user, $application) || $this->viewAny($user)) {
            return true;
        }

        if ($application->steps()->where(fn ($query) => $query->where('assigned_to', $user->id)->orWhere('acted_by', $user->id))->exists()) {
            return true;
        }

        $delegatedFrom = ApprovalDelegation::query()->activeOn()->where('delegate_id', $user->id)->pluck('delegator_id');

        if ($delegatedFrom->isNotEmpty() && $application->steps()->whereIn('assigned_to', $delegatedFrom)->exists()) {
            return true;
        }

        return $application->status->isOpen() && (
            $user->hasAnyPermission([PermissionName::LeaveCertify->value, PermissionName::LeaveApprove->value])
            || LeaveDesignation::query()->activeOn()->where('designee_id', $user->id)->exists()
        );
    }

    /** Cancelling, or correcting and resubmitting a returned one. */
    public function update(User $user, LeaveApplication $application): bool
    {
        return $this->owns($user, $application) && $application->status->isOpen();
    }

    /** Asking HRD to cancel an approved leave that still has days to come. */
    public function requestCancellation(User $user, LeaveApplication $application): bool
    {
        return $this->owns($user, $application)
            && $application->status === LeaveApplicationStatus::Approved
            && $application->date_to->gte(today())
            && $application->pendingCancellation() === null;
    }

    /**
     * Recording a recall: HRD. The Annex A official orders it in writing (CSC
     * OM No. 59, s. 2026). The status check is in the service layer so that
     * proper validation errors are returned.
     */
    public function recall(User $user, LeaveApplication $application): bool
    {
        return $user->hasPermission(PermissionName::LeaveManage->value);
    }

    private function owns(User $user, LeaveApplication $application): bool
    {
        return $application->employee()->value('user_id') === $user->id;
    }
}
