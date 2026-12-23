<?php

namespace Tests\Unit;

use App\Services\Invoices\InvoicePaymentService;
use App\Services\Invoices\InvoiceService;
use App\Services\OrderWorkflowService;
use Tests\Support\FakeSupabase;
use Tests\TestCase;

/**
 * Loyal Customer credit billing, PAY INVOICE payment collection and the
 * invoice/payment ledger. Runs against the in-memory FakeSupabase, so it
 * checks this code's own rules and not a live deployment.
 */
class InvoicePaymentSystemTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'contact.phone' => '+255 710 603 637',
            'contact.whatsapp' => '+255 710 603 637',
            'contact.hours' => 'Mon – Sat: 9:00 AM – 9:00 PM',
            'info_mail.address' => 'info@worldchoiceperfume.com',
            'info_mail.name' => 'World Choice Perfume',
        ]);
    }

    private function dataset(): array
    {
        return [
            'branches' => [
                ['id' => 8, 'name' => 'Mikocheni', 'address' => 'Mikocheni B, Dar es Salaam'],
            ],
            'users' => [
                ['id' => 19, 'name' => 'Cashier One', 'role' => 'cashier', 'branch_id' => 8],
                ['id' => 20, 'name' => 'Cashier Two', 'role' => 'cashier', 'branch_id' => 8],
            ],
            'customers' => [
                ['id' => 12, 'name' => 'Amina Yusuf', 'phone' => '0754111222', 'credit_limit' => 1000000],
                ['id' => 13, 'name' => 'Ordinary Customer', 'phone' => '0754333444', 'credit_limit' => null],
            ],
            'loyal_customers' => [
                ['id' => 1, 'customer_id' => 12],
            ],
            'products' => [
                ['id' => 5, 'name' => 'Oud Royale', 'brand' => 'WCP', 'category' => 'Oil Fragrance'],
            ],
            'sales' => [
                ['id' => 101, 'sale_number' => 'SALE-101', 'branch_id' => 8, 'cashier_id' => 19, 'customer_id' => 12,
                    'subtotal' => 85000, 'discount' => 0, 'total' => 85000, 'payment_status' => 'paid',
                    'payment_method' => 'cash', 'payment_summary' => 'Cash 85,000', 'amount_paid' => 85000, 'balance' => 0,
                    'created_at' => '2026-12-01T10:00:00+00:00', 'order_id' => null],
                ['id' => 102, 'sale_number' => 'SALE-102', 'branch_id' => 8, 'cashier_id' => 19, 'customer_id' => 12,
                    'subtotal' => 250000, 'discount' => 0, 'total' => 250000, 'payment_status' => 'pending',
                    'payment_method' => null, 'payment_summary' => 'Credit bill — TZS 250,000 outstanding',
                    'amount_paid' => 0, 'balance' => 250000,
                    'created_at' => '2026-12-02T10:00:00+00:00', 'order_id' => null],
            ],
            'sale_items' => [
                ['id' => 1, 'sale_id' => 101, 'product_id' => 5, 'product_name' => 'Oud Royale', 'quantity' => 1, 'unit_price' => 85000, 'unit_cost' => 0, 'total' => 85000],
                ['id' => 2, 'sale_id' => 102, 'product_id' => 5, 'product_name' => 'Oud Royale', 'quantity' => 5, 'unit_price' => 50000, 'unit_cost' => 0, 'total' => 250000],
            ],
            'invoice_payments' => [],
            'orders' => [
                ['id' => 201, 'order_number' => 'ORD-201', 'branch_id' => 8, 'cashier_id' => null, 'assigned_to' => 19,
                    'customer_id' => 12, 'status' => 'picked', 'total' => 85000, 'payment_status' => 'unpaid',
                    'payment_method' => null, 'created_at' => '2026-12-10T08:00:00+00:00', 'served_at' => null,
                    'completed_at' => null, 'delivery_notes' => null],
            ],
            'order_items' => [
                ['id' => 11, 'order_id' => 201, 'product_id' => 5, 'product_name' => 'Oud Royale', 'quantity' => 1, 'unit_price' => 85000, 'total' => 85000],
            ],
            'stock_movements' => [],
            'audit_logs' => [],
        ];
    }

    private function creditSale(FakeSupabase $db): array
    {
        return $db->insert('sales', [
            'sale_number' => 'SALE-CREDIT-1', 'branch_id' => 8, 'cashier_id' => 19, 'customer_id' => 12,
            'subtotal' => 500000, 'discount' => 0, 'total' => 500000, 'payment_status' => 'pending',
            'payment_method' => null, 'payment_summary' => 'Credit bill — TZS 500,000 outstanding',
            'amount_paid' => 0, 'balance' => 500000, 'created_at' => now()->toIso8601String(),
        ]);
    }

    // ------------------------------------------------------------------
    // Loyal Customer eligibility and CREATE BILL
    // ------------------------------------------------------------------

    public function test_only_a_loyal_customer_can_create_a_bill(): void
    {
        $db = new FakeSupabase($this->dataset());
        $service = new InvoicePaymentService($db);

        $this->assertTrue($service->isLoyalCustomer(12));
        $this->assertFalse($service->isLoyalCustomer(13));
        $this->assertFalse($service->isLoyalCustomer(null));

        // Ordinary customer: refused on the server.
        $refused = $service->resolveCheckout(true, 13, null, [], 500000);
        $this->assertFalse($refused['ok']);
        $this->assertStringContainsString('Only Loyal Customers', $refused['error']);

        // Walk-in (no customer at all): refused.
        $walkIn = $service->resolveCheckout(true, null, null, [], 500000);
        $this->assertFalse($walkIn['ok']);

        // Loyal customer: completed sale, PENDING invoice, full balance, no payment row.
        $allowed = $service->resolveCheckout(true, 12, null, [], 500000);
        $this->assertTrue($allowed['ok']);
        $this->assertTrue($allowed['is_credit']);
        $this->assertSame('pending', $allowed['payment_status']);
        $this->assertSame(0.0, (float) $allowed['amount_paid']);
        $this->assertSame(500000.0, (float) $allowed['balance']);
        $this->assertSame([], $allowed['lines']);
        $this->assertNull($allowed['payment_method']);
    }

    public function test_normal_payment_checkout_is_unchanged(): void
    {
        $db = new FakeSupabase($this->dataset());
        $service = new InvoicePaymentService($db);

        $single = $service->resolveCheckout(false, 13, 'single', [['method' => 'cash']], 45000);
        $this->assertTrue($single['ok']);
        $this->assertSame('paid', $single['payment_status']);
        $this->assertSame(0.0, (float) $single['balance']);
        $this->assertCount(1, $single['lines']);
        $this->assertSame(45000.0, (float) $single['lines'][0]['amount']);

        $multi = $service->resolveCheckout(false, null, 'multi', [
            ['method' => 'cash', 'amount' => 20000],
            ['method' => 'mobile_payment', 'amount' => 25000],
        ], 45000);
        $this->assertTrue($multi['ok']);
        $this->assertSame('Cash 20,000, Mobile payment 25,000', $multi['payment_summary']);
        $this->assertCount(2, $multi['lines']);

        $bad = $service->resolveCheckout(false, null, 'multi', [['method' => 'cash', 'amount' => 40000]], 45000);
        $this->assertFalse($bad['ok']);
    }

    // ------------------------------------------------------------------
    // PAY INVOICE: partial -> partial -> paid, history kept
    // ------------------------------------------------------------------

    public function test_partial_payments_and_final_settlement_keep_every_payment(): void
    {
        $db = new FakeSupabase($this->dataset());
        $service = new InvoicePaymentService($db);
        $sale = $this->creditSale($db);

        $this->assertSame('pending', $service->financialState($sale)['payment_status']);

        $first = $service->recordPayment($sale, 19, [['method' => 'cash', 'amount' => 200000]], [
            'idempotency_key' => 'pay-1', 'source' => 'pay_invoice',
        ]);
        $this->assertTrue($first['ok'], $first['message']);
        $this->assertSame('partially_paid', $first['state']['payment_status']);
        $this->assertSame(200000.0, (float) $first['state']['amount_paid']);
        $this->assertSame(300000.0, (float) $first['state']['balance']);

        $second = $service->recordPayment($sale, 19, [['method' => 'mobile_payment', 'amount' => 100000]], [
            'idempotency_key' => 'pay-2', 'source' => 'pay_invoice',
        ]);
        $this->assertTrue($second['ok'], $second['message']);
        $this->assertSame('partially_paid', $second['state']['payment_status']);
        $this->assertSame(300000.0, (float) $second['state']['amount_paid']);
        $this->assertSame(200000.0, (float) $second['state']['balance']);

        // Two separate payment rows; the first one is still untouched.
        $rows = $service->paymentsForSale((int) $sale['id']);
        $this->assertCount(2, $rows);
        $this->assertSame(200000.0, (float) $rows[0]['amount']);
        $this->assertSame(100000.0, (float) $rows[1]['amount']);

        $third = $service->recordPayment($sale, 20, [['method' => 'bank_transfer', 'amount' => 200000]], [
            'idempotency_key' => 'pay-3', 'source' => 'pay_invoice',
        ]);
        $this->assertTrue($third['ok'], $third['message']);
        $this->assertSame('paid', $third['state']['payment_status']);
        $this->assertSame(0.0, (float) $third['state']['balance']);

        $saleRow = $db->find('sales', $sale['id']);
        $this->assertSame('paid', $saleRow['payment_status']);
        $this->assertSame(0.0, (float) $saleRow['balance']);
        $this->assertSame(500000.0, (float) $saleRow['amount_paid']);

        // History is preserved: all three rows remain.
        $rows = $service->paymentsForSale((int) $sale['id']);
        $this->assertCount(3, $rows);
        $this->assertSame(500000.0, (float) $service->confirmedTotal($rows));

        // The invoice equation holds: total = confirmed payments + balance.
        $this->assertSame(500000.0, (float) $rows[0]['amount'] + (float) $rows[1]['amount'] + (float) $rows[2]['amount'] + (float) $saleRow['balance']);
    }

    public function test_payment_rules_reject_zero_overpayment_and_wrong_split(): void
    {
        $db = new FakeSupabase($this->dataset());
        $service = new InvoicePaymentService($db);

        $zero = $service->validatePaymentRequest('single', 0, [['method' => 'cash']], 500000);
        $this->assertFalse($zero['ok']);

        $over = $service->validatePaymentRequest('single', 600000, [['method' => 'cash']], 500000);
        $this->assertFalse($over['ok']);
        $this->assertStringContainsString('cannot exceed', $over['error']);

        $badSplit = $service->validatePaymentRequest('multi', 300000, [
            ['method' => 'cash', 'amount' => 100000],
            ['method' => 'mobile_payment', 'amount' => 150000],
        ], 500000);
        $this->assertFalse($badSplit['ok']);
        $this->assertStringContainsString('must equal', $badSplit['error']);

        $badMethod = $service->validatePaymentRequest('single', 1000, [['method' => 'bitcoin']], 500000);
        $this->assertFalse($badMethod['ok']);

        $good = $service->validatePaymentRequest('multi', 300000, [
            ['method' => 'cash', 'amount' => 100000, 'reference' => 'R-1'],
            ['method' => 'mobile_payment', 'amount' => 200000],
        ], 500000);
        $this->assertTrue($good['ok']);
        $this->assertCount(2, $good['lines']);
        $this->assertSame('R-1', $good['lines'][0]['reference']);
    }

    public function test_a_payment_cannot_exceed_the_outstanding_balance_at_write_time(): void
    {
        $db = new FakeSupabase($this->dataset());
        $service = new InvoicePaymentService($db);
        $sale = $this->creditSale($db);

        $result = $service->recordPayment($sale, 19, [['method' => 'cash', 'amount' => 600000]], [
            'idempotency_key' => 'too-much', 'source' => 'pay_invoice',
        ]);

        $this->assertFalse($result['ok']);
        $this->assertCount(0, $service->paymentsForSale((int) $sale['id']));
        $this->assertSame(500000.0, (float) $db->find('sales', $sale['id'])['balance']);
    }

    public function test_duplicate_submission_is_not_recorded_twice(): void
    {
        $db = new FakeSupabase($this->dataset());
        $service = new InvoicePaymentService($db);
        $sale = $this->creditSale($db);

        $first = $service->recordPayment($sale, 19, [['method' => 'cash', 'amount' => 200000]], [
            'idempotency_key' => 'same-key', 'source' => 'pay_invoice',
        ]);
        $this->assertTrue($first['ok']);
        $this->assertFalse($first['duplicate']);

        $second = $service->recordPayment($sale, 19, [['method' => 'cash', 'amount' => 200000]], [
            'idempotency_key' => 'same-key', 'source' => 'pay_invoice',
        ]);
        $this->assertTrue($second['ok']);
        $this->assertTrue($second['duplicate']);
        $this->assertCount(1, $service->paymentsForSale((int) $sale['id']));
        $this->assertSame(200000.0, (float) $db->find('sales', $sale['id'])['amount_paid']);
        $this->assertSame(300000.0, (float) $db->find('sales', $sale['id'])['balance']);
    }

    public function test_a_failed_payment_write_leaves_the_balance_unchanged(): void
    {
        $db = new FakeSupabase($this->dataset());
        $service = new InvoicePaymentService($db);
        $sale = $this->creditSale($db);

        $db->failNextInvoicePaymentInsert = true;
        $result = $service->recordPayment($sale, 19, [['method' => 'cash', 'amount' => 200000]], [
            'idempotency_key' => 'will-fail', 'source' => 'pay_invoice',
        ]);

        $this->assertFalse($result['ok']);
        $this->assertCount(0, $service->paymentsForSale((int) $sale['id']));
        $saleRow = $db->find('sales', $sale['id']);
        $this->assertSame(0.0, (float) $saleRow['amount_paid']);
        $this->assertSame(500000.0, (float) $saleRow['balance']);
        $this->assertSame('pending', $saleRow['payment_status']);
    }

    public function test_only_confirmed_payments_reduce_the_balance(): void
    {
        $data = $this->dataset();
        $sale = $this->creditSale($db = new FakeSupabase($data));
        $db->insert('invoice_payments', [
            'sale_id' => $sale['id'], 'amount' => 200000, 'method' => 'cash',
            'status' => 'failed', 'source' => 'pay_invoice', 'paid_at' => now()->toIso8601String(),
        ]);

        $state = (new InvoicePaymentService($db))->financialState($sale);
        $this->assertSame(0.0, (float) $state['amount_paid']);
        $this->assertSame(500000.0, (float) $state['balance']);
        $this->assertSame('pending', $state['payment_status']);
    }

    // ------------------------------------------------------------------
    // Customer financial history / future readiness
    // ------------------------------------------------------------------

    public function test_customer_outstanding_balance_is_the_sum_of_unpaid_invoices(): void
    {
        $db = new FakeSupabase($this->dataset());
        $service = new InvoicePaymentService($db);

        // SALE-101 is paid (85,000), SALE-102 is pending for 250,000.
        $summary = $service->customerSummary(12);

        $this->assertSame(2, $summary['invoice_count']);
        $this->assertSame(85000.0, $summary['total_paid']);
        $this->assertSame(250000.0, $summary['outstanding_balance']);
        $this->assertSame(1, $summary['paid_invoices']);
        $this->assertSame(1, $summary['pending_invoices']);
        $this->assertSame(1000000.0, $summary['credit_limit']);
        $this->assertSame(750000.0, $summary['available_credit']);
    }

    public function test_legacy_sales_without_payment_columns_still_report_correctly(): void
    {
        $data = $this->dataset();
        $data['sales'][] = ['id' => 150, 'sale_number' => 'SALE-150', 'branch_id' => 8, 'cashier_id' => 19,
            'customer_id' => 12, 'subtotal' => 50000, 'discount' => 0, 'total' => 50000,
            'payment_status' => 'paid', 'created_at' => '2025-01-01T00:00:00+00:00', 'order_id' => null];
        $data['sales'][] = ['id' => 151, 'sale_number' => 'SALE-151', 'branch_id' => 8, 'cashier_id' => 19,
            'customer_id' => 12, 'subtotal' => 30000, 'discount' => 0, 'total' => 30000,
            'payment_status' => 'unpaid', 'created_at' => '2025-01-02T00:00:00+00:00', 'order_id' => null];

        $db = new FakeSupabase($data);
        $service = new InvoicePaymentService($db);

        $paid = $service->financialState($data['sales'][2]);
        $this->assertSame('paid', $paid['payment_status']);
        $this->assertSame(50000.0, (float) $paid['amount_paid']);
        $this->assertSame(0.0, (float) $paid['balance']);

        $unpaid = $service->financialState($data['sales'][3]);
        $this->assertSame('pending', $unpaid['payment_status']);
        $this->assertSame(0.0, (float) $unpaid['amount_paid']);
        $this->assertSame(30000.0, (float) $unpaid['balance']);
    }

    // ------------------------------------------------------------------
    // Invoice PDF figures and company name
    // ------------------------------------------------------------------

    public function test_invoice_shows_partial_payments_confirmed_rows_and_singular_company_name(): void
    {
        $data = $this->dataset();
        $data['sales'][1]['payment_status'] = 'partially_paid';
        $data['sales'][1]['amount_paid'] = 200000;
        $data['sales'][1]['balance'] = 300000;
        $data['invoice_payments'][] = ['id' => 1, 'sale_id' => 102, 'amount' => 200000, 'method' => 'cash',
            'status' => 'confirmed', 'paid_at' => '2026-12-03T10:00:00+00:00'];
        $db = new FakeSupabase($data);

        $invoice = (new InvoiceService($db))->forSale(102);

        $this->assertSame('SALE-102', $invoice['invoice_number']);
        $this->assertSame(250000.0, (float) $invoice['total']);
        $this->assertSame(200000.0, (float) $invoice['amount_paid']);
        $this->assertSame(50000.0, (float) $invoice['balance']);
        $this->assertSame('partially_paid', $invoice['payment_status']);
        $this->assertCount(1, $invoice['payments']);

        $business = (new InvoiceService($db))->business();
        $this->assertSame('WORLD CHOICE PERFUME', $business['name']);
    }

    // ------------------------------------------------------------------
    // Order serve: shared payment ledger, one sale, one set of payments
    // ------------------------------------------------------------------

    public function test_serving_an_order_records_payment_rows_once(): void
    {
        $db = new FakeSupabase($this->dataset());
        $workflow = new OrderWorkflowService($db);

        $result = $workflow->serve(201, 8, 19, 'Handed over', 'single', [['method' => 'cash']]);
        $this->assertTrue($result['ok'], $result['message']);

        $sales = array_values(array_filter($db->tables['sales'] ?? [], fn ($s) => (int) ($s['order_id'] ?? 0) === 201));
        $this->assertCount(1, $sales);
        $sale = $sales[0];
        $this->assertSame('paid', $sale['payment_status']);
        $this->assertSame(0.0, (float) $sale['balance']);

        $payments = array_values(array_filter($db->tables['invoice_payments'] ?? [], fn ($p) => (int) $p['sale_id'] === (int) $sale['id']));
        $this->assertCount(1, $payments);
        $this->assertSame(85000.0, (float) $payments[0]['amount']);
        $this->assertSame('cash', $payments[0]['method']);
        $this->assertSame('confirmed', $payments[0]['status']);
        $this->assertSame('order_serve', $payments[0]['source']);
        $this->assertSame(19, (int) $payments[0]['received_by']);

        // A repeat serve is refused and books no extra sale or payment.
        $again = $workflow->serve(201, 8, 19, 'Again', 'single', [['method' => 'cash']]);
        $this->assertFalse($again['ok']);
        $this->assertCount(1, array_filter($db->tables['sales'] ?? [], fn ($s) => (int) ($s['order_id'] ?? 0) === 201));
        $this->assertCount(1, array_filter($db->tables['invoice_payments'] ?? [], fn ($p) => (int) $p['sale_id'] === (int) $sale['id']));
    }

    public function test_split_payment_when_serving_is_saved_as_separate_rows(): void
    {
        $db = new FakeSupabase($this->dataset());
        $result = (new OrderWorkflowService($db))->serve(201, 8, 19, 'Handed over', 'multi', [
            ['method' => 'cash', 'amount' => 50000],
            ['method' => 'mobile_payment', 'amount' => 35000],
        ]);

        $this->assertTrue($result['ok'], $result['message']);
        $sale = array_values(array_filter($db->tables['sales'] ?? [], fn ($s) => (int) ($s['order_id'] ?? 0) === 201))[0];
        $rows = array_values(array_filter($db->tables['invoice_payments'] ?? [], fn ($p) => (int) $p['sale_id'] === (int) $sale['id']));

        $this->assertCount(2, $rows);
        $this->assertSame(50000.0, (float) $rows[0]['amount']);
        $this->assertSame(35000.0, (float) $rows[1]['amount']);
        $this->assertSame('paid', $sale['payment_status']);
        $this->assertSame('Cash 50,000, Mobile payment 35,000', $sale['payment_summary']);
    }

    public function test_payment_access_keeps_branch_and_owner_rules_and_monitor_read_only(): void
    {
        $sale = ['branch_id' => 8, 'cashier_id' => 19];
        $ownCashier = ['id' => 19, 'role' => 'cashier', 'branch_id' => 8];
        $otherCashier = ['id' => 20, 'role' => 'cashier', 'branch_id' => 8];
        $hqCashier = ['id' => 1, 'role' => 'cashier', 'branch_id' => \App\Support\BranchAccess::HEAD_QUARTERS_ID];
        $ba = ['id' => 2, 'role' => 'branch_admin', 'branch_id' => 8];
        $otherBa = ['id' => 3, 'role' => 'branch_admin', 'branch_id' => 11];
        $care = ['id' => 4, 'role' => 'customer_care', 'branch_id' => 8];
        $designer = ['id' => 5, 'role' => 'graphic_designer', 'branch_id' => 8];

        $this->assertTrue(\App\Services\Invoices\InvoiceAccess::canReceivePayment($ownCashier, $sale));
        $this->assertFalse(\App\Services\Invoices\InvoiceAccess::canReceivePayment($otherCashier, $sale));
        $this->assertTrue(\App\Services\Invoices\InvoiceAccess::canReceivePayment($ba, $sale));
        $this->assertFalse(\App\Services\Invoices\InvoiceAccess::canReceivePayment($otherBa, $sale));
        $this->assertTrue(\App\Services\Invoices\InvoiceAccess::canReceivePayment($care, $sale));
        $this->assertFalse(\App\Services\Invoices\InvoiceAccess::canReceivePayment($designer, $sale));

        // An HQ cashier monitoring this branch may read, but not receive money.
        $this->assertTrue(\App\Services\Invoices\InvoiceAccess::canSale($hqCashier, $sale, 8));
        $this->assertFalse(\App\Services\Invoices\InvoiceAccess::canReceivePayment($hqCashier, $sale, 8));
    }

    public function test_serving_with_a_wrong_split_books_no_payment_and_stays_picked(): void
    {
        $db = new FakeSupabase($this->dataset());
        $result = (new OrderWorkflowService($db))->serve(201, 8, 19, 'Handed over', 'multi', [
            ['method' => 'cash', 'amount' => 50000],
            ['method' => 'mobile_payment', 'amount' => 34000],
        ]);

        $this->assertFalse($result['ok']);
        $this->assertSame('picked', $db->find('orders', 201)['status']);
        $this->assertCount(0, array_filter($db->tables['invoice_payments'] ?? [], fn ($p) => !empty($p['sale_id'])));
    }
}
