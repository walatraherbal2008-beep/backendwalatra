<?php

namespace App\Services\Catalog;

use App\Models\ExternalStockProduct;
use App\Services\Warehouse\ExternalProductDirectoryClient;
use Illuminate\Support\Facades\DB;

class SyncExternalProducts
{
    public function sync(bool $requireEnabled = true): array
    {
        // Validate the complete response before changing the last valid local directory.
        $rows = app(ExternalProductDirectoryClient::class)->products(requireEnabled: $requireEnabled);

        return app(CatalogWriteLock::class)->run(fn () => DB::transaction(function () use ($rows): array {
            $created = 0;
            foreach ($rows as $row) {
                $entry = ExternalStockProduct::updateOrCreate(['code' => $row['codename']], [
                    'name' => $row['realname'], 'is_listed' => true,
                    'data_present' => $row['data_present'], 'synced_at' => now(),
                ]);
                $created += (int) $entry->wasRecentlyCreated;
            }
            $missing = ExternalStockProduct::whereNotIn('code', array_column($rows, 'codename'))
                ->update(['is_listed' => false, 'synced_at' => now()]);

            return ['received' => count($rows), 'created' => $created, 'missing' => $missing];
        }));
    }
}
