# Panduan Pengguna: Order-to-Cash (O2C) Penjualan

Panduan ini menjelaskan alur penjualan dari harga produk sampai retur dan nota kredit. Urutan kerjanya:

1. Harga produk (Product Prices V2)
2. Nomor dokumen (Document Sequences)
3. Penawaran penjualan (Sales Quotations)
4. Pesanan penjualan dan penagihan milestone (Sales Orders)
5. Surat jalan dan kliring antar cabang (Delivery Orders)
6. Retur penjualan, nota kredit, dan nota retur (Sales Returns)

Pada panduan ini, nama perusahaan yang dipakai untuk ilustrasi adalah `PT Nusantara Sejahtera` dengan domain `example.com`. Nama perusahaan dan logo pada sistem Anda diatur di **Pengaturan**.

---

## 1. Harga Produk (Product Price)

Menu: **Master Data > Product Price**. API: `GET /api/product-prices`, `GET /api/product-prices/resolve`.

- Harga produk berlaku dalam rentang tanggal (`effective_from` dan `effective_until`). Sistem menolak rentang yang tanggal akhirnya lebih awal dari tanggal awal.
- Saat memuat harga, sistem mencari harga yang berlaku berdasarkan produk, kategori pelanggan, cabang, dan tanggal transaksi.
- Harga dan jumlah minimum selalu diisi per satuan stok. Lihat **Menjual dalam satuan tambahan** untuk penjualan per dus.

### Impor Harga Produk

Tombol **Impor** menambah banyak harga sekaligus dari berkas Excel (.xlsx) atau CSV, maksimal 10 MB. Tombol ini memerlukan izin `product_price.create`.

1. Klik **Impor**, lalu **Unduh Templat**
2. Isi templat mulai baris 2, satu harga per baris. Jangan mengubah judul kolom
3. Pilih berkas, lalu klik **Impor**
4. Periksa ringkasan. Baris yang bermasalah tidak disimpan dan ditampilkan dengan nomor baris Excel serta alasannya

| Kolom | Wajib | Isi |
|-------|-------|-----|
| product_code | Ya | Kode produk di perusahaan ini atau produk bersama |
| customer_category | Tidak | Nama kategori pelanggan, sama persis dengan yang terdaftar. Kosong berarti semua kategori |
| branch | Tidak | Nama cabang di perusahaan ini. Kosong berarti semua cabang |
| price | Ya | Harga dalam rupiah, lebih dari 0 |
| min_qty | Tidak | Jumlah minimum. Kosong berarti 1 |
| priority | Tidak | Bilangan bulat mulai 0; angka lebih besar didahulukan. Kosong berarti 0 |
| effective_from | Ya | Tanggal mulai, sel tanggal Excel atau teks `YYYY-MM-DD` |
| effective_until | Tidak | Tanggal akhir, tidak boleh sebelum tanggal mulai. Kosong berarti tanpa batas |
| is_tax_inclusive | Tidak | `yes` atau `no`. Kosong berarti `no` |
| is_active | Tidak | `yes` atau `no`. Kosong berarti `yes` |

- Impor hanya menambah harga baru di perusahaan yang sedang aktif. Harga dengan produk, kategori, cabang, jumlah minimum, prioritas, dan tanggal mulai yang sama dengan harga yang sudah ada dilaporkan sebagai galat dan tidak menimpa harga lama.
- Pengguna yang dibatasi ke satu cabang wajib mengisi `branch` dengan cabangnya sendiri.
- Setelah memperbaiki baris yang ditolak, berkas yang sama boleh diimpor lagi. Baris yang sudah masuk dilaporkan sebagai duplikat dan tidak digandakan.
- Tulis angka tanpa `Rp` dan tanpa pemisah ribuan, mis. `52500`. Rumus Excel tidak dihitung; tempel hasilnya sebagai nilai.
- Hanya sheet pertama yang dibaca.

## 2. Nomor Dokumen (Document Sequence)

Menu: **Master Data > Document Sequence**.

- Setiap jenis dokumen (penawaran, pesanan, surat jalan, retur, nota kredit, faktur) memiliki format nomor sendiri.
- Nomor dibuat otomatis saat dokumen disimpan sebagai draft atau dikonfirmasi, sesuai jenis dokumennya.
- Format yang sudah dipakai sebaiknya tidak diubah di tengah periode, supaya urutan nomor tetap rapi.
- Bila beberapa perusahaan memakai awalan dan format yang sama, nomor berikutnya melanjutkan dari nomor tertinggi di semua perusahaan. Akibatnya urutan nomor di satu perusahaan bisa melompat. Pakai awalan yang berbeda untuk tiap perusahaan bila urutannya harus berurutan.

## 3. Penawaran Penjualan (Sales Quotation)

Menu: **Penjualan > Penawaran Penjualan**.

1. Pilih pelanggan dan cabang, lalu tambahkan baris produk atau jasa.
2. Simpan sebagai draft. Penawaran dapat diajukan persetujuan. Penawaran yang sudah disetujui dan diterima pelanggan dapat dikonversi menjadi pesanan penjualan.
3. Penawaran tidak mengubah stok maupun piutang. Stok dan piutang baru berubah pada pesanan, surat jalan, dan faktur.

## 4. Pesanan Penjualan dan Milestone Billing (Sales Order)

Menu: **Penjualan > Pesanan Penjualan**.

- Pesanan dapat berisi **barang stok** (dikirim lewat surat jalan) dan **jasa non-stok** (tidak membutuhkan surat jalan).
- Pesanan jasa yang ditagih bertahap memakai **Milestone Billing**: setiap termin punya nilai dan tanggal sendiri.
- Faktur dapat dibuat dari pesanan yang:
    - sudah memiliki surat jalan (faktur dibuat dari kuantitas yang sudah dikirim), atau
    - hanya berisi item jasa. Untuk pesanan jasa, sistem menanyakan konfirmasi **"Buat faktur untuk item jasa?"** sebelum membuat faktur.
- Faktur yang sudah terbit tidak dapat diubah. Koreksi dilakukan lewat nota kredit.

### Menjual dalam satuan tambahan

Bila produk punya satuan tambahan, misalnya 1 dus = 24 botol, pilih satuannya di kolom **Unit** saat menambah item
penawaran atau pesanan. Pilihan yang muncul hanya satuan milik produk itu. Satuan tambahan didaftarkan di menu **Produk**.

- Jumlah dan harga di penawaran, pesanan, surat jalan, faktur, dan retur memakai satuan yang dipilih.
- Stok memakai satuan stok. Menjual 3 dus isi 24 memesan 72 botol, dan 72 botol keluar saat surat jalan dikirim.
- Harga otomatis dihitung dari harga per satuan stok. Contoh: harga Rp4.000 per botol menjadi Rp96.000 per dus. Jumlah
  minimum di daftar harga dibandingkan dengan jumlah botolnya, jadi 3 dus memenuhi harga grosir minimal 50 botol.
- Harga yang Anda ketik sendiri berlaku per satuan yang dipilih dan tidak diubah saat satuannya diganti.
- Penawaran dan pesanan menyimpan isi satuan saat disimpan. Mengubah isi di data produk tidak mengubah dokumen yang ada,
  termasuk draf yang disimpan ulang. Isi terbaru baru dipakai bila satuan atau harga barisnya ikut berubah.

### Menerima pesanan melebihi stok

Biasanya pesanan yang melebihi stok tersedia tidak bisa dikonfirmasi. Bila administrator menyalakan **Terima pesanan melebihi
stok** di **Pengaturan Admin > Penjualan**, pesanan itu tetap bisa dikonfirmasi: stok yang ada dipesankan, sisanya dicatat
sebagai kekurangan.

Contoh dengan stok 10 dan pesanan 25:

| Kejadian | Dipesankan | Kurang |
|---|---|---|
| Pesanan dikonfirmasi | 10 | 15 |
| Barang masuk 8 | 18 | 7 |
| Barang masuk 20 | 25 | 0 |

Setelah itu masih ada 13 yang bisa dijual ke pelanggan lain.

- Kekurangan tampil di detail pesanan, kolom **Kurang**, dalam satuan pesanan. Kolom ini hanya muncul bila ada yang kurang.
- Kekurangan terisi otomatis saat stok tersedia lagi, misalnya dari penerimaan barang, retur, hasil produksi, transfer, atau
  pesanan lain yang dibatalkan. Biasanya selesai dalam hitungan detik.
- Pesanan yang paling lama dikonfirmasi diisi lebih dulu, untuk gudang dan perusahaan yang sama.
- Anda bisa mengirim bagian yang sudah dipesankan lewat surat jalan. Surat jalan dan wave picking ditolak bila jumlahnya
  mengambil barang yang sudah dipesankan untuk pesanan lain.
- Kirim semua barang sebelum membuat faktur. Pesanan yang sudah ditagih sebagian tidak bisa dibuatkan surat jalan lagi.
- Bila pengaturannya dimatikan, pesanan baru kembali ditolak, sedangkan kekurangan yang sudah ada tetap diisi.

### Unduh PDF dan cetak penawaran atau pesanan

Buka detail penawaran atau pesanan lewat aksi **Lihat**, lalu klik **Unduh PDF** untuk menyimpan berkas, atau **Cetak** untuk membuka PDF di tab baru dan mencetaknya dari penampil PDF browser. Izinkan pop-up bila browser memblokirnya.

- Kop dokumen memakai nama, logo, dan NPWP perusahaan penerbit. Bila logo belum diunggah, tampil inisial perusahaan.
- Alamat, telepon, dan email di **Pengaturan** hanya dipakai untuk perusahaan default. Perusahaan lain memakai alamat pajak cabangnya.
- Bahasa dokumen mengikuti bahasa tampilan Anda saat itu.
- Bila harga baris sudah termasuk pajak, kolom pajak diberi tanda **termasuk** dan nilainya ditulis di bawah total akhir, bukan ditambahkan lagi.

### Kirim penawaran lewat email

Tombol **Kirim Email** di detail penawaran tampil bila Anda memegang izin `sales_quotation.edit`.

1. Periksa **Email penerima**. Kolom ini terisi dari email pelanggan bila ada, dan bisa diganti.
2. Isi **CC**, **Subjek**, dan **Pesan** bila perlu. CC menerima paling banyak 5 alamat, dipisahkan koma. Subjek dan pesan yang kosong memakai teks standar.
3. Klik **Kirim Email**. PDF yang sama dengan **Unduh PDF** dilampirkan otomatis.

- Status penawaran tidak berubah setelah email terkirim. Penawaran berstatus **Draf** tetap bisa dikirim, dan PDF-nya menampilkan status tersebut.
- Penerima dan nomor dokumen dicatat di **Audit Log**. Isi pesan tidak dicatat.
- Batasnya 10 email per menit untuk setiap pengguna.
- Bila muncul pesan bahwa email keluar belum diatur, minta administrator mengisi SMTP di **Pengaturan**.

## 5. Surat Jalan (Delivery Order)

Menu: **Penjualan > Surat Jalan**.

1. Pilih pesanan penjualan. Baris barang stok dimuat otomatis dengan sisa yang belum dikirim.
2. Isi kuantitas kirim, gudang, dan data pengiriman (sopir, nomor kendaraan, nomor resi bila ada). Kuantitas memakai
   satuan di pesanan, misalnya dus.
3. Klik **Kirim** (dispatch) untuk mengeluarkan stok dan memposting HPP (COGS).
4. Tandai **Terkirim** setelah barang diterima pelanggan.

**Kliring antar cabang (`1999-IBC`).** Bila gudang asal dan cabang pesanan berbeda, sistem menambahkan baris penyeimbang akun kliring `1999-IBC` per cabang pada jurnal HPP. Akun ini otomatis mengosongkan dirinya saat kedua cabang sudah mencatat sisi masing-masing. Pengguna tidak perlu membuat jurnal kliring secara manual.

Pembatalan surat jalan yang sudah dikirim membalik stok dan jurnal HPP-nya.

Kolom **Harga Satuan** di detail surat jalan adalah harga pokok per satuan stok. Untuk baris 3 dus isi 24 dengan
harga pokok Rp2.500 per botol, HPP-nya 72 x Rp2.500 = Rp180.000.

### Unduh PDF dan cetak surat jalan

Buka detail surat jalan lewat aksi **Lihat**, lalu klik **Unduh PDF** atau **Cetak**. PDF memuat alamat kirim, sopir, nomor kendaraan, nomor resi, kuantitas dipesan dan dikirim, serta tempat tanda tangan penerima. Biaya satuan dan HPP tidak pernah dicetak, jadi dokumen aman dibawa sopir dan diserahkan ke pelanggan.

## 6. Retur Penjualan, Nota Kredit, dan Nota Retur (Sales Return)

Menu: **Penjualan > Retur Penjualan**. Retur hanya dapat dibuat dari surat jalan yang berstatus **dikirim** atau **terkirim**.

### Membuat retur

1. Klik **Tambah**, pilih surat jalan. Baris barang dimuat dengan kolom **Dapat diretur** (kuantitas terkirim dikurangi retur yang masih aktif).
2. Isi kuantitas retur untuk setiap baris, harga satuan, alasan, dan tanggal retur.
3. Simpan sebagai draft. Draft dapat diubah atau dihapus.

Sistem menolak kuantitas retur yang melebihi sisa yang dapat diretur. Retur yang masih draft ikut mengurangi sisa, sehingga dua draft tidak dapat meretur barang yang sama secara berlebihan.

### Konfirmasi retur

Klik **Konfirmasi** pada retur draft. Dalam satu transaksi, sistem:

- memasukkan kembali stok barang ke gudang dengan biaya dari HPP surat jalan asal,
- memposting jurnal HPP pembalik (Persediaan / HPP), dengan `1999-IBC` bila lintas cabang,
- membuat **Nota Kredit** yang terhubung ke retur, dan
- membuat **Nota Retur** bila faktur keluaran asal sudah berstatus siap ekspor, sudah diekspor, atau sudah dilaporkan.

Nota Retur tidak selalu terbit. Bila faktur asal belum berstatus tersebut, retur tetap terkonfirmasi tanpa Nota Retur. Nota Retur dapat dibuat kemudian sesuai alur faktur pajak.

### Pengaruh retur ke penagihan pesanan

Barang yang sudah diretur tidak ditagih lagi. Kuantitas yang bisa ditagih dari pesanan adalah kuantitas terkirim, dikurangi retur terkonfirmasi, dikurangi yang sudah ditagih. Retur yang masih draft atau sudah dibatalkan tidak mengurangi.

Contoh: 10 unit terkirim dan difakturkan, lalu 4 unit diretur. Bila fakturnya dihapus selagi draf atau dibatalkan, faktur penggantinya hanya memuat 6 unit.

- **Faktur sudah dikirim saat barang diretur:** terapkan **Nota Kredit**-nya ke faktur itu. Lakukan sebelum menagih pengiriman berikutnya. Selama belum diterapkan, retur tersebut mengurangi tagihan berikutnya.
- **Barang diretur sebelum difakturkan:** faktur dari pesanan sudah tidak memuat barang itu, jadi nota kreditnya tidak perlu diterapkan. Batalkan nota kreditnya supaya pelanggan tidak mendapat potongan dua kali.

Pesanan berstatus **Selesai** bila semua barang sudah dikirim dan yang tidak diretur sudah ditagih. Status dihitung ulang saat retur dikonfirmasi atau dibatalkan.

### Membatalkan retur

Retur **draft** atau **terkonfirmasi** dapat dibatalkan. Pembatalan retur terkonfirmasi membalik stok dan jurnal HPP-nya, dan barangnya bisa ditagih lagi.

Pembatalan **ditolak** bila:

- nota kredit sudah diaplikasikan ke faktur atau pembayaran, atau
- faktur pajak terkait sudah diekspor atau dilaporkan (SPT).

Pesan penolakan menjelaskan alasannya, sehingga pengguna tahu langkah berikutnya.

### Ringkasan dokumen retur

| Dokumen             | Dibuat saat                                    | Keterangan                          |
| ------------------- | ---------------------------------------------- | ----------------------------------- |
| Retur penjualan     | Dibuat sebagai draft                           | Mengatur kuantitas dan alasan retur |
| Nota kredit         | Retur dikonfirmasi                             | Mengurangi piutang pelanggan        |
| Nota retur          | Retur dikonfirmasi dan faktur asal sudah aktif | Terikat pada faktur keluaran asal   |
| Jurnal HPP pembalik | Retur dikonfirmasi                             | Membalik HPP surat jalan asal       |

## Izin Akses

Setiap menu dibatasi izin. Tombol aksi hanya tampil bila pengguna memiliki izin yang sesuai:

- `sales_return` untuk melihat retur,
- `sales_return.create`, `sales_return.edit`, `sales_return.delete`, dan `sales_return.confirm` untuk aksi masing-masing.

Izin diatur oleh administrator pada pengaturan hak akses pengguna.

## Pertanyaan Umum

**Mengapa surat jalan saya tidak muncul di pilihan retur?**
Retur hanya dapat dibuat dari surat jalan berstatus dikirim atau terkirim. Surat jalan draft atau dibatalkan tidak muncul.

**Mengapa kuantitas retur saya ditolak?**
Kuantitas melebihi sisa yang dapat diretur. Periksa retur lain yang masih draft atau sudah terkonfirmasi untuk surat jalan yang sama.

**Apakah retur yang sudah terkonfirmasi bisa diubah?**
Tidak. Hanya draft yang dapat diubah. Untuk mengoreksi retur terkonfirmasi, batalkan lalu buat retur baru, selama syarat pembatalan terpenuhi.
