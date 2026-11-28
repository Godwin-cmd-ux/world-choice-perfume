<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SupabaseService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Head Quarters-Mikocheni (and any products-based branch) keeps Bottle Stock,
 * but only the 10ml bucket. Oil fragrance, accessories and bottle transfers
 * stay closed, and product bottling choices are narrowed to 10ml too.
 *
 * The website and the mobile API share the same rules, so both are pinned here
 * against a fake PostgREST backend.
 */
class ProductsBasedBottleStockAccessTest extends TestCase
{
    private const HQ_BRANCH = 10;
    private const FULL_BRANCH = 8;

    protected function setUp(): void
    {
        parent::setUp();
        SupabaseService::clearCache();
    }

    public function test_products_based_web_bottle_page_shows_only_ten_ml(): void
    {
        $this->fakeSupabase();
        $this->actingAsStockManager(self::HQ_BRANCH);

        $this->get('/stock-manager/bottle-stock')
            ->assertOk()
            ->assertViewHas('volumes', ['10ml'])
            ->assertViewHas('bottleMap', ['10ml' => 20])
            ->assertViewHas('bottleRecords', function ($records): bool {
                return $records->count() === 1 && $records->first()->volume === '10ml';
            });

        $this->get('/stock-manager/bottle-stock/in')
            ->assertOk()
            ->assertViewHas('volumes', ['10ml']);
    }

    public function test_products_based_web_stock_in_accepts_ten_ml_and_rejects_other_volumes(): void
    {
        $state = $this->fakeSupabase();
        $this->actingAsStockManager(self::HQ_BRANCH);

        $this->post('/stock-manager/bottle-stock/in', [
            'volume' => '50ml',
            'quantity' => 5,
        ])->assertSessionHasErrors('volume');

        $this->assertSame([], $state->inserts, 'A rejected volume must not write stock.');

        $this->post('/stock-manager/bottle-stock/in', [
            'volume' => '10ml',
            'quantity' => 12,
        ])->assertRedirect(route('stock-manager.bottle-stock'));

        $stock = $this->firstInsert($state, 'bottle_stock');
        $this->assertSame(self::HQ_BRANCH, (int) $stock['branch_id']);
        $this->assertSame('10ml', $stock['volume']);
        $this->assertSame('box_logo', $stock['variant']);
        $this->assertSame(12, (int) $stock['quantity']);

        $movement = $this->firstInsert($state, 'bottle_stock_movements');
        $this->assertSame('10ml', $movement['volume']);
        $this->assertSame(12, (int) $movement['quantity']);
    }

    public function test_products_based_web_branch_is_denied_oil_and_accessories(): void
    {
        $this->fakeSupabase();
        $this->actingAsStockManager(self::HQ_BRANCH);

        $this->get('/stock-manager/oil-fragrance')->assertStatus(403);
        $this->get('/stock-manager/bottle-accessories')->assertStatus(403);
    }

    public function test_scope_and_bottle_api_expose_ten_ml_only(): void
    {
        $this->fakeSupabase();
        $token = $this->staffToken(700);

        $this->withHeaders(['X-Staff-Session' => $token])
            ->getJson('/api/sm/scope')
            ->assertOk()
            ->assertJsonPath('is_products_only', true)
            ->assertJsonPath('can_bottle_stock', true)
            ->assertJsonPath('can_oil_fragrance', false)
            ->assertJsonPath('can_bottle_accessories', false)
            ->assertJsonPath('can_transfer_bottle', false)
            ->assertJsonPath('bottle_volumes', ['10ml']);

        $this->withHeaders(['X-Staff-Session' => $token])
            ->getJson('/api/sm/bottle-stock')
            ->assertOk()
            ->assertJsonPath('volumes', ['10ml'])
            ->assertJsonPath('bottleMap', ['10ml' => 20])
            ->assertJsonCount(1, 'bottleRecords')
            ->assertJsonPath('bottleRecords.0.volume', '10ml');

        $this->withHeaders(['X-Staff-Session' => $token])
            ->getJson('/api/sm/oil-fragrance')
            ->assertStatus(403);

        $this->withHeaders(['X-Staff-Session' => $token])
            ->getJson('/api/sm/bottle-accessories')
            ->assertStatus(403);
    }

    public function test_api_bottle_stock_in_accepts_ten_ml_and_rejects_other_volumes(): void
    {
        $state = $this->fakeSupabase();
        $headers = ['X-Staff-Session' => $this->staffToken(700)];

        $this->withHeaders($headers)
            ->postJson('/api/sm/bottle-stock/in', [
                'volume' => '50ml',
                'quantity' => 5,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('volume');

        $this->assertSame([], $state->inserts);

        $this->withHeaders($headers)
            ->postJson('/api/sm/bottle-stock/in', [
                'volume' => '10ml',
                'quantity' => 12,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Bottle stock added successfully.');

        $stock = $this->firstInsert($state, 'bottle_stock');
        $this->assertSame('10ml', $stock['volume']);
        $this->assertSame('box_logo', $stock['variant']);
        $this->assertSame(12, (int) $stock['quantity']);
    }

    public function test_api_transfer_form_limits_product_bottling_to_ten_ml(): void
    {
        $this->fakeSupabase();
        $headers = ['X-Staff-Session' => $this->staffToken(700)];

        $response = $this->withHeaders($headers)
            ->getJson('/api/sm/stock-transfers/create?type=product')
            ->assertOk()
            ->assertJsonPath('is_products_only', true);

        $varieties = $response->json('productVarieties.1');
        $this->assertIsArray($varieties);
        $this->assertSame([10], array_column($varieties, 'volume'));
        $this->assertSame('10ml', $varieties[0]['label']);
        $this->assertSame('box_logo', $varieties[0]['variants'][0]['key']);

        // Bottle transfers are not offered to a products-based sender at all.
        $this->withHeaders($headers)
            ->getJson('/api/sm/stock-transfers/create?type=bottle')
            ->assertStatus(403);
    }

    public function test_api_product_transfer_rejects_non_ten_ml_bottling(): void
    {
        $state = $this->fakeSupabase();
        $headers = ['X-Staff-Session' => $this->staffToken(700)];

        $this->withHeaders($headers)
            ->postJson('/api/sm/stock-transfers', [
                'type' => 'product',
                'to_branch_id' => self::FULL_BRANCH,
                'officer_name' => 'Amina Yusuf',
                'officer_phone' => '0754000111',
                'items' => [[
                    'product_id' => 1,
                    'quantity' => 2,
                    'volume' => '50',
                    'variant' => 'box_logo_yellow',
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items');

        $this->assertSame([], $state->inserts, 'A rejected bottling must not create a transfer.');

        // Nor may this branch send Bottle Stock transfers.
        $this->withHeaders($headers)
            ->postJson('/api/sm/stock-transfers', [
                'type' => 'bottle',
                'to_branch_id' => self::FULL_BRANCH,
                'officer_name' => 'Amina Yusuf',
                'officer_phone' => '0754000111',
                'items' => [[
                    'volume' => '10ml',
                    'variant' => 'box_logo',
                    'quantity' => 2,
                ]],
            ])
            ->assertStatus(403);
    }

    public function test_products_based_branch_is_not_a_bottle_transfer_target(): void
    {
        $this->fakeSupabase();
        $headers = ['X-Staff-Session' => $this->staffToken(701)];

        $this->withHeaders($headers)
            ->getJson('/api/sm/stock-transfers/create?type=bottle')
            ->assertOk()
            ->assertJsonCount(0, 'branches');

        $this->withHeaders($headers)
            ->getJson('/api/sm/stock-transfers/create?type=product')
            ->assertOk()
            ->assertJsonCount(1, 'branches')
            ->assertJsonPath('branches.0.id', self::HQ_BRANCH);
    }

    public function test_incoming_bottle_transfers_are_hidden_from_products_based_branch(): void
    {
        $this->fakeSupabase();

        $this->withHeaders(['X-Staff-Session' => $this->staffToken(700)])
            ->getJson('/api/sm/stock-transfers/incoming')
            ->assertOk()
            ->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.stock_type', 'product');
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

    /** The token shape StaffAuthController issues after a password check. */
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
            'users' => [
                ['id' => 700, 'name' => 'HQ Manager', 'role' => 'stock_manager', 'status' => 'active', 'branch_id' => self::HQ_BRANCH],
                ['id' => 701, 'name' => 'Full Manager', 'role' => 'stock_manager', 'status' => 'active', 'branch_id' => self::FULL_BRANCH],
            ],
            'branches' => [
                ['id' => self::FULL_BRANCH, 'name' => 'Dodoma branch', 'category' => 'autonomous', 'is_active' => 'true'],
                ['id' => self::HQ_BRANCH, 'name' => 'MIKOCHENI BRANCH HQ', 'category' => 'products_based', 'is_active' => 'true'],
            ],
            'bottleStock' => [
                ['id' => 1, 'branch_id' => self::HQ_BRANCH, 'volume' => '50ml', 'variant' => 'plain', 'quantity' => 5],
                ['id' => 2, 'branch_id' => self::HQ_BRANCH, 'volume' => '10ml', 'variant' => 'plain', 'quantity' => 20],
                ['id' => 3, 'branch_id' => self::FULL_BRANCH, 'volume' => '50ml', 'variant' => 'plain', 'quantity' => 40],
            ],
            'branchStock' => [
                ['id' => 10, 'branch_id' => self::HQ_BRANCH, 'product_id' => 1, 'quantity' => 100, 'buying_cost' => 1000, 'selling_price' => 2000, 'category' => 'Oil Fragrance'],
            ],
            'varieties' => [
                ['id' => 20, 'branch_id' => self::HQ_BRANCH, 'product_id' => 1, 'volume' => 10, 'variant' => 'box_logo', 'quantity' => 20],
                ['id' => 21, 'branch_id' => self::HQ_BRANCH, 'product_id' => 1, 'volume' => 50, 'variant' => 'box_logo_yellow', 'quantity' => 20],
            ],
            'products' => [
                ['id' => 1, 'name' => 'Amber Oil', 'brand' => 'World Choice', 'category' => 'Oil Fragrance'],
            ],
            'stockTransfers' => [
                ['id' => 11, 'transfer_number' => 'TF-BOTTLE', 'stock_type' => 'bottle', 'from_branch_id' => self::FULL_BRANCH, 'to_branch_id' => self::HQ_BRANCH, 'status' => 'in_transit'],
                ['id' => 12, 'transfer_number' => 'TF-PRODUCT', 'stock_type' => 'product', 'from_branch_id' => self::FULL_BRANCH, 'to_branch_id' => self::HQ_BRANCH, 'status' => 'in_transit'],
            ],
            'transferItems' => [
                ['id' => 111, 'transfer_id' => 11, 'stock_type' => 'bottle', 'volume' => '10ml', 'quantity' => 5, 'status' => 'in_transit'],
                ['id' => 112, 'transfer_id' => 12, 'stock_type' => 'product', 'product_id' => 1, 'quantity' => 5, 'status' => 'in_transit'],
            ],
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
                    'bottle_stock' => $state->bottleStock,
                    'branch_stock' => $state->branchStock,
                    'branch_stock_varieties' => $state->varieties,
                    'products' => $state->products,
                    'stock_transfers' => $state->stockTransfers,
                    'stock_transfer_items' => $state->transferItems,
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

    /** Apply the PostgREST eq/in/lte/gte filters the controllers rely on. */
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
            } elseif (str_starts_with($value, 'lte.')) {
                $rows = array_filter($rows, fn ($row): bool => (int) ($row[$field] ?? 0) <= (int) substr($value, 4));
            } elseif (str_starts_with($value, 'gte.')) {
                $rows = array_filter($rows, fn ($row): bool => (int) ($row[$field] ?? 0) >= (int) substr($value, 4));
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
