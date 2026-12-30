<?php

namespace App\Services;

/**
 * Per-product bottle variety stock.
 *
 * Oil fragrance products are bottled into small bottles of specific
 * volumes and varieties (box / logo / color). branch_stock holds one
 * total quantity per product, while branch_stock_varieties holds the
 * breakdown per (branch, product, volume, variant) recorded at
 * stock-in — e.g. how many "Test perfume" units exist as 50ml
 * With Box · With Logo · Yellow.
 */
class ProductVarietyStockService
{
    public function __construct(private SupabaseService $supabase)
    {
    }

    /**
     * Read the variety breakdown for one product at a branch.
     * Returns [volume => [variant => quantity]] (only quantities > 0).
     */
    public function stockFor(int $branchId, int $productId, bool $fresh = false): array
    {
        $rows = $this->mapRows($this->fetch($branchId, $fresh));

        return $rows[$productId] ?? [];
    }

    /**
     * Variety breakdown for many products at once.
     * Returns [product_id => [volume => [variant => quantity]]].
     */
    public function stockForProducts(int $branchId, array $productIds, bool $fresh = false): array
    {
        $rows = $this->mapRows($this->fetch($branchId, $fresh));
        $result = [];
        foreach (array_unique(array_map('intval', $productIds)) as $pid) {
            if ($pid > 0 && isset($rows[$pid])) {
                $result[$pid] = $rows[$pid];
            }
        }
        return $result;
    }

    /**
     * Pre-formatted per-product variety picker data for sale/transfer
     * forms: [product_id => [ ['volume' => 50, 'label' => '50ml',
     * 'variants' => [['key' => ..., 'label' => ..., 'available' => N]], ...], ...]]
     * Only volumes and varieties with stock > 0 are included.
     */
    public function bucketsForProducts(int $branchId, array $productIds): array
    {
        $rows = $this->fetch($branchId, false);
        $stock = $this->mapRows($rows);
        $priceMap = $this->mapPrices($rows);
        $costMap = $this->mapCosts($rows);
        $bottles = new BottleStockService($this->supabase);

        $result = [];
        foreach (array_unique(array_map('intval', $productIds)) as $pid) {
            if ($pid <= 0 || !isset($stock[$pid])) {
                continue;
            }
            $pidVarieties = $stock[$pid];
            $volumes = [];
            foreach ($pidVarieties as $v => $variantsInStock) {
                if (array_sum($variantsInStock) <= 0) {
                    continue; // This product has none of this volume.
                }
                $variants = [];
                $volumePrices = $priceMap[$pid][(int) $v] ?? [];
                // Standard buckets first, then any bucket the branch stored
                // outside the list (e.g. 100ml Plastic at Kinondoni/Dodoma).
                $bucketKeys = $bottles->variantBuckets((int) $v);
                foreach (array_keys($variantsInStock) as $storedKey) {
                    if (!in_array($storedKey, $bucketKeys, true)) {
                        $bucketKeys[] = $storedKey;
                    }
                }
                foreach ($bucketKeys as $key) {
                    $qty = (int) ($variantsInStock[$key] ?? 0);
                    if ($qty <= 0) {
                        continue; // Variety has no stock.
                    }
                    $price = (float) ($volumePrices[$key] ?? 0);
                    if ($price <= 0) {
                        $price = $this->firstPrice($bottles, (int) $v, $volumePrices);
                    }
                    if ($price <= 0) {
                        foreach (($priceMap[$pid] ?? []) as $otherVolumePrices) {
                            $price = $this->firstPrice($bottles, (int) $v, $otherVolumePrices);
                            if ($price > 0) {
                                break;
                            }
                        }
                    }
                    $variants[] = [
                        'key' => $key,
                        'label' => $bottles->variantLabel($key, (int) $v),
                        'available' => $qty,
                        'price' => $price,
                        'buying_cost' => (float) ($costMap[$pid][(int) $v][$key] ?? 0),
                    ];
                }
                if (empty($variants)) {
                    continue;
                }
                $volumes[] = [
                    'volume' => (int) $v,
                    'label' => $bottles->volumeLabel((int) $v),
                    'variants' => $variants,
                ];
            }
            usort($volumes, fn ($a, $b) => $a['volume'] <=> $b['volume']);
            if (empty($volumes)) {
                continue;
            }
            $result[(string) $pid] = $volumes;
        }
        return $result;
    }

    /**
     * Customer-facing bottling options: ONE ENTRY PER VOLUME.
     *
     * The box/logo/colour of a bottling decides what the branch packs, never
     * what the customer pays — every 50ml of a product sells for the same
     * money — so a customer is only ever asked for a volume. Availability is
     * the sum of that volume's packaging buckets, which is exactly what the
     * branch can hand over.
     *
     * Returns [product_id => [['volume' => 50, 'label' => '50ml',
     * 'available' => 7, 'price' => 45000.0], ...]] ordered by volume, with
     * only volumes that hold stock. `price` is 0 when no bucket carries one,
     * so callers fall back to the product's branch price.
     */
    public function volumeBucketsForProducts(int $branchId, array $productIds): array
    {
        $rows = $this->fetch($branchId, false);
        $stock = $this->mapRows($rows);
        $prices = $this->mapPrices($rows);
        $bottles = new BottleStockService($this->supabase);

        $result = [];
        foreach (array_unique(array_map('intval', $productIds)) as $pid) {
            if ($pid <= 0 || empty($stock[$pid])) {
                continue;
            }

            $volumes = [];
            foreach ($stock[$pid] as $volume => $variantsInStock) {
                $available = array_sum($variantsInStock);
                if ($available <= 0) {
                    continue;
                }
                $volume = (int) $volume;
                $volumes[] = [
                    'volume' => $volume,
                    'label' => $bottles->volumeLabel($volume),
                    'available' => $available,
                    'price' => $this->firstPrice($bottles, $volume, $prices[$pid][$volume] ?? []),
                ];
            }

            usort($volumes, fn ($a, $b) => $a['volume'] <=> $b['volume']);
            if (!empty($volumes)) {
                $result[(string) $pid] = $volumes;
            }
        }

        return $result;
    }

    /**
     * Customer-facing sizes for products stocked anywhere in the company.
     *
     * The customer no longer picks a branch: a product on any shelf is offered
     * as Available, and the order is routed to Mikocheni HQ. Sizes from every
     * branch are therefore merged into one volume list. Quantities are summed
     * per volume and the first recorded price is used — neither reveals where
     * the units came from.
     *
     * Returns [product_id => [['volume' => 50, 'label' => '50ml',
     * 'available' => 7, 'price' => 45000.0], ...]].
     */
    public function volumeBucketsAcrossBranches(array $productIds): array
    {
        $rows = $this->fetchForProducts($productIds);
        $stock = $this->mapRows($rows);
        $prices = $this->mapPrices($rows);
        $bottles = new BottleStockService($this->supabase);

        $result = [];
        foreach (array_unique(array_map('intval', $productIds)) as $pid) {
            if ($pid <= 0 || empty($stock[$pid])) {
                continue;
            }

            $volumes = [];
            foreach ($stock[$pid] as $volume => $variantsInStock) {
                $available = array_sum($variantsInStock);
                if ($available <= 0) {
                    continue;
                }
                $volume = (int) $volume;
                $volumes[] = [
                    'volume' => $volume,
                    'label' => $bottles->volumeLabel($volume),
                    'available' => $available,
                    'price' => $this->firstPrice($bottles, $volume, $prices[$pid][$volume] ?? []),
                ];
            }

            usort($volumes, fn ($a, $b) => $a['volume'] <=> $b['volume']);
            if ($volumes !== []) {
                $result[(string) $pid] = $volumes;
            }
        }

        return $result;
    }

    /**
     * Per-product variety stock across every branch, for validating an order
     * that is assigned to HQ but may be fulfilled from any shelf.
     */
    public function stockForProductsAcrossBranches(array $productIds): array
    {
        $stock = $this->mapRows($this->fetchForProducts($productIds));

        return array_intersect_key(
            $stock,
            array_flip(array_map('intval', $productIds))
        );
    }

    /**
     * Per-product variety prices across every branch.
     */
    public function pricesForProductsAcrossBranches(array $productIds): array
    {
        $prices = $this->mapPrices($this->fetchForProducts($productIds));

        return array_intersect_key(
            $prices,
            array_flip(array_map('intval', $productIds))
        );
    }

    /**
     * Pick a packaging for a size-only order from every branch at once.
     *
     * The branch is deliberately absent from the answer: the customer sees one
     * company-wide catalogue, and HQ receives the order regardless of which
     * shelf currently holds the chosen size.
     */
    public function resolveVariantForVolumeAcrossBranches(int $productId, int $volume): ?array
    {
        if ($productId <= 0 || $volume <= 0) {
            return null;
        }

        $rows = array_values(array_filter(
            $this->fetchForProducts([$productId]),
            fn ($row) => (int) ($row['volume'] ?? 0) === $volume
        ));

        $bottles = new BottleStockService($this->supabase);
        $rank = array_flip($bottles->variantBuckets($volume));

        $available = 0;
        $prices = [];
        $best = null;

        foreach ($rows as $row) {
            $key = (string) ($row['variant'] ?? BottleStockService::VARIANT_PLAIN);
            $prices[$key] = (float) ($row['selling_price'] ?? 0);

            $quantity = (int) ($row['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }
            $available += $quantity;

            if ($best === null
                || $quantity > $best['quantity']
                || ($quantity === $best['quantity'] && ($rank[$key] ?? 99) < ($rank[$best['variant']] ?? 99))) {
                $best = ['variant' => $key, 'quantity' => $quantity];
            }
        }

        if ($best === null || $available <= 0) {
            return null;
        }

        $price = $this->firstPrice($bottles, $volume, [$best['variant'] => $prices[$best['variant']] ?? 0])
            ?: $this->firstPrice($bottles, $volume, $prices);

        return [
            'variant' => $best['variant'],
            'available' => $available,
            'price' => $price,
        ];
    }

    /**
     * Which packaging a volume-only order is packed from.
     *
     * The customer picks a size and the branch picks the packaging, so the
     * order needs the bucket that is easiest to fulfil: the one holding the
     * most of that volume, with the canonical variant order breaking ties.
     *
     * Returns ['variant' => key, 'available' => units, 'price' => float]
     * where `available` is the volume's WHOLE stock (a branch can pack the
     * same size from any of its buckets), or null when the product has none
     * of that volume. `price` is 0 when no bucket carries one.
     */
    public function resolveVariantForVolume(int $branchId, int $productId, int $volume): ?array
    {
        if ($volume <= 0) {
            return null;
        }

        $rows = $this->supabase->queryFresh('branch_stock_varieties', [
            'select' => 'variant,quantity,selling_price',
            'branch_id' => "eq.{$branchId}",
            'product_id' => "eq.{$productId}",
            'volume' => "eq.{$volume}",
        ]);

        $bottles = new BottleStockService($this->supabase);
        $rank = array_flip($bottles->variantBuckets($volume));

        $available = 0;
        $prices = [];
        $best = null;

        foreach ($rows as $row) {
            $key = (string) ($row['variant'] ?? BottleStockService::VARIANT_PLAIN);
            $prices[$key] = (float) ($row['selling_price'] ?? 0);

            $quantity = (int) ($row['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }
            $available += $quantity;

            if ($best === null
                || $quantity > $best['quantity']
                || ($quantity === $best['quantity'] && ($rank[$key] ?? 99) < ($rank[$best['variant']] ?? 99))) {
                $best = ['variant' => $key, 'quantity' => $quantity];
            }
        }

        if ($best === null || $available <= 0) {
            return null;
        }

        // Every packaging of one volume shares its price, so the packing
        // bucket's price is the volume's price; any bucket will do as a
        // fallback for a row that was saved without one.
        $price = $this->firstPrice($bottles, $volume, [$best['variant'] => $prices[$best['variant']] ?? 0])
            ?: $this->firstPrice($bottles, $volume, $prices);

        return [
            'variant' => $best['variant'],
            'available' => $available,
            'price' => $price,
        ];
    }

    /**
     * "50ml" — the only choice a customer is shown, and the label order
     * tracking prints back to them.
     */
    public function volumeLabel(int $volume): string
    {
        return (new BottleStockService($this->supabase))->volumeLabel($volume);
    }

    /**
     * The price a volume sells for: the first packaging bucket that carries
     * one, read in the canonical variant order so the same volume always
     * reports the same number.
     */
    private function firstPrice(BottleStockService $bottles, int $volume, array $variantPrices): float
    {
        foreach ($bottles->variantBuckets($volume) as $key) {
            $price = (float) ($variantPrices[$key] ?? 0);
            if ($price > 0) {
                return $price;
            }
        }

        // A bucket outside the canonical list (older data) still counts.
        foreach ($variantPrices as $price) {
            if ((float) $price > 0) {
                return (float) $price;
            }
        }

        return 0.0;
    }

    /**
     * Flat list of the variety buckets that actually hold stock, each with
     * its own id, quantity, selling price and display label. Stock and sale
     * pages list these as independent product lines named
     * "Product - 50ml With Box · With Logo · Yellow".
     *
     * Returns [[id, product_id, volume, variant, quantity, selling_price,
     * label], ...] ordered by product, then volume, then the canonical
     * variant order.
     */
    public function listForProducts(int $branchId, array $productIds): array
    {
        $wanted = array_flip(array_map('intval', $productIds));
        if (empty($wanted)) {
            return [];
        }

        $bottles = new BottleStockService($this->supabase);
        $variantOrder = [];
        foreach (BottleStockService::VOLUMES as $v) {
            foreach ($bottles->variantBuckets($v) as $i => $key) {
                $variantOrder[$v . '|' . $key] = $i;
            }
        }

        $result = [];
        foreach ($this->fetchRows($branchId) as $r) {
            $pid = (int) ($r['product_id'] ?? 0);
            $volume = (int) ($r['volume'] ?? 0);
            if ($pid <= 0 || $volume <= 0 || !isset($wanted[$pid])) {
                continue;
            }
            $quantity = (int) ($r['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue; // an empty bucket is not a product line
            }
            $variant = (string) ($r['variant'] ?? BottleStockService::VARIANT_PLAIN);
            $result[] = [
                'id' => (int) ($r['id'] ?? 0),
                'product_id' => $pid,
                'volume' => $volume,
                'variant' => $variant,
                'quantity' => $quantity,
                'selling_price' => (float) ($r['selling_price'] ?? 0),
                'buying_cost' => (float) ($r['buying_cost'] ?? 0),
                'label' => $this->pickLabel($volume, $variant),
            ];
        }

        usort($result, function ($a, $b) use ($variantOrder) {
            return [$a['product_id'], $a['volume'], $variantOrder[$a['volume'] . '|' . $a['variant']] ?? 99]
                <=> [$b['product_id'], $b['volume'], $variantOrder[$b['volume'] . '|' . $b['variant']] ?? 99];
        });

        return $result;
    }

    /**
     * One variety bucket by id, scoped to the branch so a manager can never
     * reach another branch's stock. Null when it does not belong here.
     */
    public function findRow(int $branchId, int $varietyId): ?array
    {
        $rows = $this->supabase->query('branch_stock_varieties', [
            'select' => 'id,product_id,volume,variant,quantity,selling_price,buying_cost',
            'id' => "eq.{$varietyId}",
            'branch_id' => "eq.{$branchId}",
            'limit' => 1,
        ]);

        return $rows[0] ?? null;
    }

    /**
     * Set one bucket's quantity, selling price, and buying cost.
     * Null/zero price leaves the price be; null cost leaves it be.
     */
    public function updateRow(int $varietyId, int $quantity, ?float $price = null, ?float $buyingCost = null): void
    {
        $update = [
            'quantity' => max($quantity, 0),
            'updated_at' => now()->toIso8601String(),
        ];
        if ($price !== null && $price > 0) {
            $update['selling_price'] = round($price, 2);
        }
        if ($buyingCost !== null && $buyingCost >= 0) {
            $update['buying_cost'] = round($buyingCost, 2);
        }
        $this->supabase->update('branch_stock_varieties', $update, ['id' => $varietyId]);
    }

    /**
     * Remove one variety bucket. The product's aggregate branch_stock row
     * is the caller's to adjust — see syncAggregateQuantity().
     */
    public function deleteRow(int $varietyId): void
    {
        $this->supabase->delete('branch_stock_varieties', ['id' => $varietyId]);
    }

    /**
     * Move the product's aggregate branch_stock quantity by $delta so it
     * keeps matching the sum of its variety buckets. Sales already deduct
     * both, so editing one side has to move the other.
     */
    public function syncAggregateQuantity(int $branchId, int $productId, int $delta): void
    {
        if ($delta === 0) {
            return;
        }
        $stock = $this->supabase->findOne('branch_stock', [
            'branch_id' => $branchId,
            'product_id' => $productId,
        ]);
        if (!$stock) {
            return;
        }
        $this->supabase->update('branch_stock', [
            'quantity' => max(((int) ($stock['quantity'] ?? 0)) + $delta, 0),
            'updated_at' => now()->toIso8601String(),
        ], ['id' => $stock['id']]);
    }

    /**
     * Whether the product has any variety records at the branch —
     * products stocked in before variety tracking have none and may
     * be sold/transferred without picking a variety.
     */
    public function hasRecords(int $branchId, int $productId, bool $fresh = false): bool
    {
        return !empty($this->stockFor($branchId, $productId, $fresh));
    }

    /**
     * Total units recorded for the product across all varieties.
     */
    public function totalFor(int $branchId, int $productId, bool $fresh = false): int
    {
        $total = 0;
        foreach ($this->stockFor($branchId, $productId, $fresh) as $variants) {
            $total += array_sum($variants);
        }
        return $total;
    }

    /**
     * Increment (positive) or decrement (negative) the matching
     * variety bucket. Creates the row when incrementing from nothing.
     * $unitPrice (when > 0) sets the per-variety selling price, and
     * $buyingCost (when >= 0) sets the per-variety unit cost so each
     * variety keeps its own cost.
     */
    public function adjust(int $branchId, int $productId, int $volume, string $variant, int $delta, ?float $unitPrice = null, ?float $buyingCost = null): void
    {
        if ($delta === 0 || $volume <= 0 || $variant === '') {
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
                'quantity' => max(((int) ($existing['quantity'] ?? 0)) + $delta, 0),
                'updated_at' => now()->toIso8601String(),
            ];
            if ($price !== null) {
                $update['selling_price'] = $price;
            }
            if ($cost !== null) {
                $update['buying_cost'] = $cost;
            }
            $this->supabase->update('branch_stock_varieties', $update, ['id' => $existing['id']]);
        } elseif ($delta > 0) {
            $row = [
                'branch_id' => $branchId,
                'product_id' => $productId,
                'volume' => $volume,
                'variant' => $variant,
                'quantity' => $delta,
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

    /**
     * Sum of the picked variety across a cart of lines for one
     * product ([['volume' => .., 'variant' => ..], ..]). Used to
     * validate combined quantities before deducting.
     */
    public function availableForPicks(int $branchId, int $productId, array $picks): array
    {
        $stock = $this->stockFor($branchId, $productId, true);
        $errors = [];
        $needed = [];

        foreach ($picks as $pick) {
            $key = ((int) ($pick['volume'] ?? 0)) . '|' . (string) ($pick['variant'] ?? '');
            $needed[$key] = ($needed[$key] ?? 0) + (int) ($pick['quantity'] ?? 0);
        }

        foreach ($needed as $key => $qty) {
            [$volume, $variant] = explode('|', $key);
            $available = (int) ($stock[(int) $volume][$variant] ?? 0);
            if ($qty > $available) {
                $errors[] = "only {$available} in stock";
            }
        }

        return $errors;
    }

    /**
     * Per-product price breakdown for stock pages:
     * [product_id => [volume => [variant => selling_price]]].
     */
    public function pricesForProducts(int $branchId, array $productIds): array
    {
        $prices = $this->mapPrices($this->fetch($branchId, false));
        $result = [];
        foreach (array_unique(array_map('intval', $productIds)) as $pid) {
            if ($pid > 0 && isset($prices[$pid])) {
                $result[$pid] = $prices[$pid];
            }
        }
        return $result;
    }

    /**
     * Selling price for the product's exact variety bucket (0 when the
     * bucket has no recorded price). Used to default the sale price —
     * e.g. Reef 33 50ml can be priced differently from 30ml.
     */
    public function priceFor(int $branchId, int $productId, int $volume, string $variant, bool $fresh = false): float
    {
        $rows = $this->supabase->query('branch_stock_varieties', [
            'select' => 'selling_price',
            'branch_id' => "eq.{$branchId}",
            'product_id' => "eq.{$productId}",
            'volume' => "eq.{$volume}",
            'variant' => "eq.{$variant}",
            'limit' => 1,
        ]);

        return (float) ($rows[0]['selling_price'] ?? 0);
    }

    /**
     * Unit cost for the product's exact variety bucket.
     */
    public function costFor(int $branchId, int $productId, int $volume, string $variant, bool $fresh = false): float
    {
        $params = [
            'select' => 'buying_cost',
            'branch_id' => "eq.{$branchId}",
            'product_id' => "eq.{$productId}",
            'volume' => "eq.{$volume}",
            'variant' => "eq.{$variant}",
            'limit' => 1,
        ];

        try {
            $rows = $fresh
                ? $this->supabase->queryFresh('branch_stock_varieties', $params)
                : $this->supabase->query('branch_stock_varieties', $params);
        } catch (\Throwable $e) {
            return 0.0;
        }

        return (float) ($rows[0]['buying_cost'] ?? 0);
    }

    private function fetch(int $branchId, bool $fresh): array
    {
        $params = [
            'select' => 'product_id,volume,variant,quantity,selling_price,buying_cost',
            'branch_id' => "eq.{$branchId}",
        ];

        try {
            return $fresh ? $this->supabase->queryFresh('branch_stock_varieties', $params) : $this->supabase->query('branch_stock_varieties', $params);
        } catch (\Throwable $e) {
            $params['select'] = 'product_id,volume,variant,quantity,selling_price';
            return $fresh ? $this->supabase->queryFresh('branch_stock_varieties', $params) : $this->supabase->query('branch_stock_varieties', $params);
        }
    }

    /**
     * Variety rows for a set of products, regardless of branch.
     *
     * PostgREST handles the `in.` filter; the local filter keeps fakes and any
     * backend that ignores it honest, so one product's data never leaks into
     * another's answer.
     */
    private function fetchForProducts(array $productIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        if ($ids === []) {
            return [];
        }

        $params = [
            'select' => 'branch_id,product_id,volume,variant,quantity,selling_price,buying_cost',
            'product_id' => 'in.(' . implode(',', $ids) . ')',
        ];

        try {
            $rows = $this->supabase->query('branch_stock_varieties', $params);
        } catch (\Throwable $e) {
            $params['select'] = 'branch_id,product_id,volume,variant,quantity,selling_price';
            $rows = $this->supabase->query('branch_stock_varieties', $params);
        }

        return array_values(array_filter(
            $rows,
            fn ($row) => in_array((int) ($row['product_id'] ?? 0), $ids, true)
        ));
    }

    /**
     * Raw rows including the primary key, for the stock page's per-variety
     * edit and delete actions.
     */
    private function fetchRows(int $branchId): array
    {
        $params = [
            'select' => 'id,product_id,volume,variant,quantity,selling_price,buying_cost',
            'branch_id' => "eq.{$branchId}",
        ];

        try {
            return $this->supabase->query('branch_stock_varieties', $params);
        } catch (\Throwable $e) {
            $params['select'] = 'id,product_id,volume,variant,quantity,selling_price';
            return $this->supabase->query('branch_stock_varieties', $params);
        }
    }

    private function mapRows(array $rows): array
    {
        $map = [];
        foreach ($rows as $r) {
            $pid = (int) ($r['product_id'] ?? 0);
            $volume = (int) ($r['volume'] ?? 0);
            if ($pid <= 0 || $volume <= 0) {
                continue;
            }
            $variant = (string) ($r['variant'] ?? BottleStockService::VARIANT_PLAIN);
            $qty = (int) ($r['quantity'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $map[$pid][$volume][$variant] = ($map[$pid][$volume][$variant] ?? 0) + $qty;
        }
        return $map;
    }

    /**
     * [product_id => [volume => [variant => selling_price]]] from raw rows.
     */
    private function mapPrices(array $rows): array
    {
        $map = [];
        foreach ($rows as $r) {
            $pid = (int) ($r['product_id'] ?? 0);
            $volume = (int) ($r['volume'] ?? 0);
            if ($pid <= 0 || $volume <= 0) {
                continue;
            }
            $variant = (string) ($r['variant'] ?? BottleStockService::VARIANT_PLAIN);
            $map[$pid][$volume][$variant] = (float) ($r['selling_price'] ?? 0);
        }
        return $map;
    }

    /**
     * [product_id => [volume => [variant => buying_cost]]] from raw rows.
     */
    private function mapCosts(array $rows): array
    {
        $map = [];
        foreach ($rows as $r) {
            $pid = (int) ($r['product_id'] ?? 0);
            $volume = (int) ($r['volume'] ?? 0);
            if ($pid <= 0 || $volume <= 0) {
                continue;
            }
            $variant = (string) ($r['variant'] ?? BottleStockService::VARIANT_PLAIN);
            $map[$pid][$volume][$variant] = (float) ($r['buying_cost'] ?? 0);
        }
        return $map;
    }

    /**
     * Per-product unit cost breakdown for stock pages.
     */
    public function costsForProducts(int $branchId, array $productIds): array
    {
        $costs = $this->mapCosts($this->fetch($branchId, false));
        $result = [];
        foreach (array_unique(array_map('intval', $productIds)) as $pid) {
            if ($pid > 0 && isset($costs[$pid])) {
                $result[$pid] = $costs[$pid];
            }
        }
        return $result;
    }

    /**
     * Human label for a bottling, e.g. "50ml With Box · With Logo · Yellow".
     */
    public function pickLabel(int $volume, string $variant): string
    {
        $bottles = new BottleStockService($this->supabase);
        $label = $bottles->volumeLabel($volume);
        if ($variant !== '') {
            $label .= ' ' . $bottles->variantLabel($variant, $volume);
        }
        return $label;
    }
}
