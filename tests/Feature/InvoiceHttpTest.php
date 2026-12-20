<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SupabaseService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The HTTP side: the PDF response, the 403 for an unauthorised role, the
 * signed customer link, the mobile API with its session token, and the
 * additive migration.
 */
class InvoiceHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SupabaseService::clearCache();

        config([
            'contact.phone' => '+255 710 603 637',
            'info_mail.address' => 'info@worldchoiceperfume.com',
            'info_mail.name' => 'World Choice Perfumes',
        ]);
    }

    private function staff(int $id, string $role, ?int $branchId): User
    {
        $user = new User;
        $user->forceFill([
            'id' => $id,
            'supabase_id' => $id,
            'name' => 'Staff ' . $id,
            'email' => "staff{$id}@example.test",
            'role' => $role,
            'branch_id' => $branchId,
            'status' => 'active',
        ]);

        return $user;
    }

    private function fakeRest(): void
    {
        Http::fake(function (Request $request) {
            $url = urldecode($request->url());

            if (str_contains($url, '/rest/v1/sales')) {
                if (preg_match('/id=eq\.(\d+)/', $url, $m) && (int) $m[1] === 102) {
                    return Http::response([['id' => 102, 'sale_number' => 'SALE-102', 'branch_id' => 8, 'cashier_id' => 20, 'subtotal' => 10000, 'discount' => 0, 'total' => 10000, 'payment_status' => 'paid', 'created_at' => '2026-12-02T11:00:00+00:00']], 200);
                }

                if (preg_match('/id=eq\.(\d+)/', $url, $m)) {
                    return Http::response([[
                        'id' => 101, 'sale_number' => 'SALE-101', 'branch_id' => 8, 'cashier_id' => 19, 'customer_id' => 12,
                        'subtotal' => 90000, 'discount' => 5000, 'total' => 85000, 'payment_status' => 'paid',
                        'payment_method' => 'cash', 'payment_summary' => 'Cash 85000', 'created_at' => '2026-12-01T10:00:00+00:00',
                        'customer' => ['id' => 12, 'name' => 'Amina Yusuf', 'phone' => '0754111222'],
                        'cashier' => ['id' => 19, 'name' => 'Cashier One'],
                        'branch' => ['id' => 8, 'name' => 'Mikocheni', 'address' => 'Mikocheni B'],
                        'items' => [['id' => 1, 'sale_id' => 101, 'product_id' => 5, 'product_name' => 'Oud Royale 50ml', 'quantity' => 2, 'unit_price' => 30000, 'total' => 60000, 'product' => ['id' => 5, 'name' => 'Oud Royale', 'brand' => 'WCP']]],
                    ]], 200);
                }

                return Http::response([], 200);
            }

            if (str_contains($url, '/rest/v1/sale_items')) {
                return Http::response([
                    ['id' => 1, 'sale_id' => 101, 'product_id' => 5, 'product_name' => 'Oud Royale 50ml', 'quantity' => 2, 'unit_price' => 30000, 'total' => 60000],
                ], 200);
            }

            if (str_contains($url, '/rest/v1/customers')) {
                return Http::response([['id' => 12, 'name' => 'Amina Yusuf', 'phone' => '0754111222']], 200);
            }

            if (str_contains($url, '/rest/v1/branches')) {
                return Http::response([['id' => 8, 'name' => 'Mikocheni', 'address' => 'Mikocheni B']], 200);
            }

            if (str_contains($url, '/rest/v1/users')) {
                return Http::response([['id' => 19, 'name' => 'Cashier One', 'role' => 'cashier', 'branch_id' => 8, 'status' => 'active']], 200);
            }

            if (str_contains($url, '/rest/v1/products')) {
                return Http::response([['id' => 5, 'name' => 'Oud Royale', 'brand' => 'WCP']], 200);
            }

            if (str_contains($url, '/rest/v1/orders')) {
                if (preg_match('/id=eq\.(\d+)/', $url, $m) && (int) $m[1] === 202) {
                    return Http::response([['id' => 202, 'order_number' => 'ORD-202', 'branch_id' => 8, 'customer_id' => 12, 'status' => 'picked', 'total' => 45000, 'payment_status' => 'unpaid', 'created_at' => '2026-12-10T08:00:00+00:00', 'cashier_id' => 19, 'assigned_to' => 19]], 200);
                }

                return Http::response([
                    ['id' => 201, 'order_number' => 'ORD-201', 'branch_id' => 8, 'customer_id' => 12, 'status' => 'served', 'total' => 45000, 'payment_status' => 'unpaid', 'created_at' => '2026-12-10T08:00:00+00:00', 'cashier_id' => 19, 'assigned_to' => 19, 'served_at' => '2026-12-10T09:00:00+00:00', 'customer' => ['id' => 12, 'name' => 'Amina Yusuf'], 'cashier' => ['id' => 19, 'name' => 'Cashier One'], 'branch' => ['id' => 8, 'name' => 'Mikocheni', 'address' => 'Mikocheni B'], 'items' => [['id' => 11, 'order_id' => 201, 'product_id' => 5, 'product_name' => 'Oud Royale', 'quantity' => 1, 'unit_price' => 45000, 'total' => 45000, 'product' => ['id' => 5, 'name' => 'Oud Royale', 'brand' => 'WCP']]]],
                    ['id' => 202, 'order_number' => 'ORD-202', 'branch_id' => 8, 'customer_id' => 12, 'status' => 'picked', 'total' => 45000, 'payment_status' => 'unpaid', 'created_at' => '2026-12-10T08:00:00+00:00', 'cashier_id' => 19, 'assigned_to' => 19],
                ], 200);
            }

            if (str_contains($url, '/rest/v1/order_items')) {
                return Http::response([
                    ['id' => 11, 'order_id' => 201, 'product_id' => 5, 'product_name' => 'Oud Royale', 'quantity' => 1, 'unit_price' => 45000, 'total' => 45000],
                ], 200);
            }

            return Http::response([], 200);
        });
    }

    private function pdfResponse()
    {
        return response('', 200, ['Content-Type' => 'application/pdf']);
    }

    public function test_cashier_downloads_own_sale_invoice_as_pdf(): void
    {
        $this->fakeRest();

        $response = $this->actingAs($this->staff(19, 'cashier', 8))->get('/invoices/sales/101');

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('content-type'));
        $response->assertHeader('content-disposition');
        $this->assertStringContainsString('Invoice-SALE-101.pdf', (string) $response->headers->get('content-disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent(), 'the body is a real PDF document');
    }

    public function test_another_cashiers_sale_invoice_is_refused(): void
    {
        $this->fakeRest();

        $response = $this->actingAs($this->staff(19, 'cashier', 8))->get('/invoices/sales/102');

        $response->assertForbidden();
    }

    public function test_branch_admin_from_another_branch_is_refused(): void
    {
        $this->fakeRest();

        $this->actingAs($this->staff(2, 'branch_admin', 11))->get('/invoices/sales/101')->assertForbidden();
        $this->actingAs($this->staff(2, 'branch_admin', 11))->get('/invoices/orders/201')->assertForbidden();
        $this->actingAs($this->staff(2, 'branch_admin', 8))->get('/invoices/sales/101')->assertOk();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/invoices/sales/101')->assertRedirect('/login');
    }

    public function test_served_order_invoice_works_and_an_unserved_order_is_refused(): void
    {
        $this->fakeRest();
        $admin = $this->staff(2, 'branch_admin', 8);

        $served = $this->actingAs($admin)->get('/invoices/orders/201');
        $served->assertOk();
        $this->assertSame('application/pdf', $served->headers->get('content-type'));

        $this->actingAs($admin)->get('/invoices/orders/202')->assertForbidden();
    }

    public function test_public_customer_invoice_needs_a_valid_signed_link_and_a_served_order(): void
    {
        $this->fakeRest();

        $this->get('/invoice/order/201')->assertForbidden();

        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('invoices.public.order', now()->addMinutes(10), ['order' => 201]);
        $this->get($url)->assertOk();

        $pickedUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute('invoices.public.order', now()->addMinutes(10), ['order' => 202]);
        $this->get($pickedUrl)->assertNotFound();
    }

    public function test_mobile_api_returns_pdf_for_authorized_staff_and_401_without_session(): void
    {
        $this->fakeRest();

        $token = \Illuminate\Support\Facades\Crypt::encryptString(json_encode([
            'scope' => 'staff_session',
            'uid' => 19,
            'iat' => time(),
        ]));

        $this->getJson('/api/cashier/sales/101/invoice')->assertStatus(401);

        $ok = $this->withHeaders(['X-Staff-Session' => $token])->get('/api/cashier/sales/101/invoice');
        $ok->assertOk();
        $this->assertSame('application/pdf', $ok->headers->get('content-type'));

        // Sale 102 belongs to cashier 20.
        $this->withHeaders(['X-Staff-Session' => $token])->get('/api/cashier/sales/102/invoice')->assertForbidden();
    }

    public function test_migration_adds_additive_columns(): void
    {
        $this->artisan('migrate')->assertSuccessful();

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('sales', 'order_id'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('sale_items', 'product_name'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('order_items', 'product_name'));
    }
}
