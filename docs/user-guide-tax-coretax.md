# Panduan: Pajak & Coretax

## Gambaran Umum

Modul **Pajak & Coretax** mengelola kewajiban pajak perusahaan secara terstruktur, mulai dari
aturan tarif, identitas pajak pihak terkait, pembuatan Faktur Pajak, Bukti Potong PPh, ekspor
berkas Coretax, hingga laporan rekonsiliasi SPT Masa.

Alur kerja umumnya:

1. Siapkan **Master Pajak** (grup dan aturan tarif) dan minta persetujuan **U6**.
2. Lengkapi **Identitas Pajak** pada Customer, Supplier, dan Cabang.
3. Buat **Faktur Pajak** dari transaksi penjualan atau pembelian, lalu terbitkan.
4. Buat **Bukti Potong PPh** untuk pemotongan atas pembayaran jasa atau penghasilan lain.
5. Buat **Ekspor Coretax** dari dokumen yang sudah siap, lalu minta persetujuan **U6** bila diwajibkan.
6. Pantau **Laporan Rekonsiliasi SPT** setiap masa pajak.

Panduan ini memakai data **PT Nusantara Sejahtera** dan domain **perusahaan.id** sebagai
ilustrasi. Sesuaikan dengan data perusahaan Anda.

## Akses & Izin

| Permission | Kegunaan |
|---|---|
| `tax_master` | Melihat dan mengelola Master Pajak (TaxGroup dan TaxRule) |
| `tax_master.approve_u6` | Menyetujui U6 untuk aturan pajak dan template ekspor Coretax (eksklusif) |
| `tax_report` | Melihat Faktur Pajak, Bukti Potong PPh, dan Laporan Rekonsiliasi SPT |
| `tax_report.create` | Membuat Faktur Pajak dan Bukti Potong PPh, serta membuat Faktur Pengganti dan Nota Retur |
| `tax_report.edit` | Mengubah, menyiapkan (ready), membatalkan, menerbitkan, dan membatalkan (void) dokumen |
| `tax_report.delete` | Menghapus dokumen berstatus draft |
| `coretax_export` | Melihat Ekspor Coretax dan mengunduh berkas |
| `coretax_export.create` | Membuat batch Ekspor Coretax |

Menu berada di grup **Tax & Coretax** pada sidebar.

## Menu & Navigasi

| Menu | URL | Keterangan |
|---|---|---|
| Tax Rules | `/tax-rules` | Master Pajak: grup pajak dan aturan tarif |
| Tax Invoices | `/tax-invoices` | Faktur Pajak, Faktur Pengganti, dan Nota Retur |
| Withholding Tax Slips | `/withholding-tax-slips` | Bukti Potong PPh |
| Coretax Exports | `/coretax-exports` | Ekspor berkas Coretax dan templatenya |
| Tax Reconciliation | `/reports/tax-reconciliation` | Laporan Rekonsiliasi SPT Masa |

## 1. Master Pajak (TaxGroup dan TaxRule)

Master Pajak terdiri dari dua lapis:

- **Grup Pajak (TaxGroup)**: kelompok pajak, misalnya PPN, PPh 21, PPh 23, atau PPh 4(2).
  Setiap grup memiliki kategori pajak.
- **Aturan Pajak (TaxRule)**: tarif yang berlaku untuk satu grup dalam rentang tanggal tertentu.
  Aturan memiliki tanggal berlaku mulai dan berakhir.

Aturan:

- Dua aturan aktif untuk grup dan jenis pajak yang sama **tidak boleh** tumpang tindih periodenya.
  Sistem menolak penyimpanan bila ada tumpang tindih.
- Tanggal berakhir tidak boleh lebih awal dari tanggal mulai.
- Perubahan tarif dilakukan dengan menambah aturan baru untuk periode berikutnya, bukan dengan
  mengubah tarif periode yang sudah berjalan.

### Pajak per perusahaan

Setiap perusahaan memakai grup dan aturan pajaknya sendiri. Perubahan tarif di satu perusahaan tidak
memengaruhi perusahaan lain.

- Perusahaan baru langsung mendapat grup **PPN Standar** (11%) serta **Jasa Dipotong PPh 23** untuk utang
  dan kredit pajak (2%), selama akun pajaknya sudah ada di COA aktif. Periksa tarifnya dan minta persetujuan
  **U6** sebelum dipakai untuk pelaporan.
- Penawaran, pesanan, paket langganan, dan bukti potong hanya bisa memilih pajak milik perusahaan aktif.
- Dokumen lama yang masih memakai pajak perusahaan lain tetap bisa disimpan ulang selama pajaknya tidak
  diganti ke pajak perusahaan lain yang berbeda.
- Setelah upgrade, perusahaan yang sudah punya terminal kasir mendapat grup PPN Standar dalam keadaan
  **nonaktif** supaya harga di kasir tidak berubah. Aktifkan grupnya bila kasir harus memungut PPN.

### Persetujuan U6

Aturan pajak yang memengaruhi kewajiban pelaporan wajib disetujui melalui **U6**.

- Status **Pending U6 Approval** berarti aturan belum disetujui.
- Status **U6 Approved** berarti aturan sudah disetujui dan dapat dipakai pada dokumen.
- Tombol **Approve U6** hanya tersedia bagi pengguna dengan izin `tax_master.approve_u6`.
  Persetujuan ini sengaja dipisah dari izin ubah master agar penyetuju tidak sekaligus
  mengubah tarif.

Misalnya, aturan PPN 11% untuk grup PPN berlaku mulai 1 April 2026 dan tidak boleh tumpang tindih
dengan aturan PPN lama yang masih aktif.

## 2. Identitas Pajak

Identitas pajak dipakai pada Faktur Pajak dan Bukti Potong. Tiga format yang digunakan:

| Identitas | Panjang | Dipakai untuk |
|---|---|---|
| **NPWP-16** | tepat 16 digit | NPWP pihak yang memiliki NPWP 16 digit |
| **NIK** | tepat 16 digit | Pihak orang pribadi tanpa NPWP |
| **NITKU-22** | tepat 22 digit | Nomor Identitas Tempat Kegiatan Usaha (cabang) |

Isi tanpa tanda baca. Sistem menolak nilai yang panjangnya tidak tepat.

Lokasi pengisian:

- **Customer** dan **Supplier**: NPWP-16 atau NIK.
- **Cabang (Branch)**: NITKU-22 untuk setiap tempat kegiatan usaha.

Misalnya, PT Nusantara Sejahtera cabang Jakarta Pusat memakai NITKU-22 cabangnya, sedangkan
pelanggan orang pribadi diisi NIK 16 digit.

## 3. Faktur Pajak

Faktur Pajak dibuat dari dokumen sumber (Customer Invoice untuk penjualan, Supplier Bill untuk
pembelian). Setiap faktur memiliki arah **Output** (keluaran, penjualan) atau **Input**
(masukan, pembelian).

### Jenis dokumen

| Jenis | Kapan dipakai |
|---|---|
| **Faktur Pajak** | Faktur awal atas penyerahan barang atau jasa |
| **Faktur Pengganti** | Mengganti faktur yang sudah terbit karena kesalahan data |
| **Nota Retur** | Mengurangi DPP dan PPN atas retur atau potongan harga |

Nota Retur hanya dapat dibuat dari Faktur Pajak yang berstatus `ready_to_export`, `exported`, atau
`reported`. Faktur berstatus draft, diganti, atau dibatalkan tidak dapat dipakai. Jumlah retur
kumulatif tidak boleh melebihi nilai faktur asal.

- **Retur penjualan**: buat dari rincian Faktur Pajak keluaran di halaman ini.
- **Retur pembelian**: buat dari rincian Retur Pemasok. Lihat bagian Nota Retur Pembelian di
  [Retur Pemasok](user-guide-supplier-returns.md). Tanggal dan nilainya tidak bisa diubah di halaman
  ini. Bila salah, batalkan atau hapus notanya, lalu buat lagi. Jurnalnya ikut dibalik.

### Status

| Status | Arti |
|---|---|
| `draft` | Masih dapat diubah dan dihapus |
| `ready_to_export` | Siap dimasukkan ke ekspor Coretax |
| `exported` | Sudah diekspor |
| `reported` | Sudah masuk laporan SPT |
| `replaced` | Sudah diganti oleh Faktur Pengganti |
| `cancelled` | Dibatalkan |

Hanya faktur berstatus **draft** yang dapat diubah atau dihapus. Faktur yang sudah memiliki
pengganti atau nota retur tidak dapat dihapus.

### Kurs KMK

Faktur dalam mata uang asing memakai **Kurs Pajak KMK** (kolom `tax_exchange_rate`), bukan kurs
komersial. Kurs pajak ditetapkan oleh Keputusan Menteri Keuangan untuk periode tersebut dan
dicatat terpisah dari kurs transaksi. Pastikan kurs KMK sudah benar sebelum menerbitkan faktur.

Misalnya, faktur ekspor USD 1.000 pada periode yang kurs KMK-nya Rp16.200 dihitung sebagai
Rp16.200.000 untuk DPP pajak, meskipun kurs transaksi pada hari yang sama berbeda.

## 4. Bukti Potong PPh

Bukti Potong dibuat saat perusahaan memotong PPh atas pembayaran, misalnya jasa konsultan.

Langkah:

1. Buka **Withholding Tax Slips** lalu pilih **Tambah**.
2. Pilih arah dan jenis pajak dari Master Pajak. Arahnya:
   - **Receivable credit** (`receivable_credit`): PPh yang dipotong pihak lain dari penghasilan
     perusahaan. Perusahaan adalah penerima penghasilan.
   - **Payable withheld** (`payable_withheld`): PPh yang dipotong perusahaan dari pembayaran
     kepada pihak lain, misalnya jasa konsultan.
3. Isi DPP dan nilai PPh yang dipotong. Nilai PPh dihitung dari tarif aturan yang berlaku.
4. Simpan, lalu pilih **Issue** untuk menerbitkan.

Bukti yang sudah diterbitkan tidak dapat diubah. Gunakan **Batalkan** untuk membatalkan bukti
tersebut. Aksi ini tidak meminta alasan tertulis di layar; catat alasan pembatalan di dokumen
pendukung internal perusahaan.

## 5. Ekspor Coretax dan Gerbang U6

Ekspor Coretax menghasilkan berkas XML atau CSV sesuai format Coretax dari dokumen yang sudah
berstatus **ready_to_export**.

Langkah:

1. Buka **Coretax Exports** lalu pilih **Tambah**.
2. Pilih periode dan cabang. Sistem hanya mengambil dokumen yang sudah siap.
3. Periksa daftar dokumen dan jumlah yang akan diekspor.
4. Unduh berkas setelah ekspor selesai.

### Faktur Keluaran: format resmi DJP

Berkas Faktur Keluaran mengikuti susunan templat resmi DJP **Faktur PK v1.4** untuk menu impor
e-Faktur di Coretax. Uji impor satu berkas kecil bersama konsultan pajak sebelum dipakai rutin,
lalu periksa setiap faktur di Coretax sebelum diunggah dan ditandatangani.

Data yang dipakai:

| Data | Tempat mengisi | Bila kosong |
|---|---|---|
| NPWP-16 cabang | Cabang | Ekspor gagal |
| NITKU-22 cabang | Cabang | Memakai NPWP cabang + `000000` (kantor pusat) |
| NPWP-16 atau NIK pembeli | Faktur Pajak, disalin dari Customer | Ekspor gagal dan nomor fakturnya disebutkan |
| NITKU-22 pembeli | Faktur Pajak, disalin dari Customer | Memakai NPWP pembeli + `000000` |
| Kode transaksi | Faktur Pajak | `04` bila memakai DPP nilai lain, selain itu `01` |
| Satuan barang | Produk | Satuan yang tidak ada di daftar DJP ditulis Lainnya (`UM.0033`) |

Hal yang perlu diperhatikan:

- PPN 11% ditulis sebagai tarif **12%** atas **DPP nilai lain 11/12**. Jumlah PPN tidak berubah.
  Isi kode transaksi `04` untuk penyerahan ini.
- Isi sendiri kode transaksi untuk pemungut PPN (`02`, `03`) dan fasilitas (`07`, `08`).
  DJP mewajibkan keterangan tambahan dan cap fasilitas untuk `07` dan `08`, tetapi ERP belum
  menyimpannya. Isi elemen `AddInfo` dan `FacilityStamp` di berkas XML sebelum diimpor.
- **Faktur Pengganti tidak masuk berkas ini**, karena impor DJP hanya menerima faktur normal.
  Ganti faktur langsung di Coretax dari faktur asalnya.
- Bila DPP atau PPN faktur diubah manual sehingga berbeda dari rincian dokumen sumber, faktur
  ditulis dalam satu baris senilai faktur.
- Setelah pembaruan ke format resmi ini, persetujuan U6 template Faktur Keluaran harus diberikan ulang.

### Retur Faktur Pajak Masukan: format resmi DJP (Retur PM)

Berkas **Retur faktur pajak masukan (XML)** mengikuti susunan templat resmi DJP **Retur Faktur PM v1.1**
untuk menu **e-Faktur > Retur Pajak Masukan > Impor Data** di Coretax. Berkas ini **belum pernah diuji
impor ke Coretax**.

**Retur ini dibuat oleh pembeli.** Karena itu berkasnya hanya memuat retur perusahaan ke pemasok:

| Retur | Siapa yang membuat di Coretax | Yang Anda lakukan |
|---|---|---|
| Ke pemasok (pembelian) | Perusahaan Anda | Buat Retur Pajak Masukan |
| Dari pelanggan (penjualan) | Pelanggan | Setujui atau tolak di **e-Faktur > Retur Pajak Keluaran** |

Nota Retur atas Faktur Pajak keluaran tetap dihitung di Laporan Rekonsiliasi SPT, tetapi tidak pernah
masuk berkas ini.

Nota retur pembelian dibuat dari rincian Retur Pemasok, lalu ditandai siap di halaman Faktur Pajak. Nilainya
dihitung dengan aturan yang sama dengan berkas ini.

> **Ekspor produksi masih tertahan untuk tagihan biasa.** Gerbang U6 memeriksa aturan pajak di tagihan
> pemasok, sedangkan tagihan yang dibuat di ERP belum menyimpannya. Untuk tagihan seperti itu, ekspor berhenti
> dengan pesan aturan pajak belum disetujui. Mode simulasi tetap bisa dipakai untuk memeriksa isi berkas.
> Sementara itu, buat returnya langsung di Coretax: buka **e-Faktur > Pajak Masukan**, lalu pilih retur pada
> faktur pemasoknya.

Isi berkas:

| Elemen DJP | Diambil dari | Bila kosong atau tidak cocok |
|---|---|---|
| `TIN` | NPWP-16 Cabang | Ekspor gagal dan nama cabangnya disebutkan |
| `InvoiceNumber` | Nomor Faktur Pajak masukan asal, tanpa titik dan strip | Ekspor gagal bila bukan 17 digit |
| `SellerTIN` | NPWP-16 pemasok, atau NIK | Ekspor gagal dan nomor nota returnya disebutkan |
| `ReturnDate` | Tanggal nota retur (`DD-MM-YYYY`) | Ekspor gagal bila di luar masa pajaknya atau lebih awal dari faktur asal |
| `Type` | `A` barang, `B` jasa, dari jenis produk | `B` untuk baris tanpa produk |
| `Name` | Uraian baris Supplier Bill | Nama produk |
| `Code` | Nilai tetap `000000` | Tidak berlaku |
| `Quantity`, `UnitPrice` | Jumlah dan harga satuan di Supplier Bill, dalam rupiah | Selalu terisi |
| `Unit` | Satuan di Penerimaan Barang | Lainnya (`UM.0033`) |
| `ReturnQuantity` | Jumlah di Retur Pemasok | `0` untuk barang yang tidak diretur |
| `ReturnDiscount` | Persentase diskon Supplier Bill atas barang yang diretur | `0` |
| `ReturnTaxBase` | Jumlah retur x harga satuan, dikurangi diskon | Selalu terisi |
| `ReturnOtherTaxBase` | 11/12 dari `ReturnTaxBase` untuk PPN 11%, selain itu sama | Selalu terisi |
| `ReturnOtherTaxBaseCheck` | `true` untuk PPN 11%, selain itu `false` | Selalu terisi |
| `ReturnVAT` | `ReturnTaxBase` x persentase PPN Supplier Bill | Ekspor gagal bila berbeda dari nota retur |
| `STLGRate`, `ReturnSTLG` | Nilai tetap `0` | Ekspor gagal bila faktur asal atau nota retur memuat PPnBM |
| Total dokumen dan `FooterRow` | Jumlah semua barang, dibulatkan ke rupiah utuh | Selalu terisi |

Semua barang ber-PPN di faktur asal ikut ditulis, termasuk yang tidak diretur.

Setelah pembaruan ke format resmi ini, persetujuan U6 template Nota Retur (XML) harus diberikan ulang.
Data persetujuan lama tersimpan di catatan U6 template dan tertimpa saat persetujuan baru diberikan.
Salin dulu bila diperlukan untuk audit.

Yang perlu diperiksa konsultan sebelum menyetujui U6:

- [ ] Satu berkas percobaan berhasil diimpor ke Coretax tanpa galat.
- [ ] Nama barang, kode `000000`, dan satuan diterima walau berbeda dari yang ditulis pemasok di fakturnya.
- [ ] Barang yang tidak diretur memang ditulis dengan jumlah retur `0`.
- [ ] `ReturnOtherTaxBaseCheck` `true` benar untuk faktur berkode `04`. Contoh DJP hanya memuat `false`.
- [ ] Total dokumen dalam rupiah utuh diterima walau nilai per barang memiliki dua desimal.
- [ ] Barang yang diganti pemasok dengan barang sejenis tidak dibuatkan nota retur.
- [ ] Faktur 16 digit dari e-Faktur Desktop memang harus diretur langsung di Coretax.

### PPN Digunggung ritel POS: format resmi DJP

Berkas **Faktur Pajak Digunggung Ritel (XML)** mengikuti susunan berkas contoh resmi DJP `RetailInvoiceBulk`
untuk bagian **I.A.5** (penyerahan digunggung) di SPT Masa PPN Coretax. Berkas ini **belum pernah diuji impor
ke Coretax**. Uji impor satu berkas kecil bersama konsultan pajak sebelum dipakai rutin.

> Ekspor ini tersedia di layar **Coretax Exports** (`/coretax-exports`) melalui pilihan
> **PPN digunggung ritel (XML)** (`vat_digunggung_xml`) dan **PPN digunggung ritel (CSV)**
> (`vat_digunggung_csv`). Gerbang U6, pembuatan batch simulasi atau produksi, validasi skema XML
> (`digunggung.xml`), serta pengunduhan berkas bekerja sama seperti jenis ekspor Coretax lainnya.

Isinya penjualan kasir (POS) kepada konsumen akhir. Pesanan yang sudah dibuatkan Faktur Pajak B2B tidak ikut,
begitu juga faktur penjualan di luar POS.

**Satu baris adalah total sebulan** untuk satu aturan pajak, dipisah antara barang dan jasa, setelah dikurangi
retur. Rincian per struk tetap tersimpan di pesanan POS.

| Elemen DJP | Diambil dari | Bila kosong atau tidak cocok |
|---|---|---|
| `TIN` | NPWP-16 Cabang | Ekspor gagal dan nama cabangnya disebutkan |
| `TaxPeriodMonth`, `TaxPeriodYear` | Masa pajak ekspor | Selalu terisi |
| `TrxCode` | Nilai tetap `Normal` (I.A.5) | Ekspor gagal bila ada aturan pajak bertarif 0% atau bukan PPN keluaran |
| `BuyerName` | Nilai tetap `-` | Tidak berlaku |
| `BuyerIdOpt`, `BuyerIdNumber` | Nilai tetap `NIK` dan `0000000000000000` (pembeli tidak dikenal) | Tidak berlaku |
| `GoodServiceOpt` | `A` barang, `B` jasa, dari jenis produk | Selalu terisi |
| `SerialNo` | Nomor pesanan POS pertama dan terakhir di baris itu | Selalu terisi |
| `TransactionDate` | Tanggal penjualan terakhir di baris itu | Selalu terisi |
| `TaxBaseSellingPrice` | Harga jual setelah diskon, sebelum PPN, dikurangi retur | Selalu terisi |
| `OtherTaxBaseSellingPrice` | 11/12 harga jual untuk PPN 11% dan aturan berpengali 11/12, selain itu harga jual x pengali aturan | Sama dengan harga jual bila tanpa DPP nilai lain |
| `VAT` | PPN yang dipungut kasir, dikurangi retur | Selalu terisi |
| `STLG` | Nilai tetap `0`. Kasir tidak memungut PPnBM | Tidak berlaku |
| `Info` | Kosong | Tidak berlaku |

Nominal ditulis dalam rupiah utuh, seperti templat Excel DJP v1.2.

Hal yang perlu diperhatikan:

- **Retur mengurangi masa pajak saat retur terjadi**, termasuk retur atas penjualan bulan sebelumnya. Retur yang
  melebihi penjualan masa itu tidak ditulis. Nilainya muncul di Laporan Rekonsiliasi SPT untuk pembetulan masa
  asal. Bila semua penjualan habis dikurangi retur, ekspor gagal karena tidak ada yang dilaporkan.
- **Fasilitas PPN dan penjualan tanpa PPN belum didukung.** Kode `07`, `08` (I.A.9), dan `NoVAT` (I.B) tidak
  disimpan di ERP, dan DJP memintanya di berkas terpisah. Laporkan langsung di Coretax.
- **Beberapa berkas untuk masa yang sama** terjadi bila beberapa cabang memakai NPWP yang sama, atau bila ada
  transaksi kasir yang terlambat masuk setelah ekspor pertama. Setiap berkas hanya memuat penjualan yang belum
  pernah diekspor. Saat mengunggah, tambahkan ke data yang sudah ada, jangan menggantinya.
- Setelah pembaruan ke format resmi ini, persetujuan U6 template Faktur Pajak Digunggung Ritel (XML) harus
  diberikan ulang. Data persetujuan lama tersimpan di catatan U6 template dan tertimpa saat persetujuan baru
  diberikan. Salin dulu bila diperlukan untuk audit.

Yang perlu diperiksa konsultan sebelum menyetujui U6:

- [ ] Satu berkas percobaan berhasil diimpor ke Coretax tanpa galat.
- [ ] Total sebulan dalam satu baris diterima. Contoh data di templat Excel DJP memakai total **harian**.
- [ ] `-` sebagai `BuyerName` diterima. Contoh Excel DJP memakai keterangan seperti "PENJUALAN HARI PERTAMA".
- [ ] `SerialNo` berisi rentang nomor pesanan diterima, termasuk panjangnya. Di antara dua nomor itu bisa ada
      pesanan yang tidak ikut dihitung, misalnya pesanan B2B atau yang dibatalkan.
- [ ] `TransactionDate` boleh memakai tanggal penjualan terakhir, bukan hari terakhir masa pajak.
- [ ] Penjualan yang ditulis sudah bersih dari retur, bukan bruto.
- [ ] `VAT` boleh berbeda beberapa rupiah dari 12% x `OtherTaxBaseSellingPrice`, karena PPN dihitung per barang
      di kasir lalu dijumlahkan.
- [ ] `TIN` memakai NPWP yang melapor SPT Masa PPN, terutama bila PPN dipusatkan.

### Bukti Potong PPh: format resmi DJP (BPPU)

Berkas **Bukti Potong PPh (XML)** mengikuti susunan berkas contoh resmi DJP **BPPU** untuk impor
bukti potong unifikasi di Coretax. Berkas ini **belum pernah diuji impor ke Coretax**. Uji impor satu
berkas kecil bersama konsultan pajak sebelum dipakai rutin.

Hanya bukti potong berarah **Payable withheld** yang ditulis. Bukti potong **Receivable credit**
diterbitkan dan dilaporkan oleh pelanggan, jadi hanya muncul di rekap CSV.

| Elemen DJP | Diambil dari | Bila kosong |
|---|---|---|
| `TIN` | NPWP-16 Cabang | Ekspor gagal dan nama cabangnya disebutkan |
| `TaxPeriodMonth`, `TaxPeriodYear` | Masa pajak bukti potong | Selalu terisi |
| `CounterpartTin` | NPWP-16 bukti potong, atau NIK | Ekspor gagal dan nomor bukti potongnya disebutkan |
| `IDPlaceOfBusinessActivityOfIncomeRecipient` | NITKU-22 bukti potong | NPWP/NIK penerima + `000000` |
| `TaxCertificate` | Nilai tetap `N/A` (tanpa fasilitas) | Tidak berlaku |
| `TaxObjectCode` | **Kode objek pajak** di Master Pajak | Ekspor gagal dan nomor bukti potongnya disebutkan |
| `TaxBase` | DPP x Kurs Pajak KMK, dalam rupiah | Selalu terisi |
| `Rate` | Tarif bukti potong | Selalu terisi |
| `Document` | Nilai tetap `CommercialInvoice` (surat tagihan) | Tidak berlaku |
| `DocumentNumber`, `DocumentDate` | Nomor dan tanggal faktur pemasok di Supplier Bill | Nomor dan tanggal Supplier Bill. Tanpa tagihan bernomor, ekspor gagal |
| `IDPlaceOfBusinessActivity` | NITKU-22 Cabang | NPWP cabang + `000000` (kantor pusat) |
| `GovTreasurerOpt`, `SP2DNumber` | Nilai tetap `N/A` dan kosong (khusus instansi pemerintah) | Tidak berlaku |
| `WithholdingDate` | Tanggal bukti potong | Selalu terisi. Ekspor gagal bila lebih awal dari masa pajaknya |

Hal yang perlu diperhatikan:

- Isi **Kode objek pajak** pada setiap aturan pemotongan, misalnya `24-104-03` untuk jasa konsultan.
  Mengubah kode ini mereset persetujuan U6 aturan tersebut.
- Bila penerima memakai fasilitas (SKB, DTP, atau surat keterangan PP 23/55), ganti `TaxCertificate`
  di berkas XML sebelum diimpor. ERP belum menyimpan data fasilitas.
- **Penerima luar negeri (BPNR) belum didukung.** DJP memakai berkas lain (`BPNRBulk`) yang meminta
  negara, alamat, TIN asing, dan norma penghasilan, sedangkan ERP belum menyimpan negara dan TIN asing.
  Kode objek pajak berawalan `27` ditolak saat ekspor. Buat bukti potongnya langsung di Coretax.
- Kode berawalan `21` (PPh 21) juga ditolak karena dilaporkan lewat ekspor Bukti Potong PPh 21.
- Setelah pembaruan ke format resmi ini, persetujuan U6 template Bukti Potong PPh harus diberikan ulang.
  Data persetujuan lama tersimpan di catatan U6 template dan tertimpa saat persetujuan baru diberikan.
  Salin dulu bila diperlukan untuk audit.

Yang perlu diperiksa konsultan sebelum menyetujui U6:

- [ ] Satu berkas percobaan berhasil diimpor ke Coretax tanpa galat.
- [ ] Kode objek pajak dan tarif setiap aturan sesuai referensi DJP yang berlaku.
- [ ] `TaxCertificate` `N/A` sesuai untuk semua penerima. Contoh DJP memakai `PP23` untuk `28-423-01`.
- [ ] `TaxBase` dengan angka desimal diterima. Contoh DJP hanya memuat angka bulat, sedangkan DPP dari
      valuta asing dapat memiliki dua desimal.
- [ ] PPh yang dihitung Coretax sama dengan catatan ERP, terutama untuk bukti potong valuta asing.
- [ ] Akhiran NITKU `000000` benar untuk cabang dan penerima yang NITKU-nya kosong.

### Bukti Potong PPh 21 bulanan: format resmi DJP (BPMP)

Berkas **Bukti Potong PPh 21 Bulanan (XML)** mengikuti susunan berkas contoh resmi DJP **BPMP** untuk
impor bukti potong bulanan pegawai tetap di Coretax. Berkas ini **belum pernah diuji impor ke Coretax**.
Uji impor satu berkas kecil bersama konsultan pajak sebelum dipakai rutin.

Setiap karyawan mendapat satu baris per masa pajak, gabungan semua payroll run bulan itu yang berstatus
**Disetujui**, **Diposting**, atau **Dibayar**. Setujui dulu semua run bulan itu (reguler, THR, bonus),
baru buat ekspornya.

| Elemen DJP | Diambil dari | Bila kosong |
|---|---|---|
| `TIN` | NPWP-16 Cabang | Ekspor gagal dan nama cabangnya disebutkan |
| `TaxPeriodMonth`, `TaxPeriodYear` | Masa pajak ekspor | Selalu terisi |
| `CounterpartOpt`, `CounterpartPassport` | Nilai tetap `Resident` dan kosong | Tidak berlaku |
| `CounterpartTin` | NIK di profil HR, atau NPWP-16 | Ekspor gagal dan nama karyawannya disebutkan |
| `StatusTaxExemption` | Status PTKP pada payroll. `K/I/0` sampai `K/I/3` ditulis `K/0` sampai `K/3` | Selalu terisi |
| `Position` | Jabatan karyawan | Ekspor gagal dan nama karyawannya disebutkan |
| `TaxCertificate` | Nilai tetap `N/A` (tanpa fasilitas) | Tidak berlaku |
| `TaxObjectCode` | Nilai tetap `21-100-01` (pegawai tetap) | Tidak berlaku |
| `Gross` | Penghasilan kena pajak di payroll, termasuk premi JKK, JKM, dan JKN perusahaan serta tunjangan gross-up | Selalu terisi |
| `Rate` | Tarif TER atas `Gross` | Selalu terisi |
| `IDPlaceOfBusinessActivity` | NITKU-22 Cabang | NPWP cabang + `000000` (kantor pusat) |
| `WithholdingDate` | Hari terakhir masa pajak, sesuai PP 94/2010 Pasal 15 | Selalu terisi |

Hal yang perlu diperhatikan:

- **Masa pajak terakhir tidak memakai BPMP.** Untuk Desember dan bulan karyawan berhenti, DJP meminta
  BPA1 (1721-A1). Ekspor Desember gagal dengan pesan. Karyawan tetap yang berhenti bulan itu tidak
  ditulis, sedangkan karyawan lain tetap diekspor. Buat bukti potongnya lewat ekspor **Bukti Potong 1721-A1**,
  yang dijelaskan di bagian berikutnya.
- **PPh 21 dicocokkan dengan tarif TER.** Coretax menghitung PPh dari `Gross` x `Rate`. Bila hasilnya
  berbeda lebih dari Rp1 dari potongan di payroll, ekspor gagal dan menyebut karyawan serta nomor payroll
  run-nya. Penyebab yang umum: run THR atau bonus bulan itu belum disetujui, atau run lain bulan itu sudah
  diekspor lebih dulu. Untuk run yang sudah diekspor, betulkan BPMP karyawan tersebut di Coretax.
- **Karyawan asing:** ERP belum menyimpan kewarganegaraan dan nomor paspor. Sebelum berkas diimpor, ganti
  `CounterpartOpt` menjadi `Foreign` dan isi `CounterpartPassport` untuk karyawan tersebut.
- Bila karyawan memakai fasilitas (DTP atau fasilitas daerah tertentu), ganti `TaxCertificate` dan
  `TaxObjectCode` di berkas XML sebelum diimpor. ERP belum menyimpan data fasilitas.
- Setelah pembaruan ke format resmi ini, persetujuan U6 template Bukti Potong PPh 21 Bulanan (XML) harus
  diberikan ulang. Data persetujuan lama tersimpan di catatan U6 template dan tertimpa saat persetujuan
  baru diberikan. Salin dulu bila diperlukan untuk audit.

**Peserta magang dan penerima selain pegawai tetap (BP21) belum didukung.** DJP memakai berkas lain
(`Bp21Bulk`) yang meminta data berikut, dan ERP belum menyimpannya:

- kode objek pajak per penerima, misalnya `21-100-16` untuk peserta magang;
- norma penghasilan (`Deemed`);
- jenis, nomor, dan tanggal dokumen dasar pemotongan.

Payroll juga menghitung PPh 21 semua orang dengan tarif TER, sedangkan referensi DJP memakai tarif
Pasal 17 untuk peserta magang. Karena itu ekspor BPMP **gagal bila ada karyawan berstatus Magang** pada
payroll bulan itu, dan pesannya menyebut nama mereka:

- Bila statusnya keliru, perbaiki **Status Kepegawaian** di data karyawan, lalu buat ulang ekspor.
- Bila benar magang, buat BP21-nya langsung di Coretax. Untuk karyawan tetap di cabang itu, isi konverter
  Excel BPMP dari DJP memakai rekap **Bukti Potong PPh 21 Bulanan (CSV)**, yang tetap memuat semua karyawan.

Yang perlu diperiksa konsultan sebelum menyetujui U6:

- [ ] Satu berkas percobaan berhasil diimpor ke Coretax tanpa galat.
- [ ] `Gross` sesuai dengan penghasilan bruto menurut DJP, terutama premi BPJS yang dibayar perusahaan.
- [ ] `Gross` dengan angka desimal diterima. Contoh DJP hanya memuat angka bulat, sedangkan premi BPJS
      dapat menghasilkan dua desimal.
- [ ] PPh yang dihitung Coretax sama dengan potongan di payroll.
- [ ] `WithholdingDate` di hari terakhir masa pajak diterima, termasuk bila berkas diimpor sebelum tanggal itu.
- [ ] `K/I` yang ditulis sebagai `K` sesuai untuk karyawan tersebut.
- [ ] `21-100-01`, `Resident`, dan `N/A` benar untuk semua karyawan di berkas.
- [ ] Akhiran NITKU `000000` benar untuk cabang yang NITKU-nya kosong.

### Bukti Potong 1721-A1: format resmi DJP (BPA1)

Berkas **Bukti Potong 1721-A1 Tahunan (XML)** mengikuti susunan berkas contoh resmi DJP **BPA1** untuk
impor bukti potong pegawai tetap pada masa pajak terakhirnya. Berkas ini **belum pernah diuji impor ke
Coretax**. Uji impor satu berkas kecil bersama konsultan pajak sebelum dipakai rutin.

Masa pajak ekspor menentukan siapa yang ditulis:

- **Desember**: semua karyawan tetap yang digaji cabang itu pada bulan Desember.
- **Bulan lain**: hanya karyawan yang berhenti pada bulan itu. Mereka tidak ditulis lagi di ekspor Desember.

Setiap karyawan mendapat satu baris berisi penghasilan setahun dari payroll run berstatus **Disetujui**,
**Diposting**, atau **Dibayar**. Bila karyawan pindah cabang, penghasilan dari cabang lama ikut dihitung
selama NPWP kedua cabang sama. Ekspor ini tidak mengunci data payroll, jadi ekspor bulanan tetap bisa dibuat.

| Elemen DJP | Diambil dari | Bila kosong |
|---|---|---|
| `TIN` | NPWP-16 Cabang | Ekspor gagal dan nama cabangnya disebutkan |
| `WorkForSecondEmployer` | Nilai tetap `No` | Tidak berlaku |
| `TaxPeriodMonthStart` | Bulan masuk kerja bila masuk tahun itu, selain itu `1` | Ekspor gagal bila ada bulan tanpa payroll setelah bulan itu |
| `TaxPeriodMonthEnd`, `TaxPeriodYear` | Masa pajak ekspor | Selalu terisi |
| `CounterpartOpt`, `CounterpartPassport` | Nilai tetap `Resident` dan kosong | Tidak berlaku |
| `CounterpartTin` | NIK di profil HR, atau NPWP-16 | Ekspor gagal dan nama karyawannya disebutkan |
| `TaxExemptOpt` | Status PTKP pada payroll terakhir | Ekspor gagal untuk `K/I` |
| `StatusOfWithholding` | `FullYear` bila Januari sampai Desember, selain itu `PartialYear` | Selalu terisi |
| `CounterpartPosition` | Jabatan karyawan | Ekspor gagal dan nama karyawannya disebutkan |
| `TaxObjectCode` | Nilai tetap `21-100-01` (pegawai tetap) | Tidak berlaku |
| `NumberOfMonths` | Nilai tetap `0`. DJP hanya memintanya untuk status disetahunkan | Tidak berlaku |
| `SalaryPensionJhtTht` | Gaji pokok dikurangi potongan cuti tanpa gaji | `0` |
| `GrossUpOpt` | `Yes` bila metode pajaknya gross-up dan tunjangan PPh sama dengan PPh setahun | `No` |
| `IncomeTaxBenefit` | Tunjangan PPh gross-up di payroll | `0` |
| `OtherBenefit` | Tunjangan kena pajak dan lembur | `0` |
| `Honorarium` | Nilai tetap `0`. Komponen gaji untuk honorarium masuk ke `OtherBenefit` | Tidak berlaku |
| `InsurancePaidByEmployer` | Premi JKK, JKM, dan JKN yang dibayar perusahaan | `0` |
| `Natura` | Komponen gaji berjenis natura yang kena pajak | `0` |
| `TantiemBonusThr` | THR dan bonus | `0` |
| `PensionContributionJhtThtFee` | Iuran JHT dan JP yang dibayar karyawan | `0` |
| `Zakat` | Nilai tetap `0` | Tidak berlaku |
| `PrevWhTaxSlip` | Kosong | Tidak berlaku |
| `TaxCertificate` | Nilai tetap `N/A` (tanpa fasilitas) | Tidak berlaku |
| `Article21IncomeTax` | Nilai tetap `0` sesuai petunjuk DJP. Coretax mengisinya dari BPMP yang sudah terbit | Tidak berlaku |
| `IDPlaceOfBusinessActivity` | NITKU-22 Cabang | NPWP cabang + `000000` (kantor pusat) |
| `WithholdingDate` | Hari terakhir masa pajak, sesuai PP 94/2010 Pasal 15 | Selalu terisi |

Tunjangan yang bukan objek pajak tidak ditulis di elemen mana pun.

Hal yang perlu diperhatikan:

- **PPh 21 dicocokkan dengan tarif Pasal 17.** Coretax menghitung PPh dari isi berkas. Bila hasilnya berbeda
  lebih dari Rp1 dari potongan setahun di payroll, ekspor gagal dan menyebut karyawannya. Penyebab yang umum:
  ada payroll run yang belum disetujui, atau tanggal berhenti baru diisi setelah payroll bulan itu dihitung.
- **Payroll harus lengkap sejak bulan masuk.** Bila perusahaan mulai memakai ERP di tengah tahun, ekspor
  tahun itu gagal dan menyebut bulan yang tidak ada. Hanya bulan masuk kerja yang boleh tanpa payroll, karena
  karyawan yang masuk di akhir bulan sering baru digaji bulan berikutnya. Periksa sendiri bila bulan masuk itu
  sebenarnya digaji di luar ERP.
- **Status `K/I` ditolak.** DJP hanya menerima `TK`, `K`, dan `HB` di 1721-A1, sedangkan PTKP `K/I` lebih
  besar sehingga PPh-nya akan berbeda. Perbaiki status di profil HR, lalu hitung ulang payroll masa pajak
  terakhirnya.
- **Gross-up yang lebih bayar ditulis `No`.** Dengan `Yes`, Coretax mengabaikan tunjangan PPh di berkas dan
  menghitungnya sendiri. Bila tunjangan yang sudah dibayar tidak sama dengan PPh setahun, ERP menulis `No`
  beserta tunjangannya supaya penghasilan bruto tetap sama dengan payroll.
- **Peserta magang menggagalkan ekspor**, sama seperti BPMP, karena PPh 21-nya memakai BP21.
- **Satu karyawan bermasalah menahan berkas seluruh cabang.** Bila datanya tidak bisa diperbaiki lagi, misalnya
  payroll-nya sudah dibayar, buat BPA1 cabang itu di Coretax atau lewat konverter Excel BPA1 dari DJP.

**Yang belum didukung.** ERP belum menyimpan data berikut, sehingga karyawan ini tetap tertulis dengan nilai
bawaan. Hapus blok `<A1>` mereka dari berkas sebelum diimpor, lalu buat BPA1-nya langsung di Coretax:

- PPh yang harus disetahunkan (`Annualized`): karyawan yang meninggal dunia, meninggalkan Indonesia untuk
  selama-lamanya, atau warga negara asing yang baru menjadi wajib pajak dalam negeri tahun itu;
- karyawan yang menggabungkan bukti potong dari pemberi kerja sebelumnya;
- karyawan yang bekerja di lebih dari satu pemberi kerja, membayar zakat lewat perusahaan, atau memakai
  fasilitas pajak;
- karyawan yang berubah dari magang menjadi pegawai tetap di tengah tahun.

Mengubah elemen-elemen itu di berkas XML tidak cukup, karena PPh 21 di payroll dihitung tanpa data tersebut.
Untuk karyawan asing yang PPh-nya tidak disetahunkan, cukup ganti `CounterpartOpt` menjadi `Foreign` dan isi
`CounterpartPassport`.

Setelah pembaruan ke format resmi ini, persetujuan U6 template Bukti Potong 1721-A1 Tahunan (XML) harus
diberikan ulang. Data persetujuan lama tersimpan di catatan U6 template dan tertimpa saat persetujuan baru
diberikan. Salin dulu bila diperlukan untuk audit.

Yang perlu diperiksa konsultan sebelum menyetujui U6:

- [ ] Satu berkas percobaan berhasil diimpor ke Coretax tanpa galat.
- [ ] Pengelompokan penghasilan sesuai, terutama premi BPJS di `InsurancePaidByEmployer` dan natura.
- [ ] Nominal dengan angka desimal diterima. Contoh DJP hanya memuat angka bulat, sedangkan lembur dan
      potongan cuti dapat menghasilkan dua desimal.
- [ ] PPh setahun yang dihitung Coretax sama dengan payroll, termasuk untuk karyawan gross-up.
- [ ] `Article21IncomeTax` bernilai `0` terisi otomatis dari BPMP Januari sampai masa pajak sebelumnya.
- [ ] `PartialYear` benar untuk setiap karyawan yang bekerja kurang dari setahun.
- [ ] `No`, `Resident`, `21-100-01`, `N/A`, dan zakat `0` benar untuk semua karyawan di berkas.
- [ ] `WithholdingDate` di hari terakhir masa pajak diterima, termasuk bila berkas diimpor sebelum tanggal itu.
- [ ] Akhiran NITKU `000000` benar untuk cabang yang NITKU-nya kosong.

### Gerbang U6

Template ekspor Coretax juga memerlukan persetujuan **U6** sebelum dapat dipakai. Sistem
menolak pembuatan batch dari template yang belum disetujui (respons 422) sebelum pekerjaan
masuk antrean. Persetujuan dilakukan oleh pengguna dengan izin `tax_master.approve_u6`.

Urutan yang benar: setujui U6 template oleh penyetuju, baru buat ekspor oleh pengguna dengan
izin `coretax_export.create`.

## 6. Laporan Rekonsiliasi SPT

Laporan Rekonsiliasi SPT Masa menampilkan ringkasan pajak satu bulan untuk satu cabang atau
seluruh cabang.

### Cara membuka

1. Buka menu **Tax & Coretax > Tax Reconciliation**, atau langsung `/reports/tax-reconciliation`.
2. Pilih **Tahun pajak**, **Bulan pajak**, dan opsional **Cabang**.
3. Laporan dimuat otomatis setiap filter berubah.

### Isi laporan

| Bagian | Isi |
|---|---|
| Ringkasan | PPN Keluaran, PPN Masukan, PPN kurang/lebih bayar, dan jumlah Bukti Potong |
| PPN Keluaran | DPP, PPN, dan PPnBM setelah dikurangi Nota Retur, beserta jumlah dokumen per status |
| PPN Masukan | DPP, PPN, dan PPnBM setelah dikurangi Nota Retur, beserta jumlah dokumen per status |
| Ringkasan PPN | Net PPN masa dan posisi: **Kurang bayar**, **Lebih bayar**, atau **Nihil** |
| Bukti Potong PPh | Rekap per arah dan jenis pajak: jumlah bukti, total DPP, dan total PPh |
| Selisih GL | Selisih antara PPN faktur dan rincian pajak di jurnal |

Catatan:

- Faktur yang sudah **diganti** atau **dibatalkan** tidak dihitung.
- Selisih GL yang tidak nol berarti PPN faktur belum sama dengan jurnal. Periksa dokumen
  sumbernya sebelum menyampaikan SPT.
- Angka uang mengikuti format dan mata uang yang diatur pada Pengaturan perusahaan.
