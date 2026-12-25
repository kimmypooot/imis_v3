<?php

namespace Tests\Feature\HR;

use App\Enums\EmploymentStatus;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveApplication;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Notifications\HrUpdate;
use App\Support\HR\Leave\LeaveCredits;
use Database\Seeders\LeaveTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** CSC OM No. 59, s. 2026 and Sec. 25 of the Omnibus Rules on Leave: the mandatory leave. */
class ForcedLeaveOm59Test extends TestCase
{
    use RefreshDatabase;

    private Employee $employee;

    private User $hrd;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-06-01 09:00:00');
        $this->seed(LeaveTypeSeeder::class);
        Holiday::query()->delete();

        $this->hrd = User::factory()->create();
        $role = Role::factory()->create();
        foreach (['leave.manage', 'leave.view', 'leave.card_edit', 'employees.view'] as $permission) {
            $role->permissions()->attach(Permission::query()->firstOrCreate(['name' => $permission], ['display_name' => $permission]));
        }
        $this->hrd->roles()->attach($role);
        $this->employee = Employee::factory()->create(['employment_status' => EmploymentStatus::Permanent, 'original_appointment_date' => '2020-01-02']);
    }

    public function test_days_already_taken_count_toward_the_ten_and_an_exigency_recall_keeps_them(): void
    {
        $this->credit(12);
        $this->actingAs($this->employee->user)->post('/my/leave/applications', [
            'leave_type_id' => $this->vl()->id, 'date_from' => '2026-06-15', 'date_to' => '2026-06-18', 'detail' => 'within_ph',
        ])->assertSessionHasNoErrors();
        $application = LeaveApplication::query()->sole();
        $this->actingAs($this->hrd)->post("/admin/hr/leave/applications/{$application->id}/decision", ['decision' => 'approved'])->assertSessionHasNoErrors();

        // 8 left after 4 taken, but 12 were held: still 1 day short.
        $this->report()->assertInertia(fn (Assert $page) => $page->has('rows', 1)->where('rows.0.short', 1)->where('rows.0.to_forfeit', 1));

        $recall = ['effective_date' => '2026-06-17', 'reason' => 'Audit', 'service_exigency' => true];
        $this->actingAs($this->hrd)->post("/admin/hr/leave/applications/{$application->id}/recall", $recall)
            ->assertSessionHasErrors(['required_work', 'why_not_deferred', 'issuing_authority']);
        $this->actingAs($this->hrd)->post("/admin/hr/leave/applications/{$application->id}/recall", [
            ...$recall, 'required_work' => 'Close the books', 'why_not_deferred' => 'Deadline', 'issuing_authority' => 'Regional Director',
        ])->assertSessionHasNoErrors();

        // 2 taken and 2 cancelled for exigency: 3 short, 2 of them kept.
        $this->report()->assertInertia(fn (Assert $page) => $page->where('rows.0.short', 3)->where('rows.0.protected', 2)->where('rows.0.to_forfeit', 1));
    }

    public function test_someone_who_leaves_the_service_that_year_forfeits_nothing(): void
    {
        $this->credit(20);
        $this->employee->forceFill(['separation_date' => '2026-09-30'])->save();

        $this->report()->assertInertia(fn (Assert $page) => $page->has('rows', 0));
    }

    public function test_an_adjustment_keeps_its_document_and_tells_the_employee(): void
    {
        Notification::fake();

        $this->actingAs($this->hrd)->post("/admin/hr/employees/{$this->employee->id}/leave/entries", [
            'leave_type_id' => $this->vl()->id, 'kind' => 'adjustment', 'entry_date' => '2026-06-01', 'amount' => 5, 'particulars' => 'OM 59',
            'document' => UploadedFile::fake()->create('form6.pdf', 100, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $entry = LeaveLedgerEntry::query()->sole();
        Storage::disk('local')->assertExists($entry->document_path);
        Notification::assertSentTo($this->employee->user, HrUpdate::class);
        $this->actingAs($this->hrd)->get("/admin/hr/employees/{$this->employee->id}/leave/entries/{$entry->id}/document")->assertDownload('form6.pdf');
        $this->assertDatabaseHas('audit_logs', ['event' => 'leave_credit.document_viewed']);
        $this->actingAs(User::factory()->create())->get("/admin/hr/employees/{$this->employee->id}/leave/entries/{$entry->id}/document")->assertForbidden();
    }

    private function report()
    {
        return $this->actingAs($this->hrd)->get('/admin/hr/leave/reports?report=forced_leave&year=2026');
    }

    private function vl(): LeaveType
    {
        return LeaveType::query()->where('code', 'VL')->sole();
    }

    private function credit(float $days): void
    {
        app(LeaveCredits::class)->postManual($this->employee, [
            'leave_type_id' => $this->vl()->id, 'kind' => 'opening', 'entry_date' => '2026-01-01', 'amount' => $days, 'particulars' => 'Opening balance',
        ], $this->hrd);
    }
}
