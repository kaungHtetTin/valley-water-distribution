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

    public static function lockedQuantity(int $warehouseId, int $productId, array $excludedDeliveryIds = []): float
    {
        // Read the current reservations after locking the stock balance, even if
        // the caller already opened a transaction snapshot.
        return (float) self::query()
            ->where('deliveries.warehouse_id', $warehouseId)
            ->where('delivery_items.product_id', $productId)
            ->whereNotIn('deliveries.id', $excludedDeliveryIds)
            ->sharedLock()
            ->get(['delivery_items.planned_quantity'])
            ->sum('planned_quantity');
    }
}
