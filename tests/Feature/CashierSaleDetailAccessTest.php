<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SupabaseService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Opening a sale from the cashier's daily sales report.
 *
 * The report lists every sale of the branch, most of them rung up by other
 * cashiers, so each row has to open. Sales from another branch stay closed.
 */
class CashierSaleDetailAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SupabaseService::clearCache();
    }

    public function test_a_cashier_can_open_a_colleagues_sale_from_the_branch_report(): void
    {
        $this->fakeSale(branchId: 11, cashierId: 77);

        $response = $this->get('/cashier/sales/5');

        $response->assertOk();
        $response->assertSee('SAL-5');
        $response->assertSee('Oud Royale');
    }

    public function test_a_sale_from_another_branch_is_refused(): void
    {
        $this->fakeSale(branchId: 12, cashierId: 77);

        $this->get('/cashier/sales/5')->assertForbidden();
    }

    private function fakeSale(int $branchId, int $cashierId): void
    {
        Http::fake(function (Request $request) use ($branchId, $cashierId) {
            $url = urldecode($request->url());

            if ($request->method() === 'HEAD') {
                return Http::response('', 200, ['Content-Range' => '0-0/1']);
            }

            if (str_contains($url, '/rest/v1/sales?')) {
                return Http::response([[
                    'id' => 5,
                    'sale_number' => 'SAL-5',
                    'branch_id' => $branchId,
                    'cashier_id' => $cashierId,
                    'cashier' => ['id' => $cashierId, 'name' => 'Amina Said'],
                    'customer' => null,
                    'branch' => ['id' => $branchId, 'name' => 'Mikocheni', 'address' => 'Mikocheni'],
                    'sale_type' => 'retail',
                    'payment_method' => 'cash',
                    'total' => 85000,
                    'created_at' => '2026-12-20T09:00:00',
                    'items' => [[
                        'id' => 1,
                        'product_id' => 9,
                        'product' => ['id' => 9, 'name' => 'Oud Royale', 'brand' => 'World Choice'],
                        'quantity' => 1,
                        'unit_price' => 85000,
                        'total' => 85000,
                        'volume' => null,
                        'variant' => null,
                    ]],
                ]], 200);
            }

            return Http::response([], 200);
        });

        $user = new User;
        $user->forceFill([
            'id' => 14,
            'supabase_id' => 31,
            'name' => 'Neema Joseph',
            'email' => 'neema@example.co.tz',
            'role' => 'cashier',
            'branch_id' => 11,
            'status' => 'active',
        ]);
        $this->be($user);
    }
}
