# Panduan: Pengguna

## Gambaran Umum

Halaman **Pengguna** (`/users`) menampilkan akun login yang terhubung dengan data karyawan.
Setiap akun memiliki nama, email, kata sandi, dan relasi ke satu karyawan. Akun tanpa relasi
karyawan tetap tampil, tetapi tidak dapat diubah dari halaman ini.

Halaman ini dipakai administrator untuk membuat akun baru, mengganti email, mengatur ulang kata
sandi, dan memeriksa apakah suatu akun sudah terhubung ke karyawan.

## Akses & Izin

| Kebutuhan | Permission |
|---|---|
| Melihat daftar dan detail pengguna | `user` |
| Menambah pengguna baru | `user.edit` |
| Mengubah nama, email, atau kata sandi | `user.edit` |
| Mereset 2FA pengguna lain | `user.reset_two_factor` |

Permission `user.edit` juga dipakai untuk menyimpan izin akses karyawan dan menghubungkan akun
dengan karyawan. Tanpa permission tersebut, tombol **Tambah Pengguna** dan ikon pensil tidak
ditampilkan.

Permission `user.reset_two_factor` terpisah dari `user.edit` dan tidak diberikan otomatis saat pembaruan.
Admin hanya bisa memberikan permission yang ia miliki sendiri, jadi setelah pembaruan pengelola server perlu
memberikannya ke admin pertama.

## Menu & Navigasi

- **Admin > Pengguna**
- Halaman menampilkan pencarian, tabel pengguna, jumlah baris per halaman, dan tombol
  **Tambah Pengguna** di kanan atas.

## Melihat dan mencari pengguna

Tabel menampilkan kolom berikut:

| Kolom | Keterangan |
|---|---|
| **Nama** | Nama akun login. |
| **Email** | Alamat email yang dipakai untuk masuk. |
| **Karyawan** | Nama karyawan yang terhubung, atau **Belum ada karyawan terhubung**. |
| **Status** | **Terhubung** atau **Belum terhubung**. |
| **Aksi** | Ikon pensil untuk mengubah pengguna. Menu **⋯** berisi **Reset 2FA** bila tersedia. |

Gunakan kolom pencarian **Cari pengguna...** untuk mencari berdasarkan nama atau email. Pencarian
berjalan otomatis setelah jeda singkat dan mengembalikan halaman ke halaman pertama. Ubah jumlah
baris per halaman melalui kontrol pagination di bawah tabel.

## Menambah pengguna

1. Klik **Tambah Pengguna**.
2. Pada dialog, pilih karyawan melalui kolom **Select Employee**. Ketik nama karyawan untuk
   mempersempit pilihan.
3. Setelah karyawan dipilih, isi:
   - **User Name**: nama akun, wajib diisi, maksimal 255 karakter.
   - **User Email**: email login, wajib diisi, harus valid, dan belum dipakai akun lain.
   - **User Password**: wajib untuk akun baru, minimal 8 karakter.
4. Klik **Save Changes**.

Sistem membuat akun, menghubungkannya ke karyawan, dan mencatat kejadian `user_created` pada
security log. Dialog tetap menampilkan data akun yang baru dibuat sehingga Anda dapat langsung
memeriksa atau memperbaruinya.

## Mengubah pengguna

1. Cari pengguna pada tabel, lalu klik ikon pensil di kolom **Aksi**.
2. Dialog **Ubah Pengguna** terbuka dengan karyawan yang sudah terkunci.
3. Ubah **User Name**, **User Email**, atau isi **User Password** baru.
4. Kosongkan **User Password** bila kata sandi tidak ingin diubah. Kata sandi lama tetap berlaku.
5. Klik **Save Changes**.

Jika pengguna belum terhubung ke karyawan, ikon pensil dinonaktifkan dan tabel menampilkan pesan
**Hubungkan pengguna ini ke karyawan sebelum diubah.** Untuk kondisi ini, hubungkan akun melalui
data karyawan terlebih dahulu.

## Aturan dan validasi penting

- **Nama** wajib diisi dan maksimal 255 karakter.
- **Email** wajib diisi, harus berformat email, maksimal 255 karakter, dan unik antar pengguna.
- **Kata sandi** minimal 8 karakter. Saat mengubah akun, kata sandi boleh dikosongkan.
- **Satu karyawan** hanya memiliki satu akun pengguna.
- Penghapusan pengguna tidak dilakukan dari halaman ini. Nonaktifkan akses melalui pengaturan
  karyawan atau izin akses bila akun tidak boleh dipakai lagi.
- Perubahan izin akses dilakukan di halaman **Izin Akses**, bukan di halaman Pengguna.

## Autentikasi dua faktor (2FA)

Setiap pengguna bisa meminta kode dari ponsel, selain kata sandi, saat masuk:

1. Buka **Pengaturan > Autentikasi Dua Faktor**, lalu tekan **Aktifkan dua faktor** dan masukkan kata sandi.
2. Pindai kode QR dengan aplikasi autentikator, lalu masukkan kode 6 digit yang tampil.
3. Simpan **kode pemulihan** yang muncul. Setiap kode bisa dipakai sekali untuk masuk saat ponsel tidak ada.

Lima kode salah membatalkan proses masuk, dan pengguna harus memasukkan kata sandi lagi. Sepuluh kode salah
mengunci langkah kode untuk akun itu selama 15 menit.

### Mereset 2FA pengguna lain

Untuk pengguna yang kehilangan ponsel **dan** kode pemulihannya. Pastikan dulu permintaan itu benar dari pemilik
akun, misalnya lewat telepon atau bertemu langsung.

1. Cari pengguna pada tabel, buka menu **⋯** di kolom **Aksi**, lalu pilih **Reset 2FA**.
2. Periksa nama pengguna pada dialog, lalu masukkan **kata sandi Anda sendiri**.
3. Tekan **Reset 2FA**.

Setelah reset:

- 2FA pengguna mati dan kode pemulihannya terhapus. Pengguna masuk dengan kata sandi saja.
- Pengguna dikeluarkan dari semua perangkat, termasuk ponsel yang hilang.
- Pengguna menerima notifikasi di aplikasi dan email, dan sebaiknya segera mengaktifkan 2FA lagi.
- Kejadian tercatat di **Log Keamanan** beserta ID admin yang melakukannya.

Menu ini hanya muncul bila Anda memiliki permission `user.reset_two_factor` dan 2FA pengguna itu aktif. Reset
ditolak untuk:

- akun Anda sendiri; gunakan **Pengaturan > Autentikasi Dua Faktor**;
- pengguna yang memegang permission yang tidak Anda miliki; minta admin dengan akses yang setara;
- pengguna di luar perusahaan aktif Anda.

## Tanya jawab singkat

**Mengapa tombol tambah tidak muncul?**
Akun Anda tidak memiliki permission `user.edit`. Hubungi administrator sistem.

**Mengapa ikon pensil tidak bisa diklik?**
Akun tersebut belum terhubung ke karyawan. Hubungkan terlebih dahulu melalui data karyawan.

**Apakah kata sandi lama terlihat di formulir?**
Tidak. Kolom kata sandi selalu kosong. Isi hanya bila ingin mengganti kata sandi.

**Bagaimana cara memberi akses modul kepada pengguna?**
Buka **Admin > Izin Akses**, pilih karyawan yang terhubung dengan akun tersebut, lalu centang
permission yang diperlukan.

**Apakah perubahan akun tercatat?**
Pembuatan akun dan reset 2FA dicatat pada security log. Perubahan data lain dapat ditelusuri melalui audit log
sesuai kebijakan retensi perusahaan.
