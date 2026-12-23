# Panduan: Multi-Mata Uang & Kurs

## Gambaran Umum

Modul multi-mata uang memungkinkan dokumen penjualan dan pembelian dicatat dalam mata uang asing
(valas), sementara seluruh pelaporan keuangan tetap dinyatakan dalam **IDR** sebagai mata uang basis.
Kurs tukar disimpan sebagai **kurs bertanggal efektif**, sehingga setiap transaksi memakai kurs yang
berlaku pada tanggalnya.

Dengan modul ini Anda dapat:

- mengaktifkan mata uang yang dipakai perusahaan,
- mencatat kurs komersial (PSAK 221, sebelumnya PSAK 10) dan kurs pajak (KMK),
- memetakan akun laba/rugi selisih kurs,
- mencatat selisih kurs terealisasi saat pelunasan valas,
- melihat laporan dalam basis IDR,
- menjalankan revaluasi kurs di akhir periode, lengkap dengan jurnal pembalik otomatis.

## Akses & Izin

| Permission | Kegunaan |
|---|---|
| `currency` | Melihat daftar mata uang |
| `currency.edit` | Mengaktifkan atau menonaktifkan mata uang |
| `exchange_rate` | Melihat daftar kurs dan memeriksa kurs efektif |
| `exchange_rate.create` | Menambah kurs |
| `exchange_rate.edit` | Mengubah kurs |
| `exchange_rate.delete` | Menghapus kurs |
| `fx_revaluation` | Melihat daftar dan detail revaluasi kurs |
| `fx_revaluation.create` | Membuat draf revaluasi dan menghapus draf |
| `fx_revaluation.post` | Memposting revaluasi menjadi jurnal |
| `fx_revaluation.reverse` | Membalik jurnal revaluasi yang sudah diposting |
| `admin_setting.edit` | Mengatur akun GL selisih kurs di Pengaturan Admin |

Menu **Kurs & Mata Uang** dan **Revaluasi Kurs** berada di grup **Accounting**.

## 1. Pengaktifan Mata Uang

Halaman: **Kurs & Mata Uang**, tab **Mata Uang**.

- IDR adalah **mata uang basis** dan selalu aktif. Mata uang basis tidak dapat dinonaktifkan.
- Gunakan sakelar **Status** untuk mengaktifkan atau menonaktifkan mata uang lain. Mata uang yang
  nonaktif tidak muncul sebagai pilihan pada dokumen baru.
- Tanpa izin `currency.edit`, status hanya dapat dilihat.

## 2. Kurs Komersial PSAK 221 vs Kurs Pajak KMK

Setiap kurs memiliki **jenis kurs**:

| Jenis | Label | Kegunaan |
|---|---|---|
| `commercial_psak10` | Komersial (PSAK 221) | Pencatatan akuntansi, termasuk pelunasan dan revaluasi |
| `tax_kmk` | Pajak (KMK) | Penghitungan dasar pajak sesuai ketentuan KMK |

Kode `commercial_psak10` tetap memakai nomor PSAK lama agar data dan integrasi API yang ada tidak berubah.

Kedua jenis dapat dimiliki untuk pasangan mata uang dan tanggal yang sama. Revaluasi kurs akhir
periode **selalu** memakai kurs komersial PSAK 221, tidak pernah kurs pajak.

### Menambah Kurs

1. Buka **Kurs & Mata Uang**, tab **Kurs Tukar**, lalu klik **Tambah**.
2. Isi **Mata Uang Asal** (mis. `USD`) dan **Mata Uang Tujuan** (default `IDR`).
3. Pilih **Jenis Kurs**, lalu isi **Kurs** (hingga 6 desimal).
4. Isi **Berlaku Dari** dan **Berlaku Sampai** (opsional; kosong berarti berlaku terus).
5. Pilih **Cabang**. Kosongkan untuk kurs **Global** (berlaku semua cabang). Pengguna dengan
   cakupan satu cabang hanya dapat membuat kurs untuk cabangnya sendiri.

Kurs yang sudah dibuat tidak dapat mengubah pasangan mata uang atau jenis kurs. Jika salah, buat
kurs baru.

### Cek Kurs Efektif

Tombol **Cek Kurs Efektif** di kanan atas halaman menampilkan kurs yang berlaku untuk mata uang,
jenis kurs, dan tanggal tertentu. Jika tidak ada kurs yang berlaku, sistem menampilkan pesan
tersebut dan dokumen tidak dapat memakai kurs itu.

## 3. Pemetaan Akun GL Selisih Kurs di Pengaturan Admin

Halaman: **Pengaturan Admin**, grup **Akuntansi**.

Empat akun perlu dipetakan agar jurnal selisih kurs dapat dibuat:

| Pengaturan | Dipakai untuk |
|---|---|
| Akun Laba Selisih Kurs Terealisasi | Laba dari pelunasan dokumen valas |
| Akun Rugi Selisih Kurs Terealisasi | Rugi dari pelunasan dokumen valas |
| Akun Laba Selisih Kurs Belum Terealisasi | Laba dari revaluasi akhir periode |
| Akun Rugi Selisih Kurs Belum Terealisasi | Rugi dari revaluasi akhir periode |

Pilih akun detail yang aktif dari bagan akun. Jika akun belum dipetakan, transaksi yang memerlukan
selisih kurs akan ditolak dengan pesan bahwa akun GL FX belum dikonfigurasi.

## 4. Transaksi & Pelunasan Valas

- Pada **Faktur Penjualan** dan **Tagihan Pembelian**, pilih **Mata Uang**. Saat mata uang bukan IDR,
  kolom **Kurs ke IDR (opsional)** muncul. Jika dikosongkan, sistem memakai kurs efektif pada
  tanggal dokumen.
- Nilai dokumen valas disimpan bersama nilai IDR hasil konversi, sehingga laporan selalu dapat
  dihitung dalam basis IDR.
- Saat pelunasan, selisih antara kurs dokumen dan kurs pelunasan dicatat sebagai **Selisih Kurs
  Terealisasi** ke akun laba atau rugi yang dipetakan.

Dokumen dengan mata uang IDR tidak berubah: kolom kurs tidak muncul dan perilakunya sama seperti
sebelumnya.

## 5. Laporan Basis IDR

- Laporan keuangan dinyatakan dalam **IDR**. Nilai valas dikonversi memakai kurs pada tanggal
  transaksi.
- Nilai asli valas tetap tersimpan pada dokumen, sehingga Anda dapat membedakan nilai asli dan
  nilai IDR.

## 6. Revaluasi Kurs Akhir Periode & Jurnal Pembalik Otomatis

Halaman: **Revaluasi Kurs**.

Revaluasi menilai ulang **piutang dan utang valas yang masih terbuka** terhadap kurs komersial
penutup pada tanggal revaluasi. Selisihnya dicatat sebagai laba atau rugi belum terealisasi.

### Membuat Revaluasi

1. Klik **Tambah** dan isi **Tanggal Revaluasi**.
   Pilih **Cabang** untuk merevaluasi satu cabang saja, atau kosongkan untuk **Global (semua cabang)**.
   Pilihan Global hanya tersedia bagi pengguna dengan izin lihat semua cabang. Pengguna yang terikat
   satu cabang otomatis memakai **Cabang Anda** dan tidak dapat memilih cabang lain.
2. Opsional: centang **Jurnal pembalik otomatis**, lalu isi **Tanggal Pembalik**. Tanggal pembalik
   harus **setelah** tanggal revaluasi.
3. Klik **Pratinjau** untuk melihat baris AR/AP valas terbuka beserta total laba, rugi, dan bersih
   belum terealisasi. Pratinjau tidak menyimpan apa pun.
4. Klik **Simpan Draf** setelah pratinjau sesuai.

Status awal revaluasi adalah **Draf**. Draf masih dapat dihapus.

### Posting & Pembalikan

- **Posting** mengubah draf menjadi jurnal. Revaluasi yang sudah diposting tidak dapat diubah lagi.
- **Balik Jurnal** membuat jurnal pembalik. Tanggal pembalik dapat diisi saat membalik. Jika
  kosong, sistem memakai tanggal pembalik yang tersimpan, atau hari setelah revaluasi bila tidak
  ada. Tanggal pembalik wajib setelah tanggal revaluasi.
- Status revaluasi: **Draf**, **Diposting**, dan **Dibalik**.

Jurnal pembalik membatalkan selisih revaluasi pada tanggal pembalik, sehingga laba atau rugi tidak
tercatat dua kali. Realisasi selisih tetap dicatat saat pelunasan.

## Catatan Penggunaan

- Pastikan kurs untuk setiap mata uang valas sudah tersedia sebelum membuat dokumen atau revaluasi.
- Jalankan revaluasi setelah seluruh transaksi periode tercatat dan kurs akhir periode sudah diinput.
- Periksa pratinjau sebelum menyimpan draf. Angka pratinjau adalah angka yang akan diposting.
