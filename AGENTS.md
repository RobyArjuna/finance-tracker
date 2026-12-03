# Finance Tracker

Pencatat keuangan pribadi berbasis **Telegram bot** (tanpa web frontend). Laravel 13 (PHP 8.5) + PostgreSQL 18, dijalankan dengan Docker Compose di server OCI ARM64 (`/opt/finance/app`). Dokumentasi server ada di repo `C:\Document\server`.

## Aturan bisnis penting

- Mata uang IDR, disimpan sebagai integer (`bigint`). Jangan pernah pakai float untuk uang.
- Timezone aplikasi `Asia/Jakarta`; locale `id`.
- Periode mingguan: Senin–Minggu, nomor berurutan dari anchor **2026-11-30** (WEEK 01 = 30 Nov–6 Des 2026). Tanggal sebelum anchor → WEEK 00, WEEK -01, dst. Periode ditentukan dari **tanggal transaksi**, bukan waktu input.

## Menjalankan

PHP dan Composer tidak diinstal di host; semuanya lewat Docker (di server, dari `/opt/finance/app`):

```sh
docker compose up -d --build                                   # postgres + scheduler
docker compose run --rm scheduler php artisan migrate --force
docker build --build-arg INSTALL_DEV=1 -t finance-app:test .
docker run --rm --network app_default --env-file .env -e DB_DATABASE=finance_test finance-app:test vendor/bin/phpunit
```

Test memakai database `finance_test`. Wajib `-e DB_DATABASE=finance_test`: env container menang atas `phpunit.xml`. `tests/TestCase.php` menolak jalan bila nama DB tidak berakhiran `_test`. Database ini dibuat otomatis oleh `docker/postgres-init/` saat volume Postgres pertama kali dibuat.

## Data

- `transactions` → `categories` lewat FK komposit `(category_id, type)`, jadi tipe transaksi selalu sama dengan tipe kategori. `amount > 0` dijaga `CHECK`.
- `weekly_period_id` diisi otomatis oleh `Transaction::saving` lewat `App\Services\WeeklyPeriodService` (juga saat tanggal diedit). Anchor: `config/finance.php`.
- `monthly_budgets.category_id` null = budget total bulan itu (unik per bulan, `NULLS NOT DISTINCT`).
- `report_logs` unik per `(telegram_user_id, type, period_start)` untuk mencegah laporan dobel.
- Kategori default di `CategorySeeder` (idempoten), dijalankan setiap deploy.
- Semua tulis/baca transaksi lewat `App\Services\TransactionService` (validasi, cek kepemilikan, filter `type`/`category_id`/`date_from`/`date_to`/`week`/`month`/`search`, paginasi). Entry point (bot) jangan menulis model `Transaction` langsung.

## Laporan

- `App\Services\ReportService`: ringkasan mingguan (`weekly($user, $week)`) dan bulanan (`monthly($user, 'Y-m')`), selalu dengan periode sebelumnya untuk perbandingan. `App\Reports\ReportFormatter` merender HTML Telegram berbahasa Indonesia.
- `php artisan report:weekly [--week=N]` (default: minggu lalu) dikirim oleh `WeeklyReportSender`. Dijadwalkan Senin 08:00 WIB, lalu tiap jam sampai 23:00 hanya untuk mengulang yang gagal (maks 5 percobaan). Baris `report_logs` dikunci saat mengirim agar tidak pernah dobel.
- `App\Services\Telegram\TelegramClient` membungkus Bot API; pesan error disensor agar token tidak bocor.

## Catatan test

- Di test, `$this->seed(...)` tidak mengisi data (terlihat di Laravel 13.45). Panggil seeder langsung: `(new CategorySeeder)->run()`.

## Rahasia

`.env` tidak masuk git (password DB, `APP_KEY`, token bot Telegram). Jangan tampilkan nilainya.
