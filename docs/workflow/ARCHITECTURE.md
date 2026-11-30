# Arsitektur

Tetap Laravel 12, Filament 5, Eloquent, queue, dan scheduler. external_product_code nullable unique dan metadata provider pada products. Client memvalidasi respons penuh sebelum mutasi.

Operasi reset khusus menggunakan snapshot preview tersimpan di server, validasi freshness, backup JSON dan media lokal privat, transaksi database, serta penguncian bersama request mutasi/job terkait. Media pasangan dipindahkan kepemilikannya secara transaksional tanpa menghapus file. Cleanup media tak terpakai hanya setelah commit.

Sinkronisasi rutin per jam idempotent menurut kode eksternal. Snapshot stok cross-product gudang aktif/produk aktif terhubung. Checkout tetap satu gudang, gratis ongkir, check_only dan nearest_available; mode legacy dipertahankan untuk kompatibilitas konfigurasi lama. Tidak mengubah konfigurasi rahasia atau melakukan reset database aktif secara otomatis.

Lease cache mengizinkan request normal bersamaan dan mempromosikan operasi reset ke akses eksklusif. Kepemilikan lease diverifikasi kembali setelah backup dan sebelum commit. Integrasi katalog aktif memaksa check_only/nearest_available meskipun env lama berbeda. Snapshot queue dibatasi 10 pasangan per job (timeout 45 detik) dengan progres kumulatif.

Pemulihan stok WAL-002–WAL-006: mapper kode identik untuk data lama, coordinator tunggal untuk preflight/mutex dispatch/expiry run, polling widget+tabel nyata, claim batch atomik, status partial/failed untuk hasil provider, worker queue terpisah dalam uji Vibium. Tidak mengaktifkan flag master produk atau mengubah kebijakan checkout saat hanya memetakan kode stok lama.
