<?php

namespace Tests\Feature\HR;

use App\Enums\EmploymentStatus;
use App\Enums\LeaveApplicationStatus;
use App\Enums\UnitType;
use App\Models\Employee;
use App\Models\EmployeeWorkSchedule;
use App\Models\Holiday;
use App\Models\LeaveApplication;
use App\Models\LeaveType;
use App\Models\OrganizationalUnit;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Notifications\LeaveApplicationUpdate;
use App\Support\HR\Dtr\DailyTimeRecord;
use App\Support\HR\Leave\LeaveApplications;
use App\Support\HR\Leave\LeaveCredits;
use App\Support\Portal\NeedsAttention;
use App\Support\Settings\Settings;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Leave on paper (the default): the employee files and prints CS Form No. 6
 * with the signatories and credits, the officials sign by hand (COA requires
 * wet signatures), and HRD records the decision. Credits are held from the
 * filing and charged only when HRD records an approval.
 */
class LeavePaperProcessTest extends TestCase
{
    use RefreshDatabase;

    private Employee $employee;

    private User $supervisor;

    private User $hrd;

    private User $head;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-06-01 09:00:00');
        $this->seed(LeaveTypeSeeder::class);
        Holiday::query()->delete();

        $this->supervisor = User::factory()->create(['position' => 'Chief Personnel Specialist']);
        $this->hrd = $this->userWith(['leave.manage', 'leave.view']);
        $this->head = $this->userWith(['leave.approve']);
        $this->head->forceFill(['position' => 'Director IV'])->save();
        $this->employee = Employee::factory()->for(User::factory()->create(['sex' => 'female']))->create([
            'employment_status' => EmploymentStatus::Permanent,
            'original_appointment_date' => '2020-01-02',
            'immediate_supervisor_id' => $this->supervisor->id,
        ]);
        $this->credit('VL', 6);
    }

    public function test_filing_generates_the_form_without_any_approval_steps(): void
    {
        Notification::fake();
        // Someone else who can approve in IMIS is not the authorized official: that is always the Head of Agency.
        $this->userWith(['leave.approve']);

        $this->actingAs($this->employee->user)->post('/my/leave/applications', $this->vacation())->assertRedirect()->assertSessionHasNoErrors();

        $application = LeaveApplication::query()->sole();
        $this->assertSame(LeaveApplicationStatus::ForReview, $application->status);
        $this->assertSame(0, $application->steps()->count());
        $this->assertSame($this->supervisor->name, $application->signatories['recommender']['name']);
        $this->assertSame($this->head->name, $application->signatories['approver']['name']);
        $this->assertSame('Director IV', $application->signatories['approver']['position']);
        $this->assertEqualsWithDelta(6.0, $application->certified_credits['VL'], 0.0001);
        Notification::assertNothingSent();
    }

    public function test_the_printed_form_names_the_signatories_and_leaves_the_signatures_to_be_signed_by_hand(): void
    {
        $this->actingAs($this->employee->user)->post('/my/leave/applications', $this->vacation())->assertRedirect();
        $application = LeaveApplication::query()->sole();

        $this->actingAs($this->employee->user)->get("/leave/applications/{$application->id}/form")
            ->assertInertia(fn (Assert $page) => $page
                ->component('HR/LeaveFormPrint')
                ->where('form.recommender.name', strtoupper($this->supervisor->name))
                ->where('form.recommender.signature', null)
                ->where('form.approver.name', strtoupper($this->head->name))
                ->where('form.credits.rows.VL.balance', '6.000')
                ->where('form.credits.rows.VL.less', '5.000'));
    }

    public function test_a_printed_filing_holds_its_days_and_the_excess_of_a_second_is_without_pay(): void
    {
        $this->actingAs($this->employee->user)->post('/my/leave/applications', $this->vacation())->assertRedirect();

        $preview = app(LeaveApplications::class)->preview($this->employee, $this->vacation(['date_from' => '2026-07-06', 'date_to' => '2026-07-10']));
        $this->assertEqualsWithDelta(5.0, $preview['credit']['pending'], 0.0001);
        $this->assertEqualsWithDelta(1.0, $preview['credit']['available'], 0.0001);
        $this->assertEqualsWithDelta(1.0, $preview['pay']['with_pay'], 0.0001);
        $this->assertEqualsWithDelta(4.0, $preview['pay']['without_pay'], 0.0001);

        // Credits that can't cover a leave type that has no without-pay excess are refused outright.
        $this->actingAs($this->employee->user)->post('/my/leave/applications', ['leave_type_id' => $this->type('SPL')->id, 'date_from' => '2026-07-06', 'date_to' => '2026-07-06', 'detail' => 'within_ph'])
            ->assertSessionHasErrors();
    }

    public function test_hrd_records_an_approval_and_only_then_the_credits_are_charged(): void
    {
        Notification::fake();
        $this->actingAs($this->employee->user)->post('/my/leave/applications', $this->vacation())->assertRedirect();
        $application = LeaveApplication::query()->sole();
        $credits = app(LeaveCredits::class);
        $vl = $this->type('VL');

        $this->assertEqualsWithDelta(6.0, $credits->balance($this->employee, $vl), 0.0001);

        $this->actingAs($this->hrd)->post("/admin/hr/leave/applications/{$application->id}/decision", [
            'decision' => 'approved',
            'scan' => UploadedFile::fake()->create('signed.pdf', 100, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $application->refresh();
        $this->assertSame(LeaveApplicationStatus::Approved, $application->status);
        $this->assertEqualsWithDelta(5.0, (float) $application->days_with_pay, 0.0001);
        $this->assertEqualsWithDelta(1.0, $credits->balance($this->employee, $vl), 0.0001);
        $this->assertNotNull($application->scan_path);
        Storage::disk('local')->assertExists($application->scan_path);
        Notification::assertSentTo($this->employee->user, LeaveApplicationUpdate::class);
        $this->assertDatabaseHas('audit_logs', ['event' => 'leave_application.acted', 'target_id' => $application->id]);

        // A reprint is the same form: the credits as they stood when it was generated.
        $this->actingAs($this->employee->user)->get("/leave/applications/{$application->id}/form")
            ->assertInertia(fn (Assert $page) => $page->where('form.credits.rows.VL.balance', '6.000')->where('form.credits.rows.VL.after', '1.000'));
    }

    public function test_a_disapproval_needs_the_reason_and_charges_nothing(): void
    {
        $this->actingAs($this->employee->user)->post('/my/leave/applications', $this->vacation())->assertRedirect();
        $application = LeaveApplication::query()->sole();

        $this->actingAs($this->hrd)->post("/admin/hr/leave/applications/{$application->id}/decision", ['decision' => 'disapproved'])->assertSessionHasErrors('remarks');

        $this->actingAs($this->hrd)->post("/admin/hr/leave/applications/{$application->id}/decision", ['decision' => 'disapproved', 'remarks' => 'Needed at the office'])->assertSessionHasNoErrors();
        $this->assertSame(LeaveApplicationStatus::Disapproved, $application->fresh()->status);
        $this->assertEqualsWithDelta(6.0, app(LeaveCredits::class)->balance($this->employee, $this->type('VL')), 0.0001);
    }

    public function test_hrd_is_told_which_printed_forms_await_a_decision(): void
    {
        $this->actingAs($this->employee->user)->post('/my/leave/applications', $this->vacation())->assertRedirect();

        $items = collect(app(NeedsAttention::class)->for($this->hrd))->keyBy('key');

        $this->assertSame(1, $items['leave-decisions']['count']);
        $this->assertArrayNotHasKey('leave-decisions', collect(app(NeedsAttention::class)->for($this->employee->user))->keyBy('key')->all());
    }

    public function test_leave_awaiting_a_decision_shows_in_the_dtr_until_hrd_records_it(): void
    {
        $this->travelTo('2026-06-22 09:00:00');
        $this->employee->forceFill(['biometric_id' => '906'])->save();
        $cww = WorkSchedule::query()->where('name', 'like', 'Compressed%')->firstOrFail();
        EmployeeWorkSchedule::factory()->create(['employee_id' => $this->employee->id, 'work_schedule_id' => $cww->id, 'valid_from' => '2026-01-01']);
        $this->actingAs($this->employee->user)->post('/my/leave/applications', $this->vacation(['date_from' => '2026-06-16', 'date_to' => '2026-06-16', 'late_reason' => 'Filed late']))->assertSessionHasNoErrors();
        $application = LeaveApplication::query()->sole();

        $record = app(DailyTimeRecord::class)->build($this->employee, Carbon::parse('2026-06-15'), Carbon::parse('2026-06-18'));
        $row = $record['days']->keyBy('date')['2026-06-16'];
        $this->assertSame(['absent', 0, 'Leave filed, awaiting decision (Vacation Leave)'], [$row['status'], $row['minutes'], $row['remark']]);
        $this->assertSame(1, $record['totals']['pending_leave_days']);

        $this->actingAs($this->hrd)->post("/admin/hr/leave/applications/{$application->id}/decision", ['decision' => 'approved'])->assertSessionHasNoErrors();

        $record = app(DailyTimeRecord::class)->build($this->employee, Carbon::parse('2026-06-15'), Carbon::parse('2026-06-18'));
        $row = $record['days']->keyBy('date')['2026-06-16'];
        $this->assertSame(['leave', 0], [$row['status'], $record['totals']['pending_leave_days']]);
    }

    public function test_undecided_leave_from_last_month_is_flagged_once_the_dtr_due_date_has_passed(): void
    {
        // The 5th calendar day of June 2026 has passed, and a May leave is still undecided.
        $this->travelTo('2026-06-08 09:00:00');
        $this->actingAs($this->employee->user)->post('/my/leave/applications', $this->vacation(['date_from' => '2026-05-26', 'date_to' => '2026-05-26', 'late_reason' => 'Filed late']))->assertSessionHasNoErrors();

        $items = collect(app(NeedsAttention::class)->for($this->hrd))->keyBy('key');

        $this->assertSame('Holds up last month\'s DTR', $items['leave-decisions']['flag']);
    }

    public function test_a_decided_application_cannot_be_decided_again_and_only_hrd_can_record(): void
    {
        $this->actingAs($this->employee->user)->post('/my/leave/applications', $this->vacation())->assertRedirect();
        $application = LeaveApplication::query()->sole();

        $this->actingAs($this->employee->user)->post("/admin/hr/leave/applications/{$application->id}/decision", ['decision' => 'approved'])->assertForbidden();

        $this->actingAs($this->hrd)->post("/admin/hr/leave/applications/{$application->id}/decision", ['decision' => 'cancelled'])->assertSessionHasNoErrors();
        $this->assertSame(LeaveApplicationStatus::Cancelled, $application->fresh()->status);

        $this->actingAs($this->hrd)->post("/admin/hr/leave/applications/{$application->id}/decision", ['decision' => 'approved'])->assertSessionHasErrors('decision');
    }

    /** CSC OM No. 59, s. 2026, Annex A: who recommends and approves vacation and forced leave in a Regional Office. */
    public function test_vacation_leave_signatories_follow_annex_a_of_om_59(): void
    {
        $director = User::factory()->create(['position' => 'Director III']);
        $field = OrganizationalUnit::factory()->create(['unit_type' => UnitType::FieldOffice]);
        $fieldHead = User::factory()->create(['position' => 'Director II', 'organizational_unit_id' => $field->id]);
        Setting::query()->where('key', 'hr_csc_assistant_commissioner')->firstOrFail()->forceFill(['value' => 'Assistant Commissioner Name'])->save();
        $chairperson = Settings::get('hr_csc_chairperson');
        $names = function (User $applicant): array {
            $employee = Employee::query()->where('user_id', $applicant->id)->first() ?? Employee::factory()->for($applicant)->create();
            $signatories = app(LeaveApplications::class)->signatories($employee->fresh(), $this->type('FL'));

            return [$signatories['recommender']['name'] ?? null, $signatories['approver']['name'] ?? null];
        };

        $fieldStaff = User::factory()->create(['position' => 'Human Resource Specialist', 'organizational_unit_id' => $field->id]);
        $this->assertSame([$fieldHead->name, $fieldHead->name], $names($fieldStaff));
        $this->assertSame([$director->name, $this->head->name], $names($fieldHead));
        $this->assertSame([$director->name, $this->head->name], $names(User::factory()->create(['position' => 'Chief Personnel Specialist (Chief Human Resource Specialist)'])));
        $this->assertSame([$this->head->name, $chairperson], $names($director));
        $this->assertSame(['Assistant Commissioner Name', $chairperson], $names($this->head));

        // Other leave types keep the head of agency.
        $employee = Employee::query()->where('user_id', $fieldStaff->id)->sole();
        $signatories = app(LeaveApplications::class)->signatories($employee, $this->type('SL'));
        $this->assertSame($this->head->name, $signatories['approver']['name']);
    }

    public function test_hrd_cannot_decide_or_recall_their_own_leave(): void
    {
        $this->actingAs($this->employee->user)->post('/my/leave/applications', $this->vacation())->assertRedirect();
        $application = LeaveApplication::query()->sole();
        $role = Role::factory()->create();
        $role->permissions()->attach(Permission::query()->firstOrCreate(['name' => 'leave.manage'], ['display_name' => 'leave.manage']));
        $this->employee->user->roles()->attach($role);
        $own = $this->employee->user->fresh();

        $this->actingAs($own)->post("/admin/hr/leave/applications/{$application->id}/decision", ['decision' => 'approved'])->assertSessionHasErrors('decision');
        $this->assertSame(LeaveApplicationStatus::ForReview, $application->fresh()->status);

        $this->actingAs($this->hrd)->post("/admin/hr/leave/applications/{$application->id}/decision", ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->actingAs($own)->post("/admin/hr/leave/applications/{$application->id}/recall", ['effective_date' => '2026-06-17', 'reason' => 'Work'])->assertSessionHasErrors('effective_date');

        $this->actingAs($own)->post("/my/leave/applications/{$application->id}/cancellation", ['effective_date' => '2026-06-17', 'reason' => 'Plans changed'])->assertSessionHasNoErrors();
        $request = $application->cancellationRequests()->sole();
        $this->actingAs($own)->post("/admin/hr/leave/cancellations/{$request->id}/decision", ['decision' => 'approved'])->assertSessionHasErrors('decision');
        $this->assertSame(LeaveApplicationStatus::Approved, $application->fresh()->status);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function vacation(array $overrides = []): array
    {
        return ['leave_type_id' => $this->type('VL')->id, 'date_from' => '2026-06-15', 'date_to' => '2026-06-19', 'detail' => 'within_ph', ...$overrides];
    }

    private function type(string $code): LeaveType
    {
        return LeaveType::query()->where('code', $code)->sole();
    }

    private function credit(string $code, float $days): void
    {
        app(LeaveCredits::class)->postManual($this->employee, [
            'leave_type_id' => $this->type($code)->id, 'kind' => 'opening', 'entry_date' => '2026-01-01', 'amount' => $days, 'particulars' => 'Opening balance',
        ], User::factory()->create());
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();
        $role = Role::factory()->create();

        foreach ($permissions as $permission) {
            $role->permissions()->attach(Permission::query()->firstOrCreate(['name' => $permission], ['display_name' => $permission]));
        }
        $user->roles()->attach($role);

        return $user;
    }
}
