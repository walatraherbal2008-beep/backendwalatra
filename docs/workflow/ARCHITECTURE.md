# Arsitektur

Tetap Laravel 12, Filament 5, Eloquent, queue, dan scheduler. external_product_code nullable unique dan metadata provider pada products. Client memvalidasi respons penuh sebelum mutasi.

Operasi reset khusus menggunakan snapshot preview tersimpan di server, validasi freshness, backup JSON dan media lokal privat, transaksi database, serta penguncian bersama request mutasi/job terkait. Media pasangan dipindahkan kepemilikannya secara transaksional tanpa menghapus file. Cleanup media tak terpakai hanya setelah commit.

Sinkronisasi rutin per jam idempotent menurut kode eksternal. Snapshot stok cross-product gudang aktif/produk aktif terhubung. Checkout tetap satu gudang, gratis ongkir, check_only dan nearest_available; mode legacy dipertahankan untuk kompatibilitas konfigurasi lama. Tidak mengubah konfigurasi rahasia atau melakukan reset database aktif secara otomatis.

Lease cache mengizinkan request normal bersamaan dan mempromosikan operasi reset ke akses eksklusif. Kepemilikan lease diverifikasi kembali setelah backup dan sebelum commit. Integrasi katalog aktif memaksa check_only/nearest_available meskipun env lama berbeda. Snapshot queue dibatasi 10 pasangan per job (timeout 45 detik) dengan progres kumulatif.

Pemulihan stok WAL-002–WAL-006: mapper kode identik untuk data lama, coordinator tunggal untuk preflight/mutex dispatch/expiry run, polling widget+tabel nyata, claim batch atomik, status partial/failed untuk hasil provider, worker queue terpisah dalam uji Vibium. Tidak mengaktifkan flag master produk atau mengubah kebijakan checkout saat hanya memetakan kode stok lama.

## WAL-007: referensi stok dan pemetaan varian

`external_stock_products` menyimpan code unik, nama API, is_listed, data_present, dan synced_at. `product_variants.external_product_code` nullable, unik global, dan memiliki foreign key ke referensi. Kolom eksternal pada products dipertahankan sebagai jejak migrasi; seluruh keputusan stok memakai varian. Sinkronisasi direktori menggunakan respons tervalidasi dan transaksi; tidak menulis produk/varian.

Snapshot memiliki product_variant_id dan external_product_code yang diperiksa, unik per gudang/varian. Perubahan pemetaan membatalkan kuantitas snapshot; hasil provider yang kembali setelah pemetaan berubah dibuang setelah pengecekan dengan row lock. Snapshot ambigu lama tetap disimpan dengan kuantitas invalid dan tidak ditampilkan sebagai stok varian. Perhitungan kesiapan menghitung varian aktif pada produk aktif dan kode yang masih terdaftar.

Migrasi tidak mengubah ID/nama/SKU/harga atau riwayat order. Rollback skema menghapus cache snapshot yang dapat dibangun ulang; backup database diperlukan untuk mempertahankan pemetaan baru jika melakukan rollback. Worker harus dimulai ulang setelah deploy.
