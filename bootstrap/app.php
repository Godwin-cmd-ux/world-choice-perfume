<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        // CSRF protection covers every browser-facing route in the `web`
        // group. The previous blanket ['*'] exemption switched it off for the
        // whole application, so any cross-site page could submit our forms.
        //
        // The old `api/*` exception also caught the web route POST
        // /api/customers used by the sale pages, silently disabling its CSRF
        // check. True mobile endpoints live in routes/api.php, which has no
        // session or CSRF middleware at all, so they need no exception here.
        $middleware->validateCsrfTokens();
        $middleware->alias([
            'role' => \App\Http\Middleware\RoleMiddleware::class,
            'branch.access' => \App\Http\Middleware\BranchAccessMiddleware::class,
            'cashier.approved' => \App\Http\Middleware\EnsureCashierApproved::class,
            'staff.access' => \App\Http\Middleware\EnsureStaffAccess::class,
            'stock-manager.bottle-access' => \App\Http\Middleware\EnsureStockManagerBottleAccess::class,
            'stock-manager.oil-access' => \App\Http\Middleware\EnsureStockManagerOilAccess::class,
            'stock-manager.accessories-access' => \App\Http\Middleware\EnsureStockManagerAccessoriesAccess::class,
            'cross-branch.access' => \App\Http\Middleware\EnsureCrossBranchAccess::class,
            'cross-branch.readonly' => \App\Http\Middleware\EnsureCrossBranchReadOnly::class,
            'cashier-cross-branch.access' => \App\Http\Middleware\EnsureCashierCrossBranchAccess::class,
            'cashier-cross-branch.readonly' => \App\Http\Middleware\EnsureCashierCrossBranchReadOnly::class,
            'customer-care.hq' => \App\Http\Middleware\EnsureHeadQuarterCustomerCare::class,
            'orders.branch' => \App\Http\Middleware\EnsureOrderModuleAccess::class,
            'unit-cost.access' => \App\Http\Middleware\EnsureUnitCostAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Laravel maps TokenMismatchException to a 419 HttpException before
        // render callbacks run, so match on the status, not the class. A bare
        // "419 Page Expired" is almost always a page left open across a
        // sign-in, sign-out, or session expiry — tell the member what happened
        // and give them a way back instead of a raw error screen.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 419) {
                return;
            }

            $message = 'Your session expired or this page is no longer current. Reload the page and try again.';

            // A stale sign-in form is the one case where the error page is the
            // wrong answer: the member has typed a password into a page whose
            // token predates a deploy or a session reset. Send them back to a
            // freshly rendered form with a short explanation instead of making
            // them work out which button to press.
            if ($request->isMethod('POST')
                && in_array($request->path(), ['login', 'verify-staff-access'], true)) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->with(
                    $request->path() === 'verify-staff-access' ? 'staff_access_notice' : 'error',
                    'Your sign-in page expired. Please try signing in again.'
                );
            }

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'message' => $message,
                    'session_expired' => true,
                ], 419);
            }

            return response()
                ->view('errors.419', ['message' => $message, 'previousUrl' => url()->previous()], 419);
        });

        // An image/post body over the PHP limits (upload_max_filesize = 50M,
        // post_max_size = 60M) throws PostTooLargeException before validation
        // can run. Render a friendly page telling the user to stay under 50MB
        // instead of a raw 413 error.
        $exceptions->render(function (\Illuminate\Http\Exceptions\PostTooLargeException $e, Request $request) {
            $message = 'The uploaded file is too large. Images must be 50MB or less — please choose a smaller file and try again.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message, 'errors' => ['file' => [$message]]], 413);
            }

            return response()
                ->view('errors.413', ['message' => $message, 'previousUrl' => url()->previous()], 413);
        });

        $exceptions->renderable(function (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Application Error: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        });
    })->create();
