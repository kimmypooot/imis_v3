<?php

namespace App\Support\HR;

use App\Console\Commands\RetireLegacyHr;
use App\Enums\EmploymentStatus;
use App\Enums\PermissionName;
use App\Enums\Status;
use App\Models\Application;
use App\Models\Employee;
use App\Models\SalarySchedule;
use App\Models\User;
use App\Support\HR\Leave\HolidayCalendar;
use App\Support\HR\Leave\Supervisors;
use Illuminate\Database\Eloquent\Builder;

/**
 * HR-7: what still stands between HR and switching off the legacy
 * LMS and ldms — counts only (no names), each with where to fix it. A
 * check is "ok", "warn" (worth fixing, not blocking) or "todo". Importing
 * the legacy LMS leave data was dropped from the plan (user, 2026-11-29),
 * so it and the legacy-database check are no longer listed.
 */
class CutoverReadiness
{
    /**
     * @return array<int, array{group: string, label: string, status: string, detail: string, href: ?string}>
     */
    public function checks(): array
    {
        $staff = fn (): Builder => Employee::query()->whereNull('separation_date');
        $activeUsers = User::query()->where('status', 'active');

        $checks = [];
        $add = function (string $group, string $label, bool $ok, string $detail, ?string $href = null, bool $blocking = true) use (&$checks) {
            $checks[] = ['group' => $group, 'label' => $label, 'status' => $ok ? 'ok' : ($blocking ? 'todo' : 'warn'), 'detail' => $detail, 'href' => $href];
        };

        // People.
        $withoutRecord = (clone $activeUsers)->whereDoesntHave('employee')->count();
        $add('People', 'Every active account has an employee record', $withoutRecord === 0,
            $withoutRecord ? "{$withoutRecord} active account(s) without one" : 'All set', '/admin/hr/employees');

        $unlinked = $staff()->whereHas('user', fn ($query) => $query->whereNull('legacy_id'))->count();
        $add('People', 'Staff are linked to their legacy accounts (for the imports)', $unlinked === 0,
            $unlinked ? "{$unlinked} not linked — run imis:import-legacy" : 'All linked', null, false);

        $noStatus = $staff()->where(fn ($query) => $query->whereNull('employment_status')->orWhere('employment_status', ''))->count();
        $add('People', 'Employment status is set', $noStatus === 0, $noStatus ? "{$noStatus} not set" : 'All set', '/admin/hr/employees');

        $noStart = $staff()->whereNull('original_appointment_date')->count();
        $add('People', 'First day in service is recorded (leave eligibility)', $noStart === 0,
            $noStart ? "{$noStart} missing" : 'All recorded', '/admin/hr/employees', false);

        // Plantilla and Service Record.
        $plantilla = array_map(fn (EmploymentStatus $status) => $status->value, EmploymentStatus::onPlantilla());
        $offItem = $staff()->whereIn('employment_status', $plantilla)
            ->whereDoesntHave('plantillaAppointments', fn ($query) => $query->whereNull('date_to'))->count();
        $add('Plantilla', 'Plantilla staff hold a current item', $offItem === 0,
            $offItem ? "{$offItem} permanent/temporary/coterminous staff without one" : 'All appointed', '/admin/hr/staffing');

        $schedule = SalarySchedule::query()->inForceOn(today())->exists();
        $add('Plantilla', 'A salary schedule is in force today', $schedule, $schedule ? 'Yes' : 'None in force', '/admin/hr/salary-schedules');

        $officer = filled(app(CertifyingOfficer::class)->current()['name']);
        $add('Plantilla', 'Service Record certifying officer is set', $officer, $officer ? 'Set' : 'Not Set', '/admin/hr/settings', false);

        // Leave.
        // Contract of Service and Job Order workers earn none; a status not set yet still counts.
        $noCredits = $staff()->whereDoesntHave('leaveLedger')
            ->where(fn (Builder $query) => $query->whereNull('employment_status')
                ->orWhereNotIn('employment_status', [EmploymentStatus::ContractOfService->value, EmploymentStatus::JobOrder->value]))->count();
        $add('Leave', 'Everyone who earns leave has credits (imported or opening balance)', $noCredits === 0,
            $noCredits ? "{$noCredits} with an empty leave card" : 'All have credits', '/admin/hr/leave');

        $holidays = app(HolidayCalendar::class)->between(today()->startOfYear(), today()->endOfYear())->count();
        $add('Leave', 'This year\'s holidays are entered', $holidays > 0, $holidays ? "{$holidays} entered" : 'None for '.today()->year, '/admin/hr/leave/holidays');

        $supervisors = app(Supervisors::class);
        $noSupervisor = $staff()->with(['user.organizationalUnit', 'immediateSupervisor'])->get()->filter(fn (Employee $employee) => $supervisors->for($employee)['source'] === null)->count();
        $add('Leave', 'Staff have an immediate supervisor (leave recommendation)', $noSupervisor === 0,
            $noSupervisor ? "{$noSupervisor} without one (their leave goes straight to HR)" : 'All set', '/admin/hr/leave', false);

        foreach ([PermissionName::LeaveCertify->value => 'Someone can certify leave credits (HR)', PermissionName::LeaveApprove->value => 'Someone can approve leave (Head of Agency)'] as $permission => $label) {
            $count = (clone $activeUsers)->whereHas('activeRoles.permissions', fn ($query) => $query->where('name', $permission))->count();
            $add('Leave', $label, $count > 0, $count ? "{$count} account(s)" : "No active account has {$permission}", '/roles');
        }

        // Cutover.
        $launchers = Application::query()->whereIn('short_name', RetireLegacyHr::SYSTEMS)->where('status', Status::Active)->pluck('short_name');
        $add('Cutover', 'Legacy LMS and ldms launchers retired', $launchers->isEmpty(),
            $launchers->isEmpty() ? 'Retired' : 'Still on the portal: '.$launchers->implode(', ').' — run imis:retire-legacy-hr last', '/admin/applications', false);

        return $checks;
    }
}
