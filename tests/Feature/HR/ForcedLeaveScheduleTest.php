<?php

namespace Tests\Feature\HR;

use App\Enums\EmploymentStatus;
use App\Enums\UnitType;
use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\ForcedLeaveSchedule;
use App\Models\Holiday;
use App\Models\OrganizationalUnit;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Notifications\HrUpdate;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** CSC OM No. 59, s. 2026, V.A: heads of office schedule their people; Annex A approves. */
class ForcedLeaveScheduleTest extends TestCase
{
    use RefreshDatabase;

    private User $head;

    private User $director;

    private Employee $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-11 09:00:00');
        $this->seed(LeaveTypeSeeder::class);
        Holiday::query()->delete();

        $division = OrganizationalUnit::factory()->create(['unit_type' => UnitType::RegionalSupportUnit]);
        $this->head = User::factory()->create(['position' => 'Chief Personnel Specialist (Chief Human Resource Specialist)', 'organizational_unit_id' => $division->id]);
        $this->director = User::factory()->create(['position' => 'Director IV']);
        $this->staff = Employee::factory()->for(User::factory()->create(['organizational_unit_id' => $division->id]))->create(['employment_status' => EmploymentStatus::Permanent]);
    }

    public function test_the_head_enters_the_dates_and_the_approver_approves_them(): void
    {
        Notification::fake();
        $url = "/leave/schedule/{$this->staff->id}";
        $data = ['year' => 2027, 'dates' => ['2027-03-01', '2027-03-02'], 'coverage' => 'A colleague'];

        $this->actingAs($this->head)->post($url, $data)->assertSessionHasNoErrors()->assertRedirect();
        $schedule = ForcedLeaveSchedule::query()->sole();
        $this->actingAs($this->head)->get('/leave/schedule')->assertInertia(fn (Assert $page) => $page
            ->component('Portal/LeaveSchedule')
            ->where('rows.0.approving_authority', $this->director->name)
            ->where('rows.0.can_approve', false));

        // The head of the division is not the approver.
        $this->actingAs($this->head)->post("/leave/schedule/entries/{$schedule->id}/approve")->assertForbidden();
        $this->actingAs($this->director)->post("/leave/schedule/entries/{$schedule->id}/approve")->assertSessionHasNoErrors();
        $this->assertNotNull($schedule->fresh()->approved_at);
        Notification::assertSentTo($this->staff->user, HrUpdate::class);

        // Changing the dates needs approval again; clearing them removes the line.
        $this->actingAs($this->head)->post($url, [...$data, 'dates' => ['2027-03-03']])->assertSessionHasNoErrors();
        $this->assertNull($schedule->fresh()->approved_at);
        $this->actingAs($this->head)->post($url, ['year' => 2027, 'dates' => [], 'coverage' => ''])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('forced_leave_schedules', 0);
    }

    public function test_the_limit_counts_credits_so_four_compressed_days_fill_it(): void
    {
        $compressed = WorkSchedule::query()->where('name', 'like', 'Compressed%')->firstOrFail();
        EmployeeWorkSchedule::factory()->create(['employee_id' => $this->staff->id, 'work_schedule_id' => $compressed->id, 'valid_from' => '2027-01-01']);
        $url = "/leave/schedule/{$this->staff->id}";
        $four = ['2027-03-01', '2027-03-02', '2027-03-03', '2027-03-04'];

        $this->actingAs($this->head)->postJson("{$url}/preview", ['dates' => $four])->assertOk()->assertJson(['credits' => 5, 'limit' => 5]);
        $this->actingAs($this->head)->post($url, ['year' => 2027, 'dates' => [...$four, '2027-03-08'], 'coverage' => 'A colleague'])->assertSessionHasErrors('dates');
        $this->actingAs($this->head)->post($url, ['year' => 2027, 'dates' => $four, 'coverage' => 'A colleague'])->assertSessionHasNoErrors();
        $this->actingAs($this->staff->user)->postJson("{$url}/preview", ['dates' => $four])->assertForbidden();
    }

    public function test_the_head_of_another_office_neither_sees_nor_enters_them(): void
    {
        $other = OrganizationalUnit::factory()->create(['unit_type' => UnitType::RegionalSupportUnit]);
        $otherHead = User::factory()->create(['position' => 'Chief Personnel Specialist (Chief Human Resource Specialist)', 'organizational_unit_id' => $other->id]);
        Employee::factory()->for($otherHead)->create(['employment_status' => EmploymentStatus::Permanent]);

        $this->actingAs($otherHead)->get('/leave/schedule')->assertInertia(fn (Assert $page) => $page
            ->has('rows', 1)
            ->where('rows.0.name', $otherHead->name));
        $this->actingAs($otherHead)->post("/leave/schedule/{$this->staff->id}", ['year' => 2027, 'dates' => ['2027-03-01'], 'coverage' => 'A colleague'])->assertForbidden();
    }

    public function test_dates_must_be_working_days_of_the_year_and_others_are_kept_out(): void
    {
        $url = "/leave/schedule/{$this->staff->id}";

        // Five dates at most.
        $this->actingAs($this->head)->post($url, ['year' => 2027, 'dates' => ['2027-03-01', '2027-03-02', '2027-03-03', '2027-03-04', '2027-03-05', '2027-03-08'], 'coverage' => 'A colleague'])->assertSessionHasErrors('dates');

        // A Saturday, then another year.
        $this->actingAs($this->head)->post($url, ['year' => 2027, 'dates' => ['2027-03-06'], 'coverage' => 'A colleague'])->assertSessionHasErrors('dates');
        $this->actingAs($this->head)->post($url, ['year' => 2027, 'dates' => ['2028-03-01'], 'coverage' => 'A colleague'])->assertSessionHasErrors('dates');
        $this->actingAs($this->head)->post($url, ['year' => 2027, 'dates' => ['2027-03-01'], 'coverage' => ''])->assertSessionHasErrors('coverage');

        $this->actingAs($this->staff->user)->post($url, ['year' => 2027, 'dates' => ['2027-03-01'], 'coverage' => 'Me'])->assertForbidden();
        $this->actingAs($this->staff->user)->get('/leave/schedule')->assertForbidden();
        $this->assertDatabaseCount('forced_leave_schedules', 0);
    }
}
