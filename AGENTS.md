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

## Rahasia

`.env` tidak masuk git (password DB, `APP_KEY`, token bot Telegram). Jangan tampilkan nilainya.
