# Panduan: Migrasi Data (Cutover Terpandu)

> Panduan ini mencakup halaman **Migrasi Data** (Track 7A): memindahkan data master dan saldo awal dari
> Accurate, Mekari Jurnal, Odoo, atau spreadsheet Excel/CSV ke perusahaan aktif lewat wizard lima langkah,
> lengkap dengan dry-run rekonsiliasi akun penampung **39900**, commit di latar belakang, dan rollback dua tingkat.
> Data demo tersedia lewat seeder `DemoCutoverMigrationSeeder` (lihat bagian **Data Demo**).

## Gambaran Umum

Halaman **Migrasi Data** (`/settings/data-migration`) membantu Anda berpindah dari sistem lama tanpa mengetik ulang
saldo dan dokumen. Setiap pemindahan berupa **batch cutover**: satu berkas spreadsheet untuk satu jenis data
(pelanggan, pemasok, produk, saldo awal buku besar, piutang terbuka, utang terbuka, persediaan awal, atau aset tetap).

Batch keuangan tidak langsung memposting apa pun. Wizard lebih dulu mensimulasikan seluruh jurnal saldo awal (dry-run)
dan hanya mengizinkan commit bila semua baris valid, jurnal seimbang (Dr = Cr) di setiap cabang, dan akun penampung
**39900 (Opening Balance Clearing)** bernilai **0,00** di setiap cabang.

## Alur Singkat

1. Buka **Migrasi Data** lalu klik **Batch cutover baru**.
2. Pilih sistem sumber dan jenis data, lalu unggah spreadsheet (XLSX, CSV, atau TXT hingga 50 MB).
3. Tinjau pemetaan kolom, ubah bila perlu, lalu klik **Simpan pemetaan dan staging baris**.
4. Periksa baris staging dan perbaiki kesalahan validasi pada berkas sumber bila ada.
5. Jalankan **Dry-run** dan pastikan hasilnya **Siap di-commit**.
6. Klik **Commit cutover** dan tunggu hingga status berubah menjadi **Sudah di-commit**.
7. Bila perlu, lakukan **Rollback cutover** selama periode masih terbuka.

---

## Akses & Izin

| Izin                      | Fungsi                                                                    |
| ------------------------- | ------------------------------------------------------------------------- |
| `data_migration`          | Membuka halaman, melihat daftar batch, baris staging, dan laporan dry-run |
| `data_migration.create`   | Membuat batch, mengubah pemetaan, staging, dan menjalankan dry-run        |
| `data_migration.commit`   | Melakukan commit cutover                                                  |
| `data_migration.rollback` | Melakukan rollback cutover                                                |

Semua endpoint membatasi data pada **perusahaan aktif**. Batch milik perusahaan lain tidak muncul di daftar dan
ditolak dengan 403 `company.scope_forbidden` bila diakses lewat URL. URL batch memakai ULID, bukan nomor urut.

---

## Menu & Navigasi

| Menu         | URL                        | Fungsi                                   |
| ------------ | -------------------------- | ---------------------------------------- |
| Migrasi Data | `/settings/data-migration` | Daftar batch dan wizard cutover terpandu |

Membuka batch menambahkan parameter `?batch=<ULID>` pada URL sehingga tautan dapat dibagikan ke rekan kerja yang
memiliki izin dan perusahaan aktif yang sama.

---

## Sistem Sumber & Jenis Data

| Sistem sumber                | Keterangan                                                     |
| ---------------------------- | -------------------------------------------------------------- |
| Accurate Online / Accurate 5 | Ekspor master, saldo awal, dan dokumen terbuka dari Accurate   |
| Mekari Jurnal                | Ekspor kontak, akun, dan saldo awal dari Mekari Jurnal         |
| Odoo 16-18                   | Ekspor standar partner, produk, akun, dan persediaan           |
| Excel / CSV standar          | Templat kolom baku untuk spreadsheet yang Anda siapkan sendiri |

| Jenis data                 | Kelompok    | Catatan                                                       |
| -------------------------- | ----------- | ------------------------------------------------------------- |
| Pelanggan, Pemasok, Produk | Data master | Di-commit per batch; tanpa dampak buku besar                  |
| Saldo awal buku besar      | Keuangan    | Satu baris per akun dan cabang (debit/kredit)                 |
| Faktur piutang terbuka     | Keuangan    | Satu dokumen per baris dengan sisa tagihan                    |
| Tagihan utang terbuka      | Keuangan    | Satu dokumen per baris dengan sisa tagihan                    |
| Persediaan awal            | Keuangan    | Per produk, gudang, jumlah, dan biaya satuan                  |
| Aset tetap                 | Keuangan    | Register aset dengan biaya perolehan dan akumulasi penyusutan |

Setiap preset mengenali judul kolom berbahasa Indonesia maupun Inggris. Kolom yang tidak dikenali tetap bisa
dipetakan manual pada langkah **Pemetaan**.

---

## Langkah 1: Unggah

1. Pilih **Sistem sumber** pada daftar pilihan tunggal.
2. Pilih **Data yang dimigrasikan**. Pratinjau menampilkan kolom yang dikenali dan field wajibnya.
3. Siapkan templat bila perlu:
    - **Sertakan baris ilustrasi** (switch, default nonaktif) menambahkan satu baris ilustrasi netral ke unduhan templat tunggal maupun paket ZIP. Matikan untuk berkas header saja.
    - Setelah jenis data dipilih, klik **Unduh CSV** atau **Unduh XLSX** untuk templat tunggal.
    - Klik **Unduh Paket ZIP (CSV)** atau **Unduh Paket ZIP (XLSX)** kapan saja, bahkan sebelum jenis data dipilih. Paket berisi delapan templat berurutan `01`–`08` beserta `README.txt`; impor `04-gl_opening_balances` sebelum `05`–`08`.
4. Buka panel **Referensi Cabang & Gudang** untuk melihat cabang dan gudang yang dapat diakses pada perusahaan aktif. Gunakan tombol salin untuk menyalin **ULID** atau **ID** cabang dan **kode gudang** ke `branch_code`/`warehouse_code`. Gudang tanpa kode ditandai **Kode belum diisi**.
5. Isi **Nama batch** (opsional) agar mudah dikenali di daftar.
6. Klik **Pilih spreadsheet**. Berkas diunggah per potongan ke server; progres terlihat selama pengunggahan.
7. Klik **Unggah dan lanjutkan**. Berkas diperiksa keamanannya (arsip berbahaya ditolak) dan judul kolom dibaca.

Baris pertama berkas wajib berisi judul kolom. Format `.xls` lama tidak diterima; simpan ulang sebagai XLSX atau CSV.

## Langkah 2: Pemetaan

Wizard memetakan judul kolom ke field tujuan secara otomatis. Untuk setiap field Anda dapat memilih kolom berkas
lain atau **Tidak dipetakan**. Field **Wajib** yang belum dipetakan menahan tombol staging.

- **Kembalikan ke pemetaan otomatis** memulihkan saran awal.
- Kolom berkas yang tidak terpakai ditampilkan agar tidak ada data yang terlewat.

## Langkah 3: Staging

Staging membaca berkas per 1.000 baris, menormalkan nilai, dan memvalidasi setiap baris. Rumus pada sel
(`=`, `+`, `-`, `@`) dinetralkan dan tidak pernah dievaluasi. Hasilnya:

| Indikator         | Arti                                                                        |
| ----------------- | --------------------------------------------------------------------------- |
| Total baris       | Seluruh baris data pada berkas                                              |
| Baris valid       | Lolos validasi dan siap direkonsiliasi                                      |
| Baris tidak valid | Memiliki kesalahan; ditampilkan per field pada tabel **Kesalahan validasi** |

Gunakan filter **Semua / Valid / Tidak valid** untuk menelusuri baris. Perbaiki berkas sumber, lalu pilih
**Ubah pemetaan dan staging ulang**: staging ulang menggantikan seluruh baris selama batch belum di-commit.

## Langkah 4: Dry-run

Dry-run mensimulasikan jurnal saldo awal tanpa menulis jurnal, faktur, tagihan, atau master apa pun.

- **Batch keuangan** direkonsiliasi sebagai satu set. Centang batch keuangan lain yang sudah di-staging agar
  saldo buku besar dan subledger (piutang, utang, persediaan, aset tetap) dinilai bersama.
- **Tanggal cutover** opsional. Kosongkan untuk memakai tanggal pada batch atau pada baris staging.
- **Batch master** divalidasi sendiri dan tidak memposting jurnal.

Laporan menampilkan total debit dan kredit, keseimbangan jurnal, tahun fiskal, akun penampung, serta tabel
**Rekonsiliasi per cabang**: debit, kredit, neto 39900, dan status tiap cabang. Angka rata kanan memakai digit
sama lebar agar mudah dibandingkan. **Rincian subledger** memuat pengalihan akun kontrol ke 39900 dan selisih
antara buku besar dengan subledger.

### Gerbang commit

| Syarat                                          | Alasan pemblokiran bila gagal                                |
| ----------------------------------------------- | ------------------------------------------------------------ |
| Tidak ada baris bermasalah                      | `batch_validation_failed`                                    |
| Tahun fiskal terbuka dan periode tidak terkunci | `fiscal_year_closed`, `period_locked`, `fiscal_year_missing` |
| Jurnal seimbang (Dr = Cr) di setiap cabang      | `unbalanced`, `unbalanced_branch`                            |
| 39900 bernilai 0,00 di setiap cabang            | `clearing_39900_nonzero`                                     |
| Saldo buku besar sama dengan subledger          | `subledger_tie_out_mismatch`                                 |
| Akun kontrol dan akun 39900 terkonfigurasi      | `control_account_missing`, `clearing_account_missing`        |

Selesaikan alasan pemblokiran, staging ulang berkas yang sudah diperbaiki, lalu jalankan dry-run lagi.

## Langkah 5: Commit

Commit hanya tersedia setelah dry-run berstatus **Siap di-commit** dan memerlukan izin `data_migration.commit`.

1. Klik **Commit cutover** lalu konfirmasi.
2. Server mengunci perusahaan, mengulang dry-run di dalam kunci, lalu memproses baris per 500 baris di latar belakang.
3. Halaman menampilkan progres baris yang sudah di-commit dan memperbarui status secara otomatis.
4. Setelah seluruh potongan selesai, server memverifikasi 39900 = 0,00 per cabang pada jurnal terposting lalu
   menandai batch **Sudah di-commit**.

Hanya satu commit atau rollback yang dapat berjalan untuk satu perusahaan pada waktu yang sama; permintaan lain
ditolak dengan 409 `data_migration.cutover_in_progress`. Bila satu potongan gagal, jurnal yang sempat terposting
dibalik otomatis dan batch berstatus **Gagal**; buat batch baru untuk mengulang.

## Rollback Dua Tingkat

Rollback tersedia untuk batch berstatus **Sudah di-commit** dan memerlukan izin `data_migration.rollback`.

| Tingkat                          | Yang terjadi                                                                                                                                                                                                                      |
| -------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Tingkat 1: pemeriksaan keamanan  | Ditolak (422) bila periode fiskal yang memuat jurnal saldo awal sudah ditutup, atau dokumen hasil cutover sudah memiliki pelunasan, pembayaran, mutasi stok, atau penyusutan                                                      |
| Tingkat 2: pembalikan kompensasi | Jurnal terposting **tidak pernah dihapus**: jurnal pembalik bertanggal sama diposting, faktur dan tagihan dibatalkan (void), mutasi stok dibalik, data master hasil migrasi dihapus bila belum dipakai (selain itu dinonaktifkan) |

Pilih cakupan **Semua batch yang di-commit bersamaan** atau **Batch ini saja**, centang pernyataan konfirmasi,
lalu klik **Rollback cutover**. Seluruh grup dibalik secara atomik dalam satu transaksi.

---

## Status Batch

| Status           | Arti                                             |
| ---------------- | ------------------------------------------------ |
| `draft`          | Berkas sudah diunggah; baris belum di-staging    |
| `staged`         | Baris sudah di-staging dan divalidasi            |
| `validated`      | Dry-run lolos; siap di-commit                    |
| `dry_run_failed` | Dry-run menemukan alasan pemblokiran             |
| `committing`     | Commit berjalan di latar belakang                |
| `committed`      | Commit selesai dan 39900 = 0,00 di setiap cabang |
| `rolled_back`    | Dibalik dengan jurnal kompensasi                 |
| `failed`         | Commit gagal dan sudah dikompensasi otomatis     |

Batch yang sudah `committing`, `committed`, atau `rolled_back` terkunci: pemetaan dan staging tidak dapat diubah.

---

## Templat Cutover, Paket ZIP, dan Referensi

- **Sertakan baris ilustrasi** (switch, default nonaktif): menambahkan satu baris ilustrasi netral ke unduhan templat tunggal maupun paket ZIP. Nilai `branch_code` pada baris ilustrasi sengaja kosong; ganti dengan referensi cabang nyata.
- **Templat tunggal**: tombol **Unduh CSV** dan **Unduh XLSX** muncul setelah jenis data dipilih. Header mengikuti preset sistem sumber.
- **Paket ZIP**: tombol **Unduh Paket ZIP (CSV)** dan **Unduh Paket ZIP (XLSX)** tersedia sebelum jenis data dipilih. Paket berisi delapan templat dengan urutan impor:
    1. `01-customers`
    2. `02-suppliers`
    3. `03-products`
    4. `04-gl_opening_balances`
    5. `05-open_ar_invoices`
    6. `06-open_ap_bills`
    7. `07-opening_inventory`
    8. `08-fixed_assets`

    Paket juga menyertakan `README.txt`. Impor `04-gl_opening_balances` sebelum `05`–`08`.

- **Referensi Cabang & Gudang**: panel lipat yang hanya memuat data saat dibuka, dibatasi pada cabang dan gudang yang dapat diakses di perusahaan aktif. Salin **ULID cabang** atau **ID cabang** untuk `branch_code` (wajib untuk entitas keuangan `04`–`08`, opsional untuk master `01`–`03`) dan **kode gudang** untuk `warehouse_code`. Gudang dengan kode kosong ditandai **Kode belum diisi**.

---

## Pesan Kesalahan Umum

| Kode                                          | HTTP | Penyebab dan tindakan                                                                 |
| --------------------------------------------- | ---- | ------------------------------------------------------------------------------------- |
| `data_migration.not_commit_ready`             | 422  | Dry-run belum lolos; buka langkah **Dry-run** dan selesaikan alasan pemblokiran       |
| `data_migration.commit_duplicate_documents`   | 422  | Nomor faktur atau tagihan sudah ada atau ganda; ganti nomor pada berkas sumber        |
| `data_migration.commit_requires_group`        | 422  | Batch keuangan wajib di-commit bersama lewat commit set, bukan per batch              |
| `data_migration.commit_invalid_status`        | 422  | Batch tidak berada pada status yang boleh di-commit                                   |
| `data_migration.rollback_period_closed`       | 422  | Periode fiskal jurnal saldo awal sudah ditutup; buka kembali periode sesuai kebijakan |
| `data_migration.rollback_downstream_activity` | 422  | Dokumen hasil cutover sudah dipakai transaksi lain                                    |
| `data_migration.cutover_in_progress`          | 409  | Cutover lain sedang berjalan; coba lagi setelah selesai                               |

Rincian lengkap kode galat ada di `docs/api-error-codes.md`.

---

## Data Demo

Seeder `DemoCutoverMigrationSeeder` bersifat **opsional** dan tidak dipanggil oleh `DatabaseSeeder`, sehingga data
demo bawaan tetap satu perusahaan. Jalankan manual:

```bash
./vendor/bin/sail artisan db:seed --class=DemoCutoverMigrationSeeder
```

Seeder membuat perusahaan sekunder **PT Sinar Mitra Lestari** (kode `SML`, cabang Kantor Pusat Cimahi dan Cabang
Sidoarjo) dan 12 batch yang mencakup seluruh tahap alur: draf, staging dengan baris tidak valid, dry-run diblokir,
siap di-commit, sudah di-commit (master, saldo awal buku besar, piutang, dan utang terbuka dengan 39900 = 0,00
di kedua cabang), di-rollback, dan gagal. Saldo buku besar perusahaan utama tidak berubah.

Untuk melihat data demo, pindahkan entitas aktif ke **PT Sinar Mitra Lestari** lewat pemilih entitas. Berkas sumber
batch demo disimpan di disk privat sehingga batch yang belum di-commit dapat di-staging ulang. Seed ulang aman
dilakukan: batch yang sudah ada dilanjutkan, bukan digandakan.

---

## Pertanyaan Umum (FAQ)

**Apakah saya bisa meng-commit saldo awal tanpa data piutang dan utang?**
Bisa, selama saldo akun kontrol piutang, utang, persediaan, dan aset tetap pada buku besar sama dengan subledger
yang ikut dalam set. Selisih apa pun membuat 39900 tidak nol dan commit ditolak.

**Mengapa dry-run harus diulang setelah staging ulang?**
Laporan dry-run adalah potret saat dijalankan. Staging ulang mengganti seluruh baris, sehingga laporan lama tidak
lagi berlaku.

**Dapatkah jurnal saldo awal dihapus langsung?**
Tidak. Jurnal terposting hanya dapat dibalik lewat rollback agar jejak audit tetap utuh.

**Di mana tanggal cutover ditentukan?**
Urutannya: tanggal yang Anda isi pada langkah dry-run, tanggal saldo (`opening_date`) pada baris staging, lalu tanggal hari ini.

Panduan terkait: [Tahun Fiskal](user-guide-fiscal-years.md), [Penutupan Periode](user-guide-period-closings.md),
[Bagan Akun](user-guide-accounts.md), dan [Multi-Entitas & Konsolidasi](user-guide-multi-entity-consolidation.md).
