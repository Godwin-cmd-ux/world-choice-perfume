<?php

namespace App\Services\Invoices;

use App\Services\AuditService;
use App\Services\SupabaseService;
use Illuminate\Support\Facades\Log;

/**
 * Creates the one sale that belongs to a served order.
 *
 * Idempotent by design:
 *
 *  - Before writing, it looks for a sale already linked to the order through
 *    sales.order_id and returns it.
 *  - The database has a unique index on sales.order_id (see the migration).
 *    If two requests race, the second insert is refused by the database and
 *    the service re-reads the winner's sale instead of creating a second one.
 *  - If the sale row is written but its line items fail, the sale row this
 *    call created is removed again, so a retry starts clean and the half-made
 *    sale never appears in the sales list. The failure is logged and audited.
 *
 * Payment: an order is NOT assumed paid. Only an order whose payment_status is
 * already "paid" produces a paid sale; everything else produces a sale with
 * payment_status "pending" and the full total outstanding.
 *
 * Stock is not touched here. The caller deducts it through OrderStockService,
 * whose "order" reference keeps that deduction to exactly once.
 */
class OrderSaleService
{
    public function __construct(private SupabaseService $supabase)
    {
    }

    /**
     * @param  array  $order  Raw orders row (id, branch_id, order_number, total, customer_id, payment_status, payment_method)
     * @param  array|null  $payment  Resolved payment from SalePaymentService: ['status' => 'paid', 'method' => 'cash', 'summary' => 'Cash 45,000']
     * @return array{ok: bool, created: bool, sale: ?array, sale_number: ?string, sale_id: ?int, message: string}
     */
    public function ensureSaleForOrder(array $order, $actorId = null, string $trigger = 'order served', ?array $payment = null): array
    {
        $orderId = (int) ($order['id'] ?? 0);
        $branchId = (int) ($order['branch_id'] ?? 0);

        if ($orderId <= 0 || $branchId <= 0) {
            return $this->fail('The order is missing its branch, so no sale could be created.');
        }

        if (!$this->supabase->tableHasColumn('sales', 'order_id')) {
            return $this->fail('The invoice database update has not been applied yet (sales.order_id is missing).');
        }

        $existing = $this->linkedSale($orderId);
        if ($existing !== null) {
            return $this->ok($existing, false, "Sale {$existing['sale_number']} already exists for this order.");
        }

        $items = $this->supabase->queryFresh('order_items', [
            'order_id' => 'eq.' . $orderId,
        ]);

        if ($items === []) {
            return $this->fail('This order has no items, so no sale could be created.');
        }

        $names = $this->productNames($items);
        $hasProductName = $this->supabase->tableHasColumn('sale_items', 'product_name');

        $subtotal = 0.0;
        $saleItems = [];
        $now = now()->toIso8601String();

        foreach ($items as $item) {
            $lineTotal = (float) ($item['total'] ?? 0);
            $subtotal += $lineTotal;
            $productId = (int) ($item['product_id'] ?? 0);

            $row = [
                'product_id' => $productId,
                'quantity' => (int) ($item['quantity'] ?? 0),
                'unit_price' => (float) ($item['unit_price'] ?? 0),
                'unit_cost' => 0.0,
                'total' => $lineTotal,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($hasProductName) {
                $row['product_name'] = $item['product_name'] ?? ($names[$productId] ?? null);
            }

            if ($this->supabase->tableHasColumn('sale_items', 'volume')) {
                $row['volume'] = $item['volume'] ?? null;
            }
            if ($this->supabase->tableHasColumn('sale_items', 'variant')) {
                $row['variant'] = $item['variant'] ?? null;
            }

            $saleItems[] = $row;
        }

        $total = (float) ($order['total'] ?? 0);
        if ($total <= 0) {
            $total = $subtotal;
        }
        $subtotal = max($subtotal, $total);
        $discount = max(0.0, $subtotal - $total);

        // Payment: an explicit payment collected by the serve step (the same
        // SalePaymentService the sale checkout uses) wins. Without one (e.g.
        // historical reconciliation) the order's own payment fields are kept.
        $orderStatus = strtolower((string) ($order['payment_status'] ?? 'unpaid'));
        $isPaid = $orderStatus === 'paid';
        $method = $order['payment_method'] ?? null;
        $methodLabel = $method ? str_replace('_', ' ', ucfirst((string) $method)) : null;
        $explicitSummary = null;

        if ($payment !== null && (array_key_exists('summary', $payment) || !empty($payment['method']))) {
            $method = !empty($payment['method']) ? (string) $payment['method'] : null;
            // The serve step records the confirmed payment rows through
            // InvoicePaymentService straight after this call; the sale starts
            // pending so those rows settle it to PAID or PARTIALLY PAID. A
            // credit bill creates no payment rows and stays PENDING.
            $isPaid = false;
            $explicitSummary = $payment['summary'] ?? null;
        }

        $saleNumber = $this->newSaleNumber();
        $orderNumber = (string) ($order['order_number'] ?? '');
        $notes = "Generated from order {$orderNumber} ({$trigger})";
        // Website orders are marked in the note so a sale can be traced back to
        // the website from the sales list and the daily sales record.
        if (str_starts_with($orderNumber, 'ORD-')) {
            $notes .= ' - from website';
        }

        $saleData = [
            'sale_number' => $saleNumber,
            'branch_id' => $branchId,
            'cashier_id' => $actorId ?: ($order['cashier_id'] ?? null),
            'customer_id' => $order['customer_id'] ?? null,
            'order_id' => $orderId,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $total,
            'payment_status' => $isPaid ? 'paid' : 'pending',
            'payment_method' => $method,
            'payment_summary' => $explicitSummary ?? ($isPaid
                ? 'Paid' . ($methodLabel ? ' via ' . $methodLabel : '') . ' — TZS ' . number_format($total)
                : 'Unpaid — outstanding TZS ' . number_format($total)),
            'notes' => $notes,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if ($this->supabase->tableHasColumn('sales', 'sale_type')) {
            $saleData['sale_type'] = 'retail';
        }

        if ($this->supabase->tableHasColumn('sales', 'amount_paid')) {
            $saleData['amount_paid'] = $isPaid ? $total : 0.0;
            $saleData['balance'] = $isPaid ? 0.0 : $total;
        }

        $sale = $this->supabase->insert('sales', $saleData);

        if (!$sale || empty($sale['id'])) {
            // Most likely the unique index refused a second sale from a
            // request that won the race. Re-read before calling it a failure.
            $winner = $this->linkedSale($orderId);
            if ($winner !== null) {
                return $this->ok($winner, false, "Sale {$winner['sale_number']} already exists for this order.");
            }

            $reason = $this->supabase->lastErrorMessage();

            return $this->fail('The sale could not be recorded. ' . ($reason ?: 'Please try again.'));
        }

        $saleId = (int) $sale['id'];

        foreach ($saleItems as &$row) {
            $row['sale_id'] = $saleId;
        }
        unset($row);

        $inserted = $this->supabase->insertMany('sale_items', $saleItems);

        if ($inserted === null) {
            // Roll back our own half-made sale so it never shows up in the
            // sales list without its items. Nothing else is touched.
            $this->supabase->delete('sales', ['id' => $saleId, 'order_id' => $orderId]);

            Log::error('Order sale rollback: sale_items could not be saved', [
                'order_id' => $orderId,
                'sale_id' => $saleId,
                'sale_number' => $saleNumber,
                'reason' => $this->supabase->lastErrorMessage(),
            ]);

            $this->audit($order, $saleNumber, $saleId, $trigger, 'rolled_back');

            return $this->fail('The sale items could not be saved, so the sale was rolled back. The order was not served; please try again.');
        }

        $this->audit($order, $saleNumber, $saleId, $trigger, 'created');

        return $this->ok(
            ['id' => $saleId, 'sale_number' => $saleNumber] + $sale,
            true,
            "Sale {$saleNumber} recorded from order {$order['order_number']}."
        );
    }

    /**
     * Re-reads the sale linked to an order. Fresh, so a sale created a moment
     * ago in another request is seen.
     */
    public function linkedSale(int $orderId): ?array
    {
        if ($orderId <= 0 || !$this->supabase->tableHasColumn('sales', 'order_id')) {
            return null;
        }

        $rows = $this->supabase->queryFresh('sales', [
            'select' => 'id,sale_number,order_id',
            'order_id' => 'eq.' . $orderId,
            'limit' => 1,
        ]);

        return $rows[0] ?? null;
    }

    private function productNames(array $items): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($i) => (int) ($i['product_id'] ?? 0), $items))));

        if ($ids === []) {
            return [];
        }

        $map = [];
        foreach ($this->supabase->queryFresh('products', [
            'select' => 'id,name',
            'id' => 'in.(' . implode(',', $ids) . ')',
        ]) as $product) {
            $map[(int) $product['id']] = $product['name'] ?? null;
        }

        return $map;
    }

    private function newSaleNumber(): string
    {
        return 'SALE-' . date('YmdHis') . '-' . strtoupper(substr(uniqid(), -4));
    }

    private function audit(array $order, string $saleNumber, int $saleId, string $trigger, string $outcome): void
    {
        try {
            (new AuditService())->recordCriticalAction(
                'order_sale_' . $outcome,
                'order_sale_' . $outcome,
                $outcome === 'created' ? 'Order Sale Created' : 'Order Sale Rolled Back',
                "Order {$order['order_number']} ({$trigger}): sale {$saleNumber} {$outcome}.",
                [
                    'order_id' => (int) $order['id'],
                    'order_number' => $order['order_number'] ?? null,
                    'sale_id' => $saleId,
                    'sale_number' => $saleNumber,
                    'outcome' => $outcome,
                ],
                'order',
                (string) $order['id'],
                [],
                ['sale_id' => $saleId, 'outcome' => $outcome]
            );
        } catch (\Throwable $e) {
            Log::warning('Order sale audit failed: ' . $e->getMessage());
        }
    }

    private function ok(array $sale, bool $created, string $message): array
    {
        return [
            'ok' => true,
            'created' => $created,
            'sale' => $sale,
            'sale_id' => isset($sale['id']) ? (int) $sale['id'] : null,
            'sale_number' => $sale['sale_number'] ?? null,
            'message' => $message,
        ];
    }

    private function fail(string $message): array
    {
        return [
            'ok' => false,
            'created' => false,
            'sale' => null,
            'sale_id' => null,
            'sale_number' => null,
            'message' => $message,
        ];
    }
}
