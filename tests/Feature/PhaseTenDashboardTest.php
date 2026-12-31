<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PhaseTenDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-08-17 12:00:00');
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_business_overview_reconciles_profit_cash_and_live_inventory(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());

        foreach ([['cash', 'out'], ['bank', 'in']] as [$book, $direction]) {
            DB::table('financial_transactions')->insert([
                'code' => 'OVERVIEW-TRANSFER-'.$book,
                'book_type' => $book,
                'direction' => $direction,
                'amount' => 42000,
                'category' => 'transfer',
                'description' => 'Cash to bank transfer',
                'transaction_date' => '2026-08-15',
            ]);
        }

        $query = '?date_from=2026-08-01&date_to=2026-08-17';
        $profit = $this->getJson('/api/finance/profit-loss'.$query)->assertOk()->json('data');
        $books = $this->getJson('/api/finance/books/all'.$query)->assertOk()->json('data.summary');
        $overview = $this->getJson('/api/dashboards/overview'.$query)->assertOk()
            ->assertJsonPath('data.period.date_to', '2026-08-17')
            ->assertJsonPath('data.finance.net_sales', $profit['revenue'])
            ->assertJsonPath('data.finance.net_profit', $profit['net_profit'])
            ->assertJsonPath('data.finance.uncosted_records', $profit['uncosted_records'])
            ->assertJsonPath('data.finance.costs', $profit['costs'])
            ->assertJsonPath('data.finance.cash_flow', $books)
            ->assertJsonStructure(['data' => ['sales', 'delivery', 'stock', 'people', 'attention']])
            ->json('data');

        $inventory = $this->getJson('/api/dashboards/stock'.$query)->assertOk()->json('data.inventory');
        $this->assertSame($overview['stock'], $inventory);
        foreach ($inventory['low_stock'] as $line) {
            $stock = $this->getJson('/api/stock/balances?warehouse_id='.$line['warehouse_id'].'&product_id='.$line['product_id'])
                ->assertOk()->json('data.items.0.stock_by_warehouse.'.$line['warehouse_id']);
            $this->assertEquals($line['available'], $stock['available_quantity']);
            $this->assertEquals($line['reserved'], $stock['reserved_quantity']);
        }
    }

    public function test_owner_dashboard_contains_all_required_kpis_and_cached_charts()
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());

        $response = $this->getJson('/api/dashboards/owner?date=2026-08-17')
            ->assertOk()
            ->assertJsonPath('data.kpis.monthly_sales', 117000)
            ->assertJsonPath('data.kpis.annual_sales', 117000)
            ->assertJsonPath('data.kpis.outstanding_credit', 111000)
            ->assertJsonPath('data.kpis.warehouse_value', 1070000)
            ->assertJsonPath('data.kpis.vehicle_cost', 645000)
            ->assertJsonPath('data.kpis.salary_cost', 775000)
            ->assertJsonPath('data.kpis.outdoor_expense', 3000)
            ->assertJsonPath('data.kpis.net_profit', -1314000)
            ->assertJsonStructure(['data' => ['kpis' => ['today_sales', 'cash_balance', 'bank_balance', 'target_achievement', 'customer_count', 'field_collection'], 'recent_orders', 'attention']]);

        DB::table('invoices')->where('code', 'INV-202608-0001')->update(['total' => 46000]);
        $this->getJson('/api/dashboards/owner?date=2026-08-17')->assertJsonPath('data.kpis.annual_sales', $response->json('data.kpis.annual_sales'));
        Cache::flush();
        $this->getJson('/api/dashboards/owner?date=2026-08-17')->assertJsonPath('data.kpis.annual_sales', 127000);

        $this->getJson('/api/dashboard-charts/owner?date=2026-08-17')
            ->assertOk()
            ->assertJsonCount(6, 'data.sales_trend')
            ->assertJsonCount(7, 'data.cash_flow')
            ->assertJsonStructure(['data' => ['sales_trend' => [['label', 'value']], 'cash_flow' => [['label', 'inflow', 'outflow']], 'mix']]);
    }

    public function test_office_kpi_dashboards_cover_sales_stock_delivery_and_finance()
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());

        $this->getJson('/api/dashboards/sales?month=2026-08-01')
            ->assertOk()
            ->assertJsonPath('data.summary.sales', 117000)
            ->assertJsonPath('data.summary.target', 8000)
            ->assertJsonPath('data.summary.achievement', 0)
            ->assertJsonPath('data.ranking.0.name', 'Sales Demo')
            ->assertJsonPath('data.top_customers.0.shop_name', 'Cherry Mini Mart');

        $this->getJson('/api/dashboards/stock?month=2026-08-01')
            ->assertOk()
            ->assertJsonPath('data.summary.quantity', 440)
            ->assertJsonPath('data.summary.stock_value', 1070000)
            ->assertJsonStructure(['data' => ['fast_moving', 'slow_moving', 'alerts']]);

        $this->getJson('/api/dashboards/delivery?month=2026-08-01')
            ->assertOk()
            ->assertJsonPath('data.summary.deliveries', 3)
            ->assertJsonPath('data.summary.completed', 1)
            ->assertJsonPath('data.summary.delivered_quantity', 9)
            ->assertJsonPath('data.summary.delivery_cost', 620000)
            ->assertJsonStructure(['data' => ['vehicle_usage', 'drivers']]);

        $this->getJson('/api/dashboards/finance?month=2026-08-01')
            ->assertOk()
            ->assertJsonPath('data.summary.collections', 6000)
            ->assertJsonPath('data.summary.field_collections', 17000)
            ->assertJsonPath('data.summary.debt_balance', 111000)
            ->assertJsonPath('data.summary.profit', -539000)
            ->assertJsonCount(4, 'data.expense_analysis');

        foreach (['sales', 'stock', 'delivery', 'finance'] as $dashboard) {
            $this->getJson("/api/dashboard-charts/{$dashboard}?month=2026-08-01&date=2026-08-17")->assertOk();
        }
    }

    public function test_client_home_dashboard_is_scoped_to_own_orders_and_balance()
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $this->actingAs(User::where('email', 'client@valley.test')->firstOrFail());

        $this->getJson('/api/mobile/dashboard')
            ->assertOk()
            ->assertJsonPath('data.app', 'client')
            ->assertJsonPath('data.summary.current_order_code', 'ORD-202608-0004')
            ->assertJsonPath('data.summary.outstanding_balance', 30000)
            ->assertJsonPath('data.recent_orders.0.code', 'ORD-202608-0004');
    }

    public function test_sales_home_dashboard_is_focused_on_orders_and_assigned_route()
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $sales = User::where('email', 'sales@valley.test')->firstOrFail();
        DB::table('orders')->where('code', 'ORD-202608-0001')->update(['source_app' => 'sales', 'created_by' => $sales->id]);
        $this->actingAs($sales);

        $response = $this->getJson('/api/mobile/dashboard')
            ->assertOk()
            ->assertJsonPath('data.app', 'sales')
            ->assertJsonPath('data.summary.monthly_sales', 117000)
            ->assertJsonPath('data.summary.yearly_sales', 117000)
            ->assertJsonPath('data.summary.target', 150000)
            ->assertJsonPath('data.summary.achievement', 78)
            ->assertJsonPath('data.summary.orders_count', 1)
            ->assertJsonPath('data.summary.assigned_route', 'Taunggyi North')
            ->assertJsonCount(6, 'data.trend')
            ->assertJsonCount(5, 'data.month_trend')
            ->assertJsonCount(12, 'data.year_trend')
            ->assertJsonPath('data.month_trend.2.value', 117000)
            ->assertJsonPath('data.year_trend.7.value', 117000);
        $this->assertArrayNotHasKey('collections', $response->json('data.summary'));
    }

    public function test_driver_home_dashboard_shows_delivery_and_submission_kpis()
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $this->actingAs(User::where('email', 'driver@valley.test')->firstOrFail());

        $this->getJson('/api/mobile/dashboard')
            ->assertOk()
            ->assertJsonPath('data.app', 'driver')
            ->assertJsonPath('data.summary.today_deliveries', 1)
            ->assertJsonPath('data.summary.completed_deliveries', 1)
            ->assertJsonPath('data.summary.delivered_quantity', 9)
            ->assertJsonPath('data.summary.submitted_expenses', 1)
            ->assertJsonPath('data.summary.submitted_collections', 1)
            ->assertJsonPath('data.summary.assigned_route', 'Taunggyi North');
    }

    public function test_dashboard_endpoints_enforce_app_permissions()
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $this->getJson('/api/dashboards/owner')->assertUnauthorized();
        $this->getJson('/api/dashboards/overview')->assertUnauthorized();
        $this->getJson('/api/mobile/dashboard')->assertUnauthorized();

        $this->actingAs(User::where('email', 'client@valley.test')->firstOrFail());
        $this->getJson('/api/dashboards/owner')->assertForbidden();
        $this->getJson('/api/dashboards/overview')->assertForbidden();

        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());
        $this->getJson('/api/mobile/dashboard')->assertForbidden();
        $this->getJson('/api/dashboards/unknown')->assertNotFound();
    }

    public function test_office_dashboards_accept_a_date_range()
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());
        $query = '?date_from=2026-08-01&date_to=2026-08-31';

        $this->getJson('/api/dashboards/sales'.$query)
            ->assertOk()
            ->assertJsonPath('data.summary.sales', 117000)
            ->assertJsonPath('data.summary.target', 8000);
        $this->getJson('/api/dashboards/delivery'.$query)
            ->assertOk()
            ->assertJsonPath('data.summary.deliveries', 3);
        $this->getJson('/api/dashboards/finance'.$query)
            ->assertOk()
            ->assertJsonPath('data.summary.revenue', 117000);
        $this->getJson('/api/dashboard-charts/owner'.$query)
            ->assertOk()
            ->assertJsonCount(1, 'data.sales_trend')
            ->assertJsonCount(31, 'data.cash_flow');
        $this->getJson('/api/dashboards/sales?date_from=2026-08-31&date_to=2026-08-01')
            ->assertUnprocessable();
    }

    public function test_sales_dashboard_uses_staff_quantity_targets_and_employee_attribution(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $sales = User::where('email', 'sales@valley.test')->firstOrFail();
        $metricId = DB::table('kpi_template_metrics')->where('code', 'SAL-NET-SALES')->value('id');
        $profileId = DB::table('kpi_staff_profiles')->where('employee_id', $sales->employee_id)->value('id');
        DB::table('kpi_staff_target_items')->where('kpi_staff_profile_id', $profileId)->where('kpi_template_metric_id', $metricId)->update(['target_value' => 20]);
        // Sharing a route must not duplicate the representative's performance.
        DB::table('employees')->where('code', 'SAL-002')->update(['assigned_route_id' => DB::table('employees')->where('id', $sales->employee_id)->value('assigned_route_id')]);
        $product = DB::table('products')->first();
        $orderId = DB::table('orders')->insertGetId(['code' => 'KPI-DASH-SALE', 'order_date' => '2026-10-07', 'created_by' => $sales->id, 'status' => 'confirmed']);
        $invoiceId = DB::table('invoices')->insertGetId(['code' => 'KPI-DASH-INV', 'order_id' => $orderId, 'invoice_date' => '2026-10-07', 'status' => 'issued', 'total' => 100000]);
        $item = ['product_id' => $product->id, 'product_sku' => $product->sku, 'product_name' => $product->name, 'quantity' => 10.5, 'item_type' => 'sale'];
        $originalId = DB::table('order_items')->insertGetId($item + ['order_id' => $orderId]);
        DB::table('invoice_items')->insert($item + ['invoice_id' => $invoiceId]);
        DB::table('invoice_items')->insert(array_replace($item, ['invoice_id' => $invoiceId, 'item_type' => 'foc', 'quantity' => 50]));
        $returnId = DB::table('orders')->insertGetId(['code' => 'KPI-DASH-RETURN', 'original_order_id' => $orderId, 'order_date' => '2026-10-08', 'status' => 'confirmed', 'total' => 15000]);
        DB::table('order_items')->insert(array_replace($item, ['order_id' => $returnId, 'original_order_item_id' => $originalId, 'item_type' => 'sales_return', 'quantity' => 2.25]));
        DB::table('sales_targets')->insert(['employee_id' => $sales->employee_id, 'target_month' => '2026-10-01', 'target_amount' => 9000000]);
        $periodId = DB::table('kpi_periods')->insertGetId(['month' => '2026-10', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31']);
        DB::table('kpi_results')->insert([
            'kpi_period_id' => $periodId,
            'kpi_template_id' => DB::table('kpi_staff_profiles')->where('id', $profileId)->value('kpi_template_id'),
            'employee_id' => $sales->employee_id,
            'overall_score' => 82.5,
            'status' => 'approved',
        ]);
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());
        $query = '?date_from=2026-10-01&date_to=2026-10-31&refresh=1';
        $response = $this->getJson('/api/dashboards/sales'.$query)->assertOk()
            ->assertJsonPath('data.summary.target_unit', 'units')
            ->assertJsonPath('data.summary.target', 4020)
            ->assertJsonPath('data.summary.net_quantity', 8.25)
            ->assertJsonPath('data.ranking.0.actual', 8.25)
            ->assertJsonPath('data.ranking.0.target', 20)
            ->assertJsonPath('data.ranking.0.achievement', 41.3)
            ->assertJsonPath('data.ranking.0.amount', 85000)
            ->assertJsonPath('data.ranking.0.overall_kpi_score', 82.5)
            ->assertJsonPath('data.ranking.0.kpi_status', 'approved')
            ->assertJsonPath('data.ranking.1.actual', 0)
            ->assertJsonPath('data.ranking.1.amount', 0)
            ->assertJsonPath('data.ranking.1.overall_kpi_score', null);
        $chart = $this->getJson('/api/dashboard-charts/sales'.$query)->assertOk();
        $this->assertEquals($response->json('data.ranking.0.actual'), $chart->json('data.target.0.actual'));
        $this->assertEquals(20, $chart->json('data.target.0.target'));
        $this->getJson('/api/dashboards/sales?date_from=2026-10-01&date_to=2026-11-30&refresh=1')
            ->assertOk()->assertJsonPath('data.summary.target', 8040);
    }

    public function test_missing_zero_default_and_deleted_staff_targets_are_distinguished(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());
        $metricId = DB::table('kpi_template_metrics')->where('code', 'SAL-NET-SALES')->value('id');
        DB::table('kpi_staff_target_items')->where('kpi_template_metric_id', $metricId)->delete();
        $query = '?month=2026-10-01&refresh=1';
        $this->getJson('/api/dashboards/sales'.$query)->assertOk()->assertJsonPath('data.summary.target', 8000);
        DB::table('kpi_template_metrics')->where('id', $metricId)->update(['default_target' => null]);
        $this->getJson('/api/dashboards/sales'.$query)->assertOk()
            ->assertJsonPath('data.summary.achievement', null)->assertJsonPath('data.summary.below_target', 0)
            ->assertJsonPath('data.summary.without_target', 2)->assertJsonPath('data.ranking.0.target', null);
        $profileId = DB::table('kpi_staff_profiles')->where('employee_id', DB::table('employees')->where('code', 'SAL-001')->value('id'))->value('id');
        DB::table('kpi_template_metrics')->where('id', $metricId)->update(['default_target' => 4000]);
        DB::table('kpi_staff_target_items')->insert(['kpi_staff_profile_id' => $profileId, 'kpi_template_metric_id' => $metricId, 'target_value' => 0]);
        DB::table('employees')->where('code', 'SAL-002')->update(['deleted_at' => now()]);
        $this->getJson('/api/dashboards/sales'.$query)->assertOk()->assertJsonCount(1, 'data.ranking')
            ->assertJsonPath('data.summary.target', 0)->assertJsonPath('data.ranking.0.target', 0)
            ->assertJsonPath('data.summary.below_target', 0)->assertJsonPath('data.summary.without_target', 1);
    }

    public function test_refresh_bypasses_cached_dashboard_values(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());
        $this->getJson('/api/dashboards/sales?month=2026-08-01')->assertJsonPath('data.summary.sales', 117000);
        DB::table('invoices')->where('code', 'INV-202608-0001')->update(['total' => 46000]);
        $this->getJson('/api/dashboards/sales?month=2026-08-01&refresh=1')->assertOk()->assertJsonPath('data.summary.sales', 127000);
    }

    public function test_finance_charts_match_partial_period_and_month_end_trends_have_unique_months(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $this->actingAs(User::where('email', 'owner@valley.test')->firstOrFail());
        $query = '?date_from=2026-08-17&date_to=2026-08-17&refresh=1';
        $before = $this->getJson('/api/dashboards/finance'.$query)->assertOk()->json('data.summary.expenses');
        DB::table('expenses')->insert(['code' => 'KPI-VEHICLE-EXP', 'expense_date' => '2026-08-17', 'expense_type' => 'outdoor', 'category' => 'vehicle_cost', 'description' => 'Vehicle expense', 'amount' => 1234, 'status' => 'approved']);
        $summary = $this->getJson('/api/dashboards/finance'.$query)->assertOk()->json('data.summary');
        $this->assertEquals($before + 1234, $summary['expenses']);
        $this->getJson('/api/dashboard-charts/finance'.$query)->assertOk()
            ->assertJsonPath('data.profit_trend.0.revenue', $summary['revenue'])
            ->assertJsonPath('data.profit_trend.0.expense', $summary['expenses'])
            ->assertJsonCount(1, 'data.cash_flow');
        $this->getJson('/api/dashboard-charts/sales?date=2026-08-31&refresh=1')->assertOk()
            ->assertJsonPath('data.sales_trend.0.label', 'Mar')->assertJsonPath('data.sales_trend.1.label', 'Apr')
            ->assertJsonPath('data.sales_trend.2.label', 'May')->assertJsonPath('data.sales_trend.3.label', 'Jun');
    }
}
