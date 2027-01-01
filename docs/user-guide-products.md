# Panduan: Produk

Halaman **Produk** (`/products`) menyimpan daftar produk, bahan, dan jasa beserta kategori,
satuan, harga, dan statusnya. Data ini dipakai modul persediaan, pembelian, dan penjualan.

## Gambaran Umum

Setiap produk memiliki kode unik, nama, kategori, dan satuan. Cabang bersifat opsional. Harga
pokok dan harga jual dipakai sebagai nilai default. Jenis produk membedakan bahan baku, barang
setengah jadi, barang jadi, barang beli, dan layanan. Status menentukan apakah produk masih
dipakai dalam operasional.

## Akses & Izin

- Melihat daftar dan detail: permission **`product`**.
- Menambah dan mengimpor produk: permission **`product.create`**.
- Mengubah produk: permission **`product.edit`**.
- Menghapus produk: permission **`product.delete`**.
- Tombol **Ekspor** memakai permission baca **`product`**; tidak ada permission ekspor terpisah.

Pengguna tanpa permission yang sesuai akan melihat pesan akses ditolak atau tombol tidak muncul.

## Menu & Navigasi

Buka menu **Master Data > Produk**. Halaman menampilkan tabel produk, kolom pencarian, tombol
filter, serta tombol **Tambah**, **Impor**, dan **Ekspor**.

## Menambah produk

1. Klik **Tambah**.
2. Isi **Kode** (mis. `PRD-001`), **Nama** (mis. `Kertas A4 80 gsm`), dan **Deskripsi** bila perlu.
3. Pilih **Kategori**, **Satuan**, dan **Cabang** (opsional).
4. Pilih **Jenis**: **Bahan Baku**, **Barang Setengah Jadi**, **Barang Jadi**, **Barang Beli**,
   atau **Layanan**.
5. Isi **Harga Pokok** dan **Harga Jual** (angka, minimal 0).
6. Pilih **Model Penagihan**: **Sekali Bayar**, **Langganan**, atau **Keduanya**.
7. Pilih **Status**: **Aktif**, **Nonaktif**, atau **Dihentikan**.
8. Isi **Catatan** bila perlu, lalu klik **Simpan**.

Kategori dan satuan harus sudah ada. Buat lebih dahulu di menu **Kategori Produk** dan **Satuan**
bila belum tersedia.

## Satuan tambahan

Gunakan **Satuan tambahan** bila produk dibeli atau dijual dalam satuan lain, misalnya disimpan per buah tetapi dibeli
dan dijual per dus.

1. Di formulir produk, klik **Tambah satuan**.
2. Pilih satuannya, misalnya `Dus`, lalu isi **Isi dalam satuan stok**, misalnya `24`.
3. Simpan produk.

- Permintaan dan pesanan pembelian menawarkan satuan stok beserta satuan tambahannya. Jumlah dan harga di dokumen
  memakai satuan yang dipilih: 10 dus @ Rp100.000 tetap bernilai Rp1.000.000.
- Penerimaan barang dan retur ke pemasok mengikuti satuan di pesanan. Stok bertambah dan berkurang dalam satuan stok:
  menerima 10 dus isi 24 menambah 240 buah, dengan harga pokok per buah dibulatkan ke dua desimal.
- Penawaran dan pesanan penjualan juga menawarkan satuan tambahan. Surat jalan dan retur penjualan mengikuti satuan di
  pesanan, sedangkan stok berkurang dan bertambah dalam satuan stok.
- Untuk produk bernomor lot atau seri, jumlah lot diisi dalam satuan stok. Produk bernomor seri harus menghasilkan jumlah
  bulat dalam satuan stok.
- Mengubah isi satuan hanya berlaku untuk dokumen baru. Dokumen yang sudah ada memakai isi saat disimpan.
- Transfer dan penyesuaian stok, POS, dan marketplace memakai satuan stok.

## Varian produk

Gunakan varian bila satu barang dijual dalam beberapa ukuran, warna, atau pilihan lain. Setiap varian adalah produk
sendiri: punya kode, harga, dan stok sendiri, dan dipilih di dokumen seperti produk biasa.

Untuk membuat varian dari produk yang sudah ada:

1. Klik menu **⋯** pada baris produk, lalu pilih **Buat varian**. Tombol yang sama ada di detail produk.
2. Isi **Opsi**, misalnya `Ukuran`, lalu ketik nilainya satu per satu, misalnya `S`, `M`, `L`. Tekan Enter setelah setiap
   nilai. Klik **Tambah opsi** bila ada pilihan lain, misalnya `Warna`.
3. Di **Produk ini adalah**, pilih kombinasi untuk produk yang sudah ada, misalnya `S` dan `Hitam`. Pilihan ini tidak
   bisa diganti setelah disimpan. Kode, nama, harga, dan stok produk itu tidak berubah.
4. Periksa daftar **Kombinasi**. Hapus centang pada kombinasi yang tidak dijual, dan ubah kodenya bila perlu.
5. Klik **Simpan varian**.

- Nama varian dibuat otomatis, misalnya `Kaos Polos - M / Putih`, dan kodenya misalnya `KAOS-M-PUT`. Nama, kode, dan
  harga tiap varian bisa diubah kapan saja lewat **Ubah**.
- Yang disalin ke varian baru: deskripsi, jenis, kategori, satuan dan satuan tambahan, cabang, harga pokok, harga jual,
  berat, volume, model penagihan, pelacakan lot atau seri beserta masa simpannya, status, catatan, dan field kustom.
- Yang tidak disalin: stok, harga khusus, bill of material, dan transaksi.
- Setelah dibuat, setiap varian berdiri sendiri. Mengubah harga satu varian tidak mengubah varian lain.
- Batasnya 3 opsi, 20 nilai per opsi, dan 100 kombinasi per grup.

Untuk menambah nilai baru, misalnya ukuran `XL`, pilih **Tambah varian** pada salah satu varian, tambahkan nilainya, lalu
simpan. Hanya kombinasi yang belum ada yang dibuat. Nilai yang masih dipakai produk tidak bisa dihapus, dan jumlah opsi
tidak bisa diubah.

Membuat atau menambah varian memerlukan permission **`product.create`** dan **`product.edit`** sekaligus.

## Mengubah produk

Klik **Ubah** pada baris yang dituju, ubah kolom yang diperlukan, lalu klik **Simpan**. Kode harus
tetap unik. Mengubah satuan atau kategori tidak mengubah transaksi yang sudah ada.

## Menghapus produk

Klik **Hapus** pada baris yang dituju dan konfirmasi. Produk yang sudah dipakai transaksi, seperti
kartu stok atau pesanan pembelian, tidak dapat dihapus. Penghapusan juga menghapus data terkait
produk, misalnya harga khusus, bill of material, dan dependensi produk. Menghapus satu varian tidak menghapus varian lain.

## Mencari, memfilter, dan mengurutkan

- **Cari** mencocokkan kode, nama, dan deskripsi.
- Filter tersedia untuk **Kategori**, **Satuan**, **Cabang**, **Jenis**, dan **Status**.
- Klik judul kolom untuk mengurutkan naik atau turun.

Catatan: bila kolom **Cari** diisi, filter **Kategori**, **Satuan**, dan **Cabang** diabaikan,
sedangkan filter **Jenis** dan **Status** tetap berlaku. Kosongkan **Cari** bila ingin memfilter
berdasarkan kategori, satuan, atau cabang.

## Melihat detail

Klik **Lihat** untuk membuka modal detail yang memuat informasi umum, harga, model penagihan,
status, dan catatan. Untuk produk yang punya varian, detail juga menampilkan kombinasinya dan daftar varian lainnya.

## Ekspor

Klik **Ekspor** untuk mengunduh hasil sesuai filter ke Excel. Kolom yang diekspor: ID, Kode, Nama,
Jenis, Kategori, Satuan, Harga Pokok, Harga Jual, Status, Dibuat Pada, Grup Varian, Kode Grup Varian,
dan Atribut Varian. Tiga kolom varian terakhir kosong untuk produk biasa.

## Impor

Klik **Impor** untuk menambah banyak produk sekaligus dari berkas Excel (.xlsx) atau CSV, maksimal 10 MB.

1. Klik **Unduh Templat** dan isi mulai baris 2, satu produk per baris. Jangan mengubah judul kolom.
2. Pilih berkas, lalu klik **Impor**.
3. Periksa ringkasan. Baris yang bermasalah tidak disimpan dan ditampilkan dengan nomor baris Excel
   serta alasannya.

| Kolom | Wajib | Isi |
|-------|-------|-----|
| code | Ya | Kode unik di dalam perusahaan |
| name | Ya | Nama produk |
| description | Tidak | Deskripsi |
| type | Ya | `raw_material`, `work_in_progress`, `finished_good`, `purchased_good`, atau `service` |
| category | Ya | Nama kategori produk, sama persis dengan yang terdaftar |
| unit | Ya | Nama satuan, sama persis dengan yang terdaftar |
| branch | Tidak | Nama cabang di perusahaan ini |
| cost | Ya | Harga pokok, angka minimal 0 |
| selling_price | Ya | Harga jual, angka minimal 0 |
| billing_model | Ya | `one_time`, `subscription`, atau `both` |
| status | Ya | `active`, `inactive`, atau `discontinued` |
| notes | Tidak | Catatan |
| variant_group | Tidak | Nama grup varian di perusahaan aktif (atau ULID grup yang sudah ada) |
| variant_group_code | Tidak | Kode awalan grup varian; bila kosong pada grup baru, memakai `code` baris pertama |
| variant_attributes | Tidak | Pasangan opsi dan nilai, mis. `Ukuran: S \| Warna: Hitam` atau JSON `{"Ukuran":"S","Warna":"Hitam"}` |

- Impor hanya menambah produk baru di perusahaan yang sedang aktif. Produk yang sudah ada tidak
  diubah: kode yang sudah dipakai dilaporkan sebagai galat.
- Untuk produk tanpa varian, kosongkan ketiga kolom varian (berkas lama tanpa kolom varian tetap
  diterima). Untuk produk varian, `variant_group` dan `variant_attributes` wajib diisi bersamaan
  dengan daftar opsi yang konsisten di dalam satu grup (maksimal 3 opsi, 20 nilai per opsi, dan
  100 kombinasi).
- Setelah memperbaiki baris yang ditolak, berkas yang sama boleh diimpor lagi. Baris yang sudah masuk
  dilaporkan sebagai duplikat dan tidak digandakan.
- Tulis angka tanpa `Rp` dan tanpa pemisah ribuan, mis. `45000`. Rumus Excel tidak dihitung; tempel
  hasilnya sebagai nilai.
- Hanya sheet pertama yang dibaca.

## Aturan & validasi penting

- **Kode** wajib, maksimal 255 karakter, dan unik di dalam satu perusahaan. Kode produk bersama
  (tanpa perusahaan) tidak boleh dipakai produk lain. Formulir menolak kode kurang dari 2 karakter.
- **Nama** wajib, maksimal 255 karakter, dan minimal 2 karakter di formulir.
- **Kategori** dan **Satuan** wajib dipilih dan harus sudah terdaftar.
- **Cabang** opsional; bila dipilih, cabang harus ada.
- **Harga Pokok** dan **Harga Jual** wajib berupa angka minimal 0.
- **Jenis**, **Model Penagihan**, dan **Status** wajib dipilih dari pilihan yang tersedia.
- Deskripsi dan catatan bebas diisi dan tidak wajib.

## Tanya jawab singkat

**Apakah layanan harus punya satuan?**
Ya. Satuan wajib dipilih; gunakan satuan yang sesuai, misalnya `Jam` atau `Unit`.

**Mengapa produk tidak muncul di transaksi?**
Periksa **Status**. Produk **Nonaktif** atau **Dihentikan** sebaiknya tidak dipakai untuk transaksi
baru. Pastikan juga kategori dan satuannya masih ada.

**Bisakah kode produk diubah?**
Bisa, selama kode baru belum dipakai produk lain.

**Apakah harga jual mengikat semua transaksi?**
Tidak. Harga jual adalah nilai default pada data produk; dokumen transaksi tetap menyimpan harga
yang dipakai saat dokumen dibuat.
