<?php

namespace App\Services\Invoices;

use App\Services\AuditService;
use App\Services\SalePaymentService;
use App\Services\SupabaseService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The one place that records money received against an invoice (a sale).
 *
 * Financial equation, held at every write:
 *
 *     invoice total = sum of confirmed payments + outstanding balance
 *
 * Rules:
 *  - A sale/invoice is independent of payment. A Loyal Customer credit sale is
 *    a completed sale whose invoice starts as PENDING with the full balance.
 *  - Every payment is its own row in invoice_payments. Previous rows are never
 *    updated or deleted; a later payment only adds a row.
 *  - Only rows with status "confirmed" count toward amount paid.
 *  - A payment greater than zero and never greater than the outstanding
 *    balance is accepted. Duplicate submissions are refused by the unique
 *    idempotency_key; a retry returns the existing result.
 *  - The invoice status is derived from the confirmed payments:
 *    PENDING (nothing received), PARTIALLY_PAID (some received, balance > 0),
 *    PAID (balance is zero).
 *  - The sale's own status (order fulfilment etc.) is never changed here.
 */
class InvoicePaymentService
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PARTIALLY_PAID = 'partially_paid';
    public const STATUS_PAID = 'paid';

    /** Tolerance for money comparisons (one cent). */
    private const EPS = 0.005;

    public function __construct(private SupabaseService $supabase)
    {
    }

    /** IDs of every customer currently flagged as a Loyal Customer. */
    public function loyalCustomerIds(): array
    {
        try {
            $links = $this->supabase->query('loyal_customers', [
                'select' => 'customer_id',
                'limit' => 500,
            ]);

            return array_values(array_unique(array_filter(array_map(
                fn ($r) => (int) ($r['customer_id'] ?? 0),
                $links
            ))));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Every customer flagged as a Loyal Customer, with name and phone.
     * Mobile sale forms use this to show the partial payment and bill options
     * for the right customer; the server still checks loyalty on every write.
     */
    public function loyalCustomers(): array
    {
        $ids = $this->loyalCustomerIds();

        if ($ids === []) {
            return [];
        }

        try {
            $rows = $this->supabase->query('customers', [
                'select' => 'id,name,phone',
                'id' => 'in.('.implode(',', $ids).')',
                'limit' => 500,
            ]);

            return array_values(array_map(fn ($c) => [
                'id' => $c['id'] ?? null,
                'name' => $c['name'] ?? null,
                'phone' => $c['phone'] ?? null,
            ], $rows));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Whether this customer is already classified as a Loyal Customer.
     *
     * Loyal status is assigned manually by Customer Care (loyal_customers
     * table). The backend checks it on every credit request; the browser's
     * button visibility is only a convenience.
     */
    public function isLoyalCustomer($customerId): bool
    {
        $id = (int) $customerId;

        if ($id <= 0) {
            return false;
        }

        try {
            $rows = $this->supabase->query('loyal_customers', [
                'select' => 'customer_id',
                'customer_id' => 'eq.' . $id,
                'limit' => 1,
            ]);

            return $rows !== [];
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Whether the additive invoice_payments table is present. */
    public function hasPaymentsTable(): bool
    {
        try {
            return $this->supabase->tableHasColumn('invoice_payments', 'sale_id');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Every payment row for one invoice/sale, oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function paymentsForSale(int $saleId): array
    {
        if ($saleId <= 0 || !$this->hasPaymentsTable()) {
            return [];
        }

        return $this->supabase->queryFresh('invoice_payments', [
            'select' => '*',
            'sale_id' => 'eq.' . $saleId,
            'order' => 'paid_at.asc,id.asc',
        ]);
    }

    /** Sum of confirmed payment rows only. */
    public function confirmedTotal(?array $payments): float
    {
        $sum = 0.0;

        foreach ($payments ?? [] as $row) {
            $status = strtolower((string) ($row['status'] ?? 'confirmed'));
            if ($status === 'confirmed' || $status === 'completed' || $status === 'paid') {
                $sum += (float) ($row['amount'] ?? 0);
            }
        }

        return round($sum, 2);
    }

    /**
     * The accurate financial position of an invoice/sale.
     *
     * When payment rows exist they are the source of truth. Otherwise the
     * stored sale columns (amount_paid / balance) are used, and for historical
     * rows written before those columns existed the old paid/pending rule is
     * kept so old invoices still print correctly.
     *
     * @return array{
     *     total: float, amount_paid: float, balance: float,
     *     payment_status: string, payments: array<int, array<string, mixed>>
     * }
     */
    public function financialState(array $sale, ?array $payments = null): array
    {
        $saleId = (int) ($sale['id'] ?? 0);
        $total = round((float) ($sale['total'] ?? 0), 2);
        $rows = $payments ?? $this->paymentsForSale($saleId);
        $hasRows = $rows !== [];

        if ($hasRows) {
            $paid = $this->confirmedTotal($rows);
        } else {
            $paid = $this->storedPaidAmount($sale);
        }

        $paid = max(0.0, min($paid, max($total, 0.0)));
        $balance = max(0.0, round($total - $paid, 2));
        $status = $this->deriveStatus($total, $paid);

        return [
            'total' => $total,
            'amount_paid' => round($paid, 2),
            'balance' => $balance,
            'payment_status' => $status,
            'payments' => $rows,
        ];
    }

    /** PENDING / PARTIALLY_PAID / PAID from the amounts. */
    public function deriveStatus(float $total, float $paid): string
    {
        if ($total > self::EPS && $paid + self::EPS < $total) {
            return $paid > self::EPS ? self::STATUS_PARTIALLY_PAID : self::STATUS_PENDING;
        }

        return $paid > self::EPS || $total <= self::EPS ? self::STATUS_PAID : self::STATUS_PENDING;
    }

    /** Human label for a status key. */
    public static function statusLabel(?string $status): string
    {
        return match (strtolower((string) $status)) {
            'paid', 'completed' => 'PAID',
            'partially_paid', 'partial' => 'PARTIALLY PAID',
            default => 'PENDING',
        };
    }

    /**
     * Row tint for sales lists so the three categories are easy to tell
     * apart in the All Sales list: green completed, amber billed, blue
     * partially paid.
     */
    public static function statusRowClass(?string $status): string
    {
        return match (self::normaliseStatus($status)) {
            self::STATUS_PAID => 'bg-green-50 hover:bg-green-100 border-l-4 border-l-green-500',
            self::STATUS_PARTIALLY_PAID => 'bg-blue-50 hover:bg-blue-100 border-l-4 border-l-blue-500',
            default => 'bg-amber-50 hover:bg-amber-100 border-l-4 border-l-amber-500',
        };
    }

    /** Colour dot for category filter tabs, matching the row tint. */
    public static function statusDotClass(?string $status): string
    {
        if (strtolower((string) $status) === 'all') {
            return 'bg-gray-400';
        }

        return match (self::normaliseStatus($status)) {
            self::STATUS_PAID => 'bg-green-500',
            self::STATUS_PARTIALLY_PAID => 'bg-blue-500',
            default => 'bg-amber-500',
        };
    }

    /** Normalised status key from a stored value. */
    public static function normaliseStatus(?string $status): string
    {
        $value = strtolower((string) $status);

        return match ($value) {
            'paid', 'completed' => self::STATUS_PAID,
            'partially_paid', 'partial' => self::STATUS_PARTIALLY_PAID,
            default => self::STATUS_PENDING,
        };
    }

    /**
     * Sale checkout resolver shared by every sale form (web and mobile) and
     * the order serve step where relevant.
     *
     * Normal sale: same single/split rules as before (SalePaymentService).
     * CREATE BILL: only a customer already classified Loyal Customer is
     * allowed. The sale is completed with payment_status pending, amount paid
     * zero and the full total outstanding. No payment row is created.
     * PARTIAL PAYMENT: only a Loyal Customer, and only an initial payment
     * greater than zero and less than the full total. The sale is completed
     * with payment_status partially_paid and the remaining balance recorded.
     *
     * @return array{
     *     ok: bool, error: ?string, is_credit: bool, is_partial: bool, payment_status: string,
     *     payment_method: ?string, payment_summary: string,
     *     amount_paid: float, balance: float, lines: array<int, array<string, mixed>>
     * }
     */
    public function resolveCheckout(bool $createBill, $customerId, ?string $mode, array $payments, float $total, bool $partialPayment = false, $initialPayment = null): array
    {
        $total = round($total, 2);

        if ($createBill) {
            if (!$customerId) {
                return $this->checkoutFail('Select a Loyal Customer before creating a bill.');
            }

            if (!$this->isLoyalCustomer($customerId)) {
                return $this->checkoutFail('Only Loyal Customers can be billed. Assign Loyal Customer status in Customer Care first.');
            }

            return [
                'ok' => true,
                'error' => null,
                'is_credit' => true,
                'is_partial' => false,
                'payment_status' => self::STATUS_PENDING,
                'payment_method' => null,
                'payment_summary' => 'Credit bill — TZS ' . number_format($total) . ' outstanding',
                'amount_paid' => 0.0,
                'balance' => $total,
                'lines' => [],
            ];
        }

        if ($partialPayment) {
            if (!$customerId) {
                return $this->checkoutFail('Select a Loyal Customer before accepting a partial payment.');
            }

            if (!$this->isLoyalCustomer($customerId)) {
                return $this->checkoutFail('Only Loyal Customers can make a partial payment. Ordinary customers must pay the full amount.');
            }

            $initial = round((float) $initialPayment, 2);

            if ($initial <= 0) {
                return $this->checkoutFail('The initial payment must be greater than zero.');
            }

            if ($total > self::EPS && $initial >= $total - self::EPS) {
                return $this->checkoutFail('The initial payment must be less than the invoice total. For a full payment choose Complete Sale.');
            }

            $checked = $this->validatePaymentRequest((string) $mode, $initial, $payments, $total);

            if (!$checked['ok']) {
                return $this->checkoutFail($checked['error']);
            }

            $lines = $checked['lines'];

            return [
                'ok' => true,
                'error' => null,
                'is_credit' => false,
                'is_partial' => true,
                'payment_status' => self::STATUS_PARTIALLY_PAID,
                'payment_method' => $lines[0]['method'] ?? null,
                'payment_summary' => $this->summaryForLines($lines),
                'amount_paid' => $initial,
                'balance' => max(0.0, round($total - $initial, 2)),
                'lines' => $lines,
            ];
        }

        $result = (new SalePaymentService())->resolve((string) $mode, $payments, $total);

        if (!$result['ok']) {
            return $this->checkoutFail($result['error']);
        }

        return [
            'ok' => true,
            'error' => null,
            'is_credit' => false,
            'is_partial' => false,
            'payment_status' => self::STATUS_PAID,
            'payment_method' => $result['primary_method'],
            'payment_summary' => $result['payment_summary'],
            'amount_paid' => $total,
            'balance' => 0.0,
            'lines' => $result['lines'] ?? [],
        ];
    }

    /**
     * Summary text for a set of payment lines: "Cash 200,000, M-PESA 100,000".
     * Used by the partial checkout and the order serve step.
     *
     * @param  array<int, array{method: string, amount: float|int|string}>  $lines
     */
    public function summaryForLines(array $lines): string
    {
        $parts = [];

        foreach ($lines as $line) {
            $parts[] = SalePaymentService::methodLabel((string) ($line['method'] ?? 'cash'))
                . ' ' . number_format((float) ($line['amount'] ?? 0));
        }

        return implode(', ', $parts);
    }

    /**
     * Validate a PAY INVOICE request. Partial payments are allowed: the
     * amount must be greater than zero and no greater than the outstanding
     * balance. In multi mode the rows must add up to the submitted amount.
     *
     * @param  array<int, array{method?: string, amount?: mixed, reference?: mixed}>  $payments
     * @return array{ok: bool, error: ?string, lines: array<int, array{method: string, amount: float, reference: ?string}>, total: float}
     */
    public function validatePaymentRequest(string $mode, $amount, array $payments, float $outstanding): array
    {
        $amount = round((float) $amount, 2);
        $outstanding = round($outstanding, 2);
        $payments = array_values($payments);

        if ($amount <= 0) {
            return $this->paymentFail('Enter a payment amount greater than zero.');
        }

        if ($amount > $outstanding + self::EPS) {
            return $this->paymentFail('Payment amount (TZS ' . number_format($amount) . ') cannot exceed the outstanding balance (TZS ' . number_format($outstanding) . ').');
        }

        if ($mode === 'single') {
            $method = (string) ($payments[0]['method'] ?? '');
            if (!in_array($method, SalePaymentService::METHODS, true)) {
                return $this->paymentFail('Choose a valid payment method.');
            }

            return [
                'ok' => true,
                'error' => null,
                'lines' => [[
                    'method' => $method,
                    'amount' => $amount,
                    'reference' => $this->cleanReference($payments[0]['reference'] ?? null),
                ]],
                'total' => $amount,
            ];
        }

        if ($mode !== 'multi') {
            return $this->paymentFail('Choose single or multiple payment.');
        }

        $lines = [];
        $sum = 0.0;

        foreach ($payments as $row) {
            if (!is_array($row) || empty($row['method'])) {
                continue;
            }

            $method = (string) $row['method'];
            if (!in_array($method, SalePaymentService::METHODS, true)) {
                return $this->paymentFail('Choose a valid payment method.');
            }

            $rowAmount = round((float) ($row['amount'] ?? 0), 2);
            if ($rowAmount <= 0) {
                return $this->paymentFail('Each payment row must be greater than zero.');
            }

            $lines[] = [
                'method' => $method,
                'amount' => $rowAmount,
                'reference' => $this->cleanReference($row['reference'] ?? null),
            ];
            $sum += $rowAmount;
        }

        if ($lines === []) {
            return $this->paymentFail('Add at least one payment method and amount.');
        }

        if (abs($sum - $amount) > self::EPS) {
            return $this->paymentFail('The payment breakdown (TZS ' . number_format($sum) . ') must equal the payment amount (TZS ' . number_format($amount) . ').');
        }

        return ['ok' => true, 'error' => null, 'lines' => $lines, 'total' => round($sum, 2)];
    }

    /**
     * Record confirmed payment(s) against one invoice/sale.
     *
     * Each line creates its own invoice_payments row. The sale's amount_paid,
     * balance, payment_status and payment_summary are then recalculated from
     * the confirmed rows. Previous rows are never touched.
     *
     * @param  array  $sale  Raw sale row (id, total, branch_id, customer_id, sale_number, ...)
     * @param  int|string|null  $actorId  Receiving staff user id
     * @param  array<int, array{method: string, amount: mixed, reference?: ?string}>  $lines
     * @param  array{idempotency_key?: ?string, source?: string, order_id?: ?int, notes?: ?string}  $options
     * @return array{ok: bool, duplicate: bool, message: string, state: ?array, payments_created: int}
     */
    public function recordPayment(array $sale, $actorId, array $lines, array $options = []): array
    {
        $saleId = (int) ($sale['id'] ?? 0);
        $source = (string) ($options['source'] ?? 'manual');
        $key = isset($options['idempotency_key']) && $options['idempotency_key'] !== ''
            ? (string) $options['idempotency_key']
            : null;

        if ($saleId <= 0) {
            return $this->recordFail('The invoice was not found.');
        }

        if (!$this->hasPaymentsTable()) {
            return $this->recordFail('The invoice payment table has not been installed yet. Run the invoice payments migration first.');
        }

        $clean = [];
        $requested = 0.0;
        foreach ($lines as $line) {
            $method = (string) ($line['method'] ?? '');
            $amount = round((float) ($line['amount'] ?? 0), 2);
            if (!in_array($method, SalePaymentService::METHODS, true) || $amount <= 0) {
                continue;
            }
            $clean[] = [
                'method' => $method,
                'amount' => $amount,
                'reference' => $this->cleanReference($line['reference'] ?? null),
            ];
            $requested += $amount;
        }

        if ($clean === []) {
            return $this->recordFail('A payment must be greater than zero.');
        }

        // A retry of the same request returns the existing result.
        if ($key !== null) {
            $existing = $this->findByIdempotencyKey($key);
            if ($existing !== null) {
                $fresh = $this->supabase->find('sales', $saleId) ?: $sale;

                return [
                    'ok' => true,
                    'duplicate' => true,
                    'message' => 'This payment was already recorded.',
                    'state' => $this->financialState($fresh),
                    'payments_created' => 0,
                ];
            }
        }

        $fresh = $this->supabase->find('sales', $saleId) ?: $sale;
        $total = round((float) ($fresh['total'] ?? 0), 2);
        $rows = $this->paymentsForSale($saleId);
        $rowTotal = $this->confirmedTotal($rows);
        $rowBalance = max(0.0, round($total - $rowTotal, 2));

        // A legacy fully-paid invoice has no payment rows. The checkout
        // source is the only caller allowed to record the first rows against a
        // sale that was just inserted as paid.
        $legacyPaid = $rows === [] && $this->storedPaidAmount($fresh) + self::EPS >= $total && $total > self::EPS;

        if ($legacyPaid && $source !== 'checkout') {
            return $this->recordFail('This invoice is already fully paid.');
        }

        if ($rowBalance <= self::EPS) {
            return $this->recordFail('This invoice is already fully paid.');
        }

        if ($requested > $rowBalance + self::EPS) {
            return $this->recordFail('Payment amount (TZS ' . number_format($requested) . ') cannot exceed the outstanding balance (TZS ' . number_format($rowBalance) . ').');
        }

        $now = now()->toIso8601String();
        $inserted = [];

        foreach ($clean as $index => $line) {
            $rowKey = $key === null ? null : ($index === 0 ? $key : $key . ':' . $index);

            $payload = [
                'sale_id' => $saleId,
                'order_id' => $options['order_id'] ?? ($fresh['order_id'] ?? null),
                'customer_id' => $fresh['customer_id'] ?? null,
                'branch_id' => $fresh['branch_id'] ?? null,
                'amount' => $line['amount'],
                'method' => $line['method'],
                'reference' => $line['reference'],
                'status' => 'confirmed',
                'source' => $source,
                'paid_at' => $now,
                'received_by' => $actorId,
                'idempotency_key' => $rowKey,
                'notes' => $options['notes'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $saved = $this->supabase->insert('invoice_payments', $payload);

            // A database created before the five payment channels existed still
            // limits invoice_payments.method to cash / bank transfer / mobile
            // payment. Widen that rule, then save the same row once more.
            if ((!$saved || empty($saved['id']))
                && str_contains((string) $this->supabase->lastErrorMessage(), 'invoice_payments_method_check')
                && $this->widenPaymentMethodConstraint()) {
                $saved = $this->supabase->insert('invoice_payments', $payload);
            }

            if (!$saved || empty($saved['id'])) {
                // The database refused the row: most likely the unique
                // idempotency key caught a simultaneous duplicate submission.
                foreach ($inserted as $created) {
                    $this->supabase->delete('invoice_payments', ['id' => $created['id']]);
                }

                if ($key !== null && $this->findByIdempotencyKey($key) !== null) {
                    $current = $this->supabase->find('sales', $saleId) ?: $fresh;

                    return [
                        'ok' => true,
                        'duplicate' => true,
                        'message' => 'This payment was already recorded.',
                        'state' => $this->financialState($current),
                        'payments_created' => 0,
                    ];
                }

                Log::error('Invoice payment row could not be saved', [
                    'sale_id' => $saleId,
                    'source' => $source,
                    'reason' => $this->supabase->lastErrorMessage(),
                ]);

                return $this->recordFail('The payment could not be saved. Please try again.');
            }

            $inserted[] = $saved;
        }

        $state = $this->recalculateSale($saleId, $fresh, $now);

        $this->auditPayment($fresh, $state, $requested, $source, $actorId, $options['notes'] ?? null);

        $message = $state['payment_status'] === self::STATUS_PAID
            ? 'Payment recorded. The invoice is now fully paid.'
            : 'Payment recorded. Outstanding balance: TZS ' . number_format($state['balance']) . '.';

        return [
            'ok' => true,
            'duplicate' => false,
            'message' => $message,
            'state' => $state,
            'payments_created' => count($inserted),
        ];
    }

    /**
     * Let invoice_payments.method accept every channel the shop offers.
     *
     * Same change as the expand_invoice_payment_methods migration, applied on
     * demand so a database that never ran it can still record CRDB, NMB,
     * M-PESA and MIX BY YAS payments. Only the local Postgres database can be
     * changed from here; a remote Supabase database needs the SQL file.
     */
    private function widenPaymentMethodConstraint(): bool
    {
        if ($this->supabase->isRemote()) {
            return false;
        }

        try {
            $connection = DB::connection();
            if ($connection->getDriverName() !== 'pgsql') {
                return false;
            }

            $methods = implode(',', array_map(
                fn (string $method) => "'" . $method . "'",
                SalePaymentService::METHODS
            ));

            $connection->statement('ALTER TABLE invoice_payments DROP CONSTRAINT IF EXISTS invoice_payments_method_check');
            $connection->statement("ALTER TABLE invoice_payments ADD CONSTRAINT invoice_payments_method_check CHECK (method IN ({$methods}))");

            Log::warning('invoice_payments.method widened to every offered payment channel.');

            return true;
        } catch (\Throwable $e) {
            Log::error('Could not widen the invoice_payments.method constraint: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Recompute the sale/invoice from its confirmed payment rows and write the
     * new figures. Only the derived columns change; nothing historical is
     * deleted or overwritten.
     */
    private function recalculateSale(int $saleId, array $sale, string $now): array
    {
        $rows = $this->paymentsForSale($saleId);
        $total = round((float) ($sale['total'] ?? 0), 2);
        $paid = $this->confirmedTotal($rows);
        $balance = max(0.0, round($total - $paid, 2));
        $status = $this->deriveStatus($total, $paid);

        $changes = [
            'payment_status' => $status,
            'amount_paid' => $paid,
            'balance' => $balance,
            'payment_method' => $rows[0]['method'] ?? ($sale['payment_method'] ?? null),
            'payment_summary' => $this->buildSummary($rows),
            'updated_at' => $now,
        ];

        if (strtolower($status) === self::STATUS_PENDING) {
            $changes['payment_summary'] = 'Credit bill — TZS ' . number_format($total) . ' outstanding';
        }

        $update = [];
        foreach ($changes as $column => $value) {
            if ($column === 'updated_at' || $this->supabase->tableHasColumn('sales', $column)) {
                $update[$column] = $value;
            }
        }

        if ($update !== []) {
            $this->supabase->update('sales', $update, ['id' => $saleId]);
        }

        return [
            'total' => $total,
            'amount_paid' => $paid,
            'balance' => $balance,
            'payment_status' => $status,
            'payments' => $rows,
        ];
    }

    /** "Cash 200,000, Mobile payment 100,000" — grouped by method, in first-seen order. */
    private function buildSummary(array $rows): string
    {
        $totals = [];
        foreach ($rows as $row) {
            $status = strtolower((string) ($row['status'] ?? 'confirmed'));
            if (!in_array($status, ['confirmed', 'completed', 'paid'], true)) {
                continue;
            }
            $method = (string) ($row['method'] ?? 'cash');
            $totals[$method] = ($totals[$method] ?? 0.0) + (float) ($row['amount'] ?? 0);
        }

        $parts = [];
        foreach ($totals as $method => $amount) {
            $parts[] = SalePaymentService::methodLabel($method) . ' ' . number_format($amount);
        }

        return implode(', ', $parts);
    }

    /**
     * Customer financial summary: derived from invoices and confirmed payments.
     *
     *  Customer Outstanding Balance = Sum of All Unpaid Invoice Balances
     *
     * Also reports total invoiced, total paid, invoice counts and (when a
     * credit_limit is stored on the customer) the available credit. Nothing is
     * stored in a second balance table; the invoices remain the truth.
     */
    public function customerSummary(int $customerId): array
    {
        $summary = [
            'customer_id' => $customerId,
            'invoice_count' => 0,
            'total_invoiced' => 0.0,
            'total_paid' => 0.0,
            'outstanding_balance' => 0.0,
            'pending_invoices' => 0,
            'partially_paid_invoices' => 0,
            'paid_invoices' => 0,
            'credit_limit' => null,
            'available_credit' => null,
        ];

        if ($customerId <= 0) {
            return $summary;
        }

        $sales = $this->supabase->query('sales', [
            'select' => '*',
            'customer_id' => 'eq.' . $customerId,
            'order' => 'created_at.desc',
            'limit' => 1000,
        ]);

        foreach ($sales as $sale) {
            $state = $this->financialState($sale);
            $summary['invoice_count']++;
            $summary['total_invoiced'] += $state['total'];
            $summary['total_paid'] += $state['amount_paid'];
            $summary['outstanding_balance'] += $state['balance'];

            if ($state['payment_status'] === self::STATUS_PAID) {
                $summary['paid_invoices']++;
            } elseif ($state['payment_status'] === self::STATUS_PARTIALLY_PAID) {
                $summary['partially_paid_invoices']++;
            } else {
                $summary['pending_invoices']++;
            }
        }

        $summary['total_invoiced'] = round($summary['total_invoiced'], 2);
        $summary['total_paid'] = round($summary['total_paid'], 2);
        $summary['outstanding_balance'] = round($summary['outstanding_balance'], 2);

        $customer = $this->supabase->find('customers', $customerId, 'id,credit_limit');

        if ($customer && isset($customer['credit_limit']) && $customer['credit_limit'] !== null) {
            $limit = (float) $customer['credit_limit'];
            $summary['credit_limit'] = $limit;
            $summary['available_credit'] = round(max(0.0, $limit - $summary['outstanding_balance']), 2);
        }

        return $summary;
    }

    /** Audit trail for a Loyal Customer credit bill (unpaid completed sale). */
    public function auditCreditBill(array $sale, $actorId): void
    {
        try {
            $number = $sale['sale_number'] ?? ('sale #' . ($sale['id'] ?? ''));

            (new AuditService($this->supabase))->recordCriticalAction(
                'credit_bill_created',
                'credit_bill_created',
                'Credit Bill Created',
                "Credit bill {$number} created for a Loyal Customer. Outstanding: TZS " . number_format((float) ($sale['total'] ?? 0)) . '.',
                [
                    'sale_id' => (int) ($sale['id'] ?? 0),
                    'sale_number' => $sale['sale_number'] ?? null,
                    'customer_id' => $sale['customer_id'] ?? null,
                    'total' => (float) ($sale['total'] ?? 0),
                    'created_by' => $actorId,
                ],
                'sale',
                (string) ($sale['id'] ?? ''),
                [],
                ['payment_status' => self::STATUS_PENDING, 'balance' => (float) ($sale['total'] ?? 0)]
            );
        } catch (\Throwable $e) {
            Log::warning('Credit bill audit failed: ' . $e->getMessage());
        }
    }

    /** The paid amount the sale row already carries (legacy aware). */
    private function storedPaidAmount(array $sale): float
    {
        $total = (float) ($sale['total'] ?? 0);

        if (array_key_exists('amount_paid', $sale) && $sale['amount_paid'] !== null && $sale['amount_paid'] !== '') {
            return min($total, (float) $sale['amount_paid']);
        }

        $status = strtolower((string) ($sale['payment_status'] ?? ''));

        return in_array($status, ['paid', 'completed'], true) ? $total : 0.0;
    }

    private function findByIdempotencyKey(string $key): ?array
    {
        $rows = $this->supabase->queryFresh('invoice_payments', [
            'select' => '*',
            'idempotency_key' => 'eq.' . $key,
            'limit' => 1,
        ]);

        return $rows[0] ?? null;
    }

    private function cleanReference($value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : mb_substr($value, 0, 255);
    }

    private function auditPayment(array $sale, array $state, float $amount, string $source, $actorId, ?string $notes): void
    {
        try {
            $number = $sale['sale_number'] ?? ('sale #' . ($sale['id'] ?? ''));

            (new AuditService($this->supabase))->recordCriticalAction(
                'invoice_payment_recorded',
                'invoice_payment_recorded',
                'Invoice Payment Received',
                'Payment of TZS ' . number_format($amount) . " recorded on invoice {$number} ({$source}). Outstanding: TZS " . number_format($state['balance']) . '.',
                [
                    'sale_id' => (int) ($sale['id'] ?? 0),
                    'sale_number' => $sale['sale_number'] ?? null,
                    'amount' => $amount,
                    'source' => $source,
                    'payment_status' => $state['payment_status'],
                    'balance' => $state['balance'],
                    'received_by' => $actorId,
                    'notes' => $notes,
                ],
                'sale',
                (string) ($sale['id'] ?? ''),
                [],
                ['payment_status' => $state['payment_status'], 'amount_paid' => $state['amount_paid'], 'balance' => $state['balance']]
            );
        } catch (\Throwable $e) {
            Log::warning('Invoice payment audit failed: ' . $e->getMessage());
        }
    }

    private function checkoutFail(string $error): array
    {
        return [
            'ok' => false,
            'error' => $error,
            'is_credit' => false,
            'is_partial' => false,
            'payment_status' => self::STATUS_PENDING,
            'payment_method' => null,
            'payment_summary' => '',
            'amount_paid' => 0.0,
            'balance' => 0.0,
            'lines' => [],
        ];
    }

    private function paymentFail(string $error): array
    {
        return ['ok' => false, 'error' => $error, 'lines' => [], 'total' => 0.0];
    }

    private function recordFail(string $message): array
    {
        return ['ok' => false, 'duplicate' => false, 'message' => $message, 'state' => null, 'payments_created' => 0];
    }
}
