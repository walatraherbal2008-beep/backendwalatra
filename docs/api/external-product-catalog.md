# Katalog produk API Walatra

Backend menyimpan referensi kode stok dari `GET https://originalwalatraherbal.com/index.php?procs=produk.list`.
Respons harus memiliki `error` kosong/null dan daftar tidak kosong berisi `codename`, `realname`, dan boolean `data_present`. Respons rusak, daftar kosong, kode duplikat, atau kegagalan transport membatalkan sinkronisasi tanpa mengubah katalog.

## Aktivasi

1. Jalankan `php artisan migrate` untuk menambahkan referensi lokal, kode stok varian, dan identitas varian pada snapshot.
2. Aktifkan `PRODUCT_DIRECTORY_ENABLED=true` dan `WAREHOUSE_REMAINING_STOCK_ENABLED=true`. Pastikan direktori gudang sudah disinkronkan dan koordinat gudang tersedia. Aktifkan gratis ongkir (`FREE_SHIPPING_ENABLED=true`), sesuai batas alur checkout terdekat yang sudah ada.
3. Gunakan cache bersama (database/Redis; file hanya untuk satu host) dan worker queue. Seluruh instance web dan worker harus memakai cache yang sama. Muat ulang konfigurasi dan worker sesuai prosedur deployment proyek.
4. Buka **Superadmin → Produk → Katalog Walatra**. Gunakan **Sinkronisasi rutin** untuk memperbarui referensi lokal. Buat produk dan varian secara manual; pilih **Kode stok API gudang** pada form varian. Penggantian data pengujian lama adalah operasi terpisah dengan preview dan konfirmasi eksplisit.

Ketika integrasi katalog aktif, checkout selalu memakai `check_only` dan `nearest_available`, walaupun konfigurasi stok lama masih `unlimited` atau pilihan gudang `legacy`. Pembayaran manual/Midtrans tetap mengikuti konfigurasi pembayaran. Request stok tidak mereservasi barang.

Browser dan pengujian migrasi memakai database sementara. Migrasi hanya menyalin pemetaan lama yang tidak ambigu; tidak melakukan reset data aplikasi.

## Identitas dan sinkronisasi

- `product_code` dan SKU varian tetap identitas lokal. `product_variants.external_product_code` adalah `codename` API, unik per varian termasuk arsip, dan mengacu ke `external_stock_products.code`.
- Sinkronisasi rutin hanya memperbarui referensi `external_stock_products`. Tidak membuat produk/varian atau menimpa data dagang. Referensi tersimpan dapat digunakan tanpa membaca API saat form dibuka.
- Kode yang tidak muncul dalam respons valid ditandai `is_listed=false`; checkout/cek stok ditolak 422. Respons invalid tidak mengubah referensi valid terakhir.
- Kode produk lama otomatis dipindahkan hanya untuk produk dengan tepat satu varian termasuk arsip. Banyak varian memerlukan pemetaan manual. Kolom eksternal pada products menjadi jejak lama, tidak dipakai sebagai fallback.
- `data_present` disimpan sebagai metadata, bukan indikator stok atau bukti bahwa barang tersedia pada semua gudang.
- Scheduler menjalankan `products:sync-external` setiap jam. Perintah yang sama tersedia untuk sinkronisasi manual. Tidak ada reset otomatis pada scheduler.

## Penggantian permanen data pengujian

Preview menyimpan respons provider dan fingerprint data sumber di server, berlaku satu jam, dan terikat pada superadmin pembuatnya. Perubahan data sumber mengharuskan preview baru. Pemetaan satu-ke-satu dapat dikoreksi sebelum eksekusi; pasangan berdasarkan kode didahulukan, lalu nama yang dinormalisasi. Baris tanpa pasangan menghasilkan draft.

Eksekusi memerlukan teks `RESET DATA PENGUJIAN`. Operasi ini menghapus permanen seluruh produk/varian lama (termasuk terhapus lunak), cart, bundle, penawaran, pesanan, pembayaran, notifikasi/log komunikasi pembayaran, snapshot stok dan riwayat proses sinkronisasi stok. Akun, toko, alamat, kategori, master gudang, audit request, dan log integrasi eksternal dipertahankan. Tidak ada pembatalan/penghapusan transaksi pada layanan eksternal.

Data pelengkap produk yang dipetakan disalin ke produk baru: kategori, BPOM, varian, harga, berat, atribut, foto, dan penawaran toko beserta deskripsinya. Produk lengkap yang sebelumnya aktif dapat aktif kembali; penawaran hanya aktif bila produk dan toko aktif. Bundle tidak dibuat ulang. Identitas produk, varian, dan penawaran baru berbeda; client perlu memuat ulang katalog dan membuat cart/preview baru.

Backup berada di disk privat `local`, pada `catalog-backups/<preview-id>/<attempt-id>/`, berisi `database.json` dan salinan media. Jalur backup tercatat pada preview. Media pasangan dipindah kepemilikannya di dalam transaksi; file sumber tidak dihapus sebelum commit. Kegagalan transaksi memulihkan data dan kepemilikan media. Bila backup gagal atau file sumber hilang, reset tidak dimulai. Backup dipertahankan untuk pemulihan manual; folder ini bukan aset publik.

Mutasi HTTP dan job terkait memakai lease cache bersama; request normal dapat berjalan bersamaan. Penggantian membutuhkan akses eksklusif dan menolak eksekusi saat request/job lain masih berjalan. Request baru selama penggantian menerima 503 dan dapat dicoba ulang. Lease maksimum 15 menit; operasikan reset dalam batas ini dan hentikan proses administrasi langsung/SQL lain selama reset. Perintah SQL atau seeder di luar aplikasi tidak mengikuti lease ini.

## Stok dan checkout

Snapshot monitoring mencakup seluruh pasangan gudang aktif/terdaftar dan varian aktif pada produk aktif yang terhubung serta masih terdaftar di provider. Queue mengerjakan maksimal 10 pasangan per job, memperbarui progres, lalu melanjutkan batch berikutnya agar tidak melampaui timeout worker. Scheduler `warehouses:sync-stock` memasukkan proses ke queue bila queue asinkron tersedia; dengan driver `sync`, perintah CLI memeriksa langsung.

Checkout memeriksa seluruh gudang aktif/terdaftar yang koordinatnya valid, mulai dari jarak terdekat ke alamat customer. Penetapan gudang manual per varian tidak membatasi kandidat alur baru. Satu gudang harus memenuhi seluruh item; satu pesanan tidak dipecah. Varian dan komponen bundle digabung berdasarkan kode eksternal induknya; satu unit varian dihitung satu unit stok.

Provider menerima `POST` multipart ke `?procs=gudang.stok.sisa`:

```text
code=<kode gudang>
produk=<external_product_code, misalnya QNC>
```

Nilai `data.jumlah` disimpan sebagai `reported_quantity`; `available_quantity` minimum nol. Preview dan pembuatan order memeriksa stok langsung, bukan mengandalkan snapshot monitoring. Perubahan pemetaan kode/gudang/kebutuhan menginvalidasi token preview. Idempotent retry order yang sudah berhasil tetap mengembalikan order semula.

Endpoint `POST /api/v1/warehouses/{code}/stock` menerima ID varian lokal:

```json
{"variant_id":123,"quantity":2}
```

Request lama dengan `product_code` tetap diterima bila produk memiliki tepat satu varian aktif. Jika ada beberapa varian, kirim `variant_id`; backend mengembalikan 422 daripada memilih varian secara acak. Jika kedua identitas dikirim, varian harus milik produk tersebut.

Respons memuat `product_code`, `variant_id`, `sku`, dan `external_product_code`. Item `stock_check` pada checkout/order memuat kode lokal dan eksternal. Checkout mengagregasi varian biasa dan komponen bundle berdasarkan kode stok masing-masing varian. Perubahan kode membatalkan token checkout dan cache stok varian; hasil request stok lama yang masih berjalan tidak boleh menimpa hasil pemetaan baru.

Varian belum dipetakan atau kode tidak terdaftar menghasilkan 422; tidak ada gudang cukup stok menghasilkan 409; provider tidak tersedia atau batas keseluruhan pemeriksaan 15 detik habis menghasilkan 503.

## Verifikasi

```bash
PRODUCT_DIRECTORY_ENABLED=false php artisan test --compact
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

Alternatif panel: **Superadmin → Stok Gudang → Hubungkan kode varian → Sinkronisasi stok**. Mapper hanya menggunakan kode produk lama atau `product_code` yang identik dengan `codename` API, dan hanya bila produk memiliki tepat satu varian dan melaporkan kode tak cocok/konflik. Operasi persiapan stok dapat membaca daftar produk walaupun `PRODUCT_DIRECTORY_ENABLED=false`; flag itu tidak diubah sehingga kebijakan checkout tidak ikut berubah. Kode yang sudah dipakai varian lain, termasuk arsip, tidak direbut. API rusak membatalkan pemetaan.

Panel memvalidasi API stok aktif, gudang aktif, varian terhubung, dan driver queue asinkron sebelum membuat run. Run `queued` tanpa progres 5 menit atau `running` tanpa progres 2 menit ditandai gagal sehingga bisa dicoba ulang. Batch lama yang run-nya sudah gagal diabaikan. Tombol awal memakai mutex dan batch mengklaim status/offset secara atomik.

Widget serta tabel memuat ulang setiap 2 detik. Status `partial` berarti sebagian pasangan gagal; `failed` digunakan bila seluruh pemeriksaan gagal. Nol kandidat tidak lagi ditampilkan sebagai selesai sukses. Varian belum dipetakan dilaporkan pada widget dan dilewati; pemetaan manual diperlukan untuk kode yang tidak tersedia di provider.

Tes worker nyata dengan Vibium:

```bash
python3 tests/browser/stock-sync-vibium.py --output docs/workflow/evidence/stock-vibium
```

Tes memakai database queue SQLite, worker PHP terpisah, 12 gudang, dan respons API mock. Dua batch harus selesai dan hasil muncul melalui polling tanpa reload browser. Database aplikasi tidak digunakan oleh tes.

## Kelayakan dan ketersediaan katalog (WAL-008)

Endpoint `/catalog`, `/catalog/products`, `/catalog/products/{slug}`, `/catalog/bundles`, dan `/catalog/bundles/{slug}` menambahkan `availability`. Produk detail/list juga mengirim field tersebut di `variants[]`; komponen bundle menyertakannya pada `variant`. Semua path memakai awalan `/api/v1`.

```json
{
  "availability": {
    "status": "available",
    "label": "Tersedia",
    "can_purchase": true,
    "checked_at": "2026-12-02T15:00:00+07:00",
    "source": "warehouse_snapshot",
    "scope": "eligible_warehouses",
    "requires_checkout_check": true
  }
}
```

| status | label | can_purchase | Perilaku frontend yang disarankan |
|---|---|---|---|
| `available` | Tersedia | true | Izinkan memilih varian lalu validasi checkout |
| `out_of_stock` | Habis | false | Tetap tampilkan; nonaktifkan pembelian |
| `unknown` | Perlu cek stok | false | Periksa stok langsung sebelum pembelian |

`checked_at` dapat null jika belum ada observasi; bila observasi lama masih tersimpan, timestamp dapat menunjukkan waktu lama tersebut. Default usia maksimum snapshot adalah 7200 detik; konfigurasi `CATALOG_STOCK_SNAPSHOT_MAX_AGE_SECONDS` mengaturnya. Kegagalan, snapshot kedaluwarsa, tanggal masa depan, kode berbeda atau tidak ada data tidak dianggap stok nol. API katalog tidak memanggil provider saat dibaca.

Status varian berlaku untuk minimal satu unit pada gudang aktif/terdaftar dengan koordinat valid. Produk tersedia bila setidaknya satu varian tersedia. Bundle memerlukan kuantitas seluruh komponen dalam satu gudang; stok di gudang berbeda tidak digabung. Alamat pembeli dan jumlah yang diminta tetap diperiksa saat preview dan order. `can_purchase` adalah petunjuk dari snapshot, bukan reservasi atau jaminan transaksi.

Etalase tampil jika toko dan produk aktif/layak, kategori aktif, gambar etalase atau gambar master tersedia, serta ada varian aktif berharga positif dengan pemetaan API valid. Kode yang sudah tidak terdaftar dan varian tanpa kode tidak ikut ditampilkan atau menentukan harga katalog. Produk yang tidak memiliki etalase layak menghasilkan 404 pada detail. Bundle mengikuti kelayakan seluruh komponen serta gambar etalase atau fallback master komponen pertama.

Perubahan ini mempertahankan field lama tetapi **memperketat visibilitas**. Produk lama/hasil seeder yang belum punya gambar atau pemetaan tidak otomatis dihapus: datanya tetap ada di admin, namun ditahan dari katalog publik. `product_count` kategori mengikuti kelayakan yang sama dan tetap menghitung produk habis/unknown. API kategori tidak berubah bentuk. Pembacaan katalog tidak mengubah data admin, pesanan atau pembayaran.

Waktu `checked_at` untuk status available berasal dari observasi segar pada gudang yang memenuhi kebutuhan; observasi kedaluwarsa dari gudang lain tidak membuat timestamp tersebut tampak lama. Untuk unknown, timestamp yang ada hanya riwayat observasi terakhir dan bukan bukti stok saat ini.
