<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Tests\TestCase;

/**
 * CSRF failures used to land on a bare "419 Page Expired". These tests keep
 * the friendly recovery path and the session handling that prevents most of
 * those failures in the first place.
 */
class CsrfSessionRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_token_mismatch_renders_a_helpful_page(): void
    {
        $response = $this->app->make(ExceptionHandler::class)->render(
            Request::create('/cashier/sales', 'POST'),
            new TokenMismatchException('CSRF token mismatch.')
        );

        $this->assertSame(419, $response->getStatusCode());
        $this->assertStringContainsString('Session Expired', $response->getContent());
        $this->assertStringContainsString('Reload page', $response->getContent());
    }

    public function test_a_stale_sign_in_post_returns_to_a_fresh_login_form(): void
    {
        $request = Request::create('/login', 'POST');
        $request->setLaravelSession(app('session')->driver());

        $response = $this->app->make(ExceptionHandler::class)->render(
            $request,
            new TokenMismatchException('CSRF token mismatch.')
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(route('login'), $response->headers->get('Location'));
        $this->assertSame('Your sign-in page expired. Please try signing in again.', session()->get('error'));
    }

    public function test_an_xhr_token_mismatch_returns_a_clear_json_error(): void
    {
        $request = Request::create('/api/customers', 'POST', [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);

        $response = $this->app->make(ExceptionHandler::class)->render(
            $request,
            new TokenMismatchException('CSRF token mismatch.')
        );

        $this->assertSame(419, $response->getStatusCode());

        $payload = json_decode($response->getContent(), true);
        $this->assertTrue((bool) ($payload['session_expired'] ?? false));
        $this->assertStringContainsString('session expired', strtolower((string) ($payload['message'] ?? '')));
    }

    public function test_logout_clears_the_session_and_rotates_the_token(): void
    {
        $user = User::factory()->create([
            'role' => 'super_admin',
            'status' => 'approved',
        ]);

        $this->actingAs($user);
        $tokenBefore = session()->token();

        $this->get(route('logout'))
            ->assertRedirect(route('home'));

        $this->assertGuest();
        $this->assertNotSame($tokenBefore, session()->token());
    }

    public function test_refreshing_the_signed_in_user_keeps_the_csrf_token(): void
    {
        $user = User::factory()->create([
            'role' => 'cashier',
            'status' => 'approved',
        ]);

        $this->actingAs($user);
        $tokenBefore = session()->token();
        $sessionBefore = session()->getId();

        // What the profile/self-email saves now do instead of login().
        auth()->setUser($user->fresh());

        $this->assertTrue(auth()->check());
        $this->assertSame($tokenBefore, session()->token());
        $this->assertSame($sessionBefore, session()->getId());
    }
}
