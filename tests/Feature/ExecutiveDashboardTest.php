<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Employee;
use App\Models\ExecutiveSnapshot;
use App\Models\ExecutiveTarget;
use App\Models\LeaveApplication;
use App\Models\LeaveType;
use App\Models\PayrollRun;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\ExecutiveAlert;
use App\Notifications\ExecutiveDigest;
use App\Support\Executive\MetricAlerts;
use App\Support\Executive\MetricCollector;
use App\Support\Executive\Sources\MetricSource;
use App\Support\Settings\SettingRegistry;
use Database\Seeders\HrRoleSeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Exec-1 to Exec-3: the Executive Dashboard — collecting figures into
 * snapshots, connected systems' summary feeds, targets, alerts, the
 * weekly summary, and who may see and change what.
 */
class ExecutiveDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SettingRegistry::sync();
    }

    public function test_only_executive_viewers_open_the_dashboard(): void
    {
        $this->actingAs(User::factory()->create())->get('/executive')->assertForbidden();
        $this->actingAs(User::factory()->create())->get('/executive/print')->assertForbidden();

        app(MetricCollector::class)->collect();

        $this->actingAs($this->userWith(['executive.view']))->get('/executive')->assertInertia(fn (Assert $page) => $page
            ->component('Executive/Dashboard')
            ->where('canManage', false)
            ->where('dashboard.systems.0.key', 'imis')
            ->where('dashboard.sections', fn ($sections) => collect($sections)->pluck('key')->all() === ['hr', 'leave', 'attendance', 'ld', 'payroll']
                && collect($sections)->every(fn ($section) => $section['state'] === 'ok')));

        $this->actingAs($this->userWith(['executive.view']))->get('/executive/print')->assertInertia(fn (Assert $page) => $page->component('Executive/Print'));
    }

    public function test_imis_health_and_usage_are_only_for_those_who_manage_the_dashboard(): void
    {
        app(MetricCollector::class)->collect();

        $this->actingAs($this->userWith(['executive.view', 'executive.manage']))->get('/executive')->assertInertia(fn (Assert $page) => $page
            ->where('dashboard.sections', fn ($sections) => collect($sections)->pluck('key')->all() === ['hr', 'leave', 'attendance', 'ld', 'payroll', 'portal', 'imis']
                && collect($sections)->where('technical', true)->pluck('key')->all() === ['portal', 'imis']));
    }

    public function test_a_failed_collection_shows_its_reason_only_to_those_who_manage_the_dashboard(): void
    {
        ExecutiveSnapshot::query()->create(['source' => 'hr', 'collected_at' => now(), 'status' => 'failed', 'error' => 'SQLSTATE[HY000] secret detail', 'metrics' => []]);

        $error = fn (User $user) => collect($this->actingAs($user)->get('/executive')->viewData('page')['props']['dashboard']['sections'])->firstWhere('key', 'hr')['error'];

        $this->assertSame('The latest figures could not be received.', $error($this->userWith(['executive.view'])));
        $this->assertSame('SQLSTATE[HY000] secret detail', $error($this->userWith(['executive.view', 'executive.manage'])));
    }

    public function test_figures_not_updating_is_never_a_notification(): void
    {
        Notification::fake();
        $this->userWith(['executive.view', 'executive.manage']);
        $collector = app(MetricCollector::class);

        foreach (['imis', 'hr'] as $key) {
            $source = collect($collector->modules())->first(fn (MetricSource $source) => $source->key() === $key);
            $ok = ExecutiveSnapshot::query()->create(['source' => $key, 'collected_at' => now()->subHour(), 'status' => 'ok', 'metrics' => []]);
            $failed = ExecutiveSnapshot::query()->create(['source' => $key, 'collected_at' => now(), 'status' => 'failed', 'error' => 'boom', 'metrics' => []]);
            app(MetricAlerts::class)->compare($source, $ok, $failed, collect());
            app(MetricAlerts::class)->compare($source, $failed, ExecutiveSnapshot::query()->create(['source' => $key, 'collected_at' => now(), 'status' => 'ok', 'metrics' => []]), collect());
        }

        Notification::assertNothingSent();
    }

    public function test_falling_behind_alerts_viewers_once(): void
    {
        Notification::fake();
        $viewer = $this->userWith(['executive.view']);
        ExecutiveTarget::query()->create(['metric' => 'test/score', 'target' => 90, 'direction' => 'higher', 'tolerance' => 10]);
        $collector = app(MetricCollector::class);

        $collector->collectSource($this->source(95));
        $collector->collectSource($this->source(50));
        $collector->collectSource($this->source(40));

        Notification::assertSentToTimes($viewer, ExecutiveAlert::class, 1);
    }

    public function test_alerts_can_be_turned_off(): void
    {
        Notification::fake();
        $viewer = $this->userWith(['executive.view']);
        $this->set('executive_alerts', false);
        ExecutiveTarget::query()->create(['metric' => 'test/score', 'target' => 90, 'direction' => 'higher', 'tolerance' => 10]);

        app(MetricCollector::class)->collectSource($this->source(10));

        Notification::assertNotSentTo($viewer, ExecutiveAlert::class);
    }

    public function test_history_is_thinned_to_one_snapshot_a_day(): void
    {
        foreach ([now()->subDays(5)->setTime(8, 0), now()->subDays(5)->setTime(9, 0), now()->subDays(5)->setTime(10, 0), now()->subHour(), now()] as $at) {
            ExecutiveSnapshot::query()->create(['source' => 'hr', 'collected_at' => $at, 'status' => 'ok', 'metrics' => []]);
        }

        app(MetricCollector::class)->prune();

        $this->assertSame(3, ExecutiveSnapshot::query()->count());
    }

    public function test_the_weekly_summary_is_sent_only_when_turned_on(): void
    {
        Notification::fake();
        $viewer = $this->userWith(['executive.view']);

        $this->artisan('imis:executive-digest')->assertSuccessful();
        Notification::assertNotSentTo($viewer, ExecutiveDigest::class);

        $this->set('executive_weekly_digest', true);
        $this->artisan('imis:executive-digest')->assertSuccessful();
        Notification::assertSentTo($viewer, ExecutiveDigest::class, fn (ExecutiveDigest $digest) => ! in_array('mail', $digest->via($viewer), true));

        // Email only reaches those who turned it on in their notification settings.
        $viewer->forceFill(['notification_preferences' => ['executive_digest' => ['email' => true]]])->save();
        Notification::assertSentTo($viewer, ExecutiveDigest::class, fn (ExecutiveDigest $digest) => in_array('mail', $digest->via($viewer), true)
            && collect($digest->toMail($viewer)->introLines)->contains(fn ($line) => str_contains($line, 'systems')));
    }

    public function test_the_figures_top_management_asked_for_are_collected(): void
    {
        $this->travelTo('2026-06-15 09:00:00');
        $this->seed(LeaveTypeSeeder::class);
        $employee = Employee::factory()->create();
        LeaveApplication::query()->create([
            'employee_id' => $employee->id,
            'leave_type_id' => LeaveType::query()->where('code', 'VL')->sole()->id,
            'date_from' => '2026-06-22', 'date_to' => '2026-06-22', 'days' => 1,
            'status' => 'for_review', 'submitted_at' => now()->subDays(6),
        ]);
        PayrollRun::query()->create(['year' => 2026, 'month' => 6, 'status' => 'with_accounting']);

        $figure = fn (string $source, string $key) => collect(app(MetricCollector::class)->modules())
            ->first(fn (MetricSource $module) => $module->key() === $source)
            ? collect(collect(app(MetricCollector::class)->modules())->first(fn (MetricSource $module) => $module->key() === $source)->collect())->firstWhere('key', $key)
            : null;

        $this->assertEquals(6, $figure('leave', 'leave.longest_wait')['value']);
        $this->assertSame(50, $figure('payroll', 'payroll.progress')['value']);
        $this->assertSame(0.0, (float) $figure('attendance', 'attendance.absences')['value']);
    }

    public function test_systems_are_asked_together_and_one_being_down_does_not_stop_the_others(): void
    {
        $up = $this->connectedSystem();
        $down = Application::factory()->create(['name' => 'ETTS']);
        $down->forceFill(['feed_url' => 'https://etts.test/api/imis/summary', 'feed_key' => 'another-key'])->save();

        Http::fake([
            'proctad.test/*' => Http::response($this->feed([['key' => 'a.b', 'label' => 'A', 'value' => 3]])),
            'etts.test/*' => Http::failedConnection(),
        ]);

        app(MetricCollector::class)->collect();

        $this->assertSame('ok', ExecutiveSnapshot::query()->where('source', "system:{$up->id}")->sole()->status);
        $this->assertSame('failed', ExecutiveSnapshot::query()->where('source', "system:{$down->id}")->sole()->status);
    }

    public function test_the_collect_command_runs_every_source(): void
    {
        $this->artisan('imis:collect-metrics')->assertSuccessful();

        $this->assertSame(7, ExecutiveSnapshot::query()->where('status', 'ok')->count());
    }

    public function test_top_management_gets_the_dashboard(): void
    {
        $this->seed([RolePermissionSeeder::class, HrRoleSeeder::class]);

        $this->assertTrue(Role::query()->where('name', 'top-management')->sole()->permissions->contains('name', 'executive.view'));
    }

    private function connectedSystem(): Application
    {
        $system = Application::factory()->create(['name' => 'PROCTAD']);
        $system->forceFill(['feed_url' => 'https://proctad.test/api/imis/summary', 'feed_key' => 'secret-feed-key'])->save();

        return $system;
    }

    /**
     * @param  array<int, array<string, mixed>>  $metrics
     * @return array<string, mixed>
     */
    private function feed(array $metrics): array
    {
        return ['version' => 1, 'generated_at' => now()->toIso8601String(), 'metrics' => $metrics];
    }

    private function source(float $value): MetricSource
    {
        return new class($value) implements MetricSource
        {
            public function __construct(private readonly float $value) {}

            public function key(): string
            {
                return 'test';
            }

            public function label(): string
            {
                return 'Test';
            }

            public function kind(): string
            {
                return 'module';
            }

            public function collect(): array
            {
                return [['key' => 'score', 'label' => 'Score', 'value' => $this->value, 'unit' => 'percent']];
            }
        };
    }

    private function set(string $key, mixed $value): void
    {
        $setting = Setting::query()->where('key', $key)->firstOrFail();
        $setting->value = $setting->type->serialize($value);
        $setting->save();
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
