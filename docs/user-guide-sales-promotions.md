# Panduan: Promosi Penjualan

## Gambaran Umum

Halaman **Promosi Penjualan** (`/sales-promotions`) mengelola promo dan kupon yang dihitung secara
deterministik oleh mesin promosi ERP. Setiap promo dapat dibatasi per perusahaan, cabang, periode
aktif, subtotal minimum, target kategori atau produk, batas pemakaian total, batas pemakaian per
pelanggan, dan kewajiban memakai kupon.

Perhitungan memakai aritmetika desimal presisi tinggi, sehingga hasil evaluasi selalu sama untuk
masukan yang sama. Promo **tidak dapat ditumpuk** (`Stackable` mati) bersaing dengan promo lain:
dipilih satu kandidat terbaik berdasarkan prioritas, nilai diskon, lalu id promo. Promo yang
**dapat ditumpuk** digabung berurutan sampai sisa subtotal habis. ERP memilih kombinasi dengan
total diskon tertinggi; bila totalnya seri, promo tunggal non-stackable diutamakan.

## Izin akses

| Izin | Kegunaan |
|---|---|
| `sales_promotion` | Melihat daftar, rincian, kupon, riwayat pemakaian, dan simulasi |
| `sales_promotion.create` | Membuat promo dan menjalankan simulasi evaluasi |
| `sales_promotion.edit` | Mengubah promo, target, dan kupon |
| `sales_promotion.delete` | Menghapus promo (soft delete) |
| `sales_promotion.redeem` | Mencatat pemakaian promo/kupon |

Pengguna yang dibatasi satu cabang hanya melihat promo cabangnya dan promo lintas cabang
(`branch_id` kosong), serta tidak dapat membuka promo milik cabang lain. Record milik perusahaan
lain ditolak sebagai akses terlarang.

Setelah upgrade di instalasi lama, izin sudah dibuat oleh migrasi tetapi belum diberikan ke siapa
pun. Admin memberikannya di halaman **Izin Akses** atau lewat paket izin **Penjualan**. Bila menu
belum tampil di sidebar, jalankan `php artisan db:seed --class=MenuSeeder --force` lalu muat ulang
browser.

## Langkah-langkah

1. Buka `/sales-promotions` lalu klik **Promosi Baru**.
2. Isi kode, nama, tipe diskon (`Persen` atau `Nominal Tetap`), nilai diskon, serta batas maksimal
   diskon bila perlu. Untuk diskon persen, nilai tidak boleh melebihi 100.
3. Pilih **Berlaku Untuk**:
   - **Semua item** — diskon dihitung dari seluruh subtotal.
   - **Kategori** atau **Produk** — tambahkan minimal satu target kategori atau produk.
4. Atur periode aktif, subtotal minimum, batas pemakaian, prioritas, dan opsi **Dapat Ditumpuk**.
   Aktifkan **Wajib Kupon** bila promo hanya boleh dipakai dengan kode kupon.
5. Simpan promo. Untuk promo bertarget, buka halaman rincian untuk menambah atau menghapus target.
6. Pada tab **Kupon**, tambahkan kode kupon, batas pemakaian, dan tanggal kedaluwarsa bila perlu.
   Kupon dapat dinonaktifkan atau diaktifkan kembali tanpa menghapus riwayat.
7. Gunakan panel **Simulasi Promosi Cepat** di halaman daftar untuk mencoba subtotal dan kode kupon.
   Hasil menampilkan promosi yang terpakai, total diskon, total akhir, dan alasan promosi ditolak.

## Kupon

Kode kupon unik per perusahaan. Kupon hanya berlaku untuk promo pemiliknya, harus aktif, belum
kedaluwarsa, dan belum mencapai batas pemakaian. Saat promo diwajibkan memakai kupon, kode yang
salah atau tidak cocok akan menolak promo tersebut. Tanggal kedaluwarsa yang diisi sebagai tanggal
saja dianggap berlaku sampai akhir hari.

## Pemakaian dan riwayat

Pemakaian promo dilakukan lewat endpoint `POST /api/sales-promotions/{ulid}/redeem`. Proses ini
mengunci baris promo dan kupon di dalam transaksi, memeriksa ulang seluruh syarat, menaikkan
`used_count` promo dan kupon, lalu mencatat baris di **Riwayat Pemakaian**. Dengan begitu dua
permintaan bersamaan tidak dapat melewati batas pemakaian.

Riwayat pemakaian mencatat waktu, kupon, pelanggan, referensi dokumen, nilai diskon, dan pengguna
yang memproses. Promo yang dihapus hanya disembunyikan (soft delete); riwayat pemakaian tetap
tersimpan untuk audit.

## Catatan

- Diskon tidak pernah melebihi subtotal item yang memenuhi syarat dan total diskon tidak pernah
  melebihi subtotal pesanan.
- Perubahan target hanya memengaruhi evaluasi berikutnya; riwayat pemakaian lama tidak berubah.
- Jika hasil evaluasi tidak sesuai harapan, periksa alasan pada daftar **Promosi Ditolak** di panel
  simulasi.
