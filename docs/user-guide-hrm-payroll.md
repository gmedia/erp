# Panduan: SDM & Penggajian (HRM & Payroll) dan Portal Karyawan (ESS)

## Gambaran Umum

Modul **SDM & Penggajian** mengelola data kepegawaian sampai gaji dibayarkan, dan memberi karyawan
portal mandiri untuk mengurus keperluannya sendiri. Cakupannya:

- **Profil HR Karyawan**: data kepegawaian dan identitas (NIK, NPWP, rekening, BPJS) yang dilindungi sesuai UU PDP.
- **Absensi, Jadwal Shift & Hari Libur**: catatan kehadiran harian dan kalender kerja.
- **Cuti & Lembur**: pengajuan, persetujuan bertingkat, dan saldo cuti, mengikuti PP 35/2021.
- **Penggajian**: komponen gaji, perhitungan BPJS dan PPh 21, proses *payroll run*, dan slip gaji.
- **Portal Employee Self-Service (ESS)**: absen mandiri, cuti, lembur, dan slip gaji pribadi di `/ess`.

Panduan ini memakai contoh netral (perusahaan **perusahaan.contoh**, pengguna
`karyawan@perusahaan.contoh`). Nama perusahaan pada dokumen dan slip diambil dari pengaturan
perusahaan Anda (**Pengaturan Admin**), bukan dari panduan ini. Sesuaikan semua contoh dengan data
perusahaan Anda.

> **Status ketersediaan fitur.** Profil HR, absensi, cuti, lembur, aturan penggajian, proses
> payroll run (hitung, ajukan, setujui, batalkan), slip gaji, berkas CSV transfer bank, posting
> jurnal payroll ke Buku Besar, pencatatan pembayaran, pembalikan, ekspor Coretax payroll, dan
> Portal ESS seluruhnya sudah dapat dipakai.

## Akses & Izin

| Permission | Kegunaan |
|---|---|
| `ess` | Membuka Portal ESS dan memakai seluruh layanan mandiri karyawan (`/api/ess/*`) |
| `hr_attendance` | Melihat jadwal shift, hari libur, dan catatan absensi |
| `hr_attendance.create` / `.edit` / `.delete` | Mengelola shift, hari libur, dan catatan absensi |
| `hr_leave` | Melihat jenis cuti, saldo cuti, dan pengajuan cuti |
| `hr_leave.create` / `.edit` / `.delete` | Mengelola jenis cuti, saldo, dan pengajuan |
| `hr_leave.approve` | Menyetujui atau menolak pengajuan cuti |
| `hr_overtime` | Melihat pengajuan lembur dan tarif lembur |
| `hr_overtime.create` / `.edit` / `.delete` / `.approve` | Mengelola dan menyetujui lembur |
| `hr_payroll` | Melihat payroll run, komponen gaji, dan aturan pajak/BPJS |
| `hr_payroll.create` / `.edit` / `.delete` | Membuat, mengubah, dan menghapus payroll run draft serta aturan penggajian |
| `hr_payroll.calculate` | Menghitung payroll run |
| `hr_payroll.submit` | Mengajukan payroll run untuk persetujuan |
| `hr_payroll.export_bank` | Mengunduh CSV transfer bank |
| `hr_payroll.approve` / `.post` / `.pay` / `.reverse` | Persetujuan, posting jurnal, pembayaran, dan pembalikan payroll |
| `hr_payroll.export` / `.export_coretax` | Ekspor data payroll dan ekspor Coretax |
| `hr_payroll.view_sensitive` | Membuka NIK, NPWP, dan nomor rekening **utuh** (dicatat di log audit) |

Prinsip **pemisahan tugas (SoD)**: orang yang membuat atau mengajukan dokumen tidak boleh
menyetujuinya. Berikan `hr_payroll.submit` dan persetujuan kepada peran yang berbeda.

## Menu & Navigasi

| Menu | URL | Keterangan |
|---|---|---|
| Attendance | `/hr/attendance` | Absensi, jadwal shift, dan hari libur (grup **HR & Payroll**) |
| Leave Management | `/hr/leaves` | Pengajuan, saldo, dan jenis cuti (grup **HR & Payroll**) |
| Overtime | `/hr/overtime` | Pengajuan dan persetujuan lembur (grup **HR & Payroll**) |
| Employee Self-Service | `/ess` | Portal karyawan: absensi, cuti, lembur, slip gaji (grup **HR & Payroll**) |
| Payroll Runs | `/hr/payroll-runs` | Proses, persetujuan, posting, dan pembayaran penggajian (grup **HR & Payroll**) |
| Payroll Settings | `/hr/payroll-settings` | Komponen gaji, tarif lembur, dan pengaturan penggajian (grup **HR & Payroll**) |
| Employee | `/employees` | Data karyawan; profil HR dibuka dari data karyawan |

## 1. Profil HR Karyawan & Kepatuhan UU PDP

Profil HR menyimpan data kepegawaian tambahan untuk penggajian: status PTKP, metode perhitungan
pajak, kelompok risiko JKK, serta identitas dan rekening bank. Data pribadi diperlakukan sebagai
**data pribadi yang dilindungi** (UU No. 27 Tahun 2022 tentang Pelindungan Data Pribadi).

**Perlindungan yang berlaku:**

- **Penyamaran (masking) bawaan.** NIK, NPWP, nomor BPJS, dan nomor rekening tampil sebagai
  `************1234`; hanya empat digit terakhir yang terlihat.
- **Penyimpanan terenkripsi.** Nilai utuh disimpan terenkripsi. Pengecekan duplikasi memakai
  *blind index*, sehingga sistem dapat mendeteksi NIK ganda tanpa membuka nilai aslinya.
- **Membuka nilai utuh** hanya untuk pemegang izin `hr_payroll.view_sensitive`. Permintaan tanpa
  izin ditolak dengan kode 403. Setiap pembukaan dicatat di **Audit Log** tanpa menyimpan nilai
  aslinya.
- **Slip gaji ESS** selalu menampilkan nilai tersamar, termasuk bagi karyawan yang memegang izin
  `hr_payroll.view_sensitive`.

**Cara mengisi profil:** buka **Employee**, pilih karyawan, lalu isi profil HR. Pastikan karyawan
memiliki **penempatan aktif pada sebuah cabang**; payroll, cuti, lembur, dan absen mandiri
membutuhkannya.

> **Praktik yang disarankan:** batasi `hr_payroll.view_sensitive` hanya untuk petugas penggajian
> yang memang membutuhkannya, dan tinjau Audit Log secara berkala.

## 2. Absensi, Jadwal Shift & Hari Libur

- **Jadwal Shift**: jam masuk dan pulang per shift. Shift yang melewati tengah malam (mis. 23:00
  sampai 07:00) ditandai sebagai *overnight*.
- **Hari Libur**: libur nasional (berlaku semua cabang) atau libur khusus cabang. Libur nasional
  hanya dikelola pengguna yang boleh melihat seluruh cabang.
- **Catatan Absensi**: satu catatan per karyawan per tanggal, berisi jam masuk, jam pulang, status
  (hadir, terlambat, tidak hadir, cuti), menit terlambat, pulang cepat, dan menit kerja.

Sistem menghitung terlambat, pulang cepat, dan menit kerja dari shift yang dipakai. Catatan yang
sudah **dikunci oleh payroll** tidak dapat diubah; koreksi harus dilakukan sebelum payroll run
dihitung, atau setelah run dibatalkan.

Karyawan dapat mengabsen sendiri lewat Portal ESS (lihat bagian 5). Shift malam yang masuk kemarin
ditutup oleh absen pulang hari ini.

## 3. Pengajuan Cuti & Lembur (PP 35/2021) + ApprovalFlow

### Cuti

1. HR menyiapkan **Jenis Cuti** (kuota tahunan, berbayar atau tidak, wajib lampiran) dan **Saldo
   Cuti** per karyawan per tahun.
2. Karyawan atau HR membuat pengajuan: jenis cuti, tanggal mulai dan selesai, setengah hari, alasan,
   dan lampiran bila jenis cuti mewajibkannya (PDF, JPG, atau PNG, maksimal 5 MB).
3. Pengajuan berstatus **Draf**. Setelah **Diajukan**, pengajuan menunggu persetujuan dan jumlah
   hari dicatat sebagai saldo **tertunda**.
4. Setelah **Disetujui**, hari dipindahkan ke saldo **terpakai**. Bila **Ditolak** atau
   **Dibatalkan**, saldo dikembalikan.

Sistem menolak pengajuan dengan tanggal bertumpuk, saldo tidak cukup, rentang lintas tahun, atau
lampiran wajib yang belum diunggah. Cuti yang sudah dikunci payroll tidak dapat dibatalkan.

### Lembur

Lembur dihitung mengikuti **PP No. 35 Tahun 2021** dengan pengali bertingkat menurut tipe hari
(hari kerja, akhir pekan 5 atau 6 hari kerja, hari libur nasional). Tarif dibaca dari **Tarif
Lembur** yang bertanggal efektif, bukan dari angka tetap di program.

1. Karyawan mengajukan tanggal, jam mulai, jam selesai, tipe hari, dan alasan. Centang **Selesai
   setelah tengah malam** untuk lembur yang melewati pukul 24:00.
2. Pengajuan berstatus **Draf**, lalu **Diajukan** dan menunggu persetujuan.
3. Lembur yang **Disetujui** otomatis menjadi komponen penghasilan pada payroll run periode terkait.

### Persetujuan bertingkat dan pemisahan tugas (SoD)

Cuti, lembur, dan payroll run memakai **ApprovalFlow** yang diatur di menu **Approval Flows**.
Aturan SoD yang selalu berlaku:

- **Pembuat dokumen tidak boleh menyetujui** dokumennya sendiri.
- **Karyawan yang diajukan tidak boleh menjadi penyetuju** pengajuannya (cuti dan lembur) maupun
  slip gajinya (payroll run).
- Pada flow bertahap, langkah berikutnya baru aktif setelah langkah sebelumnya selesai.
- Pembatalan membatalkan seluruh permintaan persetujuan yang masih aktif.

Penyetuju bekerja dari **My Approvals**. Bila tidak ada flow aktif untuk dokumen cuti atau lembur,
keputusan dapat diambil langsung oleh pemegang izin `.approve`; untuk payroll run, flow wajib ada.

## 4. Pengaturan & Proses Penggajian

### 4.1 Pengaturan penggajian

Seluruh angka pajak dan iuran dibaca dari tabel **bertanggal efektif**, sehingga perubahan
peraturan cukup dilakukan dengan menambah baris baru tanpa mengubah program:

- **Komponen Gaji**: gaji pokok, tunjangan (kena pajak atau tidak), potongan, THR, dan bonus.
  Setiap karyawan memiliki **Komponen Gaji Karyawan** dengan tanggal berlaku.
  Gaji di formulir atau impor karyawan otomatis menjadi **Gaji Pokok**: untuk karyawan baru berlaku
  sejak tanggal masuk, sedangkan perubahan gaji berlaku sejak awal bulan ini.
- **Tarif BPJS**: JKK (menurut kelompok risiko), JKM, JKN, JHT, dan JP, termasuk batas upah.
- **PPh 21 TER**: kategori dan lapisan tarif efektif rata-rata bulanan.
- **PPh 21 Progresif**: lapisan tarif Pasal 17 untuk rekonsiliasi akhir tahun.
- **PTKP**: nilai penghasilan tidak kena pajak per status (TK/0, K/1, dan seterusnya).

### 4.2 Metode perhitungan pajak

| Dasar | Aturan |
|---|---|
| **PPh 21 TER bulanan** | Masa pajak Januari sampai November memakai tarif efektif rata-rata sesuai **PP No. 58 Tahun 2023** dan **PMK No. 168 Tahun 2023**. Kategori TER (A, B, C) mengikuti status PTKP. |
| **Metode Gross** | PPh 21 dipotong dari gaji karyawan. |
| **Metode Gross-Up** | Perusahaan menanggung PPh 21: sistem mencari **tunjangan pajak** sehingga pajak atas penghasilan bruto + tunjangan sama dengan tunjangan itu sendiri. Tunjangan tampil sebagai baris tersendiri dan menjadi bagian penghasilan bruto. Iterasi dibatasi; bila tidak konvergen, perhitungan ditolak dengan pesan jelas. |
| **True-Up Desember / Terminasi** | Pada masa Desember, atau pada bulan karyawan berhenti, PPh 21 direkonsiliasi setahun penuh dengan tarif progresif Pasal 17. Pajak yang telah dipotong Januari sampai November dikurangkan; selisihnya menjadi PPh 21 masa tersebut. |
| **BPJS** | Iuran karyawan dipotong dari gaji; iuran pemberi kerja menjadi beban perusahaan. Iuran pemberi kerja tertentu dapat menjadi objek pajak sesuai konfigurasi tarif. |

### 4.3 Menjalankan payroll run

Satu payroll run mewakili satu **cabang**, satu **periode**, dan satu **jenis** (reguler, THR, bonus,
atau off-cycle). Kombinasi itu unik; run ganda ditolak.

1. **Buat** payroll run (status **Draf**). Nomor dokumen dibuat otomatis (`PAY-…`).
2. **Hitung** (`hr_payroll.calculate`). Sistem mengambil komponen gaji, absensi, cuti tanpa gaji,
   dan lembur yang disetujui, lalu membentuk satu **item** per karyawan beserta baris rincian.
   Status menjadi **Dihitung**. Perhitungan dapat diulang selama belum diajukan.
3. **Tinjau** hasil: periksa penghasilan bruto, BPJS, PPh 21, potongan, dan gaji bersih per karyawan.
4. **Ajukan** (`hr_payroll.submit`). Status menjadi **Menunggu Persetujuan** dan ApprovalFlow
   berjalan. Pengaju dan penerima gaji tidak boleh menjadi penyetuju (SoD), jadi tunjuk penyetuju
   yang ditempatkan di cabang lain.
5. **Disetujui** pada langkah final, run berstatus **Disetujui**. Bila **Ditolak**, run kembali
   dapat dihitung ulang.
6. **Batalkan** (`hr_payroll.edit`) selama belum final; permintaan persetujuan aktif ikut dibatalkan.

**THR proporsional.** Pada run jenis **Tunjangan Hari Raya (THR)**, isi **Tanggal hari raya** agar THR mengikuti
masa kerja (Permenaker No. 6 Tahun 2016). Isi komponen THR setiap karyawan dengan **satu bulan upah penuh** (gaji
pokok ditambah tunjangan tetap), lalu sistem membayar:

| Masa kerja sampai hari raya | THR |
|---|---|
| 12 bulan atau lebih | Satu bulan upah penuh |
| 1 sampai 11 bulan | Masa kerja / 12 x satu bulan upah |
| Kurang dari 1 bulan | Tidak mendapat THR |

- Masa kerja dihitung dalam bulan penuh. Mutasi dan perpanjangan kontrak yang bersambung digabung; jeda kerja
  memulai hitungan baru. Slip gaji menampilkan masa kerja yang dipakai, misalnya `masa kerja 7/12 bulan`.
- Karyawan yang berhenti dalam 30 hari sebelum hari raya tetap dihitung, kecuali jenis hubungan kerjanya tercatat
  sebagai kontrak. Jenis itu hanya terisi untuk karyawan dari Rekrutmen, jadi periksa sendiri karyawan lain yang
  kontraknya berakhir sebelum hari raya.
- Karyawan tanpa komponen THR tetap mendapat nol.
- Bila **Tanggal hari raya** dikosongkan, nilai komponen THR dibayar apa adanya. Tanggal tidak bisa diubah setelah
  run dibuat; batalkan run lalu buat yang baru.

Begitu run **dihitung**, absensi, cuti, dan lembur yang menjadi sumbernya **dikunci** agar tidak berubah. Kunci dilepas bila run dibatalkan atau dihitung ulang.

### 4.4 Slip gaji dan transfer bank

- **Slip gaji** per karyawan hanya terbuka untuk run berstatus **Disetujui**, **Diposting**, atau
  **Dibayar**. Identitas dan rekening selalu tersamar kecuali pemanggil memegang
  `hr_payroll.view_sensitive`.
- **Unduh PDF** dan **Cetak** di slip gaji membuat PDF ber-kop perusahaan. Di PDF, NIK, NPWP, dan nomor
  rekening **selalu tersamar**, juga bagi pemegang `hr_payroll.view_sensitive`.
- **CSV transfer bank** (`hr_payroll.export_bank`) diunduh dari payroll run yang sudah disetujui dan
  berisi nama pemilik rekening, bank, dan nominal gaji bersih untuk diunggah ke layanan perbankan
  perusahaan.

### 4.5 Jurnal GL, pembayaran, dan ekspor pajak

Setelah payroll run **Disetujui**, tindakan berikut tersedia dari halaman payroll run (menu **Payroll Runs**, `/hr/payroll-runs`) bagi pengguna yang memegang izin terkait.

- **Jurnal GL.** Tindakan **Posting** (`hr_payroll.post`) membentuk satu jurnal: debit beban gaji, beban tunjangan, beban
  BPJS pemberi kerja, dan beban THR; kredit utang gaji, utang PPh 21, utang BPJS Kesehatan, dan
  utang BPJS Ketenagakerjaan. Akun-akun ini dipetakan di **Pengaturan Admin** (`payroll_*_account_id`)
  dan dipilih dari COA tahun fiskal aktif. Bila karyawan ditempatkan pada beberapa cabang sehingga
  jurnal menyentuh lebih dari satu cabang, sistem otomatis menyisipkan baris penyeimbang pada akun
  kliring antarcabang `1999-IBC` (lihat panduan **Kliring Antarcabang**).
- **Pembayaran.** Pencatatan pembayaran gaji (`hr_payroll.pay`) memindahkan run ke status
  **Dibayar** dan menutup utang gaji. Pembalikan (`hr_payroll.reverse`) membentuk jurnal pembalik.
- **Ekspor Coretax.** Pelaporan PPh 21 memakai **Bukti Potong 21 Bulanan (Bupot 21)** dan **Bukti
  Pemotongan A1 / formulir 1721-A1** tahunan. Berkas dibuat dari data item payroll melalui menu
  **Coretax Exports** dengan izin `hr_payroll.export_coretax` dan `coretax_export`.
  XML bulanan mengikuti format resmi DJP **BPMP** untuk pegawai tetap, masa Januari sampai November.
  XML 1721-A1 mengikuti format resmi DJP **BPA1** dan dibuat pada masa pajak terakhir karyawan, yaitu
  Desember atau bulan ia berhenti. Lengkapi NIK, jabatan, dan NPWP cabang sebelum mengekspor, karena data
  yang kosong menggagalkan ekspor. Syarat lain, peserta magang, dan pemetaan kolomnya dijelaskan di
  panduan **Pajak & Coretax**.

> **PERINGATAN: wajib ditinjau konsultan pajak (U6).** Format berkas Bupot 21 dan 1721-A1,
> pemetaan kode objek pajak, serta perhitungan PPh 21 (TER, Gross-Up, dan true-up Desember atau
> terminasi) **harus ditinjau dan disetujui konsultan pajak perusahaan** sebelum dipakai untuk
> pelaporan produksi. Template ekspor Coretax memiliki gerbang persetujuan **U6**: mode
> **produksi** terkunci sampai penyetuju U6 yang berwenang menyetujui template. Gunakan mode
> **simulasi** untuk uji coba, bandingkan hasilnya dengan perhitungan konsultan, dan jangan
> mengunggah berkas ke Coretax DJP sebelum peninjauan tersebut selesai. Panduan ini bukan nasihat
> pajak.

## 5. Portal ESS

**Employee Self-Service (ESS)** adalah halaman `/ess` tempat karyawan mengurus keperluannya
sendiri. Buka dari menu **HR & Payroll → Employee Self-Service**. Portal dirancang mobile-first:
di ponsel data tampil sebagai kartu, di komputer sebagai tabel.

**Akses dan keamanan**

- Hanya memerlukan izin **`ess`**. Seluruh layanan memakai akun yang sedang login: sistem mencari
  data karyawan Anda di server, jadi tidak ada pilihan karyawan dan tidak mungkin melihat data
  orang lain.
- Bila akun Anda **belum terhubung ke data karyawan**, portal menampilkan penjelasan agar Anda
  meminta HR menghubungkannya. Bila akun belum memegang izin `ess`, portal menampilkan keterangan
  tanpa akses. Bila karyawan belum punya **penempatan cabang aktif**, muncul peringatan dan absen
  atau pengajuan baru ditolak sampai HR melengkapi penempatan.

Portal memiliki empat tab.

### 5.1 Absensi Saya

1. Kartu **Hari ini** menampilkan tanggal, jam masuk, jam pulang, dan status absen.
2. Tekan **Absen masuk** saat mulai bekerja. Tombol nonaktif bila Anda sudah absen masuk.
3. Tekan **Absen pulang** saat selesai. Tombol aktif hanya setelah absen masuk dan sebelum absen pulang.
4. **Riwayat absensi** di bawahnya menampilkan catatan per bulan. Ubah bulan dari **Filter**.

Sistem menolak absen masuk ganda, absen pulang tanpa absen masuk, dan perubahan pada catatan yang
sudah dikunci payroll.

### 5.2 Cuti Saya

1. Kartu **saldo** per jenis cuti menampilkan sisa hari, kuota, terpakai, dan tertunda tahun ini.
2. Tekan **Tambah**, isi **Ajukan Cuti**: jenis cuti, tanggal mulai dan selesai, setengah hari,
   alasan, dan lampiran bila diwajibkan. Lampiran diunggah bertahap (*chunk upload*); tunggu
   sampai unggahan selesai sebelum mengirim.
3. Pengajuan baru berstatus **Draf**. Buka detailnya lalu pilih **Ajukan persetujuan**.
4. Pengajuan **Draf** atau **Menunggu Persetujuan** dapat **dibatalkan** dari detail.

### 5.3 Lembur Saya

1. Tekan **Tambah**, isi **Ajukan Lembur**: tanggal, jam mulai, jam selesai, tipe hari, dan alasan.
2. Pengajuan berstatus **Draf**; ajukan dari detail agar masuk antrean persetujuan.
3. Pengajuan **Draf** atau **Menunggu Persetujuan** dapat dibatalkan. Pengajuan yang sudah dikunci
   payroll tidak menampilkan aksi.

### 5.4 Slip Gaji Saya

- Daftar hanya memuat slip dari payroll run berstatus **Disetujui**, **Diposting**, atau **Dibayar**.
- Buka satu slip untuk melihat **rincian**: penghasilan dan tunjangan, potongan, BPJS karyawan,
  PPh 21, dan **gaji bersih**. Tekan **Unduh PDF** untuk menyimpan slip, atau **Cetak** untuk
  membukanya di tab baru dan mencetaknya.
- Sesuai UU PDP, NIK, NPWP, dan nomor rekening pada slip **selalu tersamar** (empat digit terakhir).
  Mintalah HR bila Anda perlu memverifikasi nilai lengkapnya.

## Pertanyaan Umum

**Tombol Absen masuk tidak aktif.** Anda sudah absen masuk hari ini, atau data karyawan belum
dilengkapi dengan penempatan cabang. Hubungi HR.

**Pengajuan cuti ditolak karena saldo tidak cukup.** Periksa kartu saldo; saldo tertunda dari
pengajuan lain ikut mengurangi sisa. Batalkan pengajuan yang tidak jadi diambil.

**Slip gaji bulan ini belum muncul.** Slip baru tampil setelah payroll run disetujui. Tanyakan
jadwal persetujuan kepada petugas penggajian.

**Akun saya tidak bisa membuka `/ess`.** Pastikan akun terhubung ke data karyawan dan memiliki izin
`ess` (minta administrator melalui menu **Employee**).
