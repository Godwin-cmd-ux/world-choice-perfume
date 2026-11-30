<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SupabaseService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Unit costs are confidential product data.
 *
 * They used to be shown per volume on the Product Stock page. That page now
 * manages quantities only and is read by every branch, so no cost value may
 * reach it — not as a column, not as a data- attribute. Prices still do.
 */
class ProductVarietyUnitCostTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SupabaseService::clearCache();
    }

    public function test_the_stock_page_never_shows_unit_cost_to_a_branch_manager(): void
    {
        $this->fakeSupabase([
            ['id' => 30, 'product_id' => 1, 'volume' => 50, 'variant' => 'box_logo_yellow', 'quantity' => 10, 'selling_price' => 22000, 'buying_cost' => 5000],
            ['id' => 31, 'product_id' => 1, 'volume' => 100, 'variant' => 'box_logo_yellow', 'quantity' => 5, 'selling_price' => 55000, 'buying_cost' => 8000],
        ]);
        $this->actingAsStockManager();

        $response = $this->get('/stock-manager/product-stock');

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringNotContainsString('Unit Cost', $html);
        $this->assertStringNotContainsString('data-cost', $html);
        $this->assertStringNotContainsString('TZS 5,000', $html, 'A volume cost must not reach this page.');
        $this->assertStringNotContainsString('TZS 8,000', $html);
        $this->assertStringNotContainsString('TZS 15,500', $html, 'The product-level cost must not leak either.');

        // Selling prices remain part of the branch's stock view.
        $this->assertStringContainsString('TZS 22,000', $html);
        $this->assertStringContainsString('TZS 55,000', $html);
    }

    public function test_a_volume_without_a_cost_does_not_borrow_the_product_level_cost(): void
    {
        $this->fakeSupabase([
            ['id' => 30, 'product_id' => 1, 'volume' => 50, 'variant' => 'box_logo_yellow', 'quantity' => 10, 'selling_price' => 22000, 'buying_cost' => 5000],
            ['id' => 31, 'product_id' => 1, 'volume' => 100, 'variant' => 'box_logo_yellow', 'quantity' => 5, 'selling_price' => 55000, 'buying_cost' => 0],
        ]);
        $this->actingAsStockManager();

        $response = $this->get('/stock-manager/product-stock');

        $response->assertOk();
        $this->assertStringNotContainsString('TZS 15,500', $response->getContent());
    }

    public function test_saving_a_volume_quantity_never_touches_another_volume_or_its_cost(): void
    {
        $captured = $this->fakeSupabase([
            ['id' => 30, 'product_id' => 1, 'volume' => 50, 'variant' => 'box_logo_yellow', 'quantity' => 10, 'selling_price' => 22000, 'buying_cost' => 5000],
            ['id' => 31, 'product_id' => 1, 'volume' => 100, 'variant' => 'box_logo_yellow', 'quantity' => 5, 'selling_price' => 55000, 'buying_cost' => 8000],
        ]);
        $this->actingAsStockManager();

        $response = $this->patch('/stock-manager/product-stock/varieties/30', [
            'quantity' => 8,
            // Posted by an older client; the server must ignore it.
            'unit_cost' => 6000,
            'selling_price' => 1,
        ]);

        $response->assertRedirect(route('stock-manager.product-stock'));

        $varietyPatches = array_values(array_filter(
            $captured->patches,
            fn ($p) => str_contains($p['path'], '/rest/v1/branch_stock_varieties')
        ));
        $this->assertCount(1, $varietyPatches, 'Only the edited volume is written.');
        $this->assertStringContainsString('id=eq.30', $varietyPatches[0]['url']);
        $this->assertSame(8, $varietyPatches[0]['body']['quantity'] ?? null);
        $this->assertSame(5000, $varietyPatches[0]['body']['buying_cost'] ?? null, 'The cost is unchanged.');
        $this->assertSame(22000, $varietyPatches[0]['body']['selling_price'] ?? null, 'The price is unchanged.');
    }

    private function fakeSupabase(array $varietyRows): object
    {
        $captured = (object) ['patches' => []];

        Http::fake(function ($request) use ($varietyRows, $captured) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $method = $request->method();

            if ($method === 'PATCH' && str_contains($path, '/rest/v1/branch_stock_varieties')) {
                $captured->patches[] = [
                    'path' => $path,
                    'url' => $request->url(),
                    'body' => json_decode($request->body(), true) ?: [],
                ];

                return Http::response([], 200);
            }

            if ($method === 'GET' && str_contains($path, '/rest/v1/branch_stock_varieties')) {
                return Http::response($varietyRows, 200);
            }

            if ($method === 'GET' && str_contains($path, '/rest/v1/branch_stock')) {
                return Http::response([[
                    'id' => 10,
                    'branch_id' => 8,
                    'product_id' => 1,
                    'quantity' => 15,
                    'buying_cost' => 15500,
                    'selling_price' => 22000,
                    'category' => 'Oil Fragrance',
                    'date_received' => '2026-11-20',
                    'created_at' => '2026-11-20 09:00:00+00',
                    'product' => [
                        'id' => 1,
                        'name' => 'Test Perfume',
                        'brand' => 'Test',
                        'category' => 'Oil Fragrance',
                        'images' => [],
                    ],
                ]], 200);
            }

            if ($method === 'GET' && str_contains($path, '/rest/v1/products')) {
                return Http::response([
                    ['id' => 1, 'name' => 'Test Perfume', 'brand' => 'Test', 'category' => 'Oil Fragrance'],
                ], 200);
            }

            if ($method === 'GET' && str_contains($path, '/rest/v1/branches')) {
                return Http::response([
                    ['id' => 8, 'name' => 'Dodoma branch', 'category' => 'autonomous'],
                ], 200);
            }

            return Http::response([], 200);
        });

        return $captured;
    }

    private function actingAsStockManager(): static
    {
        $user = new User;
        $user->forceFill([
            'id' => 700,
            'supabase_id' => 700,
            'name' => 'Stock Manager',
            'email' => 'stock.manager@example.co.tz',
            'role' => 'stock_manager',
            'branch_id' => 8,
            'status' => 'active',
        ]);

        return $this->be($user);
    }
}
