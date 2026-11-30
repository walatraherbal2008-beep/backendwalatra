# Perbaikan sinkronisasi stok superadmin — 30 November 2026

Backlog WAL-002 sampai WAL-006 diselesaikan sesuai PRD dan dependensinya.

## Hasil implementasi

- WAL-002: mapper kode lokal identik ke codename provider, idempotent, tanpa reset dan tanpa duplikasi. Konflik termasuk produk arsip tidak direbut. CLI products:map-stock-codes dan tombol panel tersedia. Pengujian mencakup API invalid, konflik, serta pemeliharaan harga/nama dan flag checkout.
- WAL-003: coordinator memvalidasi prasyarat sebelum dispatch; mutex mencegah run aktif ganda. Run queued tanpa progres 5 menit/running 2 menit dapat dipulihkan sebagai failed. Batch mengklaim status+offset atomik, menyegarkan instance model setelah claim, dan mengabaikan run terminal. Job kosong gagal, hasil seluruhnya gagal berstatus failed, sebagian gagal berstatus partial.
- WAL-004: widget serta tabel polling dua detik, event pembaruan setelah aksi, arahan worker saat queued, jumlah kandidat dan kode belum dipetakan. Widget dan aksi ditolak untuk pengguna non-superadmin. Progres terlihat otomatis tanpa reload pada uji browser.
- WAL-005: Vibium memakai queue database dan proses worker PHP nyata di fixture terisolasi. Dua batch menyelesaikan 12 pasangan dengan 12 berhasil, 0 gagal, 12 snapshot, serta antrean kosong. Perintah worker Redis dan persiapan kode dicatat pada panduan API.
- WAL-006: seluruh acceptance diuji dan backlog ditutup.

## Verifikasi akhir

`app-work check .` exit 0, fingerprint stabil: `.app-work/runs/20261130-134146-mt7wjx0k/`.

| Gate | Hasil |
|---|---|
| php artisan test --compact | 525 passed, 3726 assertions |
| vendor/bin/pint --test --dirty | passed |
| Browser katalog | passed |
| Concurrency PostgreSQL | checkout 2 tests / 103 assertions; payment 1 test / 17 assertions; passed |
| Vibium stok + worker nyata | passed, 12/12 pasangan dalam 2 batch |
| git diff --check | exit 0 |

[Hasil Vibium](stock-vibium/results.json), [desktop](stock-vibium/completed-desktop.png), [mobile](stock-vibium/completed-mobile.png), [perintah CLI](stock-vibium/commands.json). Worker log tersedia lokal di stock-vibium/worker.log (diabaikan Git).

Codebase Memory: list_projects/index_status, graph search/trace, coverage dengan source fallback, dan detect_changes setelah edit telah digunakan. File baru terindeks dan source diverifikasi.

## Verifikasi operasional pada database proyek

- products:map-stock-codes berhasil memetakan 23 produk aktif; SPJ tidak ada dalam daftar API dan tetap belum dipetakan. Jumlah produk tetap 24, gudang aktif 37. Tidak ada reset katalog atau perubahan .env/flag checkout.
- Satu pemeriksaan live pada gudang 5504027954349, external_product_code QNC: checked=1, succeeded=1, failed=0; snapshot succeeded dengan jumlah 393 pada waktu pengujian. Jumlah dapat berubah; bukan reservasi stok.
- Antrean Redis proyek kosong pada pemeriksaan akhir. Tidak ada daemon worker permanen baru yang dijalankan oleh pekerjaan ini. Jalankan worker dari root repository, kemudian gunakan tombol Sinkronisasi stok untuk seluruh pasangan.
- Respons API pada tes browser dimock; uji live satu pasangan dilakukan terpisah. Database PostgreSQL concurrency, SQLite/browser, cache, dan worker fixture terisolasi.

## Perintah operasional

```bash
cd /home/popes/Project/backendwalatra-remote
php artisan queue:work redis --queue=otp,payments,default --sleep=1 --tries=3 --timeout=60
```

Biarkan terminal hidup; job stok berada di default. Untuk layanan permanen gunakan pengelola proses atau Horizon proyek ini. [Panduan lengkap](../../api/external-product-catalog.md).
