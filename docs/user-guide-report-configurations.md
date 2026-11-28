# Panduan: Konfigurasi Laporan

## Gambaran Umum

Konfigurasi Laporan adalah modul untuk mendefinisikan templat dan tata letak laporan yang dapat digunakan ulang. Setiap konfigurasi memiliki Kode (kode unik), Nama (nama konfigurasi), dan pengaturan tata letak laporan seperti pemilihan akun, pengelompokan, subtotal, dan format tampilan.

Modul ini memungkinkan akuntan membuat struktur laporan kustom tanpa perubahan kode program. Laporan seperti Neraca, Laba Rugi, dan Neraca Saldo dapat mereferensikan konfigurasi ini untuk menampilkan data sesuai kebutuhan bisnis.

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Konfigurasi Laporan | `/report-configurations` | Kelola templat dan tata letak laporan (tambah, ubah, hapus, lihat rincian) |

Untuk mengakses modul ini, pengguna memerlukan izin akses `report_configuration`. Modul ini berada di bawah grup menu Akuntansi.

---

## 1. Melihat Daftar Konfigurasi Laporan

Halaman Konfigurasi Laporan menampilkan tabel semua konfigurasi dengan kolom:

| Kolom | Penjelasan | Dapat Diurutkan |
|-------|------------|-----------------|
| Code | Kode unik konfigurasi | Ya |
| Name | Nama konfigurasi | Ya |
| Actions | Tombol Lihat, Ubah, Hapus | Tidak |

### Fitur pada Tabel

| Fitur | Deskripsi |
|-------|-----------|
| Pencarian | Filter berdasarkan kode atau nama |
| Pengurutan | Klik judul kolom Code atau Name untuk pengurutan |
| Penomoran Halaman | Navigasi halaman untuk data yang banyak |
| Ekspor | Unduh data ke file Excel |

---

## 2. Menambah Konfigurasi Baru

1. Buka halaman **Konfigurasi Laporan** (`/report-configurations`)
2. Klik tombol **Tambah** di bagian atas tabel
3. Isi formulir dengan data konfigurasi:

| Kolom | Keterangan | Wajib |
|-------|------------|-------|
| Code | Kode unik untuk konfigurasi (contoh: `BS-STD`, `PL-DETAIL`) | Ya |
| Name | Nama deskriptif konfigurasi (contoh: "Balance Sheet Standard", "P&L Detailed") | Ya |

4. Klik **Simpan** untuk menyimpan

### Validasi Formulir

- Code tidak boleh kosong dan harus unik
- Name tidak boleh kosong
- Code hanya boleh berisi huruf, angka, dan tanda hubung/garis bawah

---

## 3. Melihat Rincian Konfigurasi

1. Klik tombol **Lihat** (ikon mata) pada baris konfigurasi
2. Dialog rincian akan muncul menampilkan informasi:

Informasi yang ditampilkan:
- Code
- Name
- Created At
- Updated At

---

## 4. Mengubah Konfigurasi

1. Klik tombol **Ubah** (ikon pensil) pada baris konfigurasi
2. Formulir ubah akan muncul dengan data yang sudah terisi
3. Ubah kolom yang diperlukan
4. Klik **Simpan** untuk menyimpan perubahan

### Catatan Ubah

- Code dapat diubah selama masih unik
- Perubahan konfigurasi akan mempengaruhi laporan yang menggunakan konfigurasi tersebut

---

## 5. Menghapus Konfigurasi

1. Klik tombol **Hapus** (ikon tempat sampah) pada baris konfigurasi
2. Konfirmasi penghapusan pada dialog yang muncul
3. Klik **Hapus** untuk menghapus permanen

### Peringatan Penghapusan

Konfigurasi **tidak bisa dihapus** jika:
- Sudah direferensikan oleh laporan keuangan aktif
- Memiliki riwayat penggunaan dalam periode yang sudah ditutup

---

## 6. Ekspor Data Konfigurasi

1. Klik tombol **Ekspor** di bagian atas tabel
2. File Excel akan diunduh dengan semua data konfigurasi

### Kolom dalam Ekspor

File Excel berisi kolom:
- ID
- Code
- Name
- Created At
- Updated At

Ekspor menggunakan endpoint `/api/report-configurations/export` dan mengikuti filter yang aktif di tabel.

---

## 7. Penggunaan Konfigurasi dalam Laporan

Konfigurasi laporan dapat direferensikan oleh berbagai laporan keuangan:

### Neraca

Laporan neraca dapat menggunakan konfigurasi untuk:
- Menentukan akun-akun yang termasuk dalam Aset, Liabilitas, dan Ekuitas
- Mengatur pengelompokan akun (Aset Lancar, Aset Tetap, dll)
- Menentukan posisi subtotal dan total

### Laba Rugi

Laporan laba rugi dapat menggunakan konfigurasi untuk:
- Menentukan akun-akun Pendapatan dan Beban
- Mengatur pengelompokan (Pendapatan Operasional, Pendapatan Lain, dll)
- Menghitung Laba Kotor, Laba Operasi, Laba Bersih

### Neraca Saldo

Laporan neraca saldo dapat menggunakan konfigurasi untuk:
- Memilih akun-akun yang ditampilkan
- Mengatur format tampilan (dengan atau tanpa saldo awal)

---

## 8. Praktik Terbaik Penamaan Konfigurasi

### Penamaan Kode

Gunakan format yang konsisten dan mudah dipahami:

| Tipe Laporan | Contoh Kode | Penjelasan |
|--------------|-------------|------------|
| Neraca | `BS-STD`, `BS-DETAIL` | Versi standar vs rinci |
| Laba Rugi | `IS-STD`, `IS-MONTHLY` | Versi standar vs perbandingan bulanan |
| Neraca Saldo | `TB-STD`, `TB-WITH-OPENING` | Versi standar vs dengan saldo awal |

### Penamaan Nama

Gunakan nama yang deskriptif:

- "Balance Sheet - Standard Format"
- "Income Statement - Monthly Comparison"
- "Trial Balance - With Opening Balance"

---

## FAQ

**Q: Apakah konfigurasi yang dihapus bisa dikembalikan?**

Tidak. Penghapusan konfigurasi bersifat permanen. Pastikan konfigurasi tidak digunakan oleh laporan aktif sebelum menghapus.

**Q: Bisakah satu konfigurasi digunakan untuk beberapa laporan?**

Ya. Satu konfigurasi dapat direferensikan oleh beberapa laporan dengan tipe yang sama. Misalnya, konfigurasi Balance Sheet Standard dapat digunakan untuk laporan bulanan maupun tahunan.

**Q: Bagaimana cara membuat format laporan kustom untuk audit?**

Buat konfigurasi baru dengan Code seperti `BS-AUDIT-2025` atau `IS-AUDIT-Q4`. Sesuaikan pengelompokan akun sesuai kebutuhan auditor. Simpan konfigurasi tersebut untuk referensi di masa depan.

**Q: Apakah ada batasan jumlah konfigurasi?**

Tidak ada batasan teknis. Namun, disarankan untuk membuat konfigurasi yang benar-benar dibutuhkan dan menghapus konfigurasi yang tidak digunakan untuk menjaga kerapian daftar.

**Q: Bagaimana jika konfigurasi yang digunakan sudah diubah?**

Perubahan pada konfigurasi akan langsung berlaku untuk laporan yang menggunakannya. Jika laporan historis memerlukan format lama, buat konfigurasi baru dengan versi berbeda daripada mengubah konfigurasi yang ada.

**Q: Bisakah konfigurasi disalin atau diduplikasi?**

Saat ini belum ada fitur duplikat. Untuk membuat variasi konfigurasi, buat konfigurasi baru dengan kode dan nama yang berbeda, lalu sesuaikan pengaturannya.

**Q: Apakah konfigurasi yang digunakan di laporan bisa diubah?**

Ya, tapi hati-hati. Perubahan akan langsung berdampak pada tampilan laporan. Disarankan untuk membuat konfigurasi baru daripada mengubah konfigurasi yang sudah digunakan di laporan aktif.

**Q: Bagaimana cara memilih konfigurasi yang tepat untuk laporan saya?**

1. Tentukan tipe laporan (Neraca, Laba Rugi, Neraca Saldo).
2. Pilih konfigurasi yang sesuai dengan standar akuntansi yang digunakan.
3. Lihat pratinjau tata letak di rincian konfigurasi.
4. Jika tidak ada yang cocok, buat konfigurasi baru dengan pengaturan kustom.

**Q: Apakah format pengelompokan bisa diubah setelah konfigurasi dibuat?**

Ya. Ubah konfigurasi dan ubah pengaturan pengelompokan (kode akun, subtotal, judul bagian). Simpan perubahan dan format baru langsung berlaku di laporan.

**Q: Bisakah menggunakan versi COA berbeda untuk konfigurasi yang sama?**

Konfigurasi tidak terikat ke versi COA tertentu. Konfigurasi menggunakan kode akun — pastikan kode akun yang direferensikan ada di versi COA yang digunakan laporan.

---

## Pemecahan Masalah

### Konfigurasi tidak muncul di daftar pilihan laporan

Pastikan konfigurasi sudah tersimpan dengan benar. Muat ulang halaman laporan dan periksa kembali daftar pilihan konfigurasi.

### Galat "Code already exists" saat menyimpan

Code yang dimasukkan sudah digunakan oleh konfigurasi lain. Gunakan code yang berbeda atau ubah konfigurasi yang ada.

### Laporan tidak sesuai dengan konfigurasi

Periksa apakah laporan menggunakan konfigurasi yang benar. Buka rincian konfigurasi untuk memverifikasi pengaturan tata letak.

### Ekspor tidak menghasilkan file

Periksa koneksi internet dan pastikan browser tidak memblokir unduhan. Coba gunakan browser lain atau hapus cache browser.
