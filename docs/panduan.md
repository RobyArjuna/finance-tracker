# Panduan penggunaan

Semua dilakukan lewat chat dengan bot Telegram. Hanya ID Telegram yang ada di `TELEGRAM_ALLOWED_IDS` yang dilayani, dan hanya di chat pribadi (grup diabaikan). Ketik `/help` di bot untuk ringkasan perintah.

## Mencatat transaksi

Tulis dengan bahasa biasa. Bot membaca jenis, nominal, kategori, rekening, dan tanggal, lalu **selalu meminta konfirmasi** (tombol **✅ Simpan** / **❌ Batal**) sebelum menyimpan.

```
Pengeluaran 25000 makan siang kategori makanan dari bca
Pemasukan 6500000 gaji ke mandiri
Pengeluaran 50rb bensin kemarin shopee
Pengeluaran 1,2jt listrik tgl 1/12
```

Cara lain: `/add pengeluaran 25000 makan siang`.

### Yang dikenali

| Bagian | Contoh |
| --- | --- |
| Jenis pengeluaran | `pengeluaran`, `keluar`, `bayar`, `beli` |
| Jenis pemasukan | `pemasukan`, `masuk`, `terima`, `dapat` |
| Nominal | `25000`, `25.000`, `25rb`, `25k`, `1,5jt`, `Rp 25.000` |
| Kategori | nama kategori, sinonim (`kopi` → Makanan, `bensin` → Transportasi, `listrik` → Tagihan, `thr` → Hadiah, dst.), atau eksplisit `kategori makanan` (selalu menang) |
| Rekening | nama rekening, boleh diawali `dari`, `ke`, `via`, `lewat`, `pakai`, `rekening` |
| Tanggal | `kemarin`, `tgl 1/12`, `28 november`. Tanpa tanggal = hari ini |

Jenis boleh dihilangkan jika kategori jelas; bot akan bertanya bila ada yang kurang:

- **Nominal** tidak ada atau tidak valid: "Berapa nominalnya?"
- **Jenis**: tombol Pemasukan / Pengeluaran
- **Kategori**: tombol kategori sesuai jenis, atau ketik nama kategorinya
- **Rekening**: tombol rekening (3 per baris) atau ketik namanya. Tombol **➕ Lainnya** membuat rekening baru: tulis namanya, rekening langsung dipakai

Ketik `batal` atau `/batal` kapan saja untuk membatalkan input yang sedang berjalan.

## Mengubah dan menghapus

```
/history              10 transaksi terakhir (ada id tiap transaksi)
/history 2            halaman berikutnya
/ubah 12 35000 tgl 7/12     ubah nominal dan tanggal transaksi #12
/ubah 12 ke mandiri         pindah rekening
/hapus 12                   hapus (minta konfirmasi)
```

Perubahan dan penghapusan juga memakai tombol konfirmasi.

## Rekening dan saldo

Rekening bawaan: **BCA, Mandiri, Krom, Shopee**. Setiap transaksi baru wajib punya rekening.

| Perintah | Fungsi |
| --- | --- |
| `/saldo` | Saldo tiap rekening, total, dan selisih bulan ini. Awalnya **tersembunyi**: tekan **👁 Tampilkan**; setelah 30 detik pesannya otomatis disembunyikan lagi (atau tekan **🙈 Sembunyikan**) |
| `/rekening` | Daftar rekening |
| `/rekening tambah Jago 500rb` | Rekening baru (saldo awal opsional) |
| `/rekening saldo BCA 5jt` | Atur **saldo saat ini**; bot menyesuaikan saldo awal |
| `/rekening hapus Jago` | Hapus, hanya jika belum punya transaksi |

Saldo = saldo awal + pemasukan − pengeluaran. Angka saldo tidak tertinggal di riwayat chat karena pesannya disembunyikan lagi; ini mengurangi paparan, bukan enkripsi (chat bot Telegram tidak end-to-end encrypted). Aktifkan Passcode Lock dan Two-Step Verification di Telegram. Saldo awal semua rekening 0, jadi atur dulu dengan `/rekening saldo`. Transaksi lama yang dicatat sebelum fitur rekening tampil sebagai "Tanpa rekening". `/balance` dan `/akun` adalah alias.

Belum ada transfer antar rekening. Sementara, catat sebagai pengeluaran di rekening asal dan pemasukan di rekening tujuan.

## Laporan

Periode mingguan: Senin–Minggu, bernomor dari **WEEK 01 = 30 Nov–6 Des 2026**. Tanggal sebelumnya WEEK 00, WEEK -01, dst. Periode ditentukan dari **tanggal transaksi**, bukan waktu input.

| Perintah | Fungsi |
| --- | --- |
| `/today` | Ringkasan hari ini |
| `/week` · `/week 2` · `/week 0` | Laporan minggu ini / WEEK n |
| `/month` · `/month 2026-11` | Laporan bulanan |
| `/report` · `/report 3` · `/report 2026-11` | Laporan (default: minggu lalu) |

Isi laporan: total pemasukan dan pengeluaran, selisih, rincian per kategori, transaksi terbesar, dan perbandingan dengan periode sebelumnya.

Bisa juga bertanya biasa: `Berapa pengeluaran saya minggu ini?`, `Berikan laporan WEEK 01`, `laporan bulan lalu`.

**Laporan otomatis:** laporan minggu lalu dikirim setiap Senin 08:00 WIB. Kalau gagal terkirim, dicoba lagi tiap jam sampai 23:00. Tidak pernah dikirim dobel.

## Budget bulanan

```
/budget                       status budget bulan ini
/budget 5jt                   budget total bulan ini
/budget makanan 1,5jt         budget kategori pengeluaran
/budget 2027-01 makanan 1jt   bulan tertentu
/budget hapus makanan         hapus budget kategori (/budget hapus = budget total)
```

Bot memberi peringatan sekali saat pengeluaran mencapai **80%** dan sekali saat **melampaui 100%**. Mengubah nominal budget mengaktifkan ulang peringatannya.

## Export CSV

```
/export              bulan ini
/export 2026-11      bulan tertentu
/export all          semua transaksi
```

File CSV (UTF-8 dengan BOM, kolom `id, tanggal, periode, jenis, kategori, rekening, jumlah, keterangan`) dikirim ke chat. Bisa dibuka di Excel atau Google Sheets. Teks yang diawali `= + - @` diberi tanda `'` agar tidak dibaca sebagai rumus.

## Kategori

`/categories` menampilkan semuanya.

- Pemasukan: Gaji, Freelance, Bonus, Investasi, Hadiah, Lainnya
- Pengeluaran: Makanan, Transportasi, Belanja, Tagihan, Hiburan, Kesehatan, Kebutuhan Rumah, Pendidikan, Lainnya

## Daftar perintah (untuk BotFather → `/setcommands`)

```
add - Catat transaksi
today - Ringkasan hari ini
week - Laporan minggu ini / WEEK n
month - Laporan bulanan
saldo - Saldo semua rekening
rekening - Tambah rekening / atur saldo
history - Riwayat transaksi
export - Unduh transaksi CSV
categories - Daftar kategori
budget - Budget bulanan
report - Laporan (default minggu lalu)
ubah - Ubah transaksi
hapus - Hapus transaksi
batal - Batalkan input
help - Bantuan
```

## Batasan

- Hanya satu mata uang (rupiah, bilangan bulat).
- Belum ada transfer antar rekening, transaksi berulang, atau lampiran struk.
- Parser berbasis aturan: kalimat yang sangat bebas bisa gagal dibaca. Bot akan bertanya atau membalas "belum mengerti"; tulis ulang lebih sederhana atau pakai `/add`.
- Batas 30 pesan per menit per pengguna.
