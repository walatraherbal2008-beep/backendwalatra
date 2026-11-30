<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Services\Warehouse\ExternalProductDirectoryClient;
use Illuminate\Support\Facades\DB;

class SyncExternalProducts
{
    public function sync(): array
    {
        $rows = app(ExternalProductDirectoryClient::class)->products();

        return app(CatalogWriteLock::class)->run(fn () => DB::transaction(function () use ($rows): array {
            $created = 0;
            foreach ($rows as $row) {
                $product = Product::withTrashed()->where('external_product_code', $row['codename'])->first();
                if (! $product) {
                    $product = new Product(['name' => $row['realname'], 'status' => 'draft', 'external_product_code' => $row['codename']]);
                    $created++;
                }
                $product->fill(['external_is_listed' => true, 'external_data_present' => $row['data_present'], 'external_synced_at' => now()])->save();
            }
            $missing = Product::withTrashed()->whereNotNull('external_product_code')
                ->whereNotIn('external_product_code', array_column($rows, 'codename'))
                ->update(['external_is_listed' => false, 'external_synced_at' => now()]);

            return ['received' => count($rows), 'created' => $created, 'missing' => $missing];
        }));
    }
}
