<?php

namespace Tests\Feature;

use App\Enums\AssignmentKind;
use App\Enums\HeadCapacity;
use App\Enums\UnitType;
use App\Models\Application;
use App\Models\ApplicationAccess;
use App\Models\ApplicationRole;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\OrganizationalUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * URRS's Collecting Officers page: reading who holds a URRS role, and changing
 * a role or an office from URRS.
 */
class UrrsCollectingOfficersApiTest extends TestCase
{
    use RefreshDatabase;

    private ApplicationRole $admin;

    private ApplicationRole $officer;

    private User $boss;

    protected function setUp(): void
    {
        parent::setUp();

        config(['urrs.api_token' => 'secret-token']);
        $urrs = Application::where('short_name', 'URRS')->firstOrFail();
        $this->admin = ApplicationRole::where('application_id', $urrs->id)->where('code', 'administrator')->firstOrFail();
        $this->officer = ApplicationRole::where('application_id', $urrs->id)->where('code', 'collecting-officer')->firstOrFail();
        $this->boss = ApplicationAccess::factory()->forRole($this->admin)->create()->user;
    }

    public function test_it_needs_the_shared_token(): void
    {
        $this->getJson('/api/v1/urrs/users')->assertUnauthorized();
        $this->withToken('wrong')->getJson('/api/v1/urrs/users')->assertUnauthorized();
    }

    public function test_it_lists_role_holders_with_their_office_and_the_offices(): void
    {
        $office = OrganizationalUnit::factory()->create(['code' => 'SFO', 'unit_type' => UnitType::FieldOffice]);
        $section = OrganizationalUnit::factory()->create(['parent_id' => $office->id, 'unit_type' => UnitType::Other]);
        $ana = ApplicationAccess::factory()->forRole($this->officer)->create()->user;
        $ana->forceFill(['organizational_unit_id' => $section->id])->save();
        User::factory()->create();

        $json = $this->withToken('secret-token')->getJson('/api/v1/urrs/users')->assertOk()->json();

        $row = collect($json['data'])->firstWhere('id', $ana->id);
        $this->assertSame('collecting-officer', $row['role_code']);
        $this->assertSame('SFO', $row['office_code']);
        $this->assertCount(2, $json['data']);
        $this->assertContains('SFO', array_column($json['offices'], 'code'));
        $this->assertNotContains($section->code, array_column($json['offices'], 'code'));
    }

    public function test_it_lists_only_the_staff_of_one_office(): void
    {
        $sfo = OrganizationalUnit::factory()->create(['code' => 'SFO', 'unit_type' => UnitType::FieldOffice]);
        $lfo = OrganizationalUnit::factory()->create(['code' => 'LFO', 'unit_type' => UnitType::FieldOffice]);
        $ana = User::factory()->create(['organizational_unit_id' => $sfo->id]);
        User::factory()->create(['organizational_unit_id' => $lfo->id]);

        $rows = $this->withToken('secret-token')->getJson('/api/v1/urrs/staff?office_code=SFO')->assertOk()->json('data');

        $this->assertSame([$ana->id], array_column($rows, 'id'));
        $this->assertFalse($rows[0]['is_head']);
    }

    public function test_an_officer_in_charge_from_another_office_is_listed_as_the_head(): void
    {
        $esfo = OrganizationalUnit::factory()->create(['code' => 'ESFO', 'unit_type' => UnitType::FieldOffice]);
        $sfo = OrganizationalUnit::factory()->create(['code' => 'SFO', 'unit_type' => UnitType::FieldOffice]);
        $director = User::factory()->create(['organizational_unit_id' => $sfo->id, 'position' => 'Director II']);
        $employee = Employee::factory()->create(['user_id' => $director->id]);
        $designation = new EmployeeAssignment(['kind' => AssignmentKind::Designation, 'as_head' => true, 'head_capacity' => HeadCapacity::OfficerInCharge, 'to_unit_id' => $esfo->id, 'effective_date' => now()->subMonth()]);
        $designation->employee_id = $employee->id;
        $designation->save();

        $rows = $this->withToken('secret-token')->getJson('/api/v1/urrs/staff?office_code=ESFO')->assertOk()->json('data');

        $this->assertSame([$director->id], array_column($rows, 'id'));
        $this->assertTrue($rows[0]['is_head']);
        $this->assertArrayNotHasKey('head_capacity', $rows[0]);
    }

    public function test_an_administrator_gives_and_takes_away_a_role(): void
    {
        $person = User::factory()->create();

        $this->change($person, ['role_code' => 'collecting-officer'])->assertOk()->assertJsonPath('data.role_code', 'collecting-officer');
        $this->assertSame($this->officer->id, ApplicationAccess::where('user_id', $person->id)->value('application_role_id'));

        $this->change($person, ['role_code' => null])->assertOk();
        $this->assertDatabaseMissing('application_access', ['user_id' => $person->id]);
    }

    public function test_only_a_urrs_administrator_may_change_roles_and_not_their_own(): void
    {
        $person = User::factory()->create();
        $officer = ApplicationAccess::factory()->forRole($this->officer)->create()->user;

        $this->withToken('secret-token')->putJson("/api/v1/urrs/users/{$person->id}/role", ['acting_user_id' => $officer->id, 'role_code' => 'administrator'])->assertForbidden();
        $this->change($this->boss, ['role_code' => null], $this->boss)->assertUnprocessable();
        $this->change($person, ['role_code' => 'nonsense'])->assertUnprocessable();
        $this->assertDatabaseMissing('application_access', ['user_id' => $person->id]);
    }

    public function test_a_urrs_administrator_moves_an_officer_without_hr_permissions(): void
    {
        $from = OrganizationalUnit::factory()->create(['code' => 'SFO', 'unit_type' => UnitType::FieldOffice]);
        $to = OrganizationalUnit::factory()->create(['code' => 'BFO', 'unit_type' => UnitType::FieldOffice]);
        $officer = ApplicationAccess::factory()->forRole($this->officer)->create()->user;
        $officer->forceFill(['organizational_unit_id' => $from->id])->save();
        Employee::factory()->for($officer)->create();
        $body = ['acting_user_id' => $this->boss->id, 'to_unit_id' => $to->id, 'effective_date' => now()->toDateString(), 'order_number' => 'RO-12'];

        $this->withToken('secret-token')->postJson("/api/v1/urrs/users/{$officer->id}/reassign", $body)
            ->assertOk()->assertJsonPath('data.office_code', 'BFO')->assertJsonPath('moved', true);
        $this->assertSame($to->id, $officer->fresh()->organizational_unit_id);
    }

    /** @param array<string, mixed> $body */
    private function change(User $target, array $body, ?User $actor = null): TestResponse
    {
        return $this->withToken('secret-token')->putJson("/api/v1/urrs/users/{$target->id}/role", $body + ['acting_user_id' => ($actor ?? $this->boss)->id]);
    }
}
