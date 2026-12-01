<?php

namespace App\Services\Catalog;

use App\Models\CatalogReplacement;
use App\Models\ExternalStockProduct;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StoreBundleListing;
use App\Models\StoreProductListing;
use App\Models\User;
use App\Services\Warehouse\ExternalProductDirectoryClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class ReplaceTestCatalog
{
    // Explicit ordering handles RESTRICT references and the orders/payment cycle.
    private const TABLES = [
        'cart_items', 'carts', 'payment_communication_logs', 'payment_notifications',
        'payment_requests', 'order_status_histories', 'order_items', 'order_payments', 'orders',
        'product_bundle_items', 'store_bundle_listings', 'product_bundles',
        'store_product_listing_warehouses', 'store_product_listings',
        'warehouse_product_stock_snapshots', 'warehouse_product_variants', 'warehouse_stock_sync_runs',
        'category_product', 'product_variants', 'products',
    ];

    public function preview(User $user): CatalogReplacement
    {
        $this->authorize($user);
        $rows = app(ExternalProductDirectoryClient::class)->products();

        return app(CatalogWriteLock::class)->run(fn () => CatalogReplacement::create([
            'id' => (string) Str::uuid(), 'requested_by' => $user->id,
            'products' => $rows, 'source_fingerprint' => $this->fingerprint(),
        ]));
    }

    public function suggestions(CatalogReplacement $preview): array
    {
        $sources = Product::query()->get();
        $normalize = fn (string $value): string => Str::lower(preg_replace('/[^\pL\pN]+/u', '', $value));
        $used = [];
        $mapping = [];
        foreach ($preview->products as $row) {
            $matches = $sources->filter(fn (Product $product): bool => $product->product_code === $row['codename']
                || $product->external_product_code === $row['codename']);
            if ($matches->isEmpty()) {
                $matches = $sources->filter(fn (Product $product): bool => $normalize($product->name) === $normalize($row['realname']));
            }
            $id = $matches->count() === 1 ? $matches->first()->id : null;
            $mapping[$row['codename']] = $id !== null && ! isset($used[$id]) ? $id : null;
            if ($mapping[$row['codename']] !== null) {
                $used[$id] = true;
            }
        }

        return $mapping;
    }

    public function counts(): array
    {
        return collect(self::TABLES)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    }

    public function replace(User $user, string $previewId, array $mapping): array
    {
        $this->authorize($user);

        return app(CatalogWriteLock::class)->exclusive(function () use ($user, $previewId, $mapping): array {
            $preview = CatalogReplacement::where('requested_by', $user->id)->findOrFail($previewId);
            if ($preview->status !== 'preview' || $preview->created_at->lt(now()->subHour())
                || ! hash_equals($preview->source_fingerprint, $this->fingerprint())) {
                $this->invalid('Preview kedaluwarsa atau data telah berubah. Ambil preview baru.');
            }
            $codes = array_column($preview->products, 'codename');
            if (array_diff(array_keys($mapping), $codes) !== [] || array_diff($codes, array_keys($mapping)) !== []) {
                $this->invalid('Pemetaan harus mencakup seluruh kode pada preview.');
            }
            $ids = [];
            foreach ($mapping as $id) {
                if ($id === null || $id === '') {
                    continue;
                }
                if ((! is_int($id) && ! (is_string($id) && ctype_digit($id))) || isset($ids[(int) $id])
                    || ! Product::whereKey($id)->exists()) {
                    $this->invalid('Pasangan produk tidak valid atau digunakan lebih dari sekali.');
                }
                $ids[(int) $id] = true;
            }
            $sources = Product::with(['categories', 'variants', 'listings.store'])->whereIn('id', array_keys($ids))->get()->keyBy('id');
            $backupPath = $this->backup($preview);
            app(CatalogWriteLock::class)->assertExclusive();
            $preview->update(['backup_path' => $backupPath]);
            $mediaOwners = [
                (new Product)->getMorphClass() => DB::table('products')->pluck('id')->all(),
                (new ProductVariant)->getMorphClass() => DB::table('product_variants')->pluck('id')->all(),
                (new StoreProductListing)->getMorphClass() => DB::table('store_product_listings')->pluck('id')->all(),
                (new StoreBundleListing)->getMorphClass() => DB::table('store_bundle_listings')->pluck('id')->all(),
                (new OrderItem)->getMorphClass() => DB::table('order_items')->pluck('id')->all(),
            ];
            $oldMedia = Media::query()->where(function ($query) use ($mediaOwners): void {
                foreach ($mediaOwners as $type => $ownerIds) {
                    $query->orWhere(fn ($owners) => $owners->where('model_type', $type)->whereIn('model_id', $ownerIds));
                }
            })->pluck('id')->all();
            $transferred = [];
            $result = DB::transaction(function () use ($preview, $mapping, $sources, &$transferred): array {
                DB::table('orders')->update(['active_payment_id' => null]);
                foreach (self::TABLES as $table) {
                    DB::table($table)->delete();
                }
                $active = 0;
                foreach ($preview->products as $row) {
                    app(CatalogWriteLock::class)->assertExclusive();
                    $source = $sources->get($mapping[$row['codename']] ?: null);
                    ExternalStockProduct::updateOrCreate(['code' => $row['codename']], [
                        'name' => $row['realname'], 'is_listed' => true, 'data_present' => $row['data_present'], 'synced_at' => now(),
                    ]);
                    $product = Product::create([
                        'name' => $row['realname'], 'status' => 'draft', 'bpom_number' => $source?->bpom_number,
                        'external_product_code' => $row['codename'], 'external_is_listed' => true,
                        'external_data_present' => $row['data_present'], 'external_synced_at' => now(),
                    ]);
                    if (! $source) {
                        continue;
                    }
                    $product->categories()->sync($source->categories->modelKeys());
                    $this->transferMedia($source, $product, $transferred);
                    foreach ($source->variants as $oldVariant) {
                        $variant = ProductVariant::create([
                            ...$oldVariant->only(['name', 'price', 'weight_grams', 'attributes', 'status']),
                            'product_id' => $product->id,
                            'external_product_code' => $source->variants->count() === 1 ? $row['codename'] : null,
                        ]);
                        $this->transferMedia($oldVariant, $variant, $transferred);
                    }
                    if ($source->status === 'active' && $product->variants()->where('status', 'active')->exists()
                        && $product->categories()->where('categories.status', 'active')->exists()) {
                        $product->update(['status' => 'active']);
                        $active++;
                    }
                    foreach ($source->listings as $oldListing) {
                        $listing = StoreProductListing::create([
                            ...$oldListing->only(['store_id', 'description', 'sort_order', 'published_at']),
                            'product_id' => $product->id,
                            'external_product_code' => $source->variants->count() === 1 ? $row['codename'] : null,
                            'status' => $product->status === 'active' && $oldListing->store?->status === 'active'
                                && $oldListing->status === 'active' ? 'active' : 'inactive',
                        ]);
                        $this->transferMedia($oldListing, $listing, $transferred);
                    }
                }
                $result = ['created' => count($preview->products), 'active' => $active, 'draft' => count($preview->products) - $active];
                app(CatalogWriteLock::class)->assertExclusive();
                $preview->update(['status' => 'completed', 'result' => $result]);

                return $result;
            });
            // Source media survives any rollback. Only unreferenced files are removed after commit.
            foreach (Media::whereIn('id', array_diff($oldMedia, $transferred))->get() as $media) {
                try {
                    $media->delete();
                } catch (\Throwable $exception) {
                    report($exception); // backup and orphan remain available for a retry of cleanup
                }
            }

            return [...$result, 'backup_path' => $backupPath];
        });
    }

    private function transferMedia(object $source, object $target, array &$transferred): void
    {
        $ids = Media::where('model_type', $source->getMorphClass())->where('model_id', $source->id)->pluck('id')->all();
        Media::whereIn('id', $ids)->update(['model_id' => $target->id, 'model_type' => $target->getMorphClass()]);
        array_push($transferred, ...$ids);
    }

    private function fingerprint(): string
    {
        $tables = [];
        foreach ([...self::TABLES, 'media'] as $table) {
            $rows = DB::table($table)->get()->map(fn ($row): string => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows, SORT_STRING);
            $tables[$table] = $rows;
        }

        return hash('sha256', json_encode($tables, JSON_THROW_ON_ERROR));
    }

    private function backup(CatalogReplacement $preview): string
    {
        $path = 'catalog-backups/'.$preview->id.'/'.Str::uuid();
        $disk = Storage::disk('local');
        $tables = [];
        foreach ([...self::TABLES, 'media'] as $table) {
            $tables[$table] = DB::table($table)->get()->toArray();
        }
        if (! $disk->put($path.'/database.json', json_encode($tables, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT))) {
            throw new \RuntimeException('Backup database gagal.');
        }
        foreach (Media::all() as $media) {
            foreach (array_unique([$media->disk, $media->conversions_disk ?: $media->disk]) as $sourceDisk) {
                $source = Storage::disk($sourceDisk);
                $directory = dirname($media->getPathRelativeToRoot());
                foreach ($source->allFiles($directory) as $file) {
                    $stream = $source->readStream($file);
                    if (! is_resource($stream)) {
                        throw new \RuntimeException('Media sumber tidak dapat dibaca.');
                    }
                    try {
                        if (! $disk->put($path.'/media/'.$sourceDisk.'/'.$file, $stream)) {
                            throw new \RuntimeException('Backup media gagal.');
                        }
                    } finally {
                        fclose($stream);
                    }
                }
                if ($sourceDisk === $media->disk && ! $source->exists($media->getPathRelativeToRoot())) {
                    throw new \RuntimeException('File media sumber tidak ditemukan. Reset dibatalkan.');
                }
            }
        }

        return $path;
    }

    private function authorize(User $user): void
    {
        abort_unless($user->status === 'active' && $user->hasRole('super_admin'), 403);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['mapping' => $message]);
    }
}
