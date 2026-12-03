# Struktur branch dan alur kerja

Model: **trunk-based**. Satu branch jangka panjang, `main`. Semua perubahan lewat branch pendek dan pull request (PR).

```
main  ●──────●──────●──────●────▶   dilindungi, setiap commit baru = deploy ke produksi
       \    /        \    /
        feat/…        fix/…          branch pendek dari main, di-squash-merge lewat PR, lalu dihapus
```

## `main`

- Selalu bisa di-deploy. Merge ke `main` otomatis men-deploy ke server (lihat [ci-cd.md](ci-cd.md)).
- Dilindungi: wajib PR, check `test` harus lulus, berlaku juga untuk admin, force push dan hapus branch dilarang. Push langsung ditolak.
- Riwayatnya linear: satu PR = satu commit (squash merge).

## Nama branch

`<jenis>/<ringkasan-singkat-dengan-tanda-hubung>`, huruf kecil.

| Awalan | Untuk | Contoh |
| --- | --- | --- |
| `feat/` | Fitur baru | `feat/transfer-antar-rekening` |
| `fix/` | Perbaikan bug | `fix/parser-tanggal-tanpa-tahun` |
| `docs/` | Dokumentasi saja | `docs/panduan-budget` |
| `ci/` | Workflow, skrip deploy | `ci/naikkan-actions-checkout` |
| `chore/` | Perawatan lain (dependensi, rapikan kode) | `chore/pint-style` |
| `hotfix/` | Perbaikan produksi mendesak (alurnya sama, hanya lebih cepat) | `hotfix/bot-crash-loop` |

Umur branch idealnya hitungan jam atau hari, bukan minggu. Satu branch, satu tujuan.

## Pesan commit dan judul PR

Kalimat perintah bahasa Inggris, singkat, tanpa titik, huruf besar di awal (gaya yang dipakai di riwayat repo): `Add /export CSV`, `Fix year-less future dates`. Judul PR menjadi pesan commit hasil squash, jadi tulis dengan baik.

## Alur satu perubahan

```powershell
git switch main
git pull
git switch -c feat/nama-fitur

# ... ubah kode, jalankan deploy.ps1 -Test bila perlu ...
git add -A
git commit -m "Add nama fitur"

git push -u origin feat/nama-fitur
gh pr create --fill          # PR memicu job test
gh pr checks --watch         # tunggu hijau
gh pr merge --squash         # merge → main → deploy otomatis; branch dihapus otomatis
git switch main
git pull
```

Catatan:
- Tes hanya dijalankan di CI dan di server (`deploy.ps1 -Test`); PHP tidak terpasang di PC.
- Merge memicu deploy ke produksi, termasuk perubahan yang hanya dokumentasi.
- Jika `main` berubah saat PR terbuka, GitHub tidak memaksa update. Jika ada konflik: `git switch feat/x`, `git fetch`, `git rebase origin/main`, `git push --force-with-lease`.

## Pengaturan repo (sudah diterapkan)

- Hanya **squash merge** yang diizinkan (merge commit dan rebase merge dimatikan); judul commit = judul PR.
- Branch dihapus otomatis setelah PR di-merge.
- Proteksi `main` seperti di atas.

## Pemulihan

- **Deploy rusak:** buat PR `git revert` untuk commit bermasalah (`git revert <sha>`), merge, deploy berikutnya memperbaikinya. Database di-backup otomatis sebelum migrate (lihat `docs/06-finance-tracker.md` di repo server).
- **Darurat saja:** matikan proteksi sementara di Settings → Branches, perbaiki, lalu nyalakan lagi.
