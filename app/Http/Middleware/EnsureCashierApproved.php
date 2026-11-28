<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureCashierApproved
{
    public function handle(Request $request, Closure $next)
    {
        $user = auth()->user();

        if ($user && !$user->isApproved()) {
            $message = ($user->status ?? '') === 'blocked'
                ? 'Your account has been blocked. Please contact your administrator.'
                : 'Your account is pending approval. Please wait for an administrator to approve your account.';

            $this->endSession();

            return redirect()->route('login')->with('error', $message);
        }

        return $next($request);
    }

    /**
     * Clear the CSRF token with the login. Keeping it around let a stale tab
     * post into this blocked session and see "419 Page Expired" instead of
     * being sent back to the sign-in screen.
     */
    private function endSession(): void
    {
        auth()->logout();
        session()->invalidate();
        session()->regenerateToken();
    }
}
