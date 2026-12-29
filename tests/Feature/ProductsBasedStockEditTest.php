<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SupabaseService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Head Quarters-Mikocheni holds complete products, so a manual stock count is
 * a plain correction: it needs no empty bottles, moves no bottle stock, and
 * does not page the super-admin.
 */
class ProductsBasedStockEditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SupabaseService::clearCache();
    }

    public function test_products_based_increase_needs_no_bottles_and_sends_no_notification(): void
    {
        $captured = $this->fakeSupabase('products_based', 0);
        $this->actingAsStockManager();

        $response = $this->patch('/stock-manager/product-stock/10', [
            'quantity' => 12,
            'unit_cost' => 1000,
            'selling_price' => 2000,
        ]);

        $response->assertRedirect(route('stock-manager.product-stock'));
        $response->assertSessionHasNoErrors();

        $this->assertSame([], $this->patchesFor($captured->updates, 'bottle_stock'), 'A complete-product count must not move bottle stock.');
        $this->assertSame([], $this->insertsFor($captured->inserts, 'bottle_stock_movements'));
        $this->assertNotSame([], $this->patchesFor($captured->updates, 'branch_stock'), 'The count itself must be saved.');
        $this->assertSame([], $this->insertsFor($captured->inserts, 'admin_notifications'), 'The super-admin must not be paged.');
        $this->assertNotSame([], $this->insertsFor($captured->inserts, 'audit_logs'), 'The audit trail must keep the change.');
    }

    public function test_products_based_variety_increase_needs_no_bottles_and_sends_no_notification(): void
    {
        $captured = $this->fakeSupabase('products_based', 0);
        $this->actingAsStockManager();

        $response = $this->patch('/stock-manager/product-stock/varieties/30', [
            'quantity' => 15,
            'unit_cost' => 1000,
            'selling_price' => 2000,
        ]);

        $response->assertRedirect(route('stock-manager.product-stock'));
        $response->assertSessionHasNoErrors();

        $this->assertSame([], $this->patchesFor($captured->updates, 'bottle_stock'));
        $this->assertSame([], $this->insertsFor($captured->inserts, 'bottle_stock_movements'));
        $this->assertSame([], $this->insertsFor($captured->inserts, 'admin_notifications'));
        $this->assertNotSame([], $this->patchesFor($captured->updates, 'branch_stock_varieties'));
    }

    public function test_autonomous_branch_still_notifies_the_super_admin(): void
    {
        $captured = $this->fakeSupabase('autonomous', 50);
        $this->actingAsStockManager();

        $this->patch('/stock-manager/product-stock/10', [
            'quantity' => 8,
            'unit_cost' => 1000,
            'selling_price' => 2000,
        ])->assertRedirect(route('stock-manager.product-stock'));

        $this->assertNotSame([], $this->insertsFor($captured->inserts, 'admin_notifications'));
    }

    private function fakeSupabase(string $category, int $bottleQuantity): object
    {
        $varietyStock = [['id' => 30, 'branch_id' => 8, 'product_id' => 1, 'volume' => 50, 'variant' => 'box_logo_yellow', 'quantity' => 10]];
        // An object keeps the captured writes shared with the closure.
        $captured = (object) ['updates' => [], 'inserts' => []];

        Http::fake(function ($request) use ($category, $bottleQuantity, $varietyStock, $captured) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $method = $request->method();

            if ($method === 'GET' && str_contains($path, '/rest/v1/branch_stock_varieties')) {
                return Http::response($varietyStock, 200);
            }
            if ($method === 'GET' && str_contains($path, '/rest/v1/branch_stock')) {
                return Http::response([[
                    'id' => 10, 'branch_id' => 8, 'product_id' => 1,
                    'quantity' => 10, 'buying_cost' => 1000, 'selling_price' => 2000,
                ]], 200);
            }
            if ($method === 'GET' && str_contains($path, '/rest/v1/products')) {
                return Http::response([[
                    'id' => 1, 'name' => 'Test Perfume', 'brand' => 'Test', 'category' => 'Oil Fragrance',
                ]], 200);
            }
            if ($method === 'GET' && str_contains($path, '/rest/v1/bottle_stock')) {
                return Http::response([[
                    'id' => 20, 'branch_id' => 8, 'volume' => '50ml',
                    'variant' => 'box_logo_yellow', 'quantity' => $bottleQuantity,
                ]], 200);
            }
            if ($method === 'GET' && str_contains($path, '/rest/v1/branches')) {
                return Http::response([[
                    'id' => 8, 'name' => 'Head Quarters-Mikocheni', 'category' => $category,
                ]], 200);
            }

            if ($method === 'PATCH') {
                $data = (array) $request->data();
                $table = str_contains($path, '/rest/v1/bottle_stock') ? 'bottle_stock'
                    : (str_contains($path, '/rest/v1/branch_stock_varieties') ? 'branch_stock_varieties'
                    : (str_contains($path, '/rest/v1/branch_stock') ? 'branch_stock' : 'other'));
                $captured->updates[] = ['table' => $table, 'data' => $data];

                return Http::response([['id' => 1]], 200);
            }

            if ($method === 'POST') {
                $data = (array) $request->data();
                $table = str_contains($path, '/rest/v1/bottle_stock_movements') ? 'bottle_stock_movements'
                    : (str_contains($path, '/rest/v1/stock_movements') ? 'stock_movements'
                    : (str_contains($path, '/rest/v1/admin_notifications') ? 'admin_notifications'
                    : (str_contains($path, '/rest/v1/audit_logs') ? 'audit_logs' : 'other')));
                $captured->inserts[] = ['table' => $table, 'data' => $data];

                return Http::response([$data], 200);
            }

            return Http::response([], 200);
        });

        return $captured;
    }

    private function patchesFor(array $updates, string $table): array
    {
        return array_values(array_filter($updates, fn ($update) => $update['table'] === $table));
    }

    private function insertsFor(array $inserts, string $table): array
    {
        return array_values(array_filter($inserts, fn ($insert) => $insert['table'] === $table));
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
