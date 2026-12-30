# Panduan: Piutang Usaha

## Gambaran Umum

Modul Piutang Usaha mengelola **siklus piutang lengkap** — dari penerbitan faktur pelanggan (Faktur Pelanggan), penerimaan pembayaran (Penerimaan Piutang), uang muka pelanggan (Customer Down Payments), hingga pengurangan piutang melalui nota kredit (Nota Kredit). Modul ini terintegrasi dengan Pipeline dan Bagan Akun.

## Akses & Izin

- **`customer_invoice`** — membuka dan mengekspor daftar Faktur Pelanggan.
- **`customer_invoice.create`** — membuat faktur baru.
- **`customer_invoice.edit`** — mengubah faktur, termasuk mengirim dan membatalkan.
- **`customer_invoice.delete`** — menghapus faktur berstatus Draf.
- **`ar_receipt`** — membuka dan mengekspor daftar Penerimaan Piutang.
- **`ar_receipt.create`** — membuat penerimaan baru.
- **`ar_receipt.edit`** — mengubah penerimaan, termasuk mengonfirmasi dan membatalkan.
- **`ar_receipt.delete`** — menghapus penerimaan berstatus Draf.
- **`customer_down_payment`** — membuka dan melihat daftar Uang Muka Pelanggan.
- **`customer_down_payment.create`** — membuat draf uang muka pelanggan.
- **`customer_down_payment.edit`** — mengubah draf, mengonfirmasi, memakai ke faktur, membatalkan, dan membalik pemakaian uang muka.
- **`customer_down_payment.delete`** — menghapus draf uang muka pelanggan.
- **`credit_note`** — membuka dan mengekspor daftar Nota Kredit.
- **`credit_note.create`** — membuat nota kredit baru.
- **`credit_note.edit`** — mengubah, menerapkan (**Terapkan**), dan membatalkan nota kredit.
- **`credit_note.delete`** — menghapus nota kredit berstatus Draf.
- **`ar_aging_report`**, **`ar_outstanding_report`**, **`customer_statement_report`** — membuka
  laporan terkait.

Tombol **Ekspor** pada daftar Faktur Pelanggan, Penerimaan Piutang, dan Nota Kredit memakai
izin akses tampilan masing-masing, bukan izin akses terpisah.

Pengguna yang tercatat di satu cabang hanya melihat faktur, penerimaan, uang muka, dan nota kredit cabangnya. Dokumen barunya
selalu masuk ke cabang itu, dan penerimaan, uang muka, serta nota kreditnya hanya bisa memakai faktur cabang itu (pemakaian uang muka ke faktur cabang lain memakai akun kliring antarcabang). Pemegang izin
`view_all_branches` dan pengguna tanpa cabang melihat dan memakai semua cabang di perusahaannya.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Faktur Pelanggan | `/customer-invoices` | Kelola faktur pelanggan |
| Penerimaan Piutang | `/ar-receipts` | Kelola penerimaan pembayaran |
| Uang Muka Pelanggan | `/customer-down-payments` | Kelola uang muka pelanggan |
| Nota Kredit | `/credit-notes` | Kelola nota kredit |
| Laporan Umur Piutang | `/reports/ar-aging` | Laporan umur piutang |
| Laporan Piutang Belum Lunas | `/reports/ar-outstanding` | Daftar faktur belum lunas |
| Laporan Mutasi Pelanggan | `/reports/customer-statement` | Laporan transaksi per pelanggan |

---

## 1. Faktur Pelanggan

Halaman ini mengelola faktur penjualan kepada pelanggan mulai dari pembuatan hingga pelunasan.
Faktur dapat diubah selama berstatus Draf, lalu dikonfirmasi untuk memposting jurnal piutang.
Pembatalan dokumen terposting memakai jurnal pembalik agar jejak audit tetap lengkap.

### Membuat Faktur

1. Buka menu **Faktur Pelanggan** → klik **Tambah**
2. Isi bagian utama:
   - **Pelanggan** — pelanggan yang ditagih
   - **Cabang** — cabang penerbit
   - **Tahun Fiskal** — tahun fiskal aktif
   - **Tanggal Faktur** — tanggal penerbitan
   - **Jatuh Tempo** — tanggal jatuh tempo
   - **Syarat Pembayaran** — syarat pembayaran (opsional, mis. "Net 30", "COD")
   - **Mata Uang** — mata uang (default: IDR)
3. Tambahkan item:
   - Klik **Tambah Item** untuk membuka dialog
   - Isi: Produk (opsional), Akun (akun pendapatan), Satuan (opsional), Deskripsi, Kuantitas, Harga Satuan, Diskon %, Pajak %
   - Total baris dihitung otomatis
   - Isi **Pajak %** sesuai tarif PPN keluaran di grup pajak perusahaan (mis. 11), atau 0 bila tidak kena PPN.
     Bila tidak ada grup pajak aktif dengan tarif itu, atau satu faktur memakai beberapa tarif, rincian PPN tidak
     terbentuk: PPN ikut dibukukan ke akun pendapatan dan Faktur Pajaknya tidak bisa diekspor ke Coretax
4. Klik **Simpan** — faktur dibuat dengan status `Draft` dan nomor otomatis (INV-2026-000001)

### Siklus Status

```
Draft → Sent → Partially Paid → Paid
  ↓                  ↓
Cancelled         Overdue (jika melewati due date)
                     ↓
                Void (jurnal reversal)
```

| Status | Penjelasan |
|--------|------------|
| **Draf** | Baru dibuat, masih bisa diubah |
| **Terkirim** | Dikirim ke pelanggan, piutang tercatat |
| **Dibayar Sebagian** | Sebagian sudah diterima pembayarannya |
| **Dibayar** | Lunas (amount_due = 0) |
| **Jatuh Tempo** | Melewati jatuh tempo dan belum lunas |
| **Dibatalkan** | Dibatalkan sebelum dikirim |
| **Batal** | Dibatalkan setelah dikirim |

> **Catatan**: Status `Partially Paid` dan `Paid` diperbarui **otomatis** saat pembayaran diterima atau nota kredit diterapkan.

### Mengubah Status

- **Kirim**: Ubah faktur → ubah status ke `Sent` → Simpan (otomatis set `sent_by` dan `sent_at`)
- **Batalkan**: Ubah faktur (status Draf) → ubah ke `Cancelled` → Simpan
- **Batal**: Ubah faktur (status Terkirim) → ubah ke `Void` → Simpan

### Aksi Posting & Pembatalan

- **Kirim memposting jurnal.** Saat status diubah menjadi **Terkirim**, sistem otomatis memposting
  jurnal piutang, lalu mengisi `sent_by` dan `sent_at`. Pengiriman dapat dilakukan saat membuat
  faktur baru atau saat mengubah faktur berstatus Draf.
- **Pembatalan dokumen terposting memakai jurnal pembalik.** Untuk faktur berstatus **Terkirim**,
  gunakan aksi baris **Batalkan Faktur** atau ubah status menjadi **Dibatalkan**/**Batal**. Sistem
  membalik jurnal, mengubah status menjadi final, dan menyimpan dokumen sebagai jejak audit.
- **Pembatalan ditolak bila masih ada turunan aktif.** Faktur tidak dapat dibatalkan selama masih
  memiliki alokasi penerimaan berstatus **Dikonfirmasi**/**Direkonsiliasi**, atau nota kredit
  berstatus **Diterapkan**. Lepaskan atau batalkan dokumen tersebut terlebih dahulu.
- **Faktur dari pesanan penjualan bisa ditagih ulang setelah dibatalkan.** Kuantitasnya kembali ke pesanan, kecuali
  barang yang sudah diretur. Faktur termin yang sudah dikirim tidak melepas terminnya.
- **Hapus hanya untuk Draf.** Faktur yang sudah dikirim atau memiliki jurnal tidak dapat dihapus;
  gunakan pembatalan agar jurnal pembalik tercatat.

### Unduh PDF dan Cetak Faktur

Buka detail faktur lewat aksi **Lihat**, lalu klik **Unduh PDF** untuk menyimpan berkas, atau **Cetak** untuk membuka PDF di tab
baru dan mencetaknya dari penampil PDF browser. Izinkan pop-up bila browser memblokirnya.

- Kop dokumen memakai nama, logo, dan NPWP perusahaan penerbit. Bila logo belum diunggah, tampil inisial perusahaan.
- Alamat, telepon, dan email di **Pengaturan** hanya dipakai untuk perusahaan default. Perusahaan lain memakai alamat pajak cabangnya.
- Bahasa dokumen mengikuti bahasa tampilan Anda saat itu.

### Lampiran Faktur

Setiap faktur bisa memiliki satu lampiran, misalnya faktur pajak atau bukti transfer. Buka detail faktur, klik **Pilih Berkas** di bagian
**Lampiran**, tunggu unggahan selesai, lalu klik **Simpan Lampiran**. Lampiran bisa diubah pada status apa pun, termasuk Terkirim dan Dibayar.
Nilai, item, status, dan jurnal faktur tidak berubah.

- Berkas yang diterima: PDF, JPG, PNG, atau WebP, maksimal 10 MB.
- Memasang, mengganti, dan menghapus lampiran memerlukan izin `customer_invoice.edit`. Pengguna lain yang bisa melihat faktur tetap bisa mengunduhnya.
- **Ganti Lampiran** dan **Hapus Lampiran** menghapus berkas lama secara permanen. Log audit mencatat nama berkas dan pelakunya.
- Lampiran tidak ikut terkirim lewat **Kirim Email** dan tidak tampil di PDF faktur.

### Kirim Faktur lewat Email

Klik **Kirim Email** di detail faktur untuk mengirim PDF-nya ke pelanggan. Tombol ini membutuhkan izin `customer_invoice.edit`. Penerima terisi
dari email pelanggan bila ada; **CC**, **Subjek**, dan **Pesan** opsional.

- Status faktur tidak berubah setelah email terkirim.
- Penerima dan nomor dokumen dicatat di **Audit Log**. Batasnya 10 email per menit untuk setiap pengguna.
- Bila email keluar belum diatur, minta administrator mengisi SMTP di **Pengaturan**.

### Pengingat Tagihan Otomatis

Bila administrator menyalakannya di **Pengaturan Admin > Pengingat Tagihan**, sistem mengirim email dan PDF faktur ke pelanggan
beberapa hari setelah jatuh tempo (bawaan: hari ke-3, ke-14, dan ke-30).

- Hanya faktur **Terkirim**, **Dibayar Sebagian**, atau **Jatuh Tempo** yang masih punya sisa tagihan.
- Jatuh tempo mengikuti tanggal kesepakatan kontrabon bila ada. Tagihan yang tertutup giro mundur tidak ditagih, kecuali gironya
  ditolak.
- Riwayatnya tampil di detail faktur, bagian **Pengingat tagihan**: tanggal, penerima, sisa tagihan saat itu, dan hasilnya.
- **Belum pasti terkirim** berarti prosesnya terhenti saat mengirim. Sistem tidak mengulanginya agar pelanggan tidak menerima email
  ganda; gunakan **Kirim Email** bila perlu.
- Untuk mengecualikan pelanggan, matikan **Kirim pengingat tagihan otomatis** di formulir pelanggan.

### Ekspor Faktur Pelanggan

Tombol **Ekspor** mengunduh data sesuai filter aktif dalam format Excel (`.xlsx`) atau CSV. Kolom
yang diekspor: ID, Invoice Number, Customer, Branch, Department, Fiscal Year, Invoice Date, Due Date,
Payment Terms, Currency, Status, Subtotal, Tax Amount, Discount Amount, Grand Total, Amount
Received, Credit Note Amount, Amount Due, Notes, dan Created At.

---

## 2. Penerimaan Piutang

Halaman ini mencatat penerimaan pembayaran dari pelanggan dan mengalokasikannya ke faktur. Satu
penerimaan dapat melunasi beberapa faktur, dan satu faktur dapat dibayar bertahap. Konfirmasi
penerimaan otomatis memposting jurnal dan memperbarui sisa piutang.

### Membuat Penerimaan

1. Buka menu **Penerimaan Piutang** → klik **Tambah**
2. Isi bagian utama:
   - **Pelanggan** — pelanggan yang membayar
   - **Cabang** — cabang penerima
   - **Tahun Fiskal** — tahun fiskal
   - **Tanggal Penerimaan** — tanggal penerimaan
   - **Metode Pembayaran** — Transfer Bank / Tunai / Cek / Giro / Kartu Kredit / Lainnya
   - **Akun Bank** — akun kas/bank yang menerima
   - **Jumlah Total** — nominal yang diterima
   - **Referensi** — nomor referensi transfer (opsional)
3. Tambahkan alokasi:
   - Klik **Tambah Alokasi** untuk membuka dialog
   - Pilih **Faktur Pelanggan** yang dilunasi (hanya faktur Terkirim/Dibayar Sebagian/Jatuh Tempo)
   - Isi **Nominal Alokasi** (tidak boleh melebihi sisa piutang)
   - Isi **Diskon Diberikan** jika ada diskon pembayaran dini (opsional)
4. Klik **Simpan** — penerimaan dibuat dengan nomor otomatis (RCV-2026-000001)

> **Catatan departemen:** Penerimaan Piutang tidak memiliki departemen. Jurnal penerimaan hanya menyentuh akun kas/bank dan piutang, sehingga tidak masuk ke laporan Laba Rugi per departemen. Departemen dicatat pada Faktur Pelanggan (baris pendapatan).

### Unduh PDF dan Cetak Bukti Penerimaan

Buka detail penerimaan lewat aksi **Lihat**, lalu klik **Unduh PDF** atau **Cetak**. Bukti memuat metode pembayaran, referensi,
faktur yang dilunasi beserta diskon dan PPh yang dipotong, dan total yang diterima. Akun kas/bank internal tidak dicetak.

### Penerimaan Multi-Faktur

Satu penerimaan bisa melunasi **beberapa faktur sekaligus**:
- Tambahkan beberapa alokasi ke faktur yang berbeda
- Total alokasi tidak boleh melebihi Jumlah Total penerimaan

### Penerimaan Sebagian

Satu faktur bisa dibayar **bertahap**:
- Penerimaan 1: alokasi Rp 5.000.000 ke Faktur A
- Penerimaan 2: alokasi Rp 3.000.000 ke Faktur A
- Faktur A otomatis berubah ke `Partially Paid`, lalu `Paid` saat lunas

### Validasi Otomatis

| Validasi | Penjelasan |
|----------|------------|
| Alokasi berlebih | Tidak bisa mengalokasikan lebih dari sisa piutang |
| Status faktur | Hanya faktur `Sent`/`Partially Paid`/`Overdue` yang bisa dialokasikan |
| Pemblokiran status Batal/Dibatalkan | Tidak bisa mengalokasikan ke faktur yang sudah batal/dibatalkan |
| Sinkronisasi nominal | `amount_received` dan `amount_due` di faktur diperbarui otomatis |

### Menghapus Penerimaan

Saat penerimaan dihapus:
- Semua alokasi dikembalikan
- `amount_received` di setiap faktur yang terkait dikurangi
- Status faktur otomatis disesuaikan (bisa kembali ke `Sent`)

### Aksi Posting & Pembatalan

- **Konfirmasi memposting jurnal.** Saat status diubah menjadi **Dikonfirmasi**, sistem otomatis
  memposting jurnal penerimaan (mendebit akun bank/kas dan mengkredit akun piutang), lalu mengisi
  `confirmed_by` dan `confirmed_at`.
- **Pembatalan memakai jurnal pembalik.** Untuk penerimaan berstatus **Dikonfirmasi**, gunakan aksi
  baris **Batalkan Penerimaan** atau ubah status menjadi **Dibatalkan**. Sistem membalik jurnal,
  melepaskan seluruh alokasi, menghitung ulang `amount_received`/`amount_due` faktur, dan
  menyimpan dokumen sebagai jejak audit.
- **Hapus hanya untuk Draf.** Penerimaan yang sudah diposting tidak dapat dihapus; gunakan
  pembatalan agar jurnal pembalik tercatat.

### Ekspor Penerimaan Piutang

Tombol **Ekspor** mengunduh data sesuai filter aktif. Kolom yang diekspor: ID, Receipt Number,
Customer, Branch, Fiscal Year, Receipt Date, Payment Method, Bank Account, Currency, Status, Total
Amount, Total Allocated, Total Unallocated, Reference, Notes, dan Created At.

---

## 3. Nota Kredit

Halaman ini mengelola nota kredit untuk mengurangi nilai piutang pelanggan. Nota kredit dapat
diterapkan ke faktur tertentu atau menjadi saldo kredit pelanggan. Konfirmasi nota kredit otomatis
memposting jurnal dan menyesuaikan sisa tagihan.

### Membuat Nota Kredit

1. Buka menu **Nota Kredit** → klik **Tambah**
2. Isi bagian utama:
   - **Pelanggan** — pelanggan penerima nota kredit
   - **Faktur Pelanggan** — faktur yang dikurangi (opsional)
   - **Cabang** — cabang penerbit
   - **Tahun Fiskal** — tahun fiskal
   - **Tanggal Nota Kredit** — tanggal penerbitan
   - **Alasan** — alasan: Retur / Diskon / Koreksi / Piutang Tak Tertagih / Lainnya
3. Tambahkan item:
   - Klik **Tambah Item** untuk membuka dialog
   - Isi: Produk (opsional), Akun (akun retur/koreksi), Deskripsi, Kuantitas, Harga Satuan, Pajak %
4. Klik **Simpan** — nota kredit dibuat dengan status `Draft` dan nomor otomatis (CN-2026-000001)

> **Nota kredit dari retur penjualan** mengikuti returnya. Item, kuantitas, harga, pajak, dan data utamanya terkunci;
> yang bisa diubah hanya catatan, deskripsi baris, dan status. Bila returnya belum tertaut ke faktur, faktur pelanggan
> masih bisa ditautkan supaya nota kreditnya dapat diterapkan. Lakukan ini hanya bila faktur itu memang memuat barang
> yang diretur. Faktur dari pesanan yang dibuat setelah retur sudah tidak memuatnya, jadi batalkan nota kreditnya.
> Untuk mengoreksi kuantitas atau harga, batalkan retur penjualannya lalu buat retur baru.

### Siklus Status

```
Draft → Confirmed → Applied
  ↓
Cancelled
  ↓ (setelah dikonfirmasi)
Void
```

| Status | Penjelasan |
|--------|------------|
| **Draf** | Baru dibuat, masih bisa diubah |
| **Dikonfirmasi** | Dikonfirmasi, siap diterapkan |
| **Diterapkan** | Sudah diterapkan ke faktur, piutang berkurang |
| **Dibatalkan** | Dibatalkan sebelum dikonfirmasi |
| **Batal** | Dibatalkan setelah dikonfirmasi |

### Menerapkan Nota Kredit

Setelah nota kredit berstatus `Confirmed`, nota kredit bisa diterapkan ke faktur:

1. Buka rincian Nota Kredit yang sudah `Confirmed`
2. Klik **Terapkan** (atau `POST /api/credit-notes/{id}/apply`)
3. Sistem akan:
   - Memvalidasi nominal nota kredit ≤ amount_due faktur
   - Memperbarui `invoice.credit_note_amount`
   - Mengurangi `invoice.amount_due`
   - Mengubah status nota kredit ke `Applied`
   - Memperbarui status faktur otomatis (bisa jadi `Paid` jika lunas)

### Validasi Penerapan

| Validasi | Penjelasan |
|----------|------------|
| Pemeriksaan status | Hanya nota kredit `Confirmed` yang bisa diterapkan |
| Tautan faktur | Nota kredit harus terhubung ke faktur (`customer_invoice_id` wajib) |
| Pemeriksaan nominal | grand_total nota kredit tidak boleh melebihi amount_due faktur |

### Aksi Posting & Pembatalan

- **Konfirmasi belum memposting jurnal.** Mengubah status menjadi **Dikonfirmasi** hanya mengisi
  `confirmed_by` dan `confirmed_at`. Jurnal nota kredit baru dibuat saat nota kredit **diterapkan**.
- **Penerapan memposting jurnal dan mengurangi piutang.** Saat nota kredit diterapkan, sistem memposting jurnal
  nota kredit, mengubah status menjadi **Diterapkan**, menambah `credit_note_amount`, mengurangi
  `amount_due` faktur, lalu memperbarui status pembayaran faktur.
- **Pembatalan memakai jurnal pembalik.** Untuk nota kredit berstatus **Dikonfirmasi** atau **Diterapkan**,
  gunakan aksi baris **Batalkan Nota Kredit** atau ubah status menjadi **Dibatalkan**. Sistem membalik
  jurnal, menghitung ulang `credit_note_amount`/`amount_due` faktur, dan menyimpan dokumen sebagai
  jejak audit.
- **Hapus hanya untuk Draf.** Nota kredit yang sudah dikonfirmasi atau diterapkan tidak dapat dihapus;
  gunakan pembatalan agar jurnal pembalik tercatat.

### Ekspor Nota Kredit

Tombol **Ekspor** mengunduh data sesuai filter aktif. Kolom yang diekspor: ID, Credit Note Number,
Customer, Invoice Number, Branch, Department, Fiscal Year, Credit Note Date, Reason, Status,
Subtotal, Tax Amount, Grand Total, Notes, dan Created At.

---

## 4. Uang Muka Pelanggan

Halaman **Uang Muka Pelanggan** mencatat pembayaran di muka dari pelanggan sebelum barang atau jasa
diserahkan. Uang muka dicatat sebagai **liabilitas kontrak** (akun `21320` Customer Down Payments)
sampai dipakai untuk faktur pelanggan atau dibatalkan. Daftar menampilkan nomor, tanggal, pelanggan,
total, jumlah yang sudah dipakai, sisa, dan status, dengan pencarian serta filter status dan tanggal.

### Kapan memakai uang muka, bukan penerimaan

- Gunakan **Uang Muka Pelanggan** bila pelanggan membayar lebih dulu **sebelum** faktur terbit atau
  sebelum barang/jasa diserahkan, misalnya uang muka proyek atau pesanan khusus.
- Gunakan **Penerimaan Piutang** bila pelanggan melunasi atau membayar sebagian **faktur yang sudah
  terbit**.
- Uang muka belum mengurangi piutang sampai dipakai ke faktur. Penerimaan langsung mengurangi
  `amount_received` dan `amount_due` faktur.

### Membuat dan mengonfirmasi

1. Buka menu **Uang Muka Pelanggan** → klik **Tambah**.
2. Isi pelanggan, cabang, tanggal uang muka, metode pembayaran, akun bank, mata uang, dan **nilai
   bersih sebelum PPN**. Untuk mata uang asing, isi kurs atau biarkan kosong agar sistem memakai
   kurs komersial yang berlaku pada tanggal dokumen.
3. Opsional: pilih **Grup Pajak** untuk menghitung PPN keluaran, isi referensi dan catatan.
4. Klik **Simpan** — dokumen dibuat berstatus **Draf** dengan nomor otomatis (`DP-YYYY-NNNNNN`) dan
   belum ada jurnal.
5. Klik **Konfirmasi** pada menu aksi baris atau detail. Sistem memposting jurnal penerimaan uang
   muka dan mengubah status menjadi **Dikonfirmasi**. Draf masih bisa diubah atau dihapus; setelah
   dikonfirmasi tidak bisa diubah atau dihapus.

### Memakai uang muka ke faktur

1. Pada uang muka berstatus **Dikonfirmasi** atau **Dipakai Sebagian**, pilih **Pakai ke Faktur**.
2. Pilih salah satu faktur yang memenuhi syarat: faktur pelanggan yang sama, mata uang yang sama,
   berstatus **Terkirim**, **Dibayar Sebagian**, atau **Jatuh Tempo**, dan masih memiliki sisa
   tagihan.
3. Dialog menampilkan sisa uang muka dan sisa tagihan faktur, lalu mengusulkan nilai terkecil dari
   keduanya. Anda bisa menyesuaikan nilai, tanggal pemakaian (opsional, antara tanggal uang muka,
   tanggal faktur, dan hari ini), dan catatan.
4. Klik **Pakai**. Nilai yang dipakai adalah nilai bruto (termasuk PPN) dan tidak boleh melebihi
   sisa uang muka maupun sisa tagihan faktur. Faktur diperbarui (`down_payment_applied` dan
   `amount_due`), status faktur menyesuaikan (mis. **Dibayar Sebagian** atau **Dibayar**), dan status
   uang muka menjadi **Dipakai Sebagian** atau **Dipakai Penuh**.

Uang muka yang sudah dipakai ke faktur terlihat di detail faktur pelanggan, detail faktur portal
pelanggan, serta kolom **Uang Muka yang Dipakai** pada laporan Umur Piutang, Piutang Belum Lunas, dan
Mutasi Pelanggan (disembunyikan secara bawaan bersama kolom Nota Kredit pada laporan aging/outstanding).

### Jurnal

- **Konfirmasi uang muka** (tanggal uang muka): mendebit akun kas/bank (`11110` atau akun bank yang
  dipilih) sebesar total, mengkredit akun liabilitas kontrak `21320` sebesar nilai bersih, dan
  mengkredit akun PPN keluaran (`21300`) sebesar PPN bila ada grup pajak.
- **Pemakaian ke faktur** (tanggal pemakaian): mendebit `21320` sebesar nilai dasar porsi bersih uang muka,
  mendebit `21300` sebesar nilai dasar porsi PPN yang dilepas, dan mengkredit piutang usaha `11200` sebesar
  nilai yang dipakai (untuk mata uang asing, pada kurs historis faktur). Bila faktur berada di cabang lain,
  jurnal memakai akun kliring antarcabang `1999-IBC` per cabang.
- **Pembalikan pemakaian** (tanggal hari ini): membalik jurnal pemakaian, memulihkan sisa tagihan
  faktur dan sisa uang muka.
- **Pembatalan** (tanggal hari ini): membalik jurnal konfirmasi uang muka.

### PPN

Nilai yang diisi di formulir adalah **nilai bersih sebelum PPN**; PPN tidak dihitung di browser.
Server mengambil aturan PPN keluaran yang aktif untuk grup pajak pada tanggal uang muka, menghitung
PPN, lalu menyimpan `tax_amount`, `total_amount`, dan `base_amount`. Aturan inklusif tetap dihitung
sebagai tambahan di atas nilai bersih. Untuk mata uang asing, nilai PPN dalam rupiah memakai kurs
pajak KMK bila tersedia. Saat uang muka dipakai, porsi PPN dilepas bersama porsi bersih dan tidak
boleh melebihi PPN faktur yang masih tersedia. Bila grup pajak tidak punya aturan PPN keluaran aktif
pada tanggal itu, simpan ditolak.

### Mata uang asing

Uang muka dalam mata uang asing bisa dipakai ke faktur dengan **mata uang yang sama** seperti uang muka
IDR (faktur IDR hanya menerima uang muka IDR). Liabilitas kontrak `21320` dan PPN uang muka tetap dilepas
pada kurs uang muka (pos nonmoneter, tidak direvaluasi), sedangkan piutang `11200` dikredit pada kurs
historis faktur. Selisih kursnya menyesuaikan akun pendapatan faktur (sesuai ISAK 122 / PSAK 221): mendebet
pendapatan bila nilai dasar piutang lebih besar, atau mengkredit pendapatan bila lebih kecil. Jurnal
pembalikan pemakaian membalik juga baris penyesuaian pendapatan tersebut.

### Pembatalan dan pembalikan pemakaian

- **Batalkan** membatalkan dokumen uang muka itu sendiri. Hanya bisa dilakukan pada status
  **Dikonfirmasi** yang belum pernah dipakai; alasan wajib diisi. Jurnal konfirmasi dibalik dan
  dokumen tetap tersimpan dengan status **Dibatalkan**.
- **Balik** (pembalikan pemakaian) membatalkan **satu pemakaian** ke faktur, bukan seluruh uang muka.
  Alasan wajib diisi; jurnal pemakaian dibalik, sisa tagihan faktur pulih, dan uang muka kembali
  berstatus **Dikonfirmasi** atau **Dipakai Sebagian**. Setiap pemakaian dibalik terpisah dari detail
  uang muka.

### Faktur pajak Coretax

Sistem **tidak membuat Faktur Pajak Coretax** untuk uang muka pelanggan. Uang muka hanya dicatat
sebagai dokumen dan jurnal akuntansi (termasuk PPN keluaran bila grup pajak dipilih); pembuatan
faktur pajak Coretax tetap mengikuti alur faktur pajak yang terpisah.

---

## 5. Laporan

### Laporan Umur Piutang

Menampilkan faktur yang belum lunas dikelompokkan berdasarkan umur:
- **Current** — belum jatuh tempo
- **1-30 hari** — terlambat 1-30 hari
- **31-60 hari** — terlambat 31-60 hari
- **61-90 hari** — terlambat 61-90 hari
- **>90 hari** — terlambat lebih dari 90 hari

Kolom **Uang Muka yang Dipakai** tersedia di menu Columns (disembunyikan secara bawaan bersama
kolom Nota Kredit) agar Grand Total − Diterima − Nota Kredit − Uang Muka yang Dipakai = Sisa Tagihan.

**Filter**: Pelanggan, Cabang, Status, Rentang Tanggal

### Laporan Piutang Belum Lunas

Daftar semua faktur yang belum lunas (status: Terkirim, Dibayar Sebagian, Jatuh Tempo), diurutkan berdasarkan jatuh tempo. Menampilkan `Days Overdue` untuk faktur yang melewati tanggal jatuh tempo.
Kolom **Uang Muka yang Dipakai** tersedia di menu Columns (disembunyikan secara bawaan bersama kolom Nota Kredit) dan ikut dijumlahkan pada baris total.

**Filter**: Pelanggan, Cabang, Rentang Jatuh Tempo

### Laporan Mutasi Pelanggan

Laporan transaksi per pelanggan dalam periode tertentu — menampilkan semua faktur dengan status pembayaran.
Kolom **Uang Muka yang Dipakai** tampil bersama kolom Nota Kredit dan Diterima sehingga rincian saldo berjalan dapat dicocokkan di layar.

**Filter**: Pelanggan (wajib), Rentang Tanggal

### Ekspor

Semua laporan bisa diekspor ke **Excel (.xlsx)** dengan klik tombol Ekspor.

---

## 6. Alur Kerja Lengkap

### Skenario: Penjualan dan Penerimaan Pembayaran

```
1. Buat Faktur Pelanggan (Draf)
2. Kirim Faktur ke pelanggan (status → Terkirim)
3. Pelanggan membayar sebagian
   → Buat Penerimaan Piutang + alokasi ke faktur
   → Faktur otomatis → Dibayar Sebagian
4. Pelanggan membayar sisa
   → Buat Penerimaan Piutang + alokasi sisa
   → Faktur otomatis → Dibayar
```

### Skenario: Retur Barang

```
1. Faktur sudah Terkirim, amount_due = Rp 10.000.000
2. Pelanggan retur barang senilai Rp 2.000.000
   → Buat Nota Kredit (alasan: Retur), grand_total = Rp 2.000.000
   → Konfirmasi nota kredit
   → Terapkan nota kredit ke faktur
   → amount_due faktur berkurang jadi Rp 8.000.000
3. Pelanggan bayar sisa Rp 8.000.000
   → Buat Penerimaan Piutang
   → Faktur → Dibayar
```

### Skenario: Penghapusan Piutang Tak Tertagih

```
1. Faktur jatuh tempo, pelanggan tidak bisa bayar
2. Buat Nota Kredit (alasan: Piutang Tak Tertagih), grand_total = sisa amount_due
3. Konfirmasi → Terapkan
4. Faktur → Dibayar (piutang dihapusbukukan)
```

---

## 7. Integrasi Pipeline

Faktur Pelanggan memiliki siklus pipeline:

- **Siklus Faktur Pelanggan**: 7 status, 10 transisi

Pipeline memungkinkan:
- Pelacakan riwayat transisi status
- Konfigurasi izin akses per transisi
- Konfirmasi dan komentar wajib untuk transisi sensitif (Batal)

---

## 8. Izin Akses

| Izin Akses | Akses |
|-----------|-------|
| `customer_invoice` | Lihat & daftar faktur pelanggan |
| `customer_invoice.create` | Membuat faktur baru |
| `customer_invoice.edit` | Mengubah faktur |
| `customer_invoice.delete` | Menghapus faktur |
| `ar_receipt` | Lihat & daftar penerimaan piutang |
| `ar_receipt.create` | Membuat penerimaan baru |
| `ar_receipt.edit` | Mengubah penerimaan |
| `ar_receipt.delete` | Menghapus penerimaan |
| `customer_down_payment` | Lihat & daftar uang muka pelanggan |
| `customer_down_payment.create` | Membuat uang muka pelanggan |
| `customer_down_payment.edit` | Mengubah, mengonfirmasi, memakai, membatalkan, dan membalik pemakaian uang muka |
| `customer_down_payment.delete` | Menghapus draf uang muka pelanggan |
| `credit_note` | Lihat & daftar nota kredit |
| `credit_note.create` | Membuat nota kredit baru |
| `credit_note.edit` | Mengubah nota kredit |
| `credit_note.delete` | Menghapus nota kredit |
| `ar_aging_report` | Akses Laporan Umur Piutang |
| `ar_outstanding_report` | Akses Laporan Piutang Belum Lunas |
| `customer_statement_report` | Akses Laporan Mutasi Pelanggan |

---

## 9. Tips & Praktik Terbaik

1. **Selalu kirim faktur** sebelum menerima pembayaran — hanya faktur terkirim yang bisa dialokasikan
2. **Gunakan Nota Kredit** untuk retur/koreksi — jangan ubah faktur yang sudah terkirim
3. **Cek Laporan Umur Piutang** secara berkala untuk menindaklanjuti pelanggan yang jatuh tempo
4. **Laporan Mutasi Pelanggan** berguna untuk rekonsiliasi dengan pelanggan
5. **Jangan hapus penerimaan** yang sudah dikonfirmasi — gunakan Batal untuk jejak audit
6. **Terapkan nota kredit segera** setelah dikonfirmasi — nota kredit yang belum diterapkan tidak mengurangi piutang
7. **Satu nota kredit per faktur** — jika perlu beberapa pengurangan, buat beberapa nota kredit

---

## FAQ & Tips

**Q:** Bagaimana cara mencatat penerimaan pembayaran dari pelanggan jika pelanggan membayar beberapa faktur sekaligus?

**J:** Buka menu **Penerimaan Piutang**, klik **Tambah**. Isi bagian utama: pilih Pelanggan, Cabang, Tahun Fiskal, Tanggal Penerimaan, Metode Pembayaran, Akun Bank, dan Jumlah Total sesuai jumlah yang diterima. Kemudian klik **Tambah Alokasi** untuk setiap faktur yang dilunasi. Pilih Faktur Pelanggan yang sesuai, masukkan Nominal Alokasi (tidak boleh melebihi sisa amount_due faktur tersebut), dan klik Simpan. Ulangi untuk setiap faktur yang termasuk dalam pembayaran tersebut. Pastikan total seluruh alokasi tidak melebihi Jumlah Total di bagian utama. Setelah semua alokasi ditambahkan, klik Simpan pada formulir utama. Sistem otomatis membuat nomor penerimaan (format RCV-YYYY-XXXXXX) dan memperbarui status faktur terkait.

Bila pelanggan membayar **sebelum** faktur terbit (uang muka), jangan catat sebagai Penerimaan Piutang. Buka menu **Uang Muka Pelanggan** → klik **Tambah** (lihat bagian Uang Muka Pelanggan).

**Q:** Apa perbedaan status Penerimaan "Draf", "Dikonfirmasi", dan "Dibatalkan"? Kapan masing-masing digunakan?

**J:** Status **Draf** adalah status awal saat penerimaan baru dibuat dan belum diposting ke jurnal. Penerimaan masih bisa diubah atau dihapus. Status **Dikonfirmasi** berarti penerimaan sudah diposting — jurnal sudah tercatat, alokasi ke faktur sudah diterapkan, dan amount_received di faktur sudah bertambah. Penerimaan berstatus Dikonfirmasi tidak bisa diubah, hanya bisa dibatalkan. Status **Dibatalkan** berarti penerimaan dibatalkan sebelum diposting (dari status Draf). Saat dibatalkan, alokasi dikembalikan dan faktur kembali ke status sebelumnya. Gunakan Draf untuk simulasi atau pengecekan ulang, Konfirmasi saat pembayaran sudah diterima dan siap dicatat secara akuntansi, dan Batalkan jika ada kesalahan input sebelum posting.

**Q:** Bagaimana cara mencari penerimaan tertentu dengan cepat?

**J:** Gunakan fitur pencarian di halaman Penerimaan Piutang. Anda bisa mencari berdasarkan:
- **Nomor Penerimaan** (mis. RCV-2026-000042) — ketik di kolom pencarian
- **Nama Pelanggan** — ketik nama pelanggan
- **Referensi** — nomor referensi transfer atau dokumen eksternal

Selain pencarian teks, gunakan filter untuk mempersempit hasil:
- Filter **Status** untuk melihat penerimaan Draf, Dikonfirmasi, atau Dibatalkan
- Filter **Pelanggan** untuk melihat semua penerimaan dari pelanggan tertentu
- Filter **Cabang** untuk penerimaan per cabang
- Filter **Tanggal Penerimaan** untuk rentang tanggal tertentu

Filter dan pencarian bisa dikombinasikan — misalnya mencari semua penerimaan Dikonfirmasi untuk Pelanggan "PT Maju Jaya" di bulan Juni 2026.

**Q:** Apa hubungan antara Penerimaan Piutang dengan Faktur Pelanggan? Bagaimana jika faktur sudah lunas?

**J:** Penerimaan Piutang adalah dokumen penerimaan pembayaran yang mengalokasikan dana ke satu atau beberapa Faktur Pelanggan. Setiap alokasi di penerimaan mengurangi amount_due pada faktur terkait. Sistem otomatis memperbarui status faktur:
- Saat penerimaan dikonfirmasi, amount_received faktur bertambah, amount_due berkurang
- Jika amount_due menjadi 0, status faktur otomatis berubah menjadi **Dibayar**
- Jika amount_due berkurang tapi belum 0, status faktur menjadi **Dibayar Sebagian**

Faktur yang sudah **Dibayar** atau **Dibatalkan** atau **Batal** tidak akan muncul lagi di daftar faktur yang bisa dialokasikan saat membuat penerimaan baru. Hanya faktur dengan status **Terkirim**, **Dibayar Sebagian**, atau **Jatuh Tempo** yang tersedia untuk alokasi.

**Q:** Bagaimana cara mengekspor data Penerimaan Piutang ke Excel?

**J:** Buka halaman **Penerimaan Piutang**. Terapkan filter sesuai kebutuhan (Status, Pelanggan, Cabang, atau Tanggal Penerimaan) untuk menentukan data yang akan diekspor. Klik tombol **Ekspor** di bilah alat bagian atas. Sistem akan mengunduh file Excel (.xlsx) yang berisi semua penerimaan sesuai filter aktif. Kolom yang diekspor mencakup: Receipt Number, Customer, Branch, Receipt Date, Payment Method, Status, dan Total Amount. Jika tidak ada filter aktif, seluruh data penerimaan akan diekspor. Proses ekspor otomatis menerapkan batas dan pengurutan yang sama dengan tampilan DataTable.

**Q:** Metode pembayaran apa saja yang didukung? Apakah ada pengaruhnya terhadap akun yang digunakan?

**J:** Sistem mendukung enam metode pembayaran:
- **Transfer Bank** — transfer antar bank, gunakan akun bank yang sesuai
- **Tunai** — pembayaran tunai, gunakan akun kas
- **Cek** — cek dari pelanggan
- **Giro** — bilyet giro
- **Kartu Kredit** — pembayaran kartu kredit
- **Lainnya** — metode lain (mis. gerbang pembayaran, dompet digital)

Metode pembayaran menentukan akun kas/bank yang akan didebit di jurnal penerimaan. Pastikan memilih **Akun Bank** yang sesuai dengan metode pembayaran. Misalnya, untuk Transfer Bank pilih akun bank penerima, untuk Tunai pilih akun kas kecil/kas besar. Akun yang tersedia di daftar pilihan adalah akun COA dengan tipe aset lancar (kas dan setara kas).

**Q:** Apa yang terjadi jika penerimaan yang sudah dikonfirmasi dihapus? Apakah faktur kembali ke status sebelumnya?

**J:** Penerimaan yang sudah berstatus **Dikonfirmasi** tidak bisa dihapus langsung — harus melalui proses **Batal**. Saat penerimaan dibatalkan:
- Jurnal penerimaan yang sudah tercatat akan dibalik (jurnal pembalik)
- Semua alokasi ke faktur dikembalikan — amount_received di setiap faktur dikurangi
- amount_due di faktur bertambah kembali sesuai jumlah yang sebelumnya dialokasikan
- Status faktur otomatis disesuaikan: jika sebelumnya Dibayar bisa kembali ke Terkirim atau Dibayar Sebagian, jika sebelumnya Dibayar Sebagian bisa kembali ke Terkirim

Proses Batal memastikan jejak audit tetap tercatat — penerimaan yang dibatalkan tetap ada di sistem dengan status Dibatalkan/Batal, bukan hilang. Ini penting untuk kepatuhan audit dan rekonsiliasi.

**Q:** Apa tips terbaik untuk mengelola piutang pelanggan secara efektif menggunakan modul ini?

**J:** Beberapa tips praktis:
1. **Pantau Laporan Umur Piutang setiap minggu** — identifikasi pelanggan yang jatuh tempo lebih dari 30 hari dan lakukan tindak lanjut segera. Semakin lama piutang menunggak, semakin sulit ditagih.
2. **Gunakan kolom Referensi** — selalu isi nomor referensi transfer atau bukti pembayaran eksternal untuk memudahkan rekonsiliasi bank.
3. **Jangan tunda posting penerimaan** — penerimaan yang masih Draf tidak tercatat di jurnal dan tidak mengurangi piutang. Konfirmasi segera setelah pembayaran diterima.
4. **Manfaatkan Laporan Mutasi Pelanggan** — kirimkan laporan transaksi ke pelanggan secara berkala (bulanan) untuk konfirmasi saldo. Ini mencegah sengketa di kemudian hari.
5. **Gunakan Nota Kredit untuk koreksi, bukan menghapus penerimaan** — jika ada kesalahan nominal pembayaran, jangan batalkan penerimaan lalu buat baru. Gunakan Nota Kredit untuk mencatat selisih. Ini menjaga jejak audit tetap bersih.
6. **Periksa Jatuh Tempo saat membuat faktur** — pastikan tanggal jatuh tempo realistis. Faktur yang jatuh tempo menumpuk akan menyulitkan manajemen kas.
7. **Alokasikan penerimaan tepat ke faktur yang benar** — jangan mengalokasikan pembayaran ke faktur yang salah. Jika terjadi kesalahan, batalkan penerimaan dan buat baru dengan alokasi yang benar.
8. **Batasi akses Batal dan Hapus** — pastikan hanya pengguna dengan izin akses `ar_receipt.delete` yang bisa menghapus/membatalkan penerimaan untuk mencegah penyalahgunaan.

**Q:** Bagaimana jika pelanggan memberikan diskon atau potongan saat membayar? Apakah bisa dicatat di Penerimaan Piutang?

**J:** Ya, sistem mendukung pencatatan diskon pembayaran melalui kolom **Diskon Diberikan** di setiap alokasi. Saat menambahkan alokasi ke faktur, isi kolom Diskon Diberikan dengan nominal diskon yang diberikan. Sistem akan menghitung: allocated_amount + discount_given tidak boleh melebihi amount_due faktur. Diskon ini dicatat terpisah dari nilai pembayaran dan akan mempengaruhi jurnal (biasanya ke akun Diskon Penjualan). Alternatifnya, jika diskon berupa pengurangan harga setelah faktur terbit, gunakan **Nota Kredit** dengan alasan "Diskon" lalu terapkan ke faktur terkait.

**Q:** Apa yang harus dilakukan jika terjadi selisih pembayaran — misalnya pelanggan membayar lebih atau kurang dari jumlah faktur?

**J:** **Jika pelanggan membayar lebih** (kelebihan pembayaran): Catat penerimaan sebesar jumlah yang diterima. Alokasikan ke faktur sebesar amount_due faktur (sehingga faktur menjadi Dibayar). Sisa kelebihan akan muncul sebagai nominal belum dialokasikan. Hubungi keuangan/admin untuk menentukan apakah kelebihan akan dikembalikan (pengembalian dana) atau dicatat sebagai deposit/prabayar untuk faktur berikutnya.

**Jika pelanggan membayar kurang** (kekurangan pembayaran): Catat penerimaan sebesar jumlah yang diterima. Alokasikan ke faktur sebesar jumlah yang diterima. Faktur akan berubah menjadi Dibayar Sebagian. Sisa amount_due tetap tercatat di faktur dan bisa ditagih kemudian. Jika kekurangan pembayaran disebabkan oleh potongan/diskon yang disepakati, gunakan Nota Kredit untuk menutup selisihnya.

**Q:** Bisakah satu penerimaan digunakan untuk membayar faktur dari beberapa pelanggan berbeda?

**J:** Tidak. Satu Penerimaan Piutang hanya bisa dialokasikan ke faktur dari **satu pelanggan** yang sama — pelanggan dipilih di bagian utama penerimaan. Jika Anda menerima pembayaran dari beberapa pelanggan sekaligus (misalnya via transfer batch), Anda harus membuat penerimaan terpisah untuk masing-masing pelanggan. Ini memastikan setiap pelanggan memiliki catatan penerimaan yang jelas dan memudahkan rekonsiliasi piutang per pelanggan.
