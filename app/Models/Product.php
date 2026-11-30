<?php

namespace App\Models;

use App\Support\ListingImageConversions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Product extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia, SoftDeletes;

    protected static function booted(): void
    {
        static::creating(function (Product $product): void {
            if (blank($product->slug)) {
                $product->slug = static::generateUniqueSlug($product->name);
            }

            if (blank($product->product_code)) {
                $product->product_code = static::generateUniqueCode();
            }
        });

        static::updating(function (Product $product): void {
            if ($product->isDirty('product_code')) {
                throw ValidationException::withMessages([
                    'product_code' => 'Kode produk tidak dapat diubah setelah produk dibuat.',
                ]);
            }

            if (
                $product->isDirty('status')
                && $product->status === 'active'
            ) {
                if (! $product->variants()->where('status', 'active')->exists()) {
                    throw ValidationException::withMessages([
                        'status' => 'Produk belum dapat diaktifkan. Tambahkan minimal satu varian aktif terlebih dahulu.',
                    ]);
                }

                if (! $product->categories()->where('categories.status', 'active')->exists()) {
                    throw ValidationException::withMessages([
                        'status' => 'Produk belum dapat diaktifkan. Pilih minimal satu kategori aktif terlebih dahulu.',
                    ]);
                }
            }
        });
    }

    protected static function generateUniqueSlug(string $name): string
    {
        $baseSlug = Str::slug($name);
        $slug = $baseSlug;
        $suffix = 2;

        while (static::query()->where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-'.$suffix++;
        }

        return $slug;
    }

    protected static function generateUniqueCode(): string
    {
        do {
            $code = 'PRD-WAL-'.Str::upper(Str::random(8));
        } while (static::withTrashed()->where('product_code', $code)->exists());

        return $code;
    }

    protected $fillable = [
        'name',
        'slug',
        'product_code',
        'bpom_number',
        'external_product_code',
        'external_is_listed',
        'external_data_present',
        'external_synced_at',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'external_is_listed' => 'boolean',
            'external_data_present' => 'boolean',
            'external_synced_at' => 'datetime',
        ];
    }

    public function stockCode(): string
    {
        if (blank($this->external_product_code) || ! $this->external_is_listed) {
            throw ValidationException::withMessages([
                'external_product_code' => 'Produk belum terhubung dengan kode API gudang yang tersedia. Hubungi admin.',
            ]);
        }

        return $this->external_product_code;
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class)->withTimestamps();
    }

    public function listings(): HasMany
    {
        return $this->hasMany(StoreProductListing::class);
    }

    public function warehouseStockSnapshots(): HasMany
    {
        return $this->hasMany(WarehouseProductStockSnapshot::class);
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('images');
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        ListingImageConversions::register($this);
    }
}
