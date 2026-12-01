<?php

namespace App\Services\Warehouse;

use App\Models\ExternalStockProduct;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\CatalogWriteLock;
use App\Services\Catalog\SyncExternalProducts;
use Illuminate\Support\Facades\DB;

class MapExistingStockProducts
{
    /** Exact legacy codes and single-variant products only. Never guess a variant. */
    public function map(): array
    {
        app(SyncExternalProducts::class)->sync(requireEnabled: false);

        return app(CatalogWriteLock::class)->run(fn () => DB::transaction(function (): array {
            $mapped = 0;
            $conflicts = [];
            foreach (Product::with('variants')->get() as $product) {
                $code = $product->external_product_code ?: $product->product_code;
                if (! ExternalStockProduct::where('code', $code)->where('is_listed', true)->exists()) {
                    continue;
                }
                $variants = $product->variants()->withTrashed()->lockForUpdate()->get();
                if ($variants->count() !== 1) {
                    $conflicts[] = $code;

                    continue;
                }
                $variant = $variants->sole();
                if (filled($variant->external_product_code)) {
                    continue;
                }
                if (ProductVariant::withTrashed()->where('external_product_code', $code)->exists()) {
                    $conflicts[] = $code;

                    continue;
                }
                $variant->update(['external_product_code' => $code]);
                $mapped++;
            }

            return ['mapped' => $mapped, 'unmapped' => ProductVariant::where('status', 'active')
                ->whereHas('product', fn ($query) => $query->where('status', 'active'))
                ->whereNull('external_product_code')->count(), 'conflicts' => $conflicts];
        }));
    }
}
