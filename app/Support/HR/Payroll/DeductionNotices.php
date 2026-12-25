<?php

namespace App\Support\HR\Payroll;

use App\Models\EmployeeLoan;
use App\Models\PayrollEntry;
use App\Models\PayrollRun;
use App\Notifications\HrUpdate;
use App\Support\Notifications\NotificationTemplates;
use App\Support\Settings\Settings;
use Illuminate\Support\Facades\Cache;

/**
 * HR-8: tells employees, under the bell, what happens to their recurring
 * deductions: assigned, changed, suspended, resumed, cancelled, on a
 * finalized payslip, nearly done, and done. Every notice points to
 * "My Earnings & Deductions". Amounts are left out of the text on purpose:
 * the page shows them to the employee alone. None are sent while payroll is
 * closed to employees (`payroll_self_service`).
 */
class DeductionNotices
{
    private const URL = '/my/earnings';

    public function __construct(private readonly Loans $loans) {}

    public function assigned(EmployeeLoan $loan): void
    {
        $this->send($loan, 'deduction_added', ['deduction' => $this->name($loan), 'start_month' => $loan->start_month->format('F Y')]);
    }

    public function amountChanged(EmployeeLoan $loan): void
    {
        $this->send($loan, 'deduction_amount_changed', ['deduction' => $this->name($loan)]);
    }

    public function suspended(EmployeeLoan $loan): void
    {
        $this->send($loan, 'deduction_suspended', ['deduction' => $this->name($loan)]);
    }

    public function resumed(EmployeeLoan $loan): void
    {
        $this->send($loan, 'deduction_resumed', ['deduction' => $this->name($loan)]);
    }

    public function cancelled(EmployeeLoan $loan): void
    {
        $this->send($loan, 'deduction_cancelled', ['deduction' => $this->name($loan)]);
    }

    /**
     * A payroll was finalized: tell each person whose payslip carries a
     * recurring deduction, and those whose loan it settled.
     */
    public function afterFinalize(PayrollRun $run): void
    {
        if (! Settings::get('payroll_self_service')) {
            return;
        }

        $run->entries()->whereNull('cancelled_at')
            ->whereHas('lines', fn ($query) => $query->whereNotNull('employee_loan_id'))
            ->with(['lines' => fn ($query) => $query->whereNotNull('employee_loan_id'), 'employee.user'])
            ->get()
            ->each(function (PayrollEntry $entry) use ($run) {
                $entry->employee->user->notify(new HrUpdate(...NotificationTemplates::render('deduction_on_payslip', ['period' => $run->period]), url: self::URL));

                EmployeeLoan::query()->with('component')->whereIn('id', $entry->lines->pluck('employee_loan_id'))->get()
                    ->each(function (EmployeeLoan $loan) {
                        if ($this->loans->balance($loan) <= 0) {
                            $this->send($loan, 'deduction_completed', ['deduction' => $this->name($loan)]);
                        }
                    });
            });
    }

    /**
     * Once per loan and months-left, for loans about to finish.
     * Returns whether a notice went out.
     */
    public function endingSoon(EmployeeLoan $loan, int $monthsLeft): bool
    {
        // Checked before the cache key, so the notice still goes out once payroll opens.
        if (! Settings::get('payroll_self_service') || ! Cache::add("deduction-ending:{$loan->id}:{$monthsLeft}", true, now()->addDays(45))) {
            return false;
        }

        $this->send($loan, 'deduction_nearly_completed', [
            'deduction' => $this->name($loan),
            'deductions_left' => $monthsLeft.' '.($monthsLeft === 1 ? 'deduction' : 'deductions'),
        ]);

        return true;
    }

    /**
     * @param  array<string, string>  $values
     */
    private function send(EmployeeLoan $loan, string $template, array $values): void
    {
        if (! Settings::get('payroll_self_service')) {
            return;
        }

        $loan->loadMissing('employee.user');
        $loan->employee->user->notify(new HrUpdate(...NotificationTemplates::render($template, $values), url: self::URL));
    }

    private function name(EmployeeLoan $loan): string
    {
        $loan->loadMissing('component');

        return $loan->component->name.($loan->reference ? " ({$loan->reference})" : '');
    }
}
