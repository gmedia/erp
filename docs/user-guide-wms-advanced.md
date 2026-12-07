# Panduan: WMS Lanjutan (Lot, Titik Pemesanan Ulang, Biaya Tambahan)

## Gambaran Umum

Panduan ini menjelaskan tiga kemampuan WMS lanjutan:

1. **Pelacakan Lot & Nomor Seri** — lot dengan tanggal kedaluwarsa (FIFO/FEFO), nomor seri per unit, dan pencarian barcode gudang.
2. **Titik Pemesanan Ulang & Peringatan Stok Rendah** — batas minimum stok per gudang dan produk, peringatan ATP (available-to-promise), serta pembuatan draf permintaan pembelian dalam satu klik.
3. **Biaya Tambahan (Landed Cost)** — biaya seperti angkut, bea masuk, asuransi, dan penanganan yang dialokasikan secara proporsional ke barang penerimaan, lalu dibagi antara persediaan dan beban pokok penjualan (HPP).

Fitur-fitur ini melengkapi modul Penerimaan Barang (GR), Persediaan, dan Jurnal. Semua nilai uang ditampilkan sesuai pengaturan regional perusahaan Anda.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Stock Monitor | `/stock-monitor` | Pantau stok, ATP, dan peringatan stok rendah |
| Reorder Points | `/reorder-points` | Atur batas minimum stok dan buat draf permintaan pembelian |
| Lots & Expiry | `/product-lots` | Lihat dan kelola lot, tanggal kedaluwarsa, dan status lot (dialog detail & ubah status) |
| Serial Numbers | `/product-serials` | Lihat dan kelola nomor seri per unit serta statusnya (dialog detail & ubah status) |
| Landed Costs | `/landed-costs` | Catat, posting, dan batalkan biaya tambahan |
| Penerimaan Barang | `/goods-receipts` | Sumber dokumen biaya tambahan (tautan "Landed Costs" per GR terkonfirmasi) |

Hak akses untuk setiap menu mengikuti permission pengguna. Jika menu tidak terlihat, minta administrator memberikan izin yang sesuai (lihat panduan *Hak Akses*).

---

## 1. Pelacakan Lot, Kedaluwarsa, dan Nomor Seri

### 1.1 Konsep

- **Lot** adalah kelompok barang dengan nomor batch, tanggal produksi, dan tanggal kedaluwarsa yang sama. Lot membantu penelusuran (traceability) jika ada barang bermasalah.
- **FIFO** (First In, First Out): barang yang masuk lebih dulu dikeluarkan lebih dulu.
- **FEFO** (First Expired, First Out): barang dengan tanggal kedaluwarsa paling dekat dikeluarkan lebih dulu. Metode ini cocok untuk barang yang memiliki masa simpan.
- **Nomor seri** dipakai untuk barang yang dilacak per unit (misalnya perangkat elektronik). Setiap unit memiliki nomor seri sendiri.

### 1.2 Status Lot

| Status | Arti |
|--------|------|
| Aktif (`active`) | Lot dapat dikeluarkan untuk transaksi |
| Karantina (`quarantine`) | Lot ditahan dan tidak dikeluarkan sampai diperiksa |
| Kedaluwarsa (`expired`) | Lot melewati tanggal kedaluwarsa |
| Habis (`depleted`) | Seluruh kuantitas lot sudah keluar |

### 1.3 Status Nomor Seri

| Status | Arti |
|--------|------|
| Tersedia (`in_stock`) | Unit ada di gudang |
| Dipesan (`reserved`) | Unit sudah dicadangkan untuk pesanan |
| Dikirim (`dispatched`) | Unit sudah keluar sebagai pengiriman |
| Diretur (`returned`) | Unit kembali dari pelanggan |
| Dihapus (`scrapped`) | Unit dimusnahkan atau dihapus dari persediaan |

### 1.4 Penggunaan

- Lot dan nomor seri dibuat saat barang diterima (GR) atau dari transaksi yang mencatat lot/seri.
- Sistem memilih lot sesuai metode FIFO atau FEFO yang dikonfigurasi untuk produk tersebut.
- Buka menu **Lots & Expiry** (`/product-lots`) untuk melihat daftar lot, kuantitas, dan tanggal kedaluwarsa. Tab **Expiring Soon** menampilkan lot yang mendekati kedaluwarsa. Gunakan aksi **Lihat** pada baris lot untuk membuka dialog penelusuran (riwayat pergerakan dari penerimaan hingga pengeluaran), dan aksi **Ubah** untuk mengubah data lot.
- Buka menu **Serial Numbers** (`/product-serials`) untuk melihat nomor seri per unit beserta statusnya. Gunakan aksi **Lihat** pada baris untuk membuka dialog penelusuran nomor seri, dan **Ubah** untuk mengubah data atau status nomor seri.
- Untuk pencarian cepat di gudang, gunakan tombol **Barcode Lookup** pada halaman Lots & Expiry atau Serial Numbers. Masukkan kode barcode, lalu sistem menampilkan produk, lot, atau nomor seri yang cocok dengan hak akses cabang Anda.

### 1.5 Hal yang Perlu Diperhatikan

- Lot yang berstatus **Karantina** tidak dapat dikeluarkan sampai statusnya diubah.
- Lot yang sudah **Kedaluwarsa** tidak boleh dikeluarkan untuk penjualan. Pengubahan atau penimpaan kedaluwarsa hanya dapat dilakukan oleh pengguna dengan izin khusus.
- Nomor seri yang sudah **Dikirim** atau **Dihapus** tidak dapat dikembalikan ke **Tersedia** tanpa proses retur atau koreksi.

---

## 2. Titik Pemesanan Ulang, Stok Rendah ATP & Draf PR 1-Klik

### 2.1 Konsep

- **Titik pemesanan ulang (reorder point)** adalah batas stok minimum per gudang dan produk. Saat stok tersedia (ATP) turun sampai atau di bawah batas ini, sistem memberi peringatan agar pembelian segera dilakukan.
- **ATP (Available-to-Promise)** adalah stok fisik dikurangi stok yang sudah dicadangkan untuk pesanan, sehingga menunjukkan jumlah yang benar-benar dapat dijanjikan ke pelanggan.

### 2.2 Halaman Titik Pemesanan Ulang (`/reorder-points`)

Halaman ini memiliki dua tab.

**Tab "Titik Pemesanan Ulang"** menampilkan daftar aturan per gudang dan produk.

| Kolom | Keterangan |
|-------|------------|
| Produk | Nama dan kode produk |
| Gudang | Gudang tempat aturan berlaku |
| Cabang | Cabang gudang (disembunyikan secara default) |
| Min Qty | Batas stok minimum |
| Max Qty | Batas stok maksimum (opsional, disembunyikan secara default) |
| Reorder Qty | Jumlah yang disarankan untuk dipesan ulang |
| Lead Time (hari) | Perkiraan waktu tunggu dari pemasok |
| Pemasok Utama | Pemasok yang diutamakan (disembunyikan secara default) |
| Aktif | Status aturan aktif atau nonaktif |

**Cara menambah aturan:**
1. Klik **Tambah**.
2. Pilih gudang dan produk.
3. Isi **Min Qty**, **Reorder Qty**, dan **Lead Time (hari)**. Isi **Max Qty** dan **Pemasok Utama** bila diperlukan.
4. Klik **Simpan**.

**Cara mengubah atau menghapus aturan:** gunakan menu baris (tombol titik tiga), lalu pilih **Ubah** atau **Hapus** sesuai hak akses Anda.

**Tab "Peringatan Stok Rendah"** menampilkan produk yang ATP-nya sama dengan atau di bawah batas minimum.

**Filter & pencarian:** gunakan kolom pencarian untuk mencari produk atau gudang, serta filter gudang dan cabang.

### 2.3 Membuat Draf Permintaan Pembelian (PR) 1-Klik

1. Buka tab **Peringatan Stok Rendah**.
2. Centang produk yang ingin dipesan ulang. Jumlah item terpilih ditampilkan di atas tabel.
3. Klik **Buat Draf PR**.
4. Sistem membuat **Permintaan Pembelian (PR) berstatus draf** berdasarkan Reorder Qty dan pemasok utama setiap produk.
5. Buka modul **Permintaan Pembelian** untuk memeriksa, mengubah, dan mengajukan draf tersebut.

Catatan:
- Draf PR belum mengikat pembelian. Dokumen tetap perlu diperiksa dan diajukan sesuai alur persetujuan.
- Produk tanpa pemasok utama tetap dapat dibuatkan draf, tetapi pemasok perlu dipilih sebelum PR diajukan.

### 2.4 Pemantauan di Stock Monitor (`/stock-monitor`)

Halaman **Stock Monitor** menampilkan stok per gudang, termasuk ATP. Gunakan halaman ini untuk melihat kondisi stok sebelum membuat keputusan pembelian.

---

## 3. Biaya Tambahan (Landed Cost)

### 3.1 Konsep

Biaya tambahan adalah biaya yang timbul setelah barang dibeli, seperti:

- **Angkut** (freight)
- **Bea Masuk** (customs)
- **Asuransi** (insurance)
- **Penanganan** (handling)
- **Lainnya** (other)

Biaya ini ditambahkan ke harga pokok barang agar nilai persediaan mencerminkan biaya sebenarnya. Setelah diposting, sistem:

1. Mengalokasikan biaya ke setiap item penerimaan barang (GR) secara proporsional.
2. Menambah nilai **persediaan** (akun 11300) untuk bagian yang masih tersimpan di gudang.
3. Membebankan bagian yang sudah terjual ke **beban pokok penjualan / HPP** (akun 51000).
4. Menghitung **perubahan harga satuan** (unit cost delta) untuk setiap item.

### 3.2 Metode Alokasi

| Metode | Dasar pembagian |
|--------|-----------------|
| Berdasarkan nilai (`value`) | Proporsional terhadap nilai barang |
| Berdasarkan kuantitas (`quantity`) | Proporsional terhadap jumlah barang |
| Sama rata per barang (`equal`) | Sama besar untuk setiap item GR |

Pilih metode yang paling sesuai dengan sifat biaya. Contoh: angkut biasanya dialokasikan berdasarkan kuantitas atau berat; bea masuk biasanya berdasarkan nilai.

### 3.3 Status Dokumen

| Status | Arti | Yang bisa dilakukan |
|--------|------|---------------------|
| Draf (`draft`) | Belum diposting, belum berpengaruh ke persediaan | Ubah, hapus, posting |
| Diposting (`posted`) | Sudah dialokasikan dan dijurnal | Batalkan posting (jurnal pembalik) |
| Dibatalkan (`cancelled`) | Posting dibatalkan dengan jurnal pembalik | Lihat riwayat |

### 3.4 Membuat Biaya Tambahan

Buka **Landed Costs** (`/landed-costs`), lalu klik **Tambah Biaya Tambahan**.

**Cara paling cepat:** buka **Penerimaan Barang** (`/goods-receipts`), pilih GR yang sudah **Dikonfirmasi**, lalu pilih tautan **Landed Costs** di menu baris. Halaman biaya tambahan akan terbuka dengan GR tersebut sudah terisi.

**Bagian header:**

| Field | Keterangan |
|-------|------------|
| Cabang | Cabang tempat GR berada. Tidak dapat diubah setelah disimpan. |
| Penerimaan Barang | GR yang berstatus **Dikonfirmasi**. Tidak dapat diubah setelah disimpan. |
| Tanggal Biaya | Tanggal biaya tercatat |
| Metode Alokasi | Berdasarkan nilai, kuantitas, atau sama rata |
| Mata Uang | Default **IDR**. Pilih mata uang asing bila biaya dibayar dalam valuta lain. |
| Kurs (ke IDR) | Hanya muncul bila mata uang bukan IDR. Isi dengan kurs terhadap IDR. Untuk IDR, kurs otomatis 1. |
| Catatan | Keterangan tambahan (opsional) |

**Baris biaya:** klik **Tambah baris biaya** untuk setiap komponen biaya.

| Field | Keterangan |
|-------|------------|
| Jenis Biaya | Angkut, Bea Masuk, Asuransi, Penanganan, atau Lainnya |
| Keterangan | Uraian singkat biaya |
| Pemasok | Pemasok biaya (opsional) |
| Tagihan Pemasok | Tagihan pemasok terkait (opsional) |
| Akun Kredit | Akun lawan jurnal (wajib). Pilih akun yang aktif dan dapat diposting. |
| Nominal | Jumlah biaya dalam mata uang baris (dua desimal) |

Total biaya ditampilkan secara real-time di bagian bawah. Bila mata uang asing, total dalam IDR ikut ditampilkan sesuai kurs.

Klik **Simpan** untuk menyimpan sebagai draf. Dokumen draf belum memengaruhi persediaan.

### 3.5 Mengubah dan Menghapus Draf

- Hanya dokumen **Draf** yang dapat diubah atau dihapus.
- Saat mengubah, **Cabang** dan **Penerimaan Barang** tidak dapat diganti. Jika GR yang salah, hapus draf ini lalu buat baru.

### 3.6 Posting

1. Pada baris dokumen berstatus **Draf**, pilih **Posting** (atau gunakan tombol **Posting** pada dialog detail).
2. Konfirmasi di dialog yang muncul.
3. Sistem mengalokasikan biaya ke item GR, membuat jurnal, dan mengubah status menjadi **Diposting**.

Posting hanya dapat dilakukan jika GR terkait masih **Dikonfirmasi** dan memiliki item yang dapat dialokasikan. Jika tidak, sistem menampilkan pesan kesalahan dan dokumen tetap draf.

### 3.7 Detail & Rincian Alokasi

Klik **Lihat Detail** pada baris dokumen. Dialog detail menampilkan:

- **Header:** nomor biaya, GR terkait, tanggal, metode, mata uang dan kurs, total biaya, total dalam IDR, dan status.
- **Baris Biaya:** rincian setiap komponen biaya.
- **Rincian Alokasi** (untuk dokumen yang sudah diposting):

| Kolom | Keterangan |
|-------|------------|
| Qty Asal | Jumlah barang pada GR saat diterima |
| Sisa Qty Saat Posting | Sisa stok barang saat biaya diposting |
| Nilai Alokasi | Bagian biaya yang dibebankan ke item tersebut |
| Masuk Persediaan | Bagian yang masuk ke persediaan (akun 11300) |
| Masuk HPP | Bagian yang masuk ke beban pokok penjualan (akun 51000) |
| Perubahan Harga Satuan | Kenaikan harga satuan akibat biaya tambahan |

### 3.8 Pembatalan Posting (Jurnal Pembalik)

Dokumen yang sudah **Diposting** tidak dihapus. Untuk membatalkannya:

1. Pada baris dokumen, pilih **Batalkan Posting** (atau tombol pada dialog detail).
2. Konfirmasi di dialog yang muncul.
3. Sistem membuat **jurnal pembalik** dan membatalkan alokasi. Status dokumen menjadi **Dibatalkan**.

Jurnal pembalik tidak menghapus jejak transaksi awal, sehingga riwayat pembukuan tetap utuh. Setelah dibatalkan, Anda dapat membuat biaya tambahan baru yang benar.

### 3.9 Hak Akses

| Aksi | Izin yang dibutuhkan |
|------|----------------------|
| Melihat daftar dan detail | `landed_cost` |
| Membuat | `landed_cost.create` |
| Mengubah draf | `landed_cost.edit` |
| Menghapus draf | `landed_cost.delete` |
| Posting dan batalkan posting | `landed_cost.post` |

---

## 4. Alur Kerja yang Disarankan

1. **Terima barang** di Penerimaan Barang dan konfirmasi GR.
2. **Catat biaya tambahan** dari tautan GR (draf).
3. **Periksa** baris biaya, metode alokasi, dan kurs.
4. **Posting** biaya tambahan setelah yakin.
5. **Periksa rincian alokasi** di dialog detail, lalu cek nilai persediaan di laporan.
6. Pantau **Stock Monitor** dan **Reorder Points** agar pembelian ulang dilakukan tepat waktu.

## 5. Pemecahan Masalah

| Gejala | Penyebab umum | Tindakan |
|--------|---------------|----------|
| Tautan Landed Costs tidak muncul di GR | GR belum berstatus Dikonfirmasi atau izin belum ada | Konfirmasi GR dan periksa izin `landed_cost` |
| Tidak bisa memilih GR | GR berada di cabang lain atau belum dikonfirmasi | Pilih GR yang Dikonfirmasi pada cabang Anda |
| Posting ditolak | GR tidak memiliki item yang dapat dialokasikan, atau GR belum dikonfirmasi | Periksa GR terkait |
| Kurs ditolak | Kurs bernilai 0 atau IDR bukan 1 | Isi kurs lebih dari 0; untuk IDR gunakan 1 |
| Tombol Ubah/Hapus tidak tampil | Dokumen sudah diposting atau izin tidak tersedia | Gunakan Batalkan Posting bila perlu, atau periksa izin |
| Draf PR tidak terbuat | Tidak ada baris yang dicentang | Centang minimal satu produk pada tab Peringatan Stok Rendah |
