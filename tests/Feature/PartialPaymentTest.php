<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Invoices\InvoicePaymentService;
use App\Services\OrderWorkflowService;
use App\Services\SupabaseService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Intelligent partial payment for Loyal Customers:
 *  - normal sale checkout can take a partial payment (Loyal only)
 *  - order serve can take a partial payment or serve on credit (Loyal only)
 *  - later payments settle the remaining balance through the same ledger
 */
class PartialPaymentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SupabaseService::clearCache();
    }

    private function staff(int $id = 52, string $role = 'cashier', int $branch = 10): User
    {
        $user = new User;
        $user->forceFill([
            'id' => $id,
            'supabase_id' => $id,
            'name' => 'Staff',
            'email' => "staff{$id}@example.test",
            'role' => $role,
            'branch_id' => $branch,
            'status' => 'active',
        ]);

        return $user;
    }

    // ------------------------------------------------------------------
    // Sale checkout fakes
    // ------------------------------------------------------------------

    private function fakeSaleRest(bool $loyal): void
    {
        $postedSale = null;
        $payments = [];

        Http::fake(function (Request $request) use (&$postedSale, &$payments, $loyal) {
            $url = urldecode($request->url());
            $method = $request->method();

            if ($method === 'POST') {
                $body = json_decode($request->body(), true) ?: [];

                if (str_contains($url, '/rest/v1/sales')) {
                    $postedSale = array_merge($body, ['id' => 901]);

                    return Http::response([$postedSale], 201);
                }

                if (str_contains($url, '/rest/v1/invoice_payments')) {
                    $rows = isset($body[0]) && is_array($body[0]) ? $body : [$body];
                    $saved = [];
                    foreach ($rows as $i => $row) {
                        $row = (array) $row;
                        $row['id'] = 501 + $i;
                        $row['status'] = $row['status'] ?? 'confirmed';
                        $payments[] = $row;
                        $saved[] = $row;
                    }

                    return Http::response($saved, 201);
                }

                return Http::response([], 201);
            }

            if ($method === 'PATCH') {
                $body = json_decode($request->body(), true) ?: [];
                if (str_contains($url, '/rest/v1/sales') && $postedSale !== null) {
                    $postedSale = array_merge($postedSale, $body);
                }

                return Http::response([], 200);
            }

            if ($method === 'DELETE') {
                return Http::response([], 200);
            }

            if (str_contains($url, '/rest/v1/loyal_customers')) {
                return Http::response($loyal ? [['customer_id' => 77]] : [], 200);
            }

            if (str_contains($url, '/rest/v1/invoice_payments')) {
                if (str_contains($url, 'sale_id=eq.901')) {
                    return Http::response($payments, 200);
                }
                if (preg_match('/idempotency_key=eq\.([^&]+)/', $url, $m)) {
                    $hit = array_values(array_filter($payments, fn ($p) => ($p['idempotency_key'] ?? null) === $m[1]));

                    return Http::response($hit, 200);
                }

                return Http::response([], 200);
            }

            if (str_contains($url, '/rest/v1/sales')) {
                if (str_contains($url, 'id=eq.901') && $postedSale !== null) {
                    return Http::response([$postedSale], 200);
                }

                return Http::response([], 200);
            }

            if (str_contains($url, '/rest/v1/branches')) {
                return Http::response([['id' => 10, 'name' => 'Mikocheni']], 200);
            }

            if (str_contains($url, '/rest/v1/products')) {
                return Http::response([['id' => 360, 'category' => 'Perfume']], 200);
            }

            if (str_contains($url, '/rest/v1/branch_stock_varieties')) {
                return Http::response([], 200);
            }

            if (str_contains($url, '/rest/v1/branch_stock')) {
                return Http::response([[
                    'id' => 207,
                    'branch_id' => 10,
                    'product_id' => 360,
                    'quantity' => 10,
                    'selling_price' => 75000,
                    'buying_cost' => 25000,
                ]], 200);
            }

            return Http::response([], 200);
        });
    }

    private function salePayload(array $extra = []): array
    {
        return array_merge([
            'sale_type' => 'retail',
            'payment_mode' => 'single',
            'payments' => [['method' => 'cash', 'amount' => 60000]],
            'items' => [
                ['product_id' => 360, 'quantity' => 2],
            ],
        ], $extra);
    }

    private function postedSale(): array
    {
        foreach (Http::recorded() as [$request]) {
            if ($request->method() !== 'POST' || ! str_ends_with($request->url(), '/rest/v1/sales')) {
                continue;
            }

            $decoded = json_decode($request->body(), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    private function postedPayments(): array
    {
        $rows = [];

        foreach (Http::recorded() as [$request]) {
            if ($request->method() !== 'POST' || ! str_ends_with($request->url(), '/rest/v1/invoice_payments')) {
                continue;
            }

            $decoded = json_decode($request->body(), true);
            if (is_array($decoded)) {
                if (isset($decoded[0]) && is_array($decoded[0])) {
                    foreach ($decoded as $row) {
                        $rows[] = $row;
                    }
                } else {
                    $rows[] = $decoded;
                }
            }
        }

        return $rows;
    }

    // ------------------------------------------------------------------
    // Normal sale checkout — partial payment
    // ------------------------------------------------------------------

    public function test_loyal_customer_partial_payment_creates_partially_paid_sale(): void
    {
        $this->fakeSaleRest(true);

        $response = $this->be($this->staff())->post('/cashier/sales', $this->salePayload([
            'customer_id' => 77,
            'partial_payment' => 1,
            'initial_payment' => 60000,
        ]));

        $response->assertRedirect(route('cashier.sales.show', 901));

        $sale = $this->postedSale();
        $this->assertSame('partially_paid', $sale['payment_status'] ?? null);
        $this->assertEquals(60000, (float) ($sale['amount_paid'] ?? 0));
        $this->assertEquals(90000, (float) ($sale['balance'] ?? 0));
        $this->assertSame('Cash 60,000', $sale['payment_summary'] ?? null);

        $payments = $this->postedPayments();
        $this->assertCount(1, $payments);
        $this->assertSame('cash', $payments[0]['method'] ?? null);
        $this->assertEquals(60000, (float) ($payments[0]['amount'] ?? 0));
        $this->assertSame('confirmed', $payments[0]['status'] ?? null);
        $this->assertSame('checkout', $payments[0]['source'] ?? null);
        $this->assertSame('checkout-901', $payments[0]['idempotency_key'] ?? null);
    }

    public function test_ordinary_customer_cannot_pay_partially(): void
    {
        $this->fakeSaleRest(false);

        $response = $this->be($this->staff())->post('/cashier/sales', $this->salePayload([
            'customer_id' => 78,
            'partial_payment' => 1,
            'initial_payment' => 60000,
        ]));

        $response->assertSessionHasErrors('initial_payment');
        $this->assertSame([], $this->postedSale(), 'no sale should be created');
        $this->assertSame([], $this->postedPayments(), 'no payment should be recorded');
    }

    public function test_partial_payment_must_be_greater_than_zero_and_less_than_total(): void
    {
        foreach ([0, 150000, 200000] as $badAmount) {
            $this->fakeSaleRest(true);
            SupabaseService::clearCache();

            $response = $this->be($this->staff())->post('/cashier/sales', $this->salePayload([
                'customer_id' => 77,
                'partial_payment' => 1,
                'initial_payment' => $badAmount,
            ]));

            $response->assertSessionHasErrors('initial_payment');
            $this->assertSame([], $this->postedSale(), "amount {$badAmount} must not create a sale");
        }
    }

    public function test_partial_payment_split_rows_must_add_up_to_the_initial_payment(): void
    {
        // Wrong split: rows add to 50,000 but the initial payment is 60,000.
        $this->fakeSaleRest(true);
        $bad = $this->be($this->staff())->post('/cashier/sales', $this->salePayload([
            'customer_id' => 77,
            'partial_payment' => 1,
            'initial_payment' => 60000,
            'payment_mode' => 'multi',
            'payments' => [['method' => 'cash', 'amount' => 50000]],
        ]));
        $bad->assertSessionHasErrors('initial_payment');
        $this->assertSame([], $this->postedSale());

        // Correct split: 50,000 cash + 10,000 M-PESA = 60,000 initial payment.
        $this->fakeSaleRest(true);
        SupabaseService::clearCache();
        $good = $this->be($this->staff())->post('/cashier/sales', $this->salePayload([
            'customer_id' => 77,
            'partial_payment' => 1,
            'initial_payment' => 60000,
            'payment_mode' => 'multi',
            'payments' => [
                ['method' => 'cash', 'amount' => 50000],
                ['method' => 'mpesa', 'amount' => 10000],
            ],
        ]));
        $good->assertRedirect(route('cashier.sales.show', 901));

        $sale = $this->postedSale();
        $this->assertSame('partially_paid', $sale['payment_status'] ?? null);
        $this->assertSame('Cash 50,000, M-PESA 10,000', $sale['payment_summary'] ?? null);
        $this->assertCount(2, $this->postedPayments());
    }

    public function test_partial_payment_without_a_customer_is_refused(): void
    {
        $this->fakeSaleRest(true);

        $response = $this->be($this->staff())->post('/cashier/sales', $this->salePayload([
            'partial_payment' => 1,
            'initial_payment' => 60000,
        ]));

        $response->assertSessionHasErrors('initial_payment');
        $this->assertSame([], $this->postedSale());
    }

    // ------------------------------------------------------------------
    // Order serve fakes
    // ------------------------------------------------------------------

    private function fakeOrderRest(bool $loyal): void
    {
        $order = [
            'id' => 202,
            'order_number' => 'ORD-202',
            'branch_id' => 10,
            'customer_id' => 12,
            'status' => 'picked',
            'assigned_to' => 52,
            'cashier_id' => 52,
            'total' => 150000,
            'payment_status' => 'unpaid',
            'created_at' => '2026-12-24T08:00:00+00:00',
        ];
        $sale = null;
        $payments = [];
        $saleItems = [];
        $nextPaymentId = 501;

        Http::fake(function (Request $request) use (&$order, &$sale, &$payments, &$saleItems, &$nextPaymentId, $loyal) {
            $url = urldecode($request->url());
            $method = $request->method();

            if ($method === 'POST') {
                $body = json_decode($request->body(), true) ?: [];

                if (str_contains($url, '/rest/v1/sales')) {
                    $sale = array_merge($body, ['id' => 901]);

                    return Http::response([$sale], 201);
                }

                if (str_contains($url, '/rest/v1/sale_items')) {
                    $rows = isset($body[0]) && is_array($body[0]) ? $body : [$body];
                    $saved = [];
                    foreach ($rows as $i => $row) {
                        $row = (array) $row;
                        $row['id'] = 701 + $i;
                        $saleItems[] = $row;
                        $saved[] = $row;
                    }

                    return Http::response($saved, 201);
                }

                if (str_contains($url, '/rest/v1/invoice_payments')) {
                    $rows = isset($body[0]) && is_array($body[0]) ? $body : [$body];
                    $saved = [];
                    foreach ($rows as $row) {
                        $row = (array) $row;
                        $key = $row['idempotency_key'] ?? null;
                        if ($key !== null && collect($payments)->contains(fn ($p) => ($p['idempotency_key'] ?? null) === $key)) {
                            return Http::response(['message' => 'duplicate key'], 409);
                        }
                        $row['id'] = $nextPaymentId++;
                        $row['status'] = $row['status'] ?? 'confirmed';
                        $payments[] = $row;
                        $saved[] = $row;
                    }

                    return Http::response($saved, 201);
                }

                return Http::response([], 201);
            }

            if ($method === 'PATCH') {
                $body = json_decode($request->body(), true) ?: [];

                if (str_contains($url, '/rest/v1/orders')) {
                    $order = array_merge($order, $body);

                    return Http::response([$order], 200);
                }

                if (str_contains($url, '/rest/v1/sales') && $sale !== null) {
                    $sale = array_merge($sale, $body);

                    return Http::response([$sale], 200);
                }

                return Http::response([['id' => 1]], 200);
            }

            if ($method === 'DELETE') {
                return Http::response([], 200);
            }

            if (str_contains($url, '/rest/v1/loyal_customers')) {
                return Http::response($loyal ? [['customer_id' => 12]] : [], 200);
            }

            if (str_contains($url, '/rest/v1/orders')) {
                if (str_contains($url, 'id=eq.202')) {
                    return Http::response([$order], 200);
                }

                return Http::response([], 200);
            }

            if (str_contains($url, '/rest/v1/sales')) {
                if (str_contains($url, 'id=eq.901') && $sale !== null) {
                    return Http::response([$sale], 200);
                }
                if (str_contains($url, 'order_id=eq.202') && $sale !== null) {
                    return Http::response([$sale], 200);
                }

                return Http::response([], 200);
            }

            if (str_contains($url, '/rest/v1/order_items')) {
                return Http::response([[
                    'id' => 11,
                    'order_id' => 202,
                    'product_id' => 360,
                    'product_name' => 'Oud Royale',
                    'quantity' => 2,
                    'unit_price' => 75000,
                    'total' => 150000,
                ]], 200);
            }

            if (str_contains($url, '/rest/v1/invoice_payments')) {
                if (str_contains($url, 'sale_id=eq.901')) {
                    return Http::response($payments, 200);
                }
                if (preg_match('/idempotency_key=eq\.([^&]+)/', $url, $m)) {
                    $hit = array_values(array_filter($payments, fn ($p) => ($p['idempotency_key'] ?? null) === $m[1]));

                    return Http::response($hit, 200);
                }

                return Http::response([], 200);
            }

            if (str_contains($url, '/rest/v1/products')) {
                return Http::response([['id' => 360, 'category' => 'Perfume']], 200);
            }

            if (str_contains($url, '/rest/v1/branch_stock_varieties')) {
                return Http::response([], 200);
            }

            if (str_contains($url, '/rest/v1/branch_stock')) {
                return Http::response([[
                    'id' => 207,
                    'branch_id' => 10,
                    'product_id' => 360,
                    'quantity' => 10,
                    'selling_price' => 75000,
                ]], 200);
            }

            return Http::response([], 200);
        });
    }

    private function postedOrdersSale(): array
    {
        foreach (Http::recorded() as [$request]) {
            if ($request->method() !== 'POST' || ! str_ends_with($request->url(), '/rest/v1/sales')) {
                continue;
            }

            $decoded = json_decode($request->body(), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    private function serveOrder(bool $createBill = false, bool $partial = false, $initial = null, string $mode = 'single', array $payments = [['method' => 'cash', 'amount' => 60000]]): array
    {
        $workflow = new OrderWorkflowService(new SupabaseService);

        return $workflow->serve(202, 10, 52, 'Order served at the counter', $mode, $payments, $createBill, $partial, $initial);
    }

    // ------------------------------------------------------------------
    // Order serve — partial payment and credit bill
    // ------------------------------------------------------------------

    public function test_loyal_customer_serves_order_with_partial_payment(): void
    {
        $this->fakeOrderRest(true);

        $result = $this->serveOrder(false, true, 60000);

        $this->assertTrue($result['ok'], $result['message'] ?? 'serve failed');

        $sale = $this->postedOrdersSale();
        $this->assertSame('pending', $sale['payment_status'] ?? null, 'sale starts pending so the payment rows settle it');

        // The sale is now partially paid through the payment ledger.
        $state = (new InvoicePaymentService(new SupabaseService))->financialState(['id' => 901, 'total' => 150000]);
        $this->assertSame('partially_paid', $state['payment_status']);
        $this->assertEquals(60000, $state['amount_paid']);
        $this->assertEquals(90000, $state['balance']);
    }

    public function test_ordinary_customer_cannot_serve_order_with_partial_payment(): void
    {
        $this->fakeOrderRest(false);

        $result = $this->serveOrder(false, true, 60000);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Only Loyal Customers', $result['message']);
        $this->assertSame([], $this->postedOrdersSale(), 'no sale should be created');
    }

    public function test_partial_payment_on_order_must_be_greater_than_zero_and_less_than_total(): void
    {
        foreach ([0, 150000, 200000] as $badAmount) {
            $this->fakeOrderRest(true);
            SupabaseService::clearCache();

            $result = $this->serveOrder(false, true, $badAmount);

            $this->assertFalse($result['ok'], "amount {$badAmount} must be refused");
            $this->assertSame([], $this->postedOrdersSale(), "amount {$badAmount} must not create a sale");
        }
    }

    public function test_loyal_customer_serves_order_on_credit_with_create_bill(): void
    {
        $this->fakeOrderRest(true);

        $result = $this->serveOrder(true);

        $this->assertTrue($result['ok'], $result['message'] ?? 'serve failed');

        $sale = $this->postedOrdersSale();
        $this->assertSame('pending', $sale['payment_status'] ?? null);
        $this->assertEquals(0, (float) ($sale['amount_paid'] ?? 0));
        $this->assertEquals(150000, (float) ($sale['balance'] ?? 0));

        $state = (new InvoicePaymentService(new SupabaseService))->financialState(['id' => 901, 'total' => 150000]);
        $this->assertSame('pending', $state['payment_status']);
        $this->assertEquals(0, $state['amount_paid']);
        $this->assertEquals(150000, $state['balance']);
    }

    public function test_ordinary_customer_cannot_serve_order_on_credit(): void
    {
        $this->fakeOrderRest(false);

        $result = $this->serveOrder(true);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Only Loyal Customers', $result['message']);
        $this->assertSame([], $this->postedOrdersSale());
    }

    public function test_ordinary_customer_can_still_serve_order_with_full_payment(): void
    {
        $this->fakeOrderRest(false);

        $result = $this->serveOrder(false, false, null, 'single', [['method' => 'cash', 'amount' => 150000]]);

        $this->assertTrue($result['ok'], $result['message'] ?? 'serve failed');

        $state = (new InvoicePaymentService(new SupabaseService))->financialState(['id' => 901, 'total' => 150000]);
        $this->assertSame('paid', $state['payment_status']);
        $this->assertEquals(0, $state['balance']);
    }

    public function test_later_payments_settle_a_partially_paid_invoice_and_duplicates_are_blocked(): void
    {
        $this->fakeOrderRest(true);

        $result = $this->serveOrder(false, true, 60000);
        $this->assertTrue($result['ok'], $result['message'] ?? 'serve failed');

        $service = new InvoicePaymentService(new SupabaseService);
        $sale = ['id' => 901, 'total' => 150000];

        // Second payment: 90,000 settles the balance of 90,000.
        $second = $service->recordPayment($sale, 52, [['method' => 'mpesa', 'amount' => 90000]], [
            'idempotency_key' => 'pay-second',
            'source' => 'pay_invoice',
        ]);
        $this->assertTrue($second['ok'], $second['message']);
        $this->assertSame('paid', $second['state']['payment_status']);
        $this->assertEquals(0, $second['state']['balance']);

        // Retrying the same request returns the existing result, not a new row.
        $retry = $service->recordPayment($sale, 52, [['method' => 'mpesa', 'amount' => 90000]], [
            'idempotency_key' => 'pay-second',
            'source' => 'pay_invoice',
        ]);
        $this->assertTrue($retry['ok']);
        $this->assertTrue($retry['duplicate']);
        $this->assertSame(0, $retry['payments_created']);

        // Overpayment is refused.
        $over = $service->recordPayment($sale, 52, [['method' => 'cash', 'amount' => 100]], [
            'idempotency_key' => 'pay-third',
            'source' => 'pay_invoice',
        ]);
        $this->assertFalse($over['ok']);
    }

    // ------------------------------------------------------------------
    // Core calculation checks
    // ------------------------------------------------------------------

    public function test_checkout_resolver_handles_full_partial_and_bill_outcomes(): void
    {
        $this->fakeSaleRest(true);
        $service = new InvoicePaymentService(new SupabaseService);

        $full = $service->resolveCheckout(false, 77, 'single', [['method' => 'cash']], 150000);
        $this->assertTrue($full['ok']);
        $this->assertSame('paid', $full['payment_status']);
        $this->assertEquals(0, $full['balance']);
        $this->assertFalse($full['is_partial']);

        $partial = $service->resolveCheckout(false, 77, 'single', [['method' => 'cash']], 150000, true, 60000);
        $this->assertTrue($partial['ok']);
        $this->assertSame('partially_paid', $partial['payment_status']);
        $this->assertEquals(60000, $partial['amount_paid']);
        $this->assertEquals(90000, $partial['balance']);
        $this->assertTrue($partial['is_partial']);

        $bill = $service->resolveCheckout(true, 77, null, [], 150000);
        $this->assertTrue($bill['ok']);
        $this->assertSame('pending', $bill['payment_status']);
        $this->assertEquals(0, $bill['amount_paid']);
        $this->assertEquals(150000, $bill['balance']);
        $this->assertTrue($bill['is_credit']);
    }

    public function test_invoice_balance_never_uses_failed_or_unconfirmed_payments(): void
    {
        $service = new InvoicePaymentService(new SupabaseService);

        $state = $service->financialState(['id' => 1, 'total' => 1000000, 'payment_status' => 'partially_paid'], [
            ['amount' => 300000, 'status' => 'confirmed'],
            ['amount' => 200000, 'status' => 'confirmed'],
            ['amount' => 100000, 'status' => 'confirmed'],
            ['amount' => 500000, 'status' => 'failed'],
            ['amount' => 250000, 'status' => 'pending'],
        ]);

        $this->assertEquals(600000, $state['amount_paid']);
        $this->assertEquals(400000, $state['balance']);
        $this->assertSame('partially_paid', $state['payment_status']);

        $settled = $service->financialState(['id' => 1, 'total' => 1000000], [
            ['amount' => 600000, 'status' => 'confirmed'],
            ['amount' => 400000, 'status' => 'confirmed'],
        ]);
        $this->assertSame('paid', $settled['payment_status']);
        $this->assertEquals(0, $settled['balance']);
    }
}
