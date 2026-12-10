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

Test memakai database `finance_test`. Wajib `-e DB_DATABASE=finance_test`: env container menang atas `phpunit.xml`. `tests/TestCase.php` menolak jalan bila nama DB tidak berakhiran `_test` (dicek di `setUpTraits()`, sebelum `RefreshDatabase` menyentuh DB). Database ini dibuat otomatis oleh `docker/postgres-init/` saat volume Postgres pertama kali dibuat.

## Data

- `transactions` → `categories` lewat FK komposit `(category_id, type)`, jadi tipe transaksi selalu sama dengan tipe kategori. `amount > 0` dijaga `CHECK`.
- `weekly_period_id` diisi otomatis oleh `Transaction::saving` lewat `App\Services\WeeklyPeriodService` (juga saat tanggal diedit). Anchor: `config/finance.php`.
- `accounts` (rekening) per user, nama unik per user tanpa membedakan huruf besar/kecil. `transactions.account_id` nullable hanya untuk data lama (sebelum fitur rekening); transaksi baru wajib punya rekening (divalidasi `TransactionService`). FK komposit `(account_id, user_id)` menjamin rekening milik user yang sama. Saldo = `opening_balance` + pemasukan − pengeluaran, dihitung di `AccountService::balances()`; `setBalance()` mengubah `opening_balance`. Rekening dengan transaksi tidak bisa dihapus. Default di `config/finance.php` (`default_accounts`), dibuat saat user baru dan oleh migrasi untuk user lama. Tidak ada transfer antar rekening.
- `monthly_budgets.category_id` null = budget total bulan itu (unik per bulan, `NULLS NOT DISTINCT`).
- `report_logs` unik per `(telegram_user_id, type, period_start)` untuk mencegah laporan dobel.
- Kategori default di `CategorySeeder` (idempoten), dijalankan setiap deploy.
- Semua tulis/baca transaksi lewat `App\Services\TransactionService` (validasi, cek kepemilikan, filter `type`/`category_id`/`date_from`/`date_to`/`week`/`month`/`search`, paginasi). Entry point (bot) jangan menulis model `Transaction` langsung.

## Laporan

- `App\Services\ReportService`: ringkasan mingguan (`weekly($user, $week)`) dan bulanan (`monthly($user, 'Y-m')`), selalu dengan periode sebelumnya untuk perbandingan. `App\Reports\ReportFormatter` merender HTML Telegram berbahasa Indonesia.
- `php artisan report:weekly [--week=N]` (default: minggu lalu) dikirim oleh `WeeklyReportSender`. Dijadwalkan Senin 08:00 WIB, lalu tiap jam sampai 23:00 hanya untuk mengulang yang gagal (maks 5 percobaan). Baris `report_logs` dikunci saat mengirim agar tidak pernah dobel.
- `App\Services\Telegram\TelegramClient` membungkus Bot API; pesan error disensor agar token tidak bocor.

## Bot Telegram

- Service compose `bot` menjalankan `php artisan telegram:poll` (long polling, tanpa port publik). Offset disimpan di `settings` (`telegram.offset`) **sebelum** update diproses: crash melewatkan satu pesan, bukan menyimpan transaksi dua kali.
- `App\Telegram\Bot`: allowlist `TELEGRAM_ALLOWED_IDS`, rate limit 30 pesan/menit, perintah (`/start` `/help` `/add` `/today` `/week` `/month` `/saldo` (alias `/balance`) `/rekening` `/history` `/export` `/categories` `/budget` `/report` `/ubah` `/hapus` `/batal`), draft transaksi di `telegram_users.state`, konfirmasi lewat tombol inline sebelum menyimpan.
- `App\Telegram\MessageParser`: parser berbasis aturan (nominal `25000`/`25.000`/`25rb`/`6,5jt`, jenis, kategori + sinonim, tanggal `kemarin`/`tgl 1/12`/`28 november`, pertanyaan periode). Tambah sinonim kategori di konstanta `SYNONYMS`.
- Saldo sensitif: `/saldo` membalas pesan tersembunyi dengan tombol `bal:show`. Saat ditekan pesan diedit (`editMessageText`) menampilkan angka dan dicatat di `balance_reveals` (`hide_at` = +`Bot::BALANCE_REVEAL_SECONDS`, 30 detik). Loop `telegram:poll` memanggil `Bot::hideExpiredBalances()` tiap iterasi dan memperpendek timeout long-poll sesuai `secondsUntilNextHide()`. Saldo jangan dikirim sebagai pesan biasa atau di notifikasi otomatis.
- Export: `/export [yyyy-mm | all]` memakai `App\Services\TransactionCsv` (UTF-8 + BOM, sel yang diawali `= + - @ \t \r` diberi `'` untuk mencegah CSV injection) dan `TelegramClient::sendDocument()` (multipart). Seluruh baris dimuat ke memori; cukup untuk data pribadi.
- Branch: trunk-based, `main` dilindungi dan men-deploy ke produksi. Jangan push ke `main`; buat branch `feat/`, `fix/`, `docs/`, `ci/`, `chore/` lalu PR (squash). Aturan lengkap di `docs/branching.md`.
- CI/CD: `.github/workflows/ci.yml` (tes di PR dan push, deploy ke server saat push ke `main`); key deploy dikunci ke `scripts/ci-deploy.sh`. Detail dan langkah pasang di `docs/ci-cd.md`. Jangan buat key deploy lebih berkuasa dari itu.
- Dokumentasi pengguna ada di `docs/panduan.md`: perbarui bila perintah atau format input berubah.
- Budget: `App\Services\BudgetService` (total atau per kategori pengeluaran, per bulan). `/budget`, `/budget 5jt`, `/budget makanan 1,5jt`, `/budget 2027-01 …`, `/budget hapus [kategori]`. Notifikasi 80% dan 100% dikirim sekali per budget setelah transaksi disimpan/diubah (tabel `budget_notifications`); mengubah nominal budget mengaktifkan ulang notifikasinya.
- Hanya chat privat yang dilayani (grup diabaikan). Tombol "Simpan" membawa nonce (`ok:<nonce>`) agar tombol lama tidak menyimpan draft yang lebih baru. Balasan "Akses ditolak" maksimal sekali per jam per ID.
- User pertama kali chat (dan ada di allowlist) otomatis dibuatkan `User` + `TelegramUser`.
- Demo publik: instance terpisah di `/opt/finance/demo` (`TELEGRAM_PUBLIC_DEMO=true` melewati allowlist, DB `finance_demo`, image `APP_IMAGE=finance-demo`). `demo:reset` menghapus data user tiap 00:00 WIB dan menolak jalan kecuali flag aktif dan nama DB berakhiran `_demo`. Detail di `docs/demo.md`.

## Catatan test

- `RefreshDatabase` memakai skema yang sudah ada; `scripts/server-deploy.sh --test` menjalankan `migrate:fresh` pada `finance_test` dulu agar migration baru ikut.
- Di test, `$this->seed(...)` tidak mengisi data (terlihat di Laravel 13.45). Panggil seeder langsung: `(new CategorySeeder)->run()`.

## Rahasia

`.env` tidak masuk git (password DB, `APP_KEY`, token bot Telegram). Jangan tampilkan nilainya.
