<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Models\ExternalStockProduct;
use App\Models\ProductVariant;

class WarehouseProductCodeOptions
{
    public function options(?ProductVariant $record): array
    {
        $used = ProductVariant::withTrashed()->whereNotNull('external_product_code')
            ->when($record?->exists, fn ($query) => $query->whereKeyNot($record->getKey()))
            ->pluck('external_product_code');
        $options = ExternalStockProduct::where('is_listed', true)->whereNotIn('code', $used)->orderBy('name')
            ->get()->mapWithKeys(fn ($row): array => [$row->code => $row->code.' — '.$row->name])->all();
        if (filled($record?->external_product_code)) {
            $code = $record->external_product_code;
            $options[$code] ??= $code.' — kode saat ini (tidak lagi terdaftar)';
        }

        return $options;
    }

    public function message(?ProductVariant $record): string
    {
        if (! ExternalStockProduct::where('is_listed', true)->exists()) {
            return 'Referensi kode belum tersedia. Sinkronkan referensi API di halaman produk. Kode saat ini tetap disimpan.';
        }
        if ($this->options($record) === []) {
            return 'Semua kode API sudah digunakan. Kode tetap dicadangkan untuk varian nonaktif dan terhapus.';
        }

        return 'Hanya untuk menghubungkan stok varian. Nama, harga, dan SKU dikelola sendiri. Kode yang dipakai varian lain disembunyikan.';
    }

    public function placeholder(?ProductVariant $record): string
    {
        return $this->options($record) === [] ? 'Tidak ada kode stok tersedia' : 'Pilih kode stok API';
    }
}
