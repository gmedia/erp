# Panduan: Aset

## Gambaran Umum

Modul Aset adalah modul CRUD kompleks terlengkap dalam sistem ERP ini, mengelola siklus hidup aset perusahaan dari akuisisi hingga pelepasan. Setiap aset memiliki identifikasi unik (kode dibuat otomatis), informasi fisik (lokasi, kondisi), data keuangan (biaya, penyusutan), dan relasi ke kategori, cabang, departemen, karyawan, serta pemasok.

Fitur utama:
- Manajemen data aset lengkap dengan pelacakan status dan kondisi
- Riwayat pergerakan aset (diperoleh, dipindahkan, dilepas)
- Jadwal dan riwayat perawatan (preventif, korektif, kalibrasi, lainnya)
- Stock opname aset dengan pelaporan selisih
- Penyusutan bulanan (garis lurus atau saldo menurun) dengan posting ke entri jurnal
- Dasbor visualisasi distribusi aset dan peringatan garansi/pemeliharaan
- Status pipeline dan pelacakan riwayat persetujuan per aset
- Impor dan ekspor data dalam format Excel

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Aset | /assets | Daftar aset dengan filter, pencarian, CRUD, impor/ekspor |
| Profil Aset | /assets/{ulid} | Rincian aset dengan 7 tab: Ringkasan, Mutasi, Pemeliharaan, Stock Opname, Penyusutan, Pipeline, Persetujuan |
| Dasbor Aset | /asset-dashboard | Visualisasi distribusi aset, KPI, peringatan garansi/pemeliharaan |
| Laporan Register Aset | /reports/assets/register | Laporan aset hanya baca dengan filter dan ekspor |
| Kategori Aset | /asset-categories | Kategori aset dengan default useful life |
| Model Aset | /asset-models | Model aset dengan produsen dan spesifikasi |
| Lokasi Aset | /asset-locations | Lokasi fisik aset dengan hierarki |
| Mutasi Aset | /asset-movements | Riwayat pergerakan semua aset |
| Pemeliharaan Aset | /asset-maintenances | Jadwal dan riwayat perawatan |
| Stock Opname Aset | /asset-stocktakes | Header stock opname dengan halaman lakukan |
| Penyusutan Aset | /asset-depreciation-runs | Proses penyusutan dengan hitung/posting/batal |
| Laporan Selisih Stock Opname Aset | /reports/asset-stocktake-variances | Laporan selisih stock opname |

## 1. Manajemen Data Aset

### 1.1 Daftar Aset

Halaman `/assets` menampilkan tabel aset dengan fitur:

**Kolom tabel:**
- Code: Kode unik aset (dibuat otomatis)
- Name: Nama aset
- Category: Kategori aset
- Branch: Cabang lokasi
- Status: draf, aktif, perawatan, dihapus buku, hilang
- Cost: Nilai perolehan
- Purchase Date: Tanggal pembelian
- Location: Lokasi fisik
- Department: Departemen pemilik
- Employee: Karyawan yang menggunakan
- Supplier: Pemasok asal

**Filter tersedia:**
- Pencarian: filter berdasarkan kode, nama, nomor serial, barcode
- Category: pemilih asinkron
- Branch: pemilih asinkron
- Location: pemilih asinkron
- Status: daftar pilihan (draf/aktif/perawatan/dihapus buku/hilang)
- Condition: daftar pilihan (baik/perlu perbaikan/rusak)
- Department: pemilih asinkron
- Employee: pemilih asinkron

**Pengurutan:** Semua kolom dapat diurutkan kecuali Description. Klik judul kolom untuk mengurutkan menaik/menurun.

### 1.2 Menambah Aset Baru

Klik tombol "Tambah" di bilah alat untuk membuka formulir tambah aset.

**Kolom formulir:**
- Asset Code: dibuat otomatis, tidak dapat diubah
- Name: wajib diisi
- Asset Category: pilih dari daftar pilihan (wajib)
- Asset Model: pilih dari daftar pilihan (opsional)
- Branch: pilih cabang lokasi (wajib)
- Location: pilih lokasi fisik (wajib)
- Department: pilih departemen (opsional)
- Employee: pilih karyawan penugasan (opsional)
- Supplier: pilih pemasok (opsional)
- Serial Number: nomor serial fisik (opsional)
- Barcode: barcode fisik (opsional)
- Purchase Date: tanggal perolehan (wajib)
- Purchase Cost: nilai perolehan (wajib)
- Currency: mata uang (default IDR)
- Warranty End Date: tanggal akhir garansi (opsional)
- Status: default "aktif"
- Condition: default "baik"
- Depreciation Method: garis lurus (default) atau saldo menurun
- Depreciation Start Date: bulan pertama aset disusutkan. Jika kosong, aset tidak disusutkan
- Useful Life (Months): masa manfaat dalam bulan. Terisi otomatis dari default kategori saat kategori dipilih, dan bisa diganti. Jika dikosongkan, aset baru tetap memakai default kategori. Isi 0 agar aset tidak disusutkan
- Salvage Value: nilai residu (opsional)
- Depreciation Expense Account: akun beban penyusutan (wajib sebelum penyusutan diposting)
- Accumulated Depreciation Account: akun akumulasi penyusutan (wajib sebelum penyusutan diposting)
- Notes: catatan tambahan (opsional)

**Catatan:** Saat aset dibuat, sistem otomatis membuat catatan mutasi dengan tipe "acquired" yang mencatat lokasi awal aset.

### 1.3 Melihat Rincian Aset

Klik ikon "Lihat" atau klik baris tabel untuk menuju halaman profil `/assets/{ulid}`.

Halaman profil memiliki 7 tab:

**Tab Ringkasan:**
Menampilkan informasi lengkap aset: identifikasi, lokasi, status, kondisi, data keuangan, data penyusutan, relasi.

**Tab Mutasi:**
Riwayat pergerakan aset dari diperoleh hingga dilepas. Setiap catatan mutasi mencatat:
- Movement Type: acquired, transferred, disposed
- From Branch/Location/Department/Employee
- To Branch/Location/Department/Employee
- Movement Date
- Notes

**Tab Pemeliharaan:**
Riwayat perawatan aset dengan rincian:
- Maintenance Type: preventif, korektif, kalibrasi, lainnya
- Status: dijadwalkan, sedang berjalan, selesai, dibatalkan
- Scheduled At, Performed At
- Cost
- Supplier/Vendor
- Notes

**Tab Stock Opname:**
Riwayat pengecekan fisik aset dalam stock opname:
- Stocktake Reference
- Stocktake Date
- Expected Location vs Found Location
- Result: matched, surplus, deficit
- Condition Found
- Notes
- Checked By, Checked At

**Tab Penyusutan:**
Riwayat penyusutan per aset dari semua proses penyusutan:
- Run Period
- Depreciation Amount
- Accumulated Before/After
- Book Value After
- Run Status

**Tab Pipeline:**
Linimasa status aset dalam pipeline (jika aset terdaftar dalam pipeline):
- Current State
- State History
- Available Transitions

**Tab Persetujuan:**
Riwayat permintaan persetujuan terkait aset:
- Approval Request Date
- Requester
- Step Approver
- Action (approved/rejected)
- Comment
- Timestamp

### 1.4 Mengubah Aset

Klik ikon "Ubah" di bilah alat atau pada halaman profil untuk membuka formulir ubah. Kolom sama seperti formulir tambah, dengan nilai yang ada sudah terisi.

**Harga perolehan setelah aset disusutkan:** harga perolehan tidak boleh lebih kecil dari akumulasi penyusutan. Perubahan seperti itu ditolak dengan pesan, dan formulir tetap terbuka agar nilainya bisa diperbaiki. Jika harga diubah setelah proses penyusutan dihitung tetapi belum diposting, batalkan proses itu lalu hitung ulang.

**Catatan:** Saat mengubah lokasi/cabang/departemen/karyawan, sistem otomatis membuat catatan mutasi dengan tipe "transferred" jika ada perubahan.

### 1.5 Menghapus Aset

Klik ikon "Hapus" untuk menghapus aset. Sistem menggunakan soft delete, sehingga aset masih bisa dipulihkan.

**Peringatan:** Aset dengan status "aktif" atau yang memiliki riwayat pemeliharaan/stock opname tidak dapat langsung dihapus. Harus dilepas atau dipelihara terlebih dahulu.

### 1.6 Impor Aset

Klik tombol "Impor" di bilah alat untuk impor batch aset dari Excel.

**Format templat impor:**

| Kolom | Wajib | Contoh |
|-------|-------|--------|
| asset_code | Tidak | AUTO |
| name | Ya | Laptop Dell XPS |
| asset_category | Ya | Peralatan IT |
| asset_model | Tidak | Dell XPS 15 |
| branch | Ya | HQ Jakarta |
| location | Ya | Ruang IT |
| department | Tidak | Departemen IT |
| employee | Tidak | John Doe |
| supplier | Tidak | Dell Indonesia |
| serial_number | Tidak | SN123456 |
| barcode | Tidak | BC001 |
| purchase_date | Ya | 2024-01-15 |
| purchase_cost | Ya | 15000000 |
| currency | Tidak | IDR |
| warranty_end_date | Tidak | 2027-01-15 |
| status | Tidak | active |
| condition | Tidak | good |
| notes | Tidak | Unit baru |
| depreciation_method | Tidak | straight_line atau declining_balance |
| depreciation_start_date | Tidak | 2024-01-15 |
| useful_life_months | Tidak | 48 |
| salvage_value | Tidak | 1500000 |
| depreciation_expense_account | Tidak | 53000 |
| accumulated_depr_account | Tidak | 12200 |

**Kolom tanggal** (purchase_date, warranty_end_date, depreciation_start_date):
- Isi dengan sel tanggal Excel biasa atau teks YYYY-MM-DD, misalnya 2024-01-15.
- Teks dengan garis miring dibaca bulan lebih dulu: 01/02/2024 berarti 2 Januari 2024. Gunakan sel tanggal atau YYYY-MM-DD agar tidak tertukar.
- Tanggal sebelum Oktober 1954 harus ditulis sebagai teks YYYY-MM-DD.
- Isi yang bukan tanggal, misalnya 2024 atau 20240115, ditolak dengan pesan galat pada baris itu.

**Kolom penyusutan:**
- Kedua kolom akun diisi kode akun. Akunnya harus aktif, bukan akun induk, dan berada di COA yang aktif.
- Berkas lama tanpa kolom ini tetap bisa diimpor.
- Impor tidak mengambil masa manfaat dari default kategori. Isi useful_life_months agar aset disusutkan.
- Jika aset sudah ada, kolom yang tidak ada atau selnya kosong tidak mengubah pengaturan penyusutan aset itu. Untuk mengosongkannya, gunakan formulir ubah.

**Proses impor:**
1. Unduh templat Excel
2. Isi data sesuai kolom
3. Unggah file via dialog
4. Sistem memvalidasi dan mengimpor data
5. Notifikasi berhasil atau rincian galat per baris

### 1.7 Ekspor Aset

Klik tombol "Ekspor" di bilah alat untuk mengunduh data aset dalam format Excel.

**Fitur ekspor:**
- Ekspor semua data atau hasil filter
- Kolom ekspor: Code, Name, Category, Branch, Location, Department, Employee, Supplier, Status, Condition, Purchase Date, Cost, Serial Number, Barcode, Warranty End Date, Depreciation Method, Useful Life, Salvage Value, Accumulated Depreciation, Book Value
- Format: XLSX dengan lebar kolom otomatis

## 2. Kategori Aset

### 2.1 Daftar Kategori

Halaman `/asset-categories` menampilkan daftar kategori aset. Setiap kategori memiliki:
- Code: kode kategori (mis. IT-EQP, VEH)
- Name: nama kategori
- Default Useful Life (Months): masa manfaat default untuk aset dalam kategori ini

### 2.2 Menambah Kategori

Kolom formulir:
- Code: kode unik kategori
- Name: nama kategori
- Default Useful Life (Months): default masa manfaat (akan mengisi otomatis saat membuat aset baru)

### 2.3 Kategori dengan Model

Kategori bisa memiliki beberapa Model Aset. Misalnya kategori "Peralatan IT" bisa memiliki model "Dell XPS 15", "MacBook Pro", dll.

## 3. Model Aset

### 3.1 Daftar Model

Halaman `/asset-models` menampilkan daftar model aset. Setiap model memiliki:
- Model Name: nama model
- Manufacturer: produsen
- Category: kategori aset
- Specs: spesifikasi teknis (format JSON)

### 3.2 Manfaat Model

Model membantu standarisasi aset dengan spesifikasi yang sama. Saat memilih model di formulir aset, sistem tidak mengisi otomatis kolom lain, tetapi model bisa dipakai untuk pelaporan dan pemfilteran.

## 4. Lokasi Aset

### 4.1 Daftar Lokasi

Halaman `/asset-locations` menampilkan daftar lokasi fisik aset. Setiap lokasi memiliki:
- Code: kode lokasi
- Name: nama lokasi
- Branch: cabang tempat lokasi berada
- Parent Location: lokasi induk (untuk hierarki)

### 4.2 Hierarki Lokasi

Lokasi bisa memiliki sub-lokasi untuk representasi hierarki. Misalnya:
- Gedung A (induk)
  - Lantai 1
    - Ruang 101
    - Ruang 102
  - Lantai 2

### 4.3 Filter Aset per Lokasi

Di halaman Aset, filter berdasarkan Lokasi untuk melihat semua aset di lokasi tertentu termasuk sub-lokasinya.

## 5. Mutasi Aset

### 5.1 Konsep Mutasi

Setiap pergerakan aset tercatat dalam catatan mutasi. Tipe mutasi:
- **Diperoleh** (`Acquired`): aset baru masuk (dibuat otomatis saat menambah aset)
- **Dipindahkan** (`Transferred`): aset pindah lokasi/cabang/departemen/karyawan (dibuat otomatis saat mengubah aset)
- **Dihapus Buku**: aset dilepas (dibuat manual)

### 5.2 Daftar Mutasi

Halaman `/asset-movements` menampilkan riwayat semua pergerakan aset.

**Kolom tabel:**
- Asset Code dan Name
- Movement Type
- From/To Branch, Location, Department, Employee
- Movement Date
- Notes

### 5.3 Menambah Mutasi Manual

Biasanya mutasi dibuat otomatis saat mengubah aset. Namun bisa juga ditambah manual via menu Mutasi Aset untuk kasus khusus seperti pelepasan.

### 5.4 Pelepasan Aset dan Jurnal Laba/Rugi

Pelepasan dicatat lewat mutasi bertipe **Dispose**. Saat dicatat, sistem membuat jurnal laba/rugi otomatis.

**Pengaturan awal (sekali):** buka **Pengaturan Admin > Akuntansi** dan pilih akun laba dan akun rugi pelepasan aset (akun daun aktif di COA). Tanpa ini, pelepasan ditolak.

**Pelepasan tanpa hasil penjualan** (dibuang atau hilang):
1. Buka Mutasi Aset, klik Tambah, pilih aset, lalu pilih tipe **Dispose**.
2. Isi tanggal pelepasan dan catatan. Kosongkan **Nilai Jual**.
3. Klik Catat Mutasi.

Sisa nilai buku (harga perolehan dikurangi akumulasi penyusutan) dicatat sebagai rugi pelepasan.

**Pelepasan dengan hasil penjualan:**
1. Pada tipe **Dispose**, isi **Nilai Jual** dengan nilai hasil penjualan.
2. Pilih **Akun Penerimaan** (kas, bank, atau piutang). Kolom ini muncul setelah nilai lebih dari 0.
3. Klik Catat Mutasi.

Selisih hasil penjualan terhadap nilai buku menjadi laba (jika hasil lebih besar) atau rugi (jika lebih kecil).

**Tanggal dan pembatalan:**
- Tanggal jurnal mengikuti tanggal pelepasan. Jika periode sudah ditutup, jurnal ditolak.
- Menghapus mutasi Dispose membalik jurnalnya dan mengembalikan status aset.
- Hasil penjualan masuk arus kas investasi. Laba atau rugi pelepasan tidak masuk arus kas operasi.

**Melihat jurnal:** buka rincian aset, tab Mutasi. Pelepasan yang sudah dijurnal menampilkan tautan **Lihat jurnal pelepasan**.

**Catatan aset lama:** aset yang sudah dilepas atau hilang sebelum fitur ini tidak dijurnal otomatis.

## 6. Pemeliharaan Aset

### 6.1 Konsep Pemeliharaan

Pelacakan perawatan aset, baik terjadwal maupun tidak.

**Tipe Pemeliharaan:**
- Preventif: perawatan rutin terjadwal
- Korektif: perbaikan kerusakan
- Kalibrasi: kalibrasi alat
- Lainnya: lain-lain

**Status:**
- Dijadwalkan: terjadwal, belum dilaksanakan
- Sedang Berjalan: sedang dikerjakan
- Selesai: selesai
- Dibatalkan: dibatalkan

### 6.2 Daftar Pemeliharaan

Halaman `/asset-maintenances` menampilkan semua catatan perawatan.

**Kolom tabel:**
- Asset Code dan Name
- Maintenance Type
- Status
- Scheduled At
- Performed At
- Supplier/Vendor
- Cost
- Notes

### 6.3 Menambah Pemeliharaan

Kolom formulir:
- Asset: pilih dari daftar pilihan
- Maintenance Type: preventif/korektif/kalibrasi/lainnya
- Status: dijadwalkan/sedang berjalan/selesai/dibatalkan
- Scheduled At: tanggal rencana pemeliharaan
- Performed At: tanggal aktual (jika sudah selesai)
- Supplier: pemasok pelaksana (opsional)
- Cost: biaya pemeliharaan
- Notes: catatan

### 6.4 Memperbarui Status Pemeliharaan

Setelah pemeliharaan selesai:
1. Ubah catatan perawatan
2. Perbarui Status ke "Selesai"
3. Isi Tanggal Pelaksanaan dan Biaya aktual

## 7. Stock Opname Aset

### 7.1 Konsep Stock Opname

Stock opname adalah proses pengecekan fisik aset untuk memastikan data sistem sesuai dengan kondisi aktual.

**Status Stock Opname:**
- Draf: baru dibuat, belum dimulai
- Sedang Berjalan: pengecekan sedang berlangsung
- Selesai: pengecekan selesai
- Dibatalkan: dibatalkan

### 7.2 Daftar Stock Opname

Halaman `/asset-stocktakes` menampilkan daftar stock opname.

**Kolom tabel:**
- Reference: nomor referensi stock opname
- Branch: cabang yang di-stock opname
- Planned Date: tanggal rencana
- Performed Date: tanggal aktual
- Status
- Created By

### 7.3 Membuat Stock Opname Baru

Kolom formulir:
- Reference: dibuat otomatis
- Branch: cabang untuk stock opname
- Planned Date: tanggal rencana pengecekan
- Notes: catatan

### 7.4 Melaksanakan Stock Opname

1. Buka stock opname dari daftar
2. Klik tombol "Lakukan" untuk menuju halaman lakukan
3. Untuk setiap aset, catat:
   - Found Location: lokasi aktual ditemukan
   - Condition: kondisi aktual
   - Notes: catatan jika ada selisih
4. Kirim hasil stock opname

### 7.5 Laporan Selisih

Setelah stock opname selesai, laporan selisih tersedia di `/reports/asset-stocktake-variances` menampilkan:
- Aset yang tidak ditemukan di lokasi seharusnya
- Aset yang ditemukan di lokasi berbeda
- Perbedaan kondisi

## 8. Penyusutan Aset

### 8.1 Konsep Penyusutan

Sistem menghitung penyusutan bulanan sesuai metode aset. Setiap proses mencatat penyusutan satu perusahaan untuk satu periode.

**Rumus:**
```
Garis lurus   : Monthly Depreciation = (Purchase Cost - Salvage Value) / Useful Life (Months)
Saldo menurun : Monthly Depreciation = Book Value x 2 / Useful Life (Months)
```

Nilai buku tidak pernah turun di bawah nilai residu. Contoh angkanya ada di panduan Penyusutan Aset, bagian 9.

### 8.2 Daftar Proses Penyusutan

Halaman `/asset-depreciation-runs` menampilkan daftar proses penyusutan.

**Kolom tabel:**
- Fiscal Year
- Period Start - Period End
- Status: draf, dihitung, diposting, batal
- Journal Entry (jika sudah diposting)
- Created By, Posted By

### 8.3 Membuat Proses Baru

1. Klik "Tambah" untuk membuat proses baru
2. Pilih Tahun Fiskal dan Periode
3. Status awal = "Draf"

### 8.4 Hitung Penyusutan

1. Buka proses dari daftar
2. Klik "Hitung"
3. Sistem akan:
   - Cek apakah sudah ada proses untuk periode yang sama
   - Ambil semua aset yang memenuhi syarat (status aktif/perawatan, punya metode penyusutan, start_date <= period_end, purchase_cost > salvage_value)
   - Hitung penyusutan per aset
   - Status berubah ke "Dihitung"

**Syarat aset:**
- Status: aktif atau perawatan
- Metode Penyusutan: harus diisi
- Useful Life: > 0
- Purchase Cost > Salvage Value
- Depreciation Start Date <= Period End

### 8.5 Posting ke Jurnal

Setelah dihitung, klik "Posting" untuk membuat entri jurnal:

1. Sistem memvalidasi:
   - Status harus "Dihitung"
   - Ada baris penyusutan
   - Setiap aset punya Akun Beban Penyusutan dan Akun Akumulasi Penyusutan

2. Entri jurnal dibuat dengan:
   - Debit: Akun Beban Penyusutan (per aset)
   - Kredit: Akun Akumulasi Penyusutan (per aset)
   - Dikelompokkan berdasarkan akun beban + cabang

3. Status berubah ke "Diposting"

### 8.6 Batalkan Proses

Proses yang sudah diposting bisa dibatalkan. Ini akan:
- Membalik entri jurnal
- Memperbarui status ke "Batal"

## 9. Dasbor Aset

### 9.1 Akses Dasbor

Halaman `/asset-dashboard` menampilkan ringkasan aset perusahaan.

### 9.2 Kartu KPI

4 KPI utama:
- Total Aset: jumlah aset
- Total Harga Perolehan: total nilai perolehan
- Total Nilai Buku: nilai buku saat ini
- Total Akumulasi Penyusutan: total akumulasi penyusutan

### 9.3 Grafik

**Distribusi Status:**
Diagram pai menampilkan distribusi aset per status (draf, aktif, perawatan, dihapus buku, hilang).

**Distribusi Kategori:**
Diagram pai menampilkan distribusi aset per kategori.

**Distribusi Kondisi:**
Diagram pai menampilkan distribusi kondisi (baik, perlu perbaikan, rusak).

### 9.4 Peringatan

**Pemeliharaan Mendatang:**
Daftar pemeliharaan yang terjadwal dalam waktu dekat.

**Peringatan Garansi Kedaluwarsa:**
Daftar aset yang garansinya akan segera berakhir (dalam 30 hari).

## 10. Laporan Register Aset

### 10.1 Akses Laporan

Halaman `/reports/assets/register` menampilkan laporan aset hanya baca dengan filter.

### 10.2 Filter Laporan

- Category, Branch, Location, Department
- Status, Condition
- Purchase Date range

### 10.3 Ekspor Laporan

Klik "Ekspor" untuk mengunduh laporan dalam format Excel.

## 11. Izin Akses

Modul Aset menggunakan izin akses berikut:

| Izin Akses | Akses |
|------------|-------|
| asset | Lihat daftar aset, rincian, dasbor, laporan |
| asset.create | Tambah aset baru, impor |
| asset.edit | Ubah aset, perbarui pemeliharaan/stock opname |
| asset.delete | Hapus aset |

## FAQ & Tips

### Q: Bagaimana cara memindahkan aset ke lokasi lain?

A: Ubah aset dan ganti kolom Location, Branch, Department, atau Employee. Sistem akan otomatis membuat catatan mutasi dengan tipe "transferred".

### Q: Bagaimana cara melepas aset?

A: Catat mutasi bertipe **Dispose** di menu Mutasi Aset (lihat 5.4). Pelepasan ini menghasilkan jurnal laba/rugi. Mengubah status aset saja tidak membuat jurnal pelepasan.

### Q: Mengapa aset tidak masuk dalam proses penyusutan?

A: Periksa:
1. Status aset harus "aktif" atau "perawatan"
2. Metode Penyusutan harus diisi
3. Useful Life > 0
4. Purchase Cost > Salvage Value
5. Akun Beban Penyusutan dan Akun Akumulasi Penyusutan harus diisi

### Q: Bagaimana cara melihat riwayat lengkap aset?

A: Buka halaman profil aset di `/assets/{ulid}`. Semua riwayat tersedia dalam tab masing-masing: Mutasi, Pemeliharaan, Stock Opname, Penyusutan, Pipeline, Persetujuan.

### Q: Apakah bisa impor aset dalam jumlah besar?

A: Ya, gunakan fitur Impor di bilah alat halaman Aset. Unduh templat, isi data, unggah file. Sistem akan memvalidasi dan mengimpor semua data yang valid.

### Q: Bagaimana cara melihat selisih stock opname?

A: Setelah stock opname selesai, buka halaman `/reports/asset-stocktake-variances` untuk melihat laporan selisih semua stock opname.

### Q: Bisakah proses penyusutan diubah setelah diposting?

A: Tidak. Proses yang sudah diposting tidak bisa diubah. Jika ada kesalahan, batalkan proses tersebut dan buat proses baru.

### Q: Bagaimana cara melihat nilai buku aset saat ini?

A: Buka profil aset, tab Ringkasan menampilkan Nilai Buku. Atau lihat di Dasbor Aset untuk ringkasan semua aset.

### Tips: Penjadwalan Pemeliharaan

Untuk pemeliharaan rutin (preventif), buat catatan perawatan dengan status "Dijadwalkan" dan tanggal di masa depan. Sistem akan menampilkannya di Dasbor Aset sebagai perawatan mendatang.

### Tips: Nomor Serial dan Barcode

Isi Nomor Serial dan Barcode untuk aset yang memiliki label fisik. Ini memudahkan pencarian dan stock opname menggunakan pemindai.

### Tips: Pelacakan Garansi

Isi Tanggal Akhir Garansi untuk pelacakan garansi. Dasbor Aset akan menampilkan peringatan untuk aset yang garansinya segera berakhir.

**Q: Apa perbedaan antara Kategori Aset dan Model Aset?**

A: Kategori Aset mengelompokkan aset berdasarkan jenis penggunaan dan masa manfaat, misalnya Peralatan IT dengan default useful life 36 bulan. Model Aset lebih spesifik, mendefinisikan model konkret seperti Dell XPS 15 atau MacBook Pro dengan spesifikasi teknis. Saat membuat aset, Kategori wajib dipilih karena menentukan default useful life dan pengelompokan laporan, sedangkan Model bersifat opsional untuk rincian lebih lanjut.

**Q: Bagaimana cara menugaskan aset ke karyawan tertentu?**

A: Ubah aset dan pilih karyawan di kolom Employee. Simpan perubahan. Sistem akan otomatis membuat catatan mutasi dengan tipe "transferred" yang mencatat perubahan penugasan. Untuk melihat semua aset yang dipakai karyawan tertentu, gunakan filter Employee di halaman Aset.

**Q: Apa yang dimaksud dengan Halaman Profil Aset?**

A: Halaman Profil Aset adalah halaman rincian aset yang diakses dari `/assets/{ulid}`. Halaman ini menampilkan 7 tab: Ringkasan (informasi lengkap), Mutasi (riwayat perpindahan), Pemeliharaan (riwayat perawatan), Stock Opname (riwayat pengecekan), Penyusutan (riwayat penyusutan), Pipeline (status alur kerja), dan Persetujuan (riwayat persetujuan). Gunakan halaman ini untuk pelacakan lengkap siklus hidup aset.

**Q: Bagaimana cara mengubah kondisi aset dari "baik" ke "perlu perbaikan"?**

A: Ubah aset dan ganti kolom Condition. Untuk kondisi "perlu perbaikan" atau "rusak", sebaiknya buat juga catatan perawatan dengan tipe "corrective" untuk mencatat proses perbaikan. Setelah perbaikan selesai, perbarui kembali condition ke "baik" melalui ubah aset atau dari catatan perawatan.

**Q: Apa perbedaan status "aktif" dan "perawatan"?**

A: Status "aktif" berarti aset sedang digunakan normal dan memenuhi syarat untuk proses penyusutan. Status "perawatan" berarti aset sedang dalam proses perawatan, tidak digunakan sementara, namun tetap memenuhi syarat untuk proses penyusutan. Gunakan status perawatan ketika aset dikirim ke bengkel atau dalam proses perbaikan yang memerlukan waktu.

**Q: Bagaimana cara melacak penyusutan aset per bulan?**

A: Penyusutan dihitung melalui Penyusutan Aset di menu `/asset-depreciation-runs`. Buat proses baru untuk periode tertentu, klik Hitung untuk menghitung penyusutan semua aset yang memenuhi syarat, lalu klik Posting untuk membuat entri jurnal. Setelah diposting, setiap aset akan memiliki catatan penyusutan yang bisa dilihat di tab Penyusutan pada Halaman Profil Aset.

**Q: Bagaimana cara filter aset berdasarkan cabang dan lokasi sekaligus?**

A: Gunakan kombinasi filter Branch dan Location di panel filter. Pilih Branch terlebih dahulu, kemudian pilih Location. Filter Location akan menampilkan aset di lokasi tersebut termasuk sub-lokasi. Untuk melihat semua aset di cabang tertentu, cukup gunakan filter Branch tanpa memilih Location spesifik.

**Q: Apa yang harus dilakukan jika aset hilang?**

A: Ubah status aset ke "hilang" melalui ubah aset. Sistem tidak akan menghapus data aset, hanya menandai statusnya. Untuk jejak audit, buat catatan mutasi manual dengan tipe "disposed" dan catat keterangan kehilangan di kolom Notes. Aset dengan status hilang tidak akan masuk dalam proses penyusutan.

**Q: Bagaimana cara ekspor daftar aset dengan filter tertentu?**

A: Terapkan filter yang diinginkan di panel filter (misalnya Branch, Category, Status), kemudian klik tombol "Ekspor" di bilah alat. File Excel yang dihasilkan hanya akan berisi data aset yang sesuai dengan filter aktif. Pastikan filter sudah benar sebelum klik ekspor.

**Q: Apakah bisa menugaskan satu aset ke beberapa lokasi sekaligus?**

A: Tidak. Satu aset hanya bisa memiliki satu lokasi pada satu waktu. Jika aset perlu dipindahkan antar lokasi, ubah aset dan ganti kolom Location. Sistem akan otomatis mencatat mutasi dengan lokasi sebelumnya dan lokasi baru.

**Q: Bagaimana cara mengetahui aset yang garansinya sudah kedaluwarsa?**

A: Buka Dasbor Aset di `/asset-dashboard`. Bagian "Peringatan Garansi Kedaluwarsa" menampilkan aset yang garansinya akan berakhir dalam 30 hari ke depan. Untuk melihat semua aset tanpa garansi aktif, gunakan filter di halaman Aset dan periksa kolom Warranty End Date secara manual.
