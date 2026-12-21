<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class StockReservation
{
    public static function query(): Builder
    {
        return DB::table('delivery_items')
            ->join('deliveries', 'deliveries.id', '=', 'delivery_items.delivery_id')
            ->whereIn('deliveries.status', ['planned', 'assigned'])
            ->whereNotNull('delivery_items.product_id')
            ->where('delivery_items.planned_quantity', '>', 0);
    }

    public static function orders(): Builder
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.status', ['confirmed', 'invoiced'])
            ->whereNotNull('orders.reservation_warehouse_id')
            ->whereNotNull('order_items.product_id')
            ->where('order_items.quantity', '>', 0);
    }

    public static function lockedQuantity(int $warehouseId, int $productId, array $excludedDeliveryIds = [], array $excludedOrderIds = []): float
    {
        // Read the current reservations after locking the stock balance, even if
        // the caller already opened a transaction snapshot.
        // Read deliveries first so cancelling a trip cannot move a reservation
        // to its still-confirmed order between reads and cause it to be missed.
        $deliveries = self::query()
            ->where('deliveries.warehouse_id', $warehouseId)
            ->where('delivery_items.product_id', $productId)
            ->whereNotIn('deliveries.id', $excludedDeliveryIds)
            ->sharedLock()
            ->get(['delivery_items.planned_quantity'])
            ->sum('planned_quantity');

        $orders = self::orders()
            ->where('orders.reservation_warehouse_id', $warehouseId)
            ->where('order_items.product_id', $productId)
            ->whereNotIn('orders.id', $excludedOrderIds)
            ->sharedLock()
            ->get(['order_items.quantity'])
            ->sum('quantity');

        return (float) ($orders + $deliveries);
    }
}
