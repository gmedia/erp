# Panduan: Multi-Entitas, Transaksi Antar Perusahaan & Konsolidasi

## Gambaran Umum

Modul **Multi-Entitas** membantu grup usaha yang terdiri dari beberapa badan hukum mengelola pembukuan
terpisah di satu sistem, lalu menyatukannya menjadi laporan keuangan grup. Cakupannya:

- **Master Perusahaan** dan **Pemilih Entitas** (Entity Switcher): daftar badan hukum, kepemilikan, dan mata uang fungsional.
- **Transaksi Antar Perusahaan**: satu dokumen yang diposting sebagai **dua jurnal cermin** di dua perusahaan.
- **Konsolidasi Multi-Entitas (PSAK 221)**: penjabaran mata uang, eliminasi, selisih kurs penjabaran (CTA), dan kepentingan non-pengendali (NCI).
- **Data demo opsional** untuk mencoba seluruh alur tanpa mengisi data sendiri.
- **Asisten AI**: ringkasan konsolidasi berupa angka agregat tanpa data pribadi.

Panduan ini memakai contoh netral (perusahaan induk **PT Nusantara Distribusi Sejahtera**, pengguna
`akuntan.grup@perusahaan.contoh`). Sesuaikan dengan data perusahaan Anda.

> **Instalasi satu perusahaan tidak berubah.** Selama hanya ada satu perusahaan, Pemilih Entitas
> tersembunyi otomatis dan seluruh layar bekerja seperti biasa. Fitur grup baru terasa setelah Anda
> menambahkan perusahaan kedua.

## Akses & Izin

| Permission | Kegunaan |
|---|---|
| `company` | Melihat daftar dan detail perusahaan sendiri |
| `company.edit` | Mengubah perusahaan sendiri |
| `company.create` / `.delete` | Menambah dan menghapus perusahaan; hanya berlaku bersama `view_all_companies` |
| `view_all_companies` | Admin lintas perusahaan: melihat, mengelola, dan berpindah ke perusahaan mana pun |
| `intercompany_transaction` | Melihat transaksi antar perusahaan dan rekonsiliasinya |
| `intercompany_transaction.create` / `.edit` / `.delete` | Membuat dan mengubah dokumen draf, serta menghapusnya |
| `intercompany_transaction.approve` | Menyetujui transaksi |
| `intercompany_transaction.post` | Memposting transaksi menjadi dua jurnal cermin |
| `intercompany_transaction.reverse` | Membalik transaksi yang sudah diposting |
| `consolidation_report` | Membuka Laporan Keuangan Konsolidasi dan daftar run |
| `consolidation_report.run` | Menjalankan, menghitung ulang, mengunci run, dan mengelola eliminasi manual |

Aturan penting:

- Konsolidasi dan ringkasan Asisten AI membutuhkan **dua izin sekaligus**: `view_all_companies`
  **dan** `consolidation_report`. Memiliki salah satunya saja ditolak.
- Pengguna **tanpa** `view_all_companies` hanya bekerja pada perusahaan tempat ia ditempatkan
  (Employment aktif). Meminta perusahaan lain ditolak dengan pesan akses perusahaan.
- Berikan izin `approve`, `post`, dan `reverse` kepada peran yang berbeda dari pembuat dokumen.
  Pengaju dan pembuat dokumen tidak dapat menyetujui dokumennya sendiri.

## Menu & Navigasi

| Menu | URL | Keterangan |
|---|---|---|
| Perusahaan | `/companies` | Master perusahaan, kepemilikan, dan mata uang fungsional |
| Antar Perusahaan | `/accounting/intercompany` | Transaksi antar perusahaan dan aturan eliminasi |
| Laporan Keuangan Konsolidasi | `/reports/consolidation` | Run konsolidasi, neraca saldo, laba rugi, dan neraca grup |

## Master Perusahaan & Pemilih Entitas

Setiap perusahaan adalah satu badan hukum dengan pembukuan sendiri (jurnal, periode, dan saldo).

| Kolom | Penjelasan |
|---|---|
| Kode | Kode unik perusahaan, mis. `NDS` |
| Nama / Nama hukum | Nama tampilan dan nama badan hukum |
| Mata uang fungsional | Mata uang pembukuan perusahaan, mis. IDR atau SGD |
| Perusahaan induk | Perusahaan di atasnya dalam grup; kosong untuk induk tertinggi |
| Persentase kepemilikan | Porsi induk atas perusahaan ini (0 sampai 100) |
| Metode konsolidasi | `full` (konsolidasi penuh), `equity`, atau `none` |
| Tanggal dan kurs akuisisi | Dasar **kurs historis** untuk akun ekuitas |
| PKP | Status Pengusaha Kena Pajak |
| Aktif | Perusahaan nonaktif tidak dapat dipakai pada dokumen baru |

Aturan:

- Hierarki induk tidak boleh melingkar.
- Perusahaan yang sudah dipakai transaksi tidak dihapus; nonaktifkan saja.
- Hanya perusahaan bermetode `full` yang masuk laporan konsolidasi.

### Kontak dan penanda tangan di dokumen PDF

Setiap perusahaan punya kontak dan penanda tangan sendiri untuk PDF penawaran, pesanan, faktur, surat jalan,
bukti penerimaan, dan pesanan pembelian. Isi di formulir perusahaan (**Tambah** atau **Edit**).

| Isian | Tercetak di |
|---|---|
| Alamat, Telepon, Email, Situs web | Kop dokumen |
| Nama penanda tangan, Jabatan penanda tangan | Di bawah garis pada kotak tanda tangan perusahaan |
| Gambar tanda tangan | Di atas garis pada kotak yang sama, hanya setelah dokumen disetujui atau diterbitkan; PNG, JPG, WebP, atau SVG maksimal 2 MB (SVG maksimal 256 KB agar tercetak) |

Bila isian kontak kosong:

| Perusahaan | Alamat | Telepon dan email | Situs web |
|---|---|---|---|
| Perusahaan utama (default) | **Company Address** di Pengaturan Admin, lalu alamat pajak cabang | **Company Phone** dan **Company Email** di Pengaturan Admin | Tidak dicetak |
| Perusahaan lain | Alamat pajak cabang | Tidak dicetak | Tidak dicetak |

Kontak di Pengaturan Admin tidak pernah tercetak di dokumen perusahaan lain. Penanda tangan juga tidak punya
cadangan: bila kosong, kotaknya tetap bertuliskan "Nama dan tanggal" untuk ditandatangani manual.

Kotak yang diisi adalah **Disetujui oleh** (penawaran, pesanan, faktur, pesanan pembelian), **Dibuat oleh** (surat jalan),
dan **Diterima oleh** (bukti penerimaan). Kotak lain tetap kosong. Slip gaji tidak memuat tanda tangan.

Gambar tanda tangan hanya tercetak bila status dokumen menunjukkan dokumen sudah disetujui atau diterbitkan:

| Dokumen | Status yang memuat gambar tanda tangan |
|---|---|
| Penawaran penjualan | Disetujui, Terkirim, Diterima, Dikonversi |
| Pesanan penjualan | Dikonfirmasi, Terkirim Sebagian, Terkirim, Ditagih Sebagian, Selesai |
| Faktur pelanggan | Terkirim, Dibayar Sebagian, Dibayar, Jatuh Tempo |
| Pesanan pembelian | Dikonfirmasi, Diterima Sebagian, Diterima Penuh, Ditutup |
| Surat jalan | Dikirim, Terkirim |
| Bukti penerimaan | Dikonfirmasi, Direkonsiliasi |

> Di status lain, misalnya Draf, Menunggu Persetujuan, Ditolak, atau Dibatalkan, ruang di atas garis kosong. Nama dan jabatan
> tetap tercetak, jadi dokumen masih bisa ditandatangani manual. PDF yang dikirim lewat email mengikuti aturan yang sama.

Untuk mengganti gambar, unggah berkas baru. Untuk menghapusnya, aktifkan **Hapus tanda tangan saat ini**, lalu simpan.

### Siapa yang boleh mengelola perusahaan

Setiap tindakan tetap membutuhkan izin `company.*` yang sesuai. Cakupannya bergantung pada `view_all_companies`:

| Tindakan | Tanpa `view_all_companies` | Dengan `view_all_companies` |
|---|---|---|
| Melihat daftar dan detail | Perusahaan sendiri | Semua perusahaan |
| Mengubah | Perusahaan sendiri, tanpa mengganti perusahaan utama (default) atau perusahaan induknya | Semua perusahaan |
| Menambah dan menghapus | Tidak boleh | Boleh |

Perusahaan sendiri adalah perusahaan tempat Anda ditempatkan (Employment aktif). Tanpa `view_all_companies`,
tombol tambah dan pilihan hapus tidak tampil, dan isian **Perusahaan induk** terkunci.

### Pemilih Entitas

Bila terdapat dua perusahaan atau lebih, pemilih entitas muncul di bilah atas. Pengguna dengan
`view_all_companies` dapat berpindah ke perusahaan mana pun; pengguna lain hanya melihat perusahaannya
sendiri. Pilihan dikirim sebagai kepala permintaan `X-Company-Id`, sehingga seluruh data pada layar
mengikuti perusahaan yang dipilih. Dengan satu perusahaan, pemilih tidak ditampilkan.

## Transaksi Antar Perusahaan & Jurnal Cermin

Gunakan menu **Antar Perusahaan** untuk transaksi antara dua perusahaan dalam grup, misalnya penjualan
barang dari induk ke anak atau penagihan ulang biaya. Transaksi antar **cabang dalam satu perusahaan**
tidak memakai menu ini, melainkan Kliring Antar Cabang.

### Jenis transaksi

| Jenis | Sisi sumber | Sisi target |
|---|---|---|
| Penjualan (`sale`) dan Penagihan ulang (`recharge`) | Dr `11900` Piutang Antar Perusahaan / Cr `41950` Pendapatan Antar Perusahaan | Dr `51950` Beban Antar Perusahaan / Cr `21900` Utang Antar Perusahaan |
| Pinjaman (`loan`) dan Transfer (`transfer`) | Dr `11900` / Cr akun lawan perusahaan sumber | Dr akun lawan perusahaan target / Cr `21900` |

Untuk pinjaman dan transfer, akun lawan di **kedua** perusahaan wajib diisi.

### Siklus status

`Draf` → `Menunggu Persetujuan` → `Disetujui` → `Diposting` → (`Dibalik`). Dokumen juga dapat
`Dibatalkan` selama belum diposting.

1. **Buat draf**: pilih perusahaan sumber dan target (harus berbeda dan aktif), cabang masing-masing,
   jenis, tanggal, mata uang, dan nominal. Nomor dokumen otomatis berformat `IC-2026-000001`.
   Pilihan perusahaan memuat semua perusahaan aktif dalam grup, juga bagi pengguna tanpa `view_all_companies`;
   bagi pengguna tersebut, salah satu sisi harus perusahaannya sendiri.
2. **Ajukan**: dokumen menjadi *Menunggu Persetujuan*. Bila ada alur persetujuan aktif, permintaan
   masuk ke Kotak Persetujuan; bila tidak, penyetuju dengan izin `approve` menyetujui langsung.
3. **Posting**: sistem membuat **dua jurnal sekaligus** (satu per perusahaan) dalam satu transaksi
   database. Periode **kedua** perusahaan harus terbuka; bila salah satu tertutup, tidak ada jurnal
   yang terbentuk.
4. **Balik**: membalik kedua jurnal bersamaan pada tanggal pembalik (tidak boleh lebih awal dari tanggal
   transaksi) dan mewajibkan alasan.

### Mata uang

Nominal dokumen dikonversi ke mata uang fungsional **masing-masing** perusahaan dengan kurs komersial
PSAK 221 pada tanggal transaksi (BCMath, pembulatan setengah ke atas, dua desimal). Jika perusahaan
sumber berbasis IDR dan target berbasis SGD, kedua jurnal tetap seimbang di entitasnya, tetapi
saldo piutang dan utang dalam IDR dapat berbeda karena selisih kurs. Selisih ini wajar dan
diselesaikan saat konsolidasi.

### Rekonsiliasi

Tab rekonsiliasi membandingkan, per pasangan perusahaan, saldo piutang `11900` sisi sumber dengan utang
`21900` sisi target, dan pendapatan `41950` dengan beban `51950`. Selisih nol berstatus **Cocok**;
selain itu **Tidak cocok**. Periksa pasangan yang tidak cocok sebelum menjalankan konsolidasi.

### Aturan eliminasi

Aturan eliminasi menentukan pasangan akun yang saling ditiadakan saat konsolidasi. Dua aturan
bawaan dipakai meskipun belum Anda buat: `11900` dengan `21900`, dan `41950` dengan `51950`. Tambahkan
aturan lain bila grup Anda memakai akun antar perusahaan tambahan. Satu kombinasi akun sumber, akun
target, dan jenis aturan hanya boleh ada satu.

## Konsolidasi Multi-Entitas (PSAK 221)

Buka **Laporan Keuangan Konsolidasi**, lalu pilih **Konsolidasi Baru**.

| Isian | Penjelasan |
|---|---|
| Perusahaan induk | Titik awal grup; anak dan cucu aktif ikut otomatis |
| Tahun fiskal | Tahun fiskal yang dikonsolidasi |
| Tanggal posisi | Harus berada di dalam tahun fiskal |
| Mata uang pelaporan | Mata uang laporan grup |
| Catatan | Opsional |

Kombinasi induk, tahun fiskal, tanggal posisi, dan mata uang pelaporan hanya boleh dijalankan sekali.

### Kurs penutup, rata-rata, dan historis

| Kelompok akun | Kurs yang dipakai |
|---|---|
| Aset dan liabilitas | **Kurs penutup** pada tanggal posisi |
| Pendapatan dan beban | **Kurs rata-rata** tahun berjalan sampai tanggal posisi |
| Ekuitas | **Kurs historis** (kurs akuisisi bila diisi pada master perusahaan) |

Bila mata uang fungsional sama dengan mata uang pelaporan, ketiga kurs bernilai `1,000000`. Bila kurs
penutup tidak ditemukan, run ditolak dengan pesan kurs belum tersedia; tambahkan kurs di menu Kurs &
Mata Uang lebih dulu.

### Snapshot kurs tidak dapat diubah

Saat run dibuat, ketiga kurs tiap entitas **dibekukan** ke snapshot. Perubahan kurs sesudahnya tidak
mengubah run lama, sehingga laporan historis selalu dapat direproduksi.

### CTA 33000 dan NCI 34000

- **CTA `33000`** (Selisih Kurs Penjabaran) menampung selisih akibat penjabaran: aset dikurangi liabilitas
  dikurangi (ekuitas historis ditambah laba tahun berjalan terjabar).
- **NCI `34000`** (Kepentingan Non-Pengendali) menampung porsi pemegang saham minoritas. Untuk anak
  berkepemilikan 80%, porsi NCI adalah 20% dari ekuitas anak.
- Selisih pembulatan 0,01 diserap ke CTA pengendali agar bagian pengendali ditambah NCI sama persis dengan ekuitas entitas.

### Eliminasi otomatis dan manual

Eliminasi otomatis meniadakan saldo antar perusahaan (`11900`/`21900` dan `41950`/`51950`, ditambah aturan aktif Anda).
**Eliminasi manual** (laba belum terealisasi, investasi dan ekuitas, atau lainnya) ditambahkan lewat tombol
**Eliminasi Manual** dan menghitung ulang laporan seketika. Dampak pada akun laba rugi dibebankan ke pemilik
induk; NCI tidak berubah. Eliminasi otomatis tidak dapat dihapus manual.

### Membaca hasil

Laporan memiliki tiga tab: **Neraca Saldo**, **Laba Rugi**, dan **Neraca**. Pada Neraca, persamaan
berikut harus seimbang tepat `0,00`:

`Aset = Liabilitas + Ekuitas Pengendali + Kepentingan Non-Pengendali (34000)`

Banner **Seimbang** muncul bila selisih nol. Laba bersih ditampilkan terpisah untuk **pemilik induk** dan **NCI**.

### Hitung ulang

Tombol **Hitung Ulang** pada toolbar menghitung ulang saldo run dari jurnal terposting terbaru,
sementara `rate_snapshots` (kurs yang sudah dibekukan saat run dibuat) dipertahankan sehingga
hasilnya tidak terpengaruh perubahan kurs setelahnya. Tombol hanya tampil bagi pengguna dengan izin
`consolidation_report.run` dan hanya berlaku untuk run yang belum dikunci.

### Mengunci dan mengekspor

**Kunci Run** membuat run dan eliminasinya tidak dapat diubah lagi; tombol hanya tampil bagi pengguna
dengan izin `consolidation_report.run`. **Ekspor Excel** dan **Ekspor PDF** mengunduh laporan run yang sedang dibuka.

## Data Demo Multi-Entitas (Opt-In)

Untuk mencoba alur grup, tersedia seeder demo **opsional**. Seeder ini **tidak** dijalankan oleh
`db:seed` biasa, sehingga instalasi bawaan tetap satu perusahaan.

```bash
./vendor/bin/sail artisan db:seed --class=MultiEntityDemoSeeder
```

Prasyarat: tahun fiskal 2026 terbuka dan COA 2026 memuat akun konsolidasi (data bawaan sudah memenuhi).
Seeder menyiapkan mata uang dan COA bila belum ada.

| Perusahaan | Kode | Peran | Mata uang | Kepemilikan |
|---|---|---|---|---|
| PT Nusantara Distribusi Sejahtera | `NDS` | Induk | IDR | 100% |
| PT Nusantara Logistik Mandiri | `NLM` | Anak | IDR | 80% (NCI 20%) |
| Nusantara Trading Pte. Ltd. | `NTP` | Anak | SGD | 100% |

Isi data demo:

- Cabang untuk tiap perusahaan, kurs komersial SGD ke IDR sepanjang 2026, dan jurnal operasional per entitas.
- Sembilan transaksi antar perusahaan bernomor `IC-2026-000001` sampai `IC-2026-000009`: empat **Diposting**
  (jurnal cermin terbentuk), satu **Draf**, satu **Menunggu Persetujuan**, satu **Disetujui** (siap diposting),
  satu **Dibalik** (jurnal pembalik terbentuk), dan satu **Dibatalkan**.
- Dua aturan eliminasi aktif dan satu eliminasi manual.
- Tiga run konsolidasi: **30 Juni 2026** (Selesai, run terbaru, dengan snapshot kurs, persamaan neraca seimbang
  termasuk NCI `34000`, dan eliminasi manual), **31 Mei 2026** (Draf), dan **31 Maret 2026** (Terkunci).

Seeder **idempoten**: menjalankannya berulang tidak menggandakan perusahaan, transaksi, jurnal, maupun run.
Seeder tidak memberi izin kepada siapa pun; berikan `view_all_companies` dan `consolidation_report`
kepada pengguna yang akan mencoba. Setelah seeder dijalankan, Pemilih Entitas muncul karena perusahaan lebih dari satu.

> Jangan menjalankan seeder demo pada database produksi.

## Bertanya kepada Asisten AI

Asisten AI dapat meringkas konsolidasi grup, misalnya: *"Bagaimana ringkasan konsolidasi grup?"* atau
*"Berapa NCI dan total eliminasi pada run terakhir?"*

Asisten hanya mengembalikan **angka agregat**:

- jumlah entitas aktif;
- run konsolidasi terbaru (nomor, tanggal posisi, mata uang pelaporan, status);
- total aset, liabilitas, ekuitas pengendali, CTA `33000`, NCI `34000`, laba bersih pengendali dan NCI, serta total eliminasi;
- jumlah pasangan antar perusahaan yang **cocok** dan **tidak cocok**, beserta selisihnya.

Asisten tidak menampilkan data pribadi (nama atau kontak karyawan, NPWP, email, telepon). Alat ini hanya
tersedia bagi pengguna yang memiliki **kedua** izin `view_all_companies` dan `consolidation_report`.

## Tips & Pemecahan Masalah

| Gejala | Penyebab umum | Solusi |
|---|---|---|
| Menu Laporan Keuangan Konsolidasi tidak muncul | Belum memiliki izin `consolidation_report` | Minta administrator menambahkan izin pada peran Anda |
| Laporan konsolidasi ditolak walau izin laporan ada | Belum memiliki `view_all_companies` | Konsolidasi membutuhkan kedua izin |
| Tombol tambah perusahaan tidak tampil atau perusahaan induk terkunci | Belum memiliki `view_all_companies` | Minta admin lintas perusahaan melakukannya, atau minta izin tersebut |
| Pemilih Entitas tidak tampil | Hanya ada satu perusahaan, atau akun terbatas pada satu perusahaan | Normal; tambahkan perusahaan atau minta `view_all_companies` |
| Posting transaksi antar perusahaan ditolak | Periode salah satu perusahaan sudah ditutup | Buka periode, atau gunakan tanggal pada periode yang terbuka di kedua perusahaan |
| Dokumen tidak bisa disetujui | Anda adalah pengaju atau pembuatnya | Minta penyetuju lain; pemisahan tugas ditegakkan |
| Run konsolidasi ditolak karena kurs belum tersedia | Kurs penutup mata uang anak belum diisi | Tambahkan kurs komersial pada Kurs & Mata Uang, lalu ulangi |
| Pasangan antar perusahaan berstatus Tidak cocok | Selisih kurs penjabaran atau dokumen belum diposting di salah satu sisi | Periksa status dokumen; selisih kurs diselesaikan oleh eliminasi saat konsolidasi |
| Kombinasi run sudah ada | Induk, tahun fiskal, tanggal posisi, dan mata uang yang sama | Buka run yang ada, atau gunakan tanggal posisi lain |
| Eliminasi tidak dapat diubah | Run sudah dikunci | Buat run baru pada tanggal posisi lain |
| Seeder demo dilewati | Tahun fiskal 2026 tertutup atau COA belum memuat akun konsolidasi | Buka tahun fiskal 2026 dan pastikan COA 2026 aktif |
