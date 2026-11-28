<?php

namespace App\Http\Middleware;

use App\Services\StockManagerScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStockManagerBottleAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        // Both branch categories use Bottle Stock. Products-based branches
        // (Head Quarters-Mikocheni and branches created like it) get a narrow
        // 10ml-only volume list from the scope instead of a 403.
        if (!(new StockManagerScope())->canManageBottleStock()) {
            abort(403, 'Bottle Stock management is not available for your branch.');
        }

        return $next($request);
    }
}
