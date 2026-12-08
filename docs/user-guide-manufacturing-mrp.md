# Panduan Pengguna: Manufaktur, Perintah Produksi, dan Perencana MRP

Panduan ini menjelaskan alur manufaktur dari resep produk sampai perencanaan kebutuhan material. Urutan kerjanya:

1. Bill of Materials (BOM) bertingkat dan roll-up biaya
2. Perintah Produksi: lot WMS, jurnal WIP, dan selisih biaya
3. Perencana MRP: kebutuhan bersih dan draf dokumen
4. Ringkasan manufaktur dari Asisten AI

Pada panduan ini, nama perusahaan yang dipakai untuk ilustrasi adalah `PT Nusantara Sejahtera` dengan domain `example.com`. Nama perusahaan dan logo pada sistem Anda diatur di **Pengaturan**.

Semua menu berada di grup **Manufaktur**. Menu dan tombol yang tampil mengikuti hak akses Anda: `bom`, `production_order`, dan `mrp_run` beserta turunannya (buat, ubah, hapus, rilis, keluarkan material, selesaikan, balik, hasilkan rekomendasi).

---

## 1. Bill of Materials (BOM) Bertingkat

Menu: **Manufaktur > Bill of Materials (BOM)**.

BOM adalah resep produksi: bahan apa saja, berapa banyak, dan berapa biaya tambahan untuk menghasilkan satu produk jadi.

- Satu produk jadi hanya memiliki **satu BOM** (header). Perubahan resep dilakukan lewat **versi**, bukan BOM baru.
- Setiap versi berstatus **Draft**, **Aktif**, atau **Arsip**. Hanya satu versi aktif per BOM. Hanya versi draft yang boleh diubah.
- Setiap komponen memiliki jumlah, satuan, dan persen penyusutan (waste). Jumlah bahan yang dibutuhkan sudah memperhitungkan waste.
- **Jumlah hasil standar (batch)** adalah banyaknya produk jadi dari satu kali resep. **Overhead standar** adalah biaya tambahan per batch.

### Membuat BOM

1. Klik **Tambah**, pilih produk jadi, isi kode BOM, jumlah hasil standar, dan overhead standar.
2. Tambahkan komponen. Komponen boleh berupa bahan baku **atau produk setengah jadi** yang punya BOM sendiri.
3. Simpan. BOM baru berstatus draft.
4. Aktifkan versinya dari menu aksi baris. Versi tanpa komponen tidak dapat diaktifkan.

### BOM multi-level

Komponen yang juga punya BOM akan "diledakkan" sampai tingkat bahan baku. Contoh: **Kursi Kerja Ergonomis** memakai **Rangka Kursi Kayu Rakitan** (setengah jadi), dan rangka itu memakai triplek dan baut.

- Sistem menolak **referensi melingkar**, baik langsung maupun tidak langsung (produk A memakai B, B memakai A).
- Kedalaman maksimal adalah **10 tingkat**.
- Tombol **Ledakkan** menampilkan pohon komponen sampai tingkat paling bawah beserta total kebutuhan bahan baku untuk jumlah produksi yang Anda masukkan.

### Roll-up biaya

Ringkasan biaya pada BOM menjumlahkan biaya bahan (jumlah x harga pokok bahan, sudah termasuk waste) dan overhead standar, lalu dibagi jumlah hasil standar untuk mendapat **biaya standar per satuan**. Untuk BOM bertingkat, biaya komponen setengah jadi ikut digulung dari BOM-nya sendiri. Seluruh hitungan memakai pembulatan desimal tepat, bukan angka pecahan komputer.

### Versi baru

Untuk mengubah resep yang sudah aktif: **Klon versi**, ubah versi draft hasil klon, lalu **Aktifkan**. Versi lama otomatis menjadi **Arsip**. Perintah produksi yang sudah dibuat tetap memakai versi lamanya (disalin saat dibuat), sehingga dokumen lama tidak berubah.

BOM yang memiliki versi aktif atau sudah dipakai perintah produksi tidak dapat dihapus.

---

## 2. Perintah Produksi

Menu: **Manufaktur > Perintah Produksi**. Nomor dokumen berformat `PRD-2026-000001`.

### Alur status

| Status | Arti | Tindakan berikutnya |
|---|---|---|
| Draft | Direncanakan, belum diajukan | Ubah, hapus, ajukan |
| Dirilis | Siap diproduksi | Keluarkan material, batalkan |
| Berjalan | Material sudah dikeluarkan | Selesaikan, balik |
| Selesai | Hasil produksi sudah dicatat | Balik |
| Dibatalkan | Dihentikan | - |

### Membuat perintah produksi

1. Klik **Tambah**. Pilih produk jadi (cabang wajib dipilih bila Anda berhak lintas cabang).
2. Pilih versi BOM. Bila dikosongkan, sistem memakai versi aktif produk itu. Pratinjau komponen tampil langsung.
3. Isi jumlah, gudang sumber (bahan), gudang tujuan (hasil), dan tanggal rencana.
4. Simpan. Daftar material dibuat otomatis dari BOM dikali jumlah (sudah termasuk waste).

Bila produk belum punya versi BOM aktif, sistem meminta Anda memilih versi atau mengisi material secara manual.

### Persetujuan dan pemisahan tugas

Bila alur persetujuan dikonfigurasi untuk perintah produksi, perintah diajukan lalu dirilis melalui persetujuan. Pembuat atau pengaju dokumen **tidak boleh** merilis/menyetujui dokumennya sendiri.

### Mengeluarkan material

Dari dialog **Lihat**, pilih **Keluarkan Material** pada perintah berstatus Dirilis.

- Stok bahan di gudang sumber berkurang dengan pergerakan stok jenis konsumsi produksi.
- Untuk bahan yang dilacak per **lot** atau **nomor seri** (WMS), pilih lot yang dipakai. Strategi pengambilan (FIFO/FEFO) mengikuti pengaturan produk.
- Sistem membuat jurnal **WIP** (barang dalam proses): debit akun WIP, kredit akun persediaan bahan. Status menjadi Berjalan.
- Bila stok kurang, periode akuntansi sudah ditutup, atau akun GL belum diatur, seluruh proses dibatalkan dan tidak ada data yang tersimpan sebagian.

### Menyelesaikan produksi

Pilih **Selesaikan** pada perintah berstatus Berjalan.

1. Isi tanggal selesai, jumlah jadi, jumlah scrap (bila ada), dan overhead aktual. Overhead aktual yang dikosongkan memakai overhead standar BOM.
2. Untuk produk jadi yang dilacak lot, isi **nomor lot** dan tanggal kedaluwarsa. Untuk produk berseri, isi nomor seri satu per baris.
3. Sistem mencatat penerimaan hasil ke gudang tujuan dan membuat jurnal penyelesaian: persediaan barang jadi, pemindahan WIP, overhead yang dibebankan, dan **selisih biaya produksi**.

Jurnal selalu seimbang (debit sama dengan kredit).

### Selisih biaya (variance)

Selisih biaya adalah beda antara biaya aktual (bahan terpakai + overhead aktual) dan biaya standar menurut BOM. Selisih tidak menguntungkan (biaya lebih besar) maupun menguntungkan (biaya lebih kecil) dicatat di akun selisih biaya produksi. Ringkasan biaya pada dialog **Lihat** menampilkan biaya bahan, overhead, total, dan selisih.

### Membalik perintah produksi

**Balik** tersedia untuk perintah Berjalan atau Selesai. Isi tanggal pembalikan dan alasan. Pergerakan stok (termasuk lot) dan jurnal penyelesaian serta jurnal WIP dibalik; status menjadi Dibatalkan. Tanggal pembalikan tidak boleh sebelum tanggal mulai atau selesai aktual dan harus berada di periode yang masih terbuka.

### Prasyarat akun GL

Pengaturan akun **WIP**, **overhead yang dibebankan**, dan **selisih biaya produksi** harus terisi di **Pengaturan** sebelum material dikeluarkan.

---

## 3. Perencana MRP

Menu: **Manufaktur > Perencana MRP**.

MRP (Material Requirements Planning) menghitung bahan apa yang kurang sampai tanggal horizon, lalu merekomendasikan apakah harus **dibeli** atau **diproduksi**. Hasil hitungan tidak berubah setelah dibuat, sehingga dapat dijadikan arsip keputusan. Nomor run berformat `MRP-2026-000001`.

### Menjalankan MRP

1. Klik **Jalankan MRP**.
2. Pilih **horizon perencanaan** (default satu bulan ke depan).
3. Cabang dan gudang bersifat opsional. Pengguna yang dibatasi satu cabang selalu menghitung untuk cabangnya sendiri. Bila gudang dipilih bersama cabang, gudang harus milik cabang itu.
4. Isi catatan bila perlu, lalu klik **Hitung**.

Menjalankan MRP **tidak membuat dokumen apa pun**. Run terbaru otomatis terpilih; riwayat dapat dibuka dari pemilih di atas tabel.

### Rumus kebutuhan bersih

Untuk setiap pasangan gudang dan produk:

- **Kebutuhan kotor** = pesanan penjualan terbuka (dikurangi bagian yang sudah dicadangkan) + kebutuhan komponen dari perintah produksi terbuka + kebutuhan komponen dari produk yang akan diproduksi.
- **Tersedia bersih** = stok tersedia - cadangan + PO masuk + MO masuk - stok minimum.
- **Kekurangan bersih** = kebutuhan kotor - tersedia bersih, minimal nol.

Kebutuhan yang sudah dicadangkan tidak dihitung ganda. Untuk produk yang punya BOM aktif, kekurangan diledakkan ke komponennya tingkat demi tingkat.

### Membaca tabel

Kolom utama: produk, gudang, **kebutuhan kotor**, **stok tersedia**, dicadangkan, **PO masuk**, **MO masuk**, stok minimum, **kekurangan bersih**, dan **rekomendasi**. Kolom dicadangkan, MO masuk, dan stok minimum dapat ditampilkan lewat menu **Kolom**.

| Rekomendasi | Arti |
|---|---|
| Beli | Produk tanpa BOM aktif. Draf Permintaan Pembelian (PR) akan dibuat |
| Produksi | Produk punya BOM aktif. Draf Perintah Produksi akan dibuat |
| Cukup | Tidak ada kekurangan |

Kartu ringkasan menampilkan jumlah item dianalisis, item kurang, serta jumlah yang perlu dibeli dan diproduksi. Gunakan filter untuk **hanya kekurangan** atau satu tipe rekomendasi.

### Membuat draf dokumen

1. Klik **Buat Draf**. Konfirmasi menyebut jumlah baris kekurangan yang akan diproses.
2. Sistem membuat **satu draf PR per cabang** (item digabung per produk) dan **satu draf Perintah Produksi per produk** yang punya BOM aktif.
3. Nomor dokumen hasil tampil sebagai lencana dan tautan di halaman. Tautan PR membuka daftar Permintaan Pembelian yang dicari berdasarkan nomornya; tautan perintah produksi membuka daftar Perintah Produksi.

Aturan penting:

- Dokumen hasil selalu **draf**. Tidak ada yang diajukan atau disetujui otomatis; Anda tetap meninjau dan mengajukannya sendiri.
- Menekan **Buat Draf** lagi tidak menggandakan dokumen: baris yang sudah punya draf dilewati.
- Kuantitas dokumen dibulatkan ke atas pada dua desimal agar kekurangan tertutup penuh.
- Gudang tanpa cabang tidak dapat dibuatkan draf. Tetapkan cabang pada gudang lebih dulu.

---

## 4. Ringkasan Manufaktur dari Asisten AI

Asisten AI dapat menjawab pertanyaan seperti "berapa perintah produksi yang masih berjalan?" atau "berapa kekurangan material terakhir?". Jawabannya hanya berupa **angka agregat**:

- jumlah BOM aktif,
- jumlah perintah produksi per status,
- total biaya bahan, overhead, dan selisih perintah produksi yang berjalan atau selesai,
- jumlah baris kekurangan dan total nilai kekurangan dari MRP terakhir tiap cabang.

Asisten **tidak pernah menyebut** nomor dokumen, nama produk, atau nama orang. Data mengikuti cabang dan hak akses Anda; bagian tanpa hak akses (`bom`, `production_order`, atau `mrp_run`) tidak ditampilkan. Asisten juga dapat memberi tautan ke halaman BOM, Perintah Produksi, dan Perencana MRP. Lihat juga panduan **Asisten AI**.

---

## Masalah Umum

| Gejala | Penyebab dan tindakan |
|---|---|
| "BOM tidak boleh memuat dirinya sendiri" | Ada referensi melingkar. Periksa komponen setengah jadi pada BOM terkait |
| "Struktur BOM lebih dalam dari batas" | Lebih dari 10 tingkat. Sederhanakan struktur |
| "Produk ini belum punya versi BOM aktif" | Aktifkan satu versi BOM, atau isi material secara manual |
| Tidak bisa merilis perintah sendiri | Pemisahan tugas. Minta pengguna lain merilis |
| Material gagal dikeluarkan | Stok kurang, periode tertutup, atau akun WIP belum diatur |
| Tombol **Buat Draf** nonaktif | Tidak ada baris kekurangan yang belum punya draf, atau Anda tidak punya izin hasilkan rekomendasi |
| "Gudang pada baris MRP ini tidak memiliki cabang" | Tetapkan cabang pada gudang tersebut |

## Terkait

- Panduan **Permintaan Pembelian** untuk meninjau dan mengajukan draf PR hasil MRP.
- Panduan **Stok dan Gudang** dan **WMS Lanjutan** untuk lot, nomor seri, dan stok minimum.
- Panduan **Persetujuan** untuk alur persetujuan perintah produksi.
- Panduan **Asisten AI**.
