# Panduan: Peminjaman Kendaraan

## Gambaran Umum

Modul **Peminjaman Kendaraan** mengelola seluruh siklus pemakaian kendaraan perusahaan: peminjam
mengajukan permintaan, penyetuju menilai dan dapat menetapkan pengemudi serta unit, petugas keamanan
menyerahkan kunci setelah memastikan persetujuan, lalu peminjam mencatat pengembalian beserta
insiden bila ada. Setiap langkah meninggalkan jejak (foto bukti, riwayat aktivitas, dan riwayat
persetujuan) sehingga status kendaraan selalu dapat ditelusuri.

Alur singkat:

1. Peminjam mengisi **Permintaan**, menyimpan draf, lalu mengirimnya.
2. Penyetuju menyetujui atau menolak dari **Persetujuan Saya**.
3. Setelah disetujui, peminjam mengisi **Pengambilan** dan mengambil kunci di pos keamanan.
4. Petugas keamanan memeriksa status persetujuan lalu menekan **Serahkan Kunci**.
5. Setelah selesai, peminjam mengisi **Pengembalian**.

Nama perusahaan dan logo pada formulir diambil dari **Pengaturan Admin**, bukan dari panduan ini.

## Akses & Izin

| Izin | Kegunaan |
|---|---|
| `vehicle_loan` | Membuka modul dan melihat daftar peminjaman |
| `vehicle_loan.request` | Membuat, mengubah, mengirim, dan membatalkan permintaan sendiri |
| `vehicle_loan.pickup` | Mengisi formulir pengambilan |
| `vehicle_loan.return` | Mengisi formulir pengembalian |
| `vehicle_loan.security` | Melihat antrean keamanan dan menyerahkan kunci |
| `vehicle_loan.report` | Membuka dasbor dan mengekspor daftar peminjaman |
| `vehicle_loan.master` | Mengelola master unit kendaraan, master pengemudi, dan QR Formulir |

Catatan penting:

- Petugas keamanan hanya melihat antrean dan menyerahkan kunci. Petugas keamanan **tidak dapat**
  menyetujui atau menolak permintaan.
- Penyetuju tidak harus memegang izin modul; cukup berstatus penyetuju pada alur persetujuan.
- Data dibatasi sesuai cabang yang boleh Anda akses.
- Foto bersifat privat dan hanya dapat dibuka oleh peminjam, penyetuju, dan petugas keamanan.

## Menu & Navigasi

Seluruh menu berada di grup **Peminjaman Kendaraan**.

| Menu | URL | Fungsi |
|---|---|---|
| Permintaan | `/vehicle-loans/request` | Mengisi dan mengirim permintaan peminjaman |
| Peminjaman Saya | `/vehicle-loans/my` | Memantau status permintaan milik sendiri |
| Dasbor | `/vehicle-loans/dashboard` | Ringkasan status, keterlambatan, dan aktivitas terbaru |
| Antrean Keamanan | `/vehicle-loans/security` | Antrean serah kunci untuk petugas keamanan |
| QR Formulir | `/vehicle-loans/qr-codes` | Mencetak kode QR formulir |

Halaman **Pengambilan** (`/vehicle-loans/pickup`) dan **Pengembalian** (`/vehicle-loans/return`)
dibuka dari **Peminjaman Saya**, dari tombol di halaman detail, atau dengan memindai kode QR
formulir. Halaman detail permintaan dibuka dari daftar dengan tombol **Detail**.

## Pengajuan Permintaan

Buka **Permintaan** (`/vehicle-loans/request`).

| Isian | Keterangan |
|---|---|
| Peminjam dan departemen | Terisi otomatis dari akun Anda dan tidak dapat diubah |
| Mulai dan Selesai | Tanggal serta jam (format 24 jam, `HH:mm`). Waktu selesai harus setelah waktu mulai |
| Tujuan perjalanan | Wajib, minimal 5 karakter |
| Pengemudi | Opsional. Boleh dikosongkan agar penyetuju yang menetapkan |
| Unit kendaraan | Opsional. Boleh dikosongkan agar penyetuju yang menetapkan |

Langkah:

1. Isi jadwal dan tujuan. Pilih pengemudi serta unit bila sudah diketahui.
2. Tekan **Simpan Draf** untuk menyimpan tanpa mengirim. Draf dapat dilanjutkan dari
   **Peminjaman Saya**, tetapi draf yang terlalu lama dibiarkan perlu dikirim ulang.
3. Tekan **Kirim Permintaan**. Status berubah menjadi **Menunggu** dan permintaan masuk ke antrean
   penyetuju.

Sistem menolak pengiriman bila jadwal bentrok dengan peminjaman aktif lain untuk unit atau
pengemudi yang sama, atau bila SIM pengemudi sudah kedaluwarsa pada tanggal mulai. Bila alur
persetujuan belum disiapkan, permintaan tidak dapat dikirim; hubungi administrator.

Hanya permintaan berstatus **Draf** yang dapat diubah. Permintaan berstatus **Draf** atau
**Ditolak** dapat dibatalkan.

### Status permintaan

| Status | Arti |
|---|---|
| Draf | Tersimpan, belum dikirim |
| Menunggu | Dikirim dan menunggu penyetuju |
| Diproses | Persetujuan bertingkat sedang berjalan; masih menunggu langkah berikutnya |
| Disetujui | Persetujuan final selesai; kunci dapat diambil |
| Ditolak | Ditolak penyetuju; alasan penolakan ditampilkan |
| Menunggu Serah Kunci | Pengambilan sudah dikirim, menunggu petugas keamanan |
| Kendaraan Dipakai | Kunci sudah diserahkan, kendaraan sedang dipakai |
| Selesai | Kendaraan sudah dikembalikan |
| Dibatalkan | Permintaan dibatalkan |

## Persetujuan

Penyetuju menerima notifikasi, lalu membuka **Persetujuan Saya** (`/my-approvals`).

1. Buka permintaan peminjaman kendaraan yang menunggu.
2. Periksa jadwal, tujuan, pengemudi, dan unit. Bila perlu, ganti pengemudi atau unit sebelum
   memutuskan (peninjauan penugasan). Perubahan dicatat pada riwayat aktivitas.
3. Tekan **Setujui** atau **Tolak**. Penolakan wajib disertai alasan.

Pada alur persetujuan bertingkat, status permintaan tetap **Diproses** sampai langkah terakhir
disetujui. Notifikasi disetujui hanya dikirim pada persetujuan final. Peminjam menerima notifikasi
hasil, termasuk alasan bila ditolak. Setelah persetujuan final, penyetuju tidak dapat lagi mengganti
pengemudi atau unit.

Status persetujuan adalah acuan utama; petugas keamanan memeriksanya langsung sebelum menyerahkan
kunci. Panduan alur persetujuan secara umum ada di panduan **Persetujuan**.

## Pengambilan & Pos Keamanan

### Pengambilan oleh peminjam

Buka **Pengambilan** (`/vehicle-loans/pickup`), atau lanjutkan dari **Peminjaman Saya** dengan
tombol **Lanjutkan Pengambilan**.

1. Tekan **Muat Permintaan Disetujui** lalu pilih permintaan. Hanya permintaan milik Anda yang
   berstatus **Disetujui** dan belum diambil yang muncul.
2. Pilih **Jenis foto**:
   - **Selfie dengan SIM (tanpa pengemudi)**: wajah dan SIM harus terlihat jelas.
   - **Selfie bersama pengemudi**: bila kendaraan dibawa pengemudi.
3. Unggah foto (JPG atau PNG, batas ukuran tampil di bawah kolom unggah).
4. Tekan **Kirim Pengambilan**. Status menjadi **Menunggu Serah Kunci** dan petugas keamanan
   menerima pemberitahuan.

### Serah kunci oleh petugas keamanan

Buka **Antrean Keamanan** (`/vehicle-loans/security`).

1. Gunakan filter **Siap diserahkan** atau **Sudah diserahkan**, atau cari berdasarkan kode atau plat.
2. Periksa badge **Persetujuan** pada baris permintaan. Gunakan **Detail** untuk melihat selengkapnya.
3. Tekan **Serahkan Kunci**. Tombol hanya aktif bila persetujuan final terverifikasi oleh sistem,
   pengambilan valid, dan kunci belum pernah diserahkan.
4. Setelah itu status menjadi **Kendaraan Dipakai** dan baris menampilkan **Kunci sudah diserahkan**.

Permintaan yang melewati jadwal pengembalian ditandai **Terlambat**.

## Pengembalian & Insiden

Buka **Pengembalian** (`/vehicle-loans/return`), atau gunakan tombol **Lanjutkan Pengembalian**
di **Peminjaman Saya**.

1. Tekan **Muat Data Pengambilan Saya** lalu pilih pengambilan yang aktif.
2. Unggah **foto bukti serah terima** bersama petugas keamanan saat mengembalikan kunci.
3. Unggah **foto kondisi kendaraan** yang memperlihatkan keadaan keseluruhan kendaraan.
4. Isi **Odometer akhir** bila diperlukan. Nilainya tidak boleh lebih kecil dari odometer
   pengembalian terakhir kendaraan tersebut.
5. Bila terjadi kejadian selama peminjaman, centang **Ada insiden selama peminjaman** dan isi
   **Keterangan insiden**. Keterangan wajib diisi bila insiden dicentang.
6. Tekan **Kirim Pengembalian**. Status menjadi **Selesai** dan unit kembali tersedia.

Pengembalian hanya dapat dikirim satu kali untuk setiap pengambilan. Penyetuju dan petugas keamanan
menerima notifikasi saat pengembalian dikirim; insiden tampil pada halaman detail.

## Kode QR

Buka **QR Formulir** (`/vehicle-loans/qr-codes`, izin `vehicle_loan.master`).

- Setiap formulir (**Permintaan**, **Pengambilan**, **Pengembalian**, **Pos Keamanan**) memiliki
  kode QR berisi alamat web dan, bila aplikasi seluler dikonfigurasi, kode QR tautan dalam aplikasi.
- Tekan **Cetak** untuk mencetak lalu tempelkan di pos keamanan.
- Kode QR hanya berisi alamat formulir, **tidak** berisi data permintaan. Memindai kode tetap
  mengharuskan pengguna masuk terlebih dahulu.
- Bila alamat aplikasi berubah, cetak ulang kode QR.
- Pesan **Belum dikonfigurasi: atur CAPACITOR_APP_ID** berarti tautan aplikasi seluler belum
  disiapkan administrator; kode QR web tetap dapat dipakai.

## Dasbor & Laporan

Buka **Dasbor** (`/vehicle-loans/dashboard`, izin `vehicle_loan.report`).

- Kartu status: **Total permintaan**, **Draf**, **Menunggu Persetujuan**, **Disetujui**,
  **Ditolak**, **Menunggu Serah Kunci**, **Kendaraan Dipakai**, **Selesai**, dan **Dibatalkan**.
- **Aktif (belum terlambat)**: kunci sudah diserahkan, belum dikembalikan, dan belum melewati tenggat.
- **Terlambat dikembalikan**: kendaraan melewati jadwal pengembalian.
- **Permintaan Terbaru**: daftar aktivitas terbaru; tekan baris untuk membuka detail.
- Tombol **Lihat Antrean** membuka antrean keamanan.

Halaman **Detail Peminjaman Kendaraan** memuat informasi peminjam, kendaraan dan pengemudi, status,
riwayat persetujuan, serta **Riwayat Aktivitas** (permintaan dikirim, penugasan diubah, kunci
diserahkan, pengembalian, dan seterusnya). Tombol **Cetak** mencetak halaman tersebut.

Pemegang izin `vehicle_loan.report` dapat mengekspor daftar peminjaman.

## Master Kendaraan & Pengemudi

Data **unit kendaraan** dan **pengemudi** menjadi sumber pilihan pada formulir permintaan serta
peninjauan penugasan. Pengelolaannya memerlukan izin `vehicle_loan.master` dan dilakukan
administrator; belum ada menu tersendiri untuk master ini di sidebar.

- **Unit kendaraan** terhubung ke aset perusahaan; plat nomor dan aset tidak boleh ganda.
- **Pengemudi** terhubung ke data karyawan dan memuat masa berlaku SIM. Permintaan ditolak bila SIM
  sudah kedaluwarsa pada tanggal mulai.
- Hubungi administrator bila unit atau pengemudi yang dibutuhkan belum tersedia pada pilihan.

## Penyelesaian Masalah

| Gejala | Penyebab dan tindakan |
|---|---|
| Permintaan tidak dapat dikirim | Alur persetujuan belum disiapkan, jadwal unit/pengemudi bentrok, atau SIM pengemudi kedaluwarsa. Ubah jadwal atau hubungi administrator |
| Waktu selesai ditolak | Waktu selesai harus setelah waktu mulai dan memakai format 24 jam |
| Permintaan tidak muncul di Pengambilan | Status belum **Disetujui**, bukan milik Anda, atau sudah diambil. Periksa di **Peminjaman Saya** |
| Status tetap **Diproses** | Persetujuan bertingkat belum mencapai langkah terakhir. Hubungi penyetuju berikutnya |
| Tombol **Serahkan Kunci** tidak aktif | Persetujuan final belum terverifikasi, pengambilan belum dikirim, atau kunci sudah diserahkan |
| Permintaan ditolak | Baca alasan penolakan pada detail, lalu ajukan permintaan baru sesuai kebijakan |
| Pengembalian tidak tersedia | Pengembalian baru dapat dibuat setelah petugas keamanan menyerahkan kunci |
| Foto gagal diunggah | Gunakan format JPG atau PNG dan perhatikan batas ukuran di bawah kolom unggah |
| Odometer akhir ditolak | Nilai tidak boleh lebih kecil dari odometer pengembalian terakhir unit tersebut |
| Kode QR tidak muncul | Konfigurasi alamat aplikasi belum lengkap. Hubungi administrator |
| Halaman menolak akses | Akun belum memegang izin yang dibutuhkan. Hubungi administrator |
