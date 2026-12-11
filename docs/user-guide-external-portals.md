# Panduan: Portal Eksternal Pelanggan

## Gambaran Umum

Portal eksternal memungkinkan pelanggan perusahaan melihat sendiri tagihan, status pesanan, pengiriman, dan riwayat pembayaran tanpa menghubungi staf keuangan. Portal berjalan sebagai ruang kerja terpisah dari aplikasi internal: sesi pelanggan memakai token sendiri sehingga tidak pernah bercampur dengan sesi staf.

Ada dua permukaan yang dijelaskan panduan ini:

| Permukaan | Rute | Pengguna |
| --------- | ---- | -------- |
| Ruang kerja pelanggan | `/portal/login` dan `/portal/customer` | Pelanggan (akun portal) |
| Manajemen akun portal | `/portal-accounts` | Staf internal dengan izin `portal_accounts` |

Akses portal bersifat **per perusahaan**. Perusahaan harus aktif dan opsi **Portal** pada data perusahaan harus diaktifkan lebih dulu; bila belum, login pelanggan ditolak dan banner peringatan tampil di halaman **Akun Portal**. Panduan ini memakai contoh netral (perusahaan **perusahaan.contoh**); nama dan logo yang tampil selalu diambil dari pengaturan perusahaan, bukan ditulis di dalam kode.

## Login Portal Pelanggan

1. Buka `/portal/login`.
2. Isi **Kode perusahaan** (kode entitas yang diberikan staf, mis. `PERUSAHAAN-CONTOH`).
3. Isi **Email** dan **Kata sandi** akun portal Anda.
4. Tekan **Masuk**.

Ketentuan keamanan:

- Kredensial yang salah dan perusahaan yang tidak dikenal dijawab dengan pesan yang sama, sehingga halaman ini tidak dapat dipakai menebak akun.
- Akun yang dinonaktifkan staf akan ditolak meskipun kata sandinya benar.
- Sesi pelanggan disimpan pada kunci penyimpanan khusus portal. Membuka aplikasi internal di peramban yang sama tidak memakai token pelanggan, dan sebaliknya.
- Gunakan tombol **Keluar** di kanan atas ruang kerja untuk mengakhiri sesi. Token portal langsung dicabut di server.

## Dasbor Pelanggan

Setelah login, ruang kerja `/portal/customer` menampilkan ringkasan akun:

| Kartu | Arti |
| ----- | ---- |
| Faktur terbuka | Jumlah faktur yang masih memiliki sisa tagihan |
| Total tagihan | Sisa tagihan seluruh faktur terbuka |
| Jatuh tempo | Bagian tagihan yang sudah melewati tanggal jatuh tempo |
| Pesanan aktif | Pesanan penjualan yang masih berjalan |
| Pembayaran terbaru | Penerimaan pembayaran final dalam 90 hari terakhir |

Di bawah kartu ringkasan terdapat tiga tab: **Faktur**, **Pesanan**, dan **Pembayaran**. Tombol **Muat ulang** mengambil data terbaru dari server. Semua data selalu dibatasi pada perusahaan dan pelanggan milik akun yang login.

## Faktur dan Pembayaran Online

Tab **Faktur** menampilkan nomor faktur, tanggal, jatuh tempo, status, dan sisa tagihan. Tekan **Lihat** pada baris faktur untuk membuka dialog detail berisi:

- ringkasan nilai (subtotal, pajak, total, sudah dibayar, sisa),
- daftar barang/jasa,
- **Faktur Pajak** yang sudah terbit (bila ada),
- instruksi pembayaran online yang masih aktif.

Untuk membayar:

1. Tekan **Bayar Online** di dialog detail faktur (hanya tersedia bila gateway aktif dan mata uang faktur IDR).
2. Pilih kategori kanal: **Virtual Account** atau **QRIS**, lalu pilih kanal yang tersedia.
3. Tekan **Terbitkan Instruksi**.
4. Salin **nomor VA** (tombol salin) atau pindai **kode QRIS** yang tampil.
5. Selesaikan pembayaran di aplikasi bank/e-wallet Anda sebelum waktu kedaluwarsa.
6. Tutup dialog pembayaran, lalu tekan **Muat ulang** pada header portal untuk memuat ulang status pembayaran faktur. Status lunas akan memperbarui sisa tagihan pada ringkasan.

Instruksi yang masih aktif dikembalikan apa adanya bila Anda menekan **Terbitkan Instruksi** lagi dengan kanal yang sama, sehingga tidak ada tagihan ganda. Bila kanal yang dipilih tidak lagi aktif, sistem menampilkan pesan agar memilih kanal lain.

## Pesanan dan Pengiriman

Tab **Pesanan** menampilkan pesanan penjualan yang sudah dikonfirmasi beserta status pengiriman. Tekan **Lihat** untuk melihat:

- rincian barang, jumlah, jumlah terkirim, dan jumlah tertagih,
- nilai pesanan, nilai sudah ditagih, dan sisa belum ditagih,
- daftar **Surat Jalan** dengan tanggal kirim, status, nomor resi, dan alamat pengiriman.

Draf dan pesanan yang masih menunggu persetujuan internal tidak pernah tampil di portal. Linimasa pengiriman mengikuti status surat jalan: disiapkan, dikirim, lalu diterima.

## Riwayat Pembayaran

Tab **Pembayaran** menampilkan penerimaan piutang (`ArReceipt`) yang sudah final beserta nomor, tanggal, metode, dan nominalnya. Tekan **Lihat** untuk melihat alokasi pembayaran ke masing-masing faktur, termasuk diskon dan potongan pajak yang diberikan. Draf dan penerimaan yang dibatalkan tidak ditampilkan.

## Akun Portal (Back Office)

Halaman **Akun Portal** (`/portal-accounts`) dipakai staf internal untuk memprovisikan akun pelanggan. Menu ini hanya muncul bila Anda memiliki izin `portal_accounts`.

| Izin | Kegunaan |
| ---- | -------- |
| `portal_accounts` | Melihat daftar akun portal perusahaan aktif |
| `portal_accounts.create` | Membuat akun portal baru |
| `portal_accounts.edit` | Mengubah nama/email, mengaktifkan/menonaktifkan, dan mereset kata sandi |
| `portal_accounts.delete` | Menghapus akun portal |

Membuat akun:

1. Tekan **Tambah Akun**.
2. Pilih **Tipe portal** (Pelanggan atau Pemasok), lalu pilih pihak yang ditautkan.
3. Isi **Nama**, **Email**, dan **Kata sandi** awal (minimal 8 karakter).
4. Aktifkan **Status aktif** bila akun boleh langsung login.
5. Tekan **Simpan**.

Tindakan lain:

- **Aktifkan/Nonaktifkan**: mengubah status akun. Deaktivasi langsung mencabut seluruh token akun tersebut.
- **Reset kata sandi**: membuka dialog kata sandi baru. Setelah disimpan, semua sesi lama akun itu berakhir.
- **Hapus**: menghapus akun portal. Akun yang masih tertaut tidak dapat dihapus dari master pelanggan/pemasok sampai akun portalnya dihapus lebih dulu.

Banner di atas tabel menunjukkan status gerbang portal perusahaan aktif. Bila **Portal belum diaktifkan**, aktifkan opsi Portal pada data perusahaan di halaman **Perusahaan** sebelum membagikan kredensial ke pelanggan.

## Keamanan dan Pemecahan Masalah

| Gejala | Penyebab umum | Tindakan |
| ------ | ------------- | -------- |
| Login ditolak "Kredensial tidak valid" | Email/kata sandi salah, atau kode perusahaan salah | Periksa kembali kode perusahaan dan kredensial dari staf |
| Login ditolak "Portal dinonaktifkan" | Opsi Portal perusahaan belum aktif | Staf mengaktifkan opsi Portal pada data perusahaan |
| Login ditolak "Akun tidak aktif" | Akun dinonaktifkan staf | Staf mengaktifkan kembali akun di `/portal-accounts` |
| Tombol Bayar Online tidak muncul | Gateway belum aktif atau faktur bukan IDR | Hubungi staf keuangan |
| Kanal VA/QRIS kosong | Admin belum mengaktifkan kanal pada konfigurasi gateway | Staf memeriksa konfigurasi gateway perusahaan |
| Sesi berakhir sendiri | Kata sandi direset atau akun dinonaktifkan | Login ulang dengan kredensial terbaru |

Catatan keamanan:

- Jangan membagikan tautan portal atau kredensial melalui kanal publik.
- Token portal hanya berlaku untuk endpoint `/api/portal/v1/*`; token tersebut tidak dapat membuka API internal.
- URL portal memakai pengenal publik (ULID), bukan nomor internal basis data.
