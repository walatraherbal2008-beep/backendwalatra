# Katalog produk API Walatra

Backend mengambil master dari `GET https://originalwalatraherbal.com/index.php?procs=produk.list`.
Respons harus memiliki `error` kosong/null dan daftar tidak kosong berisi `codename`, `realname`, dan boolean `data_present`. Respons rusak, daftar kosong, kode duplikat, atau kegagalan transport membatalkan sinkronisasi tanpa mengubah katalog.

## Aktivasi

1. Jalankan `php artisan migrate` untuk menambahkan kode eksternal dan tabel preview penggantian.
2. Aktifkan `PRODUCT_DIRECTORY_ENABLED=true` dan `WAREHOUSE_REMAINING_STOCK_ENABLED=true`. Pastikan direktori gudang sudah disinkronkan dan koordinat gudang tersedia. Aktifkan gratis ongkir (`FREE_SHIPPING_ENABLED=true`), sesuai batas alur checkout terdekat yang sudah ada.
3. Gunakan cache bersama (database/Redis; file hanya untuk satu host) dan worker queue. Seluruh instance web dan worker harus memakai cache yang sama. Muat ulang konfigurasi dan worker sesuai prosedur deployment proyek.
4. Buka **Superadmin → Produk → Katalog Walatra**. Untuk mengganti data pengujian, pilih **Ambil preview penggantian**, tinjau pasangan, lalu jalankan penggantian. Untuk pemeliharaan selanjutnya, gunakan **Sinkronisasi rutin**.

Ketika integrasi katalog aktif, checkout selalu memakai `check_only` dan `nearest_available`, walaupun konfigurasi stok lama masih `unlimited` atau pilihan gudang `legacy`. Pembayaran manual/Midtrans tetap mengikuti konfigurasi pembayaran. Request stok tidak mereservasi barang.

Belum dilakukan migrasi, perubahan `.env`, maupun reset pada database aplikasi oleh implementasi ini. Penggantian di browser test hanya memakai database sementara.

## Identitas dan sinkronisasi

- `product_code` tetap kode lokal. `external_product_code` adalah `codename` API dan unik per produk, termasuk produk terhapus lunak.
- Produk baru dari sinkronisasi rutin menjadi draft; admin melengkapi kategori, foto, harga, dan varian sebelum aktivasi.
- Sinkronisasi berikutnya memperbarui metadata provider, tidak menimpa nama lokal, harga, foto, kategori, atau varian. Produk yang tidak lagi muncul ditandai `external_is_listed=false`; checkout/cek stoknya ditolak.
- `data_present` disimpan sebagai metadata, bukan indikator stok atau bukti bahwa barang tersedia pada semua gudang.
- Scheduler menjalankan `products:sync-external` setiap jam. Perintah yang sama tersedia untuk sinkronisasi manual. Tidak ada reset otomatis pada scheduler.

## Penggantian permanen data pengujian

Preview menyimpan respons provider dan fingerprint data sumber di server, berlaku satu jam, dan terikat pada superadmin pembuatnya. Perubahan data sumber mengharuskan preview baru. Pemetaan satu-ke-satu dapat dikoreksi sebelum eksekusi; pasangan berdasarkan kode didahulukan, lalu nama yang dinormalisasi. Baris tanpa pasangan menghasilkan draft.

Eksekusi memerlukan teks `RESET DATA PENGUJIAN`. Operasi ini menghapus permanen seluruh produk/varian lama (termasuk terhapus lunak), cart, bundle, penawaran, pesanan, pembayaran, notifikasi/log komunikasi pembayaran, snapshot stok dan riwayat proses sinkronisasi stok. Akun, toko, alamat, kategori, master gudang, audit request, dan log integrasi eksternal dipertahankan. Tidak ada pembatalan/penghapusan transaksi pada layanan eksternal.

Data pelengkap produk yang dipetakan disalin ke produk baru: kategori, BPOM, varian, harga, berat, atribut, foto, dan penawaran toko beserta deskripsinya. Produk lengkap yang sebelumnya aktif dapat aktif kembali; penawaran hanya aktif bila produk dan toko aktif. Bundle tidak dibuat ulang. Identitas produk, varian, dan penawaran baru berbeda; client perlu memuat ulang katalog dan membuat cart/preview baru.

Backup berada di disk privat `local`, pada `catalog-backups/<preview-id>/<attempt-id>/`, berisi `database.json` dan salinan media. Jalur backup tercatat pada preview. Media pasangan dipindah kepemilikannya di dalam transaksi; file sumber tidak dihapus sebelum commit. Kegagalan transaksi memulihkan data dan kepemilikan media. Bila backup gagal atau file sumber hilang, reset tidak dimulai. Backup dipertahankan untuk pemulihan manual; folder ini bukan aset publik.

Mutasi HTTP dan job terkait memakai lease cache bersama; request normal dapat berjalan bersamaan. Penggantian membutuhkan akses eksklusif dan menolak eksekusi saat request/job lain masih berjalan. Request baru selama penggantian menerima 503 dan dapat dicoba ulang. Lease maksimum 15 menit; operasikan reset dalam batas ini dan hentikan proses administrasi langsung/SQL lain selama reset. Perintah SQL atau seeder di luar aplikasi tidak mengikuti lease ini.

## Stok dan checkout

Snapshot monitoring mencakup seluruh pasangan gudang aktif/terdaftar dan produk aktif yang terhubung serta masih terdaftar di provider. Queue mengerjakan maksimal 10 pasangan per job, memperbarui progres, lalu melanjutkan batch berikutnya agar tidak melampaui timeout worker. Scheduler `warehouses:sync-stock` memasukkan proses ke queue bila queue asinkron tersedia; dengan driver `sync`, perintah CLI memeriksa langsung.

Checkout memeriksa seluruh gudang aktif/terdaftar yang koordinatnya valid, mulai dari jarak terdekat ke alamat customer. Penetapan gudang manual per varian tidak membatasi kandidat alur baru. Satu gudang harus memenuhi seluruh item; satu pesanan tidak dipecah. Varian dan komponen bundle digabung berdasarkan kode eksternal induknya; satu unit varian dihitung satu unit stok.

Provider menerima `POST` multipart ke `?procs=gudang.stok.sisa`:

```text
code=<kode gudang>
produk=<external_product_code, misalnya QNC>
```

Nilai `data.jumlah` disimpan sebagai `reported_quantity`; `available_quantity` minimum nol. Preview dan pembuatan order memeriksa stok langsung, bukan mengandalkan snapshot monitoring. Perubahan pemetaan kode/gudang/kebutuhan menginvalidasi token preview. Idempotent retry order yang sudah berhasil tetap mengembalikan order semula.

Endpoint `POST /api/v1/warehouses/{code}/stock` tetap menerima kode lokal:

```json
{"product_code":"PRD-WAL-XXXXXXXX","quantity":2}
```

Respons mempertahankan `product_code` dan menambahkan `external_product_code`. Item `stock_check` pada checkout/order juga memuat kedua kode. Produk belum dipetakan atau tidak terdaftar menghasilkan 422; tidak ada gudang cukup stok menghasilkan 409; provider tidak tersedia atau batas keseluruhan pemeriksaan 15 detik habis menghasilkan 503.

## Verifikasi

```bash
php artisan test --compact
vendor/bin/pint --test --dirty
python3 tests/browser/catalog-sync.py
php tests/Integration/run-concurrency.php
```

Browser test menyiapkan SQLite, session, cache, dan backup dalam direktori sementara; respons API dimock. Bukti screenshot dan hasil default disimpan di `/tmp/walatra-catalog-browser-evidence`. Runner concurrency membuat dan menghapus database PostgreSQL sementara dengan prefix khusus, menggunakan kredensial PostgreSQL dari `.env` tanpa mencetaknya. Akun database harus memiliki hak membuat database.

## Pemulihan sinkronisasi stok superadmin

Dari root repository, perintah worker yang sesuai dengan konfigurasi Redis proyek ini:

```bash
cd /home/popes/Project/backendwalatra-remote
php artisan queue:work redis --queue=otp,payments,default --sleep=1 --tries=3 --timeout=60
```

Job stok masuk ke queue `default`; `otp` dan `payments` ikut diproses agar layanan lain tetap berjalan. Timeout job stok 45 detik, lebih kecil daripada timeout worker 60 detik dan `retry_after` Redis 360 detik. Jalankan di terminal tersendiri dan biarkan tetap hidup. Untuk layanan permanen gunakan Supervisor/systemd sesuai panduan deployment, atau jalankan `php artisan horizon` dari root proyek ini dengan konfigurasi Horizon proyek ini. Horizon proyek lain bukan worker Walatra. Setelah mengganti kode, restart worker agar memuat kelas baru.

Persiapan kode stok produk lama (tanpa menghapus katalog, tanpa membuat duplikat):

```bash
php artisan products:map-stock-codes
php artisan warehouses:sync-stock
```

Alternatif panel: **Superadmin → Stok Gudang → Hubungkan kode produk → Sinkronisasi stok**. Mapper hanya menggunakan pasangan `product_code` yang identik dengan `codename` API dan melaporkan kode tak cocok/konflik. Operasi persiapan stok dapat membaca daftar produk walaupun `PRODUCT_DIRECTORY_ENABLED=false`; flag itu tidak diubah sehingga kebijakan checkout tidak ikut berubah. Kode yang sudah dipakai produk lain, termasuk arsip, tidak direbut. API rusak membatalkan pemetaan.

Panel memvalidasi API stok aktif, gudang aktif, produk terhubung, dan driver queue asinkron sebelum membuat run. Run `queued` tanpa progres 5 menit atau `running` tanpa progres 2 menit ditandai gagal sehingga bisa dicoba ulang. Batch lama yang run-nya sudah gagal diabaikan. Tombol awal memakai mutex dan batch mengklaim status/offset secara atomik.

Widget serta tabel memuat ulang setiap 2 detik. Status `partial` berarti sebagian pasangan gagal; `failed` digunakan bila seluruh pemeriksaan gagal. Nol kandidat tidak lagi ditampilkan sebagai selesai sukses. Produk belum dipetakan dilaporkan pada widget dan dilewati; pemetaan manual diperlukan untuk kode yang tidak tersedia di provider.

Tes worker nyata dengan Vibium:

```bash
python3 tests/browser/stock-sync-vibium.py --output docs/workflow/evidence/stock-vibium
```

Tes memakai database queue SQLite, worker PHP terpisah, 12 gudang, dan respons API mock. Dua batch harus selesai dan hasil muncul melalui polling tanpa reload browser. Database aplikasi tidak digunakan oleh tes.
