<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DeliveryCostOfGoods
{
    public function byInvoice(Collection $invoiceIds): Collection
    {
        $deliveries = DB::table('deliveries')
            ->whereIn('invoice_id', $invoiceIds)
            ->whereIn('status', ['delivered', 'partially_delivered'])
            ->get(['id', 'invoice_id', 'warehouse_id']);
        $deliveryIds = $deliveries->pluck('id');

        $movements = DB::table('stock_movements')
            ->where('reference_type', 'delivery')
            ->whereIn('reference_id', $deliveryIds)
            ->whereIn('movement_type', ['delivery_issue', 'delivery_issue_reversal'])
            ->orderBy('id')
            ->get(['reference_id', 'warehouse_id', 'product_id', 'signed_quantity', 'unit_cost'])
            ->groupBy(['reference_id', 'warehouse_id', 'product_id']);

        $deliveredItems = DB::table('delivery_items')
            ->whereIn('delivery_id', $deliveryIds)
            ->where('delivered_quantity', '>', 0)
            ->selectRaw('delivery_id, product_id, SUM(delivered_quantity) as quantity')
            ->groupBy('delivery_id', 'product_id')
            ->get()->groupBy('delivery_id');

        $invoiceItems = DB::table('invoice_items')
            ->whereIn('invoice_id', $invoiceIds)
            ->where('quantity', '>', 0)
            ->selectRaw('invoice_id, product_id, SUM(quantity) as quantity')
            ->groupBy('invoice_id', 'product_id')
            ->get()->groupBy('invoice_id');

        return $deliveries->groupBy('invoice_id')->map(function (Collection $stops, $invoiceId) use ($deliveredItems, $invoiceItems, $movements) {
            // Multiple completed deliveries against one invoice cannot be allocated reliably.
            if ($stops->count() !== 1) {
                return null;
            }

            $stop = $stops->first();
            $sold = $deliveredItems->get($stop->id, collect())->keyBy('product_id');
            $billed = $invoiceItems->get($invoiceId, collect())->keyBy('product_id');
            if ($sold->isEmpty() || $sold->count() !== $billed->count()) {
                return null;
            }

            $unitCosts = [];
            $total = 0.0;
            foreach ($sold as $productId => $item) {
                $quantity = (float) $item->quantity;
                $billedQuantity = (float) ($billed->get($productId)?->quantity ?? 0);
                if ($productId === '' || abs($quantity - $billedQuantity) > 0.001) {
                    return null;
                }

                $issues = $movements->get($stop->id)?->get($stop->warehouse_id)?->get($productId, collect()) ?? collect();
                $unitCost = $this->issuedUnitCost($issues, $quantity);
                if ($unitCost === null) {
                    return null;
                }

                $unitCosts[$productId] = $unitCost;
                $total += round($quantity * $unitCost, 2);
            }

            return ['total' => round($total, 2), 'unit_costs' => $unitCosts];
        });
    }

    private function issuedUnitCost(Collection $issues, float $soldQuantity): ?float
    {
        $loaded = 0.0;
        $value = 0.0;
        foreach ($issues as $issue) {
            $change = -(float) $issue->signed_quantity;
            if ($change > 0) {
                if (! is_numeric($issue->unit_cost) || (float) $issue->unit_cost < 0) {
                    return null;
                }
                $value += $change * (float) $issue->unit_cost;
            } elseif ($change < 0) {
                if ($loaded <= 0 || $loaded + $change < -0.001) {
                    return null;
                }
                // A loading reversal removes stock at its historical loaded average.
                $value += $change * ($value / $loaded);
            }
            $loaded += $change;
        }

        return $loaded > 0 && $loaded + 0.001 >= $soldQuantity ? $value / $loaded : null;
    }
}
