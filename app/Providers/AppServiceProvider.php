<?php

namespace App\Providers;

use App\Contracts\PaymentGateway;
use App\Contracts\ShippingLocationProvider;
use App\Contracts\ShippingRateProvider;
use App\Contracts\WarehouseDirectoryProvider;
use App\Contracts\WarehouseStockProvider;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Observers\ProductObserver;
use App\Observers\ProductVariantObserver;
use App\Services\Catalog\CatalogAvailability;
use App\Services\Catalog\CatalogWriteLock;
use App\Services\Payments\MidtransPaymentGateway;
use App\Services\Payments\UnavailablePaymentGateway;
use App\Services\Shipping\EverproLocationProvider;
use App\Services\Shipping\ShippingApiRateProvider;
use App\Services\Shipping\SimulatedShippingRateProvider;
use App\Services\Shipping\UnavailableShippingRateProvider;
use App\Services\Warehouse\ExternalWarehouseDirectoryProvider;
use App\Services\Warehouse\SimulatedWarehouseStockProvider;
use App\Services\Warehouse\UnavailableWarehouseStockProvider;
use App\Services\Warehouse\WarehouseApiStockProvider;
use App\Support\CheckoutSimulation;
use App\Support\ClientIdentity;
use App\Support\PhoneNumber;
use App\Support\ProductionSecurity;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CatalogWriteLock::class);
        $this->app->scoped(CatalogAvailability::class);
        $this->app->singleton(ShippingLocationProvider::class, function ($app): ShippingLocationProvider {
            return $app->make(EverproLocationProvider::class);
        });

        $this->app->singleton(WarehouseDirectoryProvider::class, function ($app): WarehouseDirectoryProvider {
            return $app->make(ExternalWarehouseDirectoryProvider::class);
        });

        $this->app->bind(
            WarehouseStockProvider::class,
            function ($app): WarehouseStockProvider {
                if (CheckoutSimulation::enabled()) {
                    return $app->make(SimulatedWarehouseStockProvider::class);
                }

                return config('services.warehouse.enabled')
                    && filled(config('services.warehouse.base_url'))
                    && filled(config('services.warehouse.token'))
                    ? $app->make(WarehouseApiStockProvider::class)
                    : $app->make(UnavailableWarehouseStockProvider::class);
            },
        );
        $this->app->singleton(PaymentGateway::class, function ($app): PaymentGateway {
            return filled(config('services.midtrans.server_key'))
                ? $app->make(MidtransPaymentGateway::class)
                : $app->make(UnavailablePaymentGateway::class);
        });
        $this->app->bind(ShippingRateProvider::class, function ($app): ShippingRateProvider {
            if (CheckoutSimulation::enabled()) {
                return $app->make(SimulatedShippingRateProvider::class);
            }

            return config('services.shipping.enabled')
                && filled(config('services.shipping.base_url'))
                && filled(config('services.shipping.token'))
                ? $app->make(ShippingApiRateProvider::class)
                : $app->make(UnavailableShippingRateProvider::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        ProductionSecurity::check();
        RateLimiter::for('warehouse-stock', fn (Request $request) => Limit::perMinute(30)->by('warehouse-stock:'.$request->user()?->id));
        RateLimiter::for('payment-webhook', fn ($request) => Limit::perMinute(300)->by('webhook:'.$request->ip()));
        RateLimiter::for('payment-create', fn ($request) => Limit::perMinute(10)->by('payment-create:'.$request->user()?->id.':'.$request->route('order')));
        RateLimiter::for('payment-refresh', fn ($request) => Limit::perMinute(12)->by('payment-refresh:'.$request->user()?->id.':'.$request->route('order')));
        Product::observe(ProductObserver::class);
        ProductVariant::observe(ProductVariantObserver::class);

        $throttledResponse = function (Request $request, array $headers): JsonResponse {
            return response()->json([
                'success' => false,
                'message' => 'Terlalu banyak percobaan. Silakan tunggu sebelum mencoba lagi.',
                'retry_after' => (int) ($headers['Retry-After'] ?? 0),
            ], 429, $headers);
        };

        RateLimiter::for('otp-request', function (Request $request) use ($throttledResponse): array {
            $rawPhone = $request->input('phone');
            $rawPhone = is_string($rawPhone) && strlen($rawPhone) <= 20 ? $rawPhone : '';

            try {
                $phoneKey = PhoneNumber::normalize($rawPhone);
            } catch (InvalidArgumentException) {
                $phoneKey = 'invalid:'.hash('sha256', $rawPhone);
            }

            return [
                // perMinute(maximum requests, duration in minutes).
                Limit::perMinute(max(1, (int) config('security.otp_request_phone_limit', 10)), 1)
                    ->by('phone:'.$phoneKey)
                    ->response($throttledResponse),
                Limit::perMinute(max(1, (int) config('security.otp_request_ip_limit', 20)), 15)
                    ->by('ip:'.ClientIdentity::ip($request))
                    ->response($throttledResponse),
            ];
        });

        RateLimiter::for('otp-verify', function (Request $request) use ($throttledResponse): array {
            $challengeId = $request->input('challenge_id');
            $challengeKey = is_int($challengeId) || is_string($challengeId)
                ? (string) $challengeId
                : 'invalid';

            return [
                Limit::perMinutes(5, 10)->by(
                    'challenge:'.$challengeKey.'|'.ClientIdentity::ip($request),
                )->response($throttledResponse),
                Limit::perMinutes(5, max(1, (int) config('security.otp_verify_ip_limit', 30)))->by(
                    'ip:'.ClientIdentity::ip($request),
                )->response($throttledResponse),
            ];
        });

        RateLimiter::for('login', function (Request $request) use ($throttledResponse): Limit {
            $email = $request->input('email');
            $email = is_string($email) ? strtolower($email) : 'invalid';

            return Limit::perMinute(5)->by(
                $email.'|'.$request->ip(),
            )->response($throttledResponse);
        });

        RateLimiter::for('catalog', function (Request $request) use ($throttledResponse): array {
            $key = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return [
                Limit::perMinute(120)
                    ->by('catalog:'.$key)
                    ->response($throttledResponse),
            ];
        });

        RateLimiter::for('store-onboarding', function (Request $request) use ($throttledResponse): Limit {
            $key = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perHour(5)
                ->by('store-onboarding:'.$key)
                ->response($throttledResponse);
        });

        RateLimiter::for('store-admin-invitation', function (Request $request) use ($throttledResponse): Limit {
            $key = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perHour(20)
                ->by('store-admin-invitation:'.$key)
                ->response($throttledResponse);
        });

    }
}
