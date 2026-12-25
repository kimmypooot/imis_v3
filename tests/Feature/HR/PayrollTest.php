<?php

namespace Tests\Feature\HR;

use App\Enums\AuditEvent;
use App\Enums\PayslipRequestStatus;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeLoan;
use App\Models\OrganizationalUnit;
use App\Models\PayComponent;
use App\Models\PayrollRun;
use App\Models\PayslipRequest;
use App\Models\Permission;
use App\Models\PlantillaAppointment;
use App\Models\PlantillaItem;
use App\Models\Role;
use App\Models\SalarySchedule;
use App\Models\User;
use App\Notifications\HrUpdate;
use App\Support\HR\Payroll\Loans;
use App\Support\HR\Payroll\Payrolls;
use App\Support\HR\Payroll\PayrollWorkbook;
use App\Support\HR\Payroll\WithholdingTaxGuide;
use App\Support\Settings\Settings;
use App\Support\Settings\SettingsSnapshot;
use Database\Seeders\PayComponentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * HR-8: payroll — generating a month from plantilla, pay profiles and
 * loans; HR's adjustments; finalizing; loan balances; and payslips that
 * employees request and the head of HRD approves. Amounts are made up.
 */
class PayrollTest extends TestCase
{
    use RefreshDatabase;

    private OrganizationalUnit $hrd;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-10-10 09:00:00');
        Cache::forever(Settings::CACHE_KEY, [...Settings::all(), 'payroll_self_service' => true]);
        app(SettingsSnapshot::class)->values = null;
        $this->hrd = OrganizationalUnit::factory()->create(['name' => 'Human Resource Division', 'short_name' => 'HRD', 'code' => 'HRD']);
        $this->seed(PayComponentSeeder::class);

        $schedule = SalarySchedule::query()->create(['name' => 'Test schedule', 'reference' => 'Test', 'effective_date' => '2026-01-01']);
        $schedule->rates()->createMany([
            ['salary_grade' => 15, 'step' => 1, 'monthly_salary' => 30000],
            ['salary_grade' => 24, 'step' => 1, 'monthly_salary' => 110000],
            ['salary_grade' => 1, 'step' => 1, 'monthly_salary' => 8000],
        ]);
    }

    public function test_a_payroll_computes_basic_pay_automatic_items_the_profile_and_loans(): void
    {
        $employee = $this->staff('Administrative Officer IV', 15);
        $this->profileItem($employee, 'WTAX', 1234.56); // ignored: Accounting enters the tax
        $loan = $this->loan($employee, total: 3000, amortization: 1000, paidBefore: 1500);

        $entry = $this->payroll('2026-10')->entries()->sole();

        $this->assertSame(30000.0, (float) $entry->basic_salary);
        $this->assertSame([
            ['earning', 'PERA', 2000.0],
            ['deduction', 'GSIS Personal Share', 2700.0],   // 9% of 30,000
            ['deduction', 'PhilHealth', 750.0],             // 2.5% of 30,000
            ['deduction', 'Pag-IBIG', 200.0],               // 2% of at most 10,000
            ['deduction', 'GSIS Consolidated Loan', 1000.0], // the amortization
        ], $entry->lines->map(fn ($line) => [$line->kind, $line->label, (float) $line->amount])->all());

        $this->assertSame(32000.0, (float) $entry->gross_pay);
        $this->assertSame(4650.0, (float) $entry->total_deductions);
        $this->assertSame(27350.0, (float) $entry->net_pay);
        $this->assertSame('2026-10-31', $entry->run->release_on->toDateString(), 'one release, at the end of the month');
        $this->assertSame(1500.0, app(Loans::class)->balance($loan), 'a draft pays nothing yet');
    }

    public function test_the_suggested_withholding_tax_leaves_out_pera_and_the_contributions_and_is_never_saved(): void
    {
        $this->staff('Administrative Officer IV', 15);
        $this->staff('Director IV', 24);
        $run = $this->payroll('2026-10');

        $suggested = app(WithholdingTaxGuide::class)->forRun($run);

        // 32,000 gross less 2,000 PERA, 2,700 GSIS, 750 PhilHealth and 200 Pag-IBIG leaves 26,350 taxable.
        $this->assertContains(827.55, $suggested);
        $this->assertCount(2, $suggested);
        $this->assertSame(0.0, (float) $run->entries()->first()->lines()->whereHas('component', fn ($query) => $query->where('code', 'WTAX'))->sum('amount'));
    }

    public function test_percent_items_respect_the_floor_and_ceiling(): void
    {
        $low = $this->staff('Utility Worker', 1);      // 8,000: PhilHealth on the 10,000 floor
        $high = $this->staff('Chief Personnel Specialist (Chief Human Resource Specialist)', 24); // 110,000: on the 100,000 ceiling

        $run = $this->payroll('2026-10');
        $lines = fn (Employee $employee) => $run->entries()->where('employee_id', $employee->id)->sole()->lines->pluck('amount', 'label')->map(fn ($amount) => (float) $amount);

        $this->assertSame(250.0, $lines($low)['PhilHealth']);
        $this->assertSame(160.0, $lines($low)['Pag-IBIG'], '2% of 8,000, under the cap');
        $this->assertSame(2500.0, $lines($high)['PhilHealth']);
        $this->assertSame(200.0, $lines($high)['Pag-IBIG']);
    }

    public function test_a_philhealth_premium_that_splits_to_a_half_centavo_gives_the_employee_the_lower_half(): void
    {
        $employee = $this->staff('Attorney III', 21);
        // 73,303 × 2.5% = 1,832.575: the employee pays 1,832.57, the government 1,832.58.
        PlantillaAppointment::query()->where('employee_id', $employee->id)->update(['salary_override' => 73303]);

        $entry = $this->payroll('2026-10')->entries()->where('employee_id', $employee->id)->sole();

        $this->assertSame(1832.57, (float) $entry->lines->firstWhere('label', 'PhilHealth')->amount);
    }

    public function test_a_payroll_covers_the_whole_month_with_one_release_on_its_last_day(): void
    {
        $this->staff('Administrative Officer IV', 15);

        $this->assertSame('2027-02-28', $this->payroll('2027-02')->release_on->toDateString());
    }

    public function test_a_profile_amount_overrides_an_automatic_item_and_zero_exempts(): void
    {
        $employee = $this->staff('Administrative Officer IV', 15);
        $this->profileItem($employee, 'PERA', 0);
        $this->profileItem($employee, 'HDMF', 500); // voluntary higher Pag-IBIG

        $labels = $this->payroll('2026-10')->entries()->sole()->lines->pluck('amount', 'label')->map(fn ($amount) => (float) $amount);

        $this->assertArrayNotHasKey('PERA', $labels->all());
        $this->assertSame(500.0, $labels['Pag-IBIG']);
    }

    public function test_loans_count_finalized_payrolls_and_stop_when_paid(): void
    {
        $employee = $this->staff('Administrative Officer IV', 15);
        $loan = $this->loan($employee, total: 1500, amortization: 1000);
        $hr = $this->hr();
        $payrolls = app(Payrolls::class);

        $october = $this->payroll('2026-10');
        $this->finalizeRun($october, $hr);
        $this->assertSame(500.0, app(Loans::class)->balance($loan));

        $november = $this->payroll('2026-11');
        $this->assertSame(500.0, (float) $november->entries()->sole()->lines->firstWhere('employee_loan_id', $loan->id)->amount, 'only what is left');
        $this->finalizeRun($november, $hr);
        $this->assertSame(0.0, app(Loans::class)->balance($loan));

        $december = $this->payroll('2026-12');
        $this->assertNull($december->entries()->sole()->lines->firstWhere('employee_loan_id', $loan->id));

        // Reopening October un-pays it: the balance follows.
        $payrolls->reopen($october, 'Wrong amount');
        $this->assertSame(1000.0, app(Loans::class)->balance($loan));
    }

    public function test_only_staff_with_a_priced_complete_period_are_on_it_and_the_rest_are_listed(): void
    {
        $paid = $this->staff('Administrative Officer IV', 15);
        $incomplete = Employee::factory()->create();
        $item = PlantillaItem::query()->create(['position_title' => 'Administrative Officer IV', 'salary_grade' => 15, 'organizational_unit_id' => $this->hrd->id]);
        (new PlantillaAppointment)->forceFill(['plantilla_item_id' => $item->id, 'employee_id' => $incomplete->id])->save();

        $run = $this->payroll('2026-10');

        $this->assertSame([$paid->id], $run->entries()->pluck('employee_id')->all());
        $this->assertStringContainsString('incomplete', app(Payrolls::class)->leftOut($run)->firstWhere('employee_id', $incomplete->id)['reason']);
    }

    public function test_hr_adjusts_a_draft_but_never_their_own_pay_and_not_once_finalized(): void
    {
        $employee = $this->staff('Administrative Officer IV', 15);
        $hr = $this->hr();
        $hrEmployee = Employee::factory()->for($hr)->create();
        $this->appoint($hrEmployee, 'Administrative Officer IV', 15);
        $run = $this->payroll('2026-10');
        $entry = $run->entries()->where('employee_id', $employee->id)->sole();
        $own = $run->entries()->where('employee_id', $hrEmployee->id)->sole();

        $this->actingAs($hr)->post("/admin/hr/payroll/runs/{$run->id}/entries/{$entry->id}/lines", ['kind' => 'deduction', 'label' => 'Absences (2 days)', 'amount' => 2727.27])
            ->assertRedirect();
        $this->assertSame(25622.73, (float) $entry->fresh()->net_pay); // 32,000 − 2,700 − 750 − 200 − 2,727.27
        $this->assertTrue($entry->fresh()->lines->firstWhere('label', 'Absences (2 days)')->adjusted);

        $this->actingAs($hr)->post("/admin/hr/payroll/runs/{$run->id}/entries/{$own->id}/lines", ['kind' => 'earning', 'label' => 'Bonus', 'amount' => 99999])
            ->assertForbidden();

        $this->finalizeRun($run, $hr);
        $this->actingAs($hr)->post("/admin/hr/payroll/runs/{$run->id}/finalize")->assertSessionHasErrors('run');
        $line = $entry->fresh()->lines->first();
        $this->actingAs($hr)->put("/admin/hr/payroll/runs/{$run->id}/entries/{$entry->id}/lines/{$line->id}", ['amount' => 1])
            ->assertSessionHasErrors('run');
    }

    public function test_hrd_submits_the_payroll_to_accounting_for_withholding_tax_and_finalizes_it_once_returned(): void
    {
        Notification::fake();
        $employee = $this->staff('Administrative Officer IV', 15);
        $hr = $this->hr();
        $accountant = $this->userWith(['payroll.tax']);
        $accountantEmployee = Employee::factory()->for($accountant)->create();
        $this->appoint($accountantEmployee, 'Accountant III', 15);
        $run = $this->payroll('2026-10');
        $entry = $run->entries()->where('employee_id', $employee->id)->sole();
        $own = $run->entries()->where('employee_id', $accountantEmployee->id)->sole();
        $this->assertSame(28350.0, (float) $entry->net_pay, 'no withholding tax yet');

        // Not straight from the draft: Accounting puts the tax in first.
        $this->actingAs($hr)->post("/admin/hr/payroll/runs/{$run->id}/finalize")->assertSessionHasErrors('run');
        $this->actingAs($accountant)->put("/admin/hr/payroll/runs/{$run->id}/withholding-tax", ['taxes' => [$entry->id => 1500]])->assertSessionHasErrors('run');

        $this->actingAs($hr)->post("/admin/hr/payroll/runs/{$run->id}/submit")->assertRedirect();
        $this->assertSame('with_accounting', $run->fresh()->status->value);
        Notification::assertSentTo($accountant, HrUpdate::class);

        // While it is with Accounting, HRD can't change it, and only Accounting enters tax.
        $this->actingAs($hr)->post("/admin/hr/payroll/runs/{$run->id}/entries/{$entry->id}/lines", ['kind' => 'deduction', 'label' => 'Absences', 'amount' => 100])
            ->assertSessionHasErrors('run');
        $this->actingAs($hr)->put("/admin/hr/payroll/runs/{$run->id}/withholding-tax", ['taxes' => [$entry->id => 1]])->assertForbidden();
        $this->actingAs($accountant)->post("/admin/hr/payroll/runs/{$run->id}/finalize")->assertForbidden();
        $this->actingAs($accountant)->get("/admin/hr/payroll/runs/{$run->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canEnterTax', true)->where('canManage', false));
        $this->actingAs($accountant)->get("/admin/hr/payroll/profiles/{$employee->id}")->assertForbidden();

        $this->actingAs($accountant)->put("/admin/hr/payroll/runs/{$run->id}/withholding-tax", ['taxes' => [$entry->id => 1500.5, $own->id => 1]])
            ->assertRedirect();
        $this->assertSame(26849.5, (float) $entry->fresh()->net_pay);
        $this->assertSame([1500.5], $entry->fresh()->lines->where('label', 'Withholding Tax')->pluck('amount')->map(fn ($amount) => (float) $amount)->values()->all());
        $this->assertSame(1.0, (float) $own->fresh()->lines->firstWhere('label', 'Withholding Tax')->amount, 'the accountant enters their own tax');

        $this->actingAs($accountant)->post("/admin/hr/payroll/runs/{$run->id}/return", ['note' => 'Tax per BIR 2316'])->assertRedirect();
        $run->refresh();
        $this->assertSame('returned', $run->status->value);
        $this->assertSame('Tax per BIR 2316', $run->accounting_note);
        Notification::assertSentTo($hr, HrUpdate::class);

        // Rebuilding from the profiles keeps Accounting's tax.
        $this->actingAs($hr)->post("/admin/hr/payroll/runs/{$run->id}/regenerate")->assertRedirect();
        $this->assertSame(26849.5, (float) $entry->fresh()->net_pay);

        $this->actingAs($hr)->post("/admin/hr/payroll/runs/{$run->id}/finalize")->assertRedirect();
        $this->assertTrue($run->fresh()->isFinalized());
        foreach ([AuditEvent::PayrollSubmitted, AuditEvent::PayrollTaxEntered, AuditEvent::PayrollReturned, AuditEvent::PayrollFinalized] as $event) {
            $this->assertTrue(AuditLog::query()->where('event', $event->value)->exists(), $event->value);
        }

        // Reopening sends it back to HRD with the tax kept.
        app(Payrolls::class)->reopen($run->fresh(), 'Wrong allowance');
        $this->assertSame('returned', $run->fresh()->status->value);
        $this->assertSame(26849.5, (float) $entry->fresh()->net_pay);
    }

    public function test_the_accountant_iii_on_the_plantilla_reviews_payrolls_with_no_role(): void
    {
        Notification::fake();
        $employee = $this->staff('Administrative Officer IV', 15);
        $accountant = User::factory()->create();
        $this->appoint(Employee::factory()->for($accountant)->create(), 'Accountant III', 15);
        $hr = $this->hr();
        $run = $this->payroll('2026-10');
        $entry = $run->entries()->where('employee_id', $employee->id)->sole();

        $this->actingAs($accountant)->get('/payroll/tax-review')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Portal/PayrollTaxReview')->has('waiting', 0)->where('flags.payrollTaxReviewer', true));

        $this->actingAs($hr)->post("/admin/hr/payroll/runs/{$run->id}/submit")->assertSessionHas('status', fn ($status) => str_contains($status, $accountant->name));
        Notification::assertSentTo($accountant, HrUpdate::class);

        $this->actingAs($accountant)->get('/payroll/tax-review')->assertInertia(fn (Assert $page) => $page->has('waiting', 1)->where('badges.payrollTaxReviews', 1));
        $this->actingAs($accountant)->get("/admin/hr/payroll/runs/{$run->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canEnterTax', true)->where('canViewAll', false));
        $this->actingAs($accountant)->put("/admin/hr/payroll/runs/{$run->id}/withholding-tax", ['taxes' => [$entry->id => 1000]])->assertRedirect();
        $this->assertSame(27350.0, (float) $entry->fresh()->net_pay);

        // Only the payroll itself: not the list, pay profiles or anyone else's queue.
        $this->actingAs($accountant)->get('/admin/hr/payroll')->assertForbidden();
        $this->actingAs($accountant)->get("/admin/hr/payroll/profiles/{$employee->id}")->assertForbidden();
        $this->actingAs(User::factory()->create())->get('/payroll/tax-review')->assertForbidden();
        $this->actingAs(User::factory()->create())->get("/admin/hr/payroll/runs/{$run->id}")->assertForbidden();
    }

    public function test_hrd_is_warned_when_nobody_in_accounting_can_receive_the_payroll(): void
    {
        $this->staff('Administrative Officer IV', 15);
        $run = $this->payroll('2026-10');

        $this->actingAs($this->hr())->post("/admin/hr/payroll/runs/{$run->id}/submit")->assertSessionHas('error');
    }

    public function test_payroll_pages_need_payroll_permissions(): void
    {
        $nobody = User::factory()->create();
        $this->actingAs($nobody)->get('/admin/hr/payroll')->assertForbidden();

        $viewer = $this->userWith(['payroll.view']);
        $this->actingAs($viewer)->get('/admin/hr/payroll')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/HR/Payroll/Index')->where('canManage', false));
        $this->actingAs($viewer)->post('/admin/hr/payroll/runs', ['month' => '2026-10'])->assertForbidden();
    }

    public function test_the_general_payroll_groups_people_by_office_with_a_column_for_each_deduction_and_leaves_out_cancelled_payslips(): void
    {
        $this->staff('Utility Worker', 1);
        $this->staff('Human Resource Specialist', 15);
        $gone = $this->staff('Driver', 1);
        $run = $this->payroll('2026-10');
        $hr = $this->hr();
        $this->actingAs($hr)->post("/admin/hr/payroll/runs/{$run->id}/entries/{$run->entries()->where('employee_id', $gone->id)->value('id')}/cancel", ['reason' => 'Test'])->assertRedirect();

        $this->actingAs($hr)->get("/admin/hr/payroll/runs/{$run->id}/general-payroll")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/HR/Payroll/GeneralPayroll')
            ->has('sheet.pages', 1)
            ->where('sheet.pages.0.office', 'HRD')
            ->has('sheet.pages.0.rows', 2)
            ->where('sheet.pages.0.rows.0.surname', fn ($surname) => str_ends_with($surname, ','))
            ->where('sheet.totals.basic', 38000)
            ->where('sheet.totals.net', fn ($net) => (float) $net === (float) $run->entries()->whereNull('cancelled_at')->sum('net_pay')));

        $this->actingAs($this->userWith(['payroll.view']))->get("/admin/hr/payroll/runs/{$run->id}/general-payroll")->assertOk();
        $this->actingAs(User::factory()->create())->get("/admin/hr/payroll/runs/{$run->id}/general-payroll")->assertForbidden();
    }

    public function test_remittances_work_out_the_employer_shares_and_list_each_agencys_lines(): void
    {
        $high = $this->staff('Chief Personnel Specialist (Chief Human Resource Specialist)', 24); // 110,000
        $odd = $this->staff('Attorney III', 15);
        PlantillaAppointment::query()->where('employee_id', $odd->id)->update(['salary_override' => 73303]);
        $run = $this->payroll('2026-10');
        $hr = $this->hr();
        $entry = $run->entries()->where('employee_id', $high->id)->sole();
        $wtax = PayComponent::query()->where('code', 'WTAX')->sole();
        app(Payrolls::class)->addLine($entry, ['kind' => 'deduction', 'pay_component_id' => $wtax->id, 'amount' => 21000], $hr);

        $this->actingAs($hr)->get("/admin/hr/payroll/runs/{$run->id}/remittances")->assertOk()->assertInertia(function (Assert $page) use ($high, $odd) {
            $page->component('Admin/HR/Payroll/Remittances');
            $sections = collect($page->toArray()['props']['sections']);
            $row = fn (string $section, Employee $employee) => collect($sections[$section]['rows'])->firstWhere('name', $employee->user->name);

            $gsis = $row('gsis', $high);
            $this->assertSame([9900.0, 13200.0, 100.0, 23200.0], [(float) $gsis['employee'], (float) $gsis['employer'], (float) $gsis['ecc'], (float) $gsis['total']]);
            $phic = $row('philhealth', $high);
            $this->assertSame([2500.0, 2500.0], [(float) $phic['employee'], (float) $phic['employer']], 'on the 100,000 ceiling');
            $odd = $row('philhealth', $odd);
            $this->assertSame([1832.57, 1832.58], [(float) $odd['employee'], (float) $odd['employer']], 'the government pays the odd centavo');
            $this->assertSame([200.0, 200.0], [(float) $row('pagibig', $high)['employee'], (float) $row('pagibig', $high)['employer']]);
            $this->assertSame([21000.0], collect($sections['tax']['rows'])->pluck('amount')->map(fn ($amount) => (float) $amount)->all());
        });

        $this->actingAs(User::factory()->create())->get("/admin/hr/payroll/runs/{$run->id}/remittances")->assertForbidden();
    }

    public function test_reconciliation_explains_each_difference_from_the_workbook_in_effects_that_add_up(): void
    {
        $same = $this->staff('Human Resource Specialist', 15); // 30,000
        $differs = $this->staff('Utility Worker', 1);          // 8,000
        $absent = $this->staff('Driver', 1);
        $same->user->update(['first_name' => 'Ana', 'last_name' => 'Reyes']);
        $differs->user->update(['first_name' => 'Ben', 'last_name' => 'Cruz']);
        $absent->user->update(['first_name' => 'Cora', 'last_name' => 'Dizon']);
        $run = $this->payroll('2026-10');

        $employees = collect([
            ['surname' => 'REYES', 'first_name' => 'ANA B.', 'basic' => 30000.0, 'gross' => 32000.0, 'gsis_ps' => 2700.0, 'phic_ps' => 750.0, 'hdmf_ps' => 200.0, 'other_deductions' => [], 'net_recomputed' => 28350.0],
            // IMIS has no tax on the profile and deducts ₱160 Pag-IBIG where the workbook has ₱200.
            ['surname' => 'CRUZ', 'first_name' => 'BEN', 'basic' => 8000.0, 'gross' => 10000.0, 'gsis_ps' => 720.0, 'phic_ps' => 250.0, 'hdmf_ps' => 200.0, 'other_deductions' => ['Withholding Tax' => 500.0], 'net_recomputed' => 8330.0],
            ['surname' => 'NOBODY', 'first_name' => 'NO ONE', 'basic' => 9000.0, 'gross' => 11000.0, 'gsis_ps' => 0.0, 'phic_ps' => 0.0, 'hdmf_ps' => 0.0, 'other_deductions' => [], 'net_recomputed' => 11000.0],
        ]);

        $result = app(PayrollWorkbook::class)->reconcile($employees, $run);

        $this->assertSame(['workbook' => 3, 'agree' => 1, 'differ' => 1, 'unmatched' => 1, 'only_in_imis' => 1], $result['summary']);
        $this->assertSame('agrees', $result['rows'][0]['status']);
        $cruz = $result['rows'][1];
        $this->assertSame(540.0, $cruz['variance']);
        $this->assertEqualsCanonicalizing([['label' => 'Pag-IBIG', 'amount' => 40.0], ['label' => 'Tax, loans and other deductions', 'amount' => 500.0]], $cruz['effects']);
        $this->assertSame($cruz['variance'], round(collect($cruz['effects'])->sum('amount'), 2), 'the effects add up to the variance');
        $this->assertSame('unmatched', $result['rows'][2]['status']);
        $this->assertSame([$absent->user->name], $result['only_in_imis']);

        $hr = $this->hr();
        $this->actingAs($hr)->get("/admin/hr/payroll/runs/{$run->id}/reconciliation")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/HR/Payroll/Reconciliation')->where('result', null));
        $this->actingAs($hr)->post("/admin/hr/payroll/runs/{$run->id}/reconciliation", [])->assertSessionHasErrors('file');
        $this->actingAs(User::factory()->create())->get("/admin/hr/payroll/runs/{$run->id}/reconciliation")->assertForbidden();
    }

    public function test_an_employee_requests_a_payslip_the_head_of_hrd_approves_and_then_they_can_print_it(): void
    {
        Notification::fake();
        $employee = $this->staff('Administrative Officer IV', 15);
        $chief = $this->staff('Chief Personnel Specialist (Chief Human Resource Specialist)', 24);
        $run = $this->payroll('2026-10');
        $entry = $run->entries()->where('employee_id', $employee->id)->sole();

        // Not before the payroll is final.
        $this->actingAs($employee->user)->post('/my/payslips', ['payroll_entry_id' => $entry->id])->assertSessionHasErrors('payroll_entry_id');
        $this->finalizeRun($run, $this->hr());

        $this->actingAs($employee->user)->post('/my/payslips', ['payroll_entry_id' => $entry->id, 'purpose' => 'Bank loan'])->assertRedirect();
        $request = PayslipRequest::query()->sole();
        $this->assertSame(PayslipRequestStatus::Pending, $request->status);
        Notification::assertSentTo($chief->user, HrUpdate::class);
        $this->actingAs($employee->user)->get("/payslips/{$entry->id}")->assertForbidden();

        // Only the head of HRD decides; never the requester.
        $this->actingAs($employee->user)->post("/payslips/approvals/{$request->id}", ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($this->staff('Administrative Officer IV', 15)->user)->post("/payslips/approvals/{$request->id}", ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($chief->user)->post("/payslips/approvals/{$request->id}", ['decision' => 'approved'])->assertRedirect();

        $this->assertTrue($request->fresh()->isApproved());
        Notification::assertSentTo($employee->user, HrUpdate::class);
        $this->actingAs($employee->user)->get("/payslips/{$entry->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('HR/PayslipPrint')->where('entry.net_pay', 28350)->where('request.approved_by', $chief->user->name));

        // Someone else's payslip stays closed, and payroll staff opening it is audited.
        $this->actingAs($chief->user)->get("/payslips/{$entry->id}")->assertForbidden();
        $this->actingAs($this->userWith(['payroll.view']))->get("/payslips/{$entry->id}")->assertOk();
        $this->assertTrue(AuditLog::query()->where('event', AuditEvent::PayslipViewed->value)->exists());

        // One open request per month.
        $this->actingAs($employee->user)->post('/my/payslips', ['payroll_entry_id' => $entry->id])->assertSessionHasErrors('payroll_entry_id');
    }

    public function test_a_designated_head_of_hrd_decides_for_the_chief_and_a_rejection_needs_remarks(): void
    {
        Notification::fake();
        $employee = $this->staff('Administrative Officer IV', 15);
        $chief = $this->staff('Chief Personnel Specialist (Chief Human Resource Specialist)', 24);
        $oic = $this->staff('Administrative Officer IV', 15);
        EmployeeAssignment::query()->forceCreate([
            'employee_id' => $oic->id, 'kind' => 'designation', 'as_head' => true, 'to_unit_id' => $this->hrd->id,
            'effective_date' => '2026-10-01', 'end_date' => '2026-10-31',
        ]);
        $run = $this->payroll('2026-10');
        $this->finalizeRun($run, $this->hr());
        $entry = $run->entries()->where('employee_id', $employee->id)->sole();
        $this->actingAs($employee->user)->post('/my/payslips', ['payroll_entry_id' => $entry->id]);
        $request = PayslipRequest::query()->sole();

        $this->actingAs($oic->user)->get('/payslips/approvals')->assertOk()->assertInertia(fn (Assert $page) => $page->has('requests', 1));
        $this->actingAs($oic->user)->post("/payslips/approvals/{$request->id}", ['decision' => 'rejected'])->assertSessionHasErrors('remarks');
        $this->actingAs($oic->user)->post("/payslips/approvals/{$request->id}", ['decision' => 'rejected', 'remarks' => 'Wrong month'])->assertRedirect();

        $request->refresh();
        $this->assertSame(PayslipRequestStatus::Rejected, $request->status);
        $this->assertSame($chief->user_id, $request->acting_for_id);

        // A rejected month can be asked for again, and a pending one cancelled.
        $this->actingAs($employee->user)->post('/my/payslips', ['payroll_entry_id' => $entry->id])->assertRedirect();
        $again = PayslipRequest::query()->where('status', 'pending')->sole();
        $this->actingAs($employee->user)->post("/my/payslips/{$again->id}/cancel")->assertRedirect();
        $this->assertSame(PayslipRequestStatus::Cancelled, $again->fresh()->status);
    }

    private function payroll(string $month): PayrollRun
    {
        return app(Payrolls::class)->create($month, null, $this->hr());
    }

    /** An employee holding a complete, priced plantilla period at HRD. */
    private function staff(string $title, int $grade): Employee
    {
        $employee = Employee::factory()->create();
        $this->appoint($employee, $title, $grade);

        return $employee;
    }

    private function appoint(Employee $employee, string $title, int $grade): void
    {
        $item = PlantillaItem::query()->create(['position_title' => $title, 'salary_grade' => $grade, 'organizational_unit_id' => $this->hrd->id]);
        (new PlantillaAppointment(['step' => 1, 'status' => 'permanent', 'nature' => 'original', 'date_from' => '2020-01-01']))
            ->forceFill(['plantilla_item_id' => $item->id, 'employee_id' => $employee->id])->save();
    }

    private function profileItem(Employee $employee, string $code, float $amount): void
    {
        $employee->payItems()->create([
            'pay_component_id' => PayComponent::query()->where('code', $code)->value('id'),
            'amount' => $amount,
            'effective_from' => '2026-01-01',
        ]);
    }

    private function loan(Employee $employee, float $total, float $amortization, float $paidBefore = 0): EmployeeLoan
    {
        return $employee->loans()->create([
            'pay_component_id' => PayComponent::query()->where('code', 'GSIS-CONSO')->value('id'),
            'principal' => $total,
            'total_payable' => $total,
            'monthly_amortization' => $amortization,
            'start_month' => '2026-01-01',
            'paid_before' => $paidBefore,
        ]);
    }

    /** HRD submits, Accounting returns it, HRD finalizes. */
    private function finalizeRun(PayrollRun $run, User $hr): void
    {
        $payrolls = app(Payrolls::class);
        if ($run->fresh()->status->value === 'draft') {
            $payrolls->submitToAccounting($run, $hr);
            $payrolls->returnToHrd($run, $hr);
        }
        $payrolls->finalize($run, $hr);
    }

    private function hr(): User
    {
        return $this->userWith(['payroll.view', 'payroll.manage']);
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
