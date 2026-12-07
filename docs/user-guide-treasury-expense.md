# Panduan: Treasuri & Beban (Kas Kecil, Uang Muka, Klaim, Proyeksi Arus Kas)

## Gambaran Umum

Modul **Treasuri & Beban** membantu perusahaan mengelola pengeluaran operasional harian dan
merencanakan posisi kas ke depan. Cakupannya:

- **Kategori Beban**: daftar jenis beban beserta akun GL bawaan dan aturan bukti pengeluaran.
- **Kas Kecil (Imprest)**: dana tunai per cabang dengan batas imprest, pengeluaran, dan pengisian ulang.
- **Uang Muka Karyawan**: pencairan di muka untuk keperluan dinas dan penyelesaiannya.
- **Klaim Beban**: penggantian biaya yang sudah dikeluarkan karyawan, termasuk transaksi valas.
- **Proyeksi Arus Kas**: laporan proyeksi saldo kas per periode dengan skenario dan peringatan kekurangan kas.

Panduan ini memakai contoh netral (perusahaan **perusahaan.contoh**, pengguna
`kasir@perusahaan.contoh`). Sesuaikan dengan data perusahaan Anda.

> **Status ketersediaan layar.** Kategori Beban dan Kas Kecil tersedia melalui API dan aturan
> izin yang dijelaskan di bawah. Layar Uang Muka dan Klaim Beban mengikuti rilis modul tersebut;
> aturan bisnis dan izinnya sudah ditetapkan dan dijelaskan di sini agar prosedur dapat disiapkan
> lebih awal. Halaman **Proyeksi Arus Kas** sudah dapat dipakai sepenuhnya.

## Akses & Izin

| Permission | Kegunaan |
|---|---|
| `expense_category` | Melihat Kategori Beban |
| `expense_category.create` / `.edit` / `.delete` | Menambah, mengubah, dan menghapus Kategori Beban |
| `petty_cash` | Melihat dana dan transaksi Kas Kecil |
| `petty_cash.create` / `.edit` / `.delete` | Membuat dan mengubah dana atau transaksi draft, serta menghapusnya |
| `petty_cash.approve` | Menyetujui transaksi Kas Kecil |
| `petty_cash.post` | Memposting transaksi ke jurnal |
| `petty_cash.cancel` | Membatalkan transaksi yang sudah diposting (dengan jurnal pembalik) |
| `cash_advance` | Melihat Uang Muka Karyawan |
| `cash_advance.create` / `.edit` / `.delete` | Mengelola draf Uang Muka |
| `cash_advance.approve` / `.disburse` / `.settle` / `.cancel` | Menyetujui, mencairkan, menyelesaikan, dan membatalkan Uang Muka |
| `expense_claim` | Melihat Klaim Beban |
| `expense_claim.create` / `.edit` / `.delete` | Mengelola draf Klaim Beban |
| `expense_claim.approve` / `.post` / `.pay` / `.cancel` | Menyetujui, memposting, membayar, dan membatalkan Klaim Beban |
| `cash_flow_forecast_report` | Membuka laporan Proyeksi Arus Kas dan melihat penyesuaian manual |
| `cash_flow_forecast_report.create` / `.edit` / `.delete` | Menambah, mengubah, dan menghapus penyesuaian manual |
| `cash_flow_forecast_report.export` | Mengunduh proyeksi ke Excel atau CSV |
| `view_all_branches` | Memilih cabang atau melihat seluruh cabang pada proyeksi |

Prinsip **pemisahan tugas**: pembuat dokumen sebaiknya bukan penyetuju atau pemosting dokumen
yang sama. Berikan izin `approve`, `post`, dan `pay` kepada peran yang berbeda dari peran pembuat.

## Menu & Navigasi

| Menu | URL | Keterangan |
|---|---|---|
| Cash Flow Forecast | `/reports/cash-flow-forecast` | Laporan Proyeksi Arus Kas (grup **Report** pada sidebar) |

## 1. Kategori Beban

Kategori Beban menentukan **akun beban** yang dipakai saat transaksi diposting dan aturan bukti
pengeluaran.

| Kolom | Arti |
|---|---|
| Kode | Kode unik kategori, mis. `BBN-TRANSPORT` |
| Nama | Nama kategori, mis. Transportasi Dinas |
| Akun bawaan | Akun beban yang dapat diposting; dipakai bila transaksi tidak menentukan akun lain |
| Wajib bukti | Bila aktif, transaksi pada kategori ini wajib melampirkan bukti |
| Batas per klaim | Nominal maksimum per klaim (opsional); kosong berarti tanpa batas |
| Aktif | Kategori nonaktif tidak dapat dipilih pada transaksi baru |

Aturan:

- Kode tidak dapat diubah setelah kategori dibuat.
- Akun bawaan harus akun yang **dapat diposting** (bukan akun induk atau akun nonaktif).
- Kategori yang sudah dipakai transaksi tidak dihapus; nonaktifkan saja.

## 2. Kas Kecil (Imprest)

Kas kecil memakai **sistem imprest**: setiap cabang memiliki dana tetap dengan **batas imprest**.
Saldo dana berkurang karena pengeluaran dan dikembalikan ke batas imprest lewat pengisian ulang.

### Dana Kas Kecil

Setiap dana terhubung ke satu cabang, satu akun GL kas kecil, dan satu pemegang dana
(kustodian). Kode dana unik per cabang. Pengguna yang dibatasi cabang hanya melihat dana
cabangnya sendiri.

### Jenis transaksi

| Jenis | Fungsi |
|---|---|
| **Saldo awal (opening)** | Mengisi dana pertama kali |
| **Pengeluaran (disbursement)** | Biaya yang dibayar dari kas kecil; memilih Kategori Beban dan departemen |
| **Pengisian ulang (replenishment)** | Mengembalikan saldo ke batas imprest dari kas/bank |
| **Pengembalian (return)** | Mengembalikan sisa uang ke dana |

### Siklus status

1. **Draft**: dapat diubah atau dihapus.
2. **Posted**: sudah menjadi jurnal; tidak dapat diubah.
3. **Cancelled**: dibatalkan, dengan **jurnal pembalik** otomatis.

Alur kerja harian yang disarankan:

1. Kasir mencatat pengeluaran pada tab transaksi, memilih Kategori Beban, mengisi nominal dan
   deskripsi, lalu melampirkan bukti (foto/PDF nota) bila kategori mewajibkannya.
2. Penyetuju memeriksa bukti, lalu menyetujui.
3. Pemosting memposting transaksi sehingga jurnal terbentuk.
4. Saat saldo mendekati nol, buat **pengisian ulang**. Ringkasan pengisian ulang menampilkan total
   pengeluaran sejak pengisian terakhir sehingga nominal pengisian dapat dicocokkan dengan bukti.

Aturan penting:

- Pengeluaran tidak boleh membuat saldo dana negatif.
- Saldo dana tidak boleh melampaui batas imprest.
- Lampiran bukti diunggah lewat mekanisme unggah berkas bertahap; sistem memeriksa jenis dan
  ukuran berkas sebelum menyimpannya.

## 3. Uang Muka Karyawan & Klaim Beban

### Uang Muka Karyawan

Uang muka adalah dana yang dicairkan **sebelum** biaya terjadi, mis. perjalanan dinas.

Alur: **Draf → Disetujui → Dicairkan → Diselesaikan** (atau **Dibatalkan**).

- Saat **dicairkan**, jurnal mencatat piutang karyawan terhadap kas/bank.
- Saat **diselesaikan**, klaim beban dilampirkan sebagai pertanggungjawaban. Selisih kurang
  (uang muka lebih besar dari biaya) dikembalikan karyawan; selisih lebih (biaya lebih besar)
  dibayarkan perusahaan.

### Klaim Beban

Klaim adalah penggantian biaya yang **sudah** dikeluarkan karyawan.

Alur: **Draf → Disetujui → Diposting → Dibayar** (atau **Dibatalkan**).

- Setiap baris klaim memakai Kategori Beban sehingga akun beban dan batas per klaim ikut berlaku.
- Klaim yang sudah diselesaikan lewat uang muka tidak dihitung ulang sebagai kewajiban terpisah
  pada Proyeksi Arus Kas, sehingga tidak terjadi penghitungan ganda.

### Transaksi valas dan kurs PSAK 10

Bila biaya dikeluarkan dalam mata uang asing (mis. USD saat dinas luar negeri):

- Sistem mengonversi ke **IDR** memakai **kurs komersial PSAK 10** yang berlaku pada tanggal
  transaksi. Kurs diatur pada menu **Kurs & Mata Uang** (lihat panduan Multi-Mata Uang & Kurs).
- Bila kurs komersial belum tersedia, sistem memakai kurs yang tercatat pada dokumen.
- Pembukuan, laporan, dan proyeksi seluruhnya dinyatakan dalam **IDR**.
- Selisih kurs antara tanggal pencairan dan tanggal penyelesaian diakui sebagai laba/rugi selisih
  kurs pada akun yang diatur di Pengaturan Admin.

Contoh: uang muka USD 500 dicairkan saat kurs Rp16.000, lalu diselesaikan saat kurs Rp16.200.
Selisih kurs Rp100.000 dicatat sebagai selisih kurs, bukan sebagai tambahan beban kategori.

## 4. Proyeksi Arus Kas

Halaman **Proyeksi Arus Kas** (`/reports/cash-flow-forecast`, menu **Report**) menampilkan
perkiraan saldo kas ke depan per periode. Proyeksi tersusun dari:

| Sumber | Arah | Keterangan |
|---|---|---|
| Piutang pelanggan | Kas masuk | Faktur terbuka menurut jatuh tempo; yang sudah lewat jatuh tempo dimasukkan ke periode pertama |
| Pesanan penjualan belum ditagih | Kas masuk | Hanya sisa yang belum ditagihkan |
| Termin milestone | Kas masuk | Termin yang belum ditagihkan |
| Utang pemasok | Kas keluar | Tagihan terbuka menurut jatuh tempo |
| Pesanan pembelian belum ditagih | Kas keluar | Hanya sisa yang belum ditagihkan |
| Jurnal berulang | Masuk/keluar | Hanya baris yang menyentuh akun kas |
| Kewajiban lain | Kas keluar | Gaji terjadwal dan klaim beban terutang, bila modulnya aktif |
| Penyesuaian manual | Masuk/keluar | Item yang Anda tambahkan sendiri |

Saldo awal dihitung dari saldo akun kas pada tanggal proyeksi.

### Mengatur tampilan

| Kontrol | Pilihan |
|---|---|
| **Skenario** | Dasar, Optimis, Pesimis |
| **Horizon** | 30, 60, 90, atau 180 hari |
| **Frekuensi** | Mingguan atau Bulanan |
| **Cabang** | Muncul bila Anda memiliki izin `view_all_branches`; pengguna lain otomatis terbatas pada cabangnya |

Asumsi skenario (hanya berlaku untuk piutang dan utang operasional):

| Skenario | Penerimaan piutang | Pembayaran utang |
|---|---|---|
| **Dasar** | Sesuai jatuh tempo | Sesuai jatuh tempo |
| **Optimis** | 105% dari nilai | 95% dari nilai |
| **Pesimis** | 90% dari nilai dan tertunda 14 hari | 105% dari nilai |

Penyesuaian manual dan jurnal berulang **tidak** terdistorsi oleh skenario karena penyesuaian
sudah dibuat khusus per skenario.

### Membaca hasil

- **Kartu ringkasan**: Saldo Kas Awal, Proyeksi Kas Masuk, Proyeksi Kas Keluar, dan Proyeksi
  Saldo Akhir.
- **Banner peringatan** berwarna merah muncul otomatis bila ada periode dengan saldo akhir di
  bawah batas kas minimum. Banner menyebut periode pertama yang kekurangan kas.
- **Grafik**: tren saldo kas (titik merah menandai periode kekurangan kas) serta batang kas masuk
  dan kas keluar per periode.
- **Tabel periode**: kas masuk, kas keluar, arus kas bersih, saldo akhir, dan status **Aman** atau
  **Kekurangan**. Klik **Rincian** pada satu baris untuk membuka panel samping berisi item sumber
  periode itu (sumber, referensi dokumen, tanggal, dan nominal dalam IDR).

### Penyesuaian Manual

Gunakan tab **Penyesuaian Manual** untuk memasukkan arus kas yang belum ada di dokumen, misalnya
belanja modal, angsuran pajak, pelunasan pinjaman, atau pembagian dividen.

1. Buka tab **Penyesuaian Manual**, lalu klik **Tambah**.
2. Pilih **Skenario**, **Arah** (kas masuk atau kas keluar), dan **Kategori**.
3. Isi **Tanggal perkiraan**, **Nominal (IDR)**, dan **Deskripsi**.
4. Pilih **Cabang**. Kosong berarti penyesuaian berlaku untuk seluruh perusahaan (hanya untuk
   pengguna lintas cabang).
5. Klik **Simpan**. Proyeksi pada tab pertama diperbarui otomatis.

Aturan:

- Nominal harus lebih besar dari nol, maksimal 13 digit dan 2 desimal; notasi ilmiah (mis. `1e5`)
  ditolak.
- Penyesuaian yang dinonaktifkan tidak ikut dihitung.
- Daftar tampil 15 baris per halaman dan dapat dicari berdasarkan deskripsi atau disaring per
  skenario.
- Pengguna yang dibatasi cabang tidak dapat mengubah atau menghapus penyesuaian global maupun
  milik cabang lain.

### Ekspor

Tombol **Ekspor Excel (.xlsx)** dan **Ekspor CSV (.csv)** mengunduh proyeksi sesuai skenario,
horizon, frekuensi, dan cabang yang sedang dipilih. Tombol hanya tampil bagi pengguna dengan izin
`cash_flow_forecast_report.export`.

### Bertanya kepada Asisten AI

Asisten AI dapat meringkas proyeksi, misalnya: *"Bagaimana proyeksi kas 90 hari skenario
pesimis?"* Asisten hanya mengembalikan **angka agregat** (saldo awal, total kas masuk, total kas
keluar, saldo akhir, jumlah periode kekurangan kas, dan ringkasan enam periode pertama). Asisten
tidak menampilkan daftar transaksi, nama pelanggan atau pemasok, maupun data individu karyawan,
dan tetap mengikuti batas cabang Anda.

## Tips & Pemecahan Masalah

| Gejala | Penyebab umum | Solusi |
|---|---|---|
| Menu **Cash Flow Forecast** tidak muncul | Belum memiliki izin `cash_flow_forecast_report` | Minta administrator menambahkan izin pada peran Anda |
| Pilihan cabang tidak tampil | Akun terbatas pada satu cabang | Normal; proyeksi otomatis memakai cabang Anda |
| Banner kekurangan kas muncul terus | Saldo akhir di bawah batas kas minimum | Periksa tabel periode, percepat penagihan, atau tambahkan penyesuaian pendanaan |
| Saldo awal terasa terlalu kecil | Akun kas belum ditandai sebagai akun arus kas | Minta akuntan memeriksa pengaturan akun kas pada Bagan Akun |
| Item valas bernilai berbeda dari dokumen | Proyeksi memakai kurs komersial PSAK 10 terbaru | Periksa kurs pada menu Kurs & Mata Uang |
| Tombol ekspor tidak ada | Belum memiliki izin ekspor | Minta izin `cash_flow_forecast_report.export` |
