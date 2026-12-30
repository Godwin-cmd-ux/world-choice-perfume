<?php

namespace App\Http\Controllers\StockManager;

use App\Http\Controllers\Controller;
use App\Services\BottleStockService;
use App\Services\StockManagerScope;
use App\Services\SupabaseService;
use Illuminate\Http\Request;


class StockManagerController extends Controller
{
    /**
     * At or below this many units a product counts as low stock.
     *
     * One definition, so the dashboard card and the low-stock page it opens
     * can never disagree about how many products need attention.
     */
    private const LOW_STOCK_THRESHOLD = 5;

    private SupabaseService $supabase;
    private BottleStockService $bottles;
    private StockManagerScope $scope;

    public function __construct()
    {
        $this->supabase = new SupabaseService();
        $this->bottles = new BottleStockService($this->supabase);
        $this->scope = new StockManagerScope($this->supabase);
    }

    /** @return string[] */
    private function bottleVolumes(?int $branchId = null): array
    {
        return $this->scope->allowedBottleVolumes($branchId);
    }

    /** @return int[] */
    private function bottleVolumeNumbers(?int $branchId = null): array
    {
        return $this->scope->allowedBottleVolumeNumbers($branchId);
    }

    private function volumeValidationRule(?int $branchId = null): string
    {
        return 'required|in:' . implode(',', $this->bottleVolumes($branchId));
    }

    /** @return array<int, array> */
    private function filterBottleRows(array $rows, ?int $branchId = null): array
    {
        $allowed = $this->bottleVolumeNumbers($branchId);

        return array_values(array_filter($rows, function ($row) use ($allowed) {
            // Bottle stock rows arrive as arrays, but the movement lists have
            // already been turned into objects by loadMovementsWithUser(); read
            // the volume from either shape and keep the row as it came.
            $label = is_array($row) ? ($row['volume'] ?? '') : ($row->volume ?? '');
            $volume = $this->bottles->parseVolume((string) $label);

            return $volume !== null && in_array($volume, $allowed, true);
        }));
    }

    /** A bottle row outside the branch's allowlist cannot be viewed or changed. */
    private function bottleRecordAllowed(array $stock, ?int $branchId = null): bool
    {
        return $this->filterBottleRows([$stock], $branchId) !== [];
    }

    /**
     * Branch whose empty bottles are consumed when bottling oil fragrance
     * entries. Every branch — including Head Quarters-Mikocheni — now
     * bottles with its own bottle stock (HQ receives its bottles through
     * its own stock flow), so the source is always the manager's own branch.
     */
    private function bottleSourceBranchId(int $ownBranchId): int
    {
        return $ownBranchId;
    }

    /**
     * Mirror a manual product quantity correction on the bottle stock that
     * product was bottled from.
     *
     * $delta is the change in the PRODUCT quantity: positive means more
     * bottles are consumed, negative means bottles are returned to the exact
     * volume/variant bucket they came from.
     */
    private function adjustBottleStockForVariety(
        int $branchId,
        int $volume,
        string $variant,
        int $delta,
        string $productLabel
    ): void {
        if ($delta === 0 || $volume <= 0 || $variant === '') {
            return;
        }

        $sourceBranchId = $this->bottleSourceBranchId($branchId);
        $actor = (string) $this->performingUserId();

        if ($delta > 0) {
            $this->bottles->deduct(
                $sourceBranchId,
                $volume,
                $delta,
                "Manual stock increase for {$productLabel}",
                $actor,
                $variant
            );

            return;
        }

        $this->bottles->restock(
            $sourceBranchId,
            $volume,
            -$delta,
            "Manual stock reduction for {$productLabel}",
            $actor,
            $variant
        );
    }

    /**
     * Bottles must be available before a manual increase is written, just as
     * they are for a normal oil-fragrance stock entry.
     */
    private function hasBottlesForVariety(int $branchId, int $volume, string $variant, int $quantity): bool
    {
        return $this->bottles->availableVariantQuantity(
            $this->bottleSourceBranchId($branchId),
            $volume,
            $variant
        ) >= $quantity;
    }

    /**
     * The id a sale carries as cashier_id when this user commits it.
     *
     * Sales are stamped with the Supabase id, falling back to the local one,
     * which is the same pair the sale form writes — so "my sales" here and the
     * rows this manager created line up exactly.
     */
    private function ownSaleUserId(): int|string
    {
        return auth()->user()->supabase_id ?? auth()->id();
    }

    // ========================
    // DASHBOARD
    // ========================

    public function dashboard()
    {
        $branchId = $this->scope->activeBranchId();
        $isProductsOnly = $this->scope->isProductsOnlyStockManager();
        $canManageBottleStock = $this->scope->canManageBottleStock();
        $canManageOilStock = $this->scope->canManageOilFragranceStock();
        $bottleVolumes = $this->bottleVolumes($branchId);
        $inCrossBranch = $this->scope->inCrossBranchMode();
        $activeBranchName = $this->scope->activeBranchName();

        // Product stock stats
        $productStock = $this->supabase->query('branch_stock', $this->scope->branchParams([
            'select' => 'quantity,selling_price',
        ]));
        // Units, not product types: a branch holding one product with 30 items
        // shows 30. The type count is kept as well so both figures sit on the
        // card and neither can be mistaken for the other.
        $totalProductItems = array_sum(array_map(fn($s) => $s['quantity'] ?? 0, $productStock));
        $totalProductTypes = count($productStock);
        $lowStockProducts = count(array_filter($productStock, fn($s) => ($s['quantity'] ?? 0) <= self::LOW_STOCK_THRESHOLD));

        // Bottle stats cover only the volumes this branch may manage: HQ and
        // other products-based branches see 10ml alone.
        $bottleStock = $canManageBottleStock
            ? $this->filterBottleRows($this->supabase->query('bottle_stock', $this->scope->branchParams([
                'select' => '*',
            ])), $branchId)
            : [];
        $totalBottles = array_sum(array_map(fn($b) => $b['quantity'] ?? 0, $bottleStock));

        // Oil fragrance stats
        $oilStock = !$canManageOilStock ? [] : $this->supabase->query('oil_fragrance_stock', $this->scope->branchParams([
            'select' => '*',
        ]));
        $totalOilFragrances = array_sum(array_map(fn($o) => $o['quantity'] ?? 0, $oilStock));

        // The branch's takings stay out of this dashboard, as before. What is
        // shown is the manager's OWN day: the sales they committed themselves,
        // so the figure reflects their work rather than the branch's.
        $todayStart = now()->startOfDay()->toIso8601String();
        $mySalesToday = $this->supabase->query('sales', [
            'branch_id' => "eq.{$branchId}",
            'cashier_id' => 'eq.' . $this->ownSaleUserId(),
            'created_at' => "gte.{$todayStart}",
            'select' => 'total',
        ]);
        $mySalesTodayCount = count($mySalesToday);
        $mySalesTodayTotal = array_sum(array_map(fn($s) => $s['total'] ?? 0, $mySalesToday));

        // Orders summary
        $pendingOrders = $this->supabase->count('orders', [
            'branch_id' => "eq.{$branchId}",
            'status' => 'eq.pending',
        ]);
        $openOrders = $this->supabase->count('orders', [
            'branch_id' => "eq.{$branchId}",
            'status' => 'in.(pending,picked)',
        ]);
        $ordersToday = $this->supabase->count('orders', [
            'branch_id' => "eq.{$branchId}",
            'created_at' => "gte.{$todayStart}",
        ]);

        // Recent movements
        $recentBottleMovements = $canManageBottleStock
            ? $this->filterBottleRows($this->loadMovementsWithUser('bottle_stock_movements', $branchId, 5), $branchId)
            : [];
        $recentOilMovements = !$canManageOilStock ? [] : $this->loadMovementsWithUser('oil_fragrance_movements', $branchId, 5);

        return view('stock-manager.dashboard', compact(
            'totalProductItems', 'totalProductTypes', 'lowStockProducts',
            'mySalesTodayCount', 'mySalesTodayTotal',
            'totalBottles', 'bottleStock', 'totalOilFragrances', 'oilStock',
            'recentBottleMovements', 'recentOilMovements',
            'isProductsOnly', 'canManageBottleStock', 'canManageOilStock', 'bottleVolumes',
            'inCrossBranch', 'activeBranchName',
            'pendingOrders', 'openOrders', 'ordersToday'
        ));
    }

    // ========================
    // CROSS-BRANCH MONITORING (Kinondoni branch stock manager)
    // ========================

    public function crossBranchDashboard()
    {
        $myBranchId = (int) (auth()->user()->branch_id ?? 0);
        $isSuperAdmin = $this->scope->isSuperAdmin();

        $branches = $this->supabase->query('branches', [
            'select' => 'id,name,address',
            'order' => 'name.asc',
        ]);

        $rows = collect($branches)
            ->when(
                !$isSuperAdmin,
                fn ($branches) => $branches->reject(fn ($b) => (int) $b['id'] === $myBranchId)
            )
            ->map(function ($b) {
            $id = (int) $b['id'];

            $branchStock = $this->supabase->query('branch_stock', [
                'select' => 'quantity,selling_price',
                'branch_id' => "eq.{$id}",
            ]);
            $bottleStock = $this->supabase->query('bottle_stock', [
                'select' => 'quantity',
                'branch_id' => "eq.{$id}",
            ]);
            $oilStock = $this->supabase->query('oil_fragrance_stock', [
                'select' => 'quantity',
                'branch_id' => "eq.{$id}",
            ]);

            return (object) [
                'id' => $id,
                'name' => $b['name'] ?? '',
                'address' => $b['address'] ?? null,
                'totalProducts' => array_sum(array_map(fn($s) => $s['quantity'] ?? 0, $branchStock)),
                'lowStock' => count(array_filter($branchStock, fn($s) => ($s['quantity'] ?? 0) <= 5)),
                'totalBottles' => array_sum(array_map(fn($s) => $s['quantity'] ?? 0, $bottleStock)),
                'totalOils' => array_sum(array_map(fn($s) => $s['quantity'] ?? 0, $oilStock)),
            ];
        });

        return view('stock-manager.cross-branch', [
            'rows' => $rows,
            'isSuperAdmin' => $isSuperAdmin,
        ]);
    }

    public function enterCrossBranch($branch)
    {
        $branchId = (int) $branch;
        $branchRow = $this->supabase->find('branches', $branchId, 'id,name');
        if (!$branchRow) {
            abort(404);
        }

        $this->scope->enterBranch($branchId);

        return redirect()->route('stock-manager.dashboard')
            ->with('success', 'Now monitoring: ' . ($branchRow['name'] ?? 'Branch #' . $branchId));
    }

    public function exitCrossBranch()
    {
        $this->scope->exitBranch();

        if ($this->scope->isSuperAdmin()) {
            return redirect()->route('stock-manager.cross-branch')
                ->with('success', 'You are back on the branch list.');
        }

        return redirect()->route('stock-manager.dashboard')->with('success', 'You are back to your own branch.');
    }

    /**
     * Supabase FKs (performed_by / entered_by) reference Supabase users.id,
     * so movements must store the user's supabase_id, not the local users.id.
     */
    private function performingUserId(): int
    {
        return (int) (auth()->user()->supabase_id ?? auth()->id());
    }

    /**
     * Resolve performed_by ids to display names.
     * Prefers the users table, then falls back to the local user name. Both
     * sides are the same database now, so ids no longer need the old
     * supabase_id mapping hop.
     */
    private function resolvePerformedByNames(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $ids = array_filter($ids, fn($id) => $id > 0);
        $map = [];
        if (empty($ids)) {
            return $map;
        }

        $supById = [];
        $supRows = $this->supabase->query('users', [
            'select' => 'id,name',
            'id' => 'in.(' . implode(',', $ids) . ')',
            'limit' => 200,
        ]);
        foreach ($supRows as $u) {
            $supById[(int) $u['id']] = $u['name'];
        }

        $localUsers = \App\Models\User::whereIn('id', $ids)
            ->get(['id', 'name'])
            ->keyBy('id');

        foreach ($ids as $id) {
            $local = $localUsers->get($id);
            if (isset($supById[$id])) {
                $map[$id] = $supById[$id];
            } elseif ($local && $local->name) {
                $map[$id] = $local->name;
            }
        }

        return $map;
    }

    /**
     * Load movements with a PHP-side join for performedBy.
     * PostgREST expansions like performedBy:users(id,name) silently return 0 rows,
     * so we fetch the user data separately and join in PHP.
     */
    private function loadMovementsWithUser(string $table, int $branchId, int $limit, array $extraParams = []): array
    {
        $params = array_merge([
            'select' => '*',
            'order' => 'created_at.desc',
            'limit' => $limit,
        ], $extraParams);
        $params['branch_id'] = "eq.{$branchId}";

        $rows = $this->supabase->query($table, $params);

        // Collect user IDs
        $userIds = [];
        foreach ($rows as $r) {
            if (!empty($r['performed_by'])) {
                $userIds[$r['performed_by']] = true;
            }
        }

        $names = $this->resolvePerformedByNames(array_keys($userIds));

        return collect($rows)->map(function ($r) use ($names) {
            $r['performedBy'] = !empty($r['performed_by']) && isset($names[$r['performed_by']])
                ? (object) ['id' => (int) $r['performed_by'], 'name' => $names[$r['performed_by']]]
                : null;
            return (object) $r;
        })->all();
    }

    // ========================
    // PRODUCT STOCK (same as branch admin)
    // ========================

    public function productStock(Request $request)
    {
        $branchId = $this->scope->activeBranchId();

        $params = $this->scope->branchParams([
            'select' => '*, product:products(id,name,brand,category,images:product_images(image_url))',
            'order' => 'created_at.desc',
        ]);

        $stocks = $this->supabase->query('branch_stock', $params);

        $stocks = collect($stocks)->map(function ($s) {
            if (isset($s['product']) && is_array($s['product'])) {
                if (isset($s['product']['images']) && is_array($s['product']['images'])) {
                    $s['product']['images'] = collect($s['product']['images']);
                }
                $s['product'] = (object) $s['product'];
            }
            return (object) $s;
        })->all();

        // Bottling breakdown per product. A product stocked in with
        // varieties is listed as those varieties, each behaving like its
        // own product with its own price and quantity; its aggregate
        // branch_stock row is hidden so nothing is counted twice.
        $varietyService = new \App\Services\ProductVarietyStockService($this->supabase);
        $bucketsByProduct = [];
        foreach ($varietyService->listForProducts($branchId, array_map(fn ($s) => (int) ($s->product_id ?? 0), $stocks)) as $bucket) {
            $bucketsByProduct[$bucket['product_id']][] = $bucket;
        }

        $rows = [];
        foreach ($stocks as $stock) {
            $product = $stock->product ?? null;
            if (!$product) {
                continue;
            }
            $name = (string) ($product->name ?? '');
            $brand = (string) ($product->brand ?? '');
            $category = $stock->category ?? ($product->category ?? '');
            $buckets = $bucketsByProduct[(int) ($stock->product_id ?? 0)] ?? [];
            $unitCost = (float) ($stock->buying_cost ?? 0);

            if (!empty($buckets)) {
                foreach ($buckets as $bucket) {
                    $sellingPrice = $bucket['selling_price'] > 0 ? $bucket['selling_price'] : (float) ($stock->selling_price ?? 0);
                    // Each volume keeps its own cost; the product-level cost is
                    // never borrowed, otherwise one volume's cost would appear
                    // on all the others.
                    $effectiveCost = (float) ($bucket['buying_cost'] ?? 0);

                    $rows[] = [
                        'kind' => 'variety',
                        'label' => $name . ' - ' . $bucket['label'],
                        'search' => $name . ' ' . $brand . ' ' . $category . ' ' . $bucket['label'],
                        'product' => $product,
                        'stock_id' => $stock->id ?? null,
                        'quantity' => $bucket['quantity'],
                        // 50ml can be priced differently from 30ml; fall back
                        // to the product price when the bucket has none.
                        'selling_price' => $sellingPrice,
                        'unit_cost' => $effectiveCost,
                        'unit_profit' => $sellingPrice - $effectiveCost,
                        'category' => $category,
                        'date_received' => $stock->date_received ?? null,
                        'variety' => $bucket,
                    ];
                }
                continue;
            }

            $sellingPrice = (float) ($stock->selling_price ?? 0);

            $rows[] = [
                'kind' => 'product',
                'label' => $name,
                'search' => $name . ' ' . $brand . ' ' . $category,
                'product' => $product,
                'stock_id' => $stock->id ?? null,
                'quantity' => (int) ($stock->quantity ?? 0),
                'selling_price' => $sellingPrice,
                'unit_cost' => $unitCost,
                'unit_profit' => $sellingPrice - $unitCost,
                'category' => $category,
                'date_received' => $stock->date_received ?? null,
                'variety' => null,
            ];
        }

        if ($request->search) {
            $search = strtolower(trim($request->search));
            $rows = array_values(array_filter($rows, fn ($r) => str_contains(strtolower($r['search']), $search)));
        }

        $totalValue = array_sum(array_map(fn ($r) => $r['quantity'] * $r['selling_price'], $rows));

        // Cost and the profit derived from it are confidential. Strip them
        // from the rows themselves for every branch role, so they cannot be
        // read from a hidden field or a data- attribute either.
        $canViewUnitCost = \App\Services\ProductCostService::canManageUnitCosts();
        if (!$canViewUnitCost) {
            foreach ($rows as &$row) {
                unset($row['unit_cost'], $row['unit_profit']);
            }
            unset($row);
        } else {
            // HQ/Super Admin see the centralized product cost, not whatever a
            // legacy branch_stock row happened to record.
            $costRows = (new \App\Services\ProductCostService($this->supabase))
                ->forProducts(array_map(fn ($row) => (int) ($row['product']->id ?? 0), $rows));
            foreach ($rows as &$row) {
                $productId = (int) ($row['product']->id ?? 0);
                $central = $costRows[$productId]['unit_cost'] ?? null;
                if ($central !== null) {
                    $row['unit_cost'] = (float) $central;
                    $row['unit_profit'] = (float) $row['selling_price'] - (float) $central;
                }
            }
            unset($row);
        }

        return view('stock-manager.product-stock', [
            'rows' => $rows,
            'totalValue' => $totalValue,
            'canViewUnitCost' => $canViewUnitCost,
            'activeBranchName' => $this->scope->activeBranchName(),
            'inCrossBranch' => $this->scope->inCrossBranchMode(),
        ]);
    }

    /**
     * The products needing restocking, each with a way in to top it up.
     *
     * Opened from the low-stock line on the dashboard. The threshold and the
     * filter are the same as the one the dashboard counts with, so the number
     * on the card is the number of rows here.
     */
    public function lowStockProducts()
    {
        $stocks = $this->supabase->query('branch_stock', $this->scope->branchParams([
            'select' => 'id,product_id,quantity,selling_price,category,date_received,product:products(id,name,brand,category)',
            // Filtered at the source rather than in PHP, so a branch with a
            // large catalogue does not pull every row over the wire.
            'quantity' => 'lte.' . self::LOW_STOCK_THRESHOLD,
            'order' => 'quantity.asc',
        ]));

        $rows = collect($stocks)->map(function ($stock) {
            $product = is_array($stock['product'] ?? null) ? (object) $stock['product'] : null;

            return [
                'product' => $product,
                'product_id' => $stock['product_id'] ?? null,
                'name' => $product->name ?? 'Unknown product',
                'brand' => $product->brand ?? null,
                'category' => $stock['category'] ?? ($product->category ?? null),
                'quantity' => (int) ($stock['quantity'] ?? 0),
                'selling_price' => (float) ($stock['selling_price'] ?? 0),
            ];
        })->filter(fn ($row) => $row['product_id'] !== null)->values()->all();

        return view('stock-manager.product-stock-low', [
            'rows' => $rows,
            'threshold' => self::LOW_STOCK_THRESHOLD,
            'activeBranchName' => $this->scope->activeBranchName(),
            'inCrossBranch' => $this->scope->inCrossBranchMode(),
        ]);
    }

    public function productStockEntry(Request $request)
    {
        $products = $this->supabase->query('products', [
            'is_active' => 'eq.true',
            'select' => 'id,name,brand,category',
            'order' => 'name.asc',
        ]);

        $productCosts = (new \App\Services\ProductCostService($this->supabase))
            ->forProducts(collect($products)->pluck('id')->all());
        $products = collect($products)->map(function ($p) use ($productCosts) {
            $cost = $productCosts[(int) ($p['id'] ?? 0)] ?? [];
            $p['selling_price'] = isset($cost['selling_price']) ? (float) $cost['selling_price'] : null;
            return $p;
        })->all();

        // Arriving from the low-stock list, which already knows what it wants
        // topped up. The category has to be chosen too, because the product
        // list below is filtered by it.
        $preselect = null;
        if ($request->product_id) {
            foreach ($products as $product) {
                if ((string) ($product['id'] ?? '') === (string) $request->product_id) {
                    $preselect = ['id' => $product['id'], 'category' => $product['category'] ?? null];
                    break;
                }
            }
        }

        $branchId = auth()->user()->branch_id;

        // Oil fragrance (and pure oil) entries consume empty bottles from the
        // manager's own branch. Head Quarters bottles with its own bottle stock,
        // so the variety dropdown reflects this branch's availability.
        $bottleBranchId = $this->bottleSourceBranchId($branchId);

        return view('stock-manager.product-stock-entry', [
            'products' => collect($products)->map(fn($p) => (object) $p),
            'preselectProductId' => $preselect['id'] ?? null,
            'preselectCategory' => $preselect['category'] ?? null,
            'bottleVariants' => $this->bottles->variantStock($bottleBranchId, null, $this->scope->allowsPlastic100ml($bottleBranchId)),
            'bottleVariantsBranchName' => $this->scope->branchName($bottleBranchId),
        ]);
    }

    /**
     * Record stock in for one product.
     *
     * The form can carry several item lines for the same product (e.g. 30ml
     * x 5 and 50ml x 3), which only applies to oil fragrance. Every line gets
     * its own movement, bottle deduction and variety bucket; the aggregate
     * branch_stock row takes the total.
     */
    public function storeProductStockEntry(Request $request)
    {
        $validated = $request->validate([
            'product_id' => 'required',
            'category' => 'required|in:Oil Fragrance,Pure Oil,Brand Perfume,Measured Brand perfume,Topwear,Accessories',
            'date_received' => 'required|date',
            'items' => 'required|array|min:1',
            'items.*.quantity' => 'required|integer|min:1',
            // Accepted for older clients but never used: the unit cost is
            // read from the product, centrally.
            'items.*.unit_cost' => 'nullable|numeric|min:0',
            'items.*.selling_price' => 'required|numeric|min:0',
            'items.*.variety_price' => 'nullable|numeric|min:0',
            'items.*.bottle_volume' => 'nullable|integer|in:6,10,12,30,50,100',
            'items.*.bottle_variant' => 'nullable|string|max:32',
        ]);

        $branchId = auth()->user()->branch_id;
        $category = $validated['category'];

        // Pure Oil is stocked the same way as Oil Fragrance: bottle volume and
        // variety are required, several item lines are allowed, and empty
        // bottles are taken from this branch's bottle stock.
        $isOilCategory = in_array($category, ['Oil Fragrance', 'Pure Oil'], true);
        $isBottledCategory = in_array($category, ['Oil Fragrance', 'Pure Oil', 'Measured Brand perfume'], true);

        // Item lines exist for oil fragrance only, where one product is bottled
        // in several volumes. Other categories are single entries.
        if (in_array($category, ['Brand Perfume', 'Measured Brand perfume', 'Topwear', 'Accessories'], true) && count($validated['items']) > 1) {
            return back()->withErrors(['items' => $category . ' entries can only have one item line.'])->withInput();
        }

        if ($category === 'Measured Brand perfume') {
            $product = $this->supabase->find('products', $validated['product_id']);
            if (!$product || ($product['category'] ?? '') !== 'Brand Perfume') {
                return back()->withErrors(['product_id' => 'Measured Brand perfume can only be added for Brand Perfume products.'])->withInput();
            }
        }

        // Empty bottles always come from this branch's own bottle stock.
        $bottleSourceBranchId = $this->bottleSourceBranchId($branchId);

        $variantStock = $isBottledCategory
            ? $this->bottles->variantStock($bottleSourceBranchId, null, $this->scope->allowsPlastic100ml($bottleSourceBranchId))
            : [];

        // Measured Brand perfume unit cost/selling price are entered by the stock manager.

        // The unit cost is a property of the product now, set by HQ Mikocheni.
        // It is used for the stock movement/profit trail but never shown here.
        $productUnitCost = (new \App\Services\ProductCostService($this->supabase))
            ->unitCostFor((int) $validated['product_id']);

        // Resolve every line before writing anything, so a line that cannot be
        // bottled leaves the whole entry unrecorded instead of half saved.
        $lines = [];
        $bottleDemand = [];

        foreach (array_values($validated['items']) as $index => $item) {
            $quantity = (int) $item['quantity'];
            $bottleVolume = isset($item['bottle_volume']) && $item['bottle_volume'] !== ''
                ? (int) $item['bottle_volume']
                : null;
            $variant = null;

            // Oil fragrance (and pure oil) and Measured Brand perfume lines consume empty bottles.
            if ($isOilCategory) {
                if (empty($bottleVolume)) {
                    return back()->withErrors(['items.' . $index . '.bottle_volume' => 'Bottle volume is required for ' . $category . ' entries.'])->withInput();
                }

                // 30/50/100ml bottles carry box/logo/color details — the specific
                // variety must be chosen so the exact bucket is deducted.
                if ($this->bottles->volumeHasDetails($bottleVolume)) {
                    $variant = (string) ($item['bottle_variant'] ?? '');
                    if ($variant === '') {
                        return back()->withErrors(['items.' . $index . '.bottle_variant' => 'Please choose the bottle variety (box / logo / color) for this volume.'])->withInput();
                    }
                } else {
                    $variant = 'plain';
                }
            } elseif ($category === 'Measured Brand perfume') {
                $bottleVolume = 10;
                $variant = \App\Services\BottleStockService::VARIANT_BOX_LOGO;
            }

            if ($isBottledCategory && $bottleVolume) {
                // Two lines can bottle the same volume and variety; their demand
                // adds up against the single bucket they both draw from.
                $bucketKey = $bottleVolume . '|' . $variant;
                $bottleDemand[$bucketKey] = ($bottleDemand[$bucketKey] ?? 0) + $quantity;

                $available = $variantStock[$bottleVolume][$variant] ?? 0;
                if ($available < $bottleDemand[$bucketKey]) {
                    $field = $category === 'Measured Brand perfume' ? 'items.' . $index . '.bottle_volume' : 'items.' . $index . '.bottle_variant';
                    return back()->withErrors([
                        $field => "Insufficient bottle stock for {$bottleVolume}ml ({$this->bottles->variantLabel($variant, $bottleVolume)}). Available: {$available}.",
                    ])->withInput();
                }
            }

            // Per-variety pricing: an oil fragrance bottling carries its own
            // selling price (50ml ≠ 30ml). When variety_price is filled it wins;
            // otherwise the line keeps the price typed on it.
            $varietyPrice = (float) ($item['variety_price'] ?? 0);
            $effectivePrice = (float) $item['selling_price'];
            if ($isOilCategory && $bottleVolume && $varietyPrice > 0) {
                $effectivePrice = $varietyPrice;
            }

            // Measured Brand perfume keeps its documented rule: its unit cost
            // is 10% of the Brand Perfume product's centralized cost.
            $unitCost = $category === 'Measured Brand perfume'
                ? round($productUnitCost * 0.1, 2)
                : $productUnitCost;

            $lines[] = [
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'bottle_volume' => $bottleVolume,
                'variant' => $variant,
                'selling_price' => $effectivePrice,
            ];
        }

        $totalQuantity = array_sum(array_column($lines, 'quantity'));

        // Bottled varieties each carry their own unit cost/selling price.
        // Do not mix them into the aggregate branch_stock cost/price.
        $hasVarietyLines = $isBottledCategory
            && collect($lines)->contains(fn ($line) => !empty($line['bottle_volume']));

        $lastLine = end($lines);
        $aggregatePrice = $lastLine['selling_price'];
        $aggregateCost = $lastLine['unit_cost'];

        $existing = $this->supabase->findOne('branch_stock', [
            'branch_id' => $branchId,
            'product_id' => $validated['product_id'],
        ]);

        if ($existing) {
            $newQty = ($existing['quantity'] ?? 0) + $totalQuantity;
            $update = [
                'quantity' => $newQty,
                'category' => $category,
                'date_received' => $validated['date_received'],
                'entered_by' => $this->performingUserId(),
                'updated_at' => now()->toIso8601String(),
            ];
            if (!$hasVarietyLines) {
                $update['buying_cost'] = $aggregateCost;
                $update['selling_price'] = $aggregatePrice;
            }
            $this->supabase->update('branch_stock', $update, ['id' => $existing['id']]);

            if (!$hasVarietyLines && (float) ($existing['selling_price'] ?? 0) !== (float) $aggregatePrice) {
                (new \App\Services\AuditService())->recordCriticalAction(
                    'price_customization',
                    'price_change_stock_in',
                    'Price Changed',
                    "Selling price changed for product #{$validated['product_id']} during stock-in: " . number_format((float) ($existing['selling_price'] ?? 0)) . ' → ' . number_format((float) $aggregatePrice) . ' TZS.',
                    ['branch_stock_id' => $existing['id'], 'product_id' => $validated['product_id'], 'old_price' => $existing['selling_price'] ?? 0, 'new_price' => $aggregatePrice],
                    'branch_stock',
                    (string) $existing['id'],
                    ['selling_price' => $existing['selling_price'] ?? 0],
                    ['selling_price' => $aggregatePrice]
                );
            }
        } else {
            $insert = [
                'branch_id' => $branchId,
                'product_id' => $validated['product_id'],
                'quantity' => $totalQuantity,
                'category' => $category,
                'date_received' => $validated['date_received'],
                'entered_by' => $this->performingUserId(),
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ];
            if ($hasVarietyLines) {
                $insert['buying_cost'] = 0;
                $insert['selling_price'] = 0;
            } else {
                $insert['buying_cost'] = $aggregateCost;
                $insert['selling_price'] = $aggregatePrice;
            }
            $this->supabase->insert('branch_stock', $insert);
        }

        // One movement, bottle deduction and variety bucket per line, so each
        // volume keeps its own trace.
        foreach ($lines as $line) {
            $this->supabase->insert('stock_movements', [
                'branch_id' => $branchId,
                'product_id' => $validated['product_id'],
                'type' => 'entry',
                'quantity' => $line['quantity'],
                'unit_cost' => $line['unit_cost'],
                'unit_price' => $line['selling_price'],
                'performed_by' => $this->performingUserId(),
                'notes' => 'Stock entry',
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ]);

            // Auto-outstock empty bottles used to bottle this line, from the
            // exact variety bucket chosen on the form.
            if ($isBottledCategory && $line['bottle_volume']) {
                $reason = $category === 'Measured Brand perfume'
                    ? 'Auto outstock for measured brand perfume stock entry'
                    : 'Auto outstock for ' . strtolower($category) . ' stock entry';

                $this->bottles->deduct(
                    $bottleSourceBranchId,
                    (int) $line['bottle_volume'],
                    (int) $line['quantity'],
                    $reason,
                    (string) $this->performingUserId(),
                    (string) $line['variant']
                );

                // Record the per-product variety breakdown so transfers and stock
                // outs know how many units of THIS product exist in this exact
                // bottling (e.g. "Test perfume 50ml With Box · With Logo · Yellow").
                $this->addProductVarietyStock(
                    $branchId,
                    (int) $validated['product_id'],
                    (int) $line['bottle_volume'],
                    (string) $line['variant'],
                    (int) $line['quantity'],
                    $line['selling_price'],
                    $line['unit_cost']
                );
            }
        }

        return redirect()->route('stock-manager.product-stock')->with('success', 'Stock entry recorded successfully.');
    }

    /**
     * Increment (or create) the per-product variety row in
     * branch_stock_varieties for the given branch.
     */
    private function addProductVarietyStock(int $branchId, int $productId, int $volume, string $variant, int $quantity, ?float $unitPrice = null, ?float $buyingCost = null): void
    {
        if ($quantity <= 0) {
            return;
        }

        $existing = $this->supabase->findOne('branch_stock_varieties', [
            'branch_id' => $branchId,
            'product_id' => $productId,
            'volume' => $volume,
            'variant' => $variant,
        ]);

        $price = ($unitPrice !== null && $unitPrice > 0) ? round($unitPrice, 2) : null;
        $cost = ($buyingCost !== null && $buyingCost >= 0) ? round($buyingCost, 2) : null;

        if ($existing) {
            $update = [
                'quantity' => ((int) ($existing['quantity'] ?? 0)) + $quantity,
                'updated_at' => now()->toIso8601String(),
            ];
            if ($price !== null) {
                $update['selling_price'] = $price;
            }
            if ($cost !== null) {
                $update['buying_cost'] = $cost;
            }
            $this->supabase->update('branch_stock_varieties', $update, ['id' => $existing['id']]);
        } else {
            $row = [
                'branch_id' => $branchId,
                'product_id' => $productId,
                'volume' => $volume,
                'variant' => $variant,
                'quantity' => $quantity,
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ];
            if ($price !== null) {
                $row['selling_price'] = $price;
            }
            if ($cost !== null) {
                $row['buying_cost'] = $cost;
            }
            $this->supabase->insert('branch_stock_varieties', $row);
        }
    }

    public function destroyProductStock($stockId)
    {
        $branchId = auth()->user()->branch_id;

        $stock = $this->supabase->findOne('branch_stock', [
            'id' => $stockId,
            'branch_id' => $branchId,
        ]);

        if (!$stock) {
            return back()->withErrors(['error' => 'Stock record not found.']);
        }

        $this->supabase->delete('branch_stock', ['id' => $stockId]);

        // Remove the product's variety breakdown at this branch too — no
        // orphaned "30ml box-logo-yellow" counts for deleted stock.
        $this->supabase->delete('branch_stock_varieties', [
            'branch_id' => $branchId,
            'product_id' => $stock['product_id'],
        ]);

        (new \App\Services\AuditService())->recordCriticalAction(
            'stock_deleted',
            'stock_record_deleted',
            'Stock Record Deleted',
            "Stock record deleted for product #{$stock['product_id']} ({$stock['quantity']} units @ " . number_format((float) ($stock['selling_price'] ?? 0)) . ' TZS).',
            ['branch_stock_id' => $stockId, 'product_id' => $stock['product_id'], 'quantity' => $stock['quantity'], 'selling_price' => $stock['selling_price'] ?? 0],
            'branch_stock',
            (string) $stockId,
            ['quantity' => $stock['quantity'], 'selling_price' => $stock['selling_price'] ?? 0],
            []
        );

        return redirect()->route('stock-manager.product-stock')->with('success', 'Stock record deleted.');
    }

    public function updateProductStock(Request $request, $stockId)
    {
        // Product Stock manages quantities only. Unit cost and selling price
        // belong to the product (Products module / HQ Unit Costs), so any price
        // posted here is ignored instead of overwriting the central values.
        $validated = $request->validate([
            'quantity' => 'required|integer|min:0',
        ]);

        $branchId = auth()->user()->branch_id;

        $stock = $this->supabase->findOne('branch_stock', [
            'id' => $stockId,
            'branch_id' => $branchId,
        ]);

        if (!$stock) {
            return back()->withErrors(['error' => 'Stock record not found.'])->withInput();
        }

        $oldQty = $stock['quantity'] ?? 0;
        $newQty = $validated['quantity'];
        $newCost = (float) ($stock['buying_cost'] ?? 0);
        $oldPrice = $stock['selling_price'] ?? 0;
        $newPrice = $stock['selling_price'] ?? 0;

        // A products-based branch (Head Quarters-Mikocheni) sells complete
        // products. Its correction is a plain count: no empty bottles are
        // needed and no bottle stock moves, and the super-admin is not paged.
        $directCount = $this->scope->branchIsProductsBased($branchId);

        // Plan the variety and bottle changes before writing anything. An
        // increase must have enough empty bottles, exactly like a normal oil
        // fragrance stock entry, otherwise the whole edit is rejected.
        $product = null;
        $varietyService = null;
        $bucketAdjustments = [];

        if ($newQty != $oldQty) {
            $product = $this->supabase->findOne('products', ['id' => $stock['product_id']]);
            $isBottledStock = ($product['category'] ?? '') === 'Oil Fragrance'
                || in_array($stock['category'] ?? '', ['Measured Brand perfume', 'Pure Oil'], true);
            if ($isBottledStock) {
                $varietyService = new \App\Services\ProductVarietyStockService($this->supabase);
                $buckets = $varietyService->stockFor($branchId, (int) $stock['product_id']);
                $hasRecords = false;
                foreach ($buckets as $variants) {
                    if (array_sum($variants) > 0) {
                        $hasRecords = true;
                        break;
                    }
                }

                if ($hasRecords) {
                    $delta = $newQty - $oldQty;
                    // Flatten to [volume => variant => qty], largest first.
                    $flat = [];
                    foreach ($buckets as $volume => $variants) {
                        foreach ($variants as $variant => $qty) {
                            if ($qty > 0) {
                                $flat[] = ['volume' => $volume, 'variant' => $variant, 'qty' => $qty];
                            }
                        }
                    }
                    usort($flat, fn ($a, $b) => $b['qty'] <=> $a['qty']);

                    if ($delta > 0) {
                        // Increase: add the whole difference to the largest bucket.
                        if (!empty($flat)) {
                            $bucket = $flat[0];
                            if (!$directCount && !$this->hasBottlesForVariety($branchId, (int) $bucket['volume'], (string) $bucket['variant'], $delta)) {
                                $available = $this->bottles->availableVariantQuantity(
                                    $this->bottleSourceBranchId($branchId),
                                    (int) $bucket['volume'],
                                    (string) $bucket['variant']
                                );

                                return back()->withErrors([
                                    'quantity' => "Insufficient bottle stock for {$bucket['volume']}ml ("
                                        . $this->bottles->variantLabel((string) $bucket['variant'], (int) $bucket['volume']) . "). Available: {$available}.",
                                ])->withInput();
                            }
                            $bucketAdjustments[] = [
                                'volume' => (int) $bucket['volume'],
                                'variant' => (string) $bucket['variant'],
                                'delta' => $delta,
                            ];
                        }
                    } else {
                        // Decrease: reduce largest buckets first until consumed.
                        $remaining = -$delta;
                        foreach ($flat as $bucket) {
                            if ($remaining <= 0) {
                                break;
                            }
                            $take = min((int) $bucket['qty'], $remaining);
                            $bucketAdjustments[] = [
                                'volume' => (int) $bucket['volume'],
                                'variant' => (string) $bucket['variant'],
                                'delta' => -$take,
                            ];
                            $remaining -= $take;
                        }
                    }
                }
            }
        }

        $this->supabase->update('branch_stock', [
            'quantity' => $newQty,
            'updated_at' => now()->toIso8601String(),
        ], ['id' => $stockId]);

        // Keep the per-product variety breakdown AND the bottles that product
        // was bottled from in sync with the manual quantity change.
        if (!empty($bucketAdjustments)) {
            $productLabel = (string) ($product['name'] ?? ('Product #' . $stock['product_id']));
            foreach ($bucketAdjustments as $adjustment) {
                $varietyService->adjust(
                    $branchId,
                    (int) $stock['product_id'],
                    $adjustment['volume'],
                    $adjustment['variant'],
                    $adjustment['delta']
                );
                if ($directCount) {
                    continue;
                }
                $this->adjustBottleStockForVariety(
                    $branchId,
                    $adjustment['volume'],
                    $adjustment['variant'],
                    $adjustment['delta'],
                    $productLabel
                );
            }
        }

        // Log movement if quantity changed
        if ($newQty != $oldQty) {
            $this->supabase->insert('stock_movements', [
                'branch_id' => $branchId,
                'product_id' => $stock['product_id'],
                'type' => $newQty > $oldQty ? 'entry' : 'sale',
                'quantity' => $newQty - $oldQty,
                'unit_cost' => $newCost,
                'unit_price' => $oldPrice,
                'performed_by' => $this->performingUserId(),
                'notes' => 'Manual stock adjustment',
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ]);
        }

        $audit = new \App\Services\AuditService();

        if ($newQty != $oldQty) {
            $audit->recordCriticalAction(
                'stock_adjusted',
                'stock_adjusted_manual',
                'Stock Adjusted',
                "Manual stock adjustment for product #{$stock['product_id']}: {$oldQty} → {$newQty} units.",
                ['branch_stock_id' => $stockId, 'product_id' => $stock['product_id'], 'old_qty' => $oldQty, 'new_qty' => $newQty],
                'branch_stock',
                (string) $stockId,
                ['quantity' => $oldQty],
                ['quantity' => $newQty],
                !$directCount
            );
        }

        return redirect()->route('stock-manager.product-stock')->with('success', 'Stock updated successfully.');
    }

    /**
     * Edit one variety bucket. A variety is listed as its own product line,
     * so its quantity and price are corrected here directly, and the
     * product's aggregate branch_stock quantity follows the same
     * difference — sales deduct both, so they cannot drift apart.
     */
    public function updateProductStockVariety(Request $request, $varietyId)
    {
        $validated = $request->validate([
            'quantity' => 'required|integer|min:0',
        ]);

        $branchId = auth()->user()->branch_id;
        $varietyService = new \App\Services\ProductVarietyStockService($this->supabase);

        $bucket = $varietyService->findRow($branchId, (int) $varietyId);

        if (!$bucket) {
            return back()->withErrors(['error' => 'Variety stock record not found.'])->withInput();
        }

        $oldQty = (int) ($bucket['quantity'] ?? 0);
        $newQty = (int) $validated['quantity'];
        $oldPrice = (float) ($bucket['selling_price'] ?? 0);
        // This screen edits quantity only; the price stays whatever the
        // product's bottling already carries.
        $newPrice = $oldPrice;
        $newCost = (float) ($bucket['buying_cost'] ?? 0);
        $productId = (int) $bucket['product_id'];
        $label = $varietyService->pickLabel((int) $bucket['volume'], (string) $bucket['variant']);
        $volume = (int) $bucket['volume'];
        $variant = (string) $bucket['variant'];
        $product = $this->supabase->findOne('products', ['id' => $productId], 'id,name,category');
        $isBottledProduct = $volume > 0 && $variant !== '';
        $quantityDelta = $newQty - $oldQty;

        // A products-based branch (Head Quarters-Mikocheni) holds complete
        // products, so its correction needs no bottles and moves no bottle
        // stock. The super-admin is not paged for it either.
        $directCount = $this->scope->branchIsProductsBased($branchId);

        // A manual increase of a bottled product consumes more empty bottles,
        // so check the exact bucket before writing anything.
        if (!$directCount && $isBottledProduct && $quantityDelta > 0 && !$this->hasBottlesForVariety($branchId, $volume, $variant, $quantityDelta)) {
            $available = $this->bottles->availableVariantQuantity(
                $this->bottleSourceBranchId($branchId),
                $volume,
                $variant
            );

            return back()->withErrors([
                'quantity' => "Insufficient bottle stock for {$volume}ml ({$this->bottles->variantLabel($variant, $volume)}). Available: {$available}.",
            ])->withInput();
        }

        $varietyService->updateRow((int) $bucket['id'], $newQty, $newPrice, $newCost);
        $varietyService->syncAggregateQuantity($branchId, $productId, $quantityDelta);

        // Reduce -> return the bottles to this exact variety; increase ->
        // deduct them, mirroring the original stock-in bottling.
        if ($isBottledProduct && !$directCount) {
            $this->adjustBottleStockForVariety(
                $branchId,
                $volume,
                $variant,
                $quantityDelta,
                (string) ($product['name'] ?? ('Product #' . $productId))
            );
        }

        // Unit cost is stored per variety so 50ml/100ml can differ independently.

        if ($newQty !== $oldQty) {
            $this->supabase->insert('stock_movements', [
                'branch_id' => $branchId,
                'product_id' => $productId,
                'type' => 'adjustment',
                'quantity' => $newQty - $oldQty,
                'unit_cost' => $newCost,
                'unit_price' => $oldPrice,
                'performed_by' => $this->performingUserId(),
                'notes' => "Manual variety adjustment — {$label}",
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ]);
        }

        $audit = new \App\Services\AuditService();

        if ($newQty !== $oldQty) {
            $audit->recordCriticalAction(
                'stock_adjusted',
                'variety_stock_adjusted_manual',
                'Stock Adjusted',
                "Manual stock adjustment for product #{$productId} ({$label}): {$oldQty} → {$newQty} units.",
                ['branch_stock_varieties_id' => $bucket['id'], 'product_id' => $productId, 'label' => $label, 'old_qty' => $oldQty, 'new_qty' => $newQty],
                'branch_stock_varieties',
                (string) $bucket['id'],
                ['quantity' => $oldQty],
                ['quantity' => $newQty],
                !$directCount
            );
        }

        return redirect()->route('stock-manager.product-stock')->with('success', "{$label} updated successfully.");
    }

    /**
     * Clear one variety bucket. The product's aggregate quantity drops by
     * the same amount so the hidden parent row still matches the varieties.
     */
    public function destroyProductStockVariety($varietyId)
    {
        $branchId = auth()->user()->branch_id;
        $varietyService = new \App\Services\ProductVarietyStockService($this->supabase);

        $bucket = $varietyService->findRow($branchId, (int) $varietyId);

        if (!$bucket) {
            return back()->withErrors(['error' => 'Variety stock record not found.']);
        }

        $productId = (int) $bucket['product_id'];
        $removedQty = (int) ($bucket['quantity'] ?? 0);
        $label = $varietyService->pickLabel((int) $bucket['volume'], (string) $bucket['variant']);

        $varietyService->deleteRow((int) $bucket['id']);
        $varietyService->syncAggregateQuantity($branchId, $productId, -$removedQty);

        (new \App\Services\AuditService())->recordCriticalAction(
            'stock_deleted',
            'variety_stock_record_deleted',
            'Variety Stock Deleted',
            "Variety stock deleted for product #{$productId} ({$label}, {$removedQty} units).",
            ['branch_stock_varieties_id' => $bucket['id'], 'product_id' => $productId, 'label' => $label, 'quantity' => $removedQty],
            'branch_stock_varieties',
            (string) $bucket['id'],
            ['quantity' => $removedQty, 'selling_price' => $bucket['selling_price'] ?? 0],
            []
        );

        return redirect()->route('stock-manager.product-stock')->with('success', "{$label} stock deleted.");
    }

    public function productStockMovements(Request $request)
    {
        $branchId = $this->scope->activeBranchId();

        $params = $this->scope->branchParams([
            'select' => '*, product:products(id,name,brand)',
            'order' => 'created_at.desc',
            'limit' => 50,
        ]);

        if ($request->product_id) {
            $params['product_id'] = "eq.{$request->product_id}";
        }

        if ($request->type) {
            $params['type'] = "eq.{$request->type}";
        }

        $movements = $this->supabase->query('stock_movements', $params);

        $userIds = [];
        foreach ($movements as $m) {
            if (!empty($m['performed_by'])) {
                $userIds[$m['performed_by']] = true;
            }
        }
        $names = $this->resolvePerformedByNames(array_keys($userIds));

        $movements = collect($movements)->map(function ($m) use ($names) {
            if (isset($m['product']) && is_array($m['product'])) $m['product'] = (object) $m['product'];
            $m['performedBy'] = !empty($m['performed_by']) && isset($names[$m['performed_by']])
                ? (object) ['id' => (int) $m['performed_by'], 'name' => $names[$m['performed_by']]]
                : null;
            return (object) $m;
        });

        $products = $this->supabase->query('products', [
            'is_active' => 'eq.true',
            'select' => 'id,name,brand',
            'order' => 'name.asc',
        ]);

        $productObjects = [];
        foreach ($products as $p) {
            $productObjects[] = (object) $p;
        }

        return view('stock-manager.product-stock-movements', [
            'movements' => $movements,
            'products' => $productObjects,
            'activeBranchName' => $this->scope->activeBranchName(),
            'inCrossBranch' => $this->scope->inCrossBranchMode(),
        ]);
    }

    // ========================
    // BOTTLE STOCK
    // ========================

    public function bottleStock(Request $request)
    {
        $branchId = $this->scope->activeBranchId();

        $params = $this->scope->branchParams([
            'select' => '*',
            'order' => 'volume.asc',
        ]);

        $bottles = $this->supabase->query('bottle_stock', $params);

        // Search by volume
        if ($request->search) {
            $search = strtolower($request->search);
            $bottles = array_filter($bottles, function ($b) use ($search) {
                return str_contains(strtolower($b['volume'] ?? ''), $search);
            });
        }

        // A products-based branch only has the 10ml module: hide every other
        // volume even if older rows exist in its bottle_stock table.
        $bottles = $this->filterBottleRows($bottles, $branchId);

        $volumes = $this->bottleVolumes($branchId);
        $bottleMap = [];
        $variantLabelMap = [];
        foreach ($bottles as $b) {
            $labelVol = $this->bottles->parseVolume((string) ($b['volume'] ?? ''));
            $volumeKey = $labelVol !== null ? "{$labelVol}ml" : (string) ($b['volume'] ?? '');
            $bottleMap[$volumeKey] = ($bottleMap[$volumeKey] ?? 0) + (int) ($b['quantity'] ?? 0);
            $variantLabelMap[$b['id']] = $this->bottles->variantLabel((string) ($b['variant'] ?? 'plain'), $labelVol ?? 0);
        }

        return view('stock-manager.bottle-stock', [
            'volumes' => $volumes,
            'bottleMap' => $bottleMap,
            'variantLabelMap' => $variantLabelMap,
            'bottleRecords' => collect($bottles)->map(fn($b) => (object) $b),
            'canTransferBottleStock' => $this->scope->canTransferBottleStock($branchId),
            'activeBranchName' => $this->scope->activeBranchName(),
            'inCrossBranch' => $this->scope->inCrossBranchMode(),
        ]);
    }

    public function editBottleStock($id)
    {
        $branchId = auth()->user()->branch_id;

        $stock = $this->supabase->findOne('bottle_stock', [
            'id' => $id,
            'branch_id' => $branchId,
        ]);

        if (!$stock) {
            return back()->withErrors(['error' => 'Bottle stock record not found.']);
        }

        if (!$this->bottleRecordAllowed($stock)) {
            return back()->withErrors(['error' => 'This bottle volume is not available for your branch.']);
        }

        return view('stock-manager.bottle-stock-edit', [
            'record' => (object) $stock,
            'activeBranchName' => $this->scope->activeBranchName(),
        ]);
    }

    public function updateBottleStock(Request $request, $id)
    {
        $branchId = auth()->user()->branch_id;

        $validated = $request->validate([
            'quantity' => 'required|integer|min:0',
            'has_logo' => 'nullable|in:yes,no',
            'logo_color' => 'nullable|in:yellow,black,white',
            'has_box' => 'nullable|in:yes,no',
            'box_color' => 'nullable|in:black,white',
        ]);

        $stock = $this->supabase->findOne('bottle_stock', [
            'id' => $id,
            'branch_id' => $branchId,
        ]);

        if (!$stock) {
            return back()->withErrors(['error' => 'Bottle stock record not found.'])->withInput();
        }

        if (!$this->bottleRecordAllowed($stock)) {
            return back()->withErrors(['error' => 'This bottle volume is not available for your branch.'])->withInput();
        }

        $volume = $this->bottles->parseVolume((string) ($stock['volume'] ?? ''));
        $variant = (string) ($stock['variant'] ?? 'plain');
        // A 100ml (Plastic) row keeps its variety; it has no box or logo.
        if ($variant !== BottleStockService::VARIANT_PLASTIC && ($validated['has_box'] ?? null) !== null) {
            $variant = $this->bottles->variantKey($volume ?? 0, $validated['has_box'], $validated['has_logo'], $validated['logo_color']);
        }

        $data = [
            'quantity' => $validated['quantity'],
            'has_logo' => $validated['has_logo'] ?? null,
            'logo_color' => $validated['logo_color'] ?? null,
            'has_box' => $validated['has_box'] ?? null,
            'box_color' => $validated['box_color'] ?? null,
            'updated_at' => now()->toIso8601String(),
        ];
        if ($this->supabase->tableHasColumn('bottle_stock', 'variant')) {
            $data['variant'] = $variant;
        }

        if (empty($this->supabase->update('bottle_stock', $data, ['id' => $id]))) {
            return back()->withErrors(['error' => 'Could not update the bottle stock record. Please try again.'])->withInput();
        }

        return redirect()->route('stock-manager.bottle-stock')->with('success', 'Bottle stock updated.');
    }

    public function destroyBottleStock($id)
    {
        $branchId = auth()->user()->branch_id;

        $stock = $this->supabase->findOne('bottle_stock', [
            'id' => $id,
            'branch_id' => $branchId,
        ]);

        if (!$stock) {
            return back()->withErrors(['error' => 'Bottle stock record not found.']);
        }

        if (!$this->bottleRecordAllowed($stock)) {
            return back()->withErrors(['error' => 'This bottle volume is not available for your branch.']);
        }

        $this->supabase->delete('bottle_stock', ['id' => $id]);

        (new \App\Services\AuditService())->recordCriticalAction(
            'stock_deleted',
            'bottle_stock_deleted',
            'Bottle Stock Deleted',
            "Bottle stock record deleted (volume {$stock['volume']}, {$stock['quantity']} units).",
            ['bottle_stock_id' => $id, 'volume' => $stock['volume'], 'quantity' => $stock['quantity']],
            'bottle_stock',
            (string) $id,
            ['volume' => $stock['volume'], 'quantity' => $stock['quantity']],
            []
        );

        return redirect()->route('stock-manager.bottle-stock')->with('success', 'Bottle stock record deleted.');
    }

    public function bottleStockIn(Request $request)
    {
        $branchId = auth()->user()->branch_id;

        if ($request->isMethod('post')) {
            $validated = $request->validate([
                'volume' => $this->volumeValidationRule($branchId),
                'quantity' => 'required|integer|min:1',
                'reason' => 'nullable|string|max:255',
                'bottle_type' => 'nullable|in:glass,plastic',
                'has_box' => 'nullable|in:yes,no',
                'has_logo' => 'nullable|in:yes,no',
                'logo_color' => 'nullable|in:yellow,black,white',
            ]);

            $volume = $this->bottles->parseVolume((string) $validated['volume']);
            $hasBox = $hasLogo = $logoColor = null;
            $plastic = ($validated['bottle_type'] ?? null) === 'plastic';

            // 100ml (Plastic): no box, no logo. Kinondoni and Dodoma only.
            if ($plastic) {
                if ($volume !== 100) {
                    return back()->withErrors(['bottle_type' => 'Plastic bottles are only available in 100ml.'])->withInput();
                }
                if (!$this->scope->allowsPlastic100ml($branchId)) {
                    return back()->withErrors(['bottle_type' => 'Plastic 100ml bottles are not available for your branch.'])->withInput();
                }
            } elseif ($volume === 10) {
                // 10ml: fixed With Box + With Logo, no color variation.
                $hasBox = 'yes';
                $hasLogo = 'yes';
                $logoColor = null;
            } elseif ($this->bottles->volumeHasDetails($volume)) {
                // 30/50/100ml: With Box -> (With Logo -> Yellow/Black | No Logo -> Black/White),
                // otherwise Without Box. 6ml and 12ml neglect the details flow.
                $hasBox = $validated['has_box'] ?? null;

                if ($hasBox === 'yes') {
                    $hasLogo = $validated['has_logo'] ?? null;
                    if ($hasLogo !== 'yes' && $hasLogo !== 'no') {
                        return back()->withErrors(['has_logo' => 'Select whether the bottles have a logo.'])->withInput();
                    }

                    $logoColor = $validated['logo_color'] ?? null;
                    $allowedColors = $hasLogo === 'yes' ? ['yellow', 'black'] : ['black', 'white'];
                    if ($logoColor === null || !in_array($logoColor, $allowedColors, true)) {
                        return back()->withErrors([
                            'logo_color' => $hasLogo === 'yes'
                                ? 'Select a logo color (Yellow or Black).'
                                : 'Select a color (Black or White).',
                        ])->withInput();
                    }
                } elseif ($hasBox !== 'no') {
                    return back()->withErrors(['has_box' => 'Select whether the bottles have a box.'])->withInput();
                }
            }

            $variant = $plastic
                ? BottleStockService::VARIANT_PLASTIC
                : $this->bottles->variantKey($volume, $hasBox, $hasLogo, $logoColor);
            $label = $this->bottles->volumeLabel($volume);
            $now = now()->toIso8601String();

            // When the variant column is not yet available, fall back to a
            // single-row-per-volume upsert so stock-in still works while the
            // migration hasn't been run yet.
            $useVariants = $this->supabase->tableHasColumn('bottle_stock', 'variant');

            $stored = false;

            if ($useVariants) {
                $existing = $this->supabase->findOne('bottle_stock', [
                    'branch_id' => $branchId,
                    'volume' => $label,
                    'variant' => $variant,
                ]);

                if ($existing) {
                    $stored = !empty($this->supabase->update('bottle_stock', [
                        'quantity' => ($existing['quantity'] ?? 0) + $validated['quantity'],
                        'has_logo' => $hasLogo,
                        'logo_color' => $logoColor,
                        'has_box' => $hasBox,
                        'updated_at' => $now,
                    ], ['id' => $existing['id']]));
                } else {
                    $stored = $this->supabase->insert('bottle_stock', [
                        'branch_id' => $branchId,
                        'volume' => $label,
                        'variant' => $variant,
                        'quantity' => $validated['quantity'],
                        'has_logo' => $hasLogo,
                        'logo_color' => $logoColor,
                        'has_box' => $hasBox,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]) !== null;
                }
            } else {
                // Fallback: variant column not yet released — single row per volume.
                $existing = $this->supabase->findOne('bottle_stock', [
                    'branch_id' => $branchId,
                    'volume' => $label,
                ]);

                if ($existing) {
                    $stored = !empty($this->supabase->update('bottle_stock', [
                        'quantity' => ($existing['quantity'] ?? 0) + $validated['quantity'],
                        'has_logo' => $hasLogo,
                        'logo_color' => $logoColor,
                        'has_box' => $hasBox,
                        'updated_at' => $now,
                    ], ['id' => $existing['id']]));
                } else {
                    $stored = $this->supabase->insert('bottle_stock', [
                        'branch_id' => $branchId,
                        'volume' => $label,
                        'quantity' => $validated['quantity'],
                        'has_logo' => $hasLogo,
                        'logo_color' => $logoColor,
                        'has_box' => $hasBox,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]) !== null;
                }
            }

            if (!$stored) {
                return back()->withErrors([
                    'error' => 'Could not save bottle stock to the database. Please try again.',
                ])->withInput();
            }

            // Record the movement (variant column may or may not exist yet).
            $movementReason = $validated['reason'] ?? 'Stock in';
            if ($this->bottles->volumeHasDetails($volume)) {
                $movementReason .= ' [' . $this->bottles->variantLabel($variant, $volume) . ']';
            }

            $movement = [
                'branch_id' => $branchId,
                'volume' => $label,
                'type' => 'stock_in',
                'quantity' => $validated['quantity'],
                'reason' => $movementReason,
                'has_logo' => $hasLogo,
                'logo_color' => $logoColor,
                'has_box' => $hasBox,
                'performed_by' => $this->performingUserId(),
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($useVariants) {
                $movement['variant'] = $variant;
            }
            $this->supabase->insert('bottle_stock_movements', $movement);

            if (!$useVariants) {
                session()->flash('warning', 'Variant details recorded in the movement notes but the variant tracking columns are not available yet. Run database/SUPABASE_BOTTLE_VARIANTS.sql in Supabase to activate full variant tracking.');
            }

            return redirect()->route('stock-manager.bottle-stock')->with('success', 'Bottle stock added successfully.');
        }

        $volumes = $this->bottleVolumes($branchId);
        return view('stock-manager.bottle-stock-in', [
            'volumes' => $volumes,
            'plastic100ml' => $this->scope->allowsPlastic100ml($branchId),
        ]);
    }

    public function bottleBroken(Request $request)
    {
        $branchId = auth()->user()->branch_id;

        if ($request->isMethod('post')) {
            $validated = $request->validate([
                'volume' => $this->volumeValidationRule($branchId),
                'quantity' => 'required|integer|min:1',
                'reason' => 'nullable|string|max:255',
                'variant' => 'nullable|string|max:32',
            ]);

            $volume = $this->bottles->parseVolume((string) $validated['volume']);
            $label = $this->bottles->volumeLabel($volume);
            $variant = (string) ($validated['variant'] ?? '');

            $rows = $this->supabase->queryFresh('bottle_stock', [
                'branch_id' => "eq.{$branchId}",
                'volume' => "eq.{$label}",
            ]);

            $target = null;
            foreach ($rows as $row) {
                $rowVariant = (string) ($row['variant'] ?? 'plain');
                if ($variant !== '' && $rowVariant !== $variant) {
                    continue;
                }
                if ((int) ($row['quantity'] ?? 0) >= $validated['quantity']) {
                    $target = $row;
                    break;
                }
            }

            if (!$target) {
                return back()->withErrors(['quantity' => 'Insufficient bottle stock.']);
            }

            $newQty = (int) ($target['quantity'] ?? 0) - $validated['quantity'];
            if (empty($this->supabase->update('bottle_stock', [
                'quantity' => $newQty,
                'updated_at' => now()->toIso8601String(),
            ], ['id' => $target['id']]))) {
                return back()->withErrors(['error' => 'Could not update bottle stock. Please try again.'])->withInput();
            }

            $movement = [
                'branch_id' => $branchId,
                'volume' => $label,
                'type' => 'broken',
                'quantity' => $validated['quantity'],
                'reason' => $validated['reason'] ?? 'Broken bottles',
                'performed_by' => $this->performingUserId(),
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ];
            if ($this->supabase->tableHasColumn('bottle_stock_movements', 'variant')) {
                $movement['variant'] = (string) ($target['variant'] ?? 'plain');
            }
            $this->supabase->insert('bottle_stock_movements', $movement);

            return redirect()->route('stock-manager.bottle-stock')->with('success', 'Broken bottles recorded.');
        }

        $volumes = $this->bottleVolumes($branchId);
        $plastic100ml = $this->scope->allowsPlastic100ml($branchId);
        return view('stock-manager.bottle-broken', [
            'volumes' => $volumes,
            'bottleVariants' => $this->bottles->variantStock($branchId, $this->bottleVolumeNumbers($branchId), $plastic100ml),
            'plastic100ml' => $plastic100ml,
        ]);
    }

    public function bottleMovements(Request $request)
    {
        $branchId = $this->scope->activeBranchId();

        $params = [
            'select' => '*',
            'order' => 'created_at.desc',
            'limit' => 50,
        ];

        if ($request->type) {
            $params['type'] = "eq.{$request->type}";
        }

        if ($request->volume) {
            $params['volume'] = "eq.{$request->volume}";
        }

        $movements = $this->filterBottleRows(
            $this->loadMovementsWithUser('bottle_stock_movements', $branchId, 50, $params),
            $branchId
        );

        $volumes = $this->bottleVolumes($branchId);
        return view('stock-manager.bottle-movements', [
            'movements' => $movements,
            'volumes' => $volumes,
            'activeBranchName' => $this->scope->activeBranchName(),
            'inCrossBranch' => $this->scope->inCrossBranchMode(),
        ]);
    }

    // ========================
    // OIL FRAGRANCE STOCK
    // ========================

    public function oilFragranceStock(Request $request)
    {
        $branchId = $this->scope->activeBranchId();

        $params = $this->scope->branchParams([
            'select' => '*',
            'order' => 'name.asc',
        ]);

        $oils = $this->supabase->query('oil_fragrance_stock', $params);

        // Search by name
        if ($request->search) {
            $search = strtolower($request->search);
            $oils = array_filter($oils, fn($o) => str_contains(strtolower($o['name'] ?? ''), $search));
        }

        $oils = array_values($oils);
        $totalQuantity = array_sum(array_map(fn($o) => $o['quantity'] ?? 0, $oils));

        return view('stock-manager.oil-fragrance-stock', [
            // Each row is a name+volume pair (e.g. Reef 33 500ml and Reef 33
            // 1000ml are separate rows with independent quantities).
            'oils' => collect($oils)->map(fn($o) => (object) $o),
            'totalQuantity' => $totalQuantity,
            'activeBranchName' => $this->scope->activeBranchName(),
            'inCrossBranch' => $this->scope->inCrossBranchMode(),
        ]);
    }

    public function editOilFragranceStock($id)
    {
        $branchId = auth()->user()->branch_id;

        $stock = $this->supabase->findOne('oil_fragrance_stock', [
            'id' => $id,
            'branch_id' => $branchId,
        ]);

        if (!$stock) {
            return back()->withErrors(['error' => 'Oil fragrance stock record not found.']);
        }

        return view('stock-manager.oil-fragrance-stock-edit', [
            'record' => (object) $stock,
            'activeBranchName' => $this->scope->activeBranchName(),
        ]);
    }

    public function updateOilFragranceStock(Request $request, $id)
    {
        $branchId = auth()->user()->branch_id;

        $validated = $request->validate([
            'quantity' => 'required|integer|min:0',
        ]);

        $stock = $this->supabase->findOne('oil_fragrance_stock', [
            'id' => $id,
            'branch_id' => $branchId,
        ]);

        if (!$stock) {
            return back()->withErrors(['error' => 'Oil fragrance stock record not found.'])->withInput();
        }

        $oldQty = $stock['quantity'] ?? 0;
        $newQty = $validated['quantity'];

        $this->supabase->update('oil_fragrance_stock', [
            'quantity' => $newQty,
            'updated_at' => now()->toIso8601String(),
        ], ['id' => $id]);

        if ($newQty != $oldQty) {
            $type = $newQty > $oldQty ? 'stock_in' : 'stock_out';
            $this->supabase->insert('oil_fragrance_movements', [
                'branch_id' => $branchId,
                'name' => $stock['name'],
                'volume' => $stock['volume'] ?? null,
                'type' => $type,
                'quantity' => abs($newQty - $oldQty),
                'reason' => 'Manual adjustment',
                'performed_by' => $this->performingUserId(),
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ]);
        }

        return redirect()->route('stock-manager.oil-fragrance')->with('success', 'Oil fragrance stock updated.');
    }

    public function destroyOilFragranceStock($id)
    {
        $branchId = auth()->user()->branch_id;

        $stock = $this->supabase->findOne('oil_fragrance_stock', [
            'id' => $id,
            'branch_id' => $branchId,
        ]);

        if (!$stock) {
            return back()->withErrors(['error' => 'Oil fragrance stock record not found.']);
        }

        $this->supabase->delete('oil_fragrance_stock', ['id' => $id]);

        (new \App\Services\AuditService())->recordCriticalAction(
            'stock_deleted',
            'oil_fragrance_stock_deleted',
            'Oil Fragrance Stock Deleted',
            "Oil fragrance stock record deleted (name {$stock['name']}, {$stock['quantity']} units).",
            ['oil_fragrance_stock_id' => $id, 'name' => $stock['name'], 'quantity' => $stock['quantity']],
            'oil_fragrance_stock',
            (string) $id,
            ['name' => $stock['name'], 'quantity' => $stock['quantity']],
            []
        );

        return redirect()->route('stock-manager.oil-fragrance')->with('success', 'Oil fragrance stock record deleted.');
    }

    public function oilFragranceStockIn(Request $request)
    {
        $branchId = auth()->user()->branch_id;

        // Load oil fragrance products for the dropdown.
        $oilProducts = $this->supabase->query('products', [
            'is_active' => 'eq.true',
            'category' => 'eq.Oil Fragrance',
            'select' => 'id,name,brand',
            'order' => 'name.asc',
            'limit' => 200,
        ]);
        $oilProducts = collect($oilProducts)->map(fn($p) => (object) $p);

        if ($request->isMethod('post')) {
            $validated = $request->validate([
                'product_id' => 'required',
                'quantity' => 'required|integer|min:1',
                'bottle_volume' => 'required|integer|in:500,1000',
                'reason' => 'nullable|string|max:255',
            ]);

            $productId = $validated['product_id'];

            // Confirm the selected product is still an oil fragrance.
            // SupabaseService::findOne fails when multiple filters are combined,
            // so we fetch by id first then verify the category in PHP.
            $product = $this->supabase->findOne('products', [
                'id' => $productId,
            ]);

            if (!$product || ($product['category'] ?? '') !== 'Oil Fragrance') {
                return back()->withErrors(['product_id' => 'Selected product is not available or is not an Oil Fragrance.'])->withInput();
            }

            $name = $product['name'];
            $bottleVolume = (int) $validated['bottle_volume'];
            $volumeLabel = $bottleVolume === 500 ? '500ml' : '1000ml';

            // Stock is tracked PER VOLUME: "Reef 33" can hold independent counts
            // for 500ml and 1000ml bottles. Find this name+volume row only.
            $existing = $this->supabase->findOne('oil_fragrance_stock', [
                'branch_id' => $branchId,
                'name' => $name,
                'volume' => $bottleVolume,
            ]);

            if ($existing) {
                $newQty = ($existing['quantity'] ?? 0) + $validated['quantity'];
                $this->supabase->update('oil_fragrance_stock', [
                    'quantity' => $newQty,
                    'volume' => $bottleVolume,
                    'updated_at' => now()->toIso8601String(),
                ], ['id' => $existing['id']]);
            } else {
                $this->supabase->insert('oil_fragrance_stock', [
                    'branch_id' => $branchId,
                    'name' => $name,
                    'volume' => $bottleVolume,
                    'quantity' => $validated['quantity'],
                    'created_at' => now()->toIso8601String(),
                    'updated_at' => now()->toIso8601String(),
                ]);
            }

            $this->supabase->insert('oil_fragrance_movements', [
                'branch_id' => $branchId,
                'name' => $name,
                'volume' => $bottleVolume,
                'type' => 'stock_in',
                'quantity' => $validated['quantity'],
                'reason' => ($validated['reason'] ?? 'Stock in') . " [{$volumeLabel}]",
                'performed_by' => $this->performingUserId(),
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ]);

            return redirect()->route('stock-manager.oil-fragrance')->with('success', 'Oil fragrance stock added.');
        }

        // Optional prefill when arriving from the stock list "+ Add" button.
        $selectedProduct = null;
        $preselectVolume = $request->query('volume');
        $preselectName = $request->query('name');
        if ($preselectName) {
            $selectedProduct = $oilProducts->firstWhere('name', $preselectName);
            if (!$selectedProduct) {
                $byName = $this->supabase->findOne('products', ['name' => $preselectName]);
                if ($byName && ($byName['category'] ?? '') === 'Oil Fragrance') {
                    $selectedProduct = (object) $byName;
                    $oilProducts = $oilProducts->push($selectedProduct)->unique('id')->sortBy('name')->values();
                }
            }
        }

        return view('stock-manager.oil-fragrance-stock-in', [
            'oilProducts' => $oilProducts,
            'selectedProduct' => $selectedProduct,
            'preselectVolume' => in_array($preselectVolume, ['500', '1000'], true) ? $preselectVolume : null,
        ]);
    }

    public function oilFragranceStockOut(Request $request)
    {
        $branchId = auth()->user()->branch_id;

        // Current oil stock quantities per name+volume (tracked separately).
        $stockByProduct = [];
        $stockByProductVolume = [];
        $stocks = $this->supabase->query('oil_fragrance_stock', [
            'branch_id' => "eq.{$branchId}",
            'select' => 'name,volume,quantity',
            'order' => 'name.asc',
        ]);
        foreach ($stocks as $s) {
            $stockByProduct[$s['name']] = ($stockByProduct[$s['name']] ?? 0) + (int) ($s['quantity'] ?? 0);
            $stockByProductVolume[$s['name'] . '_' . ($s['volume'] ?? 0)] = (int) ($s['quantity'] ?? 0);
        }

        // Load oil fragrance products for the dropdown (mirrors stock-in), but only
        // include products that currently have stock available to use.
        $oilProducts = collect($this->supabase->query('products', [
            'is_active' => 'eq.true',
            'category' => 'eq.Oil Fragrance',
            'select' => 'id,name,brand',
            'order' => 'name.asc',
            'limit' => 200,
        ]))
            ->filter(fn($p) => ($stockByProduct[$p['name'] ?? ''] ?? 0) > 0)
            ->map(fn($p) => (object) $p);

        if ($request->isMethod('post')) {
            $validated = $request->validate([
                'product_id' => 'required',
                'quantity' => 'required|integer|min:1',
                'bottle_volume' => 'required|integer|in:500,1000',
                'reason' => 'nullable|string|max:255',
            ]);

            $productId = $validated['product_id'];

            // Confirm the selected product is still an oil fragrance.
            $product = $this->supabase->findOne('products', [
                'id' => $productId,
            ]);

            if (!$product || ($product['category'] ?? '') !== 'Oil Fragrance') {
                return back()->withErrors(['product_id' => 'Selected product is not available or is not an Oil Fragrance.'])->withInput();
            }

            $name = $product['name'];
            $bottleVolume = (int) $validated['bottle_volume'];
            $volumeLabel = $bottleVolume === 500 ? '500ml' : '1000ml';

            // Deduct ONLY from this name+volume row — a 1000ml stock-out must
            // never touch the 500ml count (and vice versa).
            $existing = $this->supabase->findOne('oil_fragrance_stock', [
                'branch_id' => $branchId,
                'name' => $name,
                'volume' => $bottleVolume,
            ]);

            $availableForVolume = (int) ($existing['quantity'] ?? 0);
            if (!$existing || $availableForVolume < $validated['quantity']) {
                return back()->withErrors([
                    'quantity' => "Insufficient {$volumeLabel} stock for {$name}. Available: {$availableForVolume} bottle(s).",
                ])->withInput();
            }

            $newQty = $availableForVolume - $validated['quantity'];
            $this->supabase->update('oil_fragrance_stock', [
                'quantity' => $newQty,
                'updated_at' => now()->toIso8601String(),
            ], ['id' => $existing['id']]);

            $this->supabase->insert('oil_fragrance_movements', [
                'branch_id' => $branchId,
                'name' => $name,
                'volume' => $bottleVolume,
                'type' => 'stock_out',
                'quantity' => $validated['quantity'],
                'reason' => ($validated['reason'] ?? 'Used for production') . " [{$volumeLabel}]",
                'performed_by' => $this->performingUserId(),
                'created_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
            ]);

            return redirect()->route('stock-manager.oil-fragrance')->with('success', 'Oil fragrance stock out recorded.');
        }

        return view('stock-manager.oil-fragrance-stock-out', [
            'oilProducts' => $oilProducts,
            'stockByProduct' => $stockByProduct,
            'stockByProductVolume' => $stockByProductVolume,
        ]);
    }

    public function oilFragranceMovements(Request $request)
    {
        $branchId = $this->scope->activeBranchId();

        $params = [
            'select' => '*',
            'order' => 'created_at.desc',
            'limit' => 50,
        ];

        if ($request->type) {
            $params['type'] = "eq.{$request->type}";
        }

        $movements = $this->loadMovementsWithUser('oil_fragrance_movements', $branchId, 50, $params);

        return view('stock-manager.oil-fragrance-movements', [
            'movements' => $movements,
            'activeBranchName' => $this->scope->activeBranchName(),
            'inCrossBranch' => $this->scope->inCrossBranchMode(),
        ]);
    }
}
