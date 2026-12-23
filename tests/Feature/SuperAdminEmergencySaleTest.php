<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SupabaseService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A Super Admin has no branch, so an emergency sale they record names the
 * branch on the form and must land there: the branch's stock is deducted and
 * the sale is noted as an emergency sale by the Super Admin, while ordinary
 * staff can never be redirected to someone else's branch.
 */
class SuperAdminEmergencySaleTest extends TestCase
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
                    return Http::response([array_merge((array) $body, ['id' => 900])], 201);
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
                return Http::response([['id' => 10, 'name' => 'Head Quarters-Mikocheni']], 200);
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

    private function actingAsSuperAdmin(?int $branchId = null): static
    {
        $user = new User;
        $user->forceFill([
            'id' => 51,
            'supabase_id' => 51,
            'name' => 'Super Admin',
            'email' => 'super@example.co.tz',
            'role' => 'super_admin',
            'branch_id' => $branchId,
            'status' => 'active',
        ]);

        return $this->be($user);
    }

    private function payload(): array
    {
        return [
            'sale_type' => 'retail',
            'payment_mode' => 'single',
            'payments' => [
                ['method' => 'cash', 'amount' => 150000],
            ],
            'items' => [
                ['product_id' => 360, 'quantity' => 2],
            ],
        ];
    }

    private function postedBodies(string $table): array
    {
        $bodies = [];

        foreach (Http::recorded() as [$request]) {
            if ($request->method() !== 'POST' || ! str_ends_with($request->url(), "/rest/v1/{$table}")) {
                continue;
            }

            $decoded = json_decode($request->body(), true);
            if (is_array($decoded)) {
                $bodies[] = $decoded;
            }
        }

        return $bodies;
    }

    private function patchedBodies(string $table): array
    {
        $bodies = [];

        foreach (Http::recorded() as [$request]) {
            if ($request->method() !== 'PATCH') {
                continue;
            }

            if (! str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), "/rest/v1/{$table}")) {
                continue;
            }

            $decoded = json_decode($request->body(), true);
            if (is_array($decoded)) {
                $bodies[] = $decoded;
            }
        }

        return $bodies;
    }

    public function test_a_super_admin_records_an_emergency_sale_at_the_chosen_branch(): void
    {
        $this->fakeSupabase();

        $response = $this->actingAsSuperAdmin()->post('/cashier/sales?branch_id=10', $this->payload());

        $response->assertRedirect(route('cashier.sales.show', 900));

        $sales = $this->postedBodies('sales');
        $this->assertCount(1, $sales);
        $this->assertSame(10, $sales[0]['branch_id']);
        $this->assertSame(150000, $sales[0]['total']);
        $this->assertSame('Emergency sale by Super Admin', $sales[0]['notes']);

        // Stock of the chosen branch, not of any other, is what moves.
        $stockPatches = $this->patchedBodies('branch_stock');
        $this->assertCount(1, $stockPatches);
        $this->assertSame(8, $stockPatches[0]['quantity']);
    }

    public function test_the_emergency_sale_form_offers_the_branches_to_sell_from(): void
    {
        $this->fakeSupabase();

        $response = $this->actingAsSuperAdmin()->get('/cashier/sales/create?branch_id=10');

        $response->assertOk();
        $response->assertSee('Emergency sale');
        $response->assertSee('Head Quarters-Mikocheni');
    }

    public function test_ordinary_cashiers_cannot_name_another_branch_on_a_sale(): void
    {
        $this->fakeSupabase();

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

        $response = $this->be($user)->post('/cashier/sales?branch_id=99', $this->payload());

        $response->assertRedirect(route('cashier.sales.show', 900));

        $sales = $this->postedBodies('sales');
        $this->assertCount(1, $sales);
        $this->assertSame(10, $sales[0]['branch_id']);
        $this->assertNull($sales[0]['notes']);
    }
}
