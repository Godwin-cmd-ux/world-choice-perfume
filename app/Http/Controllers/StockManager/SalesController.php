<?php

namespace App\Http\Controllers\StockManager;

use App\Http\Controllers\Concerns\HandlesSaleCorrections;
use App\Http\Controllers\Concerns\HandlesSaleDrafts;
use App\Http\Controllers\Controller;
use App\Services\BottleStockService;
use App\Services\ProductVarietyStockService;
use App\Services\StockManagerScope;
use App\Services\SupabaseService;
use Illuminate\Http\Request;

class SalesController extends Controller
{
    use HandlesSaleDrafts;
    use HandlesSaleCorrections;

    private SupabaseService $supabase;
    private BottleStockService $bottles;
    private StockManagerScope $scope;

    private ProductVarietyStockService $varieties;

    public function __construct()
    {
        $this->supabase = new SupabaseService();
        $this->bottles = new BottleStockService($this->supabase);
        $this->varieties = new ProductVarietyStockService($this->supabase);
        $this->scope = new StockManagerScope($this->supabase);
    }

    public function index(Request $request)
    {
        $branchId = $this->scope->activeBranchId();
        $statusFilter = (string) $request->query('payment_status', 'all');
        if (!in_array($statusFilter, ['all', 'paid', 'pending', 'partially_paid'], true)) {
            $statusFilter = 'all';
        }

        $params = $this->scope->branchParams([
            'select' => '*, items:sale_items(*, product:products(id,name,brand)), customer:customers(id,name,phone)',
            'order' => 'created_at.desc',
            'limit' => 50,
        ]);

        // A stock manager's sales page is their own record: the sales they
        // committed themselves, not the whole branch's takings. A Super Admin
        // browsing here is overseeing rather than selling, so their view keeps
        // the branch-wide listing and the optional cashier filter.
        $ownId = $this->ownCashierId();
        if ($ownId !== null) {
            $params['cashier_id'] = "eq.{$ownId}";
        } elseif ($request->cashier_id) {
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

        $invoicePayments = new \App\Services\Invoices\InvoicePaymentService($this->supabase);
        $sales = collect($sales)->map(function ($s) use ($invoicePayments) {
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

        // Unfinished sales parked from the New Sale form: this manager's own
        // drafts, or the branch's when a Super Admin is overseeing.
        $draftParams = [
            'select' => 'id,customer_label,total,item_count,created_by,created_at,updated_at',
            'branch_id' => "eq.{$branchId}",
            'order' => 'updated_at.desc',
            'limit' => 20,
        ];
        if ($ownId !== null) {
            $draftParams['created_by'] = "eq.{$ownId}";
        }
        $drafts = collect($this->supabase->query('sale_drafts', $draftParams));

        return view('stock-manager.sales.index', [
            'sales' => $sales,
            'totalSales' => $totalSales,
            'drafts' => $drafts,
            'activeBranchName' => $this->scope->activeBranchName(),
            'inCrossBranch' => $this->scope->inCrossBranchMode(),
            'statusFilter' => $statusFilter,
        ]);
    }

    /**
     * The id this user's own sales carry, or null when the page should not be
     * narrowed to one person.
     *
     * Matches how the sale is stamped on the way in (supabase_id, falling back
     * to the local id), so nothing this manager sold can fall outside the list.
     */
    private function ownCashierId(): int|string|null
    {
        if ((auth()->user()->role ?? null) !== 'stock_manager') {
            return null;
        }

        return auth()->user()->supabase_id ?? auth()->id();
    }

    public function create(Request $request)
    {
        $branchId = $this->scope->activeBranchId();

        $rawStock = $this->supabase->query('branch_stock', $this->scope->branchParams([
            'select' => '*, product:products(id,name,brand,category,images:product_images(image_url))',
            'quantity' => 'gt.0',
            'order' => 'created_at.desc',
        ]));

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

        // Drafts belong to the branch the completed sale will be written to.
        $draft = $this->resumeSaleDraft($request, (int) auth()->user()->branch_id, 'stock-manager.sales.index');
        if ($draft instanceof \Illuminate\Http\RedirectResponse) {
            return $draft;
        }

        return view('stock-manager.sales.create', [
            'products' => $products,
            'bottleStock' => $bottleStock,
            'bottleVariants' => $bottleVariants,
            'productVarieties' => $productVarieties,
            'draft' => $draft,
        ]);
    }

    protected function saleCreateRouteName(): string
    {
        return 'stock-manager.sales.create';
    }

    /**
     * Drafts shown while monitoring another branch belong to that branch, so
     * deleting one must use the same active branch as the list.
     */
    protected function saleDraftBranchId(): int
    {
        return $this->scope->activeBranchId();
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
            'items.*.discount_price' => 'nullable|numeric|min:0',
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

            // 2. Fetch ALL stock for this branch in ONE query. The product's
            // category is essential here: it is what tells the loop below that
            // an oil fragrance line must be priced and deducted from its chosen
            // variety bucket, not from the product-level price.
            $allStock = collect($this->supabase->query('branch_stock', [
                'branch_id' => "eq.{$branchId}",
                'select' => 'id,product_id,quantity,selling_price,buying_cost,product:products(id,name,category)',
            ]));

            $stockMap = [];
            foreach ($allStock as $s) {
                $stockMap[$s['product_id']] = $s;
            }

            // 3. Validate stock and calculate totals
            $subtotal = 0;
            $saleItems = [];
            $stockUpdates = [];
            $stockMovements = [];
            $discountDetails = [];

            // Per-product variety availability, validated against the picks
            // made in the cart for oil fragrance products.
            $varietyStock = $this->varieties->stockForProducts(
                $branchId,
                array_map(fn ($i) => (int) ($i['product_id'] ?? 0), $validated['items']),
                fresh: true
            );

            foreach ($validated['items'] as $item) {
                $stock = $stockMap[$item['product_id'] ] ?? null;

                if (!$stock || ($stock['quantity'] ?? 0) < $item['quantity']) {
                    return back()->withErrors([
                        "items.{$item['product_id']}" => "Insufficient stock. Available: " . ($stock['quantity'] ?? 0),
                    ])->withInput();
                }

                // Oil fragrance products with variety records must state WHICH
                // bottling is sold, and enough of that exact bucket must exist.
                $isOil = ($stock['product']['category'] ?? '') === 'Oil Fragrance';
                $pickVolume = 0;
                $pickVariant = '';
                if (!empty($varietyStock[(int) $item['product_id']])) {
                    $pickVolume = (int) ($item['volume'] ?? 0);
                    $pickVariant = trim((string) ($item['variant'] ?? ''));
                    if ($pickVolume <= 0 || $pickVariant === '') {
                        return back()->withErrors([
                            "items.{$item['product_id']}" => 'Select the bottle volume and variety for ' . ($stock['product']['name'] ?? 'product') . '.',
                        ])->withInput();
                    }
                    $bucket = (int) ($varietyStock[(int) $item['product_id']][$pickVolume][$pickVariant] ?? 0);
                    if ($bucket < (int) $item['quantity']) {
                        return back()->withErrors([
                            "items.{$item['product_id']}" => 'Insufficient stock for ' . ($stock['product']['name'] ?? 'product') . ' — '
                                . $this->varieties->pickLabel($pickVolume, $pickVariant) . ". Available: {$bucket}.",
                        ])->withInput();
                    }
                }

                // Price logic:
                // Wholesale: use custom_price if provided, else selling_price
                // Retail: use discount_price if provided (manual discount), else selling_price
                // A picked variety carries its own selling price (50ml ≠ 30ml);
                // the product's branch price is only the fallback.
                $varietyUnitPrice = $pickVolume > 0 && $pickVariant !== ''
                    ? $this->varieties->priceFor($branchId, (int) $item['product_id'], $pickVolume, $pickVariant)
                    : 0.0;
                if ($validated['sale_type'] === 'wholesale' && !empty($item['custom_price'])) {
                    $unitPrice = $item['custom_price'];
                } elseif ($validated['sale_type'] === 'retail' && !empty($item['discount_price'])) {
                    $unitPrice = $item['discount_price'];
                } else {
                    $unitPrice = $varietyUnitPrice > 0 ? $varietyUnitPrice : ($stock['selling_price'] ?? 0);
                }

                $lineTotal = $unitPrice * $item['quantity'];
                $subtotal += $lineTotal;
                $newQty = ($stock['quantity'] ?? 0) - $item['quantity'];

                if ($validated['sale_type'] === 'retail' && !empty($item['discount_price'])) {
                    $discountDetails[] = [
                        'product_id' => $item['product_id'],
                        'product_name' => $stock['product']['name'] ?? ('Product #' . $item['product_id']),
                        'quantity' => (int) $item['quantity'],
                        'original_price' => (float) ($stock['selling_price'] ?? 0),
                        'discount_price' => (float) $item['discount_price'],
                    ];
                }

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
                    'notes' => "Sale {$saleNumber}" . ($validated['sale_type'] === 'retail' && !empty($item['discount_price']) ? ' (Discounted)' : ''),
                    'created_at' => now()->toIso8601String(),
                    'updated_at' => now()->toIso8601String(),
                ];
            }

            // 4. Empty bottle lines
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

            // 6. Create sale
            $saleData = [
                'sale_number' => $saleNumber,
                'branch_id' => $branchId,
                'cashier_id' => $supabaseUserId,
                'customer_id' => $customerId,
                'subtotal' => $subtotal,
                'total' => $subtotal,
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

            // 7. Batch insert sale items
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

            // 8. Update stock quantities and deduct the exact per-product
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

            // 9. Batch insert stock movements
            foreach ($stockMovements as &$sm) {
                $sm['reference_id'] = $sale['id'];
            }
            unset($sm);
            $movementsResult = $this->supabase->insertMany('stock_movements', $stockMovements);
            if ($movementsResult === null) {
                \Illuminate\Support\Facades\Log::warning("Stock movements not saved for sale {$saleNumber} (sale id {$sale['id']}).");
            }

            // 10. Auto-outstock empty bottles
            foreach ($bottleDeductions as $bd) {
                $this->bottles->deduct($branchId, $bd['volume'], $bd['quantity'], $bd['reason'], $supabaseUserId, $bd['variant'] ?? '');
            }

            // 11. Audit log
            $this->supabase->insert('audit_logs', [
                'user_id' => $supabaseUserId,
                'action' => 'sale_created_by_stock_manager',
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ]);

            // 12. Notification for super admin (discount was used)
            if (!empty($discountDetails)) {
                $originalTotal = array_sum(array_map(fn($d) => $d['original_price'] * $d['quantity'], $discountDetails));
                $discountTotal = array_sum(array_map(fn($d) => $d['discount_price'] * $d['quantity'], $discountDetails));

                $lines = array_map(function ($d) {
                    $name = $d['product_name'] ?? ('Product #' . $d['product_id']);
                    $qty = $d['quantity'] > 1 ? " x{$d['quantity']}" : '';
                    return "{$name}{$qty}: " . number_format($d['original_price']) . ' -> ' . number_format($d['discount_price']);
                }, $discountDetails);

                (new \App\Services\AuditService())->recordCriticalAction(
                    'discount_used',
                    'discount_applied_sale',
                    'Discount Applied',
                    "Discount applied in sale {$saleNumber} (Stock Manager). " . implode('; ', $lines) . '. Total: ' . number_format($originalTotal) . ' -> ' . number_format($discountTotal) . '.',
                    [
                        'sale_id' => $sale['id'],
                        'sale_number' => $saleNumber,
                        'items' => $discountDetails,
                        'original_total' => $originalTotal,
                        'discounted_total' => $discountTotal,
                    ],
                    'sale',
                    (string) $sale['id'],
                    ['subtotal' => $subtotal, 'original_total' => $originalTotal, 'discounted_total' => $discountTotal],
                    ['discount_applied' => true]
                );
            }

            // A completed draft becomes the sale just written, so it must not
            // stay in the draft list.
            $this->completeSaleDraft($request, (int) $branchId);

            return redirect()->route('stock-manager.sales.show', $sale['id'])
                ->with('success', "Sale {$saleNumber} completed successfully!");

        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->withErrors(['error' => 'Sale failed: ' . $e->getMessage()])->withInput();
        }
    }

    public function show($saleId)
    {
        $branchId = $this->scope->activeBranchId();
        $sale = $this->supabase->find('sales', $saleId, '*, items:sale_items(*, product:products(id,name,brand)), customer:customers(*), cashier:users(id,name), branch:branches(id,name,address)');
        if (!$sale || $sale['branch_id'] != $branchId) abort(404);

        if (isset($sale['customer']) && is_array($sale['customer'])) $sale['customer'] = (object) $sale['customer'];
        if (isset($sale['cashier']) && is_array($sale['cashier'])) $sale['cashier'] = (object) $sale['cashier'];
        if (isset($sale['branch']) && is_array($sale['branch'])) $sale['branch'] = (object) $sale['branch'];
        if (isset($sale['items'])) {
            $sale['items'] = collect($sale['items'])->map(function ($item) {
                if (isset($item['product']) && is_array($item['product'])) $item['product'] = (object) $item['product'];
                return (object) $item;
            });
        }

        return view('stock-manager.sales.show', ['sale' => (object) $sale]);
    }

    protected function saleCorrectionScope(): array
    {
        return [
            'branch_id' => $this->scope->activeBranchId(),
            'cashier_id' => $this->ownCashierId(),
            'read_only' => $this->scope->inCrossBranchMode(),
        ];
    }

    protected function saleCorrectionRoutes(): array
    {
        return [
            'index' => 'stock-manager.sales.index',
            'edit' => 'stock-manager.sales.edit',
            'update' => 'stock-manager.sales.update',
            'destroy' => 'stock-manager.sales.destroy',
            'layout' => 'stock-manager.layouts.app',
        ];
    }
}
