<?php

namespace Tests\Feature;

use App\Enums\AuditEvent;
use App\Enums\UnitType;
use App\Models\Application;
use App\Models\ApplicationAccess;
use App\Models\ApplicationRole;
use App\Models\AuditLog;
use App\Models\OrganizationalUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A person's TRAINS role moves with their office, and only when they move. */
class TrainsRoleFollowsOfficeTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, OrganizationalUnit> */
    private array $offices;

    /** @var array<string, ApplicationRole> */
    private array $roles;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tims.application' => 'TRAINS']);

        foreach (['LFO-I' => UnitType::FieldOffice, 'LFO-II' => UnitType::FieldOffice, 'WLSO' => UnitType::SatelliteOffice, 'HRD' => UnitType::RegionalSupportUnit, 'ORD' => UnitType::RegionalSupportUnit, 'ESD' => UnitType::RegionalSupportUnit] as $code => $type) {
            $this->offices[$code] = OrganizationalUnit::factory()->create(['code' => $code, 'unit_type' => $type]);
        }

        $trains = Application::factory()->create(['short_name' => 'TRAINS']);

        foreach (['admin', 'field-office', 'management', 'superadmin'] as $code) {
            $this->roles[$code] = ApplicationRole::factory()->for($trains)->create(['code' => $code]);
        }
    }

    private function person(string $office, ?string $role): User
    {
        $user = User::factory()->create(['organizational_unit_id' => $this->offices[$office]->id]);

        if ($role !== null) {
            ApplicationAccess::factory()->forRole($this->roles[$role])->create(['user_id' => $user->id]);
        }

        return $user;
    }

    private function roleAfterMove(User $user, OrganizationalUnit $to): ?string
    {
        $user->forceFill(['organizational_unit_id' => $to->id])->save();

        return ApplicationAccess::query()->where('user_id', $user->id)->with('role')->first()?->role->code;
    }

    public function test_the_role_becomes_the_new_offices(): void
    {
        $this->assertSame('admin', $this->roleAfterMove($this->person('LFO-I', 'field-office'), $this->offices['HRD']));
        $this->assertSame('management', $this->roleAfterMove($this->person('HRD', 'admin'), $this->offices['ORD']));
        $this->assertSame('field-office', $this->roleAfterMove($this->person('HRD', 'admin'), $this->offices['WLSO']));
        // A role set by hand stands only until the move.
        $this->assertSame('field-office', $this->roleAfterMove($this->person('LFO-II', 'admin'), $this->offices['LFO-I']));

        $this->assertSame(4, AuditLog::query()->where('event', AuditEvent::ApplicationAccessChanged)->count());
    }

    public function test_moving_to_any_other_division_ends_access(): void
    {
        $this->assertNull($this->roleAfterMove($this->person('HRD', 'admin'), $this->offices['ESD']));
        $this->assertSame(1, AuditLog::query()->where('event', AuditEvent::ApplicationAccessRevoked)->count());
    }

    public function test_superadmins_and_people_without_a_role_are_left_alone(): void
    {
        $this->assertSame('superadmin', $this->roleAfterMove($this->person('HRD', 'superadmin'), $this->offices['ESD']));
        $this->assertNull($this->roleAfterMove($this->person('ESD', null), $this->offices['HRD']));
    }

    public function test_only_a_change_of_office_counts(): void
    {
        $user = $this->person('LFO-II', 'admin');
        $user->update(['position' => 'Director']);
        $section = OrganizationalUnit::factory()->create(['parent_id' => $this->offices['LFO-II']->id, 'unit_type' => UnitType::Other]);

        $this->assertSame('admin', $this->roleAfterMove($user, $section));
    }

    public function test_a_designations_grant_goes_back_to_the_new_offices_role(): void
    {
        $user = $this->person('HRD', 'superadmin');
        ApplicationAccess::query()->where('user_id', $user->id)->first()
            ->forceFill(['via_designation' => true, 'designation_previous_role_id' => $this->roles['admin']->id])->save();

        $this->assertSame('superadmin', $this->roleAfterMove($user, $this->offices['LFO-I']));
        $this->assertSame($this->roles['field-office']->id, ApplicationAccess::query()->where('user_id', $user->id)->value('designation_previous_role_id'));
    }
}
