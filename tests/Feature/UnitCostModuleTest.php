<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SupabaseService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Centralised product pricing and the HQ Mikocheni Unit Costs module.
 *
 * Unit cost is confidential: only the HQ Mikocheni Stock Manager and the Super
 * Administrator may read or write it, and the branch-facing product stock page
 * must not contain it even in a data- attribute.
 */
class UnitCostModuleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SupabaseService::clearCache();
    }

    private function fakeSupabase(array $options = []): object
    {
        $costRows = $options['costRows'] ?? [];
        $stockRows = $options['stockRows'] ?? [];
        $captured = (object) ['productCostPosts' => [], 'productCostPatches' => [], 'stockPatches' => []];

        Http::fake(function (Request $request) use ($costRows, $stockRows, $captured) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $method = $request->method();
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            if (str_contains($path, '/rest/v1/product_costs')) {
                if ($method === 'GET') {
                    $filter = (string) ($query['unit_cost_assigned_at'] ?? '');
                    $rows = array_values(array_filter($costRows, function ($row) use ($filter) {
                        $assigned = ($row['unit_cost_assigned_at'] ?? null) !== null;
                        if ($filter === 'is.null') {
                            return !$assigned;
                        }
                        if ($filter === 'not.is.null') {
                            return $assigned;
                        }

                        return true;
                    }));

                    return Http::response($rows, 200);
                }

                $body = json_decode($request->body(), true) ?: [];
                if ($method === 'POST') {
                    $captured->productCostPosts[] = $body;

                    return Http::response([$body], 201);
                }
                if ($method === 'PATCH') {
                    $captured->productCostPatches[] = $body;

                    return Http::response([], 200);
                }
            }

            if (str_contains($path, '/rest/v1/branch_stock_varieties')) {
                return Http::response([], 200);
            }

            if (str_contains($path, '/rest/v1/branch_stock')) {
                if ($method === 'PATCH') {
                    $captured->stockPatches[] = json_decode($request->body(), true) ?: [];

                    return Http::response([], 200);
                }

                return Http::response($stockRows, 200);
            }

            if (str_contains($path, '/rest/v1/products')) {
                if ($method === 'POST') {
                    return Http::response([[
                        'id' => 99,
                        'name' => 'Ocean Blue',
                        'category' => 'Brand Perfume',
                    ]], 201);
                }

                return Http::response($options['products'] ?? [[
                    'id' => 99, 'name' => 'Ocean Blue', 'brand' => 'Reef', 'category' => 'Brand Perfume',
                ]], 200);
            }

            if (str_contains($path, '/rest/v1/branches')) {
                return Http::response([
                    ['id' => 8, 'name' => 'Dodoma branch', 'category' => 'autonomous'],
                    ['id' => 10, 'name' => 'Headquaters-Mikocheni', 'category' => 'products_based'],
                ], 200);
            }

            return Http::response([], 200);
        });

        return $captured;
    }

    private function adminNotifications(): array
    {
        $posts = [];
        foreach (Http::recorded() as [$request]) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/rest/v1/admin_notifications')) {
                $posts[] = json_decode($request->body(), true) ?: [];
            }
        }

        return $posts;
    }

    private function actingAsStaff(string $role, int $branchId, int $id = 700): static
    {
        $user = new User;
        $user->forceFill([
            'id' => $id,
            'supabase_id' => $id,
            'name' => ucfirst($role) . ' User',
            'email' => "{$role}@example.co.tz",
            'role' => $role,
            'branch_id' => $branchId,
            'status' => 'active',
        ]);

        return $this->be($user);
    }

    private function pendingCostRow(): array
    {
        return [
            'id' => 5,
            'product_id' => 99,
            'unit_cost' => null,
            'selling_price' => 12000,
            'registered_branch_id' => 8,
            'unit_cost_assigned_at' => null,
            'notification_due_at' => now()->addDay()->toIso8601String(),
            'notified_at' => null,
            'created_at' => now()->subHours(4)->toIso8601String(),
            'updated_at' => now()->subHours(4)->toIso8601String(),
            'product' => ['id' => 99, 'name' => 'Ocean Blue', 'brand' => 'Reef', 'category' => 'Brand Perfume', 'images' => []],
            'branch' => ['id' => 8, 'name' => 'Dodoma branch'],
        ];
    }

    public function test_hq_stock_manager_sees_the_pending_queue(): void
    {
        $this->fakeSupabase(['costRows' => [$this->pendingCostRow()]]);
        $this->actingAsStaff('stock_manager', 10);

        $response = $this->get('/stock-manager/unit-costs');

        $response->assertOk();
        $response->assertSee('Pending Unit Costs');
        $response->assertSee('Ocean Blue');
        $response->assertSee('Dodoma branch');
        $response->assertSee('Assign Cost');
    }

    public function test_super_admin_also_sees_the_module(): void
    {
        $this->fakeSupabase(['costRows' => [$this->pendingCostRow()]]);
        $this->actingAsStaff('super_admin', 8, 1);

        $this->get('/stock-manager/unit-costs')->assertOk()->assertSee('Ocean Blue');
    }

    public function test_another_branch_stock_manager_is_refused_by_the_backend(): void
    {
        $this->fakeSupabase(['costRows' => [$this->pendingCostRow()]]);
        $this->actingAsStaff('stock_manager', 8);

        $this->get('/stock-manager/unit-costs')->assertForbidden();
        $this->put('/stock-manager/unit-costs/99', ['unit_cost' => 5000])->assertForbidden();
    }

    public function test_assigning_a_unit_cost_updates_the_central_product_row(): void
    {
        $captured = $this->fakeSupabase(['costRows' => [$this->pendingCostRow()]]);
        $this->actingAsStaff('stock_manager', 10);

        $response = $this->put('/stock-manager/unit-costs/99', ['unit_cost' => 4500]);

        $response->assertRedirect(route('stock-manager.unit-costs.index'));

        $patch = $captured->productCostPatches[0] ?? [];
        $this->assertEquals(4500, $patch['unit_cost'] ?? null);
        $this->assertNotNull($patch['unit_cost_assigned_at'] ?? null);
        $this->assertArrayHasKey('notification_due_at', $patch);
        $this->assertNull($patch['notification_due_at']);
    }

    public function test_a_branch_registered_product_enters_the_pending_queue_without_a_cost(): void
    {
        $captured = $this->fakeSupabase();
        $this->actingAsStaff('stock_manager', 8);

        $this->post(route('stock-manager.products.store'), [
            'name' => 'Ocean Blue',
            'category' => 'Brand Perfume',
            'selling_price' => 12000,
            // A cost posted by an unauthorized branch is ignored, not stored.
            'unit_cost' => 300,
        ])->assertRedirect(route('stock-manager.products.index'));

        $insert = $captured->productCostPosts[0] ?? [];
        $this->assertSame(99, (int) ($insert['product_id'] ?? 0));
        $this->assertEquals(12000, $insert['selling_price'] ?? null);
        $this->assertNull($insert['unit_cost'] ?? null);
        $this->assertNull($insert['unit_cost_assigned_at'] ?? null);
        $this->assertNotNull($insert['notification_due_at'] ?? null);
        $this->assertSame(8, (int) ($insert['registered_branch_id'] ?? 0));
    }

    public function test_hq_can_register_a_product_with_its_cost_already_set(): void
    {
        $captured = $this->fakeSupabase();
        $this->actingAsStaff('stock_manager', 10);

        $this->post(route('stock-manager.products.store'), [
            'name' => 'Ocean Blue',
            'category' => 'Brand Perfume',
            'selling_price' => 12000,
            'unit_cost' => 5000,
        ])->assertRedirect(route('stock-manager.products.index'));

        $insert = $captured->productCostPosts[0] ?? [];
        $this->assertEquals(5000, $insert['unit_cost'] ?? null);
        $this->assertNotNull($insert['unit_cost_assigned_at'] ?? null);
        $this->assertNull($insert['notification_due_at'] ?? null);
    }

    public function test_product_stock_hides_unit_cost_from_a_branch_manager(): void
    {
        $stockRows = [[
            'id' => 1, 'branch_id' => 8, 'product_id' => 99, 'quantity' => 10,
            'buying_cost' => 4000, 'selling_price' => 9000, 'category' => 'Brand Perfume',
            'date_received' => '2026-11-01',
            'product' => ['id' => 99, 'name' => 'Ocean Blue', 'brand' => 'Reef', 'category' => 'Brand Perfume', 'images' => []],
        ]];
        $this->fakeSupabase(['stockRows' => $stockRows]);
        $this->actingAsStaff('stock_manager', 8);

        $response = $this->get('/stock-manager/product-stock');

        $response->assertOk();
        $response->assertSee('Selling Price');
        $response->assertDontSee('Unit Cost');
        $response->assertDontSee('Profit / Unit');
        $response->assertDontSee('data-cost');
    }

    public function test_product_stock_shows_unit_cost_to_hq(): void
    {
        $stockRows = [[
            'id' => 1, 'branch_id' => 10, 'product_id' => 99, 'quantity' => 10,
            'buying_cost' => 4000, 'selling_price' => 9000, 'category' => 'Brand Perfume',
            'date_received' => '2026-11-01',
            'product' => ['id' => 99, 'name' => 'Ocean Blue', 'brand' => 'Reef', 'category' => 'Brand Perfume', 'images' => []],
        ]];
        $this->fakeSupabase(['stockRows' => $stockRows]);
        $this->actingAsStaff('stock_manager', 10);

        $response = $this->get('/stock-manager/product-stock');

        $response->assertOk();
        $response->assertSee('Unit Cost');
    }

    public function test_editing_stock_quantity_does_not_overwrite_prices(): void
    {
        $stockRows = [[
            'id' => 1, 'branch_id' => 8, 'product_id' => 99, 'quantity' => 10,
            'buying_cost' => 4000, 'selling_price' => 9000, 'category' => 'Brand Perfume',
            'product' => ['id' => 99, 'name' => 'Ocean Blue', 'category' => 'Brand Perfume'],
        ]];
        $captured = $this->fakeSupabase(['stockRows' => $stockRows]);
        $this->actingAsStaff('stock_manager', 8);

        $this->patch('/stock-manager/product-stock/1', [
            'quantity' => 7,
            'unit_cost' => 1,
            'selling_price' => 2,
        ])->assertRedirect(route('stock-manager.product-stock'));

        $patch = $captured->stockPatches[0] ?? [];
        $this->assertSame(7, (int) ($patch['quantity'] ?? 0));
        $this->assertArrayNotHasKey('buying_cost', $patch);
        $this->assertArrayNotHasKey('selling_price', $patch);
    }
}
