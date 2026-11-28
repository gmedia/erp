# Panduan: Dasbor Aset

## Gambaran Umum

Dasbor Aset adalah halaman khusus yang menampilkan ringkasan visual seluruh aset perusahaan dalam satu tampilan terintegrasi. Halaman ini dirancang untuk membantu manajer aset memantau kesehatan aset, perawatan yang akan datang, dan status garansi secara waktu nyata melalui kartu ringkasan, grafik distribusi, dan bagian peringatan. Dasbor Aset bersifat hanya baca dan tidak memiliki operasi CRUD.

Untuk mengakses Dasbor Aset, pengguna memerlukan izin akses `asset_dashboard`. Data yang ditampilkan berasal dari `GetAssetDashboardDataAction` dan dapat difilter berdasarkan cakupan cabang melalui trait `ResolvesBranchScope`.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Dasbor Aset | /asset-dashboard | Menampilkan ringkasan visual aset dengan kartu ringkasan, distribusi status, distribusi kategori, ringkasan kondisi, pemeliharaan mendatang, dan peringatan garansi |

## 1. Mengakses Dasbor Aset

### Langkah-langkah:

1. Masuk ke aplikasi dengan akun yang memiliki izin akses `asset_dashboard`.
2. Klik menu **Dasbor Aset** di bilah samping pada grup menu Aset atau akses langsung melalui URL `/asset-dashboard`.
3. Halaman Dasbor Aset akan menampilkan data aset terkini.

### Catatan:

- Halaman ini bersifat hanya baca. Untuk mengubah data aset, buka modul Aset atau Pemeliharaan Aset.
- Tombol **Muat Ulang Data** tersedia di bagian atas halaman untuk memperbarui data secara manual.

## 2. Memahami Kartu Ringkasan

Dasbor Aset menampilkan 4 kartu ringkasan di bagian atas yang menunjukkan statistik utama aset perusahaan:

### KPI yang Tersedia:

| KPI | Deskripsi | Warna Indikator |
|-----|-----------|-----------------|
| Total Aset | Jumlah total aset yang terdaftar dalam sistem | Biru |
| Harga Perolehan | Total nilai perolehan seluruh aset (harga pembelian) | Hijau (emerald) |
| Nilai Buku | Total nilai buku saat ini (nilai setelah depresiasi) | Indigo |
| Akumulasi Penyusutan | Total akumulasi depresiasi seluruh aset | Merah muda (rose) |

### Interpretasi Nilai:

- **Total Aset**: Menunjukkan volume aset yang dikelola. Nilai ini mencakup semua status aset (draf, aktif, perawatan, dihapus buku, hilang).
- **Harga Perolehan**: Nilai historis saat aset dibeli atau diperoleh. Angka ini statis dan tidak berubah sepanjang siklus hidup aset.
- **Nilai Buku**: Nilai estimasi saat ini setelah dikurangi depresiasi. Nilai ini dinamis dan berubah setiap kali proses penyusutan dijalankan.
- **Akumulasi Penyusutan**: Total penurunan nilai seluruh aset sejak perolehan. Semakin tinggi angka ini, semakin tua aset-aset perusahaan.

### Tips:

- Bandingkan Nilai Buku dengan Harga Perolehan untuk memahami rata-rata umur aset.
- Jika Akumulasi Penyusutan mendekati Harga Perolehan, banyak aset sudah mendekati nilai nol dan mungkin perlu diganti.

## 3. Membaca Grafik Distribusi Status

Diagram donat di bagian kiri menampilkan distribusi aset berdasarkan status.

### Status yang Ditampilkan:

| Status | Warna | Deskripsi |
|--------|-------|-----------|
| Draf | Abu-abu (#6B7280) | Aset dalam proses registrasi, belum aktif digunakan |
| Aktif | Hijau (#10B981) | Aset sedang digunakan secara normal |
| Perawatan | Oranye (#F59E0B) | Aset sedang dalam proses perbaikan atau pemeliharaan |
| Dihapus Buku | Merah (#EF4444) | Aset sudah dihapus dari inventaris (dijual/dibuang) |
| Hilang | Merah tua (#DC2626) | Aset hilang atau tidak ditemukan |

### Cara Membaca:

1. Lihat bagian tengah donat untuk total jumlah aset.
2. Perhatikan warna-warna yang membentuk donat untuk memahami proporsi setiap status.
3. Keterangan di bawah grafik menampilkan persentase setiap status.
4. Arahkan kursor atau klik pada bagian grafik untuk melihat rincian jumlah.

### Analisis yang Bisa Dilakukan:

- Proporsi Aktif yang tinggi menunjukkan aset dalam kondisi operasional baik.
- Proporsi Perawatan yang tinggi menunjukkan banyak aset butuh perhatian.
- Proporsi Draf yang signifikan menunjukkan proses registrasi aset belum selesai.
- Proporsi Dihapus Buku/Hilang menunjukkan perputaran aset tinggi atau masalah kendali persediaan.

## 4. Membaca Grafik Kategori Aset Teratas

Diagram batang di bagian kanan menampilkan 10 kategori aset teratas berdasarkan jumlah aset per kategori.

### Informasi yang Ditampilkan:

- Nama kategori aset (misalnya: Peralatan IT, Kendaraan, Furnitur)
- Jumlah aset per kategori
- Visualisasi bar horizontal untuk perbandingan

### Cara Membaca:

1. Bar yang lebih panjang menunjukkan kategori dengan jumlah aset lebih banyak.
2. Angka di sebelah kanan bar menunjukkan jumlah tepat per kategori.
3. Kategori diurutkan dari jumlah terbesar ke terkecil (10 teratas).

### Tips Analisis:

- Identifikasi kategori dengan jumlah aset tertinggi untuk prioritas pemantauan.
- Kategori dengan jumlah rendah bisa jadi kurang termanfaatkan atau belum terdata dengan baik.
- Gunakan informasi ini untuk perencanaan anggaran perolehan aset baru per kategori.

## 5. Memahami Ringkasan Kondisi

Bagian di bagian bawah menampilkan rincian kondisi fisik aset dalam 3 kategori:

### Kondisi yang Ditampilkan:

| Kondisi | Warna | Deskripsi |
|---------|-------|-----------|
| Baik | Hijau (#10B981) | Aset dalam kondisi prima, tidak ada masalah |
| Perlu Perbaikan | Oranye (#F59E0B) | Aset butuh perbaikan, masih bisa digunakan dengan batasan |
| Rusak | Merah (#EF4444) | Aset rusak, tidak bisa digunakan normal |

### Cara Membaca:

1. Bilah progres menunjukkan proporsi setiap kondisi.
2. Angka di sebelah kanan menunjukkan jumlah tepat aset per kondisi.
3. Persentase di sebelah kanan angka menunjukkan proporsi terhadap total aset yang punya data kondisi.

### Catatan:

- Kondisi hanya ditampilkan untuk aset yang memiliki data kondisi (kolom `condition` terisi).
- Aset dengan kondisi kosong tidak termasuk dalam perhitungan persentase.
- Bilah progres menggunakan warna yang sama dengan grafik status untuk konsistensi visual.

### Tips:

- Proporsi Baik yang tinggi menunjukkan program pemeliharaan efektif.
- Proporsi Perlu Perbaikan/Rusak yang tinggi menunjukkan butuh anggaran perawatan tambahan.
- Investigasi aset dengan kondisi Rusak untuk keputusan pembuangan atau perbaikan.

## 6. Melihat Pemeliharaan Mendatang

Bagian ini menampilkan daftar pemeliharaan yang sedang dijadwalkan atau sedang berjalan. Data difilter dari `AssetMaintenance` dengan status `scheduled` atau `in_progress`.

### Informasi per Item:

| Kolom | Deskripsi |
|-------|-----------|
| Asset Name | Nama aset yang akan/sedang dipelihara |
| Asset Code | Kode aset (pengenal unik) |
| Maintenance Type | Jenis pemeliharaan (preventif, korektif, peningkatan, dll.) |
| Lencana Status | Status pemeliharaan (Dijadwalkan / Sedang Berjalan) |
| Scheduled Date | Tanggal pemeliharaan dijadwalkan |

### Fitur:

- Tautan **Lihat Semua** di judul bagian menuju halaman `/asset-maintenances` untuk daftar lengkap.
- Area gulir untuk maksimal 5 item dengan gulir jika melebihi.
- Warna lencana: Dijadwalkan (default), Sedang Berjalan (sekunder).

### Cara Menggunakan:

1. Tinjau daftar perawatan yang akan datang.
2. Prioritaskan pemeliharaan dengan tanggal terdekat.
3. Klik tautan aset untuk menuju rincian aset.
4. Klik **Lihat Semua** untuk ke halaman Pemeliharaan Aset.

## 7. Memahami Peringatan Garansi

Bagian ini menampilkan daftar aset dengan garansi yang akan berakhir dalam 30 hari ke depan. Peringatan ini penting untuk perencanaan perpanjangan atau penggantian aset.

### Informasi per Item:

| Kolom | Deskripsi |
|-------|-----------|
| Asset Name | Nama aset dengan garansi yang mendekati kedaluwarsa |
| Asset Code | Kode aset (tautan ke rincian aset) |
| Warranty End Date | Tanggal garansi berakhir |
| Days Left Badge | Jumlah hari tersisa sebelum garansi kedaluwarsa |

### Interpretasi Lencana:

- **Lencana merah (destruktif)**: 7 hari atau kurang tersisa (kritis)
- **Lencana oranye (sekunder)**: 8-30 hari tersisa (peringatan)

### Cara Menggunakan:

1. Tinjau daftar aset dengan garansi yang mendekati kedaluwarsa.
2. Prioritaskan aset dengan lencana merah (kritis).
3. Klik nama aset untuk menuju rincian dan meninjau ketentuan garansi.
4. Koordinasikan dengan pemasok untuk perpanjangan atau perencanaan penggantian.

### Tips:

- Aset dengan garansi yang akan berakhir dan kondisi Perlu Perbaikan/Rusak butuh prioritas keputusan.
- Tinjau harga perolehan vs biaya penggantian untuk aset dengan garansi yang akan berakhir.
- Gunakan peringatan ini untuk perencanaan anggaran perpanjangan garansi atau pengadaan aset baru.

## 8. Alur Kerja Penggunaan Dasbor Aset

```
Masuk
   |
   v
Buka Dasbor Aset (/asset-dashboard)
   |
   v
Muat Ulang Data (opsional)
   |
   v
Tinjau Kartu Ringkasan
   |
   v
Analisis Distribusi Status
   |
   v
Tinjau Kategori Aset Teratas
   |                    |
   v                    v
Periksa Ringkasan Kondisi   |
   |                    |
   v                    v
Tinjau Pemeliharaan Mendatang
   |                    |
   v                    v
Cek Peringatan Garansi
   |
   v
Buka modul terkait
(Aset, Pemeliharaan Aset, Penyusutan Aset)
   |
   v
Rencana Tindakan & Pengambilan Keputusan
```

## 9. Skenario Penggunaan Umum

### Skenario 1: Pemantauan Harian Kondisi Aset

1. Buka Dasbor Aset setiap pagi.
2. Tinjau Kartu Ringkasan untuk perubahan signifikan.
3. Cek Distribusi Status untuk anomali (misalnya peningkatan Perawatan).
4. Tinjau Ringkasan Kondisi untuk aset Perlu Perbaikan/Rusak baru.
5. Catat aset yang butuh tindak lanjut.

### Skenario 2: Perencanaan Pemeliharaan Mingguan

1. Buka Dasbor Aset.
2. Fokus pada bagian Pemeliharaan Mendatang.
3. Tinjau pemeliharaan yang dijadwalkan untuk minggu ini.
4. Koordinasi dengan tim pemeliharaan untuk alokasi sumber daya.
5. Pastikan pemeliharaan dengan tanggal terdekat sudah disiapkan.

### Skenario 3: Tinjauan Garansi Bulanan

1. Buka Dasbor Aset awal bulan.
2. Tinjau bagian Peringatan Garansi.
3. Identifikasi aset dengan garansi yang akan berakhir bulan ini.
4. Daftar aset yang butuh perpanjangan atau penggantian.
5. Koordinasi dengan pemasok dan keuangan untuk persetujuan anggaran.

### Skenario 4: Penilaian Kesehatan Aset

1. Buka Dasbor Aset.
2. Tinjau Ringkasan Kondisi untuk rincian kondisi.
3. Jika proporsi Baik rendah (< 70%), investigasi penyebabnya.
4. Cek Distribusi Status untuk proporsi Perawatan.
5. Tinjau Pemeliharaan Mendatang untuk tunggakan pemeliharaan.
6. Buat rencana tindakan untuk meningkatkan skor kesehatan aset.

### Skenario 5: Perencanaan Anggaran Berbasis Kategori

1. Buka Dasbor Aset.
2. Tinjau Kategori Aset Teratas untuk distribusi per kategori.
3. Identifikasi kategori dengan jumlah aset tertinggi (potensi biaya pemeliharaan).
4. Kombinasikan dengan Ringkasan Kondisi per kategori (rujuk silang via daftar Aset).
5. Estimasi anggaran perawatan per kategori untuk periode berikutnya.

## FAQ & Tips

### Apakah data Dasbor Aset real-time?

Data Dasbor Aset diambil dari database pada saat halaman dibuka. Tidak ada penyegaran otomatis. Gunakan tombol **Muat Ulang Data** untuk memperbarui data manual.

### Bagaimana cara mengubah cakupan cabang yang ditampilkan?

Cakupan cabang ditentukan oleh izin akses pengguna dan parameter permintaan. Jika pengguna memiliki akses multi-cabang, data dapat difilter melalui pemilih cabang jika tersedia. Hubungi administrator untuk konfigurasi akses cabang.

### Mengapa beberapa aset tidak muncul di Peringatan Garansi?

Peringatan Garansi hanya menampilkan aset dengan kriteria:
- Status = aktif
- Tanggal akhir garansi tidak kosong
- Tanggal akhir garansi dalam rentang 0-30 hari dari hari ini
- Garansi belum kedaluwarsa (tanggal akhir garansi >= hari ini)

Aset dengan garansi sudah kedaluwarsa atau tanggal akhir garansi kosong tidak muncul di peringatan.

### Apakah Dasbor Aset bisa diekspor?

Dasbor Aset tidak memiliki fitur ekspor langsung. Untuk kebutuhan pelaporan, gunakan fitur ekspor di modul:
- Aset (ekspor daftar aset)
- Pemeliharaan Aset (ekspor catatan perawatan)
- Laporan Register Aset (laporan rincian aset)
- Laporan Nilai Buku & Penyusutan (laporan nilai buku)

### Mengapa saya tidak bisa mengakses Dasbor Aset?

Pastikan akun Anda memiliki izin akses `asset_dashboard`. Hubungi administrator sistem untuk memverifikasi dan menambahkan izin akses jika diperlukan.

### Bagaimana cara menambah aset baru dari Dasbor Aset?

Dasbor Aset bersifat hanya baca. Untuk menambah aset baru:
1. Buka menu **Aset** di bilah samping.
2. Gunakan fitur Tambah Aset di modul Aset.
3. Kembali ke Dasbor Aset untuk meninjau hasil.

### Apakah proses penyusutan mempengaruhi data Dasbor Aset?

Ya. Setelah proses penyusutan dijalankan:
- Nilai Buku di Kartu Ringkasan akan berubah (berkurang)
- Akumulasi Penyusutan di Kartu Ringkasan akan berubah (bertambah)
- Distribusi Status bisa berubah jika status aset berubah

Muat ulang Dasbor Aset setelah proses penyusutan untuk melihat data terbaru.

### Mengapa Ringkasan Kondisi menampilkan "No condition data available"?

Kondisi hanya ditampilkan jika aset memiliki kolom `condition` yang terisi. Jika semua aset memiliki condition null atau kosong, Ringkasan Kondisi menampilkan tampilan kosong. Perbarui kondisi aset via Profil Aset atau modul Stock Opname Aset.

### Bagaimana cara mengetahui riwayat pemeliharaan aset dari Dasbor Aset?

Dasbor Aset hanya menampilkan perawatan mendatang. Untuk riwayat perawatan:
1. Klik nama aset di bagian Pemeliharaan Mendatang.
2. Buka Profil Aset.
3. Tinjau riwayat pemeliharaan di rincian aset.

Atau buka langsung modul **Pemeliharaan Aset** untuk memfilter riwayat per aset.

### Tips Optimasi Penggunaan Dasbor Aset

1. **Pemeriksaan rutin**: Buka Dasbor Aset minimal 1x per hari untuk pemantauan proaktif.
2. **Prioritaskan peringatan**: Lencana merah di Peringatan Garansi butuh tindakan segera.
3. **Rujuk silang**: Kombinasikan data dari dasbor dengan laporan rincian untuk keputusan yang tepat.
4. **Dokumentasikan anomali**: Catat perubahan signifikan untuk analisis tren.
5. **Integrasikan dengan alur kerja**: Gunakan dasbor sebagai titik awal, lanjutkan ke modul terkait untuk tindakan.
6. **Tinjau sebelum proses penyusutan**: Cek Dasbor Aset sebelum menjalankan proses penyusutan untuk perbandingan dasar.
7. **Koordinasi dengan tim**: Bagikan tampilan dasbor dengan tim pemeliharaan dan keuangan untuk keselarasan.

## FAQ & Tips

**Q:** Bagaimana cara membaca grafik distribusi status aset (diagram donat) dengan benar?

**J:** Grafik donat menampilkan proporsi aset berdasarkan status (Draf, Aktif, Perawatan, Dihapus Buku, Hilang). Angka di tengah donat adalah total aset. Setiap irisan berwarna mewakili satu status — semakin lebar irisan, semakin banyak aset dengan status tersebut. Keterangan di bawah grafik menunjukkan persentase tepat. Jika irisan Aktif dominan (di atas 70%), mayoritas aset dalam kondisi operasional baik. Jika irisan Perawatan melebar dari waktu ke waktu, ini sinyal peningkatan beban perbaikan yang perlu investigasi. Klik atau arahkan kursor pada irisan untuk melihat jumlah tepat.

**Q:** Apa arti setiap status kondisi aset dan kapan status tersebut berubah?

**J:** Kondisi aset memiliki tiga nilai: Baik (hijau) — aset berfungsi normal tanpa masalah; Perlu Perbaikan (oranye) — aset masih bisa digunakan tetapi memerlukan perbaikan; Rusak (merah) — aset rusak dan tidak dapat digunakan secara normal. Status kondisi diperbarui melalui modul Stock Opname Aset (saat stock opname) atau melalui Profil Aset. Kondisi tidak berubah otomatis — harus diperbarui manual oleh pengguna yang berwenang. Jika Ringkasan Kondisi menampilkan "No condition data available", artinya belum ada aset yang memiliki data kondisi terisi.

**Q:** Bagaimana cara memfilter dasbor berdasarkan cabang atau kategori tertentu?

**J:** Filter cabang ditentukan oleh izin akses pengguna melalui `ResolvesBranchScope`. Jika pengguna memiliki akses multi-cabang, data yang ditampilkan sudah otomatis difilter berdasarkan cakupan cabang yang berlaku. Untuk melihat data per kategori, dasbor menampilkan Kategori Aset Teratas (10 kategori teratas) sebagai diagram batang — ini adalah filter visual bawaan. Jika Anda membutuhkan filter lebih rinci (kategori spesifik, rentang tanggal, lokasi), gunakan modul Laporan Register Aset yang memiliki filter lanjutan lengkap.

**Q:** Kapan Peringatan Garansi muncul dan bagaimana cara menindaklanjutinya?

**J:** Peringatan Garansi muncul otomatis untuk aset dengan kriteria: status Aktif, memiliki garansi end date yang valid, dan garansi akan berakhir dalam 0-30 hari ke depan. Lencana merah (destruktif) menandakan 7 hari atau kurang — ini prioritas kritis. Lencana oranye menandakan 8-30 hari — ini peringatan. Langkah tindak lanjut: (1) klik nama aset untuk melihat rincian ketentuan garansi, (2) hubungi pemasok untuk informasi perpanjangan, (3) evaluasi apakah aset perlu diganti atau diperpanjang garansinya, (4) koordinasikan dengan bagian keuangan untuk anggaran perpanjangan atau pengadaan aset pengganti. Aset dengan garansi sudah kedaluwarsa TIDAK muncul di peringatan ini.

**Q:** Bagaimana data dasbor diperbarui dan seberapa sering?

**J:** Data Dasbor Aset diambil dari database secara waktu nyata setiap kali halaman dibuka (sesuai permintaan). Tidak ada penyegaran otomatis berkala — Anda harus klik tombol Muat Ulang Data atau muat ulang halaman (F5) untuk mendapatkan data terbaru. Data yang ditampilkan bersumber dari tabel assets, asset_maintenances, dan hasil kalkulasi depresiasi. Setelah menjalankan proses penyusutan, menambah aset baru, mengubah status aset, atau membuat catatan perawatan baru, selalu muat ulang dasbor untuk melihat perubahan.

**Q:** Apa perbedaan antara Dasbor Aset dengan Laporan Register Aset?

**J:** Dasbor Aset adalah tampilan ringkasan visual (tingkat tinggi) dengan kartu ringkasan, grafik distribusi, dan bagian peringatan — dirancang untuk pemantauan cepat dan identifikasi anomali. Laporan Register Aset (`/reports/assets/register`) adalah laporan tabel rinci dengan filter lanjutan (kategori, cabang, status, rentang tanggal) dan fitur ekspor ke Excel — dirancang untuk analisis mendalam dan pelaporan. Gunakan dasbor untuk pemeriksaan harian dan kesadaran situasi. Gunakan Laporan Register Aset untuk audit, rekonsiliasi, dan pelaporan ke manajemen.

**Q:** Tips memanfaatkan Dasbor Aset untuk pengambilan keputusan manajemen?

**J:** (1) Tinjau Kartu Ringkasan setiap awal minggu — bandingkan Nilai Buku vs Harga Perolehan untuk menilai kesehatan portofolio aset. (2) Jika Akumulasi Penyusutan mendekati Harga Perolehan, siapkan anggaran untuk penggantian aset. (3) Pantau Distribusi Status bulanan — tren peningkatan Perawatan menandakan perlu evaluasi program perawatan preventif. (4) Gunakan Peringatan Garansi sebagai pemicu untuk meninjau kontrak pemasok dan negosiasi perpanjangan. (5) Rujuk silang Kategori Aset Teratas dengan Ringkasan Kondisi — kategori dengan jumlah besar dan kondisi Perlu Perbaikan tinggi adalah prioritas anggaran perawatan. (6) Sebelum mengajukan pengadaan aset baru, cek dasbor untuk memastikan tidak ada aset yang ada yang kurang termanfaatkan. (7) Dokumentasikan cuplikan dasbor bulanan untuk analisis tren jangka panjang.

**Q:** Apakah Dasbor Aset bisa menampilkan data historis atau perbandingan periode sebelumnya?

**J:** Tidak. Dasbor Aset hanya menampilkan data terkini (kondisi saat ini) — bukan data historis atau perbandingan antar periode. Untuk analisis tren dan perbandingan periode, gunakan: (1) Laporan Nilai Buku & Penyusutan untuk melihat perubahan nilai buku dari waktu ke waktu, (2) Laporan Register Aset dengan filter tanggal untuk cuplikan historis, (3) Laporan Biaya Pemeliharaan untuk analisis biaya pemeliharaan per periode. Tips: ambil tangkapan layar atau catat angka KPI dari dasbor secara berkala (mingguan/bulanan) untuk membuat tren manual.

**Q:** Bagaimana jika grafik Kategori Aset Teratas tidak menampilkan kategori yang saya harapkan?

**J:** Kategori Aset Teratas hanya menampilkan 10 kategori dengan jumlah aset terbanyak. Jika kategori Anda tidak muncul, kemungkinan: (1) jumlah aset di kategori tersebut lebih sedikit dibanding 10 kategori teratas, (2) aset di kategori tersebut belum terdaftar dengan benar (cek di modul Aset), atau (3) kategori tidak memiliki aset sama sekali. Untuk melihat SEMUA kategori termasuk yang jumlahnya kecil, buka modul Kategori Aset (`/asset-categories`) untuk daftar lengkap, atau gunakan Laporan Register Aset yang menampilkan seluruh data tanpa batasan 10 teratas.

**Q:** Apakah ada batasan jumlah data yang ditampilkan di dasbor?

**J:** Kartu Ringkasan dan grafik (Distribusi Status, Kategori Aset Teratas, Ringkasan Kondisi) menampilkan SELURUH data aset tanpa batasan jumlah — data diagregasi dari semua aset yang dapat diakses oleh pengguna. Pemeliharaan Mendatang menampilkan maksimal 5 item dengan area gulir jika lebih banyak. Peringatan Garansi juga menampilkan maksimal 5 item. Jika Anda membutuhkan daftar lengkap (lebih dari 5 item), klik tautan Lihat Semua pada bagian terkait untuk menuju modul penuh (Pemeliharaan Aset atau Aset).
