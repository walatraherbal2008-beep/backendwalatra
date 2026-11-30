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
