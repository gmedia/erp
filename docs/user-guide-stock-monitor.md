# Panduan: Pemantauan Stok

## Gambaran Umum

Pemantauan Stok adalah dasbor pemantauan stok hanya baca yang menampilkan cuplikan stok terkini per produk per gudang. Dasbor ini dirancang untuk membantu tim persediaan dan manajemen dalam memantau tingkat stok, mengidentifikasi produk dengan stok rendah, dan menganalisis distribusi stok berdasarkan gudang, kategori, dan cabang.

Halaman ini tidak mendukung operasi CRUD (tambah, ubah, hapus). Untuk melakukan penyesuaian stok, silakan gunakan modul Penyesuaian Stok atau Stock Opname Persediaan.

**Fitur utama:**
- 4 kartu ringkasan: Total SKU-Gudang, Total Kuantitas, Total Nilai Stok, Item Stok Rendah
- 3 kartu distribusi: Stok per Gudang, Stok per Kategori, Stok per Cabang
- Tabel data stok per produk per gudang dengan 7 kolom
- 6 filter untuk mempersempit tampilan data
- Ekspor data ke Excel

## Menu & Navigasi

| Menu | URL | Izin Akses / Fungsi |
|------|-----|---------------------|
| Persediaan > Pemantauan Stok | `/stock-monitor` | `stock_monitor` - Melihat dasbor stok |
| Ekspor Excel | `POST /api/stock-monitor/export` | `stock_monitor` - Mengunduh data stok |

---

## 1. Kartu Ringkasan

Bagian atas halaman menampilkan 4 kartu ringkasan yang memberikan gambaran cepat kondisi stok secara keseluruhan.

### 1.1 Total SKU-Gudang

Menampilkan jumlah total kombinasi produk-gudang yang memiliki stok dalam sistem. Setiap produk yang ada di beberapa gudang dihitung sebagai entri terpisah.

### 1.2 Total Kuantitas

Menampilkan jumlah total kuantitas seluruh produk di seluruh gudang. Angka ini merupakan agregasi dari kolom Qty On Hand di tabel pemantauan.

### 1.3 Total Nilai Stok

Menampilkan total nilai stok (kuantitas x average cost) dari seluruh produk di seluruh gudang. Nilai ini dihitung berdasarkan average cost per produk dan per gudang (metode rata-rata tertimbang bergerak, lihat bagian metode biaya di bawah).

### Metode Biaya Persediaan

- Average cost dihitung per produk per gudang sebagai rata-rata tertimbang bergerak.
- Setiap barang masuk (penerimaan barang, penyesuaian masuk, transfer masuk, retur, saldo awal) menghitung ulang average cost dari kuantitas dan biaya masuk.
- Setiap barang keluar dinilai dengan average cost yang berjalan saat itu. Average cost tidak berubah karena barang keluar.
- Kolom Avg Cost, Stock Value, dan laporan valuasi memakai average cost terakhir, bukan harga master produk.
- Barang dalam perjalanan (transfer In Transit) ditampilkan terpisah dan belum termasuk saldo stok gudang tujuan.

### 1.4 Item Stok Rendah

Menampilkan jumlah kombinasi produk-gudang yang kuantitasnya berada di bawah ambang stok rendah. Ambang dapat diatur melalui filter Ambang Stok Rendah.

---

## 2. Kartu Distribusi Stok

Di bawah kartu ringkasan, terdapat 3 kartu distribusi yang menampilkan 5 teratas berdasarkan kuantitas.

### 2.1 Stok per Gudang

Menampilkan 5 gudang dengan total kuantitas stok tertinggi. Membantu mengidentifikasi gudang mana yang menyimpan stok paling banyak.

### 2.2 Stok per Kategori

Menampilkan 5 kategori produk dengan total kuantitas stok tertinggi. Membantu mengidentifikasi kategori produk mana yang mendominasi persediaan.

### 2.3 Stok per Cabang

Menampilkan 5 cabang dengan total kuantitas stok tertinggi. Membantu mengidentifikasi distribusi stok antar cabang.

---

## 3. Tabel Pemantauan Stok

Tabel utama menampilkan data stok per produk per gudang dengan 7 kolom.

**Kolom yang ditampilkan:**

| Kolom | Keterangan |
|-------|------------|
| Product | Nama produk dan kode produk (subjudul) |
| Category | Kategori produk |
| Warehouse | Nama gudang, kode gudang, dan cabang (subjudul) |
| Qty On Hand | Kuantitas stok tersedia di gudang tersebut |
| Avg Cost | Rata-rata harga pokok per unit |
| Stock Value | Nilai total stok (Qty On Hand x Avg Cost) |
| Last Movement | Tanggal dan waktu pergerakan stok terakhir |

**Fitur tabel:**
- **Pengurutan**: Klik judul kolom untuk mengurutkan data. Kolom yang dapat diurutkan: Product, Category, Warehouse, Qty On Hand, Avg Cost, Stock Value, Last Movement.
- **Penomoran Halaman**: Gunakan navigasi halaman di bagian bawah tabel untuk berpindah halaman. Ukuran halaman dapat disesuaikan.
- **Pencarian**: Gunakan kolom pencarian di bilah alat untuk mencari produk, kategori, gudang, atau cabang.

---

## 4. Filter Data

Dasbor menyediakan 6 filter untuk mempersempit data yang ditampilkan.

### 4.1 Pencarian

**Fungsi:** Mencari berdasarkan nama produk, kode produk, nama kategori, nama gudang, atau nama cabang.

**Cara menggunakan:**
1. Ketik kata kunci di kolom Pencarian pada bilah alat
2. Data akan otomatis diperbarui berdasarkan hasil pencarian

### 4.2 Filter Produk

**Fungsi:** Memfilter data berdasarkan produk tertentu.

**Cara menggunakan:**
1. Klik daftar pilihan "Produk" di bilah alat
2. Pilih produk yang diinginkan atau biarkan "Semua produk"
3. Data akan otomatis diperbarui

### 4.3 Filter Gudang

**Fungsi:** Memfilter data berdasarkan gudang tertentu.

**Cara menggunakan:**
1. Klik daftar pilihan "Gudang" di bilah alat
2. Pilih gudang yang diinginkan atau biarkan "Semua gudang"
3. Data akan otomatis diperbarui

### 4.4 Filter Cabang

**Fungsi:** Memfilter data berdasarkan cabang tertentu.

**Cara menggunakan:**
1. Klik daftar pilihan "Cabang" di bilah alat
2. Pilih cabang yang diinginkan atau biarkan "Semua cabang"
3. Data akan otomatis diperbarui

### 4.5 Filter Kategori

**Fungsi:** Memfilter data berdasarkan kategori produk tertentu.

**Cara menggunakan:**
1. Klik daftar pilihan "Kategori" di bilah alat
2. Pilih kategori yang diinginkan atau biarkan "Semua kategori"
3. Data akan otomatis diperbarui

### 4.6 Filter Ambang Stok Rendah

**Fungsi:** Memfilter produk dengan kuantitas di bawah ambang tertentu. Berguna untuk mengidentifikasi produk yang perlu segera diisi ulang.

**Cara menggunakan:**
1. Ketik angka ambang di kolom "Ambang Stok Rendah" pada bilah alat (contoh: 10)
2. Data akan menampilkan hanya produk dengan Qty On Hand di bawah ambang
3. Kartu Item Stok Rendah akan menampilkan jumlah item yang memenuhi kriteria

**Bawaan:** Kosong (tidak ada filter ambang)

**Kasus penggunaan:**
- Memantau produk yang hampir habis
- Menyusun daftar pembelian (pesanan pembelian)
- Mengidentifikasi produk yang perlu transfer antar gudang

---

## 5. Ekspor Data ke Excel

Data stok dapat diekspor ke file Excel untuk analisis lebih lanjut atau pelaporan.

**Cara melakukan ekspor:**
1. Atur filter sesuai kebutuhan (pencarian, produk, gudang, cabang, kategori, ambang stok rendah)
2. Klik tombol Ekspor di bilah alat
3. Sistem akan memproses dan menghasilkan file Excel
4. Unduh file dari tautan yang disediakan

**Catatan:** Ekspor akan mengikuti filter yang sedang aktif. Pastikan filter sudah sesuai sebelum menekan tombol Ekspor.

---

## 6. Persyaratan & Akses

### 6.1 Izin Akses

Untuk mengakses Pemantauan Stok, pengguna memerlukan izin akses `stock_monitor`.

**Cara cek izin akses:**
- Hubungi administrator sistem
- Pastikan peran pengguna memiliki izin akses ini

### 6.2 Navigasi Menu

Pemantauan Stok berada di bawah grup menu Persediaan.

**Lokasi menu:**
1. Buka bilah samping/menu utama
2. Pilih grup menu "Persediaan"
3. Klik "Pemantauan Stok"

---

## 7. Alur Kerja yang Disarankan

### 7.1 Pemantauan Rutin Harian

1. Buka Pemantauan Stok
2. Periksa kartu Item Stok Rendah -- jika ada angka di atas 0, lanjutkan ke langkah 3
3. Gunakan filter Ambang Stok Rendah untuk melihat produk spesifik yang perlu perhatian
4. Catat produk yang perlu diisi ulang atau ditransfer
5. Tindak lanjuti dengan membuat Pesanan Pembelian atau Transfer Stok

### 7.2 Analisis Distribusi Stok Mingguan

1. Buka Pemantauan Stok
2. Periksa kartu Stok per Gudang -- identifikasi ketidakseimbangan
3. Periksa kartu Stok per Kategori -- identifikasi kategori dengan stok berlebih atau kurang
4. Periksa kartu Stok per Cabang -- pastikan distribusi antar cabang optimal
5. Gunakan filter Cabang atau Gudang untuk analisis lebih rinci
6. Ekspor data ke Excel jika diperlukan untuk presentasi

### 7.3 Investigasi Stok Tidak Bergerak

1. Buka Pemantauan Stok
2. Urutkan tabel berdasarkan kolom Last Movement (klik judul kolom)
3. Identifikasi produk dengan Last Movement terlama
4. Gunakan filter Kategori atau Gudang untuk mempersempit analisis
5. Tindak lanjuti dengan stock opname atau penghapusan stok usang

---

## FAQ

**Q: Apa perbedaan antara Pemantauan Stok dan Mutasi Stok?**
A: Pemantauan Stok menampilkan cuplikan stok terkini (posisi stok saat ini). Mutasi Stok menampilkan riwayat pergerakan stok (kartu stok) dari waktu ke waktu. Gunakan Pemantauan Stok untuk melihat kondisi saat ini, dan Mutasi Stok untuk melacak riwayat transaksi.

**Q: Apakah data dapat diubah dari halaman ini?**
A: Tidak. Pemantauan Stok adalah halaman hanya baca. Untuk melakukan penyesuaian stok, gunakan modul Penyesuaian Stok. Untuk stock opname, gunakan modul Stock Opname Persediaan.

**Q: Bagaimana cara menghitung Stock Value?**
A: Stock Value dihitung dengan rumus: Qty On Hand x Average Cost. Average cost adalah rata-rata tertimbang dari harga pokok produk yang dihitung otomatis oleh sistem berdasarkan transaksi pembelian dan penerimaan barang.

**Q: Mengapa Qty On Hand di Pemantauan Stok berbeda dengan laporan lain?**
A: Pastikan filter yang digunakan sama (gudang, cabang, kategori). Perbedaan bisa terjadi jika ada transaksi yang belum diposting atau jika laporan menggunakan tanggal cutoff yang berbeda. Pemantauan Stok selalu menampilkan data real-time.

**Q: Bagaimana cara mengatur ambang stok rendah?**
A: Ambang stok rendah diatur secara manual melalui filter Ambang Stok Rendah. Masukkan angka minimum kuantitas, dan sistem akan menampilkan semua produk dengan Qty On Hand di bawah angka tersebut. Tidak ada ambang bawaan -- setiap pengguna dapat mengatur ambang sesuai kebutuhan.

**Q: Apakah data di kartu distribusi (5 teratas) terpengaruh oleh filter?**
A: Ya. Kartu ringkasan (Total SKU-Gudang, Total Kuantitas, Total Nilai Stok, Item Stok Rendah) dan kartu distribusi (Stok per Gudang, Stok per Kategori, Stok per Cabang) akan mengikuti filter yang sedang aktif. Gunakan filter untuk mendapatkan wawasan yang lebih spesifik.

**Q: Bagaimana cara mengecek stok produk tertentu di semua gudang?**
A: Gunakan filter Produk untuk memilih produk yang diinginkan. Tabel akan menampilkan stok produk tersebut di setiap gudang. Kartu Stok per Gudang juga akan menampilkan distribusi produk tersebut per gudang.

**Q: Apakah ekspor Excel menyertakan data kartu ringkasan?**
A: Ekspor Excel hanya menyertakan data tabel (7 kolom) sesuai filter yang aktif. Data kartu ringkasan dan distribusi tidak termasuk dalam ekspor. Untuk dokumentasi kartu ringkasan, gunakan tangkapan layar.

**Q: Apa yang harus dilakukan jika ada produk dengan stok negatif?**
A: Stok negatif biasanya terjadi karena kesalahan pencatatan atau transaksi yang belum disesuaikan. Segera lakukan investigasi melalui Mutasi Stok untuk melacak penyebabnya, lalu lakukan penyesuaian melalui Penyesuaian Stok.

**Q: Bagaimana cara memantau stok secara rutin setiap hari?**
A: Buka Pemantauan Stok setiap pagi untuk memantau tingkat stok dan mengidentifikasi produk yang perlu diisi ulang sebelum memulai operasional. Gunakan filter Ambang Stok Rendah untuk fokus pada produk yang hampir habis.

**Q: Bagaimana cara mendapatkan wawasan yang lebih tajam dari filter?**
A: Gunakan kombinasi filter (misalnya Cabang + Kategori + Ambang Stok Rendah) untuk analisis yang lebih spesifik. Contoh: produk kategori "Bahan Baku" di cabang Jakarta dengan stok di bawah 50 unit.

**Q: Bagaimana cara menyiapkan data untuk rapat persediaan?**
A: Ekspor data ke Excel sebelum rapat persediaan untuk digunakan sebagai bahan diskusi. Filter data sesuai agenda rapat (per gudang, per kategori, atau hanya produk stok rendah).

**Q: Bagaimana cara membandingkan stok dengan periode sebelumnya?**
A: Meskipun Pemantauan Stok hanya menampilkan data terkini, Anda dapat membandingkan dengan ekspor sebelumnya untuk melihat tren perubahan stok dari waktu ke waktu.

**Q: Bagaimana cara mengidentifikasi produk prioritas untuk diisi ulang?**
A: Urutkan kolom Qty On Hand secara menaik (dari kecil ke besar) untuk melihat produk dengan stok paling sedikit. Urutkan kolom Stock Value secara menurun untuk melihat produk dengan nilai persediaan tertinggi.

**Q: Bagaimana cara berkoordinasi dengan tim pembelian?**
A: Bagikan data Item Stok Rendah kepada tim pembelian sebagai dasar pembuatan Pesanan Pembelian atau Permintaan Pembelian.

---

## Terkait

- [Panduan Pengguna: Mutasi Stok](user-guide-stock-movements.md)
- [Panduan Pengguna: Penyesuaian Stok](user-guide-stock-adjustments.md)
- [Panduan Pengguna: Stock Opname Persediaan](user-guide-inventory-stocktakes.md)
- [Panduan Pengguna: Laporan Nilai Persediaan](user-guide-inventory-purchase-asset-reports.md#laporan-nilai-persediaan)
- [Panduan Pengguna: Laporan Mutasi Stok](user-guide-inventory-purchase-asset-reports.md#laporan-mutasi-stok)
- [Panduan Pengguna: Laporan Selisih Stok Opname Persediaan](user-guide-inventory-purchase-asset-reports.md#selisih-stok-opname-persediaan)
- [Panduan Pengguna: Gudang](user-guide-warehouses.md)
- [Panduan Pengguna: Produk](user-guide-products.md)
