<?php

namespace Tests\Feature\Portal;

use App\Models\AuditLog;
use App\Models\DashboardTip;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\Portal\DashboardTips;
use App\Support\Settings\Settings;
use App\Support\Settings\SettingsSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The dashboard's Tip card: tips only where they apply, closed for good by
 * the person, reworded or switched off by the office.
 */
class DashboardTipsTest extends TestCase
{
    use RefreshDatabase;

    public function test_tips_only_show_to_the_people_they_apply_to(): void
    {
        Cache::forever(Settings::CACHE_KEY, [...Settings::all(), 'payroll_self_service' => true]);
        app(SettingsSnapshot::class)->values = null;

        $employee = Employee::factory()->create();
        $employeeTips = $this->keys($employee->user);
        $this->assertContains('payslip_request', $employeeTips);
        $this->assertContains('service_record', $employeeTips);
        $this->assertContains('dtr_missed_punch', $employeeTips);
        $this->assertNotContains('leave_progress', $employeeTips);
        $this->assertNotContains('pds_print', $employeeTips, 'Only once the PDS is started.');

        $account = User::factory()->create();
        $accountTips = $this->keys($account);
        $this->assertNotContains('payslip_request', $accountTips);
        $this->assertNotContains('service_record', $accountTips);
        $this->assertNotContains('wellness_leave', $accountTips);
        $this->assertContains('guide', $accountTips);
        $this->assertContains('go_to', $accountTips);

        // Once someone gets leave notifications by email, the email tip is gone.
        $this->assertContains('email_notifications', $accountTips);
        $account->forceFill(['notification_preferences' => ['leave' => ['email' => true]]])->save();
        $this->assertNotContains('email_notifications', $this->keys($account->fresh()));
    }

    public function test_the_list_starts_on_a_different_tip_each_day(): void
    {
        $user = User::factory()->create();
        $tips = new DashboardTips;

        $monday = array_column($tips->for($user, Carbon::parse('2026-12-07')), 'key');
        $tuesday = array_column($tips->for($user, Carbon::parse('2026-12-08')), 'key');

        $this->assertNotSame($monday[0], $tuesday[0]);
        $this->assertEqualsCanonicalizing($monday, $tuesday);
    }

    public function test_the_dashboard_loads_the_tips_and_a_closed_tip_never_comes_back(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->missing('tips')
            ->loadDeferredProps(fn (Assert $reload) => $reload->where('tips', fn ($tips) => collect($tips)->contains('key', 'appearance'))));

        $this->actingAs($user)->post('/dashboard/tips/appearance/dismiss')->assertNoContent();
        $this->actingAs($user)->post('/dashboard/tips/appearance/dismiss')->assertNoContent();
        $this->actingAs($user)->post('/dashboard/tips/no_such_tip/dismiss')->assertNotFound();

        $this->assertNotContains('appearance', $this->keys($user));
        $this->assertContains('appearance', $this->keys(User::factory()->create()));
    }

    public function test_the_office_rewords_or_switches_off_a_tip(): void
    {
        $admin = $this->userWith(['settings.view', 'settings.update']);
        $user = User::factory()->create();

        $this->actingAs($admin)->put('/admin/dashboard-tips/feedback', ['title' => 'Tell PALD what to fix', 'body' => 'Use My Feedback.', 'enabled' => true])
            ->assertSessionHasNoErrors();
        $feedback = collect((new DashboardTips)->for($user))->firstWhere('key', 'feedback');
        $this->assertSame(['Tell PALD what to fix', 'Use My Feedback.'], [$feedback['title'], $feedback['body']]);

        // Switched off, keeping the default wording stored as no change.
        $default = DashboardTips::DEFINITIONS['appearance'];
        $this->actingAs($admin)->put('/admin/dashboard-tips/appearance', ['title' => $default['title'], 'body' => $default['body'], 'enabled' => false]);
        $this->assertNotContains('appearance', $this->keys($user));
        $this->assertNull(DashboardTip::query()->where('key', 'appearance')->value('title'));
        $this->assertTrue(AuditLog::query()->where('event', 'setting.dashboard_tip_updated')->where('description', 'like', '%(switched off)%')->exists());

        $this->actingAs($admin)->delete('/admin/dashboard-tips/appearance')->assertRedirect();
        $this->assertContains('appearance', $this->keys($user));
    }

    public function test_viewers_see_the_tips_and_only_updaters_change_them(): void
    {
        $viewer = $this->userWith(['settings.view']);

        $this->actingAs($viewer)->get('/admin/dashboard-tips')->assertInertia(fn (Assert $page) => $page
            ->component('Admin/DashboardTips')
            ->has('tips', count(DashboardTips::DEFINITIONS))
            ->where('canUpdate', false));

        $this->actingAs($viewer)->put('/admin/dashboard-tips/feedback', ['title' => 'x', 'body' => 'y', 'enabled' => true])->assertForbidden();
        $this->actingAs($viewer)->delete('/admin/dashboard-tips/feedback')->assertForbidden();
        $this->actingAs(User::factory()->create())->get('/admin/dashboard-tips')->assertForbidden();
        $this->assertSame(0, DashboardTip::query()->count());
    }

    /**
     * @return list<string>
     */
    private function keys(User $user): array
    {
        return array_column((new DashboardTips)->for($user), 'key');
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
