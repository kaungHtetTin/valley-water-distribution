<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProfitLossReport
{
    public function __construct(private readonly DeliveryCostOfGoods $deliveryCosts) {}

    public function between(Carbon $fromDate, Carbon $toDate, string $granularity): array
    {
        $from = $fromDate->toDateString();
        $to = $toDate->toDateString();

        $trend = [];
        $cursor = $granularity === 'day' ? $fromDate->copy() : $fromDate->copy()->startOfMonth();
        while ($cursor->lte($toDate)) {
            $key = $granularity === 'day' ? $cursor->format('Y-m-d') : $cursor->format('Y-m');
            $trend[$key] = [
                'key' => $key,
                'label' => $granularity === 'day' ? $cursor->format('M j') : $cursor->format('M'),
                'invoice_revenue' => 0.0,
                'cogs' => 0.0,
                'uncosted_records' => 0,
                'sales_returns' => 0.0,
                'payroll' => 0.0,
                'vehicle' => 0.0,
                'outdoor_employee' => 0.0,
                'daily_expense' => 0.0,
            ];
            $granularity === 'day' ? $cursor->addDay() : $cursor->addMonth();
        }

        $addTrend = function ($date, string $field, float $amount) use (&$trend, $granularity) {
            $key = Carbon::parse($date)->format($granularity === 'day' ? 'Y-m-d' : 'Y-m');
            $trend[$key][$field] += $amount;
        };

        $eligibleInvoices = DB::table('invoices')
            ->join('orders', 'invoices.order_id', '=', 'orders.id')
            ->whereIn('orders.payment_type', ['cash', 'credit'])
            ->whereNotIn('invoices.status', ['draft', 'cancelled', 'failed']);
        $invoiceRows = (clone $eligibleInvoices)
            ->whereBetween('invoices.invoice_date', [$from, $to])
            ->get(['invoices.id', 'invoices.invoice_date', 'invoices.total']);

        $salesReturns = DB::table('orders')
            ->whereNotNull('original_order_id')
            ->where('status', 'confirmed')
            ->whereBetween('order_date', [$from, $to])
            ->get(['id', 'original_order_id', 'order_date', 'total']);
        $originalInvoices = (clone $eligibleInvoices)
            ->whereIn('orders.id', $salesReturns->pluck('original_order_id')->unique()->values())
            ->get(['invoices.id', 'orders.id as order_id'])
            ->groupBy('order_id');
        $goodReturns = DB::table('order_items')
            ->whereIn('order_id', $salesReturns->pluck('id'))
            ->where('item_type', 'sales_return')
            ->where('return_condition', 'good')
            ->get(['order_id', 'product_id', 'quantity'])
            ->groupBy('order_id');
        $invoiceCosts = $this->deliveryCosts->byInvoice(
            $invoiceRows->pluck('id')->merge($originalInvoices->flatten(1)->pluck('id'))->unique()->values()
        );

        foreach ($invoiceRows as $row) {
            $addTrend($row->invoice_date, 'invoice_revenue', (float) $row->total);
            $cost = $invoiceCosts->get($row->id);
            if ($cost === null) {
                $addTrend($row->invoice_date, 'uncosted_records', 1);
            } else {
                $addTrend($row->invoice_date, 'cogs', $cost['total']);
            }
        }

        foreach ($salesReturns as $row) {
            $addTrend($row->order_date, 'sales_returns', (float) $row->total);
            $originals = $originalInvoices->get($row->original_order_id, collect());
            $cost = $originals->count() === 1 ? $invoiceCosts->get($originals->first()->id) : null;
            foreach ($goodReturns->get($row->id, collect()) as $item) {
                $unitCost = $cost['unit_costs'][$item->product_id] ?? null;
                if ($unitCost === null) {
                    $addTrend($row->order_date, 'uncosted_records', 1);
                } else {
                    $addTrend($row->order_date, 'cogs', -round((float) $item->quantity * $unitCost, 2));
                }
            }
        }

        $payrollRows = DB::table('payrolls')
            ->whereIn('status', ['approved', 'paid'])
            ->whereBetween('period_end', [$from, $to])
            ->get(['period_end', 'total_net']);
        foreach ($payrollRows as $row) {
            $addTrend($row->period_end, 'payroll', (float) $row->total_net);
        }

        $expenseRows = DB::table('expenses')
            ->where('status', 'approved')
            ->whereBetween('expense_date', [$from, $to])
            ->get(['expense_date', 'expense_type', 'category', 'amount']);
        $vehicleRows = DB::table('vehicle_costs')
            ->where('status', 'approved')
            ->where('record_type', 'cost')
            ->whereBetween('cost_date', [$from, $to])
            ->get(['cost_date', 'cost_type', 'amount']);

        $costCategories = ['Payroll' => (float) $payrollRows->sum('total_net')];
        foreach ($expenseRows as $row) {
            $amount = (float) $row->amount;
            if ($row->category === 'vehicle_cost') {
                $field = 'vehicle';
                $category = 'Vehicle · Legacy expense';
            } elseif ($row->expense_type === 'outdoor') {
                $field = 'outdoor_employee';
                $category = 'Outdoor · '.Str::headline($row->category);
            } else {
                $field = 'daily_expense';
                $category = 'Daily · '.Str::headline($row->category);
            }
            $addTrend($row->expense_date, $field, $amount);
            $costCategories[$category] = ($costCategories[$category] ?? 0) + $amount;
        }
        foreach ($vehicleRows as $row) {
            $amount = (float) $row->amount;
            $addTrend($row->cost_date, 'vehicle', $amount);
            $category = 'Vehicle · '.Str::headline($row->cost_type);
            $costCategories[$category] = ($costCategories[$category] ?? 0) + $amount;
        }

        $trend = collect($trend)->map(function ($item) {
            $item['revenue'] = round($item['invoice_revenue'] - $item['sales_returns'], 2);
            $item['operating_cost'] = $item['payroll'] + $item['vehicle'] + $item['outdoor_employee'] + $item['daily_expense'];
            $item['cogs'] = $item['uncosted_records'] > 0 ? null : round($item['cogs'], 2);
            $item['cost'] = $item['cogs'] === null ? null : round($item['operating_cost'] + $item['cogs'], 2);
            $item['net_profit'] = $item['cost'] === null ? null : round($item['revenue'] - $item['cost'], 2);

            return $item;
        })->values();
        $revenue = (float) $trend->sum('revenue');
        $costs = [
            'payroll' => (float) $trend->sum('payroll'),
            'vehicle' => (float) $trend->sum('vehicle'),
            'outdoor_employee' => (float) $trend->sum('outdoor_employee'),
            'daily_expense' => (float) $trend->sum('daily_expense'),
        ];
        $costs['operating_total'] = array_sum($costs);
        $uncostedRecords = (int) $trend->sum('uncosted_records');
        $costs['cogs'] = $uncostedRecords === 0 ? round($trend->sum('cogs'), 2) : null;
        $costs['total'] = $costs['cogs'] === null ? null : round($costs['operating_total'] + $costs['cogs'], 2);
        $netProfit = $costs['total'] === null ? null : round($revenue - $costs['total'], 2);
        arsort($costCategories);
        $activePeriods = $trend->filter(fn ($item) => $item['invoice_revenue'] != 0 || $item['sales_returns'] != 0 || $item['operating_cost'] != 0);
        $costedPeriods = $activePeriods->whereNotNull('net_profit');

        return [
            'period' => ['date_from' => $from, 'date_to' => $to, 'granularity' => $granularity],
            'invoice_revenue' => (float) $trend->sum('invoice_revenue'),
            'sales_returns' => (float) $trend->sum('sales_returns'),
            'revenue' => $revenue,
            'costs' => $costs,
            'net_profit' => $netProfit,
            'uncosted_records' => $uncostedRecords,
            'margin_percent' => $netProfit !== null && $revenue > 0 ? round($netProfit / $revenue * 100, 2) : null,
            'trend' => $trend,
            'expense_breakdown' => collect([
                ['key' => 'payroll', 'label' => 'Payroll', 'amount' => $costs['payroll']],
                ['key' => 'vehicle', 'label' => 'Vehicle costs', 'amount' => $costs['vehicle']],
                ['key' => 'outdoor_employee', 'label' => 'Outdoor employee', 'amount' => $costs['outdoor_employee']],
                ['key' => 'daily_expense', 'label' => 'Daily expenses', 'amount' => $costs['daily_expense']],
            ])->filter(fn ($item) => $item['amount'] > 0)->values(),
            'cost_categories' => collect($costCategories)->map(fn ($amount, $category) => ['label' => $category, 'amount' => (float) $amount])->values(),
            'analysis' => [
                'average_revenue' => $activePeriods->count() ? (float) $activePeriods->avg('revenue') : 0,
                'average_cost' => $costedPeriods->isNotEmpty() ? (float) $costedPeriods->avg('cost') : null,
                'profitable_periods' => $costedPeriods->where('net_profit', '>', 0)->count(),
                'loss_periods' => $costedPeriods->where('net_profit', '<', 0)->count(),
            ],
        ];
    }
}
