<?php

namespace App\Services\Warehouse;

use App\Exceptions\WarehouseUnavailableException;
use App\Models\ProductVariant;
use App\Models\WarehouseProductStockSnapshot;
use App\Services\Catalog\CatalogWriteLock;
use Illuminate\Support\Facades\DB;

class WarehouseProductStockSnapshotSync
{
    /** @return array{checked: int, succeeded: int, failed: int} */
    public function sync(?int $warehouseId = null, ?int $productId = null, ?callable $onProgress = null, int $offset = 0, ?int $limit = null, ?int $variantId = null): array
    {
        return app(CatalogWriteLock::class)->run(
            fn () => $this->performSync($warehouseId, $productId, $onProgress, $offset, $limit, $variantId),
        );
    }

    private function performSync(?int $warehouseId, ?int $productId, ?callable $onProgress, int $offset, ?int $limit, ?int $variantId): array
    {
        $pairs = ProductVariant::stockReady()->crossJoin('warehouses')
            ->where('warehouses.is_active', true)->where('warehouses.is_listed', true)
            ->when($warehouseId, fn ($query) => $query->where('warehouses.id', $warehouseId))
            ->when($productId, fn ($query) => $query->where('product_variants.product_id', $productId))
            ->when($variantId, fn ($query) => $query->where('product_variants.id', $variantId))
            ->select(['warehouses.id as warehouse_id', 'warehouses.code as warehouse_code',
                'product_variants.product_id', 'product_variants.id as product_variant_id', 'product_variants.external_product_code'])
            ->orderBy('warehouses.code')->orderBy('product_variants.id')->get();

        $succeeded = 0;
        $failed = 0;
        $checked = 0;

        if ($onProgress) {
            $onProgress($pairs->count(), $checked, $succeeded, $failed);
        }

        foreach ($pairs->slice($offset, $limit) as $pair) {
            $snapshot = WarehouseProductStockSnapshot::query()->firstOrNew([
                'warehouse_id' => $pair->warehouse_id,
                'product_variant_id' => $pair->product_variant_id,
            ]);
            $snapshot->product_id = $pair->product_id;
            if ($snapshot->external_product_code !== $pair->external_product_code) {
                $snapshot->reported_quantity = null;
                $snapshot->available_quantity = null;
                $snapshot->checked_at = null;
            }
            $snapshot->external_product_code = $pair->external_product_code;
            $snapshot->last_attempted_at = now();

            try {
                $reportedQuantity = app(WarehouseRemainingStockClient::class)
                    ->quantity($pair->warehouse_code, $pair->external_product_code);
                $snapshot->reported_quantity = $reportedQuantity;
                $snapshot->available_quantity = max(0, $reportedQuantity);
                $snapshot->status = 'succeeded';
                $snapshot->checked_at = now();
                $snapshot->last_error = null;
                $succeeded++;
            } catch (WarehouseUnavailableException $exception) {
                $snapshot->status = 'failed';
                $snapshot->last_error = $exception->getMessage();
                $failed++;
            }

            // A remapping may complete while the external HTTP request is in flight.
            // Serialize the final write with variant updates and reject results for the old code.
            $saved = DB::transaction(function () use ($snapshot, $pair): bool {
                $variant = ProductVariant::stockReady()->whereKey($pair->product_variant_id)->lockForUpdate()->first();
                if (! $variant || $variant->external_product_code !== $pair->external_product_code) {
                    return false;
                }
                $snapshot->save();

                return true;
            });
            if (! $saved && $snapshot->status === 'succeeded') {
                $succeeded--;
                $failed++;
            }
            $checked++;
            if ($onProgress) {
                $onProgress($pairs->count(), $checked, $succeeded, $failed);
            }
        }

        if ($warehouseId === null && $productId === null && $variantId === null && $offset + $checked >= $pairs->count()) {
            $this->deleteUnassignedSnapshots();
        }

        return ['checked' => $checked, 'succeeded' => $succeeded, 'failed' => $failed];
    }

    private function deleteUnassignedSnapshots(): void
    {
        WarehouseProductStockSnapshot::query()
            ->where(function ($query): void {
                $query->whereDoesntHave('variant', fn ($variants) => $variants->stockReady())
                    ->orWhereDoesntHave('warehouse', fn ($warehouses) => $warehouses->active());
            })->delete();
    }
}
