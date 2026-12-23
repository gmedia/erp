# Panduan: Karyawan

## Gambaran Umum

Modul Karyawan mengelola **data karyawan** lengkap — NIK, nama, email, telepon, departemen, jabatan, cabang, gaji, status kepegawaian, dan tanggal masuk. Modul ini mendukung pencatatan karyawan Tetap dan Magang, dengan fitur ekspor ke Excel dan impor massal dari file CSV/Excel.

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Karyawan | `/employees` | Kelola data karyawan |
| Impor Karyawan | `/api/employees/import` | Impor massal dari Excel/CSV |

---

## 1. Menambah Karyawan Baru

### Langkah-langkah

1. Buka menu **Karyawan** → klik **Tambah**
2. Isi formulir dengan data karyawan:

   **Informasi Dasar:**
   - **Employee ID (NIK)** — Nomor induk karyawan (contoh: `EMP-001`)
   - **Name** — Nama lengkap karyawan
   - **Email** — Alamat email (contoh: `john.doe@example.com`)
   - **Phone** — Nomor telepon (contoh: `+1 (555) 123-4567`)

   **Informasi Kepegawaian:**
   - **Status Kepegawaian** — Status kepegawaian: `regular` atau `intern`
   - **Departemen** — Departemen tempat karyawan bekerja (pilih dari daftar pilihan)
   - **Jabatan** — Posisi/jabatan karyawan (pilih dari daftar pilihan)
   - **Cabang** — Cabang tempat karyawan bekerja (pilih dari daftar pilihan)
   - **Gaji** — Gaji karyawan (opsional, format: Rp). Nilai ini menjadi **Gaji Pokok** pada penggajian; perubahannya berlaku sejak awal bulan ini

   **Tanggal:**
   - **Tanggal Masuk** — Tanggal masuk kerja (wajib, tidak bisa lebih dari hari ini)
   - **Tanggal Berakhir** — tanggal berakhir kepegawaian (opsional)

3. Klik **Simpan** — karyawan tersimpan dengan data lengkap

### Validasi Formulir

| Kolom | Validasi |
|-------|----------|
| Employee ID (NIK) | Wajib diisi |
| Name | Wajib diisi |
| Email | Format email valid |
| Phone | Opsional |
| Departemen | Wajib dipilih |
| Jabatan | Wajib dipilih |
| Cabang | Wajib dipilih |
| Gaji | Angka positif (opsional) |
| Tanggal Masuk | Tanggal valid, tidak melebihi hari ini |
| Tanggal Berakhir | Opsional, format tanggal valid |

---

## 2. Melihat Rincian Karyawan

1. Buka menu **Karyawan**
2. Cari karyawan yang ingin dilihat menggunakan pencarian atau filter
3. Klik ikon **Lihat** (mata) pada baris karyawan tersebut
4. Dialog rincian akan menampilkan semua informasi karyawan

### Informasi yang Ditampilkan

- NIK (Employee ID)
- Nama lengkap
- Email dan telepon
- Status kepegawaian (Tetap/Magang)
- Departemen, jabatan, dan cabang
- Gaji (format Rupiah)
- Tanggal Masuk
- Tanggal Berakhir (jika ada)

---

## 3. Mengubah Data Karyawan

1. Buka menu **Karyawan**
2. Cari karyawan yang ingin diubah
3. Klik ikon **Ubah** (pensil) pada baris karyawan
4. Formulir ubah akan terbuka dengan data karyawan yang sudah terisi
5. Ubah kolom yang diperlukan
6. Klik **Simpan** untuk menyimpan perubahan

---

## 4. Menghapus Karyawan

1. Buka menu **Karyawan**
2. Cari karyawan yang ingin dihapus
3. Klik ikon **Hapus** (tempat sampah) pada baris karyawan
4. Konfirmasi penghapusan pada dialog yang muncul
5. Karyawan akan terhapus dari daftar

> **Catatan**: Hapus karyawan hanya jika data tidak diperlukan untuk riwayat transaksi atau laporan.

---

## 5. Pencarian dan Filter

### Pencarian

Ketik kata kunci pada kolom **Cari karyawan...** untuk mencari berdasarkan:
- NIK (Employee ID)
- Nama
- Email
- Telepon

### Filter Tersedia

| Filter | Penjelasan |
|--------|------------|
| **Departemen** | Filter berdasarkan departemen |
| **Jabatan** | Filter berdasarkan posisi/jabatan |
| **Cabang** | Filter berdasarkan cabang |
| **Status** | Filter berdasarkan status kepegawaian: Tetap atau Magang |

### Menggunakan Filter

1. Klik kolom filter yang ingin digunakan
2. Pilih nilai dari daftar pilihan (misal: Departemen = "Keuangan")
3. Tabel akan otomatis menampilkan hasil yang sesuai
4. Kombinasi filter bisa digunakan untuk pencarian lebih spesifik

---

## 6. Pengurutan Kolom

Klik judul kolom untuk mengurutkan data. Kolom yang bisa diurutkan:

| Kolom | Penjelasan |
|-------|------------|
| **NIK** | Urutkan berdasarkan Employee ID |
| **Name** | Urutkan berdasarkan nama |
| **Email** | Urutkan berdasarkan email |
| **Phone** | Urutkan berdasarkan nomor telepon |
| **Departemen** | Urutkan berdasarkan nama departemen |
| **Jabatan** | Urutkan berdasarkan nama posisi |
| **Cabang** | Urutkan berdasarkan nama cabang |
| **Gaji** | Urutkan berdasarkan gaji |
| **Status** | Urutkan berdasarkan status kepegawaian |
| **Tanggal Masuk** | Urutkan berdasarkan tanggal masuk |

Klik kolom sekali untuk menaik (A-Z, 0-9), klik lagi untuk menurun (Z-A, 9-0).

---

## 7. Ekspor ke Excel

1. Buka menu **Karyawan**
2. Terapkan filter jika ingin mengekspor data tertentu
3. Klik tombol **Ekspor** pada bilah alat
4. File Excel (.xlsx) akan diunduh dengan semua kolom data

### Kolom dalam File Ekspor

| Kolom | Penjelasan |
|-------|------------|
| ID | ID internal sistem |
| NIK | Employee ID karyawan |
| Name | Nama lengkap |
| Email | Alamat email |
| Phone | Nomor telepon |
| Department | Nama departemen |
| Position | Nama posisi/jabatan |
| Branch | Nama cabang |
| Salary | Gaji dalam Rupiah |
| Status | Status kepegawaian (Tetap/Magang) |
| Hire Date | Tanggal masuk |
| Created At | Tanggal data dibuat |
| Updated At | Tanggal data terakhir diperbarui |

---

## 8. Impor Massal

### Langkah Impor

1. Buka menu **Karyawan** → klik tombol **Impor Karyawan**
2. Dialog impor akan muncul

3. Unduh templat impor jika diperlukan:
   - Klik **Unduh Templat** untuk mendapatkan file Excel contoh
   - Templat berisi judul kolom yang diperlukan

4. Isi file templat dengan data karyawan:
   - Pastikan judul kolom sesuai dengan templat
   - `department`, `position`, `branch` harus berisi nama yang sudah ada di sistem

5. Unggah file:
   - Klik **Pilih File** atau seret dan lepas file ke area unggah
   - Format yang diterima: Excel (.xlsx, .xls) atau CSV (.csv)

6. Klik **Impor** untuk memproses

7. Sistem akan menampilkan hasil impor:
   - Jumlah catatan berhasil
   - Jumlah catatan gagal (jika ada)
   - Rincian galat untuk catatan gagal

### Judul Kolom Impor

| Judul Kolom | Wajib | Penjelasan |
|--------|-------|------------|
| `employee_id` | Ya | NIK karyawan |
| `name` | Ya | Nama lengkap |
| `email` | Ya | Email valid |
| `phone` | Opsional | Nomor telepon |
| `department` | Ya | Nama departemen (harus ada di sistem) |
| `position` | Ya | Nama posisi (harus ada di sistem) |
| `branch` | Ya | Nama cabang (harus ada di sistem) |
| `salary` | Opsional | Gaji (angka) |
| `hire_date` | Ya | Format: YYYY-MM-DD (contoh: 2026-01-15) |
| `employment_status` | Ya | `regular` atau `intern` |
| `termination_date` | Opsional | Format: YYYY-MM-DD |

### Validasi Impor

| Validasi | Penjelasan |
|----------|------------|
| Departemen harus ada | Nama departemen harus sudah ada di sistem |
| Jabatan harus ada | Nama posisi harus sudah ada di sistem |
| Cabang harus ada | Nama cabang harus sudah ada di sistem |
| Format email | Email harus format valid |
| Status kepegawaian | Harus `regular` atau `intern` |
| Format tanggal masuk | Format YYYY-MM-DD, tidak melebihi hari ini |

---

## 9. Pemilihan Kotak Centang

### Pilih Baris Individual

1. Klik kotak centang pada baris karyawan untuk memilih satu catatan
2. Kotak centang di judul kolom tidak tersedia untuk modul Karyawan (hanya pemilihan baris)

### Aksi Massal dengan Kotak Centang

Kotak centang digunakan untuk:
- Pilih banyak untuk operasi batch
- Menandai catatan untuk tinjauan

---

## 10. Izin Akses

| Izin Akses | Akses |
|-----------|-------|
| `employee` | Lihat & daftar karyawan |
| `employee.create` | Membuat karyawan baru |
| `employee.edit` | Mengubah karyawan |
| `employee.delete` | Menghapus karyawan |

> **Catatan**: Pastikan pengguna memiliki izin akses yang sesuai untuk menjalankan fungsi yang diperlukan.

### Batas Cabang

- Pengguna yang tercatat di satu cabang hanya melihat, mengubah, mengekspor, dan mengatur izin karyawan yang penempatannya saat ini di cabang itu.
- Karyawan barunya selalu masuk ke cabang itu. Baris impor untuk cabang lain ditolak.
- Pemegang izin `view_all_branches` dan pengguna tanpa cabang melihat semua cabang di perusahaannya.
- Form lintas cabang, mis. mutasi aset dan transfer stok, tetap bisa memilih karyawan cabang lain di perusahaan yang sama. Pilihannya hanya memuat NIK dan nama.

---

## FAQ & Tips

**Q: Apa saja kolom wajib yang harus diisi saat menambah karyawan baru?**

Kolom wajib: NIK (Employee ID), Name, Email, Departemen, Jabatan, Cabang, Tanggal Masuk, dan Status Kepegawaian. Pastikan departemen, posisi, dan cabang sudah tersedia di sistem sebelum membuat karyawan baru.

**Q: Apa perbedaan antara status Tetap dan Magang?**

Status Tetap untuk karyawan tetap atau kontrak penuh waktu. Status Magang untuk peserta magang atau pelatihan dengan masa kerja terbatas. Keduanya memiliki akses dan hak yang berbeda dalam sistem tergantung konfigurasi izin akses.

**Q: Bagaimana format NIK yang benar?**

NIK bebas format, namun disarankan menggunakan awalan dan nomor urut untuk konsistensi. Contoh: `EMP-001`, `REG-2026-001`, atau `INT-001` untuk peserta magang. NIK harus unik dan tidak boleh duplikat.

**Q: Bisakah satu karyawan dipindahkan ke departemen atau cabang lain?**

Ya, ubah data karyawan dan ganti kolom Departemen atau Cabang. Pengguna yang tercatat di satu cabang perlu izin `view_all_branches` untuk mengganti Cabang; tanpa izin itu cabangnya tidak berubah. Perubahan akan langsung tercermin di semua laporan yang memfilter berdasarkan departemen atau cabang tersebut.

**Q: Bagaimana cara mencari karyawan dengan kombinasi filter?**

Gunakan beberapa filter sekaligus. Misalnya, pilih Departemen = "Keuangan", Jabatan = "Manajer", dan Status = "Tetap" untuk menampilkan semua manajer tetap di departemen Keuangan. Klik Atur ulang untuk menghapus semua filter.

**Q: Apa yang harus disiapkan sebelum impor data karyawan massal?**

Siapkan data master referensi terlebih dahulu: Departemen, Jabatan, dan Cabang harus sudah ada di sistem. Nama pada file impor harus sama persis dengan nama di sistem (peka huruf besar-kecil). Unduh templat impor untuk memastikan format judul kolom yang benar.

**Q: Bagaimana cara menghubungkan aset dengan karyawan?**

Di modul Aset, setiap aset bisa ditugaskan ke karyawan melalui kolom Employee. Pilih karyawan dari daftar pilihan saat membuat atau mengubah aset. Aset yang sudah ditugaskan akan tampil di profil karyawan dan bisa dilacak riwayat mutasinya melalui modul Mutasi Aset.

**Q: Apakah data gaji karyawan bisa dilihat semua pengguna?**

Tidak. Data gaji hanya terlihat oleh pengguna yang memiliki izin akses `employee` atau `employee.edit`. Pengguna dengan izin akses terbatas tidak bisa mengakses informasi sensitif seperti gaji.

**Q: Bagaimana menangani karyawan yang mengundurkan diri atau berhenti?**

Isi kolom Tanggal Berakhir dengan tanggal terakhir kerja. Ini menandakan karyawan sudah tidak aktif tanpa perlu menghapus data. Data historis tetap tersimpan untuk keperluan laporan dan jejak audit.

**Q: Bisakah impor file dengan format bahasa Indonesia?**

Judul kolom harus mengikuti templat yang disediakan (dalam bahasa Inggris): `employee_id`, `name`, `email`, `department`, `position`, `branch`, `salary`, `hire_date`, `employment_status`, `termination_date`, `phone`. Isi data boleh dalam bahasa Indonesia.

**Q: Bagaimana cara ekspor hanya karyawan tertentu?**

Terapkan filter terlebih dahulu (misalnya Departemen = "Penjualan"), lalu klik Ekspor. File Excel hanya akan berisi data yang sesuai dengan filter aktif. Untuk ekspor semua data, kosongkan semua filter sebelum klik Ekspor.

**Q: Apa yang terjadi jika impor gagal sebagian?**

Sistem akan menampilkan rincian galat untuk setiap baris yang gagal beserta alasan validasinya. Perbaiki data pada file impor dan unggah ulang. Baris yang berhasil tidak perlu diunggah ulang karena sudah tersimpan.
