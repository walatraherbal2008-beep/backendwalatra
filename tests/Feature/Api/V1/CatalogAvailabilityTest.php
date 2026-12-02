<?php

namespace Tests\Feature\Api\V1;

use App\Models\ExternalStockProduct;
use App\Models\ProductBundle;
use App\Models\ProductBundleItem;
use App\Models\ProductVariant;
use App\Models\StoreBundleListing;
use App\Models\StoreProductListing;
use App\Models\Warehouse;
use App\Models\WarehouseProductStockSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ReadyCatalogFixtures;
use Tests\TestCase;

class CatalogAvailabilityTest extends TestCase
{
    use ReadyCatalogFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['catalog.stock_snapshot_max_age_seconds' => 120, 'services.warehouse_remaining_stock.enabled' => true]);
        Http::preventStrayRequests();
    }

    private function product(): array
    {
        $variant = ProductVariant::factory()->catalogReady()->create();
        $listing = StoreProductListing::factory()->create(['product_id' => $variant->product_id]);

        return [$variant, $listing];
    }

    private function warehouse(string $code = 'W1'): Warehouse
    {
        return Warehouse::create(['code' => $code, 'realname' => $code, 'codename' => $code, 'initial' => $code,
            'area_group' => 'pulaujawa', 'latitude' => -6.9, 'longitude' => 107.6, 'synced_at' => now()]);
    }

    private function snapshot(ProductVariant $variant, Warehouse $warehouse, int $quantity): WarehouseProductStockSnapshot
    {
        return WarehouseProductStockSnapshot::create(['product_id' => $variant->product_id, 'product_variant_id' => $variant->id,
            'warehouse_id' => $warehouse->id, 'external_product_code' => $variant->external_product_code,
            'reported_quantity' => $quantity, 'available_quantity' => max(0, $quantity), 'status' => 'succeeded',
            'checked_at' => now(), 'last_attempted_at' => now()]);
    }

    public function test_fresh_positive_stock_is_available_and_old_fields_are_preserved(): void
    {
        [$variant, $listing] = $this->product();
        $this->snapshot($variant, $this->warehouse(), 3);
        $response = $this->getJson('/api/v1/catalog/products')->assertOk()
            ->assertJsonPath('data.0.listing_id', $listing->id)
            ->assertJsonPath('data.0.variants.0.id', $variant->id)
            ->assertJsonPath('data.0.variants.0.price', $variant->price)
            ->assertJsonPath('data.0.availability.status', 'available')
            ->assertJsonPath('data.0.availability.label', 'Tersedia')
            ->assertJsonPath('data.0.availability.can_purchase', true)
            ->assertJsonPath('data.0.availability.requires_checkout_check', true)
            ->assertJsonPath('data.0.variants.0.availability.status', 'available');
        $this->assertNotNull($response->json('data.0.availability.checked_at'));
        $this->getJson('/api/v1/catalog')->assertOk()->assertJsonPath('data.0.availability.status', 'available');
        $this->getJson('/api/v1/catalog/products/'.$variant->product->slug)->assertOk()
            ->assertJsonPath('data.availability.status', 'available');
        Http::assertNothingSent();
    }

    public function test_available_timestamp_uses_fresh_evidence_not_stale_observations_from_other_warehouses(): void
    {
        [$variant] = $this->product();
        $fresh = $this->snapshot($variant, $this->warehouse(), 5);
        $fresh->update(['checked_at' => now()->subSeconds(30)]);
        $stale = $this->snapshot($variant, $this->warehouse('W2'), 0);
        $stale->update(['checked_at' => now()->subSeconds(300)]);
        $this->getJson('/api/v1/catalog/products')->assertOk()
            ->assertJsonPath('data.0.availability.status', 'available')
            ->assertJsonPath('data.0.availability.checked_at', $fresh->fresh()->checked_at->toIso8601String())
            ->assertJsonPath('data.0.variants.0.availability.checked_at', $fresh->fresh()->checked_at->toIso8601String());
    }

    public function test_zero_stock_stays_visible_but_missing_observations_are_unknown(): void
    {
        [$variant] = $this->product();
        $this->snapshot($variant, $this->warehouse(), 0);
        $this->getJson('/api/v1/catalog/products')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.availability.status', 'out_of_stock')->assertJsonPath('data.0.availability.can_purchase', false);
        $this->warehouse('W2');
        $this->getJson('/api/v1/catalog/products')->assertOk()
            ->assertJsonPath('data.0.availability.status', 'unknown')->assertJsonPath('data.0.availability.label', 'Perlu cek stok');
    }

    public function test_disabled_stock_service_does_not_advertise_snapshot_as_purchasable(): void
    {
        [$variant] = $this->product();
        $this->snapshot($variant, $this->warehouse(), 5);
        config(['services.warehouse_remaining_stock.enabled' => false]);
        $this->getJson('/api/v1/catalog/products')->assertOk()->assertJsonPath('data.0.availability.status', 'unknown')
            ->assertJsonPath('data.0.availability.can_purchase', false);
        Http::assertNothingSent();
    }

    public static function invalidObservations(): array
    {
        return [['stale'], ['failed'], ['future'], ['wrong_code'], ['no_quantity'], ['pending']];
    }

    #[DataProvider('invalidObservations')]
    public function test_unreliable_snapshot_never_becomes_available_or_empty_stock(string $kind): void
    {
        [$variant] = $this->product();
        $snapshot = $this->snapshot($variant, $this->warehouse(), 10);
        $snapshot->update(match ($kind) {
            'stale' => ['checked_at' => now()->subSeconds(121)],
            'future' => ['checked_at' => now()->addMinute()],
            'wrong_code' => ['external_product_code' => 'OLD-CODE'],
            'no_quantity' => ['available_quantity' => null],
            default => ['status' => $kind],
        });
        $this->getJson('/api/v1/catalog/products')->assertOk()->assertJsonPath('data.0.availability.status', 'unknown')
            ->assertJsonPath('data.0.availability.can_purchase', false);
        Http::assertNothingSent();
    }

    public static function invalidReadiness(): array
    {
        return [['no_mapping'], ['delisted'], ['no_image'], ['no_category'], ['inactive_variant'], ['invalid_price'], ['inactive_product'], ['draft_listing'], ['inactive_store']];
    }

    #[DataProvider('invalidReadiness')]
    public function test_unready_products_are_hidden_from_all_product_catalogs(string $kind): void
    {
        [$variant, $listing] = $this->product();
        $product = $variant->product;
        match ($kind) {
            'no_mapping' => $variant->update(['external_product_code' => null]),
            'delisted' => ExternalStockProduct::where('code', $variant->external_product_code)->update(['is_listed' => false]),
            'no_image' => $product->clearMediaCollection('images'),
            'no_category' => $product->categories()->detach(),
            'inactive_variant' => $variant->update(['status' => 'inactive']),
            'invalid_price' => DB::table('product_variants')->where('id', $variant->id)->update(['price' => 0]),
            'inactive_product' => $product->update(['status' => 'inactive']),
            'draft_listing' => $listing->update(['status' => 'draft']),
            'inactive_store' => $listing->store->update(['status' => 'inactive']),
        };
        $this->getJson('/api/v1/catalog/products')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/catalog?type=product')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/catalog/products/'.$product->slug)->assertNotFound();
    }

    public function test_unmapped_variants_are_not_exposed_and_do_not_set_the_minimum_price(): void
    {
        [$variant] = $this->product();
        $unmapped = ProductVariant::factory()->create(['product_id' => $variant->product_id, 'name' => 'Tidak dipetakan', 'price' => 1]);
        $this->getJson('/api/v1/catalog/products')->assertOk()->assertJsonCount(1, 'data.0.variants')
            ->assertJsonPath('data.0.variants.0.id', $variant->id);
        $this->getJson('/api/v1/catalog?type=product')->assertOk()->assertJsonPath('data.0.price.min', fn ($price) => (float) $price === (float) $variant->price);
        $this->getJson('/api/v1/catalog/products?max_price=2')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/catalog?type=product&max_price=2')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_category_counts_follow_visibility_and_continue_to_count_out_of_stock_products(): void
    {
        [$one] = $this->product();
        [$two] = $this->product();
        $this->snapshot($one, $this->warehouse(), 0);
        $two->update(['external_product_code' => null]);
        $this->getJson('/api/v1/catalog/categories')->assertOk()->assertJsonPath('data.0.product_count', 1);
        $this->getJson('/api/v1/catalog/categories/fixture-catalog-ready')->assertOk()->assertJsonPath('data.product_count', 1);
    }

    public function test_invalid_warehouses_do_not_advertise_available_stock(): void
    {
        [$variant] = $this->product();
        $warehouse = $this->warehouse();
        $this->snapshot($variant, $warehouse, 999);
        $warehouse->update(['is_active' => false]);
        $this->getJson('/api/v1/catalog/products')->assertOk()->assertJsonPath('data.0.availability.status', 'unknown');
        $warehouse->update(['is_active' => true, 'latitude' => null]);
        $this->getJson('/api/v1/catalog/products')->assertOk()->assertJsonPath('data.0.availability.status', 'unknown');
    }

    public function test_product_aggregation_distinguishes_unknown_and_available_variants(): void
    {
        [$one] = $this->product();
        $two = ProductVariant::factory()->catalogReady()->create(['product_id' => $one->product_id, 'name' => 'Kemasan kedua']);
        $warehouse = $this->warehouse();
        $this->snapshot($one, $warehouse, 0);
        $this->getJson('/api/v1/catalog/products')->assertOk()->assertJsonPath('data.0.availability.status', 'unknown');
        $this->snapshot($two, $warehouse, 2);
        $this->getJson('/api/v1/catalog/products')->assertOk()->assertJsonPath('data.0.availability.status', 'available');
    }

    public function test_bundle_requires_all_components_in_one_warehouse_with_sufficient_quantities(): void
    {
        [$one, $listing] = $this->product();
        [$two] = $this->product();
        $bundle = ProductBundle::factory()->create();
        foreach ([$one->id => 2, $two->id => 1] as $variantId => $quantity) {
            ProductBundleItem::factory()->create(['product_bundle_id' => $bundle->id, 'product_variant_id' => $variantId, 'quantity' => $quantity]);
        }
        StoreBundleListing::factory()->create(['store_id' => $listing->store_id, 'product_bundle_id' => $bundle->id]);
        $first = $this->warehouse();
        $second = $this->warehouse('W2');
        $this->snapshot($one, $first, 10);
        $this->snapshot($two, $first, 0);
        $short = $this->snapshot($one, $second, 1);
        $this->snapshot($two, $second, 10);
        $this->getJson('/api/v1/catalog/bundles')->assertOk()->assertJsonPath('data.0.availability.status', 'out_of_stock');
        $this->getJson('/api/v1/catalog?type=bundle')->assertOk()->assertJsonPath('data.0.availability.status', 'out_of_stock');
        $short->update(['available_quantity' => 2]);
        $this->getJson('/api/v1/catalog/bundles/'.$bundle->slug)->assertOk()->assertJsonPath('data.availability.status', 'available');
        $this->getJson('/api/v1/catalog?type=bundle')->assertOk()->assertJsonPath('data.0.availability.status', 'available');
        $two->update(['external_product_code' => null]);
        $this->getJson('/api/v1/catalog/bundles')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/catalog/bundles/'.$bundle->slug)->assertNotFound();
        Http::assertNothingSent();
    }
}
