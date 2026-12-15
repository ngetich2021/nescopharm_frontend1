<?php

namespace App\Http\Controllers;

use App\Models\DeliveryInvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class DeliveryInvoiceController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:sanctum');
    }

    protected function hasPermission(Request $request, $permission, $resourceCompanyId = null)
    {
        $user = $request->user();
        $role = $user->role;
        if (!$role) return false;
        if ($role->hasPermission('can_manage_system')) return true;
        if ($role->hasPermission('can_manage_company')) {
            if ($resourceCompanyId !== null) return $user->company_id === $resourceCompanyId;
            return true;
        }
        return $role->hasPermission($permission);
    }

    /**
     * List delivery invoices - shown to accountants as "Delivery Invoices" in Sales/Invoices.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        if (!$this->hasPermission($request, 'can_view_delivery_invoices', $user->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to view delivery invoices.'], 403);
        }

        $query = DeliveryInvoice::with(['orderDispatch.order.customer', 'orderDispatch.order.invoice:id,order_id,invoice_number,file_number', 'deliveryRate', 'createdBy', 'paidBy', 'logistic.deliveryPerson:id,full_name,phone_number',
                'expense:id,expense_number,expense_date,amount,description,vendor_name,payment_method,status'])
            ->where('company_id', $user->company_id);

        // Status filter
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        // Search by invoice number, transporter, zone, or order number
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'ilike', "%{$search}%")
                  ->orWhere('transporter_invoice_number', 'ilike', "%{$search}%")
                  ->orWhere('transporter_name', 'ilike', "%{$search}%")
                  ->orWhere('zone', 'ilike', "%{$search}%")
                  ->orWhere('order_reference', 'ilike', "%{$search}%")
                  ->orWhereHas('orderDispatch.order', function ($subQ) use ($search) {
                      $subQ->where('order_number', 'ilike', "%{$search}%")
                          ->orWhereHas('invoice', fn ($iq) => $iq->whereNumberMatches($search));
                  })
                  ->orWhereHas('orderDispatch.order.customer', 'orderDispatch.order.invoice:id,order_id,invoice_number,file_number', function ($subQ) use ($search) {
                      $subQ->where('name', 'ilike', "%{$search}%")->orWhere('business_name', 'ilike', "%{$search}%");
                  });
            });
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = $request->input('sort_order', 'desc');
        $sortOrder = in_array(strtolower($sortOrder), ['asc', 'desc']) ? strtolower($sortOrder) : 'desc';

        switch($sortBy) {
            case 'invoice_number':
            case 'transporter_name':
            case 'zone':
            case 'number_of_cartons':
            case 'total_amount':
            case 'status':
                $query->orderBy($sortBy, $sortOrder);
                break;
            case 'order_number':
                $query->orderBy(function ($q) {
                    $q->select('order_number')
                      ->from('orders')
                      ->whereColumn('orders.id', 'order_dispatches.order_id');
                }, $sortOrder);
                break;
            case 'customer_name':
                $query->orderBy(function ($q) {
                    $q->select('name')
                      ->from('customers')
                      ->whereColumn('customers.id', 'orders.customer_id')
                      ->whereColumn('orders.id', 'order_dispatches.order_id');
                }, $sortOrder);
                break;
            default:
                $query->orderBy('created_at', $sortOrder);
        }

        // Pagination: 20/50/250 a page, or per_page=all for every invoice.
        $total = $query->count();
        $perPage = $request->input('per_page') === 'all' ? max($total, 1) : max(1, min((int) $request->input('per_page', 20), 1000));
        $page = max(1, (int) $request->input('page', 1));
        // All of them, not just this page's, for the "awaiting payment" note.
        $pendingCount = (clone $query)->reorder()->where('status', 'pending')->count();
        // Everything matching the search, all pages. A cancelled invoice is not owed or counted.
        $totals = (clone $query)->reorder()->toBase()->selectRaw("
            count(*) filter (where status <> 'cancelled') as n,
            coalesce(sum(total_amount) filter (where status <> 'cancelled'), 0) as total,
            coalesce(sum(total_amount) filter (where status = 'paid'), 0) as paid,
            coalesce(sum(total_amount) filter (where status not in ('paid', 'cancelled')), 0) as unpaid")->first();
        $invoices = $query->skip(($page - 1) * $perPage)->take($perPage)->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Delivery invoices retrieved successfully.',
            'data' => $invoices,
            'pagination' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => ceil($total / $perPage),
                'from' => ($page - 1) * $perPage + 1,
                'to' => min($page * $perPage, $total),
            ],
            'pending_count' => $pendingCount,
            'totals' => [
                'count' => (int) $totals->n,
                'total' => round((float) $totals->total, 2),
                'paid' => round((float) $totals->paid, 2),
                'unpaid' => round((float) $totals->unpaid, 2),
            ],
        ], 200);
    }

    public function show(Request $request, $id)
    {
        $user = $request->user();

        if (!$this->hasPermission($request, 'can_view_delivery_invoices', $user->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to view delivery invoices.'], 403);
        }

        $invoice = DeliveryInvoice::with([
                'orderDispatch.order.customer',
                'orderDispatch.items.product',
                'logistic.deliveryPerson:id,full_name,phone_number',
                'deliveryRate',
                'createdBy',
                'paidBy',
                'expense:id,expense_number,expense_date,amount,description,vendor_name,payment_method,status',
                'company' => function ($query) {
                    $query->select('id', 'name', 'logo_url', 'letterhead_url', 'address', 'phone', 'email');
                },
            ])
            ->where('company_id', $user->company_id)
            ->find($id);

        if (!$invoice) {
            return response()->json(['status' => 'failed', 'message' => 'Delivery invoice not found.'], 404);
        }

        return response()->json(['status' => 'success', 'delivery_invoice' => $invoice], 200);
    }

    /**
     * Accountant marks a delivery invoice as paid. This unblocks the dispatch
     * from proceeding (see OrderDispatchController::dispatch()).
     */
    public function pay(Request $request, $id)
    {
        $user = $request->user();

        if (!$this->hasPermission($request, 'can_pay_delivery_invoices', $user->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to pay delivery invoices.'], 403);
        }

        $invoice = DeliveryInvoice::where('company_id', $user->company_id)->find($id);

        if (!$invoice) {
            return response()->json(['status' => 'failed', 'message' => 'Delivery invoice not found.'], 404);
        }

        if ($invoice->status === 'paid') {
            return response()->json(['status' => 'failed', 'message' => 'This delivery invoice has already been paid.'], 422);
        }

        $validator = Validator::make($request->all(), [
            'payment_method' => 'required|string|in:cash,mpesa,bank_transfer,cheque,other',
            'payment_reference' => 'nullable|string|max:255',
            'payment_date' => 'nullable|date',
            'cheque_number' => 'nullable|string|max:50',
            'bank_name' => 'nullable|string|max:255',
            'cheque_maturity_date' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'failed', 'message' => $validator->errors()], 422);
        }

        // Cheque payment safeguard validation
        if ($request->input('payment_method') === 'cheque') {
            if (!$request->filled('cheque_number') || !$request->filled('bank_name') || !$request->filled('cheque_maturity_date')) {
                return response()->json([
                    'status' => 'failed',
                    'message' => 'Cheque number, bank name, and maturity date are required for cheque payments.',
                ], 422);
            }
        }

        // Petty Cash: the delivery is recorded as a Transport expense paid in cash (Expenses page, Petty
        // Cash book) and that expense is the invoice's payment - one cost in the books, not two.
        if ($request->input('payment_method') === 'cash') {
            $expense = \Illuminate\Support\Facades\DB::transaction(fn () => $invoice->payFromPettyCash(
                $user->id, $request->input('payment_date'), $request->input('payment_reference')));

            return response()->json([
                'status' => 'success',
                'message' => "{$invoice->invoice_number} paid from Petty Cash - recorded as expense {$expense->expense_number} (Transport).",
                'delivery_invoice' => $invoice->fresh(['orderDispatch.order', 'deliveryRate', 'createdBy', 'paidBy', 'expense']),
            ], 200);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($invoice, $user, $request) {
            // Also records the payment to the transporter (Payments page, statement, books).
            $invoice->recordPayment(
                $user->id,
                $request->input('payment_method'),
                $request->input('payment_reference'),
                $request->input('payment_date'),
                $request->only(['cheque_number', 'bank_name', 'cheque_maturity_date']),
            );

            // Payment only settles the transporter - the dispatch already moved on when
            // logistics were recorded, so its delivery status is left as it is.
            $logistic = \App\Models\Logistic::where('delivery_invoice_id', $invoice->id)->first();
            if ($logistic) {
                $logistic->update([
                    'payment_status' => 'paid',
                    'amount_paid' => $invoice->total_amount,
                    'payment_method' => $request->input('payment_method'),
                    'payment_reference' => $request->input('payment_reference'),
                    'payment_date' => $request->input('payment_date') ?? now(),
                    'cheque_number' => $request->input('cheque_number'),
                    'bank_name' => $request->input('bank_name'),
                    'cheque_maturity_date' => $request->input('cheque_maturity_date'),
                ]);
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Delivery invoice marked as paid.',
            'delivery_invoice' => $invoice->fresh(['orderDispatch.order', 'deliveryRate', 'createdBy', 'paidBy']),
        ], 200);
    }

    /**
     * Transporters (from delivery rates and delivery invoices) with what they have billed, been paid and
     * are owed, for picking whose statement to see. Their statement is GET /suppliers/{supplier_id}/statement.
     */
    public function transporters(Request $request)
    {
        $user = $request->user();
        if (!$this->hasPermission($request, 'can_view_delivery_invoices', $user->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to view delivery invoices.'], 403);
        }

        $names = DeliveryInvoice::where('company_id', $user->company_id)->pluck('transporter_name')
            ->concat(\App\Models\DeliveryRate::where('company_id', $user->company_id)->pluck('transporter_name'))
            ->filter()->map(fn ($n) => trim($n))->unique(fn ($n) => DeliveryInvoice::transporterKey($n));

        // Read only: a transporter that has never been invoiced has no supplier record yet and is skipped.
        $rows = $names->map(function ($name) use ($user) {
            $supplier = DeliveryInvoice::findTransporterSupplier($user->company_id, $name);
            if (!$supplier) {
                return null;
            }
            $billed = (float) DeliveryInvoice::where('supplier_id', $supplier->id)->where('status', '!=', 'cancelled')->sum('total_amount');
            // Paid by supplier payments, plus the deliveries paid from Petty Cash (by an expense).
            $paid = (float) \App\Models\SupplierPayment::where('supplier_id', $supplier->id)->where('status', 'completed')->sum('amount')
                + (float) DeliveryInvoice::where('supplier_id', $supplier->id)->where('status', '!=', 'cancelled')->whereNotNull('expense_id')->sum('total_amount');
            return [
                'supplier_id' => $supplier->id,
                'name' => $supplier->name,
                'invoices' => DeliveryInvoice::where('supplier_id', $supplier->id)->where('status', '!=', 'cancelled')->count(),
                'billed' => round($billed, 2),
                'paid' => round($paid, 2),
                'balance' => round($billed - $paid, 2),
            ];
        })->filter()->unique('supplier_id')->sortBy('name')->values();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    public function exportExcel(Request $request)
    {
        $user = $request->user();

        if (!$this->hasPermission($request, 'can_view_delivery_invoices', $user->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to export delivery invoices.'], 403);
        }

        $query = DeliveryInvoice::with(['orderDispatch.order.customer', 'deliveryRate'])
            ->where('company_id', $user->company_id);

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                  ->orWhere('transporter_name', 'like', "%{$search}%")
                  ->orWhere('zone', 'like', "%{$search}%");
            });
        }

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->input('supplier_id'));
        }

        $invoices = $query->orderBy('invoice_date')->orderBy('invoice_number')->get();

        // Same columns as the Delivery Invoices import template (plus S/No.), so the file can be edited
        // and uploaded back: a row keeps its Invoice No. and updates that invoice.
        $methods = ['bank_transfer' => 'Bank Transfer', 'cash' => 'Cash', 'mpesa' => 'M-Pesa', 'cheque' => 'Cheque'];
        $headers = ['S/No.', 'Invoice No.', 'Invoice Date', 'Transporter', 'Transporter Invoice No.', 'Order No.', 'Customer / Destination',
            'Zone', 'Cartons', 'Rate per Carton', 'Amount', 'Status', 'Payment Date', 'Payment Method', 'Payment Reference', 'Notes'];
        $rows = $invoices->values()->map(fn ($invoice, $i) => [
            $i + 1,
            $invoice->invoice_number,
            optional($invoice->invoice_date ?? $invoice->created_at)->format('d/m/Y'),
            $invoice->transporter_name,
            $invoice->transporter_invoice_number,
            $invoice->orderDispatch?->order?->order_number,
            $invoice->orderDispatch?->order?->customer?->display_name ?? $invoice->order_reference,
            $invoice->zone ? ucfirst($invoice->zone) : null,
            $invoice->number_of_cartons,
            $invoice->rate_per_carton !== null ? (float) $invoice->rate_per_carton : null,
            (float) $invoice->total_amount,
            ['paid' => 'Paid', 'cancelled' => 'Cancelled'][$invoice->status] ?? 'Unpaid',
            $invoice->status === 'paid' ? optional($invoice->payment_date)->format('d/m/Y') : null,
            $invoice->status === 'paid' ? ($methods[$invoice->payment_method] ?? $invoice->payment_method) : null,
            $invoice->status === 'paid' ? $invoice->payment_reference : null,
            $invoice->notes,
        ]);

        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Delivery Invoices');
        $sheet->fromArray([$headers, ...$rows->all()], null, 'A1', true);
        $sheet->getStyle('A1:P1')->getFont()->setBold(true);
        foreach (range('A', 'P') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        $sheet->getStyle('J2:K' . ($rows->count() + 1))->getNumberFormat()->setFormatCode('#,##0.00');

        $filename = 'delivery-invoices-' . now()->format('Y-m-d') . '.xlsx';
        return response()->streamDownload(function () use ($book) {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /**
     * Accountant edits a delivery invoice: the amount (what was actually agreed with the transporter, not
     * rate x cartons), cartons, the transporter's invoice no., date and notes. The dispatch's delivery cost
     * follows; a paid invoice's payment is re-recorded at the new amount; the books follow on save.
     * Each amount change is noted on the invoice (from, to, who, when).
     */
    public function update(Request $request, $id)
    {
        $user = $request->user();

        if (!$this->hasPermission($request, 'can_pay_delivery_invoices', $user->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Only accounting can edit delivery invoices.'], 403);
        }

        $invoice = DeliveryInvoice::where('company_id', $user->company_id)->find($id);
        if (!$invoice) {
            return response()->json(['status' => 'failed', 'message' => 'Delivery invoice not found.'], 404);
        }
        if ($invoice->status === 'cancelled') {
            return response()->json(['status' => 'failed', 'message' => 'A cancelled delivery invoice cannot be edited.'], 422);
        }

        $validator = Validator::make($request->all(), [
            'total_amount' => 'sometimes|required|numeric|min:0.01',
            'number_of_cartons' => 'sometimes|nullable|integer|min:0',
            'transporter_invoice_number' => 'sometimes|nullable|string|max:100',
            'invoice_date' => 'sometimes|required|date',
            'notes' => 'sometimes|nullable|string|max:2000',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 'failed', 'message' => collect($validator->errors()->all())->implode(' ')], 422);
        }

        $old = round((float) $invoice->total_amount, 2);
        $new = $request->has('total_amount') ? round((float) $request->input('total_amount'), 2) : $old;
        $amountChanged = abs($new - $old) > 0.005;

        if ($amountChanged && $invoice->status === 'paid' && $invoice->supplier_payment_id
            && \App\Models\SupplierPaymentAllocation::where('supplier_payment_id', $invoice->supplier_payment_id)->where('invoice_id', '!=', $invoice->id)->exists()) {
            return response()->json(['status' => 'failed', 'message' => 'This invoice was paid together with other invoices on one payment, so its amount cannot be changed here. Change that payment on the Payments page first.'], 422);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $invoice, $user, $old, $new, $amountChanged) {
            $invoice->fill($request->only(['number_of_cartons', 'transporter_invoice_number', 'invoice_date', 'notes']));
            if ($amountChanged) {
                $invoice->total_amount = $new;
                $trail = 'Amount changed from KES ' . number_format($old, 2) . ' to KES ' . number_format($new, 2)
                    . ' by ' . ($user->name ?? 'accounting') . ' on ' . now()->format('d/m/Y') . '.';
                $invoice->notes = trim(($invoice->notes ? $invoice->notes . "\n" : '') . $trail);
            }
            $invoice->save();

            if ($amountChanged && $invoice->expense_id) {
                // Paid from Petty Cash: an expense this invoice made follows the new amount; one entered on
                // the Expenses page is what was actually paid and is left for accounting to change there.
                $expense = \App\Models\Expense::find($invoice->expense_id);
                if ($expense && in_array($invoice->expenseTag(), $expense->tags ?? [], true)) {
                    $expense->update(['amount' => $new]);
                }
                $invoice->update(['amount_paid' => $new]);
            } elseif ($amountChanged && $invoice->status === 'paid') {
                // The transporter's payment follows the new amount (Payments page, statement, books).
                $invoice->recordPayment(
                    $invoice->paid_by,
                    (string) $invoice->payment_method,
                    $invoice->payment_reference,
                    $invoice->payment_date,
                    ['cheque_number' => $invoice->cheque_number, 'bank_name' => $invoice->bank_name, 'cheque_maturity_date' => $invoice->cheque_maturity_date],
                );
            }

            $logistic = \App\Models\Logistic::where('delivery_invoice_id', $invoice->id)->first();
            if ($logistic) {
                $logistic->update(array_filter([
                    'delivery_cost' => $invoice->total_amount,
                    'number_of_cartons' => $request->has('number_of_cartons') ? $invoice->number_of_cartons : null,
                    'transporter_invoice_number' => $request->has('transporter_invoice_number') ? $invoice->transporter_invoice_number : null,
                    'amount_paid' => $invoice->status === 'paid' ? $invoice->total_amount : null,
                ], fn ($v) => $v !== null));
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => $amountChanged ? 'Delivery invoice updated to KES ' . number_format($new, 2) . '.' : 'Delivery invoice updated.',
            'delivery_invoice' => $invoice->fresh(['orderDispatch.order', 'deliveryRate', 'createdBy', 'paidBy']),
        ], 200);
    }

    /**
     * Delete an unpaid delivery invoice raised in error (wrong transporter, rate or cartons): its dispatch
     * goes back to "Dispatch Order" so it can be entered again. Accounting (Accountant) or an admin.
     */
    public function destroy(Request $request, $id)
    {
        $user = $request->user();

        if (!$this->hasPermission($request, 'can_pay_delivery_invoices', $user->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Only accounting can delete delivery invoices.'], 403);
        }

        $invoice = DeliveryInvoice::with('orderDispatch')->where('company_id', $user->company_id)->find($id);
        if (!$invoice) {
            return response()->json(['status' => 'failed', 'message' => 'Delivery invoice not found.'], 404);
        }
        if ($invoice->expense_id) {
            return response()->json(['status' => 'failed', 'message' => "{$invoice->invoice_number} is paid by a Petty Cash expense, so it cannot be deleted. Use Unlink Petty Cash Expense first."], 422);
        }
        if ($invoice->status === 'paid' || $invoice->supplier_payment_id) {
            return response()->json(['status' => 'failed', 'message' => "{$invoice->invoice_number} is paid, so it cannot be deleted. Cancel or delete its payment on the transporter's Account Statement first."], 422);
        }
        if ($invoice->orderDispatch?->status === 'delivered') {
            return response()->json(['status' => 'failed', 'message' => "The dispatch for {$invoice->invoice_number} is already delivered, so it cannot be dispatched again. Use Edit Amount / Details to correct the invoice instead."], 422);
        }

        $number = $invoice->invoice_number;
        $reopened = \Illuminate\Support\Facades\DB::transaction(fn () => $invoice->deleteAndReopenDispatch());

        return response()->json([
            'status' => 'success',
            'message' => $reopened
                ? "{$number} deleted. {$reopened} is back on Dispatches with Dispatch Order, ready to be entered again."
                : "{$number} deleted.",
        ], 200);
    }

    /**
     * Expenses that may be this invoice's payment, best first: a delivery already paid from Petty Cash and
     * entered on the Expenses page ("Delivery payment to Trimurti NSK 0492"). Scored on the sale's NSK
     * number in the description, the same amount, a date near the invoice's and the Transport account.
     * Expenses already paying another delivery invoice are left out. ?search= looks through all of them.
     */
    public function expenseMatches(Request $request, $id)
    {
        $user = $request->user();
        if (!$this->hasPermission($request, 'can_pay_delivery_invoices', $user->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Only accounting can link delivery invoices to expenses.'], 403);
        }
        $invoice = DeliveryInvoice::with('orderDispatch.order.invoice:id,order_id,invoice_number,file_number')
            ->where('company_id', $user->company_id)->find($id);
        if (!$invoice) {
            return response()->json(['status' => 'failed', 'message' => 'Delivery invoice not found.'], 404);
        }

        // The sale's number (496 of NSK/0496): from its invoice, else what was typed as the transporter's invoice no.
        $nsk = null;
        foreach ([$invoice->orderDispatch?->order?->invoice?->file_number, $invoice->transporter_invoice_number] as $source) {
            if (preg_match('/(\d{3,5})\s*$/', trim((string) $source), $m)) {
                $nsk = ltrim($m[1], '0');
                break;
            }
        }
        $date = \Carbon\Carbon::parse($invoice->invoice_date ?? $invoice->created_at);
        $amount = round((float) $invoice->total_amount, 2);
        $transport = DeliveryInvoice::transportAccountId($invoice->company_id);
        $taken = DeliveryInvoice::where('company_id', $invoice->company_id)->whereNotNull('expense_id')
            ->where('id', '!=', $invoice->id)->pluck('expense_id');

        $query = \App\Models\Expense::with('account:id,account_code,account_name')
            ->where('company_id', $invoice->company_id)->whereIn('status', ['approved', 'paid'])
            ->whereNotIn('id', $taken);
        if ($request->filled('search')) {
            $s = trim($request->input('search'));
            $query->where(fn ($q) => $q->where('description', 'ilike', "%{$s}%")->orWhere('vendor_name', 'ilike', "%{$s}%")
                ->orWhere('expense_number', 'ilike', "%{$s}%")->orWhereRaw('amount::text = ?', [$s]));
        } else {
            $query->where(fn ($q) => $q->where('account_id', $transport)
                ->orWhere('description', 'ilike', '%deliver%')->orWhere('description', 'ilike', '%transport%'))
                ->whereBetween('expense_date', [$date->copy()->subDays(45)->toDateString(), $date->copy()->addDays(45)->toDateString()]);
        }

        $rows = $query->orderByDesc('expense_date')->limit(300)->get()->map(function ($e) use ($nsk, $amount, $date, $transport, $invoice) {
            $nskMatch = $nsk && preg_match('/(^|\D)0*' . preg_quote($nsk, '/') . '(\D|$)/', (string) $e->description);
            $amountMatch = abs((float) $e->amount - $amount) < 0.01;
            $days = abs($date->diffInDays(\Carbon\Carbon::parse($e->expense_date), false));
            $score = ($nskMatch ? 50 : 0) + ($amountMatch ? 30 : 0) + ($days <= 14 ? 10 : 0) + ($e->account_id === $transport ? 10 : 0);
            return [
                'id' => $e->id,
                'expense_number' => $e->expense_number,
                'expense_date' => optional($e->expense_date)->format('Y-m-d') ?? (string) $e->expense_date,
                'vendor_name' => $e->vendor_name,
                'description' => $e->description,
                'amount' => round((float) $e->amount, 2),
                'payment_method' => $e->payment_method,
                'account' => $e->account ? trim("{$e->account->account_code} {$e->account->account_name}") : null,
                'linked' => $e->id === $invoice->expense_id,
                'nsk_match' => (bool) $nskMatch,
                'amount_match' => $amountMatch,
                'score' => $score,
                'days' => (int) round($days),
            ];
        })->sortBy([['score', 'desc'], ['days', 'asc']])->values()->take(40)->values();

        return response()->json(['status' => 'success', 'data' => [
            'nsk' => $nsk ? 'NSK/' . str_pad($nsk, 4, '0', STR_PAD_LEFT) : null,
            'amount' => $amount,
            'expenses' => $rows,
        ]]);
    }

    /**
     * Mark a delivery invoice paid by an expense already recorded (paid from Petty Cash and entered on the
     * Expenses page). The expense carries the Transport cost; the invoice stops posting its own, so the
     * delivery is counted once, and the transporter is owed nothing for it.
     */
    public function linkExpense(Request $request, $id)
    {
        $user = $request->user();
        if (!$this->hasPermission($request, 'can_pay_delivery_invoices', $user->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Only accounting can link delivery invoices to expenses.'], 403);
        }
        $invoice = DeliveryInvoice::where('company_id', $user->company_id)->find($id);
        if (!$invoice) {
            return response()->json(['status' => 'failed', 'message' => 'Delivery invoice not found.'], 404);
        }
        if (!$request->filled('expense_id')) {
            return response()->json(['status' => 'failed', 'message' => 'Choose the expense that paid this delivery.'], 422);
        }
        if ($invoice->status === 'cancelled') {
            return response()->json(['status' => 'failed', 'message' => "{$invoice->invoice_number} is cancelled, so nothing is owed on it."], 422);
        }
        // A payment shared with other invoices (one cheque for many) can't be swapped for an expense here.
        if ($invoice->supplier_payment_id && \App\Models\SupplierPaymentAllocation::where('supplier_payment_id', $invoice->supplier_payment_id)
                ->where('invoice_id', '!=', $invoice->id)->exists()) {
            $ref = \App\Models\SupplierPayment::whereKey($invoice->supplier_payment_id)->value('payment_number');
            return response()->json(['status' => 'failed', 'message' => "{$invoice->invoice_number} is paid by {$ref}, which also pays other invoices. Change that payment on the Payments page first."], 422);
        }
        $expense = \App\Models\Expense::where('company_id', $user->company_id)->find($request->input('expense_id'));
        if (!$expense) {
            return response()->json(['status' => 'failed', 'message' => 'That expense was not found. Pick it again from the list.'], 422);
        }
        if ($error = $invoice->expenseLinkError($expense)) {
            return response()->json(['status' => 'failed', 'message' => $error], 422);
        }

        \Illuminate\Support\Facades\DB::transaction(fn () => $invoice->linkExpense($expense, $user->id));

        $diff = round((float) $expense->amount - (float) $invoice->total_amount, 2);
        return response()->json([
            'status' => 'success',
            'message' => "{$invoice->invoice_number} marked paid from Petty Cash by expense {$expense->expense_number}."
                . (abs($diff) >= 0.01 ? ' The expense is KES ' . number_format((float) $expense->amount, 2) . ' and the invoice KES '
                    . number_format((float) $invoice->total_amount, 2) . ': the books keep the expense amount (what was paid).' : ''),
            'delivery_invoice' => $invoice->fresh(['orderDispatch.order', 'deliveryRate', 'createdBy', 'paidBy', 'expense']),
        ], 200);
    }

    /** Undo a Petty Cash link: the invoice is unpaid again and back in the books and on the transporter's account. */
    public function unlinkExpense(Request $request, $id)
    {
        $user = $request->user();
        if (!$this->hasPermission($request, 'can_pay_delivery_invoices', $user->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Only accounting can unlink delivery invoices from expenses.'], 403);
        }
        $invoice = DeliveryInvoice::where('company_id', $user->company_id)->find($id);
        if (!$invoice) {
            return response()->json(['status' => 'failed', 'message' => 'Delivery invoice not found.'], 404);
        }
        if (!$invoice->expense_id) {
            return response()->json(['status' => 'failed', 'message' => "{$invoice->invoice_number} is not paid by a Petty Cash expense."], 422);
        }

        $number = \App\Models\Expense::whereKey($invoice->expense_id)->first()?->expense_number;
        \Illuminate\Support\Facades\DB::transaction(fn () => $invoice->unlinkExpense());

        return response()->json([
            'status' => 'success',
            'message' => "{$invoice->invoice_number} is unpaid again" . ($number ? " (no longer paid by {$number})" : '') . '.',
            'delivery_invoice' => $invoice->fresh(),
        ], 200);
    }

    public function cancel(Request $request, $id)
    {
        $user = $request->user();

        if (!$this->hasPermission($request, 'can_pay_delivery_invoices', $user->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to cancel delivery invoices.'], 403);
        }

        $invoice = DeliveryInvoice::where('company_id', $user->company_id)->find($id);

        if (!$invoice) {
            return response()->json(['status' => 'failed', 'message' => 'Delivery invoice not found.'], 404);
        }

        $invoice->cancel();

        return response()->json([
            'status' => 'success',
            'message' => 'Delivery invoice cancelled.',
            'delivery_invoice' => $invoice->fresh(),
        ], 200);
    }
}
