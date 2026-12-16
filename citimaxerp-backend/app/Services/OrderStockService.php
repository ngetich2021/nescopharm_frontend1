<?php

namespace App\Services;

use App\Models\InventoryBatch;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * An order takes its stock out of inventory as soon as a dispatch is raised for it (credit
 * sales), or a receipt is recorded (counter / cash sales, which never get a dispatch), whichever
 * comes first. A cancelled or rejected dispatch puts it back. Until then its lines leave stock
 * untouched.
 */
class OrderStockService
{
    public function shouldTakeStock(Order $order): bool
    {
        return $this->isDispatched($order) || $this->hasReceipt($order);
    }

    // A dispatch has been raised and not cancelled or rejected - the goods are committed to go.
    public function isDispatched(Order $order): bool
    {
        return DB::table('order_dispatches')
            ->where('order_id', $order->id)
            ->where('status', '!=', 'cancelled')
            ->where('approval_status', '!=', 'rejected')
            ->exists();
    }

    public function hasReceipt(Order $order): bool
    {
        $invoiceIds = DB::table('invoices')->where('order_id', $order->id)->pluck('id');

        return Payment::query()
            ->where('amount_paid', '>', 0)
            ->where('status', '!=', 'refunded')
            ->whereRaw('amount_paid - COALESCE(amount_refunded, 0) > 0')
            ->where(function ($q) use ($order, $invoiceIds) {
                $q->where('order_id', $order->id);
                if ($invoiceIds->isNotEmpty()) {
                    $q->orWhereIn('invoice_id', $invoiceIds)
                        ->orWhereIn('id', DB::table('payment_allocations')->whereIn('invoice_id', $invoiceIds)->select('payment_id'));
                }
            })
            ->exists();
    }

    public function sync(Order $order): void
    {
        if ($this->shouldTakeStock($order)) {
            $this->deduct($order);
        } else {
            $this->restore($order, "Order {$order->order_number}: no longer dispatched or receipted");
        }
    }

    // Only an order already flagged as a past sale; the date alone no longer makes one (25/11/2026).
    private function isPastSale(Order $order): bool
    {
        return (bool) $order->is_historical;
    }

    public function deduct(Order $order): void
    {
        // A sale imported from the previous system left stock before the opening balances were taken.
        if ($order->stock_deducted_at || $order->status === 'cancelled' || $this->isPastSale($order)) {
            return;
        }

        $order->loadMissing('orderItems.product', 'orderItems.variant');
        if ($order->orderItems->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($order) {
            foreach ($order->orderItems as $item) {
                if (!$item->product || !$item->product->track_inventory) {
                    continue;
                }
                $target = $item->variant_id ? ($item->variant ?? ProductVariant::find($item->variant_id)) : $item->product;
                if (!$target) {
                    continue;
                }
                $qty = (int) ($item->base_quantity ?: $item->quantity);

                $result = $target->allocateStockFEFO($qty, [
                    'reference_type' => 'order',
                    'reference_id' => $order->id,
                    'reference_number' => $order->order_number,
                    'notes' => "Order {$order->order_number} receipted",
                ]);
                $item->batch_allocations = $result['allocations'] ?: null;
                $item->save();
                // Money is always received, so a short shelf can't refuse the receipt that triggers
                // this: take what is there (stock can't go below zero) and log the shortfall.
                $onShelf = (int) $target->newQuery()->whereKey($target->getKey())->lockForUpdate()->value('stock_quantity');
                $take = min($qty, max(0, $onShelf));
                if ($take > 0) {
                    $target->decrement('stock_quantity', $take);
                }
                if ($take < $qty) {
                    Log::warning('Order took less stock than ordered', [
                        'order' => $order->order_number,
                        'product_id' => $item->product_id,
                        'variant_id' => $item->variant_id,
                        'ordered' => $qty,
                        'taken' => $take,
                    ]);
                }
                $this->stampInvoiceLines($order, $item->product_id, $item->variant_id, $result['allocations']);
            }

            $order->stock_deducted_at = now();
            $order->saveQuietly();
            $this->postCost($order);
        });
    }

    public function restore(Order $order, string $note): void
    {
        // Past sales never move stock either way: editing or deleting one returns nothing.
        if (!$order->stock_deducted_at || $this->isPastSale($order)) {
            return;
        }

        DB::transaction(function () use ($order, $note) {
            $order->loadMissing('orderItems.product');

            foreach ($order->orderItems as $item) {
                if ($item->product && $item->product->track_inventory) {
                    $target = $item->variant_id ? ProductVariant::find($item->variant_id) : $item->product;
                    // Only what its batches gave up comes back: a short order took less than it ordered.
                    $taken = collect($item->batch_allocations ?? [])->sum(fn ($a) => (int) ($a['quantity'] ?? 0));
                    $target?->increment('stock_quantity', $taken ?: (int) ($item->base_quantity ?: $item->quantity));
                }
                foreach ($item->batch_allocations ?? [] as $allocation) {
                    InventoryBatch::find($allocation['batch_id'] ?? null)?->restoreFromSale((int) $allocation['quantity'], [
                        'reference_type' => 'order',
                        'reference_id' => $order->id,
                        'reference_number' => $order->order_number,
                    ], $note);
                }
                $item->batch_allocations = null;
                $item->save();
            }

            $order->stock_deducted_at = null;
            $order->saveQuietly();
            $this->postCost($order);
        });
    }

    // Cost of Sales follows the stock (saveQuietly fires no observer): posted once this commits.
    protected function postCost(Order $order): void
    {
        app(\App\Observers\LedgerSyncObserver::class)->saved($order);
    }

    // Stamp real FEFO allocations onto invoice lines (replaces any preview data).
    protected function stampInvoiceLines(Order $order, string $productId, ?string $variantId, array $allocations): void
    {
        if (empty($allocations)) {
            return;
        }
        $lines = \App\Models\InvoiceLineItem::whereIn('invoice_id', DB::table('invoices')->where('order_id', $order->id)->pluck('id'))
            ->where('product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->get();

        foreach ($lines as $line) {
            $metadata = $line->metadata ?? [];
            $metadata['batches'] = collect($allocations)->map(fn ($a) => [
                'batch_number' => $a['batch_number'] ?? null,
                'expiry_date' => $a['expiry_date'] ?? null,
                'quantity' => $a['quantity'] ?? null,
            ])->values()->all();
            $line->batch_number = collect($allocations)->pluck('batch_number')->filter()->unique()->implode(', ');
            $line->expiry_date = collect($allocations)->pluck('expiry_date')->filter()->sort()->first();
            $line->metadata = $metadata;
            $line->saveQuietly();
        }
    }

    /** Orders a payment counts as a receipt for: directly, through its invoice, or through allocations. */
    public function ordersForPayment(Payment $payment): \Illuminate\Support\Collection
    {
        $invoiceIds = collect([$payment->invoice_id])
            ->merge(DB::table('payment_allocations')->where('payment_id', $payment->id)->pluck('invoice_id'))
            ->filter();
        $orderIds = DB::table('invoices')->whereIn('id', $invoiceIds)->pluck('order_id')
            ->push($payment->order_id)
            ->filter()
            ->unique();

        return Order::whereIn('id', $orderIds)->get();
    }
}
