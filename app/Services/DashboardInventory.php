<?php

namespace App\Services;

use App\Support\StockReservation;
use Illuminate\Support\Facades\DB;

class DashboardInventory
{
    private const LOW_STOCK_THRESHOLD = 100;

    public function current(): array
    {
        $warehouses = DB::table('warehouses')->where('is_active', true)->select('id');
        $products = DB::table('products')->where('is_active', true)->select('id');
        $lines = StockReservation::warehouseBalances($warehouses, $products)
            ->join('warehouses', 'warehouses.id', '=', 'warehouse_stock.warehouse_id')
            ->join('products', 'products.id', '=', 'warehouse_stock.product_id')
            ->groupBy('warehouses.id', 'warehouses.name', 'products.id', 'products.sku', 'products.name', 'products.unit')
            ->select('warehouses.id as warehouse_id', 'warehouses.name as warehouse_name', 'products.id as product_id',
                'products.name as product_name', 'products.sku', 'products.unit')
            ->selectRaw('SUM(on_hand) AS total, SUM(reserved) AS reserved, SUM(on_hand - reserved) AS available, SUM(stock_value) AS stock_value')
            ->get();
        $low = $lines->where('available', '<=', self::LOW_STOCK_THRESHOLD)->sortBy('available');

        return [
            'value' => (float) $lines->sum('stock_value'),
            'warehouses' => (clone $warehouses)->count(),
            'low_stock_lines' => $low->count(),
            'out_of_stock_lines' => $lines->where('available', '<=', 0)->count(),
            'reserved_lines' => $lines->where('reserved', '>', 0)->count(),
            'threshold' => self::LOW_STOCK_THRESHOLD,
            'low_stock' => $low->take(10)->values(),
        ];
    }
}
