<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class ProductVariant extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia, SoftDeletes;

    protected static function booted(): void
    {
        static::creating(function (ProductVariant $variant): void {
            if (blank($variant->sku)) {
                $variant->sku = static::generateUniqueSku($variant);
            }
        });

        static::saving(function (ProductVariant $variant): void {
            if ($variant->isDirty('external_product_code') && filled($variant->external_product_code)) {
                if (! ExternalStockProduct::where('code', $variant->external_product_code)->where('is_listed', true)->exists()) {
                    throw ValidationException::withMessages(['external_product_code' => 'Kode stok tidak tersedia dalam referensi API. Sinkronkan referensi terlebih dahulu.']);
                }
                if (static::withTrashed()->where('external_product_code', $variant->external_product_code)
                    ->when($variant->exists, fn ($query) => $query->whereKeyNot($variant->getKey()))->exists()) {
                    throw ValidationException::withMessages(['external_product_code' => 'Kode API gudang sudah digunakan varian lain.']);
                }
            }
            if (! is_numeric($variant->price) || (float) $variant->price <= 0) {
                throw ValidationException::withMessages([
                    'price' => 'Harga varian harus lebih besar dari 0.',
                ]);
            }

            if (! is_numeric($variant->weight_grams) || (int) $variant->weight_grams < 0) {
                throw ValidationException::withMessages([
                    'weight_grams' => 'Berat varian tidak boleh negatif. Gunakan 0 jika belum diketahui.',
                ]);
            }

            $duplicateName = static::query()
                ->where('product_id', $variant->product_id)
                ->whereRaw('LOWER(name) = LOWER(?)', [$variant->name])
                ->when($variant->exists, fn ($query) => $query->whereKeyNot($variant->getKey()))
                ->exists();

            if ($duplicateName) {
                throw ValidationException::withMessages([
                    'name' => 'Nama varian sudah digunakan pada produk ini.',
                ]);
            }
        });

        static::saved(function (ProductVariant $variant): void {
            if ($variant->wasChanged('external_product_code')) {
                WarehouseProductStockSnapshot::where('product_variant_id', $variant->id)->update([
                    'external_product_code' => $variant->external_product_code,
                    'reported_quantity' => null, 'available_quantity' => null, 'checked_at' => null,
                    'status' => 'pending', 'last_error' => 'Kode stok berubah; periksa kembali stok.',
                ]);
            }
        });

        static::updating(function (ProductVariant $variant): void {
            if ($variant->isDirty('sku')) {
                throw ValidationException::withMessages([
                    'sku' => 'SKU varian tidak dapat diubah setelah dibuat.',
                ]);
            }

            if ($variant->isDirty('product_id')) {
                throw ValidationException::withMessages([
                    'product_id' => 'Produk induk varian tidak dapat diubah setelah dibuat.',
                ]);
            }
        });
    }

    public function save(array $options = []): bool
    {
        try {
            return parent::save($options);
        } catch (UniqueConstraintViolationException $exception) {
            $details = (string) ($exception->errorInfo[2] ?? '');
            if (str_contains($details, 'product_variants_external_product_code_unique')
                || str_contains($details, 'product_variants.external_product_code')) {
                throw ValidationException::withMessages(['external_product_code' => 'Kode API gudang sudah digunakan varian lain.']);
            }
            throw $exception;
        }
    }

    public function scopeStockReady(Builder $query): void
    {
        $query->where('product_variants.status', 'active')->whereNotNull('external_product_code')
            ->whereHas('product', fn ($parent) => $parent->where('status', 'active'))
            ->whereHas('externalStockProduct', fn ($entry) => $entry->where('is_listed', true));
    }

    public function externalStockProduct(): BelongsTo
    {
        return $this->belongsTo(ExternalStockProduct::class, 'external_product_code', 'code');
    }

    public function stockCode(): string
    {
        if (blank($this->external_product_code)
            || ! ExternalStockProduct::where('code', $this->external_product_code)->where('is_listed', true)->exists()) {
            throw ValidationException::withMessages(['external_product_code' => 'Varian belum terhubung dengan kode API gudang yang tersedia. Hubungi admin.']);
        }

        return $this->external_product_code;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('image')
            ->singleFile()
            ->useDisk('public')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);
    }

    protected $fillable = [
        'product_id',
        'name',
        'sku',
        'external_product_code',
        'price',
        'weight_grams',
        'attributes',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'weight_grams' => 'integer',
            'attributes' => 'array',
        ];
    }

    protected static function generateUniqueSku(ProductVariant $variant): string
    {
        $product = $variant->product;
        $productKey = $product?->product_code ?: $product?->name ?: 'PRODUCT';
        $baseSku = 'SKU-WAL-'.Str::upper(Str::slug($productKey, '-')).'-'.Str::upper(Str::slug($variant->name, '-'));
        $sku = $baseSku;
        $suffix = 2;

        while (static::withTrashed()->where('sku', $sku)->exists()) {
            $sku = $baseSku.'-'.$suffix++;
        }

        return $sku;
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function bundleItems(): HasMany
    {
        return $this->hasMany(ProductBundleItem::class);
    }

    public function warehouseAssignments(): HasMany
    {
        return $this->hasMany(WarehouseProductVariant::class);
    }
}
