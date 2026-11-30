<?php

namespace App\Services\Catalog;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Concurrent write leases; only destructive replacement requires exclusivity. */
class CatalogWriteLock
{
    private ?string $token = null;

    public function run(Closure $callback): mixed
    {
        if ($this->token !== null) {
            return $callback();
        }
        $token = (string) Str::uuid();
        $this->state(function (array &$state) use ($token): void {
            if ($state['exclusive'] !== null) {
                $this->busy();
            }
            $state['active'][$token] = time() + 900;
        });
        $this->token = $token;
        try {
            return $callback();
        } finally {
            $this->token = null;
            $this->state(function (array &$state) use ($token): void {
                unset($state['active'][$token]);
            });
        }
    }

    public function exclusive(Closure $callback): mixed
    {
        return $this->run(function () use ($callback): mixed {
            $this->state(function (array &$state): void {
                if (array_diff(array_keys($state['active']), [$this->token]) !== []) {
                    $this->busy();
                }
                $state['exclusive'] = $this->token;
            });
            try {
                return $callback();
            } finally {
                $this->state(function (array &$state): void {
                    if ($state['exclusive'] === $this->token) {
                        $state['exclusive'] = null;
                    }
                });
            }
        });
    }

    public function assertExclusive(): void
    {
        $this->state(function (array &$state): void {
            if ($this->token === null || $state['exclusive'] !== $this->token) {
                $this->busy();
            }
        });
    }

    private function state(Closure $callback): void
    {
        if (! app()->environment('testing') && in_array(config('cache.default'), ['array', 'null'], true)) {
            throw new HttpException(503, 'Operasi katalog memerlukan cache bersama (database atau Redis).');
        }
        $gate = Cache::lock('walatra-catalog-write', 10);
        try {
            $gate->block(2);
        } catch (LockTimeoutException) {
            $this->busy();
        }
        try {
            $state = Cache::get('walatra-catalog-leases', ['active' => [], 'exclusive' => null]);
            $state['active'] = array_filter($state['active'], fn (int $expires): bool => $expires > time());
            if (! isset($state['active'][$state['exclusive'] ?? ''])) {
                $state['exclusive'] = null;
            }
            $callback($state);
            Cache::put('walatra-catalog-leases', $state, 1800);
        } finally {
            $gate->release();
        }
    }

    private function busy(): never
    {
        throw new HttpException(503, 'Katalog sedang diperbarui atau request lain masih berjalan. Silakan coba lagi.', headers: ['Retry-After' => '5']);
    }
}
