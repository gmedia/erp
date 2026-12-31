# Panduan: Laporan Keuangan

Panduan ini mencakup tujuh laporan keuangan pada menu **Laporan**: Neraca, Laba Rugi, Arus Kas,
Perbandingan, Neraca Saldo, Neraca Saldo Rinci, dan Buku Besar. Semua halaman bersifat hanya baca:
data diambil dari jurnal yang sudah diposting, bukan dari input langsung di halaman laporan.

## Gambaran Umum

| Laporan | URL | Isi utama |
|---|---|---|
| Laporan Neraca | `/reports/balance-sheet` | Aset, liabilitas, dan ekuitas pada satu tahun fiskal |
| Laporan Laba Rugi | `/reports/income-statement` | Pendapatan, beban, dan laba bersih |
| Laporan Laba Rugi per Departemen | `/reports/profit-loss-by-department` | Pendapatan dan beban per departemen dalam satu tabel |
| Laporan Arus Kas | `/reports/cash-flow` | Arus kas operasi, investasi, dan pendanaan |
| Laporan Perbandingan | `/reports/comparative` | Posisi dan kinerja dua tahun fiskal berdampingan |
| Laporan Neraca Saldo | `/reports/trial-balance` | Total debit dan kredit per akun |
| Laporan Neraca Saldo Rinci | `/reports/trial-balance-detailed` | Saldo awal, mutasi, dan saldo akhir per akun |
| Laporan Buku Besar | `/reports/general-ledger` | Baris jurnal per akun beserta saldo berjalan |

## Akses & Izin

| Laporan | Permission |
|---|---|
| Laporan Neraca | `balance_sheet_report` |
| Laporan Laba Rugi | `income_statement_report` |
| Laporan Laba Rugi per Departemen | `income_statement_report` |
| Laporan Arus Kas | `cash_flow_report` |
| Laporan Perbandingan | `comparative_report` |
| Laporan Neraca Saldo | `trial_balance_report` |
| Laporan Neraca Saldo Rinci | `trial_balance_report` |
| Laporan Buku Besar | `general_ledger_report` |

Permission yang sama dipakai untuk melihat laporan dan menekan tombol **Ekspor** atau **PDF**; tidak
ada permission ekspor terpisah. Pengguna tanpa permission akan melihat pesan akses ditolak.

## Menu & Navigasi

Semua laporan berada di grup **Laporan** pada sidebar:

- **Laporan > Laporan Neraca**
- **Laporan > Laporan Laba Rugi**
- **Laporan > Laba Rugi per Departemen**
- **Laporan > Laporan Arus Kas**
- **Laporan > Laporan Perbandingan**
- **Laporan > Laporan Neraca Saldo**
- **Laporan > Laporan Neraca Saldo Rinci**
- **Laporan > Laporan Buku Besar**

Setiap halaman menampilkan pemilih tahun fiskal, filter tambahan sesuai laporan, dan tombol
**Ekspor** di sisi kanan judul.

## Filter yang tersedia

- **Tahun Fiskal**: tahun fiskal yang dihitung. Bila belum dipilih, sistem memakai tahun fiskal
  pilihan (biasanya tahun fiskal yang sedang berjalan).
- **Bandingkan tahun fiskal**: tahun fiskal pembanding. Pilih **Tidak Ada** untuk menonaktifkan
  perbandingan. Tersedia pada Neraca, Laba Rugi, dan Perbandingan.
- **Cabang**: membatasi laporan pada satu cabang. Kosong berarti semua cabang.
- **Departemen**: hanya pada Laba Rugi. Pilih **Tanpa Departemen** untuk menghitung baris yang
  tidak memiliki departemen.

Tahun fiskal pembanding tidak boleh sama dengan tahun fiskal utama. Bila perbandingan aktif,
laporan menampilkan nilai tahun pembanding beserta selisih dan persentase perubahan.

## 1. Laporan Neraca

Menampilkan posisi keuangan pada akhir tahun fiskal terpilih, terdiri dari aset, liabilitas, dan
ekuitas. Angka diambil dari jurnal yang sudah diposting sehingga halaman ini hanya untuk membaca.
Ringkasan di bawah laporan membandingkan total aset dengan total liabilitas dan ekuitas serta
menandai apakah posisi seimbang.

1. Pilih **Tahun Fiskal**.
2. Bila perlu, pilih **Bandingkan tahun fiskal** dan **Cabang**.
3. Baca bagian **Aset**, **Liabilitas**, dan **Ekuitas**.

Ringkasan di bawah laporan membandingkan **Total Aset** dengan **Total Liabilitas & Ekuitas**.
Lencana **Seimbang** berarti keduanya sama; **Tidak Seimbang** menampilkan selisih dan banner
peringatan berisi nilai selisih. Selisih di bawah 1 dianggap seimbang.

## 2. Laporan Laba Rugi

Menampilkan pendapatan dan beban dalam satu tahun fiskal untuk menghitung laba bersih. Laporan dapat
difilter per cabang dan departemen serta dibandingkan dengan tahun fiskal lain. Ringkasan
memperlihatkan total pendapatan, total beban, dan laba bersih beserta perubahan bila perbandingan
aktif.

1. Pilih **Tahun Fiskal**, lalu **Bandingkan tahun fiskal**, **Cabang**, dan **Departemen** bila
   diperlukan.
2. Baca bagian **Pendapatan** dan **Beban**.
3. Periksa ringkasan **Total Pendapatan**, **Total Beban**, dan **Laba Bersih**.

Lencana **Laba** muncul bila laba bersih nol atau positif; **Rugi** muncul bila negatif. Saat
perbandingan aktif, ringkasan juga menampilkan **Laba Bersih (Pembanding)** dan **Perubahan Laba
Bersih** beserta persentasenya.

## Laporan Laba Rugi Format PSAK 118

PSAK 118 mengatur susunan baru laporan laba rugi untuk periode yang dimulai 1 Januari 2027. Angka
tahun 2026 sebagai pembanding juga harus disajikan ulang dengan susunan yang sama. Di halaman
**Laporan Laba Rugi** ada dua pilihan: **Format standar** (bawaan) dan **PSAK 118**. Laba bersih di
kedua format selalu sama; yang berbeda hanya pengelompokannya.

1. Buka **Laporan > Laporan Laba Rugi**, lalu pilih **PSAK 118** di bawah baris filter.
2. Pilih **Tahun Fiskal**, misalnya 2027, dan **Bandingkan tahun fiskal**, misalnya 2026. Filter
   **Cabang** dan **Departemen** juga tetap berlaku.
3. Baca setiap kategori dan subtotalnya. Pendapatan tampil positif dan beban tampil negatif, jadi
   baris bisa langsung dijumlahkan.
4. Klik **Ekspor** untuk Excel atau **PDF** untuk berkas siap cetak. Keduanya mengikuti format yang
   sedang dipilih.

| Kategori | Isi | Subtotal setelahnya |
|---|---|---|
| Operasi | Kegiatan usaha utama dan semua akun yang tidak masuk kategori lain | **Laba Operasi** |
| Investasi | Misalnya bunga bank dan hasil investasi | **Laba Sebelum Pendanaan dan Pajak Penghasilan** |
| Pendanaan | Misalnya bunga pinjaman dan bunga sewa | **Laba Sebelum Pajak Penghasilan** |
| Pajak Penghasilan | Beban pajak penghasilan | **Laba dari Operasi yang Dilanjutkan** |
| Operasi yang Dihentikan | Hasil bagian usaha yang dihentikan | **Laba Bersih** |

**Memeriksa kategori akun.** Pembagian bawaan hanya titik awal dan harus diperiksa oleh akuntan
perusahaan Anda:

- Bunga sewa (`52300`) masuk Pendanaan. Semua akun lain masuk Operasi, termasuk selisih kurs serta
  laba atau rugi pelepasan aset tetap.
- Sistem tidak menebak dari nama akun. Akun yang Anda buat sendiri, misalnya bunga pinjaman, bunga
  bank, hasil investasi, atau beban pajak penghasilan, perlu diberi kategori di **Bagan Akun**.
  Kategori Pajak Penghasilan kosong selama belum ada akun yang diberi kategori itu.
- Bila selisih kurs berasal dari pinjaman atau investasi, catat di akun terpisah agar kategorinya
  bisa dibedakan.
- Setiap tahun fiskal memakai kategori dari Versi Bagan Akun tahun itu. Bila Anda mengganti kategori
  untuk 2027, ganti juga di versi 2026 agar kedua tahun bisa dibandingkan.
- Kategori berlaku per akun dan tidak menurun ke akun anaknya.

**Batasan:**

- Format ini tidak ditujukan bagi perusahaan yang usaha utamanya investasi atau memberi pembiayaan,
  misalnya bank dan asuransi. PSAK 118 punya aturan kategori khusus untuk mereka.

## Laporan Laba Rugi per Departemen

Menampilkan pendapatan dan beban per departemen dalam satu tahun fiskal. Setiap departemen menjadi
satu kolom, sehingga Anda dapat membandingkan kinerja antar departemen pada akun yang sama.

Kolom tabel:

- **Kode** dan **Nama Akun** (tetap terlihat saat tabel digeser ke kanan di ponsel).
- Satu kolom per departemen yang punya transaksi pada tahun fiskal tersebut. Departemen tanpa
  transaksi tidak ditampilkan.
- **Tanpa Departemen**: baris jurnal yang tidak punya departemen. Tidak ada alokasi otomatis.
- **Total**: jumlah semua kolom di atas.

1. Pilih **Tahun Fiskal** dan, bila perlu, **Cabang**.
2. Baca tabel **Pendapatan** dan **Beban**. Baris mengikuti struktur akun Laba Rugi.
3. Baris **Laba Bersih** di bawah tabel Beban menunjukkan laba atau rugi per kolom.

Bila ada lebih dari lima departemen, gunakan tombol **Kolom** untuk memilih departemen yang
ditampilkan. Menyembunyikan kolom tidak mengubah angka **Total**.

Angka **Total** dan **Laba Bersih** Total sama dengan **Laporan Laba Rugi** untuk tahun fiskal dan
cabang yang sama. Laporan ini tidak memiliki filter periode dan tidak membandingkan tahun lalu;
gunakan **Laporan Laba Rugi** untuk perbandingan.

## 3. Laporan Arus Kas

Menampilkan pergerakan kas per aktivitas pada tahun fiskal terpilih, yaitu operasi, investasi, dan
pendanaan. Halaman merangkum kas awal, kenaikan atau penurunan kas bersih, dan kas akhir periode.
Rincian per akun menampilkan arus masuk dan arus keluar kas.

1. Pilih **Tahun Fiskal** dan, bila perlu, **Cabang**.
2. Periksa tiga kartu ringkasan: **Kas Awal Periode**, **Kenaikan/Penurunan Kas Bersih**, dan
   **Kas Akhir Periode**.
3. Baca kartu **Arus Kas per Aktivitas** (operasi, investasi, pendanaan) dan **Penerimaan dan
   Pengeluaran Kas**.
4. Tabel **Rincian Arus Kas per Akun** menampilkan kolom **Inflow** dan **Outflow** per akun.

Kas akhir dihitung dari kas awal ditambah kenaikan/penurunan kas bersih. Laporan ini tidak memakai
tahun pembanding.

## 4. Laporan Perbandingan

Membandingkan posisi dan kinerja dua tahun fiskal secara berdampingan. Setiap baris menampilkan nilai
tahun utama, nilai tahun pembanding, selisih, dan persentase perubahan. Laporan ini membantu menilai
arah kenaikan atau penurunan aset, liabilitas, ekuitas, pendapatan, dan beban.

1. Pilih **Tahun Fiskal**.
2. Pilih **Bandingkan tahun fiskal**. Bila tidak diubah, sistem memakai tahun fiskal sebelumnya.
3. Pilih **Cabang** bila perlu.

Laporan menampilkan bagian **Aset**, **Liabilitas**, **Ekuitas**, **Pendapatan**, dan **Beban**.
Setiap baris memperlihatkan nilai tahun utama, nilai tahun pembanding, selisih, dan persentase
perubahan. Warna selisih membantu menandai kenaikan atau penurunan.

## 5. Laporan Neraca Saldo

Menampilkan total debit dan kredit setiap akun pada tahun fiskal terpilih. Halaman dipakai untuk
memastikan pembukuan seimbang sebelum menutup periode. Lencana seimbang muncul bila total debit sama
dengan total kredit, dan selisih ditampilkan bila tidak seimbang.

1. Pilih **Tahun Fiskal** dan, bila perlu, **Cabang**.
2. Baca kolom **Code**, **Account Name**, **Type**, **Debit**, dan **Credit**.
3. Periksa baris **Total** di bagian bawah tabel.

Lencana **Balanced** berarti total debit sama dengan total kredit. Bila tidak seimbang, muncul
pesan **Trial balance is not balanced** beserta nilai selisihnya.

## 6. Laporan Neraca Saldo Rinci

Menampilkan saldo awal, mutasi, dan saldo akhir per akun untuk tahun fiskal dan bulan terpilih.
Laporan memisahkan saldo debit dan kredit sehingga mudah ditelusuri per periode. Mutasi dihitung dari
jurnal yang diposting pada rentang bulan yang dipilih.

1. Pilih **Tahun Fiskal** (wajib). Selama belum dipilih, halaman menampilkan petunjuk untuk memilih
   tahun fiskal.
2. Pilih **Bulan** atau biarkan **Semua bulan**.
3. Baca kolom **Account Code**, **Account Name**, **Type**, **Opening Balance**, **Debit**,
   **Credit**, **Closing Balance**, **Debit Balance**, dan **Credit Balance**.

Mutasi dihitung dari jurnal yang diposting pada rentang bulan terpilih. Saldo awal akun neraca
dibawa otomatis dari tahun-tahun sebelumnya, sedangkan saldo awal akun laba rugi hanya dari tahun
fiskal yang sama. Baris total di bawah tabel memakai label **Total (seluruh hasil filter)**.

## 7. Laporan Buku Besar

Menampilkan setiap baris jurnal yang diposting ke satu akun beserta saldo berjalannya. Pengguna
memilih akun, tahun fiskal, rentang tanggal, dan jenis jurnal untuk mempersempit data. Halaman ini
membantu menelusuri asal angka pada laporan keuangan.

1. Pilih **Akun (Wajib)**. Daftar hanya memuat akun aktif yang tidak memiliki sub-akun.
2. Pilih **Tahun Fiskal** bila perlu.
3. Atur **Tanggal Mulai** dan **Tanggal Akhir**, lalu pilih **Jenis Jurnal** bila perlu.
4. Baca kolom **Tanggal**, **No. Jurnal**, **Deskripsi**, **Referensi**, **Debit**, **Kredit**, dan
   **Saldo Berjalan**.

Selama akun belum dipilih, halaman menampilkan petunjuk untuk memilih akun. Jenis jurnal yang
tersedia: **Umum**, **Penjualan**, **Pembelian**, **Penerimaan Kas**, dan **Pengeluaran Kas**.

## Ekspor

Tombol **Ekspor** mengunduh data sesuai filter aktif dalam berkas Excel (`.xlsx`). Lakukan ekspor
setelah tahun fiskal, cabang, departemen, akun, dan rentang tanggal diatur agar isi berkas sesuai
kebutuhan.

## Unduh PDF

Tombol **PDF** di samping **Ekspor** mengunduh laporan siap cetak dengan kop perusahaan. Tombol ini ada
di Neraca, Laba Rugi, Laba Rugi per Departemen, Arus Kas, Perbandingan, dan Neraca Saldo.

1. Atur filter laporan, misalnya tahun fiskal, tahun pembanding, cabang, dan departemen.
2. Klik **PDF**. Berkas langsung terunduh.

- Angka di PDF sama dengan angka di layar untuk filter yang sama. Semua akun tercetak, termasuk baris
  yang sedang Anda tutup di layar.
- Bagian atas PDF memuat judul laporan, tahun fiskal dan tanggalnya, tahun pembanding, cabang,
  departemen, mata uang, dan waktu cetak. Waktu cetak memakai jam server; zona waktunya ikut ditulis.
- Kertas menjadi mendatar bila kolomnya banyak. Pada Laba Rugi per Departemen, departemen yang tidak
  muat dilanjutkan di halaman berikutnya. Kolom **Total** ada di bagian terakhir.
- Semua departemen ikut tercetak, termasuk kolom yang Anda sembunyikan lewat tombol **Kolom**.
- Bila akun Anda terikat pada satu cabang, PDF selalu berisi angka cabang itu. Nama cabangnya tertulis
  di bagian atas.
- Laporan yang sangat besar tidak bisa dibuat sebagai PDF. Bila muncul pesan itu, gunakan **Ekspor**.
- Logo, alamat, dan NPWP di kop berasal dari data perusahaan.

## Aturan & validasi penting

- Tahun fiskal wajib ada pada permintaan laporan dan ekspor; tanpa tahun fiskal laporan kosong.
- Tahun fiskal pembanding harus berbeda dari tahun fiskal utama.
- Cabang dan departemen bersifat opsional; ID yang dikirim harus benar-benar ada.
- Tanggal akhir tidak boleh lebih awal dari tanggal mulai.
- Akun pada Buku Besar wajib dipilih; hanya akun aktif tanpa sub-akun yang ditampilkan.
- Neraca Saldo Rinci menerima bulan 1–12; tanpa bulan, seluruh tahun fiskal dihitung.
- Semua laporan hanya membaca jurnal berstatus diposting. Jurnal draf atau batal tidak dihitung.
- Halaman laporan tidak menyediakan tambah, ubah, atau hapus data.

## Saldo awal lintas tahun

Neraca, Neraca Saldo, Neraca Saldo Rinci, Laporan Perbandingan, dan Buku Besar memakai aturan saldo
awal yang sama:

- Saldo akun neraca tahun lalu dibawa otomatis. Anda tidak perlu membuat jurnal saldo awal saat
  berganti tahun fiskal.
- Bila sudah ada jurnal pembuka dengan referensi `OPENING-FY-{id tahun fiskal}`, saldo diambil dari
  jurnal itu dan jurnal tahun-tahun sebelumnya tidak dihitung lagi.
- Jurnal saldo awal manual dengan referensi lain dihitung sebagai transaksi biasa. Bila jurnal seperti
  itu mengulang saldo tahun lalu yang sudah tercatat di sistem, saldo akan terhitung dua kali.
- Laba atau rugi tahun lalu yang belum ditutup tampil sebagai baris **Laba Tahun Lalu (Belum
  Ditutup)** di ekuitas. Baris ini hilang setelah penutupan tahunan dijalankan.
- Akun tahun lalu dipasangkan ke bagan akun baru lewat kode yang sama, lalu **Pemetaan Akun**. Akun
  tanpa padanan tetap ditampilkan dengan kode lamanya.

## Tanya jawab singkat

**Mengapa laporan kosong?**
Pastikan tahun fiskal sudah dipilih dan sudah ada jurnal yang diposting pada periode tersebut. Untuk
Buku Besar, pastikan akun juga sudah dipilih.

**Mengapa Neraca menampilkan Tidak Seimbang?**
Total aset tidak sama dengan total liabilitas ditambah ekuitas. Periksa jurnal yang belum seimbang
atau konfigurasi laporan pada **Konfigurasi Laporan**.

**Apa beda Neraca Saldo dan Neraca Saldo Rinci?**
Neraca Saldo hanya menampilkan total debit dan kredit per akun. Neraca Saldo Rinci menambahkan
saldo awal, mutasi, saldo akhir, serta saldo debit/kredit.

**Mengapa nilai perbandingan kosong?**
Tahun pembanding belum dipilih atau tidak ada data pada tahun tersebut. Pada Laporan Perbandingan,
tahun sebelumnya dipilih otomatis bila tersedia.

**Apakah saya bisa mengubah data dari laporan?**
Tidak. Perubahan dilakukan di modul jurnal atau dokumen sumber, lalu laporan dihitung ulang.
