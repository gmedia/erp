# Panduan: Dasbor Umur Piutang & Utang

## Gambaran Umum

Dasbor Umur Piutang & Utang adalah halaman dasbor hanya baca yang menampilkan analisis aging piutang (AR) dan utang (AP) per tanggal tertentu. Dasbor ini membantu tim keuangan mengidentifikasi prioritas penagihan dan urgensi pembayaran berdasarkan usia piutang/utang.

Dasbor menampilkan 4 kartu KPI utama, 2 grafik batang horizontal untuk kelompok umur piutang/utang AR dan AP, serta 2 tabel 10 teratas yang jatuh tempo untuk pelanggan dan pemasok. Data dapat difilter berdasarkan tanggal dan cabang.

**Lokasi Menu:** Akuntansi > Dasbor Umur Piutang & Utang  
**URL:** `/aging-dashboard`  
**Izin Akses:** `aging_dashboard`

---

## Menu & Navigasi

| Elemen | Lokasi | Fungsi |
|--------|--------|--------|
| Dasbor Umur Piutang & Utang | Menu Akuntansi | Membuka halaman Dasbor Umur Piutang & Utang |
| Filter Tanggal Acuan | Bilah alat kiri atas | Mengatur tanggal cutoff perhitungan aging |
| Filter Cabang | Bilah alat kiri atas | Memfilter data berdasarkan cabang |
| Kartu KPI | Bagian atas | Menampilkan ringkasan total dan jatuh tempo |
| Grafik Umur Piutang | Bagian tengah kiri | Grafik distribusi aging piutang |
| Grafik Umur Utang | Bagian tengah kanan | Grafik distribusi aging utang |
| 10 Pelanggan Jatuh Tempo Teratas | Bagian bawah kiri | Tabel pelanggan dengan nilai jatuh tempo tertinggi |
| 10 Pemasok Jatuh Tempo Teratas | Bagian bawah kanan | Tabel pemasok dengan nilai jatuh tempo tertinggi |

---

## 1. Kartu KPI (Key Performance Indicators)

Dasbor memiliki 4 kartu KPI yang menampilkan ringkasan kondisi piutang dan utang:

### 1.1 Total Piutang

Menampilkan total saldo piutang pelanggan yang belum dibayarkan pada tanggal cutoff.

**Informasi yang ditampilkan:**
- Nominal total piutang dalam mata uang default perusahaan
- Dihitung dari semua faktur pelanggan yang statusnya belum lunas

**Cara membaca:**
- Nilai tinggi menunjukkan banyak piutang yang belum tertagih
- Bandingkan dengan Piutang Jatuh Tempo untuk melihat proporsi yang sudah melewati jatuh tempo

### 1.2 Piutang Jatuh Tempo

Menampilkan total piutang yang sudah melewati tanggal jatuh tempo.

**Informasi yang ditampilkan:**
- Nominal total piutang jatuh tempo
- Lencana persentase jatuh tempo terhadap total piutang
- Warna lencana mengindikasikan tingkat risiko (merah untuk persentase tinggi)

**Cara membaca:**
- Persentase jatuh tempo > 30% menunjukkan masalah penagihan yang perlu perhatian
- Gunakan sebagai pemicu untuk tindakan penagihan

### 1.3 Total Utang

Menampilkan total saldo utang ke pemasok yang belum dibayarkan pada tanggal cutoff.

**Informasi yang ditampilkan:**
- Nominal total utang dalam mata uang default perusahaan
- Dihitung dari semua tagihan pemasok yang statusnya belum lunas

**Cara membaca:**
- Nilai tinggi menunjukkan kewajiban pembayaran yang besar
- Bandingkan dengan Utang Jatuh Tempo untuk melihat proporsi yang sudah terlambat

### 1.4 Utang Jatuh Tempo

Menampilkan total utang yang sudah melewati tanggal jatuh tempo.

**Informasi yang ditampilkan:**
- Nominal total utang jatuh tempo
- Lencana persentase jatuh tempo terhadap total utang
- Warna lencana mengindikasikan tingkat urgensi pembayaran

**Cara membaca:**
- Persentase jatuh tempo tinggi berisiko merusak hubungan dengan pemasok
- Prioritaskan pembayaran untuk pemasok kunci

---

## 2. Grafik Umur Piutang/Utang (Kelompok Umur AR & AP)

Dasbor menampilkan 2 grafik batang horizontal yang menunjukkan distribusi piutang dan utang berdasarkan kelompok umur piutang/utang.

### 2.1 Kelompok Umur

Setiap grafik membagi saldo menjadi 5 kelompok berdasarkan usia:

| Kelompok | Keterangan | Warna |
|--------|------------|-------|
| Lancar | Belum jatuh tempo | Hijau (emerald) |
| 1-30 hari | 1-30 hari melewati jatuh tempo | Hijau muda |
| 31-60 hari | 31-60 hari melewati jatuh tempo | Kuning/amber |
| 61-90 hari | 61-90 hari melewati jatuh tempo | Oranye |
| Lebih dari 90 hari | Lebih dari 90 hari melewati jatuh tempo | Merah muda (rose) |

### 2.2 Grafik Umur Piutang

Grafik ini menampilkan distribusi piutang pelanggan per kelompok umur piutang/utang.

**Cara membaca:**
- Bar paling panjang menunjukkan konsentrasi piutang
- Warna membantu identifikasi risiko secara visual (semakin merah = semakin berisiko)
- Bandingkan proporsi Lancar vs Jatuh Tempo untuk menilai kualitas piutang

**Tindak lanjut:**
- Fokus penagihan pada kelompok 61-90 hari dan lebih dari 90 hari
- Evaluasi kredit pelanggan dengan proporsi jatuh tempo tinggi

### 2.3 Grafik Umur Utang

Grafik ini menampilkan distribusi utang ke pemasok per kelompok umur piutang/utang.

**Cara membaca:**
- Bar paling panjang menunjukkan konsentrasi utang
- Warna membantu identifikasi urgensi pembayaran
- Bandingkan dengan jadwal arus kas untuk rencana pembayaran

**Tindak lanjut:**
- Prioritaskan pembayaran pada kelompok lebih dari 90 hari untuk menjaga hubungan pemasok
- Koordinasikan dengan tim perbendaharaan untuk manajemen kas

---

## 3. Tabel 10 Teratas Jatuh Tempo

Dasbor menampilkan 2 tabel yang berisi 10 pelanggan dan 10 pemasok dengan nilai jatuh tempo tertinggi.

### 3.1 10 Pelanggan Jatuh Tempo Teratas

Tabel ini menampilkan pelanggan dengan piutang jatuh tempo tertinggi.

**Kolom yang ditampilkan:**
| Kolom | Keterangan |
|-------|------------|
| Pelanggan | Nama pelanggan |
| Total Jatuh Tempo | Nominal total piutang yang sudah jatuh tempo |
| Faktur Tertua | Tanggal faktur tertua yang belum dibayar |
| Hari Terlambat | Jumlah hari sejak faktur tertua melewati jatuh tempo |

**Cara menggunakan:**
- Gunakan sebagai prioritas penagihan
- Klik nama pelanggan untuk melihat rincian piutang
- Koordinasikan dengan tim penjualan untuk tindak lanjut

### 3.2 10 Pemasok Jatuh Tempo Teratas

Tabel ini menampilkan pemasok dengan utang jatuh tempo tertinggi.

**Kolom yang ditampilkan:**
| Kolom | Keterangan |
|-------|------------|
| Pemasok | Nama pemasok |
| Total Jatuh Tempo | Nominal total utang yang sudah jatuh tempo |
| Tagihan Tertua | Tanggal tagihan tertua yang belum dibayar |
| Hari Terlambat | Jumlah hari sejak tagihan tertua melewati jatuh tempo |

**Cara menggunakan:**
- Gunakan sebagai prioritas pembayaran
- Klik nama pemasok untuk melihat rincian utang
- Koordinasikan dengan tim pembelian untuk negosiasi

---

## 4. Filter Data

Dasbor menyediakan 2 filter untuk mempersempit data yang ditampilkan.

### 4.1 Filter Tanggal Acuan

**Fungsi:** Mengatur tanggal cutoff untuk perhitungan aging.

**Cara menggunakan:**
1. Klik kolom "Tanggal Acuan" di bilah alat
2. Pilih tanggal yang diinginkan dari pemilih tanggal
3. Data akan otomatis diperbarui berdasarkan tanggal yang dipilih

**Bawaan:** Tanggal hari ini

**Kasus penggunaan:**
- Melihat kondisi aging pada tanggal tertentu di masa lalu
- Analisis tren aging dengan membandingkan berbagai tanggal cutoff
- Persiapan laporan keuangan periode tertentu

### 4.2 Filter Cabang

**Fungsi:** Memfilter data berdasarkan cabang.

**Cara menggunakan:**
1. Klik daftar pilihan "Cabang" di bilah alat
2. Pilih cabang yang diinginkan atau "Semua Cabang"
3. Data akan otomatis diperbarui berdasarkan pilihan

**Bawaan:** Semua Cabang

**Kasus penggunaan:**
- Analisis aging per cabang
- Identifikasi cabang dengan masalah penagihan atau pembayaran
- Evaluasi kinerja kendali kredit per cabang

---

## 5. Interpretasi Data & Tindak Lanjut

### 5.1 Skenario Kondisi Sehat

**Indikator:**
- Persentase Piutang Jatuh Tempo < 15%
- Persentase Utang Jatuh Tempo < 10%
- Mayoritas saldo berada di kelompok Lancar
- Tidak ada konsentrasi tinggi pada pelanggan/pemasok tertentu

**Tindak lanjut:**
- Pertahankan kebijakan kredit dan pembayaran saat ini
- Lakukan pemantauan rutin bulanan

### 5.2 Skenario Perlu Perhatian

**Indikator:**
- Persentase Piutang Jatuh Tempo 15-30%
- Persentase Utang Jatuh Tempo 10-20%
- Ada konsentrasi piutang/utang pada kelompok 31-60 hari

**Tindak lanjut:**
- Tingkatkan intensitas penagihan untuk pelanggan di tabel 10 teratas
- Tinjau jadwal pembayaran untuk pemasok di tabel 10 teratas
- Evaluasi termin kredit untuk pelanggan dengan pola pembayaran lambat

### 5.3 Skenario Kritis

**Indikator:**
- Persentase Piutang Jatuh Tempo > 30%
- Persentase Utang Jatuh Tempo > 20%
- Ada saldo signifikan di kelompok lebih dari 90 hari
- Konsentrasi tinggi pada beberapa pelanggan/pemasok

**Tindak lanjut:**
- Segera lakukan penagihan intensif untuk piutang lebih dari 90 hari
- Pertimbangkan penghapusan piutang tak tertagih (bad debt)
- Prioritaskan pembayaran ke pemasok kritis untuk menjaga rantai pasok
- Tinjau dan perketat kebijakan kredit
- Koordinasikan dengan manajemen untuk strategi pemulihan

---

## 6. Persyaratan & Akses

### 6.1 Izin Akses

Untuk mengakses Dasbor Umur Piutang & Utang, pengguna memerlukan izin akses `aging_dashboard`.

**Cara cek izin akses:**
- Hubungi administrator sistem
- Pastikan peran pengguna memiliki izin akses ini

### 6.2 Navigasi Menu

Dasbor Umur Piutang & Utang berada di bawah grup menu Akuntansi.

**Lokasi menu:**
1. Buka bilah samping/menu utama
2. Pilih grup menu "Akuntansi"
3. Klik "Dasbor Umur Piutang & Utang"

---

## FAQ

**Q: Apa perbedaan antara "Lancar" dan "Jatuh Tempo"?**
A: Lancar adalah piutang/utang yang belum jatuh tempo (masih dalam periode pembayaran normal). Jatuh tempo adalah piutang/utang yang sudah melewati tanggal jatuh tempo pembayaran.

**Q: Bagaimana cara menghitung hari terlambat?**
A: Hari terlambat dihitung dari tanggal jatuh tempo hingga tanggal "Tanggal Acuan" yang dipilih. Jika tanggal jatuh tempo adalah 1 Januari dan Tanggal Acuan adalah 31 Januari, maka hari terlambat adalah 30 hari.

**Q: Apakah data dapat diubah dari dasbor ini?**
A: Tidak. Dasbor Umur Piutang & Utang adalah halaman hanya baca. Untuk melakukan pembayaran atau penerimaan, buka modul Pembayaran Utang atau Penerimaan Piutang.

**Q: Mengapa ada perbedaan antara Total Piutang di Dasbor Umur Piutang & Utang dengan saldo di Buku Besar Pelanggan?**
A: Pastikan filter tanggal dan cabang sama. Dasbor Umur Piutang & Utang menggunakan tanggal cutoff "Tanggal Acuan", sedangkan Buku Besar Pelanggan mungkin menggunakan periode berbeda. Periksa juga apakah ada penyesuaian atau penghapusan yang belum tercatat.

**Q: Bagaimana cara melihat rincian faktur/tagihan yang menyusun angka aging?**
A: Klik nama pelanggan atau pemasok di tabel 10 teratas jatuh tempo untuk melihat rincian transaksi. Atau buka modul Faktur Pelanggan atau Tagihan Pemasok untuk melihat daftar lengkap.

**Q: Bagaimana cara menindaklanjuti piutang yang sudah jatuh tempo?**
A: Prioritaskan berdasarkan kelompok umur piutang/utang (lebih dari 90 hari paling kritis). Hubungi pelanggan, kirim pengingat pembayaran, atau eskalasi ke tim penagihan. Untuk utang jatuh tempo, jadwalkan pembayaran segera untuk menghindari denda atau kerusakan hubungan dengan pemasok.

**Q: Apa arti dari kelompok umur piutang/utang (Lancar, 1-30, 31-60, 61-90, lebih dari 90)?**
A: Kelompok umur mengelompokkan piutang/utang berdasarkan umur keterlambatan sejak tanggal jatuh tempo. Lancar = belum jatuh tempo. 1-30 = terlambat 1-30 hari. 31-60 = terlambat 31-60 hari. 61-90 = terlambat 61-90 hari. Lebih dari 90 = terlambat lebih dari 90 hari (paling berisiko).

**Q: Bagaimana cara filter data per cabang?**
A: Gunakan daftar pilihan filter "Cabang" di bagian atas dasbor. Pilih cabang yang diinginkan untuk melihat data aging khusus cabang tersebut. Bawaan menampilkan semua cabang.

**Q: Seberapa sering data dasbor dimuat ulang?**
A: Data dimuat ulang setiap kali halaman dibuka atau saat filter diubah (Tanggal Acuan, Cabang). Dasbor tidak melakukan penyegaran otomatis real-time — muat ulang manual diperlukan untuk data terbaru.

**Q: Apakah ada batasan jumlah data yang ditampilkan?**
A: Tabel "10 Teratas Jatuh Tempo" menampilkan 10 pelanggan/pemasok dengan nilai jatuh tempo tertinggi. Grafik kelompok umur piutang/utang menampilkan seluruh data yang sesuai filter. Untuk melihat seluruh daftar, buka modul Faktur Pelanggan atau Tagihan Pemasok.

**Q: Apa hubungan Dasbor Umur Piutang & Utang dengan modul AP dan AR?**
A: Dasbor Umur Piutang & Utang menyajikan ringkasan visual dari data yang sama yang digunakan modul Pembayaran Utang (utang ke pemasok) dan Penerimaan Piutang (piutang dari pelanggan). Data di dasbor ini bersumber dari faktur/tagihan yang belum lunas di kedua modul tersebut.

**Q: Bagaimana cara mempercepat penagihan piutang?**
A: Gunakan dasbor untuk identifikasi pelanggan dengan nilai jatuh tempo tinggi. Terapkan kebijakan pengingat otomatis, tetapkan batas kredit yang ketat, dan lakukan tindak lanjut rutin mingguan. Data aging juga dapat digunakan sebagai bahan negosiasi termin pembayaran dengan pelanggan.

**Q: Apakah dasbor ini bisa digunakan untuk laporan ke manajemen?**
A: Ya. Gunakan fitur tangkapan layar atau ekspor untuk mendokumentasikan kondisi aging secara berkala. Bandingkan data antar periode (gunakan filter Tanggal Acuan) untuk melihat tren perbaikan atau pemburukan aging dari waktu ke waktu.

---

## Terkait

- [Panduan Pengguna: Penerimaan Piutang](user-guide-accounts-receivable.md#penerimaan-piutang)
- [Panduan Pengguna: Pembayaran Utang](user-guide-accounts-payable.md#pembayaran-utang)
- [Panduan Pengguna: Faktur Pelanggan](user-guide-accounts-receivable.md#faktur-pelanggan)
- [Panduan Pengguna: Tagihan Pemasok](user-guide-accounts-payable.md#tagihan-pemasok)
- [Panduan Pengguna: Dasbor Keuangan](user-guide-financial-dashboard.md)
