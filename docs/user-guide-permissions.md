# Panduan: Izin Akses

## Gambaran Umum

Halaman **Izin Akses** (`/permissions`) dipakai untuk mengatur hak akses setiap karyawan. Hak akses
disimpan per karyawan, bukan per akun login. Karena itu, pilih karyawan yang sudah terhubung dengan
akun pengguna, lalu centang permission yang boleh dipakai.

Daftar permission berasal dari katalog sistem dan disusun berjenjang: permission induk untuk modul,
dengan permission anak untuk tindakan seperti tambah, ubah, hapus, atau ekspor.

## Akses & Izin

| Kebutuhan | Permission |
|---|---|
| Membuka menu Izin Akses dan membaca katalog permission | `permission` |
| Memilih karyawan dan membaca izin yang sudah dimiliki | `user` |
| Menyimpan perubahan izin karyawan | `user.edit` |
| Melihat paket izin | `permission` |
| Membuat, mengubah, dan menghapus paket izin | `permission` dan `user.edit` |
| Menerapkan paket izin ke karyawan | `permission`, `user`, dan `user.edit` |

Jika salah satu permission di atas tidak dimiliki, menu, data, atau tombol **Save Changes** tidak
tersedia. Perubahan izin juga dicatat pada security log sebagai kejadian `role_changed`, lengkap
dengan daftar izin yang ditambah dan dihapus.

## Menu & Navigasi

- **Admin > Izin Akses**
- Tab **Izin Karyawan** berisi pemilih karyawan dan panel **Permissions** berbentuk pohon centang.
- Tab **Paket Izin** berisi templat peran yang bisa diterapkan ke karyawan mana pun.
- Selama belum ada karyawan dipilih, halaman menampilkan pesan **Belum ada karyawan dipilih** dan
  **Pilih karyawan di atas untuk melihat dan mengubah izin sistemnya.**

## Memilih karyawan

1. Buka **Admin > Izin Akses**.
2. Pada kolom **Select Employee**, ketik nama karyawan lalu pilih dari daftar.
3. Sistem memuat izin yang sudah dimiliki karyawan tersebut.
4. Untuk mengganti karyawan, pilih nama lain pada kolom yang sama. Pilihan sebelumnya otomatis
   diganti.

Pengguna yang tercatat di satu cabang hanya dapat memilih karyawan cabangnya. Beri izin
**View All Branches (Cross-Branch Admin)** kepada staf pusat yang mengelola semua cabang.

Karyawan yang belum memiliki akun pengguna tetap dapat diberi izin. Izin baru berlaku setelah akun
login karyawan tersebut dipakai.

## Memahami pohon izin

- Baris paling atas adalah nama modul, misalnya **Pipeline** atau **Alur Persetujuan**.
- Baris di bawahnya adalah tindakan yang dapat diberikan, misalnya **Create Pipeline**,
  **Edit Pipeline**, atau **Delete Pipeline**.
- Setiap kotak centang berdiri sendiri. Mencentang permission induk **tidak** otomatis mencentang
  permission anak, dan sebaliknya. Centang setiap tindakan yang memang diperlukan.
- Gunakan tombol panah di kiri untuk melipat atau membuka kelompok permission.
- Nama yang tampil adalah nama tampilan permission dari katalog sistem. Nama teknisnya dapat dilihat
  pada dokumentasi administrator.

## Mengubah izin karyawan

1. Pilih karyawan.
2. Centang permission yang akan diberikan, dan hapus centang permission yang akan dicabut.
3. Klik **Save Changes**.
4. Tunggu hingga muncul notifikasi bahwa izin berhasil diperbarui.

Penyimpanan bersifat **mengganti seluruh daftar**. Daftar yang dikirim menjadi daftar izin final
karyawan; izin yang tidak dicentang akan dicabut. Karena itu, periksa kembali seluruh centang
sebelum menyimpan.

### Batas izin yang dapat Anda berikan

Aturan ini berlaku untuk **Save Changes** dan **Terapkan Paket**:

- **Menambah izin:** hanya izin yang Anda miliki sendiri. Bila ada izin lain yang ikut ditambahkan,
  seluruh perubahan ditolak dan pesan kesalahan menyebutkan izin yang dimaksud.
- **Mempertahankan izin:** izin yang sudah dimiliki karyawan tidak diperiksa. Anda tetap dapat mengubah
  izin lain milik rekan yang aksesnya lebih tinggi.
- **Mencabut izin:** boleh untuk semua izin, termasuk yang tidak Anda miliki. Anda tidak dapat memberikan
  kembali izin yang tidak Anda miliki, termasuk izin yang Anda cabut dari diri sendiri.

## Menerapkan paket izin

Paket izin adalah sekumpulan izin untuk satu peran, supaya izin tidak perlu dicentang satu per satu.

1. Pada tab **Izin Karyawan**, pilih karyawan.
2. Klik **Terapkan Paket**, lalu pilih paketnya.
3. Pilih cara penerapan:
   - **Gabungkan**: isi paket ditambahkan ke izin yang sudah ada. Tidak ada izin yang dicabut.
   - **Ganti**: izin karyawan menjadi persis sama dengan isi paket. Izin di luar paket dicabut.
4. Periksa jumlah izin yang ditambahkan dan dicabut, lalu klik **Terapkan**.

Penerapan langsung tersimpan, tanpa menekan **Save Changes**. Centang di pohon izin yang belum disimpan
akan hilang.

Paket yang memuat izin yang tidak Anda miliki ditolak seluruhnya, kecuali karyawan sudah memegang izin
tersebut. Lihat **Batas izin yang dapat Anda berikan** di atas.

## Mengelola paket izin

Tersedia enam paket bawaan: **Keuangan**, **Penjualan**, **Pembelian**, **Gudang**, **SDM**, dan
**Eksekutif (Hanya Lihat)**. Paket bawaan berlaku di semua perusahaan dan tidak dapat diubah atau
dihapus. Isinya sengaja tanpa hak menyetujui, mengesampingkan batas, menghapus, dan administrator.
Tambahkan hak tersebut satu per satu kepada karyawan yang membutuhkannya.

Untuk peran lain, buat paket sendiri:

1. Buka tab **Paket Izin**, lalu klik **Buat Paket**.
2. Isi nama dan kode. Kode hanya boleh berisi huruf kecil, angka, dan garis bawah, serta tidak boleh
   sama dengan kode paket lain di perusahaan Anda.
3. Centang izinnya, minimal satu, lalu simpan.

Paket buatan sendiri hanya terlihat di perusahaan yang membuatnya. Mengubah atau menghapus paket
**tidak** mengubah izin karyawan yang pernah menerimanya. Terapkan ulang paket bila izin mereka perlu
mengikuti isi yang baru.

## Aturan dan validasi penting

- **Satu karyawan, satu daftar izin.** Perubahan tidak memengaruhi karyawan lain.
- **Hanya ID permission yang valid** yang diterima. Permission yang tidak ada di katalog akan
  ditolak.
- **Perubahan langsung berlaku** setelah disimpan. Pengguna mungkin perlu memuat ulang halaman agar
  menu dan tombol mengikuti izin terbaru.
- **Permission ekspor** bersifat terpisah untuk modul yang menyediakannya, misalnya
  `approval_audit_trail.export`.
- **Hak akses minimum**: berikan permission sesuai tugas. Hindari memberikan permission
  administrator penuh tanpa kebutuhan yang jelas.

## Tanya jawab singkat

**Apakah saya bisa memberi izin ke akun pengguna langsung?**
Tidak dari halaman ini. Pilih karyawan yang terhubung dengan akun tersebut.

**Mengapa daftar izin kosong?**
Karyawan belum dipilih, atau katalog permission gagal dimuat. Pilih karyawan terlebih dahulu; bila
tetap kosong, hubungi administrator sistem.

**Apakah mencentang modul induk otomatis memberi semua tindakan?**
Tidak. Setiap kotak centang harus dipilih sendiri.

**Bagaimana cara mencabut semua izin?**
Hapus semua centang, lalu klik **Save Changes**. Karyawan tetap ada, tetapi tidak memiliki akses
modul sampai izin diberikan kembali.

**Mengapa saya tidak bisa memberikan izin modul baru?**
Anda sendiri belum memilikinya. Minta rekan yang sudah memiliki izin itu untuk memberikannya. Bila belum
ada yang memilikinya, misalnya setelah pembaruan sistem, hubungi administrator sistem.

**Mengapa daftar paket izin kosong?**
Paket bawaan belum dipasang. Minta administrator sistem menjalankan `PermissionPresetSeeder`.

**Di mana perubahan izin dapat diaudit?**
Buka **Admin > Log Keamanan**. Perubahan izin tercatat sebagai `role_changed` beserta daftar izin
yang ditambah dan dihapus. Penerapan paket juga tercatat
di **Admin > Audit Log** beserta nama penggunanya.
