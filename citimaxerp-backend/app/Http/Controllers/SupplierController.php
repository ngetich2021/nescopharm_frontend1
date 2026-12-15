<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SupplierController extends Controller
{

    public function __construct()
    {
        $this->middleware('auth:sanctum');
    }

    protected function hasPermission(Request $request, $permission, $resourceCompanyId = null)
    {
        $user = $request->user();
        $role = $user->role;
        if (!$role) {
            return false;
        }
        if ($role->hasPermission('can_manage_system')) {
            return true;
        }
        if ($role->hasPermission('can_manage_company')) {
            if ($resourceCompanyId !== null) {
                return $user->company_id === $resourceCompanyId;
            }
            return true;
        }
        return $role->hasPermission($permission);
    }

    // Suppliers are browsed as a picker from several unrelated workflows
    // (product create/edit, purchase orders, product receipts, supplier
    // payments) - gating the list behind can_view_suppliers alone breaks
    // any role that can do those things but isn't a supplier manager.
    protected const SUPPLIER_BROWSING_WORKFLOW_PERMISSIONS = [
        'can_view_suppliers',
        'can_create_products',
        'can_update_products',
        'can_create_purchase_orders',
        'can_update_purchase_orders',
        'can_receive_purchase_orders',
        'can_create_product_receipts',
        'can_update_product_receipts',
        'can_create_payments',
        'can_update_payments',
        'can_manage_payments',
    ];

    public function index(Request $request)
    {
        $user = $request->user();
        $canBrowseSuppliers = collect(self::SUPPLIER_BROWSING_WORKFLOW_PERMISSIONS)
            ->contains(fn ($permission) => $this->hasPermission($request, $permission, $user->company_id));

        if (!$canBrowseSuppliers) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Unauthorized to view suppliers.',
                'data' => null
            ], 403);
        }

        $query = Supplier::forCompany($user->company_id)->active();

        // Allow explicit override if is_active passed
        if ($request->has('is_active')) {
            $raw = $request->input('is_active');
            $bool = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($bool !== null) {
                $query = Supplier::forCompany($user->company_id)->where('is_active', $bool);
            }
        }

        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('name', 'ilike', "%{$term}%")
                    ->orWhere('email', 'ilike', "%{$term}%")
                    ->orWhere('phone', 'ilike', "%{$term}%")
                    ->orWhere('address', 'ilike', "%{$term}%");
            });
        }

        $suppliers = $query->orderByDesc('created_at')->get();
        return response()->json([
            'status' => 'success',
            'message' => 'Suppliers retrieved successfully.',
            'data' => $suppliers
        ]);
    }

    public function show($id)
    {
        $request = request();
        $user = $request->user();
        $canBrowseSuppliers = collect(self::SUPPLIER_BROWSING_WORKFLOW_PERMISSIONS)
            ->contains(fn ($permission) => $this->hasPermission($request, $permission));
        if (!$canBrowseSuppliers) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to view suppliers.', 'data' => null], 403);
        }
        $supplier = Supplier::find($id);
        if (!$supplier) {
            return response()->json(['status' => 'failed', 'message' => 'Supplier not found.', 'data' => null], 404);
        }
        $canBrowseThisSupplier = collect(self::SUPPLIER_BROWSING_WORKFLOW_PERMISSIONS)
            ->contains(fn ($permission) => $this->hasPermission($request, $permission, $supplier->company_id));
        if (!$canBrowseThisSupplier) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to view supplier.', 'data' => null], 403);
        }
        if (!$supplier) {
            return response()->json(['status' => 'failed', 'message' => 'Supplier not found.', 'data' => null], 404);
        }
        return response()->json([
            'status' => 'success',
            'message' => 'Supplier retrieved successfully.',
            'data' => $supplier
        ]);
    }

    /**
     * The supplier's ledger account from the books, in the Tally layout (Dr/Cr, Particulars, Vch Type,
     * Vch No, Debit, Credit) with opening and closing balances. ?date_from, ?date_to, ?corrections=1.
     */
    public function ledger(Request $request, $id)
    {
        $supplier = Supplier::find($id);
        if (!$supplier || $supplier->company_id !== $request->user()->company_id) {
            return response()->json(['status' => 'failed', 'message' => 'Supplier not found.', 'data' => null], 404);
        }
        $allowed = collect(['can_view_suppliers', 'can_view_payments', 'can_view_general_ledger', 'can_view_accounts_payable'])
            ->contains(fn ($permission) => $this->hasPermission($request, $permission, $supplier->company_id));
        if (!$allowed) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to view this ledger.', 'data' => null], 403);
        }

        return response()->json(['status' => 'success', 'data' => app(\App\Services\SupplierLedgerService::class)->ledger(
            $supplier->company_id, $supplier, $request->input('date_from') ?: null, $request->input('date_to') ?: null, $request->boolean('corrections'),
        )]);
    }

    /**
     * The supplier's account, oldest first: bills (and opening balances) raise what is owed, debit
     * notes and payments bring it down. A goods receipt shows as a bill unless one already covers it.
     */
    public function statement(Request $request, $id)
    {
        $supplier = Supplier::find($id);
        if (!$supplier) {
            return response()->json(['status' => 'failed', 'message' => 'Supplier not found.', 'data' => null], 404);
        }
        $canBrowse = collect(self::SUPPLIER_BROWSING_WORKFLOW_PERMISSIONS)
            ->contains(fn ($permission) => $this->hasPermission($request, $permission, $supplier->company_id));
        if (!$canBrowse) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to view supplier.', 'data' => null], 403);
        }

        $entries = collect();
        $bills = DB::table('accounts_payable')->where('vendor_id', $supplier->id)
            ->whereNotIn('status', ['draft', 'cancelled'])->get();
        foreach ($bills as $b) {
            $meta = json_decode($b->metadata ?? '{}', true) ?: [];
            $kind = $meta['kind'] ?? 'bill';
            $amount = round((float) $b->total_amount, 2);
            $entries->push([
                'date' => substr((string) $b->invoice_date, 0, 10),
                'type' => $kind,
                'reference' => $b->invoice_number,
                'description' => $b->description ?: ($kind === 'debit_note' ? 'Debit note' : 'Bill'),
                'billed' => $kind === 'debit_note' ? 0.0 : $amount,
                'paid' => $kind === 'debit_note' ? $amount : 0.0,
            ]);
        }
        // A transporter's delivery invoices are its bills.
        $deliveries = DB::table('delivery_invoices as d')
            ->leftJoin('order_dispatches as od', 'od.id', '=', 'd.order_dispatch_id')
            ->leftJoin('orders as o', 'o.id', '=', 'od.order_id')
            ->leftJoin('customers as c', 'c.id', '=', 'o.customer_id')
            ->where('d.supplier_id', $supplier->id)->where('d.status', '!=', 'cancelled')
            ->leftJoin('expenses as x', 'x.id', '=', 'd.expense_id')
            ->select('d.invoice_number', 'd.transporter_invoice_number', 'd.invoice_date', 'd.created_at', 'd.zone', 'd.expense_id', 'x.expense_date', 'x.expense_number',
                'd.number_of_cartons', 'd.total_amount', 'd.order_reference', 'o.order_number', DB::raw("coalesce(nullif(trim(c.business_name), ''), c.name) as customer_name"),
                DB::raw('(SELECT i.file_number FROM invoices i WHERE i.order_id = o.id ORDER BY i.created_at LIMIT 1) as invoice_file_number'))
            ->get();
        foreach ($deliveries as $d) {
            $sale = preg_match('/^\d+$/', trim((string) $d->invoice_file_number))
                ? 'Invoice ' . \App\Models\Invoice::printedNumber(null, $d->invoice_file_number)
                : "Order {$d->order_number}";
            $what = $d->order_number ? $sale . ($d->customer_name ? " - {$d->customer_name}" : '') : $d->order_reference;
            $entries->push([
                'date' => substr((string) ($d->invoice_date ?? $d->created_at), 0, 10),
                'type' => 'bill',
                'reference' => $d->invoice_number,
                'description' => 'Delivery' . ($what ? " - {$what}" : '')
                    . ($d->number_of_cartons ? " ({$d->number_of_cartons} ctns" . ($d->zone ? ", {$d->zone}" : '') . ')' : '')
                    . ($d->transporter_invoice_number ? " - their inv {$d->transporter_invoice_number}" : ''),
                'billed' => round((float) $d->total_amount, 2),
                'paid' => 0.0,
            ]);
            // Paid from Petty Cash (an expense), not by a supplier payment: shown paid here too.
            if ($d->expense_id) {
                $entries->push([
                    'date' => substr((string) ($d->expense_date ?? $d->invoice_date ?? $d->created_at), 0, 10),
                    'type' => 'payment',
                    'reference' => $d->expense_number ? preg_replace('/^(EXP)-[\w-]+-(\d{4})$/', '$1-$2', $d->expense_number) : $d->invoice_number,
                    'description' => "Paid from Petty Cash - {$d->invoice_number}",
                    'billed' => 0.0,
                    'paid' => round((float) $d->total_amount, 2),
                ]);
            }
        }

        $covered = $bills->map(fn ($b) => json_decode($b->metadata ?? '{}', true)['receipt_id'] ?? null)->filter()->all();

        $receipts = DB::table('product_receipts as r')
            ->leftJoin('purchase_orders as po', 'po.id', '=', 'r.purchase_order_id')
            ->where('r.supplier_id', $supplier->id)
            ->whereNotIn('r.id', $covered)
            ->select('r.product_receipt_number', 'r.reference_number', 'r.created_at', 'r.shipping_cost', 'r.logistics_cost', 'po.tax_rate',
                DB::raw('(SELECT COALESCE(SUM(COALESCE(i.quantity, 0) * COALESCE(i.unit_price, 0)), 0) FROM product_receipt_items i WHERE i.product_receipt_id = r.id) as goods'))
            ->get();
        foreach ($receipts as $r) {
            $goods = round((float) $r->goods, 2);
            $vat = (float) $r->tax_rate > 0 ? round($goods * (float) $r->tax_rate / 100, 2) : 0.0;
            $entries->push([
                'date' => substr((string) $r->created_at, 0, 10),
                'type' => 'receipt',
                'reference' => $r->product_receipt_number,
                'description' => 'Goods received' . ($r->reference_number ? " (invoice {$r->reference_number})" : ''),
                'billed' => round($goods + (float) $r->shipping_cost + (float) $r->logistics_cost + $vat, 2),
                'paid' => 0.0,
            ]);
        }

        $payments = DB::table('supplier_payments')->where('supplier_id', $supplier->id)->where('status', 'completed')->get();
        foreach ($payments as $p) {
            $entries->push([
                'payment_id' => $p->id, // so the statement can cancel or delete one captured in error
                'date' => substr((string) $p->payment_date, 0, 10),
                'type' => 'payment',
                'reference' => $p->payment_number,
                'description' => 'Payment - ' . (['mpesa' => 'M-Pesa', 'bank_transfer' => 'Bank Transfer'][$p->payment_method] ?? ucwords(str_replace('_', ' ', (string) $p->payment_method)))
                    . ($p->transaction_reference ? " ({$p->transaction_reference})" : ''),
                'billed' => 0.0,
                'paid' => round((float) $p->amount, 2),
            ]);
        }

        // Bills before payments on the same day, as on the supplier's ledger.
        $order = ['opening_balance' => 0, 'bill' => 1, 'receipt' => 1, 'debit_note' => 2, 'payment' => 3];
        $balance = 0.0;
        $rows = $entries->sortBy([['date', 'asc'], fn ($a, $b) => ($order[$a['type']] ?? 9) <=> ($order[$b['type']] ?? 9)])
            ->values()
            ->map(function ($e) use (&$balance) {
                $balance = round($balance + $e['billed'] - $e['paid'], 2);
                return $e + ['balance' => $balance];
            });

        // Optional period: what came before it is one opening balance line, what came after is left out.
        // ?period=all: the whole account, from the first record to today (the full statement page's default).
        $from = $request->filled('date_from') ? substr($request->input('date_from'), 0, 10) : null;
        $to = $request->filled('date_to') ? substr($request->input('date_to'), 0, 10) : null;
        if ($request->input('period') === 'all') {
            $from = $rows->isEmpty() ? now()->toDateString() : (string) $rows->first()['date'];
            $to = now()->toDateString();
        }
        $allRows = $rows;
        if ($from || $to) {
            $before = $from ? $rows->filter(fn ($e) => $e['date'] < $from) : collect();
            $inPeriod = $rows->filter(fn ($e) => (!$from || $e['date'] >= $from) && (!$to || $e['date'] <= $to))->values();
            $opening = round($before->sum('billed') - $before->sum('paid'), 2);
            $rows = $inPeriod;
            if ($from) {
                $rows->prepend(['date' => $from, 'type' => 'opening_balance', 'reference' => 'OB', 'description' => 'Opening balance',
                    'billed' => 0.0, 'paid' => 0.0, 'balance' => $opening]);
            }
            $balance = $rows->isEmpty() ? $opening : (float) $rows->last()['balance'];
        }

        $termsDays = max(0, (int) $supplier->payment_terms_days);
        // A period ending in the future (this month, say) is aged as at today.
        $asAt = min($to ?: now()->toDateString(), now()->toDateString());
        $company = \App\Models\Company::find($supplier->company_id, ['id', 'name', 'logo_url', 'letterhead_url']);
        $periodFrom = $from ?: ($allRows->isEmpty() ? null : (string) $allRows->first()['date']);
        $periodTo = $to ?: now()->toDateString();

        return response()->json([
            'status' => 'success',
            'data' => [
                'entries' => $rows,
                'totals' => [
                    'billed' => round($rows->sum('billed'), 2),
                    'paid' => round($rows->sum('paid'), 2),
                    'balance' => $balance,
                ],
                'supplier' => $supplier->only(['id', 'name', 'contact_person', 'email', 'phone', 'address', 'tax_information',
                    'payment_terms_type', 'payment_terms_days', 'payment_terms_description', 'credit_limit']),
                'company' => $company ? ['name' => $company->name, 'logo_url' => $company->logo_url, 'letterhead_url' => $company->letterhead_url] : null,
                'period' => [
                    'from' => $periodFrom,
                    'to' => $periodTo,
                    'label' => ($periodFrom ? \Carbon\Carbon::parse($periodFrom)->format('d/m/Y') : '') . ' - ' . \Carbon\Carbon::parse($periodTo)->format('d/m/Y'),
                ],
                'opening_balance' => $from ? round((float) ($rows->first()['balance'] ?? 0), 2) : 0.0,
                'closing_balance' => round($balance, 2),
                'terms_days' => $termsDays,
                'bills' => $this->billsPayable($allRows, $asAt, $termsDays),
            ],
        ]);
    }

    /**
     * Each bill still on the account as at a date, as on the bills payable tracker: due on its date plus the
     * supplier's credit days, payments and debit notes clearing the oldest bills first. Paid, Part Paid,
     * Unpaid (within terms) or Overdue, with the days overdue and an ageing by the bill's age.
     */
    private function billsPayable($rows, string $asAt, int $termsDays): array
    {
        $upTo = $rows->filter(fn ($e) => $e['date'] <= $asAt);
        $credit = round((float) $upTo->sum('paid'), 2);
        $asAtDay = \Carbon\Carbon::parse($asAt)->startOfDay();
        $n = $termsDays;
        $buckets = [
            ['label' => "Within terms (0-{$n} days)", 'amount' => 0.0],
            ['label' => ($n + 1) . '-' . ($n + 30) . ' days', 'amount' => 0.0],
            ['label' => ($n + 31) . '-' . ($n + 60) . ' days', 'amount' => 0.0],
            ['label' => 'Over ' . ($n + 60) . ' days', 'amount' => 0.0],
        ];

        $bills = [];
        foreach ($upTo->filter(fn ($e) => $e['billed'] > 0)->sortBy('date')->values() as $e) {
            $amount = round((float) $e['billed'], 2);
            $paid = round(min($amount, max(0, $credit)), 2);
            $credit = round($credit - $paid, 2);
            $balance = round($amount - $paid, 2);
            $date = \Carbon\Carbon::parse($e['date'])->startOfDay();
            $due = $date->copy()->addDays($termsDays);
            $age = (int) $date->diffInDays($asAtDay, false);
            $overdue = $balance > 0 && $due->lt($asAtDay) ? (int) $due->diffInDays($asAtDay) : 0;
            $bucket = null;
            if ($balance > 0) {
                $bucket = $overdue === 0 ? 0 : ($overdue <= 30 ? 1 : ($overdue <= 60 ? 2 : 3));
                $buckets[$bucket]['amount'] += $balance;
            }
            $bills[] = [
                'date' => $e['date'],
                'reference' => $e['reference'],
                'description' => $e['description'],
                'amount' => $amount,
                'paid' => $paid,
                'balance' => $balance,
                'due_date' => $due->toDateString(),
                'age_days' => max(0, $age),
                'days_overdue' => $overdue,
                'status' => $balance <= 0 ? 'Paid' : ($overdue > 0 ? 'Overdue' : ($paid > 0 ? 'Part Paid' : 'Unpaid')),
                'bucket' => $bucket,
            ];
        }

        $open = array_values(array_filter($bills, fn ($b) => $b['balance'] > 0));
        $outstanding = round(array_sum(array_column($open, 'balance')), 2);
        $overdue = round(array_sum(array_map(fn ($b) => $b['days_overdue'] > 0 ? $b['balance'] : 0, $open)), 2);
        $nextDue = collect($open)->filter(fn ($b) => $b['days_overdue'] === 0)->min('due_date');

        return [
            'as_at' => $asAt,
            'rows' => $bills,
            'buckets' => array_map(fn ($b) => ['label' => $b['label'], 'amount' => round($b['amount'], 2)], $buckets),
            'summary' => [
                'billed' => round(array_sum(array_column($bills, 'amount')), 2),
                'paid' => round(array_sum(array_column($bills, 'paid')), 2),
                'outstanding' => $outstanding,
                'overdue' => $overdue,
                'within_terms' => round($outstanding - $overdue, 2),
                'bills_open' => count($open),
                'bills_overdue' => count(array_filter($open, fn ($b) => $b['days_overdue'] > 0)),
                'bills_paid' => count($bills) - count($open),
                // Paid ahead of the bills (an advance), not yet against any bill.
                'advance' => max(0, $credit),
                'next_due_date' => $nextDue,
            ],
        ];
    }

    public function store(Request $request)
    {
        $user = $request->user();
        // can_create_suppliers is what roles (e.g. Accountant) are given and what the Add Supplier button checks.
        if (!$this->hasPermission($request, 'can_create_suppliers', $user->company_id)
            && !$this->hasPermission($request, 'can_manage_suppliers', $user->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to create suppliers.', 'data' => null], 403);
        }
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'nullable|email',
            'phone' => 'nullable|string|max:32',
            'address' => 'nullable|string',
            'contact_person' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'is_active' => 'nullable|boolean',
            'bank_name' => 'nullable|string|max:255',
            'bank_account_number' => 'nullable|string|max:64',
            'bank_branch' => 'nullable|string|max:255',
            'bank_swift_code' => 'nullable|string|max:64',
            'payment_terms_type' => 'nullable|string|max:64',
            'payment_terms_days' => 'nullable|integer|min:0',
            'payment_terms_description' => 'nullable|string',
            'tax_information' => 'nullable|string',
            'credit_limit' => 'nullable|numeric|min:0|max:9999999999999',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 'failed', 'message' => $validator->errors(), 'data' => null], 400);
        }

        try {
            return DB::transaction(function () use ($request, $user) {
                // Debug: log the values before creation
                $data = [
                    'id' => (string) Str::uuid(),
                    'company_id' => $user->company_id,
                    'name' => $request->input('name'),
                    'email' => $request->input('email'),
                    'phone' => $request->input('phone'),
                    'address' => $request->input('address'),
                    'contact_person' => $request->input('contact_person'),
                    'notes' => $request->input('notes'),
                    'is_active' => $request->input('is_active', true),
                    'bank_name' => $request->input('bank_name'),
                    'bank_account_number' => $request->input('bank_account_number'),
                    'bank_branch' => $request->input('bank_branch'),
                    'bank_swift_code' => $request->input('bank_swift_code'),
                    'payment_terms_type' => $request->input('payment_terms_type'),
                    'payment_terms_days' => $request->input('payment_terms_days'),
                    'payment_terms_description' => $request->input('payment_terms_description'),
                    'tax_information' => $request->input('tax_information'),
                    'credit_limit' => $request->filled('credit_limit') ? $request->input('credit_limit') : null,
                ];

                Log::info('Creating supplier with data:', $data);
                Log::info('is_active value type: ' . gettype($data['is_active']));

                $supplier = Supplier::create($data);

                return response()->json([
                    'status' => 'success',
                    'message' => 'Supplier created successfully.',
                    'data' => $supplier
                ], 201);
            });
        } catch (\Exception $e) {
            Log::error('Failed to create supplier', ['error' => $e->getMessage()]);
            return response()->json([
                'status' => 'failed',
                'message' => 'Failed to create supplier: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function update(Request $request, $id)
    {
        $user = $request->user();
        $user = $request->user();
        if (!$this->hasPermission($request, 'can_update_suppliers', $user->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to update suppliers.', 'data' => null], 403);
        }
        $supplier = Supplier::find($id);
        if (!$supplier) {
            return response()->json(['status' => 'failed', 'message' => 'Supplier not found.', 'data' => null], 404);
        }
        if (!$this->hasPermission($request, 'can_update_suppliers', $supplier->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to update supplier.', 'data' => null], 403);
        }
        if (!$supplier) {
            return response()->json(['status' => 'failed', 'message' => 'Supplier not found.', 'data' => null], 404);
        }
        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:255',
            'email' => 'nullable|email',
            'phone' => 'nullable|string|max:32',
            'address' => 'nullable|string',
            'contact_person' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'is_active' => 'sometimes|boolean',
            'bank_name' => 'nullable|string|max:255',
            'bank_account_number' => 'nullable|string|max:64',
            'bank_branch' => 'nullable|string|max:255',
            'bank_swift_code' => 'nullable|string|max:64',
            'payment_terms_type' => 'nullable|string|max:64',
            'payment_terms_days' => 'nullable|integer|min:0',
            'payment_terms_description' => 'nullable|string',
            'tax_information' => 'nullable|string',
            'credit_limit' => 'nullable|numeric|min:0|max:9999999999999',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 'failed', 'message' => $validator->errors(), 'data' => null], 400);
        }

        $data = $validator->validated();

        // Ensure is_active is properly cast as boolean if provided
        if (isset($data['is_active'])) {
            $data['is_active'] = filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        $supplier->update($data);
        return response()->json([
            'status' => 'success',
            'message' => 'Supplier updated successfully.',
            'data' => $supplier
        ]);
    }

    /**
     * Credit used with a supplier against its limit, for the purchase order form to warn while an order
     * is filled in: adding = the order's total, except = the order being edited. Warns only.
     */
    public function creditUse(Request $request, $id)
    {
        $user = $request->user();
        $supplier = Supplier::where('company_id', $user->company_id)->find($id);
        if (!$supplier) {
            return response()->json(['status' => 'failed', 'message' => 'Supplier not found.', 'data' => null], 404);
        }
        $use = $supplier->creditUse((float) $request->input('adding', 0), $request->input('except') ?: null);

        return response()->json(['status' => 'success', 'data' => $use + ['warning' => $supplier->creditWarning($use)]]);
    }

    /**
     * Every item bought from each supplier, for the supplier export: from goods receipts (quantity
     * received, last cost and date) and purchase orders (quantity ordered), one row per supplier+item.
     */
    public function products(Request $request)
    {
        $companyId = $request->user()->company_id;
        $received = DB::table('product_receipt_items as ri')
            ->join('product_receipts as r', 'r.id', '=', 'ri.product_receipt_id')
            ->where('r.company_id', $companyId)->whereNotNull('r.supplier_id')->whereNotNull('ri.product_id')
            ->groupBy('r.supplier_id', 'ri.product_id', 'ri.variant_id')
            ->selectRaw("r.supplier_id, ri.product_id, ri.variant_id, sum(ri.quantity)::float received, count(distinct r.id) receipts,
                max(r.created_at) last_received,
                (array_agg(ri.unit_price order by r.created_at desc))[1]::float last_cost")
            ->get();
        $ordered = DB::table('purchase_order_items as pi')
            ->join('purchase_orders as po', 'po.id', '=', 'pi.purchase_order_id')
            ->where('po.company_id', $companyId)->whereNotNull('pi.product_id')->where('po.status', '!=', 'cancelled')
            ->groupBy('po.supplier_id', 'pi.product_id', 'pi.variant_id')
            ->selectRaw("po.supplier_id, pi.product_id, pi.variant_id, sum(pi.quantity)::float ordered, count(distinct po.id) orders,
                max(po.order_date) last_ordered,
                (array_agg(pi.unit_price order by po.order_date desc))[1]::float last_po_cost")
            ->get();

        $rows = [];
        foreach ($received as $r) {
            $rows["{$r->supplier_id}|{$r->product_id}|{$r->variant_id}"] = (array) $r;
        }
        foreach ($ordered as $o) {
            $k = "{$o->supplier_id}|{$o->product_id}|{$o->variant_id}";
            $rows[$k] = array_merge($rows[$k] ?? ['supplier_id' => $o->supplier_id, 'product_id' => $o->product_id, 'variant_id' => $o->variant_id], (array) $o);
        }
        $suppliers = Supplier::where('company_id', $companyId)->pluck('name', 'id');
        $products = DB::table('products')->whereIn('id', collect($rows)->pluck('product_id')->unique())->get(['id', 'name', 'item_number'])->keyBy('id');
        $variants = DB::table('product_variants')->whereIn('id', collect($rows)->pluck('variant_id')->filter()->unique())->pluck('name', 'id');

        $out = collect($rows)->map(function ($r) use ($suppliers, $products, $variants) {
            $p = $products->get($r['product_id']);
            $name = ($p->name ?? 'Item') . (!empty($r['variant_id']) && isset($variants[$r['variant_id']]) ? ' - ' . $variants[$r['variant_id']] : '');
            return [
                'supplier_id' => $r['supplier_id'],
                'supplier' => $suppliers[$r['supplier_id']] ?? 'Unknown supplier',
                'item_number' => $p->item_number ?? null,
                'item' => $name,
                'received' => (float) ($r['received'] ?? 0),
                'receipts' => (int) ($r['receipts'] ?? 0),
                'last_received' => !empty($r['last_received']) ? substr((string) $r['last_received'], 0, 10) : null,
                'ordered' => (float) ($r['ordered'] ?? 0),
                'orders' => (int) ($r['orders'] ?? 0),
                'last_ordered' => !empty($r['last_ordered']) ? substr((string) $r['last_ordered'], 0, 10) : null,
                'last_cost' => isset($r['last_cost']) ? round((float) $r['last_cost'], 2) : (isset($r['last_po_cost']) ? round((float) $r['last_po_cost'], 2) : null),
            ];
        })->sortBy([['supplier', 'asc'], ['item', 'asc']])->values();

        return response()->json(['status' => 'success', 'data' => $out]);
    }

    public function destroy($id)
    {
        $user = request()->user();
        $supplier = Supplier::find($id);
        if (!$supplier) {
            return response()->json(['status' => 'failed', 'message' => 'Supplier not found.', 'data' => null], 404);
        }
        if (!$this->hasPermission(request(), 'can_manage_suppliers', $supplier->company_id)) {
            return response()->json(['status' => 'failed', 'message' => 'Unauthorized to delete suppliers.', 'data' => null], 403);
        }
        $supplier->delete();
        return response()->json(['status' => 'success', 'message' => 'Supplier deleted.', 'data' => null]);
    }

}
