# Input produk, dropdown kode API, dan hubungan stok

Tanggal: 1 Desember 2026 (Asia/Jakarta).

## Implementasi dropdown

- Form tambah menyembunyikan kode yang digunakan produk lain, termasuk draft, nonaktif, dan terhapus lunak.
- Form edit mempertahankan kode produk sendiri; kode milik produk lain disembunyikan.
- API gagal/nonaktif tidak menawarkan kode produk lain sebagai fallback. Kode saat ini tetap tampil agar data produk bisa diedit.
- Pesan khusus ditampilkan ketika daftar gagal dimuat atau semua kode sudah digunakan. Field tetap opsional.
- Validasi unique dan indeks database dipertahankan. Pelanggaran indeks kode setelah validasi diterjemahkan menjadi error pada field saat create/edit; konflik indeks lain tidak disamarkan.

## Verifikasi input sampai order

Tes integrasi baru membuat produk lewat form superadmin dengan kode PFT, menghubungkan varian, menyiapkan kategori dan listing, memasukkan varian ke cart, membuat preview, lalu membuat order. Request stok menggunakan produk=PFT, hasil stock_check order menyimpan external_product_code=PFT. Provider dimock, pembayaran manual pada fixture, dan database pengujian terisolasi.

Panel admin toko membuat listing dari master produk yang sudah ada. Kode API pada master ditentukan superadmin. SKU varian lokal tidak dikirim ke API sisa stok: varian -> produk master -> external_product_code -> body produk. Seluruh varian satu produk berbagi kode stok induknya; pemetaan eksternal per varian belum tersedia.

Pemeriksaan baca-saja database proyek: 24 produk aktif, 23 terhubung, SPJ belum terhubung. Seluruh produk aktif memiliki varian aktif dan tidak ditemukan produk aktif dengan beberapa varian. Tes tidak mengubah data aplikasi atau membuat order pada provider asli.

## Bukti pemeriksaan

- `PRODUCT_DIRECTORY_ENABLED=false php artisan test --compact tests/Feature/Filament/WarehouseProductCodeOptionsTest.php`: 9 passed, 67 assertions. Tes baru mengaktifkan flag di fixture-nya; flag command dipakai mengisolasi tes legacy dari .env aplikasi.
- `PRODUCT_DIRECTORY_ENABLED=false php artisan test --compact`: 534 passed, 3793 assertions.
- `python3 tests/browser/product-code-options-vibium.py --output docs/workflow/evidence/product-code-options-vibium`: PASS melalui Vibium CLI, termasuk pencarian, klik pilihan tersedia, penyimpanan produk, kondisi semua kode terpakai, serta retensi pilihan saat edit. API dan database fixture terisolasi.
- `vendor/bin/pint --test --dirty`: passed.
- `git diff --check`: exit 0.
- Codebase Memory: graph search/trace, coverage file bukti, dan detect_changes setelah perubahan telah dijalankan.

[Hasil browser](product-code-options-vibium/results.json), [kode tersedia](product-code-options-vibium/available-code.png), [semua kode terpakai](product-code-options-vibium/all-codes-used.png), [kode sendiri saat edit](product-code-options-vibium/edit-current-code.png).
