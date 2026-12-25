<?php

namespace App\Policies;

use App\Enums\LeaveApplicationStatus;
use App\Enums\PermissionName;
use App\Models\ApprovalDelegation;
use App\Models\LeaveApplication;
use App\Models\LeaveDesignation;
use App\Models\User;
use App\Support\HR\Leave\Supervisors;
use App\Support\HR\OfficeHeads;

/**
 * HR-6b: who can see a leave application (and its form and attachment) —
 * the employee; anyone on its approval chain (named, or who acted); while
 * it's under review, HR certifiers, the Head and an officer-in-charge on
 * duty; and HR with `leave.view` or `leave.manage`. Acting on it is
 * LeaveApplications::authority().
 */
class LeaveApplicationPolicy
{
    public function __construct(
        private readonly OfficeHeads $officeHeads,
        private readonly Supervisors $supervisors
    ) {}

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
     * Recalling an approved leave: the Head of Agency (Director IV) or their
     * officer-in-charge, and HR with `leave.manage`.
     *
     * The status check (only approved leaves can be recalled) is done in the
     * service layer so that proper validation errors are returned.
     */
    public function recall(User $user, LeaveApplication $application): bool
    {
        // HR with leave.manage permission
        if ($user->hasPermission(PermissionName::LeaveManage->value)) {
            return true;
        }

        // Head of Agency (Director IV) or their OIC
        if ($this->isHeadOfAgencyOrOic($user)) {
            return true;
        }

        return false;
    }

    private function isHeadOfAgencyOrOic(User $user): bool
    {
        // Director IV (Head of Agency)
        if ($this->supervisors->headOfAgency()?->id === $user->id) {
            return true;
        }

        // Officer-in-charge acting for the Head of Agency
        return LeaveDesignation::query()->activeOn()->where('designee_id', $user->id)->exists();
    }

    private function owns(User $user, LeaveApplication $application): bool
    {
        return $application->employee()->value('user_id') === $user->id;
    }
}
