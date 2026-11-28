# Panduan: Stock Opname Persediaan

## Gambaran Umum

Modul Stock Opname Persediaan mengelola **siklus stock opname persediaan** — dari perencanaan penghitungan fisik hingga rekonsiliasi dan penyesuaian stok. Modul ini memungkinkan tim gudang melakukan penghitungan stok secara terstruktur, mencatat selisih antara stok sistem dan stok fisik, serta memposting penyesuaian persediaan secara otomatis. Terintegrasi dengan modul Produk, Gudang, dan Penyesuaian Stok.

---

## Menu & Navigasi

| Menu | URL | Izin Akses |
|------|-----|------------|
| Stock Opname Persediaan | `/inventory-stocktakes` | `inventory_stocktake` |
| Laporan Selisih Stock Opname Persediaan | `/reports/inventory-stocktake-variance` | `inventory_stocktake_variance_report` |

---

## 1. Membuat Stock Opname Baru (Perencanaan)

Stock opname dimulai dengan membuat dokumen perencanaan yang mendefinisikan ruang lingkup penghitungan.

### Langkah-langkah

1. Buka menu **Stock Opname Persediaan** → klik **Tambah**
2. Isi formulir bagian utama:

   | Kolom | Keterangan | Contoh |
   |-------|------------|--------|
   | **Nomor Stock Opname** | Nomor otomatis (format: ST-YYYY-NNNNNN) | ST-2026-000001 |
   | **Gudang** | Pilih gudang yang akan di-stock opname | Gudang Pusat |
   | **Kategori Produk** | Filter kategori produk (opsional, kosongkan untuk semua kategori) | Elektronik |
   | **Tanggal Stock Opname** | Tanggal pelaksanaan stock opname | 2026-01-15 |
   | **Catatan** | Catatan atau instruksi (opsional) | Opname akhir tahun |

3. Klik **Simpan**

Stock opname dibuat dengan status **Draf**. Pada tahap ini, item belum diisi ke dalam dokumen.

---

## 2. Memulai Penghitungan

Setelah dokumen stock opname dibuat, langkah selanjutnya adalah memulai proses penghitungan fisik.

### Langkah-langkah

1. Buka **Stock Opname Persediaan** dan cari stock opname yang ingin dimulai
2. Klik **Lihat** untuk membuka rincian stock opname
3. Klik tombol **Mulai Stock Opname**

Saat tombol diklik:
- Status berubah dari **Draf** menjadi **Sedang Berjalan**
- Sistem otomatis mengambil cuplikan stok sistem dari `product_stocks` berdasarkan gudang dan kategori produk yang dipilih
- Setiap item memiliki: Produk, Jumlah Sistem (stok di sistem), dan Jumlah Dihitung (kosong, menunggu masukan)

### Validasi

- Hanya stock opname dengan status **Draf** yang bisa dimulai
- Pengguna memerlukan izin akses `inventory-stocktakes.manage`

---

## 3. Melakukan Penghitungan Fisik

Setelah status **Sedang Berjalan**, tim gudang dapat mulai menghitung stok fisik dan memasukkan hasilnya ke sistem.

### Langkah-langkah

1. Buka stock opname yang sudah dimulai (status: Sedang Berjalan)
2. Tabel menampilkan daftar item dengan kolom:
   - **Produk** — Nama produk dan kode
   - **Kategori** — Kategori produk
   - **Satuan** — Satuan produk
   - **Jumlah Sistem** — Jumlah stok di sistem (cuplikan saat mulai)
   - **Jumlah Dihitung** — Jumlah stok hasil hitung fisik (masukan manual)
   - **Selisih** — Selisih (Jumlah Dihitung - Jumlah Sistem)
   - **Catatan** — Catatan per item (opsional)

3. Untuk setiap item, isi **Jumlah Dihitung** sesuai hasil penghitungan fisik
4. Jika ada ketidaksesuaian atau catatan khusus, isi kolom **Catatan**
5. Klik **Simpan** untuk menyimpan kemajuan (penghitungan bisa dilakukan bertahap)

### Tips Penghitungan

- Gunakan filter untuk fokus pada kategori produk tertentu
- Selisih akan dihitung otomatis saat Jumlah Dihitung diisi
- Selisih negatif = stok fisik lebih sedikit dari sistem (deficit)
- Selisih positif = stok fisik lebih banyak dari sistem (surplus)

---

## 4. Menyelesaikan Stock Opname

Setelah seluruh item selesai dihitung, stock opname dapat diselesaikan.

### Langkah-langkah

1. Pastikan semua item sudah memiliki **Jumlah Dihitung** yang terisi
2. Buka stock opname yang ingin diselesaikan
3. Klik tombol **Selesaikan**

### Validasi

- Semua item **wajib** memiliki Jumlah Dihitung yang terisi
- Pengguna memerlukan izin akses `inventory-stocktakes.manage`

### Proses Saat Diselesaikan

- Status berubah dari **Sedang Berjalan** menjadi **Selesai**
- Sistem menghitung total selisih per item
- Data siap untuk diproses lebih lanjut (posting penyesuaian)

---

## 5. Membatalkan Stock Opname

Stock opname dapat dibatalkan jika tidak jadi dilaksanakan atau terdapat kesalahan.

### Membatalkan dari Draf

1. Buka stock opname dengan status **Draf**
2. Klik **Ubah** → ubah status ke **Dibatalkan**
3. Klik **Simpan**

### Membatalkan dari Sedang Berjalan

1. Buka stock opname dengan status **Sedang Berjalan**
2. Klik **Batalkan** (pembatalan lunak)
3. Status berubah menjadi **Dibatalkan**

### Catatan Penting

- Stock opname yang sudah **Selesai** tidak bisa dibatalkan
- Pembatalan hanya mengubah status, tidak menghapus data
- Data tetap tersimpan untuk keperluan audit

---

## 6. Melihat Rincian Stock Opname

Halaman rincian menampilkan informasi lengkap stock opname dan daftar item.

### Informasi Bagian Utama

- **Nomor Stock Opname** — Nomor dokumen unik
- **Gudang** — Lokasi gudang
- **Kategori Produk** — Kategori produk (jika difilter)
- **Tanggal Stock Opname** — Tanggal pelaksanaan
- **Status** — Draf / Sedang Berjalan / Selesai / Dibatalkan
- **Catatan** — Catatan umum

### Tabel Item

| Kolom | Keterangan |
|-------|------------|
| Produk | Nama dan kode produk |
| Kategori | Kategori produk |
| Satuan | Satuan |
| Jumlah Sistem | Jumlah stok di sistem (cuplikan) |
| Jumlah Dihitung | Jumlah stok hasil hitung fisik |
| Selisih | Selisih (Dihitung - Sistem) |
| Catatan | Catatan per item |

### Warna Selisih

- **Hijau** — Selisih positif (surplus)
- **Merah** — Selisih negatif (deficit)
- **Abu-abu** — Selisih nol (sesuai)

---

## 7. Mengubah Stock Opname

Perubahan hanya bisa dilakukan pada stock opname dengan status **Draf**.

### Langkah-langkah

1. Buka **Stock Opname Persediaan**
2. Cari stock opname yang ingin diubah
3. Klik **Ubah** pada baris yang sesuai
4. Ubah kolom yang diperlukan (Gudang, Kategori Produk, Tanggal Stock Opname, Catatan)
5. Klik **Simpan**

### Batasan

- Tidak bisa mengubah stock opname dengan status **Sedang Berjalan** atau **Selesai**
- Nomor Stock Opname tidak bisa diubah (dibuat otomatis)

---

## 8. Pencarian dan Filter

Gunakan fitur pencarian dan filter untuk menemukan stock opname dengan cepat.

### Pencarian

Ketik kata kunci di kolom pencarian:

```
Cari stock opname persediaan...
```

Pencarian mencakup:
- Nomor Stock Opname
- Catatan

### Filter Tersedia

| Filter | Keterangan |
|--------|------------|
| **Gudang** | Filter berdasarkan gudang |
| **Kategori Produk** | Filter berdasarkan kategori produk |
| **Tanggal Stock Opname** | Filter berdasarkan tanggal pelaksanaan |
| **Status** | Draf / Sedang Berjalan / Selesai / Dibatalkan |

### Cara Menggunakan Filter

1. Klik daftar pilihan filter yang diinginkan
2. Pilih nilai atau rentang tanggal
3. Tabel otomatis menyaring data sesuai filter

---

## 9. Pengurutan Kolom

Semua kolom utama dapat diurutkan untuk memudahkan analisis.

### Kolom yang Bisa Diurutkan

| Kolom | Keterangan |
|-------|------------|
| **Nomor Stock Opname** | Urutkan berdasarkan nomor dokumen |
| **Gudang** | Urutkan berdasarkan nama gudang |
| **Kategori Produk** | Urutkan berdasarkan kategori produk |
| **Tanggal Stock Opname** | Urutkan berdasarkan tanggal pelaksanaan |
| **Status** | Urutkan berdasarkan status |

### Cara Mengurutkan

1. Klik judul kolom yang ingin diurutkan
2. Klik sekali untuk urutan menaik (A-Z, terlama-terbaru)
3. Klik lagi untuk urutan menurun (Z-A, terbaru-terlama)
4. Ikon panah menunjukkan arah pengurutan

---

## 10. Ekspor ke Excel

Data stock opname dapat diekspor ke file Excel untuk pelaporan atau analisis lebih lanjut.

### Langkah-langkah

1. Buka **Stock Opname Persediaan**
2. Terapkan filter jika diperlukan (filter mempengaruhi data yang diekspor)
3. Klik tombol **Ekspor** di bilah alat
4. File Excel (.xlsx) akan otomatis terunduh

### Kolom dalam Ekspor

- Nomor Stock Opname
- Gudang
- Kategori Produk
- Tanggal Stock Opname
- Status
- Created At
- Updated At

### Ekspor Rincian Item

Untuk ekspor rincian item stock opname, gunakan **Laporan Selisih Stock Opname Persediaan** yang menyediakan rincian per item.

---

## 11. Siklus Status

Stock opname mengikuti siklus status yang terstruktur melalui mesin pipeline.

### Diagram Status

```
Draf → Sedang Berjalan → Selesai
   ↓          ↓
   Dibatalkan  Dibatalkan
```

### Penjelasan Status

| Status | Keterangan | Aksi Tersedia |
|--------|------------|---------------|
| **Draf** | Dokumen baru dibuat, item belum diisi | Ubah, Mulai Stock Opname, Batalkan |
| **Sedang Berjalan** | Penghitungan sedang berlangsung, item sudah diisi | Simpan Hitungan, Selesaikan, Batalkan |
| **Selesai** | Penghitungan selesai, selisih sudah dihitung | Lihat, Ekspor |
| **Dibatalkan** | Dibatalkan, tidak bisa dilanjutkan | Lihat, Ekspor |

### Transisi Status

| Transisi | Dari | Ke | Izin Akses | Kondisi |
|----------|------|-----|------------|---------|
| Mulai Stock Opname | Draf | Sedang Berjalan | `inventory-stocktakes.manage` | - |
| Selesaikan | Sedang Berjalan | Selesai | `inventory-stocktakes.manage` | Semua item sudah dihitung |
| Batalkan | Draf | Dibatalkan | `inventory-stocktakes.cancel` | - |
| Batalkan | Sedang Berjalan | Dibatalkan | `inventory-stocktakes.cancel` | - |

---

## 12. Laporan Selisih

Setelah stock opname selesai, laporan selisih dapat diakses untuk analisis lebih lanjut.

### Laporan Selisih Stock Opname Persediaan

Buka menu **Laporan → Selisih Stock Opname Persediaan** untuk melihat:
- Daftar semua item dengan selisih
- Rincian per stock opname, produk, dan gudang
- Jumlah Sistem vs Jumlah Dihitung vs Selisih
- Hasil (Surplus / Deficit / Sesuai)

### Filter Laporan

- Nomor Stock Opname
- Produk
- Kategori
- Gudang
- Rentang Tanggal

### Ekspor Laporan

Laporan selisih dapat diekspor ke Excel untuk dokumentasi dan tanda tangan.

---

## 13. Izin Akses

Akses ke modul Stock Opname Persediaan dikendalikan melalui izin akses berikut.

| Izin Akses | Akses |
|------------|-------|
| `inventory_stocktake` | Lihat & daftar stock opname persediaan |
| `inventory_stocktake.create` | Membuat stock opname baru |
| `inventory_stocktake.edit` | Mengubah stock opname (hanya status Draf) |
| `inventory_stocktake.delete` | Menghapus stock opname (hanya status Draf) |
| `inventory-stocktakes.manage` | Mulai Stock Opname, Simpan Hitungan, Selesaikan |
| `inventory-stocktakes.cancel` | Membatalkan stock opname |
| `inventory_stocktake_variance_report` | Akses laporan selisih |

### Penugasan Izin Akses

Hubungi administrator sistem untuk mendapatkan izin akses yang sesuai dengan peran Anda.

---

## 14. Integrasi dengan Modul Lain

### Produk

- Item stock opname diambil dari data master produk
- Stok sistem diambil dari `product_stocks` per gudang
- Perubahan stok setelah penyesuaian akan memperbarui `product_stocks`

### Gudang

- Stock opname dilakukan per gudang
- Setiap gudang memiliki stok terpisah
- Multi-gudang mendukung stock opname paralel

### Penyesuaian Stok

- Selisih yang signifikan dapat diproses melalui Penyesuaian Stok
- Dokumen penyesuaian dibuat terpisah untuk jejak audit
- Posting penyesuaian akan memperbarui stok dan akun persediaan

---

## FAQ & Tips

**Q:** Apa perbedaan Jumlah Sistem dan Jumlah Dihitung?

**J:** Jumlah Sistem adalah jumlah stok yang tercatat di sistem saat tombol Mulai Stock Opname diklik (cuplikan). Jumlah Dihitung adalah jumlah aktual hasil penghitungan fisik yang dilakukan oleh tim gudang.

**Q:** Mengapa tombol Mulai Stock Opname tidak muncul?

**J:** Pastikan stock opname masih dalam status Draf dan Anda memiliki izin akses `inventory-stocktakes.manage`. Tombol hanya muncul untuk status Draf.

**Q:** Apakah bisa menghitung item secara bertahap?

**J:** Ya. Setelah Mulai Stock Opname, Anda bisa mengisi Jumlah Dihitung sebagian, klik Simpan, dan melanjutkan di waktu lain. Pastikan sebelum klik Selesaikan, semua item sudah terisi.

**Q:** Bagaimana jika ada item yang terlewat saat Mulai Stock Opname?

**J:** Item diisi berdasarkan stok yang ada di gudang terpilih sesuai filter Kategori Produk. Jika ada produk baru setelah Mulai Stock Opname, item tersebut tidak akan masuk ke dokumen. Buat stock opname baru untuk mencakup produk tersebut.

**Q:** Bisakah mengubah stock opname yang sudah Sedang Berjalan?

**J:** Tidak bisa mengubah bagian utama (Gudang, Tanggal). Namun Anda bisa mengubah Jumlah Dihitung dan Catatan per item sebelum Selesaikan. Setelah Selesaikan, tidak ada yang bisa diubah.

**Q:** Apa yang terjadi setelah stock opname Selesai?

**J:** Status berubah menjadi Selesai dan selisih sudah dihitung. Namun, penyesuaian stok tidak otomatis terjadi. Anda perlu membuat Penyesuaian Stok terpisah berdasarkan selisih jika ingin memperbarui stok sistem.

**Q:** Bagaimana cara melihat riwayat stock opname per produk?

**J:** Gunakan Laporan Selisih Stock Opname Persediaan dengan filter Produk untuk melihat semua stock opname yang melibatkan produk tersebut beserta selisih yang terjadi.

**Q:** Apakah stock opname bisa dibatalkan setelah Selesai?

**J:** Tidak. Status Selesai adalah final. Pastikan semua data benar sebelum menyelesaikan stock opname. Jika ada kesalahan, dokumentasikan dan buat penyesuaian terpisah.

**Q:** Bagaimana format nomor Stock Opname?

**J:** Format: ST-YYYY-NNNNNN (contoh: ST-2026-000001). Nomor dibuat otomatis dan berurutan per tahun.

**Q:** Apakah bisa melakukan stock opname untuk semua gudang sekaligus?

**J:** Tidak. Setiap stock opname terikat ke satu gudang. Jika ingin stock opname beberapa gudang, buat dokumen stock opname terpisah untuk masing-masing gudang.

**Q:** Bagaimana cara mencetak hasil stock opname?

**J:** Gunakan fitur Ekspor ke Excel. File Excel bisa dicetak atau dibagikan ke tim gudang untuk dokumentasi dan tanda tangan.

**Q:** Apakah ada batas waktu untuk menyelesaikan stock opname?

**J:** Tidak ada batas waktu otomatis di sistem. Namun, disarankan menyelesaikan stock opname dalam waktu singkat untuk menghindari perbedaan akibat pergerakan stok yang terjadi di antara waktu.

**Q:** Mengapa selisih saya negatif padahal stok fisik lebih banyak?

**J:** Selisih = Jumlah Dihitung - Jumlah Sistem. Jika Jumlah Dihitung lebih besar dari Jumlah Sistem, selisih akan positif (surplus). Jika lebih kecil, selisih negatif (deficit). Periksa kembali masukan Jumlah Dihitung.
