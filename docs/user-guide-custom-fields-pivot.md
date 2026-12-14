# Panduan: Field Kustom & Pivot Builder

## Gambaran Umum

Panduan ini mencakup dua fitur Track 6A:

- **Field kustom** menambahkan kolom isian sendiri pada entitas tertentu (misalnya NPWP pada pelanggan, atau kondisi fisik pada aset) tanpa mengubah kode aplikasi. Setiap field memiliki tipe, aturan validasi, dan urutan tampil.
- **Pivot Builder** membuat laporan ringkasan (pivot) ad-hoc dari dataset yang sudah ditentukan: pilih baris, kolom, metrik, dan rentang tanggal, lalu lihat pratinjau atau unduh ke Excel.

Field kustom selalu terikat pada **perusahaan aktif**. Definisi, nilai, dan hasil pivot milik perusahaan lain tidak pernah tampil atau ikut terhitung.

---

## Akses & Izin

| Izin | Fungsi |
|------|--------|
| `custom_field` | Membuka halaman Field Kustom dan melihat daftar definisi |
| `custom_field.definition.create` | Membuat definisi baru dan mengimpor definisi dari Excel |
| `custom_field.definition.edit` | Mengubah label, opsi, validasi, dan status aktif definisi |
| `custom_field.definition.delete` | Menghapus definisi yang belum memiliki nilai |
| `custom_field.value.view` | Melihat nilai field kustom pada record (form, daftar, ekspor) |
| `custom_field.value.edit` | Mengisi nilai field kustom dan mengimpor nilai dari Excel |
| `pivot_report` | Membuka Pivot Builder dan melihat dataset |
| `pivot_report.create` | Menyimpan definisi laporan pivot baru |
| `pivot_report.edit` | Mengubah definisi laporan pivot tersimpan |
| `pivot_report.delete` | Menghapus definisi laporan pivot tersimpan |
| `pivot_report.run` | Menjalankan pratinjau dan mengekspor hasil pivot ke Excel |

Pengguna tanpa izin `custom_field` tidak melihat bagian field kustom sama sekali. Pengguna tanpa `pivot_report.run` dapat membuka builder tetapi tidak bisa menjalankan atau mengekspor pivot.

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Custom Fields | `/settings/custom-fields` | Kelola definisi field kustom |
| Pivot Builder | `/reports/pivot-builder` | Susun dan jalankan laporan pivot |

---

## 1. Definisi Field Kustom

### 1.1 Entitas yang Didukung

Field kustom hanya dapat dipasang pada entitas berikut (daftar tertutup):

| Kode Entitas | Nama di Aplikasi |
|--------------|------------------|
| `customers` | Pelanggan |
| `suppliers` | Pemasok |
| `products` | Produk |
| `employees` | Karyawan |
| `assets` | Aset |
| `goods_receipts` | Penerimaan Barang |
| `delivery_orders` | Surat Jalan |
| `purchase_orders` | Pesanan Pembelian |
| `sales_orders` | Pesanan Penjualan |

### 1.2 Tipe Field

| Tipe | Isi | Opsi/Validasi yang Tersedia |
|------|-----|-----------------------------|
| `text` | Teks bebas | `min_length`, `max_length` |
| `number` | Bilangan bulat | `min`, `max` |
| `decimal` | Bilangan desimal (presisi tetap, dihitung dengan BCMath) | `min`, `max`, `decimal_places` |
| `date` | Tanggal (format `YYYY-MM-DD`) | `min_date`, `max_date` |
| `boolean` | Ya / Tidak | - |
| `select` | Pilihan dari daftar opsi | Wajib `options.values` (minimal satu) |
| `relation` | Referensi ke record entitas lain | Wajib `options.entity` dari daftar entitas di atas |

### 1.3 Membuat Definisi Baru

1. Buka `/settings/custom-fields` dan klik **Buat field**.
2. Pilih **Modul** (entitas), lalu isi **Label** (nama yang tampil di form dan daftar).
3. Isi **Kode** (lihat aturan kode di bawah).
4. Pilih **Tipe**. Untuk *Pilihan (opsi)*, tambahkan opsi lewat **Tambah opsi**. Untuk *Relasi ke data*, pilih **Modul terkait**.
5. Isi batas yang sesuai tipe (mis. *Panjang maksimum*, *Nilai minimum*, *Jumlah desimal*, *Tanggal paling awal*).
6. Centang **Wajib diisi** bila nilai tidak boleh kosong.
7. Biarkan **Aktif** tercentang agar field langsung tampil. Simpan dengan **Buat field**.

**Aturan kode:** huruf kecil, diawali huruf, hanya huruf/angka/garis bawah, panjang 2 sampai 60 karakter. Contoh: `npwp_pelanggan`, `kondisi_fisik`. Kode tidak bisa diubah setelah disimpan. Kode harus unik per entitas dalam satu perusahaan; entitas yang berbeda boleh memakai kode yang sama.

### 1.4 Mengubah dan Menonaktifkan

- **Ubah** label, opsi, validasi, atau urutan tampil dari menu aksi baris.
- **Nonaktifkan** (hilangkan centang **Aktif**) bila field tidak lagi dipakai. Field nonaktif tidak tampil di form, tetapi nilai lama tetap tersimpan dan bisa diaktifkan kembali.

### 1.5 Menghapus

Definisi hanya bisa dihapus bila **belum memiliki nilai** pada satu record pun. Bila masih ada nilai, sistem menolak dengan pesan *field ini masih memiliki nilai*. Solusinya: nonaktifkan field, atau hapus nilainya dulu lewat form record.

---

## 2. Validasi Nilai

Setiap nilai diperiksa sesuai tipe dan aturannya sebelum disimpan. Bila satu nilai gagal, **seluruh** perubahan pada record itu dibatalkan (tidak ada nilai yang tersimpan sebagian).

| Situasi | Pesan |
|---------|-------|
| Field wajib kosong | Field kustom ini wajib diisi. |
| Teks melebihi batas | Nilai maksimal :max karakter. |
| Teks kurang dari batas minimum | Nilai minimal :min karakter. |
| Angka berisi desimal (tipe `number`) | Nilai harus berupa bilangan bulat. |
| Desimal melebihi jumlah angka di belakang koma | Nilai maksimal :scale angka di belakang koma. |
| Tanggal tidak sesuai format | Nilai harus berupa tanggal yang valid (YYYY-MM-DD). |
| Tanggal di luar rentang | Tanggal di luar rentang yang diizinkan. |
| Nilai pilihan tidak ada di daftar | Nilai harus salah satu opsi yang sudah ditentukan. |
| Field tidak tersedia untuk record | Field kustom ini tidak tersedia untuk data ini. |

**Tips:** untuk `decimal`, kirim angka sebagai teks (mis. `"12.50"`), bukan angka desimal JSON. Ini menjaga presisi uang.

---

## 3. Form, Daftar, dan Filter

### 3.1 Mengisi di Form

Pada form entitas yang didukung (Pelanggan, Pemasok, Produk, Karyawan, Aset, dan dokumen terkait), field kustom aktif tampil sebagai input tambahan di bagian bawah form. Isi seperti biasa lalu simpan. Field yang kosong dan tidak wajib tidak mengubah nilai yang sudah ada.

### 3.2 Kolom di Daftar

Field kustom yang sudah dikonfigurasi tampil sebagai kolom tambahan di tabel daftar entitas. Kolom hanya menampilkan nilai; saat ini belum ada filter khusus untuk field kustom, jadi gunakan pencarian dan filter bawaan daftar. Kolom tampil hanya bila akun memiliki `custom_field.value.view`.

---

## 4. Ekspor & Impor

### 4.1 Ekspor Definisi

Di halaman Field Kustom, klik **Ekspor Excel** untuk mengunduh definisi perusahaan aktif. Berkas hanya memuat definisi perusahaan Anda.

### 4.2 Impor Definisi

1. Klik **Impor Excel** di halaman Field Kustom (memerlukan `custom_field.definition.create`).
2. Unggah berkas Excel dengan kolom sesuai hasil ekspor. Berkas diunggah bertahap lewat chunk upload.
3. Setelah selesai, sistem menampilkan jumlah **dibuat**, **diperbarui**, dan baris **gagal** beserta alasannya.

Impor bersifat idempoten: baris dengan entitas dan kode yang sama **diperbarui**, bukan digandakan. Baris yang tidak valid dilaporkan tanpa menggagalkan baris lain.

### 4.3 Ekspor & Impor Nilai

Nilai field kustom diekspor dan diimpor lewat endpoint `custom-field-values` (ekspor memakai izin `custom_field.value.view`, impor memakai `custom_field.value.edit`). Hanya record yang terlihat oleh Anda yang ikut diekspor.

Setiap baris impor nilai wajib menyebut entitas, ID record, kode field, dan nilai. Record di cabang yang tidak Anda akses ditolak dengan pesan yang sama seperti record yang tidak ada (tidak ada informasi keberadaan yang bocor).

### 4.4 Batas Baris

Satu berkas impor dibatasi maksimal **2.000 baris**. Berkas yang melebihinya ditolak sebelum diproses (`Berkas melebihi batas baris impor. Pecah menjadi beberapa berkas.`). Pecah berkas menjadi beberapa bagian bila perlu.

---

## 5. Pivot Builder

### 5.1 Membuka Pivot Builder

Buka `/reports/pivot-builder`. Halaman terdiri dari tiga bagian: pilih **dataset**, atur **dimensi** dan **metrik**, lalu lihat **pratinjau**.

### 5.2 Dataset

Dataset adalah sumber data yang sudah ditentukan. Dataset yang tersedia:

| Dataset | Isi |
|---------|-----|
| Sales Orders (Pesanan Penjualan) | Pesanan penjualan per status, pelanggan, dan cabang |
| Purchase Orders (Pesanan Pembelian) | Pesanan pembelian per status dan pemasok |
| Stock Movements (Pergerakan Stok) | Mutasi stok per produk dan gudang |
| Journal Entries (Jurnal) | Entri jurnal per akun dan periode |

Dataset yang tidak ada di daftar tidak dapat dipilih. Nama dataset di layar mengikuti label aplikasi.

### 5.3 Membuat Pivot

1. Pilih **Dataset** dan isi **Tanggal dari** serta **Tanggal sampai** (rentang maksimal **366 hari**; tanggal akhir tidak boleh sebelum tanggal awal).
2. Atur **Baris** (maksimal **3** dimensi, lewat **Tambah dimensi**).
3. Atur **Kolom** (maksimal **2** dimensi), opsional.
4. Atur **Metrik** (antara 1 dan **5**, lewat **Tambah metrik**): jumlah baris (`Count`) atau total kolom numerik (`Sum`).
5. Tambah **Filter** bila perlu (maksimal **5**, lewat **Tambah filter**). Filter dicocokkan persis.
6. Klik **Pratinjau**. Tabel hasil dan **Total** tampil di panel pratinjau.

Hasil dihitung dengan presisi desimal (BCMath), sehingga total uang tidak kehilangan digit akibat pembulatan float.

### 5.4 Menyimpan dan Membagikan Definisi

Isi **Nama definisi**, lalu klik **Simpan definisi**. Nama harus unik dalam satu perusahaan. Centang **Bagikan ke pengguna perusahaan** bila definisi ingin terlihat oleh pengguna lain di perusahaan yang sama. Definisi tersimpan dimuat kembali lewat **Definisi tersimpan**. Mengubah atau menghapus definisi memerlukan `pivot_report.edit` atau `pivot_report.delete`.

### 5.5 Ekspor ke Excel

Klik **Ekspor Excel** untuk mengunduh hasil pivot yang sama dengan pratinjau. Ekspor memakai batas sel dan izin yang sama dengan pratinjau. Bila hasil melebihi batas sel, sistem menolak dengan pesan *Hasil pivot terlalu banyak sel. Kurangi dimensi baris atau kolom.*: persempit rentang tanggal atau kurangi dimensi.

---

## 6. Batas & Keamanan

| Batas | Nilai |
|-------|-------|
| Rentang tanggal pivot | Maksimal 366 hari |
| Dimensi baris | Maksimal 3 |
| Dimensi kolom | Maksimal 2 |
| Metrik | Maksimal 5 |
| Filter | Maksimal 5 |
| Hasil pivot (jumlah sel) | Maksimal 5.000 sel |
| Opsi per field `select` | Maksimal 100 opsi |
| Baris per berkas impor | Maksimal 2.000 baris |

- Perusahaan selalu diambil dari perusahaan aktif, bukan dari isi permintaan. Data perusahaan lain tidak pernah terhitung.
- Pengguna yang hanya memiliki satu cabang hanya melihat data cabangnya, walaupun mengirim ID cabang lain.
- Record atau definisi milik perusahaan lain selalu tampil seolah tidak ada (404).

---

## FAQ & Tips

**Kenapa field kustom saya tidak tampil di form?**
Pastikan field berstatus **Aktif** dan entitasnya benar. Periksa juga apakah akun Anda memiliki `custom_field.value.view` (untuk melihat) atau `custom_field.value.edit` (untuk mengisi).

**Kenapa saya tidak bisa menghapus definisi?**
Definisi masih memiliki nilai. Pesan yang tampil: *Field kustom ini masih memiliki nilai dan tidak dapat dihapus. Hapus nilainya terlebih dahulu.* Nonaktifkan field bila ingin menyembunyikannya tanpa menghapus data.

**Apakah mengubah label mengubah nilai yang sudah ada?**
Tidak. Label hanya teks tampilan. Nilai tersimpan dengan kode field, sehingga tetap aman.

**Kenapa pivot saya ditolak dengan pesan dimensi tidak dikenal?**
Dimensi atau metrik tersebut tidak tersedia pada dataset yang dipilih. Pilih dimensi dari daftar yang muncul di builder.

**Kenapa ekspor pivot gagal dengan pesan batas sel?**
Hasil terlalu besar. Persempit rentang tanggal, atau kurangi dimensi kolom.

---

## Pemecahan Masalah

| Gejala | Penyebab Umum | Solusi |
|--------|---------------|--------|
| Halaman Field Kustom tidak bisa dibuka | Akun tidak punya `custom_field` | Minta admin menambahkan izin |
| Tombol Tambah tidak muncul | Tidak ada `custom_field.definition.create` | Minta admin menambahkan izin |
| Nilai tidak tersimpan (422) | Nilai melanggar tipe atau aturan validasi | Periksa pesan di bawah field, perbaiki nilai |
| Kode field ditolak | Kode mengandung huruf besar, spasi, atau tanda hubung | Gunakan huruf kecil dan garis bawah |
| Impor membuat baris gagal | Kode entitas/field salah atau opsi tidak ada | Periksa kolom "alasan" pada ringkasan impor |
| Pivot tidak bisa dijalankan | Tidak ada `pivot_report.run` | Minta admin menambahkan izin |
| Data pivot kosong | Rentang tanggal tidak mencakup transaksi, atau cabang Anda tidak punya data | Perluas rentang tanggal; periksa cabang |
| Ekspor pivot ditolak | Hasil melebihi batas sel | Persempit rentang tanggal atau kurangi dimensi kolom |
