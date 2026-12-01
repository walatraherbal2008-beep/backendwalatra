<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_stock_products', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 100)->unique();
            $table->string('name');
            $table->boolean('is_listed')->default(true);
            $table->boolean('data_present')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
        Schema::table('product_variants', function (Blueprint $table): void {
            $table->string('external_product_code', 100)->nullable()->unique();
            $table->foreign('external_product_code')->references('code')->on('external_stock_products')->restrictOnDelete();
        });
        Schema::table('warehouse_product_stock_snapshots', function (Blueprint $table): void {
            $table->dropUnique('warehouse_product_stock_snapshot_unique');
            $table->foreignId('product_variant_id')->nullable()->constrained('product_variants')->cascadeOnDelete();
            $table->unique(['warehouse_id', 'product_variant_id'], 'warehouse_variant_stock_unique');
            $table->string('external_product_code', 100)->nullable();
        });
        // Query builder deliberately avoids model events and never changes names, SKUs or order IDs.
        DB::transaction(function (): void {
            foreach (DB::table('products')->whereNotNull('external_product_code')->orderBy('id')->get() as $product) {
                DB::table('external_stock_products')->insert([
                    'code' => $product->external_product_code, 'name' => $product->name,
                    'is_listed' => $product->external_is_listed, 'data_present' => $product->external_data_present,
                    'synced_at' => $product->external_synced_at, 'created_at' => now(), 'updated_at' => now(),
                ]);
                // Include archived variants: an old shared code must never be guessed.
                $variants = DB::table('product_variants')->where('product_id', $product->id)->pluck('id');
                if ($variants->count() === 1) {
                    DB::table('product_variants')->where('id', $variants->sole())->update(['external_product_code' => $product->external_product_code]);
                    DB::table('warehouse_product_stock_snapshots')->where('product_id', $product->id)->update([
                        'product_variant_id' => $variants->sole(), 'external_product_code' => $product->external_product_code,
                    ]);
                }
            }
            // Preserve ambiguous legacy rows for inspection, but invalidate their quantities.
            DB::table('warehouse_product_stock_snapshots')->whereNull('product_variant_id')->update([
                'reported_quantity' => null, 'available_quantity' => null, 'checked_at' => null,
                'status' => 'pending', 'last_error' => 'Pemetaan stok varian perlu ditinjau.',
            ]);
        });
    }

    public function down(): void
    {
        // Snapshot cache is rebuildable; product-level uniqueness cannot represent multiple variants.
        DB::table('warehouse_product_stock_snapshots')->delete();
        Schema::table('warehouse_product_stock_snapshots', function (Blueprint $table): void {
            $table->dropUnique('warehouse_variant_stock_unique');
            $table->dropConstrainedForeignId('product_variant_id');
            $table->dropColumn('external_product_code');
            $table->unique(['warehouse_id', 'product_id'], 'warehouse_product_stock_snapshot_unique');
        });
        Schema::table('product_variants', function (Blueprint $table): void {
            $table->dropForeign(['external_product_code']);
            $table->dropUnique(['external_product_code']);
            $table->dropColumn('external_product_code');
        });
        Schema::dropIfExists('external_stock_products');
    }
};
