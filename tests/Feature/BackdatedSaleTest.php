<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\BusinessDay;
use App\Services\SupabaseService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A sale for an earlier day can be entered today: the sale date is stored on
 * that day and the delay reason is saved with the sale. A past date without a
 * reason, or a future date, is refused.
 */
class BackdatedSaleTest extends TestCase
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

    private function payload(array $extra = []): array
    {
        return array_merge([
            'sale_type' => 'retail',
            'payment_mode' => 'single',
            'payments' => [['method' => 'cash', 'amount' => 150000]],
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

    public function test_a_sale_for_yesterday_is_stored_on_that_day_with_its_reason(): void
    {
        $this->fakeSupabase();
        $yesterday = BusinessDay::now()->subDay()->toDateString();
        $expectedStamp = BusinessDay::stamp(
            BusinessDay::now()->subDay()->startOfDay()->setTime(12, 0)
        );

        $response = $this->actingAsCashier()->post('/cashier/sales', $this->payload([
            'sale_date' => $yesterday,
            'delay_reason' => 'Network was down yesterday evening.',
        ]));

        $response->assertRedirect(route('cashier.sales.show', 901));

        $sale = $this->postedSale();
        $this->assertSame($expectedStamp, $sale['created_at'] ?? null);
        $this->assertSame('Network was down yesterday evening.', $sale['delay_reason'] ?? null);
    }

    public function test_a_past_sale_date_without_a_reason_is_refused(): void
    {
        $this->fakeSupabase();

        $response = $this->actingAsCashier()->post('/cashier/sales', $this->payload([
            'sale_date' => BusinessDay::now()->subDay()->toDateString(),
            'delay_reason' => '',
        ]));

        $response->assertSessionHasErrors('delay_reason');
        $this->assertSame([], $this->postedSale(), 'no sale should be created');
    }

    public function test_a_future_sale_date_is_refused(): void
    {
        $this->fakeSupabase();

        $response = $this->actingAsCashier()->post('/cashier/sales', $this->payload([
            'sale_date' => BusinessDay::now()->addDay()->toDateString(),
            'delay_reason' => 'Paid in advance.',
        ]));

        $response->assertSessionHasErrors('delay_reason');
        $this->assertSame([], $this->postedSale(), 'no sale should be created');
    }

    public function test_a_sale_dated_today_needs_no_reason(): void
    {
        $this->fakeSupabase();

        $response = $this->actingAsCashier()->post('/cashier/sales', $this->payload([
            'sale_date' => BusinessDay::now()->toDateString(),
        ]));

        $response->assertRedirect(route('cashier.sales.show', 901));

        $sale = $this->postedSale();
        $this->assertNotEmpty($sale['created_at'] ?? null);
        $this->assertArrayNotHasKey('delay_reason', $sale);
    }
}
