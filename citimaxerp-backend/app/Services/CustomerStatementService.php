<?php

namespace App\Services;

use App\Models\Cheque;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\CreditNoteRefund;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CustomerStatementService
{
    /**
     * A customer's account statement for an arbitrary period: opening
     * balance, every invoice/payment/credit-note/PD-cheque within the
     * period, and the resulting closing balance.
     *
     * Opening/closing balance are derived rather than stored: the
     * customer's current total outstanding balance is reconstructed back
     * to the period boundaries using invoices/payments/credit notes dated
     * after the period, then the period's own movements peel back further
     * to the opening figure.
     */
    public function generate(string $companyId, string $customerId, Carbon $from, Carbon $to): array
    {
        $customer = Customer::with('account')->where('company_id', $companyId)->findOrFail($customerId);

        $invoices = Invoice::with('order:id,order_number')
            ->where('customer_id', $customerId)
            ->whereBetween('invoice_date', [$from, $to])
            ->orderBy('invoice_date')
            ->get(['id', 'order_id', 'invoice_number', 'file_number', 'invoice_date', 'total_amount', 'balance_amount']);

        // Every order dated in the period, invoiced or not, so the customer's full trading
        // history (past sales brought across from the old system included) is on the statement.
        $orders = Order::with('invoice:id,order_id,invoice_number,file_number')
            ->where('customer_id', $customerId)
            ->whereBetween(DB::raw('COALESCE(order_date, created_at)'), [$from, $to])
            ->orderByRaw('COALESCE(order_date, created_at)')
            ->get(['id', 'order_number', 'order_date', 'created_at', 'status', 'payment_status', 'final_amount', 'amount_paid', 'is_historical'])
            ->map(fn ($o) => [
                'id' => $o->id,
                'order_number' => $o->order_number,
                'order_date' => Carbon::parse($o->order_date ?? $o->created_at)->toDateString(),
                'status' => $o->status,
                'payment_status' => $o->payment_status,
                'invoice_number' => $o->invoice?->invoice_number,
                'total' => round((float) $o->final_amount, 2),
                'paid' => round((float) $o->amount_paid, 2),
                'is_historical' => (bool) $o->is_historical,
            ])
            ->values();
        $countedOrders = $orders->where('status', '!=', 'cancelled');

        // Bounced cheques: the receipt of one that was approved stays on the statement, and on the
        // bounce date it comes back off, followed straight away by its bounced cheque charges.
        $bounced = $this->bouncedCheques($customerId);
        $bouncedPaymentIds = $bounced->pluck('payment_id')->filter()->values()->all();
        $periodBounces = $bounced->filter(fn ($b) => $b['date'] >= $from->toDateString() && $b['date'] <= $to->toDateString())->values();
        // Receipts shown for cheques that bounced before approval (never in the account's balance).
        $chequeReceipts = $bounced->filter(fn ($b) => $b['receipt_date']);
        $periodReceipts = $chequeReceipts->filter(fn ($b) => $b['receipt_date'] >= $from->toDateString() && $b['receipt_date'] <= $to->toDateString())->values();

        $payments = Payment::with('invoice:id,invoice_number,file_number')
            ->where('customer_id', $customerId)
            ->where(fn ($q) => $q->where('status', 'completed')->orWhereIn('id', $bouncedPaymentIds))
            ->whereBetween('payment_date', [$from, $to])
            ->orderBy('payment_date')
            ->get(['id', 'invoice_id', 'transaction_id', 'payment_date', 'amount_paid', 'payment_method']);
        // A cheque's payment is dated on its maturity, when it cleared; the day it was collected
        // from the customer is kept alongside, so the statement shows both.
        $chequeReceivedOn = Cheque::whereIn('payment_id', $payments->pluck('id'))
            ->whereNotNull('issue_date')
            ->get(['payment_id', 'issue_date'])
            ->mapWithKeys(fn ($c) => [$c->payment_id => $c->issue_date->toDateString()]);

        $creditNotes = CreditNote::where('customer_id', $customerId)
            ->whereIn('status', ['issued', 'applied', 'refunded'])
            ->whereBetween('credit_note_date', [$from, $to])
            ->orderBy('credit_note_date')
            ->get(['id', 'credit_note_number', 'credit_note_date', 'total_amount']);

        $pdCheques = Cheque::where('customer_id', $customerId)
            ->where('direction', 'received')
            // Received in the period, plus every cheque still held (pending) whenever it came in,
            // so the statement can show the balance left as each held cheque matures.
            ->where(function ($q) use ($from, $to) {
                $q->whereBetween('issue_date', [$from, $to])
                    ->orWhere(fn ($p) => $p->where('status', 'pending')->where('issue_date', '<=', $to));
            })
            ->orderBy('maturity_date')
            ->orderBy('issue_date')
            ->get(['id', 'cheque_number', 'bank_name', 'issue_date', 'maturity_date', 'amount', 'status']);

        // Get pending bills (invoices with outstanding balance)
        $pendingBills = Invoice::where('customer_id', $customerId)
            ->where('balance_amount', '>', 0)
            ->where('invoice_date', '<=', $to)
            ->orderBy('invoice_date')
            ->get(['id', 'invoice_number', 'file_number', 'invoice_date', 'total_amount', 'balance_amount', 'due_date'])
            ->map(function ($invoice) {
                $dueDate = $invoice->due_date ? Carbon::parse($invoice->due_date) : Carbon::parse($invoice->invoice_date)->addDays(30);
                $overdueDays = (int) max(0, $dueDate->copy()->startOfDay()->diffInDays(today(), false));
                return [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'invoice_date' => $invoice->invoice_date,
                    'particulars' => 'Sales Account', // Generic particulars
                    'opening_amount' => $invoice->total_amount,
                    'pending_amount' => $invoice->balance_amount,
                    'due_date' => $dueDate->toDateString(),
                    'overdue_days' => $overdueDays,
                ];
            });

        // Money handed back to the customer: overpayment refunds and credit-note refunds.
        $refunds = $this->refunds($customerId);
        $periodRefunds = $refunds->filter(fn ($r) => $r['date'] >= $from->toDateString() && $r['date'] <= $to->toDateString())->values();

        // Credit not yet used on an invoice (a credit note after the invoice was paid in money,
        // or a receipt bigger than what it paid) is the customer's: it brings the balance down,
        // below zero if nothing is owed.
        $currentBalance = (float) Invoice::where('customer_id', $customerId)->sum('balance_amount')
            - (float) CreditNote::where('customer_id', $customerId)->where('status', 'issued')->sum('balance_amount')
            - (float) app(CustomerAccountService::class)->unappliedPayments($companyId, $customerId, false)->sum('available');

        $invoicesAfter = (float) Invoice::where('customer_id', $customerId)
            ->where('invoice_date', '>', $to)->sum('total_amount');
        $paymentsAfter = (float) Payment::where('customer_id', $customerId)
            ->where(fn ($q) => $q->where('status', 'completed')->orWhereIn('id', $bouncedPaymentIds))
            ->where('payment_date', '>', $to)->sum('amount_paid');
        $bouncesAfter = (float) $bounced->filter(fn ($b) => $b['date'] > $to->toDateString())->sum('amount');
        $receiptsAfter = (float) $chequeReceipts->filter(fn ($b) => $b['receipt_date'] > $to->toDateString())->sum('receipt_amount');
        $creditNotesAfter = (float) CreditNote::where('customer_id', $customerId)
            ->whereIn('status', ['issued', 'applied', 'refunded'])
            ->where('credit_note_date', '>', $to)->sum('total_amount');
        $refundsAfter = (float) $refunds->filter(fn ($r) => $r['date'] > $to->toDateString())->sum('amount');

        // Roll the current balance back to what it was at the period end,
        // then back again to what it was at the period start.
        $closingBalance = $currentBalance - $invoicesAfter + $paymentsAfter + $receiptsAfter + $creditNotesAfter - $refundsAfter - $bouncesAfter;

        $invoicesTotal = (float) $invoices->sum('total_amount');
        $paymentsTotal = (float) $payments->sum('amount_paid') + (float) $periodReceipts->sum('receipt_amount');
        $creditNotesTotal = (float) $creditNotes->sum('total_amount');
        $refundsTotal = (float) $periodRefunds->sum('amount');
        $bouncesTotal = (float) $periodBounces->sum('amount');

        $openingBalance = $closingBalance - $invoicesTotal + $paymentsTotal + $creditNotesTotal - $refundsTotal - $bouncesTotal;

        $transactions = $this->buildTransactions($from, $openingBalance, $invoices, $payments, $creditNotes, $periodRefunds, $periodBounces, $bounced, $periodReceipts, $chequeReceivedOn);
        $account = $customer->account ?? CustomerAccount::where('customer_id', $customerId)->latest()->first();
        $ageing = $this->buildAgeing($customerId, $to, $closingBalance, (int) $account?->credit_days ?: 30);

        $creditLimit = $account?->credit_required !== null ? (float) $account->credit_required : null;

        $company = Company::find($companyId, ['id', 'name', 'logo_url', 'letterhead_url', 'bank_name', 'bank_account_name', 'bank_account_number', 'bank_branch', 'mpesa_paybill', 'mpesa_account_number']);

        return [
            'customer' => $customer,
            // Sourced directly from the customer's own company_id, not a
            // separate frontend fetch gated by its own permission check -
            // the letterhead should always render, not "when available".
            'company' => $company ? array_merge($company->toArray(), [
                'payment_details' => [
                    'bank_name' => $company->bank_name,
                    'account_name' => $company->bank_account_name,
                    'account_number' => $company->bank_account_number,
                    'bank_branch' => $company->bank_branch,
                    'mpesa_paybill' => $company->mpesa_paybill,
                    'mpesa_account_number' => $company->mpesa_account_number,
                ]
            ]) : null,
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'label' => $this->formatPeriodLabel($from, $to),
            ],
            'opening_balance' => round($openingBalance, 2),
            'closing_balance' => round($closingBalance, 2),
            'account' => [
                'account_number' => $account?->account_number ?: $customer->customer_number,
                'payment_method' => $customer->payment_method,
                'credit_days' => $account?->credit_days,
                'credit_limit' => $creditLimit,
                'available_credit' => $creditLimit !== null ? round(max(0, $creditLimit - $closingBalance), 2) : null,
            ],
            'transactions' => $transactions,
            'ageing' => $ageing,
            'invoices' => $invoices,
            'orders' => $orders,
            'payments' => $payments,
            'credit_notes' => $creditNotes,
            'pd_cheques' => $pdCheques,
            'pending_bills' => $pendingBills,
            'summary' => [
                'orders_count' => $countedOrders->count(),
                'orders_total' => round((float) $countedOrders->sum('total'), 2),
                'invoices_count' => $invoices->count(),
                'invoices_total' => round($invoicesTotal, 2),
                'payments_count' => $payments->count() + $periodReceipts->count(),
                'payments_total' => round($paymentsTotal, 2),
                'credit_notes_count' => $creditNotes->count(),
                'credit_notes_total' => round($creditNotesTotal, 2),
                'pd_cheques_count' => $pdCheques->count(),
                'pd_cheques_total' => round((float) $pdCheques->sum('amount'), 2),
                'refunds_count' => $periodRefunds->count(),
                'refunds_total' => round($refundsTotal, 2),
                'bounced_cheques_count' => $periodBounces->count(),
                'bounced_cheques_total' => round($bouncesTotal, 2),
            ],
        ];
    }

    /** Completed refunds paid to the customer, each with its date (Y-m-d), amount and reference. */
    private function refunds(string $customerId)
    {
        $paymentRefunds = PaymentRefund::where('customer_id', $customerId)
            ->where('status', 'completed')
            ->get(['id', 'refund_date', 'created_at', 'amount', 'reference', 'refund_method'])
            ->map(fn ($r) => [
                'date' => Carbon::parse($r->refund_date ?? $r->created_at)->toDateString(),
                'amount' => (float) $r->amount,
                'reference' => $r->reference ?: 'RFD-' . strtoupper(substr($r->id, 0, 8)),
                'description' => 'Refund of overpayment' . ($r->refund_method ? ' - ' . ucwords(str_replace('_', ' ', $r->refund_method)) : ''),
            ]);

        $creditNoteRefunds = CreditNoteRefund::with('creditNote:id,credit_note_number')
            ->where('customer_id', $customerId)
            ->get(['id', 'credit_note_id', 'refund_date', 'created_at', 'amount', 'reference', 'refund_method'])
            ->map(fn ($r) => [
                'date' => Carbon::parse($r->refund_date ?? $r->created_at)->toDateString(),
                'amount' => (float) $r->amount,
                'reference' => $r->reference ?: ($r->creditNote?->credit_note_number ?? 'RFD-' . strtoupper(substr($r->id, 0, 8))),
                'description' => 'Credit note refund' . ($r->creditNote?->credit_note_number ? " ({$r->creditNote->credit_note_number})" : '')
                    . ($r->refund_method ? ' - ' . ucwords(str_replace('_', ' ', $r->refund_method)) : ''),
            ]);

        return $paymentRefunds->concat($creditNoteRefunds)->values();
    }

    /**
     * The customer's bounced cheques, each dated with its bounced cheque charges invoice. The
     * amount is what comes back onto the account. A cheque that bounced before approval has no
     * receipt, so the statement shows one for it on its maturity date (receipt_*), as for an
     * approved cheque: received, then bounced, then charged. The two cancel out.
     */
    private function bouncedCheques(string $customerId)
    {
        return Cheque::with(['payment:id,status,amount_paid', 'bounceChargeInvoice:id,invoice_date'])
            ->where('customer_id', $customerId)
            ->where('direction', 'received')
            ->where('status', 'bounced')
            ->get()
            ->map(function (Cheque $c) {
                $paid = $c->payment && $c->payment->status === 'failed';
                return [
                    'cheque_id' => $c->id,
                    'payment_id' => $paid ? $c->payment_id : null,
                    'charge_invoice_id' => $c->bounce_charge_invoice_id,
                    'date' => $c->bounceChargeInvoice?->invoice_date
                        ? Carbon::parse($c->bounceChargeInvoice->invoice_date)->toDateString()
                        : $c->bounceDate(),
                    'amount' => round($paid ? (float) $c->payment->amount_paid : (float) $c->amount, 2),
                    'reference' => $c->cheque_number,
                    'description' => 'Cheque bounced - ' . $c->cheque_number,
                    'receipt_date' => $paid ? null : ($c->maturity_date ?? $c->issue_date ?? $c->created_at)->toDateString(),
                    'receipt_amount' => $paid ? 0.0 : round((float) $c->amount, 2),
                    'received_date' => $c->issue_date?->toDateString(),
                ];
            })
            ->values();
    }

    /**
     * Chronological ledger: opening balance, then every invoice (debit),
     * credit note and payment (credit) with a running balance. A bounced
     * cheque is followed straight away by its bounced cheque charges.
     */
    private function buildTransactions(Carbon $from, float $openingBalance, $invoices, $payments, $creditNotes, $refunds, $bounces, $allBounces, $chequeReceipts, $chequeReceivedOn = null): array
    {
        $chequeReceivedOn = collect($chequeReceivedOn);
        $entries = collect();
        // Bounced cheques and their charges sort last on their date, each charge right after its cheque.
        $chargeOf = $allBounces->filter(fn ($b) => $b['charge_invoice_id'])->pluck('cheque_id', 'charge_invoice_id');

        foreach ($bounces as $b) {
            $entries->push([
                'date' => $b['date'],
                'order' => 4,
                'group' => $b['cheque_id'],
                'sub' => 0,
                'type' => 'bounced_cheque',
                'reference' => $b['reference'],
                'description' => $b['description'],
                'debit' => $b['amount'],
                'credit' => 0.0,
            ]);
        }

        foreach ($refunds as $r) {
            $entries->push([
                'date' => $r['date'],
                'order' => 3,
                'type' => 'refund',
                'reference' => $r['reference'],
                'description' => $r['description'],
                'debit' => $r['amount'],
                'credit' => 0.0,
            ]);
        }

        foreach ($invoices as $inv) {
            $chequeId = $chargeOf[$inv->id] ?? null;
            $entries->push([
                'date' => Carbon::parse($inv->invoice_date)->toDateString(),
                'order' => $chequeId ? 4 : 0,
                'group' => $chequeId ?? '',
                'sub' => $chequeId ? 1 : 0,
                'type' => 'invoice',
                'reference' => $inv->invoice_number,
                // Kept short so each statement line prints on one line.
                'description' => $chequeId
                    ? 'Bounced cheque charges - ' . $allBounces->firstWhere('cheque_id', $chequeId)['reference']
                    : 'Invoice',
                'debit' => (float) $inv->total_amount,
                'credit' => 0.0,
            ]);
        }

        foreach ($creditNotes as $cn) {
            $entries->push([
                'date' => Carbon::parse($cn->credit_note_date)->toDateString(),
                'order' => 1,
                'type' => 'credit_note',
                'reference' => $cn->credit_note_number,
                'description' => 'Credit Note',
                'debit' => 0.0,
                'credit' => (float) $cn->total_amount,
            ]);
        }

        foreach ($payments as $p) {
            $method = $p->payment_method ? ucwords(str_replace('_', ' ', $p->payment_method)) : null;
            $description = 'Payment' . ($method ? " - {$method}" : '');
            if ($p->invoice?->invoice_number) {
                $description .= " ({$p->invoice->invoice_number})";
            }
            if ($allBounces->contains('payment_id', $p->id)) {
                $description .= ' - bounced';
            }
            $entries->push([
                'date' => Carbon::parse($p->payment_date)->toDateString(),
                'order' => 2,
                'type' => 'payment',
                'reference' => $p->transaction_id ?: 'PMT-' . strtoupper(substr($p->id, 0, 8)),
                'description' => $description,
                'debit' => 0.0,
                'credit' => (float) $p->amount_paid,
                'received_date' => $chequeReceivedOn[$p->id] ?? null,
            ]);
        }

        foreach ($chequeReceipts as $b) {
            $entries->push([
                'date' => $b['receipt_date'],
                'order' => 2,
                'type' => 'payment',
                'reference' => $b['reference'],
                'description' => 'Payment - Cheque - bounced',
                'debit' => 0.0,
                'credit' => $b['receipt_amount'],
                'received_date' => $b['received_date'] ?? null,
            ]);
        }

        $balance = $openingBalance;
        $rows = [[
            'date' => $from->toDateString(),
            'type' => 'opening',
            'reference' => 'OB',
            'description' => 'Opening Balance',
            'debit' => null,
            'credit' => null,
            'balance' => round($balance, 2),
        ]];

        $entries = $entries->map(fn ($e) => $e + ['group' => '', 'sub' => 0, 'received_date' => null]);
        foreach ($entries->sortBy([['date', 'asc'], ['order', 'asc'], ['group', 'asc'], ['sub', 'asc']]) as $e) {
            $balance += $e['debit'] - $e['credit'];
            unset($e['order'], $e['group'], $e['sub']);
            $e['balance'] = round($balance, 2);
            $rows[] = $e;
        }

        return $rows;
    }

    /**
     * What the customer owed at the statement date, invoice by invoice. Each unpaid invoice sits
     * in one range by its age, counted from the invoice date (121 days old sits under >90), and
     * separately shows its days past due (not yet due counts as 0). It moves along as it gets older, and drops off once paid. Worked out from the documents up to that date, not today's balances, so an older
     * statement ages as it stood then. Each invoice is reduced by its own credit notes, then all
     * other money (receipts, unused credit) goes on the oldest invoices first. Anything left is
     * unallocated. An invoice with no due date is due after the customer's $creditDays.
     */
    private function buildAgeing(string $customerId, Carbon $to, float $closingBalance, int $creditDays): array
    {
        // A period ending in the future (this month, say) ages as at today.
        $asAt = $to->copy()->min(now()->endOfDay());
        $buckets = [
            ['label' => '<30 Days', 'amount' => 0.0],
            ['label' => '30–60 Days', 'amount' => 0.0],
            ['label' => '60–90 Days', 'amount' => 0.0],
            ['label' => '>90 Days', 'amount' => 0.0],
        ];

        $invoices = Invoice::where('customer_id', $customerId)
            ->whereNotIn('status', ['cancelled'])
            ->where('invoice_date', '<=', $to)
            ->orderBy('invoice_date')
            ->orderBy('created_at')
            ->get(['id', 'invoice_number', 'file_number', 'invoice_date', 'due_date', 'total_amount']);

        $notes = CreditNote::where('customer_id', $customerId)
            ->whereIn('status', ['issued', 'applied', 'refunded'])
            ->where('credit_note_date', '<=', $to)
            ->get(['invoice_id', 'total_amount']);
        $ownCredit = $notes->groupBy('invoice_id')->map(fn ($n) => (float) $n->sum('total_amount'));

        $open = $invoices->map(function ($inv) use ($ownCredit) {
            return [$inv, max(0.0, (float) $inv->total_amount - ($ownCredit[$inv->id] ?? 0.0))];
        });
        $otherMoney = (float) $open->sum(fn ($o) => $o[1]) - $closingBalance;

        $rows = [];
        foreach ($open as [$inv, $owed]) {
            $paid = min($owed, max(0.0, $otherMoney));
            $otherMoney -= $paid;
            $left = round($owed - $paid, 2);
            if ($left <= 0) {
                continue;
            }
            $invoiceDate = Carbon::parse($inv->invoice_date)->startOfDay();
            $dueDate = $inv->due_date ? Carbon::parse($inv->due_date)->startOfDay() : $invoiceDate->copy()->addDays($creditDays);
            $overdueDays = max(0, (int) $dueDate->diffInDays($asAt->copy()->startOfDay(), false));
            $ageDays = max(0, (int) $invoiceDate->diffInDays($asAt->copy()->startOfDay(), false));
            $index = match (true) {
                $ageDays < 30 => 0,
                $ageDays < 60 => 1,
                $ageDays <= 90 => 2,
                default => 3,
            };
            $buckets[$index]['amount'] += $left;
            $rows[] = [
                'invoice_id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'invoice_date' => $invoiceDate->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'overdue_days' => $overdueDays,
                'bucket' => $index,
                'amount' => $left,
                // The bill as raised, for the statement's "Pending Bills Only" view (Invoice Amount vs Balance Due).
                'invoice_amount' => round((float) $inv->total_amount, 2),
            ];
        }

        $unallocated = round($closingBalance - array_sum(array_column($buckets, 'amount')), 2);

        return [
            'as_at' => $asAt->toDateString(),
            'buckets' => array_map(fn ($b) => ['label' => $b['label'], 'amount' => round($b['amount'], 2)], $buckets),
            'rows' => $rows,
            'credit_notes' => round((float) $notes->sum('total_amount'), 2),
            'unallocated' => abs($unallocated) >= 0.01 ? $unallocated : 0.0,
            'total' => round($closingBalance, 2),
        ];
    }

    /** "01/09/2026 - 30/09/2026". */
    public function formatPeriodLabel(Carbon $from, Carbon $to): string
    {
        return $from->format('d/m/Y') . ' - ' . $to->format('d/m/Y');
    }

    /**
     * Plain-text summary used for the auto-generated monthly note.
     */
    public function toText(array $statement): string
    {
        $summary = $statement['summary'];

        $lines = [
            'ACCOUNT STATEMENT - ' . $statement['period']['label'],
            '',
            'Opening balance: KES ' . number_format((float) $statement['opening_balance'], 2),
            "Orders: {$summary['orders_count']} (KES " . number_format($summary['orders_total'], 2) . ')',
            "Invoices issued: {$summary['invoices_count']} (KES " . number_format($summary['invoices_total'], 2) . ')',
            "Payments received: {$summary['payments_count']} (KES " . number_format($summary['payments_total'], 2) . ')',
            "Credit notes issued: {$summary['credit_notes_count']} (KES " . number_format($summary['credit_notes_total'], 2) . ')',
            "PD cheques received: {$summary['pd_cheques_count']} (KES " . number_format($summary['pd_cheques_total'], 2) . ')',
            '',
            'Closing balance: KES ' . number_format((float) $statement['closing_balance'], 2),
        ];

        if (count($statement['orders'] ?? []) > 0) {
            $lines[] = '';
            $lines[] = 'Orders this period:';
            foreach ($statement['orders'] as $o) {
                $lines[] = '- ' . Carbon::parse($o['order_date'])->format('d/m/Y') . "  {$o['order_number']}"
                    . ($o['invoice_number'] ? " (Inv {$o['invoice_number']})" : '')
                    . '  KES ' . number_format($o['total'], 2)
                    . "  {$o['status']}, {$o['payment_status']}";
            }
        }

        return implode("\n", $lines);
    }
}
