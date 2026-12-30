<?php

namespace App\Http\Controllers\BranchAdmin;

use App\Http\Controllers\Concerns\HandlesSaleCorrections;
use App\Http\Controllers\Concerns\HandlesSaleDrafts;
use App\Http\Controllers\Controller;
use App\Services\BottleStockService;
use App\Services\ProductVarietyStockService;
use App\Services\SupabaseService;
use Illuminate\Http\Request;

class SalesController extends Controller
{
    use HandlesSaleDrafts;
    use HandlesSaleCorrections;

    private SupabaseService $supabase;
    private BottleStockService $bottles;

    private ProductVarietyStockService $varieties;

    public function __construct()
    {
        $this->supabase = new SupabaseService();
        $this->bottles = new BottleStockService($this->supabase);
        $this->varieties = new ProductVarietyStockService($this->supabase);
    }

    public function index(Request $request)
    {
        $branchId = auth()->user()->branch_id;
        $statusFilter = (string) $request->query('payment_status', 'all');
        if (!in_array($statusFilter, ['all', 'paid', 'pending', 'partially_paid'], true)) {
            $statusFilter = 'all';
        }

        $params = [
            'select' => '*, cashier:users(id,name), customer:customers(id,name,phone), items:sale_items(*, product:products(id,name,brand))',
            'branch_id' => "eq.{$branchId}",
            'order' => 'created_at.desc',
            'limit' => 50,
        ];

        if ($request->cashier_id) {
            $params['cashier_id'] = "eq.{$request->cashier_id}";
        }

        $sales = $this->supabase->query('sales', $params);

        // Default to today so the page doesn't show past-day sales unless filtered.
        $dateFrom = $request->filled('date_from') ? $request->date_from : now()->toDateString();
        $dateTo = $request->filled('date_to') ? $request->date_to : now()->toDateString();
        $request->merge(['date_from' => $dateFrom, 'date_to' => $dateTo]);

        $sales = array_filter($sales, fn($s) => substr($s['created_at'] ?? '', 0, 10) >= $dateFrom);
        $sales = array_filter($sales, fn($s) => substr($s['created_at'] ?? '', 0, 10) <= $dateTo);

        $sales = array_values($sales);
        $totalSales = array_sum(array_map(fn($s) => $s['total'] ?? 0, $sales));

        // Get cashiers for this branch
        $cashiers = $this->supabase->query('users', [
            'branch_id' => "eq.{$branchId}",
            'role' => 'eq.cashier',
            'status' => 'eq.approved',
            'select' => 'id,name',
        ]);

        // Cast for views and add the invoice figures (paid / balance / status).
        $invoicePayments = new \App\Services\Invoices\InvoicePaymentService($this->supabase);
        $sales = collect($sales)->map(function ($s) use ($invoicePayments) {
            if (isset($s['cashier']) && is_array($s['cashier'])) $s['cashier'] = (object) $s['cashier'];
            if (isset($s['customer']) && is_array($s['customer'])) $s['customer'] = (object) $s['customer'];
            if (isset($s['items'])) {
                $s['items'] = collect($s['items'])->map(function ($item) {
                    if (isset($item['product']) && is_array($item['product'])) $item['product'] = (object) $item['product'];
                    return (object) $item;
                });
            }
            $s['can_correct'] = $this->saleCanBeCorrected($s);
            $obj = (object) $s;
            $finance = $invoicePayments->financialState($s);
            $obj->amount_paid = $finance['amount_paid'];
            $obj->balance = $finance['balance'];
            $obj->payment_status_normalised = $finance['payment_status'];
            return $obj;
        });

        if ($statusFilter !== 'all') {
            $sales = $sales->filter(fn ($s) => ($s->payment_status_normalised ?? '') === $statusFilter)->values();
        }

        // Unfinished sales parked from the New Sale form, branch-wide.
        $drafts = collect($this->supabase->query('sale_drafts', [
            'select' => 'id,customer_label,total,item_count,created_by,created_at,updated_at',
            'branch_id' => "eq.{$branchId}",
            'order' => 'updated_at.desc',
            'limit' => 20,
        ]));

        return view('branch-admin.sales.index', [
            'sales' => $sales,
            'totalSales' => $totalSales,
            'cashiers' => collect($cashiers),
            'drafts' => $drafts,
            'statusFilter' => $statusFilter,
        ]);
    }

    public function show($saleId)
    {
        $sale = $this->supabase->find('sales', $saleId, '*, cashier:users(id,name), customer:customers(*), items:sale_items(*, product:products(id,name,brand)), branch:branches(id,name,address)');
        if (!$sale) abort(404);

        if (isset($sale['cashier']) && is_array($sale['cashier'])) $sale['cashier'] = (object) $sale['cashier'];
        if (isset($sale['customer']) && is_array($sale['customer'])) $sale['customer'] = (object) $sale['customer'];
        if (isset($sale['branch']) && is_array($sale['branch'])) $sale['branch'] = (object) $sale['branch'];
        if (isset($sale['items'])) {
            $sale['items'] = collect($sale['items'])->map(function ($item) {
                if (isset($item['product']) && is_array($item['product'])) $item['product'] = (object) $item['product'];
                return (object) $item;
            });
        }

        return view('branch-admin.sales.show', ['sale' => (object) $sale]);
    }

    public function create(Request $request)
    {
        $branchId = auth()->user()->branch_id;

        $rawStock = $this->supabase->query('branch_stock', [
            'select' => '*, product:products(id,name,brand,category,images:product_images(image_url))',
            'branch_id' => "eq.{$branchId}",
            'quantity' => 'gt.0',
            'order' => 'created_at.desc',
        ]);

        $products = collect($rawStock)->map(function ($item) {
            return (object) [
                'id' => $item['id'],
                'branch_id' => $item['branch_id'],
                'product_id' => $item['product_id'],
                'quantity' => $item['quantity'],
                'selling_price' => $item['selling_price'],
                'category' => $item['category'] ?? ($item['product']['category'] ?? ''),
                'product' => (object) array_merge($item['product'] ?? [], [
                    'images' => collect($item['product']['images'] ?? []),
                ]),
            ];
        });

        $bottleStock = $this->bottles->stockMap($branchId);
        $bottleVariants = $this->bottles->variantStock($branchId);

        // Per-product bottling breakdown for oil fragrance products, so the
        // sale form can ask WHICH volume/variety is being sold.
        $productVarieties = $this->varieties->bucketsForProducts(
            $branchId,
            $products->pluck('product_id')->all()
        );

        $draft = $this->resumeSaleDraft($request, (int) $branchId, 'branch-admin.sales.index');
        if ($draft instanceof \Illuminate\Http\RedirectResponse) {
            return $draft;
        }

        return view('branch-admin.sales.create', [
            'products' => $products,
            'bottleStock' => $bottleStock,
            'bottleVariants' => $bottleVariants,
            'productVarieties' => $productVarieties,
            'draft' => $draft,
        ]);
    }

    protected function saleCreateRouteName(): string
    {
        return 'branch-admin.sales.create';
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'customer_id' => 'nullable|integer',
            'customer_name' => 'nullable|string|max:255',
            'customer_phone' => 'nullable|string|max:20',
            'payment_mode' => 'required_without:create_bill|nullable|in:single,multi',
            'payments' => 'required_without:create_bill|nullable|array|min:1',
            'create_bill' => 'nullable|boolean',
            'partial_payment' => 'nullable|boolean',
            'initial_payment' => 'nullable|numeric|min:0',
            'payments.*.method' => 'required|' . \App\Services\SalePaymentService::methodRule(),
            'payments.*.amount' => 'required_if:payment_mode,multi|nullable|numeric|min:0',
            'items' => 'required_without:empty_bottles|array|min:1',
            'items.*.product_id' => 'required',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.custom_price' => 'nullable|numeric|min:0',
            'empty_bottles' => 'nullable|array',
            'empty_bottles.*.volume' => 'nullable|integer|in:6,12,30,50,100',
            'empty_bottles.*.quantity' => 'nullable|integer|min:1',
            'empty_bottles.*.price' => 'nullable|numeric|min:0',
            'empty_bottles.*.variant' => 'nullable|string|max:32',
            'items.*.volume' => 'nullable|integer',
            'items.*.variant' => 'nullable|string|max:32',
            'sale_type' => 'required|in:retail,wholesale',
            'draft_id' => 'nullable|integer',
            'sale_date' => 'nullable|date_format:Y-m-d',
            'delay_reason' => 'nullable|string|max:500',
        ]);

        $backdate = \App\Support\BackdatedSale::resolve($validated);
        if (! $backdate['ok']) {
            return back()->withErrors(['delay_reason' => $backdate['error']])->withInput();
        }

        // Normalize product rows and never sell empty bottles on retail sales
        $validated['items'] = array_values(array_filter($validated['items'] ?? [], fn ($i) => !empty($i['product_id'] ?? null)));
        if (($validated['sale_type'] ?? 'retail') === 'retail') {
            $validated['empty_bottles'] = [];
        }

        $branchId = auth()->user()->branch_id;
$supabaseUserId = auth()->user()->supabase_id ?? auth()->id();
            $priceOverridden = false;

            try {
            // 1. Determine customer. A new customer typed on the form is saved
            // through CustomerService, which treats the phone number as the
            // identity: a known number reuses its record, whatever name was
            // typed, so a sale can never create a duplicate.
            $customerId = null;
            if (!empty($validated['customer_id'])) {
                $customerId = $validated['customer_id'];
            } elseif (!empty($validated['customer_name']) || !empty($validated['customer_phone'])) {
                $customer = (new \App\Services\CustomerService($this->supabase))->createOrRetrieve(
                    $validated['customer_name'] ?? null,
                    $validated['customer_phone'] ?? null
                );
                $customerId = $customer['customer']['id'] ?? null;
            }

            $saleNumber = 'SALE-' . date('YmdHis') . '-' . strtoupper(substr(uniqid(), -4));

            // 2. Fetch ALL stock in ONE query
            $allStock = collect($this->supabase->query('branch_stock', [
                'branch_id' => "eq.{$branchId}",
                'select' => 'id,product_id,quantity,selling_price,buying_cost',
            ]));

            $stockMap = [];
            foreach ($allStock as $s) {
                $stockMap[$s['product_id']] = $s;
            }

            // Product categories for the sold items (needed to detect oil
            // fragrance products) and their per-product variety availability.
            $itemProductIds = array_values(array_unique(array_filter(array_map(fn ($i) => (int) ($i['product_id'] ?? 0), $validated['items']))));
            $categoryMap = [];
            if ($itemProductIds) {
                foreach ($this->supabase->query('products', [
                    'select' => 'id,category',
                    'id' => 'in.(' . implode(',', $itemProductIds) . ')',
                ]) as $p) {
                    $categoryMap[(int) $p['id']] = $p['category'] ?? '';
                }
            }
            $varietyStock = $this->varieties->stockForProducts($branchId, $itemProductIds, fresh: true);

            // 3. Validate stock and calculate totals
            $subtotal = 0;
            $saleItems = [];
            $stockUpdates = [];
            $stockMovements = [];

            foreach ($validated['items'] as $item) {
                $stock = $stockMap[$item['product_id']] ?? null;

                if (!$stock || ($stock['quantity'] ?? 0) < $item['quantity']) {
                    return back()->withErrors([
                        "items.{$item['product_id']}" => "Insufficient stock. Available: " . ($stock['quantity'] ?? 0),
                    ])->withInput();
                }

                // Oil fragrance products with variety records must state WHICH
                // bottling is sold, and enough of that exact bucket must exist.
                $pickVolume = 0;
                $pickVariant = '';
                if (!empty($varietyStock[(int) $item['product_id']])) {
                    $pickVolume = (int) ($item['volume'] ?? 0);
                    $pickVariant = trim((string) ($item['variant'] ?? ''));
                    if ($pickVolume <= 0 || $pickVariant === '') {
                        return back()->withErrors([
                            "items.{$item['product_id']}" => 'Select the bottle volume and variety for this product.',
                        ])->withInput();
                    }
                    $bucket = (int) ($varietyStock[(int) $item['product_id']][$pickVolume][$pickVariant] ?? 0);
                    if ($bucket < (int) $item['quantity']) {
                        return back()->withErrors([
                            "items.{$item['product_id']}" => 'Insufficient stock for this product — '
                                . $this->varieties->pickLabel($pickVolume, $pickVariant) . ". Available: {$bucket}.",
                        ])->withInput();
                    }
                }

                // Price customization: honor custom price on both retail and wholesale.
                // A picked variety carries its own selling price (50ml != 30ml);
                // the product's branch price is only the fallback.
                $varietyUnitPrice = $pickVolume > 0 && $pickVariant !== ''
                    ? $this->varieties->priceFor($branchId, (int) $item['product_id'], $pickVolume, $pickVariant)
                    : 0.0;
                $unitPrice = !empty($item['custom_price'])
                    ? $item['custom_price']
                    : ($varietyUnitPrice > 0 ? $varietyUnitPrice : ($stock['selling_price'] ?? 0));
                if (!empty($item['custom_price'])) {
                    $priceOverridden = true;
                }
                $lineTotal = $unitPrice * $item['quantity'];
                $subtotal += $lineTotal;
                $newQty = ($stock['quantity'] ?? 0) - $item['quantity'];
                $unitCost = ($pickVolume > 0 && $pickVariant !== '')
                    ? $this->varieties->costFor($branchId, (int) $item['product_id'], $pickVolume, $pickVariant)
                    : 0.0;
                if ($unitCost <= 0) {
                    $unitCost = (float) ($stock['buying_cost'] ?? 0);
                }

                $saleItems[] = [
                    'sale_id' => null,
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $unitPrice,
                    'unit_cost' => $unitCost,
                    'total' => $lineTotal,
                    'volume' => $pickVolume > 0 ? $pickVolume : null,
                    'variant' => $pickVolume > 0 ? $pickVariant : null,
                    'created_at' => now()->toIso8601String(),
                    'updated_at' => now()->toIso8601String(),
                ];

                $stockUpdates[] = [
                    'id' => $stock['id'],
                    'newQty' => $newQty,
                    'soldQty' => (int) $item['quantity'],
                    'productId' => (int) $item['product_id'],
                    'varietyVolume' => $pickVolume,
                    'varietyVariant' => $pickVariant,
                ];

                $stockMovements[] = [
                    'branch_id' => $branchId,
                    'product_id' => $item['product_id'],
                    'type' => 'sale',
                    'quantity' => -$item['quantity'],
                    'unit_price' => $stock['selling_price'],
                    'reference_type' => 'sale',
                    'reference_id' => null,
                    'performed_by' => $supabaseUserId,
                    'notes' => "Sale {$saleNumber} (Branch Admin)",
                    'created_at' => now()->toIso8601String(),
                    'updated_at' => now()->toIso8601String(),
                ];
            }

            // 4. Empty bottle lines (empty bottles sold directly)
            $rawBottles = $validated['empty_bottles'] ?? [];
            $bottleItems = array_values(array_filter($rawBottles, fn($b) => !empty($b['volume'] ?? null)));

            foreach ($bottleItems as $btl) {
                if (empty($btl['quantity']) || !isset($btl['price']) || $btl['price'] === '' || $btl['price'] === null) {
                    return back()->withErrors(['empty_bottles' => 'Each empty bottle line requires a quantity and price.'])->withInput();
                }
            }

            $bottleTotal = 0;
            $bottleDeductions = [];

            if (!empty($bottleItems)) {
                $bottleStockRows = $this->supabase->queryFresh('bottle_stock', [
                    'branch_id' => "eq.{$branchId}",
                ]);
                $bottleAvailable = [];
                foreach ($bottleStockRows as $bs) {
                    $bv = $this->bottles->parseVolume((string) ($bs['volume'] ?? ''));
                    if ($bv !== null) {
                        $vk = (string) ($bs['variant'] ?? \App\Services\BottleStockService::VARIANT_PLAIN);
                        $bottleAvailable[$bv][$vk] = (int) ($bs['quantity'] ?? 0);
                    }
                }

                foreach ($bottleItems as $btl) {
                    $volume = (int) $btl['volume'];
                    $bQty = (int) $btl['quantity'];
                    $bPrice = (float) $btl['price'];

                    $variant = \App\Services\BottleStockService::VARIANT_PLAIN;
                    if ($this->bottles->volumeHasDetails($volume)) {
                        $variant = trim((string) ($btl['variant'] ?? ''));
                        if (!in_array($variant, $this->bottles->variantBuckets($volume, true), true)) {
                            return back()->withErrors([
                                'empty_bottles' => "Select the box/logo/color details (variant) for {$volume}ml empty bottles.",
                            ])->withInput();
                        }
                    }

                    $available = (int) ($bottleAvailable[$volume][$variant] ?? 0);

                    if ($available < $bQty) {
                        $variantText = $this->bottles->volumeHasDetails($volume)
                            ? ' (' . $this->bottles->variantLabel($variant, $volume) . ')'
                            : '';
                        return back()->withErrors([
                            'empty_bottles' => "Insufficient bottle stock for {$volume}ml{$variantText}. Available: {$available}.",
                        ])->withInput();
                    }

                    $bottleProduct = $this->bottles->findOrCreateEmptyBottleProduct($volume);

                    if (!$bottleProduct || empty($bottleProduct['id'])) {
                        return back()->withErrors(['empty_bottles' => 'Could not register the empty bottle product for the receipt.'])->withInput();
                    }

                    $lineTotal = $bPrice * $bQty;
                    $bottleTotal += $lineTotal;

                    $saleItems[] = [
                        'sale_id' => null,
                        'product_id' => $bottleProduct['id'],
                        'quantity' => $bQty,
                        'unit_price' => $bPrice,
                        'unit_cost' => 0,
                        'total' => $lineTotal,
                        'created_at' => now()->toIso8601String(),
                        'updated_at' => now()->toIso8601String(),
                    ];

                    $bottleDeductions[] = [
                        'volume' => $volume,
                        'quantity' => $bQty,
                        'reason' => "Sold as empty bottle - Sale {$saleNumber}",
                        'variant' => $variant,
                    ];

                    $bottleAvailable[$volume][$variant] -= $bQty;
                }

                $subtotal += $bottleTotal;
            }

            if (empty($saleItems)) {
                return back()->withErrors(['items' => 'Add at least one product or empty bottle to the sale.'])->withInput();
            }

            // Payment — or a Loyal Customer credit bill — through the one
            // shared resolver. CREATE BILL re-checks Loyal Customer status on
            // the server, never trusting the button.
            $checkout = (new \App\Services\Invoices\InvoicePaymentService($this->supabase))->resolveCheckout(
                (bool) ($validated['create_bill'] ?? false),
                $customerId,
                $validated['payment_mode'] ?? null,
                $validated['payments'] ?? [],
                (float) $subtotal,
                (bool) ($validated['partial_payment'] ?? false),
                $validated['initial_payment'] ?? null
            );
            if (!$checkout['ok']) {
                $field = ($validated['create_bill'] ?? false) ? 'create_bill' : (($validated['partial_payment'] ?? false) ? 'initial_payment' : 'payments');
                return back()->withErrors([$field => $checkout['error']])->withInput();
            }
            $paymentSummary = $checkout['payment_summary'];
            $primaryMethod = $checkout['payment_method'];

            // 5. Create sale
            $saleData = [
                'sale_number' => $saleNumber,
                'branch_id' => $branchId,
                'cashier_id' => $supabaseUserId,
                'customer_id' => $customerId,
                'subtotal' => $subtotal,
                'total' => $subtotal,
                'supplier' => null,
                'payment_method' => $primaryMethod,
                'payment_summary' => $paymentSummary,
                'payment_status' => $checkout['payment_status'],
                'created_at' => $backdate['created_at'],
                'updated_at' => now()->toIso8601String(),
            ];
            if ($backdate['delay_reason'] !== null && $this->supabase->tableHasColumn('sales', 'delay_reason')) {
                $saleData['delay_reason'] = $backdate['delay_reason'];
            }
            if ($this->supabase->tableHasColumn('sales', 'amount_paid')) {
                $saleData['amount_paid'] = $checkout['amount_paid'];
                $saleData['balance'] = $checkout['balance'];
            }
            if ($this->supabase->tableHasColumn('sales', 'sale_type')) {
                $saleData['sale_type'] = $validated['sale_type'] ?? 'retail';
            }
            $sale = $this->supabase->insert('sales', $saleData);

            if (!$sale) {
                return back()->withErrors(['error' => 'Failed to create sale.'])->withInput();
            }

            // 5. Batch insert sale items
            foreach ($saleItems as &$si) {
                $si['sale_id'] = $sale['id'];
            }
            unset($si);
            $itemsResult = $this->supabase->insertMany('sale_items', $saleItems);
            if ($itemsResult === null) {
                $this->supabase->delete('sales', ['id' => $sale['id']]);
                return back()->withErrors(['error' => 'Sale items could not be saved. Please try again.'])->withInput();
            }

            // Each payment received is its own traceable payment row.
            $invoicePayments = new \App\Services\Invoices\InvoicePaymentService($this->supabase);
            if (!empty($checkout['lines']) && $invoicePayments->hasPaymentsTable()) {
                $paymentRecord = $invoicePayments->recordPayment($sale, $supabaseUserId, $checkout['lines'], [
                    'idempotency_key' => 'checkout-' . $sale['id'],
                    'source' => 'checkout',
                ]);
                if (!$paymentRecord['ok']) {
                    // Payment rows block the sale delete, so they go first.
                    $this->supabase->delete('invoice_payments', ['sale_id' => $sale['id']]);
                    $this->supabase->delete('sale_items', ['sale_id' => $sale['id']]);
                    $this->supabase->delete('sales', ['id' => $sale['id']]);
                    return back()->withErrors(['payments' => 'The payment could not be recorded: ' . $paymentRecord['message']])->withInput();
                }
            }
            if ($checkout['is_credit']) {
                $invoicePayments->auditCreditBill($sale, $supabaseUserId);
            }

            // 6. Update stock quantities and deduct the exact per-product
            // variety buckets sold (oil fragrance products).
            foreach ($stockUpdates as $su) {
                $this->supabase->update('branch_stock', [
                    'quantity' => $su['newQty'],
                    'updated_at' => now()->toIso8601String(),
                ], ['id' => $su['id']]);

                if (($su['varietyVolume'] ?? 0) > 0 && ($su['varietyVariant'] ?? '') !== '') {
                    $this->varieties->adjust(
                        $branchId,
                        (int) $su['productId'],
                        (int) $su['varietyVolume'],
                        (string) $su['varietyVariant'],
                        -(int) ($su['soldQty'] ?? 0)
                    );
                }
            }

            // 7. Batch insert stock movements
            foreach ($stockMovements as &$sm) {
                $sm['reference_id'] = $sale['id'];
            }
            unset($sm);
            $movementsResult = $this->supabase->insertMany('stock_movements', $stockMovements);
            if ($movementsResult === null) {
                \Illuminate\Support\Facades\Log::warning("Stock movements not saved for sale {$saleNumber} (sale id {$sale['id']}).");
            }

            // 7b. Auto-outstock empty bottles sold directly
            foreach ($bottleDeductions as $bd) {
                $this->bottles->deduct($branchId, $bd['volume'], $bd['quantity'], $bd['reason'], $supabaseUserId, $bd['variant'] ?? '');
            }

            // 8. Audit log
            $this->supabase->insert('audit_logs', [
                'user_id' => $supabaseUserId,
                'action' => 'sale_created_by_admin',
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ]);

            if ($priceOverridden) {
                (new \App\Services\AuditService())->recordCriticalAction(
                    'price_customization',
                    'custom_price_sale',
                    'Price Customized',
                    "A custom sale price was used in sale {$saleNumber} (Branch Admin).",
                    ['sale_id' => $sale['id'], 'sale_number' => $saleNumber],
                    'sale',
                    (string) $sale['id'],
                    [],
                    ['custom_price_applied' => true]
                );
            }

            // A completed draft becomes the sale just written, so it must not
            // stay in the draft list.
            $this->completeSaleDraft($request, (int) $branchId);

            return redirect()->route('branch-admin.sales.show', $sale['id'])
                ->with('success', "Sale {$saleNumber} completed successfully!");

        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->withErrors(['error' => 'Sale failed: ' . $e->getMessage()])->withInput();
        }
    }

    protected function saleCorrectionScope(): array
    {
        return [
            'branch_id' => auth()->user()->branch_id,
            'read_only' => false,
        ];
    }

    protected function saleCorrectionRoutes(): array
    {
        return [
            'index' => 'branch-admin.sales.index',
            'edit' => 'branch-admin.sales.edit',
            'update' => 'branch-admin.sales.update',
            'destroy' => 'branch-admin.sales.destroy',
            'layout' => 'layouts.app',
        ];
    }
}
