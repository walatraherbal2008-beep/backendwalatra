<?php

namespace App\Filament\Resources\WarehouseStocks\Widgets;

use App\Filament\Resources\WarehouseStocks\WarehouseStockSnapshotResource;
use App\Models\WarehouseStockSyncRun;
use App\Services\Warehouse\WarehouseStockSyncCoordinator;
use Filament\Widgets\Widget;
use Livewire\Attributes\On;

class WarehouseStockSyncStatus extends Widget
{
    protected string $view = 'filament.resources.warehouse-stocks.widgets.warehouse-stock-sync-status';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return WarehouseStockSnapshotResource::canAccess();
    }

    #[On('stock-sync-updated')]
    public function refreshStatus(): void
    {
        abort_unless(static::canView(), 403);
    }

    protected function getViewData(): array
    {
        abort_unless(static::canView(), 403);
        $coordinator = app(WarehouseStockSyncCoordinator::class);
        $coordinator->recoverStale();
        $run = WarehouseStockSyncRun::query()->latest('id')->first();
        $status = match ($run?->status) {
            'queued' => 'Menunggu antrean',
            'running' => 'Sedang berjalan',
            'completed' => 'Selesai',
            'failed' => 'Gagal',
            'partial' => 'Selesai sebagian',
            default => 'Belum pernah dijalankan',
        };
        $percentage = $run && $run->total > 0
            ? min(100, (int) floor(($run->checked / $run->total) * 100))
            : 0;

        return [
            'run' => $run,
            'readiness' => $coordinator->readiness(),
            'status' => $status,
            'percentage' => $percentage,
            'isActive' => in_array($run?->status, ['queued', 'running'], true),
            'timestamp' => ($run?->finished_at ?? $run?->created_at)?->timezone('Asia/Jakarta')->format('d M Y H:i'),
        ];
    }
}
