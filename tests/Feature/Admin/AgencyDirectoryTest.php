<?php

namespace Tests\Feature\Admin;

use App\Enums\PermissionName;
use App\Enums\UnitType;
use App\Models\Agency;
use App\Models\OrganizationalUnit;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AgencyDirectoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(); // a dev server's public/hot makes Inertia ask for SSR
    }

    private function userWith(PermissionName ...$permissions): User
    {
        $role = Role::factory()->create();
        $role->permissions()->attach(collect($permissions)->map(
            fn ($p) => Permission::query()->firstOrCreate(['name' => $p->value], ['display_name' => $p->value])->id,
        ));

        $user = User::factory()->create();
        $user->roles()->attach($role);

        return $user;
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'organizational_unit_id' => OrganizationalUnit::factory()->create()->id,
            'sector' => 'LGU-City',
            'name' => 'City Government of Calbayog',
            'status' => 'active',
            'contacts' => [
                ['role' => 'head', 'name' => 'Hon. Mayor', 'is_current' => true],
                ['role' => 'hrmo', 'name' => 'Ma. HR', 'emails' => 'hr@example.gov.ph', 'is_current' => true],
            ],
        ], $override);
    }

    public function test_manager_sees_the_admin_page(): void
    {
        $this->actingAs($this->userWith(PermissionName::AgencyDirectoryManage))->get('/admin/agencies')->assertOk();
    }

    public function test_manager_adds_and_replaces_contacts(): void
    {
        $user = $this->userWith(PermissionName::AgencyDirectoryManage);

        $this->actingAs($user)->post('/admin/agencies', $this->payload())->assertSessionHasNoErrors();
        $agency = Agency::query()->firstOrFail();
        $this->assertCount(2, $agency->contacts);

        $this->actingAs($user)->put("/admin/agencies/{$agency->id}", $this->payload([
            'organizational_unit_id' => $agency->organizational_unit_id,
            'contacts' => [['role' => 'head', 'name' => 'New Mayor', 'is_current' => true]],
        ]))->assertSessionHasNoErrors();

        $this->assertSame(['New Mayor'], $agency->fresh()->contacts->pluck('name')->all());
    }

    public function test_manager_deletes_an_agency_with_its_contacts(): void
    {
        $user = $this->userWith(PermissionName::AgencyDirectoryManage);
        $this->actingAs($user)->post('/agencies', $this->payload())->assertSessionHasNoErrors();
        $agency = Agency::query()->firstOrFail();

        $this->actingAs($user)->delete("/admin/agencies/{$agency->id}")->assertRedirect();

        $this->assertDatabaseCount('agencies', 0);
        $this->assertDatabaseCount('agency_contacts', 0);
    }

    public function test_an_agency_cannot_be_filed_under_a_plantilla_only_office(): void
    {
        $plantillaOnly = OrganizationalUnit::factory()->create(['unit_type' => UnitType::FieldOffice, 'plantilla_only' => true]);

        $this->actingAs($this->userWith(PermissionName::AgencyDirectoryManage))
            ->post('/agencies', $this->payload(['organizational_unit_id' => $plantillaOnly->id]))
            ->assertSessionHasErrors('organizational_unit_id');
    }

    public function test_viewer_sees_the_portal_list_but_cannot_change(): void
    {
        $user = $this->userWith(PermissionName::AgencyDirectoryView);

        $this->actingAs($user)->get('/agencies')->assertOk();
        $this->actingAs($user)->get('/admin/agencies')->assertForbidden();
        $this->actingAs($user)->post('/admin/agencies', $this->payload())->assertForbidden();
    }

    public function test_user_without_permission_is_refused(): void
    {
        $this->actingAs(User::factory()->create())->post('/admin/agencies', $this->payload())->assertForbidden();
    }

    private function officeEditor(OrganizationalUnit $office): User
    {
        $user = $this->userWith(PermissionName::AgencyDirectoryView); // every staff account has it
        $user->forceFill(['organizational_unit_id' => $office->id])->save();

        return $user;
    }

    public function test_office_editor_adds_and_edits_only_in_their_own_office(): void
    {
        $mine = OrganizationalUnit::factory()->create(['unit_type' => UnitType::FieldOffice]);
        $other = OrganizationalUnit::factory()->create(['unit_type' => UnitType::FieldOffice]);
        $user = $this->officeEditor($mine);

        $this->actingAs($user)->post('/agencies', $this->payload(['organizational_unit_id' => $mine->id]))->assertRedirect()->assertSessionHasNoErrors();
        $agency = Agency::query()->firstOrFail();
        $this->assertSame($mine->id, $agency->organizational_unit_id);

        $this->actingAs($user)->post('/agencies', $this->payload(['organizational_unit_id' => $other->id, 'name' => 'Elsewhere']))->assertForbidden();
        $this->actingAs($user)->put("/agencies/{$agency->id}", $this->payload(['organizational_unit_id' => $other->id]))->assertForbidden();
        $this->actingAs($user)->delete("/admin/agencies/{$agency->id}")->assertForbidden();
    }

    public function test_office_editor_cannot_change_another_offices_agency(): void
    {
        $mine = OrganizationalUnit::factory()->create(['unit_type' => UnitType::FieldOffice]);
        $agency = Agency::query()->create(['organizational_unit_id' => OrganizationalUnit::factory()->create()->id, 'sector' => 'LGU-City', 'name' => 'Not mine', 'status' => 'active']);

        $this->actingAs($this->officeEditor($mine))
            ->put("/agencies/{$agency->id}", $this->payload(['organizational_unit_id' => $mine->id, 'name' => 'Not mine']))
            ->assertForbidden();
    }
}
