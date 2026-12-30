# Panduan: Pelanggan

## Gambaran Umum

Modul Pelanggan mengelola **data pelanggan** yang digunakan dalam transaksi Piutang Usaha (AR). Setiap pelanggan memiliki informasi kontak, alamat, cabang, kategori, dan status aktif. Data pelanggan menjadi referensi saat membuat Faktur Pelanggan, Penerimaan Piutang, dan Nota Kredit.

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Pelanggan | `/customers` | Kelola data pelanggan (tambah, ubah, hapus, lihat rincian) |
| Kategori Pelanggan | `/customer-categories` | Kelola kategori pelanggan |
| Faktur Pelanggan | `/customer-invoices` | Faktur pelanggan |
| Penerimaan Piutang | `/ar-receipts` | Penerimaan pembayaran dari pelanggan |
| Nota Kredit | `/credit-notes` | Nota kredit untuk pelanggan |

Untuk mengakses menu Pelanggan, pengguna harus memiliki izin akses `customer`.

---

## 1. Melihat Daftar Pelanggan

Halaman Pelanggan menampilkan tabel semua pelanggan dengan kolom:

| Kolom | Penjelasan | Dapat Diurutkan |
|-------|------------|-----------------|
| Name | Nama pelanggan | Ya |
| Email | Alamat email pelanggan | Ya |
| Phone | Nomor telepon (opsional) | Ya |
| Branch | Cabang tempat pelanggan terdaftar | Ya |
| Category | Kategori pelanggan | Ya |
| Status | Aktif / Tidak Aktif | Ya |
| Actions | Tombol Lihat, Ubah, Hapus | Tidak |

### Filter dan Pencarian

Gunakan filter di bagian atas tabel untuk menyaring data:

1. **Pencarian** — ketik nama, email, atau telepon untuk mencari pelanggan
2. **Cabang** — pilih cabang tertentu
3. **Kategori** — pilih kategori pelanggan
4. **Status** — pilih Aktif atau Tidak Aktif

---

## 2. Menambah Pelanggan Baru

1. Buka halaman **Pelanggan** (`/customers`)
2. Klik tombol **Tambah** di bagian atas tabel
3. Isi formulir dengan data pelanggan:

| Kolom | Keterangan | Wajib |
|-------|------------|-------|
| Name | Nama pelanggan | Ya |
| Email | Alamat email pelanggan | Ya |
| Phone | Nomor telepon (format: +62 812 3456 7890) | Tidak |
| Address | Alamat lengkap pelanggan | Ya |
| Branch | Pilih cabang dari daftar pilihan | Ya |
| Category | Pilih kategori dari daftar pilihan | Ya |
| Status | Aktif / Tidak Aktif (default: Aktif) | Ya |
| Batas kredit | Batas kredit pelanggan. Kosong atau 0 berarti tanpa batas | Tidak |
| Kirim pengingat tagihan otomatis | Matikan bila pelanggan ini tidak boleh dikirimi email pengingat. Bawaan: menyala | Tidak |
| Notes | Catatan tambahan (opsional) | Tidak |

4. Klik **Simpan** untuk menyimpan

### Validasi Formulir

- Email harus format valid (contoh: `customer@example.com`)
- Cabang dan Kategori harus dipilih dari daftar pilihan (tidak bisa diisi manual)
- Status default adalah `Active` jika tidak diubah
- Batas kredit diisi angka tanpa pemisah ribuan, mis. `50000000`. Gunakan titik untuk desimal, maksimal 2 angka

### Batas Kredit

Batas kredit diperiksa saat **pesanan penjualan dikonfirmasi**. Konfirmasi ditolak bila total faktur terbuka, pesanan yang belum ditagih, giro yang belum cair, dan pesanan tersebut melampaui batas, kecuali disetujui pengguna dengan izin `sales_order.override_credit`. Mengubah batas kredit tidak memengaruhi pesanan yang sudah dikonfirmasi.

---

## 3. Melihat Rincian Pelanggan

1. Klik tombol **Lihat** (ikon mata) pada baris pelanggan
2. Dialog rincian akan muncul menampilkan semua informasi:

Informasi yang ditampilkan:
- Name, Email, Phone
- Address
- Branch dan Category
- Status (dengan lencana Aktif/Tidak Aktif)
- Batas kredit (atau "Tanpa batas")
- Kirim pengingat tagihan otomatis (Ya/Tidak)
- Notes (jika ada)

---

## 4. Mengubah Pelanggan

1. Klik tombol **Ubah** (ikon pensil) pada baris pelanggan
2. Formulir ubah akan muncul dengan data yang sudah terisi
3. Ubah kolom yang diperlukan
4. Klik **Simpan** untuk menyimpan perubahan

### Catatan Ubah

- Semua kolom bisa diubah kecuali ID
- Status bisa diubah dari Aktif ke Tidak Aktif untuk menonaktifkan pelanggan
- Pelanggan yang Tidak Aktif masih bisa dipilih di transaksi AR, namun dengan peringatan

---

## 5. Menghapus Pelanggan

1. Klik tombol **Hapus** (ikon tempat sampah) pada baris pelanggan
2. Konfirmasi penghapusan pada dialog yang muncul
3. Klik **Hapus** untuk menghapus permanen

### Peringatan Penghapusan

Pelanggan **tidak bisa dihapus** jika:
- Sudah memiliki Faktur Pelanggan
- Sudah memiliki Penerimaan Piutang
- Sudah memiliki Nota Kredit

Hapus atau batalkan semua transaksi terkait sebelum menghapus pelanggan.

---

## 6. Ekspor Data Pelanggan

1. Klik tombol **Ekspor** di bagian atas tabel
2. File Excel akan diunduh dengan semua data pelanggan

### Kolom dalam Ekspor

File Excel berisi kolom:
- ID, Name, Email, Phone
- Address, Branch, Category
- Status, Notes
- Created At, Updated At

Ekspor menggunakan endpoint `/api/customers/export` dan mengikuti filter yang aktif di tabel.

### Impor Data Pelanggan

Tombol **Impor** menambah banyak pelanggan sekaligus dari berkas Excel (.xlsx) atau CSV, maksimal 10 MB. Tombol ini memerlukan izin `customer.create`.

1. Klik **Impor**, lalu **Unduh Templat**
2. Isi templat mulai baris 2, satu pelanggan per baris. Jangan mengubah judul kolom
3. Pilih berkas, lalu klik **Impor**
4. Periksa ringkasan. Baris yang bermasalah tidak disimpan dan ditampilkan dengan nomor baris Excel serta alasannya

| Kolom | Wajib | Isi |
|-------|-------|-----|
| name | Ya | Nama pelanggan |
| email | Ya | Alamat email, belum dipakai pelanggan lain di perusahaan ini |
| phone | Tidak | Maksimal 20 karakter |
| address | Ya | Alamat lengkap |
| branch | Ya | Nama cabang, sama persis dengan yang terdaftar di perusahaan ini |
| category | Ya | Nama kategori pelanggan, sama persis dengan yang terdaftar |
| status | Ya | `active` atau `inactive` |
| credit_limit | Tidak | Batas kredit, angka minimal 0. Kosong atau 0 berarti tanpa batas |
| payment_terms_days | Tidak | Jangka waktu pembayaran dalam hari. Kosong berarti 30 |
| notes | Tidak | Catatan |

- Impor hanya menambah pelanggan baru di perusahaan yang sedang aktif. Pelanggan yang sudah ada tidak diubah: email yang sudah dipakai dilaporkan sebagai galat.
- Setelah memperbaiki baris yang ditolak, berkas yang sama boleh diimpor lagi. Baris yang sudah masuk akan dilaporkan sebagai duplikat dan tidak digandakan.
- Tulis angka tanpa `Rp` dan tanpa pemisah ribuan, mis. `50000000`. Rumus Excel tidak dihitung; tempel hasilnya sebagai nilai.
- Hanya sheet pertama yang dibaca.

---

## 7. Integrasi dengan Modul AR

Data pelanggan digunakan di tiga modul Piutang Usaha:

### Faktur Pelanggan

- Kolom **Pelanggan** di formulir faktur memilih dari daftar pelanggan
- Hanya pelanggan dengan status `Active` yang disarankan
- Pelanggan `Inactive` masih bisa dipilih dengan peringatan

### Penerimaan Piutang

- Kolom **Pelanggan** di formulir penerimaan memilih pelanggan yang membayar
- Daftar faktur yang dilunasi difilter berdasarkan pelanggan yang dipilih

### Nota Kredit

- Kolom **Pelanggan** di formulir nota kredit memilih pelanggan yang menerima nota kredit

---

## FAQ & Tips

### Apakah pelanggan yang dihapus bisa dikembalikan?

Tidak. Penghapusan pelanggan bersifat permanen. Pastikan tidak ada transaksi terkait sebelum menghapus.

### Bagaimana jika pelanggan sudah tidak aktif?

Ubah status pelanggan ke `Inactive`. Pelanggan tetap ada di database dan riwayat transaksi tetap terjaga, namun tidak akan muncul di filter default saat membuat faktur baru.

### Bisakah satu pelanggan terdaftar di beberapa cabang?

Tidak. Setiap pelanggan terdaftar di satu cabang. Jika pelanggan beroperasi di beberapa cabang, buat catatan pelanggan terpisah untuk setiap cabang.

### Apakah kategori pelanggan wajib?

Ya. Setiap pelanggan harus memiliki kategori. Buat kategori di menu **Kategori Pelanggan** (`/customer-categories`) sebelum menambah pelanggan baru.

### Bagaimana cara mencari pelanggan dengan nama parsial?

Gunakan kolom **Pencarian** di filter. Ketik bagian dari nama, email, atau telepon. Sistem akan mencari dengan pencocokan sebagian.

### Bisakah impor pelanggan dari file?

Bisa. Gunakan tombol **Impor** di atas tabel. Lihat bagian **Impor Data Pelanggan**.

---

## FAQ & Tips Tambahan

**Q: Bagaimana cara menambah pelanggan baru dengan cepat?**

Pastikan data Kategori Pelanggan dan Cabang sudah tersedia sebelum menambah pelanggan. Buka menu Pelanggan, klik Tambah, isi kolom wajib (Name, Email, Address, Branch, Category), lalu Simpan. Jika sering menambah pelanggan dengan data serupa, gunakan fitur Duplikat dengan mengubah pelanggan yang ada dan mengganti nama serta data yang berbeda.

**Q: Apa perbedaan status Aktif dan Tidak Aktif pada pelanggan?**

Pelanggan dengan status Aktif muncul di daftar pilihan saat membuat Faktur Pelanggan, Penerimaan Piutang, atau Nota Kredit. Pelanggan Tidak Aktif tetap tersimpan di sistem dan riwayat transaksi tetap bisa diakses, namun tidak disarankan untuk transaksi baru. Gunakan status Tidak Aktif untuk pelanggan yang sudah tidak beroperasi atau tidak lagi bekerja sama, tanpa menghapus data historis.

**Q: Mengapa harus memilih Cabang dan Kategori saat menambah pelanggan?**

Cabang menentukan cabang mana yang melayani pelanggan tersebut, berguna untuk pelaporan per cabang dan manajemen piutang. Kategori membantu mengelompokkan pelanggan berdasarkan tipe bisnis, prioritas, atau segmentasi lain. Kedua kolom ini wajib karena mempengaruhi filter laporan dan alur persetujuan di modul AR.

**Q: Bagaimana cara mencari pelanggan yang sudah lama tidak bertransaksi?**

Gunakan fitur Ekspor untuk mengunduh seluruh data pelanggan ke Excel. Dari file Excel, filter atau urutkan berdasarkan tanggal Created At atau hubungkan dengan data Faktur Pelanggan untuk melihat tanggal transaksi terakhir. Alternatif lain, gunakan filter di halaman Pelanggan untuk menyaring berdasarkan Cabang atau Kategori, lalu periksa satu per satu.

**Q: Bagaimana cara melihat piutang pelanggan tertentu?**

Buka menu Faktur Pelanggan, gunakan filter Pelanggan untuk memilih pelanggan yang diinginkan, lalu lihat daftar faktur beserta kolom Amount Due. Untuk ringkasan total piutang per pelanggan, gunakan laporan Dasbor Umur Piutang yang menampilkan total piutang dan rincian per kelompok umur piutang.

**Q: Apakah bisa mengubah Cabang atau Kategori setelah pelanggan dibuat?**

Ya, semua kolom kecuali ID bisa diubah. Klik tombol Ubah pada baris pelanggan, pilih Cabang atau Kategori baru, lalu Simpan. Perubahan ini berlaku ke depan, artinya transaksi sebelumnya tetap tercatat dengan Cabang atau Kategori lama saat transaksi dibuat.

**Q: Bagaimana cara ekspor data pelanggan berdasarkan filter tertentu?**

Terapkan filter yang diinginkan di halaman Pelanggan (misalnya pilih Cabang tertentu, Kategori tertentu, atau Status Aktif). Setelah filter aktif, klik tombol Ekspor. File Excel yang diunduh hanya berisi data pelanggan yang sesuai dengan filter aktif.

**Q: Apa bedanya pelanggan dengan pemasok?**

Pelanggan adalah pihak yang membeli dari perusahaan, tercatat di modul AR (Piutang Usaha), dan memiliki piutang. Pemasok adalah pihak yang menjual ke perusahaan, tercatat di modul AP (Utang Usaha), dan memiliki utang. Keduanya terpisah di sistem karena alur kerja, laporan, dan proses bisnisnya berbeda. Satu entitas bisa terdaftar sebagai pelanggan dan pemasok sekaligus jika memiliki hubungan bisnis dua arah.

**Q: Kolom mana saja yang wajib diisi saat menambah pelanggan?**

Kolom wajib adalah Name, Email, Address, Branch, Category, dan Status. Phone dan Notes bersifat opsional. Pastikan email menggunakan format valid karena email digunakan untuk komunikasi dan identifikasi pelanggan.

**Q: Bagaimana jika pelanggan memiliki beberapa alamat pengiriman?**

Saat ini setiap catatan pelanggan hanya menyimpan satu alamat. Jika pelanggan memiliki beberapa alamat pengiriman, catat alamat utama di kolom Address. Alamat pengiriman alternatif bisa dicatat di kolom Notes atau buat catatan pelanggan terpisah dengan akhiran nama untuk setiap lokasi.

**Q: Bisakah menghapus pelanggan yang sudah ada transaksinya?**

Tidak. Sistem memblokir penghapusan pelanggan yang sudah memiliki Faktur Pelanggan, Penerimaan Piutang, atau Nota Kredit. Jika pelanggan sudah tidak digunakan, ubah status ke Inactive. Jika benar-benar perlu menghapus, batalkan atau hapus semua transaksi terkait terlebih dahulu.

---

## Pemecahan Masalah

### Pelanggan tidak muncul di daftar pilihan faktur

Pastikan pelanggan memiliki status `Active`. Jika pelanggan Inactive, filter daftar pilihan faktur biasanya menampilkan semua pelanggan, namun dengan indikator status.

### Galat "Branch not found" saat menyimpan

Cabang yang dipilih sudah dihapus atau tidak valid. Muat ulang halaman dan pilih cabang yang tersedia di daftar pilihan.

### Galat "Category not found" saat menyimpan

Kategori pelanggan sudah dihapus. Buat kategori baru di menu Kategori Pelanggan atau pilih kategori lain yang masih ada.

### Ekspor tidak menghasilkan file

Periksa koneksi internet dan pastikan browser tidak memblokir unduhan. Coba gunakan browser lain atau hapus cache browser.
