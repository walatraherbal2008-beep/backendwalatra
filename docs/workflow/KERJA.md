# Mengatur proyek ini

Pusat pengaturan: [PROJECT.json](PROJECT.json).
Isi kebutuhan di PRD.md, keputusan teknis di ARCHITECTURE.md, dan arah UI di DESIGN.md.
Jika dokumen proyek sudah ada, ubah pemetaan `documents` agar menunjuk sumber tersebut.

## Mulai

1. Sepakati dokumen dan pecah fitur menjadi tugas kecil dengan acceptance yang terukur.
2. Isi `checks` dengan perintah asli proyek, misalnya
   `{ "name": "test", "argv": ["npm", "test"], "timeout_seconds": 300 }`
   untuk proyek Node yang memiliki script test. Tambahkan lint/typecheck/build
   dan pemeriksaan lainnya jika berlaku. Jangan gunakan contoh npm untuk semua stack.
3. Ubah `spec_status` dari `draft` menjadi `ready` setelah dokumen disepakati.
4. Dari root proyek jalankan:

```bash
app-work doctor
app-work status
app-work run --dry-run
app-work run
```

Atau di percakapan Codex:

> Gunakan $app-development-workflow. Baca dokumen proyek, lanjutkan tugas yang siap,
> dan simpan hasil verifikasi serta progres pada setiap tugas.

## Menambah tugas

Tambahkan objek pada array `tasks` di PROJECT.json:

```json
{
  "id": "TASK-002",
  "title": "Judul fitur berdasarkan kebutuhan",
  "status": "pending",
  "depends_on": ["TASK-001"],
  "acceptance": ["Tindakan pengguna menghasilkan perilaku yang ditentukan REQ-002"],
  "evidence": [],
  "blocker": ""
}
```

`depends_on` kosong berarti dapat dikerjakan tanpa menunggu tugas lain.
Status yang tersedia: pending, in_progress, blocked, done.

## Pemeriksaan dan bukti

```bash
app-work task . TASK-001 --status in_progress
app-work check
app-work task . TASK-001 --status done --evidence docs/workflow/evidence/TASK-001.md
app-work task . TASK-002 --status blocked --reason "Butuh kontrak API"
```

Buat dokumen bukti sebelum menandai done. Isinya: kriteria penerimaan, cara
memeriksanya, hasil aktual, referensi log, dan keterbatasan yang tersisa.
CLI memerlukan check berhasil yang sesuai file proyek saat ini, tetapi tidak
dapat menilai sendiri kebenaran isi bukti. Periksa kembali setelah perubahan kode.

Log berada di `.app-work/runs/` dan tidak masuk Git. Dokumen, PROJECT.json, dan
bukti acceptance di `docs/workflow/evidence/` dapat disimpan bersama repository.

`run` memulai satu sesi dengan batas waktu default 30 menit. Jalankan lagi untuk
melanjutkan progres. Tugas tidak otomatis selesai hanya karena sesi berakhir normal.
Tool ini tidak memasang dependensi aplikasi atau menyiapkan CI dan deployment.
