<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PhaseThreePayrollTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_salary_can_be_created_updated_and_used_in_payroll()
    {
        $this->seed();
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());

        $metadata = $this->getJson('/api/master-data/meta')->assertOk()->json('data.resources');
        $employeeFields = collect($metadata)->firstWhere('key', 'employees')['fields'];
        $this->assertSame('number', collect($employeeFields)->firstWhere('name', 'base_salary')['type']);

        $employee = ['name' => 'Salary Test', 'employee_type' => 'warehouse', 'base_salary' => 525000.50];
        $id = $this->postJson('/api/master-data/employees', $employee)
            ->assertCreated()->json('data.item.id');
        $this->assertDatabaseHas('employees', ['id' => $id, 'base_salary' => 525000.50]);

        $generated = $this->postJson('/api/payrolls/generate', ['month' => '2026-10', 'employee_type' => 'warehouse'])
            ->assertCreated();
        $payrollId = $generated->json('data.payroll.id');
        $this->assertDatabaseHas('payroll_items', ['payroll_id' => $payrollId, 'employee_id' => $id, 'base_salary' => 525000.50, 'net_pay' => 525000.50]);

        $employee['base_salary'] = 610000;
        $this->putJson("/api/master-data/employees/{$id}", $employee)->assertOk();
        // Salary changes only affect a payroll when a new draft is generated or refreshed.
        $this->assertDatabaseHas('payroll_items', ['payroll_id' => $payrollId, 'employee_id' => $id, 'base_salary' => 525000.50]);
        $this->postJson('/api/payrolls/generate', ['month' => '2026-10', 'employee_type' => 'warehouse'])->assertCreated();
        $this->assertDatabaseHas('payroll_items', ['payroll_id' => $payrollId, 'employee_id' => $id, 'base_salary' => 610000]);

        $this->postJson("/api/payrolls/{$payrollId}/approve")->assertOk();
        $employee['base_salary'] = 0;
        $this->putJson("/api/master-data/employees/{$id}", $employee)->assertOk();
        $this->postJson('/api/payrolls/generate', ['month' => '2026-11', 'employee_type' => 'warehouse'])->assertCreated();
        $this->assertDatabaseHas('payroll_items', ['employee_id' => $id, 'base_salary' => 0, 'net_pay' => 0]);
        $this->assertDatabaseHas('payroll_items', ['payroll_id' => $payrollId, 'employee_id' => $id, 'base_salary' => 610000]);
    }

    public function test_employee_salary_rejects_invalid_amounts()
    {
        $this->seed();
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());

        foreach ([-1, 'invalid', 1000000000000, '100.123'] as $salary) {
            $this->postJson('/api/master-data/employees', [
                'name' => 'Invalid Salary', 'employee_type' => 'warehouse', 'base_salary' => $salary,
            ])->assertUnprocessable()->assertJsonValidationErrors('base_salary');
        }
    }

    public function test_office_can_generate_monthly_payroll_draft_from_attendance()
    {
        $this->seed();
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());

        $generated = $this->postJson('/api/payrolls/generate', [
            'month' => '2026-08',
            'employee_type' => 'sales',
        ])->assertCreated()
            ->assertJsonPath('data.payroll.code', 'PAY-202608-SALES')
            ->assertJsonPath('data.payroll.status', 'draft')
            ->assertJsonPath('data.payroll.items_count', 2)
            ->assertJsonPath('data.payroll.total_net', 830000);

        $payrollId = $generated->json('data.payroll.id');
        $salesEmployeeId = DB::table('employees')->where('code', 'SAL-001')->value('id');

        $this->getJson("/api/payrolls/{$payrollId}")
            ->assertOk()
            ->assertJsonPath('data.items.0.employee_type', 'sales')
            ->assertJsonPath('data.items.1.employee_type', 'sales');

        $this->assertDatabaseHas('payroll_items', [
            'payroll_id' => $payrollId,
            'employee_id' => $salesEmployeeId,
            'allowance_amount' => 50000,
            'incentive_amount' => 20000,
            'net_pay' => 450000,
        ]);

        $this->getJson('/api/payrolls?month=2026-08&employee_type=sales')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.total_net', 830000);
    }

    public function test_generating_same_draft_refreshes_existing_payroll()
    {
        $this->seed();
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());

        $first = $this->postJson('/api/payrolls/generate', [
            'month' => '2026-08',
            'employee_type' => 'driver',
        ])->assertCreated();

        $second = $this->postJson('/api/payrolls/generate', [
            'month' => '2026-08',
            'employee_type' => 'driver',
        ])->assertCreated();

        $this->assertSame($first->json('data.payroll.id'), $second->json('data.payroll.id'));
        $this->assertSame(1, DB::table('payrolls')->where('month', '2026-08')->where('employee_type', 'driver')->count());
        $this->assertSame(1, DB::table('payroll_items')->where('payroll_id', $second->json('data.payroll.id'))->count());
        $this->assertDatabaseHas('payroll_items', [
            'payroll_id' => $second->json('data.payroll.id'),
            'advance_deduction' => 30000,
            'ot_amount' => 15000,
            'net_pay' => 345000,
        ]);
    }

    public function test_office_can_approve_and_mark_payroll_paid()
    {
        $this->seed([\Database\Seeders\SetupSeeder::class, \Database\Seeders\DemoSeeder::class]);
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());

        $generated = $this->postJson('/api/payrolls/generate', [
            'month' => '2026-08',
            'employee_type' => 'sales',
        ])->assertCreated();

        $payrollId = $generated->json('data.payroll.id');

        $this->postJson("/api/payrolls/{$payrollId}/approve")
            ->assertOk()
            ->assertJsonPath('data.payroll.status', 'approved');

        $this->assertDatabaseHas('payrolls', [
            'id' => $payrollId,
            'status' => 'approved',
        ]);

        $this->postJson('/api/payrolls/generate', [
            'month' => '2026-08',
            'employee_type' => 'sales',
        ])->assertConflict();

        $this->postJson("/api/payrolls/{$payrollId}/mark-paid", [
            'payment_date' => '2026-08-32',
        ])->assertUnprocessable()->assertJsonValidationErrors('payment_date');

        $this->postJson("/api/payrolls/{$payrollId}/mark-paid", [
            'payment_date' => '2026-09-01',
            'payment_reference' => 'KBZ-202608-SALES',
        ])->assertOk()
            ->assertJsonPath('data.payroll.status', 'paid')
            ->assertJsonPath('data.payroll.month', '2026-08')
            ->assertJsonPath('data.payroll.paid_at', '2026-09-01 00:00:00')
            ->assertJsonPath('data.payroll.payment_reference', 'KBZ-202608-SALES');

        $this->postJson('/api/payrolls/generate', ['month' => '2026-09', 'employee_type' => 'sales'])
            ->assertCreated()->assertJsonPath('data.payroll.month', '2026-09')->assertJsonPath('data.payroll.status', 'draft');
        $this->postJson("/api/payrolls/{$payrollId}/mark-paid", ['payment_date' => '2026-09-02'])->assertConflict();
        $this->postJson("/api/payrolls/{$payrollId}/approve")
            ->assertConflict();
    }

    public function test_office_can_manage_payroll_adjustments()
    {
        $this->seed();
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());

        $employeeId = DB::table('employees')->where('code', 'SAL-002')->value('id');

        $created = $this->postJson('/api/payroll-adjustments', [
            'employee_id' => $employeeId,
            'adjustment_type' => 'allowance',
            'title' => 'Uniform allowance',
            'amount' => 25000,
            'effective_date' => '2026-08-20',
            'status' => 'active',
            'notes' => 'August uniform top-up',
        ])->assertCreated()
            ->assertJsonPath('data.adjustment.employee_code', 'SAL-002')
            ->assertJsonPath('data.adjustment.effective_date', '2026-08-20');

        $adjustmentId = $created->json('data.adjustment.id');

        $this->getJson('/api/payroll-adjustments?month=2026-08&adjustment_type=allowance&search=Uniform')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.title', 'Uniform allowance');

        $this->putJson("/api/payroll-adjustments/{$adjustmentId}", [
            'employee_id' => $employeeId,
            'adjustment_type' => 'allowance',
            'title' => 'Uniform allowance',
            'amount' => 20000,
            'effective_date' => '2026-08-20',
            'status' => 'active',
            'notes' => null,
        ])->assertOk()
            ->assertJsonPath('data.adjustment.amount', 20000);

        $this->deleteJson("/api/payroll-adjustments/{$adjustmentId}")
            ->assertOk();

        $this->assertDatabaseMissing('payroll_adjustments', [
            'id' => $adjustmentId,
        ]);
    }

    public function test_sales_and_driver_can_view_their_own_paid_salary_history()
    {
        $this->seed();

        $this->getJson('/api/mobile/payroll/history')->assertUnauthorized();

        $this->actingAs(User::where('email', 'sales@valley.test')->firstOrFail())
            ->getJson('/api/mobile/payroll/history?month=2026-07')
            ->assertOk()
            ->assertJsonPath('data.summary.payments_count', 1)
            ->assertJsonPath('data.summary.total_net', 425000)
            ->assertJsonPath('data.items.0.employee_code', 'SAL-001')
            ->assertJsonPath('data.items.0.payment_reference', 'KBZ-202607-SALES');

        $this->actingAs(User::where('email', 'driver@valley.test')->firstOrFail())
            ->getJson('/api/mobile/payroll/history?month=2026-07')
            ->assertOk()
            ->assertJsonPath('data.summary.payments_count', 1)
            ->assertJsonPath('data.summary.total_net', 350000)
            ->assertJsonPath('data.items.0.employee_code', 'DRV-001')
            ->assertJsonPath('data.items.0.payment_reference', 'CASH-202607-DRIVER');
    }

    public function test_office_can_filter_paid_salary_history()
    {
        $this->seed();
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());

        $this->getJson('/api/payroll-history?month=2026-07&employee_type=sales&search=SAL-001')
            ->assertOk()
            ->assertJsonPath('data.summary.payments_count', 1)
            ->assertJsonPath('data.summary.employees_count', 1)
            ->assertJsonPath('data.summary.total_net', 425000)
            ->assertJsonPath('data.items.0.employee_code', 'SAL-001')
            ->assertJsonPath('data.items.0.payroll_code', 'PAY-202607-SALES')
            ->assertJsonPath('data.items.0.status', 'paid');

        $this->getJson('/api/payroll-history?month=2026-07')
            ->assertOk()
            ->assertJsonPath('data.summary.payments_count', 2)
            ->assertJsonPath('data.summary.total_net', 775000);
    }

    public function test_payroll_api_requires_office_payroll_permission()
    {
        $this->seed();

        $this->getJson('/api/payrolls')->assertUnauthorized();
        $this->getJson('/api/payroll-history')->assertUnauthorized();

        $this->actingAs(User::where('email', 'sales@valley.test')->firstOrFail())
            ->getJson('/api/payrolls')
            ->assertForbidden();

        $this->getJson('/api/payroll-history')
            ->assertForbidden();
    }
}
