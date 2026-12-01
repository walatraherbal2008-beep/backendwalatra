<?php

namespace Tests\Feature\Warehouse;

use App\Models\ExternalStockProduct;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStockSnapshot;
use App\Services\Warehouse\MapExistingStockProducts;
use App\Services\Warehouse\WarehouseProductStockSnapshotSync;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VariantStockMappingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.warehouse_remaining_stock.enabled' => true, 'services.product_directory.enabled' => true]);
        Http::preventStrayRequests();
    }

    private function reference(string $code): void
    {
        ExternalStockProduct::create(['code' => $code, 'name' => $code, 'is_listed' => true]);
    }

    private function warehouse(): Warehouse
    {
        return Warehouse::create(['code' => 'A', 'realname' => 'A', 'codename' => 'A', 'initial' => 'A',
            'area_group' => 'pulaujawa', 'synced_at' => now()]);
    }

    public function test_migration_only_transfers_unambiguous_codes_and_preserves_identity(): void
    {
        $migration = require database_path('migrations/2026_12_01_090000_move_external_stock_mapping_to_variants.php');
        $migration->down();
        $single = Product::factory()->create(['external_product_code' => 'QNC']);
        $first = ProductVariant::factory()->create(['product_id' => $single->id, 'price' => 125000]);
        $multiple = Product::factory()->create(['external_product_code' => 'PFT']);
        ProductVariant::factory()->create(['product_id' => $multiple->id, 'name' => '50 kapsul']);
        ProductVariant::factory()->create(['product_id' => $multiple->id, 'name' => '100 kapsul'])->delete();
        $warehouse = $this->warehouse();
        foreach ([$single, $multiple] as $product) {
            DB::table('warehouse_product_stock_snapshots')->insert(['warehouse_id' => $warehouse->id,
                'product_id' => $product->id, 'status' => 'succeeded', 'available_quantity' => 99, 'reported_quantity' => 99]);
        }
        $migration->up();
        $this->assertSame('QNC', $first->fresh()->external_product_code);
        $this->assertSame($first->sku, $first->fresh()->sku);
        $this->assertSame('125000.00', $first->fresh()->price);
        $this->assertSame($single->name, $single->fresh()->name);
        $this->assertSame(0, ProductVariant::withTrashed()->where('product_id', $multiple->id)->whereNotNull('external_product_code')->count());
        $this->assertDatabaseHas('warehouse_product_stock_snapshots', ['product_variant_id' => $first->id, 'available_quantity' => 99]);
        $this->assertDatabaseHas('warehouse_product_stock_snapshots', ['product_id' => $multiple->id,
            'product_variant_id' => null, 'available_quantity' => null, 'reported_quantity' => null, 'status' => 'pending']);
    }

    public function test_snapshots_are_separate_per_variant_and_remapping_invalidates_old_quantity(): void
    {
        foreach (['QNC', 'PFT', 'ALB'] as $code) {
            $this->reference($code);
        }
        $product = Product::factory()->create();
        $first = ProductVariant::factory()->create(['product_id' => $product->id, 'name' => '50 kapsul', 'external_product_code' => 'QNC']);
        $second = ProductVariant::factory()->create(['product_id' => $product->id, 'name' => '100 kapsul', 'external_product_code' => 'PFT']);
        $warehouse = $this->warehouse();
        Http::fake(function ($request) {
            $code = collect($request->data())->pluck('contents', 'name')['produk'];

            return Http::response(['error' => '', 'data' => ['jumlah' => $code === 'QNC' ? 3 : 7]]);
        });
        $sync = app(WarehouseProductStockSnapshotSync::class);
        $this->assertSame(2, $sync->sync()['succeeded']);
        $this->assertDatabaseHas('warehouse_product_stock_snapshots', ['product_variant_id' => $first->id, 'available_quantity' => 3]);
        $this->assertDatabaseHas('warehouse_product_stock_snapshots', ['product_variant_id' => $second->id, 'available_quantity' => 7]);
        $first->update(['external_product_code' => 'ALB']);
        $this->assertDatabaseHas('warehouse_product_stock_snapshots', ['product_variant_id' => $first->id,
            'external_product_code' => 'ALB', 'available_quantity' => null, 'reported_quantity' => null, 'status' => 'pending']);
        $this->assertSame(1, $sync->sync(warehouseId: $warehouse->id, variantId: $first->id)['checked']);
        Http::assertSentCount(3);
        $this->assertSame(2, WarehouseProductStockSnapshot::count());
    }

    public function test_remapping_during_provider_request_cannot_restore_old_stock_snapshot(): void
    {
        $this->reference('QNC');
        $this->reference('PFT');
        $variant = ProductVariant::factory()->create(['external_product_code' => 'QNC']);
        $this->warehouse();
        Http::fake(function () use ($variant) {
            $variant->update(['external_product_code' => 'PFT']);

            return Http::response(['error' => '', 'data' => ['jumlah' => 99]]);
        });
        $result = app(WarehouseProductStockSnapshotSync::class)->sync();
        $this->assertSame(0, $result['succeeded']);
        $this->assertSame(1, $result['failed']);
        $this->assertDatabaseMissing('warehouse_product_stock_snapshots', ['external_product_code' => 'QNC', 'available_quantity' => 99]);
    }

    public function test_legacy_product_endpoint_requires_variant_for_ambiguous_product(): void
    {
        $this->reference('QNC');
        $this->reference('PFT');
        $product = Product::factory()->create(['product_code' => 'LOCAL']);
        ProductVariant::factory()->create(['product_id' => $product->id, 'name' => '50 kapsul', 'external_product_code' => 'QNC']);
        $second = ProductVariant::factory()->create(['product_id' => $product->id, 'name' => '100 kapsul', 'external_product_code' => 'PFT']);
        $this->warehouse();
        Sanctum::actingAs(User::factory()->create(), ['customer-api']);
        $this->postJson('/api/v1/warehouses/A/stock', ['product_code' => 'LOCAL', 'quantity' => 1])->assertUnprocessable()->assertJsonValidationErrors('variant_id');
        Http::assertNothingSent();
        Http::fake(['*' => Http::response(['error' => '', 'data' => ['jumlah' => 7]])]);
        $this->postJson('/api/v1/warehouses/A/stock', ['variant_id' => $second->id, 'quantity' => 2])->assertOk()
            ->assertJsonPath('data.variant_id', $second->id)->assertJsonPath('data.external_product_code', 'PFT');
        Http::assertSent(fn ($request) => collect($request->data())->pluck('contents', 'name')['produk'] === 'PFT');
        $this->postJson('/api/v1/warehouses/A/stock', ['variant_id' => $second->id, 'product_code' => 'WRONG', 'quantity' => 2])->assertNotFound();
        Http::assertSentCount(1);
    }

    public function test_mapper_does_not_guess_when_product_has_multiple_variants(): void
    {
        $product = Product::factory()->create(['product_code' => 'QNC']);
        ProductVariant::factory()->create(['product_id' => $product->id, 'name' => '50 kapsul']);
        ProductVariant::factory()->create(['product_id' => $product->id, 'name' => '100 kapsul']);
        Http::fake(['*' => Http::response(['error' => '', 'data' => [['codename' => 'QNC', 'realname' => 'QNC', 'data_present' => true]]])]);
        $result = app(MapExistingStockProducts::class)->map();
        $this->assertSame(0, $result['mapped']);
        $this->assertSame(['QNC'], $result['conflicts']);
        $this->assertSame(2, $result['unmapped']);
    }

    public function test_database_reserves_codes_even_for_archived_variants(): void
    {
        $this->reference('QNC');
        $variant = ProductVariant::factory()->create(['external_product_code' => 'QNC']);
        $variant->delete();
        $other = ProductVariant::factory()->create();
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('product_variants')->where('id', $other->id)->update(['external_product_code' => 'QNC']);
    }
}
