<?php

namespace App\Services\Warehouse;

use App\Exceptions\WarehouseUnavailableException;
use App\Models\WarehouseProductStockSnapshot;
use App\Services\Catalog\CatalogWriteLock;
use Illuminate\Support\Facades\DB;

class WarehouseProductStockSnapshotSync
{
    /** @return array{checked: int, succeeded: int, failed: int} */
    public function sync(?int $warehouseId = null, ?int $productId = null, ?callable $onProgress = null, int $offset = 0, ?int $limit = null): array
    {
        return app(CatalogWriteLock::class)->run(
            fn () => $this->performSync($warehouseId, $productId, $onProgress, $offset, $limit),
        );
    }

    private function performSync(?int $warehouseId, ?int $productId, ?callable $onProgress, int $offset, ?int $limit): array
    {
        $pairs = DB::table('products')
            ->crossJoin('warehouses')
            ->where('products.status', 'active')
            ->whereNull('products.deleted_at')
            ->whereNotNull('products.external_product_code')
            ->where('products.external_is_listed', true)
            ->where('warehouses.is_active', true)
            ->where('warehouses.is_listed', true)
            ->when($warehouseId, fn ($query) => $query->where('warehouses.id', $warehouseId))
            ->when($productId, fn ($query) => $query->where('products.id', $productId))
            ->select(['warehouses.id as warehouse_id', 'warehouses.code as warehouse_code', 'products.id as product_id', 'products.external_product_code'])
            ->orderBy('warehouses.code')->orderBy('products.external_product_code')->get();

        $succeeded = 0;
        $failed = 0;
        $checked = 0;

        if ($onProgress) {
            $onProgress($pairs->count(), $checked, $succeeded, $failed);
        }

        foreach ($pairs->slice($offset, $limit) as $pair) {
            $snapshot = WarehouseProductStockSnapshot::query()->firstOrNew([
                'warehouse_id' => $pair->warehouse_id,
                'product_id' => $pair->product_id,
            ]);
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

            $snapshot->save();
            $checked++;
            if ($onProgress) {
                $onProgress($pairs->count(), $checked, $succeeded, $failed);
            }
        }

        if ($warehouseId === null && $productId === null && $offset + $checked >= $pairs->count()) {
            $this->deleteUnassignedSnapshots();
        }

        return ['checked' => $checked, 'succeeded' => $succeeded, 'failed' => $failed];
    }

    private function deleteUnassignedSnapshots(): void
    {
        WarehouseProductStockSnapshot::query()
            ->where(function ($query): void {
                $query->whereDoesntHave('product', fn ($products) => $products->where('status', 'active')
                    ->whereNotNull('external_product_code')->where('external_is_listed', true))
                    ->orWhereDoesntHave('warehouse', fn ($warehouses) => $warehouses->active());
            })->delete();
    }
}
