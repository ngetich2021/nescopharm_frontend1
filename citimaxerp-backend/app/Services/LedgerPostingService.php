<?php

namespace App\Services;

use App\Models\AccountsPayable;
use App\Models\ChartOfAccount;
use App\Models\Cheque;
use App\Models\CompanyAccountingSettings;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\OrderDispatch;
use App\Models\OrderDispatchItem;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentRefund;
use App\Models\PayrollRun;
use App\Models\ProductReceipt;
use App\Models\ProductReceiptItem;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Turns business documents into general-ledger entries.
 *
 * Every document type has a sync method that works out what the ledger
 * *should* contain for that document right now, then reconciles:
 *   - nothing should be posted and nothing is  -> no-op
 *   - an entry should exist and none does      -> post it
 *   - the existing entry matches               -> no-op (idempotent)
 *   - the document changed / was voided        -> reverse the old entry, post the new one
 *
 * The same methods back the model observers (live posting) and the
 * finance:backfill command (history replay), so both produce identical books.
 */
class LedgerPostingService
{
    /** Sentinel: leave whatever is in the ledger alone (manual trigger). */
    public const SKIP = '__skip__';

    protected array $settingsCache = [];
    protected array $outcomes = [];
    protected bool $planning = false;

    public function __construct(protected AccountingIntegrationService $engine)
    {
    }

    // =====================================================================
    // DISPATCH
    // =====================================================================

    public function syncModel(Model $model, bool $deleted = false): array
    {
        return match (true) {
            $model instanceof Invoice => [$this->syncInvoice($model, $deleted)],
            $model instanceof Payment => [$this->syncPayment($model, $deleted)],
            $model instanceof PaymentRefund => [$this->syncPaymentRefund($model, $deleted)],
            $model instanceof Expense => [$this->syncExpense($model, $deleted)],
            $model instanceof ProductReceipt => [$this->syncProductReceipt($model, $deleted)],
            $model instanceof OrderDispatch => [$this->syncDispatch($model, $deleted)],
            $model instanceof Order => [$this->syncOrderCost($model, $deleted)],
            $model instanceof CreditNote => $this->syncCreditNote($model, $deleted),
            $model instanceof SupplierPayment => [$this->syncSupplierPayment($model, $deleted)],
            $model instanceof AccountsPayable => [$this->syncSupplierBill($model, $deleted)],
            $model instanceof \App\Models\DeliveryInvoice => [$this->syncDeliveryInvoice($model, $deleted)],
            $model instanceof PayrollRun => $this->syncPayrollRun($model, $deleted),
            $model instanceof \App\Models\StatutoryPayment => [$this->syncStatutoryPayment($model, $deleted)],
            $model instanceof \App\Models\BankTransfer => [$this->syncBankTransfer($model, $deleted)],
            default => [],
        };
    }

    // =====================================================================
    // SALES
    // =====================================================================

    /**
     * Accrual revenue recognition: DR Receivables / CR Sales / CR VAT.
     * Under cash basis revenue is recognised from receipts instead.
     */
    public function syncInvoice(Invoice $invoice, bool $deleted = false): ?JournalEntry
    {
        $settings = $this->settings($invoice->company_id);
        $desired = null;

        if (!$deleted && $settings) {
            $trigger = $settings->sales_recognition_trigger;
            if ($trigger === 'manual') {
                $desired = self::SKIP;
            } elseif ($this->isCashBasis($settings)) {
                $desired = null;
            } elseif ($this->invoiceIsRecognisable($invoice, $settings)) {
                $total = $this->money($invoice->total_amount);
                $tax = $this->money($invoice->tax_amount);
                $bouncedCheque = Cheque::where('bounce_charge_invoice_id', $invoice->id)->value('cheque_number');
                $desired = [
                    'date' => $invoice->invoice_date ?? $invoice->created_at,
                    'prefix' => 'INV',
                    'reference' => $invoice->invoice_number,
                    'description' => $bouncedCheque
                        ? "Bounced cheque charges {$invoice->invoice_number} - cheque {$bouncedCheque}"
                        : "Sales invoice {$invoice->invoice_number}",
                    'lines' => [
                        ['key' => 'accounts_receivable', 'debit' => $total, 'contact' => [$invoice->customer_id, Customer::class], 'description' => "Invoice {$invoice->invoice_number}"],
                        ['key' => 'sales_revenue', 'credit' => $total - $tax, 'description' => "Sales - invoice {$invoice->invoice_number}"],
                        ['key' => 'vat_payable', 'credit' => $tax, 'description' => "Output VAT - invoice {$invoice->invoice_number}"],
                    ],
                ];
            }
        }

        return $this->syncEntry($invoice, 'sales_invoice', $desired);
    }

    protected function invoiceIsRecognisable(Invoice $invoice, CompanyAccountingSettings $settings): bool
    {
        if (in_array($invoice->status, ['cancelled', 'void', 'voided'], true)) {
            return false;
        }
        if ($invoice->type === 'proforma' && !$settings->record_proforma_invoices) {
            return false;
        }
        if ($invoice->status === 'draft' && !$invoice->sent_at && !$settings->record_draft_invoices) {
            return false;
        }
        return $this->money($invoice->total_amount) > 0;
    }

    /**
     * Customer receipt. Accrual: DR Cash/Bank / CR Receivables. A receipt for
     * an order that was never invoiced is a cash sale (CR Sales/VAT), and under
     * cash basis every receipt is revenue.
     */
    public function syncPayment(Payment $payment, bool $deleted = false): ?JournalEntry
    {
        $settings = $this->settings($payment->company_id);
        $desired = null;
        $amount = $this->money($payment->amount_paid);

        if (!$deleted && $settings && $payment->status === 'completed' && $amount > 0) {
            if (!$settings->auto_record_customer_payments) {
                $desired = self::SKIP;
            } else {
                $ref = $payment->transaction_id ?: substr($payment->id, 0, 8);
                $cashLine = ['method' => $payment->payment_method, 'debit' => $amount, 'contact' => [$payment->customer_id, Customer::class], 'description' => "Receipt {$ref} ({$payment->payment_method})"];

                if ($this->isCashBasis($settings) || $this->isUninvoicedOrderReceipt($payment)) {
                    $tax = $this->uninvoicedOrderVat($payment, $amount);
                    $lines = [
                        $cashLine,
                        ['key' => 'sales_revenue', 'credit' => $amount - $tax, 'description' => "Cash sale - receipt {$ref}"],
                        ['key' => 'vat_payable', 'credit' => $tax, 'description' => "Output VAT - receipt {$ref}"],
                    ];
                    $purposeDescription = "Cash sale receipt {$ref}";
                } else {
                    $lines = [
                        $cashLine,
                        ['key' => 'accounts_receivable', 'credit' => $amount, 'contact' => [$payment->customer_id, Customer::class], 'description' => "Receipt {$ref}"],
                    ];
                    $purposeDescription = "Customer receipt {$ref}";
                }

                $desired = [
                    'date' => $payment->payment_date ?? $payment->created_at,
                    'prefix' => 'REC',
                    'reference' => $ref,
                    'description' => $purposeDescription,
                    'lines' => $lines,
                ];
            }
        }

        // A bounced cheque's receipt comes off on the bounce date, beside its bounced cheque charges.
        $reversal = null;
        if ($payment->status === 'failed') {
            $cheque = Cheque::where('payment_id', $payment->id)->where('status', 'bounced')->first();
            if ($cheque) {
                $reversal = ['date' => $cheque->bounceDate(), 'reason' => "Cheque {$cheque->cheque_number} bounced"];
            }
        }

        return $this->syncEntry($payment, 'customer_payment', $desired, $reversal);
    }

    protected function isUninvoicedOrderReceipt(Payment $payment): bool
    {
        if ($payment->invoice_id || PaymentAllocation::where('payment_id', $payment->id)->exists()) {
            return false;
        }
        return $payment->order_id && !Invoice::where('order_id', $payment->order_id)->exists();
    }

    protected function uninvoicedOrderVat(Payment $payment, float $amount): float
    {
        if (!$payment->order_id) {
            return 0.0;
        }
        $order = Order::find($payment->order_id);
        if (!$order) {
            return 0.0;
        }
        $orderTotal = $this->money($order->final_amount ?: $order->total_amount);
        $orderTax = $this->money($order->tax);
        if ($orderTotal <= 0 || $orderTax <= 0) {
            return 0.0;
        }
        return round($amount * $orderTax / $orderTotal, 2);
    }

    public function syncPaymentRefund(PaymentRefund $refund, bool $deleted = false): ?JournalEntry
    {
        $settings = $this->settings($refund->company_id);
        $desired = null;
        $amount = $this->money($refund->amount);

        if (!$deleted && $settings && $refund->status === 'completed' && $amount > 0) {
            $ref = $refund->reference ?: substr($refund->id, 0, 8);
            $desired = [
                'date' => $refund->refund_date ?? $refund->created_at,
                'prefix' => 'RFD',
                'reference' => $ref,
                'description' => "Customer refund {$ref}",
                'lines' => [
                    ['key' => $this->isCashBasis($settings) ? 'sales_revenue' : 'accounts_receivable', 'debit' => $amount, 'contact' => [$refund->customer_id, Customer::class], 'description' => "Refund {$ref}"],
                    ['method' => $this->refundMethod($refund->refund_method), 'credit' => $amount, 'description' => "Refund paid {$ref}"],
                ],
            ];
        }

        return $this->syncEntry($refund, 'customer_refund', $desired);
    }

    // Refund forms say "mobile_money"; receipts and the method mappings call M-Pesa "mpesa".
    protected function refundMethod(?string $method): string
    {
        $method = $method ? str_replace([' ', '-'], '_', strtolower(trim($method))) : 'cash';

        return in_array($method, ['mobile_money', 'm_pesa'], true) ? 'mpesa' : $method;
    }

    /**
     * Credit note: DR Sales Returns + DR VAT / CR Receivables, and when the
     * credit is refunded in cash: DR Receivables / CR Cash.
     */
    public function syncCreditNote(CreditNote $note, bool $deleted = false): array
    {
        $settings = $this->settings($note->company_id);
        $issued = !$deleted && $settings && in_array($note->status, ['issued', 'applied', 'partially_applied', 'refunded'], true);
        $total = $this->money($note->total_amount);
        $tax = $this->money($note->tax_amount);

        $desired = null;
        if ($issued && $total > 0) {
            $desired = [
                'date' => $note->credit_note_date ?? $note->issued_at ?? $note->created_at,
                'prefix' => 'CRN',
                'reference' => $note->credit_note_number,
                'description' => "Credit note {$note->credit_note_number}",
                'lines' => [
                    ['key' => 'sales_returns', 'fallback' => 'sales_revenue', 'debit' => $total - $tax, 'description' => "Sales return - {$note->credit_note_number}"],
                    ['key' => 'vat_payable', 'debit' => $tax, 'description' => "Output VAT reversal - {$note->credit_note_number}"],
                    ['key' => 'accounts_receivable', 'credit' => $total, 'contact' => [$note->customer_id, Customer::class], 'description' => "Credit note {$note->credit_note_number}"],
                ],
            ];
        }

        $refunded = $this->money($note->amount_refunded);
        $refundDesired = null;
        if ($issued && $refunded > 0) {
            // Paid back the way the refunds were made (M-Pesa, bank...); mixed or unstated is cash.
            $methods = $note->refunds()->pluck('refund_method')->map(fn ($m) => $this->refundMethod($m))->unique();
            $refundMethod = $methods->count() === 1 ? $methods->first() : 'cash';
            $refundDesired = [
                'date' => $note->refunded_at ?? $note->updated_at,
                'prefix' => 'RFD',
                'reference' => $note->credit_note_number,
                'description' => "Credit note refund {$note->credit_note_number}",
                'lines' => [
                    ['key' => 'accounts_receivable', 'debit' => $refunded, 'contact' => [$note->customer_id, Customer::class], 'description' => "Credit refunded - {$note->credit_note_number}"],
                    ['method' => $refundMethod, 'credit' => $refunded, 'description' => "Refund paid - {$note->credit_note_number}"],
                ],
            ];
        }

        // The goods it put back return to Inventory at what they cost, off Cost of Sales, when the
        // sale they came from carried a cost (any order's sale).
        $costDesired = null;
        if ($issued && $settings->perpetual_inventory && $this->creditedSaleCarriesCost($note)) {
            $cost = $this->money(app(SaleCostService::class)->creditNoteCost($note));
            if ($cost > 0) {
                $costDesired = [
                    'date' => $note->credit_note_date ?? $note->issued_at ?? $note->created_at,
                    'prefix' => 'COGS',
                    'reference' => $note->credit_note_number,
                    'description' => "Cost of goods returned {$note->credit_note_number}",
                    'lines' => [
                        ['key' => 'inventory', 'debit' => $cost, 'description' => "Stock back - {$note->credit_note_number}"],
                        ['key' => 'cogs', 'credit' => $cost, 'description' => "Cost of goods returned - {$note->credit_note_number}"],
                    ],
                ];
            }
        }

        return [
            $this->syncEntry($note, 'credit_note', $desired),
            $this->syncEntry($note, 'credit_note_refund', $refundDesired),
            $this->syncEntry($note, 'credit_note_cost', $costDesired),
        ];
    }

    protected function creditedSaleCarriesCost(CreditNote $note): bool
    {
        $orderId = $note->invoice_id ? Invoice::whereKey($note->invoice_id)->value('order_id') : null;

        // Every sale from an order carries cost now, past sales included (16/12/2026).
        return $orderId && Order::whereKey($orderId)->where('status', '!=', 'cancelled')->exists();
    }

    /**
     * Cost of goods sold follows the stock (16/12/2026): an order takes its stock when a dispatch is
     * raised or a receipt is recorded (OrderStockService), and at that point its cost moves
     * DR Cost of Goods Sold / CR Inventory - at what the batches it took cost (SaleCostService, the
     * same costing as Reports > Profit). Dated on the sale date, so the cost sits in the same month
     * as the invoice. Cash and counter sales, which never get a dispatch, are costed too.
     * Past sales (is_historical) never took stock here, but what they sold was bought into
     * Inventory, so they are costed from their invoice lines on the sale date as well - any
     * Income Statement range then carries its own cost.
     */
    public function syncOrderCost(Order $order, bool $deleted = false): ?JournalEntry
    {
        $settings = $this->settings($order->company_id);
        $desired = null;

        $live = $order->status !== 'cancelled' && !$order->trashed();
        $isSale = $order->is_historical || $order->stock_deducted_at;
        if (!$deleted && $live && $isSale && $settings && $settings->perpetual_inventory) {
            $costs = app(SaleCostService::class);
            $cost = $this->money($order->is_historical ? $costs->invoicedCost($order) : $costs->orderCost($order));
            if ($cost > 0) {
                $ref = Invoice::where('order_id', $order->id)->orderBy('created_at')->get(['invoice_number', 'file_number'])
                    ->map(fn ($i) => Invoice::printedNumber($i->invoice_number, $i->file_number))->first() ?: $order->order_number;
                $desired = [
                    'date' => $order->order_date ?? $order->stock_deducted_at,
                    'prefix' => 'COGS',
                    'reference' => $ref,
                    'description' => "Cost of goods sold {$ref}",
                    'lines' => [
                        ['key' => 'cogs', 'debit' => $cost, 'description' => "Cost of goods sold - {$ref}"],
                        ['key' => 'inventory', 'credit' => $cost, 'description' => "Stock out - {$ref}"],
                    ],
                ];
            }
        }

        return $this->syncEntry($order, 'cogs', $desired);
    }

    /**
     * Dispatches no longer carry cost: it moved to the order (syncOrderCost), which also covers
     * sales that never get a dispatch. Any cost entry a dispatch still holds is withdrawn as a
     * correction on its own date, so no month shows it twice.
     */
    public function syncDispatch(OrderDispatch $dispatch, bool $deleted = false): ?JournalEntry
    {
        $existing = $this->activeEntries($dispatch, 'cogs');
        if ($existing->isEmpty()) {
            $this->outcomes[] = 'nothing';
            return null;
        }

        return $this->syncEntry($dispatch, 'cogs', null, [
            'reason' => 'Source document changed',
            'date' => Carbon::parse($existing->first()->entry_date)->toDateString(),
        ]);
    }

    // =====================================================================
    // PURCHASING
    // =====================================================================

    /**
     * Goods received: DR Inventory (+ landed costs) [+ DR Input VAT] / CR Payables.
     */
    public function syncProductReceipt(ProductReceipt $receipt, bool $deleted = false): ?JournalEntry
    {
        // Goods received are a supplier invoice too (Suppliers > Supplier Invoices), kept in step here.
        try {
            app(SupplierBillService::class)->syncFromReceipt($receipt, $deleted);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Supplier invoice for goods received failed', ['receipt_id' => $receipt->id, 'error' => $e->getMessage()]);
        }

        $settings = $this->settings($receipt->company_id);
        $desired = null;

        if (!$deleted && $settings) {
            if (in_array($settings->purchase_recognition_trigger, ['manual', 'payment_made'], true)) {
                $desired = $settings->purchase_recognition_trigger === 'manual' ? self::SKIP : null;
            } else {
                $goods = $this->money(
                    ProductReceiptItem::where('product_receipt_id', $receipt->id)
                        ->sum(DB::raw('COALESCE(quantity, 0) * COALESCE(unit_price, 0)'))
                );
                $landed = $this->money($receipt->shipping_cost) + $this->money($receipt->logistics_cost);
                $vat = 0.0;
                if ($receipt->purchase_order_id) {
                    $rate = (float) (PurchaseOrder::whereKey($receipt->purchase_order_id)->value('tax_rate') ?? 0);
                    $vat = $rate > 0 ? round($goods * $rate / 100, 2) : 0.0;
                }
                $total = $goods + $landed + $vat;

                if ($total > 0) {
                    $ref = $receipt->product_receipt_number ?: substr($receipt->id, 0, 8);
                    $supplierName = $receipt->supplier_id ? (Supplier::whereKey($receipt->supplier_id)->value('name') ?? 'supplier') : 'supplier';
                    $desired = [
                        'date' => $receipt->created_at,
                        'prefix' => 'GRN',
                        'reference' => $ref,
                        'description' => "Goods received {$ref} - {$supplierName}",
                        'lines' => [
                            ['key' => 'inventory', 'debit' => $goods + $landed, 'description' => "Stock received {$ref}"],
                            ['key' => 'input_vat', 'debit' => $vat, 'description' => "Input VAT - {$ref}"],
                            ['key' => 'accounts_payable', 'credit' => $total, 'contact' => [$receipt->supplier_id, Supplier::class], 'description' => "Payable to {$supplierName} - {$ref}"],
                        ],
                    ];
                }
            }
        }

        return $this->syncEntry($receipt, 'goods_received', $desired);
    }

    /**
     * Supplier payment: DR Payables / CR Cash/Bank. Under a cash-basis purchase
     * trigger the payment is the purchase (DR Inventory).
     */
    public function syncSupplierPayment(SupplierPayment $payment, bool $deleted = false): ?JournalEntry
    {
        $settings = $this->settings($payment->company_id);
        $desired = null;
        $amount = $this->money($payment->amount);

        if (!$deleted && $settings && $payment->status === 'completed' && $amount > 0) {
            if (!$settings->auto_record_supplier_payments) {
                $desired = self::SKIP;
            } else {
                $ref = $payment->payment_number ?: substr($payment->id, 0, 8);
                $supplierName = Supplier::whereKey($payment->supplier_id)->value('name') ?? 'supplier';
                $debitKey = $settings->purchase_recognition_trigger === 'payment_made' ? 'inventory' : 'accounts_payable';
                // Paid from a named ledger (another bank account, or a loan when a lender paid the
                // supplier for us); otherwise the account mapped to the payment method.
                $paidFrom = $payment->paid_from_account_id
                    ? ChartOfAccount::where('company_id', $payment->company_id)->whereKey($payment->paid_from_account_id)->first(['id', 'account_name'])
                    : null;
                $creditLine = $paidFrom
                    ? ['account_id' => $paidFrom->id, 'credit' => $amount, 'description' => "Payment {$ref} ({$paidFrom->account_name})"]
                    : ['method' => $payment->payment_method, 'credit' => $amount, 'description' => "Payment {$ref} ({$payment->payment_method})"];
                $desired = [
                    'date' => $payment->payment_date ?? $payment->created_at,
                    'prefix' => 'PAY',
                    'reference' => $ref,
                    'description' => "Supplier payment {$ref} - {$supplierName}",
                    'lines' => [
                        ['key' => $debitKey, 'debit' => $amount, 'contact' => [$payment->supplier_id, Supplier::class], 'description' => "Paid {$supplierName} - {$ref}"],
                        $creditLine,
                    ],
                ];
            }
        }

        return $this->syncEntry($payment, 'supplier_payment', $desired);
    }

    /**
     * Supplier bill (accounts_payable row): DR Inventory (or the account named in
     * metadata.debit_account_code, e.g. an expense or Equity for an opening balance)
     * / CR Payables. A debit note (metadata.kind = debit_note) is the reverse. A bill
     * whose goods receipt already posted it (metadata.ledger = receipt) is left alone.
     */
    public function syncSupplierBill(AccountsPayable $bill, bool $deleted = false): ?JournalEntry
    {
        $settings = $this->settings($bill->company_id);
        $meta = $bill->metadata ?? [];
        if (($meta['ledger'] ?? null) === 'receipt') {
            return $this->syncEntry($bill, 'supplier_bill', self::SKIP);
        }

        $desired = null;
        $amount = $this->money($bill->total_amount);
        if (!$deleted && $settings && $amount > 0 && !in_array($bill->status, ['draft', 'cancelled'], true)) {
            $supplierName = Supplier::whereKey($bill->vendor_id)->value('name') ?? 'supplier';
            $ref = $bill->invoice_number;
            $isDebitNote = ($meta['kind'] ?? 'bill') === 'debit_note';
            $other = ['key' => 'inventory', 'description' => ($bill->description ?: $ref) . " - {$supplierName}"];
            if (!empty($meta['debit_account_code'])) {
                $chosen = ChartOfAccount::where('company_id', $bill->company_id)
                    ->where('account_code', $meta['debit_account_code'])->first(['id', 'account_type']);
                $other['account_id'] = $chosen?->id;
                // An equity code on a bill is a balance brought across from the old system. The only
                // equity is the owners' Capital Account: its other side is the account mapped as
                // opening_balance_equity (on prod the Capital Account itself since 24/11/2026).
                if ($chosen?->account_type === 'equity') {
                    $other['account_id'] = $this->engine->setCompany($bill->company_id)->resolveAccountId('opening_balance_equity') ?: $chosen->id;
                    $other['description'] = 'Opening balance - ' . $supplierName;
                }
            }
            $payable = ['key' => 'accounts_payable', 'contact' => [$bill->vendor_id, Supplier::class],
                'description' => ($isDebitNote ? 'Debit note' : 'Bill') . " {$ref} - {$supplierName}"];
            // Goods sent back from a receipt (SupplierDebitNoteService): stock out at cost, its VAT back off Input VAT.
            $vat = $this->money($bill->tax_amount);
            $returnLines = $isDebitNote && !empty($meta['returns']) && $vat > 0
                ? [$payable + ['debit' => $amount],
                    $other + ['credit' => round($amount - $vat, 2)],
                    ['key' => 'input_vat', 'credit' => $vat, 'description' => "Input VAT reversed - {$ref}"]]
                : null;
            $desired = [
                'date' => $bill->invoice_date ?? $bill->created_at,
                'prefix' => $isDebitNote ? 'DN' : 'BILL',
                'reference' => $ref,
                'description' => ($isDebitNote ? 'Supplier debit note' : 'Supplier bill') . " {$ref} - {$supplierName}",
                'lines' => $returnLines ?? ($isDebitNote
                    ? [$payable + ['debit' => $amount], $other + ['credit' => $amount]]
                    : [$other + ['debit' => $amount], $payable + ['credit' => $amount]]),
            ];
        }

        return $this->syncEntry($bill, 'supplier_bill', $desired);
    }

    /**
     * Delivery invoice: what the company owes the transporter. DR the Transport expense account
     * (Miscellaneous Expense if the chart has none) / CR Payables. Paying it is a supplier payment.
     * One paid from Petty Cash (expense_id) posts nothing: its expense carries the cost (DR Transport /
     * CR Petty Cash), so the delivery is counted once.
     */
    public function syncDeliveryInvoice(\App\Models\DeliveryInvoice $invoice, bool $deleted = false): ?JournalEntry
    {
        $settings = $this->settings($invoice->company_id);
        $desired = null;
        $amount = $this->money($invoice->total_amount);

        if (!$deleted && $settings && $amount > 0 && $invoice->status !== 'cancelled' && !$invoice->expense_id) {
            $ref = $invoice->invoice_number;
            $transporter = $invoice->transporter_name ?: 'transporter';
            $transportAccount = \App\Models\DeliveryInvoice::transportAccountId($invoice->company_id);
            $desired = [
                'date' => $invoice->invoice_date ?? $invoice->created_at,
                'prefix' => 'DLV',
                'reference' => $ref,
                'description' => "Delivery invoice {$ref} - {$transporter}",
                'lines' => [
                    ['account_id' => $transportAccount, 'key' => 'miscellaneous_expense', 'debit' => $amount,
                        'description' => "Delivery {$ref} - {$transporter}" . ($invoice->zone ? " ({$invoice->zone})" : '')],
                    ['key' => 'accounts_payable', 'credit' => $amount, 'contact' => [$invoice->supplier_id, Supplier::class],
                        'description' => "Payable to {$transporter} - {$ref}"],
                ],
            ];
        }

        return $this->syncEntry($invoice, 'delivery_invoice', $desired);
    }

    // =====================================================================
    // EXPENSES & PAYROLL
    // =====================================================================

    /**
     * Expense: DR its ledger account (or its category's) / CR what paid it - Petty Cash for cash,
     * Prime Bank for a cheque or transfer.
     */
    public function syncExpense(Expense $expense, bool $deleted = false): ?JournalEntry
    {
        $settings = $this->settings($expense->company_id);
        $desired = null;

        if (!$deleted && $settings) {
            $trigger = $settings->expense_recognition_trigger;
            $postable = match ($trigger) {
                'manual' => null,
                'expense_created' => $expense->status !== 'rejected',
                'expense_paid' => $expense->status === 'paid',
                default => in_array($expense->status, ['approved', 'paid'], true),
            };

            if ($postable === null) {
                $desired = self::SKIP;
            } elseif ($postable && $this->money($expense->amount) > 0) {
                $amount = $this->money($expense->amount);
                $label = trim(($expense->description ?: 'Expense') . ($expense->vendor_name ? " - {$expense->vendor_name}" : ''));
                // VAT included in the amount goes to the VAT Account; the expense account gets the rest.
                $vat = $expense->includes_vat ? min($this->money($expense->vat_amount), $amount) : 0.0;
                $net = round($amount - $vat, 2);
                $lines = [
                    // The ledger account chosen on the expense; older ones without it go by their category.
                    $expense->account_id
                        ? ['account_id' => $expense->account_id, 'debit' => $net, 'description' => $label]
                        : ['key' => 'miscellaneous_expense', 'context' => ['context_type' => 'expense_category', 'context_id' => $expense->category_id], 'debit' => $net, 'description' => $label],
                ];
                if ($vat > 0) {
                    $lines[] = ['key' => 'expense_vat', 'fallback' => 'input_vat', 'debit' => $vat,
                        'description' => 'VAT ' . rtrim(rtrim(number_format((float) $expense->vat_rate, 2), '0'), '.') . "% - {$label}"];
                }
                $lines[] = ['method' => $expense->payment_method, 'credit' => $amount, 'description' => "Paid ({$expense->payment_method}) - {$label}"];
                $desired = [
                    'date' => $expense->expense_date ?? $expense->created_at,
                    'prefix' => 'EXP',
                    'reference' => 'EXP-' . substr($expense->id, 0, 8),
                    'description' => "Expense: {$label}",
                    'lines' => $lines,
                ];
            }
        }

        return $this->syncEntry($expense, 'expense', $desired);
    }

    /**
     * Payroll accrual on approval and payment of net pay on payout.
     *
     * Accrual: DR Salaries (gross) + DR employer NSSF + DR employer housing levy
     *          CR PAYE / NSSF / SHIF / Housing levy / other deductions /
     *             staff advances recovered / net salaries payable
     * Payout:  DR Net salaries payable / CR Bank
     */
    public function syncPayrollRun(PayrollRun $run, bool $deleted = false): array
    {
        $settings = $this->settings($run->company_id);
        $accrualDesired = null;
        $payoutDesired = null;

        // A company that books salaries as monthly expenses keeps payroll off the ledger, or every
        // month's salaries would be counted twice.
        // A past payroll entered for the record (is_historical) never posts: those salaries are in the books already.
        // From payroll_posting_start on only: salaries before it were booked as expenses.
        if (!$deleted && $this->payrollPosts($run, $settings) && in_array($run->status, ['approved', 'payment_initiated', 'paid'], true)) {
            // Payslips with no gross pay can still carry a statutory minimum
            // (e.g. SHIF 300) that is never actually withheld, so they are
            // left out - otherwise the entry cannot balance.
            $t = $run->payslips()->where('gross_pay', '>', 0)->selectRaw('
                COALESCE(SUM(gross_pay),0) gross, COALESCE(SUM(net_pay),0) net,
                COALESCE(SUM(nssf_employee),0) nssf_employee, COALESCE(SUM(nssf_employer),0) nssf_employer,
                COALESCE(SUM(paye),0) paye, COALESCE(SUM(shif),0) shif,
                COALESCE(SUM(housing_levy_employee),0) housing_levy, COALESCE(SUM(housing_levy_employer),0) housing_levy_employer,
                COALESCE(SUM(total_custom_deductions),0) + COALESCE(SUM(other_deductions),0) deductions,
                COALESCE(SUM(helb),0) helb, COALESCE(SUM(nita),0) nita,
                COALESCE(SUM(salary_advance_deduction),0) advance_deductions
            ')->first()->toArray();
            $period = Carbon::create((int) $run->pay_year, (int) $run->pay_month, 1)->endOfMonth();
            $label = $period->format('F Y');
            $housingEmployer = $this->money($t['housing_levy_employer']);
            $housingTotal = $this->money($t['housing_levy']) + $housingEmployer;
            $helb = $this->money($t['helb']);
            $nita = $this->money($t['nita']);
            // Company loan repayments (deductions named "... loan ...") reduce Loans & Advances, like salary advances.
            $loans = round((float) $run->payslips()->where('gross_pay', '>', 0)->get(['deductions_json'])
                ->sum(fn ($p) => (float) \App\Services\PayrollService::loanAmount($p->deductions_json ?? [])), 2);
            $otherDeductions = round($this->money($t['deductions']) - $helb - $loans, 2);

            if ($this->money($t['gross']) > 0) {
                $accrualDesired = [
                    'date' => $period,
                    'prefix' => 'PRL',
                    'reference' => "PAYROLL-{$period->format('Y-m')}",
                    'description' => "Payroll {$label}",
                    'lines' => [
                        ['key' => 'salaries_expense', 'fallback' => 'miscellaneous_expense', 'debit' => $this->money($t['gross']), 'description' => "Gross salaries {$label}"],
                        ['key' => 'nssf_employer_expense', 'fallback' => 'salaries_expense', 'debit' => $this->money($t['nssf_employer']), 'description' => "Employer NSSF {$label}"],
                        ['key' => 'housing_levy_employer_expense', 'fallback' => 'salaries_expense', 'debit' => $housingEmployer, 'description' => "Employer housing levy {$label}"],
                        ['key' => 'nita_expense', 'fallback' => 'salaries_expense', 'debit' => $nita, 'description' => "NITA levy {$label}"],
                        ['key' => 'paye_payable', 'credit' => $this->money($t['paye']), 'description' => "PAYE {$label}"],
                        ['key' => 'nssf_payable', 'credit' => $this->money($t['nssf_employee']) + $this->money($t['nssf_employer']), 'description' => "NSSF {$label}"],
                        ['key' => 'shif_payable', 'credit' => $this->money($t['shif']), 'description' => "SHIF {$label}"],
                        ['key' => 'housing_levy_payable', 'credit' => $housingTotal, 'description' => "Housing levy {$label}"],
                        ['key' => 'helb_payable', 'fallback' => 'payroll_deductions_payable', 'credit' => $helb, 'description' => "HELB {$label}"],
                        ['key' => 'nita_payable', 'fallback' => 'payroll_deductions_payable', 'credit' => $nita, 'description' => "NITA levy {$label}"],
                        ['key' => 'payroll_deductions_payable', 'credit' => $otherDeductions, 'description' => "Other payroll deductions {$label}"],
                        ['key' => 'staff_advances', 'credit' => round($this->money($t['advance_deductions']) + $loans, 2), 'description' => "Salary advances and staff loans recovered {$label}"],
                        ['key' => 'salaries_payable', 'credit' => $this->money($t['net']), 'description' => "Net pay {$label}"],
                    ],
                    // Rounding on payslips can leave a cent or two; absorb it in net pay.
                    'balance_with' => 'salaries_payable',
                ];
            }

            // Only a confirmed payment moves money: from the account chosen when it was paid.
            if ($run->status === 'paid' && $this->money($t['net']) > 0) {
                $ref = $run->payment_reference ? " - ref {$run->payment_reference}" : '';
                $payoutDesired = [
                    'date' => $run->payment_date ?? $run->paid_at ?? $period,
                    'prefix' => 'PRL',
                    'reference' => "PAYOUT-{$period->format('Y-m')}",
                    'description' => "Salaries paid {$label}{$ref}",
                    'lines' => [
                        ['key' => 'salaries_payable', 'debit' => $this->money($t['net']), 'description' => "Net pay settled {$label}"],
                        $run->payment_account_id
                            ? ['account_id' => $run->payment_account_id, 'credit' => $this->money($t['net']), 'description' => "Salary payout {$label}{$ref}"]
                            : ['method' => $run->payment_method ?: 'bank_transfer', 'credit' => $this->money($t['net']), 'description' => "Salary payout {$label}{$ref}"],
                    ],
                ];
            }
        }

        return [
            $this->syncEntry($run, 'payroll_accrual', $accrualDesired),
            $this->syncEntry($run, 'payroll_payment', $payoutDesired),
        ];
    }

    /**
     * Whether this payroll month posts to the ledger: not a past "record" run, payroll posting on,
     * and on or after the company's payroll_posting_start (months before it were booked as expenses).
     */
    public function payrollPosts(PayrollRun $run, $settings = null): bool
    {
        $settings ??= $this->settings($run->company_id);
        if ($run->is_historical || !$settings || $settings->payroll_posts_to_ledger === false) {
            return false;
        }
        $start = $settings->payroll_posting_start ?? null;
        if ($start) {
            $periodEnd = Carbon::create((int) $run->pay_year, (int) $run->pay_month, 1)->endOfMonth();
            if ($periodEnd->lt(Carbon::parse($start)->startOfDay())) {
                return false;
            }
        }
        return true;
    }

    /**
     * A statutory deduction paid to its authority: DR the payable the payroll credited (PAYE, NSSF,
     * SHIF, Housing Levy, HELB, NITA) / CR the bank or cash account it was paid from. Employer
     * shares were expensed when the payroll was approved, so nothing is expensed here.
     */
    public function syncStatutoryPayment(\App\Models\StatutoryPayment $payment, bool $deleted = false): ?JournalEntry
    {
        $desired = null;
        $run = $payment->payrollRun;
        $amount = $this->money($payment->amount);
        $def = \App\Models\StatutoryPayment::ITEMS[$payment->item] ?? null;

        if (!$deleted && $run && $def && $amount > 0 && $this->payrollPosts($run)) {
            [$label, $authority, , $key, $fallback] = $def;
            $period = Carbon::create((int) $run->pay_year, (int) $run->pay_month, 1)->format('F Y');
            $line = ['key' => $key, 'debit' => $amount, 'description' => "{$label} {$period} paid to {$authority}"];
            if ($fallback) {
                $line['fallback'] = $fallback;
            }
            $desired = [
                'date' => $payment->payment_date,
                'prefix' => 'STP',
                'reference' => $payment->reference,
                'description' => "{$label} {$period} - {$authority} - ref {$payment->reference}",
                'lines' => [
                    $line,
                    $payment->account_id
                        ? ['account_id' => $payment->account_id, 'credit' => $amount, 'description' => "{$label} {$period} payment"]
                        : ['method' => $payment->payment_method ?: 'bank_transfer', 'credit' => $amount, 'description' => "{$label} {$period} payment"],
                ],
            ];
        }

        return $this->syncEntry($payment, 'statutory_payment', $desired);
    }

    /**
     * Money moved between the company's own accounts (e.g. a bank withdrawal into cash):
     * DR to-account (amount) + DR Bank Charges (charge) / CR from-account (amount + charge).
     */
    public function syncBankTransfer(\App\Models\BankTransfer $transfer, bool $deleted = false): ?JournalEntry
    {
        $settings = $this->settings($transfer->company_id);
        $desired = null;
        $amount = $this->money($transfer->amount);
        $charges = $this->money($transfer->charges);

        if (!$deleted && $settings && $amount + $charges > 0) {
            $ref = $transfer->transfer_number;
            $desired = [
                'date' => $transfer->transfer_date,
                'prefix' => 'TRF',
                'reference' => $ref,
                'description' => "Transfer {$ref}" . ($transfer->purpose ? " - {$transfer->purpose}" : ''),
                'lines' => [
                    ['account_id' => $transfer->to_account_id, 'debit' => $amount, 'description' => "Received {$ref}"],
                    ['key' => 'bank_charges', 'fallback' => 'miscellaneous_expense', 'debit' => $charges, 'description' => "Bank charges {$ref}"],
                    ['account_id' => $transfer->from_account_id, 'credit' => $amount + $charges, 'description' => "Withdrawn {$ref}" . ($charges > 0 ? ' (incl. charges)' : '')],
                ],
            ];
        }

        return $this->syncEntry($transfer, 'bank_transfer', $desired);
    }

    // =====================================================================
    // CORE RECONCILIATION
    // =====================================================================

    /**
     * Run the sync for a document and report what happened to each of its
     * ledger entries (post / repost / reverse / unchanged / nothing / skip).
     */
    public function runModel(Model $model): array
    {
        $this->outcomes = [];
        $this->syncModel($model);
        return $this->outcomes;
    }

    /**
     * Same as runModel() but writes nothing - used by finance:backfill --dry-run.
     */
    public function planModel(Model $model): array
    {
        $this->outcomes = [];
        $this->planning = true;
        try {
            $this->syncModel($model);
        } finally {
            $this->planning = false;
        }
        return $this->outcomes;
    }

    /**
     * Reconcile the ledger for one (document, purpose) pair with $desired.
     *
     * @param array|string|null $desired entry spec, null for "nothing should be posted", or self::SKIP
     * @param array{date: string, reason: string}|null $reversal date and reason for reversing the old entry (default: today)
     */
    public function syncEntry(Model $source, string $purpose, array|string|null $desired, ?array $reversal = null): ?JournalEntry
    {
        if ($desired === self::SKIP) {
            $this->outcomes[] = 'skip';
            return null;
        }

        $companyId = $source->company_id;
        $this->engine->setCompany($companyId);
        $this->engine->setUser($this->actingUserId($source));

        $existing = $this->activeEntries($source, $purpose);
        $spec = $desired ? $this->buildSpec($desired) : null;

        if ($spec && $existing->count() === 1 && $this->matches($existing->first(), $spec)) {
            $this->outcomes[] = 'unchanged';
            return $existing->first();
        }
        if (!$spec && $existing->isEmpty()) {
            $this->outcomes[] = 'nothing';
            return null;
        }

        $this->outcomes[] = !$spec ? 'reverse' : ($existing->isEmpty() ? 'post' : 'repost');
        if ($this->planning) {
            return null;
        }

        return DB::transaction(function () use ($existing, $spec, $source, $purpose, $reversal) {
            foreach ($existing as $entry) {
                $this->engine->reverseJournalEntry(
                    $entry->id,
                    $reversal['reason'] ?? ($spec ? 'Source document changed' : 'Source document voided or deleted'),
                    $reversal['date'] ?? null,
                );
            }
            if (!$spec) {
                return null;
            }
            return $this->engine->postEntry([
                'prefix' => $spec['prefix'],
                'entry_date' => $spec['date'],
                'reference' => $spec['reference'],
                'description' => $spec['description'],
                'entry_type' => 'automatic',
                'source_id' => $source->getKey(),
                'source_type' => get_class($source),
                'status' => 'posted',
                'metadata' => ['transaction_type' => $purpose],
            ], $spec['items']);
        });
    }

    protected function activeEntries(Model $source, string $purpose)
    {
        return JournalEntry::with('items')
            ->where('company_id', $source->company_id)
            ->where('source_type', get_class($source))
            ->where('source_id', $source->getKey())
            ->where('status', 'posted')
            ->get()
            ->filter(fn (JournalEntry $e) => ($e->metadata['transaction_type'] ?? null) === $purpose)
            ->values();
    }

    /**
     * Resolve accounts, drop zero lines and return balanced items.
     */
    protected function buildSpec(array $desired): ?array
    {
        $items = [];
        foreach ($desired['lines'] as $line) {
            $debit = round((float) ($line['debit'] ?? 0), 2);
            $credit = round((float) ($line['credit'] ?? 0), 2);
            if ($debit <= 0 && $credit <= 0) {
                continue;
            }

            $accountId = $this->resolveLineAccount($line);
            [$contactId, $contactType] = $line['contact'] ?? [null, null];

            $items[] = [
                'account_id' => $accountId,
                'debit_amount' => max($debit, 0),
                'credit_amount' => max($credit, 0),
                'description' => $line['description'] ?? $desired['description'],
                'contact_id' => $contactId,
                'contact_type' => $contactId ? $contactType : null,
                '_key' => $line['key'] ?? null,
            ];
        }

        if (empty($items)) {
            return null;
        }

        $diff = round(array_sum(array_column($items, 'debit_amount')) - array_sum(array_column($items, 'credit_amount')), 2);
        if ($diff != 0.0 && !empty($desired['balance_with']) && abs($diff) <= 1.0) {
            foreach ($items as &$item) {
                if ($item['_key'] === $desired['balance_with'] && $item['credit_amount'] > 0) {
                    $item['credit_amount'] = round($item['credit_amount'] + $diff, 2);
                    break;
                }
            }
            unset($item);
        }

        foreach ($items as &$item) {
            unset($item['_key']);
        }
        unset($item);

        return [
            'date' => Carbon::parse($desired['date'] ?? now())->toDateString(),
            'prefix' => $desired['prefix'],
            'reference' => $desired['reference'] ? (string) $desired['reference'] : null,
            'description' => $desired['description'],
            'items' => $items,
        ];
    }

    protected function resolveLineAccount(array $line): string
    {
        if (!empty($line['account_id'])) {
            return $line['account_id'];
        }

        if (array_key_exists('method', $line)) {
            $id = $this->engine->resolvePaymentMethodAccountId($line['method']);
            if (!$id) {
                throw new \RuntimeException("No cash/bank account mapped for payment method '{$line['method']}'. Configure it in Finance > Account Mappings.");
            }
            return $id;
        }

        $context = array_filter($line['context'] ?? []);
        $id = $this->engine->resolveAccountId($line['key'], count($context) === 2 ? $context : []);
        if (!$id && !empty($line['fallback'])) {
            $id = $this->engine->resolveAccountId($line['fallback']);
        }
        if (!$id) {
            throw new \RuntimeException("Account mapping '{$line['key']}' is not configured. Configure it in Finance > Account Mappings.");
        }
        return $id;
    }

    protected function matches(JournalEntry $entry, array $spec): bool
    {
        if (Carbon::parse($entry->entry_date)->toDateString() !== $spec['date']) {
            return false;
        }
        // The customer counts too: a document moved to another customer moves in their ledger.
        $have = $entry->items
            ->map(fn ($i) => $i->account_id . '|' . number_format((float) $i->debit_amount, 2, '.', '') . '|' . number_format((float) $i->credit_amount, 2, '.', '') . '|' . $i->contact_id)
            ->sort()->values()->all();
        $want = collect($spec['items'])
            ->map(fn ($i) => $i['account_id'] . '|' . number_format($i['debit_amount'], 2, '.', '') . '|' . number_format($i['credit_amount'], 2, '.', '') . '|' . $i['contact_id'])
            ->sort()->values()->all();
        return $have === $want;
    }

    // =====================================================================
    // HELPERS
    // =====================================================================

    protected function settings(string $companyId): ?CompanyAccountingSettings
    {
        if (!array_key_exists($companyId, $this->settingsCache)) {
            $settings = CompanyAccountingSettings::getOrCreateDefaults($companyId);
            $this->settingsCache[$companyId] = ($settings && $settings->accounting_integration_enabled) ? $settings : null;
        }
        return $this->settingsCache[$companyId];
    }

    public function forgetSettings(?string $companyId = null): void
    {
        if ($companyId) {
            unset($this->settingsCache[$companyId]);
        } else {
            $this->settingsCache = [];
        }
    }

    protected function isCashBasis(CompanyAccountingSettings $settings): bool
    {
        return $settings->accounting_method === 'cash' || $settings->sales_recognition_trigger === 'payment_received';
    }

    protected function money($value): float
    {
        return round((float) ($value ?? 0), 2);
    }

    /**
     * journal_entries.created_by is required; prefer the logged-in user, then
     * whoever created the document, then any user of the company.
     */
    protected function actingUserId(Model $source): string
    {
        $id = auth()->id()
            ?? ($source->created_by ?? null)
            ?? ($source->approved_by ?? null);

        if ($id) {
            return $id;
        }

        static $fallback = [];
        return $fallback[$source->company_id] ??= User::where('company_id', $source->company_id)->orderBy('created_at')->value('id');
    }
}
