<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;

class CashFlowSummary
{
    public static function period(Builder $book, ?string $from, ?string $to): Builder
    {
        return (clone $book)
            ->when($from, fn ($query) => $query->where('transaction_date', '>=', $from))
            ->when($to, fn ($query) => $query->where('transaction_date', '<=', $to));
    }

    public static function calculate(Builder $book, ?string $from, ?string $to, bool $combined): array
    {
        $opening = $from === null ? 0.0 : (float) (clone $book)
            ->where('transaction_date', '<', $from)
            ->selectRaw("SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END) AS net")->value('net');
        $totals = self::period($book, $from, $to)->selectRaw("
            COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE 0 END), 0) AS inflow,
            COALESCE(SUM(CASE WHEN direction = 'out' THEN amount ELSE 0 END), 0) AS outflow,
            COALESCE(SUM(CASE WHEN category = 'transfer' AND direction = 'in' THEN amount ELSE 0 END), 0) AS transfer_in,
            COALESCE(SUM(CASE WHEN category = 'transfer' AND direction = 'out' THEN amount ELSE 0 END), 0) AS transfer_out
        ")->first();
        $transferIn = $combined ? (float) $totals->transfer_in : 0.0;
        $transferOut = $combined ? (float) $totals->transfer_out : 0.0;
        $inflow = round((float) $totals->inflow - $transferIn, 2);
        $outflow = round((float) $totals->outflow - $transferOut, 2);

        return [
            'opening_balance' => $opening,
            'inflow' => $inflow,
            'outflow' => $outflow,
            'movement' => round($inflow - $outflow, 2),
            'transfer_movement' => round($transferIn - $transferOut, 2),
            // Closing follows each posting, including transfers whose counterpart is outside the period.
            'balance' => round($opening + $totals->inflow - $totals->outflow, 2),
        ];
    }
}
