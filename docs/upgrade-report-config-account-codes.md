# Catatan Upgrade: Pemetaan account_codes pada Konfigurasi Laporan (v1.2.1)

Dokumen ini untuk administrator dan tim yang mengoperasikan ERP setelah pembaruan
pemetaan akun pada Konfigurasi Laporan (Refs #647, rilis v1.2.1).

## Ringkasan Perubahan

Rilis v1.2.0 menambahkan kolom `account_codes` pada tabel `report_sections` agar section
laporan keuangan bisa memetakan kode akun secara eksplisit. Masalahnya, migrasi v1.2.0
menjalankan `ReportConfigurationSeeder::run()` pada instalasi yang sudah punya data.
`run()` menghapus section yang kodenya tidak ada di daftar bawaan dan menimpa nama/formula
section bawaan. Akibatnya perusahaan yang pernah menyesuaikan Konfigurasi Laporan
kehilangan section kustom dan perubahannya.

Mulai v1.2.1 migrasi yang sama (`add_account_codes_to_report_sections_table`) memakai jalur
upgrade terpisah, `ReportConfigurationSeeder::syncForUpgrade()`, yang **tidak pernah**
menghapus section dan **tidak menimpa** section bawaan yang sudah diubah pengguna.

## Perilaku Migrasi Aman (v1.2.1)

Saat migrasi dijalankan pada instalasi yang sudah berisi `report_configurations`, untuk
setiap section bawaan:

- **Masih sama persis dengan default v1.1.1** — diperbarui ke definisi baru, termasuk
  `account_codes`. Pembandingan memakai baseline v1.1.1 (nama, urutan, tipe section,
  filter tipe/sub-tipe akun, formula, sign, parent, dan status aktif).
- **Sudah diubah pengguna** — tidak ditimpa. Kolom `account_codes` hanya diisi bila masih
  `null`; perubahan nama/formula/urutan pengguna dipertahankan. Setiap section seperti ini
  dicatat ke log sebagai peringatan (lihat bagian berikut).
- **Belum ada** — ditambahkan dengan definisi bawaan baru.
- **Section kustom** (kode tidak dikenal) — tidak disentuh sama sekali.

`db:seed` biasa (instalasi baru/data demo) tetap melakukan sinkronisasi penuh, termasuk
menghapus kode tak dikenal, karena jalurnya berbeda (`run()` vs `syncForUpgrade()`).
Migrasi hanya memakai jalur upgrade dan idempoten lewat `Schema::hasColumn`.

## Cara Membaca Log::warning

Setiap section bawaan yang terdeteksi sudah diubah pengguna menghasilkan satu baris
peringatan di `storage/logs/laravel.log`, contohnya:

```
Konfigurasi Laporan [balance_sheet]: section [total_assets] sudah diubah pengguna,
definisi bawaan tidak ditimpa. Sesuaikan kartu ringkasan laporan secara manual.
```

Arti tiap bagian:

- `[balance_sheet]` — kode konfigurasi laporan (`balance_sheet`, `income_statement`,
  `cash_flow`, atau `trial_balance`).
- `[total_assets]` — kode section yang dilewati.
- Bila hanya ingin memastikan kartu ringkasan (TOTAL ASET, TOTAL KEWAJIBAN, LABA BERSIH)
  tampil benar, buka menu **Konfigurasi Laporan** untuk laporan terkait, lalu sesuaikan
  filter/formula section tersebut secara manual.

Peringatan ini **tidak** berarti data rusak; artinya perubahan pengguna sengaja
dipertahankan dan admin perlu meninjau section tersebut.

## Bila Sudah Menjalankan v1.2.0 dengan Section Kustom

Instalasi yang sempat menjalankan migrasi v1.2.0 dan memiliki section kustom perlu
memulihkan data dari backup karena v1.2.0 sudah menghapus/menimpa section tersebut. Migrasi
v1.2.1 tidak bisa mengembalikan data yang sudah hilang; ia hanya mencegah kehilangan baru.

Langkah konkret (tanpa menyebut alamat server tertentu):

1. Hentikan akses tulis ke aplikasi (masuk maintenance atau hentikan antrean/worker) agar
   tidak ada perubahan konfigurasi selama pemulihan.
2. Ambil backup penuh terkini sebagai pengaman sebelum memulihkan:
   `mysqldump`/`mariadb-dump` (atau snapshot penyedia basis data) untuk seluruh basis data.
3. Pulihkan **hanya** tabel `report_configurations` dan `report_sections` dari backup yang
   dibuat **sebelum** upgrade v1.2.0. Contoh dengan dump terpisah:
   ```
   mariadb-dump --single-transaction --no-create-info \
     <db> report_configurations report_sections > /tmp/report-config-backup.sql
   # saat memulihkan:
   mariadb <db> < /tmp/report-config-backup.sql
   ```
   Bila backup berupa dump penuh, ekstrak dulu kedua tabel tersebut, atau pulihkan ke basis
   data sementara lalu salin kedua tabel ke basis data produksi.
4. Pastikan migrasi v1.2.0 tercatat sudah berjalan, lalu jalankan ulang migrasi v1.2.1.
   Karena migrasi v1.2.0 sudah tercatat di tabel `migrations`, cara termudah adalah
   menghapus baris migrasi `2026_11_28_000000_add_account_codes_to_report_sections_table`
   dari tabel `migrations`, lalu jalankan `php artisan migrate` pada rilis v1.2.1. Migrasi
   akan menambahkan kolom `account_codes` bila belum ada dan menjalankan jalur upgrade yang
   aman.
5. Tinjau `storage/logs/laravel.log` untuk baris `Konfigurasi Laporan [...]` dan sesuaikan
   section yang dilaporkan bila perlu.
6. Buka kembali aplikasi, lalu bandingkan kartu ringkasan Neraca dan Laba Rugi dengan angka
   sebelum upgrade.

> Jika tidak ada backup sebelum v1.2.0, section kustom tidak dapat dipulihkan otomatis.
> Buat ulang section tersebut lewat menu Konfigurasi Laporan, lalu simpan definisi barunya
> di luar aplikasi agar bisa dipulihkan di masa depan.

## Verifikasi

- `tests/Feature/ReportConfigurations/ReportConfigurationUpgradeTest.php` (grup
  `report-configurations`): section kustom bertahan, section bawaan yang diubah tidak
  ditimpa dan `account_codes` terisi bila `null`, section bawaan yang tidak diubah
  diperbarui, section bawaan yang hilang ditambahkan, dan `run()` tetap sinkron penuh untuk
  instalasi baru.
- Test laporan keuangan yang ada (Neraca, Laba Rugi, Perbandingan, ringkasan) tetap hijau.
- Kartu ringkasan pada data seed tidak berubah dibanding v1.2.0: TOTAL ASET
  Rp 1.832.735.249, TOTAL KEWAJIBAN Rp 182.609.750, LABA BERSIH Rp 271.932.167.
