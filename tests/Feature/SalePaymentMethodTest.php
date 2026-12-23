<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SalePaymentService;
use App\Services\SupabaseService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The sale checkout offers the shop's five channels (Cash, CRDB, NMB,
 * M-PESA, MIX BY YAS). Every one of them must pass validation and land on the
 * sale as its payment method and summary.
 */
class SalePaymentMethodTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SupabaseService::clearCache();
    }

    private function fakeSupabase(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            $method = $request->method();

            if ($method === 'POST') {
                $body = json_decode($request->body(), true) ?: [];

                if (str_contains($url, '/rest/v1/sales')) {
                    return Http::response([array_merge((array) $body, ['id' => 901])], 201);
                }

                if (str_contains($url, '/rest/v1/invoice_payments')) {
                    return Http::response([array_merge((array) $body, ['id' => 501])], 201);
                }

                return Http::response([], 201);
            }

            if ($method === 'PATCH' || $method === 'DELETE') {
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

    private function actingAsCashier(): static
    {
        $user = new User;
        $user->forceFill([
            'id' => 52,
            'supabase_id' => 52,
            'name' => 'Cashier',
            'email' => 'cashier@example.co.tz',
            'role' => 'cashier',
            'branch_id' => 10,
            'status' => 'active',
        ]);

        return $this->be($user);
    }

    private function payload(string $method, string $mode = 'single', ?array $payments = null): array
    {
        return [
            'sale_type' => 'retail',
            'payment_mode' => $mode,
            'payments' => $payments ?? [['method' => $method, 'amount' => 150000]],
            'items' => [
                ['product_id' => 360, 'quantity' => 2],
            ],
        ];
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

    public function test_every_offered_payment_method_is_stored_on_the_sale(): void
    {
        $this->assertSame(
            ['cash', 'crdb', 'nmb', 'mpesa', 'mix_by_yas'],
            array_keys(SalePaymentService::options()),
            'the checkout must offer exactly the five shop channels'
        );

        foreach (array_keys(SalePaymentService::options()) as $method) {
            $this->fakeSupabase();
            SupabaseService::clearCache();

            $response = $this->actingAsCashier()->post('/cashier/sales', $this->payload($method));

            $response->assertRedirect(route('cashier.sales.show', 901));

            $sale = $this->postedSale();
            $this->assertSame($method, $sale['payment_method'] ?? null, "method {$method} was not stored");
            $this->assertSame(
                SalePaymentService::methodLabel($method) . ' 150,000',
                $sale['payment_summary'] ?? null,
                "summary for {$method} is wrong"
            );
        }
    }

    public function test_a_split_payment_keeps_the_first_method_and_every_part_in_the_summary(): void
    {
        $this->fakeSupabase();

        $response = $this->actingAsCashier()->post('/cashier/sales', $this->payload('crdb', 'multi', [
            ['method' => 'crdb', 'amount' => 100000],
            ['method' => 'mpesa', 'amount' => 50000],
        ]));

        $response->assertRedirect(route('cashier.sales.show', 901));

        $sale = $this->postedSale();
        $this->assertSame('crdb', $sale['payment_method'] ?? null);
        $this->assertSame('CRDB 100,000, M-PESA 50,000', $sale['payment_summary'] ?? null);
    }

    public function test_an_unknown_payment_method_is_rejected(): void
    {
        $this->fakeSupabase();

        $response = $this->actingAsCashier()->post('/cashier/sales', $this->payload('cheque'));

        $response->assertSessionHasErrors('payments.0.method');
        $this->assertSame([], $this->postedSale(), 'no sale should be created');
    }

    public function test_a_split_payment_must_add_up_to_the_sale_total(): void
    {
        $this->fakeSupabase();

        $response = $this->actingAsCashier()->post('/cashier/sales', $this->payload('cash', 'multi', [
            ['method' => 'cash', 'amount' => 100000],
        ]));

        $response->assertSessionHasErrors('payments');
        $this->assertSame([], $this->postedSale());
    }
}
