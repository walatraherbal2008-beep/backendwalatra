<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Filament\Resources\Products\Schemas\WarehouseProductCodeOptions;
use App\Models\ExternalStockProduct;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WarehouseProductCodeOptionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.product_directory.enabled' => true]);
        Http::preventStrayRequests();
        foreach (['QNC', 'ALB', 'PFT'] as $code) {
            ExternalStockProduct::create(['code' => $code, 'name' => $code, 'is_listed' => true]);
        }
        Filament::setCurrentPanel(Filament::getPanel('superadmin'));
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create(['status' => 'active']);
        $user->assignRole('super_admin');
        $this->actingAs($user);
    }

    private function manager(Product $product)
    {
        return Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class]);
    }

    public function test_product_form_has_no_stock_mapping_and_manual_product_does_not_fetch_api(): void
    {
        Livewire::test(CreateProduct::class)->assertFormFieldDoesNotExist('external_product_code')
            ->fillForm(['name' => 'Produk mandiri', 'status' => 'draft'])->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('products', ['name' => 'Produk mandiri', 'external_product_code' => null]);
        Http::assertNothingSent();
    }

    public function test_used_codes_on_inactive_archived_or_draft_parents_are_hidden_and_edit_retains_own(): void
    {
        $own = ProductVariant::factory()->create(['product_id' => Product::factory()->create(['status' => 'draft']), 'external_product_code' => 'QNC']);
        ProductVariant::factory()->create(['external_product_code' => 'ALB', 'status' => 'inactive'])->delete();
        $options = new WarehouseProductCodeOptions;
        $this->assertSame(['PFT' => 'PFT — PFT'], $options->options(null));
        $this->assertEqualsCanonicalizing(['QNC', 'PFT'], array_keys($options->options($own)));
        ExternalStockProduct::where('code', 'QNC')->update(['is_listed' => false]);
        $this->assertArrayHasKey('QNC', $options->options($own));
        Http::assertNothingSent();
    }

    public function test_two_variants_can_be_created_and_mapped_independently_without_changing_product_data(): void
    {
        $product = Product::factory()->create(['name' => 'Nama dagang lokal', 'status' => 'draft']);
        $manager = $this->manager($product);
        foreach (['QNC' => '50 kapsul', 'PFT' => '100 kapsul'] as $code => $name) {
            $manager->callTableAction('create', data: ['name' => $name, 'price' => 99000, 'weight_grams' => 100,
                'status' => 'active', 'external_product_code' => $code])->assertHasNoTableActionErrors();
        }
        $this->assertSame(['QNC', 'PFT'], $product->variants()->orderBy('id')->pluck('external_product_code')->all());
        $this->assertSame('Nama dagang lokal', $product->fresh()->name);
        $this->assertNull($product->fresh()->external_product_code);
        $variant = $product->variants()->first();
        $sku = $variant->sku;
        $manager->callTableAction('edit', $variant, data: ['external_product_code' => 'ALB'])->assertHasNoTableActionErrors();
        $this->assertSame('ALB', $variant->fresh()->external_product_code);
        $this->assertSame($sku, $variant->fresh()->sku);
        $this->assertSame('99000.00', $variant->fresh()->price);
    }

    public function test_stale_form_rejects_code_claimed_by_another_variant(): void
    {
        $product = Product::factory()->create();
        $component = $this->manager($product)->mountTableAction('create')->setTableActionData([
            'name' => 'Varian kalah', 'price' => 90000, 'weight_grams' => 100, 'status' => 'active', 'external_product_code' => 'PFT',
        ]);
        ProductVariant::factory()->create(['external_product_code' => 'PFT']);
        $component->callMountedTableAction()->assertHasTableActionErrors(['external_product_code']);
        $this->assertDatabaseMissing('product_variants', ['name' => 'Varian kalah']);
    }

    public function test_all_used_message_and_unmapped_variant_can_still_be_saved(): void
    {
        foreach (['QNC', 'ALB', 'PFT'] as $code) {
            ProductVariant::factory()->create(['external_product_code' => $code]);
        }
        $options = new WarehouseProductCodeOptions;
        $this->assertSame([], $options->options(null));
        $this->assertStringContainsString('Semua kode API sudah digunakan', $options->message(null));
        $product = Product::factory()->create();
        $this->manager($product)->callTableAction('create', data: ['name' => 'Belum dipetakan', 'price' => 50000,
            'weight_grams' => 0, 'status' => 'active'])->assertHasNoTableActionErrors();
        $this->assertNull($product->variants()->sole()->external_product_code);
    }

    public function test_unknown_stock_code_cannot_be_saved_directly(): void
    {
        $this->expectException(ValidationException::class);
        ProductVariant::factory()->create(['external_product_code' => 'UNKNOWN']);
    }

    public function test_database_enforces_unique_code_even_when_model_validation_is_bypassed(): void
    {
        $one = ProductVariant::factory()->create(['external_product_code' => 'QNC']);
        $two = ProductVariant::factory()->create();
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('product_variants')->where('id', $two->id)->update(['external_product_code' => $one->external_product_code]);
    }

    public function test_database_race_is_reported_as_mapping_validation_error(): void
    {
        $winner = ProductVariant::factory()->create();
        ProductVariant::creating(function (ProductVariant $variant) use ($winner): void {
            if ($variant->external_product_code === 'QNC') {
                DB::table('product_variants')->where('id', $winner->id)->update(['external_product_code' => 'QNC']);
            }
        });
        try {
            $this->manager(Product::factory()->create())->callTableAction('create', data: [
                'name' => 'Kalah saat insert', 'price' => 90000, 'weight_grams' => 0, 'status' => 'active', 'external_product_code' => 'QNC',
            ])->assertHasTableActionErrors(['external_product_code']);
            $this->assertDatabaseMissing('product_variants', ['name' => 'Kalah saat insert']);
        } finally {
            ProductVariant::clearBootedModels();
        }
    }
}
