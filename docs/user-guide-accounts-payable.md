# Panduan: Utang Usaha

## Gambaran Umum

Modul Utang Usaha mengelola **siklus utang lengkap** — dari pencatatan tagihan pemasok (Tagihan Pemasok) hingga pelunasan pembayaran (Pembayaran Utang). Modul ini terintegrasi dengan Pembelian (PO/GR), Pipeline, dan Bagan Akun.

## Akses & Izin

- **`supplier_bill`** — membuka dan mengekspor daftar Tagihan Pemasok.
- **`supplier_bill.create`** — membuat tagihan baru.
- **`supplier_bill.edit`** — mengubah tagihan, termasuk mengonfirmasi dan membatalkan.
- **`supplier_bill.delete`** — menghapus tagihan berstatus Draf.
- **`supplier_bill.ocr`** — mengunggah dokumen OCR dan membuat draft tagihan dari hasil ekstraksi.
- **`supplier_bill.approve_match_variance`** — menyetujui penimpaan selisih 3-way match (dengan SoD).
- **`three_way_match_policy`** — melihat kebijakan pencocokan tiga arah PO–GR–Tagihan.
- **`three_way_match_policy.manage`** — mengubah toleransi dan tindakan kebijakan 3-way match.
- **`ap_payment`** — membuka dan mengekspor daftar Pembayaran Utang.
- **`ap_payment.create`** — membuat pembayaran baru.
- **`ap_payment.edit`** — mengubah pembayaran, termasuk mengonfirmasi dan membatalkan.
- **`ap_payment.delete`** — menghapus pembayaran berstatus Draf.
- **`ap_aging_report`**, **`ap_outstanding_report`**, **`ap_payment_history_report`** — membuka
  laporan terkait.

Tombol **Ekspor** pada daftar Tagihan Pemasok dan Pembayaran Utang memakai izin akses tampilan
masing-masing (`supplier_bill` / `ap_payment`), bukan izin akses terpisah.

Pengguna yang tercatat di satu cabang hanya melihat tagihan dan pembayaran cabangnya. Dokumen barunya selalu masuk ke
cabang itu, dan pembayarannya hanya bisa memakai tagihan cabang itu. Pemegang izin `view_all_branches` dan pengguna tanpa
cabang melihat dan memakai semua cabang di perusahaannya.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Tagihan Pemasok | `/supplier-bills` | Kelola tagihan dari pemasok |
| Pembayaran Utang | `/ap-payments` | Kelola pembayaran ke pemasok |
| Laporan Umur Utang | `/reports/ap-aging` | Laporan umur utang |
| Laporan Utang Belum Lunas | `/reports/ap-outstanding` | Daftar tagihan belum lunas |
| Riwayat Pembayaran Utang | `/reports/ap-payment-history` | Riwayat pembayaran |

---

## 1. Tagihan Pemasok

Halaman ini mengelola tagihan dari pemasok mulai dari pembuatan hingga pelunasan. Tagihan dapat
diubah selama berstatus Draf, lalu dikonfirmasi untuk memposting jurnal utang. Pembatalan dokumen
terposting memakai jurnal pembalik agar jejak audit tetap lengkap.

### Membuat Tagihan Pemasok

1. Buka menu **Tagihan Pemasok** → klik **Tambah**
2. Isi bagian utama:
   - **Pemasok** — pilih pemasok penerima tagihan
   - **Cabang** — cabang yang bertanggung jawab
   - **Tahun Fiskal** — tahun fiskal aktif
   - **Tanggal Tagihan** — tanggal pencatatan tagihan
   - **Jatuh Tempo** — tanggal jatuh tempo
   - **Syarat Pembayaran** — syarat pembayaran (opsional, mis. "Net 30")
   - **Nomor Faktur Pemasok** — nomor faktur dari pemasok (opsional)
   - **Mata Uang** — mata uang (default: IDR)
3. Tambahkan item:
   - Klik **Tambah Item** untuk membuka dialog
   - Bila tagihan ditautkan ke pesanan pembelian, pilih **Item PO**. Produk, kuantitas yang belum
     ditagih, harga, diskon, dan pajak terisi dari pesanan, lalu dipakai untuk pencocokan tiga arah
   - Isi: Deskripsi, Akun (akun beban/persediaan), Kuantitas, Harga Satuan, Diskon %, Pajak %
   - Total baris dihitung otomatis
4. Klik **Simpan** — tagihan dibuat dengan status `Draft` dan nomor otomatis (BILL-2026-000001)

### Siklus Status

```
Draft → Confirmed → Partially Paid → Paid
  ↓                       ↓
Cancelled              Overdue (jika melewati due date)
                          ↓
                     Void (jurnal reversal)
```

| Status | Penjelasan |
|--------|------------|
| **Draf** | Baru dibuat, masih bisa diubah |
| **Dikonfirmasi** | Dikonfirmasi, menunggu pembayaran |
| **Dibayar Sebagian** | Sebagian sudah dibayar |
| **Dibayar** | Lunas (amount_due = 0) |
| **Jatuh Tempo** | Melewati jatuh tempo dan belum lunas |
| **Dibatalkan** | Dibatalkan sebelum dikonfirmasi |
| **Batal** | Dibatalkan setelah dikonfirmasi |
| **Menunggu Persetujuan Pencocokan** | Tagihan berselisih 3-way match yang ditahan dan belum dapat dibayar |

> **Catatan**: Status `Partially Paid` dan `Paid` diperbarui **otomatis** saat pembayaran dialokasikan.

### Mengubah Status

- **Konfirmasi**: Ubah tagihan → ubah status ke `Confirmed` → Simpan
- **Batalkan (Draf)**: Ubah tagihan (status Draf) → ubah ke `Cancelled` → Simpan
- **Batalkan (terposting)**: Pada baris berstatus `Confirmed`, klik **Batalkan Tagihan** atau ubah status
  ke `Cancelled` → jurnal dibalik

### Aksi Posting & Pembatalan

- **Konfirmasi memposting jurnal.** Saat status diubah menjadi **Dikonfirmasi**, sistem otomatis
  memposting jurnal utang, lalu mengisi `confirmed_by` dan `confirmed_at`. Konfirmasi dapat
  dilakukan saat membuat tagihan baru atau saat mengubah tagihan berstatus Draf.
- **Pembatalan dokumen terposting memakai jurnal pembalik.** Untuk tagihan berstatus
  **Dikonfirmasi**, gunakan aksi baris **Batalkan Tagihan** atau ubah status menjadi **Dibatalkan**.
  Sistem membalik jurnal, mengubah status menjadi **Dibatalkan**, dan menyimpan dokumen sebagai
  jejak audit — dokumen tidak dihapus.
- **Pembatalan ditolak bila masih ada pembayaran aktif.** Tagihan tidak dapat dibatalkan selama
  masih memiliki alokasi pembayaran berstatus **Dikonfirmasi** atau **Direkonsiliasi**. Batalkan
  atau lepaskan alokasi pembayaran tersebut terlebih dahulu.
- **Hapus hanya untuk Draf.** Tagihan yang sudah dikonfirmasi atau memiliki jurnal tidak dapat
  dihapus; gunakan pembatalan agar jurnal pembalik tercatat.
- **Status Batal** (`void`) ditampilkan sebagai status final pada filter. Untuk membatalkan tagihan
  terposting, gunakan **Dibatalkan** agar jurnal pembalik dibuat.

### Ekspor Tagihan Pemasok

Tombol **Ekspor** mengunduh data sesuai filter aktif dalam format Excel (`.xlsx`) atau CSV. Kolom
yang diekspor: ID, Bill Number, Supplier, Branch, Department, Bill Date, Due Date, Supplier Invoice
#, Payment Terms, Currency, Status, Subtotal, Tax Amount, Discount Amount, Grand Total, Amount Paid,
Amount Due, Notes, dan Created At.

### OCR Dokumen Tagihan (On-Premise)

Tombol **Unggah & Isi Otomatis (OCR)** di header daftar Tagihan Pemasok (izin `supplier_bill.ocr`) membuka
dialog unggah dokumen dan pratinjau hasil ekstraksi.

1. Pilih **Cabang**, lalu pilih dokumen faktur (PDF/JPG/PNG/WEBP maksimum 10 MB).
2. Berkas diunggah per potongan (chunk) ke penyimpanan privat; form hanya mengirim token `upload_id`.
3. Klik **Mulai Ekstraksi OCR** — job berjalan asinkron dan muncul di daftar **Job OCR Terbaru**
   dengan status Antre, Diproses, Selesai, atau Gagal.
4. Tinjau field hasil ekstraksi (pemasok, nomor faktur, tanggal tagihan, jatuh tempo, mata uang,
   total, dan item baris). Bila pemasok belum cocok otomatis, pilih pemasok lewat **Pilih pemasok
   manual**.
5. Klik **Buat Draft Tagihan** — sistem membuat tagihan berstatus **Draf** (tanpa jurnal dan tanpa
   sisa utang) lalu menyorot baris tagihan baru di daftar.

Driver OCR bawaan nonaktif (`AP_OCR_DRIVER=disabled`) agar instalasi on-premise tetap fail-closed.
Aktifkan driver yang didukung (`deterministic_pdf_text` atau `openai_compatible_vision` dengan
endpoint yang lolos kebijakan jaringan) melalui konfigurasi server.

### Pencocokan Tiga Arah PO–GR–Tagihan

Kebijakan **Pencocokan Tiga Arah** (`/api/three-way-match/policy`) mengatur toleransi kuantitas (%),
toleransi harga (%), toleransi nominal (mata uang dasar), kewajiban penerimaan barang untuk item
berstok, serta tindakan atas selisih: **Tahan untuk persetujuan** atau **Blokir keras**.

- Saat konfirmasi tagihan yang tertaut PO/GR, sistem membandingkan kuantitas dan harga terhadap PO
  serta penerimaan barang terkonfirmasi.
- Bila selisih melewati toleransi dan kebijakan bertindak **Tahan untuk persetujuan**, tagihan
  berpindah ke status **Menunggu Persetujuan Pencocokan** (`pending_match_approval`) dengan
  `amount_due = 0` dan tanpa jurnal; tagihan belum dapat dibayar.
- Bila kebijakan bertindak **Blokir keras**, konfirmasi ditolak (422) sampai selisih dibereskan.
- Melalui aksi baris **Selisih Pencocokan**, peninjau melihat daftar selisih PO/GR/tagihan. Pengguna
  dengan izin `supplier_bill.approve_match_variance` dapat mengisi **Alasan penimpaan** (minimal 10
  karakter) lalu klik **Setujui Selisih** untuk mengonfirmasi tagihan dan memposting jurnal.
- **Pemisahan tugas (SoD):** pembuat tagihan tidak boleh menyetujui penimpaan selisihnya sendiri.
  Percobaan tersebut ditolak dengan pesan lokal `three_way_match.sod_violation`; minta pengguna
  berwenang lain untuk menyetujui.

---

## 2. Pembayaran Utang

Halaman ini mencatat pembayaran ke pemasok dan mengalokasikannya ke satu atau beberapa tagihan.
Pembayaran dapat melunasi sebagian atau beberapa tagihan sekaligus. Konfirmasi pembayaran otomatis
memposting jurnal dan memperbarui sisa tagihan.

### Membuat Pembayaran

1. Buka menu **Pembayaran Utang** → klik **Tambah**
2. Isi bagian utama:
   - **Pemasok** — pemasok yang dibayar
   - **Cabang** — cabang pembayar
   - **Tahun Fiskal** — tahun fiskal
   - **Tanggal Pembayaran** — tanggal pembayaran
   - **Metode Pembayaran** — Transfer Bank / Tunai / Cek / Giro / Lainnya
   - **Akun Bank** — akun kas/bank yang digunakan
   - **Jumlah Total** — nominal pembayaran
   - **Referensi** — nomor referensi transfer (opsional)
3. Tambahkan alokasi:
   - Klik **Tambah Alokasi** untuk membuka dialog
   - Pilih **Tagihan Pemasok** yang akan dibayar
   - Isi **Nominal Alokasi** (tidak boleh melebihi sisa tagihan)
   - Isi **Diskon Diambil** jika ada diskon pembayaran dini (opsional)
4. Klik **Simpan** — pembayaran dibuat dengan nomor otomatis (PAY-2026-000001)

> **Catatan departemen:** Pembayaran Utang tidak memiliki departemen. Jurnal pembayaran hanya menyentuh akun kas/bank dan utang, sehingga tidak masuk ke laporan Laba Rugi per departemen. Departemen dicatat pada Tagihan Pemasok (baris beban).

### Pembayaran Multi-Tagihan

Satu pembayaran bisa melunasi **beberapa tagihan sekaligus**:
- Tambahkan beberapa alokasi ke tagihan yang berbeda
- Total alokasi tidak boleh melebihi Jumlah Total pembayaran

### Pembayaran Sebagian

Satu tagihan bisa dibayar **bertahap**:
- Pembayaran 1: alokasi Rp 5.000.000 ke Tagihan A
- Pembayaran 2: alokasi Rp 3.000.000 ke Tagihan A
- Tagihan A otomatis berubah ke `Partially Paid`, lalu `Paid` saat lunas

### Validasi Otomatis

| Validasi | Penjelasan |
|----------|------------|
| Alokasi berlebih | Tidak bisa mengalokasikan lebih dari sisa tagihan |
| Status tagihan | Hanya tagihan `Confirmed`/`Partially Paid`/`Overdue` yang bisa dibayar |
| Sinkronisasi nominal | `amount_paid` dan `amount_due` di tagihan diperbarui otomatis |

### Menghapus Pembayaran

Saat pembayaran dihapus:
- Semua alokasi dikembalikan
- `amount_paid` di setiap tagihan yang terkait dikurangi
- Status tagihan otomatis disesuaikan (bisa kembali ke `Confirmed`)

### Aksi Posting & Pembatalan

- **Konfirmasi memposting jurnal.** Saat status diubah menjadi **Dikonfirmasi**, sistem otomatis
  memposting jurnal pembayaran (mendebit akun utang pemasok dan mengkredit akun bank/kas yang
  dipilih), lalu mengisi `confirmed_by` dan `confirmed_at`.
- **Menunggu Persetujuan mereset persetujuan.** Saat status diubah menjadi **Menunggu Persetujuan**,
  `approved_by` dan `approved_at` dikosongkan agar persetujuan lama tidak terbawa.
- **Pembatalan memakai jurnal pembalik.** Untuk pembayaran berstatus **Dikonfirmasi**, gunakan aksi
  baris **Batalkan Pembayaran** atau ubah status menjadi **Dibatalkan**. Sistem membalik jurnal,
  melepaskan seluruh alokasi, menghitung ulang sisa tagihan, dan menyimpan dokumen sebagai jejak
  audit.
- **Hapus hanya untuk Draf.** Pembayaran yang sudah diposting tidak dapat dihapus; gunakan
  pembatalan agar jurnal pembalik tercatat.

### Ekspor Pembayaran Utang

Tombol **Ekspor** mengunduh data sesuai filter aktif. Kolom yang diekspor: ID, Payment Number,
Supplier, Branch, Bank Account, Payment Date, Payment Method, Currency, Status, Total Amount, Total
Allocated, Total Unallocated, Reference, Notes, dan Created At.

---

## 3. Laporan

### Laporan Umur Utang

Menampilkan tagihan yang belum lunas dikelompokkan berdasarkan umur:
- **Current** — belum jatuh tempo
- **1-30 hari** — terlambat 1-30 hari
- **31-60 hari** — terlambat 31-60 hari
- **61-90 hari** — terlambat 61-90 hari
- **>90 hari** — terlambat lebih dari 90 hari

**Filter**: Pemasok, Cabang, Status, Rentang Tanggal

### Laporan Utang Belum Lunas

Daftar semua tagihan yang belum lunas (status: Dikonfirmasi, Dibayar Sebagian, Jatuh Tempo), diurutkan berdasarkan jatuh tempo.

**Filter**: Pemasok, Cabang, Rentang Jatuh Tempo

### Riwayat Pembayaran Utang

Riwayat semua pembayaran yang sudah dikonfirmasi/direkonsiliasi.

**Filter**: Pemasok, Cabang, Metode Pembayaran, Rentang Tanggal

### Ekspor

Semua laporan bisa diekspor ke **Excel (.xlsx)** dengan klik tombol Ekspor.

---

## 4. Integrasi Pipeline

Tagihan Pemasok dan Pembayaran Utang memiliki siklus pipeline yang bisa dikelola melalui Aksi Status Entitas:

- **Siklus Tagihan Pemasok**: 7 status, 10 transisi
- **Siklus Pembayaran Utang**: 6 status, 7 transisi

Pipeline memungkinkan:
- Pelacakan riwayat transisi status
- Konfigurasi izin akses per transisi
- Konfirmasi dan komentar wajib untuk transisi sensitif (Batal)

---

## 5. Izin Akses

| Izin Akses | Akses |
|-----------|-------|
| `supplier_bill` | Lihat & daftar tagihan pemasok |
| `supplier_bill.create` | Membuat tagihan baru |
| `supplier_bill.edit` | Mengubah tagihan |
| `supplier_bill.delete` | Menghapus tagihan |
| `ap_payment` | Lihat & daftar pembayaran utang |
| `ap_payment.create` | Membuat pembayaran baru |
| `ap_payment.edit` | Mengubah pembayaran |
| `ap_payment.delete` | Menghapus pembayaran |
| `ap_aging_report` | Akses Laporan Umur Utang |
| `ap_outstanding_report` | Akses Laporan Utang Belum Lunas |
| `ap_payment_history_report` | Akses Laporan Riwayat Pembayaran Utang |

---

## 6. Tips & Praktik Terbaik

1. **Selalu konfirmasi tagihan** sebelum membuat pembayaran — hanya tagihan yang sudah dikonfirmasi yang bisa dibayar
2. **Gunakan Syarat Pembayaran** untuk pelacakan jatuh tempo yang konsisten
3. **Cek Laporan Umur Utang** secara berkala untuk identifikasi tagihan jatuh tempo
4. **Jangan hapus pembayaran** yang sudah dikonfirmasi — gunakan Batal untuk jejak audit
5. **Nomor Faktur Pemasok** membantu rekonsiliasi dengan faktur fisik dari pemasok

---

## FAQ & Tips

**Q:** Bagaimana cara membuat pembayaran ke pemasok yang benar?

**J:** Buka menu Pembayaran Utang, klik Tambah. Isi bagian utama: pilih Pemasok, Cabang, Tahun Fiskal, Tanggal Pembayaran, Metode Pembayaran, dan Akun Bank. Masukkan Jumlah Total sesuai nominal yang akan dibayarkan. Tambahkan alokasi dengan klik Tambah Alokasi: pilih Tagihan Pemasok yang ingin dibayar, isi Nominal Alokasi (tidak boleh melebihi sisa tagihan), dan opsional isi Diskon Diambil jika ada potongan pembayaran dini. Klik Simpan. Nomor pembayaran (PAY-YYYY-NNNNNN) akan dibuat otomatis.

**Q:** Apa saja status yang dimiliki Pembayaran Utang dan apa artinya?

**J:** Status pembayaran terdiri dari: **Draf** (baru dibuat, bisa diubah dan dihapus), **Menunggu Persetujuan** (menunggu persetujuan dari penyetuju), **Dikonfirmasi** (sudah dikonfirmasi dan jurnal otomatis terposting ke buku besar), **Direkonsiliasi** (sudah dicocokkan dengan rekening koran/rekening bank), **Dibatalkan** (dibatalkan sebelum dikonfirmasi), dan **Batal** (dibatalkan setelah dikonfirmasi dengan jurnal pembalik).

**Q:** Apa yang terjadi ketika pembayaran dikonfirmasi (Dikonfirmasi)?

**J:** Saat status diubah menjadi Dikonfirmasi, sistem otomatis mencatat siapa yang mengonfirmasi dan kapan (confirmed_by, confirmed_at). Sistem juga otomatis memposting jurnal akuntansi (mendebit akun utang pemasok dan mengkredit akun bank/kas yang dipilih) melalui PostApPaymentJournalAction. Setelah dikonfirmasi, pembayaran tidak bisa diubah bebas -- hanya bisa dibatalkan jika perlu.

**Q:** Apa yang terjadi jika pembayaran dibatalkan atau dihapus?

**J:** Saat pembayaran dihapus (status Draf/Dibatalkan), semua alokasi akan dikembalikan: amount_paid di setiap Tagihan Pemasok yang terkait akan dikurangi, amount_due dihitung ulang, dan status tagihan otomatis disesuaikan (misalnya dari Dibayar kembali ke Dibayar Sebagian atau Dikonfirmasi). Jika pembayaran sudah Dikonfirmasi dan ingin dibatalkan, gunakan status Batal agar jurnal pembalik tercatat dan jejak audit tetap lengkap.

**Q:** Bagaimana cara mencari dan memfilter data pembayaran?

**J:** Gunakan kolom pencarian di halaman Pembayaran Utang untuk mencari berdasarkan nomor pembayaran, referensi, atau catatan. Filter tersedia untuk Pemasok (pilih pemasok tertentu), Cabang, Metode Pembayaran (Transfer Bank/Tunai/Cek/Giro/Lainnya), Status (Draf/Menunggu Persetujuan/Dikonfirmasi/Direkonsiliasi/Dibatalkan/Batal), dan Rentang Tanggal. Klik judul kolom untuk mengurutkan data berdasarkan Nomor Pembayaran, Pemasok, Cabang, Tanggal Pembayaran, Metode Pembayaran, Status, atau Jumlah Total.

**Q:** Bagaimana hubungan antara Pembayaran Utang dengan Tagihan Pemasok?

**J:** Satu Pembayaran Utang bisa membayar satu atau beberapa Tagihan Pemasok sekaligus (pembayaran multi-tagihan). Sebaliknya, satu Tagihan Pemasok bisa dibayar bertahap melalui beberapa Pembayaran Utang (pembayaran sebagian). Saat pembayaran dibuat, alokasi menghubungkan pembayaran ke tagihan tertentu dengan nominal tertentu. Sistem otomatis memvalidasi bahwa nominal alokasi tidak melebihi sisa tagihan (amount_due) dan hanya tagihan dengan status Dikonfirmasi/Dibayar Sebagian/Jatuh Tempo yang bisa dialokasikan.

**Q:** Bagaimana cara mengekspor data pembayaran ke Excel?

**J:** Buka halaman Pembayaran Utang. Gunakan filter yang tersedia untuk mempersempit data yang ingin diekspor (pemasok, cabang, metode pembayaran, status, rentang tanggal). Klik tombol Ekspor di bilah alat. File Excel (.xlsx) akan diunduh dengan kolom: Payment Number, Supplier, Branch, Payment Date, Payment Method, Currency, Status, Total Amount, Total Allocated, Total Unallocated, Reference, Notes, Created By, dan Created At. Kolom yang diekspor akan sesuai dengan filter yang diterapkan.

**Q:** Apakah sistem mendukung multi-mata uang dalam pembayaran?

**J:** Ya, setiap Pembayaran Utang memiliki kolom Currency. Secara default menggunakan IDR, namun bisa diubah ke mata uang lain saat membuat pembayaran. Jumlah Total dan alokasi akan mengikuti mata uang yang dipilih. Format tampilan nominal di tabel dan formulir akan menyesuaikan dengan pengaturan regional (menggunakan format mata uang yang sesuai).

**Q:** Apa yang dimaksud dengan Total Unallocated pada tabel Pembayaran Utang?

**J:** Total Unallocated adalah selisih antara Jumlah Total pembayaran dengan total alokasi ke Tagihan Pemasok (total_allocated). Jika Anda membuat pembayaran sebesar Rp 10.000.000 tetapi baru mengalokasikan Rp 7.000.000 ke tagihan, maka Total Unallocated akan menampilkan Rp 3.000.000. Gunakan informasi ini untuk memastikan seluruh dana pembayaran sudah dialokasikan dengan benar ke tagihan yang sesuai.

**Q:** Bagaimana alur persetujuan untuk Pembayaran Utang?

**J:** Setelah pembayaran dibuat dengan status Draf, ubah status ke Menunggu Persetujuan untuk mengajukan persetujuan. Penyetuju yang memiliki izin akses dapat menyetujui pembayaran melalui menu Persetujuan Saya atau langsung di halaman ubah pembayaran. Setelah disetujui, status berubah menjadi Dikonfirmasi dan jurnal otomatis terposting. Jika pembayaran ditolak, status bisa dikembalikan ke Draf untuk diperbaiki. Proses persetujuan dicatat lengkap dengan approved_by dan approved_at untuk keperluan jejak audit.
