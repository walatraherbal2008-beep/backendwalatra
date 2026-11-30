<?php

namespace App\Jobs;

use App\Services\Catalog\CatalogWriteLock;
use Closure;
use Symfony\Component\HttpKernel\Exception\HttpException;

class GuardCatalogJob
{
    public function handle(object $job, Closure $next): mixed
    {
        if (! config('services.product_directory.enabled')) {
            return $next($job);
        }
        try {
            return app(CatalogWriteLock::class)->run(fn () => $next($job));
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() !== 503) {
                throw $exception;
            }
            $job->release(10);

            return null;
        }
    }
}
