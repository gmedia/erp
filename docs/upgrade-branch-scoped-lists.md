# Catatan Upgrade: Delapan Daftar Mengikuti Cabang Pengguna

Dokumen ini untuk administrator yang memasang pembaruan batas cabang (Refs #1941).

> **Lakukan sebelum upgrade:** beri izin `view_all_branches` (**View All Branches (Cross-Branch Admin)**) kepada staf kantor pusat yang penempatannya tercatat di satu cabang, mis. keuangan, pembelian, HR, dan pengelola aset pusat. Tanpa izin ini, mereka hanya melihat data cabang tempatnya tercatat.

## Ringkasan Perubahan

Daftar berikut sebelumnya memuat semua cabang di perusahaan pengguna. Sekarang isinya mengikuti cabang pengguna, sama seperti pesanan penjualan dan penerimaan piutang.

| Daftar | Cabang diambil dari |
|--------|---------------------|
| Faktur pelanggan, nota kredit, tagihan pemasok, permintaan pembelian, jurnal (termasuk Jurnal Posting), rekonsiliasi bank | Cabang pada dokumen |
| Mutasi aset | Cabang asal atau cabang tujuan, jadi mutasi antar cabang tampil di kedua cabang |
| Karyawan | Penempatan yang sedang berlaku |

| Pengguna | Yang terlihat |
|----------|---------------|
| Tercatat di satu cabang, tanpa `view_all_branches` | Data cabangnya saja |
| Pemegang `view_all_branches` | Semua cabang di perusahaannya |
| Tanpa cabang | Semua cabang di perusahaannya |

Batas ini berlaku untuk daftar, rincian, tambah, ubah, hapus, ekspor, impor karyawan, dan aksi lain pada dokumen yang sama, mis. menerapkan nota kredit, memposting jurnal, serta mengatur izin dan akun karyawan.

## Dampak bagi Pengguna Satu Cabang

- Dokumen dan karyawan baru selalu masuk ke cabangnya. Dokumen dan karyawan lama tidak bisa ia pindahkan ke cabang lain.
- Dokumen tanpa cabang berlaku untuk seluruh perusahaan, jadi tidak tampil baginya. Ini terutama mengenai jurnal, dan **rekonsiliasi bank yang dibuat sebelum upgrade** karena dulu cabangnya tidak dicatat. Rekonsiliasi lama dilanjutkan oleh pemegang `view_all_branches`.
- Penerimaan piutang, pembayaran utang, dan nota kredit hanya bisa merujuk faktur atau tagihan cabangnya. Dokumen lama yang sudah merujuk cabang lain tetap bisa ia ubah.
- Pada rekonsiliasi bank, baris jurnal yang ditawarkan dan dicocokkan, otomatis maupun manual, hanya baris cabangnya. Baris jurnal tanpa cabang dan usulan yang memakai baris cabang lain dicocokkan oleh pemegang `view_all_branches`.
- Permintaan pembelian cabang lain tidak bisa ia buka, termasuk status dan riwayat persetujuannya. Penyetuju yang menangani beberapa cabang perlu `view_all_branches`.
- Pada mutasi aset, transfer stok, penerimaan barang, permintaan pembelian, aset, kas kecil, proyek, dan rotasi shift, ia tetap bisa memilih karyawan cabang lain di perusahaan yang sama. Pilihan itu hanya memuat NIK dan nama.

## Langkah Upgrade

1. Daftar staf pusat yang bekerja lintas cabang tetapi tercatat di satu cabang.
2. Buka **Admin > Izin Akses**, pilih karyawannya, centang **View All Branches (Cross-Branch Admin)**, lalu simpan.
3. Pasang pembaruan. Tidak ada migrasi baru dan tidak ada izin yang diberikan otomatis.

## Verifikasi

- Masuk sebagai staf satu cabang: daftar karyawan dan faktur hanya memuat cabangnya.
- Masuk sebagai staf pusat yang sudah diberi izin: semua cabang tampil.
