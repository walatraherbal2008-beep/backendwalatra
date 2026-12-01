<?php

namespace Tests\Feature\Catalog;

use App\Exceptions\WarehouseUnavailableException;
use App\Filament\Pages\ReplaceCatalog;
use App\Jobs\SyncWarehouseStockSnapshots;
use App\Models\Category;
use App\Models\ExternalStockProduct;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StoreProductListing;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStockSyncRun;
use App\Services\Catalog\CatalogWriteLock;
use App\Services\Catalog\ReplaceTestCatalog;
use App\Services\Catalog\SyncExternalProducts;
use App\Services\Warehouse\WarehouseProductStockSnapshotSync;
use App\Support\CheckoutStock;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ExternalProductCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.product_directory.enabled' => true, 'services.warehouse_remaining_stock.enabled' => true]);
        Http::preventStrayRequests();
        Storage::fake('local');
        Storage::fake('public');
        Filament::setCurrentPanel(Filament::getPanel('superadmin'));
    }

    private function admin(): User
    {
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create(['status' => 'active']);
        $user->assignRole('super_admin');
        $this->actingAs($user);

        return $user;
    }

    private function directory(array $rows = []): void
    {
        Http::fake(['*produk.list' => Http::response(['error' => '', 'data' => $rows ?: [
            ['codename' => 'QNC', 'realname' => 'JELLY GAMAT QNC', 'data_present' => true],
            ['codename' => 'PFT', 'realname' => 'PROPOLIS PROFIT', 'data_present' => false],
        ]])]);
    }

    public function test_sync_is_idempotent_preserves_local_data_and_marks_missing_without_deleting(): void
    {
        $old = ExternalStockProduct::create(['code' => 'SPJ', 'name' => 'SPJ', 'is_listed' => true]);
        $product = Product::factory()->create(['name' => 'Nama lokal khusus']);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'price' => 12345]);
        $sku = $variant->sku;
        $this->directory();
        $sync = app(SyncExternalProducts::class);
        $this->assertSame(2, $sync->sync()['created']);
        $this->assertSame(0, $sync->sync()['created']);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('product_variants', 1);
        $this->assertSame('Nama lokal khusus', $product->fresh()->name);
        $this->assertSame($sku, $variant->fresh()->sku);
        $this->assertSame('12345.00', $variant->fresh()->price);
        $this->assertFalse($old->fresh()->is_listed);
        $this->assertFalse(ExternalStockProduct::where('code', 'PFT')->sole()->data_present);
        Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '?procs=produk.list'));
    }

    public static function invalidDirectory(): array
    {
        $row = ['codename' => 'QNC', 'realname' => 'QNC', 'data_present' => true];

        return [
            'empty' => [['error' => '', 'data' => []]],
            'duplicate' => [['error' => '', 'data' => [$row, $row]]],
            'invalid field' => [['error' => '', 'data' => [['codename' => [], 'realname' => 'QNC', 'data_present' => true]]]],
            'error' => [['error' => 'failed', 'data' => [$row]]],
            'missing error' => [['data' => [$row]]],
            'HTML' => ['<html>Failed</html>'],
        ];
    }

    #[DataProvider('invalidDirectory')]
    public function test_bad_directory_never_mutates_local_catalog(mixed $payload): void
    {
        $product = Product::factory()->create(['external_product_code' => 'QNC']);
        Http::fake(['*' => Http::response($payload)]);
        try {
            app(SyncExternalProducts::class)->sync();
            $this->fail('Invalid directory must fail.');
        } catch (WarehouseUnavailableException) {
            $this->assertSame(1, Product::count());
            $this->assertTrue($product->fresh()->external_is_listed);
            $this->assertDatabaseHas('external_api_activity_logs', ['service' => 'product_directory', 'status' => 'failed']);
        }
    }

    public function test_connection_failure_preserves_catalog(): void
    {
        $product = Product::factory()->create();
        Http::fake(['*' => Http::failedConnection()]);
        $this->expectException(WarehouseUnavailableException::class);
        try {
            app(SyncExternalProducts::class)->sync();
        } finally {
            $this->assertNotNull($product->fresh());
        }
    }

    public function test_replacement_copies_data_and_media_then_permanently_resets_test_transactions(): void
    {
        $admin = $this->admin();
        $this->directory();
        $source = Product::factory()->create(['product_code' => 'QNC']);
        $category = Category::factory()->create(['status' => 'active']);
        $source->categories()->attach($category);
        $variant = ProductVariant::factory()->create(['product_id' => $source->id, 'price' => 199000, 'weight_grams' => 200]);
        $listing = StoreProductListing::factory()->create(['product_id' => $source->id, 'description' => 'Deskripsi toko']);
        $media = $source->addMedia(UploadedFile::fake()->image('qnc.jpg'))->toMediaCollection('images', 'public');
        $path = $media->getPathRelativeToRoot();
        $order = Order::create(['user_id' => $admin->id, 'order_number' => 'TEST-RESET', 'idempotency_key' => 'reset',
            'status' => 'pending_payment', 'currency' => 'IDR', 'subtotal' => 199000, 'shipping_fee' => 0, 'total' => 199000,
            'shipping_address' => ['name' => 'Uji'], 'payment_provider' => 'manual']);
        $order->items()->create(['store_product_listing_id' => $listing->id, 'product_variant_id' => $variant->id,
            'sku' => $variant->sku, 'product_name' => 'Lama', 'variant_name' => 'Varian', 'store_name' => 'Toko',
            'quantity' => 1, 'unit_price' => 199000, 'subtotal' => 199000]);
        DB::table('carts')->insert(['user_id' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $service = app(ReplaceTestCatalog::class);
        $preview = $service->preview($admin);
        $this->assertSame($source->id, $service->suggestions($preview)['QNC']);
        $result = $service->replace($admin, $preview->id, ['QNC' => $source->id, 'PFT' => null]);
        $new = Product::where('external_product_code', 'QNC')->sole();
        $this->assertNotSame($source->id, $new->id);
        $this->assertSame('JELLY GAMAT QNC', $new->name);
        $this->assertSame('active', $new->status);
        $this->assertSame('199000.00', $new->variants()->sole()->price);
        $this->assertSame(200, $new->variants()->sole()->weight_grams);
        $this->assertSame($category->id, $new->categories()->sole()->id);
        $this->assertSame('Deskripsi toko', $new->listings()->sole()->description);
        $this->assertSame($media->id, $new->getFirstMedia('images')->id);
        Storage::disk('public')->assertExists($path);
        Storage::disk('local')->assertExists($result['backup_path'].'/database.json');
        Storage::disk('local')->assertExists($result['backup_path'].'/media/public/'.$path);
        $this->assertDatabaseMissing('products', ['id' => $source->id]);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('carts', 0);
        $this->assertNotNull($admin->fresh());
        $this->assertSame(1, DB::table('stores')->count());
        $this->assertSame('draft', Product::where('external_product_code', 'PFT')->sole()->status);
        $this->assertSame('completed', $preview->fresh()->status);
        $this->expectException(ValidationException::class);
        $service->replace($admin, $preview->id, ['QNC' => $new->id, 'PFT' => null]);
    }

    public function test_stale_preview_and_duplicate_mapping_cannot_delete_anything(): void
    {
        $user = $this->admin();
        $this->directory();
        $source = Product::factory()->create();
        $service = app(ReplaceTestCatalog::class);
        $preview = $service->preview($user);
        try {
            $service->replace($user, $preview->id, ['QNC' => $source->id, 'PFT' => $source->id]);
            $this->fail('Duplicate mapping must fail.');
        } catch (ValidationException) {
            $this->assertNotNull($source->fresh());
        }
        $source->update(['name' => 'Berubah']);
        $this->expectException(ValidationException::class);
        try {
            $service->replace($user, $preview->id, ['QNC' => $source->id, 'PFT' => null]);
        } finally {
            $this->assertSame('Berubah', $source->fresh()->name);
            $this->assertEmpty(Storage::disk('local')->allFiles('catalog-backups'));
        }
    }

    public function test_database_failure_rolls_back_catalog_and_media_ownership(): void
    {
        $user = $this->admin();
        $this->directory();
        $source = Product::factory()->create();
        $media = $source->addMedia(UploadedFile::fake()->image('rollback.jpg'))->toMediaCollection('images', 'public');
        $service = app(ReplaceTestCatalog::class);
        $preview = $service->preview($user);
        Product::creating(function ($product): void {
            if ($product->external_product_code === 'PFT') {
                throw new \RuntimeException('Injected failure');
            }
        });
        try {
            $service->replace($user, $preview->id, ['QNC' => $source->id, 'PFT' => null]);
            $this->fail('Failure should escape.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Injected failure', $exception->getMessage());
            $this->assertNotNull($source->fresh());
            $this->assertSame($source->id, $media->fresh()->model_id);
            Storage::disk('public')->assertExists($media->getPathRelativeToRoot());
            $this->assertSame('preview', $preview->fresh()->status);
        } finally {
            Product::clearBootedModels();
        }
    }

    public function test_stock_snapshots_cover_all_active_warehouses_without_assignments(): void
    {
        $product = Product::factory()->create();
        ExternalStockProduct::create(['code' => 'QNC', 'name' => 'QNC', 'is_listed' => true]);
        ProductVariant::factory()->create(['product_id' => $product->id, 'external_product_code' => 'QNC']);
        ProductVariant::factory()->create(); // not mapped, never sent
        foreach (['A', 'B'] as $code) {
            Warehouse::create(['code' => $code, 'realname' => $code, 'codename' => $code, 'initial' => $code, 'area_group' => 'pulaujawa', 'synced_at' => now()]);
        }
        Http::fake(['*' => Http::response(['error' => '', 'data' => ['jumlah' => -5]])]);
        $result = app(WarehouseProductStockSnapshotSync::class)->sync();
        $this->assertSame(['checked' => 2, 'succeeded' => 2, 'failed' => 0], $result);
        $this->assertDatabaseCount('warehouse_product_stock_snapshots', 2);
        $this->assertDatabaseHas('warehouse_product_stock_snapshots', ['product_id' => $product->id, 'reported_quantity' => -5, 'available_quantity' => 0]);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => collect($request->data())->pluck('contents', 'name')['produk'] === 'QNC');
    }

    public function test_snapshot_queue_processes_bounded_chunks_and_resumes_progress(): void
    {
        Queue::fake();
        for ($number = 0; $number < 12; $number++) {
            ExternalStockProduct::create(['code' => 'P'.$number, 'name' => 'Provider '.$number, 'is_listed' => true]);
            ProductVariant::factory()->create(['external_product_code' => 'P'.$number]);
        }
        Warehouse::create(['code' => 'A', 'realname' => 'A', 'codename' => 'A', 'initial' => 'A', 'area_group' => 'pulaujawa', 'synced_at' => now()]);
        Http::fake(['*' => Http::response(['error' => '', 'data' => ['jumlah' => 10]])]);
        $run = WarehouseStockSyncRun::create(['status' => 'queued']);
        (new SyncWarehouseStockSnapshots($run->id))->handle(app(WarehouseProductStockSnapshotSync::class));
        $this->assertSame('queued', $run->fresh()->status);
        $this->assertSame(10, $run->fresh()->checked);
        Queue::assertPushed(SyncWarehouseStockSnapshots::class,
            fn ($job) => $job->runId === $run->id && $job->offset === 10);
        (new SyncWarehouseStockSnapshots($run->id, 10))->handle(app(WarehouseProductStockSnapshotSync::class));
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame(12, $run->fresh()->checked);
        $this->assertSame(12, $run->fresh()->succeeded);
        $this->assertDatabaseCount('warehouse_product_stock_snapshots', 12);
        Http::assertSentCount(12);
    }

    public function test_normal_writes_can_overlap_but_replacement_requires_all_other_writes_to_finish(): void
    {
        $first = new CatalogWriteLock;
        $second = new CatalogWriteLock;
        $first->run(function () use ($second): void {
            $this->assertSame('concurrent', $second->run(fn () => 'concurrent'));
            try {
                $second->exclusive(fn () => $this->fail('Must not replace during another write.'));
                $this->fail('Exclusive operation must be blocked.');
            } catch (HttpException $exception) {
                $this->assertSame(503, $exception->getStatusCode());
            }
        });
        $first->exclusive(function () use ($second): void {
            try {
                $second->run(fn () => $this->fail('Must not write during replacement.'));
                $this->fail('Normal operation must be blocked.');
            } catch (HttpException $exception) {
                $this->assertSame(503, $exception->getStatusCode());
            }
        });
        $this->assertSame('released', $second->run(fn () => 'released'));
    }

    public function test_missing_source_media_aborts_before_reset(): void
    {
        $user = $this->admin();
        $this->directory();
        $source = Product::factory()->create();
        $media = $source->addMedia(UploadedFile::fake()->image('missing.jpg'))->toMediaCollection('images', 'public');
        Storage::disk('public')->delete($media->getPathRelativeToRoot());
        $service = app(ReplaceTestCatalog::class);
        $preview = $service->preview($user);
        $this->expectException(\RuntimeException::class);
        try {
            $service->replace($user, $preview->id, ['QNC' => $source->id, 'PFT' => null]);
        } finally {
            $this->assertNotNull($source->fresh());
            $this->assertSame('preview', $preview->fresh()->status);
        }
    }

    public function test_enabled_external_catalog_cannot_bypass_stock_with_old_unlimited_configuration(): void
    {
        config(['checkout.stock_mode' => 'unlimited', 'checkout.warehouse_selection' => 'legacy']);
        $this->assertTrue(CheckoutStock::checkOnly());
        $this->assertTrue(CheckoutStock::nearest());
        $this->assertFalse(CheckoutStock::unlimited());
    }

    public function test_superadmin_page_previews_and_requires_explicit_reset_text(): void
    {
        $this->admin();
        $this->directory();
        $product = Product::factory()->create(['product_code' => 'QNC']);
        Livewire::test(ReplaceCatalog::class)->call('loadPreview')->assertSee('JELLY GAMAT QNC')
            ->assertSet('mapping.QNC', $product->id)->call('replaceCatalog')->assertHasErrors(['confirmation'])
            ->set('confirmation', 'RESET DATA PENGUJIAN')->call('replaceCatalog')->assertHasNoErrors()->assertSet('previewId', null);
        $this->assertDatabaseCount('products', 2);
    }

    public function test_non_superadmin_cannot_preview_or_reset_catalog(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->get(ReplaceCatalog::getUrl())->assertForbidden();
        Http::assertNothingSent();
        $this->expectException(HttpException::class);
        app(ReplaceTestCatalog::class)->preview($user);
    }

    public function test_shared_lock_blocks_writes_and_releases_after_failure(): void
    {
        $lock = Cache::lock('walatra-catalog-write', 900);
        $lock->get();
        $this->postJson('/api/v1/checkout/preview', [])->assertStatus(503);
        $lock->release();
        try {
            app(CatalogWriteLock::class)->run(fn () => throw new \RuntimeException('failed'));
        } catch (\RuntimeException) {
            $this->assertTrue(Cache::lock('walatra-catalog-write', 1)->get());
        }
    }
}
