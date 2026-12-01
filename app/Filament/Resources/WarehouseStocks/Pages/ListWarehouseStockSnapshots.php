<?php

namespace App\Filament\Resources\WarehouseStocks\Pages;

use App\Exceptions\WarehouseUnavailableException;
use App\Filament\Resources\WarehouseStocks\WarehouseStockSnapshotResource;
use App\Filament\Resources\WarehouseStocks\Widgets\WarehouseStockSyncStatus;
use App\Services\Warehouse\MapExistingStockProducts;
use App\Services\Warehouse\WarehouseStockSyncCoordinator;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Throwable;

class ListWarehouseStockSnapshots extends ListRecords
{
    protected static string $resource = WarehouseStockSnapshotResource::class;

    protected function authorizeAccess(): void
    {
        abort_unless(WarehouseStockSnapshotResource::canAccess(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('mapStockCodes')->label('Hubungkan kode varian')->icon(Heroicon::OutlinedLink)
                ->requiresConfirmation()->modalDescription('Hubungkan kode lama yang identik hanya untuk produk dengan satu varian. Produk dengan beberapa varian perlu dipetakan manual. Produk, harga, foto, dan transaksi tidak dihapus atau diubah.')
                ->authorize(fn (): bool => WarehouseStockSnapshotResource::canAccess())
                ->action(function (): void {
                    abort_unless(WarehouseStockSnapshotResource::canAccess(), 403);
                    try {
                        $result = app(MapExistingStockProducts::class)->map();
                        Notification::make()->title('Pemetaan kode varian selesai')
                            ->body("{$result['mapped']} varian dihubungkan; {$result['unmapped']} varian aktif masih perlu dipetakan manual.")
                            ->success()->send();
                        $this->dispatch('stock-sync-updated');
                    } catch (WarehouseUnavailableException $exception) {
                        Notification::make()->title('Pemetaan kode varian gagal')->body($exception->getMessage())->danger()->send();
                    }
                }),
            Action::make('syncStock')->label('Sinkronisasi stok')->icon(Heroicon::OutlinedArrowPath)->color('primary')
                ->requiresConfirmation()->modalDescription('Pemeriksaan berjalan melalui worker antrean. Status dan tabel diperbarui setiap 2 detik.')
                ->authorize(fn (): bool => WarehouseStockSnapshotResource::canAccess())
                ->action(function (): void {
                    abort_unless(WarehouseStockSnapshotResource::canAccess(), 403);
                    try {
                        $result = app(WarehouseStockSyncCoordinator::class)->start(auth()->id());
                        Notification::make()->title($result['created'] ? 'Sinkronisasi masuk antrean' : 'Sinkronisasi sedang berjalan')
                            ->body('Pastikan worker Redis/database untuk proyek Walatra berjalan. Progres akan diperbarui otomatis.')
                            ->info()->send();
                        $this->dispatch('stock-sync-updated');
                    } catch (ValidationException $exception) {
                        Notification::make()->title('Sinkronisasi belum dapat dijalankan')->body($exception->getMessage())->warning()->send();
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()->title('Sinkronisasi gagal dimasukkan ke antrean')->body('Periksa koneksi queue dan worker proyek ini.')->danger()->send();
                    }
                }),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [WarehouseStockSyncStatus::class];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }
}
