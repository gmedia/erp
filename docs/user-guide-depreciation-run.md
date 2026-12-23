# Panduan: Penyusutan Aset

## Gambaran Umum

Penyusutan Aset adalah fitur non-CRUD untuk menghitung dan memposting penyusutan aset ke buku besar. Fitur ini memastikan nilai aset berkurang secara akurat sepanjang useful life sesuai dengan metode penyusutan yang ditetapkan (default: straight-line method). Penyusutan Aset merupakan bagian kritikal dari proses penutupan akhir bulan karena memperbarui nilai buku aset dan menghasilkan entri jurnal otomatis.

Untuk mengakses Penyusutan Aset, pengguna memerlukan izin akses `asset_depreciation_run`. Proses di-backing oleh action classes `CalculateDepreciationAction` dan `PostDepreciationToJournalAction`. Penyusutan Aset biasanya dijalankan setiap bulan setelah semua transaksi aset (perolehan, pelepasan, pemeliharaan, mutasi) sudah dicatat.

### Penyusutan per Perusahaan

Bila aplikasi dipakai lebih dari satu perusahaan, setiap perusahaan menghitung, memposting, dan membatalkan penyusutannya sendiri:

- Halaman ini hanya menampilkan dan memproses data perusahaan yang sedang aktif. Untuk memproses perusahaan lain, ganti perusahaan di bagian atas layar.
- Perhitungan hanya mengambil aset perusahaan aktif, dan entri jurnalnya masuk ke perusahaan itu.
- Beberapa perusahaan bisa menghitung dan memposting bulan yang sama. Proses yang belum diposting di satu perusahaan tidak menahan perusahaan lain.
- Tahun fiskal tetap dipakai bersama oleh semua perusahaan.

Proses lama yang belum diposting dan berisi aset beberapa perusahaan otomatis berstatus batal setelah pembaruan aplikasi. Hitung ulang bulan itu di setiap perusahaan.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Penyusutan Aset | /asset-depreciation-runs | Halaman utama untuk menghitung, meninjau, dan memposting penyusutan aset |

## 1. Mengakses Halaman Penyusutan Aset

### Langkah-langkah:

1. Masuk ke aplikasi dengan akun yang memiliki izin akses `asset_depreciation_run`.
2. Klik menu **Aset** di bilah samping, kemudian pilih submenu **Penyusutan Aset** atau akses langsung melalui URL `/asset-depreciation-runs`.
3. Halaman akan menampilkan daftar proses penyusutan yang sudah dilakukan.

### Komponen Halaman:

- **Judul**: Judul "Penyusutan Aset" dengan breadcrumb navigasi
- **Tombol Hitung Penyusutan**: Untuk memulai kalkulasi penyusutan baru
- **Tabel Riwayat**: Daftar proses yang sudah dilakukan dengan kolom:
  - Tahun Fiskal
  - Periode (Awal Periode sampai Akhir Periode)
  - Baris (jumlah aset yang disusutkan)
  - Status (dihitung, diposting, batal)
  - Jurnal (nomor entri jurnal jika sudah diposting)
  - Dibuat Oleh
  - Aksi (Lihat Baris, Posting)

## 2. Memahami Status Penyusutan Aset

Setiap proses penyusutan memiliki status yang menunjukkan tahapan proses:

| Status | Warna Lencana | Deskripsi | Aksi Tersedia |
|--------|---------------|-----------|----------------|
| dihitung | Default (biru) | Kalkulasi sudah selesai, menunggu tinjauan dan posting | Lihat Baris, Posting |
| diposting | Sekunder (abu-abu) | Sudah diposting ke jurnal, nilai buku aset sudah diperbarui | Lihat Baris |
| batal | Destruktif (merah) | Proses sudah dibatalkan (tidak digunakan dalam proses normal) | Lihat Baris |

### Interpretasi Status:

- **Dihitung**: Proses baru selesai dihitung. Tinjau baris rincian sebelum posting. Pastikan nilai penyusutan sudah sesuai perkiraan.
- **Diposting**: Proses sudah diposting ke buku besar. Entri jurnal sudah dibuat dan nilai buku aset sudah diperbarui. Status ini final dan tidak dapat dibalik tanpa proses khusus.
- **Batal**: Proses dibatalkan karena kesalahan atau perhitungan ganda. Tidak mempengaruhi nilai aset atau jurnal.

## 3. Menjalankan Kalkulasi Penyusutan Baru

### Langkah-langkah:

1. Klik tombol **Hitung Penyusutan** di bagian atas halaman.
2. Dialog "Hitung Penyusutan" akan muncul dengan formulir isian.
3. Isi kolom yang diperlukan:
   - **Tahun Fiskal**: Pilih tahun fiskal dari daftar pilihan (pilih otomatis tahun fiskal yang disarankan)
   - **Awal Periode**: Pilih tanggal mulai periode (pemilih tanggal)
   - **Akhir Periode**: Pilih tanggal akhir periode (pemilih tanggal)
4. Klik tombol **Hitung** untuk memulai proses.

### Validasi Isian:

- Tahun Fiskal harus dipilih sebelum menghitung.
- Awal Periode dan Akhir Periode harus diisi.
- Akhir Periode harus setelah Awal Periode.
- Sistem memvalidasi tidak ada proses yang sudah ada di perusahaan aktif untuk periode yang sama dengan status draf, dihitung, atau diposting.
- Proses perusahaan aktif yang masih berstatus dihitung harus diposting atau dibatalkan dulu sebelum menghitung bulan lain.

### Proses yang Terjadi di Backend:

1. Sistem mencari aset perusahaan aktif yang memenuhi syarat untuk penyusutan dengan kriteria:
   - Status = aktif atau perawatan
   - Metode penyusutan sudah diset
   - Tanggal mulai penyusutan <= akhir periode
   - Harga perolehan > nilai residu
   - Useful life bulan > 0
   - Nilai buku masih > nilai residu (belum sepenuhnya disusutkan)

2. Untuk setiap aset yang memenuhi syarat, sistem menghitung:
   - Jumlah penyusutan bulanan sesuai metode aset (rumusnya di bagian 9)
   - Akumulasi penyusutan sebelum dan sesudah
   - Nilai buku setelah penyusutan

3. Sistem membuat catatan AssetDepreciationRun dengan status `calculated`.
4. Sistem membuat catatan AssetDepreciationLine untuk setiap aset yang disusutkan.

### Catatan Penting:

- Perhitungan mengikuti metode penyusutan masing-masing aset: garis lurus (straight-line, default) atau saldo menurun (declining balance).
- Jika monthly amount melebihi nilai yang masih dapat disusutkan, sistem akan menyesuaikan ke nilai maksimum yang tersisa.
- Aset yang sudah sepenuhnya disusutkan (nilai buku <= nilai residu) akan dilewati dari perhitungan.

## 4. Meninjau Rincian Baris Penyusutan

### Langkah-langkah:

1. Dari tabel riwayat, klik ikon **Mata** (Lihat Baris) pada baris proses yang ingin ditinjau.
2. Dialog "Baris Penyusutan Aset" akan muncul dengan tabel rincian.
3. Tinjau setiap baris untuk memastikan perhitungan sudah benar.

### Informasi per Baris:

| Kolom | Deskripsi |
|-------|-----------|
| Aset | Nama dan kode aset yang disusutkan |
| Jumlah | Nilai penyusutan untuk periode ini |
| Akumulasi Sebelum | Akumulasi penyusutan sebelum proses ini |
| Akumulasi Sesudah | Akumulasi penyusutan setelah proses ini |
| Nilai Buku Sesudah | Nilai buku aset setelah penyusutan |

### Daftar Periksa Tinjauan:

- Periksa jumlah aset yang disusutkan (jumlah baris) sesuai perkiraan.
- Periksa jumlah per aset wajar berdasarkan harga perolehan dan useful life.
- Periksa akumulasi sesudah tidak melebihi harga perolehan dikurangi nilai residu.
- Periksa nilai buku sesudah tidak negatif atau di bawah nilai residu.
- Identifikasi aset yang tidak muncul jika perkiraan butuh investigasi (kemungkinan: status tidak aktif, sudah sepenuhnya disusutkan, atau metode penyusutan tidak ada).

### Tips:

- Jika ada anomali dalam baris, jangan posting. Investigasi penyebab terlebih dahulu.
- Bandingkan dengan proses sebelumnya untuk validasi tren.
- Aset baru yang baru diperoleh harus muncul jika tanggal mulai penyusutan <= akhir periode.

## 5. Memposting Penyusutan ke Jurnal

### Langkah-langkah:

1. Pastikan status proses = `calculated` dan sudah ditinjau.
2. Klik tombol **Posting** pada baris proses di tabel.
3. Sistem akan memproses posting dan memperbarui status ke `posted`.
4. Nomor entri jurnal akan muncul di kolom Jurnal setelah posting berhasil.

### Proses yang Terjadi di Backend:

1. Sistem memvalidasi status proses = dihitung dan baris tidak kosong. Bila harga perolehan atau akumulasi penyusutan aset berubah setelah dihitung, posting ditolak; batalkan proses itu lalu hitung ulang.
2. Untuk setiap baris, sistem mengumpulkan:
   - Akun Beban Penyusutan (debit)
   - Akun Akumulasi Penyusutan (kredit)
3. Sistem mengagregasi baris per akun dan cabang untuk entri jurnal.
4. Sistem membuat Entri Jurnal dengan:
   - Tanggal Entri = Akhir Periode
   - Referensi = DEPR-{YYYYMM} (format awal periode)
   - Deskripsi = "Penyusutan Aset untuk {Bulan Tahun}"
   - Baris: Debit ke akun beban, Kredit ke akun akumulasi

5. Sistem memperbarui nilai aset:
   - Akumulasi Penyusutan = Akumulasi Sesudah
   - Nilai Buku = Nilai Buku Sesudah

6. Sistem memperbarui status proses ke `posted` dengan stempel waktu dan posted_by pengguna.

### Struktur Entri Jurnal:

| Akun | Cabang | Debit | Kredit | Memo |
|------|--------|-------|--------|------|
| Akun Beban Penyusutan (per kategori aset) | Cabang Aset | Jumlah | - | Beban Penyusutan |
| Akun Akumulasi Penyusutan (per kategori aset) | Cabang Aset | - | Jumlah | Akumulasi Penyusutan |

### Prasyarat Posting:

- Setiap aset harus memiliki akun beban penyusutan dan akun akumulasi penyusutan yang sudah diset di Kategori Aset atau Profil Aset.
- Jika ada aset yang konfigurasi akunnya tidak ada, posting akan gagal dengan pesan galat.
- Versi COA untuk tahun fiskal harus aktif dan memiliki pemetaan akun yang valid.

### Catatan Penting:

- Posting adalah proses tidak dapat dibalik. Setelah diposting, tidak bisa dibatalkan postingnya tanpa jurnal pembalik manual.
- Entri jurnal yang dibuat status default = draf (entri jurnal harus diposting agar mempengaruhi buku besar).
- Nilai buku aset akan diperbarui langsung di database setelah posting proses penyusutan.

## 6. Alur Kerja Penyusutan Aset

```
Masuk dengan izin akses asset_depreciation_run
    |
    v
Buka Penyusutan Aset (/asset-depreciation-runs)
    |
    v
Tinjau Proses yang Sudah Ada (opsional)
    |
    v
Klik Hitung Penyusutan
    |
    v
Pilih Tahun Fiskal + Tanggal Periode
    |
    v
Kirim Hitung
    |
    v
Sistem Mencari Aset yang Memenuhi Syarat
    |
    v
Sistem Menghitung Jumlah Penyusutan
    |
    v
Status Proses = dihitung
    |
    v
Tinjau Baris Penyusutan (Lihat Baris)
    |
    v
Baris Sudah Benar?
    |        |
    | YA     | TIDAK
    v        v
Klik Posting   Investigasi Masalah
    |        |
    v        v
Sistem Mengagregasi per Akun/Cabang
    |        (Perbaiki konfigurasi aset, jalankan ulang)
    v
Buat Entri Jurnal
    |
    v
Perbarui Akumulasi Penyusutan & Nilai Buku Aset
    |
    v
Status Proses = diposting
    |
    v
Entri Jurnal Terlihat di Kolom Jurnal
    |
    v
Posting Entri Jurnal (proses terpisah via modul Entri Jurnal)
```

## 7. Skenario Penggunaan Umum

### Skenario 1: Penyusutan Bulanan (Akhir Bulan)

1. Pastikan semua transaksi aset bulan ini sudah dicatat (perolehan, pelepasan, pemeliharaan, mutasi).
2. Buka halaman Penyusutan Aset.
3. Klik Hitung Penyusutan.
4. Pilih Tahun Fiskal berjalan.
5. Set Awal Periode = awal bulan (mis. 2025-01-01).
6. Set Akhir Periode = akhir bulan (mis. 2025-01-31).
7. Kirim dan tunggu perhitungan selesai.
8. Tinjau baris untuk validasi.
9. Posting ke jurnal jika valid.
10. Lanjutkan ke modul Entri Jurnal untuk memposting entri jurnal yang dibuat.

### Skenario 2: Penyusutan Tertinggal (Periode Terlewat)

1. Identifikasi periode yang terlewat (misalnya 3 bulan lalu tidak dijalankan).
2. Jalankan Hitung Penyusutan untuk periode yang terlewat.
3. Awal Periode dan Akhir Periode = periode yang terlewat.
4. Tinjau baris (nilai buku aset akan menyesuaikan secara kumulatif).
5. Posting ke jurnal.
6. Catatan: Tanggal entri jurnal = akhir periode (bukan tanggal saat ini), sesuai konvensi akuntansi.

### Skenario 3: Penyusutan Pertama Setelah Perolehan Aset

1. Perolehan aset sudah dicatat dengan tanggal mulai penyusutan yang diset.
2. Tunggu sampai akhir periode >= tanggal mulai penyusutan.
3. Jalankan Hitung Penyusutan untuk periode yang mencakup tanggal mulai penyusutan.
4. Tinjau baris - aset baru harus muncul dengan jumlah penyusutan.
5. Posting jika valid.
6. Nilai buku aset akan berkurang sesuai penyusutan bulanan.

### Skenario 4: Menangani Aset dengan Akun Penyusutan Tidak Lengkap

1. Hitung Penyusutan gagal saat posting dengan galat "Asset XXX is missing depreciation accounts."
2. Investigasi aset yang bermasalah via Profil Aset.
3. Periksa Kategori Aset atau Profil Aset untuk:
   - ID Akun Beban Penyusutan
   - ID Akun Akumulasi Penyusutan
4. Set akun yang belum ada di Kategori Aset (terapkan ke semua aset di kategori) atau Profil Aset (aset tertentu).
5. Coba lagi posting proses penyusutan.
6. Alternatif: Batalkan proses yang bermasalah dan jalankan ulang dengan konfigurasi yang diperbaiki.

### Skenario 5: Pemantauan Bulanan via Dasbor Aset

1. Sebelum menjalankan penyusutan, buka Dasbor Aset.
2. Tinjau Nilai Buku dan Akumulasi Penyusutan di kartu ringkasan untuk dasar pembanding.
3. Jalankan Penyusutan untuk periode.
4. Posting ke jurnal.
5. Muat ulang Dasbor Aset.
6. Bandingkan Nilai Buku (berkurang) dan Akumulasi Penyusutan (bertambah) untuk verifikasi.

## 8. Integrasi dengan Modul Lain

### Modul Aset:

- Penyusutan Aset memperbarui kolom `accumulated_depreciation` dan `book_value` di tabel Aset.
- Nilai buku terisi otomatis sebesar harga perolehan dikurangi akumulasi penyusutan saat aset dibuat, diimpor, atau harga perolehannya diubah. Harga perolehan tidak bisa diubah menjadi lebih kecil dari akumulasi penyusutan.
- Aset dengan status `active` atau `maintenance` memenuhi syarat untuk penyusutan.
- Aset dengan status `draft`, `disposed`, atau `lost` tidak disusutkan.
- Metode penyusutan, useful life bulan, tanggal mulai penyusutan, nilai residu diset di Profil Aset.

### Modul Kategori Aset:

- Kategori Aset menyediakan akun penyusutan default:
  - Akun Beban Penyusutan (untuk sisi debit jurnal)
  - Akun Akumulasi Penyusutan (untuk sisi kredit jurnal)
- Default useful life bulan bisa diset per kategori.

### Modul Tahun Fiskal:

- Tahun Fiskal harus dipilih saat menghitung.
- Periode harus berada dalam rentang Tahun Fiskal.
- Versi COA untuk tahun fiskal harus aktif untuk posting.

### Modul Entri Jurnal:

- Entri jurnal dibuat otomatis saat posting proses penyusutan.
- Status entri jurnal = draf, harus diposting via modul Entri Jurnal.
- Format referensi entri jurnal: DEPR-{YYYYMM}.
- Entri jurnal bisa dilihat dari tautan di kolom Jurnal.

### Modul Bagan Akun:

- Akun Beban Penyusutan = tipe akun beban (debit).
- Akun Akumulasi Penyusutan = tipe akun kontra-aset (kredit).
- Akun harus ada dalam Versi COA yang aktif.

### Modul Penutupan Periode:

- Penyusutan Aset biasanya dilakukan sebelum penutupan periode.
- Penutupan periode mengunci periode untuk mencegah transaksi lebih lanjut.
- Jalankan penyusutan sebelum penutupan periode untuk memastikan laporan keuangan akurat.

## 9. Perhitungan Penyusutan

Jumlah bulanan dibulatkan ke rupiah penuh. Untuk kedua metode:

```
Accumulated After = Accumulated Before + Amount

Book Value After = Purchase Cost - Accumulated After
```

### Rumus Garis Lurus (Straight-Line):

```
Monthly Amount = (Purchase Cost - Salvage Value) / Useful Life Months
```

### Rumus Saldo Menurun (Double-Declining Balance):

```
Monthly Rate   = 2 / Useful Life Months
Monthly Amount = Book Value Before x Monthly Rate
```

- Tarifnya dua kali tarif garis lurus dan dikenakan pada nilai buku awal bulan, jadi penyusutannya besar di awal lalu mengecil setiap bulan.
- Nilai residu tidak mengurangi dasar perhitungan, tetapi nilai buku tidak pernah turun di bawah nilai residu.
- Pada bulan terakhir useful life, seluruh sisa di atas nilai residu disusutkan sekaligus.

PSAK 216 (sebelumnya PSAK 16) memperbolehkan metode saldo menurun tanpa menentukan tarifnya, dan mewajibkan seluruh jumlah yang dapat disusutkan dialokasikan selama umur manfaat. Tarif dua kali garis lurus dan penyusutan sisa sekaligus di akhir masa manfaat sama dengan aturan saldo menurun di Pasal 11 UU PPh. Penyusutan fiskal dihitung per tahun menurut kelompok harta, jadi angkanya bisa berbeda dari proses bulanan ini.

### Perbandingan Kedua Metode:

Aset Rp 12,000,000 tanpa nilai residu, useful life 48 bulan:

| Bulan | Garis Lurus | Nilai Buku Sesudah | Saldo Menurun | Nilai Buku Sesudah |
|-------|-------------|--------------------|---------------|--------------------|
| 1 | 250,000 | 11,750,000 | 500,000 | 11,500,000 |
| 2 | 250,000 | 11,500,000 | 479,167 | 11,020,833 |
| 3 | 250,000 | 11,250,000 | 459,201 | 10,561,632 |
| ... | ... | ... | ... | ... |
| 24 | 250,000 | 6,000,000 | 187,868 | 4,320,952 |
| ... | ... | ... | ... | ... |
| 47 | 250,000 | 250,000 | 70,588 | 1,623,533 |
| 48 | 250,000 | 0 | 1,623,533 (sisa) | 0 |

### Contoh Garis Lurus:

| Aset | Harga Perolehan | Nilai Residu | Useful Life (bulan) | Jumlah Bulanan |
|-------|---------------|---------------|----------------------|----------------|
| Laptop A | Rp 12,000,000 | Rp 1,000,000 | 36 | Rp 305,556 |
| Kendaraan B | Rp 200,000,000 | Rp 20,000,000 | 60 | Rp 3,000,000 |
| Printer C | Rp 3,000,000 | Rp 0 | 24 | Rp 125,000 |

### Penyesuaian untuk Aset yang Sepenuhnya Disusutkan:

Untuk kedua metode, pada bulan terakhir useful life atau jika `Book Value Before - Salvage Value <= Monthly Amount`:

```
Amount = Book Value Before - Salvage Value (last depreciation)
Book Value After = Salvage Value (fully depreciated)
```

### Linimasa Penyusutan Laptop A:

| Periode | Akumulasi Sebelum | Jumlah Bulanan | Akumulasi Sesudah | Nilai Buku Sesudah |
|--------|--------------------|----------------|-------------------|------------------|
| Bulan 1 | 0 | 305,556 | 305,556 | 11,694,444 |
| Bulan 2 | 305,556 | 305,556 | 611,112 | 11,388,888 |
| ... | ... | ... | ... | ... |
| Bulan 35 | 10,388,904 | 305,556 | 10,694,460 | 1,305,540 |
| Bulan 36 | 10,694,460 | 305,540 (disesuaikan) | 11,000,000 | 1,000,000 (nilai residu) |

## FAQ & Tips

### Apakah penyusutan aset bisa dijalankan lebih dari sekali untuk periode yang sama?

Tidak untuk perusahaan yang sama. Sistem memvalidasi jika sudah ada proses untuk periode dengan status draf, dihitung, atau diposting. Jika perlu menjalankan ulang, batalkan dulu proses yang masih berstatus dihitung lewat menu aksi di tabel. Perusahaan lain tetap bisa menghitung periode itu.

### Mengapa beberapa aset tidak muncul di baris penyusutan?

Aset tidak muncul jika:
- Milik perusahaan lain, bukan perusahaan yang sedang aktif
- Status = draf, dilepas, atau hilang (tidak memenuhi syarat)
- Metode penyusutan = null (tidak diset)
- Tanggal mulai penyusutan > akhir periode (aset belum mulai disusutkan)
- Harga perolehan <= nilai residu (tidak ada nilai yang dapat disusutkan)
- Useful life bulan = 0 atau null
- Nilai buku sudah <= nilai residu (sepenuhnya disusutkan)

Perbaikan: Perbarui Profil Aset dengan data penyusutan yang valid.

### Bagaimana cara men-set akun penyusutan untuk aset?

Akun penyusutan bisa diset di dua level:
1. **Kategori Aset**: Set Akun Beban Penyusutan dan Akun Akumulasi Penyusutan di Kategori Aset. Semua aset dalam kategori akan mewarisi akun ini.
2. **Profil Aset**: Override di aset individual jika butuh akun tertentu yang berbeda dari default kategori.

Pastikan akun ada dalam Versi COA yang aktif untuk tahun fiskal.

### Apakah entri jurnal langsung diposting ke buku besar saat posting proses penyusutan?

Tidak. Entri jurnal dibuat dengan status = draf. Harus diposting manual via modul Entri Jurnal agar mempengaruhi saldo buku besar. Ini untuk memungkinkan tinjauan entri jurnal sebelum posting final.

### Bagaimana jika proses penyusutan gagal karena akun tidak lengkap?

Jika posting gagal dengan galat "Asset XXX is missing depreciation accounts":
1. Status proses tetap = dihitung (tidak berubah ke diposting).
2. Investigasi aset yang akunnya tidak lengkap.
3. Set akun di Kategori Aset atau Profil Aset.
4. Coba lagi posting dengan klik tombol Posting lagi.
5. Alternatif: Batalkan proses dan jalankan ulang dengan konfigurasi yang diperbaiki.

### Apakah bisa membatalkan proses penyusutan yang sudah diposting?

Tidak ada fitur pembatalan posting otomatis. Untuk membatalkan:
1. Jurnal pembalik manual via modul Entri Jurnal (buat entri pembalik).
2. Perbarui manual akumulasi penyusutan dan nilai buku aset via database atau skrip khusus.
3. Batalkan proses (jika ada endpoint batal).

Proses pembalik harus dikoordinasikan dengan tim keuangan dan auditor untuk kepatuhan.

### Kapan waktu ideal untuk menjalankan penyusutan?

Waktu ideal:
- **Akhir bulan**: Setelah semua transaksi aset bulan ini dicatat.
- **Sebelum penutupan periode**: Penyusutan harus dijalankan sebelum penutupan periode mengunci periode.
- **Jadwal konsisten**: Jalankan setiap bulan pada tanggal yang sama untuk konsistensi.

Hindari menjalankan di tengah bulan karena bisa menyebabkan kebingungan dalam keselarasan periode pelaporan.

### Bagaimana cara memverifikasi perhitungan penyusutan sudah benar?

Periksa:
1. Jumlah bulanan sesuai rumus metode aset di bagian 9 (validasi rumus).
2. Akumulasi Sesudah = Akumulasi Sebelum + Jumlah.
3. Nilai Buku Sesudah = Harga Perolehan - Akumulasi Sesudah.
4. Nilai Buku Sesudah >= Nilai Residu (tidak negatif atau di bawah nilai residu).
5. Bandingkan dengan proses sebelumnya untuk konsistensi tren.
6. Uji aset contoh dengan perhitungan manual untuk pemeriksaan silang.

### Apakah penyusutan mempengaruhi Dasbor Aset?

Ya. Setelah posting:
- Nilai Buku di Kartu Ringkasan berkurang.
- Akumulasi Penyusutan di Kartu Ringkasan bertambah.
- Distribusi Status tidak berubah (kecuali ada perubahan status aset terpisah).
- Ringkasan Kondisi tidak berubah (kolom condition terpisah dari penyusutan).

Muat ulang Dasbor Aset setelah penyusutan untuk memperbarui nilai.

### Bagaimana cara menangani aset yang diperoleh di tengah bulan?

Aset yang diperoleh di tengah bulan:
- Tanggal mulai penyusutan = tanggal perolehan atau tanggal khusus.
- Penyusutan pertama akan muncul saat akhir periode >= tanggal mulai penyusutan.
- Jumlah bisa parsial jika periode proses tidak penuh satu bulan dari tanggal mulai (tidak ada logika prorata di implementasi saat ini, jumlah bulanan penuh diterapkan).

Peningkatan di masa depan bisa mencakup perhitungan prorata untuk bulan pertama.

### Tips Optimasi Proses Penyusutan Aset

1. **Konsistensi jadwal**: Jalankan pada tanggal yang sama setiap bulan (mis. hari terakhir bulan).
2. **Daftar periksa sebelum menjalankan**: Pastikan semua transaksi aset bulan ini sudah dicatat.
3. **Tinjau baris menyeluruh**: Investigasi anomali sebelum posting.
4. **Konfigurasi akun**: Pastikan akun penyusutan diset di Kategori Aset untuk menghindari pengaturan manual per aset.
5. **Pemeriksaan integrasi**: Setelah posting, cek modul Entri Jurnal untuk memverifikasi jurnal dibuat dengan benar.
6. **Pemantauan dasbor**: Gunakan Dasbor Aset untuk verifikasi cepat perubahan nilai buku.
7. **Dokumentasi**: Simpan catatan tanggal proses, periode, dan masalah apa pun untuk jejak audit.
8. **Cadangan sebelum posting**: Pertimbangkan cadangan database sebelum posting jika khawatir tentang perubahan yang tidak dapat dibalik.
9. **Koordinasi dengan penutupan periode**: Jalankan penyusutan sebelum penutupan periode untuk memastikan laporan keuangan akhir bulan akurat.
10. **Pelatihan pengguna**: Pastikan tim memahami sifat posting yang tidak dapat dibalik dan alur tinjauan yang tepat.

**Q: Bagaimana cara menjalankan penyusutan untuk aset baru yang baru saja diakuisisi?**

Pastikan perolehan sudah dicatat dengan tanggal mulai penyusutan yang valid. Tunggu sampai akhir periode >= tanggal mulai penyusutan. Saat menjalankan perhitungan, aset baru akan otomatis muncul di baris jika memenuhi semua kriteria. Tinjau baris untuk memastikan aset baru muncul dengan jumlah yang benar, lalu posting jika valid.

**Q: Apakah bisa menjalankan proses penyusutan untuk beberapa bulan sekaligus?**

Tidak disarankan. Setiap proses penyusutan hanya untuk satu periode (satu bulan). Jika ada periode yang terlewat, jalankan proses untuk setiap periode secara terpisah dan berurutan. Ini memastikan entri jurnal memiliki tanggal yang akurat per periode dan akumulasi penyusutan tercatat dengan benar per bulan.

**Q: Bagaimana cara membatalkan proses penyusutan yang sudah dijalankan tapi belum diposting?**

Proses dengan status dihitung bisa dibatalkan melalui endpoint atau proses manual. Pembatalan akan menghapus catatan AssetDepreciationLine tanpa mempengaruhi nilai aset. Setelah dibatalkan, bisa menjalankan perhitungan ulang untuk periode yang sama jika ada koreksi konfigurasi aset yang diperlukan.

**Q: Apa perbedaan antara straight-line method dan double-declining balance method?**

Straight-line method membagi nilai yang dapat disusutkan secara merata sepanjang useful life. Jumlah bulanan = (Biaya - Nilai Residu) / Useful Life Bulan. Double-declining balance menghitung penyusutan berdasarkan nilai buku dengan tarif dua kali lipat tarif straight-line, menghasilkan penyusutan lebih besar di awal useful life. Keduanya dihitung sesuai metode yang tersimpan di aset; straight-line method adalah default. Rumus dan contohnya ada di bagian 9.

**Q: Bagaimana cara melihat riwayat proses penyusutan yang sudah dilakukan?**

Halaman Penyusutan Aset menampilkan tabel riwayat semua proses. Filter berdasarkan Tahun Fiskal untuk melihat proses di tahun tertentu. Setiap baris menunjukkan periode, jumlah baris, status, dan nomor entri jurnal jika sudah diposting. Klik Lihat Baris untuk rincian per aset dari setiap proses.

**Q: Mengapa entri jurnal yang dibuat dari proses penyusutan masih berstatus draf?**

Entri jurnal dibuat dengan status draf untuk memberikan kesempatan tinjauan sebelum mempengaruhi buku besar. Ini memungkinkan tim keuangan memverifikasi akun-akun yang terlibat dan memastikan pemetaan sudah benar. Posting entri jurnal secara terpisah melalui modul Entri Jurnal untuk finalisasi.

**Q: Bagaimana hubungan penyusutan dengan penutupan periode?**

Penyusutan sebaiknya dilakukan sebelum penutupan periode. Penutupan periode mengunci periode untuk mencegah transaksi tambahan. Jika periode sudah ditutup, penyusutan tidak bisa dijalankan untuk periode tersebut. Pastikan penyusutan sudah dijalankan dan entri jurnal sudah diposting sebelum penutupan periode untuk memastikan laporan keuangan akurat.

**Q: Apa yang harus dilakukan jika hasil perhitungan penyusutan tidak sesuai perkiraan?**

Jangan posting. Tinjau baris untuk mengidentifikasi anomali. Periksa: aset yang tidak muncul (mungkin tidak memenuhi syarat), jumlah yang berbeda dari perkiraan (cek rumus dan useful life), atau akumulasi penyusutan yang tidak sesuai. Investigasi akar masalah di Profil Aset atau Kategori Aset. Batalkan proses jika perlu, perbaiki konfigurasi, lalu jalankan ulang perhitungan.

**Q: Bagaimana cara memastikan akun penyusutan sudah diset dengan benar untuk semua aset?**

Periksa Kategori Aset terlebih dahulu karena menyediakan akun penyusutan default. Pastikan setiap kategori memiliki Akun Beban Penyusutan dan Akun Akumulasi Penyusutan. Jika ada aset individual yang memerlukan akun berbeda, set di Profil Aset. Gunakan Dasbor Aset atau laporan untuk mengidentifikasi aset dengan akun yang belum lengkap sebelum menjalankan penyusutan.

**Q: Bisakah penyusutan dijalankan untuk tahun fiskal yang sudah ditutup?**

Tidak. Tahun fiskal yang sudah ditutup tidak bisa menerima transaksi baru. Pastikan semua penyusutan untuk tahun fiskal dilakukan sebelum penutupan akhir tahun. Jika ada periode yang terlewat di tahun fiskal yang sudah ditutup, perlu koordinasi dengan tim keuangan dan auditor untuk prosedur pembalik dan penyesuaian.