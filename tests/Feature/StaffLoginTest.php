<?php

namespace Tests\Feature;

use App\Services\SupabaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Staff sign in with the email and password already on their account.
 *
 * The company secret code guards staff registration only, so /login must
 * render the form immediately and POST /login must accept credentials without
 * the code having been entered first.
 */
class StaffLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // SupabaseService's request-level cache outlives a single test.
        SupabaseService::clearCache();
    }

    public function test_the_login_page_shows_the_email_and_password_form_without_a_secret_code(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertViewIs('auth.login');
        $response->assertSee('Sign in to your staff account');
        $response->assertSee('name="email"', false);
        $response->assertSee('name="password"', false);
    }

    public function test_staff_sign_in_with_the_credentials_already_on_their_account(): void
    {
        $this->fakeUsers();

        $response = $this->post('/login', [
            'email' => 'amina@worldchoiceperfume.com',
            'password' => 'correct-horse',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('cashier.dashboard'));
    }

    public function test_a_wrong_password_is_still_rejected(): void
    {
        $this->fakeUsers();

        $response = $this->post('/login', [
            'email' => 'amina@worldchoiceperfume.com',
            'password' => 'not-the-password',
        ]);

        $this->assertGuest();
        $response->assertSessionHasErrors('email');
    }

    /**
     * The Supabase answers the sign-in flow reads: the account row, then the
     * audit write it records after a successful sign-in.
     */
    private function fakeUsers(): void
    {
        Http::fake(function (Request $request) {
            $url = urldecode($request->url());

            if (str_contains($url, '/rest/v1/users')) {
                return Http::response([[
                    'id' => 7,
                    'name' => 'Amina',
                    'email' => 'amina@worldchoiceperfume.com',
                    'phone' => '0712345678',
                    'password' => Hash::make('correct-horse'),
                    'role' => 'cashier',
                    'status' => 'active',
                    'branch_id' => null,
                    'otp_verified' => true,
                ]], 200);
            }

            return Http::response([], 201);
        });
    }
}
