<?php

namespace Tests\Feature;

use App\Enums\EmploymentStatus;
use App\Enums\PositionLevel;
use App\Enums\UnitType;
use App\Enums\UserStatus;
use App\Models\Employee;
use App\Models\OrganizationalUnit;
use App\Models\PlantillaItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** TRAINS's read of one employee's details, to fill in their participant profile. */
class TimsProfileApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tims.api_token' => 'secret-token']);
    }

    public function test_it_needs_the_token_and_an_active_account(): void
    {
        $inactive = User::factory()->create(['status' => UserStatus::Inactive]);

        $this->getJson("/api/v1/tims/employees/{$inactive->id}/profile")->assertUnauthorized();
        $this->withToken('secret-token')->getJson("/api/v1/tims/employees/{$inactive->id}/profile")->assertNotFound();
    }

    public function test_it_sends_the_current_post_and_only_what_the_form_asks_for(): void
    {
        $unit = OrganizationalUnit::factory()->create(['code' => 'LFO-I', 'unit_type' => UnitType::FieldOffice]);
        $user = User::factory()->create([
            'first_name' => 'Ana', 'last_name' => 'Abad', 'name_extension' => null, 'birthday' => '1990-02-03',
            'sex' => 'female', 'organizational_unit_id' => $unit->id,
        ]);
        $employee = Employee::factory()->for($user)->create(['employment_status' => EmploymentStatus::Permanent]);
        $employee->pdsProfile()->forceCreate(['employee_id' => $employee->id, 'civil_status' => 'married', 'mobile_no' => '09171234567', 'tin_no' => '123-456']);

        foreach ([[11, '2020-01-01', '2023-01-01'], [18, '2023-01-02', null]] as $i => [$grade, $from, $to]) {
            $item = PlantillaItem::query()->create(['item_number' => "ITEM-{$i}", 'position_title' => 'HR Specialist', 'salary_grade' => $grade, 'level' => PositionLevel::Second]);
            $employee->plantillaAppointments()->forceCreate(['employee_id' => $employee->id, 'plantilla_item_id' => $item->id, 'date_from' => $from, 'date_to' => $to]);
        }

        $data = $this->withToken('secret-token')->getJson("/api/v1/tims/employees/{$user->id}/profile")->assertOk()->json('data');

        $this->assertSame(['Ana', 'Abad', '1990-02-03', 'Female', 'married', '09171234567'], [
            $data['first_name'], $data['last_name'], $data['birthday'], $data['sex'], $data['civil_status'], $data['mobile_no'],
        ]);
        $this->assertSame(['permanent', 18, 'second', 'LFO-I', 'field_office'], [
            $data['employment_status'], $data['salary_grade'], $data['position_level'], $data['office_code'], $data['office_type'],
        ]);
        $this->assertNull($data['is_pwd'], 'Never recorded is not the same as "no".');
        $this->assertStringNotContainsString('123-456', json_encode($data));
    }

    public function test_an_account_with_no_hr_record_still_answers(): void
    {
        $user = User::factory()->create();

        $this->withToken('secret-token')->getJson("/api/v1/tims/employees/{$user->id}/profile")
            ->assertOk()->assertJsonPath('data.salary_grade', null)->assertJsonPath('data.civil_status', null);
    }
}
