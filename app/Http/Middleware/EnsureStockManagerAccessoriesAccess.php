<?php

namespace App\Http\Middleware;

use App\Services\StockManagerScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStockManagerAccessoriesAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!(new StockManagerScope())->canManageBottleAccessoriesStock()) {
            abort(403, 'Bottle accessories management is not available for your branch.');
        }

        return $next($request);
    }
}
