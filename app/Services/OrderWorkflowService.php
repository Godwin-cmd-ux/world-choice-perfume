<?php

namespace App\Services;

use Carbon\Carbon;

/**
 * The staff order workflow shared by every role that owns an Orders page.
 *
 * A placed order is held for customer care first. It is written as
 * CARE_STATUS ("awaiting_care") and is invisible to the branch: no staff list
 * or detail page will return it. Customer care at that branch either releases
 * it — which is the only way an order becomes "pending" — or trashes it as
 * "failed", a status no staff list ever shows. From pending the branch works
 * it forward only:
 *
 *     awaiting_care -> pending -> picked -> served
 *                   -> failed  (trashed, never seen by the branch)
 *
 * "picked" is an exclusive claim. It is written as a compare-and-set (a PATCH
 * filtered on id AND status = 'pending'), so if two staff members click Pick on
 * the same order at the same moment exactly one PATCH still matches a row and
 * the other is told the order has gone. The rule that an order cannot be worked
 * by two people is therefore enforced by the write itself, not by anything the
 * browser does.
 *
 * Every role except Super Admin is isolated: they see all unclaimed pending
 * orders in their branch, but picked and served orders only when they are the
 * one who picked it (assigned_to, falling back to cashier_id for orders that
 * predate that column). Super Admin passes $isolated = false and a null
 * $branchId to monitor every branch and see who picked what.
 *
 * Every status change requires a note, stored in order_notes against the staff
 * member who made the change.
 */
class OrderWorkflowService
{
    /** Tab slug => the single status that tab shows. */
    public const TABS = [
        'pending' => 'pending',
        'progress' => 'picked',
        'completed' => 'served',
    ];

    /** Tab slug => the label shown on the tab. */
    public const TAB_LABELS = [
        'pending' => 'Pending Orders',
        'progress' => 'My Orders On Progress',
        'completed' => 'My Completed Orders',
    ];

    /** A placed order waiting for customer care. Branch staff never see it. */
    public const CARE_STATUS = 'awaiting_care';

    /** A trashed order: refused by customer care, never seen by the branch. */
    public const FAILED_STATUS = 'failed';

    /** Customer care's tabs, in the order they are shown. */
    public const CARE_TABS = [
        'review' => 'Awaiting Review',
        'pending' => 'Pending Orders',
        'progress' => 'My Orders On Progress',
        'completed' => 'My Completed Orders',
        'trash' => 'Trashed Orders',
    ];

    /** Customer care's own decisions: release the order, or trash it. */
    public const CARE_TRANSITIONS = [
        self::CARE_STATUS => ['pending', self::FAILED_STATUS],
    ];

    /** The only status changes the system allows. */
    public const TRANSITIONS = [
        'pending' => ['picked'],
        'picked' => ['served'],
        'served' => [],
    ];

    /** Longest personal label we will store. */
    public const LABEL_MAX = 120;

    /** An order waiting less than this is still fresh, not yet a problem. */
    public const WAIT_WARN_MINUTES = 10;

    /** An order waiting this long is called out as late on a monitor view. */
    public const WAIT_LATE_MINUTES = 30;

    private OrderStockService $stock;

    public function __construct(private SupabaseService $supabase)
    {
        $this->stock = new OrderStockService($supabase);
    }

    /**
     * The validation rules a status change has to satisfy. The note is not
     * optional: a status change without one is rejected before any write.
     */
    public function statusChangeRules(): array
    {
        // The allowed *targets* are the values of TRANSITIONS, not its keys.
        // Using the keys would let "pending" through, which would silently
        // re-open an order that has already been picked or served.
        $targets = [];
        foreach (self::TRANSITIONS as $allowed) {
            foreach ($allowed as $status) {
                $targets[$status] = true;
            }
        }

        return [
            'status' => 'required|in:' . implode(',', array_keys($targets)),
            'note' => 'required|string|max:2000',
        ];
    }

    /**
     * Clamp an untrusted tab slug to a real tab, defaulting to Pending.
     */
    public function resolveTab(?string $slug): string
    {
        return is_string($slug) && array_key_exists($slug, self::TABS) ? $slug : 'pending';
    }

    /**
     * Clamp an untrusted tab slug to one of Customer Care's tabs.
     *
     * Care starts on the review queue rather than the branch queue: nothing
     * reaches the branch until care has cleared it.
     */
    public function resolveCareTab(?string $slug): string
    {
        return is_string($slug) && array_key_exists($slug, self::CARE_TABS) ? $slug : 'review';
    }

    public function statusFor(string $tab): string
    {
        return match ($tab) {
            'review' => self::CARE_STATUS,
            'trash' => self::FAILED_STATUS,
            default => self::TABS[$tab] ?? 'pending',
        };
    }

    /**
     * Whether the order sits with this staff member.
     *
     * assigned_to is the canonical picker column, but orders created before
     * that column existed only ever had cashier_id written, so both have to be
     * checked or older orders would look unowned.
     */
    public function isOwnedBy(array $order, $userId): bool
    {
        if ($userId === null) {
            return false;
        }

        foreach (['assigned_to', 'cashier_id'] as $column) {
            if (isset($order[$column]) && (string) $order[$column] === (string) $userId) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many orders sit behind each tab.
     *
     * One pass over the branch gives all three counts without a round trip per
     * tab. $isolated is false for Super Admin, who counts the whole branch.
     */
    public function counts(?int $branchId, $userId, bool $isolated = true): array
    {
        $counts = ['pending' => 0, 'progress' => 0, 'completed' => 0, 'review' => 0, 'trash' => 0];

        $params = [
            'select' => 'status,assigned_to,cashier_id',
            'limit' => 1000,
        ];
        if ($branchId !== null) {
            $params['branch_id'] = "eq.{$branchId}";
        }

        foreach ($this->supabase->query('orders', $params) as $row) {
            $status = $row['status'] ?? 'pending';

            if ($status === self::CARE_STATUS) {
                $counts['review']++;
            } elseif ($status === self::FAILED_STATUS) {
                $counts['trash']++;
            } elseif ($status === 'pending') {
                $counts['pending']++;
            } elseif (in_array($status, ['picked', 'served'], true) && (!$isolated || $this->isOwnedBy($row, $userId))) {
                $counts[$status === 'picked' ? 'progress' : 'completed']++;
            }
        }

        return $counts;
    }

    /**
     * The orders shown on one tab.
     *
     * $isolated is false only for Super Admin, who sees every order in the
     * branch regardless of who picked it.
     */
    public function tabRows(?int $branchId, string $tab, $userId, bool $isolated = true, ?string $search = null)
    {
        $status = $this->statusFor($tab);

        $params = [
            'select' => $this->listSelect(),
            'status' => "eq.{$status}",
            'order' => 'created_at.desc',
            'limit' => 200,
        ];
        if ($branchId !== null) {
            $params['branch_id'] = "eq.{$branchId}";
        }

        $rows = $this->supabase->query('orders', $params);

        // Pending work belongs to whoever gets there first, so it is not
        // filtered, and neither is a status nobody has claimed yet (an order
        // waiting for care has no owner). Picked and served work belongs to the
        // staff member who picked it, so a colleague's order never reaches this
        // list.
        if ($isolated && in_array($status, ['picked', 'served'], true)) {
            $rows = array_values(array_filter($rows, fn($o) => $this->isOwnedBy($o, $userId)));
        }

        $orders = collect($rows)->map(fn($o) => $this->cast($o));

        // Loyal Customer flag so the app can offer partial payment and credit.
        $loyalIds = array_flip((new \App\Services\Invoices\InvoicePaymentService($this->supabase))->loyalCustomerIds());
        $orders = $orders->map(function ($o) use ($loyalIds) {
            $o->is_loyal = isset($loyalIds[(int) ($o->customer_id ?? 0)]);

            return $o;
        });

        return $this->applySearch($orders, $search);
    }

    /**
     * Display names for the staff members who picked the given orders.
     *
     * Fetched as its own lookup instead of embedded on the order query: an
     * embed has to name the assigned_to foreign key exactly, and getting that
     * name wrong fails the whole Orders page for every role.
     */
    public function pickerNames($orders): array
    {
        $ids = [];

        foreach ($orders as $order) {
            $row = (array) $order;
            if (!empty($row['assigned_to'])) {
                $ids[(string) $row['assigned_to']] = true;
            }
        }

        return $this->staffNames(array_keys($ids));
    }

    /**
     * Display names for the given staff ids, keyed by id.
     */
    public function staffNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(fn($id) => (string) $id, $ids),
            fn($id) => $id !== ''
        )));

        if ($ids === []) {
            return [];
        }

        $names = [];
        foreach ($this->supabase->query('users', [
            'select' => 'id,name',
            'id' => 'in.(' . implode(',', $ids) . ')',
            'limit' => count($ids),
        ]) as $user) {
            $names[(string) $user['id']] = $user['name'] ?? 'Staff';
        }

        return $names;
    }

    /**
     * When the order entered the state it is in right now.
     *
     * A pending order is measured from created_at, a picked one from the moment
     * it was claimed and a served one from when it was handed over. Measuring
     * everything from created_at would make a well-run order look slow purely
     * because it took a while to serve.
     */
    public function waitingSince($order): ?Carbon
    {
        $row = (array) $order;

        $column = match ($row['status'] ?? 'pending') {
            'served' => 'served_at',
            'picked' => 'assigned_at',
            default => 'created_at',
        };

        // A row written before a timestamp existed is still measured from when
        // it arrived rather than showing nothing at all.
        return $this->toCarbon($row[$column] ?? null) ?? $this->toCarbon($row['created_at'] ?? null);
    }

    /**
     * Add the waiting fields a monitor view needs to each order:
     * waiting_since, waiting_minutes, waiting_label and waiting_tone.
     */
    public function decorateWaitingTimes($orders)
    {
        return $orders->map(function ($order) {
            $since = $this->waitingSince($order);
            $minutes = $since === null ? null : (int) abs($since->diffInMinutes(now()));

            $order->waiting_since = $since;
            $order->waiting_minutes = $minutes;
            $order->waiting_label = $this->humanDuration($minutes);
            $order->waiting_tone = $this->waitTone($minutes);

            return $order;
        });
    }

    /**
     * A wait written the way it is said out loud: 45m, 2h 10m, 1d 4h.
     */
    public function humanDuration(?int $minutes): string
    {
        if ($minutes === null) {
            return '—';
        }

        if ($minutes < 1) {
            return 'just now';
        }

        if ($minutes < 60) {
            return $minutes . 'm';
        }

        if ($minutes < 1440) {
            return intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'm';
        }

        return intdiv($minutes, 1440) . 'd ' . intdiv($minutes % 1440, 60) . 'h';
    }

    /**
     * How the unclaimed queue at this branch is doing.
     *
     * Loaded apart from the active tab so the queue can be watched from any
     * tab, including while looking at orders that are already completed.
     */
    public function pendingWatch(?int $branchId): array
    {
        $params = [
            'select' => 'created_at',
            'status' => 'eq.pending',
            'order' => 'created_at.asc',
            'limit' => 500,
        ];
        if ($branchId !== null) {
            $params['branch_id'] = "eq.{$branchId}";
        }

        $rows = $this->supabase->query('orders', $params);

        $waits = [];
        foreach ($rows as $row) {
            $minutes = $this->minutesSince($row['created_at'] ?? null);
            if ($minutes !== null) {
                $waits[] = $minutes;
            }
        }

        $longest = $waits === [] ? null : max($waits);

        return [
            'count' => count($rows),
            'longest_minutes' => $longest,
            'longest_label' => $this->humanDuration($longest),
            'late_count' => count(array_filter($waits, fn($m) => $m >= self::WAIT_LATE_MINUTES)),
        ];
    }

    /**
     * Who is carrying the open work at this branch.
     *
     * One pass over the branch grouped by whoever picked each order, so a
     * supervisor can see who has picked what and who has been holding on to an
     * order the longest. Pending orders are left out on purpose: they belong to
     * nobody until somebody claims them, so counting them here would blame the
     * queue on a staff member.
     */
    public function teamActivity(?int $branchId)
    {
        $params = [
            'select' => 'status,assigned_to,cashier_id,created_at,assigned_at',
            'limit' => 1000,
        ];
        if ($branchId !== null) {
            $params['branch_id'] = "eq.{$branchId}";
        }

        $team = [];
        $ids = [];

        foreach ($this->supabase->query('orders', $params) as $row) {
            $status = $row['status'] ?? 'pending';

            if ($status === 'pending') {
                continue;
            }

            $staffId = $row['assigned_to'] ?? ($row['cashier_id'] ?? null);

            if (empty($staffId)) {
                continue;
            }

            $key = (string) $staffId;
            $ids[$key] = true;

            $team[$key] ??= [
                'id' => $key,
                'name' => 'Staff',
                'open' => 0,
                'served' => 0,
                'longest_open_minutes' => null,
            ];

            if ($status === 'served') {
                $team[$key]['served']++;
                continue;
            }

            $team[$key]['open']++;

            $held = $this->minutesSince($row['assigned_at'] ?? $row['created_at'] ?? null);

            if ($held !== null && ($team[$key]['longest_open_minutes'] === null || $held > $team[$key]['longest_open_minutes'])) {
                $team[$key]['longest_open_minutes'] = $held;
            }
        }

        $names = $this->staffNames(array_keys($ids));

        return collect($team)
            ->map(function ($member) use ($names) {
                $member['name'] = $names[$member['id']] ?? 'Staff';
                $member['longest_open_label'] = $this->humanDuration($member['longest_open_minutes']);
                $member['longest_open_tone'] = $this->waitTone($member['longest_open_minutes']);

                return (object) $member;
            })
            ->sortByDesc(fn($member) => [$member->open, $member->longest_open_minutes ?? -1])
            ->values();
    }

    /**
     * Load one order for a detail page, applying the same isolation rule as the
     * tabs so a staff member cannot reach a colleague's order by guessing an id.
     */
    public function findForShow(int $orderId, ?int $branchId, $userId, bool $isolated = true, bool $includeCareOnly = false): ?object
    {
        $order = $this->supabase->find('orders', $orderId, $this->showSelect());

        if (!$order || ($branchId !== null && (int) $order['branch_id'] !== $branchId)) {
            return null;
        }

        $status = $order['status'] ?? 'pending';
        $careOnly = in_array($status, [self::CARE_STATUS, self::FAILED_STATUS], true);

        // An order that has not been released by customer care is invisible to
        // everyone else, even to someone who knows its id. Only Customer Care
        // passes $includeCareOnly and gets to open it.
        if ($careOnly && !$includeCareOnly) {
            return null;
        }

        if ($isolated && !$careOnly && $status !== 'pending' && !$this->isOwnedBy($order, $userId)) {
            return null;
        }

        $order = $this->cast($order);
        $order->is_loyal = (new \App\Services\Invoices\InvoicePaymentService($this->supabase))
            ->isLoyalCustomer($order->customer_id ?? 0);

        return $order;
    }

    /**
     * Customer care's decision on a held order: release it to the branch as
     * pending, or trash it as failed.
     *
     * Written as a compare-and-set on status = awaiting_care, so a decision is
     * taken exactly once: a second care member holding the same order open is
     * told it has already been decided instead of overwriting the first answer.
     *
     * @return array{ok: bool, message: string}
     */
    public function decide(int $orderId, ?int $branchId, $userId, string $decision, ?string $note): array
    {
        if (!in_array($decision, ['pending', self::FAILED_STATUS], true)) {
            return $this->fail('An order can only be released to pending or trashed as failed.');
        }

        $order = $this->supabase->find('orders', $orderId);

        if (!$order || ($branchId !== null && (int) $order['branch_id'] !== $branchId)) {
            return $this->fail('Order not found.');
        }

        if (($order['status'] ?? '') !== self::CARE_STATUS) {
            return $this->fail($this->staleMessage($order, $order['status'] ?? null));
        }

        $now = now()->toIso8601String();

        $changes = [
            'status' => $decision,
            'updated_at' => $now,
        ];

        // A trashed order keeps the moment it was refused, using the column
        // orders already had for it.
        if ($decision === self::FAILED_STATUS) {
            $changes['cancelled_at'] = $now;
        }

        $updated = $this->supabase->update('orders', $changes, ['id' => $orderId, 'status' => self::CARE_STATUS]);

        if (empty($updated)) {
            return $this->fail($this->staleMessage($this->supabase->find('orders', $orderId) ?: [], null));
        }

        $this->recordNote($orderId, $note, $userId);
        $this->audit($order, $decision, self::CARE_STATUS, $orderId, $note);

        return [
            'ok' => true,
            'message' => $decision === self::FAILED_STATUS
                ? 'Order trashed. It is now failed and the branch will not see it.'
                : 'Order released. It is now in the branch\'s pending queue.',
        ];
    }

    /**
     * Claim a pending order for this staff member.
     *
     * @return array{ok: bool, message: string}
     */
    public function pick(int $orderId, ?int $branchId, $userId, ?string $note): array
    {
        $order = $this->supabase->find('orders', $orderId);

        if (!$order || ($branchId !== null && (int) $order['branch_id'] !== $branchId)) {
            return $this->fail('Order not found.');
        }

        $current = $order['status'] ?? 'pending';

        if (!in_array('picked', self::TRANSITIONS[$current] ?? [], true)) {
            return $this->fail($this->staleMessage($order, $current));
        }

        $now = now()->toIso8601String();

        // Compare-and-set. Only a row that is still pending can match, so only
        // one staff member can win this claim; the loser falls through to the
        // re-read below and is told the order has gone.
        $updated = $this->supabase->update('orders', [
            'status' => 'picked',
            'assigned_to' => $userId,
            'cashier_id' => $userId,
            'assigned_at' => $now,
            'updated_at' => $now,
        ], ['id' => $orderId, 'status' => 'pending']);

        if (empty($updated)) {
            return $this->fail($this->staleMessage($this->supabase->find('orders', $orderId) ?: [], null));
        }

        $this->recordNote($orderId, $note, $userId);
        $this->audit($order, 'picked', $current, $orderId, $note);

        return ['ok' => true, 'message' => 'Order picked. It is now in My Orders On Progress.'];
    }

    /**
     * Mark this staff member's picked order as served.
     *
     * Serving is the final step, so — like completing a sale — it collects the
     * payment first: single method or a split across several methods, using
     * the same SalePaymentService and the same rules as every sale checkout.
     * The collected payment is stored on the order and copied to the sale it
     * creates.
     *
     * @param  array<int, array{method?: string, amount?: mixed}>  $payments
     * @return array{ok: bool, message: string}
     */
    public function serve(int $orderId, ?int $branchId, $userId, ?string $note, ?string $paymentMode = null, array $payments = [], bool $createBill = false, bool $partialPayment = false, $initialPayment = null): array
    {
        $order = $this->supabase->find('orders', $orderId);

        if (!$order || ($branchId !== null && (int) $order['branch_id'] !== $branchId)) {
            return $this->fail('Order not found.');
        }

        if (!$this->isOwnedBy($order, $userId)) {
            return $this->fail('This order was picked by another staff member. Only they can serve it.');
        }

        $current = $order['status'] ?? 'pending';

        if (!in_array('served', self::TRANSITIONS[$current] ?? [], true)) {
            return $this->fail($this->staleMessage($order, $current));
        }

        $total = round((float) ($order['total'] ?? 0), 2);
        $invoicePayments = new \App\Services\Invoices\InvoicePaymentService($this->supabase);

        $lines = [];
        $primaryMethod = null;
        $summary = '';
        $paymentState = 'paid';

        if ($createBill) {
            // Serve on credit: only a Loyal Customer, no payment collected.
            if (empty($order['customer_id'])) {
                return $this->fail('Select a Loyal Customer before creating a bill.');
            }

            if (!$invoicePayments->isLoyalCustomer($order['customer_id'])) {
                return $this->fail('Only Loyal Customers can be billed. Assign Loyal Customer status in Customer Care first.');
            }

            $paymentState = 'pending';
            $summary = 'Credit bill — TZS ' . number_format($total) . ' outstanding';
        } elseif ($partialPayment) {
            // Partial payment: only a Loyal Customer, initial amount greater
            // than zero and less than the full order total.
            if (empty($order['customer_id'])) {
                return $this->fail('Select a Loyal Customer before accepting a partial payment.');
            }

            if (!$invoicePayments->isLoyalCustomer($order['customer_id'])) {
                return $this->fail('Only Loyal Customers can make a partial payment. Ordinary customers must pay the full amount.');
            }

            $initial = round((float) $initialPayment, 2);

            if ($initial <= 0) {
                return $this->fail('The initial payment must be greater than zero.');
            }

            if ($total > 0.005 && $initial >= $total - 0.005) {
                return $this->fail('The initial payment must be less than the order total. Use full payment instead.');
            }

            $checked = $invoicePayments->validatePaymentRequest((string) $paymentMode, $initial, $payments, $total);

            if (!$checked['ok']) {
                return $this->fail($checked['error']);
            }

            $lines = $checked['lines'];
            $primaryMethod = $lines[0]['method'] ?? null;
            $summary = $invoicePayments->summaryForLines($lines);
            $paymentState = 'partially_paid';
        } else {
            // Full payment: the exact same single/split rules as a sale checkout
            // (SalePaymentService), checked against the order total.
            if (!in_array((string) $paymentMode, ['single', 'multi'], true)) {
                return $this->fail('Choose a payment method (single or split payment) before serving the order.');
            }

            $paymentResult = (new \App\Services\SalePaymentService())->resolve(
                (string) $paymentMode,
                $payments,
                $total
            );

            if (!$paymentResult['ok']) {
                return $this->fail($paymentResult['error']);
            }

            $lines = $paymentResult['lines'] ?? [[
                'method' => $paymentResult['primary_method'],
                'amount' => $total,
                'reference' => null,
            ]];

            foreach ($lines as $line) {
                if (!in_array((string) ($line['method'] ?? ''), \App\Services\SalePaymentService::METHODS, true)) {
                    return $this->fail('Choose a valid payment method.');
                }
            }

            $primaryMethod = $paymentResult['primary_method'];
            $summary = $paymentResult['payment_summary'];
        }

        $collectedPayment = [
            'status' => $paymentState === 'paid' ? 'paid' : ($paymentState === 'partially_paid' ? 'partial' : 'pending'),
            'method' => $primaryMethod,
            'summary' => $summary,
        ];

        // Record the one sale that belongs to this order BEFORE the status
        // flips. If the sale cannot be recorded the order stays "picked" and
        // the staff member is told, instead of leaving a served order with no
        // sale in the books. OrderSaleService is idempotent (sales.order_id is
        // unique), so a retry or a racing request can never make a second one.
        $saleResult = (new \App\Services\Invoices\OrderSaleService($this->supabase))
            ->ensureSaleForOrder($order, $userId, 'order served', $collectedPayment);

        if (!$saleResult['ok']) {
            return $this->fail('The order was not served because its sale could not be recorded: ' . $saleResult['message']);
        }

        $saleId = (int) ($saleResult['sale_id'] ?? 0);
        $saleRow = $saleId > 0 ? $this->supabase->find('sales', $saleId) : null;

        // If a later step fails and this call created the sale a moment ago,
        // remove it again so the order stays picked without a half-made sale.
        $rollbackSale = function () use ($saleResult, $saleId, $orderId) {
            if (!empty($saleResult['created']) && $saleId > 0) {
                $this->supabase->delete('invoice_payments', ['sale_id' => $saleId]);
                $this->supabase->delete('sale_items', ['sale_id' => $saleId]);
                $this->supabase->delete('sales', ['id' => $saleId, 'order_id' => $orderId]);
            }
        };

        if ($saleRow && $lines !== []) {
            // Money received is recorded as its own traceable payment rows on
            // the generated invoice/sale (same ledger as PAY INVOICE). The
            // idempotency key is tied to the order, so a retry or a racing
            // request can never book the payment twice.
            $paymentRecord = $invoicePayments->recordPayment(
                $saleRow,
                $userId,
                $lines,
                [
                    'idempotency_key' => 'order-serve-' . $orderId,
                    'source' => 'order_serve',
                    'order_id' => $orderId,
                    'notes' => "Order {$order['order_number']} served",
                ]
            );

            if (!$paymentRecord['ok']) {
                $rollbackSale();

                return $this->fail('The order was not served because the payment could not be recorded: ' . $paymentRecord['message']);
            }
        } elseif ($saleRow && $createBill) {
            $invoicePayments->auditCreditBill($saleRow, $userId);
        }

        $now = now()->toIso8601String();

        // assigned_to is deliberately left untouched: the picker stays on the
        // order after serving so My Completed Orders can still find it.
        $serveData = [
            'status' => 'served',
            'served_at' => $now,
            'completed_at' => $now,
            'payment_status' => match ($paymentState) {
                'paid' => 'paid',
                'partially_paid' => 'partial',
                default => 'pending',
            },
            'payment_method' => $primaryMethod,
            'paid_at' => $paymentState === 'paid' ? $now : null,
            'updated_at' => $now,
        ];

        $updated = $this->supabase->update('orders', $serveData, ['id' => $orderId, 'status' => 'picked']);

        if (empty($updated)) {
            $rollbackSale();
            return $this->fail($this->staleMessage($this->supabase->find('orders', $orderId) ?: [], null));
        }

        // The handover is the moment the branch's stock actually leaves the
        // shelf, so every role that can complete an order deducts it here.
        // The "order" reference in stock_movements keeps that to once, and the
        // generated sale points at it rather than deducting a second time.
        $stock = $this->stock->deductForOrder($order, $userId, $saleResult['sale_id']);

        $this->recordNote($orderId, $note, $userId);
        $this->audit($order, 'served', $current, $orderId, $note);

        $message = 'Order served. It is now in My Completed Orders.';
        if (!empty($saleResult['sale_number'])) {
            $message .= ' Sale ' . $saleResult['sale_number'] . ' was recorded.';
        }

        if (!$stock['ok']) {
            $message .= ' ' . $stock['message'];
        } elseif (!$stock['already'] && $stock['skipped'] !== []) {
            $message .= ' Some items were short in stock and only the available units were deducted.';
        }

        return ['ok' => true, 'message' => $message];
    }

    /**
     * Save, edit or clear the personal label the picking staff member gave this
     * order.
     *
     * Ownership is checked here on the server, so changing the order id in the
     * request does not let one staff member label a colleague's order. An empty
     * value clears the label. Clearing is allowed once served, so a label can
     * be corrected after the order has moved to My Completed Orders.
     *
     * @return array{ok: bool, message: string}
     */
    public function savePersonalName(int $orderId, ?int $branchId, $userId, ?string $name, bool $isSuperAdmin = false): array
    {
        $order = $this->supabase->find('orders', $orderId);

        if (!$order || ($branchId !== null && (int) $order['branch_id'] !== $branchId)) {
            return $this->fail('Order not found.');
        }

        if (!$isSuperAdmin && !$this->isOwnedBy($order, $userId)) {
            return $this->fail('You can only name orders that you picked.');
        }

        $name = trim((string) $name);
        $name = $name === '' ? null : $name;

        if ($name !== null && mb_strlen($name) > self::LABEL_MAX) {
            return $this->fail('The personal name must be ' . self::LABEL_MAX . ' characters or fewer.');
        }

        $updated = $this->supabase->update('orders', [
            'personal_order_name' => $name,
            'updated_at' => now()->toIso8601String(),
        ], ['id' => $orderId]);

        if (empty($updated)) {
            $reason = $this->supabase->lastErrorMessage();

            return $this->fail('Could not save the personal name. ' . ($reason ?: 'Please try again.'));
        }

        return [
            'ok' => true,
            'message' => $name === null ? 'Personal name cleared.' : 'Personal name saved.',
        ];
    }

    /**
     * Fresh, attention or late. Served work is never late: it is finished.
     */
    private function waitTone(?int $minutes): string
    {
        if ($minutes === null) {
            return 'unknown';
        }

        if ($minutes >= self::WAIT_LATE_MINUTES) {
            return 'late';
        }

        return $minutes >= self::WAIT_WARN_MINUTES ? 'warn' : 'ok';
    }

    /**
     * Whole minutes between a stored timestamp and now, or null when the
     * timestamp is missing or unreadable.
     */
    private function minutesSince($value): ?int
    {
        $moment = $this->toCarbon($value);

        return $moment === null ? null : (int) abs($moment->diffInMinutes(now()));
    }

    private function toCarbon($value): ?Carbon
    {
        if (empty($value)) {
            return null;
        }

        try {
            return $value instanceof Carbon ? $value : Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Turn a raw PostgREST row into the object shape the views already use.
     */
    public function cast(array $row): object
    {
        foreach (['cashier', 'customer', 'branch'] as $relation) {
            if (isset($row[$relation]) && is_array($row[$relation])) {
                $row[$relation] = (object) $row[$relation];
            }
        }

        if (isset($row['items'])) {
            $row['items'] = collect($row['items'])->map(function ($item) {
                if (isset($item['product']) && is_array($item['product'])) {
                    $item['product'] = (object) $item['product'];
                }

                return (object) $item;
            });
        }

        if (isset($row['notes'])) {
            $row['notes'] = collect($row['notes'])
                ->sortBy('created_at')
                ->map(fn($n) => (object) $n)
                ->values();
        }

        return (object) $row;
    }

    /**
     * Filter the rows a tab already returned by order number or personal name.
     *
     * Done in memory on the fetched rows so it inherits that tab's ownership
     * filter and can never surface another staff member's orders. The official
     * order number and the personal label are both searchable.
     */
    private function applySearch($orders, ?string $search)
    {
        $needle = mb_strtolower(trim((string) $search));

        if ($needle === '') {
            return $orders;
        }

        return $orders->filter(function ($order) use ($needle) {
            $number = mb_strtolower((string) ($order->order_number ?? ''));
            $label = mb_strtolower(trim((string) ($order->personal_order_name ?? '')));

            return str_contains($number, $needle) || ($label !== '' && str_contains($label, $needle));
        })->values();
    }

    /**
     * Columns for the tab list.
     *
     * The leading * carries personal_order_name once its migration has been
     * run, and is simply absent before that, so the same select works either
     * way. Naming the column explicitly would make PostgREST reject the whole
     * query on an installation that has not run the migration yet.
     *
     * The branch embed is what fills the Branch column on the super admin
     * monitor, which shows orders for every branch at once and so has nothing
     * else to tell the origins apart by. Roles scoped to a single branch
     * simply ignore it.
     */
    private function listSelect(): string
    {
        return '*, customer:customers(id,name,phone), items:order_items(*, product:products(id,name,brand)), branch:branches(id,name)';
    }

    private function showSelect(): string
    {
        return '*, cashier:users!orders_cashier_id_fkey(id,name), customer:customers(*), items:order_items(*, product:products(id,name,brand)), branch:branches(id,name,address), notes:order_notes(*)';
    }

    /**
     * Store the note that travels with a status change, when one was written.
     *
     * Customer care may move an order forward without an update, so an empty
     * note writes no order_notes row at all rather than a blank one.
     */
    private function recordNote(int $orderId, ?string $note, $userId): void
    {
        $note = trim((string) $note);

        if ($note === '') {
            return;
        }

        $now = now()->toIso8601String();

        $this->supabase->insert('order_notes', [
            'order_id' => $orderId,
            'note' => $note,
            'created_by' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function audit(array $order, string $next, string $previous, int $orderId, ?string $note): void
    {
        (new \App\Services\AuditService())->recordCriticalAction(
            'order_status_changed',
            'order_status_changed',
            'Order Status Changed',
            "Order {$order['order_number']} status changed to {$next}.",
            [
                'order_id' => $orderId,
                'order_number' => $order['order_number'],
                'total' => $order['total'] ?? null,
                'note' => $note,
            ],
            'orders',
            (string) $orderId,
            ['status' => $previous],
            ['status' => $next]
        );
    }

    /**
     * What to tell the staff member when a claim lost the race, or when the
     * order has already moved past the requested status.
     */
    private function staleMessage(array $order, ?string $knownStatus): string
    {
        $status = $knownStatus ?? ($order['status'] ?? null);

        if ($status === self::CARE_STATUS) {
            return 'This order is still waiting for customer care to review it.';
        }

        if ($status === self::FAILED_STATUS) {
            return 'This order was trashed by customer care.';
        }

        if ($status === 'picked') {
            return 'This order has already been picked by another staff member.';
        }

        if ($status === 'served') {
            return 'This order has already been served.';
        }

        if ($status === null) {
            return 'This order is no longer available. Please refresh and try again.';
        }

        return 'This order is now "' . $status . '". Please refresh and try again.';
    }

    private function fail(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
