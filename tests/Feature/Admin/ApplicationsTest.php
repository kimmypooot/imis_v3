<?php

namespace Tests\Feature\Admin;

use App\Models\Application;
use App\Models\OrganizationalUnit;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApplicationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Migrations register real hub systems (e.g. TIMS); these tests count their own.
        Application::query()->delete();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/admin/applications')->assertRedirect('/login');
    }

    public function test_unauthorized_user_cannot_view_the_index(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/admin/applications')->assertForbidden();
    }

    public function test_authorized_user_can_view_the_index(): void
    {
        $user = $this->userWithPermission('applications.view');
        Application::factory()->create(['name' => 'Listed System']);

        $response = $this->actingAs($user)->get('/admin/applications');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Admin/Applications/Index')
            ->has('applications', 1));
    }

    public function test_index_supports_searching_by_name(): void
    {
        $user = $this->userWithPermission('applications.view');
        Application::factory()->create(['name' => 'Findable System']);
        Application::factory()->create(['name' => 'Something Else']);

        $response = $this->actingAs($user)->get('/admin/applications?search=Findable');

        $response->assertInertia(fn ($page) => $page
            ->has('applications', 1)
            ->where('applications.0.name', 'Findable System'));
    }

    public function test_index_supports_filtering_by_status(): void
    {
        $user = $this->userWithPermission('applications.view');
        Application::factory()->create();
        Application::factory()->inactive()->create();

        $response = $this->actingAs($user)->get('/admin/applications?status=inactive');

        $response->assertInertia(fn ($page) => $page->has('applications', 1));
    }

    public function test_index_supports_filtering_by_organizational_unit(): void
    {
        $user = $this->userWithPermission('applications.view');
        $unit = OrganizationalUnit::factory()->create();
        Application::factory()->create(['organizational_unit_id' => $unit->id]);
        Application::factory()->create();

        $response = $this->actingAs($user)->get("/admin/applications?organizational_unit_id={$unit->id}");

        $response->assertInertia(fn ($page) => $page->has('applications', 1));
    }

    public function test_lifecycle_dates_can_be_set_cleared_and_must_be_dates(): void
    {
        $user = $this->userWithPermission('applications.update');
        $application = Application::factory()->create();
        $save = fn (array $dates) => $this->actingAs($user)->put("/admin/applications/{$application->id}", [
            'name' => $application->name, 'status' => 'active', 'visibility' => 'authenticated', 'sort_order' => 0, ...$dates,
        ]);

        $save(['new_until' => '2027-01-31', 'retires_on' => '2027-12-31'])->assertSessionHasNoErrors();
        $this->assertSame('2027-01-31', $application->refresh()->new_until->toDateString());
        $this->assertSame('2027-12-31', $application->retires_on->toDateString());

        $save(['new_until' => 'soon', 'retires_on' => 'later'])->assertSessionHasErrors(['new_until', 'retires_on']);

        $save(['new_until' => '', 'retires_on' => ''])->assertSessionHasNoErrors();
        $this->assertNull($application->refresh()->new_until);
        $this->assertNull($application->retires_on);
    }

    public function test_unauthorized_user_cannot_create_an_application(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/admin/applications', [
            'name' => 'New System',
            'status' => 'active',
            'visibility' => 'authenticated',
            'sort_order' => 0,
        ])->assertForbidden();

        $this->assertDatabaseMissing('applications', ['name' => 'New System']);
    }

    public function test_authorized_user_can_create_an_application(): void
    {
        $user = $this->userWithPermission('applications.create');
        $unit = OrganizationalUnit::factory()->create();

        $response = $this->actingAs($user)->post('/admin/applications', [
            'name' => 'New System',
            'short_name' => 'NS',
            'organizational_unit_id' => $unit->id,
            'description' => 'A demonstration system.',
            'icon' => 'grid',
            'category' => 'records',
            'url' => 'https://example.test/system',
            'external' => true,
            'status' => 'active',
            'visibility' => 'authenticated',
            'featured' => true,
            'sort_order' => 3,
        ]);

        $response->assertRedirect()->assertSessionHas('status');
        $this->assertDatabaseHas('applications', [
            'name' => 'New System',
            'organizational_unit_id' => $unit->id,
            'featured' => true,
        ]);
    }

    public function test_required_fields_are_validated_on_create(): void
    {
        $user = $this->userWithPermission('applications.create');

        $response = $this->actingAs($user)->post('/admin/applications', []);

        $response->assertSessionHasErrors(['name', 'status', 'visibility', 'sort_order']);
    }

    public function test_invalid_url_is_rejected(): void
    {
        $user = $this->userWithPermission('applications.create');

        $response = $this->actingAs($user)->post('/admin/applications', [
            'name' => 'URL System',
            'status' => 'active',
            'visibility' => 'authenticated',
            'sort_order' => 0,
            'url' => 'not-a-url',
        ]);

        $response->assertSessionHasErrors('url');
    }

    public function test_non_http_url_scheme_is_rejected(): void
    {
        $user = $this->userWithPermission('applications.create');

        $response = $this->actingAs($user)->post('/admin/applications', [
            'name' => 'Scheme System',
            'status' => 'active',
            'visibility' => 'authenticated',
            'sort_order' => 0,
            'url' => 'javascript:alert(1)',
        ]);

        $response->assertSessionHasErrors('url');
    }

    public function test_mass_assignment_cannot_set_unlisted_attributes(): void
    {
        $user = $this->userWithPermission('applications.create');

        $this->actingAs($user)->post('/admin/applications', [
            'name' => 'Mass Assignment System',
            'status' => 'active',
            'visibility' => 'authenticated',
            'sort_order' => 0,
            'id' => 999999,
        ]);

        $application = Application::where('name', 'Mass Assignment System')->firstOrFail();
        $this->assertNotSame(999999, $application->id);
    }

    public function test_unauthorized_user_cannot_update_an_application(): void
    {
        $user = User::factory()->create();
        $application = Application::factory()->create();

        $this->actingAs($user)->put("/admin/applications/{$application->id}", [
            'name' => 'Renamed',
            'status' => 'active',
            'visibility' => 'authenticated',
            'sort_order' => 0,
        ])->assertForbidden();

        $this->assertDatabaseMissing('applications', ['name' => 'Renamed']);
    }

    public function test_authorized_user_can_update_an_application(): void
    {
        $user = $this->userWithPermission('applications.update');
        $application = Application::factory()->create();

        $response = $this->actingAs($user)->put("/admin/applications/{$application->id}", [
            'name' => 'Updated Name',
            'status' => 'active',
            'visibility' => 'authenticated',
            'sort_order' => 0,
        ]);

        $response->assertRedirect()->assertSessionHas('status');
        $this->assertDatabaseHas('applications', ['id' => $application->id, 'name' => 'Updated Name']);
    }

    public function test_unauthorized_user_cannot_change_status(): void
    {
        $user = $this->userWithPermission('applications.update');
        $application = Application::factory()->create();

        $this->actingAs($user)->patch("/admin/applications/{$application->id}/status", [
            'status' => 'inactive',
        ])->assertForbidden();

        $this->assertSame('active', $application->fresh()->status->value);
    }

    public function test_authorized_user_can_deactivate_and_reactivate_an_application(): void
    {
        $user = $this->userWithPermission('applications.archive');
        $application = Application::factory()->create();

        $this->actingAs($user)
            ->patch("/admin/applications/{$application->id}/status", ['status' => 'inactive'])
            ->assertRedirect()->assertSessionHas('status');

        $this->assertSame('inactive', $application->fresh()->status->value);

        $this->actingAs($user)
            ->patch("/admin/applications/{$application->id}/status", ['status' => 'active'])
            ->assertRedirect()->assertSessionHas('status');

        $this->assertSame('active', $application->fresh()->status->value);
    }

    public function test_invalid_application_returns_404_for_edit(): void
    {
        $user = $this->userWithPermission('applications.update');

        $this->actingAs($user)->put('/admin/applications/999999', [])->assertNotFound();
    }

    public function test_super_admin_saves_database_settings(): void
    {
        $user = $this->userWithPermissions(['applications.update', 'hub_links.sync']);
        $application = Application::factory()->create();

        $this->actingAs($user)->put("/admin/applications/{$application->id}", [
            ...$this->updatePayload(),
            'database_name' => 'etts',
            'database_username' => 'etts_user',
            'database_password' => 's3cret',
        ])->assertSessionHasNoErrors();

        $application->refresh();
        $this->assertSame('etts', $application->database_name);
        $this->assertSame('etts_user', $application->database_username);
        $this->assertSame('s3cret', $application->database_password);

        // A blank password field keeps it; the clear switch removes it.
        $this->actingAs($user)->put("/admin/applications/{$application->id}", [...$this->updatePayload(), 'database_name' => 'etts', 'database_password' => '']);
        $this->assertSame('s3cret', $application->fresh()->database_password);
        $this->actingAs($user)->put("/admin/applications/{$application->id}", [...$this->updatePayload(), 'database_name' => 'etts', 'database_password_clear' => true]);
        $this->assertNull($application->fresh()->database_password);
    }

    public function test_database_name_cannot_be_imis_own_database(): void
    {
        $user = $this->userWithPermissions(['applications.update', 'hub_links.sync']);
        $application = Application::factory()->create();
        config(['database.connections.'.config('database.default').'.database' => 'csc_ro8_imis']);

        $this->actingAs($user)->put("/admin/applications/{$application->id}", [...$this->updatePayload(), 'database_name' => 'csc_ro8_imis'])
            ->assertSessionHasErrors('database_name');
        $this->actingAs($user)->put("/admin/applications/{$application->id}", [...$this->updatePayload(), 'database_name' => 'etts; drop'])
            ->assertSessionHasErrors('database_name');
    }

    public function test_database_password_is_never_sent_to_the_page(): void
    {
        $user = $this->userWithPermissions(['applications.view', 'hub_links.sync']);
        $application = Application::factory()->create(['database_name' => 'etts']);
        $application->setDatabasePassword('s3cret');
        $application->save();

        $response = $this->actingAs($user)->get('/admin/applications');

        $response->assertInertia(fn ($page) => $page
            ->where('applications.0.has_database_password', true)
            ->where('applications.0.database_name', 'etts'));
        $this->assertStringNotContainsString('s3cret', $response->getContent());
        $this->assertStringNotContainsString('database_password&quot;', $response->getContent());
    }

    public function test_database_fields_need_hub_links_sync(): void
    {
        $user = $this->userWithPermissions(['applications.view', 'applications.update']);
        $application = Application::factory()->create(['database_name' => 'etts']);

        $this->actingAs($user)->put("/admin/applications/{$application->id}", [...$this->updatePayload(), 'database_name' => 'other'])
            ->assertSessionHasErrors('database_name');
        // The form sends empty database fields for people without the permission; they change nothing.
        $this->actingAs($user)->put("/admin/applications/{$application->id}", [...$this->updatePayload(), 'database_name' => null])
            ->assertSessionHasNoErrors();
        $this->assertSame('etts', $application->fresh()->database_name);
        $this->actingAs($user)->get('/admin/applications')
            ->assertInertia(fn ($page) => $page->missing('applications.0.database_name'));
    }

    /** @return array<string, mixed> */
    private function updatePayload(): array
    {
        return ['name' => 'Updated Name', 'status' => 'active', 'visibility' => 'authenticated', 'sort_order' => 0];
    }

    /** @param  list<string>  $permissions */
    private function userWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();
        $role = Role::factory()->create();
        foreach ($permissions as $permission) {
            $role->permissions()->attach(Permission::query()->firstOrCreate(['name' => $permission], ['display_name' => $permission]));
        }
        $user->roles()->attach($role);

        return $user;
    }

    private function userWithPermission(string $permission): User
    {
        $user = User::factory()->create();
        $role = Role::factory()->create();
        $role->permissions()->attach(
            Permission::query()->firstOrCreate(['name' => $permission], ['display_name' => $permission]),
        );
        $user->roles()->attach($role);

        return $user;
    }
}
