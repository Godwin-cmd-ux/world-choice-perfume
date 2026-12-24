<?php

namespace App\Http\Controllers\Concerns;

use App\Services\AuditService;
use App\Services\BottleStockService;
use App\Services\ProductVarietyStockService;
use App\Services\SupabaseService;
use App\Support\BusinessDay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Correction of a completed sale inside its 24-hour window.
 *
 * A sale is a completed transaction once it is paid. Once it is paid, it can
 * still be put right for 24 hours from the moment it was recorded; after that
 * the receipt is part of the closed books.
 *
 * Changing a line quantity also moves the goods it represents: a reduction
 * returns stock and an increase takes more stock out. Empty bottles live in
 * their own buckets, so they are returned to / taken from the exact bucket
 * recorded on the original sale movement. Deleting a sale reverses every line
 * in the same way. Every edit and delete is recorded in the audit trail, the
 * super-admin notification feed and the branch admins' own notification inbox.
 */
trait HandlesSaleCorrections
{
    /** Branch id / seller id limits that mirror the sales list on screen. */
    abstract protected function saleCorrectionScope(): array;

    /** Index, edit, update and destroy route names plus the layout to extend. */
    abstract protected function saleCorrectionRoutes(): array;

    public function editSale($saleId)
    {
        $sale = $this->loadSaleForCorrection($saleId);
        if (!$sale) {
            abort(404);
        }

        $this->assertSaleIsCorrectable($sale);

        $supabase = new SupabaseService();
        $customers = collect($supabase->query('customers', [
            'select' => 'id,name,phone',
            'order' => 'name.asc',
            'limit' => 200,
        ]))->map(fn ($c) => (object) $c);

        $itemSubtotal = 0.0;
        foreach ($sale['items'] ?? [] as $item) {
            $itemSubtotal += (float) ($item['total'] ?? ((float) ($item['unit_price'] ?? 0) * (int) ($item['quantity'] ?? 0)));
        }
        if ($itemSubtotal <= 0) {
            $itemSubtotal = (float) ($sale['subtotal'] ?? 0);
        }

        $routes = $this->saleCorrectionRoutes();

        return view('partials.sale-edit', [
            'sale' => (object) $sale,
            'customers' => $customers,
            'routes' => $routes,
            'layout' => $routes['layout'] ?? 'layouts.app',
            'itemSubtotal' => round($itemSubtotal, 2),
            'isBill' => $this->isBill($sale),
        ]);
    }

    public function updateSale(Request $request, $saleId)
    {
        $sale = $this->loadSaleForCorrection($saleId);
        if (!$sale) {
            abort(404);
        }

        $this->assertSaleIsCorrectable($sale);

        // A credit bill carries no payment method: it was never paid. Editing
        // a bill changes the goods and the amount owed, never the money.
        $isBill = $this->isBill($sale);

        $validated = $request->validate([
            'customer_id' => 'nullable|integer',
            'payment_method' => ($isBill ? 'nullable' : 'required') . '|' . \App\Services\SalePaymentService::methodRule(),
            'payment_summary' => 'nullable|string|max:500',
            'subtotal' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:2000',
            'items' => 'nullable|array',
            'items.*.id' => 'required_with:items|integer',
            'items.*.quantity' => 'required_with:items|integer|min:1',
        ]);

        $supabase = new SupabaseService();
        $customerId = !empty($validated['customer_id']) ? (int) $validated['customer_id'] : null;
        if ($customerId !== null && !$supabase->find('customers', $customerId)) {
            return back()->withErrors(['customer_id' => 'The selected customer no longer exists.'])->withInput();
        }

        $lineChanges = [
            'errors' => [],
            'lines' => [],
            'bottle_details' => [],
            'subtotal' => (float) ($validated['subtotal'] ?? $sale['subtotal'] ?? 0),
        ];
        if (!empty($validated['items'])) {
            $lineChanges = $this->prepareLineChanges($supabase, $sale, $validated['items']);
            if ($lineChanges['errors']) {
                return back()->withErrors($lineChanges['errors'])->withInput();
            }
        }

        $subtotal = round($lineChanges['subtotal'], 2);
        $discount = round((float) ($validated['discount'] ?? 0), 2);
        if ($discount > $subtotal) {
            return back()->withErrors(['discount' => 'Discount cannot be greater than the sale amount.'])->withInput();
        }

        $customerId = $customerId ?: ($sale['customer_id'] ?? null);

        // A bill must keep a Loyal Customer: the credit is granted to them.
        if ($isBill && $customerId !== null && (int) $customerId !== (int) ($sale['customer_id'] ?? 0)) {
            $invoicePayments = new \App\Services\Invoices\InvoicePaymentService($supabase);
            if (!$invoicePayments->isLoyalCustomer($customerId)) {
                return back()->withErrors(['customer_id' => 'A bill can only be given to a Loyal Customer.'])->withInput();
            }
        }

        $paymentSummary = trim((string) ($validated['payment_summary'] ?? ''));
        if ($paymentSummary === '') {
            $paymentSummary = $isBill
                ? 'Credit bill — TZS ' . number_format($subtotal - $discount) . ' outstanding'
                : \App\Services\SalePaymentService::methodLabel($validated['payment_method'])
                    . ' ' . number_format($subtotal - $discount);
        }

        $changedKeys = $isBill
            ? ['customer_id', 'payment_summary', 'subtotal', 'discount', 'total', 'balance', 'notes']
            : ['customer_id', 'payment_method', 'payment_summary', 'subtotal', 'discount', 'total', 'notes'];
        $oldValues = [];
        foreach ($changedKeys as $key) {
            $oldValues[$key] = $sale[$key] ?? null;
        }

        $quantityAudit = null;
        if (!empty($validated['items'])) {
            $quantityAudit = $this->applyLineChanges($supabase, $sale, $lineChanges['lines'], $lineChanges['bottle_details']);
            $oldValues['item_quantities'] = $quantityAudit['old'];
        }

        $total = round($subtotal - $discount, 2);
        $newValues = [
            'customer_id' => $customerId,
            'payment_summary' => $paymentSummary,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $total,
            'notes' => $validated['notes'] ?? null,
            'updated_at' => now()->toIso8601String(),
        ];

        if ($isBill) {
            // The whole new total is still owed; nothing was received. A bill
            // only exists because these columns already held its figures.
            $newValues['amount_paid'] = 0.0;
            $newValues['balance'] = $total;
        } else {
            $newValues['payment_method'] = $validated['payment_method'];
        }

        $supabase->update('sales', $newValues, ['id' => $sale['id']]);

        $auditValues = array_intersect_key($newValues, array_flip($changedKeys));
        if ($quantityAudit !== null) {
            $auditValues['item_quantities'] = $quantityAudit['new'];
        }
        $this->recordCorrection(
            $supabase,
            $sale,
            'sale_edited',
            'Sale edited',
            "Sale {$sale['sale_number']} was edited by " . (auth()->user()->name ?? 'a staff member') . '.',
            $oldValues,
            $auditValues
        );

        $routes = $this->saleCorrectionRoutes();

        return redirect()->route($routes['index'])
            ->with('success', "Sale {$sale['sale_number']} updated. Stock and bottles were adjusted and the admins were notified.");
    }

    public function destroySale($saleId)
    {
        $sale = $this->loadSaleForCorrection($saleId);
        if (!$sale) {
            abort(404);
        }

        $this->assertSaleIsCorrectable($sale);

        $supabase = new SupabaseService();

        // The payment ledger points at the sale with ON DELETE RESTRICT, so a
        // sale cannot be removed while its payment rows exist. The sale is
        // being erased, so its payment rows go first; the correction record
        // below keeps the audit trail of what was deleted.
        $supabase->delete('invoice_payments', ['sale_id' => $sale['id']]);

        if (!$supabase->delete('sales', ['id' => $sale['id']])) {
            Log::error('Sale delete failed', [
                'sale_id' => $sale['id'],
                'sale_number' => $sale['sale_number'] ?? '',
                'reason' => $supabase->lastErrorMessage(),
            ]);

            $routes = $this->saleCorrectionRoutes();

            return redirect()->route($routes['index'])
                ->withErrors(['error' => 'The sale could not be deleted. Please try again.']);
        }

        $this->restoreSaleStock($supabase, $sale);

        $supabase->delete('sale_items', ['sale_id' => $sale['id']]);

        $this->recordCorrection(
            $supabase,
            $sale,
            'sale_deleted',
            'Sale deleted',
            "Sale {$sale['sale_number']} was deleted by " . (auth()->user()->name ?? 'a staff member') . '.',
            $sale,
            ['deleted' => true]
        );

        $routes = $this->saleCorrectionRoutes();

        return redirect()->route($routes['index'])
            ->with('success', "Sale {$sale['sale_number']} deleted. Stock and bottles were restored and the admins were notified.");
    }

    /**
     * Whether the list should offer Edit / Delete for this row. Uses the same
     * rules as the routes, so the button never promises an action the backend
     * would refuse.
     */
    public function saleCanBeCorrected(array|object $sale): bool
    {
        $sale = is_object($sale) ? (array) $sale : $sale;
        $scope = $this->saleCorrectionScope();

        if (!empty($scope['read_only'])) {
            return false;
        }
        if (!empty($scope['branch_id']) && (string) ($sale['branch_id'] ?? '') !== (string) $scope['branch_id']) {
            return false;
        }
        if (!empty($scope['cashier_id']) && (string) ($sale['cashier_id'] ?? '') !== (string) $scope['cashier_id']) {
            return false;
        }

        return $this->isCorrectableSale($sale) && BusinessDay::withinHours($sale['created_at'] ?? null);
    }

    /**
     * A paid sale, or an unpaid credit bill given to a Loyal Customer. Both
     * can be put right inside the same 24-hour window; a bill that has taken
     * part of its money is a running invoice and is changed through PAY INVOICE
     * instead, so no received payment is ever erased by a correction.
     */
    private function isCorrectableSale(array $sale): bool
    {
        if (strtolower((string) ($sale['payment_status'] ?? '')) === 'paid') {
            return true;
        }

        return $this->isBill($sale);
    }

    /**
     * A bill: never paid, no payment method, the full total still owed. CREATE
     * BILL always names a Loyal Customer and writes a credit summary, so an old
     * unpaid sale with neither is not treated as a bill.
     */
    private function isBill(array $sale): bool
    {
        $status = strtolower((string) ($sale['payment_status'] ?? ''));
        if (!in_array($status, ['pending', 'unpaid'], true)) {
            return false;
        }
        if (round((float) ($sale['amount_paid'] ?? 0), 2) > 0.0) {
            return false;
        }
        if (empty($sale['customer_id'])) {
            return false;
        }

        return str_contains(mb_strtolower((string) ($sale['payment_summary'] ?? '')), 'credit bill');
    }

    private function loadSaleForCorrection($saleId): ?array
    {
        $sale = (new SupabaseService())->find(
            'sales',
            (int) $saleId,
            '*, customer:customers(id,name,phone), items:sale_items(*, product:products(id,name))'
        );

        return $sale ?: null;
    }

    private function assertSaleIsCorrectable(array $sale): void
    {
        $scope = $this->saleCorrectionScope();

        if (!empty($scope['read_only'])) {
            abort(403, 'Sales cannot be changed while monitoring another branch.');
        }
        if (!empty($scope['branch_id']) && (string) ($sale['branch_id'] ?? '') !== (string) $scope['branch_id']) {
            abort(403, 'This sale belongs to another branch.');
        }
        if (!empty($scope['cashier_id']) && (string) ($sale['cashier_id'] ?? '') !== (string) $scope['cashier_id']) {
            abort(403, 'Only the person who recorded a sale may correct it.');
        }
        if (!$this->isCorrectableSale($sale)) {
            abort(403, 'Only a paid sale or an unpaid bill can be edited or deleted.');
        }
        if (!BusinessDay::withinHours($sale['created_at'] ?? null)) {
            abort(403, 'A sale can only be edited or deleted within 24 hours of being recorded.');
        }
    }

    /**
     * Match posted quantities to the sale's real lines, calculate the stock
     * movements they imply and refuse any increase the branch cannot supply.
     * Nothing is written here, so a failed validation cannot leave half the
     * receipt's stock changed.
     */
    private function prepareLineChanges(SupabaseService $supabase, array $sale, array $postedItems): array
    {
        $existing = [];
        foreach ($sale['items'] ?? [] as $item) {
            $existing[(int) ($item['id'] ?? 0)] = $item;
        }

        $errors = [];
        $wanted = [];
        foreach ($postedItems as $index => $posted) {
            $id = (int) ($posted['id'] ?? 0);
            if ($id <= 0 || !isset($existing[$id])) {
                $errors["items.{$index}.quantity"] = 'This sale line does not exist.';
                continue;
            }
            if (isset($wanted[$id])) {
                $errors["items.{$index}.quantity"] = 'This sale line was submitted more than once.';
                continue;
            }
            $wanted[$id] = ['index' => (int) $index, 'quantity' => (int) ($posted['quantity'] ?? 0)];
        }

        foreach ($existing as $id => $item) {
            if (!isset($wanted[$id])) {
                $errors['items'] = 'Every sale line must be included when changing quantities.';
                break;
            }
        }

        if ($errors) {
            return ['errors' => $errors, 'lines' => [], 'bottle_details' => [], 'subtotal' => 0.0];
        }

        $bottleDetails = $this->bottleLinesForSale($supabase, $sale, $existing);
        $lines = [];
        $productNeeds = [];
        $varietyNeeds = [];
        $bottleNeeds = [];
        $subtotal = 0.0;

        foreach ($existing as $id => $item) {
            $oldQty = max(0, (int) ($item['quantity'] ?? 0));
            $newQty = $wanted[$id]['quantity'];
            $delta = $newQty - $oldQty;
            $unitPrice = (float) ($item['unit_price'] ?? 0);
            $productId = (int) ($item['product_id'] ?? 0);
            $volume = (int) ($item['volume'] ?? 0);
            $variant = (string) ($item['variant'] ?? '');
            $index = $wanted[$id]['index'];
            $isBottle = isset($bottleDetails[$id]);

            $lines[] = [
                'item' => $item,
                'index' => $index,
                'old_qty' => $oldQty,
                'new_qty' => $newQty,
                'delta' => $delta,
                'unit_price' => $unitPrice,
                'is_bottle' => $isBottle,
            ];

            $subtotal += round($unitPrice * $newQty, 2);

            if ($delta <= 0) {
                continue;
            }

            if ($isBottle) {
                $detail = $bottleDetails[$id];
                $key = $detail['volume'] . '|' . $detail['variant'];
                $bottleNeeds[$key]['quantity'] = ($bottleNeeds[$key]['quantity'] ?? 0) + $delta;
                $bottleNeeds[$key]['indexes'][] = $index;
                $bottleNeeds[$key]['detail'] = $detail;
                continue;
            }

            if ($productId > 0) {
                $productNeeds[$productId]['quantity'] = ($productNeeds[$productId]['quantity'] ?? 0) + $delta;
                $productNeeds[$productId]['indexes'][] = $index;
            }
            if ($productId > 0 && $volume > 0 && $variant !== '') {
                $key = $productId . '|' . $volume . '|' . $variant;
                $varietyNeeds[$key]['quantity'] = ($varietyNeeds[$key]['quantity'] ?? 0) + $delta;
                $varietyNeeds[$key]['indexes'][] = $index;
                $varietyNeeds[$key]['product_id'] = $productId;
                $varietyNeeds[$key]['volume'] = $volume;
                $varietyNeeds[$key]['variant'] = $variant;
            }
        }

        $branchId = (int) ($sale['branch_id'] ?? 0);
        $varieties = new ProductVarietyStockService($supabase);
        $bottles = new BottleStockService($supabase);

        foreach ($productNeeds as $productId => $need) {
            $stock = $supabase->queryFresh('branch_stock', [
                'branch_id' => "eq.{$branchId}",
                'product_id' => "eq.{$productId}",
                'limit' => 1,
            ]);
            if ((int) ($stock[0]['quantity'] ?? 0) < $need['quantity']) {
                foreach ($need['indexes'] as $index) {
                    $errors["items.{$index}.quantity"] = 'Insufficient product stock for this quantity increase.';
                }
            }
        }

        foreach ($varietyNeeds as $need) {
            $stock = $varieties->stockFor($branchId, (int) $need['product_id'], true);
            $available = (int) ($stock[(int) $need['volume']][$need['variant']] ?? 0);
            if ($available < $need['quantity']) {
                foreach ($need['indexes'] as $index) {
                    $errors["items.{$index}.quantity"] = 'Insufficient stock for this bottle size and variety.';
                }
            }
        }

        foreach ($bottleNeeds as $need) {
            $detail = $need['detail'];
            $available = $this->bottleAvailable(
                $supabase,
                $bottles,
                $branchId,
                (int) $detail['volume'],
                (string) $detail['variant']
            );
            if ($available < $need['quantity']) {
                foreach ($need['indexes'] as $index) {
                    $errors["items.{$index}.quantity"] = 'Insufficient empty bottle stock for this quantity increase.';
                }
            }
        }

        return [
            'errors' => $errors,
            'lines' => $lines,
            'bottle_details' => $bottleDetails,
            'subtotal' => $subtotal,
        ];
    }

    /**
     * Apply the validated quantity changes. Reductions put goods back;
     * increases take more out. Empty bottle lines use the dedicated bottle
     * buckets instead of branch_stock.
     */
    private function applyLineChanges(SupabaseService $supabase, array $sale, array $lines, array $bottleDetails): array
    {
        $branchId = (int) ($sale['branch_id'] ?? 0);
        $saleNumber = (string) ($sale['sale_number'] ?? '');
        $actorId = auth()->user()->supabase_id ?? auth()->id();
        $now = now()->toIso8601String();
        $varieties = new ProductVarietyStockService($supabase);
        $bottles = new BottleStockService($supabase);
        $oldQuantities = [];
        $newQuantities = [];

        foreach ($lines as $line) {
            $item = $line['item'];
            $itemId = (int) ($item['id'] ?? 0);
            $oldQuantities[$itemId] = $line['old_qty'];
            $newQuantities[$itemId] = $line['new_qty'];

            if ($line['delta'] === 0) {
                continue;
            }

            $supabase->update('sale_items', [
                'quantity' => $line['new_qty'],
                'total' => round($line['unit_price'] * $line['new_qty'], 2),
                'updated_at' => $now,
            ], ['id' => $itemId]);

            if ($line['is_bottle']) {
                $detail = $bottleDetails[$itemId];
                $volume = (int) $detail['volume'];
                $variant = (string) $detail['variant'];
                $quantity = abs($line['delta']);
                $reason = $line['delta'] < 0
                    ? "Sale {$saleNumber} edited — bottles returned"
                    : "Sale {$saleNumber} edited — bottles deducted";

                $result = $line['delta'] < 0
                    ? $bottles->restock($branchId, $volume, $quantity, $reason, $actorId, $variant)
                    : $bottles->deduct($branchId, $volume, $quantity, $reason, $actorId, $variant);

                if ($result === null) {
                    Log::warning("Sale {$saleNumber}: could not adjust bottle bucket {$volume}ml ({$variant}).");
                }
                continue;
            }

            $productId = (int) ($item['product_id'] ?? 0);
            $volume = (int) ($item['volume'] ?? 0);
            $variant = (string) ($item['variant'] ?? '');

            if ($productId > 0) {
                $stock = $supabase->queryFresh('branch_stock', [
                    'branch_id' => "eq.{$branchId}",
                    'product_id' => "eq.{$productId}",
                    'limit' => 1,
                ]);
                $stockRow = $stock[0] ?? null;
                if ($stockRow) {
                    $supabase->update('branch_stock', [
                        'quantity' => (int) ($stockRow['quantity'] ?? 0) - $line['delta'],
                        'updated_at' => $now,
                    ], ['id' => $stockRow['id']]);
                }
            }

            if ($productId > 0 && $volume > 0 && $variant !== '') {
                $varieties->adjust($branchId, $productId, $volume, $variant, -$line['delta']);
            }

            // A signed, explainable trail: positive when a sale line was
            // reduced (goods came back), negative when it was increased.
            $supabase->insert('stock_movements', [
                'branch_id' => $branchId,
                'product_id' => $productId,
                'type' => 'adjustment',
                'quantity' => -$line['delta'],
                'unit_price' => $line['unit_price'],
                'reference_type' => 'sale',
                'reference_id' => $sale['id'],
                'performed_by' => $actorId,
                'notes' => "Sale {$saleNumber} edited — quantity {$line['old_qty']} to {$line['new_qty']}",
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return ['old' => $oldQuantities, 'new' => $newQuantities];
    }

    /**
     * Empty bottle sale items do not carry their volume/variant on sale_items;
     * the original deduction movement does. Recover it from the sale number so
     * a correction can hit the same bucket the bottles came from.
     */
    private function bottleLinesForSale(SupabaseService $supabase, array $sale, array $items): array
    {
        $branchId = (int) ($sale['branch_id'] ?? 0);
        $volumes = [];
        $itemQuantities = [];

        foreach ($items as $key => $item) {
            $name = trim((string) ($item['product']['name'] ?? ''));
            if (!preg_match('/^Empty Bottle\s+(\d+)\s*ml$/i', $name, $matches)) {
                continue;
            }
            $volume = (int) $matches[1];
            $itemId = (int) ($item['id'] ?? $key);
            if ($volume > 0 && $itemId > 0) {
                $volumes[$volume][] = $itemId;
                $itemQuantities[$itemId] = (int) ($item['quantity'] ?? 0);
            }
        }

        if (!$volumes) {
            return [];
        }

        $result = [];
        foreach ($volumes as $volume => $itemIds) {
            $moves = $supabase->queryFresh('bottle_stock_movements', [
                'branch_id' => "eq.{$branchId}",
                'volume' => "eq.{$volume}ml",
                'type' => 'eq.stock_out',
            ]);
            $origins = array_values(array_filter(
                $moves,
                fn ($move) => $this->isOriginalSaleBottleMovement($move, $sale)
            ));
            $used = [];

            foreach ($itemIds as $itemId) {
                $quantity = (int) ($itemQuantities[$itemId] ?? 0);
                $move = null;

                // When one sale holds several bottle lines of the same size,
                // match by the quantity first so each line keeps its own
                // packaging bucket rather than just taking the next movement.
                foreach ($origins as $offset => $candidate) {
                    if (!isset($used[$offset]) && (int) ($candidate['quantity'] ?? 0) === $quantity) {
                        $move = $candidate;
                        $used[$offset] = true;
                        break;
                    }
                }
                if ($move === null) {
                    foreach ($origins as $offset => $candidate) {
                        if (!isset($used[$offset])) {
                            $move = $candidate;
                            $used[$offset] = true;
                            break;
                        }
                    }
                }

                $variant = (string) ($move['variant'] ?? '');
                if ($variant === '' && !in_array($volume, BottleStockService::DETAIL_VOLUMES, true)) {
                    $variant = BottleStockService::VARIANT_PLAIN;
                }
                $result[$itemId] = [
                    'volume' => $volume,
                    'variant' => $variant,
                    'movement' => $move,
                ];
            }
        }

        return $result;
    }

    private function isOriginalSaleBottleMovement(array|object $move, array $sale): bool
    {
        $move = is_object($move) ? (array) $move : $move;
        $reason = (string) ($move['reason'] ?? '');
        $saleNumber = (string) ($sale['sale_number'] ?? '');

        return str_contains($reason, 'Sold as empty bottle')
            && $saleNumber !== ''
            && str_contains($reason, $saleNumber);
    }

    private function bottleAvailable(SupabaseService $supabase, BottleStockService $bottles, int $branchId, int $volume, string $variant): int
    {
        if ($variant !== '') {
            return $bottles->availableVariantQuantity($branchId, $volume, $variant);
        }

        $rows = $supabase->queryFresh('bottle_stock', [
            'branch_id' => "eq.{$branchId}",
            'volume' => "eq.{$bottles->volumeLabel($volume)}",
        ]);

        return array_sum(array_map(fn ($row) => (int) ($row['quantity'] ?? 0), $rows));
    }

    private function restoreSaleStock(SupabaseService $supabase, array $sale): void
    {
        $branchId = (int) ($sale['branch_id'] ?? 0);
        if ($branchId <= 0) {
            return;
        }

        $items = $sale['items'] ?? $supabase->query('sale_items', ['sale_id' => 'eq.' . $sale['id']]);
        $bottleDetails = $this->bottleLinesForSale($supabase, $sale, $items);
        $varieties = new ProductVarietyStockService($supabase);
        $bottles = new BottleStockService($supabase);
        $actorId = auth()->user()->supabase_id ?? auth()->id();
        $now = now()->toIso8601String();
        $saleNumber = (string) ($sale['sale_number'] ?? '');

        foreach ($items as $item) {
            $itemId = (int) ($item['id'] ?? 0);
            $productId = (int) ($item['product_id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);
            if ($productId <= 0 || $quantity <= 0) {
                continue;
            }

            // Empty bottles are sold from bottle_stock, never branch_stock.
            if (isset($bottleDetails[$itemId])) {
                $detail = $bottleDetails[$itemId];
                $result = $bottles->restock(
                    $branchId,
                    (int) $detail['volume'],
                    $quantity,
                    "Sale {$saleNumber} deleted — bottles restored",
                    $actorId,
                    (string) $detail['variant']
                );
                if ($result === null) {
                    Log::warning("Sale {$saleNumber}: could not restore bottle bucket on delete.");
                }
                continue;
            }

            $stock = $supabase->queryFresh('branch_stock', [
                'branch_id' => "eq.{$branchId}",
                'product_id' => "eq.{$productId}",
                'limit' => 1,
            ]);
            $stockRow = $stock[0] ?? null;
            if ($stockRow) {
                $supabase->update('branch_stock', [
                    'quantity' => (int) ($stockRow['quantity'] ?? 0) + $quantity,
                    'updated_at' => $now,
                ], ['id' => $stockRow['id']]);
            }

            $volume = (int) ($item['volume'] ?? 0);
            $variant = (string) ($item['variant'] ?? '');
            if ($volume > 0 && $variant !== '') {
                $varieties->adjust($branchId, $productId, $volume, $variant, $quantity);
            }

            // A reversal movement keeps the stock history explainable. The
            // enum has no "sale_deleted", so the valid "adjustment" type is
            // used with a note naming the sale.
            $supabase->insert('stock_movements', [
                'branch_id' => $branchId,
                'product_id' => $productId,
                'type' => 'adjustment',
                'quantity' => $quantity,
                'unit_price' => $item['unit_price'] ?? 0,
                'reference_type' => 'sale',
                'reference_id' => $sale['id'],
                'performed_by' => $actorId,
                'notes' => "Sale {$saleNumber} deleted — stock restored",
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function recordCorrection(
        SupabaseService $supabase,
        array $sale,
        string $type,
        string $title,
        string $message,
        array $oldValues,
        array $newValues
    ): void {
        $actor = auth()->user();
        $actorName = $actor->name ?? 'a staff member';
        $data = [
            'sale_id' => (int) $sale['id'],
            'sale_number' => $sale['sale_number'] ?? '',
            'branch_id' => (int) ($sale['branch_id'] ?? 0),
            'action' => $type,
            'actor' => $actorName,
        ];

        // audit_logs + admin_notifications (super admin feed).
        (new AuditService($supabase))->recordCriticalAction(
            $type,
            $type,
            $title,
            $message,
            $data,
            'sale',
            (string) $sale['id'],
            $oldValues,
            $newValues
        );

        // The branch admins' inbox is the per-user notifications table.
        try {
            $admins = $supabase->query('users', [
                'select' => 'id,name',
                'role' => 'eq.branch_admin',
                'branch_id' => 'eq.' . (int) ($sale['branch_id'] ?? 0),
                'limit' => 50,
            ]);
            $now = now()->toIso8601String();
            foreach ($admins as $admin) {
                $supabase->insert('notifications', [
                    'user_id' => $admin['id'],
                    'type' => $type,
                    'data' => json_encode($data + ['title' => $title, 'message' => $message]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Sale correction: branch admin notification failed: ' . $e->getMessage());
        }
    }
}
