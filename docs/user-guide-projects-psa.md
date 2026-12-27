# Panduan: Proyek & PSA (Timesheet, Penagihan, dan Pengakuan Pendapatan)

## Gambaran Umum

Modul Proyek & PSA (Professional Services Automation) mengelola pekerjaan berbasis proyek dari perencanaan sampai pengakuan pendapatan. Alurnya:

1. **Proyek & WBS** — kontrak, anggaran, struktur tugas, anggota tim, dan termin (milestone).
2. **Timesheet** — karyawan mencatat jam kerja per proyek dan tugas, lalu diajukan dan disetujui.
3. **Penyerapan Biaya Tenaga Kerja** — biaya gaji yang sudah dibebankan payroll dipindahkan menjadi biaya langsung proyek.
4. **Penagihan** — jam kerja (Waktu & Bahan) atau termin (Milestone) ditagihkan sebagai faktur pelanggan draf.
5. **Pengakuan Pendapatan PSAK 115** (sebelumnya PSAK 72) — pendapatan diakui sesuai persentase penyelesaian (biaya berjalan dibanding estimasi total biaya).
6. **Laporan Profitabilitas** — membandingkan anggaran dengan biaya aktual, pendapatan diakui, dan margin kotor.
7. **Asisten AI** — menjawab ringkasan profitabilitas proyek tanpa membuka identitas proyek atau pelanggan.

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Proyek → Daftar Proyek | `/projects` | Daftar proyek dan akses ke halaman detail |
| Proyek → Timesheet Proyek | `/projects/timesheets` | Mengelola, mengajukan, dan menyetujui timesheet |
| Detail Proyek | `/projects/{ulid}` | WBS, anggota & tarif, milestone, dokumen, penagihan, dan pengakuan pendapatan |
| Laporan → Profitabilitas Proyek | `/reports/project-profitability` | Anggaran vs aktual, pendapatan, dan margin per proyek |
| Self-service Karyawan (ESS) → tab Timesheet | `/ess` | Karyawan mengisi dan mengajukan timesheet sendiri |

Menu **Proyek** tampil bila pengguna memiliki izin `project` atau `project_timesheet`. Menu **Profitabilitas Proyek** tampil bila pengguna memiliki izin `project_profitability_report`.

---

## 1. Proyek & WBS

### 1.1 Membuat Proyek

1. Buka **Proyek → Daftar Proyek**, lalu klik **Tambah**.
2. Isi data proyek:

| Kolom | Keterangan | Wajib |
|-------|------------|-------|
| Cabang | Cabang pemilik proyek | Ya |
| Nama | Nama proyek | Ya |
| Jenis Penagihan | Tarif Tetap, Waktu & Bahan, Milestone, atau Internal | Ya |
| Status | Draf, Aktif, Ditahan, Selesai, atau Dibatalkan | Ya |
| Pelanggan | Pelanggan yang ditagih (wajib agar proyek dapat ditagih) | Tidak |
| Nilai Kontrak | Nilai kontrak sebelum pajak | Tidak |
| Anggaran | Anggaran biaya proyek | Tidak |
| Tanggal Mulai / Target Selesai | Jadwal proyek | Tidak |

3. Klik **Simpan**. Nomor proyek dibuat otomatis dengan format `PRJ-2026-0001`.

Proyek berjenis **Internal** tidak memiliki pelanggan dan tidak dapat ditagih. Proyek **Dibatalkan** juga tidak dapat ditagih atau diakui pendapatannya.

### 1.2 WBS, Anggota, dan Milestone

Buka halaman detail proyek, lalu gunakan tab:

- **Tugas WBS** — susun tugas bertingkat (kode, nama, jam estimasi, anggaran, status). Tugas anak mewarisi proyek yang sama; siklus induk-anak ditolak.
- **Anggota & Tarif** — tetapkan karyawan, peran, **tarif biaya per jam** (dasar biaya tenaga kerja), dan **tarif tagih per jam** (dasar penagihan Waktu & Bahan).
- **Milestone** — termin tagihan dengan urutan, nilai, dan status **Menunggu**, **Tercapai**, **Ditagih**, atau **Dibatalkan**. Hanya milestone **Tercapai** yang dapat ditagih. Milestone yang sudah ditagih terkunci.
- **Dokumen & Ikhtisar** — dokumen kontrak dan ringkasan proyek.

---

## 2. Timesheet

### 2.1 Mengisi Timesheet

Timesheet bersifat **mingguan** (Senin sampai Minggu), satu timesheet per karyawan per minggu.

1. Buka **Proyek → Timesheet Proyek** (atau tab **Timesheet** pada ESS untuk karyawan).
2. Klik **Tambah**, pilih karyawan dan tanggal awal minggu (harus hari Senin).
3. Tambahkan baris: tanggal kerja, proyek, tugas, jam (lebih dari 0 dan paling banyak 24 per hari), uraian, dan penanda **dapat ditagih**.
4. Simpan sebagai **Draf**, lalu **Ajukan**.

Nomor timesheet dibuat otomatis dengan format `TS-2026-0001`. Karyawan hanya dapat memilih proyek yang tersedia untuk dirinya (anggota aktif) dan cabangnya.

Tarif biaya dan tarif tagih pada tiap baris diambil dari **Anggota & Tarif** proyek pada saat disimpan, sehingga perubahan tarif berikutnya tidak mengubah timesheet yang sudah ada.

### 2.2 Integrasi Absensi dan Cuti (HRM)

Sistem memeriksa timesheet terhadap data HRM. Pemeriksaan ini hanya **membaca** data absensi dan cuti, tidak mengubahnya.

| Kondisi | Hasil |
|---------|-------|
| Tanggal kerja bertepatan dengan **cuti yang sudah disetujui** | Ditolak |
| Tidak ada data absensi pada tanggal kerja | Peringatan pada baris |
| Jam timesheet melebihi jam absensi pada hari itu | Peringatan pada baris |

Peringatan bersifat lunak: timesheet tetap dapat diajukan dan peringatan ditampilkan kepada penyetuju. Bila administrator mengaktifkan mode ketat absensi, kedua peringatan tersebut berubah menjadi penolakan.

### 2.3 Persetujuan dan Pemisahan Tugas (SoD)

- Penyetuju membuka timesheet berstatus **Diajukan**, lalu memilih **Setujui** atau **Tolak** (alasan penolakan wajib diisi). Timesheet yang ditolak dapat diperbaiki dan diajukan ulang.
- **Pemisahan tugas:** pengaju dan karyawan pemilik timesheet **tidak dapat menyetujui timesheet itu sendiri**.
- Bila alur persetujuan aktif untuk timesheet, keputusan diambil melalui **Kotak Masuk Persetujuan**, bukan tombol langsung.
- Timesheet hanya dapat diubah saat berstatus **Draf** atau **Ditolak**, dan hanya timesheet **Draf** yang dapat dihapus.

### 2.4 Timesheet Karyawan di ESS

Karyawan membuka tab **Timesheet** pada halaman **Self-service Karyawan**. Karyawan hanya melihat dan mengubah timesheet miliknya sendiri; membuka timesheet orang lain menghasilkan "tidak ditemukan".

---

## 3. Penyerapan Biaya Tenaga Kerja

Gaji karyawan sudah dibebankan oleh payroll ke akun **52100 Salaries & Wages Expense**. Penyerapan **tidak menambah beban perusahaan**; ia hanya memindahkan bagian jam proyek menjadi biaya langsung proyek:

| Akun | Debit | Kredit |
|------|-------|--------|
| 51300 Project Direct Cost (per proyek dan tugas) | Biaya tenaga kerja | |
| 52100 Salaries & Wages Expense | | Biaya tenaga kerja |

Langkah:

1. Pastikan timesheet berstatus **Disetujui**.
2. Administrator menjalankan serapan untuk timesheet tersebut (izin `project_timesheet.edit`). Saat ini serapan dijalankan melalui API sistem (`POST /api/project-timesheets/{ulid}/absorb-labor`) atau proses administrator, belum ada tombol di halaman Timesheet.
3. Sistem memposting jurnal dan menautkannya ke timesheet.

Aturan penting: timesheet hanya dapat diserap **satu kali**, hanya bila disetujui, dan hanya bila memiliki biaya tenaga kerja. Periode akuntansi yang sudah ditutup menolak penyerapan.

Biaya non-tenaga kerja (klaim beban, tagihan pemasok, jurnal manual) menjadi biaya proyek dengan **menandai proyek dan tugas pada baris dokumen**. Tag ini diteruskan ke baris jurnal saat diposting.

---

## 4. Penagihan Proyek

Klik **Tagih Proyek** pada halaman detail proyek (izin `project.bill`). Wizard penagihan menyesuaikan diri dengan jenis penagihan proyek.

### 4.1 Mode Waktu & Bahan

1. Wizard menampilkan **jam timesheet disetujui yang dapat ditagih** dan belum pernah ditagih.
2. Centang baris yang akan ditagih (secara bawaan semua terpilih). Total terpilih ditampilkan sebelum pajak.
3. Pilih **Tanggal faktur** dan **Grup pajak** (atau biarkan **Otomatis** untuk memakai PPN keluaran yang aktif).
4. Klik **Buat faktur**.

### 4.2 Mode Milestone

Wizard menampilkan **milestone berstatus Tercapai** yang belum ditagih. Langkah selanjutnya sama dengan mode Waktu & Bahan. Proyek Tarif Tetap juga ditagih per termin (milestone Tercapai).

### 4.3 Hasil Penagihan

- Sistem membuat **faktur pelanggan berstatus draf** secara atomik. Baris yang ditagih langsung ditautkan ke faktur sehingga **tidak dapat ditagih dua kali**; penagihan ulang tanpa item baru ditolak dengan pesan tidak ada item yang dapat ditagih.
- Bila faktur dihapus atau dibatalkan **selagi draf**, jam atau milestone di dalamnya dilepas dan dapat ditagih lagi. Faktur yang sudah dikirim tetap mengikat jam dan milestone-nya walau kemudian dibatalkan.
- Tanggal jatuh tempo dihitung dari syarat pembayaran pelanggan.
- Wizard menampilkan nomor faktur sebagai tautan ke halaman **Faktur Pelanggan**, tempat faktur dapat ditinjau dan dikirim.
- PPN dihitung dari aturan pajak keluaran aktif per baris, dengan pembulatan yang sama seperti kalkulator pajak sistem.

> **Catatan:** Penagihan **tidak mengakui pendapatan**. Pendapatan diakui hanya lewat pengakuan PSAK 115 (bagian 5). Penagihan lebih dulu menutup saldo aset kontrak (11410); sisanya menjadi liabilitas kontrak (21310).

Penagihan ditolak untuk proyek **Dibatalkan**, **Internal**, atau **tanpa pelanggan**, dan bila tanggal faktur tidak berada pada tahun fiskal yang terbuka.

---

## 5. Pengakuan Pendapatan PSAK 115

Pendapatan proyek diakui dengan metode **biaya terhadap biaya (cost-to-cost)**:

- **Persentase penyelesaian** = biaya aktual sampai tanggal pengakuan ÷ estimasi total biaya (dibatasi 0% sampai 100%).
- **Pendapatan kumulatif** = nilai kontrak × persentase penyelesaian.
- **Diakui periode ini** = pendapatan kumulatif − pendapatan yang sudah diakui sebelumnya.

### 5.1 Mengakui Pendapatan

1. Pada halaman detail proyek, klik **Pengakuan Pendapatan** untuk membuka panel.
2. Panel menampilkan estimasi total biaya, biaya aktual, persentase penyelesaian, pendapatan kumulatif, serta posisi kontrak (penagihan kumulatif, aset kontrak, liabilitas kontrak).
3. Isi **Tanggal pengakuan** dan, bila perlu, **Estimasi total biaya** (kosong berarti memakai anggaran proyek).
4. Klik **Akui pendapatan** (izin `project.recognize_revenue`).

### 5.2 Jurnal yang Diposting

Jurnal seimbang diposting otomatis. Saldo liabilitas kontrak 21310 dikuras lebih dulu, sisanya menjadi aset kontrak 11410:

| Akun | Debit | Kredit |
|------|-------|--------|
| 21310 Deferred Revenue (maksimal sebesar saldo) | Ya | |
| 11410 Unbilled Project Revenue (sisanya) | Ya | |
| 41300 Project & Service Revenue | | Seluruh pendapatan periode |

### 5.3 Riwayat

Tabel **Riwayat pengakuan** memuat tanggal, persentase penyelesaian, pendapatan periode, dan nomor jurnal yang berupa tautan ke halaman **Jurnal Umum**.

### 5.4 Aturan

- Hanya **satu pengakuan per proyek per bulan**, dan periode harus lebih baru dari pengakuan sebelumnya.
- Pengakuan ditolak bila **tidak ada pendapatan tambahan** untuk diakui, bila estimasi total biaya nol, atau bila periode akuntansi sudah ditutup.
- Pengakuan bersifat **final**: tidak ada edit atau hapus. Koreksi dilakukan melalui jurnal pembalik.

---

## 6. Laporan Profitabilitas Proyek

Buka **Laporan → Profitabilitas Proyek** (`/reports/project-profitability`, izin `project_profitability_report`).

### 6.1 Filter

| Filter | Fungsi |
|--------|--------|
| Cari | Nomor atau nama proyek |
| Cabang | Hanya untuk pengguna yang boleh melihat banyak cabang |
| Status | Draf, Aktif, Ditahan, Selesai, Dibatalkan |
| Pelanggan | Proyek milik satu pelanggan |
| Periode dari / sampai | Membatasi biaya dan pendapatan pada rentang tanggal jurnal |

### 6.2 Ringkasan (KPI)

Kartu ringkasan menjumlahkan **seluruh hasil filter** (bukan hanya halaman yang tampil): Total Nilai Kontrak, Total Anggaran, Total Biaya Aktual, Pendapatan Diakui, Margin Kotor, dan Margin Kotor %.

### 6.3 Tabel

| Kolom | Penjelasan |
|-------|------------|
| Proyek | Nomor dan nama; klik nomor untuk membuka detail proyek |
| Nilai Kontrak, Anggaran | Dari data proyek |
| Biaya Tenaga Kerja | Biaya hasil penyerapan timesheet (serapan timesheet ke akun 51300) |
| Beban Langsung | Biaya bertag proyek dari klaim beban, tagihan pemasok, dan jurnal manual |
| Total Biaya Aktual | Tenaga kerja + beban langsung |
| Varians Anggaran | Anggaran − total biaya aktual |
| Anggaran Terpakai | Total biaya aktual ÷ anggaran |
| Pendapatan Diakui | Pendapatan bertag proyek dari pengakuan PSAK 115 |
| Margin Kotor, Margin % | Pendapatan diakui − total biaya aktual, dan rasionya |

Sumber biaya aktual adalah **buku besar** (jurnal berstatus *posted* bertag proyek), sehingga subledger dan jurnal tidak dihitung ganda. Komitmen yang belum masuk buku besar (klaim disetujui, tagihan pemasok terkonfirmasi tanpa jurnal) tidak ikut total biaya aktual. Margin % kosong (`-`) bila pendapatan nol.

Di layar ponsel, daftar transaksi (misalnya daftar Proyek dan Timesheet) umumnya tampil sebagai kartu. Laporan ini tetap berupa **tabel**, seperti tabel matriks dan jadwal lainnya (misalnya Neraca Saldo): geser mendatar **di dalam wadah tabel** untuk melihat kolom lain tanpa memperlebar halaman.

### 6.4 Ekspor

Gunakan tombol **Ekspor** (Excel) atau **Ekspor CSV**. Berkas memakai filter aktif dan hanya memuat proyek pada cabang yang boleh Anda akses. Nilai uang diekspor sebagai angka sehingga dapat dihitung ulang di Excel.

---

## 7. Asisten AI

Asisten AI dapat menjawab pertanyaan ringkasan profitabilitas proyek, misalnya "bagaimana profitabilitas proyek kita?". Alat ini:

- Mengembalikan **agregat saja**: jumlah proyek per status, total nilai kontrak, anggaran, biaya tenaga kerja dan beban langsung, pendapatan diakui, margin kotor, dan margin %.
- **Tidak pernah** menampilkan nomor atau nama proyek, nama pelanggan, atau identitas karyawan.
- Hanya tersedia bagi pengguna dengan izin `project_profitability_report`, dan dibatasi pada cabang pengguna (kecuali izin lihat semua cabang).
- Dapat difilter berdasarkan status, cabang, dan rentang tanggal, dengan angka yang sama persis dengan Laporan Profitabilitas.

Asisten juga dapat memberikan tautan ke halaman Daftar Proyek, Timesheet Proyek, dan Laporan Profitabilitas sesuai izin Anda.

---

## Hak Akses Ringkas

| Tindakan | Izin |
|----------|------|
| Melihat proyek, WBS, anggota, milestone | `project` |
| Menambah, mengubah, menghapus proyek dan anak-anaknya | `project.create`, `project.edit`, `project.delete` |
| Menagih proyek | `project.bill` |
| Mengakui pendapatan proyek | `project.recognize_revenue` |
| Melihat timesheet | `project_timesheet` |
| Menambah dan mengajukan timesheet | `project_timesheet.create` |
| Mengubah timesheet dan menyerap biaya tenaga kerja | `project_timesheet.edit` |
| Menghapus timesheet | `project_timesheet.delete` |
| Menyetujui atau menolak timesheet | `project_timesheet.approve` |
| Mengisi timesheet sendiri di ESS | `ess` |
| Melihat Laporan Profitabilitas dan alat AI profitabilitas | `project_profitability_report` |
