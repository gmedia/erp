# Panduan: Jurnal Posting

## Gambaran Umum

Jurnal Posting adalah alat posting batch yang memungkinkan akuntan untuk meninjau dan memposting beberapa jurnal draf sekaligus. Fitur ini menampilkan daftar jurnal yang belum diposting dengan kotak centang untuk seleksi batch. Pengguna dapat memfilter berdasarkan tanggal, tahun fiskal, dan status. Setelah tinjauan, pengguna mengklik "Posting Terpilih" untuk memposting semua jurnal yang dipilih secara bersamaan.

Untuk mengakses Jurnal Posting, pengguna memerlukan izin akses `posting_journal`. Fitur ini bersifat non-CRUD karena merupakan alat alur kerja, bukan halaman manajemen data. Jurnal Posting sangat penting untuk proses tutup buku akhir bulan karena memastikan semua jurnal sudah ditinjau sebelum diposting ke buku besar.

Backend menggunakan `PostJournalAction` untuk validasi dan eksekusi posting batch. Setiap jurnal yang dipilih akan divalidasi apakah balanced (total debit = total kredit) sebelum diposting.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Jurnal Posting | /posting-journals | Menampilkan daftar jurnal draf untuk posting batch ke buku besar |

## 1. Mengakses Jurnal Posting

### Langkah-langkah:

1. Masuk ke aplikasi dengan akun yang memiliki izin akses `posting_journal`.
2. Klik menu **Jurnal Posting** di bilah samping atau akses langsung melalui URL `/posting-journals`.
3. Halaman akan menampilkan daftar jurnal dengan status `draft` yang siap untuk diposting.

### Catatan:

Hanya jurnal dengan status `draft` yang akan ditampilkan di halaman ini. Jurnal yang sudah diposting atau batal tidak akan muncul.

Pengguna yang tercatat di satu cabang hanya melihat dan memposting jurnal cabangnya. Jurnal tanpa cabang diposting oleh pemegang izin `view_all_branches` atau pengguna tanpa cabang.

## 2. Memahami Tampilan Daftar Jurnal

Halaman Jurnal Posting menampilkan tabel dengan informasi jurnal draf.

### Kolom yang Ditampilkan:

| Kolom | Deskripsi |
|-------|-----------|
| Checkbox | Untuk memilih jurnal yang akan diposting |
| Journal | Nomor jurnal, tanggal, dan deskripsi |
| Lines | Jumlah baris jurnal dan pratinjau akun |
| Debit | Total debit jurnal |
| Credit | Total kredit jurnal |
| Status | Status jurnal (draft/posted/void) |
| Actions | Tombol untuk melihat rincian jurnal |

### Informasi Ringkasan:

Di bagian atas tabel terdapat informasi ringkasan:

- **Jurnal Draf**: Total jurnal draf yang tersedia
- **Menampilkan**: Rentang data yang ditampilkan di halaman saat ini
- **Total halaman**: Total debit dan kredit untuk semua jurnal di halaman saat ini
- **Dipilih**: Jumlah jurnal yang dipilih
- **Total dipilih**: Total debit dan kredit untuk jurnal yang dipilih

## 3. Mencari Jurnal

Gunakan fitur pencarian untuk menemukan jurnal spesifik.

### Langkah-langkah:

1. Temukan kolom pencarian di bagian kanan atas halaman.
2. Ketik kata kunci pencarian (nomor jurnal, deskripsi, atau referensi).
3. Tabel akan otomatis memfilter berdasarkan kata kunci yang dimasukkan.

### Tips Pencarian:

- Pencarian bersifat case-insensitive
- Hasil pencarian akan mencocokkan dengan nomor jurnal, deskripsi, atau referensi
- Kosongkan kolom pencarian untuk menampilkan semua jurnal

## 4. Memilih Jurnal untuk Posting

Pilih satu atau beberapa jurnal yang akan diposting.

### Memilih Jurnal Individual:

1. Klik kotak centang di sisi kiri baris jurnal yang diinginkan.
2. Kotak centang akan tercentang dan jurnal masuk ke daftar seleksi.
3. Ulangi untuk jurnal lain yang ingin dipilih.

### Memilih Semua Jurnal di Halaman:

1. Klik kotak centang di judul tabel (pojok kiri atas).
2. Semua jurnal di halaman saat ini akan terpilih.
3. Klik lagi untuk membatalkan seleksi semua.

### Membatalkan Seleksi:

Klik tombol **Bersihkan** untuk menghapus semua seleksi. Tombol ini hanya aktif jika ada jurnal yang dipilih.

## 5. Melihat Rincian Jurnal

Sebelum memposting, pastikan untuk meninjau rincian jurnal.

### Langkah-langkah:

1. Klik tombol **Mata** (ikon mata) di kolom Aksi pada baris jurnal yang ingin dilihat.
2. Dialog rincian jurnal akan muncul menampilkan informasi lengkap.
3. Periksa baris-baris jurnal, akun, dan nominal debit/kredit.
4. Pastikan total debit sama dengan total kredit (balanced).
5. Klik tombol **Tutup** atau klik di luar dialog untuk menutup.

### Informasi dalam Dialog Rincian:

- Nomor jurnal dan tanggal
- Deskripsi dan referensi
- Daftar baris jurnal dengan:
  - Kode dan nama akun
  - Nominal debit
  - Nominal kredit
  - Deskripsi per baris (jika ada)
- Total debit dan kredit

## 6. Memposting Jurnal Terpilih

Setelah yakin dengan seleksi, lakukan posting.

### Prasyarat Posting:

- Minimal satu jurnal harus dipilih
- Setiap jurnal yang dipilih harus **balanced** (total debit = total kredit)

### Langkah-langkah:

1. Pilih jurnal-jurnal yang akan diposting (lihat bagian 4).
2. Periksa ringkasan **Total dipilih** untuk memastikan jumlahnya benar.
3. Klik tombol **Posting Terpilih (X)** di bagian kanan atas.
4. Sistem akan memvalidasi dan memposting semua jurnal terpilih.
5. Notifikasi berhasil akan muncul menampilkan jumlah jurnal yang berhasil diposting.

### Hasil Posting:

Setelah posting berhasil:

- Status jurnal berubah dari `draft` menjadi `posted`
- Kolom `posted_at` terisi dengan stempel waktu posting
- Kolom `posted_by` terisi dengan ID pengguna yang melakukan posting
- Jurnal tidak akan lagi muncul di halaman Jurnal Posting

## 7. Menangani Kegagalan Posting

Jika ada jurnal yang gagal diposting, sistem akan menampilkan informasi kegagalan.

### Penyebab Kegagalan Umum:

| Penyebab | Deskripsi | Solusi |
|----------|-----------|--------|
| Jurnal tidak seimbang | Total debit tidak sama dengan total kredit | Ubah jurnal di modul Entri Jurnal, pastikan debit = kredit |
| Sudah diposting | Jurnal sudah pernah diposting | Tidak perlu tindakan, jurnal sudah di buku besar |
| Status berubah | Status jurnal berubah (misalnya dibatalkan) | Muat ulang halaman untuk melihat status terbaru |

### Langkah-langkah Menangani Kegagalan:

1. Perhatikan notifikasi kegagalan yang menampilkan daftar jurnal gagal dan alasannya.
2. Catat nomor jurnal yang gagal.
3. Buka modul **Entri Jurnal** untuk mengubah jurnal tersebut.
4. Perbaiki masalah (misalnya menambah baris untuk menyeimbangkan).
5. Kembali ke halaman Jurnal Posting dan posting ulang.

## 8. Penomoran Halaman dan Navigasi Data

Jika jumlah jurnal draf melebihi kapasitas halaman, gunakan fitur penomoran halaman.

### Kontrol Penomoran Halaman:

- **Sebelumnya/Selanjutnya**: Navigasi ke halaman sebelumnya atau berikutnya
- **Nomor halaman**: Klik nomor halaman untuk langsung menuju halaman tersebut
- **Per halaman**: Ubah jumlah data per halaman (biasanya 10, 25, 50, 100)

### Catatan Penting:

Pemilihan kotak centang bersifat per halaman. Jika Anda memilih jurnal di halaman 1 lalu pindah ke halaman 2, seleksi di halaman 1 tidak akan terbawa. Posting hanya mempengaruhi jurnal yang saat ini tercentang di halaman yang sedang ditampilkan.

## 9. Alur Kerja Jurnal Posting

```
Masuk dengan izin akses posting_journal
    |
    v
Buka Jurnal Posting (/posting-journals)
    |
    v
Tinjau Daftar Jurnal Draf
    |
    v
Cari/Filter jika perlu
    |
    v
Pilih Jurnal yang Akan Diposting
    |
    v
Lihat Rincian (opsional tapi direkomendasikan)
    |
    v
Verifikasi Total Dipilih
    |
    v
Klik Posting Terpilih
    |
    v
+------------------+------------------+
|                  |                  |
v                  v                  v
Berhasil         Gagal             Sebagian
|                  |                  |
v                  v                  v
Jurnal berstatus  Perbaiki di       Tinjau
diposting, hilang Entri Jurnal      kegagalan
dari daftar       lalu coba lagi    per jurnal
```

## 10. Skenario Penggunaan Umum

### Skenario 1: Posting Jurnal Akhir Bulan

1. Buka halaman Jurnal Posting pada hari kerja terakhir bulan berjalan.
2. Tinjau seluruh jurnal draf yang ada.
3. Gunakan pencarian jika ada jurnal spesifik yang dicari.
4. Klik tombol rincian untuk jurnal-jurnal yang perlu diperiksa.
5. Setelah yakin, klik kotak centang di judul tabel untuk memilih semua.
6. Klik **Posting Terpilih**.
7. Verifikasi notifikasi berhasil.
8. Jika ada kegagalan, perbaiki dan coba lagi.

### Skenario 2: Posting Jurnal Terpilih

1. Buka halaman Jurnal Posting.
2. Gunakan pencarian untuk menemukan jurnal dengan nomor atau deskripsi tertentu.
3. Klik kotak centang hanya untuk jurnal yang ingin diposting.
4. Periksa ringkasan **Total dipilih**.
5. Klik **Posting Terpilih**.
6. Ulangi proses untuk jurnal lain jika diperlukan.

### Skenario 3: Tinjauan Sebelum Posting Massal

1. Buka halaman Jurnal Posting.
2. Untuk setiap jurnal di halaman:
   - Klik tombol rincian (Mata)
   - Periksa akun-akun yang terlibat
   - Pastikan nominal sesuai
   - Pastikan jurnal balanced
3. Catat jurnal yang bermasalah.
4. Buka modul Entri Jurnal untuk memperbaiki jurnal bermasalah.
5. Kembali ke Jurnal Posting dan posting jurnal yang sudah benar.

## FAQ

**Q: Bagaimana cara memposting jurnal secara batch (sekaligus banyak)?**
A: Buka halaman Jurnal Posting, centang kotak centang pada beberapa jurnal draf yang ingin diposting, lalu klik tombol Posting. Sistem akan memproses semua jurnal terpilih dalam satu operasi posting. Pastikan setiap jurnal sudah balanced sebelum diposting.

**Q: Kenapa jurnal yang baru saja saya buat tidak muncul di daftar Jurnal Posting?**
A: Daftar Jurnal Posting hanya menampilkan jurnal berstatus draf. Jika jurnal dibuat langsung dengan status posted, jurnal tersebut tidak akan muncul. Coba muat ulang halaman jika jurnal baru saja dibuat dan pastikan filter periode tidak menyembunyikannya.

**Q: Apa yang terjadi setelah jurnal diposting?**
A: Setelah diposting, status jurnal berubah dari draft menjadi posted, saldo akun di buku besar (general ledger) diperbarui, dan kolom posted_at serta posted_by terisi. Jurnal yang sudah diposting tidak lagi muncul di daftar Jurnal Posting.

**Q: Bagaimana cara membatalkan posting yang sudah dilakukan?**
A: Tidak ada fitur pembatalan posting langsung karena posting bersifat permanen. Untuk mengoreksi jurnal yang sudah diposting, buat jurnal pembalik (reversing entry) di modul Entri Jurnal dengan mereferensikan jurnal asli, lalu posting jurnal pembalik tersebut.

**Q: Apa tips untuk posting di akhir bulan atau akhir periode?**
A: Pastikan semua transaksi sudah dicatat sebagai draf sebelum mulai posting, posting secara bertahap per jenis transaksi, dan verifikasi daftar Jurnal Posting kosong sebelum melakukan tutup buku (penutupan periode). Koordinasikan dengan tim akuntansi agar tidak ada jurnal yang tertinggal.

**Q: Berapa jumlah maksimal jurnal yang bisa diposting dalam satu batch?**
A: Sistem tidak menetapkan hard limit, tetapi untuk performa optimal disarankan memposting maksimal 50-100 jurnal per batch. Jika ada ratusan jurnal, lakukan posting secara bertahap agar proses lebih stabil.

**Q: Kenapa posting gagal meskipun jurnal terlihat sudah benar?**
A: Posting bisa gagal karena beberapa kondisi: jurnal tidak balanced (total debit tidak sama dengan total kredit), periode fiskal sudah ditutup (status bukan open), ada lock pada catatan jurnal akibat akses bersamaan, atau gangguan koneksi database saat proses posting.

**Q: Bagaimana cara verifikasi setelah posting selesai?**
A: Buka modul Entri Jurnal dan filter berdasarkan status posted untuk memastikan jurnal sudah tercatat. Periksa juga kolom posted_at dan posted_by pada rincian jurnal, serta cek saldo akun terkait di buku besar untuk memastikan pembaruan sudah benar.

**Q: Apa hubungan Jurnal Posting dengan proses tutup buku (penutupan periode)?**
A: Semua jurnal harus sudah diposting sebelum periode ditutup. Penutupan periode akan mengunci periode sehingga tidak ada lagi jurnal yang bisa diposting ke periode tersebut. Pastikan daftar Jurnal Posting kosong untuk periode yang akan ditutup.

**Q: Apa tips tinjauan sebelum memposting jurnal?**
A: Buka rincian setiap jurnal untuk memeriksa akun-akun yang terlibat, pastikan nominal sesuai dokumen sumber, dan konfirmasi jurnal sudah balanced. Catat nomor jurnal yang akan diposting sebagai referensi, dan pastikan tidak ada rekan tim yang sedang mengubah jurnal tersebut.

**Q: Apakah saya bisa memposting jurnal dari periode atau tanggal yang berbeda sekaligus?**
A: Ya, Anda bisa memposting jurnal dari tanggal berbeda dalam satu operasi posting karena sistem tidak membatasi berdasarkan periode. Namun pastikan setiap periode fiskal yang terkait masih berstatus open agar jurnal dapat diposting.

**Q: Di mana saya bisa melihat riwayat posting jurnal?**
A: Riwayat posting dapat dilihat dari modul Entri Jurnal dengan filter status posted, serta dari kolom posted_at dan posted_by di rincian jurnal yang menunjukkan kapan dan oleh siapa jurnal diposting.
