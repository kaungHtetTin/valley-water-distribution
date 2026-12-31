<?php

namespace App\Services;

use App\Models\FinancialTransaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class BusinessOverview
{
    public function __construct(
        private readonly ProfitLossReport $profitLoss,
        private readonly CustomerCreditService $customerCredit,
        private readonly DashboardInventory $inventory,
    ) {}

    public function forPeriod(string $from, string $to, array $permissions): array
    {
        $can = fn (string $permission) => in_array("office.{$permission}.view", $permissions, true);
        $profit = $this->profitLoss->between(Carbon::parse($from), Carbon::parse($to), 'month');
        $overview = [
            'period' => ['date_from' => $from, 'date_to' => $to],
            'live_as_of' => now('Asia/Yangon')->toDateString(),
            'finance' => [
                'net_sales' => $profit['revenue'],
                'net_profit' => $profit['net_profit'],
                'costs' => $profit['costs'],
                'margin_percent' => $profit['margin_percent'],
                'uncosted_records' => $profit['uncosted_records'],
            ],
            'attention' => [],
        ];

        if ($can('finance.books')) {
            $overview['finance']['cash_flow'] = CashFlowSummary::calculate(FinancialTransaction::query(), $from, $to, true);
        }
        if ($can('finance.receivables')) {
            $overview['finance']['receivable'] = (float) DB::table('customers')->where('is_active', true)->pluck('id')
                ->sum(fn ($id) => $this->customerCredit->outstanding((int) $id));
        }
        if ($can('finance.suppliers')) {
            $overview['finance']['payable'] = (float) DB::table('supplier_ledger_entries')
                ->selectRaw('SUM(credit - debit) AS balance')->value('balance');
        }

        if ($can('orders')) {
            $orders = DB::table('orders')->whereNull('original_order_id')->whereIn('payment_type', ['cash', 'credit']);
            $overview['sales'] = [
                'orders' => (clone $orders)->where('status', '!=', 'cancelled')->whereBetween('order_date', [$from, $to])->count(),
                'new_customers' => DB::table('customers')->whereNull('deleted_at')
                    ->whereBetween('created_at', ["{$from} 00:00:00", "{$to} 23:59:59"])->count(),
            ];
            $overview['attention']['pending_orders'] = $orders->where('status', 'pending')->count();
        }
        if ($can('deliveries')) {
            $stops = DB::table('deliveries')->whereBetween('planned_date', [$from, $to])->where('status', '!=', 'cancelled')
                ->groupBy('status')->selectRaw('status, COUNT(*) AS stops')->pluck('stops', 'status');
            $overview['delivery'] = [
                'stops' => (int) $stops->sum(),
                'delivered' => (int) $stops->get('delivered', 0),
                'partial' => (int) $stops->get('partially_delivered', 0),
                'failed' => (int) $stops->get('failed', 0),
            ];
            $overview['attention']['open_stops'] = DB::table('deliveries')
                ->whereIn('status', ['planned', 'assigned', 'loading', 'on_route'])
                ->where('planned_date', '<=', $overview['live_as_of'])->count();
        }
        if ($can('inventory')) {
            $overview['stock'] = $this->inventory->current();
        }

        if ($can('employees')) {
            $overview['people']['active'] = DB::table('employees')->where('is_active', true)->whereNull('deleted_at')->count();
        }
        if ($can('payroll')) {
            $overview['people']['payroll_cost'] = $profit['costs']['payroll'];
            $overview['attention']['draft_payroll'] = DB::table('payrolls')->where('status', 'draft')->count();
            $overview['attention']['unpaid_payroll'] = DB::table('payrolls')->where('status', 'approved')->count();
        }
        if ($can('kpi')) {
            $reviews = DB::table('kpi_results')->join('kpi_periods', 'kpi_periods.id', '=', 'kpi_results.kpi_period_id')
                ->whereBetween('kpi_periods.month', [substr($from, 0, 7), substr($to, 0, 7)])
                ->groupBy('kpi_results.status')->selectRaw('kpi_results.status, COUNT(*) AS results')->pluck('results', 'status');
            $overview['people']['reviews'] = (int) $reviews->sum();
            $overview['people']['approved_reviews'] = (int) $reviews->get('approved', 0);
        }
        foreach ([
            'finance.collections' => ['submitted_collections', 'collections'],
            'finance.expenses' => ['submitted_expenses', 'expenses'],
            'vehicle-costs' => ['submitted_vehicle_records', 'vehicle_costs'],
        ] as $permission => [$key, $table]) {
            if ($can($permission)) {
                $overview['attention'][$key] = DB::table($table)->where('status', 'submitted')->count();
            }
        }

        return $overview;
    }
}
