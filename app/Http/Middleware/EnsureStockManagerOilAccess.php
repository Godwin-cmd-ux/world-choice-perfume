<?php

namespace App\Http\Middleware;

use App\Services\StockManagerScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStockManagerOilAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!(new StockManagerScope())->canManageOilFragranceStock()) {
            abort(403, 'Oil fragrance management is not available for your branch.');
        }

        return $next($request);
    }
}
