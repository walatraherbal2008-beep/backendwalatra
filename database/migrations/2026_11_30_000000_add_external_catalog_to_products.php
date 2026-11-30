<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('external_product_code', 100)->nullable()->unique();
            $table->boolean('external_is_listed')->default(true);
            $table->boolean('external_data_present')->nullable();
            $table->timestamp('external_synced_at')->nullable();
        });
        Schema::create('catalog_replacements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->json('products');
            $table->string('source_fingerprint', 64);
            $table->string('status')->default('preview');
            $table->string('backup_path')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_replacements');
        Schema::table('products', function (Blueprint $table): void {
            $table->dropUnique(['external_product_code']);
            $table->dropColumn(['external_product_code', 'external_is_listed', 'external_data_present', 'external_synced_at']);
        });
    }
};
