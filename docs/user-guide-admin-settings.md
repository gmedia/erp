# Panduan: Pengaturan Admin

## Gambaran Umum

Halaman **Pengaturan Admin** (`/admin-settings`) berisi pengaturan yang berlaku untuk seluruh
aplikasi: identitas perusahaan, format regional, email keluar, metode masuk, akun akuntansi, retensi
log keamanan, ambang kesehatan sistem, dan retensi arsip backup. Perubahan di sini memengaruhi semua pengguna, jadi
lakukan hanya bila Anda memahami dampaknya.

## Akses & Izin

| Kebutuhan | Permission |
|---|---|
| Melihat seluruh kelompok pengaturan | `admin_setting` |
| Mengubah pengaturan dan mengirim email uji SMTP | `admin_setting.edit` |

Tanpa `admin_setting.edit`, kolom ditampilkan dalam keadaan nonaktif dan tombol simpan disembunyikan.
Menu berada di **Admin > Pengaturan Admin**.

## Menu & Navigasi

Sidebar halaman memiliki kelompok berikut:

- **General** untuk identitas perusahaan.
- **Regional** untuk mata uang dan format tanggal/angka.
- **SMTP** untuk email keluar.
- **Pengingat Tagihan** untuk email otomatis ke pelanggan yang fakturnya lewat jatuh tempo.
- **Data Pribadi** untuk batas waktu permintaan data pribadi.
- **Penjualan** untuk pesanan yang melebihi stok.
- **Authentication** untuk metode masuk dan organisasi yang diizinkan.
- **Accounting** untuk akun pelepasan aset dan persediaan dalam perjalanan.
- **Security Logs** untuk retensi dan ambang peringatan login gagal.
- **Kesehatan Sistem** untuk ambang pemeriksaan dan email notifikasi.
- **Backup** untuk retensi arsip backup database.

Setiap kelompok disimpan terpisah. Periksa kelompok yang benar sebelum menekan tombol simpan.

## General: identitas perusahaan

| Kolom | Keterangan |
|---|---|
| **Company Name** | Nama perusahaan yang tampil di header, dokumen, dan email. |
| **Company Address** | Alamat di kop dokumen PDF perusahaan utama (default), dipakai bila alamat di master perusahaannya kosong. |
| **Company Phone** | Nomor kontak utama; aturannya di kop PDF sama dengan alamat. |
| **Company Email** | Email kontak utama; harus berformat email yang valid. Aturannya di kop PDF sama dengan alamat. |
| **Company Logo (SVG)** | Logo berformat SVG. Pratinjau logo saat ini tampil di atas tombol unggah. |
| **Warna Tema** | Pilihan warna aksen utama: Netral, Biru, Hijau, Merah Marun, Oranye, Ungu, atau Tosca. |

Kontak ini tidak pernah tercetak di dokumen perusahaan lain. Kontak dan penanda tangan per perusahaan diatur di menu
**Perusahaan**; lihat [Panduan Multi-Entitas](user-guide-multi-entity-consolidation.md).

Logo yang diunggah harus berupa SVG dan maksimal 2 MB. Bila unggahan logo gagal, tidak ada
pengaturan lain yang disimpan. Bila logo dikosongkan, aplikasi memakai logo default.

## Tema warna: preset warna utama

Perusahaan dapat memilih warna utama aplikasi dari daftar preset. Warna kustom (kode heksadesimal
bebas) tidak tersedia agar kontras dan konsistensi tetap terjaga.

| Preset | Nama tampilan (id) |
|---|---|
| `neutral` | Netral (bawaan) |
| `blue` | Biru |
| `green` | Hijau |
| `maroon` | Merah Marun |
| `orange` | Oranye |
| `purple` | Ungu |
| `teal` | Tosca |

- **Pratinjau langsung.** Mengklik kartu swatch langsung menerapkan warna pada tombol utama, item
  sidebar aktif, cincin fokus, dan seri utama grafik di halaman ini. Klik **Save** untuk menyimpan
  agar berlaku bagi semua pengguna; tanpa Save, warna kembali ke preset tersimpan saat Anda
  meninggalkan halaman.
- **Terang & gelap.** Setiap preset menyediakan pasangan warna untuk mode terang dan gelap. Latar,
  kartu, teks, border, dan warna status (sukses, peringatan, gagal, info) tidak berubah.
- **Halaman login.** Warna preset ikut dimuat sebelum login sehingga halaman masuk memakai warna
  perusahaan yang sama.
- **Kontras teruji.** Rasio kontras teks di atas tombol utama diuji otomatis minimal 4.5:1 (WCAG AA)
  untuk setiap preset pada mode terang maupun gelap.
- **Aplikasi Android.** Aplikasi mobile memuat CSS yang sama, sehingga preset otomatis ikut tanpa
  pengaturan tambahan.

## Regional: mata uang dan format

| Kolom | Keterangan |
|---|---|
| **Currency** | Mata uang default. Pilihan yang tersedia mengikuti konfigurasi sistem. |
| **Date Format** | Pola tanggal gaya PHP, misalnya `d/m/Y`. |
| **Decimal Separator** | Karakter pemisah desimal, misalnya koma. |
| **Thousand Separator** | Karakter pemisah ribuan, misalnya titik. |
| **Hide Decimal Separator** | Bila dicentang, angka ditampilkan tanpa desimal di seluruh modul. |

Perubahan format langsung dipakai setelah disimpan dan halaman dimuat ulang. Pastikan format tanggal
dan angka sesuai kebiasaan pengguna perusahaan.

## SMTP: email keluar

Isi **Mail Host**, **Mail Port**, **Mail Username**, **Mail Password**, **Mail Encryption**,
**From Address**, dan **From Name**. Port yang umum adalah 587 untuk TLS atau 465 untuk SSL. Isi
**Mail Encryption** dengan `tls`, `ssl`, atau kosongkan bila tidak memakai enkripsi.

Setelah menyimpan, gunakan **Test SMTP Configuration**:

1. Isi **Test Email** dengan alamat penerima yang valid.
2. Klik **Send Test Email**.
3. Periksa kotak masuk. Bila gagal, pesan kesalahan ditampilkan pada kolom uji.

Simpan pengaturan SMTP terlebih dahulu sebelum mengirim email uji.

Tombol **Kirim Email** pada penawaran, faktur, dan pesanan pembelian memakai pengaturan ini. Selama **Mail Host** masih
`127.0.0.1` atau **From Address** masih alamat contoh (`hello@example.com` atau `no-reply@example.com`), pengiriman ditolak
dengan pesan bahwa email keluar belum diatur.

## Pengingat Tagihan: email otomatis

Sistem mengirim email ke pelanggan untuk faktur yang lewat jatuh tempo dan belum lunas. PDF faktur ikut terlampir. Fitur ini
nonaktif sampai Anda menyalakannya, dan membutuhkan pengaturan SMTP yang sudah benar.

| Kolom | Keterangan |
|---|---|
| **Aktifkan pengingat** | Menyalakan pengiriman harian pukul 08.00 WIB. |
| **Hari setelah jatuh tempo** | Satu sampai lima angka yang makin besar, dipisahkan koma. Bawaan: `3,14,30`. |
| **Bahasa email** | Bahasa isi email dan PDF: Indonesia atau Inggris. |

- Setiap angka hari dikirim sekali untuk setiap faktur. Faktur yang sudah lama menunggak hanya menerima satu email, bukan beberapa
  sekaligus.
- Saat pertama dinyalakan, semua faktur yang memenuhi syarat ikut dikirimi pada jadwal berikutnya. Periksa dulu **Laporan Piutang
  Belum Lunas** agar pelanggan tidak ditagih karena data yang belum diperbarui.
- Pelanggan tertentu bisa dikecualikan lewat **Kirim pengingat tagihan otomatis** di formulir pelanggan.
- Pengiriman yang gagal dicoba lagi pada hari berikutnya, paling banyak tiga kali untuk setiap pengingat.
- Pengaturan ini berlaku untuk semua perusahaan di instalasi ini.

Administrator server bisa melihat daftar penerima tanpa mengirim email dengan `php artisan payment-reminders:send --dry-run`.

## Data Pribadi: batas waktu permintaan

**Batas waktu (jam)** menentukan lama penanganan permintaan data pribadi, 1 sampai 720 jam. Bawaannya 72 jam kalender sejak
permintaan diterima, termasuk akhir pekan. Perubahan hanya berlaku untuk permintaan baru. Lihat
[Permintaan Data Pribadi](./user-guide-personal-data-requests.md#batas-waktu).
## Penjualan: pesanan melebihi stok

**Terima pesanan melebihi stok** menentukan apa yang terjadi bila pesanan penjualan dikonfirmasi melebihi stok tersedia. Bawaannya
mati.

- **Mati:** konfirmasi ditolak karena stok tidak cukup.
- **Menyala:** stok yang ada dipesankan, sisanya dicatat sebagai kekurangan dan diisi otomatis saat stok masuk.
- Mematikannya lagi hanya berlaku untuk konfirmasi berikutnya. Kekurangan yang sudah ada tetap diisi.
- Pengaturan ini berlaku untuk semua perusahaan di instalasi ini.

Cara kerjanya dijelaskan di [Panduan Order-to-Cash](user-guide-sales-o2c.md), bagian **Menerima pesanan melebihi stok**.

## Authentication: metode masuk

- **Enable social login** mengizinkan masuk dengan Google Workspace atau Microsoft 365.
- **Enable password login** menampilkan formulir email dan kata sandi.
- **Allow personal accounts** mengizinkan akun Google atau Microsoft pribadi.
- **Auto-link by email** menghubungkan profil sosial otomatis bila emailnya sama.
- **Auto-create users** membuat pengguna saat pertama kali masuk lewat akun sosial.
- **Allowed email domains** berisi daftar domain yang dipisahkan koma. Kosongkan untuk menolak semua
  login Workspace.
- **Allowed Microsoft tenants** berisi daftar tenant yang dipisahkan koma. Kosongkan untuk menolak
  semua login Microsoft 365.

Matikan salah satu metode masuk hanya bila metode lain sudah siap dipakai, agar pengguna tidak
kehilangan akses.

## Accounting: akun pelepasan dan persediaan

Pilih akun daun yang aktif dari bagan akun aktif:

- **Akun laba pelepasan aset** untuk selisih positif saat aset dilepas.
- **Akun rugi pelepasan aset** untuk selisih negatif atau aset hilang.
- **Akun persediaan dalam perjalanan** untuk barang yang dikirim antar gudang sebelum diterima.

Akun induk tidak dapat dipilih. Bila akun yang dipilih tidak lagi aktif atau bukan akun daun,
sistem menolak penyimpanan.

## Security Logs: retensi dan peringatan

| Kolom | Rentang | Default |
|---|---|---|
| **Retention (days)** | 30 sampai 3650 hari | 365 |
| **Failed login alert threshold** | 1 sampai 100 | 5 |
| **Alert window (minutes)** | 1 sampai 1440 menit | 15 |

Log yang lebih tua dari masa retensi dihapus otomatis setiap hari. Ambang login gagal dipakai untuk
mengingatkan administrator bila satu akun atau satu alamat IP mencapai jumlah kegagalan tertentu
dalam jendela waktu yang ditentukan.

## Kesehatan Sistem

Isi ambang peringatan dan gagal untuk disk, memori container, job antrian gagal, scheduler yang
berhenti, dan jumlah koneksi database. Isi juga **Email notifikasi** untuk alamat administrator IT
yang menerima pemberitahuan saat status berubah. Kosongkan email bila notifikasi tidak diperlukan.

Nilai ambang **gagal** harus lebih besar daripada nilai **peringatan** untuk disk dan memori. Bila
tidak, penyimpanan ditolak.

## Backup: retensi arsip

Atur berapa lama arsip backup database disimpan. Nilai default sama dengan `config/backup.php`, jadi
perilaku tidak berubah bila pengaturan belum pernah diubah. Perubahan berlaku pada pembersihan
otomatis (`backup:clean`, setiap hari 02:30) berikutnya; arsip terbaru tidak pernah dihapus.

| Kolom | Rentang | Default | Keterangan |
|---|---|---|---|
| **Simpan semua backup (hari)** | 1–90 | 7 | Semua arsip dalam N hari terakhir disimpan. |
| **Simpan backup harian (hari)** | 1–365 | 16 | Setelah periode simpan semua, satu arsip per hari. Minimal sama dengan simpan semua. |
| **Simpan backup mingguan (minggu)** | 0–104 | 8 | Setelah periode harian, satu arsip per minggu. |
| **Simpan backup bulanan (bulan)** | 0–60 | 4 | Setelah periode mingguan, satu arsip per bulan. |
| **Simpan backup tahunan (tahun)** | 0–10 | 2 | Setelah periode bulanan, satu arsip per tahun. |
| **Batas penyimpanan (MB)** | 100–100000 | 5000 | Bila total arsip melebihi batas, arsip tertua dihapus sampai di bawah batas. |

## Aturan dan validasi penting

- **Company Email** dan **From Address** harus berformat email yang valid.
- **Company Name** maksimal 255 karakter; alamat maksimal 1000 karakter.
- **Logo** hanya menerima SVG dan maksimal 2 MB.
- **Warna Tema** harus salah satu preset yang tersedia; nilai lain ditolak.
- **Currency** harus termasuk mata uang yang didukung sistem.
- **Date Format** maksimal 20 karakter; pemisah angka maksimal 5 karakter.
- **Retensi security log** minimal 30 hari dan maksimal 3650 hari.
- **Ambang gagal** disk dan memori harus lebih besar daripada ambang peringatan.
- **Retensi harian backup** harus minimal sama dengan retensi simpan semua.
- **Akun accounting** harus akun daun yang aktif pada bagan akun aktif.

## Tanya jawab singkat

**Mengapa tombol simpan tidak muncul?**
Akun Anda tidak memiliki permission `admin_setting.edit`.

**Mengapa logo gagal diunggah?**
Pastikan berkas berformat SVG dan ukurannya tidak melebihi 2 MB. Bila tetap gagal, periksa
penyimpanan objek melalui administrator sistem.

**Apakah perubahan langsung berlaku untuk semua pengguna?**
Ya. Pengguna lain mungkin perlu memuat ulang halaman agar format atau identitas baru terlihat.

**Bagaimana cara menguji email tanpa mengirim ke pengguna?**
Simpan konfigurasi SMTP, lalu gunakan **Test SMTP Configuration** dengan alamat email Anda sendiri.

**Apakah nilai SMTP dan logo disimpan di audit log?**
Nilai rahasia seperti kata sandi dan token tidak disimpan. Perubahan pengaturan lain dapat tercatat
pada audit log sesuai kebijakan sistem.
