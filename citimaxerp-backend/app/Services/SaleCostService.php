<?php

namespace App\Services;

use App\Models\CreditNote;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * What goods cost when they leave or come back, for the ledger's Cost of Goods Sold. Costed
 * the same way as Reports > Profit (ProfitReportController), so the Income Statement and the
 * Profit report agree:
 *  1. the buying cost of the batches the stock actually left (the order's sale movements, less
 *     returns from edits);
 *  2. else the item's average batch cost x pieces;
 *  3. else its Cost Price x pieces;
 *  else nothing (the item has no cost anywhere - fill in its Cost Price).
 */
class SaleCostService
{
    public function orderCost(Order $order): float
    {
        $items = DB::table('order_items')->where('order_id', $order->id)->whereNotNull('product_id')
            ->groupBy('product_id')
            ->selectRaw('product_id, sum(coalesce(base_quantity, quantity))::float pieces')
            ->get();
        if ($items->isEmpty()) {
            return 0.0;
        }

        $moved = DB::table('inventory_movements')
            ->where('reference_type', 'order')->where('reference_id', $order->id)
            ->whereIn('type', ['sale', 'return'])->where('unit_cost', '>', 0)
            ->groupBy('product_id')
            ->selectRaw('product_id, sum(-quantity)::float q, sum(-quantity * unit_cost)::float c')
            ->get()->keyBy('product_id');

        $fallback = $this->fallbackCosts($items->pluck('product_id')->all());

        $total = 0.0;
        foreach ($items as $item) {
            $m = $moved[$item->product_id] ?? null;
            if ($m && $m->q > 0) {
                $total += (float) $m->c;
            } elseif (isset($fallback[$item->product_id])) {
                $total += $fallback[$item->product_id] * (float) $item->pieces;
            }
        }

        return round($total, 2);
    }

    /**
     * A past sale (brought over from the old system) never took stock here and its order lines name
     * generic items ("Syringe"), so it is costed from its invoice lines, which name the real item -
     * line by line exactly as Reports > Profit does: the cost its stock left at where it moved,
     * else the item's average batch cost x pieces, else its Cost Price x pieces.
     */
    public function invoicedCost(Order $order): float
    {
        $lines = DB::table('invoice_line_items as li')->join('invoices as i', 'i.id', '=', 'li.invoice_id')
            ->where('i.order_id', $order->id)
            ->where(fn ($q) => $q->whereNull('i.type')->orWhereNotIn('i.type', ['proforma', 'credit_note']))
            ->whereRaw("coalesce(i.status, '') not in ('void', 'cancelled')")
            ->where('i.invoice_number', 'not like', \App\Models\Invoice::DEBIT_PREFIX . '%')
            ->where('li.quantity', '>', 0)
            ->get(['li.product_id', 'li.unit', 'li.quantity']);
        if ($lines->isEmpty()) {
            return 0.0;
        }

        $moved = DB::table('inventory_movements')
            ->where('reference_type', 'order')->where('reference_id', $order->id)
            ->whereIn('type', ['sale', 'return'])->where('unit_cost', '>', 0)
            ->groupBy('product_id')
            ->selectRaw('product_id, sum(-quantity)::float q, sum(-quantity * unit_cost)::float c')
            ->get()->keyBy('product_id');
        $orderPieces = DB::table('order_items')->where('order_id', $order->id)->groupBy('product_id')
            ->selectRaw('product_id, sum(quantity)::float q, sum(coalesce(base_quantity, quantity))::float b')
            ->get()->keyBy('product_id');
        $share = [];
        foreach ($lines as $l) {
            $share[$l->product_id] = ($share[$l->product_id] ?? 0) + (float) $l->quantity;
        }
        $fallback = $this->fallbackCosts($lines->pluck('product_id')->filter()->unique()->values()->all());

        $total = 0.0;
        foreach ($lines as $l) {
            $q = (float) $l->quantity;
            $m = $l->product_id ? ($moved[$l->product_id] ?? null) : null;
            if ($m && $m->q > 0) {
                $total += $m->c * ($q / max($share[$l->product_id], 1e-9));
                continue;
            }
            if (!$l->product_id || !isset($fallback[$l->product_id])) {
                continue;
            }
            $o = $orderPieces[$l->product_id] ?? null;
            $pieces = $o && $o->q > 0 ? $q * ($o->b / $o->q) : $q * PackagingCalculatorService::piecesPerPack($l->unit);
            $total += $fallback[$l->product_id] * $pieces;
        }

        return round($total, 2);
    }

    /** The goods an issued credit note put back, at the cost recorded on their return movements. */
    public function creditNoteCost(CreditNote $note): float
    {
        $rows = DB::table('inventory_movements')
            ->where('reference_type', 'credit_note')->where('reference_id', $note->id)
            ->get(['product_id', 'quantity', 'unit_cost']);
        if ($rows->isEmpty()) {
            return 0.0;
        }

        $fallback = $this->fallbackCosts($rows->pluck('product_id')->filter()->unique()->values()->all());

        $total = 0.0;
        foreach ($rows as $r) {
            $cost = (float) $r->unit_cost > 0 ? (float) $r->unit_cost : ($fallback[$r->product_id] ?? 0.0);
            $total += abs((float) $r->quantity) * $cost;
        }

        return round($total, 2);
    }

    /** product_id => cost per piece: average batch cost, else Cost Price. */
    public function fallbackCosts(array $productIds): array
    {
        if (!$productIds) {
            return [];
        }
        $costs = DB::table('products')->whereIn('id', $productIds)->where('unit_cost', '>', 0)
            ->pluck('unit_cost', 'id')->map(fn ($c) => (float) $c)->all();
        $batch = DB::table('inventory_batches')->whereIn('product_id', $productIds)->where('unit_cost', '>', 0)
            ->groupBy('product_id')
            ->selectRaw('product_id, sum(greatest(quantity_received, 1) * unit_cost) / sum(greatest(quantity_received, 1)) c')
            ->pluck('c', 'product_id')->map(fn ($c) => (float) $c)->all();

        return $batch + $costs;
    }
}
