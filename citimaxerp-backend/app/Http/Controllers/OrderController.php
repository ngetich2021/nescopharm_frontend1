<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Customer;
use App\Models\DeliveryLocation;
use App\Models\DeliveryDetail;
use App\Models\Product;
use App\Models\Store;
use App\Models\ProductVariant;
use App\Models\InventoryBatch;
use App\Models\Logistic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Http\Traits\HandlesDatabaseErrors;
use App\Http\Traits\ChecksStockAvailability;
use App\Services\PackagingCalculatorService;
use App\Services\CustomerCreditTermsResolver;
use App\Services\TaxCompliance\EtimsTaxType;

class OrderController extends Controller
{
    use HandlesDatabaseErrors, ChecksStockAvailability;

    protected $calculator;
    protected CustomerCreditTermsResolver $creditTermsResolver;

    /**
     * Initialize the controller with middleware for authentication.
     */
    public function __construct(PackagingCalculatorService $calculator, CustomerCreditTermsResolver $creditTermsResolver)
    {
        $this->middleware('auth:sanctum');
        $this->calculator = $calculator;
        $this->creditTermsResolver = $creditTermsResolver;
    }

    /**
     * Check if the user has a specific permission.
     *
     * @param Request $request
     * @param string $permission
     * @return bool
     */
    /**
     * Canonical multi-tenant permission check: system admin, company admin, or specific permission.
     */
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

    /**
     * A line priced from a list ("NSPD 004") but sent without its unit gets the unit that list prices
     * it in ("Per pack of 100's"), so its pieces (base_quantity, what stock moves by) are packs x 100,
     * not the number of packs. Lines with a unit, or without a list price, are left as sent.
     */
    protected function withPriceUnit(array $item): array
    {
        if (!empty($item['price_unit']) || empty($item['price_label']) || empty($item['product_id'])) {
            return $item;
        }
        $list = strtok(trim((string) $item['price_label']), ' ');
        $unit = DB::table('product_price_tiers')->where('product_id', $item['product_id'])
            ->where('tier_name', $list)
            ->when(!empty($item['variant_id']), fn ($q) => $q->where(fn ($w) => $w->where('variant_id', $item['variant_id'])->orWhereNull('variant_id')))
            ->orderByRaw('variant_id is null')
            ->value('unit_of_measure');
        if ($unit) {
            $item['price_unit'] = $unit;
        }

        return $item;
    }

    /**
     * VAT rate for an order line: the rate picked on the line when one is sent
     * (so a product's tax can be overridden per order), otherwise the
     * product's current tax. Snapped to the eTIMS rates (0 / 8 / 16).
     */
    protected function lineTaxRate(array $item, ?Product $product): float
    {
        $rate = $item['tax_rate'] ?? null;
        if ($rate !== null && $rate !== '') {
            return EtimsTaxType::rate(EtimsTaxType::fromInput(null, $rate));
        }

        return EtimsTaxType::rateForProduct($product);
    }

    /**
     * Generate a unique order number for the company.
     *
     * @param string $companyId
     * @return string
     */
    protected function generateOrderNumber($companyId)
    {
        $prefix = 'ORD-' . substr($companyId, 0, 8) . '-';

        // Use raw query to avoid model accessors interfering
        $lastOrder = DB::table('orders')
            ->select('order_number')
            ->where('company_id', $companyId)
            ->where('order_number', 'like', $prefix . '%')
            ->orderBy('order_number', 'desc')
            ->lockForUpdate()
            ->first();

        $nextNumber = $lastOrder ? (int) substr($lastOrder->order_number, strlen($prefix)) + 1 : 1;
        return $prefix . str_pad($nextNumber, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Generate a unique tracking number.
     *
     * @param string $companyId
     * @return string
     */
    protected function generateTrackingNumber($companyId)
    {
        $prefix = 'TRK-' . substr($companyId, 0, 8) . '-';
        $lastLogistic = Logistic::where('company_id', $companyId)
            ->where('tracking_number', 'like', $prefix . '%')
            ->orderBy('tracking_number', 'desc')
            ->first();

        $nextNumber = $lastLogistic ? (int) substr($lastLogistic->tracking_number, strlen($prefix)) + 1 : 1;
        return $prefix . str_pad($nextNumber, 4, '0', STR_PAD_LEFT);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        // A rep listing only their own orders (?mine=1) doesn't need
        // can_view_orders - they're not browsing the company's orders, just
        // tracking their own past sales (e.g. the POS "Orders" tab).
        $mine = $request->boolean('mine');
        if (!$mine && !$this->hasPermission($request, 'can_view_orders', $user->company_id)) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Unauthorized to view orders.',
            ], 403);
        }


        try {
            return $this->executeWithRetry(function () use ($request, $mine) {
                $user = $request->user();
                $query = Order::with([
                    'customer' => function ($query) {
                        $query->select('id', 'name', 'email', 'phone', 'customer_type', 'business_name', 'contact_person_name', 'contact_person_phone', 'contact_person_email', 'address', 'city', 'state', 'country', 'postal_code', 'payment_method', 'status');
                    }
                ]);

                if ($mine) {
                    $query->where('company_id', $user->company_id)
                        ->where('sales_rep_id', $user->id);
                } elseif (!$this->hasPermission($request, 'can_manage_all_quotes')) {
                    $query->where('company_id', $user->company_id);
                } else {
                    if ($request->filled('company_id')) {
                        $query->where('company_id', $request->input('company_id'));
                    }
                }

                if ($request->filled('search')) {
                    $term = $request->input('search');
                    $query->where(function ($q) use ($term) {
                        $q->where('order_number', 'ilike', "%{$term}%")
                            // Its invoice's number, e.g. NSK/0427.
                            ->orWhereHas('invoice', fn ($iq) => $iq->whereNumberMatches($term))
                            ->orWhereHas('customer', function ($cq) use ($term) {
                                $cq->where('name', 'ilike', "%{$term}%")
                                    ->orWhere('business_name', 'ilike', "%{$term}%");
                            });
                    });
                }

                $perPage = (int) $request->input('per_page', 1000);
                $orders = $query->with('invoice:id,order_id,invoice_number,file_number')->select('id', 'customer_id', 'company_id', 'order_number', 'total_amount', 'discount', 'tax', 'final_amount', 'status', 'payment_status', 'invoice_approved_at', 'order_date', 'created_at', 'updated_at')
                    ->orderBy('order_date', 'desc')
                    ->orderBy('created_at', 'desc')
                    ->paginate($perPage);

                return response()->json([
                    'status' => 'success',
                    'message' => 'Orders retrieved successfully.',
                    'orders' => $orders,
                ], 200);
            });
        } catch (\Exception $e) {
            return $this->handleDatabaseError($e, 'fetching orders');
        }
    }


    public function show(Request $request, $id)
    {
        $user = $request->user();
        if (!$this->hasPermission($request, 'can_view_orders', $user->company_id)) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Unauthorized to view orders.',
            ], 403);
        }

        try {
            $user = $request->user();
            $query = Order::where('id', $id)
                ->with([
                    'customer' => function ($query) {
                        $query->select('id', 'name', 'email', 'phone', 'customer_type', 'business_name', 'contact_person_name', 'contact_person_phone', 'contact_person_email', 'address', 'city', 'state', 'country', 'postal_code', 'payment_method', 'status');
                    },
                    'deliveryLocation' => function ($query) {
                        $query->select('*');
                    },
                    'orderItems' => function ($query) {
                        // price_unit must come back: Edit Order sends each line's unit again, and a line
                        // sent without it saves pieces = packs (2 packs of 100 became 2 pieces of stock).
                        $query->select('id', 'order_id', 'product_id', 'variant_id', 'quantity', 'base_quantity', 'packaging_breakdown', 'unit_price', 'price_label', 'price_unit', 'total_price', 'tax_rate', 'tax_amount')
                            ->with([
                                'product' => function ($query) {
                                    $query->select('id', 'name', 'price', 'store_id', 'has_packaging', 'base_unit', 'tax_rate', 'is_taxable')
                                        ->with([
                                            'store' => function ($query) {
                                                $query->select('id', 'name');
                                            },
                                            'sellablePackagingUnits' => function ($query) {
                                                $query->select('id', 'product_id', 'unit_name', 'unit_abbreviation', 'base_unit_quantity', 'price_per_unit', 'is_base_unit', 'display_order')
                                                    ->whereRaw('is_active = true')
                                                    ->orderBy('display_order');
                                            }
                                        ]);
                                },
                                'variant' => function ($query) {
                                    $query->select('id', 'product_id', 'name', 'sku', 'price', 'cost', 'attributes');
                                }
                            ]);
                    },
                    'payments' => function ($query) {
                        $query->select('id', 'order_id', 'amount_paid', 'payment_method', 'status', 'created_at');
                    },
                    'deliveryDetails' => function ($query) {
                        $query->select('id', 'order_id', 'delivery_status', 'estimated_delivery_date', 'created_at', 'updated_at');
                    },
                    'invoiceApprover:id,first_name,last_name,email',
                    'invoice:id,order_id,invoice_number,file_number,status,etims_status',
                ]);

            if (!$this->hasPermission($request, 'can_manage_all_quotes')) {
                $query->where('company_id', $user->company_id);
            }

            $order = $query->first();

            if (!$order) {
                return response()->json([
                    'status' => 'failed',
                    'message' => 'Order not found or not authorized.',
                ], 404);
            }

            // The page shows Approve from this, so it never disagrees with approveInvoice().
            $order->setAttribute('can_approve_invoice', $order->invoiceApprovalBlock($user) === null);
            $order->setAttribute('invoice_approval_block', Order::canApproveInvoices($user) ? $order->invoiceApprovalBlock($user) : null);

            return response()->json([
                'status' => 'success',
                'order' => $order,
            ], 200);
        } catch (\Exception $e) {
            Log::error('Failed to retrieve order details', ['error' => $e->getMessage()]);
            return response()->json([
                'status' => 'failed',
                'message' => 'Failed to retrieve order details: ' . $e->getMessage(),
            ], 500);
        }
    }


    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'customer_id' => 'nullable|uuid|exists:customers,id',
            'sales_rep_id' => 'nullable|uuid|exists:users,id',
            'discount' => 'nullable|numeric|min:0|max:9999999999999.99',
            'tax' => 'nullable|numeric|min:0|max:9999999999999.99',
            'status' => 'required|string|in:pending,processing,completed,cancelled',
            'payment_status' => 'nullable|string',
            'payment_option' => 'sometimes|in:instant,credit',
            'payment_terms' => 'nullable|string',
            'due_date' => 'nullable|date',
            'delivery_location_id' => 'nullable|uuid|exists:delivery_locations,id',
            'tracking_number' => 'nullable|string|max:100',
            'amount_paid' => 'nullable|numeric|min:0|max:9999999999999.99',
            'currency' => 'nullable|string|in:KES,USD',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|uuid|exists:products,id',
            'items.*.variant_id' => 'nullable|uuid|exists:product_variants,id',
            'items.*.quantity' => 'required|numeric|min:0.0001',
            'items.*.unit_price' => 'required|numeric|min:0|max:999999.99',
            'items.*.price_label' => 'nullable|string|max:100',
            'items.*.price_unit' => 'nullable|string|max:50',
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'order_date' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'failed',
                'message' => $validator->errors(),
            ], 400);
        }

        $user = $request->user();
        if (!$this->hasPermission($request, 'can_create_orders', $user->company_id)) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Unauthorized to create orders.',
            ], 403);
        }

        // From 25/11/2026 there are no past orders: every new order, whatever its date, is checked
        // against stock and takes it like any other. Orders already flagged is_historical stay so.
        $isHistorical = false;

        try {
            Log::info('Order creation attempt', [
                'user_id' => $request->user()->id,
                'company_id' => $request->user()->company_id,
                'request' => $request->all(),
            ]);
            $user = $request->user();
            if (!$user->company_id) {
                return response()->json([
                    'status' => 'failed',
                    'message' => 'User is not assigned to a company.',
                ], 400);
            }

            $customer = null;
            if ($request->filled('customer_id')) {
                $customer = Customer::find($request->input('customer_id'));
                if (!$customer) {
                    return response()->json([
                        'status' => 'failed',
                        'message' => 'Customer not found.',
                    ], 404);
                }
                if (!$this->hasPermission($request, 'can_create_orders', $customer->company_id)) {
                    return response()->json([
                        'status' => 'failed',
                        'message' => 'Unauthorized to create orders for this customer’s company.',
                    ], 403);
                }
            }

            // Work out payment_type/credit_terms_days from the customer's registered
            // payment method (mirrors InvoiceController's cash/credit resolution), unless
            // this is an explicit instant/cash sale or there's no customer on the order yet.
            $paymentOption = $request->input('payment_option');
            if ($paymentOption === 'instant' || !$customer) {
                $orderCredit = [
                    'payment_type' => 'cash',
                    'credit_terms_days' => null,
                ];
            } else {
                $orderCredit = $this->creditTermsResolver->resolve(
                    $customer,
                    $request->input('order_date', now()->toDateString()),
                    $request->input('due_date'),
                    $request->input('payment_terms'),
                    $paymentOption === 'credit',
                );
            }

            // Overdue credit invoices no longer stop a credit order: the order form shows them as a
            // warning (CustomerController::creditTerms 'overdue'), and the sale goes ahead.

            // Validate delivery location if provided
            if ($request->has('delivery_location_id')) {
                $deliveryLocation = DeliveryLocation::find($request->input('delivery_location_id'));
                if ($deliveryLocation->company_id !== $user->company_id && !$this->hasPermission($request, 'can_manage_all_quotes')) {
                    return response()->json([
                        'status' => 'failed',
                        'message' => 'Delivery location does not belong to user’s company.',
                    ], 403);
                }
            }

            // Validate products/variants and calculate total amount
            $totalAmount = 0;
            $totalTaxAmount = 0;
            $belowMinimumPrice = false;
            $items = array_map(fn ($item) => $this->withPriceUnit($item), $request->input('items'));
            foreach ($items as $index => $item) {
                $product = Product::with('store')->find($item['product_id']);
                if ($product->company_id !== $user->company_id && !$this->hasPermission($request, 'can_manage_all_quotes')) {
                    return response()->json([
                        'status' => 'failed',
                        'message' => "Item at index {$index}: Product does not belong to user’s company.",
                    ], 403);
                }

                // Validate store if store_id is set
                if ($product->store_id) {
                    $store = $product->store;
                    if (!$store || $store->company_id !== $user->company_id && !$this->hasPermission($request, 'can_manage_all_quotes')) {
                        return response()->json([
                            'status' => 'failed',
                            'message' => "Item at index {$index}: Store does not belong to user’s company.",
                        ], 403);
                    }
                    if (!$store->is_active) {
                        return response()->json([
                            'status' => 'failed',
                            'message' => "Item at index {$index}: Store is not active.",
                        ], 400);
                    }
                }

                $cost = $product->unit_cost;
                $stockQuantity = $product->stock_quantity;
                $priceToCheck = $product->price;

                // Handle variant if provided
                if (!empty($item['variant_id'])) {
                    $variant = ProductVariant::where('id', $item['variant_id'])
                        ->where('product_id', $item['product_id'])
                        ->where('company_id', $user->company_id)
                        ->first();

                    if (!$variant) {
                        return response()->json([
                            'status' => 'failed',
                            'message' => "Item at index {$index}: Variant not found or does not belong to the product/company.",
                        ], 404);
                    }

                    if (!$variant->is_active) {
                        return response()->json([
                            'status' => 'failed',
                            'message' => "Item at index {$index}: Variant is not active.",
                        ], 400);
                    }

                    $cost = $variant->cost;
                    $stockQuantity = $variant->stock_quantity;
                    $priceToCheck = $variant->price; // Use variant price for validation

                    // Validate variant store if set
                    if ($variant->store_id) {
                        $variantStore = Store::find($variant->store_id);
                        if (!$variantStore || $variantStore->company_id !== $user->company_id && !$this->hasPermission($request, 'can_manage_all_quotes')) {
                            return response()->json([
                                'status' => 'failed',
                                'message' => "Item at index {$index}: Variant store does not belong to user’s company.",
                            ], 403);
                        }
                        if (!$variantStore->is_active) {
                            return response()->json([
                                'status' => 'failed',
                                'message' => "Item at index {$index}: Variant store is not active.",
                            ], 400);
                        }
                    }
                }

                // Quantity is in packs of the price-list unit; stock is held in pieces.
                $packs = (float) $item['quantity'];
                $baseQuantity = PackagingCalculatorService::piecesFor($packs, $item['price_unit'] ?? null);
                $packagingBreakdown = null;

                if ($product->has_packaging) {
                    $packagingBreakdown = $this->calculator->calculatePackagingBreakdown($product, $baseQuantity);
                }

                // Use unit price from request
                $unitPrice = $item['unit_price'];

                // Check if price is below minimum (for approval workflow)
                if ($unitPrice < $priceToCheck) {
                    $belowMinimumPrice = true;
                }

                // Validate stock if track_inventory is true
                if ($product->track_inventory && !$isHistorical && $baseQuantity > $stockQuantity) {
                    return response()->json([
                        'status' => 'failed',
                        'message' => PackagingCalculatorService::packStockMessage($index, $product->name, $packs, $item['price_unit'] ?? null, $baseQuantity, (int) $stockQuantity),
                    ], 400);
                }

                $totalAmount += $packs * $unitPrice;
                $totalTaxAmount += $packs * $unitPrice * $this->lineTaxRate($item, $product) / 100;
            }

            return DB::transaction(function () use ($request, $user, $customer, $totalAmount, $items, $belowMinimumPrice, $totalTaxAmount, $orderCredit, $isHistorical) {
                $discount = $request->input('discount', 0);
                // VAT is added on top of prices and always calculated from the
                // items (never taken from the request); a discount reduces the
                // taxable base proportionally.
                $tax = round($totalAmount > 0 ? $totalTaxAmount * max(0, $totalAmount - $discount) / $totalAmount : 0, 2);
                $finalAmount = $totalAmount - $discount + $tax;

                if ($finalAmount < 0) {
                    return response()->json([
                        'status' => 'failed',
                        'message' => 'Final amount cannot be negative.',
                    ], 400);
                }

                // Generate order number
                $orderNumber = $this->generateOrderNumber($user->company_id);

                // Ensure booleans are cast properly for Postgres
                $belowMinimumPriceBool = filter_var($belowMinimumPrice, FILTER_VALIDATE_BOOLEAN);
                $requiresApprovalBool = filter_var($belowMinimumPrice, FILTER_VALIDATE_BOOLEAN);

                // Create order
                $order = Order::create([
                    'id' => (string) Str::uuid(),
                    'order_number' => $orderNumber,
                    'customer_id' => $request->input('customer_id'),
                    'created_by' => $user->id,
                    'sales_rep_id' => $request->input('sales_rep_id'),
                    'payment_type' => $orderCredit['payment_type'],
                    'credit_terms_days' => $orderCredit['credit_terms_days'],
                    'company_id' => $user->company_id,
                    'total_amount' => $totalAmount,
                    'discount' => $discount,
                    'tax' => $tax,
                    'final_amount' => $finalAmount,
                    'status' => $request->input('status'),
                    'payment_status' => $request->input('payment_status', 'unpaid'),
                    'delivery_location_id' => $request->input('delivery_location_id'),
                    'tracking_number' => $request->input('tracking_number'),
                    'amount_paid' => $request->input('amount_paid', 0),
                    'currency' => $request->input('currency', 'KES'),
                    'notes' => $request->input('notes'),
                    'below_minimum_price' => $belowMinimumPriceBool,
                    'requires_approval' => $requiresApprovalBool,
                    'order_date' => $request->input('order_date', now()),
                ]);

                if ($isHistorical) {
                    // Booleans bind as integers here, which Postgres rejects for a boolean column.
                    // A past sale already happened, so it is complete and signed off for invoicing straight away.
                    DB::update(
                        "UPDATE orders SET is_historical = true, status = 'completed', invoice_approved_at = NOW(), invoice_approved_by = ? WHERE id = ?",
                        [$user->id, $order->id]
                    );
                    $order->refresh();
                }

                // Create order items and update stock
                foreach ($items as $item) {
                    $product = Product::find($item['product_id']);
                    $variant = !empty($item['variant_id']) ? ProductVariant::find($item['variant_id']) : null;

                    $packs = (float) $item['quantity'];
                    $baseQuantity = PackagingCalculatorService::piecesFor($packs, $item['price_unit'] ?? null);
                    $packagingBreakdown = null;

                    if ($product->has_packaging) {
                        $packagingBreakdown = $this->calculator->calculatePackagingBreakdown($product, $baseQuantity);
                    }

                    // Use unit price from request
                    $unitPrice = $item['unit_price'];

                    // Stock (and FEFO batches) are taken once the order is dispatched or receipted - see OrderStockService.
                    $batchAllocations = null;

                    OrderItem::create([
                        'id' => (string) Str::uuid(),
                        'order_id' => $order->id,
                        'product_id' => $item['product_id'],
                        'variant_id' => !empty($item['variant_id']) ? $item['variant_id'] : null,
                        'unit_id' => null,
                        'quantity' => $packs,
                        'unit_quantity' => null,
                        'base_quantity' => $baseQuantity,
                        'packaging_breakdown' => $packagingBreakdown,
                        'batch_allocations' => $batchAllocations,
                        'unit_price' => $unitPrice,
                        'price_label' => $item['price_label'] ?? null,
                        'price_unit' => $item['price_unit'] ?? null,
                        'total_price' => $packs * $unitPrice,
                        'tax_rate' => $this->lineTaxRate($item, $product),
                        'tax_amount' => round($unitPrice * $packs * $this->lineTaxRate($item, $product) / 100, 2),
                        'company_id' => $user->company_id,
                    ]);
                }

                // Orders created already paid come with their receipt.
                $orderStock = app(\App\Services\OrderStockService::class);
                if ($orderStock->shouldTakeStock($order)) {
                    $orderStock->deduct($order);
                }

                if (!$isHistorical) {
                    app(\App\Services\NotificationService::class)->orderAwaitingInvoiceApproval($order, $user->id);
                } else {
                    // A past sale is on record in full straight away: its invoice and delivered dispatch.
                    try {
                        // Own savepoint: a failure here must not spoil the order being saved.
                        DB::transaction(fn () => app(\App\Services\InvoiceOrderService::class)->ensurePastOrderRecords($order->fresh(), $user));
                    } catch (\Throwable $e) {
                        Log::warning('Past order records not completed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                    }
                }

                $message = 'Order created successfully.';
                if ($belowMinimumPrice) {
                    $message .= ' Note: This order contains items priced below minimum and requires approval.';
                }

                Log::info('Order created', [
                    'user_id' => $user->id,
                    'order_id' => $order->id,
                    'company_id' => $user->company_id,
                    'order_number' => $order->order_number,
                ]);

                return response()->json([
                    'status' => 'success',
                    'message' => $message,
                    'order' => $order->load([
                        'customer',
                        'deliveryLocation',
                        'orderItems.product.store',
                        'orderItems.product.sellablePackagingUnits',
                        'orderItems.variant',
                        'orderItems.packagingUnit'
                    ]),
                    'requires_approval' => $belowMinimumPrice,
                ], 201);
            });
        } catch (\Exception $e) {
            Log::error('Failed to create order', ['error' => $e->getMessage()]);
            return response()->json([
                'status' => 'failed',
                'message' => 'Failed to create order: ' . $e->getMessage(),
            ], 500);
        }
    }


    public function update(Request $request, $id)
    {
        $user = $request->user();
        if (!$this->hasPermission($request, 'can_update_orders', $user->company_id)) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Unauthorized to edit orders.',
            ], 403);
        }

        $order = Order::where('id', $id)->first();
        if (!$order) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Order not found.',
            ], 404);
        }

        if (!$this->hasPermission($request, 'can_update_orders', $order->company_id)) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Unauthorized to edit orders for this company.',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'customer_id' => 'sometimes|uuid|exists:customers,id',
            'discount' => 'sometimes|numeric|min:0|max:9999999999999.99',
            'tax' => 'sometimes|numeric|min:0|max:9999999999999.99',
            'status' => 'sometimes|string|in:pending,processing,completed,cancelled',
            'payment_status' => 'sometimes|string|in:unpaid,partial,paid',
            'payment_type' => 'sometimes|in:cash,credit',
            'credit_terms_days' => 'nullable|integer|min:0',
            'delivery_location_id' => 'nullable|uuid|exists:delivery_locations,id',
            'tracking_number' => 'nullable|string|max:100',
            'amount_paid' => 'sometimes|numeric|min:0|max:9999999999999.99',
            'currency' => 'sometimes|string|in:KES,USD',
            'notes' => 'nullable|string',
            'items' => 'sometimes|array|min:1',
            'items.*.product_id' => 'required_with:items|uuid|exists:products,id',
            'items.*.variant_id' => 'nullable|uuid|exists:product_variants,id',
            'items.*.quantity' => 'required_with:items|integer|min:1',
            'items.*.unit_price' => 'required_with:items|numeric|min:0|max:999999.99',
            'items.*.price_label' => 'nullable|string|max:100',
            'items.*.price_unit' => 'nullable|string|max:50',
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'order_date' => 'nullable|date',
            'sales_rep_id' => 'nullable|uuid|exists:users,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'failed',
                'message' => $validator->errors(),
            ], 400);
        }

        // Re-dating never makes an order a past sale (or takes an existing one out of being one):
        // from 25/11/2026 only orders already flagged is_historical are past sales.
        $toHistorical = null;

        // The invoice date follows the order date, except on an invoice already signed by live eTIMS.
        $invoice = \App\Models\Invoice::where('order_id', $order->id)->first();
        $newDate = $request->filled('order_date') ? \Carbon\Carbon::parse($request->input('order_date'))->startOfDay() : null;
        $invoiceDateMoves = $invoice && $newDate && $invoice->invoice_date && !$invoice->invoice_date->isSameDay($newDate);
        if ($invoiceDateMoves && $invoice->etims_submitted_at && \App\Models\CompanyEtimsConfig::isLiveFor((string) $invoice->company_id)) {
            return response()->json([
                'status' => 'failed',
                'message' => "Invoice {$invoice->invoice_number} is already on eTIMS with date "
                    . $invoice->invoice_date->format('d/m/Y') . ', so the order date cannot be changed.',
            ], 400);
        }

        // Each incoming line's VAT is resolved up front so a tax change counts as a change too.
        $items = $request->has('items')
            ? collect($request->input('items'))
                ->map(fn ($item) => $this->withPriceUnit($item))
                ->map(fn ($item) => ['tax_rate' => $this->lineTaxRate($item, Product::withTrashed()->find($item['product_id']))] + $item)
                ->all()
            : null;
        $lineKey = fn ($l) => implode('|', [$l['product_id'] ?? '', $l['variant_id'] ?? '', (float) ($l['quantity'] ?? 0), round((float) ($l['unit_price'] ?? 0), 2), $l['price_label'] ?? '', $l['price_unit'] ?? '', round((float) ($l['tax_rate'] ?? 0), 2)]);
        $linesChanged = $items !== null
            && $order->orderItems()->get()->map(fn ($i) => $lineKey($i->toArray()))->sort()->values()->all()
                !== collect($items)->map($lineKey)->sort()->values()->all();

        // On an order unlocked for a price fix (company setting "order_price_edit_unlocked",
        // {"order_ids": [...]}, set per order on request - NSK/0413 on 02/12/2026): same products,
        // quantities and units, only prices / VAT differ, so nothing shipped changes and the lines are
        // repriced in place (dispatch links, batches and stock stay as they are).
        $unlocked = \App\Models\CompanySetting::getSettingValue($order->company_id, 'order_price_edit_unlocked');
        $priceFixUnlocked = is_array($unlocked) && in_array($order->id, $unlocked['order_ids'] ?? [], true);
        $shipKey = fn ($l) => implode('|', [$l['product_id'] ?? '', $l['variant_id'] ?? '', (float) ($l['quantity'] ?? 0), $l['price_unit'] ?? '']);
        $priceOnly = $priceFixUnlocked && $linesChanged
            && $order->orderItems()->get()->map(fn ($i) => $shipKey($i->toArray()))->sort()->values()->all()
                === collect($items)->map($shipKey)->sort()->values()->all();

        // A dispatched current sale ships what its dispatch lists, so its lines can't change under it,
        // except a price fix on an unlocked order. (A past sale's dispatch is rewritten to match instead.)
        $isPastSale = (bool) $order->is_historical;
        if ($linesChanged && !$isPastSale && !$priceOnly) {
            $dispatch = \App\Models\OrderDispatch::where('order_id', $order->id)
                ->where('status', '!=', 'cancelled')
                ->where('approval_status', '!=', 'rejected')
                ->first();
            if ($dispatch) {
                return response()->json([
                    'status' => 'failed',
                    'message' => "This order is on dispatch {$dispatch->dispatch_number}. Cancel the dispatch first, then change the items.",
                ], 400);
            }
        }

        try {
            Log::info('Order update attempt', [
                'user_id' => $request->user()->id,
                'order_id' => $id,
                'request' => $request->all(),
            ]);
            return DB::transaction(function () use ($request, $order, $toHistorical, $invoice, $invoiceDateMoves, $newDate, $items, $linesChanged, $isPastSale, $priceOnly, $shipKey) {
                if ($toHistorical === true) {
                    // Put back any stock it took while flagged as a current sale, then mark it past.
                    // Booleans bind as integers here, which Postgres rejects for a boolean column.
                    app(\App\Services\OrderStockService::class)->restore($order, "Order {$order->order_number} re-dated as a past sale");
                    DB::update(
                        "UPDATE orders SET is_historical = true, status = 'completed', invoice_approved_at = COALESCE(invoice_approved_at, NOW()), invoice_approved_by = COALESCE(invoice_approved_by, ?) WHERE id = ?",
                        [$request->user()->id, $order->id]
                    );
                    $order->refresh();
                } elseif ($toHistorical === false) {
                    // A current sale goes through the usual sign-off and takes stock once receipted.
                    DB::update(
                        'UPDATE orders SET is_historical = false, invoice_approved_at = NULL, invoice_approved_by = NULL, invoice_approval_comment = NULL WHERE id = ?',
                        [$order->id]
                    );
                    $order->refresh();
                }

                if ($request->has('customer_id')) {
                    $customer = Customer::find($request->input('customer_id'));
                    if (!$this->hasPermission($request, 'can_update_orders', $customer->company_id)) {
                        return response()->json([
                            'status' => 'failed',
                            'message' => 'Unauthorized to assign this customer.',
                        ], 403);
                    }
                }

                if ($request->has('delivery_location_id')) {
                    $deliveryLocation = DeliveryLocation::find($request->input('delivery_location_id'));
                    if ($deliveryLocation && $deliveryLocation->company_id !== $order->company_id && !$this->hasPermission($request, 'can_manage_all_quotes')) {
                        return response()->json([
                            'status' => 'failed',
                            'message' => 'Delivery location does not belong to user’s company.',
                        ], 403);
                    }
                }

                // Handle updating items if provided
                $approvalReset = false;
                $invoiceNeedsSync = $invoice && $request->has('discount')
                    && round((float) $request->input('discount'), 2) !== round((float) $order->discount, 2);
                if ($request->has('items') && $priceOnly) {
                    if ($invoice) {
                        $invoiceNeedsSync = true;
                    } elseif ($order->isInvoiceApproved()) {
                        $order->fill(['invoice_approved_by' => null, 'invoice_approved_at' => null, 'invoice_approval_comment' => null]);
                        $approvalReset = true;
                    }
                    // Each incoming line reprices the existing line it matches (same product, variant,
                    // quantity and unit), so the line keeps its id, batches and dispatch link.
                    $existing = $order->orderItems()->get();
                    foreach ($items as $item) {
                        $index = $existing->search(fn ($i) => $shipKey($i->toArray()) === $shipKey($item));
                        $line = $existing->pull($index);
                        $line->update([
                            'unit_price' => $item['unit_price'],
                            'price_label' => $item['price_label'] ?? null,
                            'total_price' => $item['quantity'] * $item['unit_price'],
                            'tax_rate' => $item['tax_rate'],
                            'tax_amount' => round($item['unit_price'] * $item['quantity'] * $item['tax_rate'] / 100, 2),
                        ]);
                    }
                    $totalAmount = collect($items)->sum(fn ($i) => $i['quantity'] * $i['unit_price']);
                    $discount = $request->input('discount', $order->discount ?? 0);
                    $itemsTax = collect($items)->sum(fn ($i) => $i['unit_price'] * $i['quantity'] * $i['tax_rate'] / 100);
                    $tax = round($totalAmount > 0 ? $itemsTax * max(0, $totalAmount - $discount) / $totalAmount : 0, 2);
                    $finalAmount = $totalAmount - $discount + $tax;
                    if ($finalAmount < 0) {
                        return response()->json(['status' => 'failed', 'message' => 'Final amount cannot be negative.'], 400);
                    }
                    $order->total_amount = $totalAmount;
                    $order->final_amount = $finalAmount;
                    $order->discount = $discount;
                    $order->tax = $tax;
                    $order->save();
                } elseif ($request->has('items')) {
                    $orderStock = app(\App\Services\OrderStockService::class);
                    $wasDeducted = (bool) $order->stock_deducted_at;

                    // Changed lines need a fresh sign-off before they can be invoiced. The edit form
                    // always resends every line, so compare them - a notes-only save keeps the approval.
                    if ($linesChanged && $invoice) {
                        $invoiceNeedsSync = true;
                    }
                    if ($linesChanged && $order->isInvoiceApproved() && !$invoice) {
                        $order->fill([
                            'invoice_approved_by' => null,
                            'invoice_approved_at' => null,
                            'invoice_approval_comment' => null,
                        ]);
                        $approvalReset = true;
                    }

                    $orderStock->restore($order, "Order {$order->order_number} edited");
                    // A past sale (flagged, or dated before go-live - as saved or as now entered) never
                    // touches stock, so there's nothing to check it against ($isPastSale).

                    // Delete old items
                    $order->orderItems()->delete();

                    $totalAmount = 0;
                    $belowMinimumPrice = false;
                    foreach ($items as $index => $item) {
                        // An old line can be for a product since removed from the catalogue.
                        $product = Product::withTrashed()->with('store')->find($item['product_id']);
                        if ($product->company_id !== $order->company_id && !$this->hasPermission($request, 'can_manage_all_quotes')) {
                            return response()->json([
                                'status' => 'failed',
                                'message' => "Item at index {$index}: Product does not belong to order’s company.",
                            ], 403);
                        }
                        $cost = $product->unit_cost;
                        $stockQuantity = $product->stock_quantity;
                        $priceToCheck = $product->price;
                        $variant = null;
                        if (!empty($item['variant_id'])) {
                            $variant = ProductVariant::where('id', $item['variant_id'])
                                ->where('product_id', $item['product_id'])
                                ->where('company_id', $order->company_id)
                                ->first();
                            if (!$variant) {
                                return response()->json([
                                    'status' => 'failed',
                                    'message' => "Item at index {$index}: Variant not found or does not belong to the product/company.",
                                ], 404);
                            }
                            $cost = $variant->cost;
                            $stockQuantity = $variant->stock_quantity;
                            $priceToCheck = $variant->price;
                        }
                        if ($item['unit_price'] < $priceToCheck) {
                            $belowMinimumPrice = true;
                        }
                        $piecesNeeded = PackagingCalculatorService::piecesFor($item['quantity'], $item['price_unit'] ?? null);
                        if ($product->track_inventory && !$isPastSale && $piecesNeeded > $stockQuantity) {
                            return response()->json([
                                'status' => 'failed',
                                'message' => PackagingCalculatorService::packStockMessage($index, $product->name, $item['quantity'], $item['price_unit'] ?? null, $piecesNeeded, (int) $stockQuantity),
                            ], 400);
                        }
                        $totalAmount += $item['quantity'] * $item['unit_price'];
                    }
                    // Update order totals
                    $discount = $request->input('discount', $order->discount ?? 0);

                    $newTotalTax = 0;
                    foreach ($items as $item) {
                        $newTotalTax += $item['unit_price'] * $item['quantity'] * $item['tax_rate'] / 100;
                    }

                    $tax = round($totalAmount > 0 ? $newTotalTax * max(0, $totalAmount - $discount) / $totalAmount : 0, 2);

                    $finalAmount = $totalAmount - $discount + $tax;
                    if ($finalAmount < 0) {
                        return response()->json([
                            'status' => 'failed',
                            'message' => 'Final amount cannot be negative.',
                        ], 400);
                    }
                    $order->total_amount = $totalAmount;
                    $order->final_amount = $finalAmount;
                    $order->discount = $discount;
                    $order->tax = $tax;
                    $order->save();
                    // Create new items and update stock
                    foreach ($items as $item) {
                        $product = Product::withTrashed()->find($item['product_id']);
                        $variant = !empty($item['variant_id']) ? ProductVariant::find($item['variant_id']) : null;

                        $batchAllocations = null;

                        OrderItem::create([
                            'id' => (string) Str::uuid(),
                            'order_id' => $order->id,
                            'product_id' => $item['product_id'],
                            'variant_id' => !empty($item['variant_id']) ? $item['variant_id'] : null,
                            'quantity' => $item['quantity'],
                            'base_quantity' => PackagingCalculatorService::piecesFor($item['quantity'], $item['price_unit'] ?? null),
                            'batch_allocations' => $batchAllocations,
                            'unit_price' => $item['unit_price'],
                            'price_label' => $item['price_label'] ?? null,
                            'price_unit' => $item['price_unit'] ?? null,
                            'total_price' => $item['quantity'] * $item['unit_price'],
                            'tax_rate' => $item['tax_rate'],
                            'tax_amount' => round($item['unit_price'] * $item['quantity'] * $item['tax_rate'] / 100, 2),
                        ]);
                    }

                    if ($wasDeducted) {
                        $orderStock->deduct($order->fresh());
                    }
                }

                if (($request->has('discount') || $request->has('tax')) && !$request->has('items')) {
                    // Tax is never taken from the request - it's recomputed
                    // from the order's items against the new discount.
                    $discount = $request->input('discount', $order->discount ?? 0);
                    $subtotal = (float) $order->total_amount;
                    $itemsTax = (float) $order->orderItems()->sum('tax_amount');
                    $tax = round($subtotal > 0 ? $itemsTax * max(0, $subtotal - $discount) / $subtotal : 0, 2);
                    $finalAmount = $subtotal - $discount + $tax;
                    if ($finalAmount < 0) {
                        return response()->json([
                            'status' => 'failed',
                            'message' => 'Final amount cannot be negative.',
                        ], 400);
                    }
                    $order->final_amount = $finalAmount;
                    $order->discount = $discount;
                    $order->tax = $tax;
                }

                $order->update($request->only([
                    'customer_id',
                    'status',
                    'payment_status',
                    'payment_type',
                    'credit_terms_days',
                    'delivery_location_id',
                    'tracking_number',
                    'amount_paid',
                    'currency',
                    'notes',
                    'order_date',
                    'sales_rep_id',
                ]));

                if ($invoice && ($invoiceNeedsSync || $invoice->customer_id !== $order->customer_id)) {
                    // The invoice is what statements and balances read, so it follows the corrected order.
                    app(\App\Services\InvoiceOrderService::class)->syncWithOrder($order, $invoice);
                }
                if ($invoiceDateMoves) {
                    // The due date keeps its distance from the invoice date (the credit terms).
                    $invoice->refresh();
                    $shift = $invoice->invoice_date->diffInDays($newDate, false);
                    $invoice->update([
                        'invoice_date' => $newDate->toDateString(),
                        'due_date' => $invoice->due_date ? $invoice->due_date->copy()->addDays($shift)->toDateString() : null,
                    ]);
                }

                if ($toHistorical === true && $order->status !== 'cancelled' && $order->status !== 'completed') {
                    // A past sale already happened (the form resends whatever status it loaded).
                    $order->update(['status' => 'completed']);
                } elseif ($toHistorical === false) {
                    $orderStock = app(\App\Services\OrderStockService::class);
                    if ($orderStock->shouldTakeStock($order)) {
                        $orderStock->deduct($order->fresh());
                    }
                    $approvalReset = true;
                }

                // A past sale keeps its dispatch matching the order, and gets an invoice and
                // dispatch on record if it is missing either.
                $invoiceOrders = app(\App\Services\InvoiceOrderService::class);
                if ($invoiceOrders->isPastSale($order->fresh())) {
                    try {
                        // Own savepoint: a failure here must not spoil the order being saved.
                        DB::transaction(function () use ($invoiceOrders, $order, $request) {
                            if ($request->has('items')) {
                                $invoiceOrders->syncPastDispatches($order->fresh());
                            }
                            $invoiceOrders->ensurePastOrderRecords($order->fresh(), $request->user());
                        });
                    } catch (\Throwable $e) {
                        Log::warning('Past order records not updated', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                    }
                }

                if ($approvalReset) {
                    // The earlier alert was cleared at approval; ask the approvers again.
                    app(\App\Services\NotificationService::class)->orderAwaitingInvoiceApproval($order, $request->user()->id);
                }


                Log::info('Order updated', [
                    'user_id' => $request->user()->id,
                    'order_id' => $order->id,
                    'company_id' => $order->company_id,
                ]);
                return response()->json([
                    'status' => 'success',
                    'message' => $approvalReset ? 'Order updated. It needs to be approved again.'
                        : ($invoice && $invoiceNeedsSync ? "Order updated. Invoice {$invoice->invoice_number} was updated to match." : 'Order updated successfully.'),
                    'order' => $order->load(['customer', 'deliveryLocation', 'orderItems.product.store', 'orderItems.variant']),
                ], 200);
            });
        } catch (\Exception $e) {
            Log::error('Failed to update order', ['error' => $e->getMessage()]);
            return response()->json([
                'status' => 'failed',
                'message' => 'Failed to update order: ' . $e->getMessage(),
            ], 500);
        }
    }


    // Orders are never deleted, by anyone (decided 24/11/2026).
    public function destroy(Request $request, $id)
    {
        return response()->json([
            'status' => 'failed',
            'message' => \App\Services\OrderDeletionService::NO_DELETE_MESSAGE,
        ], 403);
    }

    /**
     * GM / Director sign-off that this order may be invoiced. Records who approved,
     * their comment, and the customer contact person the invoice is going to.
     */
    public function approveInvoice(Request $request, $id)
    {
        $user = $request->user();
        if (!Order::canApproveInvoices($user)) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Only the GM, a Director, the Warehouse Manager or an Accountant can approve orders.',
            ], 403);
        }

        $order = Order::where('id', $id)->where('company_id', $user->company_id)->first();
        if (!$order) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Order not found.',
            ], 404);
        }
        if ($block = $order->invoiceApprovalBlock($user)) {
            return response()->json(['status' => 'failed', 'message' => $block], 403);
        }

        if (\App\Models\Invoice::where('order_id', $order->id)->exists()) {
            return response()->json([
                'status' => 'failed',
                'message' => 'This order has already been invoiced.',
            ], 400);
        }
        if (in_array($order->status, ['rejected', 'cancelled'], true)) {
            return response()->json([
                'status' => 'failed',
                'message' => $order->status === 'cancelled'
                    ? 'This order is cancelled. Restore it first.'
                    : 'This order was rejected.',
            ], 400);
        }

        $validator = Validator::make($request->all(), [
            'comment' => 'required|string|max:2000',
            'contact_person' => 'nullable|string|max:255',
            'contact_phone' => 'nullable|string|max:50',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => 'failed',
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $order->update([
            'invoice_approved_by' => $user->id,
            'invoice_approved_at' => now(),
            'invoice_approval_comment' => $request->input('comment'),
            'invoice_contact_person' => $request->input('contact_person'),
            'invoice_contact_phone' => $request->input('contact_phone'),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Order approved.',
            'order' => $order->fresh()->load('invoiceApprover:id,first_name,last_name,email'),
        ]);
    }

    /**
     * An order awaiting approval, for the approver's decision: found in their company, not yet
     * invoiced. Returns the order or an error response.
     */
    private function orderForDecision(Request $request, $id)
    {
        $user = $request->user();
        if (!Order::canApproveInvoices($user)) {
            return response()->json(['status' => 'failed', 'message' => 'Only the GM, a Director, the Warehouse Manager or an Accountant can decide on orders.'], 403);
        }
        $order = Order::where('id', $id)->where('company_id', $user->company_id)->first();
        if (!$order) {
            return response()->json(['status' => 'failed', 'message' => 'Order not found.'], 404);
        }
        if (\App\Models\Invoice::where('order_id', $order->id)->exists()) {
            return response()->json(['status' => 'failed', 'message' => 'This order has already been invoiced, so it can no longer be rejected or cancelled.'], 400);
        }
        return $order;
    }

    // Rejected and cancelled orders give back any stock they took and clear the approval alert.
    private function declineOrder(Order $order, array $fields, string $userId): void
    {
        DB::transaction(function () use ($order, $fields) {
            $order->update($fields);
            app(\App\Services\OrderStockService::class)->restore($order->fresh(), "Order {$order->order_number} {$fields['status']}");
        });
        app(\App\Services\NotificationService::class)->resolve('order_invoice_pending', 'order_id', $order->id);
    }

    /** Reject: the order is deleted after an hour (orders:purge-declined). */
    public function reject(Request $request, $id)
    {
        $order = $this->orderForDecision($request, $id);
        if (!$order instanceof Order) {
            return $order;
        }
        if (in_array($order->status, ['rejected', 'cancelled'], true)) {
            return response()->json(['status' => 'failed', 'message' => "This order is already {$order->status}."], 400);
        }
        $validator = Validator::make($request->all(), ['reason' => 'required|string|max:2000']);
        if ($validator->fails()) {
            return response()->json(['status' => 'failed', 'message' => 'Say why the order is rejected.'], 422);
        }

        $this->declineOrder($order, [
            'status' => 'rejected',
            'rejected_at' => now(),
            'rejected_by' => $request->user()->id,
            'rejection_reason' => $request->input('reason'),
            'invoice_approved_at' => null,
            'invoice_approved_by' => null,
        ], $request->user()->id);

        return response()->json([
            'status' => 'success',
            'message' => "Order {$order->order_number} rejected. It stays on record as rejected.",
            'order' => $order->fresh(),
        ]);
    }

    /** Cancel: can be restored for 24 hours, then deleted (orders:purge-declined). */
    public function cancel(Request $request, $id)
    {
        $order = $this->orderForDecision($request, $id);
        if (!$order instanceof Order) {
            return $order;
        }
        if (in_array($order->status, ['rejected', 'cancelled'], true)) {
            return response()->json(['status' => 'failed', 'message' => "This order is already {$order->status}."], 400);
        }

        $this->declineOrder($order, [
            'status' => 'cancelled',
            'status_before_cancel' => $order->status,
            'cancelled_at' => now(),
            'cancelled_by' => $request->user()->id,
            'cancellation_reason' => $request->input('reason'),
            'invoice_approved_at' => null,
            'invoice_approved_by' => null,
        ], $request->user()->id);

        return response()->json([
            'status' => 'success',
            'message' => "Order {$order->order_number} cancelled. It stays on record and can be restored.",
            'order' => $order->fresh(),
        ]);
    }

    /** Restore a cancelled order: back to awaiting approval, and the approvers are alerted again. */
    public function restore(Request $request, $id)
    {
        $user = $request->user();
        if (!Order::canApproveInvoices($user)) {
            return response()->json(['status' => 'failed', 'message' => 'Only the GM, a Director, the Warehouse Manager or an Accountant can restore orders.'], 403);
        }
        $order = Order::where('id', $id)->where('company_id', $user->company_id)->first();
        if (!$order) {
            return response()->json(['status' => 'failed', 'message' => 'Order not found.'], 404);
        }
        if ($order->status !== 'cancelled') {
            return response()->json(['status' => 'failed', 'message' => 'Only a cancelled order can be restored.'], 400);
        }

        $order->update([
            'status' => $order->status_before_cancel && $order->status_before_cancel !== 'cancelled' ? $order->status_before_cancel : 'pending',
            'status_before_cancel' => null,
            'cancelled_at' => null,
            'cancelled_by' => null,
            'cancellation_reason' => null,
        ]);
        // Takes its stock again if it had already been dispatched or receipted.
        app(\App\Services\OrderStockService::class)->sync($order->fresh());
        app(\App\Services\NotificationService::class)->orderAwaitingInvoiceApproval($order, $user->id);

        return response()->json([
            'status' => 'success',
            'message' => "Order {$order->order_number} restored. It is awaiting approval again.",
            'order' => $order->fresh(),
        ]);
    }

    public function dispatch(Request $request, $id)
    {
        $user = $request->user();
        if (!$this->hasPermission($request, 'can_dispatch_orders', $user->company_id)) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Unauthorized to dispatch orders.',
            ], 403);
        }

        $order = Order::with(['customer', 'deliveryLocation'])->where('id', $id)->first();
        if (!$order) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Order not found.',
            ], 404);
        }

        if (!$this->hasPermission($request, 'can_dispatch_orders', $order->company_id)) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Unauthorized to dispatch orders for this company.',
            ], 403);
        }

        // Check if order already has a logistic record
        if (Logistic::where('order_id', $order->id)->exists()) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Order has already been dispatched.',
            ], 400);
        }

        // Check if delivery location is set
        if (!$order->delivery_location_id) {
            return response()->json([
                'status' => 'failed',
                'message' => 'Order does not have a delivery location set.',
            ], 400);
        }

        // Stock is only taken when the order is receipted, so an order (e.g. one
        // converted from a quote) may have lost its stock since it was raised.
        // Re-check before anything leaves the store.
        // A past (pre-go-live) sale's goods left long ago - there is no stock to check.
        if (!$order->stock_deducted_at && !$order->is_historical) {
            $order->loadMissing('orderItems.product', 'orderItems.variant');
            $error = $this->insufficientStockSummary($order->orderItems->map(fn ($item) => [
                $item->product, $item->variant, (int) ($item->base_quantity ?: $item->quantity),
            ]));
            if ($error) {
                return response()->json(['status' => 'failed', 'message' => $error], 400);
            }
        }

        $validator = Validator::make($request->all(), [
            'delivery_person_id' => 'nullable|uuid|exists:delivery_people,id',
            'logistics_provider' => 'nullable|string|max:255',
            'delivery_method' => 'nullable|string|max:255',
            'vehicle_type' => 'nullable|string|max:255',
            'vehicle_id' => 'nullable|string|max:255',
            'estimated_delivery_time' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'failed',
                'message' => $validator->errors(),
            ], 400);
        }

        try {
            return DB::transaction(function () use ($request, $order) {
                $user = $request->user();

                // Generate tracking number if not already set
                $trackingNumber = $order->tracking_number ?? $this->generateTrackingNumber($order->company_id);

                // Update order with tracking number if needed
                if (!$order->tracking_number) {
                    $order->tracking_number = $trackingNumber;
                    $order->save();
                }

                // Prepare delivery details from customer and delivery location
                $deliveryLocation = $order->deliveryLocation;
                $customer = $order->customer;

                // Create logistics record data
                $logisticData = [
                    'order_id' => $order->id,
                    'company_id' => $order->company_id,
                    'dispatcher_id' => $user->id,
                    'delivery_person_id' => $request->input('delivery_person_id'),
                    'logistics_provider' => $request->input('logistics_provider'),
                    'delivery_method' => $request->input('delivery_method', 'standard'),
                    'vehicle_type' => $request->input('vehicle_type'),
                    'vehicle_id' => $request->input('vehicle_id'),
                    'tracking_number' => $trackingNumber,
                    'delivery_status' => 'dispatched',
                    'recipient_name' => $customer->display_name,
                    'recipient_phone' => $customer->phone,
                    'delivery_address' => $this->formatDeliveryAddress($deliveryLocation),
                    'city' => $deliveryLocation->city,
                    'state' => $deliveryLocation->estate,
                    'country' => $deliveryLocation->country,
                    'dispatch_time' => now(),
                    'estimated_delivery_time' => $request->input('estimated_delivery_time'),
                    'notes' => $request->input('notes'),
                    'update_order_status' => true,
                ];

                // Use LogisticController to create the logistics record
                $logisticController = new LogisticController();
                $logistic = $logisticController->storeForOrderDispatch($order, $logisticData);

                // Create delivery detail record
                $deliveryDetail = DeliveryDetail::create([
                    'id' => (string) Str::uuid(),
                    'customer_id' => $customer->id,
                    'order_id' => $order->id,
                    'delivery_location_id' => $deliveryLocation->id,
                    'delivery_method' => $request->input('delivery_method', 'standard'),
                    'tracking_number' => $trackingNumber,
                    'estimated_delivery_date' => $request->input('estimated_delivery_time'),
                    'delivery_status' => 'dispatched',
                    'company_id' => $order->company_id,
                ]);

                return response()->json([
                    'status' => 'success',
                    'message' => 'Order dispatched successfully.',
                    'order' => $order->fresh(['customer', 'deliveryLocation', 'deliveryDetails']),
                    'logistic' => $logistic,
                    'delivery_detail' => $deliveryDetail,
                ], 200);
            });
        } catch (\Exception $e) {
            Log::error('Failed to dispatch order', ['error' => $e->getMessage()]);
            return response()->json([
                'status' => 'failed',
                'message' => 'Failed to dispatch order: ' . $e->getMessage(),
            ], 500);
        }
    }

    protected function formatDeliveryAddress(DeliveryLocation $location)
    {
        $addressParts = [];

        if (!empty($location->house_number)) {
            $addressParts[] = $location->house_number;
        }

        if (!empty($location->street)) {
            $addressParts[] = $location->street;
        }

        if (!empty($location->estate)) {
            $addressParts[] = $location->estate;
        }

        if (!empty($location->city)) {
            $addressParts[] = $location->city;
        }

        if (!empty($location->country)) {
            $addressParts[] = $location->country;
        }

        if (!empty($location->landmark)) {
            $addressParts[] = "Near " . $location->landmark;
        }

        $address = implode(', ', $addressParts);

        if (!empty($location->location_note)) {
            $address .= ". Note: " . $location->location_note;
        }

        return $address;
    }
}