# Demo publik

Instance terpisah agar siapa pun bisa mencoba bot tanpa masuk allowlist. Berjalan di server yang sama
dengan produksi, tapi di folder, database, image Docker, dan bot Telegram sendiri.

| | Produksi | Demo |
|---|---|---|
| Folder | `/opt/finance/app` | `/opt/finance/demo` |
| Compose project / volume | `app` / `app_pgdata` | `demo` / `demo_pgdata` |
| Database | `finance` | `finance_demo` |
| Image | `finance-app` | `finance-demo` (`APP_IMAGE`) |
| Bot | bot pribadi | bot demo (token lain) |
| Akses | `TELEGRAM_ALLOWED_IDS` | semua orang (`TELEGRAM_PUBLIC_DEMO=true`) |
| Deploy | otomatis dari CI | manual: `.\scripts\deploy.ps1 -Demo` |

## Cara kerja

- `TELEGRAM_PUBLIC_DEMO=true` melewati allowlist. Isolasi antar pengguna tetap berlaku: tiap ID Telegram punya
  `User` sendiri dan `TransactionService` mengecek kepemilikan. Rate limit 30 pesan/menit tetap aktif.
- `/start` dan `/help` menampilkan peringatan "Mode demo" agar orang tidak memasukkan data asli.
- `php artisan demo:reset` menghapus semua data pengguna (`TRUNCATE users ... CASCADE`); kategori, periode
  mingguan, dan offset Telegram tetap. Dijadwalkan setiap hari 00:00 WIB, hanya bila mode demo aktif.
- `demo:reset` menolak jalan kecuali `TELEGRAM_PUBLIC_DEMO=true` **dan** nama database berakhiran `_demo`,
  jadi flag yang salah pasang di produksi tidak bisa menghapus data produksi.
- Laporan mingguan otomatis tetap hanya ke `TELEGRAM_ALLOWED_IDS` (boleh kosong di demo).

## Pasang pertama kali

Lakukan setelah perubahan ini sudah di-merge dan ter-deploy ke produksi (butuh `.env.example` terbaru di server).

1. Di Telegram, buka @BotFather → `/newbot` → simpan token. Jangan pakai token bot produksi: dua proses yang
   polling dengan token sama akan saling merebut pesan.
2. Di server, buat `.env` demo **sebelum** deploy pertama (Postgres membuat database dari `DB_DATABASE` saat volume
   pertama kali dibuat):

   ```sh
   mkdir -p /opt/finance/demo && cd /opt/finance/demo
   sed -e 's/^DB_DATABASE=.*/DB_DATABASE=finance_demo/' \
       -e "s/^DB_PASSWORD=.*/DB_PASSWORD=$(openssl rand -hex 24)/" \
       -e 's/^TELEGRAM_PUBLIC_DEMO=.*/TELEGRAM_PUBLIC_DEMO=true/' \
       -e 's/^# APP_IMAGE=.*/APP_IMAGE=finance-demo/' \
       /opt/finance/app/.env.example > .env
   chmod 600 .env
   nano .env   # isi TELEGRAM_BOT_TOKEN dengan token bot demo
   ```

3. Dari laptop: `.\scripts\deploy.ps1 -Demo`. `APP_KEY` dibuat otomatis, migrasi dan seeder dijalankan.
4. Cek: `cd /opt/finance/demo && sudo docker compose ps`, lalu kirim `/start` ke bot demo dari akun mana pun.
5. Opsional di @BotFather: `/setdescription` (mis. "Demo pencatat keuangan. Data dihapus tiap hari.") dan
   `/setcommands` agar menu perintah muncul.

## Operasional

- Update demo setelah `main` berubah: `.\scripts\deploy.ps1 -Demo` (CI hanya men-deploy produksi).
  Jangan gabungkan dengan `-Test`: tes memakai jaringan produksi.
- Reset manual: `cd /opt/finance/demo && sudo docker compose exec scheduler php artisan demo:reset`.
- Log: `sudo docker compose logs -f bot`.
- Matikan dan hapus semua data demo: `cd /opt/finance/demo && sudo docker compose down -v`.
- Demo tidak di-backup (`server-deploy.sh` hanya mem-backup `/opt/finance/app`).
