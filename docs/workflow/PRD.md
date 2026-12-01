# Sinkronisasi katalog Walatra

Spesifikasi disetujui pengguna 30 November 2026.

- Katalog berasal dari produk.list, kode eksternal terpisah dari identitas lokal.
- Preview pemetaan satu-ke-satu sebelum penggantian permanen katalog dan reset data transaksi pengujian. Salin foto, kategori, BPOM, varian, harga, berat, atribut, dan penawaran toko dari pasangan lama.
- Akun, toko, alamat, kategori, dan gudang dipertahankan. Bundle tidak dibangun ulang.
- Produk tanpa pasangan dibuat draft. Sinkronisasi rutin tidak menghapus produk atau menimpa data dagang.
- Seluruh gudang aktif menjadi kandidat. Pilih satu gudang terdekat yang memenuhi semua kebutuhan, agregasikan bundle/varian berdasarkan kode eksternal.
- Stok dicek saat preview dan order, bukan reservasi. Timeout 503, stok tidak cukup 409, pemetaan tidak lengkap 422.
- Uji pemetaan, reset, rollback/media, idempotensi, invalidasi token, otorisasi, dan perubahan stok.

## Perbaikan stok superadmin (WAL-002–WAL-006)

- Hubungkan produk lama lewat kode lokal yang identik dengan codename API, tanpa reset katalog, tanpa fuzzy matching dan tanpa perubahan harga/foto. Kode yang sudah dimiliki produk lain (termasuk arsip) tidak direbut.
- Validasi API stok aktif, gudang aktif, dan produk terhubung sebelum dispatch. Produk belum dipetakan dilaporkan; bila nol produk siap, proses ditolak.
- Run queued tanpa heartbeat selama 5 menit atau running selama 2 menit menjadi gagal dan dapat dicoba ulang. Dispatch awal dilindungi mutex; batch mengklaim status/offset secara atomik.
- Polling widget dan tabel dua detik; tampilkan arahan worker saat queued dan hasil parsial/gagal yang jujur.
- Uji tombol stok melalui Vibium dengan worker database queue nyata, bukan Queue::fake. Berikan perintah worker Redis dari root proyek.

## Pemetaan stok per varian (WAL-007, disetujui 1 Desember 2026)

Ketentuan ini menggantikan sinkronisasi rutin yang sebelumnya membuat produk draft dari API.

- Superadmin membuat produk dan varian lokal. API `produk.list` hanya memperbarui tabel referensi kode stok lokal, tanpa membuat produk/varian atau mengubah nama, harga, SKU, foto, kategori, dan order.
- Setiap varian memiliki kode stok opsional. Satu kode hanya dimiliki satu varian termasuk varian nonaktif/terhapus; pilihan terpakai disembunyikan dan kode sendiri dipertahankan saat edit. Validasi server dan constraint database mencegah duplikasi.
- Migrasi menyalin kode produk lama hanya bila tepat satu varian termasuk arsip. Pemetaan ambigu harus ditinjau, tidak dibagi rata atau ditebak. Produk tanpa pemetaan boleh disimpan, tetapi checkout stok ditolak 422.
- Checkout, bundle, pemeriksaan ulang order, dan snapshot gudang menggunakan kode varian; bundel mengagregasi kebutuhan varian yang sama. Kode induk lama tidak menjadi fallback.
- Endpoint pemeriksaan stok menerima `variant_id`; `product_code` lokal hanya diterima bila tepat satu varian aktif. Kombinasi kode induk dan ID varian yang tidak cocok ditolak.
- Referensi tersimpan tetap dapat dipakai saat API daftar produk tidak tersedia. Respons daftar yang invalid tidak mengganti data valid terakhir. Kode yang hilang dari respons valid diblokir untuk checkout.
- Penggantian/reset katalog pengujian lama tetap merupakan operasi terpisah dengan preview dan konfirmasi eksplisit; tidak dijalankan pada implementasi ini.
