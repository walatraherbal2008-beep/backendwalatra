<?php

namespace Tests\Feature\Warehouse;

use App\Exceptions\WarehouseUnavailableException;
use App\Filament\Resources\WarehouseStocks\Pages\ListWarehouseStockSnapshots;
use App\Filament\Resources\WarehouseStocks\Widgets\WarehouseStockSyncStatus;
use App\Jobs\SyncWarehouseStockSnapshots;
use App\Models\ExternalStockProduct;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStockSyncRun;
use App\Services\Warehouse\MapExistingStockProducts;
use App\Services\Warehouse\WarehouseProductStockSnapshotSync;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StockSyncRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.warehouse_remaining_stock.enabled' => true, 'services.product_directory.enabled' => false, 'queue.default' => 'database']);
        Http::preventStrayRequests();
        Filament::setCurrentPanel(Filament::getPanel('superadmin'));
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create(['status' => 'active']);
        $user->assignRole('super_admin');
        $this->actingAs($user);
    }

    private function ready(): void
    {
        ExternalStockProduct::create(['code' => 'QNC', 'name' => 'QNC', 'is_listed' => true]);
        ProductVariant::factory()->create(['external_product_code' => 'QNC']);
        Warehouse::create(['code' => 'A', 'realname' => 'A', 'codename' => 'A', 'initial' => 'A', 'area_group' => 'pulaujawa', 'synced_at' => now()]);
    }

    public function test_exact_mapping_is_idempotent_and_does_not_enable_strict_checkout_or_duplicate_products(): void
    {
        $product = Product::factory()->create(['product_code' => 'QNC', 'name' => 'Nama toko dipertahankan']);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'price' => 199000]);
        Http::fake(['*' => Http::response(['error' => '', 'data' => [['codename' => 'QNC', 'realname' => 'JELLY GAMAT QNC', 'data_present' => true]]])]);
        $mapper = app(MapExistingStockProducts::class);
        $this->assertSame(1, $mapper->map()['mapped']);
        $this->assertSame(0, $mapper->map()['mapped']);
        $this->assertDatabaseCount('products', 1);
        $this->assertSame('QNC', $variant->fresh()->external_product_code);
        $this->assertNull($product->fresh()->external_product_code);
        $this->assertSame('Nama toko dipertahankan', $product->fresh()->name);
        $this->assertSame('199000.00', $variant->fresh()->price);
        $this->assertFalse(config('services.product_directory.enabled'));
    }

    public function test_mapping_never_steals_a_code_from_another_product(): void
    {
        $source = Product::factory()->create(['product_code' => 'QNC']);
        ProductVariant::factory()->create(['product_id' => $source->id]);
        ExternalStockProduct::create(['code' => 'QNC', 'name' => 'QNC', 'is_listed' => true]);
        ProductVariant::factory()->create(['external_product_code' => 'QNC']);
        Http::fake(['*' => Http::response(['error' => '', 'data' => [['codename' => 'QNC', 'realname' => 'QNC', 'data_present' => true]]])]);
        $result = app(MapExistingStockProducts::class)->map();
        $this->assertSame(['QNC'], $result['conflicts']);
        $this->assertNull($source->fresh()->external_product_code);
    }

    public function test_mapping_invalid_provider_response_does_not_change_products(): void
    {
        $source = Product::factory()->create(['product_code' => 'QNC']);
        ProductVariant::factory()->create(['product_id' => $source->id]);
        Http::fake(['*' => Http::response(['error' => 'failed', 'data' => []])]);
        $this->expectException(WarehouseUnavailableException::class);
        try {
            app(MapExistingStockProducts::class)->map();
        } finally {
            $this->assertNull($source->fresh()->external_product_code);
        }
    }

    public function test_disabled_stock_api_does_not_enqueue(): void
    {
        $this->ready();
        Queue::fake();
        config(['services.warehouse_remaining_stock.enabled' => false]);
        Livewire::test(ListWarehouseStockSnapshots::class)->callAction('syncStock')->assertNotified('Sinkronisasi belum dapat dijalankan');
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('warehouse_stock_sync_runs', 0);
    }

    public function test_recent_active_run_is_not_duplicated(): void
    {
        $this->ready();
        Queue::fake();
        $run = WarehouseStockSyncRun::create(['status' => 'running']);
        Livewire::test(ListWarehouseStockSnapshots::class)->callAction('syncStock')->assertNotified('Sinkronisasi sedang berjalan');
        Queue::assertNothingPushed();
        $this->assertSame('running', $run->fresh()->status);
        $this->assertDatabaseCount('warehouse_stock_sync_runs', 1);
    }

    public function test_partial_provider_failure_reports_partial_result(): void
    {
        $this->ready();
        Warehouse::create(['code' => 'B', 'realname' => 'B', 'codename' => 'B', 'initial' => 'B', 'area_group' => 'pulaujawa', 'synced_at' => now()]);
        Http::fake(function ($request) {
            $form = collect($request->data())->pluck('contents', 'name')->all();

            return Http::response($form['code'] === 'A' ? ['error' => '', 'data' => ['jumlah' => 10]] : ['error' => 'failed', 'data' => []]);
        });
        $run = WarehouseStockSyncRun::create(['status' => 'queued']);
        (new SyncWarehouseStockSnapshots($run->id))->handle(app(WarehouseProductStockSnapshotSync::class));
        $this->assertSame('partial', $run->fresh()->status);
        $this->assertSame(1, $run->fresh()->succeeded);
        $this->assertSame(1, $run->fresh()->failed);
        Livewire::test(WarehouseStockSyncStatus::class)->assertSee('Selesai sebagian');
    }

    public function test_non_superadmin_cannot_start_or_map_stock(): void
    {
        $this->actingAs(User::factory()->create());
        Livewire::test(ListWarehouseStockSnapshots::class)->assertForbidden();
        Livewire::test(WarehouseStockSyncStatus::class)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_no_candidates_does_not_enqueue_a_run(): void
    {
        Queue::fake();
        Livewire::test(ListWarehouseStockSnapshots::class)->callAction('syncStock')
            ->assertNotified('Sinkronisasi belum dapat dijalankan');
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('warehouse_stock_sync_runs', 0);
    }

    public function test_old_queued_run_can_be_retried_and_old_job_cannot_overwrite_it(): void
    {
        $this->ready();
        Queue::fake();
        $old = WarehouseStockSyncRun::create(['status' => 'queued']);
        $old->forceFill(['created_at' => now()->subMinutes(6), 'updated_at' => now()->subMinutes(6)])->saveQuietly();
        Livewire::test(ListWarehouseStockSnapshots::class)->callAction('syncStock')->assertNotified('Sinkronisasi masuk antrean');
        $this->assertSame('failed', $old->fresh()->status);
        $this->assertDatabaseCount('warehouse_stock_sync_runs', 2);
        Queue::assertPushed(SyncWarehouseStockSnapshots::class);
        (new SyncWarehouseStockSnapshots($old->id))->handle(app(WarehouseProductStockSnapshotSync::class));
        Http::assertNothingSent();
    }

    public function test_widget_has_actual_polling(): void
    {
        WarehouseStockSyncRun::create(['status' => 'queued']);
        $html = Livewire::test(WarehouseStockSyncStatus::class)->html();
        $this->assertStringContainsString('wire:poll.2s', $html);
        $this->assertStringContainsString('queue:work', $html);
    }

    public function test_zero_candidates_job_fails_instead_of_completed_zero(): void
    {
        $run = WarehouseStockSyncRun::create(['status' => 'queued']);
        try {
            (new SyncWarehouseStockSnapshots($run->id))->handle(app(WarehouseProductStockSnapshotSync::class));
        } catch (ValidationException) {
        }
        $this->assertSame('failed', $run->fresh()->status);
    }

    public function test_all_stock_calls_failing_reports_failed(): void
    {
        $this->ready();
        Http::fake(['*' => Http::response(['error' => 'failure', 'data' => []])]);
        $run = WarehouseStockSyncRun::create(['status' => 'queued']);
        (new SyncWarehouseStockSnapshots($run->id))->handle(app(WarehouseProductStockSnapshotSync::class));
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertSame(1, $run->fresh()->failed);
    }
}
