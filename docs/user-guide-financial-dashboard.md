# Panduan: Dasbor Keuangan

> **Disambiguasi:** Ini **bukan** beranda `/dashboard`. Beranda hanya menampilkan total pelanggan/karyawan/pemasok/aset — lihat `user-guide-dashboard.md`. Dasbor Keuangan = KPI keuangan di `/financial-dashboard`.

## Gambaran Umum

Dasbor Keuangan adalah halaman khusus yang menampilkan Key Performance Indicator (KPI) keuangan perusahaan secara komprehensif. Halaman ini dirancang untuk memberikan gambaran mendalam mengenai kesehatan finansial bisnis melalui 7 kartu KPI dengan perbandingan Year-over-Year (YoY), grafik pendapatan vs pengeluaran bulanan, ringkasan arus kas, dan rincian pengeluaran teratas. Dasbor Keuangan bersifat hanya baca dan tidak memiliki operasi CRUD.

Untuk mengakses Dasbor Keuangan, pengguna memerlukan izin akses `financial_dashboard`. Data yang ditampilkan berasal dari `GetFinancialDashboardDataAction` dan `FinancialReportService::getMonthlyTrends`, dengan kemampuan filter berdasarkan tahun fiskal dan perbandingan otomatis dengan tahun sebelumnya.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Dasbor Keuangan | /financial-dashboard | Menampilkan KPI keuangan dengan perbandingan YoY, grafik pendapatan vs pengeluaran 12 bulan, ringkasan arus kas, dan rincian pengeluaran teratas |

## 1. Mengakses Dasbor Keuangan

### Langkah-langkah:

1. Masuk ke aplikasi dengan akun yang memiliki izin akses `financial_dashboard`.
2. Klik menu **Dasbor Keuangan** di bilah samping pada grup menu Akuntansi atau akses langsung melalui URL `/financial-dashboard`.
3. Halaman Dasbor Keuangan akan menampilkan data keuangan terkini.

## 2. Memahami Kartu KPI

Dasbor Keuangan menampilkan 7 kartu KPI di bagian atas yang menunjukkan kondisi keuangan utama:

### KPI yang Tersedia:

| KPI | Deskripsi |
|-----|-----------|
| Pendapatan | Total pendapatan untuk tahun fiskal yang dipilih |
| Beban | Total pengeluaran untuk tahun fiskal yang dipilih |
| Laba Bersih | Selisih antara Pendapatan dan Beban (laba bersih) |
| Aset | Total nilai aset perusahaan |
| Liabilitas | Total kewajiban perusahaan |
| Ekuitas | Total ekuitas perusahaan |
| Saldo Kas | Saldo kas saat ini |

Setiap kartu KPI dilengkapi dengan lencana Year-over-Year (YoY) yang menunjukkan perubahan persentase dibandingkan tahun fiskal sebelumnya.

### Interpretasi Lencana YoY:

- **Hijau (positif)**: Peningkatan dibandingkan tahun sebelumnya
- **Merah (negatif)**: Penurunan dibandingkan tahun sebelumnya
- **Abu-abu**: Tidak ada data perbandingan dari tahun sebelumnya

### Catatan Khusus:

- Lencana YoY dihitung secara otomatis berdasarkan tahun fiskal sebelumnya yang dipilih sistem.
- Untuk Laba Bersih, lencana hijau menunjukkan profitabilitas meningkat, sedangkan lencana merah menunjukkan profitabilitas menurun atau kerugian meningkat.

## 3. Menggunakan Filter Tahun Fiskal

Dasbor Keuangan menyediakan pemilih tahun fiskal untuk memfilter data yang ditampilkan.

### Langkah-langkah:

1. Temukan daftar pilihan **Tahun Fiskal** di bagian atas halaman.
2. Klik daftar pilihan untuk melihat daftar tahun fiskal yang tersedia.
3. Pilih tahun fiskal yang diinginkan.
4. Data Dasbor Keuangan akan otomatis diperbarui sesuai tahun fiskal yang dipilih.

### Fitur Perbandingan Otomatis:

Saat tahun fiskal dipilih, sistem secara otomatis memilih tahun fiskal sebelumnya sebagai perbandingan untuk lencana YoY. Fitur ini memastikan perbandingan selalu tersedia tanpa perlu memilih manual.

### Catatan:

- Sistem secara otomatis memilih tahun fiskal yang paling relevan saat pertama kali membuka Dasbor Keuangan. Tahun fiskal dengan entri jurnal yang sudah diposting akan diprioritaskan.
- Hanya tahun fiskal dengan status `open` yang muncul di daftar pilihan.

## 4. Membaca Grafik Pendapatan vs Pengeluaran

Diagram batang menampilkan perbandingan pendapatan dan pengeluaran bulanan selama 12 bulan dalam tahun fiskal yang dipilih.

### Cara Membaca:

- **Bar biru**: Pendapatan per bulan
- **Bar oranye**: Pengeluaran per bulan
- **Sumbu X**: Bulan (Jan - Des atau sesuai periode tahun fiskal)
- **Sumbu Y**: Nilai dalam mata uang yang digunakan

### Langkah-langkah:

1. Arahkan kursor ke salah satu bar untuk melihat nilai rincian pada tooltip.
2. Bandingkan tinggi bar Pendapatan dan Pengeluaran untuk melihat profitabilitas per bulan.
3. Identifikasi pola musiman dari fluktuasi grafik.
4. Perhatikan bulan-bulan dengan selisih terbesar antara Pendapatan dan Pengeluaran.

### Analisis yang Bisa Dilakukan:

- **Profitabilitas bulanan**: Bulan dengan bar Pendapatan lebih tinggi menunjukkan laba.
- **Pola musiman**: Identifikasi bulan dengan pendapatan tertinggi dan terendah.
- **Tren pengeluaran**: Lihat apakah pengeluaran meningkat di bulan-bulan tertentu.

## 5. Melihat Ringkasan Arus Kas

Bagian Ringkasan Arus Kas menampilkan ringkasan arus kas perusahaan untuk tahun fiskal yang dipilih.

### Informasi yang Ditampilkan:

| Komponen | Deskripsi |
|----------|-----------|
| Saldo Awal | Saldo kas awal periode tahun fiskal |
| Arus Kas Masuk | Total arus kas masuk selama periode |
| Arus Kas Keluar | Total arus kas keluar selama periode |
| Saldo Akhir | Saldo kas akhir periode tahun fiskal |

### Cara Membaca:

1. Lihat Saldo Awal untuk memahami posisi kas awal.
2. Bandingkan Arus Kas Masuk dengan Arus Kas Keluar untuk melihat arus kas bersih.
3. Saldo Akhir menunjukkan posisi kas akhir setelah seluruh transaksi.

### Laporan Arus Kas per Aktivitas (`/reports/cash-flow`)

Laporan arus kas membagi perubahan kas menjadi tiga aktivitas. Setiap jurnal berstatus diposting yang menyentuh akun kas dikelompokkan menurut akun lawannya:

| Aktivitas | Akun lawan |
|-----------|------------|
| Operasi | Selain aset tetap, pinjaman jangka panjang, dan ekuitas |
| Investasi | Aset tetap dan akumulasi penyusutan |
| Pendanaan | Pinjaman jangka panjang dan ekuitas |

- Transfer antar akun kas tidak dihitung, karena saling meniadakan.
- Jumlah ketiga aktivitas sama dengan kenaikan bersih kas periode.
- Saldo kas awal adalah mutasi kas diposting sebelum tanggal mulai tahun fiskal. Saldo kas akhir = saldo awal + kenaikan bersih.

### Catatan:

- Ringkasan Arus Kas dihitung berdasarkan transaksi aktual yang sudah diposting.
- Jika Saldo Akhir lebih rendah dari Saldo Awal, perusahaan mengalami arus kas keluar bersih.

## 6. Menganalisis Rincian Pengeluaran Teratas

Bagian ini menampilkan rincian pengeluaran berdasarkan kategori untuk tahun fiskal yang dipilih.

### Informasi yang Ditampilkan:

- Nama kategori akun pengeluaran
- Nilai total per kategori
- Persentase terhadap total pengeluaran
- Visualisasi bar atau grafik untuk perbandingan

### Langkah-langkah:

1. Lihat daftar kategori pengeluaran teratas.
2. Identifikasi kategori dengan kontribusi terbesar terhadap total pengeluaran.
3. Bandingkan proporsi antar kategori.
4. Gunakan informasi ini untuk analisis dan perencanaan anggaran.

### Tips Analisis:

- Kategori dengan persentase tertinggi adalah target utama untuk efisiensi biaya.
- Bandingkan dengan periode sebelumnya untuk melihat tren pengeluaran per kategori.
- Identifikasi kategori yang mengalami peningkatan signifikan untuk investigasi lebih lanjut.

## 7. Alur Kerja Penggunaan Dasbor Keuangan

```
Masuk
   |
   v
Buka Dasbor Keuangan (/financial-dashboard)
   |
   v
Pilih Tahun Fiskal <--|
   |                   |
   v                   |
Lihat Kartu KPI       |
   |                   |
   v                   |
Analisis Lencana YoY -|
   |                   |
   v                   |
Baca Grafik Pendapatan vs Pengeluaran
   |                   |
   v                   |
Tinjau Ringkasan Arus Kas
   |                   |
   v                   |
Analisis Rincian Pengeluaran Teratas
   |
   v
Ambil Keputusan Bisnis
```

## 8. Skenario Penggunaan Umum

### Skenario 1: Tinjauan Kinerja Keuangan Tahunan

1. Buka Dasbor Keuangan.
2. Pilih tahun fiskal yang ingin dianalisis.
3. Perhatikan kartu KPI untuk melihat gambaran umum.
4. Analisis lencana YoY untuk memahami tren perubahan.
5. Telusuri grafik Pendapatan vs Pengeluaran untuk mengidentifikasi pola bulanan.
6. Catat bulan-bulan dengan performa terbaik dan terburuk.

### Skenario 2: Persiapan Laporan Manajemen

1. Buka Dasbor Keuangan.
2. Pilih tahun fiskal sesuai periode laporan.
3. Catat nilai-nilai KPI yang relevan.
4. Tangkap layar grafik Pendapatan vs Pengeluaran untuk presentasi.
5. Ambil data Ringkasan Arus Kas untuk laporan arus kas.
6. Gunakan Rincian Pengeluaran Teratas untuk analisis pengeluaran.

### Skenario 3: Identifikasi Area Penghematan

1. Buka Dasbor Keuangan.
2. Perhatikan KPI Beban dan lencana YoY.
3. Jika Beban naik signifikan (lencana merah), buka Rincian Pengeluaran Teratas.
4. Identifikasi kategori dengan pertumbuhan terbesar.
5. Lakukan investigasi lebih lanjut pada kategori tersebut melalui modul Entri Jurnal atau laporan rincian.

### Skenario 4: Analisis Profitabilitas Bulanan

1. Buka Dasbor Keuangan.
2. Fokus pada grafik Pendapatan vs Pengeluaran.
3. Identifikasi bulan-bulan dengan laba tertinggi (Pendapatan jauh di atas Pengeluaran).
4. Identifikasi bulan-bulan dengan laba terendah atau rugi.
5. Korelasikan dengan peristiwa atau aktivitas bisnis pada bulan tersebut.
6. Gunakan wawasan untuk perencanaan bulan serupa di tahun berikutnya.

## FAQ & Tips

### Apakah data Dasbor Keuangan real-time?

Data Dasbor Keuangan diambil dari database pada saat halaman dibuka atau filter diubah. Tidak ada penyegaran otomatis. Untuk melihat data terbaru, muat ulang halaman atau ubah filter tahun fiskal.

### Mengapa beberapa KPI menampilkan lencana abu-abu?

Lencana abu-abu menunjukkan tidak ada data perbandingan dari tahun fiskal sebelumnya. Hal ini bisa terjadi jika tahun fiskal yang dipilih adalah tahun pertama dalam sistem atau data tahun sebelumnya belum tersedia.

### Bagaimana cara mengubah mata uang yang ditampilkan?

Mata uang yang ditampilkan mengikuti pengaturan regional di Pengaturan Admin. Hubungi administrator untuk mengubah konfigurasi mata uang.

### Apakah Dasbor Keuangan bisa diekspor?

Dasbor Keuangan tidak memiliki fitur ekspor langsung. Untuk kebutuhan pelaporan, gunakan fitur ekspor di masing-masing laporan keuangan seperti Neraca, Laba Rugi, atau Laporan Arus Kas.

### Mengapa saya tidak bisa mengakses Dasbor Keuangan?

Pastikan akun Anda memiliki izin akses `financial_dashboard`. Hubungi administrator sistem untuk memverifikasi dan menambahkan izin akses jika diperlukan.

### Apakah grafik bisa diperbesar atau difilter per bulan?

Grafik Pendapatan vs Pengeluaran menampilkan data 12 bulan dalam satu tampilan. Fitur perbesar atau filter per bulan tidak tersedia. Untuk analisis rincian per bulan, gunakan laporan rincian seperti Laba Rugi atau Buku Besar.

### Apa perbedaan antara Dasbor utama dan Dasbor Keuangan?

Dasbor utama (URL `/`) menampilkan ringkasan keuangan umum untuk tinjauan cepat. Dasbor Keuangan (URL `/financial-dashboard`) menampilkan analisis keuangan yang lebih mendalam dengan 7 kartu KPI, grafik 12 bulan, ringkasan arus kas, dan rincian pengeluaran. Dasbor Keuangan cocok untuk analisis dan pelaporan keuangan yang lebih rinci.

### Bagaimana lencana YoY dihitung?

Lencana YoY dihitung dengan membandingkan nilai KPI tahun fiskal yang dipilih dengan tahun fiskal sebelumnya. Rumus: ((Nilai Tahun Ini - Nilai Tahun Lalu) / Nilai Tahun Lalu) x 100%. Jika nilai tahun lalu adalah 0 atau tidak tersedia, lencana akan menampilkan abu-abu.

### Tips Optimasi Penggunaan Dasbor Keuangan

1. **Akses rutin**: Buka Dasbor Keuangan secara berkala untuk memantau perubahan keuangan.
2. **Perhatikan lencana YoY**: Lencana YoY memberikan konteks apakah performa membaik atau memburuk.
3. **Bandingkan dengan laporan rincian**: Gunakan Dasbor Keuangan sebagai titik awal, lalu telusuri laporan rincian untuk analisis mendalam.
4. **Catat anomali**: Jika ada lonjakan atau penurunan signifikan, catat dan investigasi lebih lanjut melalui modul terkait.
5. **Manfaatkan filter tahun fiskal**: Bandingkan performa antar tahun dengan mengganti tahun fiskal.
6. **Integrasikan dengan pengambilan keputusan**: Gunakan data dari Dasbor Keuangan untuk mendukung keputusan bisnis.

**Q: Bagaimana cara membaca KPI Pendapatan dengan benar?**

KPI Pendapatan menampilkan total pendapatan untuk tahun fiskal yang dipilih. Nilai ini diambil dari akun-akun dengan tipe income yang sudah diposting di entri jurnal. Lencana di sisi kanan menunjukkan persentase perubahan dibandingkan tahun sebelumnya. Lencana hijau berarti pendapatan naik, lencana merah berarti pendapatan turun, dan lencana abu-abu berarti tidak ada data perbandingan. Untuk analisis mendalam, klik laporan Laba Rugi.

**Q: Apa arti KPI Laba Bersih dan bagaimana interpretasinya?**

Laba Bersih adalah selisih antara total Pendapatan dan total Beban. Nilai positif menunjukkan laba bersih, sedangkan nilai negatif menunjukkan kerugian. Lencana YoY pada Laba Bersih perlu dibaca dengan hati-hati: lencana hijau bisa berarti laba meningkat ATAU kerugian berkurang. Lencana merah bisa berarti laba menurun ATAU kerugian membesar. Selalu cek nilai absolutnya untuk memahami kondisi riil perusahaan.

**Q: Bagaimana cara membaca KPI Aset, Liabilitas, dan Ekuitas secara terpadu?**

Ketiga KPI ini membentuk persamaan akuntansi dasar: Aset = Liabilitas + Ekuitas. Aset menunjukkan total kekayaan perusahaan. Liabilitas menunjukkan total utang dan kewajiban. Ekuitas menunjukkan nilai kepemilikan pemegang saham. Jika Aset tumbuh lebih cepat dari Liabilitas, perusahaan dalam kondisi sehat. Jika Liabilitas tumbuh lebih cepat dari Aset, waspadai risiko keuangan. Bandingkan rasio Utang terhadap Ekuitas dengan industri sejenis.

**Q: Apa yang dimaksud dengan Saldo Kas dan bagaimana berbeda dengan Laba Bersih?**

Saldo Kas menunjukkan saldo kas aktual di rekening perusahaan saat ini. Laba Bersih adalah laba akuntansi dari selisih pendapatan dan beban. Perusahaan bisa laba tapi saldo kas rendah jika banyak piutang belum tertagih. Sebaliknya, perusahaan bisa rugi tapi saldo kas tinggi karena ada investasi modal atau pinjaman. Keduanya harus dibaca bersamaan untuk memahami kondisi keuangan yang utuh.

**Q: Bagaimana cara memilih tahun fiskal yang tepat untuk analisis?**

Daftar pilihan Tahun Fiskal di bagian atas memungkinkan pemilihan tahun fiskal. Sistem otomatis memilih tahun dengan entri jurnal diposting terbanyak saat pertama kali membuka halaman. Untuk analisis tren, pilih tahun berjalan dan bandingkan lencana YoY dengan tahun sebelumnya. Untuk audit atau pelaporan historis, pilih tahun yang sesuai dengan periode yang diperlukan. Hanya tahun fiskal dengan status terbuka yang muncul di daftar.

**Q: Bagaimana cara membaca grafik Pendapatan vs Pengeluaran yang efektif?**

Diagram batang menampilkan 12 bulan dalam tahun fiskal. Bar biru adalah Pendapatan, bar oranye adalah Pengeluaran. Arahkan kursor ke bar untuk melihat nilai rincian. Perhatikan bulan-bulan dengan selisih terlebar antara Pendapatan dan Pengeluaran, ini menunjukkan laba tertinggi. Bulan dengan Pengeluaran lebih tinggi dari Pendapatan menunjukkan kerugian. Identifikasi pola musiman seperti lonjakan pendapatan di akhir tahun atau peningkatan pengeluaran di bulan tertentu.

**Q: Apa yang harus dilakukan jika data di Dasbor Keuangan tidak muncul?**

Jika KPI menampilkan nol atau kosong, periksa beberapa hal berikut. Pastikan ada entri jurnal yang sudah diposting untuk tahun fiskal yang dipilih. Pastikan akun-akun dengan tipe pendapatan, beban, aset, liabilitas, dan ekuitas sudah dikonfigurasi dengan benar. Cek apakah periode tahun fiskal sudah dimulai dan ada transaksi. Jika tetap bermasalah, hubungi administrator untuk memverifikasi konfigurasi COA dan data entri jurnal.

**Q: Bagaimana cara memuat ulang data Dasbor Keuangan?**

Dasbor Keuangan tidak memiliki penyegaran otomatis. Untuk mendapatkan data terbaru, muat ulang halaman browser atau ubah filter tahun fiskal dan kembalikan ke semula. Data diambil dari database setiap kali halaman dibuka atau filter diubah. Jika ada entri jurnal baru yang baru saja diposting, muat ulang halaman untuk melihat perubahannya tercermin di KPI dan grafik.

**Q: Bagaimana cara menggunakan Ringkasan Arus Kas untuk analisis likuiditas?**

Ringkasan Arus Kas menampilkan Saldo Awal, Arus Kas Masuk, Arus Kas Keluar, dan Saldo Akhir. Bandingkan Arus Kas Masuk dan Arus Kas Keluar untuk memahami arus kas bersih. Jika Arus Kas Keluar lebih besar, perusahaan mengalami arus kas keluar bersih dan perlu memantau likuiditas. Saldo Akhir yang menurun dari periode sebelumnya menunjukkan posisi kas yang semakin ketat. Gunakan informasi ini untuk perencanaan pengelolaan kas dan modal kerja.

**Q: Apa perbedaan antara Dasbor Keuangan dan Dasbor Umur Piutang?**

Dasbor Keuangan fokus pada kinerja keuangan keseluruhan: pendapatan, beban, laba, dan posisi neraca. Dasbor Umur Piutang fokus pada piutang dan utang yang sudah jatuh tempo. Dasbor Keuangan menunjukkan gambaran makro kesehatan finansial, sedangkan Dasbor Umur Piutang menunjukkan risiko penagihan dan pembayaran. Gunakan keduanya secara bersamaan untuk memahami kinerja dan risiko keuangan perusahaan secara komprehensif.

**Q: Bagaimana cara menggunakan Rincian Pengeluaran Teratas untuk efisiensi biaya?**

Rincian Pengeluaran Teratas menampilkan kategori pengeluaran terbesar dengan persentase terhadap total. Kategori dengan persentase tertinggi adalah target utama untuk efisiensi. Bandingkan dengan periode sebelumnya dengan mengganti tahun fiskal untuk melihat tren perubahan proporsi. Kategori yang tumbuh signifikan perlu diinvestigasi lebih lanjut melalui laporan rincian. Gunakan wawasan ini untuk menyusun strategi penghematan dan alokasi anggaran.
