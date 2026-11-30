<?php

namespace App\Http\Middleware;

use App\Services\Catalog\CatalogWriteLock;
use Closure;
use Illuminate\Http\Request;

class GuardCatalogWrites
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (! config('services.product_directory.enabled') || $request->isMethodSafe()) {
            return $next($request);
        }

        return app(CatalogWriteLock::class)->run(fn () => $next($request));
    }
}
