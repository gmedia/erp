# Changelog

Semua perubahan penting pada produk ERP ini dicatat di berkas ini. Format mengikuti
[Keep a Changelog](https://keepachangelog.com/id-ID/1.1.0/) dan penomoran
[Semantic Versioning](https://semver.org/lang/id/). Status implementasi aktual per modul:
[docs/database/IMPLEMENTATION_STATUS.md](./docs/database/IMPLEMENTATION_STATUS.md).

## [Unreleased]

### Upgrade On-Premise: v1.8.0 → v1.9.0

Rilis `v1.9.0` menuntaskan migrasi URL publik ULID untuk **52 model legacy** ber-route API
(#817; rincian per gelombang di [docs/roadmap/v1.9-v2.0-roadmap.md](./docs/roadmap/v1.9-v2.0-roadmap.md) §3.1).
Seluruh migrasi tetap **aditif**: primary key `bigint` tidak berubah, sehingga foreign key, impor/ekspor,
laporan, dan payload integrasi tetap memakai `id` numerik. Hanya URL API/SPA yang beralih ke `ulid`.

1. **Backup** database dan `.env` sebelum upgrade, lalu jalankan migrasi seperti biasa:
   ```bash
   php artisan migrate --force
   ```
2. **Backfill kolom `ulid` pada tabel besar berjalan per chunk** (`PublicUlidColumn::CHUNK_SIZE = 1000`)
   dengan urutan aman: tambah kolom nullable → isi ULID per chunk berdasarkan PK (memakai `created_at`
   agar urutan waktu tetap) → unique index → `NOT NULL`. Tabel dengan jutaan baris tetap dapat diproses,
   tetapi tetap **jadwalkan maintenance window** karena langkah `ALTER TABLE` (unique index dan `NOT NULL`)
   mengunci tabel sebentar. Migrasi idempoten: aman diulang bila terputus, dan baris yang sudah ber-ULID
   tidak diubah.
3. **`notifications.target_url` dimigrasikan otomatis dan idempoten** oleh `NotificationTargetUrlUlidMigrator`
   (dipanggil dari migrasi): URL lama ber-`id` numerik untuk entitas terdaftar diubah ke URL ber-ULID,
   query string/hash dipertahankan, dan baris yang sudah ber-ULID atau menunjuk entitas terhapus dilewati.
4. **Fallback numerik masih aktif secara bawaan** pada `v1.9.0` (`ULID_NUMERIC_ROUTE_FALLBACK=true`,
   keputusan pemilik #817). URL berisi `id` numerik tetap dilayani selama 1–2 rilis sampai APK mobile
   ber-ULID dan banner pembaruan terpasang, dan setiap pemakaian dicatat ke log dengan pesan
   `ulid.numeric_route_fallback` (channel mengikuti `ULID_LOG_CHANNEL`, default `stack`). Pantau entri log
   tersebut untuk menemukan integrasi eksternal yang masih mengirim `id` numerik.
5. **Validasi mode ULID-only di staging** sebelum mematikan fallback: set `ULID_NUMERIC_ROUTE_FALLBACK=false`,
   jalankan ulang aplikasi, lalu pastikan seluruh integrasi, tautan notifikasi, dan APK lama sudah memakai
   ULID (URL numerik akan menghasilkan `404`). Setelah bersih, nilai yang sama dapat dipakai di produksi
   pada rilis berikutnya; default aplikasi tidak diubah pada `v1.9.0`.

## [1.8.0] - 2026-12-09

Rilis penutup Fase 1–4 (`92/92` PR). Produk tetap **on-premise dan multi-perusahaan**: tidak ada
nama brand, domain, atau tenant yang di-hardcode; identitas perusahaan dibaca dari `Setting`,
`config('app.name')`, atau `.env`.

### Added

Kapabilitas enterprise Fase 1–4:

- **Multi-Company & Konsolidasi Keuangan**: master perusahaan, pergantian entitas aktif yang aman untuk
  Octane, `PeriodClosing`/saldo akun per perusahaan, mata uang fungsional, dan engine konsolidasi.
- **Transaksi Intercompany & Aturan Eliminasi**: pencatatan transaksi antarperusahaan dan eliminasi saat konsolidasi.
- **Subscription Billing & Deferred Revenue**: penagihan berulang, pengakuan pendapatan ditangguhkan, serta metrik MRR/ARR.
- **Manufaktur**: BOM berversi, Production Order, dan MRP.
- **Proyek/PSA**: WBS, timesheet, dan profitabilitas proyek.
- **Outbound Webhooks** (tanda tangan HMAC-SHA256 + penjaga SSRF) dan **API Key ber-scope** (`/api/external/v1`).
- **Pajak & CoreTax**: ekspor XML/CSV CoreTax, PPh 21/23/4(2), dan PPN.
- **Sales Order-to-Cash**: SO, DO, faktur, retur, dan credit note dengan penomoran dokumen.
- **Multi-Currency & Revaluasi FX**: kurs komersial (PSAK 10) dan kurs pajak (KMK) bertanggal efektif.
- **Treasury**: proyeksi arus kas, uang muka, klaim biaya, dan kas kecil.
- **WMS**: Lot/Serial dan Landed Cost.
- **HRM**: cuti, lembur, dan payroll.
- **CRM**, **Asisten AI** (tool terisolasi per perusahaan/cabang), dan **Unggah Berkas Chunk** lewat backend.
- **URL publik ULID**: seluruh entitas Fase 1.5–4 (74 model memakai `HasPublicUlid`) memakai `ulid` sebagai route key.

Data demo & rilis:

- Seeder demo realistis dan idempoten untuk seluruh stage workflow Fase 1–4.
- `ExchangeRateDemoSeeder`: Kantor Pusat (cabang pertama) kini juga memiliki kurs komersial dan KMK aktif
  (SGD, EUR, JPY) sehingga user non-admin di Kantor Pusat melihat kurs pada halaman Kurs Tukar.
- Versi aplikasi Android diselaraskan: `versionCode 8` dan `versionName "1.8.0"` pada `android/app/build.gradle`.
  Build per perusahaan tetap menimpa nilai ini lewat `MOBILE_VERSION_NAME`/`MOBILE_VERSION_CODE`
  (lihat [docs/mobile-multi-company-build.md](./docs/mobile-multi-company-build.md)).

### Security

Pengerasan `v1.8.0`:

- Penegakan scope multi-perusahaan dan cabang (`ResolvesBranchScope`, `EmployeeSalaryComponent`, controller Fase 1–3,
  dan 16 tool Asisten AI).
- Unggah chunk: allowlist ekstensi dan validator SVG ketat.
- Perbaikan XSS DOM pada cetak QR aset.
- Berkas ekspor CoreTax disimpan pada disk privat; password SMTP dimasking pada respons pengaturan.
- Pipeline: allowlist action, guard, dan field.
- Delegasi approval terisolasi; pemisahan tugas (SoD) pada Cuti/Lembur; pembatasan pembatalan di ESS.
- Asisten AI: penjaga SSRF dan pencegahan eksfiltrasi API key.
- Kolom tersembunyi 2FA Fortify dan penjaga ZIP-bomb pada impor XLSX.

### Performance

- Laravel Octane (Swoole): 6/6 shard E2E terverifikasi hijau.
- Penghapusan N+1 query pada Purchase Order, Journal Entry, Employee/Overtime, dan Sales Quotation.
- Optimasi test dengan trait `RefreshDatabaseSeededOnce` (seed sekali per proses).

### Upgrade On-Premise: v1.5.0 → v1.8.0

Seluruh migrasi bersifat aditif. Jalankan berurutan dan hentikan bila ada langkah yang gagal.
Prosedur backup dan rollback lengkap: [docs/roadmap/phase-1-rollout-and-operations.md](./docs/roadmap/phase-1-rollout-and-operations.md) §2.

1. **Backup** sebelum menyentuh apa pun: dump database MariaDB dan salinan `.env` (simpan di luar direktori aplikasi).
   ```bash
   mysqldump --single-transaction <db> > backup-pra-1.8.0.sql
   cp -p .env backup-pra-1.8.0.env
   ```
2. **Tarik kode/image rilis `v1.8.0`** (git tag atau pull image deploy), lalu pasang dependensi/aset sesuai
   [docs/deployment.md](./docs/deployment.md).
3. **Migrasi skema**:
   ```bash
   php artisan migrate --force
   ```
4. **Seeder master produksi** (hanya seeder master/statutori yang idempoten dan aman diulang; **jangan** menjalankan
   `db:seed` penuh atau `migrate:fresh` di produksi karena itu memuat data demo). `PermissionSeeder` wajib dijalankan
   **sebelum** `MenuSeeder` (sesuai `DatabaseSeeder`) agar menu baru Fase 1–4 tersinkronisasi dengan izinnya dan
   tidak terbuka ke pengguna tanpa izin. Jalankan hanya seeder untuk modul yang diaktifkan:
   ```bash
   php artisan db:seed --class=PermissionSeeder --force
   php artisan db:seed --class=MenuSeeder --force
   php artisan db:seed --class=CurrencySeeder --force
   php artisan db:seed --class=TaxRuleSeeder --force
   php artisan db:seed --class=CoretaxExportTemplateSeeder --force
   php artisan db:seed --class=LeaveTypeSeeder --force
   php artisan db:seed --class=OvertimeRateConfigSeeder --force
   php artisan db:seed --class=Pph21TerSeeder --force
   php artisan db:seed --class=BpjsRateSeeder --force
   php artisan db:seed --class=PayrollComponentSeeder --force
   php artisan db:seed --class=ExpenseCategorySeeder --force
   php artisan db:seed --class=CrmPipelineSeeder --force
   ```
   **Jangan menjalankan `CoaSeeder` di produksi**: seeder tersebut membuat tahun fiskal dan COA demo, memposting jurnal
   modal awal demo, dan menimpa setting akun. Akun GL baru Fase 1–4 dikonfigurasi administrator melalui
   **Pengaturan Admin > Akuntansi** (lihat
   [docs/upgrade-asset-disposal-journal.md](./docs/upgrade-asset-disposal-journal.md) dan
   [docs/upgrade-inventory-average-cost-in-transit.md](./docs/upgrade-inventory-average-cost-in-transit.md)).
5. **Bersihkan cache**: `php artisan optimize:clear` (lalu restart worker queue dan Octane agar memuat kode baru).
6. **Verifikasi**: `php artisan system-health:run` (wrapper terjadwal aplikasi yang juga mengirim notifikasi transisi status), lalu buka `/system-health` dan pastikan semua pemeriksaan hijau.
7. **Catatan penyimpanan berkas**:
   - Batch ekspor CoreTax menyimpan nama disk pada kolom `storage_disk`; unduhan selalu membaca disk milik batch,
     sehingga batch lama tetap terunduh. Bila memindahkan ekspor ke disk privat, salin berkas ke disk tujuan lalu
     perbarui `storage_disk` batch terkait (atau terbitkan ulang batch).
   - Gunakan bucket object storage **privat** untuk dokumen dan arsip backup; jangan memberi akses anonymous download
     pada bucket yang menyimpan dokumen pengguna, ekspor pajak, atau cadangan.
   - Pada beberapa replika tanpa volume bersama, set `EXPORT_DISK=s3` agar berkas ekspor tidak hilang.

### Known Roadmap (v1.9.0)

- Issue #817 menginventarisasi **52 model legacy** yang masih memiliki route API ber-PK numerik. Migrasi URL
  ber-ULID untuk model-model tersebut dijadwalkan bertahap pada `v1.9.0` (backfill kolom `ulid` per chunk,
  route key, frontend, dan kompatibilitas tautan lama). Seluruh model baru Fase 1.5–4 sudah memakai `HasPublicUlid`.
