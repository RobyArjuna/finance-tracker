# CI/CD

GitHub Actions (`.github/workflows/ci.yml`):

| Kejadian | Yang jalan |
| --- | --- |
| Pull request | Job `test`: PHPUnit dengan Postgres 18 (service container) |
| Push ke `main` | `test`, lalu `deploy` ke server jika tes lulus |

Deploy memakai kode yang sama dengan `deploy.ps1`: `scripts/server-deploy.sh` (backup DB, build, migrate, seed, restart). Setelah itu `scripts/ci-deploy.sh` memastikan `postgres`, `bot`, dan `scheduler` berjalan; kalau tidak, job gagal. Deploy manual lewat `.\scripts\deploy.ps1` tetap bisa dipakai.

## Cara kerja deploy

1. Runner membuat tarball kode (tanpa `.git`, `.env`, `vendor`) dan mengirimnya lewat SSH ke server.
2. Key SSH khusus CI di server dikunci dengan `restrict,command="/opt/finance/ci-deploy.sh"` di `~/.ssh/authorized_keys`. Key ini **hanya** bisa menjalankan skrip itu (tanpa shell, tanpa perintah lain, tanpa port forwarding). Perintah apa pun yang dikirim klien diabaikan.
3. `ci-deploy.sh` menerima tarball lewat stdin (maks 50 MB), mengunci supaya tidak ada dua deploy bersamaan, dan menjalankan `server-deploy.sh` dari tarball itu.

Batasan keamanan: siapa pun yang bisa mendorong kode ke `main` (atau memegang key ini) bisa menjalankan kode apa pun di server lewat deploy. Karena itu repo harus **private**, `main` sebaiknya dilindungi (wajib PR), dan environment `production` boleh diberi *required reviewers*. `.env` (token bot, password DB) tidak pernah masuk CI; ia hanya ada di server.

## Pasang sekali

Sudah dilakukan di server: skrip `/opt/finance/ci-deploy.sh` dan baris key di `authorized_keys`. Private key ada di PC (`~\.ssh\finance-ci-deploy`), bukan di repo.

1. Buat repo **private** di GitHub, lalu dorong:

   ```powershell
   gh auth login
   gh repo create finance-tracker --private --source . --push
   ```

2. Isi tiga secret (environment `production`; buat dulu di Settings → Environments, atau pakai secret repo biasa):

   ```powershell
   gh secret set DEPLOY_HOST --body 129.221.177.215
   gh secret set DEPLOY_SSH_KEY < "$HOME\.ssh\finance-ci-deploy"
   gh secret set DEPLOY_KNOWN_HOSTS < "$HOME\.ssh\finance-ci-known_hosts"
   ```

   Jika memakai environment, tambahkan `--env production` pada ketiganya.

3. Proteksi `main` dan (opsional) required reviewer di environment `production`.

## Perawatan

- **IP server berubah** (IP publik ephemeral): jalankan ulang `gh secret set DEPLOY_HOST --body <IP baru>`. `DEPLOY_KNOWN_HOSTS` memakai alias `finance-server`, jadi tidak perlu diubah selama host key server sama.
- **Ganti key:** buat key baru (`ssh-keygen -t ed25519 -f ... -N ""`), ganti baris `finance-ci-deploy` di `~/.ssh/authorized_keys` server dengan awalan `restrict,command="/opt/finance/ci-deploy.sh"`, lalu perbarui secret `DEPLOY_SSH_KEY`. Jika key bocor, hapus barisnya di server.
- **Ubah `scripts/ci-deploy.sh`:** salin ulang ke `/opt/finance/ci-deploy.sh` (skrip itu tidak ikut ter-deploy dari tarball karena key tidak boleh mengubah skripnya sendiri).
- **Deploy gagal di tengah:** DB sudah di-backup sebelum migrate (`/opt/finance/backups`); lihat `docs/06-finance-tracker.md` di repo server untuk restore. Rollback kode: revert commit di `main`.
- Tidak ada lint (Pint) di CI karena beberapa file lama belum sesuai gaya; aktifkan setelah dirapikan.
- Action memakai tag versi (`actions/checkout@v4`, `shivammathur/setup-php@v2`), belum di-pin ke SHA commit.
