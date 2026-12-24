<?php

namespace App\Http\Controllers\Api;

use App\Enums\UnitType;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\ApplicationAccess;
use App\Models\OrganizationalUnit;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;

/**
 * The employees TRAINS may add as staff, for its "Add Staff Account" form:
 * active accounts whose office (their unit, or the nearest ancestor that is a
 * regional unit, field office or satellite office) is a field or satellite
 * office, or one of the regional units in `tims.regional_units` — the ORD and
 * the Human Resource Division. Nobody else works in TRAINS.
 *
 * Each row carries the same name and office fields the sign-in hand-off sends
 * (LegacySso::redeemHub), so the account TRAINS creates from it is the account
 * that person's first sign-in would make, plus the TRAINS role IMIS already
 * grants them, if any. Called server-to-server (AuthenticateTims).
 */
class TimsController extends Controller
{
    /** @var Collection<int, OrganizationalUnit>|null */
    private ?Collection $units = null;

    public function employees(): JsonResponse
    {
        $application = Application::query()->where('short_name', config('tims.application'))->first();

        $grants = ApplicationAccess::query()
            ->where('application_id', $application?->id ?? 0)
            ->with('role:id,code')
            ->get()
            ->mapWithKeys(fn (ApplicationAccess $access) => [$access->user_id => $access->role?->code]);

        $regional = (array) config('tims.regional_units');

        $people = User::query()
            ->where('status', UserStatus::Active)
            ->orderBy('last_name')->orderBy('first_name')
            ->get()
            ->map(fn (User $user) => [$user, $this->officeOf($user->organizational_unit_id)]);

        $employees = $people
            ->filter(fn (array $pair) => $pair[1] !== null && (
                in_array($pair[1]->unit_type, [UnitType::FieldOffice, UnitType::SatelliteOffice], true)
                || ($pair[1]->unit_type === UnitType::RegionalSupportUnit && in_array($pair[1]->code, $regional, true))
            ))
            ->map(fn (array $pair) => $this->row($pair[0], $pair[1], $grants->get($pair[0]->id)));

        return response()->json([
            'data' => $employees->values(),
            // Everyone holding a TRAINS role, whatever their office: what TRAINS keeps its accounts in step with.
            // Null, never empty, when TRAINS is not in the directory, so a renamed entry cannot read as "nobody".
            'accounts' => $application === null ? null : $people
                ->filter(fn (array $pair) => $grants->get($pair[0]->id) !== null)
                ->map(fn (array $pair) => $this->row($pair[0], $pair[1], $grants->get($pair[0]->id)))
                ->values(),
        ]);
    }

    /** @return array<string, int|string|null> */
    private function row(User $user, ?OrganizationalUnit $office, ?string $role): array
    {
        return [
            'id' => $user->id,
            'fname' => (string) ($user->legacyFirstName() ?? $user->name),
            'mname' => (string) $user->middle_name,
            'lname' => (string) $user->last_name,
            'email' => (string) $user->email,
            'position' => (string) $user->position,
            'office_name' => $office?->name,
            'office_code' => $office?->code,
            'office_type' => $office?->unit_type->value,
            'role_code' => $role,
        ];
    }

    private function officeOf(?int $unitId): ?OrganizationalUnit
    {
        $this->units ??= OrganizationalUnit::query()->get(['id', 'parent_id', 'code', 'name', 'unit_type'])->keyBy('id');

        return OrganizationalUnit::officeIn($this->units, $unitId);
    }
}
