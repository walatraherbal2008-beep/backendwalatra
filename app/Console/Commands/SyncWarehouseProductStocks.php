<?php

namespace App\Console\Commands;

use App\Services\Warehouse\WarehouseProductStockSnapshotSync;
use App\Services\Warehouse\WarehouseStockSyncCoordinator;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class SyncWarehouseProductStocks extends Command
{
    protected $signature = 'warehouses:sync-stock';

    protected $description = 'Periksa dan simpan snapshot stok produk per gudang';

    public function handle(WarehouseProductStockSnapshotSync $sync): int
    {
        $coordinator = app(WarehouseStockSyncCoordinator::class);
        try {
            $coordinator->assertReady();
            if (config('queue.default') !== 'sync') {
                $result = $coordinator->start();
                $this->info($result['created'] ? 'Sinkronisasi stok masuk antrean, ID '.$result['run']->id.'.' : 'Sinkronisasi stok masih berjalan.');

                return self::SUCCESS;
            }
        } catch (ValidationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $result = $sync->sync();
        $this->info("{$result['succeeded']} stok berhasil diperbarui; {$result['failed']} gagal dari {$result['checked']} pasangan gudang-produk.");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
