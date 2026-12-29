# Buku Akuntansi Paralel

Panduan ini menjelaskan pengelolaan buku akuntansi paralel (*parallel accounting books*), perbandingan jembatan multi-buku (*Multi-Book Bridge Comparison*), dan keterkaitan penguncian periode lintas buku. Fitur ini tersedia untuk setiap perusahaan pada instalasi ERP on-premise, misalnya `perusahaan.contoh`, tanpa bergantung pada merek atau penyedia layanan tertentu.

## Gambaran Umum

Satu perusahaan dapat memiliki lebih dari satu buku akuntansi. Setiap jurnal umum menyimpan `book_code` yang menentukan buku tempat jurnal tersebut dicatat. Buku akuntansi dibedakan menjadi tiga mode:

- **Leading** — buku utama perusahaan. Buku `STATUTORY` selalu tersedia sebagai buku leading bawaan dan dilindungi.
- **Extension** — lapisan tambahan di atas buku leading. Saldo efektif buku extension adalah saldo buku dasar ditambah lapisan buku extension itu sendiri.
- **Standalone** — buku mandiri yang hanya membaca lapisannya sendiri.

Daftar buku dapat diakses melalui menu **Accounting Books** / **Buku Akuntansi Paralel** di `/accounting-books`. Halaman ini memiliki dua tab: **Books** untuk mengelola buku dan **Multi-Book Bridge** untuk membandingkan saldo antar buku.

## Buku Leading (`STATUTORY`)

`STATUTORY` adalah buku leading bawaan yang otomatis dipastikan tersedia untuk perusahaan aktif setiap kali daftar buku dibuka. Karakteristiknya:

- Mode `leading` dengan standar `PSAK` dan aktif secara default.
- Tidak dapat diubah maupun dihapus. Upaya mengubah atau menghapus `STATUTORY` ditolak dengan kode kesalahan `accounting_book.statutory_protected`.
- Jurnal tanpa `book_code` otomatis masuk ke buku `STATUTORY`.
- Buku leading lain dapat dibuat dengan kode unik (misalnya `MGMT` dengan standar `MANAGEMENT`) selama belum ada buku dengan kode yang sama di perusahaan tersebut.

## Buku Extension (`IFRS`, `TAX`)

Buku extension menyimpan hanya penyesuaian lapisan (*delta-only*), bukan salinan penuh buku dasar. Contoh penggunaan:

- `IFRS` dengan standar `IFRS` untuk penyesuaian sewa PSAK 116, aset hak-guna, liabilitas sewa, dan beban penyusutan.
- `TAX` dengan standar `TAX` untuk penyesuaian fiskal.

Ketentuan buku extension:

- `base_book_code` harus merujuk ke `STATUTORY` atau ke buku `leading` yang aktif di perusahaan yang sama.
- Rantai extension-ke-extension tidak diizinkan. Buku extension tidak boleh menjadikan buku extension lain sebagai buku dasar.
- Buku extension tidak boleh menggunakan dirinya sendiri sebagai buku dasar.
- Pelanggaran aturan dasar extension ditolak dengan kode kesalahan `accounting_book.invalid_extension_base`.
- Bila `base_book_code` dikosongkan saat membuat atau mengubah buku extension, nilai bawaan yang dipakai adalah `STATUTORY`.

Saldo efektif buku extension dihitung dari seluruh buku penyusunnya. Sebagai contoh, laporan buku `IFRS` membaca lapisan `STATUTORY` ditambah lapisan `IFRS`, sehingga laporan `STATUTORY` tetap murni tanpa tercemar penyesuaian `IFRS`.

## Buku Standalone

Buku standalone hanya membaca lapisan buku itu sendiri. Mode ini cocok untuk buku pelaporan khusus yang tidak ingin mewarisi saldo buku leading, misalnya buku pajak tersendiri dengan kode `TAX`. Buku standalone tidak memerlukan `base_book_code`.

## Kode Buku dan Validasi

- Kode buku dinormalisasi ke huruf besar dan harus cocok dengan pola `^[A-Z0-9_]{2,24}$`.
- Kode buku unik per perusahaan.
- Standar yang didukung: `PSAK`, `IFRS`, `TAX`, `US_GAAP`, dan `MANAGEMENT`.
- Mode buku yang didukung: `leading`, `extension`, dan `standalone`.
- `book_code` pada jurnal yang sudah dibuat tidak dapat diubah setelah pembuatan. Upaya mengubahnya ditolak dengan kode kesalahan `journal_entry.book_code_immutable`.
- Buku yang masih memiliki entri jurnal tidak dapat dihapus. Upaya penghapusan ditolak dengan kode kesalahan `accounting_book.has_journal_entries`.

## Penguncian Periode Lintas Buku

Penutupan periode mengikuti arah ketergantungan buku:

1. Buku extension tidak dapat ditutup sebelum buku leading dasarnya ditutup. Bila buku dasar belum ditutup, penutupan ditolak dengan kode kesalahan `period_closing.base_leading_book_not_closed`.
2. Setelah buku leading ditutup, penyesuaian delta pada buku extension dan buku standalone tetap dapat diposting.
3. Menutup buku extension juga mengunci posting ke buku leading dasarnya. Sebelum buku extension dibuka kembali, jurnal baru ke buku leading pada periode tersebut ditolak. Bila buku extension masih tertutup saat periode buku leading dibuka kembali, penolakan menggunakan kode kesalahan `period_closing.dependent_extension_book_closed`.
4. Buka kembali buku extension terlebih dahulu, lalu buku leading, agar posting ke kedua buku kembali terbuka.

## Perbandingan Jembatan Multi-Buku

Tab **Multi-Book Bridge** di `/accounting-books` menampilkan perbandingan saldo akun *posted* antara dua buku untuk satu tahun fiskal:

1. Pilih **Fiscal Year**.
2. Pilih **Base Book** (bawaan `STATUTORY`).
3. Pilih **Target Book** (misalnya `IFRS` atau `TAX`).

Tabel jembatan menampilkan kolom **Account Code**, **Account Name**, **Type**, **Base Balance**, **Target Balance**, dan **Delta**. Nilai `delta` dihitung dari `target_balance - base_balance` dengan aritmetika desimal BCMath. Ringkasan di atas tabel menampilkan **Total Base Debit**, **Total Target Debit**, **Total Absolute Delta**, dan **Differing Accounts**.

Untuk buku extension seperti `IFRS`, saldo target mencakup saldo buku dasar ditambah lapisan `IFRS`, sehingga delta menunjukkan penyesuaian lapisan `IFRS` per akun. Untuk buku standalone seperti `TAX`, saldo target hanya berasal dari lapisan `TAX`, sehingga delta memperlihatkan perbedaan penuh terhadap buku dasar.

## Hak Akses dan Audit

- Melihat daftar buku dan laporan jembatan memerlukan izin `accounting_book`.
- Membuat buku memerlukan izin `accounting_book.create`.
- Mengubah buku memerlukan izin `accounting_book.edit`.
- Menghapus buku memerlukan izin `accounting_book.delete`.
- Semua akses dibatasi pada perusahaan aktif pengguna. Buku milik perusahaan lain ditolak dengan kode kesalahan `company.scope_forbidden`.
- URL publik buku memakai ULID sehingga aman dirujuk tanpa membuka ID internal basis data.

## Langkah Cepat

1. Buka `/accounting-books` lalu pastikan baris `STATUTORY` tampil sebagai buku leading yang dilindungi.
2. Pilih **Tambah** pada tab **Buku**, isi kode `IFRS`, nama, standar `IFRS`, mode `extension`, dan buku dasar `STATUTORY`, lalu simpan.
3. Ulangi untuk buku `TAX` dengan mode `standalone`.
4. Buka tab **Multi-Book Bridge**, pilih tahun fiskal, buku dasar `STATUTORY`, dan buku target `IFRS`.
5. Periksa kolom **Base Balance**, **Target Balance**, dan **Delta** untuk menelusuri penyesuaian per akun.
6. Pada halaman **Consolidated Financial Statements**, pilih buku akuntansi yang diinginkan sebelum menjalankan konsolidasi agar run memakai `book_code` tersebut.
