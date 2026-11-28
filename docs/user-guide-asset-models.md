# Panduan: Model Aset

## Gambaran Umum

Model Aset adalah modul yang digunakan untuk mendefinisikan model atau tipe standar dari aset perusahaan. Setiap model aset berisi informasi seperti Model Name, Manufacturer, Category (referensi ke Kategori Aset), dan Specs (spesifikasi teknis). Model aset menjadi referensi saat membuat aset baru, karena dapat otomatis mengisi default untuk category, specs, dan useful life.

Modul ini merupakan bagian dari grup menu **Aset** dan memiliki izin akses `asset_model`. Dengan menggunakan model aset, proses input aset baru menjadi lebih cepat dan konsisten karena data standar sudah tersedia.

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Model Aset | `/asset-models` | Kelola model/tipe aset standar (tambah, ubah, hapus, lihat rincian) |
| Kategori Aset | `/asset-categories` | Kelola kategori aset (referensi untuk Model Aset) |
| Aset | `/assets` | Kelola data aset individual (menggunakan Model Aset sebagai referensi) |
| Lokasi Aset | `/asset-locations` | Kelola lokasi aset |
| Mutasi Aset | `/asset-movements` | Kelola pergerakan aset |
| Pemeliharaan Aset | `/asset-maintenances` | Kelola pemeliharaan aset |

Untuk mengakses menu Model Aset, pengguna harus memiliki izin akses `asset_model`.

---

## 1. Melihat Daftar Model Aset

Halaman Model Aset menampilkan tabel semua model aset dengan kolom:

| Kolom | Penjelasan | Dapat Diurutkan |
|-------|------------|-----------------|
| Model Name | Nama model atau tipe aset | Ya |
| Manufacturer | Produsen atau pembuat model aset | Ya |
| Category | Kategori aset dari Kategori Aset | Ya |
| Specs | Spesifikasi teknis model (kolom teks) | Tidak |
| Actions | Tombol Lihat, Ubah, Hapus | Tidak |

### Filter dan Pencarian

Gunakan filter di bagian atas tabel untuk menyaring data:

1. **Pencarian** - ketik nama model atau produsen untuk mencari model aset
2. **Kategori** - pilih kategori aset tertentu dari daftar pilihan

---

## 2. Menambah Model Aset Baru

1. Buka halaman **Model Aset** (`/asset-models`)
2. Klik tombol **Tambah** di bagian atas tabel
3. Isi formulir dengan data model aset:

| Kolom | Keterangan | Wajib |
|-------|------------|-------|
| Nama Model | Nama model atau tipe aset (contoh: Laptop Dell XPS 15) | Ya |
| Produsen | Nama produsen atau pembuat (contoh: Dell, HP, Lenovo) | Ya |
| Kategori | Pilih kategori dari daftar pilihan Kategori Aset | Ya |
| Spesifikasi | Spesifikasi teknis dalam bentuk teks (contoh: Intel i7, 16GB RAM, 512GB SSD) | Tidak |

4. Klik **Simpan** untuk menyimpan

### Validasi Formulir

- Nama Model harus unik dan tidak boleh kosong
- Kategori harus dipilih dari daftar pilihan Kategori Aset yang sudah ada
- Produsen tidak boleh kosong
- Spesifikasi bersifat opsional dan dapat diisi dengan teks panjang

---

## 3. Melihat Rincian Model Aset

1. Klik tombol **Lihat** (ikon mata) pada baris model aset
2. Dialog rincian akan muncul menampilkan semua informasi:

Informasi yang ditampilkan:
- Model Name
- Manufacturer
- Category (dengan tautan ke rincian kategori)
- Specs (jika ada)
- Created At, Updated At

---

## 4. Mengubah Model Aset

1. Klik tombol **Ubah** (ikon pensil) pada baris model aset
2. Formulir ubah akan muncul dengan data yang sudah terisi
3. Ubah kolom yang diperlukan
4. Klik **Simpan** untuk menyimpan perubahan

### Catatan Ubah

- Semua kolom bisa diubah kecuali ID
- Jika mengubah Kategori, pastikan kategori baru sudah ada di Kategori Aset
- Perubahan pada model aset tidak akan mengubah data aset individual yang sudah ada

---

## 5. Menghapus Model Aset

1. Klik tombol **Hapus** (ikon tempat sampah) pada baris model aset
2. Konfirmasi penghapusan pada dialog yang muncul
3. Klik **Hapus** untuk menghapus permanen

### Peringatan Penghapusan

Model aset **tidak bisa dihapus** jika:
- Sudah digunakan oleh aset individual di modul Aset
- Terdapat referensi dari modul lain

Hapus atau ubah semua aset yang menggunakan model tersebut sebelum menghapus.

---

## 6. Ekspor Data Model Aset

1. Klik tombol **Ekspor** di bagian atas tabel
2. File Excel akan diunduh dengan semua data model aset

### Kolom dalam Ekspor

File Excel berisi kolom:
- ID, Model Name, Manufacturer
- Category (nama kategori)
- Specs
- Created At, Updated At

Ekspor menggunakan endpoint `/api/asset-models/export` dan mengikuti filter yang aktif di tabel.

---

## 7. Integrasi dengan Modul Aset

Data model aset digunakan saat membuat aset baru di modul **Aset**:

### Penggunaan di Formulir Aset Baru

1. Kolom **Model Aset** di formulir aset memilih dari daftar model aset
2. Setelah memilih model, sistem dapat otomatis mengisi:
   - **Kategori** - dari kategori yang terdefinisi di model
   - **Spesifikasi** - dari spesifikasi yang terdefinisi di model
   - **Useful Life** - default useful life dari kategori model

### Manfaat Menggunakan Model Aset

- **Konsistensi** - semua aset dengan model yang sama memiliki spesifikasi seragam
- **Efisiensi** - input aset baru lebih cepat karena data default sudah tersedia
- **Akurasi** - mengurangi kesalahan input manual untuk kolom yang berulang

---

## FAQ & Tips

### Apakah model aset yang dihapus bisa dikembalikan?

Tidak. Penghapusan model aset bersifat permanen. Pastikan tidak ada aset yang menggunakan model tersebut sebelum menghapus.

### Bagaimana jika model aset sudah tidak diproduksi?

Model aset tetap bisa digunakan untuk mendokumentasikan aset yang sudah ada. Tidak ada status aktif/nonaktif untuk model aset. Jika ingin menyembunyikan dari daftar pilihan, pertimbangkan untuk mengubah nama atau menambah catatan di kolom Spesifikasi.

### Bisakah satu model aset memiliki beberapa kategori?

Tidak. Setiap model aset hanya terhubung ke satu kategori. Jika model yang sama memiliki variasi kategori, buat model terpisah dengan nama yang berbeda (contoh: Laptop Dell XPS 15 - Standard dan Laptop Dell XPS 15 - Premium).

### Apakah Spesifikasi wajib diisi?

Tidak. Kolom Spesifikasi bersifat opsional. Namun, mengisi Spesifikasi sangat disarankan untuk memudahkan identifikasi aset dan otomatis mengisi data saat membuat aset baru.

### Bagaimana cara mencari model aset dengan nama parsial?

Gunakan kolom **Pencarian** di filter. Ketik bagian dari nama model atau produsen. Sistem akan mencari dengan pencocokan sebagian.

### Bisakah impor model aset dari file?

Modul Model Aset saat ini belum memiliki fitur impor massal. Model aset harus ditambah satu per satu melalui formulir Tambah.

### Apakah perubahan di model aset akan mempengaruhi aset yang sudah ada?

Tidak. Perubahan pada model aset tidak otomatis mengubah data aset individual yang sudah ada. Model aset hanya memberikan nilai default saat membuat aset baru.

### Bagaimana hubungan antara Model Aset dan Kategori Aset?

Model Aset memiliki kunci asing ke Kategori Aset. Setiap model harus memiliki kategori. Kategori menentukan default useful life dan metode penyusutan untuk aset yang menggunakan model tersebut.

**Q:** Apa perbedaan antara Model Aset dan Kategori Aset?

**J:** Kategori Aset adalah pengelompokan umum berdasarkan jenis aset (contoh: Kendaraan, Peralatan Kantor, Komputer). Model Aset adalah tipe spesifik dalam kategori tersebut (contoh: Toyota Avanza 2024 dalam kategori Kendaraan). Kategori menentukan aturan penyusutan (useful life, metode penyusutan), sedangkan Model menentukan spesifikasi teknis dan produsen. Satu Kategori bisa memiliki banyak Model, tetapi satu Model hanya terikat pada satu Kategori.

**Q:** Bagaimana tips penamaan model aset yang baik?

**J:** Gunakan format konsisten: [Produsen] [Nama Produk] [Varian/Spesifikasi]. Contoh: "Dell XPS 15 i7-1360P 16GB", "Toyota Avanza 1.5 G MT", "HP LaserJet Pro M404dn". Hindari nama terlalu umum seperti "Laptop" atau "Printer" karena menyulitkan identifikasi. Sertakan informasi pembeda utama (prosesor, kapasitas, tipe) dalam nama jika varian signifikan.

**Q:** Kapan sebaiknya membuat model baru vs menggunakan model yang sudah ada?

**J:** Buat model baru jika spesifikasi atau produsen berbeda secara signifikan. Contoh: laptop dengan prosesor i5 vs i7 sebaiknya dibuat model terpisah karena mempengaruhi nilai dan useful life. Gunakan model yang sudah ada jika perbedaan hanya minor (warna, garansi). Pertimbangkan: apakah perbedaan ini akan mempengaruhi pencarian, pelaporan, atau penyusutan aset? Jika ya, buat model terpisah.

**Q:** Apa yang terjadi jika Kategori Aset yang digunakan model dihapus?

**J:** Sistem mencegah penghapusan Kategori jika masih digunakan oleh Model atau Aset. Anda harus memindahkan semua Model yang menggunakan Kategori tersebut ke Kategori lain terlebih dahulu, atau menghapus Model tersebut. Setelah tidak ada Model yang mereferensi Kategori, barulah Kategori bisa dihapus.

**Q:** Bagaimana cara memanfaatkan model aset untuk mempercepat input aset massal?

**J:** Siapkan model aset selengkap mungkin (isi Spesifikasi dengan rincian) sebelum input aset massal. Saat menambah aset baru di modul Aset, pilih model dari daftar pilihan, dan sistem akan otomatis mengisi Kategori, Spesifikasi, dan default useful life dari model tersebut. Ini mengurangi input manual dan memastikan konsistensi data antar aset dengan model yang sama. Untuk efisiensi maksimal, buat semua model yang dibutuhkan terlebih dahulu sebelum mulai input aset.

**Q:** Apakah kolom Produsen wajib diisi? Apa dampaknya jika dikosongkan?

**J:** Ya, Produsen wajib diisi dan tidak boleh kosong. Jika produsen tidak diketahui (misal untuk aset lama atau buatan khusus), isi dengan "Unknown", "Generic", atau "Custom". Mengosongkan Produsen akan menyebabkan validasi gagal saat menyimpan. Produsen digunakan sebagai kriteria pencarian dan filter di tabel, sehingga penting untuk konsistensi data.

**Q:** Bagaimana cara terbaik mengisi kolom Spesifikasi agar bermanfaat?

**J:** Isi Spesifikasi dengan format terstruktur: spesifikasi kunci dipisahkan koma atau baris baru. Contoh: "Processor: Intel i7-1360P, RAM: 16GB DDR5, Storage: 512GB NVMe SSD, Display: 15.6 inch FHD". Untuk kendaraan: "Engine: 1500cc, Transmission: Manual 5-speed, Fuel: Petrol, Seats: 7". Spesifikasi akan otomatis terisi di formulir Aset saat memilih model, jadi semakin lengkap Spesifikasi, semakin cepat input aset. Spesifikasi juga muncul di dialog Lihat dan file Ekspor.

**Q:** Bisakah saya mengubah Kategori model yang sudah digunakan oleh banyak aset?

**J:** Bisa. Mengubah Kategori pada model tidak akan mengubah Kategori aset individual yang sudah ada. Aset yang sudah dibuat tetap mempertahankan Kategori saat aset tersebut dibuat. Perubahan Kategori model hanya akan mempengaruhi aset baru yang dibuat setelah perubahan. Jika Anda ingin mengubah Kategori aset yang ada, lakukan satu per satu di modul Aset.

**Q:** Bagaimana cara ekspor data model aset dengan filter tertentu?

**J:** Terapkan filter yang diinginkan di tabel terlebih dahulu (Pencarian berdasarkan nama/produsen, atau pilih Kategori spesifik), lalu klik tombol Ekspor. File Excel yang diunduh hanya akan berisi data model aset yang sesuai dengan filter aktif. Jika tidak ada filter aktif, semua data model aset akan diekspor. Kolom ekspor mencakup: ID, Model Name, Manufacturer, Category, Specs, Created At, Updated At.

**Q:** Apakah ada batasan jumlah model aset yang bisa dibuat?

**J:** Tidak ada batasan jumlah. Anda bisa membuat model aset sebanyak yang dibutuhkan. Namun, untuk menjaga kerapihan data, hindari duplikasi model dengan nama yang mirip. Gunakan konsistensi penamaan dan pastikan setiap model benar-benar merepresentasikan tipe aset yang berbeda. Model yang sudah tidak relevan bisa dihapus jika tidak digunakan oleh aset manapun.

---

## Pemecahan Masalah

### Model aset tidak muncul di daftar pilihan formulir aset

Pastikan model aset sudah dibuat dengan benar di halaman Model Aset. Muat ulang halaman formulir aset jika baru saja menambah model baru.

### Galat "Category not found" saat menyimpan

Kategori yang dipilih sudah dihapus atau tidak valid. Muat ulang halaman dan pilih kategori yang tersedia di daftar pilihan.

### Tidak bisa menghapus model aset

Model aset tidak bisa dihapus jika sudah digunakan oleh aset individual. Periksa aset yang menggunakan model tersebut di modul Aset, ubah ke model lain atau hapus aset tersebut terlebih dahulu.

### Ekspor tidak menghasilkan file

Periksa koneksi internet dan pastikan browser tidak memblokir unduhan. Coba gunakan browser lain atau hapus cache browser.

### Spesifikasi tidak muncul di ekspor

Pastikan kolom Spesifikasi terisi saat membuat atau mengubah model aset. Jika Spesifikasi kosong, kolom akan tetap ada di ekspor dengan nilai kosong.
