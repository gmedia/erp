# Panduan: Log Keamanan

Halaman **Log Keamanan** (`/security-logs`) membantu admin TI mengaudit akses ke ERP: siapa yang masuk dan keluar, kapan, dari alamat IP dan perangkat apa, serta perubahan hak akses dan akun. Halaman ini juga dipakai untuk mendeteksi kemungkinan akun dibobol, misalnya rangkaian kegagalan masuk yang tidak wajar.

## Siapa yang bisa membuka halaman ini

Halaman hanya bisa diakses pengguna yang memiliki izin akses **`security_log`**. Pengguna lain akan melihat pesan akses ditolak. Menu ada di grup **Admin > Log Keamanan**.

## Kejadian yang dicatat

| Kejadian | Keterangan |
|---|---|
| Masuk berhasil | Masuk dengan kata sandi atau masuk sosial (ditandai penyedia, misalnya Google). Untuk akun ber-2FA, dicatat setelah kode dua faktor diterima. |
| Gagal masuk | Kredensial salah, akun nonaktif, atau terkunci oleh pembatas percobaan. Email yang dicoba ikut tercatat. Kode dua faktor yang salah juga masuk di sini; artinya kata sandinya sudah benar. |
| Keluar | Pengguna keluar dari sesi. |
| Ganti kata sandi (`password_changed`) | Pengguna mengganti kata sandi sendiri atau memasang kata sandi pertama dari halaman pengaturan. Sesi/token perangkat lain dicabut, token yang sedang dipakai tetap aktif, dan metadata mencatat `source: self`. |
| Atur ulang / reset kata sandi (`password_reset`) | Kata sandi berhasil diatur ulang lewat tautan email atau diubah oleh admin dari halaman **Pengguna**. Semua token perangkat pengguna dicabut. Untuk perubahan oleh admin, metadata mencatat `by_admin: true`. Percobaan yang gagal tidak dicatat. |
| Perubahan hak akses | Izin akses yang ditambah atau dicabut dari karyawan/pengguna. |
| Pembuatan akun | Akun pengguna baru dibuat dari data karyawan. |
| Autentikasi dua faktor diaktifkan / dinonaktifkan | Pengguna mengubah 2FA akunnya sendiri. |
| Autentikasi dua faktor direset admin | Admin mematikan 2FA pengguna lain dari halaman **Pengguna**. Kolom **Pengguna** berisi pemilik akun; ID admin yang melakukannya ada di kolom metadata pada hasil ekspor (`reset_by_user_id`). |

Kata sandi, token, dan rahasia lain **tidak pernah disimpan** dalam log, dalam bentuk apa pun.

## Membaca tabel

Setiap baris berisi:

- **Waktu**: saat kejadian terjadi.
- **Kejadian**: jenis kejadian (lihat tabel di atas).
- **Pengguna**: akun yang terkait. Kosong untuk kegagalan masuk bila email tidak dikenali.
- **Email yang dicoba**: hanya untuk kegagalan masuk.
- **IP**: alamat IP sumber permintaan.
- **Perangkat**: ringkasan peramban dan sistem operasi (bukan agen pengguna lengkap).

## Memfilter dan mencari

Gunakan filter untuk mempersempit data:

- **Tanggal**: rentang waktu kejadian.
- **Kejadian**: satu jenis kejadian, misalnya hanya kegagalan masuk.
- **Pengguna**: akun tertentu.
- **IP**: alamat IP tertentu, berguna untuk melacak satu sumber.

Kolom pencarian mencari di email yang dicoba, IP, nama pengguna, dan email pengguna. Tekan **Ekspor** untuk mengunduh hasil filter dalam format Excel.

## Peringatan kegagalan masuk

Sistem memberi peringatan kepada admin bila satu akun atau satu IP mengalami sejumlah kegagalan masuk dalam waktu singkat. Bawaannya **5 kali dalam 15 menit**. Peringatan hanya dikirim sekali per rangkaian, sehingga admin tidak dibanjiri notifikasi yang sama.

Nilai ambang (1–100 kali) dan jendela waktu (1–1440 menit) dapat diubah di **Pengaturan Admin > Log Keamanan**. Bila muncul peringatan, periksa dulu apakah itu percobaan dari pengguna yang lupa kata sandi atau benar-benar percobaan tidak sah, lalu hubungi pemilik akun.

## Retensi dan pembersihan

- Log disimpan **365 hari** (1 tahun) secara bawaan.
- Log yang lebih tua dari masa retensi dihapus otomatis setiap hari oleh penjadwal.
- Lama retensi dapat diubah di **Pengaturan Admin > Log Keamanan**, antara **30 sampai 3650 hari**. Nilai di luar rentang itu ditolak.
- Log yang sudah dihapus tidak dapat dipulihkan. Ekspor ke Excel sebelum menurunkan retensi bila data lama masih dibutuhkan untuk audit.

## Privasi dan Undang-Undang Pelindungan Data Pribadi (UU PDP No. 27/2022)

Log ini memuat data pribadi berupa alamat IP, email yang dicoba, dan informasi perangkat. Perlakukan sesuai ketentuan berikut:

- **Tujuan terbatas**: data hanya dipakai untuk keamanan sistem dan audit akses, bukan untuk pemantauan kinerja karyawan.
- **Akses terbatas**: hanya pemegang izin akses `security_log` yang dapat melihat dan mengekspor log. Berikan izin akses ini seperlunya.
- **Retensi jelas**: data dihapus setelah masa retensi berakhir, sesuai nilai yang berlaku di perusahaan Anda.
- **Ekspor dikendalikan**: file Excel berisi data pribadi. Simpan di tempat yang aman dan hapus bila sudah tidak diperlukan.
- **Hak subjek data**: bila karyawan meminta informasi tentang datanya, sampaikan sesuai prosedur internal perusahaan.

> Catatan: panduan ini bersifat umum dan bukan nasihat hukum. Penafsiran kewajiban kepatuhan UU PDP sebaiknya dikonsultasikan kepada tim hukum atau pejabat pelindungan data pribadi di perusahaan Anda.
