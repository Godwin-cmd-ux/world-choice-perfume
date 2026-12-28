<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SupabaseService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Product transfers must record which bottle volume and variety shipped.
 *
 * The volume picker is offered for every product that has bottle varieties,
 * whatever its category, and products stocked in before variety tracking still
 * get the branch's volumes so the bottling can be stated.
 */
class StockTransferVolumeTest extends TestCase
{
    private const FROM_BRANCH = 8;
    private const TO_BRANCH = 9;

    protected function setUp(): void
    {
        parent::setUp();
        SupabaseService::clearCache();
    }

    public function test_a_product_without_variety_records_still_offers_the_branch_volumes(): void
    {
        $this->fakeSupabase();

        $response = $this->actingAsStockManager()->get('/stock-manager/stock-transfers/create?type=product');

        $response->assertOk();
        $response->assertViewHas('productVarieties', []);
        $response->assertViewHas('bottleVolumeChoices', function ($choices): bool {
            return is_array($choices)
                && count($choices) === 6
                && $choices[0]['volume'] === 6
                && ! empty($choices[4]['variants']);
        });
    }

    public function test_a_brand_perfume_product_records_the_picked_volume_and_variety(): void
    {
        $state = $this->fakeSupabase();

        $this->actingAsStockManager()
            ->post('/stock-manager/stock-transfers', [
                'type' => 'product',
                'to_branch_id' => self::TO_BRANCH,
                'officer_name' => 'Amina Yusuf',
                'officer_phone' => '0754000111',
                'items' => [[
                    'product_id' => 2,
                    'quantity' => 3,
                    'volume' => '50',
                    'variant' => 'box_logo_yellow',
                ]],
            ])
            ->assertRedirect();

        $item = $this->firstInsert($state, 'stock_transfer_items');
        $this->assertSame(2, (int) $item['product_id']);
        $this->assertSame('50', (string) $item['volume']);
        $this->assertSame('box_logo_yellow', $item['variant']);

        $movement = $this->firstInsert($state, 'stock_movements');
        $this->assertSame(-3, (int) $movement['quantity']);
        $this->assertStringContainsString('50ml', (string) $movement['notes']);
    }

    public function test_a_volume_without_a_variety_is_rejected(): void
    {
        $state = $this->fakeSupabase();

        $this->actingAsStockManager()
            ->post('/stock-manager/stock-transfers', [
                'type' => 'product',
                'to_branch_id' => self::TO_BRANCH,
                'officer_name' => 'Amina Yusuf',
                'officer_phone' => '0754000111',
                'items' => [[
                    'product_id' => 2,
                    'quantity' => 3,
                    'volume' => '50',
                    'variant' => '',
                ]],
            ])
            ->assertSessionHasErrors('items');

        $this->assertSame([], $state->inserts, 'A rejected bottling must not create a transfer.');
    }

    public function test_a_brand_perfume_product_with_variety_stock_is_checked_against_it(): void
    {
        $state = $this->fakeSupabase(tracked: true);

        $this->actingAsStockManager()->get('/stock-manager/stock-transfers/create?type=product')
            ->assertOk()
            ->assertViewHas('productVarieties', function ($varieties): bool {
                return isset($varieties['2'])
                    && $varieties['2'][0]['volume'] === 50
                    && $varieties['2'][0]['variants'][0]['available'] === 5;
            });

        $this->actingAsStockManager()
            ->post('/stock-manager/stock-transfers', [
                'type' => 'product',
                'to_branch_id' => self::TO_BRANCH,
                'officer_name' => 'Amina Yusuf',
                'officer_phone' => '0754000111',
                'items' => [[
                    'product_id' => 2,
                    'quantity' => 9,
                    'volume' => '50',
                    'variant' => 'box_logo_yellow',
                ]],
            ])
            ->assertSessionHasErrors('items');

        $this->assertSame([], $state->inserts, 'A bottling with too little stock must not transfer.');
    }

    // ========================
    // Products-based branch (Head Quarters-Mikocheni)
    // ========================

    public function test_a_products_based_branch_lists_every_volume_in_stock_without_a_variety(): void
    {
        $this->fakeSupabase(tracked: true, category: 'products_based');

        $this->actingAsStockManager()->get('/stock-manager/stock-transfers/create?type=product')
            ->assertOk()
            ->assertViewHas('tracksBottleVariety', false)
            ->assertViewHas('productVarieties', function ($varieties): bool {
                return isset($varieties['2'])
                    && $varieties['2'][0]['volume'] === 50
                    && $varieties['2'][0]['available'] === 5
                    && $varieties['2'][0]['variants'] === [];
            })
            ->assertViewHas('bottleVolumeChoices', function ($choices): bool {
                return count($choices) === 6 && $choices[4]['volume'] === 50 && $choices[4]['variants'] === [];
            });
    }

    public function test_a_products_based_branch_transfers_a_volume_without_a_variety(): void
    {
        $state = $this->fakeSupabase(tracked: true, category: 'products_based');

        $this->actingAsStockManager()
            ->post('/stock-manager/stock-transfers', [
                'type' => 'product',
                'to_branch_id' => self::TO_BRANCH,
                'officer_name' => 'Amina Yusuf',
                'officer_phone' => '0754000111',
                'items' => [[
                    'product_id' => 2,
                    'quantity' => 3,
                    'volume' => '50',
                    'variant' => '',
                ]],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $item = $this->firstInsert($state, 'stock_transfer_items');
        $this->assertSame('50', (string) $item['volume']);
        $this->assertEmpty($item['variant'] ?? null);

        // No bottle tracking: no variety bucket is touched.
        $this->assertSame([], array_values(array_filter(
            $state->inserts,
            fn (array $insert): bool => $insert['table'] === 'branch_stock_varieties'
        )));

        $movement = $this->firstInsert($state, 'stock_movements');
        $this->assertSame(-3, (int) $movement['quantity']);
        $this->assertStringContainsString('50ml', (string) $movement['notes']);
    }

    public function test_a_products_based_branch_rejects_a_volume_it_does_not_use(): void
    {
        $state = $this->fakeSupabase(tracked: true, category: 'products_based');

        $this->actingAsStockManager()
            ->post('/stock-manager/stock-transfers', [
                'type' => 'product',
                'to_branch_id' => self::TO_BRANCH,
                'officer_name' => 'Amina Yusuf',
                'officer_phone' => '0754000111',
                'items' => [[
                    'product_id' => 2,
                    'quantity' => 1,
                    'volume' => '7',
                    'variant' => '',
                ]],
            ])
            ->assertSessionHasErrors('items');

        $this->assertSame([], $state->inserts);
    }

    // ========================
    // Helpers
    // ========================

    private function actingAsStockManager(): static
    {
        $user = new User;
        $user->forceFill([
            'id' => 700,
            'supabase_id' => 700,
            'name' => 'Stock Manager',
            'email' => 'stock.manager@example.co.tz',
            'role' => 'stock_manager',
            'branch_id' => self::FROM_BRANCH,
            'status' => 'active',
        ]);

        return $this->be($user);
    }

    private function fakeSupabase(bool $tracked = false, string $category = 'autonomous'): object
    {
        $state = (object) [
            'branches' => [
                ['id' => self::FROM_BRANCH, 'name' => 'Head Quarters-Mikocheni', 'category' => $category, 'is_active' => 'true'],
                ['id' => self::TO_BRANCH, 'name' => 'Dodoma branch', 'category' => 'autonomous', 'is_active' => 'true'],
            ],
            'branchStock' => [
                ['id' => 10, 'branch_id' => self::FROM_BRANCH, 'product_id' => 2, 'quantity' => 40, 'buying_cost' => 1000, 'selling_price' => 2000, 'category' => 'Brand Perfume'],
            ],
            'varieties' => $tracked
                ? [['id' => 20, 'branch_id' => self::FROM_BRANCH, 'product_id' => 2, 'volume' => 50, 'variant' => 'box_logo_yellow', 'quantity' => 5]]
                : [],
            'products' => [
                ['id' => 2, 'name' => 'Chanel Bleu', 'brand' => 'Chanel', 'category' => 'Brand Perfume'],
            ],
            'inserts' => [],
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
                    'branches' => $state->branches,
                    'branch_stock' => $state->branchStock,
                    'branch_stock_varieties' => $state->varieties,
                    'products' => $state->products,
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

            return Http::response([['id' => 1]], 200);
        });

        return $state;
    }

    /** Apply the PostgREST eq/in filters the controller relies on. */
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
}
