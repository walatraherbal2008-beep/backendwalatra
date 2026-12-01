<x-filament-panels::page>
    <x-filament::section heading="Daftar produk dari API Walatra">
        <p>Sinkronisasi memperbarui referensi kode stok yang disimpan di database. Buat produk dan varian sendiri, lalu pilih kode stok pada setiap varian. Harga, foto, nama, dan SKU tetap dikelola superadmin.</p>
        <div style="display: flex; flex-wrap: wrap; gap: .75rem; margin-top: 1rem">
            <x-filament::button wire:click="syncProducts" wire:loading.attr="disabled" wire:target="syncProducts,loadPreview,replaceCatalog">Sinkronisasi rutin</x-filament::button>
            <x-filament::button color="gray" wire:click="loadPreview" wire:loading.attr="disabled" wire:target="syncProducts,loadPreview,replaceCatalog">Ambil preview penggantian</x-filament::button>
            <x-filament::button color="gray" tag="a" :href="\App\Filament\Resources\Products\ProductResource::getUrl()">Kembali ke produk</x-filament::button>
        </div>
        <p style="margin-top: .75rem" wire:loading role="status">Memproses katalog, mohon tunggu…</p>
    </x-filament::section>
    @if ($preview)
        <x-filament::section heading="Pemetaan produk lama ke katalog baru">
            <p>Pilih sumber untuk menyalin foto, kategori, BPOM, harga, berat, varian, dan penawaran toko. Kosongkan untuk membuat produk draft. Setiap produk lama hanya dapat digunakan sekali.</p>
            <div style="display: grid; gap: 1rem; margin-top: 1rem">
                @foreach ($preview->products as $row)
                    <div wire:key="external-{{ $row['codename'] }}">
                        <label style="display: block; margin-bottom: .5rem; font-weight: 500" for="mapping-{{ $row['codename'] }}">{{ $row['codename'] }} — {{ $row['realname'] }}</label>
                        <x-filament::input.wrapper>
                            <x-filament::input.select id="mapping-{{ $row['codename'] }}" wire:model="mapping.{{ $row['codename'] }}">
                                <option value="">Tanpa pasangan — buat draft</option>
                                @foreach ($sources as $source)
                                    <option value="{{ $source->id }}">{{ $source->name }} ({{ $source->product_code }})</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </div>
                @endforeach
            </div>
            @error('mapping') <p role="alert" class="mt-3 text-danger-600">{{ $message }}</p> @enderror
        </x-filament::section>
        <x-filament::section heading="Penggantian permanen data pengujian">
            <p>Operasi ini menghapus permanen katalog lama, seluruh cart, bundle, penawaran toko, pesanan, dan data pembayaran pengujian. Produk dan penawaran yang dipetakan akan dibuat ulang. Akun, toko, alamat, kategori, dan gudang dipertahankan.</p>
            <dl style="display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: .5rem 1rem; margin-top: .75rem">
                <dt>Produk lama</dt><dd>{{ $counts['products'] }}</dd>
                <dt>Pesanan</dt><dd>{{ $counts['orders'] }}</dd>
                <dt>Cart</dt><dd>{{ $counts['carts'] }}</dd>
                <dt>Bundle</dt><dd>{{ $counts['product_bundles'] }}</dd>
                <dt>Pembayaran</dt><dd>{{ $counts['order_payments'] }}</dd>
            </dl>
            <p style="margin-top: .75rem">Backup database dan media disimpan sebelum reset. Preview berlaku satu jam; bila data berubah, ambil preview baru.</p>
            <label style="display: block; margin-top: 1rem; margin-bottom: .5rem" for="catalog-confirmation">Ketik RESET DATA PENGUJIAN untuk menjalankan penggantian</label>
            <x-filament::input.wrapper>
                <x-filament::input id="catalog-confirmation" wire:model="confirmation" autocomplete="off" />
            </x-filament::input.wrapper>
            @error('confirmation') <p role="alert" class="mt-2 text-danger-600">{{ $message }}</p> @enderror
            @error('previewId') <p role="alert" class="mt-2 text-danger-600">{{ $message }}</p> @enderror
            <div style="margin-top: 1rem">
                <x-filament::button color="danger" wire:click="replaceCatalog" wire:loading.attr="disabled" wire:target="syncProducts,loadPreview,replaceCatalog">Ganti katalog dan reset data pengujian</x-filament::button>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
