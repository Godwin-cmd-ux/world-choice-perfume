<?php

namespace App\Http\Middleware;

use App\Services\ProductCostService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Unit costs are confidential: only the HQ Mikocheni Stock Manager and the
 * Super Administrator may reach any screen that shows or edits them. The check
 * runs on the request, not in a blade, so a guessed URL is refused too.
 */
class EnsureUnitCostAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!ProductCostService::canManageUnitCosts($request->user())) {
            abort(403, 'Unit costs are available only to HQ Mikocheni stock management and the Super Administrator.');
        }

        return $next($request);
    }
}
