<?php

namespace Tests\Feature\HR;

use App\Models\Employee;
use App\Support\HR\CutoverReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CutoverReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_leave_credits_check_skips_staff_who_earn_no_leave(): void
    {
        Employee::factory()->create(['employment_status' => 'contract_of_service']);
        Employee::factory()->create(['employment_status' => 'job_order']);
        $this->assertSame('ok', $this->creditsCheck()['status']);

        Employee::factory()->create(['employment_status' => 'permanent']);
        Employee::factory()->create(['employment_status' => null]);
        $this->assertSame('todo', $this->creditsCheck()['status']);
        $this->assertSame('2 with an empty leave card', $this->creditsCheck()['detail']);
    }

    /**
     * @return array{group: string, label: string, status: string, detail: string, href: ?string}
     */
    private function creditsCheck(): array
    {
        return collect(app(CutoverReadiness::class)->checks())->firstWhere('label', 'Everyone who earns leave has credits (imported or opening balance)');
    }
}
