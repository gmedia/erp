# Panduan: Rekonsiliasi Bank

## Gambaran Umum

Modul Rekonsiliasi Bank digunakan untuk mencocokkan saldo rekening bank pada laporan bank (bank statement) dengan saldo buku kas/bank di sistem ERP. Proses rekonsiliasi penting untuk memastikan akurasi data keuangan, mendeteksi transaksi yang belum tercatat, dan memenuhi kebutuhan jejak audit.

Setiap rekonsiliasi bank memiliki komponen utama:
- **Akun Bank**: Rekening bank yang direkonsiliasi
- **Tahun Fiskal**: Tahun buku aktif (otomatis terpilih berdasarkan filter `status=open`)
- **Tanggal Laporan**: Tanggal akhir laporan bank
- **Saldo Akhir Laporan**: Saldo akhir sesuai laporan bank
- **Saldo Buku Internal**: Saldo buku di sistem ERP
- **Selisih**: Selisih antara saldo bank dan saldo buku (harus nol untuk rekonsiliasi lengkap)

Status rekonsiliasi:
- **Sedang Berjalan**: Proses pencocokan masih berlangsung
- **Direkonsiliasi**: Rekonsiliasi selesai dan saldo seimbang

## Menu & Navigasi

| Menu | URL | Deskripsi |
|------|-----|-----------|
| Rekonsiliasi Bank | `/bank-reconciliations` | Daftar semua rekonsiliasi bank |
| Tambah | Tombol "Tambah" di bilah alat | Buat rekonsiliasi baru |
| Lihat | Tombol "Lihat" di kolom Aksi | Lihat rincian rekonsiliasi |
| Ubah | Tombol "Ubah" di kolom Aksi | Ubah data rekonsiliasi |
| Hapus | Tombol "Hapus" di kolom Aksi | Hapus rekonsiliasi (hanya status Sedang Berjalan) |
| Ekspor | Tombol "Ekspor" di bilah alat | Ekspor daftar ke Excel |

**Cabang:** Pengguna yang tercatat di satu cabang hanya melihat rekonsiliasi cabangnya, dan rekonsiliasi barunya selalu masuk ke cabang itu. Rekonsiliasi yang dibuat pemegang izin `view_all_branches` atau pengguna tanpa cabang berlaku untuk seluruh perusahaan, jadi hanya tampil bagi mereka. Transaksi internal yang ditawarkan dan dicocokkan, otomatis maupun manual, juga mengikuti cabang pengguna: pengguna satu cabang hanya bisa memakai transaksi cabangnya. Usulan yang memakai transaksi cabang lain dikonfirmasi oleh pemegang `view_all_branches`.

## 1. Membuat Rekonsiliasi Bank Baru

### Langkah-langkah:

1. Buka halaman Rekonsiliasi Bank di `/bank-reconciliations`
2. Klik tombol **Tambah** di pojok kanan atas bilah alat
3. Isi formulir rekonsiliasi:
   - **Akun Bank**: Pilih rekening bank dari daftar pilihan
   - **Tahun Fiskal**: Otomatis terpilih berdasarkan tahun buku dengan status `open`. Jika perlu, Anda dapat mengubah pilihan.
   - **Tanggal Laporan**: Masukkan tanggal akhir laporan bank
   - **Saldo Akhir Laporan**: Masukkan saldo akhir sesuai laporan bank
4. Klik **Simpan** untuk menyimpan

Sistem akan otomatis menghitung:
- **Saldo Buku Internal**: Saldo buku berdasarkan transaksi kas/bank yang tercatat
- **Selisih**: Selisih antara Saldo Akhir Laporan dan Saldo Buku Internal

## 2. Impor Laporan Bank

### Langkah-langkah:

1. Buka rincian rekonsiliasi yang berstatus **Sedang Berjalan**
2. Klik tombol **Impor Laporan** di bilah alat
3. Pilih file CSV atau Excel dari komputer Anda
4. Pastikan format file sesuai dengan templat yang disediakan:
   - Kolom wajib: Date, Description, Amount
   - Format tanggal: YYYY-MM-DD atau DD/MM/YYYY
   - Amount: Angka positif untuk penerimaan, negatif untuk pengeluaran
5. Klik **Impor** untuk memproses

Setelah impor berhasil, sistem akan menampilkan daftar transaksi dari laporan bank yang siap dicocokkan.

## 3. Pencocokan Transaksi

### Pencocokan Otomatis

Sistem otomatis mencocokkan transaksi berdasarkan kriteria:
- **Amount**: Nilai transaksi sama persis
- **Date**: Tanggal transaksi dalam rentang toleransi (±3 hari)

Transaksi yang berhasil dicocokkan secara otomatis akan ditandai dengan status **Cocok**.

### Pencocokan Manual

Untuk transaksi yang tidak terdeteksi otomatis:

1. Pilih transaksi dari laporan bank (panel kiri)
2. Pilih transaksi internal yang sesuai (panel kanan)
3. Klik tombol **Cocokkan** untuk menghubungkan keduanya
4. Jika tidak ada transaksi yang cocok, Anda dapat membuat jurnal penyesuaian langsung

### Item Belum Cocok

Transaksi yang belum dicocokkan akan muncul di bagian **Item Belum Cocok**:

- **Item Bank Belum Cocok**: Transaksi di laporan bank yang tidak ada di buku
- **Item Buku Belum Cocok**: Transaksi di buku yang tidak ada di laporan bank

Anda perlu menyelesaikan semua item belum cocok sebelum menyelesaikan rekonsiliasi.

## 4. Menyelesaikan Rekonsiliasi

### Prasyarat:

- Semua transaksi sudah dicocokkan, atau
- Selisih sudah bernilai nol

### Langkah-langkah:

1. Pastikan semua transaksi sudah direkonsiliasi
2. Verifikasi nilai **Selisih** = 0
3. Klik tombol **Selesaikan Rekonsiliasi**
4. Sistem akan mengubah status menjadi **Direkonsiliasi**
5. Rekonsiliasi tidak dapat diubah setelah berstatus Direkonsiliasi

## 5. Laporan Rekonsiliasi

### Laporan Rekonsiliasi

Setelah rekonsiliasi selesai, Anda dapat melihat laporan yang berisi:

- **Item Cocok**: Daftar transaksi yang berhasil dicocokkan
- **Item Belum Cocok**: Daftar transaksi yang belum tercatat di kedua sisi
- **Ringkasan**: Perbandingan saldo bank vs saldo buku
- **Entri Penyesuaian**: Jurnal penyesuaian yang dibuat selama proses

### Ekspor ke Excel

1. Klik tombol **Ekspor** di bilah alat halaman daftar atau rincian
2. File Excel akan diunduh otomatis
3. File berisi semua data rekonsiliasi sesuai filter yang aktif

Endpoint ekspor: `/api/bank-reconciliations/export`

## 6. Mengelola Rekonsiliasi yang Ada

### Melihat Rincian

1. Klik tombol **Lihat** (ikon mata) pada baris rekonsiliasi
2. Dialog rincian akan menampilkan semua informasi rekonsiliasi
3. Untuk rekonsiliasi berstatus Sedang Berjalan, Anda dapat melanjutkan proses pencocokan

### Mengubah Rekonsiliasi

1. Klik tombol **Ubah** (ikon pensil) pada baris rekonsiliasi
2. Hanya rekonsiliasi berstatus **Sedang Berjalan** yang dapat diubah
3. Ubah data yang diperlukan dan klik **Simpan**

### Menghapus Rekonsiliasi

1. Klik tombol **Hapus** (ikon tempat sampah) pada baris rekonsiliasi
2. Konfirmasi penghapusan pada dialog yang muncul
3. Hanya rekonsiliasi berstatus **Sedang Berjalan** yang dapat dihapus
4. Penghapusan tidak dapat dibatalkan

## FAQ & Tips

### Apa yang harus dilakukan jika Selisih tidak nol?

Periksa hal berikut:

1. **Transaksi bank yang belum tercatat**: Buat jurnal penyesuaian untuk mencatat transaksi yang ada di laporan bank tapi tidak ada di buku
2. **Transaksi buku yang belum kliring**: Tandai sebagai outstanding jika memang belum muncul di laporan bank
3. **Kesalahan masukan**: Periksa kembali nilai Saldo Akhir Laporan dan pastikan sesuai dengan laporan bank

### Bagaimana cara menangani outstanding checks?

Outstanding checks (cek yang sudah dikeluarkan tapi belum dicairkan) tidak perlu dicocokkan. Biarkan sebagai item buku belum cocok. Item ini akan muncul di rekonsiliasi periode berikutnya saat cek sudah dicairkan.

### Apakah rekonsiliasi bisa dibatalkan setelah selesai?

Tidak. Setelah rekonsiliasi berstatus **Direkonsiliasi**, data tidak dapat diubah. Jika terjadi kesalahan, Anda perlu membuat rekonsiliasi baru dengan penyesuaian yang sesuai.

### Format file impor apa yang didukung?

Sistem mendukung format:
- CSV (Comma Separated Values)
- Excel (.xlsx, .xls)

Pastikan file memiliki judul kolom yang sesuai dengan templat.

### Mengapa Tahun Fiskal otomatis terpilih?

Sistem otomatis memilih tahun buku dengan status `open` yang paling relevan. Fitur ini memastikan rekonsiliasi tercatat di periode yang benar. Anda tetap dapat mengubah pilihan jika diperlukan.

### Apa yang dimaksud dengan Pencocokan Otomatis?

Pencocokan Otomatis adalah fitur yang secara otomatis mencocokkan transaksi laporan bank dengan transaksi internal berdasarkan kesamaan nilai (amount) dan kedekatan tanggal (dalam rentang ±3 hari). Fitur ini mempercepat proses rekonsiliasi untuk transaksi yang sudah sesuai.

### Bagaimana cara menambah rekening bank baru?

Rekening bank dikelola di modul Akun. Pastikan akun bank sudah dikonfigurasi dengan benar sebelum membuat rekonsiliasi. Hubungi administrator jika perlu menambah rekening bank baru.

### Tips untuk rekonsiliasi efisien

1. **Lakukan rekonsiliasi secara rutin** minimal setiap akhir bulan
2. **Impor laporan bank** daripada input manual untuk mengurangi kesalahan
3. **Periksa item belum cocok** dengan teliti sebelum menyelesaikan rekonsiliasi
4. **Dokumentasikan penyesuaian** yang dibuat untuk referensi audit
5. **Simpan laporan bank** asli sebagai bukti pendukung

---

## FAQ

**Q: Apa itu rekonsiliasi bank dan mengapa penting?**

Rekonsiliasi bank adalah proses mencocokkan saldo akhir pada laporan bank dengan saldo buku kas/bank di sistem ERP. Proses ini penting untuk memastikan akurasi data keuangan, mendeteksi transaksi yang belum tercatat atau salah catat, mengidentifikasi outstanding checks, dan memenuhi kebutuhan jejak audit. Idealnya dilakukan rutin setiap akhir bulan.

**Q: Bagaimana cara membuat rekonsiliasi bank baru?**

Buka halaman Rekonsiliasi Bank di `/bank-reconciliations`, klik tombol **Tambah** di bilah alat, lalu isi formulir: pilih Akun Bank, Tahun Fiskal (terisi otomatis), masukkan Tanggal Laporan dan Saldo Akhir Laporan sesuai laporan bank. Klik **Simpan**. Sistem akan otomatis menghitung Saldo Buku Internal dan Selisih.

**Q: Bagaimana cara mengimpor laporan bank?**

Buka rincian rekonsiliasi berstatus **Sedang Berjalan**, klik tombol **Impor Laporan**, lalu pilih file CSV atau Excel. Pastikan file memiliki kolom wajib Date, Description, dan Amount dengan format tanggal YYYY-MM-DD atau DD/MM/YYYY, serta nilai Amount positif untuk penerimaan dan negatif untuk pengeluaran. Klik **Impor** untuk memproses. Setelah berhasil, transaksi siap dicocokkan.

**Q: Bagaimana cara kerja pencocokan transaksi?**

Ada dua mode. Pencocokan Otomatis mencocokkan transaksi secara otomatis berdasarkan nilai (amount) yang sama persis dan tanggal dalam rentang toleransi ±3 hari; transaksi yang cocok ditandai status **Cocok**. Pencocokan Manual dilakukan dengan memilih transaksi laporan bank di panel kiri dan transaksi internal yang sesuai di panel kanan, lalu klik **Cocokkan**. Jika tidak ada transaksi yang cocok, Anda dapat membuat jurnal penyesuaian langsung.

**Q: Apa perbedaan status Sedang Berjalan dan Direkonsiliasi?**

Status **Sedang Berjalan** berarti proses pencocokan masih berlangsung dan data masih dapat diubah atau dihapus. Status **Direkonsiliasi** berarti rekonsiliasi sudah selesai dan saldo seimbang; data tidak dapat diubah lagi setelah berstatus Direkonsiliasi.

**Q: Apa arti nilai Selisih pada rekonsiliasi?**

Selisih adalah perbedaan antara Saldo Akhir Laporan (saldo laporan bank) dan Saldo Buku Internal (saldo buku di sistem). Nilai Selisih harus nol agar rekonsiliasi dianggap lengkap dan dapat diselesaikan. Jika Selisih tidak nol, periksa transaksi bank yang belum tercatat, transaksi buku yang belum kliring, atau kesalahan masukan saldo.

**Q: Mengapa hanya rekonsiliasi Sedang Berjalan yang bisa dihapus?**

Pembatasan ini menjaga integritas jejak audit. Rekonsiliasi berstatus **Direkonsiliasi** sudah final dan menjadi catatan resmi keuangan, sehingga tidak boleh dihapus atau diubah. Hanya rekonsiliasi yang masih dalam proses (Sedang Berjalan) yang dapat dihapus karena belum dianggap sebagai catatan final. Penghapusan tidak dapat dibatalkan.

**Q: Bagaimana cara mengekspor data rekonsiliasi?**

Klik tombol **Ekspor** di bilah alat halaman daftar atau rincian. File Excel akan diunduh otomatis dan berisi semua data rekonsiliasi sesuai filter yang sedang aktif. Endpoint ekspor yang digunakan adalah `/api/bank-reconciliations/export`. Pastikan filter sudah sesuai sebelum klik ekspor.

**Q: Mengapa Tahun Fiskal terpilih otomatis saat membuat rekonsiliasi?**

Sistem otomatis memilih tahun buku dengan status `open` yang paling relevan agar rekonsiliasi tercatat di periode yang benar dan mengurangi kesalahan pemilihan periode. Anda tetap dapat mengubah pilihan Tahun Fiskal secara manual jika diperlukan sebelum menyimpan.

**Q: Bagaimana menangani outstanding checks dan transaksi yang tidak cocok?**

Outstanding checks (cek yang sudah dikeluarkan tapi belum dicairkan) tidak perlu dicocokkan; biarkan sebagai item buku belum cocok dan akan muncul kembali di periode berikutnya saat cek dicairkan. Untuk transaksi bank yang belum tercatat di buku, buat jurnal penyesuaian. Selesaikan semua item belum cocok dengan teliti sebelum menyelesaikan rekonsiliasi.

**Q: Apa yang harus dilakukan jika terjadi kesalahan setelah rekonsiliasi selesai?**

Rekonsiliasi berstatus **Direkonsiliasi** tidak dapat diubah atau dibatalkan. Jika ditemukan kesalahan, buat rekonsiliasi baru dengan penyesuaian yang sesuai untuk mengoreksi data. Karena itu, periksa kembali semua item cocok dan belum cocok serta pastikan nilai Selisih benar-benar nol sebelum menekan tombol **Selesaikan Rekonsiliasi**.
