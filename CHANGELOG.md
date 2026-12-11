# Changelog

Semua perubahan penting pada produk ERP ini dicatat di berkas ini. Format mengikuti
[Keep a Changelog](https://keepachangelog.com/id-ID/1.1.0/) dan penomoran
[Semantic Versioning](https://semver.org/lang/id/). Status implementasi aktual per modul:
[docs/database/IMPLEMENTATION_STATUS.md](./docs/database/IMPLEMENTATION_STATUS.md).

## [Unreleased]

### Added — Track Pascabiruprint `v1.9.0` (in progress)

Seluruh track berikut sudah ter-merge ke `main @ b7dedd6e` (2026-12-11). Migrasi tetap aditif: primary key
`bigint`, foreign key, impor/ekspor, dan kontrak API lama tidak berubah.

- **Business Health Check & Executive Board PDF** (`BHC-PR1..7`, `7/7` cakupan dalam `6` PR; #1198, #1205, #1214,
  #1220, #1226 [menggabungkan `BHC-PR5` zero-PII AI enricher + `BHC-PR6` API/PDF], #1230): 6 dimensi/24 indikator,
  profil industri, rekomendasi prioritas, dan ekspor PDF direksi. Dompdf dikunci `isRemoteEnabled=false`,
  `isPhpEnabled=false`, serta `chroot=base_path('public')`; logo dibaca dari penyimpanan merek lalu disisipkan
  sebagai data URI.
- **Payment Gateway opsional** (`T5B-PG-PR1..7`, `7/7` PR; #1199, #1204, #1207, #1209, #1213, #1218, #1228):
  adapter Xendit dan Duitku (`is_active=false` bawaan, terisolasi dari inti), VA/QRIS, webhook bertanda tangan,
  serta MDR `52210` melalui kliring dua-tahap `11130`. Instalasi yang tidak mengaktifkan adapter tidak berubah
  perilakunya.
- **Track 5A — migrasi URL publik ULID 52 model legacy** (`T5A-PR1..12`, `12/12` slot blueprint dalam `15` PR:
  #1197, #1221, #1233, #1235, #1237, #1239, #1240, #1243, #1245, #1247, #1266, #1279, #1280, #1298, #1306 — Wave 1
  dipecah 4 PR `#1221, #1233, #1235, #1237`, Wave 4 dipecah 3 PR `#1279, #1280, #1298`, ditambah PR fix uji
  #1266): seluruh model legacy ber-route API kini memakai `ulid` sebagai route key;
  `All52LegacyModelsPublicUlidAuditTest` menjaga tidak ada `${id}` pada path URL. Total model ber-`HasPublicUlid`
  naik `73 → 138`; fallback numerik tetap aktif secara bawaan sampai APK lama dimigrasikan.
- **Track 5D — HA, read-replica, dual-bucket MinIO, multi-node Octane, ISO 27001 & DR teruji**
  (`T5D-PR1..6`, `6/6` item blueprint dalam `7` PR; #1201, #1216, #1287, #1288, #1289, #1290, #1291 — `T5D-PR3`
  dipecah menjadi #1201 isolasi bucket MinIO + #1216 cutover aset merek): blueprint HA multi-node + scheduler
  singleton, replika baca, isolasi bucket publik/privat, E2E Octane multi-node, pemetaan kontrol
  ISO/IEC 27001:2022, serta runbook DR teruji dengan retensi fiskal `10` tahun.
- **Track 6C — POS ritel native** (`T6C-POS-PR1..14`, `14/14` cakupan dalam `13` PR; #1249, #1251, #1253, #1254,
  #1257, #1258, #1264 [menggabungkan `T6C-POS-PR7+PR8`], #1267, #1269, #1272, #1273, #1274, #1275): backend
  `/api/pos/v1`, sesi terminal/shift, order, pembayaran, refund dengan SoD, kas laci, 10 tabel POS,
  `pos_stock_variances` + kliring selisih stok `21160`, integrasi pajak Digunggung dan B2B CoreTax, serta layar
  back-office dan E2E. Klien Flutter POS *white-label* dipelihara sebagai fork terpisah `gmedia/erp-pos-client`
  (PR #1–#6).
- **Track 5B — portal & bank H2H (sebagian)** (`T5B-PR1` #1297, `T5B-PR10` #1313): identitas portal
  pelanggan/pemasok terpisah dari `User` internal (selalu terkunci `company_id` + pihak), dan batch ekspor
  instruksi pembayaran AP ke bank dengan maker-checker, checksum SHA-256, serta berkas pada disk privat. Sisa PR
  portal/bank/PJAP masih dalam antrean merge.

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
6. **Modul baru pascabiruprint (opsional)**: jalankan `php artisan migrate --force` (seluruh 17 tabel baru
   bersifat aditif), lalu jalankan `PermissionSeeder` dan `MenuSeeder` agar izin/menu Business Health Check
   dan POS tersinkronisasi. Adapter payment gateway **nonaktif secara bawaan**; aktifkan hanya setelah
   kredensial sandbox diuji dan rekonsiliasi akun `11130`/`52210` diverifikasi. Tidak perlu menjalankan
   `CoaSeeder` di produksi.

### Known Roadmap (v1.9.0)

- Issue #817 (**52 model legacy**) **selesai** pada Track 5A (`T5A-PR1..12`, `12/12` slot dalam `15` PR): seluruh
  model ber-route API kini memakai `ulid`. Fallback numerik tetap aktif secara bawaan
  (`ULID_NUMERIC_ROUTE_FALLBACK=true`) sampai APK mobile ber-ULID terpasang. Sisa pekerjaan `v1.9.0` berada
  pada Track 5B (portal/bank/PJAP) dan Track 5C.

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
