<?php

namespace App\Filament\Pages;

use App\Exceptions\WarehouseUnavailableException;
use App\Filament\Resources\Products\ProductResource;
use App\Models\CatalogReplacement;
use App\Models\Product;
use App\Services\Catalog\ReplaceTestCatalog;
use App\Services\Catalog\SyncExternalProducts;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;

class ReplaceCatalog extends Page
{
    protected static ?string $title = 'Sinkronisasi Katalog Walatra';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.replace-catalog';

    #[Locked]
    public ?string $previewId = null;

    public array $mapping = [];

    public string $confirmation = '';

    public static function canAccess(): bool
    {
        return ProductResource::canAccess();
    }

    public function loadPreview(): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $service = app(ReplaceTestCatalog::class);
            $preview = $service->preview(auth()->user());
            $this->previewId = $preview->id;
            $this->mapping = $service->suggestions($preview);
            $this->confirmation = '';
            $this->resetErrorBag();
        } catch (WarehouseUnavailableException $exception) {
            Notification::make()->danger()->title('Daftar produk gagal dimuat')->body($exception->getMessage())->send();
        }
    }

    public function syncProducts(): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            $result = app(SyncExternalProducts::class)->sync();
            Notification::make()->success()->title('Sinkronisasi selesai')
                ->body($result['created'].' referensi kode stok baru; produk dan varian lokal tetap dikelola sendiri.')->send();
        } catch (WarehouseUnavailableException $exception) {
            Notification::make()->danger()->title('Sinkronisasi gagal')->body($exception->getMessage())->send();
        }
    }

    public function replaceCatalog(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate(['confirmation' => ['required', 'in:RESET DATA PENGUJIAN'], 'previewId' => ['required']]);
        $result = app(ReplaceTestCatalog::class)->replace(auth()->user(), $this->previewId, $this->mapping);
        $this->previewId = null;
        $this->mapping = [];
        $this->confirmation = '';
        Notification::make()->success()->title('Katalog berhasil diganti')
            ->body($result['created'].' produk dibuat; '.$result['draft'].' draft. Backup: '.$result['backup_path'])->persistent()->send();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        return [
            'preview' => $this->previewId ? CatalogReplacement::where('requested_by', auth()->id())->findOrFail($this->previewId) : null,
            'sources' => Product::orderBy('name')->get(['id', 'name', 'product_code']),
            'counts' => app(ReplaceTestCatalog::class)->counts(),
        ];
    }
}
