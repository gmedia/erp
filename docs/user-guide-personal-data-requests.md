# Panduan: Permintaan Data Pribadi

## Gambaran Umum

Halaman **Permintaan Data Pribadi** (`/personal-data-requests`) mencatat dan memproses permintaan orang yang datanya ada di
ERP: karyawan, pelanggan, pemasok, dan pelamar kerja. Ada tiga jenis permintaan: **Akses**, **Perbaikan**, dan
**Penghapusan**.

Penghapusan dikerjakan dengan **anonimisasi**: nama, kontak, dan nomor identitas diganti kode pengganti yang tidak bisa
dikembalikan. ERP tidak pernah menghapus atau menganonimkan data secara otomatis.

> Panduan ini bukan nasihat hukum, dan memakai halaman ini tidak otomatis berarti perusahaan sudah mematuhi hukum. Minta
> tim hukum memeriksa prosedur perusahaan, terutama bagian [Yang perlu diperiksa tim hukum](#yang-perlu-diperiksa-tim-hukum).

## Izin akses

| Izin | Kegunaan |
|---|---|
| `personal_data_request` | Melihat daftar, rincian, pratinjau, dan berita acara |
| `personal_data_request.process` | Mencatat, memeriksa identitas, mengunduh data, menyelesaikan, dan menolak |
| `personal_data_request.approve_deletion` | Menyetujui dan melaksanakan penghapusan |

Izin **process** memberi akses ke data yang sangat pribadi, termasuk NIK, rekening, dan gaji. Berikan hanya kepada petugas
yang ditunjuk. Berikan izin **approve_deletion** kepada orang yang berbeda.

Pengguna yang dibatasi satu cabang hanya melihat permintaan dan orang dari cabangnya.

Setelah upgrade di instalasi lama, izin sudah dibuat oleh migrasi tetapi belum diberikan ke siapa pun. Admin memberikannya
di halaman **Izin Akses**. Bila menu belum tampil di sidebar, jalankan `php artisan db:seed --class=MenuSeeder --force`
lalu muat ulang browser; `PermissionSeeder` tidak perlu dijalankan.

## Langkah-langkah

1. Klik **Tambah**, pilih jenis permintaan dan orangnya, lalu isi nama dan kontak pemohon.
2. Isi **Diterima pada** sesuai waktu permintaan benar-benar diterima. Batas waktu dihitung dari sini.
3. Buka permintaan, klik **Periksa identitas**, dan tulis apa yang diperiksa.
4. Kerjakan permintaan sesuai jenisnya, seperti dijelaskan di bawah.

Pemohon boleh orangnya sendiri, orang tua atau wali, atau penerima kuasa. Untuk wali dan penerima kuasa, periksa juga bukti
hubungannya.

**Catatan pemeriksaan identitas** cukup singkat, misalnya "KTP ditunjukkan langsung, nama dan foto cocok". Jangan menyalin
nomor KTP dan jangan mengunggah fotonya, supaya data pribadi yang dikumpulkan tidak bertambah.

## Batas waktu

Batas waktu bawaan adalah 72 jam sejak diterima, dihitung menurut jam kalender termasuk akhir pekan. Ini mengikuti batas
3 x 24 jam untuk akses dan perbaikan (UU 27/2022 pasal 30 ayat 1 dan pasal 32 ayat 2). Ubah lamanya di
**Pengaturan > Data Pribadi**; perubahan hanya berlaku untuk permintaan baru.

Permintaan ditandai **Mendekati batas waktu** saat sisanya 24 jam atau kurang, dan **Lewat batas waktu** setelahnya.

Untuk penghapusan, batas waktu ini ditulis **Target internal**, karena kami tidak menemukan batas waktu pelaksanaan di
peraturan yang kami baca.

## Akses

1. Setelah identitas diperiksa, klik **Unduh data**.
2. Serahkan berkas Excel itu kepada pemohon dengan cara yang aman, lalu hapus salinannya dari komputer Anda.
3. Klik **Selesaikan**.

Setiap kelompok data ada di lembar tersendiri. Untuk karyawan yang pernah pindah perusahaan di instalasi ini, riwayat kerja dan
gajinya di perusahaan lain ikut masuk; periksa isinya sebelum diserahkan. Kata sandi dan token login tidak disertakan. ERP tidak menyimpan berkasnya,
tetapi mencatat siapa yang mengunduh dan kapan.

## Perbaikan

1. Tulis data yang salah dan isi yang benar saat mencatat permintaan.
2. Setelah identitas diperiksa, klik **Buka data** dan ubah lewat halaman yang biasa.
3. Kembali ke permintaan, klik **Selesaikan**, dan tulis apa yang diubah.

Lamaran kerja yang sudah ditutup tidak bisa diubah di halaman rekrutmen.

## Penghapusan

1. Periksa **Pratinjau penghapusan** di rincian permintaan. Isinya data yang akan dianonimkan, data yang tetap disimpan, dan
   alasannya.
2. Orang kedua membuka permintaan dan mengklik **Setujui penghapusan**. Orang yang mencatat atau memeriksa identitas tidak
   bisa menyetujui.
3. Klik **Anonimkan sekarang**. Tindakan ini tidak dapat dibatalkan.
4. Beri tahu pemohon, lalu klik **Catat pemberitahuan**. Pemberitahuan dilakukan paling lama 3 x 24 jam sebelum atau sesudah
   penghapusan (PP 33/2026 pasal 87 ayat 5). Selama belum dicatat, permintaan diberi tanda.
5. Unduh **Berita acara (PDF)** dan simpan. Isinya tidak memuat data yang dihapus.

### Simpan dokumen lebih dulu

Faktur, nota kredit, slip gaji, dan beberapa dokumen lain mengambil nama dari data induk saat dicetak. Barisnya tidak diubah,
tetapi bila dicetak ulang setelah penghapusan, yang tampil adalah kode pengganti. Karena itu, simpan PDF-nya di luar ERP
sebelum menyetujui. Penyetuju harus menyatakan ini sudah dilakukan. Faktur pajak dan bukti potong menyimpan namanya sendiri,
jadi tidak terpengaruh.

### Kapan penghapusan tertahan

Penghapusan ditolak selama orangnya masih aktif:

- karyawan masih bekerja, memegang aset, atau punya uang muka, klaim, dan penggajian yang belum selesai;
- pelanggan atau pemasok punya dokumen terbuka atau sisa saldo;
- lamaran atau penawaran kerja masih diproses;
- orang yang sama punya permintaan lain yang belum dijawab.

### Yang tetap disimpan

| Data | Alasan |
|---|---|
| Faktur, tagihan, pembayaran, faktur pajak, bukti potong, jurnal | Pembukuan dan pajak disimpan 10 tahun (UU 8/1997 pasal 11 ayat 1, UU KUP pasal 28 ayat 11) |
| Slip gaji, riwayat kerja, absensi, cuti, dan lembur | Dasar jurnal penggajian dan PPh 21 |
| Hasil penilaian, tahap lamaran, waktu login, dan riwayat persetujuan | Catatan operasional tanpa nama atau kontak |
| Permintaan ini | Bukti penanganan |

Baris audit log tetap ada beserta pelaku, waktu, dan nama kolomnya. Hanya nilai pribadinya yang diganti.

## Menolak permintaan

Klik **Tolak** dan tulis alasannya. Sampaikan alasan itu kepada pemohon, lalu klik **Catat pemberitahuan**.

## Data pemohon di halaman ini

Nama dan kontak pemohon juga data pribadi. ERP menghapusnya dari permintaan setelah tidak dibutuhkan:

- akses dan perbaikan: saat permintaan diselesaikan;
- penolakan dan penghapusan: setelah pemberitahuan dicatat.

Hubungan pemohon, catatan pemeriksaan identitas, pelaku, dan waktu setiap langkah tetap disimpan sebagai bukti.

## Batasan

Data berikut **tidak** termasuk dalam unduhan maupun anonimisasi. Periksa secara manual:

- prospek dan peluang CRM, kunjungan lapangan, dan pesan omnichannel;
- percakapan asisten AI, notifikasi, data impor migrasi, dan respons penyedia pembayaran;
- mutasi rekening bank dan peminjaman kendaraan (kecuali foto pengambilan);
- teks bebas di dokumen yang disimpan, misalnya catatan faktur;
- berkas yang sudah diekspor, dicetak, atau dikirim ke luar ERP.

**Backup tidak dihapus dan tidak diubah.** ERP tidak menghapus data dari backup yang sudah ada dan tidak mengubah isinya.
Data lama masih ada di backup sampai masa simpannya habis. Bila backup dipulihkan, penghapusan harus dilaksanakan ulang.

Halaman ini juga tidak menangani penarikan persetujuan, pembatasan, keberatan, portabilitas data, dan pemberitahuan kebocoran
data.

## Yang perlu diperiksa tim hukum

- **Anonimisasi sebagai penghapusan.** Peraturan yang kami baca tidak menyebut anonimisasi secara tegas sebagai pengganti
  penghapusan.
- **Backup.** PP 33/2026 pasal 82 ayat 4 memasukkan backup ke dalam cakupan penghapusan, sedangkan ERP tidak mengubahnya.
  Tentukan masa simpan backup dan prosedurnya.
- **Karyawan lintas perusahaan.** Data induk karyawan dipakai bersama semua perusahaan di instalasi ini, jadi penghapusan
  berlaku untuk semuanya. Penghapusan tertahan selama ia masih bekerja di salah satunya.
- **Masa simpan data karyawan.** Kami tidak menemukan masa simpan untuk data kerja karyawan swasta.
- **Dokumen yang dicetak ulang.** Pastikan arsip di luar ERP cukup untuk kewajiban pembukuan.
- **Sumber peraturan.** Salinan naskah bertanda tangan PP 33/2026 yang dipakai untuk ringkasan ini bertanggal
  **16 Januari 2027** dan **belum diverifikasi di situs JDIH resmi**. Nomor pasal dan batas waktu yang disebut di panduan
  ini harus dicocokkan tim hukum dengan naskah resmi sebelum dipakai sebagai dasar keputusan.
