<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\ExternalStockProduct;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Http\UploadedFile;

/** @extends Factory<ProductVariant> */
class ProductVariantFactory extends Factory
{
    protected $model = ProductVariant::class;

    public function withWarehouse(string $code = 'WH-TASIK'): static
    {
        return $this->afterCreating(fn (ProductVariant $variant) => $variant->warehouseAssignments()->create(['warehouse_code' => $code]));
    }

    /** A catalog fixture must now have a category, image and valid stock mapping. */
    public function catalogReady(bool $withImage = true): static
    {
        return $this->afterCreating(function (ProductVariant $variant) use ($withImage): void {
            $product = $variant->product()->withTrashed()->firstOrFail();
            if (! $product->categories()->where('categories.status', 'active')->exists()) {
                $category = Category::firstOrCreate(['slug' => 'fixture-catalog-ready'], [
                    'name' => 'Fixture Catalog Ready', 'status' => 'active', 'sort_order' => 1000000,
                ]);
                $product->categories()->syncWithoutDetaching([$category->id]);
            }
            if (blank($variant->external_product_code)) {
                $code = 'FIXTURE-'.$variant->id;
                ExternalStockProduct::firstOrCreate(['code' => $code], ['name' => $variant->name, 'is_listed' => true]);
                $variant->update(['external_product_code' => $code]);
            }
            if ($withImage && ! $product->hasMedia('images')) {
                $product->addMedia(UploadedFile::fake()->image('catalog.png', 16, 16))->toMediaCollection('images');
            }
        });
    }

    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'name' => fake()->randomElement(['50 Kapsul', '100 Kapsul', '250 ml', '500 ml']),
            'sku' => 'SKU-'.fake()->unique()->numerify('########'),
            'price' => fake()->randomFloat(2, 25000, 250000),
            'weight_grams' => fake()->numberBetween(100, 1500),
            'attributes' => null,
            'status' => 'active',
        ];
    }
}
