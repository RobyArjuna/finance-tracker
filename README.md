# Finance Tracker

Pencatat keuangan pribadi lewat **Telegram bot**. Laravel 13 (PHP 8.5) + PostgreSQL 18, berjalan dengan Docker Compose di server OCI ARM64. Tidak ada web frontend dan tidak ada port publik.

## Fitur

- Catat pemasukan/pengeluaran dengan bahasa biasa: `Pengeluaran 25000 makan siang kategori makanan`, `Pemasukan 6,5jt gaji`, `Pengeluaran 50rb bensin kemarin`. Bot menanyakan info yang kurang dan selalu minta konfirmasi sebelum menyimpan.
- Periode mingguan Senin–Minggu bernomor dari anchor 30 Nov 2026 (WEEK 01), ditentukan dari tanggal transaksi.
- Laporan mingguan dan bulanan (total, rincian kategori, transaksi terbesar, perbandingan periode sebelumnya). Laporan minggu lalu dikirim otomatis Senin 08:00 WIB, tidak pernah dobel.
- Budget bulanan total atau per kategori, notifikasi saat 80% dan 100%.
- Setiap transaksi dicatat ke sebuah rekening (default BCA, Mandiri, Krom, Shopee; tambah sendiri lewat tombol "Lainnya" atau `/rekening tambah <nama> [saldo]`). `/saldo` menampilkan saldo per rekening; `/rekening saldo <nama> <jumlah>` mengatur saldo saat ini. Belum ada transfer antar rekening.
- `/export [yyyy-mm | all]` mengirim file CSV transaksi (default bulan ini). Sel teks yang diawali `= + - @` diberi tanda `'` agar tidak dieksekusi sebagai rumus spreadsheet.
- Riwayat, ubah, hapus. Ketik `/help` di bot untuk semua perintah, atau baca [docs/panduan.md](docs/panduan.md) untuk panduan lengkap (format input, laporan, budget, rekening, export).

## Struktur

| Bagian | Lokasi |
| --- | --- |
| Bot (perintah, alur konfirmasi) | `app/Telegram/Bot.php` |
| Parser pesan Indonesia | `app/Telegram/MessageParser.php` |
| Transaksi, laporan, budget, periode | `app/Services/` |
| Format laporan | `app/Reports/` |
| Command `telegram:poll`, `report:weekly`, jadwal | `routes/console.php` |
| Skema database | `database/migrations/` |
| Deploy, backup, restore | `scripts/` |

## Menjalankan

PHP tidak diinstal di PC maupun host server; semuanya di Docker.

```powershell
.\scripts\deploy.ps1          # upload ke server, backup DB, build, migrate, seed, restart
.\scripts\deploy.ps1 -Test    # sama, lalu jalankan seluruh test suite di server
```

CI/CD (GitHub Actions: tes tiap PR, deploy otomatis saat merge ke `main`): lihat [docs/ci-cd.md](docs/ci-cd.md). Struktur branch dan alur PR: [docs/branching.md](docs/branching.md).

Konfigurasi server, token bot, backup, dan restore: lihat `docs/06-finance-tracker.md` di repo dokumentasi server. Panduan untuk agen AI: `AGENTS.md`.

## Lisensi

[MIT](LICENSE)
