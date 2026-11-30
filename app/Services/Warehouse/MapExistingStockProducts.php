<?php

namespace App\Services\Warehouse;

use App\Models\Product;
use App\Services\Catalog\CatalogWriteLock;
use Illuminate\Support\Facades\DB;

class MapExistingStockProducts
{
    /** Exact existing local codes only; never create products or alter commercial data. */
    public function map(): array
    {
        // Explicit stock preparation may read the directory without enabling strict checkout.
        $rows = app(ExternalProductDirectoryClient::class)->products(requireEnabled: false);

        return app(CatalogWriteLock::class)->run(fn () => DB::transaction(function () use ($rows): array {
            $mapped = 0;
            $conflicts = [];
            foreach ($rows as $row) {
                $source = Product::where('product_code', $row['codename'])->whereNull('external_product_code')->lockForUpdate()->first();
                if (! $source) {
                    continue;
                }
                if (Product::withTrashed()->where('external_product_code', $row['codename'])->exists()) {
                    $conflicts[] = $row['codename'];

                    continue;
                }
                $source->update(['external_product_code' => $row['codename'], 'external_is_listed' => true,
                    'external_data_present' => $row['data_present'], 'external_synced_at' => now()]);
                $mapped++;
            }

            return ['mapped' => $mapped, 'unmapped' => Product::where('status', 'active')->whereNull('external_product_code')->count(), 'conflicts' => $conflicts];
        }));
    }
}
