<?php

namespace App\Http\Controllers\Api;

use App\Enums\EmploymentStatus;
use App\Enums\Sex;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\OrganizationalUnit;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * One employee's own details, for TRAINS to fill in their participant profile
 * so they don't retype what IMIS already holds. TRAINS asks only when that
 * person opens the form, and they check it before saving. Only what the form
 * asks for is sent (RA 10173): no ID numbers, no pay, no house address.
 *
 * Anything HR has not recorded is null. `is_pwd` is null rather than false,
 * because the column's default cannot tell "no" from "never asked".
 */
class TimsProfileController extends Controller
{
    public function __invoke(int $user): JsonResponse
    {
        $user = User::query()->where('status', UserStatus::Active)->with('employee.pdsProfile')->findOrFail($user);

        $employee = $user->employee;
        $pds = $employee?->pdsProfile;
        $status = $employee?->employment_status;
        $item = $employee?->plantillaAppointments()
            ->where(fn ($query) => $query->whereNull('date_to')->orWhereDate('date_to', '>=', today()))
            ->with('item')->latest('id')->first()?->item;
        $office = OrganizationalUnit::officeIn(
            OrganizationalUnit::query()->get(['id', 'parent_id', 'code', 'name', 'unit_type'])->keyBy('id'),
            $user->organizational_unit_id,
        );

        return response()->json(['data' => [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'middle_name' => $user->middle_name,
            'last_name' => $user->last_name,
            'name_extension' => $user->name_extension,
            'birthday' => $user->birthday?->format('Y-m-d'),
            'sex' => Sex::labelFor($user->sex instanceof Sex ? $user->sex->value : $user->sex),
            'is_pwd' => $employee?->is_pwd ? true : null,
            'civil_status' => $pds?->civil_status,
            'mobile_no' => $pds?->mobile_no,
            'city' => $pds?->residential_city,
            'province' => $pds?->residential_province,
            'position' => $user->position,
            'employment_status' => $status instanceof EmploymentStatus ? $status->value : $status,
            'salary_grade' => $item?->salary_grade,
            'position_level' => $item?->level?->value,
            'heads_office' => $user->office_designation !== null,
            'office_code' => $office?->code,
            'office_type' => $office?->unit_type->value,
        ]]);
    }
}
