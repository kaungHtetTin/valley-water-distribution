<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PhaseSevenFinanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_monthly_cash_flow_carries_opening_balance_through_detail_filters(): void
    {
        $this->seed();
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());

        foreach ([
            ['2025-09-30', 'cash', 'in', 100],
            ['2025-10-01', 'bank', 'in', 50],
            ['2025-10-31', 'cash', 'out', 20],
            ['2025-11-01', 'cash', 'in', 70],
        ] as $index => [$date, $book, $direction, $amount]) {
            DB::table('financial_transactions')->insert([
                'code' => 'MONTHLY-CASH-'.$index, 'book_type' => $book, 'direction' => $direction,
                'amount' => $amount, 'category' => 'fixture', 'description' => 'Cash flow fixture', 'transaction_date' => $date,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $range = 'date_from=2025-10-01&date_to=2025-10-31';
        $response = $this->getJson("/api/finance/books/all?$range&direction=out")->assertOk()
            ->assertJsonPath('data.summary.opening_balance', 100)
            ->assertJsonPath('data.summary.inflow', 50)->assertJsonPath('data.summary.outflow', 20)
            ->assertJsonPath('data.summary.movement', 30)->assertJsonPath('data.summary.balance', 130)
            ->assertJsonCount(1, 'data.items');
        $response->assertJsonPath('data.items.0.balance', 130);
        $this->getJson("/api/finance/books/cash?$range")->assertOk()->assertJsonPath('data.summary.balance', 80);
    }

    public function test_combined_book_excludes_internal_transfers_but_keeps_posted_balances(): void
    {
        $this->seed();
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());

        foreach ([
            ['2025-09-30', 'cash', 'in', 'collection', 1000],
            ['2025-10-01', 'bank', 'in', 'collection', 500],
            ['2025-10-10', 'cash', 'out', 'utilities', 200],
            ['2025-10-15', 'cash', 'out', 'transfer', 500],
            ['2025-10-15', 'bank', 'in', 'transfer', 500],
            ['2025-10-31', 'cash', 'out', 'transfer', 100],
            ['2025-11-01', 'bank', 'in', 'transfer', 100],
        ] as $index => [$date, $book, $direction, $category, $amount]) {
            DB::table('financial_transactions')->insert([
                'code' => 'BOOK-TRANSFER-'.$index, 'book_type' => $book, 'direction' => $direction,
                'amount' => $amount, 'category' => $category, 'description' => 'Book transfer fixture',
                'transaction_date' => $date, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $october = 'date_from=2025-10-01&date_to=2025-10-31';
        $this->getJson("/api/finance/books/all?$october&category=transfer")->assertOk()
            ->assertJsonPath('data.summary.opening_balance', 1000)
            ->assertJsonPath('data.summary.inflow', 500)
            ->assertJsonPath('data.summary.outflow', 200)
            ->assertJsonPath('data.summary.movement', 300)
            ->assertJsonPath('data.summary.transfer_movement', -100)
            ->assertJsonPath('data.summary.balance', 1200)
            ->assertJsonPath('data.items.0.balance', 1200)
            ->assertJsonCount(3, 'data.items');

        $this->getJson("/api/finance/books/cash?$october")->assertOk()
            ->assertJsonPath('data.summary.outflow', 800)
            ->assertJsonPath('data.summary.balance', 200)
            ->assertJsonPath('data.items.0.category', 'transfer');
        $this->getJson("/api/finance/books/bank?$october")->assertOk()
            ->assertJsonPath('data.summary.inflow', 1000)
            ->assertJsonPath('data.summary.balance', 1000)
            ->assertJsonPath('data.items.0.category', 'transfer');

        $this->getJson('/api/finance/books/all?date_from=2025-11-01&date_to=2025-11-30')->assertOk()
            ->assertJsonPath('data.summary.opening_balance', 1200)
            ->assertJsonPath('data.summary.inflow', 0)
            ->assertJsonPath('data.summary.outflow', 0)
            ->assertJsonPath('data.summary.transfer_movement', 100)
            ->assertJsonPath('data.summary.balance', 1300);
    }

    public function test_customer_credit_pagination_preserves_filtered_totals_and_handles_boundaries()
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());
        $all = $this->getJson('/api/finance/receivables?sort=outstanding_desc')->assertOk()->json('data');
        $this->assertGreaterThan(1, count($all['items']));

        $first = $this->getJson('/api/finance/receivables?sort=outstanding_desc&page=1&per_page=1')
            ->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.meta.current_page', 1)
            ->assertJsonPath('data.meta.total', count($all['items']))
            ->assertJsonPath('data.meta.from', 1)->assertJsonPath('data.meta.to', 1);
        $second = $this->getJson('/api/finance/receivables?sort=outstanding_desc&page=2&per_page=1')
            ->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.meta.current_page', 2);
        $this->assertEquals($all['items'][0]['id'], $first->json('data.items.0.id'));
        $this->assertEquals($all['items'][1]['id'], $second->json('data.items.0.id'));
        $this->assertEquals($all['summary'], $second->json('data.summary'));

        $this->getJson('/api/finance/receivables?search=CUS-0001&page=999&per_page=1')
            ->assertOk()->assertJsonPath('data.meta.current_page', 1)
            ->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.items.0.code', 'CUS-0001');
        $this->getJson('/api/finance/receivables?search=nonexistent-customer&page=2&per_page=25')
            ->assertOk()->assertJsonCount(0, 'data.items')->assertJsonPath('data.meta.total', 0)
            ->assertJsonPath('data.meta.current_page', 1)->assertJsonPath('data.meta.from', null);
        $this->getJson('/api/finance/receivables?page=0')->assertUnprocessable();
        $this->getJson('/api/finance/receivables?per_page=101')->assertUnprocessable();
    }

    public function test_office_collection_reduces_receivable_and_posts_to_cash_book()
    {
        $this->seed();
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());
        $customerId = DB::table('customers')->where('code', 'CUS-0001')->value('id');
        $invoiceId = DB::table('invoices')->where('code', 'INV-202608-0001')->value('id');

        $before = $this->getJson('/api/finance/receivables')->assertOk();
        $this->assertEquals(30000, collect($before->json('data.items'))->firstWhere('code', 'CUS-0001')['outstanding_amount']);

        $created = $this->postJson('/api/finance/collections', [
            'customer_id' => $customerId,
            'invoice_id' => $invoiceId,
            'collection_date' => '2026-08-17',
            'amount' => 4000,
            'payment_method' => 'cash',
            'reference_no' => 'RCPT-TEST-001',
            'notes' => 'Office counter collection',
        ])->assertCreated()
            ->assertJsonPath('data.collection.status', 'approved')
            ->assertJsonPath('data.collection.amount', 4000);

        $this->assertStringStartsWith('COL-202608-', $created->json('data.collection.code'));
        $after = $this->getJson('/api/finance/receivables')->assertOk();
        $this->assertEquals(26000, collect($after->json('data.items'))->firstWhere('code', 'CUS-0001')['outstanding_amount']);

        $this->getJson("/api/finance/customers/{$customerId}/ledger")
            ->assertOk()
            ->assertJsonPath('data.summary.collected_amount', 10000)
            ->assertJsonPath('data.summary.outstanding_amount', 26000);
        $this->getJson('/api/finance/books/cash')
            ->assertOk()
            ->assertJsonPath('data.summary.inflow', 10000);

        $this->postJson('/api/finance/collections', [
            'customer_id' => $customerId,
            'invoice_id' => $invoiceId,
            'collection_date' => '2026-08-17',
            'amount' => 30000,
            'payment_method' => 'cash',
        ])->assertUnprocessable();
    }

    public function test_sales_representative_can_review_field_finance_but_cash_collection_is_driver_only()
    {
        $this->seed();
        $sales = User::where('email', 'sales@valley.test')->firstOrFail();
        $customerId = DB::table('customers')->where('code', 'CUS-0002')->value('id');

        $this->actingAs($sales);
        $this->getJson('/api/mobile/finance')->assertOk()->assertJsonPath('data.app', 'sales');
        $this->getJson('/api/mobile/finance/meta')->assertOk()->assertJsonPath('data.app', 'sales');
        $this->postJson('/api/mobile/finance/collections', [
            'customer_id' => $customerId,
            'collection_date' => '2026-08-17',
            'amount' => 7000,
            'payment_method' => 'cash',
            'reference_no' => 'FIELD-TEST-01',
        ])->assertForbidden();
    }

    public function test_driver_can_search_all_customers_and_collect_cash_without_eligibility_restrictions()
    {
        $this->seed();
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $driver = User::where('email', 'driver@valley.test')->firstOrFail();
        $routeCustomerId = DB::table('customers')->where('code', 'CUS-0001')->value('id');
        $outsideCustomerId = DB::table('customers')->where('code', 'CUS-0004')->value('id');
        DB::table('employees')->where('id', $driver->employee_id)->update(['assigned_route_id' => null]);
        DB::table('customers')->where('id', $outsideCustomerId)->update(['is_active' => false]);
        DB::table('invoices')->where('customer_id', $outsideCustomerId)->update(['status' => 'cancelled']);
        DB::table('deliveries')->where('driver_id', $driver->employee_id)->update(['status' => 'delivered']);

        $this->actingAs($driver);
        $this->getJson('/api/mobile/finance/meta')
            ->assertOk()
            ->assertJsonPath('data.app', 'driver')
            ->assertJsonCount(DB::table('customers')->count(), 'data.customers')
            ->assertJsonFragment(['code' => 'CUS-0004'])
            ->assertJsonFragment(['code' => 'CUS-0001', 'outstanding' => 30000]);
        $outsideCustomer = collect($this->getJson('/api/mobile/finance/meta')->assertOk()->json('data.customers'))->firstWhere('id', $outsideCustomerId);
        $this->assertEquals(0, $outsideCustomer['collectible']);
        $created = $this->postJson('/api/mobile/finance/collections', [
            'customer_id' => $routeCustomerId,
            'collection_date' => '2026-08-17',
            'amount' => 2000,
            'payment_method' => 'cash',
        ])->assertCreated()->assertJsonPath('data.outstanding_after_approval', 28000);
        $this->assertDatabaseHas('collections', ['id' => $created->json('data.collection_id'), 'customer_id' => $routeCustomerId, 'employee_id' => $driver->employee_id, 'source_app' => 'driver', 'payment_method' => 'cash', 'status' => 'submitted']);

        $this->postJson('/api/mobile/finance/collections', [
            'customer_id' => $routeCustomerId,
            'collection_date' => '2026-08-17',
            'amount' => 29000,
            'payment_method' => 'cash',
        ])->assertCreated();

        $this->postJson('/api/mobile/finance/collections', [
            'customer_id' => $routeCustomerId,
            'collection_date' => '2026-08-17',
            'amount' => 1000,
            'payment_method' => 'bank',
        ])->assertUnprocessable();

        $this->postJson('/api/mobile/finance/collections', [
            'customer_id' => $outsideCustomerId,
            'collection_date' => '2026-08-17',
            'amount' => 1000,
            'payment_method' => 'cash',
        ])->assertCreated();

        $this->getJson('/api/mobile/finance/meta')->assertOk()
            ->assertJsonCount(DB::table('customers')->count(), 'data.customers');
        $receipts = DB::table('collections')->where('employee_id', $driver->employee_id)
            ->where('source_app', 'driver')->where('status', 'submitted')->get();
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail())
            ->postJson("/api/finance/cash-handovers/{$driver->employee_id}/receive", [
                'collection_ids' => $receipts->pluck('id')->all(),
                'received_amount' => $receipts->sum('amount'),
            ])->assertOk();
        foreach ($receipts as $receipt) {
            $this->assertDatabaseHas('collections', ['id' => $receipt->id, 'status' => 'approved']);
            $this->assertDatabaseHas('financial_transactions', ['reference_type' => 'collection', 'reference_id' => $receipt->id, 'amount' => $receipt->amount]);
        }
        $this->assertEquals(1000, app(\App\Services\CustomerCreditService::class)->customerCredit($routeCustomerId));
    }

    public function test_driver_expenses_are_reviewed_and_included_in_profit_and_loss()
    {
        $this->seed();
        $driver = User::where('email', 'driver@valley.test')->firstOrFail();
        $this->actingAs($driver);
        $created = $this->postJson('/api/mobile/finance/expenses', [
            'expense_date' => '2026-08-17',
            'category' => 'travel',
            'description' => 'Route taxi fare',
            'amount' => 2500,
            'payment_method' => 'cash',
            'notes' => 'Customer visit',
        ])->assertCreated();
        $expenseId = $created->json('data.expense_id');
        $this->assertDatabaseHas('expenses', ['id' => $expenseId, 'expense_type' => 'outdoor', 'status' => 'submitted']);

        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());
        $this->postJson("/api/finance/expenses/{$expenseId}/review", ['status' => 'approved'])
            ->assertOk()
            ->assertJsonPath('data.expense.status', 'approved');
        $this->assertDatabaseHas('financial_transactions', ['reference_type' => 'expense', 'reference_id' => $expenseId, 'direction' => 'out']);

        $this->getJson('/api/finance/profit-loss?date_from=2026-01-01&date_to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.costs.payroll', 775000)
            ->assertJsonPath('data.costs.vehicle', 645000)
            ->assertJsonPath('data.costs.outdoor_employee', 5500)
            ->assertJsonPath('data.costs.daily_expense', 8000);
    }

    public function test_profit_loss_uses_historical_delivery_cost_and_flags_missing_cost(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());
        $delivery = DB::table('deliveries')->where('code', 'DEL-202608-0003')->first();
        $product = DB::table('delivery_items')->where('delivery_id', $delivery->id)->value('product_id');
        DB::table('invoices')->where('id', $delivery->invoice_id)->update(['invoice_date' => '2026-11-01']);
        $report = '/api/finance/profit-loss?date_from=2026-11-01&date_to=2026-11-01';

        $this->getJson($report)->assertOk()
            ->assertJsonPath('data.revenue', 27000)
            ->assertJsonPath('data.costs.cogs', null)
            ->assertJsonPath('data.net_profit', null)
            ->assertJsonPath('data.trend.0.uncosted_records', 1);

        DB::table('stock_movements')->insert([
            'code' => 'DLI-REPORT-TEST',
            'warehouse_id' => $delivery->warehouse_id,
            'product_id' => $product,
            'movement_type' => 'delivery_issue',
            'movement_date' => '2026-08-16',
            'quantity' => 10,
            'signed_quantity' => -10,
            'unit_cost' => 1800,
            'total_cost' => 18000,
            'reference_type' => 'delivery',
            'reference_id' => $delivery->id,
        ]);

        $this->getJson($report)->assertOk()
            ->assertJsonPath('data.costs.cogs', 16200)
            ->assertJsonPath('data.costs.total', 16200)
            ->assertJsonPath('data.net_profit', 10800)
            ->assertJsonPath('data.trend.0.net_profit', 10800);

        DB::table('stock_movements')->where('code', 'DLI-REPORT-TEST')
            ->update(['unit_cost' => 0, 'total_cost' => 0]);

        $this->getJson($report)->assertOk()
            ->assertJsonPath('data.costs.cogs', 0)
            ->assertJsonPath('data.costs.total', 0)
            ->assertJsonPath('data.net_profit', 27000)
            ->assertJsonPath('data.trend.0.uncosted_records', 0);
    }

    public function test_supplier_ledger_and_bank_book_are_available()
    {
        $this->seed();
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());
        $supplierId = DB::table('suppliers')->where('code', 'SUP-001')->value('id');

        $this->getJson('/api/finance/suppliers')
            ->assertOk()
            ->assertJsonPath('data.summary.payable_amount', 100000);
        $this->postJson("/api/finance/suppliers/{$supplierId}/ledger", [
            'entry_date' => '2026-08-17',
            'entry_type' => 'adjustment',
            'reference_no' => 'SUP-PAY-TEST',
            'description' => 'Supplier credit adjustment',
            'amount' => -20000,
        ])->assertCreated();
        $this->getJson("/api/finance/suppliers/{$supplierId}/ledger")
            ->assertOk()
            ->assertJsonPath('data.summary.balance', 80000);
        $this->getJson('/api/finance/books/bank')
            ->assertOk()
            ->assertJsonPath('data.summary.outflow', 530000)
            ->assertJsonPath('data.summary.balance', -530000);
    }

    public function test_client_sees_only_own_ledger_and_payment_history()
    {
        $this->seed();
        $this->actingAs(User::where('email', 'client@valley.test')->firstOrFail());

        $this->getJson('/api/mobile/finance')
            ->assertOk()
            ->assertJsonPath('data.customer.code', 'CUS-0001')
            ->assertJsonPath('data.summary.collected_amount', 6000)
            ->assertJsonPath('data.summary.outstanding_amount', 30000)
            ->assertJsonPath('data.entries.0.reference', 'COL-202608-0001');
        $this->postJson('/api/mobile/finance/collections', [])->assertForbidden();
        $this->postJson('/api/mobile/finance/expenses', [])->assertForbidden();
    }

    public function test_finance_endpoints_enforce_permissions()
    {
        $this->seed();
        $this->getJson('/api/finance/collections')->assertUnauthorized();
        $this->getJson('/api/mobile/finance')->assertUnauthorized();

        $this->actingAs(User::where('email', 'sales@valley.test')->firstOrFail());
        $this->getJson('/api/finance/collections')->assertForbidden();
        $this->postJson('/api/finance/expenses', [])->assertForbidden();

        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());
        $this->getJson('/api/mobile/finance')->assertForbidden();
    }
}
