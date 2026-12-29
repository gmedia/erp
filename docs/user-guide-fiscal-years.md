# Panduan: Tahun Fiskal

## Gambaran Umum

Tahun Fiskal adalah modul yang digunakan untuk mendefinisikan periode akuntansi dalam sistem. Tahun fiskal merupakan fondasi untuk semua modul finansial seperti entri jurnal, laporan keuangan, penutupan periode, dan transaksi AP/AR. Setiap tahun fiskal memiliki Nama (contoh: "FY 2026"), Tanggal Mulai, Tanggal Akhir, dan Status (open/closed).

Hanya satu tahun fiskal yang dapat berstatus `open` dalam satu waktu. Ketika sebuah tahun fiskal ditutup, tidak ada entri jurnal baru yang dapat dibuat untuk periode tersebut. Siklus status mengikuti pola: Terbuka → Ditutup.

Untuk mengakses modul ini, pengguna memerlukan izin akses `fiscal_year`. Sistem menggunakan GetPreferredFiscalYearAction untuk otomatis memilih tahun fiskal yang paling relevan pada formulir dan laporan: prioritas pertama adalah tahun fiskal dengan entri jurnal diposting terbaru, cadangan ke tahun fiskal pertama dengan status open.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Tahun Fiskal | /fiscal-years | Mengelola periode akuntansi (tahun fiskal) termasuk buat, ubah, tutup, dan ekspor data |

## 1. Mengakses Daftar Tahun Fiskal

### Langkah-langkah:

1. Masuk ke aplikasi dengan akun yang memiliki izin akses `fiscal_year`.
2. Klik menu **Tahun Fiskal** di bilah samping atau akses langsung melalui URL `/fiscal-years`.
3. Halaman akan menampilkan tabel daftar tahun fiskal dengan kolom: Name, Start Date, End Date, Status, Created At.

### Fitur pada Tabel:

| Fitur | Deskripsi |
|-------|-----------|
| Pencarian | Filter berdasarkan nama tahun fiskal |
| Pengurutan | Klik judul kolom Name, Start Date, End Date, Status, atau Created At untuk pengurutan |
| Penomoran halaman | Navigasi halaman untuk data yang banyak |
| Ekspor | Unduh data ke file Excel via tombol Ekspor |

## 2. Membuat Tahun Fiskal Baru

### Langkah-langkah:

1. Klik tombol **Tambah** di bagian atas tabel.
2. Dialog formulir akan muncul dengan kolom yang harus diisi.
3. Isi kolom yang diperlukan:

| Kolom | Deskripsi | Contoh |
|-------|-----------|--------|
| Name | Nama tahun fiskal | "FY 2026" |
| Start Date | Tanggal mulai periode | "2026-01-01" |
| End Date | Tanggal akhir periode | "2026-12-31" |

4. Klik tombol **Simpan** untuk menyimpan.
5. Tahun fiskal baru akan muncul di tabel dengan status `open`.

### Validasi:

- Name tidak boleh kosong dan harus unik.
- Start Date harus lebih awal dari End Date.
- Tidak boleh tumpang tindih dengan tahun fiskal yang sudah ada.
- Jika sudah ada tahun fiskal dengan status `open`, tahun fiskal baru akan dibuat dengan status `open` dan tahun fiskal sebelumnya otomatis berubah menjadi `closed`.

## 3. Melihat Rincian Tahun Fiskal

### Langkah-langkah:

1. Temukan tahun fiskal yang ingin dilihat di tabel.
2. Klik ikon **Lihat** (ikon mata) pada baris tersebut.
3. Dialog rincian akan muncul menampilkan informasi lengkap.

### Informasi yang Ditampilkan:

- Name
- Start Date
- End Date
- Status
- Created At
- Updated At

## 4. Mengubah Tahun Fiskal

### Langkah-langkah:

1. Temukan tahun fiskal yang ingin diubah di tabel.
2. Klik ikon **Ubah** (ikon pensil) pada baris tersebut.
3. Dialog formulir akan muncul dengan data yang sudah ada.
4. Ubah kolom yang diperlukan.
5. Klik tombol **Simpan** untuk menyimpan perubahan.

### Catatan:

- Start Date dan End Date hanya bisa diubah jika status masih `open`.
- Perubahan tanggal tidak boleh menyebabkan tumpang tindih dengan tahun fiskal lain.

## 5. Menutup Tahun Fiskal

### Langkah-langkah:

1. Pastikan semua entri jurnal untuk tahun fiskal tersebut sudah diposting.
2. Jalankan Penutupan Periode untuk periode-periode dalam tahun fiskal.
3. Buka tahun fiskal yang ingin ditutup.
4. Ubah status dari `open` menjadi `closed`.
5. Simpan perubahan.

### Dampak Penutupan:

- Tidak ada entri jurnal baru yang bisa dibuat untuk tahun fiskal yang sudah ditutup.
- Tidak ada modifikasi pada transaksi yang sudah ada.
- Laporan keuangan masih bisa diakses untuk tahun fiskal yang sudah ditutup.

### Peringatan:

Penutupan tahun fiskal adalah operasi tidak dapat dibalik. Pastikan semua data sudah benar sebelum menutup tahun fiskal.

## 6. Menghapus Tahun Fiskal

### Langkah-langkah:

1. Temukan tahun fiskal yang ingin dihapus di tabel.
2. Klik ikon **Hapus** (ikon tempat sampah) pada baris tersebut.
3. Konfirmasi penghapusan pada dialog yang muncul.
4. Tahun fiskal akan dihapus dari sistem.

### Catatan:

- Tahun fiskal yang sudah memiliki entri jurnal tidak bisa dihapus.
- Tahun fiskal dengan status `closed` tidak bisa dihapus.
- Hanya tahun fiskal kosong dengan status `open` yang bisa dihapus.

## 7. Ekspor Data Tahun Fiskal

### Langkah-langkah:

1. Buka halaman Tahun Fiskal.
2. Klik tombol **Ekspor** di bagian atas tabel.
3. File Excel akan otomatis diunduh.

### Kolom dalam File Ekspor:

| Kolom | Deskripsi |
|-------|-----------|
| ID | ID tahun fiskal |
| Name | Nama tahun fiskal |
| Start Date | Tanggal mulai periode |
| End Date | Tanggal akhir periode |
| Status | Status tahun fiskal (open/closed) |
| Created At | Tanggal pembuatan |
| Updated At | Tanggal pembaruan terakhir |

## 8. Pilih Otomatis Tahun Fiskal yang Disarankan

Sistem menggunakan GetPreferredFiscalYearAction untuk otomatis memilih tahun fiskal yang paling relevan saat pengguna membuka formulir atau laporan yang berkaitan dengan periode akuntansi.

### Prioritas Pemilihan:

1. Tahun fiskal dengan entri jurnal diposting terbaru.
2. Cadangan: Tahun fiskal pertama dengan status `open`.
3. Cadangan: Tahun fiskal pertama dalam kumpulan.

### Modul yang Menggunakan Pilih Otomatis:

| Modul | Endpoint Filter |
|-------|-----------------|
| Pembayaran Utang | /api/fiscal-years (tanpa filter) |
| Penerimaan Piutang | /api/fiscal-years (tanpa filter) |
| Penutupan Periode | /api/fiscal-years?status=open |
| Rekonsiliasi Bank | /api/fiscal-years?status=open |
| Laporan Keuangan | InteractsWithFinancialReportRequest trait |

### Tips:

Jika formulir tidak menampilkan tahun fiskal secara otomatis, pastikan endpoint `/api/fiscal-years` mengembalikan `meta.preferred_fiscal_year_id` dan formulir menggunakan `preferredMetaKey`.

## 9. Alur Kerja Penggunaan Tahun Fiskal

```
Perencanaan Tahun Fiskal
    |
    v
Buat Tahun Fiskal Baru
    |
    v
Gunakan dalam Transaksi
(Entri Jurnal, AP/AR, dll.)
    |
    v
Penutupan Periode per Bulan
    |
    v
Tinjau & Verifikasi Data
    |
    v
Tutup Tahun Fiskal
    |
    v
Arsip & Pelaporan
```

## 10. Skenario Penggunaan Umum

### Skenario 1: Penyiapan Tahun Fiskal Awal

1. Buat tahun fiskal pertama dengan nama "FY 2025".
2. Set Start Date = 2025-01-01, End Date = 2025-12-31.
3. Status akan otomatis `open` karena ini tahun fiskal pertama.
4. Gunakan tahun fiskal ini untuk semua transaksi tahun 2025.

### Skenario 2: Transisi ke Tahun Fiskal Baru

1. Pastikan tahun fiskal lama sudah ditutup.
2. Buat tahun fiskal baru untuk tahun berikutnya.
3. Status tahun fiskal baru akan otomatis `open`.
4. Semua transaksi baru akan menggunakan tahun fiskal baru.
5. Saldo akun neraca tahun lalu terbawa otomatis di laporan keuangan. Jangan membuat jurnal saldo awal
   yang mengulang saldo tersebut.

### Skenario 3: Tinjauan Sebelum Penutupan

1. Buka laporan Neraca Saldo untuk tahun fiskal.
2. Buka laporan Laba Rugi untuk memastikan laba/rugi sudah benar.
3. Jalankan Penutupan Periode untuk semua periode dalam tahun fiskal.
4. Setelah semua periode ditutup, tutup tahun fiskal.

### Skenario 4: Audit Tahun Fiskal yang Sudah Ditutup

1. Buka Laporan Buku Besar dengan filter tahun fiskal yang sudah ditutup.
2. Ekspor data untuk dokumentasi audit.
3. Bandingkan dengan data fisik atau cadangan.
4. Simpan file ekspor untuk arsip.

## FAQ & Tips

### Apakah bisa memiliki lebih dari satu tahun fiskal dengan status open?

Tidak. Sistem hanya mengizinkan satu tahun fiskal dengan status `open` dalam satu waktu. Ketika membuat tahun fiskal baru, tahun fiskal sebelumnya dengan status `open` akan otomatis berubah menjadi `closed`.

### Bagaimana jika ada transaksi yang belum selesai saat ingin menutup tahun fiskal?

Pastikan semua entri jurnal sudah diposting sebelum menutup tahun fiskal. Entri jurnal dengan status draf tidak akan mempengaruhi laporan keuangan, namun sebaiknya tinjau dan selesaikan sebelum penutupan.

### Bisakah tahun fiskal yang sudah ditutup dibuka kembali?

Tidak ada fitur buka kembali tahun fiskal yang sudah ditutup. Ini untuk menjaga integritas data historis. Jika ada kesalahan, buat entri penyesuaian di tahun fiskal aktif.

### Mengapa tahun fiskal tidak bisa dihapus?

Tahun fiskal tidak bisa dihapus jika sudah memiliki entri jurnal, sudah ditutup, atau memiliki dependensi dengan modul lain seperti Penutupan Periode atau Versi COA. Hapus semua dependensi terlebih dahulu jika memungkinkan.

### Bagaimana sistem memilih tahun fiskal secara otomatis di formulir?

Sistem menggunakan GetPreferredFiscalYearAction yang memprioritaskan tahun fiskal dengan entri jurnal diposting terbaru. Jika tidak ada, cadangan ke tahun fiskal pertama dengan status `open`. Ini memastikan formulir selalu memilih periode yang paling aktif.

### Apakah tanggal tahun fiskal harus mengikuti kalender standar?

Tidak. Anda bisa membuat tahun fiskal dengan periode kustom, misalnya dari April ke Maret untuk bisnis dengan tahun fiskal non-kalender. Pastikan periode tidak tumpang tindih dengan tahun fiskal lain.

### Bagaimana cara melihat entri jurnal dalam tahun fiskal tertentu?

Gunakan filter `fiscal_year_id` di modul Entri Jurnal atau buka Laporan Buku Besar dengan filter tahun fiskal yang diinginkan.

### Tips Manajemen Tahun Fiskal

1. Rencanakan lebih awal: Buat tahun fiskal baru beberapa bulan sebelum periode berakhir.
2. Tinjau sebelum menutup: Jalankan Neraca Saldo dan Laba Rugi untuk memastikan data benar.
3. Penutupan periode bertahap: Tutup periode per bulan, bukan langsung menutup tahun fiskal.
4. Cadangkan data: Ekspor data tahun fiskal sebelum penutupan untuk arsip.
5. Koordinasi dengan tim akuntansi: Pastikan semua tim sudah mengetahui saat penutupan periode.
6. Verifikasi pilih otomatis: Uji formulir transaksi untuk memastikan tahun fiskal yang disarankan muncul otomatis.

**Q: Apa perbedaan antara Tahun Fiskal dan Bulan Periode dalam sistem?**

Tahun Fiskal adalah periode akuntansi tahunan yang mencakup rentang tanggal dari Start Date hingga End Date. Bulan Periode adalah pembagian lebih rinci dalam penutupan periode bulanan di dalam tahun fiskal. Satu tahun fiskal terdiri dari 12 bulan periode. Penutupan periode dilakukan per bulan untuk kontrol yang lebih rinci, sedangkan penutupan tahun fiskal dilakukan setelah semua bulan periode dalam tahun tersebut sudah ditutup.

**Q: Kapan waktu yang tepat untuk menutup tahun fiskal?**

Tutup tahun fiskal setelah semua kondisi terpenuhi: semua entri jurnal sudah diposting, semua bulan periode sudah ditutup melalui modul Penutupan Periode, laporan keuangan sudah ditinjau dan disetujui, dan tidak ada koreksi yang perlu dilakukan. Idealnya penutupan dilakukan dalam waktu 1-2 bulan setelah tahun fiskal berakhir untuk memberi waktu tinjauan.

**Q: Bagaimana hubungan tahun fiskal dengan Versi COA?**

Setiap Versi COA terhubung ke satu tahun fiskal melalui kolom fiscal_year_id. Ini memungkinkan sistem memiliki struktur akun berbeda untuk tahun fiskal berbeda. Saat membuat tahun fiskal baru, Anda bisa membuat Versi COA baru dengan struktur yang disesuaikan jika ada perubahan kebijakan akuntansi. Versi COA dengan status aktif untuk tahun fiskal tertentu akan digunakan dalam laporan keuangan tahun tersebut.

**Q: Apa dampak menutup tahun fiskal terhadap entri jurnal yang sudah ada?**

Entri jurnal yang sudah diposting dalam tahun fiskal yang ditutup tetap tersimpan dan tidak bisa diubah atau dihapus. Tidak ada entri jurnal baru yang bisa dibuat dengan tanggal dalam rentang tahun fiskal yang sudah ditutup. Jika ditemukan kesalahan setelah penutupan, solusinya adalah membuat entri penyesuaian di tahun fiskal aktif, bukan membuka kembali tahun fiskal yang sudah ditutup.

**Q: Bagaimana cara membuat tahun fiskal dengan periode non-kalender standar?**

Saat membuat tahun fiskal baru, isi Start Date dan End Date sesuai kebutuhan bisnis. Contoh: untuk tahun fiskal April-Maret, gunakan Start Date 2025-04-01 dan End Date 2026-03-31. Sistem tidak membatasi harus mengikuti kalender Januari-Desember. Yang penting adalah periode tidak tumpang tindih dengan tahun fiskal lain dan total durasi mencakup periode bisnis yang diinginkan.

**Q: Bisakah saya membuat tahun fiskal baru sebelum tahun fiskal lama ditutup?**

Ya, Anda bisa membuat tahun fiskal baru kapan saja. Namun, karena sistem hanya mengizinkan satu tahun fiskal dengan status open, tahun fiskal sebelumnya akan otomatis berubah menjadi closed saat tahun fiskal baru dibuat. Pastikan tahun fiskal lama sudah siap ditutup sebelum membuat yang baru untuk menghindari penutupan yang tidak disengaja.

**Q: Bagaimana cara mencari dan memfilter tahun fiskal di daftar?**

Gunakan kolom pencarian di bagian atas tabel untuk mencari berdasarkan nama tahun fiskal. Klik judul kolom untuk pengurutan berdasarkan Name, Start Date, End Date, Status, atau Created At. Untuk filter lebih spesifik, gunakan fitur ekspor ke Excel lalu filter di lembar kerja. Filter juga bisa dilakukan via API dengan parameter query string untuk integrasi.

**Q: Apa yang terjadi pada transaksi AP/AR jika tahun fiskal ditutup?**

Transaksi Pembayaran Utang, Penerimaan Piutang, Tagihan Pemasok, dan Faktur Pelanggan yang sudah ada tetap tersimpan. Namun, transaksi baru dengan tanggal dalam tahun fiskal yang ditutup tidak bisa dibuat. Formulir transaksi akan otomatis memilih tahun fiskal aktif melalui fitur pilih otomatis. Pastikan semua transaksi yang perlu dicatat dalam tahun fiskal sudah dibuat sebelum penutupan.

**Q: Bagaimana memastikan pilih otomatis tahun fiskal bekerja dengan benar di formulir transaksi?**

Verifikasi dengan membuka formulir transaksi seperti Pembayaran Utang atau Penerimaan Piutang. Tahun fiskal harus otomatis terpilih tanpa perlu memilih manual. Jika tidak, periksa apakah endpoint /api/fiscal-years mengembalikan meta.preferred_fiscal_year_id dan formulir menggunakan prop preferredMetaKey. Jalankan GetPreferredFiscalYearAction untuk memastikan logika memilih tahun fiskal yang tepat berdasarkan entri jurnal terbaru atau cadangan ke status open.

**Q: Bisakah ada celah antara End Date tahun fiskal lama dan Start Date tahun fiskal baru?**

Secara teknis sistem mengizinkan celah antara periode tahun fiskal. Namun, ini tidak disarankan karena transaksi dengan tanggal dalam celah tersebut tidak akan tercatat dalam tahun fiskal manapun. Praktik terbaik adalah membuat tahun fiskal berurutan tanpa celah untuk memastikan semua transaksi tercakup dalam periode akuntansi yang jelas.
