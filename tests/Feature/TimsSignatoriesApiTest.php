<?php

namespace Tests\Feature;

use App\Enums\UnitType;
use App\Models\OrganizationalUnit;
use App\Models\User;
use App\Support\HR\Signatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** TRAINS's read of who signs its certificates, and their saved e-signatures. */
class TimsSignatoriesApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tims.api_token' => 'secret-token']);
        Storage::fake(Signatures::DISK);
    }

    private function unit(string $code): OrganizationalUnit
    {
        return OrganizationalUnit::query()->where('code', $code)->first()
            ?? OrganizationalUnit::factory()->create(['code' => $code, 'unit_type' => UnitType::RegionalSupportUnit]);
    }

    public function test_it_needs_the_token(): void
    {
        $this->getJson('/api/v1/tims/employees/signatories')->assertUnauthorized();
    }

    public function test_it_sends_only_the_two_office_heads(): void
    {
        Storage::disk(Signatures::DISK)->put('signatures/director.png', 'director-ink');
        Storage::disk(Signatures::DISK)->put('signatures/staff.png', 'staff-ink');

        $director = User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Abad', 'position' => 'Director IV', 'organizational_unit_id' => $this->unit('ORD')->id]);
        $director->forceFill(['signature_path' => 'signatures/director.png'])->save();
        User::factory()->create(['last_name' => 'Cruz', 'position' => 'Chief Personnel Specialist (Chief Human Resource Specialist)', 'organizational_unit_id' => $this->unit('HRD')->id]);
        User::factory()->create(['position' => 'HR Specialist II', 'organizational_unit_id' => $this->unit('HRD')->id])
            ->forceFill(['signature_path' => 'signatures/staff.png'])->save();

        $response = $this->withToken('secret-token')->getJson('/api/v1/tims/employees/signatories')->assertOk();

        $response->assertJsonPath('data.director.lname', 'Abad')
            ->assertJsonPath('data.director.signature', base64_encode('director-ink'))
            ->assertJsonPath('data.hrd_chief.lname', 'Cruz')
            ->assertJsonPath('data.hrd_chief.signature', null);
        $this->assertStringNotContainsString(base64_encode('staff-ink'), $response->getContent());
    }

    public function test_an_office_without_a_head_is_null(): void
    {
        $this->withToken('secret-token')->getJson('/api/v1/tims/employees/signatories')->assertOk()
            ->assertExactJson(['data' => ['director' => null, 'hrd_chief' => null]]);
    }
}
