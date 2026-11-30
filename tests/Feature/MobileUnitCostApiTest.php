<?php

namespace Tests\Feature;

use App\Services\SupabaseService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The mobile Stock Manager module's Unit Costs twin.
 *
 * HQ Mikocheni may list and assign confidential costs; every other branch is
 * refused, the scope hides the module, and Product Stock edits can no longer
 * change a branch price.
 */
class MobileUnitCostApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SupabaseService::clearCache();
    }

    public function test_hq_scope_exposes_the_unit_cost_module_and_queue(): void
    {
        $this->fakeBackend();

        $this->withHeaders(['X-Staff-Session' => $this->token(700)])
            ->getJson('/api/sm/scope')
            ->assertOk()
            ->assertJsonPath('can_manage_unit_costs', true);

        $this->withHeaders(['X-Staff-Session' => $this->token(700)])
            ->getJson('/api/sm/unit-costs')
            ->assertOk()
            ->assertJsonPath('can_manage_unit_costs', true)
            ->assertJsonPath('counts.pending', 1)
            ->assertJsonPath('counts.assigned', 1)
            ->assertJsonPath('pending.0.product_name', 'Ocean Blue')
            ->assertJsonPath('pending.0.unit_cost', null)
            ->assertJsonPath('assigned.0.unit_cost', 12000);
    }

    public function test_a_branch_manager_cannot_open_or_see_unit_costs(): void
    {
        $this->fakeBackend();

        $this->withHeaders(['X-Staff-Session' => $this->token(701)])
            ->getJson('/api/sm/scope')
            ->assertOk()
            ->assertJsonPath('can_manage_unit_costs', false);

        $this->withHeaders(['X-Staff-Session' => $this->token(701)])
            ->getJson('/api/sm/unit-costs')
            ->assertStatus(403);

        $this->withHeaders(['X-Staff-Session' => $this->token(701)])
            ->putJson('/api/sm/unit-costs/99', ['unit_cost' => 15000])
            ->assertStatus(403);
    }

    public function test_hq_assigns_a_cost_and_the_deadline_is_cleared(): void
    {
        $state = $this->fakeBackend();

        $this->withHeaders(['X-Staff-Session' => $this->token(700)])
            ->putJson('/api/sm/unit-costs/99', ['unit_cost' => 15000, 'selling_price' => 26000])
            ->assertOk()
            ->assertJsonPath('message', 'Unit cost saved for Ocean Blue.');

        $patches = array_values(array_filter(
            $state->patches,
            fn (array $patch): bool => $patch['table'] === 'product_costs'
        ));

        $this->assertNotEmpty($patches, 'The assigned cost must be persisted.');

        $assigned = null;
        foreach ($patches as $patch) {
            if (array_key_exists('unit_cost', $patch['data'])) {
                $assigned = $patch['data'];
            }
        }

        $this->assertNotNull($assigned, 'No unit_cost was written.');
        $this->assertSame(15000.0, (float) $assigned['unit_cost']);
        $this->assertNotNull($assigned['unit_cost_assigned_at']);
        $this->assertArrayHasKey('notification_due_at', $assigned);
        $this->assertNull($assigned['notification_due_at']);
    }

    public function test_stock_edit_is_quantity_only_and_ignores_a_posted_price(): void
    {
        $state = $this->fakeBackend();

        $this->withHeaders(['X-Staff-Session' => $this->token(701)])
            ->putJson('/api/sm/product-stock/10', ['quantity' => 7, 'selling_price' => 999])
            ->assertOk();

        $patches = array_values(array_filter(
            $state->patches,
            fn (array $patch): bool => $patch['table'] === 'branch_stock'
        ));

        $this->assertNotEmpty($patches, 'The quantity update must be persisted.');
        $this->assertSame(7, (int) $patches[0]['data']['quantity']);
        $this->assertArrayNotHasKey('selling_price', $patches[0]['data']);
    }

    /** Token shape issued by StaffAuthController after a password check. */
    private function token(int $uid): string
    {
        return Crypt::encryptString(json_encode([
            'scope' => 'staff_session',
            'uid' => $uid,
            'iat' => time(),
        ]));
    }

    private function fakeBackend(): object
    {
        $due = now()->addHours(12)->toIso8601String();

        $state = (object) [
            'users' => [
                ['id' => 700, 'name' => 'HQ Manager', 'role' => 'stock_manager', 'status' => 'active', 'branch_id' => 10],
                ['id' => 701, 'name' => 'Dodoma Manager', 'role' => 'stock_manager', 'status' => 'active', 'branch_id' => 8],
            ],
            'branches' => [
                ['id' => 8, 'name' => 'Dodoma branch', 'category' => 'autonomous', 'is_active' => 'true'],
                ['id' => 10, 'name' => 'Headquaters-Mikocheni', 'category' => 'products_based', 'is_active' => 'true'],
            ],
            'products' => [
                ['id' => 99, 'name' => 'Ocean Blue', 'brand' => 'Reef', 'category' => 'Brand Perfume'],
                ['id' => 100, 'name' => 'Amber Oil', 'brand' => 'World Choice', 'category' => 'Oil Fragrance'],
            ],
            'costs' => [
                [
                    'id' => 1,
                    'product_id' => 99,
                    'unit_cost' => null,
                    'selling_price' => 25000,
                    'unit_cost_assigned_at' => null,
                    'notification_due_at' => $due,
                    'notified_at' => null,
                    'created_at' => now()->subHours(3)->toIso8601String(),
                    'updated_at' => now()->toIso8601String(),
                    'branch' => ['id' => 8, 'name' => 'Dodoma branch'],
                    'product' => ['id' => 99, 'name' => 'Ocean Blue', 'brand' => 'Reef', 'category' => 'Brand Perfume', 'images' => []],
                ],
                [
                    'id' => 2,
                    'product_id' => 100,
                    'unit_cost' => 12000,
                    'selling_price' => 30000,
                    'unit_cost_assigned_at' => now()->subDay()->toIso8601String(),
                    'notification_due_at' => null,
                    'notified_at' => null,
                    'created_at' => now()->subDays(2)->toIso8601String(),
                    'updated_at' => now()->subDay()->toIso8601String(),
                    'branch' => ['id' => 10, 'name' => 'Headquaters-Mikocheni'],
                    'product' => ['id' => 100, 'name' => 'Amber Oil', 'brand' => 'World Choice', 'category' => 'Oil Fragrance', 'images' => []],
                ],
            ],
            'stock' => [
                ['id' => 10, 'branch_id' => 8, 'product_id' => 99, 'quantity' => 4, 'selling_price' => 25000, 'category' => 'Brand Perfume'],
            ],
            'patches' => [],
            'inserts' => [],
        ];

        Http::fake(function (Request $request) use ($state) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $marker = '/rest/v1/';
            if (! str_contains($path, $marker)) {
                return Http::response([], 200);
            }

            $table = explode('/', substr($path, strpos($path, $marker) + strlen($marker)))[0];
            $method = $request->method();
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            if ($method === 'GET') {
                $rows = match ($table) {
                    'users' => $state->users,
                    'branches' => $state->branches,
                    'products' => $state->products,
                    'product_costs' => $state->costs,
                    'branch_stock' => $state->stock,
                    default => [],
                };

                return Http::response($this->filter($rows, $query), 200);
            }

            $body = json_decode($request->body(), true) ?: [];

            if ($method === 'POST') {
                $state->inserts[] = ['table' => $table, 'data' => $body];

                return Http::response([array_merge(['id' => 900 + count($state->inserts)], $body)], 201);
            }

            if ($method === 'PATCH' || $method === 'PUT') {
                $state->patches[] = ['table' => $table, 'data' => $body];

                return Http::response([], 200);
            }

            return Http::response([], 200);
        });

        return $state;
    }

    /** The PostgREST filters these endpoints actually use. */
    private function filter(array $rows, array $query): array
    {
        foreach ($query as $field => $value) {
            if (! is_string($value)) {
                continue;
            }

            if (str_starts_with($value, 'eq.')) {
                $wanted = substr($value, 3);
                $rows = array_filter($rows, fn (array $row): bool => (string) ($row[$field] ?? '') === $wanted);
            } elseif ($value === 'is.null') {
                $rows = array_filter($rows, fn (array $row): bool => ($row[$field] ?? null) === null);
            } elseif ($value === 'not.is.null') {
                $rows = array_filter($rows, fn (array $row): bool => ($row[$field] ?? null) !== null);
            } elseif (str_starts_with($value, 'lte.')) {
                $limit = substr($value, 4);
                $rows = array_filter($rows, fn (array $row): bool => (string) ($row[$field] ?? '') <= $limit);
            }
        }

        return array_values($rows);
    }
}
