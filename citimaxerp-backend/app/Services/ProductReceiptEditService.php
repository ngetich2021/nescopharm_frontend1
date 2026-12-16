<?php

namespace App\Services;

use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductReceipt;
use App\Models\ProductReceiptItem;
use App\Models\ProductVariant;
use App\Models\PurchaseOrderItem;
use App\Observers\InventoryMovementEtimsObserver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Editing a goods receipt (e.g. 144 boxes @ 490 corrected to 14,400 pieces @ 4.90). Each line is
 * changed in place, never deleted and recreated, and everything that hangs off it follows:
 *  - its batch: received / left in stock / buying cost / batch no. / expiry (what has already gone out
 *    of the batch stays out, so the quantity cannot go below it);
 *  - the item's stock, by the change to the batch (stock = sum of batches);
 *  - the cost on every sale and return already taken from that batch (Reports > Profit reads it there),
 *    and the cost-of-goods journal of those orders' dispatches;
 *  - the item's Cost Price, when this is its latest receipt;
 *  - the purchase order line (received, ordered when more came in, price when only this receipt is on it);
 *  - the supplier invoice and the goods-received journal (LedgerSyncObserver, from the saved lines);
 *  - eTIMS: the change in stock, as an adjustment.
 * Lines left out are removed (only while nothing from their batch has gone out); new lines are received.
 * Every change is returned as a sentence for the receipt's edit history.
 */
class ProductReceiptEditService
{
    /** @var string[] */
    protected array $changes = [];
    /** @var array<string, true> */
    protected array $ordersToRecost = [];
    protected array $creditNotesToRecost = [];

    /**
     * @param  array  $items  The receipt's lines as they should now be; a line with the id of an existing
     *                        line edits it, one without an id is new.
     * @param  callable  $receiveNew  fn (array $item): ProductReceiptItem - receives a new line exactly as a new receipt does.
     * @return string[] the changes, in words
     *
     * @throws \InvalidArgumentException with a message for the screen
     */
    public function applyItems(ProductReceipt $receipt, array $items, callable $receiveNew, ?string $userId): array
    {
        $this->changes = [];
        $this->ordersToRecost = [];
        $this->creditNotesToRecost = [];
        $old = ProductReceiptItem::with(['product:id,name', 'variant:id,name'])
            ->where('product_receipt_id', $receipt->id)->get()->keyBy('id');

        $keptIds = [];
        $newLines = [];
        foreach ($items as $index => $item) {
            $id = $item['id'] ?? null;
            $line = $id ? $old->get($id) : null;
            // A line moved to another item or size is the old one taken off and the new one received.
            if ($line && ($line->product_id !== ($item['product_id'] ?? null) || ($line->variant_id ?: null) !== (($item['variant_id'] ?? null) ?: null))) {
                $line = null;
            }
            if ($line) {
                $keptIds[$line->id] = true;
                $this->editLine($receipt, $line, $item, $index + 1, $userId);
            } else {
                $newLines[] = $item;
            }
        }

        foreach ($old as $line) {
            if (!isset($keptIds[$line->id])) {
                $this->removeLine($receipt, $line, $userId);
            }
        }

        foreach ($newLines as $item) {
            $created = $receiveNew($item);
            $this->changes[] = $this->name($created->fresh(['product', 'variant'])) . ': added, ' . $this->qty($created->quantity) . ' @ ' . $this->money($created->unit_price) . '.';
        }

        $this->rebuildReceiptMovements($receipt, $userId);
        $this->updateCostPrices($receipt);
        $this->recostDispatches();

        return $this->changes;
    }

    protected function editLine(ProductReceipt $receipt, ProductReceiptItem $line, array $item, int $lineNo, ?string $userId): void
    {
        $name = $this->name($line);
        $newQty = (int) $item['quantity'];
        $newPrice = round((float) ($item['unit_price'] ?? 0), 2);
        $newCost = round((float) ($item['unit_cost'] ?? $item['unit_price'] ?? 0), 2);
        $newBatchNo = array_key_exists('batch_number', $item) ? (trim((string) $item['batch_number']) ?: null) : $line->batch_number;
        $newExpiry = array_key_exists('expiry_date', $item) ? ($item['expiry_date'] ?: null) : ($line->expiry_date ? substr((string) $line->expiry_date, 0, 10) : null);

        $said = [];
        $batch = $this->batchOf($receipt, $line);

        if ($batch) {
            $out = max(0, (int) $batch->quantity_received - (int) $batch->quantity_available);
            if ($newQty < $out) {
                throw new \InvalidArgumentException("{$name} (line {$lineNo}): {$this->qty($out)} from batch {$batch->batch_number} have already gone out (sold, dispatched or returned), so the quantity cannot go below {$this->qty($out)}.");
            }
            $delta = $newQty - (int) $batch->quantity_received;
            $oldCost = round((float) $batch->unit_cost, 2);
            if ($delta !== 0) {
                $this->moveStock($line, $delta);
                $this->sendToEtims($receipt, $line, $delta, $userId);
            }
            $batch->quantity_received = $newQty;
            $batch->quantity_available = (int) $batch->quantity_available + $delta;
            $batch->unit_cost = $newCost;
            $batch->selling_price = $newPrice;
            if ($newBatchNo && $newBatchNo !== $batch->batch_number) {
                $batch->batch_number = $newBatchNo;
            }
            $batch->expiry_date = $newExpiry;
            $batch->save();
            $batch->updateStatus();

            if ($oldCost !== $newCost) {
                $this->recostBatchMovements($batch, $newCost);
            }
        } else {
            // Received without a batch: stock moves by the change on the line.
            $delta = $newQty - (int) $line->quantity;
            if ($delta !== 0) {
                $this->moveStock($line, $delta);
                $this->sendToEtims($receipt, $line, $delta, $userId);
            }
        }

        if ((int) $line->quantity !== $newQty) {
            $said[] = 'quantity ' . $this->qty($line->quantity) . ' to ' . $this->qty($newQty);
        }
        if (round((float) $line->unit_price, 2) !== $newPrice) {
            $said[] = 'unit price ' . $this->money($line->unit_price) . ' to ' . $this->money($newPrice);
        }
        if (($line->batch_number ?: null) !== $newBatchNo) {
            $said[] = 'batch ' . ($line->batch_number ?: 'none') . ' to ' . ($newBatchNo ?: 'none');
        }
        $oldExpiry = $line->expiry_date ? substr((string) $line->expiry_date, 0, 10) : null;
        if ($oldExpiry !== ($newExpiry ? substr((string) $newExpiry, 0, 10) : null)) {
            $said[] = 'expiry ' . $this->date($oldExpiry) . ' to ' . $this->date($newExpiry);
        }
        if ($said) {
            $this->changes[] = "{$name}: " . implode(', ', $said) . '.';
        }

        $line->quantity = $newQty;
        $line->unit_price = $newPrice;
        $line->batch_number = $newBatchNo;
        $line->expiry_date = $newExpiry;
        if (array_key_exists('notes', $item)) {
            $line->notes = $item['notes'] ?: null;
        }
        if (array_key_exists('purchase_order_item_id', $item)) {
            $line->purchase_order_item_id = $item['purchase_order_item_id'] ?: null;
        }
        $line->save();
    }

    protected function removeLine(ProductReceipt $receipt, ProductReceiptItem $line, ?string $userId): void
    {
        $name = $this->name($line);
        $batch = $this->batchOf($receipt, $line);
        if ($batch) {
            $out = max(0, (int) $batch->quantity_received - (int) $batch->quantity_available);
            if ($out > 0) {
                throw new \InvalidArgumentException("{$name}: {$this->qty($out)} from batch {$batch->batch_number} have already gone out (sold, dispatched or returned), so this line cannot be taken off the receipt. Correct its quantity instead (at least {$this->qty($out)}).");
            }
            $left = (int) $batch->quantity_available;
            $this->moveStock($line, -$left);
            $this->sendToEtims($receipt, $line, -$left, $userId);
            $batch->delete();
        } else {
            $this->moveStock($line, -(int) $line->quantity);
            $this->sendToEtims($receipt, $line, -(int) $line->quantity, $userId);
        }
        $this->changes[] = "{$name}: removed (was {$this->qty($line->quantity)} @ {$this->money($line->unit_price)}).";
        $line->delete();
    }

    /** The batch this receipt line brought in. */
    public function batchOf(ProductReceipt $receipt, ProductReceiptItem $line): ?InventoryBatch
    {
        if (!$line->product_id) {
            return null;
        }
        $query = fn () => InventoryBatch::where('product_receipt_id', $receipt->id)
            ->where('product_id', $line->product_id)
            ->when($line->variant_id, fn ($q) => $q->where('variant_id', $line->variant_id), fn ($q) => $q->whereNull('variant_id'));

        return ($line->batch_number ? $query()->where('batch_number', $line->batch_number)->lockForUpdate()->first() : null)
            ?? $query()->lockForUpdate()->orderBy('created_at')->first();
    }

    /** The item's (or size's) stock, by the change to its batch; a size's parent follows (ProductVariant observer). */
    protected function moveStock(ProductReceiptItem $line, int $delta): void
    {
        if ($delta === 0 || !$line->product_id) {
            return;
        }
        $target = $line->variant_id ? ProductVariant::find($line->variant_id) : Product::find($line->product_id);
        if (!$target) {
            return;
        }
        $target->stock_quantity = (int) $target->stock_quantity + $delta;
        if (array_key_exists('on_hand', $target->getAttributes())) {
            $target->on_hand = (int) $target->on_hand + $delta;
        }
        $target->save();
    }

    protected function sendToEtims(ProductReceipt $receipt, ProductReceiptItem $line, int $delta, ?string $userId): void
    {
        if ($delta !== 0 && $line->product_id) {
            InventoryMovementEtimsObserver::send((string) $receipt->company_id, (string) $line->product_id, $delta, 'adjustment', 'product_receipt_edit:' . $line->id . ':' . now()->timestamp);
        }
    }

    /** Sales, dispatches and returns already taken from the batch carry its new buying cost. */
    protected function recostBatchMovements(InventoryBatch $batch, float $cost): void
    {
        $movements = InventoryMovement::where('batch_id', $batch->id)
            ->where(fn ($q) => $q->whereNull('reference_type')->orWhere('reference_type', '!=', 'product_receipt'))
            ->get(['id', 'quantity', 'reference_type', 'reference_id']);
        foreach ($movements as $m) {
            DB::table('inventory_movements')->where('id', $m->id)->update([
                'unit_cost' => $cost,
                'total_cost' => round(abs((int) $m->quantity) * $cost, 2),
                'updated_at' => now(),
            ]);
            if ($m->reference_type === 'order' && $m->reference_id) {
                $this->ordersToRecost[$m->reference_id] = true;
            }
            if ($m->reference_type === 'credit_note' && $m->reference_id) {
                $this->creditNotesToRecost[$m->reference_id] = true;
            }
        }
    }

    /** The receipt's own stock-in movements, one per line, as the lines now are (dated on the receipt). */
    protected function rebuildReceiptMovements(ProductReceipt $receipt, ?string $userId): void
    {
        $previous = InventoryMovement::where('reference_type', 'product_receipt')->where('reference_id', $receipt->id)->get();
        $before = [];
        foreach ($previous as $m) {
            $key = $m->product_id . '|' . ($m->variant_id ?? '');
            $before[$key] ??= (int) $m->quantity_before;
        }
        DB::table('inventory_movements')->where('reference_type', 'product_receipt')->where('reference_id', $receipt->id)->delete();

        $rows = [];
        foreach (ProductReceiptItem::where('product_receipt_id', $receipt->id)->whereNotNull('product_id')->get() as $line) {
            $key = $line->product_id . '|' . ($line->variant_id ?? '');
            $start = $before[$key] ?? 0;
            $qty = (int) $line->quantity;
            $cost = (float) $line->unit_price;
            $batch = $this->batchOf($receipt, $line);
            $rows[] = [
                'id' => (string) Str::uuid(),
                'company_id' => $receipt->company_id,
                'store_id' => $receipt->store_id,
                'product_id' => $line->product_id,
                'variant_id' => $line->variant_id,
                'batch_id' => $batch?->id,
                'type' => 'receipt',
                'quantity' => $qty,
                'quantity_before' => $start,
                'quantity_after' => $start + $qty,
                'reference_type' => 'product_receipt',
                'reference_id' => (string) $receipt->id,
                'reference_number' => $receipt->product_receipt_number,
                'unit_cost' => $batch ? (float) $batch->unit_cost : $cost,
                'unit_price' => $cost,
                'total_cost' => round($qty * ($batch ? (float) $batch->unit_cost : $cost), 2),
                'movement_date' => $receipt->created_at ?? now(),
                'created_by' => $userId ?? $receipt->received_by,
                'notes' => null,
                'created_at' => $previous->first()?->created_at ?? now(),
                'updated_at' => now(),
            ];
        }
        if ($rows) {
            DB::table('inventory_movements')->insert($rows);
        }
    }

    /** An item's Cost Price is its latest buying price: set it when this receipt is the item's latest. */
    protected function updateCostPrices(ProductReceipt $receipt): void
    {
        $lines = ProductReceiptItem::where('product_receipt_id', $receipt->id)->whereNotNull('product_id')->get();
        foreach ($lines->groupBy('product_id') as $productId => $productLines) {
            $latest = DB::table('product_receipt_items as i')
                ->join('product_receipts as r', 'r.id', '=', 'i.product_receipt_id')
                ->where('i.product_id', $productId)
                ->orderByDesc('r.created_at')->value('r.id');
            if ($latest !== $receipt->id) {
                continue;
            }
            $cost = (float) $productLines->last()->unit_price;
            if ($cost > 0) {
                Product::whereKey($productId)->first()?->update(['unit_cost' => $cost]);
            }
        }
    }

    /** The cost-of-goods journal of each order whose stock came from a re-costed batch. */
    protected function recostDispatches(): void
    {
        $orderIds = array_keys($this->ordersToRecost);
        $noteIds = array_keys($this->creditNotesToRecost);
        if (!$orderIds && !$noteIds) {
            return;
        }
        // Cost of Sales sits on the order (and the credit notes that brought goods back) since 16/12/2026.
        DB::afterCommit(function () use ($orderIds, $noteIds) {
            $ledger = app(LedgerPostingService::class);
            $docs = \App\Models\Order::whereIn('id', $orderIds)->get()
                ->concat(\App\Models\CreditNote::whereIn('id', $noteIds)->get());
            foreach ($docs as $doc) {
                try {
                    $ledger->syncModel($doc);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('Re-costing sale after receipt edit failed', ['id' => $doc->id, 'error' => $e->getMessage()]);
                }
            }
        });
    }

    /**
     * The purchase order follows the corrected receipt: a line that has now come in beyond what was ordered
     * is ordered at what came in, and a line received on this receipt alone takes its price. Run before
     * PurchaseOrderReceivingService::sync, which then re-derives received quantities and the order total.
     */
    public function followOnPurchaseOrder(ProductReceipt $receipt): void
    {
        $lines = ProductReceiptItem::where('product_receipt_id', $receipt->id)->whereNotNull('purchase_order_item_id')->get();
        foreach ($lines->groupBy('purchase_order_item_id') as $poItemId => $receiptLines) {
            $poItem = PurchaseOrderItem::find($poItemId);
            if (!$poItem) {
                continue;
            }
            $receivedAll = (int) ProductReceiptItem::where('purchase_order_item_id', $poItemId)->sum('quantity');
            $onlyThisReceipt = !ProductReceiptItem::where('purchase_order_item_id', $poItemId)
                ->where('product_receipt_id', '!=', $receipt->id)->exists();
            $changed = false;
            if ($receivedAll > (int) $poItem->quantity) {
                $poItem->quantity = $receivedAll;
                $changed = true;
            }
            $price = round((float) $receiptLines->last()->unit_price, 2);
            if ($onlyThisReceipt && $price > 0 && round((float) $poItem->unit_price, 2) !== $price) {
                $poItem->unit_price = $price;
                $changed = true;
            }
            if ($changed) {
                $poItem->save();
            }
        }
    }

    protected function name(ProductReceiptItem $line): string
    {
        $product = $line->product?->name ?? 'Item';

        return $line->variant_id ? ProductVariant::sizedName($product, $line->variant?->name) : $product;
    }

    protected function qty($n): string
    {
        return number_format((int) $n);
    }

    protected function money($n): string
    {
        return number_format((float) $n, 2);
    }

    protected function date(?string $d): string
    {
        return $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : 'none';
    }
}
