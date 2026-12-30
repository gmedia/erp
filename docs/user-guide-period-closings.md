# Panduan: Penutupan Periode

## Gambaran Umum

Modul Penutupan Periode mengelola proses penutupan akhir bulan dan akhir tahun dalam siklus akuntansi. Proses ini penting untuk memastikan akurasi laporan keuangan karena semua laporan keuangan bergantung pada periode yang ditutup dengan benar.

Setiap catatan penutupan periode mencatat:
- **Tahun Fiskal**: Tahun buku terkait (otomatis memilih yang paling relevan)
- **Bulan Periode**: Bulan periode yang ditutup
- **Tahun Periode**: Tahun periode
- **Tipe Penutupan**: Tipe penutupan (bulanan/tahunan)
- **Status**: Status penutupan (Terbuka, Sedang Berjalan, Ditutup)
- **Laba Bersih**: Laba bersih yang dihitung otomatis
- **Ditutup Pada**: Stempel waktu saat penutupan selesai

Proses penutupan mencakup penutupan akun pendapatan dan beban ke ikhtisar laba rugi, perhitungan laba bersih, dan posting jurnal penutupan.

**Lokasi**: `/period-closings`

**Izin Akses**: `period_closing`

## Menu & Navigasi

| Menu | URL | Deskripsi |
|------|-----|-----------|
| Penutupan Periode | Akuntansi → Penutupan Periode | Daftar semua penutupan periode |
| Tambah | Tombol "+ Tambah" di bilah alat | Membuat catatan penutupan baru |
| Lihat | Klik baris atau tombol Lihat | Melihat rincian penutupan |
| Ubah | Tombol Ubah pada baris | Mengubah data penutupan |
| Hapus | Tombol Hapus pada baris | Menghapus catatan penutupan |
| Ekspor | Tombol "Ekspor" di bilah alat | Mengunduh data ke Excel |

## 1. Melihat Daftar Penutupan Periode

Halaman utama menampilkan tabel semua catatan penutupan periode dengan kolom-kolom yang dapat diurutkan:

- **Tahun Fiskal**: Tahun buku terkait
- **Bulan Periode**: Bulan periode (1-12)
- **Tahun Periode**: Tahun periode
- **Tipe Penutupan**: Bulanan atau Tahunan
- **Status**: Terbuka, Sedang Berjalan, atau Ditutup
- **Laba Bersih**: Laba bersih periode tersebut
- **Ditutup Pada**: Waktu penutupan selesai

### Mengurutkan Data

Klik judul kolom untuk mengurutkan data menaik/menurun. Kolom yang dapat diurutkan: Tahun Fiskal, Bulan Periode, Tahun Periode, Tipe Penutupan, Status, Laba Bersih, Ditutup Pada.

### Mencari dan Memfilter

Gunakan kolom pencarian dan filter untuk mempersempit data yang ditampilkan.

## 2. Membuat Penutupan Periode Baru

Klik tombol "+ Tambah" untuk membuat catatan penutupan periode baru.

### Kolom pada Formulir

| Kolom | Tipe | Wajib | Deskripsi |
|-------|------|-------|-----------|
| Tahun Fiskal | Daftar Pilihan | Ya | Pilih tahun buku. Sistem otomatis menampilkan tahun buku yang paling relevan berdasarkan aktivitas jurnal |
| Bulan Periode | Daftar Pilihan | Ya | Pilih bulan (1-12) |
| Tahun Periode | Angka | Ya | Tahun periode |
| Tipe Penutupan | Daftar Pilihan | Ya | Bulanan untuk penutupan bulanan, Tahunan untuk penutupan tahunan |
| Status | Daftar Pilihan | Ya | Status penutupan: Terbuka, Sedang Berjalan, Ditutup |

### Pilih Otomatis Tahun Fiskal

Kolom Tahun Fiskal menggunakan fitur pilih otomatis. Saat membuka formulir, sistem otomatis memilih tahun buku yang paling relevan:
1. Tahun buku terbaru yang memiliki jurnal diposting
2. Jika tidak ada, tahun buku pertama dengan status terbuka
3. Jika tidak ada, tahun buku pertama dalam daftar

Fitur ini mempercepat masukan dan mengurangi kesalahan pemilihan tahun buku.

### Langkah Pembuatan

1. Klik tombol "+ Tambah" di bilah alat
2. Sistem otomatis mengisi Tahun Fiskal yang direkomendasikan
3. Pilih Bulan Periode dan isi Tahun Periode
4. Pilih Tipe Penutupan (Bulanan/Tahunan)
5. Pilih Status awal (biasanya Terbuka)
6. Klik "Simpan" untuk menyimpan

## 3. Melihat Rincian Penutupan Periode

Klik baris pada tabel atau tombol Lihat untuk melihat rincian penutupan periode.

Dialog rincian menampilkan informasi lengkap:
- Data dasar penutupan
- Laba Bersih yang dihitung sistem
- Stempel waktu penutupan (Ditutup Pada)
- Informasi audit (Created At, Updated At)

## 4. Mengubah Penutupan Periode

Klik tombol Ubah pada baris untuk mengubah data penutupan.

### Kolom yang Dapat Diubah

Semua kolom dapat diubah selama status masih Terbuka. Untuk status Sedang Berjalan atau Ditutup, perubahan mungkin dibatasi sesuai aturan bisnis.

### Alur Perubahan Status

Status penutupan mengikuti siklus:
1. **Terbuka**: Penutupan baru dibuat, belum diproses
2. **Sedang Berjalan**: Proses penutupan sedang berjalan
3. **Ditutup**: Penutupan selesai, jurnal penutupan sudah diposting

## 5. Menghapus Penutupan Periode

Klik tombol Hapus pada baris untuk menghapus catatan penutupan.

Peringatan akan muncul untuk konfirmasi penghapusan. Data yang sudah Ditutup biasanya tidak dapat dihapus untuk menjaga integritas laporan keuangan.

## 6. Ekspor Data Penutupan Periode

Klik tombol "Ekspor" di bilah alat untuk mengunduh data ke file Excel.

### Kolom dalam Ekspor

File Excel berisi semua kolom yang ditampilkan di tabel ditambah kolom tambahan jika ada. Format file disesuaikan untuk kemudahan analisis.

### Langkah Ekspor

1. Terapkan filter jika diperlukan
2. Klik tombol "Ekspor"
3. File Excel akan diunduh otomatis

## 7. Proses Penutupan Periode

### Penutupan Bulanan

Penutupan bulanan dilakukan di akhir setiap bulan untuk:
- Memastikan semua transaksi bulan tersebut sudah tercatat
- Memvalidasi saldo akun sebelum lanjut ke bulan berikutnya
- Menyiapkan data untuk laporan keuangan bulanan

### Penutupan Tahunan

Penutupan tahunan dilakukan di akhir tahun buku untuk:
- Menutup semua akun pendapatan dan beban ke laba ditahan
- Menghitung laba rugi tahun berjalan
- Memfinalisasi neraca akhir tahun

### Urutan Proses

1. Pastikan semua jurnal periode tersebut sudah diposting
2. Buat atau buka catatan Penutupan Periode
3. Ubah status ke Sedang Berjalan
4. Sistem menghitung Laba Bersih
5. Posting jurnal penutupan
6. Ubah status ke Ditutup
7. Catat stempel waktu Ditutup Pada

## 8. Dampak pada Laporan Keuangan

Penutupan periode yang benar sangat penting untuk:

### Neraca Saldo

Neraca saldo membutuhkan periode yang ditutup untuk menampilkan saldo akurat.

### Laba Rugi

Laporan laba rugi tidak menghitung jurnal penutupan, jadi angkanya sama sebelum dan sesudah penutupan tahunan. Tahun yang sudah
ditutup tetap bisa dibuka dan dipakai sebagai pembanding.

### Neraca

Neraca memerlukan penutupan tahunan untuk memindahkan laba rugi ke laba ditahan.

### Laporan Perbandingan

Laporan komparatif antar periode membutuhkan penutupan yang konsisten.

## FAQ

**Q: Apakah periode yang sudah Ditutup bisa dibuka kembali?**

Pembukaan kembali periode Ditutup memerlukan proses pembalik yang dapat mempengaruhi laporan keuangan. Koordinasikan dengan tim keuangan atau administrator sistem sebelum melakukan pembalik.

**Q: Bagaimana jika ada transaksi yang terlewat setelah periode ditutup?**

Transaksi yang terlewat harus diproses di periode berikutnya. Koordinasikan dengan tim akuntansi untuk perlakuan yang tepat.

**Q: Tahun Fiskal yang muncul di daftar pilihan tidak sesuai harapan. Mengapa?**

Daftar pilihan Tahun Fiskal menampilkan tahun buku dengan status terbuka. Jika tahun buku yang dicari tidak muncul, periksa status tahun buku tersebut di modul Tahun Fiskal.

**Q: Bisakah membuat penutupan periode untuk bulan yang sama berkali-kali?**

Tidak. Setiap kombinasi Tahun Fiskal, Bulan Periode, dan Tahun Periode hanya boleh memiliki satu catatan Penutupan Periode.

**Q: Kapan sebaiknya melakukan penutupan bulanan?**

Lakukan penutupan bulanan setelah semua faktur, tagihan, dan transaksi bulan tersebut sudah dimasukkan, rekonsiliasi bank sudah selesai, entri penyesuaian sudah diposting, dan tinjauan dengan penyelia sudah dilakukan.

**Q: Apa yang terjadi pada Laba Bersih setelah penutupan?**

Laba Bersih dihitung otomatis dari selisih total pendapatan dan total beban periode tersebut. Untuk penutupan tahunan, laba bersih dipindahkan ke laba ditahan.

**Q: Bagaimana cara memastikan semua jurnal sudah diposting sebelum penutupan?**

Jalankan laporan Entri Jurnal dengan filter status dan periode untuk memverifikasi tidak ada jurnal draf atau menunggu.

**Q: Apakah ekspor Penutupan Periode bisa difilter?**

Ya. Terapkan filter pada tabel sebelum klik Ekspor. Hanya data yang tampil di tabel yang akan diekspor.

**Q: Apa perbedaan Tipe Penutupan Bulanan dan Tahunan?**

Penutupan bulanan menutup satu bulan dalam tahun fiskal — pendapatan dan beban dihitung untuk bulan tersebut. Penutupan tahunan menutup seluruh tahun fiskal — semua pendapatan dan beban ditutup, dan laba bersih dipindahkan ke laba ditahan (ekuitas).

**Q: Apakah penutupan periode mempengaruhi modul lain?**

Ya. Setelah periode ditutup, tidak bisa membuat transaksi baru (entri jurnal, faktur, tagihan, pembayaran, penerimaan) dengan tanggal dalam periode tersebut. Ini memastikan integritas data laporan keuangan.

**Q: Bagaimana urutan penutupan periode yang benar?**

1. Selesaikan semua transaksi bulan berjalan
2. Lakukan rekonsiliasi bank
3. Posting semua entri penyesuaian
4. Tinjau neraca saldo
5. Lakukan penutupan bulanan
6. Setelah semua bulan ditutup, lakukan penutupan tahunan
