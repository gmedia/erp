# Panduan: Pemasok

## Gambaran Umum

Modul Pemasok digunakan untuk mengelola data pemasok yang bermitra dengan perusahaan. Setiap pemasok memiliki informasi kontak, lokasi cabang, kategori, dan status aktif/nonaktif. Data pemasok ini menjadi referensi utama untuk modul Utang Usaha (AP), khususnya pada proses pembuatan tagihan pemasok dan pembayaran ke pemasok.

Fitur utama:
- CRUD pemasok (buat, baca, perbarui, hapus)
- Filter dan pencarian pemasok
- Ekspor data pemasok ke Excel
- Impor data pemasok dari file Excel
- Relasi dengan Cabang dan Kategori Pemasok

## Menu & Navigasi

| Menu | URL | Deskripsi |
|------|-----|-----------|
| Pemasok | `/suppliers` | Halaman utama daftar pemasok |
| Tagihan Pemasok | `/supplier-bills` | Tagihan dari pemasok (membutuhkan data pemasok) |
| Pembayaran Utang | `/ap-payments` | Pembayaran ke pemasok |
| Kategori Pemasok | `/supplier-categories` | Kategori pemasok (referensi) |
| Cabang | `/branches` | Cabang perusahaan (referensi) |

Akses modul Pemasok membutuhkan izin akses `supplier`.

## 1. Melihat Daftar Pemasok

Halaman `/suppliers` menampilkan tabel semua pemasok dengan kolom:

| Kolom | Keterangan | Dapat Diurutkan |
|-------|------------|-----------------|
| Name | Nama pemasok | Ya |
| Email | Alamat email pemasok | Ya |
| Phone | Nomor telepon | Ya |
| Branch | Cabang yang terkait | Ya |
| Category | Kategori pemasok | Ya |
| Status | Status aktif/nonaktif | Ya |
| Created At | Tanggal dibuat | Ya |
| Updated At | Tanggal diperbarui | Ya |
| Actions | Tombol Lihat, Ubah, Hapus | - |

### 1.1 Mencari Pemasok

Gunakan kolom pencarian di bilah alat untuk mencari pemasok berdasarkan:
- Nama pemasok
- Email
- Phone
- Nama cabang
- Nama kategori

Ketik kata kunci dan hasil akan otomatis terfilter.

### 1.2 Filter berdasarkan Status

Filter daftar pilihan Status memungkinkan filter pemasok berdasarkan:
- **Aktif**: Pemasok yang masih aktif bermitra
- **Tidak Aktif**: Pemasok yang sudah tidak aktif

### 1.3 Pengurutan Kolom

Klik judul kolom yang dapat diurutkan (Name, Email, Phone, Branch, Category, Status, Created At, Updated At) untuk mengurutkan data. Klik sekali untuk menaik, klik lagi untuk menurun.

## 2. Menambah Pemasok Baru

Klik tombol **Tambah** di bilah alat untuk membuka formulir tambah pemasok.

Formulir tambah pemasok memiliki kolom:

| Kolom | Tipe | Wajib | Keterangan |
|-------|------|-------|------------|
| Name | Teks | Ya | Nama pemasok |
| Email | Email | Tidak | Alamat email valid |
| Phone | Teks | Tidak | Nomor telepon |
| Branch | Pilihan | Ya | Pilih cabang dari daftar pilihan |
| Category | Pilihan | Ya | Pilih kategori pemasok dari daftar pilihan |
| Status | Pilihan | Ya | Aktif atau Tidak Aktif |

### 2.1 Memilih Cabang dan Kategori

Kolom Cabang dan Kategori menggunakan daftar pilihan yang datanya diambil dari modul referensi:
- Cabang: dari `/api/branches`
- Kategori: dari `/api/supplier-categories`

Pilih nilai dari daftar pilihan. Kolom ini wajib diisi.

### 2.2 Menyimpan Pemasok

Klik **Simpan** untuk menyimpan. Jika validasi gagal, pesan galat akan tampil di kolom yang bermasalah.

Setelah berhasil, dialog tertutup dan pemasok baru muncul di tabel.

## 3. Melihat Rincian Pemasok

Klik ikon **Lihat** (mata) di kolom Aksi untuk membuka dialog rincian pemasok.

Dialog rincian menampilkan semua informasi pemasok:
- Name
- Email
- Phone
- Branch (nama cabang)
- Category (nama kategori)
- Status
- Created At
- Updated At

## 4. Mengubah Data Pemasok

Klik ikon **Ubah** (pensil) di kolom Aksi untuk membuka formulir ubah.

Formulir ubah memiliki kolom sama dengan formulir tambah. Data pemasok yang ada sudah terisi. Ubah kolom yang diperlukan dan klik **Simpan**.

Setelah berhasil, dialog tertutup dan data di tabel diperbarui.

## 5. Menghapus Pemasok

Klik ikon **Hapus** (tempat sampah) di kolom Aksi untuk menghapus pemasok.

Dialog konfirmasi akan muncul dengan pesan: "Anda yakin ingin menghapus pemasok [nama]?"

Klik **Hapus** untuk konfirmasi. Pemasok terhapus dari tabel.

Perhatian: Pemasok yang sudah memiliki transaksi (tagihan pemasok, pembayaran utang) tidak dapat dihapus. Sistem akan menampilkan galat jika ada batasan relasi.

## 6. Ekspor Data Pemasok ke Excel

Klik tombol **Ekspor** di bilah alat untuk mengunduh semua data pemasok dalam format Excel.

File Excel berisi kolom:
- ID
- Name
- Email
- Phone
- Branch
- Category
- Status
- Created At
- Updated At

Ekspor menggunakan endpoint `/api/suppliers/export` dan mengikuti filter yang aktif (pencarian, status). Jika filter aktif, hanya data yang terfilter akan diekspor.

## 7. Impor Data Pemasok dari Excel

Klik tombol **Impor** di bilah alat untuk membuka dialog impor.

Dialog impor memungkinkan unggah file Excel dengan format kolom yang sesuai. Unduh templat untuk memastikan format benar.

### 7.1 Format File Impor

File Excel harus memiliki judul kolom:
- Name (wajib)
- Email
- Phone
- Branch (nama cabang, harus sesuai dengan data yang ada)
- Category (nama kategori, harus sesuai dengan data yang ada)
- Status (Aktif/Tidak Aktif)

### 7.2 Proses Impor

1. Unduh templat jika diperlukan
2. Isi data pemasok di file Excel
3. Unggah file via dialog impor
4. Sistem memvalidasi data
5. Jika berhasil, notifikasi berhasil muncul dengan jumlah catatan yang diimpor
6. Jika ada galat, notifikasi galat muncul dengan rincian baris yang gagal

## FAQ & Tips

### FAQ

**Q: Apakah kolom Email dan Phone wajib diisi?**
A: Tidak wajib. Namun untuk keperluan komunikasi dan faktur, sangat disarankan diisi.

**Q: Pemasok yang sudah ada di tagihan pemasok bisa dihapus?**
A: Tidak. Sistem mencegah penghapusan pemasok yang memiliki relasi dengan transaksi AP.

**Q: Bagaimana cara mengubah status pemasok dari Aktif ke Tidak Aktif?**
A: Ubah pemasok via formulir ubah, ubah kolom Status ke Tidak Aktif, dan simpan.

**Q: Apakah impor bisa menambah dan memperbarui data sekaligus?**
A: Impor saat ini hanya untuk menambah data baru. Untuk memperbarui, gunakan formulir ubah manual.

**Q: Daftar pilihan Cabang dan Kategori tidak menampilkan data?**
A: Pastikan modul Cabang dan Kategori Pemasok sudah memiliki data. Hubungi admin jika kosong.

**Q: Ekspor tidak menghasilkan file?**
A: Periksa koneksi internet dan pemblokir pop-up. Unduh file via pop-up browser.

**Q: Bagaimana cara mencari pemasok berdasarkan cabang?**

Gunakan filter Cabang di bilah alat. Pilih cabang spesifik dari daftar pilihan untuk menampilkan pemasok hanya di cabang tersebut. Bisa dikombinasikan dengan kolom pencarian untuk hasil lebih spesifik.

**Q: Apakah pemasok yang Tidak Aktif masih muncul di transaksi?**

Ya. Pemasok yang sudah Tidak Aktif tetap muncul di data historis dan transaksi yang ada (tagihan pemasok, pesanan pembelian). Status Tidak Aktif hanya mencegah pemasok dipilih di formulir transaksi baru.

**Q: Bagaimana format Excel yang benar untuk impor?**

Unduh templat dari dialog impor. Templat berisi judul: Name, Email, Phone, Address, Branch, Category, Status. Isi data pemasok sesuai kolom. Pastikan Branch dan Category cocok persis dengan data di sistem.

**Q: Bisakah menghapus banyak pemasok sekaligus (hapus massal)?**

Tidak. Hapus hanya tersedia satu per satu via ikon Tempat Sampah di kolom Aksi. Ini untuk mencegah penghapusan massal yang tidak disengaja.

**Q: Apa yang terjadi jika impor gagal di sebagian baris?**

Sistem menampilkan notifikasi galat dengan rincian baris yang gagal. Baris yang berhasil tetap diimpor. Perbaiki baris yang gagal dan unggah ulang file yang sudah dikoreksi.

### Tips

1. **Konsistensi Kategori**: Tetapkan kategori pemasok yang relevan (misalnya "Material", "Jasa", "Peralatan") untuk memudahkan analisis dan pelaporan.

2. **Pemetaan Cabang**: Pastikan pemasok dipetakan ke cabang yang benar. Tagihan pemasok akan mengikuti cabang pemasok untuk perutean persetujuan dan laporan per cabang.

3. **Manajemen Status**: Nonaktifkan pemasok yang tidak lagi bermitra daripada menghapus. Ini menjaga riwayat transaksi tetap terhubung.

4. **Impor Batch**: Gunakan impor untuk menambah banyak pemasok sekaligus. Unduh templat dulu untuk format yang benar.

5. **Filter sebelum Ekspor**: Terapkan filter (status, pencarian) sebelum ekspor untuk mendapatkan subset data yang spesifik.

6. **Pencarian Multi-Kata Kunci**: Kolom pencarian mendukung pencocokan sebagian. Ketik bagian nama atau email untuk hasil yang relevan.

7. **Pemeriksaan Validasi**: Sebelum impor, pastikan nama Cabang dan Kategori di Excel cocok persis dengan data di sistem. Peka huruf besar-kecil.

8. **Cadangan sebelum Hapus Massal**: Jika ada rencana menghapus banyak pemasok, ekspor dulu sebagai cadangan. Pemasok dengan transaksi tetap akan gagal dihapus.

9. **Format Telepon**: Gunakan format nomor telepon yang konsisten (misalnya +62 atau 021) untuk memudahkan komunikasi.

10. **Validasi Email**: Kolom email memvalidasi format. Pastikan email valid untuk menghindari galat saat menyimpan.
