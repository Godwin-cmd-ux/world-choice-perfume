<?php

namespace Tests\Unit;

use App\Services\Invoices\InvoiceAccess;
use App\Services\Invoices\InvoiceService;
use App\Services\Invoices\OrderSaleService;
use App\Services\OrderWorkflowService;
use Tests\Support\FakeSupabase;
use Tests\TestCase;

/**
 * Invoice rendering, the order -> sale link, idempotency, rollback and access
 * rules. These run against an in-memory data layer, so they check this code's
 * own logic rather than a real deployment.
 */
class InvoiceSystemTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'contact.phone' => '+255 710 603 637',
            'contact.whatsapp' => '+255 710 603 637',
            'contact.hours' => 'Mon – Sat: 9:00 AM – 9:00 PM',
            'info_mail.address' => 'info@worldchoiceperfume.com',
            'info_mail.name' => 'World Choice Perfumes',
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
                ['id' => 12, 'name' => 'Amina Yusuf', 'phone' => '0754111222', 'email' => 'amina@example.co.tz', 'whatsapp' => null],
            ],
            'products' => [
                ['id' => 5, 'name' => 'Oud Royale', 'brand' => 'WCP', 'category' => 'Oil Fragrance'],
                ['id' => 6, 'name' => 'Rose Musk', 'brand' => 'WCP', 'category' => 'Oil Fragrance'],
            ],
            'sales' => [
                [
                    'id' => 101, 'sale_number' => 'SALE-101', 'branch_id' => 8, 'cashier_id' => 19, 'customer_id' => 12,
                    'subtotal' => 90000, 'discount' => 5000, 'total' => 85000, 'payment_status' => 'paid',
                    'payment_method' => 'cash', 'payment_summary' => 'Cash 85000', 'created_at' => '2026-12-01T10:00:00+00:00',
                    'notes' => null, 'order_id' => null,
                ],
                [
                    'id' => 102, 'sale_number' => 'SALE-102', 'branch_id' => 8, 'cashier_id' => 20, 'customer_id' => null,
                    'subtotal' => 10000, 'discount' => 0, 'total' => 10000, 'payment_status' => 'paid',
                    'payment_method' => 'cash', 'payment_summary' => 'Cash 10000', 'created_at' => '2026-12-02T11:00:00+00:00',
                    'notes' => null, 'order_id' => null,
                ],
            ],
            'sale_items' => [
                ['id' => 1, 'sale_id' => 101, 'product_id' => 5, 'product_name' => 'Oud Royale 50ml', 'quantity' => 2, 'unit_price' => 30000, 'unit_cost' => 10000, 'total' => 60000],
                ['id' => 2, 'sale_id' => 101, 'product_id' => 6, 'product_name' => null, 'quantity' => 1, 'unit_price' => 30000, 'unit_cost' => 10000, 'total' => 30000],
                ['id' => 3, 'sale_id' => 102, 'product_id' => 6, 'product_name' => 'Rose Musk 10ml', 'quantity' => 1, 'unit_price' => 10000, 'unit_cost' => 3000, 'total' => 10000],
            ],
            'orders' => [
                ['id' => 201, 'order_number' => 'ORD-201', 'branch_id' => 8, 'cashier_id' => null, 'assigned_to' => 19, 'customer_id' => 12, 'status' => 'picked', 'total' => 85000, 'payment_status' => 'unpaid', 'payment_method' => 'cash', 'created_at' => '2026-12-10T08:00:00+00:00', 'served_at' => null, 'completed_at' => null, 'delivery_notes' => null],
                ['id' => 202, 'order_number' => 'ORD-202', 'branch_id' => 8, 'cashier_id' => 19, 'assigned_to' => 19, 'customer_id' => null, 'status' => 'served', 'total' => 20000, 'payment_status' => 'paid', 'payment_method' => 'mobile_payment', 'created_at' => '2026-09-01T08:00:00+00:00', 'served_at' => '2026-09-02T09:00:00+00:00', 'completed_at' => '2026-09-02T09:00:00+00:00', 'delivery_notes' => null],
            ],
            'order_items' => [
                ['id' => 11, 'order_id' => 201, 'product_id' => 5, 'product_name' => null, 'quantity' => 2, 'unit_price' => 30000, 'total' => 60000],
                ['id' => 12, 'order_id' => 201, 'product_id' => 6, 'product_name' => null, 'quantity' => 1, 'unit_price' => 30000, 'total' => 30000],
                ['id' => 13, 'order_id' => 202, 'product_id' => 6, 'product_name' => 'Rose Musk (old name)', 'quantity' => 2, 'unit_price' => 10000, 'total' => 20000],
            ],
            'stock_movements' => [],
            'audit_logs' => [],
        ];
    }

    // ------------------------------------------------------------------
    // Invoice rendering
    // ------------------------------------------------------------------

    public function test_sale_invoice_uses_only_that_sales_items_and_stored_figures(): void
    {
        $db = new FakeSupabase($this->dataset());
        $invoice = (new InvoiceService($db))->forSale(101);

        $this->assertSame('SALE-101', $invoice['invoice_number']);
        $this->assertSame(85000.0, (float) $invoice['total']);
        $this->assertSame(90000.0, (float) $invoice['subtotal']);
        $this->assertSame(5000.0, (float) $invoice['discount']);
        $this->assertSame(85000.0, (float) $invoice['amount_paid']);
        $this->assertSame(0.0, (float) $invoice['balance']);
        $this->assertSame('Amina Yusuf', $invoice['customer']['name']);

        $this->assertCount(2, $invoice['items']);
        $this->assertSame('Oud Royale 50ml', $invoice['items'][0]['name'], 'snapshot name is used when present');
        $this->assertSame('Rose Musk', $invoice['items'][1]['name'], 'falls back to catalogue name when no snapshot');
        $this->assertSame(60000.0, (float) $invoice['items'][0]['line_total']);

        // The other sale's item never appears here.
        $this->assertSame(0, $db->writeCount(), 'rendering an invoice must not write anything');
    }

    public function test_order_invoice_for_a_linked_sale_is_the_same_document(): void
    {
        $data = $this->dataset();
        $data['orders'][0]['status'] = 'served';
        $data['sales'][] = [
            'id' => 150, 'sale_number' => 'SALE-150', 'branch_id' => 8, 'cashier_id' => 19, 'customer_id' => 12,
            'order_id' => 201, 'subtotal' => 90000, 'discount' => 5000, 'total' => 85000, 'payment_status' => 'pending',
            'payment_method' => 'cash', 'payment_summary' => null, 'created_at' => '2026-12-10T09:00:00+00:00', 'notes' => null,
        ];
        $data['sale_items'][] = ['id' => 30, 'sale_id' => 150, 'product_id' => 5, 'product_name' => 'Oud Royale', 'quantity' => 2, 'unit_price' => 30000, 'unit_cost' => 0, 'total' => 60000];
        $data['sale_items'][] = ['id' => 31, 'sale_id' => 150, 'product_id' => 6, 'product_name' => 'Rose Musk', 'quantity' => 1, 'unit_price' => 30000, 'unit_cost' => 0, 'total' => 30000];

        $db = new FakeSupabase($data);
        $service = new InvoiceService($db);

        $fromSale = $service->forSale(150);
        $fromOrder = $service->forOrder(201);

        $this->assertSame($fromSale['invoice_number'], $fromOrder['invoice_number']);
        $this->assertSame($fromSale['total'], $fromOrder['total']);
        $this->assertSame($fromSale['items'], $fromOrder['items']);
        $this->assertSame('ORD-201', $fromOrder['order_number']);
    }

    public function test_historical_served_order_without_sale_prints_its_own_invoice(): void
    {
        $db = new FakeSupabase($this->dataset());
        $invoice = (new InvoiceService($db))->forOrder(202);

        $this->assertSame('INV-ORD-202', $invoice['invoice_number']);
        $this->assertSame('ORD-202', $invoice['order_number']);
        $this->assertSame(20000.0, (float) $invoice['total']);
        $this->assertSame(20000.0, (float) $invoice['amount_paid']);
        $this->assertSame('Rose Musk (old name)', $invoice['items'][0]['name'], 'uses the product_name stored on the order line');
        $this->assertSame(0, $db->writeCount());
    }

    public function test_business_identity_comes_from_configuration(): void
    {
        $db = new FakeSupabase($this->dataset());
        $business = (new InvoiceService($db))->business();

        $this->assertSame('+255 710 603 637', $business['phone']);
        $this->assertSame('info@worldchoiceperfume.com', $business['email']);
        $this->assertSame('WORLD CHOICE PERFUME', $business['name'], 'the official company name is singular');
        $this->assertFileExists(public_path('our_logo.jpeg'));
    }

    // ------------------------------------------------------------------
    // Automatic sale creation
    // ------------------------------------------------------------------

    public function test_serving_an_order_collects_payment_and_creates_exactly_one_paid_sale_linked_to_it(): void
    {
        $db = new FakeSupabase($this->dataset());
        $workflow = new OrderWorkflowService($db);

        $first = $workflow->serve(201, 8, 19, 'Handed over', 'single', [['method' => 'cash']]);
        $this->assertTrue($first['ok'], $first['message']);

        $order = $db->find('orders', 201);
        $this->assertSame('served', $order['status']);
        $this->assertSame('paid', $order['payment_status']);
        $this->assertSame('cash', $order['payment_method']);
        $this->assertNotEmpty($order['paid_at']);

        $sales = array_values(array_filter($db->tables['sales'] ?? [], fn ($s) => (int) ($s['order_id'] ?? 0) === 201));
        $this->assertCount(1, $sales, 'exactly one sale belongs to the order');
        $sale = $sales[0];
        $this->assertSame(85000.0, (float) $sale['total']);
        $this->assertSame(90000.0, (float) $sale['subtotal']);
        $this->assertSame(5000.0, (float) $sale['discount']);
        $this->assertSame('paid', $sale['payment_status']);
        $this->assertSame('cash', $sale['payment_method']);
        $this->assertSame('Cash 85,000', $sale['payment_summary']);

        $items = array_values(array_filter($db->tables['sale_items'] ?? [], fn ($i) => (int) $i['sale_id'] === (int) $sale['id']));
        $this->assertCount(2, $items);
        $this->assertSame('Oud Royale', $items[0]['product_name'], 'sale line keeps the product name as sold');

        // Serving again must not make a second sale.
        $second = $workflow->serve(201, 8, 19, 'Again', 'single', [['method' => 'cash']]);
        $this->assertFalse($second['ok']);
        $this->assertCount(1, array_filter($db->tables['sales'] ?? [], fn ($s) => (int) ($s['order_id'] ?? 0) === 201));
    }

    public function test_serving_is_refused_without_a_payment_method(): void
    {
        $db = new FakeSupabase($this->dataset());
        $result = (new OrderWorkflowService($db))->serve(201, 8, 19, 'Handed over');

        $this->assertFalse($result['ok']);
        $this->assertSame('picked', $db->find('orders', 201)['status']);
        $this->assertCount(0, array_filter($db->tables['sales'] ?? [], fn ($s) => (int) ($s['order_id'] ?? 0) === 201));
    }

    public function test_split_payment_is_recorded_on_the_order_and_the_sale(): void
    {
        $db = new FakeSupabase($this->dataset());
        $result = (new OrderWorkflowService($db))->serve(201, 8, 19, 'Handed over', 'multi', [
            ['method' => 'cash', 'amount' => 50000],
            ['method' => 'mobile_payment', 'amount' => 35000],
        ]);

        $this->assertTrue($result['ok'], $result['message']);

        $order = $db->find('orders', 201);
        $this->assertSame('paid', $order['payment_status']);
        $this->assertSame('cash', $order['payment_method'], 'first method is the primary one');

        $sale = array_values(array_filter($db->tables['sales'] ?? [], fn ($s) => (int) ($s['order_id'] ?? 0) === 201))[0];
        $this->assertSame('paid', $sale['payment_status']);
        $this->assertSame('cash', $sale['payment_method']);
        $this->assertSame('Cash 50,000, Mobile payment 35,000', $sale['payment_summary']);
    }

    public function test_split_payment_must_match_the_order_total(): void
    {
        $db = new FakeSupabase($this->dataset());
        $result = (new OrderWorkflowService($db))->serve(201, 8, 19, 'Handed over', 'multi', [
            ['method' => 'cash', 'amount' => 50000],
            ['method' => 'mobile_payment', 'amount' => 34000],
        ]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('must equal the sale total', $result['message']);
        $this->assertSame('picked', $db->find('orders', 201)['status'], 'a wrong split leaves the order picked');
        $this->assertCount(0, array_filter($db->tables['sales'] ?? [], fn ($s) => (int) ($s['order_id'] ?? 0) === 201));
    }

    public function test_sale_payment_service_uses_the_sale_checkout_rules(): void
    {
        $service = new \App\Services\SalePaymentService();

        $single = $service->resolve('single', [['method' => 'bank_transfer']], 45000);
        $this->assertTrue($single['ok']);
        $this->assertSame('Bank transfer 45,000', $single['payment_summary']);
        $this->assertSame('bank_transfer', $single['primary_method']);

        $multi = $service->resolve('multi', [
            ['method' => 'cash', 'amount' => 20000],
            ['method' => 'bank_transfer', 'amount' => 25000],
        ], 45000);
        $this->assertTrue($multi['ok']);
        $this->assertSame('Cash 20,000, Bank transfer 25,000', $multi['payment_summary']);
        $this->assertSame('cash', $multi['primary_method']);

        $bad = $service->resolve('multi', [['method' => 'cash', 'amount' => 40000]], 45000);
        $this->assertFalse($bad['ok']);
        $this->assertSame('Payment breakdown (40,000) must equal the sale total (45,000).', $bad['error']);

        $empty = $service->resolve('single', [], 45000);
        $this->assertFalse($empty['ok']);
    }

    public function test_a_paid_order_produces_a_paid_sale(): void
    {
        $data = $this->dataset();
        $data['orders'][0]['payment_status'] = 'paid';
        $db = new FakeSupabase($data);

        $result = (new OrderSaleService($db))->ensureSaleForOrder($db->find('orders', 201), 19);

        $this->assertTrue($result['ok']);
        $sale = $result['sale'];
        $this->assertSame('paid', $sale['payment_status']);
        $this->assertSame('cash', $sale['payment_method']);

        $invoice = (new InvoiceService($db))->forSale((int) $sale['id']);
        $this->assertSame(0.0, (float) $invoice['balance']);
    }

    public function test_a_racing_request_that_lost_the_unique_index_returns_the_winner_sale(): void
    {
        $db = new FakeSupabase($this->dataset());
        $db->refuseNextSaleInsert = true;
        $db->raceSale = [
            'id' => 900, 'sale_number' => 'SALE-WINNER', 'branch_id' => 8, 'cashier_id' => 20,
            'order_id' => 201, 'subtotal' => 90000, 'discount' => 5000, 'total' => 85000, 'payment_status' => 'pending',
        ];

        $result = (new OrderSaleService($db))->ensureSaleForOrder($db->find('orders', 201), 19);

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['created']);
        $this->assertSame('SALE-WINNER', $result['sale_number']);
        $this->assertCount(1, array_filter($db->tables['sales'] ?? [], fn ($s) => (int) ($s['order_id'] ?? 0) === 201));
    }

    public function test_a_failed_line_item_write_rolls_the_new_sale_back(): void
    {
        $db = new FakeSupabase($this->dataset());
        $db->failNextSaleItemsInsert = true;

        $result = (new OrderSaleService($db))->ensureSaleForOrder($db->find('orders', 201), 19);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('rolled back', $result['message']);
        $this->assertCount(0, array_filter($db->tables['sales'] ?? [], fn ($s) => (int) ($s['order_id'] ?? 0) === 201), 'the half-made sale must be gone');

        // The retry succeeds now that the write works again.
        $retry = (new OrderSaleService($db))->ensureSaleForOrder($db->find('orders', 201), 19);
        $this->assertTrue($retry['ok']);
        $this->assertTrue($retry['created']);
    }

    public function test_serving_is_refused_when_the_sale_cannot_be_recorded(): void
    {
        $db = new FakeSupabase($this->dataset());
        $db->failNextSaleItemsInsert = true;

        $result = (new OrderWorkflowService($db))->serve(201, 8, 19, 'Handed over', 'single', [['method' => 'cash']]);

        $this->assertFalse($result['ok']);
        $this->assertSame('picked', $db->find('orders', 201)['status'], 'the order must stay picked, not served without a sale');
    }

    public function test_missing_order_id_column_is_reported_not_silently_skipped(): void
    {
        $db = new FakeSupabase($this->dataset());
        $db->missingColumns['sales'] = ['order_id'];

        $result = (new OrderSaleService($db))->ensureSaleForOrder($db->find('orders', 201), 19);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('sales.order_id', $result['message']);
        $this->assertSame(0, $db->writeCount());
    }

    // ------------------------------------------------------------------
    // Access control
    // ------------------------------------------------------------------

    public function test_role_access_rules(): void
    {
        $sale = ['branch_id' => 8, 'cashier_id' => 19];
        $servedOrder = ['branch_id' => 8, 'status' => 'served', 'assigned_to' => 19, 'cashier_id' => 19];
        $pickedOrder = ['branch_id' => 8, 'status' => 'picked', 'assigned_to' => 19, 'cashier_id' => 19];

        $super = ['id' => 1, 'role' => 'super_admin', 'branch_id' => null];
        $ba = ['id' => 2, 'role' => 'branch_admin', 'branch_id' => 8];
        $otherBa = ['id' => 3, 'role' => 'branch_admin', 'branch_id' => 11];
        $cashier = ['id' => 19, 'role' => 'cashier', 'branch_id' => 8];
        $otherCashier = ['id' => 20, 'role' => 'cashier', 'branch_id' => 8];
        $seller = ['id' => 19, 'role' => 'seller', 'branch_id' => 8];
        $care = ['id' => 19, 'role' => 'customer_care', 'branch_id' => 8];
        $sm = ['id' => 19, 'role' => 'stock_manager', 'branch_id' => 8];
        $designer = ['id' => 19, 'role' => 'graphic_designer', 'branch_id' => 8];

        $this->assertTrue(InvoiceAccess::canSale($super, ['branch_id' => 99, 'cashier_id' => 500]));
        $this->assertTrue(InvoiceAccess::canSale($ba, $sale));
        $this->assertFalse(InvoiceAccess::canSale($otherBa, $sale), 'another branch must be refused');
        $this->assertTrue(InvoiceAccess::canSale($cashier, $sale), 'own sale');
        $this->assertFalse(InvoiceAccess::canSale($otherCashier, $sale), 'another cashier at the same branch must be refused');
        $this->assertTrue(InvoiceAccess::canSale($seller, $sale), 'own sale');
        $this->assertTrue(InvoiceAccess::canSale($care, $sale), 'care sees its branch sales');
        $this->assertTrue(InvoiceAccess::canSale($sm, $sale), 'stock manager sees its branch sales');
        $this->assertFalse(InvoiceAccess::canSale($designer, $sale));

        $this->assertTrue(InvoiceAccess::canOrder($ba, $servedOrder));
        $this->assertFalse(InvoiceAccess::canOrder($ba, $pickedOrder), 'only served orders have an invoice');
        $this->assertTrue(InvoiceAccess::canOrder($cashier, $servedOrder));
        $this->assertFalse(InvoiceAccess::canOrder($otherCashier, $servedOrder), 'a colleague order is refused');
        $this->assertTrue(InvoiceAccess::canOrder($sm, $servedOrder));
        $this->assertFalse(InvoiceAccess::canOrder($designer, $servedOrder));
    }
}
