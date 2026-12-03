# Finance Tracker

Pencatat keuangan pribadi lewat **Telegram bot**. Laravel 13 (PHP 8.5) + PostgreSQL 18, berjalan dengan Docker Compose (dipakai di server OCI ARM64). Tidak ada web frontend dan tidak ada port publik. Ini aplikasi **pribadi**: hanya ID Telegram yang kamu daftarkan yang dilayani, dan dokumentasi/UI-nya berbahasa Indonesia.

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

## Pasang dari nol

Butuh: mesin Linux (atau Docker Desktop) dengan **Docker + Docker Compose v2**, akses internet keluar, dan akun Telegram. Tidak perlu PHP, Composer, domain, maupun port yang dibuka: bot memakai long polling (koneksi keluar saja).

**1. Buat bot Telegram.** Di Telegram buka [@BotFather](https://t.me/BotFather), kirim `/newbot`, ikuti pertanyaannya, lalu salin token yang diberikan. Perlakukan token seperti password.

**2. Ambil kode dan siapkan `.env`.**

```bash
git clone https://github.com/RobyArjuna/finance-tracker.git
cd finance-tracker
cp .env.example .env
```

Edit `.env`:

| Variabel | Isi |
| --- | --- |
| `DB_PASSWORD` | Password acak untuk database, mis. hasil `openssl rand -hex 24` |
| `TELEGRAM_BOT_TOKEN` | Token dari BotFather |
| `TELEGRAM_ALLOWED_IDS` | ID Telegram yang boleh memakai bot, dipisah koma. Isi nanti di langkah 4 jika belum tahu |
| `FINANCE_WEEK_ANCHOR` (opsional, tambahkan sendiri) | Hari Senin yang menjadi awal WEEK 01. Default `2026-11-30` |

`APP_TIMEZONE` default `Asia/Jakarta`; ubah jika perlu. Rekening bawaan ada di `config/finance.php`.

**3. Build dan jalankan.**

```bash
docker compose build
# APP_KEY sekali saja; salin hasilnya ke APP_KEY= di .env
docker compose run --rm --no-deps scheduler php artisan key:generate --show

docker compose up -d --wait postgres
docker compose run --rm scheduler sh -c 'php artisan migrate --force && php artisan db:seed --force'
docker compose up -d
docker compose ps        # postgres, bot, scheduler harus Up
```

**4. Daftarkan ID Telegram-mu.** Kirim `/start` ke bot yang baru dibuat. Kalau ID belum terdaftar, bot membalas "Akses ditolak" beserta ID Telegram-mu. Masukkan ID itu ke `TELEGRAM_ALLOWED_IDS`, lalu buat ulang container supaya `.env` terbaca:

```bash
docker compose up -d --force-recreate bot scheduler
```

Kirim `/start` lagi. Lanjutkan dengan [panduan penggunaan](docs/panduan.md): atur saldo awal rekening dengan `/rekening saldo BCA 5jt`, lalu mulai mencatat.

**Pemeliharaan**

- Log: `docker compose logs -f bot`. Bot hanya menulis saat start dan saat ada masalah.
- Update: `git pull`, lalu ulangi langkah `build`, `migrate`, dan `up -d` di atas.
- Backup: `scripts/backup.sh` membuat dump harian dan menyimpan 14 hari, tetapi path-nya tetap (`/opt/finance`). Pasang repo di sana, atau ubah `DIR` dan `COMPOSE` di dalam skrip, lalu jadwalkan lewat cron. Restore: `scripts/restore.sh`.
- Tes: lihat bagian Menjalankan di bawah dan `AGENTS.md`.

Catatan keamanan: jangan membuka port apa pun untuk aplikasi ini, dan jangan pernah commit `.env`.

## Menjalankan (server OCI milik pemilik repo)

Bagian ini khusus untuk deploy ke server pemilik repo lewat alias SSH `oci` ke `/opt/finance`. Jika kamu mengikuti "Pasang dari nol", abaikan bagian ini.

PHP tidak diinstal di PC maupun host server; semuanya di Docker.

```powershell
.\scripts\deploy.ps1          # upload ke server, backup DB, build, migrate, seed, restart
.\scripts\deploy.ps1 -Test    # sama, lalu jalankan seluruh test suite di server
```

CI/CD (GitHub Actions: tes tiap PR, deploy otomatis saat merge ke `main`): lihat [docs/ci-cd.md](docs/ci-cd.md). Struktur branch dan alur PR: [docs/branching.md](docs/branching.md).

Konfigurasi server, token bot, backup, dan restore: lihat `docs/06-finance-tracker.md` di repo dokumentasi server. Panduan untuk agen AI: `AGENTS.md`.

## Lisensi

[MIT](LICENSE)
