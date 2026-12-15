<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class DeliveryInvoice extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'company_id',
        'order_dispatch_id',
        'delivery_rate_id',
        'invoice_number',
        'transporter_invoice_number',
        'transporter_name',
        'zone',
        'number_of_cartons',
        'rate_per_carton',
        'total_amount',
        'status',
        'payment_method',
        'payment_reference',
        'payment_date',
        'cheque_number',
        'bank_name',
        'cheque_maturity_date',
        'amount_paid',
        'paid_by',
        'notes',
        'created_by',
        'supplier_id',
        'invoice_date',
        'supplier_payment_id',
        'order_reference',
        'expense_id', // the Petty Cash expense that paid it (then it posts nothing itself)
    ];

    protected $casts = [
        'rate_per_carton' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'invoice_date' => 'date',
        'payment_date' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function orderDispatch()
    {
        return $this->belongsTo(OrderDispatch::class);
    }

    public function deliveryRate()
    {
        return $this->belongsTo(DeliveryRate::class);
    }

    public function logistic()
    {
        return $this->hasOne(Logistic::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function paidBy()
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function supplierPayment()
    {
        return $this->belongsTo(SupplierPayment::class);
    }

    /** The Petty Cash expense that paid this delivery, if it was paid that way. */
    public function expense()
    {
        return $this->belongsTo(Expense::class);
    }

    /** Tag on an expense this invoice made when paid from Petty Cash (removed with it on unlinking). */
    public function expenseTag(): string
    {
        return "delivery_invoice:{$this->id}";
    }

    /** The company's Transport expense account (6400 on prod), the one delivery costs are charged to. */
    public static function transportAccountId(string $companyId): ?string
    {
        return ChartOfAccount::where('company_id', $companyId)
            ->where('account_type', 'expense')->where('is_active', true)
            ->where('account_name', 'ilike', 'transport%')->orderBy('account_code')->value('id');
    }

    /**
     * Why this expense can't be the payment for this invoice, or null when it can. The expense must be
     * the company's, approved (so it is in the books), and not already paying another delivery invoice.
     */
    public function expenseLinkError(Expense $expense): ?string
    {
        if ($expense->company_id !== $this->company_id) {
            return 'That expense is not in your company.';
        }
        if (!in_array($expense->status, ['approved', 'paid'], true)) {
            return "Expense {$expense->expense_number} is {$expense->status}. Approve it first, then link it.";
        }
        $other = self::where('expense_id', $expense->id)->where('id', '!=', $this->id)->value('invoice_number');
        if ($other) {
            return "Expense {$expense->expense_number} already pays {$other}. Unlink it there first.";
        }

        return null;
    }

    /**
     * Mark this invoice paid by a Petty Cash expense. The expense carries the cost (DR Transport / CR Petty
     * Cash), so the invoice's own entry (DR Transport / CR Payables) is taken out of the books and the
     * transporter is owed nothing for it. A cash payment recorded on it before (paying only this invoice)
     * is cancelled, as the expense replaces it.
     */
    public function linkExpense(Expense $expense, ?string $userId): void
    {
        if ($this->supplier_payment_id) {
            $payment = SupplierPayment::find($this->supplier_payment_id);
            if ($payment && $payment->status !== 'cancelled') {
                $payment->update(['status' => 'cancelled', 'notes' => trim(($payment->notes ? $payment->notes . "\n" : '')
                    . "Replaced by Petty Cash expense {$expense->expense_number} on " . now()->format('d/m/Y') . '.')]);
            }
            SupplierPaymentAllocation::where('supplier_payment_id', $this->supplier_payment_id)
                ->where('invoice_type', SupplierPaymentAllocation::DELIVERY_INVOICE)->where('invoice_id', $this->id)->delete();
        }

        $this->update([
            'expense_id' => $expense->id,
            'supplier_payment_id' => null,
            'status' => 'paid',
            'payment_method' => $expense->payment_method === 'cash' ? 'cash' : 'other',
            'payment_reference' => "Petty Cash expense {$expense->expense_number}",
            'payment_date' => $expense->expense_date,
            'cheque_number' => null,
            'bank_name' => null,
            'cheque_maturity_date' => null,
            'amount_paid' => $this->total_amount,
            'paid_by' => $userId,
        ]);
        $this->syncLogisticPayment();
    }

    /**
     * Pay from Petty Cash: record the delivery as an expense (charged to Transport, paid in cash, approved,
     * so it is on the Expenses page and in the Petty Cash book) and link it as this invoice's payment.
     */
    public function payFromPettyCash(?string $userId, $date = null, ?string $reference = null): Expense
    {
        $order = $this->orderDispatch()->with(['order.invoice:id,order_id,invoice_number,file_number', 'order.customer'])->first()?->order;
        $sale = $order?->invoice?->invoice_number ?: $order?->order_number; // NSK/0496
        $customer = $order?->customer ? ($order->customer->business_name ?: $order->customer->name) : $this->order_reference;
        $accountId = self::transportAccountId($this->company_id);

        $expense = Expense::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'company_id' => $this->company_id,
            'account_id' => $accountId,
            'category_id' => $accountId ? Expense::categoryForAccount($this->company_id, $accountId) : null,
            'vendor_name' => $this->transporter_name ?: 'Transporter',
            'description' => trim("Delivery payment {$this->invoice_number}" . ($customer ? " to {$customer}" : '') . ($sale ? " {$sale}" : '')),
            'amount' => round((float) $this->total_amount, 2),
            'expense_date' => \Carbon\Carbon::parse($date ?? now())->toDateString(),
            'payment_method' => 'cash',
            'notes' => trim("Paid from Petty Cash for delivery invoice {$this->invoice_number}." . ($reference ? " Ref {$reference}." : '')),
            'is_recurring' => false,
            'tags' => ['delivery', $this->expenseTag()],
            'status' => 'approved',
            'created_by' => $userId,
            'approved_by' => $userId,
        ]);
        $this->linkExpense($expense, $userId);

        return $expense->fresh();
    }

    /**
     * Undo the link: the invoice is unpaid again (owed to the transporter, back in the books). An expense
     * this invoice made itself (Pay from Petty Cash) goes with it; one entered on the Expenses page stays.
     */
    public function unlinkExpense(): void
    {
        $expense = $this->expense_id ? Expense::find($this->expense_id) : null;
        $this->update([
            'expense_id' => null,
            'status' => 'pending',
            'payment_method' => null,
            'payment_reference' => null,
            'payment_date' => null,
            'amount_paid' => 0,
            'paid_by' => null,
        ]);
        if ($expense && in_array($this->expenseTag(), $expense->tags ?? [], true)) {
            $expense->delete();
        }
        $this->syncLogisticPayment();
    }

    /** The logistics record follows the invoice's payment (Logistics page). */
    private function syncLogisticPayment(): void
    {
        $logistic = Logistic::where('delivery_invoice_id', $this->id)->first();
        if (!$logistic) {
            return;
        }
        $paid = $this->status === 'paid';
        $logistic->update([
            'payment_status' => $paid ? 'paid' : 'unpaid',
            'amount_paid' => $paid ? $this->total_amount : 0,
            'payment_method' => $paid ? $this->payment_method : null,
            'payment_reference' => $paid ? $this->payment_reference : null,
            'payment_date' => $paid ? $this->payment_date : null,
            'cheque_number' => null,
            'bank_name' => null,
            'cheque_maturity_date' => null,
        ]);
    }

    protected static function booted(): void
    {
        // Every transporter is a supplier: the invoice is a bill on that supplier's account.
        static::saving(function (DeliveryInvoice $invoice) {
            if (!$invoice->supplier_id && $invoice->transporter_name) {
                $invoice->supplier_id = self::transporterSupplier($invoice->company_id, $invoice->transporter_name)->id;
            }
            if (!$invoice->invoice_date) {
                $invoice->invoice_date = ($invoice->created_at ?? now())->toDateString();
            }
        });
    }

    /** Next DI-00001 style number: one above the highest in use (safe when many are created at once). */
    public static function nextInvoiceNumber(string $companyId): string
    {
        $max = (int) self::where('company_id', $companyId)->where('invoice_number', 'like', 'DI-%')
            ->selectRaw("max(nullif(regexp_replace(invoice_number, '[^0-9]', '', 'g'), '')::bigint) as n")->value('n');
        return 'DI-' . str_pad((string) ($max + 1), 5, '0', STR_PAD_LEFT);
    }

    /**
     * A transporter name reduced to what identifies it: "Imevo Ltd", "IMEVO LIMITED" and "Imevo Ltd." are
     * one transporter (case, dots, commas, extra spaces and Ltd/Limited, Co/Company are ignored).
     */
    public static function transporterKey(?string $name): string
    {
        $key = mb_strtolower(trim((string) $name));
        $key = preg_replace('/[.,]/u', ' ', $key);
        $key = preg_replace('/\blimited\b/u', 'ltd', $key);
        $key = preg_replace('/\bcompany\b/u', 'co', $key);
        return trim(preg_replace('/\s+/u', ' ', $key));
    }

    /** The company's existing supplier for this transporter name (same transporterKey), or null. */
    public static function findTransporterSupplier(string $companyId, ?string $name): ?Supplier
    {
        $key = self::transporterKey($name);
        if ($key === '') {
            return null;
        }
        $first = explode(' ', $key)[0];
        return Supplier::where('company_id', $companyId)->where('name', 'ilike', "%{$first}%")
            ->orderBy('created_at')->get()
            ->first(fn (Supplier $s) => self::transporterKey($s->name) === $key);
    }

    /** The supplier record for a transporter, matched on the name and created the first time it is used. */
    public static function transporterSupplier(string $companyId, string $name): Supplier
    {
        $name = trim($name);
        return self::findTransporterSupplier($companyId, $name)
            ?? Supplier::create([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'company_id' => $companyId,
                'name' => $name,
                'is_active' => true,
                'notes' => 'Transporter (delivery invoices)',
            ]);
    }

    /**
     * Settle the invoice: it is marked paid and a supplier payment is recorded for the transporter, so
     * it shows under Payments, on the transporter's statement and in the books (Payables against Bank/Cash).
     */
    public function recordPayment(?string $userId, string $method, ?string $reference = null, $date = null, array $cheque = []): SupplierPayment
    {
        $date = \Carbon\Carbon::parse($date ?? now())->toDateString();
        $payment = $this->supplier_payment_id ? SupplierPayment::find($this->supplier_payment_id) : null;
        // A payment that also pays other invoices (one cheque for many) is never rewritten for this one.
        if ($payment && $payment->allocations()->where('invoice_id', '!=', $this->id)->exists()) {
            if ($this->status === 'paid') {
                return $payment;
            }
            $payment = null;
        }
        // Only what other payments have not already paid on it.
        $paidElsewhere = (float) SupplierPaymentAllocation::where('invoice_type', SupplierPaymentAllocation::DELIVERY_INVOICE)
            ->where('invoice_id', $this->id)->whereNotNull('applied_at')
            ->when($payment, fn ($q) => $q->where('supplier_payment_id', '!=', $payment->id))->sum('amount');
        $amount = round((float) $this->total_amount - $paidElsewhere, 2);
        $fields = [
            'supplier_id' => $this->supplier_id ?: self::transporterSupplier($this->company_id, $this->transporter_name)->id,
            'amount' => $amount,
            'payment_date' => $date,
            'payment_method' => $method,
            'transaction_reference' => trim("Delivery invoice {$this->invoice_number}" . ($reference ? " - {$reference}" : '')),
            'status' => 'completed',
            'notes' => $this->transporter_invoice_number ? "Transporter invoice {$this->transporter_invoice_number}" : null,
        ];
        $payment ? $payment->update($fields) : $payment = SupplierPayment::create($fields + [
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'company_id' => $this->company_id,
        ]);
        // So the payment shows which invoice it paid (Payments page); marked applied as the invoice is settled just below.
        SupplierPaymentAllocation::updateOrCreate(
            ['supplier_payment_id' => $payment->id, 'invoice_type' => SupplierPaymentAllocation::DELIVERY_INVOICE, 'invoice_id' => $this->id],
            ['company_id' => $this->company_id, 'amount' => $amount, 'applied_at' => now()],
        );

        $this->update([
            'status' => 'paid',
            'payment_method' => $method,
            'payment_reference' => $reference,
            'payment_date' => $date,
            'cheque_number' => $cheque['cheque_number'] ?? null,
            'bank_name' => $cheque['bank_name'] ?? null,
            'cheque_maturity_date' => $cheque['cheque_maturity_date'] ?? null,
            'amount_paid' => $this->total_amount,
            'paid_by' => $userId,
            'supplier_payment_id' => $payment->id,
        ]);

        return $payment;
    }

    public function markAsPaid($userId, $paymentMethod, $paymentReference = null, $paymentDate = null)
    {
        $this->recordPayment($userId, $paymentMethod, $paymentReference, $paymentDate);
    }

    /**
     * Delete this unpaid invoice and undo the "Dispatch Order" step it came from, so the dispatch can be
     * entered again (right transporter/rate/cartons): its logistics record goes, the dispatch is approved
     * and waiting again, and the books drop the invoice. Stock stays taken (that happened when the
     * dispatch was created) and the delivery note is reused. Returns the NSK (or dispatch) number.
     */
    public function deleteAndReopenDispatch(): ?string
    {
        $dispatch = $this->orderDispatch()->with('order.invoice:id,order_id,invoice_number')->first();

        if ($dispatch) {
            Logistic::where('delivery_invoice_id', $this->id)
                ->when($dispatch->logistic_id, fn ($q) => $q->orWhere('id', $dispatch->logistic_id))
                ->get()->each->delete();
            $dispatch->forceFill(['logistic_id' => null, 'status' => 'approved', 'dispatch_date' => null])->save();
        }
        SupplierPaymentAllocation::where('invoice_type', SupplierPaymentAllocation::DELIVERY_INVOICE)
            ->where('invoice_id', $this->id)->whereNull('applied_at')->delete();
        $this->delete();

        return $dispatch ? ($dispatch->order?->invoice?->invoice_number ?: $dispatch->dispatch_number) : null;
    }

    /** Cancelling also cancels its payment, which takes both back out of the books. */
    public function cancel()
    {
        // Paid by a Petty Cash expense: the delivery did not happen as billed, so the link goes (an expense
        // this invoice made itself goes with it; one entered on the Expenses page stays for accounting).
        if ($this->expense_id) {
            $this->unlinkExpense();
        }
        if ($this->supplier_payment_id) {
            SupplierPayment::whereKey($this->supplier_payment_id)->first()?->update(['status' => 'cancelled']);
        }
        $this->update(['status' => 'cancelled']);
    }
}
