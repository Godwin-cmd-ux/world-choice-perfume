<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SupabaseService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Two small additions:
 *
 * 1. A 100ml (Plastic) bottle variety, stocked in only at Kinondoni and
 *    Dodoma. Other branches reject it and never see the option.
 * 2. A "Pure Oil" category on the product stock entry form. It is stocked
 *    the same way as Oil Fragrance: bottle volume and variety are required and
 *    empty bottles are taken from this branch's bottle stock.
 */
class Plastic100mlAndPureOilTest extends TestCase
{
    private const KINONDONI = 71;
    private const DODOMA = 8;
    private const ARUSHA = 5;

    protected function setUp(): void
    {
        parent::setUp();
        SupabaseService::clearCache();
    }

    public function test_kinondoni_can_stock_in_100ml_plastic(): void
    {
        $state = $this->fakeSupabase();
        $this->actingAsStockManager(self::KINONDONI);

        $response = $this->post('/stock-manager/bottle-stock/in', [
            'volume' => '100ml',
            'quantity' => 5,
            'bottle_type' => 'plastic',
        ]);

        $response->assertRedirect(route('stock-manager.bottle-stock'));
        $response->assertSessionHasNoErrors();

        // Kinondoni already has a plastic row in the fake, so it tops it up.
        $patch = $this->firstUpdate($state, 'bottle_stock');
        $this->assertSame(15, (int) $patch['quantity']);
        $this->assertNull($patch['has_box']);
        $this->assertNull($patch['has_logo']);

        $movement = $this->firstInsert($state, 'bottle_stock_movements');
        $this->assertSame('plastic', $movement['variant']);
        $this->assertStringContainsString('100ml (Plastic)', $movement['reason']);
    }

    public function test_dodoma_can_stock_in_100ml_plastic(): void
    {
        $state = $this->fakeSupabase();
        $this->actingAsStockManager(self::DODOMA);

        $this->post('/stock-manager/bottle-stock/in', [
            'volume' => '100ml',
            'quantity' => 3,
            'bottle_type' => 'plastic',
        ])->assertRedirect(route('stock-manager.bottle-stock'));

        $stock = $this->firstInsert($state, 'bottle_stock');
        $this->assertSame(self::DODOMA, (int) $stock['branch_id']);
        $this->assertSame('100ml', $stock['volume']);
        $this->assertSame('plastic', $stock['variant']);
        $this->assertNull($stock['has_box']);
        $this->assertNull($stock['has_logo']);
    }

    public function test_other_branch_cannot_stock_in_100ml_plastic(): void
    {
        $state = $this->fakeSupabase();
        $this->actingAsStockManager(self::ARUSHA);

        $this->post('/stock-manager/bottle-stock/in', [
            'volume' => '100ml',
            'quantity' => 3,
            'bottle_type' => 'plastic',
        ])->assertSessionHasErrors('bottle_type');

        $this->assertSame([], $state->inserts, 'A rejected plastic entry must not save stock.');
    }

    public function test_plastic_is_only_for_100ml(): void
    {
        $state = $this->fakeSupabase();
        $this->actingAsStockManager(self::KINONDONI);

        $this->post('/stock-manager/bottle-stock/in', [
            'volume' => '50ml',
            'quantity' => 3,
            'bottle_type' => 'plastic',
        ])->assertSessionHasErrors('bottle_type');

        $this->assertSame([], $state->inserts);
    }

    public function test_bottle_stock_page_labels_the_plastic_row(): void
    {
        $this->fakeSupabase();
        $this->actingAsStockManager(self::KINONDONI);

        $this->get('/stock-manager/bottle-stock')
            ->assertOk()
            ->assertViewHas('variantLabelMap', function ($map): bool {
                return in_array('100ml (Plastic)', $map, true);
            });

        $this->get('/stock-manager/bottle-stock/in')
            ->assertOk()
            ->assertViewHas('plastic100ml', true);

        $this->actingAsStockManager(self::ARUSHA);
        $this->get('/stock-manager/bottle-stock/in')
            ->assertOk()
            ->assertViewHas('plastic100ml', false);
    }

    public function test_product_entry_shows_pure_oil_and_lists_plastic_only_for_allowed_branches(): void
    {
        $this->fakeSupabase();
        $this->actingAsStockManager(self::KINONDONI);

        $response = $this->get('/stock-manager/product-stock/entry');
        $response->assertOk();
        $response->assertSee('Pure Oil');

        $variants = $response->viewData('bottleVariants');
        $this->assertArrayHasKey('plastic', $variants[100]);

        $this->actingAsStockManager(self::ARUSHA);
        $variants = $this->get('/stock-manager/product-stock/entry')->viewData('bottleVariants');
        $this->assertArrayNotHasKey('plastic', $variants[100]);
    }

    public function test_pure_oil_entry_uses_bottles_and_keeps_its_category(): void
    {
        $state = $this->fakeSupabase();
        $this->actingAsStockManager(self::KINONDONI);

        $response = $this->post('/stock-manager/product-stock/entry', [
            'product_id' => 1,
            'category' => 'Pure Oil',
            'date_received' => '2026-12-30',
            'items' => [[
                'quantity' => 2,
                'bottle_volume' => '100',
                'bottle_variant' => 'plastic',
                'selling_price' => 5000,
            ]],
        ]);

        $response->assertRedirect(route('stock-manager.product-stock'));
        $response->assertSessionHasNoErrors();

        $stock = $this->firstInsert($state, 'branch_stock');
        $this->assertSame('Pure Oil', $stock['category']);

        $variety = $this->firstInsert($state, 'branch_stock_varieties');
        $this->assertSame(100, (int) $variety['volume']);
        $this->assertSame('plastic', $variety['variant']);
        $this->assertSame(2, (int) $variety['quantity']);

        // The plastic bottles are taken off bottle stock.
        $patch = $this->firstUpdate($state, 'bottle_stock');
        $this->assertSame(8, (int) $patch['quantity']);
    }

    public function test_pure_oil_entry_requires_a_bottle_volume(): void
    {
        $this->fakeSupabase();
        $this->actingAsStockManager(self::KINONDONI);

        $this->post('/stock-manager/product-stock/entry', [
            'product_id' => 1,
            'category' => 'Pure Oil',
            'date_received' => '2026-12-30',
            'items' => [[
                'quantity' => 2,
                'selling_price' => 5000,
            ]],
        ])->assertSessionHasErrors('items.0.bottle_volume');
    }

    // ========================
    // Helpers
    // ========================

    private function actingAsStockManager(int $branchId): static
    {
        $user = new User;
        $user->forceFill([
            'id' => 700,
            'supabase_id' => 700,
            'name' => 'Stock Manager',
            'email' => 'stock.manager@example.co.tz',
            'role' => 'stock_manager',
            'branch_id' => $branchId,
            'status' => 'active',
        ]);

        return $this->be($user);
    }

    private function staffToken(int $uid): string
    {
        return Crypt::encryptString(json_encode([
            'scope' => 'staff_session',
            'uid' => $uid,
            'iat' => time(),
        ]));
    }

    private function fakeSupabase(): object
    {
        $state = (object) [
            'branches' => [
                ['id' => self::KINONDONI, 'name' => 'Kinondoni branch', 'category' => 'autonomous', 'is_active' => 'true'],
                ['id' => self::DODOMA, 'name' => 'Dodoma branch', 'category' => 'autonomous', 'is_active' => 'true'],
                ['id' => self::ARUSHA, 'name' => 'Arusha branch', 'category' => 'autonomous', 'is_active' => 'true'],
            ],
            'users' => [
                ['id' => 700, 'name' => 'Stock Manager', 'role' => 'stock_manager', 'status' => 'active', 'branch_id' => self::KINONDONI],
            ],
            'products' => [
                ['id' => 1, 'name' => 'Amber Oil', 'brand' => 'World Choice', 'category' => 'Oil Fragrance', 'is_active' => 'true'],
            ],
            'bottleStock' => [
                ['id' => 31, 'branch_id' => self::KINONDONI, 'volume' => '100ml', 'variant' => 'plastic', 'quantity' => 10, 'has_box' => null, 'has_logo' => null],
                ['id' => 32, 'branch_id' => self::KINONDONI, 'volume' => '50ml', 'variant' => 'box_logo_yellow', 'quantity' => 10],
            ],
            'branchStock' => [],
            'varieties' => [],
            'inserts' => [],
            'updates' => [],
        ];

        Http::fake(function (Request $request) use ($state) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $marker = '/rest/v1/';
            if (! str_contains($path, $marker)) {
                return Http::response([], 200);
            }

            $table = substr($path, strpos($path, $marker) + strlen($marker));
            $method = $request->method();

            if ($method === 'GET') {
                $rows = match ($table) {
                    'users' => $state->users,
                    'branches' => $state->branches,
                    'products' => $state->products,
                    'bottle_stock' => $state->bottleStock,
                    'branch_stock' => $state->branchStock,
                    'branch_stock_varieties' => $state->varieties,
                    default => [],
                };

                return Http::response($this->filterRows($rows, $request->url()), 200);
            }

            $payload = $request->data();
            $rows = is_array($payload) && array_is_list($payload) ? $payload : [$payload];

            if ($method === 'POST') {
                foreach ($rows as $row) {
                    $state->inserts[] = ['table' => $table, 'data' => (array) $row];
                }

                $inserted = array_map(
                    fn (array $row): array => array_merge(['id' => 900 + count($state->inserts)], $row),
                    $rows
                );

                return Http::response($inserted, 201);
            }

            if ($method === 'PATCH' || $method === 'PUT') {
                foreach ($rows as $row) {
                    $state->updates[] = ['table' => $table, 'data' => (array) $row];
                }

                return Http::response([['id' => 1]], 200);
            }

            return Http::response([], 200);
        });

        return $state;
    }

    private function filterRows(array $rows, string $url): array
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (! is_string($query) || $query === '') {
            return $rows;
        }

        parse_str($query, $params);
        foreach ($params as $field => $value) {
            if (! is_string($value)) {
                continue;
            }

            if (str_starts_with($value, 'eq.')) {
                $wanted = substr($value, 3);
                $rows = array_filter($rows, function ($row) use ($field, $wanted): bool {
                    $actual = $row[$field] ?? null;
                    $actual = is_bool($actual) ? ($actual ? 'true' : 'false') : (string) $actual;

                    return $actual === $wanted;
                });
            } elseif (str_starts_with($value, 'in.')) {
                $wanted = array_map('trim', explode(',', substr($value, 4, -1)));
                $rows = array_filter($rows, fn ($row): bool => in_array((string) ($row[$field] ?? ''), $wanted, true));
            }
        }

        return array_values($rows);
    }

    private function firstInsert(object $state, string $table): array
    {
        foreach ($state->inserts as $insert) {
            if ($insert['table'] === $table) {
                return $insert['data'];
            }
        }

        $this->fail("No INSERT captured for {$table}. Captured: ".json_encode($state->inserts));
    }

    private function firstUpdate(object $state, string $table): array
    {
        foreach ($state->updates as $update) {
            if ($update['table'] === $table) {
                return $update['data'];
            }
        }

        $this->fail("No UPDATE captured for {$table}. Captured: ".json_encode($state->updates));
    }
}
