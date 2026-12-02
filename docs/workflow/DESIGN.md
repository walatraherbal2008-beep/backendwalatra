# Desain

Gunakan komponen dan warna Filament proyek. Halaman produk superadmin mempunyai aksi sinkronisasi biasa dan halaman preview penggantian. Preview menampilkan kode/nama API, pasangan produk lokal yang dapat dicari, status tanpa pasangan, jumlah data reset, serta dampak reset eksplisit. Loading, error inline, tombol kembali, dan hasil operasi terlihat. Data preview otoritatif di server, bukan state Livewire dari browser.

Panel Stok Gudang menampilkan jumlah produk siap/belum dipetakan dan gudang aktif, tombol Hubungkan kode produk, instruksi worker saat queued, status parsial, serta polling dua detik pada widget dan tabel. Gunakan notifikasi inline Filament dan teks status untuk menghindari ketergantungan warna.

## WAL-007: penempatan pemetaan stok

Form produk mengelola identitas lokal. Form Tambah/Edit Varian memiliki dropdown “Kode stok API gudang” dengan kode dan nama referensi API. Helper menjelaskan bahwa pemetaan hanya menghubungkan stok. Kode terpakai disembunyikan, kode sendiri tetap tampil saat edit, kondisi referensi kosong dan semua kode terpakai memiliki pesan terpisah. Draft/varian tanpa kode boleh disimpan.

Tabel varian menampilkan kode stok API. Panel stok menampilkan produk, varian, SKU, kode stok, dan jumlah per gudang/varian. Kesiapan dan hasil pemetaan memakai istilah varian. Aksi sinkronisasi direktori menjelaskan pembaruan referensi lokal, bukan pembuatan produk.

## WAL-008: kontrak frontend katalog

API menyediakan availability.status dan label untuk Tersedia, Habis, atau Perlu cek stok. Frontend dapat memakai can_purchase untuk tombol pembelian dan checked_at untuk waktu observasi. requires_checkout_check selalu true: badge bukan jaminan stok untuk alamat/jumlah pembelian. Field lama, format gambar dan identitas lokal tetap tersedia. Implementasi ini mengubah backend API; penempatan badge/tombol pada aplikasi frontend merupakan pekerjaan terpisah.
