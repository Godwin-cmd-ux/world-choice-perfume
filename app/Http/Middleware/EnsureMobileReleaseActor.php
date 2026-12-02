<?php

namespace App\Http\Middleware;

use App\Services\SupabaseService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authorization for the mobile release endpoints.
 *
 * Three kinds of caller exist, and each is allowed different things:
 *
 *   staff           — a signed-in Super Admin using the app (X-Staff-Session),
 *                     decrypted and re-checked against the users table exactly
 *                     like EnsureStaffSessionApi does.
 *   admin_dashboard — the password-protected Streamlit dashboard, using the
 *                     dedicated MOBILE_RELEASE_ADMIN_TOKEN bearer token.
 *   github          — GitHub Actions, using the dedicated
 *                     MOBILE_RELEASE_GITHUB_TOKEN bearer token.
 *
 * Routes declare what they accept, e.g. `mobile-release.actor:github` for the
 * artifact upload so a leaked dashboard token can never push a binary, and
 * `mobile-release.actor:staff,admin_dashboard` for publish so CI can never
 * release anything by itself.
 *
 * Tokens are compared with hash_equals against configuration, and an unset
 * token disables that caller entirely rather than accepting anything.
 */
class EnsureMobileReleaseActor
{
    /** Mirrors EnsureStaffSessionApi — the token is never the authority. */
    private const MAX_AGE_SECONDS = 7200;

    public function handle(Request $request, Closure $next, string ...$allowed): Response
    {
        $allowed = $allowed === [] ? ['staff', 'admin_dashboard'] : $allowed;

        $actor = $this->staffActor($request) ?? $this->tokenActor($request);

        if ($actor === null) {
            return response()->json([
                'message' => 'This release operation requires an authenticated administrator or machine credential.',
                'code' => 'unauthenticated',
            ], 401);
        }

        if (! in_array($actor['type'], $allowed, true)) {
            return response()->json([
                'message' => 'This credential is not allowed to perform that release operation.',
                'code' => 'forbidden',
                'actor_type' => $actor['type'],
            ], 403);
        }

        $request->attributes->set('mobile_release_actor', $actor);

        return $next($request);
    }

    /** @return array{type: string, label: string}|null */
    public static function actor(Request $request): ?array
    {
        $actor = $request->attributes->get('mobile_release_actor');

        return is_array($actor) ? $actor : null;
    }

    /** @return array{type: string, label: string}|null */
    private function staffActor(Request $request): ?array
    {
        $token = $request->header(EnsureStaffSessionApi::HEADER);

        if (! is_string($token) || $token === '') {
            return null;
        }

        try {
            $payload = json_decode(Crypt::decryptString($token), true);
        } catch (\Throwable $e) {
            return null;
        }

        if (! is_array($payload) || ($payload['scope'] ?? null) !== 'staff_session') {
            return null;
        }

        $issuedAt = (int) ($payload['iat'] ?? 0);

        if ($issuedAt <= 0 || time() - $issuedAt > self::MAX_AGE_SECONDS) {
            return null;
        }

        $uid = $payload['uid'] ?? null;

        if ($uid === null || $uid === '') {
            return null;
        }

        $user = (new SupabaseService)->find('users', $uid, 'id,name,email,role,status');

        if (! $user || ($user['role'] ?? null) !== 'super_admin') {
            return null;
        }

        if (in_array((string) ($user['status'] ?? ''), ['pending', 'rejected', 'blocked'], true)) {
            return null;
        }

        $request->attributes->set('staff_user', $user);

        return [
            'type' => 'staff',
            'label' => (string) ($user['email'] ?? ('user:'.$uid)),
        ];
    }

    /** @return array{type: string, label: string}|null */
    private function tokenActor(Request $request): ?array
    {
        $bearer = $request->bearerToken();

        if (! is_string($bearer) || $bearer === '') {
            return null;
        }

        foreach (['admin_dashboard' => 'admin', 'github' => 'github'] as $type => $configKey) {
            $expected = (string) config("mobile_release.tokens.{$configKey}");

            if ($expected !== '' && hash_equals($expected, $bearer)) {
                return ['type' => $type, 'label' => $type];
            }
        }

        return null;
    }
}
