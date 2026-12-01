<?php

namespace App\Services\Warehouse;

use App\Jobs\SyncWarehouseStockSnapshots;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Models\WarehouseStockSyncRun;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

class WarehouseStockSyncCoordinator
{
    public function readiness(): array
    {
        return [
            'products' => ProductVariant::stockReady()->count(),
            'unmapped' => ProductVariant::where('status', 'active')->whereHas('product', fn ($query) => $query->where('status', 'active'))->where(fn ($query) => $query->whereNull('external_product_code')->orWhereDoesntHave('externalStockProduct', fn ($entry) => $entry->where('is_listed', true)))->count(),
            'warehouses' => Warehouse::active()->count(),
            'api_enabled' => (bool) config('services.warehouse_remaining_stock.enabled'),
        ];
    }

    public function assertReady(): array
    {
        $state = $this->readiness();
        $message = match (true) {
            ! $state['api_enabled'] => 'Aktifkan WAREHOUSE_REMAINING_STOCK_ENABLED terlebih dahulu.',
            $state['warehouses'] === 0 => 'Belum ada gudang aktif dan terdaftar. Sinkronkan master gudang dahulu.',
            $state['products'] === 0 => 'Belum ada varian aktif dengan kode API gudang. Petakan kode pada varian atau gunakan products:map-stock-codes.',
            default => null,
        };
        if ($message !== null) {
            throw ValidationException::withMessages(['stock_sync' => $message]);
        }

        return $state;
    }

    public function recoverStale(): int
    {
        return WarehouseStockSyncRun::where(function ($query): void {
            $query->where(fn ($q) => $q->where('status', 'queued')->where('updated_at', '<=', now()->subMinutes(5)))
                ->orWhere(fn ($q) => $q->where('status', 'running')->where('updated_at', '<=', now()->subMinutes(2)));
        })->update(['status' => 'failed', 'error' => 'Proses tidak menunjukkan progres dalam batas waktu. Pastikan worker proyek ini berjalan, lalu coba sinkronisasi lagi.', 'finished_at' => now()]);
    }

    /** @return array{run: WarehouseStockSyncRun, created: bool} */
    public function start(?int $userId = null): array
    {
        return Cache::lock('warehouse-stock-start', 10)->block(2, function () use ($userId): array {
            $this->recoverStale();
            $state = $this->assertReady();
            if (! in_array(config('queue.default'), ['redis', 'database', 'sqs', 'beanstalkd'], true)) {
                throw ValidationException::withMessages(['stock_sync' => 'Gunakan queue asinkron redis atau database dan jalankan worker antrean.']);
            }
            $active = WarehouseStockSyncRun::whereIn('status', ['queued', 'running'])->latest('id')->first();
            if ($active) {
                return ['run' => $active, 'created' => false];
            }
            $run = WarehouseStockSyncRun::create(['requested_by' => $userId, 'status' => 'queued', 'total' => $state['products'] * $state['warehouses']]);
            try {
                Bus::dispatch(new SyncWarehouseStockSnapshots($run->id));
            } catch (Throwable $exception) {
                $run->update(['status' => 'failed', 'error' => 'Job gagal dimasukkan ke antrean. Periksa koneksi queue.', 'finished_at' => now()]);
                throw $exception;
            }

            return ['run' => $run, 'created' => true];
        });
    }
}
