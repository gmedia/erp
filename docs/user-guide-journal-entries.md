# Panduan: Jurnal Umum

## Gambaran Umum

Entri Jurnal adalah modul inti akuntansi untuk mencatat transaksi keuangan dalam bentuk jurnal umum. Setiap entri jurnal mengikuti prinsip double-entry bookkeeping di mana total debit harus sama dengan total kredit.

Modul ini digunakan untuk:
- Mencatat transaksi manual yang tidak otomatis dihasilkan dari modul lain
- Membuat entri penyesuaian untuk penyesuaian akhir periode
- Merekam jurnal penutup (closing entries)
- Memasukkan saldo awal saat migrasi data

Setiap entri jurnal memiliki:
- **Nomor Entri**: Nomor jurnal otomatis dengan format `JV-{Tahun}-{NomorUrut}`
- **Tanggal**: Tanggal transaksi
- **Referensi**: Nomor referensi opsional (misalnya nomor bukti)
- **Deskripsi**: Keterangan transaksi
- **Baris**: Daftar baris jurnal (akun, debit, kredit, memo)
- **Status**: Draf atau Diposting

## Menu & Navigasi

| Menu | URL | Deskripsi |
|------|-----|-----------|
| Entri Jurnal | `/journal-entries` | Daftar semua jurnal umum |
| Entri Jurnal Baru | Tombol "Tambah" di bilah alat | Formulir tambah jurnal baru |
| Lihat Rincian | Klik ikon mata pada baris | Dialog rincian jurnal lengkap |
| Ubah | Klik ikon pensil pada baris (hanya status Draf) | Formulir ubah jurnal |
| Hapus | Klik ikon sampah pada baris (hanya status Draf) | Hapus jurnal |
| Lampiran | Bagian "Lampiran" di dialog rincian | Memasang, mengganti, mengunduh, atau menghapus bukti pendukung |
| Balik Jurnal | Tombol "Balik Jurnal" di dialog rincian (hanya jurnal manual berstatus Diposting) | Memposting jurnal pembalik |
| Ekspor | Tombol "Ekspor" di bilah alat | Ekspor ke Excel |

**Izin Akses**: Diperlukan izin akses `journal_entry` untuk mengakses modul ini. Membalik jurnal juga memerlukan `posting_journal.edit`, izin yang sama dengan memposting jurnal.

**Cabang**: Pengguna yang tercatat di satu cabang hanya melihat jurnal cabangnya, dan jurnal barunya selalu masuk ke cabang itu. Jurnal tanpa cabang berlaku untuk seluruh perusahaan, jadi tidak tampil baginya. Pemegang izin `view_all_branches` dan pengguna tanpa cabang melihat semua cabang di perusahaannya.

---

## 1. Melihat Daftar Entri Jurnal

Halaman utama menampilkan tabel semua jurnal dengan kolom:

| Kolom | Keterangan | Dapat Diurutkan |
|-------|------------|-----------------|
| Entry Number | Nomor jurnal otomatis | Ya |
| Date | Tanggal transaksi | Ya |
| Description | Keterangan jurnal | Tidak |
| Reference | Nomor referensi | Ya |
| Total Amount | Nilai total (debit/kredit) | Ya |
| Status | Status jurnal (DRAFT/POSTED) | Ya |

### 1.1 Menggunakan Filter

Tersedia beberapa filter untuk memudahkan pencarian:

- **Pencarian**: Cari berdasarkan nomor jurnal, deskripsi, atau referensi
- **Status**: Filter berdasarkan status (Draf atau Diposting)
- **Rentang Tanggal**: Filter berdasarkan rentang tanggal

### 1.2 Mengurutkan Data

Klik judul kolom yang dapat diurutkan untuk mengurutkan data naik atau turun. Kolom yang dapat diurutkan ditandai dengan ikon panah pada judul kolom.

### 1.3 Mengekspor Data

1. Klik tombol **Ekspor** di bilah alat atas
2. Sistem akan mengunduh file Excel berisi data jurnal sesuai filter aktif
3. Kolom ekspor meliputi: Entry Number, Date, Description, Reference, Total Amount, Status, dan rincian baris

---

## 2. Menambah Entri Jurnal Baru

### 2.1 Membuka Formulir Tambah

1. Klik tombol **Tambah Entri Jurnal** di bilah alat
2. Formulir tambah jurnal akan muncul

### 2.2 Mengisi Bagian Utama Jurnal

Isi kolom berikut:
- **Tanggal**: Tanggal transaksi (wajib)
- **Referensi**: Nomor referensi/bukti (opsional)
- **Deskripsi**: Keterangan transaksi (wajib)

### 2.3 Menambah Baris Jurnal

1. Klik tombol **Tambah Baris** di bagian Baris Jurnal
2. Dialog formulir baris akan muncul

Isi kolom pada dialog:
- **Akun**: Pilih akun dari Bagan Akun (wajib)
- **Debit**: Nilai debit (isi salah satu: debit atau kredit)
- **Kredit**: Nilai kredit (isi salah satu: debit atau kredit)
- **Memo**: Catatan tambahan untuk baris ini (opsional)
- **Cabang**: Cabang terkait (jika multi-cabang)

3. Klik **Simpan** untuk menambahkan baris
4. Ulangi langkah ini untuk setiap baris jurnal

### 2.4 Menyeimbangkan Jurnal

Sistem akan otomatis menghitung total debit dan kredit. Indikator keseimbangan menunjukkan:
- **Seimbang (0)**: Total debit = total kredit, tombol Kirim aktif
- **Tidak Seimbang (selisih)**: Total debit ≠ total kredit, tombol Kirim nonaktif

> **Penting**: Jurnal tidak dapat disimpan hingga total debit sama dengan total kredit.

### 2.5 Menyimpan Jurnal

1. Pastikan jurnal sudah seimbang
2. Klik tombol **Kirim**
3. Jurnal akan tersimpan dengan status **Draf**

### 2.6 Mengelola Baris Jurnal

Setelah menambah baris, Anda dapat:
- **Ubah**: Klik ikon pensil pada baris yang ingin diubah
- **Hapus**: Klik ikon sampah pada baris yang ingin dihapus
- **Urutan**: Baris dapat diurutkan ulang sesuai kebutuhan

---

## 3. Melihat Rincian Entri Jurnal

### 3.1 Membuka Dialog Rincian

1. Klik ikon **mata** (Lihat) pada baris jurnal yang ingin dilihat
2. Dialog rincian akan menampilkan informasi lengkap

### 3.2 Informasi yang Ditampilkan

Dialog rincian menampilkan:
- **Bagian Utama**: Entry Number, Date, Reference, Status, Description
- **Tabel Baris**: Daftar baris jurnal dengan kolom:
  - Account (kode dan nama akun)
  - Debit
  - Credit
  - Memo
- **Bagian Bawah**: Total Debit dan Total Credit

Jurnal yang sudah dibalik menampilkan nomor jurnal pembaliknya. Jurnal pembalik menampilkan nomor jurnal asalnya.

### 3.3 Lampiran

Setiap jurnal bisa memiliki satu lampiran, misalnya bukti transfer atau memo yang sudah ditandatangani. Lampiran bisa diubah pada status apa pun, termasuk Diposting. Nilai, baris, dan status jurnal tidak berubah.

1. Buka rincian jurnal, lalu klik **Pilih Berkas** di bagian **Lampiran**
2. Tunggu sampai unggahan selesai, lalu klik **Simpan Lampiran**

Yang perlu diketahui:
- Berkas yang diterima: PDF, JPG, PNG, atau WebP, maksimal 10 MB
- Memasang, mengganti, dan menghapus lampiran memerlukan izin `journal_entry.edit`. Pengguna lain yang bisa melihat jurnal tetap bisa mengunduhnya
- **Ganti Lampiran** dan **Hapus Lampiran** menghapus berkas lama secara permanen. Riwayat perubahan mencatat nama berkas dan pelakunya
- Menghapus jurnal Draf juga menghapus lampirannya

---

## 4. Mengubah Entri Jurnal

### 4.1 Syarat Ubah

Jurnal hanya dapat diubah jika status masih **Draf**. Jurnal dengan status **Diposting** tidak dapat diubah.

### 4.2 Langkah Ubah

1. Klik ikon **pensil** (Ubah) pada baris jurnal dengan status Draf
2. Formulir ubah akan muncul dengan data jurnal yang sudah terisi
3. Ubah kolom atau baris jurnal sesuai kebutuhan
4. Pastikan jurnal tetap seimbang
5. Klik **Kirim** untuk menyimpan perubahan

---

## 5. Menghapus Entri Jurnal

### 5.1 Syarat Hapus

Jurnal hanya dapat dihapus jika status masih **Draf**. Jurnal dengan status **Diposting** tidak dapat dihapus.

### 5.2 Langkah Hapus

1. Klik ikon **sampah** (Hapus) pada baris jurnal dengan status Draf
2. Konfirmasi penghapusan pada dialog yang muncul
3. Jurnal akan dihapus permanen dari sistem

> **Peringatan**: Penghapusan jurnal bersifat permanen dan tidak dapat dibatalkan.

---

## 6. Status Entri Jurnal

### 6.1 Draf

- Status awal saat jurnal baru dibuat
- Masih dapat diubah dan dihapus
- Belum mempengaruhi laporan keuangan
- Belum tercatat di buku besar

### 6.2 Diposting

- Status setelah jurnal diposting
- Tidak dapat diubah atau dihapus
- Sudah mempengaruhi laporan keuangan
- Sudah tercatat di buku besar dan neraca saldo
- Dikoreksi dengan jurnal pembalik, lihat bagian 6.3

> **Catatan**: Proses posting dilakukan melalui alur kerja terpisah atau otomatis tergantung konfigurasi sistem.

### 6.3 Membalik Jurnal yang Sudah Diposting

1. Buka rincian jurnal, lalu klik **Balik Jurnal**
2. Isi **Tanggal Pembalik** bila bukan hari ini, dan **Alasan** bila perlu
3. Klik **Balik Jurnal**. Sistem langsung memposting jurnal baru dengan debit dan kredit yang ditukar di setiap baris

Yang perlu diketahui:
- Jurnal asal tidak berubah dan tetap berstatus Diposting. Keduanya saling menunjuk di dialog rincian
- Tanggal pembalik tidak boleh sebelum tanggal jurnal asal, dan harus berada di tahun fiskal serta periode yang masih terbuka
- Satu jurnal hanya bisa dibalik sekali, dan jurnal pembalik tidak bisa dibalik lagi
- Jurnal dari dokumen atau modul lain, misalnya faktur, penyusutan aset, atau jurnal berulang, tidak bisa dibalik di sini. Batalkan dari dokumen sumbernya. Hasil jurnal berulang tidak punya pembatalan sendiri, jadi koreksi dengan jurnal baru

---

## 7. Validasi dan Aturan Bisnis

### 7.1 Double-Entry Bookkeeping

Setiap jurnal harus memenuhi prinsip double-entry:
- Total Debit = Total Kredit
- Setiap baris minimal memiliki satu nilai (debit atau kredit)
- Satu baris tidak boleh memiliki nilai debit dan kredit sekaligus

### 7.2 Tahun Fiskal

- Tanggal jurnal harus berada dalam periode tahun fiskal yang aktif (status Terbuka)
- Jika tidak ada tahun fiskal untuk tanggal tersebut, sistem akan menolak penyimpanan
- Tahun fiskal yang Ditutup atau Terkunci tidak dapat menerima jurnal baru

### 7.3 Nomor Entri

- Nomor Entri dibuat otomatis dengan format `JV-{Tahun}-{NomorUrut}`
- Nomor bersifat unik per tahun fiskal
- Tidak dapat diubah manual

### 7.4 Cabang (Multi-Cabang)

- Untuk sistem multi-cabang, setiap baris jurnal dapat terkait dengan cabang tertentu
- Transaksi antar cabang akan otomatis menghasilkan jurnal inter-branch clearing

### 7.5 Departemen (Laba Rugi per Departemen)

- Departemen hanya berlaku untuk baris akun **pendapatan** dan **beban**
- Baris akun aset, utang, dan ekuitas tidak dapat diisi departemen; isian departemen pada baris tersebut ditolak (422)
- Dokumen sumber (Faktur Pelanggan, Tagihan Pemasok, Nota Kredit) hanya meneruskan departemen ke baris pendapatan/beban
- Pembayaran Utang dan Penerimaan Piutang tidak membawa departemen, karena hanya menyentuh akun kas/bank, utang, dan piutang

---

## 8. Integrasi dengan Modul Lain

Entri Jurnal terintegrasi dengan:

| Modul | Hubungan |
|-------|----------|
| Bagan Akun | Sumber daftar akun untuk baris jurnal |
| Tahun Fiskal | Penentuan periode tahun fiskal yang valid |
| Cabang | Menetapkan cabang per baris jurnal |
| Buku Besar | Entri diposting tercatat di buku besar |
| Neraca Saldo | Entri diposting mempengaruhi saldo akun |
| Laporan Keuangan | Sumber data untuk laporan keuangan |

---

## FAQ

**Q: Bagaimana cara membuat entri penyesuaian?**

Buat entri jurnal baru dengan tanggal pada akhir periode. Isi deskripsi dengan keterangan "Adjusting Entry", masukkan baris-baris penyesuaian sesuai kebutuhan, dan pastikan jurnal seimbang sebelum menyimpan.

**Q: Mengapa tombol Kirim tidak aktif?**

Tombol Kirim tidak aktif jika total debit tidak sama dengan total kredit, ada kolom wajib yang belum diisi, atau tanggal jurnal di luar periode tahun fiskal yang aktif.

**Q: Apakah jurnal yang sudah diposting bisa dibatalkan?**

Jurnal yang sudah diposting tidak dapat diubah atau dihapus. Jika terjadi kesalahan pada jurnal manual, buka rinciannya lalu klik **Balik Jurnal**. Lihat bagian 6.3.

**Q: Bagaimana cara mencari jurnal tertentu?**

Gunakan filter Pencarian untuk mencari berdasarkan nomor jurnal, deskripsi, atau nomor referensi. Filter Rentang Tanggal untuk membatasi periode, dan Status untuk memfilter berdasarkan status jurnal.

**Q: Apa yang terjadi jika tahun fiskal sudah ditutup?**

Jika tahun fiskal sudah Ditutup atau Terkunci, tidak dapat membuat jurnal baru dengan tanggal dalam periode tersebut, tidak dapat mengubah atau menghapus jurnal yang ada, dan laporan keuangan untuk periode tersebut sudah final.

**Q: Bagaimana format nomor jurnal?**

Format: `JV-{Tahun}-{NomorUrut5Digit}`. Contoh: `JV-2025-00001`. Nomor dibuat otomatis dan berurutan per tahun fiskal.

**Q: Apakah bisa impor entri jurnal dari file?**

Saat ini entri jurnal harus dibuat manual melalui formulir. Untuk volume besar, hubungi administrator sistem untuk proses unggah batch.

**Q: Apa perbedaan jurnal Draf dan Diposting?**

Draf adalah status awal saat jurnal baru dibuat — masih bisa diubah dan dihapus, belum mempengaruhi laporan keuangan. Diposting berarti jurnal sudah final — tidak bisa diubah/dihapus, sudah tercatat di buku besar dan mempengaruhi neraca saldo.

**Q: Bagaimana jika satu baris jurnal butuh lebih dari satu akun?**

Setiap baris jurnal hanya bisa memiliki satu akun. Jika transaksi melibatkan banyak akun, tambahkan beberapa baris jurnal — masing-masing dengan akun, nilai debit atau kredit, dan memo tersendiri.

**Q: Apakah entri jurnal bisa memiliki cabang berbeda per baris?**

Ya. Untuk sistem multi-cabang, setiap baris jurnal dapat ditetapkan ke cabang tertentu. Ini berguna untuk transaksi antar cabang yang akan otomatis menghasilkan jurnal inter-branch clearing.

**Q: Tips pengisian entri jurnal yang efisien?**

Siapkan semua data (tanggal, akun, nilai) sebelum mulai mengisi. Gunakan Referensi dengan konsisten untuk memudahkan penelusuran. Tulis Deskripsi yang jelas untuk jejak audit. Periksa keseimbangan debit-kredit sebelum kirim. Tinjau semua rincian di dialog Lihat sebelum melakukan posting.
