# Panduan: Mutasi Aset

## Gambaran Umum

Modul Mutasi Aset mencatat **riwayat perpindahan aset** — setiap kali aset dipindahkan, ditugaskan ke karyawan, atau dikembalikan ke lokasi semula. Setiap mutasi mencatat aset yang dipindahkan, tipe perpindahan (`Transfer`/`Assignment`/`Return`), lokasi asal, lokasi tujuan, tanggal perpindahan, catatan/referensi, dan PIC (Person In Charge) yang bertanggung jawab. Modul ini mempertahankan jejak audit lengkap tentang di mana setiap aset pernah berada dan siapa yang bertanggung jawab pada setiap periode.

Fitur utama:
- Pencatatan tiga tipe mutasi: Transfer, Penugasan, Pengembalian
- Relasi ke Aset, Lokasi (asal dan tujuan), dan Karyawan (PIC)
- Ekspor data ke Excel
- Dialog lihat rincian setiap mutasi
- Pencarian dan filter untuk pencarian cepat
- Pengurutan pada kolom Aset, Tipe, Tanggal, Ref/Catatan, PIC

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Mutasi Aset | `/asset-movements` | Kelola riwayat perpindahan aset |

Modul ini berada dalam grup menu **Aset**.

---

## 1. Menambah Mutasi Aset Baru

### Langkah-langkah

1. Buka menu **Mutasi Aset** → klik **Tambah**
2. Isi formulir dengan data perpindahan:

   **Informasi Perpindahan:**
   - **Aset** — Pilih aset yang dipindahkan dari daftar pilihan pencarian (AsyncSelectField, cari berdasarkan kode/nama aset)
   - **Tipe** — Pilih tipe perpindahan:
     - `Transfer` — Aset dipindahkan dari satu lokasi ke lokasi lain
     - `Assignment` — Aset ditugaskan/diberikan ke karyawan tertentu
     - `Return` — Aset dikembalikan ke lokasi semula
   - **Tanggal** — Tanggal perpindahan terjadi
   - **Asal** — Lokasi asal aset sebelum dipindahkan (pilih dari daftar lokasi)
   - **Tujuan** — Lokasi tujuan aset setelah dipindahkan (pilih dari daftar lokasi)
   - **Ref/Catatan** — Nomor referensi atau catatan tambahan (opsional)
   - **PIC** — Person In Charge, karyawan yang bertanggung jawab atas perpindahan ini (pilih dari daftar karyawan)

3. Klik **Simpan** — mutasi tersimpan dan muncul di tabel

### Validasi Formulir

| Kolom | Validasi |
|-------|----------|
| Aset | Wajib dipilih |
| Tipe | Wajib dipilih (Transfer/Penugasan/Pengembalian) |
| Tanggal | Wajib diisi, format tanggal valid |
| Asal | Wajib dipilih |
| Tujuan | Wajib dipilih |
| Ref/Catatan | Opsional, teks bebas |
| PIC | Wajib dipilih |

---

## 2. Melihat Rincian Mutasi Aset

1. Buka menu **Mutasi Aset**
2. Cari mutasi yang ingin dilihat menggunakan pencarian atau filter
3. Klik ikon **Lihat** (mata) pada baris mutasi tersebut
4. Dialog rincian akan menampilkan semua informasi mutasi

### Informasi yang Ditampilkan

- Nama/Kode aset yang dipindahkan
- Tipe perpindahan (Transfer/Penugasan/Pengembalian)
- Tanggal perpindahan
- Lokasi asal (Asal)
- Lokasi tujuan (Tujuan)
- Referensi atau catatan
- PIC yang bertanggung jawab
- Tanggal data dibuat dan terakhir diperbarui

---

## 3. Mengubah Mutasi Aset

1. Buka menu **Mutasi Aset**
2. Cari mutasi yang ingin diubah
3. Klik ikon **Ubah** (pensil) pada baris mutasi
4. Formulir ubah akan terbuka dengan data mutasi yang sudah terisi
5. Ubah kolom yang diperlukan
6. Klik **Simpan** untuk menyimpan perubahan

---

## 4. Menghapus Mutasi Aset

1. Buka menu **Mutasi Aset**
2. Cari mutasi yang ingin dihapus
3. Klik ikon **Hapus** (tempat sampah) pada baris mutasi
4. Konfirmasi penghapusan pada dialog yang muncul
5. Mutasi akan terhapus dari daftar

> **Catatan**: Hapus mutasi hanya jika data tidak diperlukan untuk riwayat jejak audit aset. Pertimbangkan bahwa modul ini berfungsi sebagai catatan riwayat perpindahan.

---

## 5. Pencarian dan Filter

### Pencarian

Ketik kata kunci pada kolom **Cari mutasi...** untuk mencari berdasarkan:
- Nama atau kode aset
- Tipe mutasi (Transfer/Penugasan/Pengembalian)
- Referensi atau catatan
- Nama PIC

### Filter Tersedia

| Filter | Penjelasan |
|--------|------------|
| **Tipe** | Filter berdasarkan tipe mutasi: Transfer, Penugasan, atau Pengembalian |
| **Rentang Tanggal** | Filter berdasarkan rentang tanggal perpindahan |

### Menggunakan Filter

1. Klik kolom filter yang ingin digunakan
2. Pilih nilai dari daftar pilihan (misal: Tipe = "Transfer")
3. Tabel akan otomatis menampilkan hasil yang sesuai
4. Kombinasi filter bisa digunakan untuk pencarian lebih spesifik (contoh: Tipe = Penugasan dan rentang tanggal bulan ini)

---

## 6. Pengurutan Kolom

Klik judul kolom untuk mengurutkan data. Kolom yang bisa diurutkan:

| Kolom | Penjelasan |
|-------|------------|
| **Aset** | Urutkan berdasarkan nama/kode aset |
| **Tipe** | Urutkan berdasarkan tipe mutasi |
| **Tanggal** | Urutkan berdasarkan tanggal perpindahan |
| **Ref/Catatan** | Urutkan berdasarkan referensi atau catatan |
| **PIC** | Urutkan berdasarkan nama PIC |

Kolom **Asal** dan **Tujuan** tidak mendukung pengurutan.

Klik kolom sekali untuk menaik (A-Z, 0-9), klik lagi untuk menurun (Z-A, 9-0).

---

## 7. Ekspor ke Excel

1. Buka menu **Mutasi Aset**
2. Terapkan filter jika ingin mengekspor data tertentu
3. Klik tombol **Ekspor** pada bilah alat
4. File Excel (.xlsx) akan diunduh dengan semua kolom data

### Kolom dalam File Ekspor

| Kolom | Penjelasan |
|-------|------------|
| ID | ID internal sistem |
| Asset | Nama/kode aset |
| Type | Tipe mutasi (Transfer/Assignment/Return) |
| Date | Tanggal perpindahan |
| Origin | Lokasi asal |
| Destination | Lokasi tujuan |
| Ref/Notes | Referensi atau catatan |
| PIC | Nama karyawan yang bertanggung jawab |
| Created At | Tanggal data dibuat |
| Updated At | Tanggal data terakhir diperbarui |

---

## 8. Izin Akses

| Izin Akses | Akses |
|-----------|-------|
| `asset_movement` | Lihat & daftar mutasi aset |
| `asset_movement.create` | Membuat mutasi aset baru |
| `asset_movement.edit` | Mengubah mutasi aset |
| `asset_movement.delete` | Menghapus mutasi aset |

> **Catatan**: Pastikan pengguna memiliki izin akses yang sesuai untuk menjalankan fungsi yang diperlukan. Izin akses `asset_movement` minimal diperlukan untuk melihat daftar mutasi.

### Batas Cabang

- Pengguna yang tercatat di satu cabang melihat mutasi yang berasal dari atau menuju cabangnya. Mutasi antar cabang tampil di kedua cabang.
- Ia hanya bisa memutasi aset cabangnya, tetapi boleh memilih cabang tujuan dan karyawan penerima dari cabang lain di perusahaan yang sama.
- Pemegang izin `view_all_branches` dan pengguna tanpa cabang melihat semua cabang di perusahaannya.

---

## FAQ & Tips

### Apa perbedaan tipe Transfer, Assignment, dan Return?

- **Transfer**: Aset dipindahkan dari satu lokasi fisik ke lokasi fisik lain (contoh: dari Gudang A ke Gudang B). Tidak melibatkan penugasan ke karyawan.
- **Assignment**: Aset ditugaskan/diberikan ke karyawan tertentu sebagai penanggung jawab. Biasanya disertai lokasi tujuan tempat karyawan tersebut berada.
- **Return**: Aset dikembalikan dari karyawan ke lokasi semula atau ke lokasi penyimpanan.

### Apakah Asal dan Tujuan bisa sama?

Tidak. Lokasi asal dan tujuan harus berbeda untuk setiap mutasi. Sistem akan memvalidasi bahwa kedua lokasi tidak sama.

### Bagaimana cara melihat riwayat perpindahan satu aset tertentu?

Gunakan kolom pencarian dan ketik nama atau kode aset. Semua mutasi yang melibatkan aset tersebut akan ditampilkan. Bisa dikombinasikan dengan filter Tipe atau rentang tanggal untuk mempersempit hasil.

### Apakah mutasi otomatis mengubah lokasi aset saat ini?

Modul Mutasi Aset berfungsi sebagai catatan historis perpindahan. Perubahan lokasi aset pada data master Aset mungkin memerlukan proses terpisah. Mutasi ini menyediakan jejak audit untuk melacak riwayat.

### Siapa yang bisa menjadi PIC?

PIC dipilih dari daftar karyawan yang sudah terdaftar di sistem. Pastikan karyawan sudah dibuat di modul Karyawan sebelum mencatat mutasi.

### Bisakah saya ekspor data mutasi untuk periode tertentu?

Ya. Terapkan filter rentang tanggal terlebih dahulu, lalu klik Ekspor. File Excel hanya akan berisi data sesuai filter yang diterapkan.

### Bagaimana jika lokasi asal atau tujuan belum ada di sistem?

Lokasi (Lokasi Aset) harus dibuat terlebih dahulu di modul Lokasi Aset sebelum bisa digunakan di Mutasi Aset. Buka menu Lokasi Aset untuk menambah lokasi baru.

### Apakah data mutasi yang sudah dihapus bisa dikembalikan?

Tidak. Penghapusan bersifat permanen. Ekspor data sebelum menghapus jika diperlukan untuk keperluan audit.

### Kolom mana yang tidak bisa diurutkan?

Kolom Asal dan Tujuan tidak mendukung pengurutan. Gunakan pencarian atau filter untuk menemukan mutasi berdasarkan lokasi tertentu.

---

> **Butuh bantuan?** Hubungi administrator sistem jika mengalami kendala izin akses atau galat saat menggunakan modul Mutasi Aset.

## FAQ & Tips

**Q:** Bagaimana cara membatalkan atau mengoreksi mutasi yang salah input?

**J:** Saat ini sistem tidak menyediakan fitur "batal" atau "void" untuk mutasi. Jika terjadi kesalahan input, Anda dapat menghapus mutasi yang salah (klik ikon Hapus) lalu membuat mutasi baru dengan data yang benar. Pastikan Anda memiliki izin akses `asset_movement.delete`. Sebelum menghapus, catat atau ekspor data mutasi tersebut sebagai arsip.

**Q:** Apakah bisa mencatat mutasi untuk banyak aset sekaligus?

**J:** Tidak. Setiap mutasi hanya mencatat perpindahan untuk satu aset. Jika Anda perlu memindahkan banyak aset sekaligus (misalnya pemindahan satu ruangan penuh), Anda harus membuat mutasi terpisah untuk setiap aset. Gunakan Ref/Catatan dengan kode batch yang sama untuk mengelompokkan mutasi terkait.

**Q:** Bagaimana cara menemukan aset yang sedang berada di lokasi tertentu saat ini?

**J:** Modul Mutasi Aset mencatat riwayat perpindahan, bukan lokasi terkini aset. Untuk melihat lokasi terkini aset, buka modul Aset dan gunakan filter berdasarkan Lokasi. Anda juga bisa menggunakan modul Lokasi Aset untuk melihat daftar aset yang tercatat di suatu lokasi.

**Q:** Apa yang harus diisi pada kolom Ref/Catatan?

**J:** Kolom Ref/Catatan bersifat opsional dan dapat diisi dengan nomor dokumen pendukung (seperti nomor BAST, surat perintah, atau nomor tiket internal), alasan perpindahan, atau catatan tambahan lainnya. Isi kolom ini secara konsisten untuk memudahkan pelacakan dan audit di kemudian hari.

**Q:** Apakah mutasi dengan tipe Assignment akan otomatis muncul di profil karyawan?

**J:** Modul Mutasi Aset mencatat PIC (Person In Charge) sebagai referensi. Untuk melihat aset yang ditugaskan ke seorang karyawan, gunakan pencarian dengan nama karyawan tersebut pada kolom pencarian mutasi, atau buka modul Aset dan filter berdasarkan Karyawan. Data mutasi tidak otomatis muncul di modul Karyawan.

**Q:** Bagaimana cara terbaik melacak pergerakan aset bernilai tinggi?

**J:** Untuk aset bernilai tinggi, terapkan praktik berikut: (1) selalu isi Ref/Catatan dengan nomor dokumen pendukung, (2) gunakan filter rentang tanggal dan pencarian secara berkala untuk memantau frekuensi perpindahan, (3) ekspor data mutasi ke Excel setiap bulan sebagai arsip eksternal, (4) pastikan PIC yang ditunjuk adalah karyawan yang benar-benar bertanggung jawab, dan (5) koordinasikan dengan modul Pemeliharaan Aset jika aset memerlukan pengecekan setelah perpindahan.

**Q:** Bagaimana cara memastikan data mutasi sudah sesuai sebelum disimpan?

**J:** Periksa kembali kolom berikut sebelum klik Simpan: (1) Aset yang dipilih sudah benar, (2) Tipe mutasi sesuai dengan konteks perpindahan, (3) Tanggal sesuai dengan tanggal aktual perpindahan, (4) Asal dan Tujuan berbeda dan sesuai fakta, (5) PIC adalah karyawan yang tepat. Gunakan fitur Lihat setelah menyimpan untuk verifikasi ulang data yang sudah masuk.

**Q:** Apakah mutasi bisa mempengaruhi laporan atau modul lain di sistem?

**J:** Modul Mutasi Aset berdiri sebagai catatan historis independen. Saat ini, data mutasi tidak secara otomatis mempengaruhi laporan keuangan, laporan aset, atau modul lainnya. Namun, data ini penting untuk audit internal dan dapat digunakan sebagai referensi silang saat melakukan Stock Opname Aset atau pemeriksaan fisik aset.

**Q:** Berapa lama data mutasi disimpan di sistem?

**J:** Data mutasi disimpan secara permanen selama tidak dihapus secara manual. Tidak ada mekanisme penghapusan otomatis atau arsip otomatis. Sistem dirancang untuk mempertahankan jejak audit lengkap seluruh riwayat perpindahan aset sejak pertama kali dicatat.

**Q:** Bagaimana cara membedakan mutasi yang baru dibuat dengan yang sudah lama?

**J:** Gunakan pengurutan pada kolom Tanggal untuk mengurutkan dari yang terbaru (klik judul Tanggal dua kali untuk menurun) atau dari yang terlama (sekali klik untuk menaik). Anda juga bisa menggunakan filter rentang tanggal untuk menampilkan mutasi dalam periode tertentu, misalnya bulan ini atau tahun ini saja.

**Q:** Bisakah saya melampirkan dokumen pendukung pada mutasi?

**J:** Ya. Saat membuat atau mengubah mutasi, gunakan kolom **Dokumen Pendukung** di bagian Referensi & Catatan untuk mengunggah file PDF, JPG, atau PNG (maksimal 5 MB). Dokumen yang telah diunggah dapat dibuka dari dialog rincian mutasi melalui tautan nama file. Satu mutasi hanya menyimpan satu dokumen pendukung; unggah file baru akan menggantikan file sebelumnya.
