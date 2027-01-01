# Panduan: Dokumen Otomatis Antar Perusahaan

## Gambaran Umum

Halaman **Dokumen Otomatis Antar Perusahaan** (`/intercompany-auto-docs`) menyimpan aturan pairing opt-in antara
perusahaan pembeli dan penjual. Aturan ini dipakai untuk membuat **draft** dokumen cermin: pesanan pembelian (PO)
menjadi draft pesanan penjualan (SO) di perusahaan penjual, dan faktur pelanggan menjadi draft tagihan pemasok
(supplier bill) di perusahaan pembeli.

Semua pembuatan dokumen bersifat manual dan eksplisit lewat tombol **Mirror PO ke SO** atau **Mirror Invoice ke
Bill**. Tidak ada dokumen yang dibuat otomatis di latar belakang, tidak ada jurnal atau pergerakan stok yang
diposting, dan dokumen sumber tidak pernah diubah.

## Izin akses

Halaman ini memakai izin transaksi antar perusahaan yang sudah ada:

| Izin | Kegunaan |
|---|---|
| `intercompany_transaction` | Melihat aturan pairing dan riwayat mirror |
| `intercompany_transaction.create` | Membuat aturan dan menjalankan mirror dokumen |
| `intercompany_transaction.edit` | Mengubah aturan pairing |
| `intercompany_transaction.delete` | Menghapus aturan yang belum memiliki riwayat mirror |

Pengguna tanpa izin `view_all_companies` hanya melihat aturan yang melibatkan perusahaan aktifnya. Membuat,
mengubah, menghapus, atau menjalankan mirror mewajibkan akses ke kedua perusahaan pada aturan.

## Langkah-langkah

1. Buka **Dokumen Otomatis Antar Perusahaan**, lalu pilih tab **Aturan Pairing**.
2. Klik **Tambah Aturan**, pilih perusahaan pembeli beserta pemasoknya dan perusahaan penjual beserta pelanggannya.
3. Pilih cabang dan gudang bila diperlukan, lalu aktifkan flag opt-in yang dibutuhkan: **Aktif**, **PO ke SO**, dan/atau **Faktur ke Tagihan**.
4. Simpan aturan. Aturan baru selalu dimulai dengan flag nonaktif sampai Anda menyalakannya.
5. Untuk membuat draft dokumen, buka menu aksi aturan dan pilih **Mirror PO ke SO** atau **Mirror Invoice ke Bill**.
6. Tempel ULID dokumen sumber, lalu kirim. Dokumen tujuan dibuat sebagai draft dan tautannya tercatat di tab **Riwayat Mirror**.

## Aturan validasi

- Perusahaan pembeli dan penjual wajib berbeda; pasangan yang sama ditolak.
- Hanya ada satu aturan per pasangan perusahaan pembeli dan penjual.
- Pemasok, pelanggan, cabang, dan gudang harus milik sisi perusahaannya masing-masing.
- Aturan yang sudah memiliki riwayat mirror tidak dapat dihapus agar jejak audit tetap utuh.

## Mirror dokumen

Mirror PO ke SO memerlukan aturan yang aktif beserta flag **PO ke SO**. PO harus milik perusahaan pembeli dan
pemasok yang tercantum di aturan. Mirror faktur ke tagihan memerlukan flag **Faktur ke Tagihan**; faktur harus
milik perusahaan penjual dan pelanggan yang tercantum di aturan.

Nilai baris dan total dokumen tujuan disalin dari dokumen sumber memakai presisi desimal yang sama. Jika dokumen
sumber sudah pernah di-mirror, permintaan berikutnya ditolak dan tautan yang sudah ada ditampilkan agar tidak terjadi
dokumen ganda.

## Riwayat Mirror

Tab **Riwayat Mirror** menampilkan daftar tautan dokumen sumber dan tujuan beserta waktu mirror. Gunakan filter jenis
sumber, jenis tujuan, atau ULID aturan untuk mempersempit daftar. Tautan dokumen memakai ULID publik, bukan ID
internal.
