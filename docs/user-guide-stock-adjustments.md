# Panduan: Penyesuaian Stok

## Gambaran Umum

Modul Penyesuaian Stok digunakan untuk mencatat penyesuaian stok barang di gudang. Penyesuaian dapat berupa pengurangan atau penambahan stok dengan berbagai alasan seperti kerusakan, kedaluwarsa, penyusutan, koreksi, atau hasil stock opname. Setiap penyesuaian akan menghitung selisih kuantitas dan nilai biaya secara otomatis.

Fitur utama:
- Pembuatan penyesuaian stok dengan rincian item lengkap
- Pelacakan kuantitas sebelum, sesudah, dan selisih penyesuaian
- Berbagai tipe penyesuaian: kerusakan, kedaluwarsa, penyusutan, koreksi, hasil stock opname, lainnya
- Integrasi dengan jurnal keuangan saat status diubah menjadi disetujui
- Ekspor data ke Excel untuk pelaporan

## Menu & Navigasi

| Menu | URL | Izin Akses |
|------|-----|------------|
| Persediaan > Penyesuaian Stok | /stock-adjustments | stock_adjustment |

## 1. Mengakses Daftar Penyesuaian Stok

Untuk mengakses halaman Penyesuaian Stok:

1. Masuk ke aplikasi dengan akun yang memiliki izin akses `stock_adjustment`
2. Buka menu **Persediaan** di bilah samping
3. Klik submenu **Penyesuaian Stok**
4. Halaman daftar penyesuaian stok akan ditampilkan

Pada halaman ini terdapat:
- Tabel daftar penyesuaian dengan kolom: Adjustment Number, Warehouse, Adjustment Date, Adjustment Type, Status
- Tombol **Tambah** di pojok kanan atas untuk membuat penyesuaian baru
- Tombol **Ekspor** untuk mengunduh data ke Excel
- Kolom pencarian dengan petunjuk isian "Cari penyesuaian stok..."
- Filter berdasarkan Warehouse, Status, dan Adjustment Type

## 2. Mencari dan Memfilter Data

### Pencarian Cepat

Gunakan kolom pencarian untuk menemukan penyesuaian berdasarkan nomor atau catatan:

1. Klik kolom pencarian di bagian atas tabel
2. Ketik kata kunci pencarian
3. Tabel akan otomatis memfilter hasil sesuai kata kunci

### Filter Lanjutan

Gunakan filter untuk menyaring data berdasarkan kriteria spesifik:

1. **Filter Gudang**: Pilih gudang tertentu untuk melihat penyesuaian hanya di gudang tersebut
2. **Filter Status**: Pilih status (draf, disetujui, dibatalkan)
3. **Filter Tipe Penyesuaian**: Pilih tipe penyesuaian (kerusakan, kedaluwarsa, penyusutan, koreksi, hasil stock opname, lainnya)

## 3. Membuat Penyesuaian Stok Baru

Untuk membuat penyesuaian stok baru:

1. Klik tombol **Tambah** di pojok kanan atas tabel
2. Dialog formulir "Tambah Penyesuaian Stok Baru" akan muncul

### Mengisi Data Utama

Isi kolom-kolom berikut:

1. **Warehouse**: Pilih gudang tempat penyesuaian dilakukan (wajib)
2. **Adjustment Date**: Pilih tanggal penyesuaian (wajib, bawaan hari ini)
3. **Adjustment Type**: Pilih tipe penyesuaian:
   - **Kerusakan**: Kerusakan barang
   - **Kedaluwarsa**: Barang kedaluwarsa
   - **Penyusutan**: Penyusutan/kehilangan
   - **Koreksi**: Koreksi data
   - **Hasil Stock Opname**: Hasil stock opname
   - **Lainnya**: Lainnya
4. **Notes**: Tambahkan catatan jika diperlukan (opsional)

### Menambahkan Item Penyesuaian

Setelah mengisi data utama, tambahkan item-item yang akan disesuaikan:

1. Klik tombol **Tambah Item** di bagian Item
2. Pilih **Produk** dari daftar pilihan
3. Pilih **Satuan** satuan produk
4. Sistem akan otomatis mengisi **Kuantitas Sebelum** (kuantitas saat ini di gudang)
5. Isi **Kuantitas Disesuaikan** dengan jumlah penyesuaian (positif untuk penambahan, negatif untuk pengurangan)
6. **Kuantitas Sesudah** akan dihitung otomatis (Kuantitas Sebelum + Kuantitas Disesuaikan)
7. Isi **Biaya Satuan** jika diperlukan penyesuaian nilai
8. **Total Biaya** akan dihitung otomatis (Kuantitas Disesuaikan x Biaya Satuan)
9. Isi **Alasan** alasan penyesuaian untuk item ini (opsional)

Ulangi langkah di atas untuk menambahkan item lainnya.

### Menyimpan Penyesuaian Stok

1. Pastikan semua data sudah lengkap
2. Klik tombol **Simpan**
3. Penyesuaian stok akan dibuat dengan status **Draf** dan nomor penyesuaian akan dibuat otomatis dengan awalan "SA"

## 4. Melihat Rincian Penyesuaian Stok

Untuk melihat rincian penyesuaian:

1. Cari penyesuaian yang ingin dilihat
2. Klik ikon **Lihat** (mata) pada kolom Aksi
3. Dialog rincian akan muncul menampilkan informasi lengkap

Informasi yang ditampilkan:
- Adjustment Number: Nomor unik penyesuaian
- Status: Status penyesuaian (draf/disetujui/dibatalkan)
- Adjustment Type: Tipe penyesuaian
- Warehouse: Gudang tempat penyesuaian
- Adjustment Date: Tanggal penyesuaian
- Stocktake: Nomor stock opname terkait (jika ada)
- Notes: Catatan penyesuaian

Tabel item menampilkan:
- Product: Nama produk
- Unit: Satuan
- Qty Before: Kuantitas sebelum penyesuaian
- Qty Adjusted: Jumlah penyesuaian
- Qty After: Kuantitas setelah penyesuaian
- Unit Cost: Biaya per unit
- Total Cost: Total biaya penyesuaian
- Reason: Alasan per item

## 5. Mengubah Penyesuaian Stok

Penyesuaian dengan status **Draf** dapat diubah:

1. Cari penyesuaian yang ingin diubah
2. Klik ikon **Ubah** (pensil) pada kolom Aksi
3. Dialog formulir ubah akan muncul dengan data yang sudah terisi
4. Ubah data sesuai kebutuhan
5. Klik **Simpan** untuk menyimpan perubahan

Catatan: Penyesuaian dengan status **Disetujui** atau **Dibatalkan** tidak dapat diubah.

## 6. Mengubah Status Penyesuaian Stok

### Menyetujui Penyesuaian Stok

Untuk menyetujui penyesuaian stok:

1. Buka penyesuaian yang ingin disetujui dalam mode ubah
2. Ubah status menjadi **Disetujui**
3. Klik **Simpan**
4. Sistem akan otomatis memposting jurnal keuangan terkait penyesuaian

Setelah disetujui:
- Stok di gudang akan diperbarui sesuai penyesuaian
- Jurnal keuangan akan terbuat secara otomatis
- Penyesuaian tidak dapat diubah lagi

### Membatalkan Penyesuaian Stok

Untuk membatalkan penyesuaian:

1. Cari penyesuaian yang ingin dibatalkan
2. Klik ikon **Hapus** (tempat sampah) pada kolom Aksi
3. Konfirmasi pembatalan
4. Status penyesuaian akan berubah menjadi **Dibatalkan**

Catatan: Pembatalan adalah soft-cancel. Data tetap tersimpan untuk jejak audit.

## 7. Mengurutkan Data

Klik judul kolom untuk mengurutkan data:

- **Adjustment Number**: Urutkan berdasarkan nomor penyesuaian
- **Warehouse**: Urutkan berdasarkan nama gudang
- **Adjustment Date**: Urutkan berdasarkan tanggal penyesuaian
- **Adjustment Type**: Urutkan berdasarkan tipe penyesuaian
- **Status**: Urutkan berdasarkan status

Klik sekali untuk urutan menaik (A-Z, lama-baru), klik lagi untuk menurun (Z-A, baru-lama).

## 8. Ekspor ke Excel

Untuk mengunduh data penyesuaian stok ke Excel:

1. Setel filter sesuai data yang ingin diekspor
2. Klik tombol **Ekspor** di bilah alat atas
3. File Excel akan otomatis terunduh

File Excel berisi kolom yang sama dengan tabel di aplikasi sesuai filter yang aktif.

## FAQ & Tips

**Q:** Apa perbedaan antara Tipe Penyesuaian?

**J:** Setiap tipe memiliki kegunaan berbeda:
- **Kerusakan**: Untuk barang rusak yang tidak bisa dijual/digunakan
- **Kedaluwarsa**: Untuk barang yang sudah melewati tanggal kedaluwarsa
- **Penyusutan**: Untuk kehilangan atau penyusutan tanpa sebab jelas
- **Koreksi**: Untuk koreksi kesalahan masukan atau data
- **Hasil Stock Opname**: Untuk selisih hasil stock opname
- **Lainnya**: Untuk alasan lain yang tidak termasuk kategori di atas

**Q:** Apakah Kuantitas Disesuaikan bisa negatif?

**J:** Ya, Kuantitas Disesuaikan bisa bernilai negatif untuk pengurangan stok. Misalnya, jika Kuantitas Sebelum = 100 dan Anda ingin mengurangi 5 unit, isi Kuantitas Disesuaikan = -5, maka Kuantitas Sesudah = 95.

**Q:** Kapan jurnal keuangan dibuat?

**J:** Jurnal keuangan dibuat secara otomatis saat status penyesuaian diubah dari draf menjadi disetujui. Jurnal akan mencatat perubahan nilai persediaan dan biaya terkait.

**Q:** Apa yang terjadi jika jurnal gagal diposting?

**J:** Jika terjadi kegagalan posting jurnal (misalnya karena pemetaan COA belum lengkap), penyesuaian tetap akan berstatus disetujui. Anda dapat memposting jurnal manual setelah pemetaan COA dilengkapi.

**Q:** Bisakah penyesuaian yang sudah disetujui diubah?

**J:** Tidak. Penyesuaian dengan status disetujui tidak dapat diubah. Jika perlu koreksi, buat penyesuaian baru dengan tipe Koreksi.

**Q:** Bagaimana cara membatalkan penyesuaian yang sudah disetujui?

**J:** Klik ikon Hapus pada penyesuaian tersebut. Status akan berubah menjadi dibatalkan (soft-cancel). Data tetap tersimpan untuk jejak audit. Stok yang sudah diubah tidak otomatis dikembalikan; Anda perlu membuat penyesuaian baru jika ingin membalikkan.

**Q:** Apakah setiap item harus memiliki Biaya Satuan?

**J:** Tidak wajib, namun disarankan diisi untuk pelacakan nilai persediaan yang akurat. Jika dikosongkan, sistem tidak akan menghitung total biaya untuk item tersebut.

**Q:** Bagaimana hubungan dengan Stock Opname?

**J:** Jika penyesuaian dibuat dari hasil stock opname, pilih Tipe Penyesuaian "Hasil Stock Opname" dan kolom Stocktake akan menampilkan referensi ke nomor stock opname terkait. Ini memudahkan pelacakan dan audit.

**Q:** Apakah penyesuaian stok mempengaruhi average cost produk?

**J:** Ya, jika Biaya Satuan diisi. Penyesuaian dengan nilai biaya akan mempengaruhi perhitungan average cost produk di gudang tersebut.

**Q:** Siapa yang bisa menyetujui penyesuaian stok?

**J:** Pengguna dengan izin akses `stock_adjustment` dapat mengubah status penyesuaian. Pastikan hanya pengguna yang berwenang yang memiliki akses untuk menyetujui agar kontrol internal terjaga.
