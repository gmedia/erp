# Changelog

Semua perubahan penting pada produk ERP ini dicatat di berkas ini. Format mengikuti
[Keep a Changelog](https://keepachangelog.com/id-ID/1.1.0/) dan penomoran
[Semantic Versioning](https://semver.org/lang/id/). Status implementasi aktual per modul:
[docs/database/IMPLEMENTATION_STATUS.md](./docs/database/IMPLEMENTATION_STATUS.md).

## [Unreleased]

## [3.11.0] - 2027-01-02

Rilis minor `v3.11.0` memuat `5` PR sejak `v3.10.3`: dokumen berulang AR/AP terpadu — Faktur Pelanggan dan Tagihan Pemasok ([#2356](https://github.com/gmedia/erp/pull/2356)), pengisian ulang draf PR/RFQ dari peramalan permintaan secara opt-in ([#2359](https://github.com/gmedia/erp/pull/2359)), Budget Control Phase 2 berupa revisi anggaran beraudit dan peringatan ambang 80/90/100% ([#2360](https://github.com/gmedia/erp/pull/2360)), aturan routing auto-assignment dan eskalasi SLA tiket dukungan ([#2365](https://github.com/gmedia/erp/pull/2365)), serta perbaikan deterministik tanggal pajak pada test faktur pajak ([#2364](https://github.com/gmedia/erp/pull/2364)).

**`7` migrasi aditif baru** (`429` → `436`), `9` tabel baru (`329` → `338`), `11` izin baru (`674` → `685`), `1` menu baru (`218` → `219` setelah `MenuSeeder`), `1` panduan baru (`107` → `108`), dan `0` variabel lingkungan wajib baru. Tidak ada seeder izin wajib; baris izin baru sudah dibuat oleh migrasi (tidak diberikan otomatis), sedangkan pada deployment yang sudah ada `php artisan db:seed --class=MenuSeeder --force` wajib dijalankan agar menu sidebar **Recurring Documents** (`recurring_documents`) terdaftar (`218` → `219`, idempoten). Bundel web berubah sehingga pengguna Android memerlukan APK `versionCode 39` untuk tampilan baru; APK `29`–`38` tetap kompatibel. Rollback ke image `v3.10.3` aman sebagai rollback image saja; seluruh migrasi aditif sehingga tabel/kolom/izin/menu baru tetap tersimpan dan diabaikan kode lama. Ikuti [docs/upgrade/v3.10.3-to-v3.11.0.md](./docs/upgrade/v3.10.3-to-v3.11.0.md). Issue rilis: [#2366](https://github.com/gmedia/erp/issues/2366).

Baseline empiris `main @ 6972d1148` (`5` commit squash, `143` berkas, `+19239 / -158` sejak tag `v3.10.3` sebelum perubahan versi rilis): `174` berkas route API (`+1`), `323` model tingkat atas (`+9`; `337` berkas termasuk `14` trait), `235` kelas ber-ULID (`+7`; `236` berkas termasuk trait), `341` controller (`+5`), `436` migrasi (`+7`), `161` seeder (`+3`), `196` factory (`+3`), `1.337` berkas test Pest (`+4`; `1.345` berkas PHP; `10` shard), `45` berkas unit test frontend (`+0`; `391` test lulus), `364` spec Playwright web aktif CI (`+0`; `366` total; `175` direktori aktif dari `176`; `7` shard time-balanced), `250` halaman React `*.tsx` (`+1`; `261` berkas total), `108` panduan pengguna (`+1`), `76` berkas layanan & `26` tool Asisten AI, `6` contoh resmi DJP untuk Coretax, dan `3` skenario `k6`. Angka `v3.11.0` diverifikasi dari repositori: `219` entri menu (`+1` drop-in), `685` izin (`+11` dari `3` migrasi izin), `338` tabel (`+9` `CREATE TABLE`), `436` baris migrasi (`+7` berkas), `6` paket izin bawaan. Drill upgrade rolling terisolasi `v3.10.3` → `v3.11.0` (`6972d1148`, database `erp_drill_tmp`, sudah dibersihkan) **PASS**: migrasi `429` → `436` (`+7`), rollback `-7` → `429`, terapkan ulang → `436`, `migrate --force` kedua → `Nothing to migrate.`; tabel `329` → `338` (`+9`), rollback → `329`, terapkan ulang → `338`; izin `674` → `685` (`+11`), rollback → `674`, terapkan ulang → `685`, `PermissionSeeder` dua kali → `685` → `685`; menu `218` → `218` setelah migrasi saja → `219` setelah `MenuSeeder` (`+1` `recurring_documents`), `MenuSeeder` kedua → `219` (idempoten); COA 2026 `1` versi / `82` akun dan COA 2027 `1` versi / `83` akun tidak berubah di semua langkah; objek baru `9/9` tabel, `4/4` kolom aditif (`budgets.revision_number`, `support_tickets.escalation_level`, `escalated_at`, `assignment_rule_id`), `2/2` indeks (`dfrr_company_idempotency_unique`, `rd_status_next_run_idx`); `DemoRecurringDocumentsSeeder` `0` → `5/5/0` → `5/5/0` (idempoten). Audit dependensi tidak berubah dari `v3.10.3`: `composer audit --locked` `0` advisory; `npm audit --omit=dev --audit-level=high` exit `0` (`2` temuan moderate via `glob`/`rimraf`; `0` high, `0` low); `npm audit` penuh `8` temuan (`4` high dev-only pada rantai `@capacitor/assets`/`domutils`, `4` moderate, `0` low). Mini-audit fitur (`P1-1`/`P1-2`/`P2-1`/`P2-2`/`P3`, `P2-3`, `P1-3`/`P2-4`, `P2-5`/`P2-6`/`P2-7`/`P3`) dan temuan SonarCloud ditutup; Quality Gate SonarCloud lulus untuk keempat PR fitur.

### Added

- **Dokumen berulang AR/AP — Faktur Pelanggan & Tagihan Pemasok** ([#2356](https://github.com/gmedia/erp/pull/2356), issue [#2353](https://github.com/gmedia/erp/issues/2353)): modul **Recurring Documents** (`/recurring-documents`) dengan template bersama untuk `customer_invoice` (AR) dan `supplier_bill` (AP), baris item + aturan pajak, mode `draft` (bawaan) atau `auto_post` yang memakai action posting yang sudah ada, jadwal frekuensi/interval/tanggal mulai/tanggal berakhir/`max_occurrences`, tombol **Pause**/**Resume**/**Run Now**, dan riwayat eksekusi. Migrasi `2027_07_01_000100` membuat tabel `recurring_documents`, `recurring_document_lines`, `recurring_document_runs` (ULID, `restrictOnDelete()` pada FK finansial/tenant, unique `(recurring_document_id, scheduled_date)` + `idempotency_key`); migrasi `2027_07_01_000200` membuat izin `recurring_document` + `.create`/`.edit`/`.delete`/`.run` (5). Scheduler `recurring-documents:run` harian 01:45 `withoutOverlapping()`. API `routes/api/recurring-documents.php` (ULID-only), menu drop-in `recurring-documents` (ikon `CalendarSync`), drop-in permission, seeder demo realistis, panduan [docs/user-guide-recurring-documents.md](./docs/user-guide-recurring-documents.md), dan kode galat `recurring_document.*`. Eksekusi mengunci baris, menghitung ulang snapshot pajak saat tanggal jadwal, mencatat run `failed` dengan savepoint rollback saat posting gagal, dan maju bulan tanpa overflow.
- **Pengisian ulang draf PR/RFQ dari peramalan permintaan (opt-in)** ([#2359](https://github.com/gmedia/erp/pull/2359), issue [#2355](https://github.com/gmedia/erp/issues/2355)): `POST`/`GET /api/reports/demand-forecast/replenishments` membuat **draf** `PurchaseRequest` atau **draf** `PurchaseRfq` dari baris saran reorder terpilih (tidak pernah menyetujui atau membuat PO otomatis), dengan kunci idempoten per perusahaan, riwayat run, validasi cabang/gudang/produk/pemasok, dan tautan dokumen ber-ULID. Migrasi `2027_07_02_000100` membuat tabel `demand_forecast_replenishment_runs`. Perintah CLI opt-in `demand-forecast:generate-draft-replenishments` (`--company`, `--branch`, `--target`, opsional `--warehouse`/`--days`/`--min-qty`/`--dry-run`) **tidak** dijadwalkan otomatis; memakai izin yang sudah ada (`stock_monitor` + `purchase_request.create`/`purchase_rfq.create`). UI laporan peramalan memperoleh pemilihan baris dan dialog **Buat Dokumen Draf**; panduan [docs/user-guide-demand-forecast.md](./docs/user-guide-demand-forecast.md) diperbarui.
- **Budget Control Phase 2 — revisi anggaran & peringatan ambang 80/90/100%** ([#2360](https://github.com/gmedia/erp/pull/2360), issue [#2357](https://github.com/gmedia/erp/issues/2357)): revisi anggaran beraudit (`draft` → `approved`/`rejected`) dengan snapshot before/after baris, penerapan atomik ke `budget_lines` + `budgets.total_amount`/`revision_number` saat disetujui, penolakan tanpa mengubah anggaran, dan penghapusan khusus draf. Peringatan ambang idempoten 80%/90%/100% dihitung melalui `BudgetCommitmentChecker::evaluateBudget()`, dengan acknowledge API/UI dan notifikasi database `budget.threshold_alert`. Migrasi `2027_07_03_000100` menambah `budgets.revision_number` serta tabel `budget_revisions`, `budget_revision_lines`, `budget_threshold_alerts`; migrasi `2027_07_03_000200` menambah izin `budget.revise`, `budget.approve_revision`, `budget.view_alerts`, `budget.acknowledge_alert` (4). Perintah `budgets:check-thresholds` harian 05:00 `withoutOverlapping()`; panel **Revisions & Alerts** di halaman `/budgets`; kode galat `budget.revision_*`/`budget.alert_already_acknowledged`.
- **Aturan routing auto-assignment & eskalasi SLA tiket dukungan** ([#2365](https://github.com/gmedia/erp/pull/2365), issue [#2361](https://github.com/gmedia/erp/issues/2361)): aturan auto-assignment berprioritas berbasis `(company, branch, category, priority)` dengan fallback wildcard, `sort_order`, dan pengecekan kelayakan penerima; penugasan otomatis saat tiket internal/portal dibuat tanpa assignee manual. Eskalasi SLA (`warning` ≥80% waktu SLA, `breach` pada/lewat tenggat) menaikkan prioritas satu tingkat, mencatat `escalation_level`/`escalated_at`, dan mengirim notifikasi database `support_ticket.sla_escalated` ke target eskalasi/assignee; idempoten dengan kunci `{company_id}:{ticket_id}:{sla_type}:{level}`. Migrasi `2027_07_04_000100` membuat `support_ticket_assignment_rules`, `support_ticket_escalations`, dan kolom aditif `support_tickets.assignment_rule_id`/`escalation_level`/`escalated_at`; migrasi `2027_07_04_000200` menambah izin `support_ticket.manage_routing`, `support_ticket.view_escalations` (2). Perintah `support-tickets:escalate-sla` tiap 15 menit `withoutOverlapping()`; endpoint `/api/support-tickets/assignment-rules` (ULID) dan `/api/support-tickets/escalations`; tab **Routing Rules** dan **Escalations** di `/support-tickets`; kode galat `support_ticket.routing_rule_in_use` dan `support_ticket.has_escalations`.

### Changed

- **Scheduler dan notifikasi**: `recurring-documents:run` (harian 01:45), `budgets:check-thresholds` (harian 05:00), dan `support-tickets:escalate-sla` (setiap 15 menit) terdaftar di `routes/console.php` dengan `withoutOverlapping()`; event notifikasi database `budget.threshold_alert` dan `support_ticket.sla_escalated` ditambahkan di `config/notifications.php`. `demand-forecast:generate-draft-replenishments` tetap opt-in dan tidak dijadwalkan.

### Fixed

- **Mini-audit Recurring Documents (P1-1/P1-2/P2-1/P2-2/P3)** ([#2356](https://github.com/gmedia/erp/pull/2356)): isolasi perusahaan/cabang pada rujukan pelanggan/pemasok/produk/akun/aturan pajak, konkurensi eksekusi (row lock, savepoint, idempotensi per tanggal jadwal), validasi aturan pajak (arah dokumen dan persetujuan U6), larangan hapus template yang sudah memiliki riwayat run, serta indeks komposit status/`next_run_date`/perusahaan.
- **Mini-audit Demand Forecast (P2-3 & Sonar)** ([#2359](https://github.com/gmedia/erp/pull/2359)): endpoint `POST` pengisian ulang kini digerbangi middleware izin tulis target (`purchase_request.create`/`purchase_rfq.create`), kunci idempotensi dibatasi per `company_id` (unique `company_id` + `idempotency_key`), klien memakai `crypto.randomUUID()`, dan test kasus tepi ditambah.
- **Mini-audit Budget Control Phase 2 (P1-3/P2-4)** ([#2360](https://github.com/gmedia/erp/pull/2360)): persetujuan revisi usang ditolak `409 budget.revision_stale` dengan penguncian baris, evaluasi peringatan ambang dibatch per 100 anggaran dan pengecekan kunci idempotensi per 1000 kunci, serta penyesuaian hitungan kunci locale `budget_api` pada test.
- **Mini-audit Support Tickets (P2-5/P2-6/P2-7/P3 & Sonar)** ([#2365](https://github.com/gmedia/erp/pull/2365)): kelayakan penerima routing memeriksa keanggotaan perusahaan/cabang, riwayat eskalasi dipertahankan (hapus tiket dengan eskalasi ditolak `422 support_ticket.has_escalations`), scheduler dieksekusi bertahap, dan duplikasi kode routing/eskalasi direfaktor untuk gerbang Sonar.
- **Tanggal pajak deterministik pada test siklus faktur pajak** ([#2364](https://github.com/gmedia/erp/pull/2364), issue [#2363](https://github.com/gmedia/erp/issues/2363)): `TaxInvoiceLifecycleTest` mem-pin `tax_date` ke `2026-03-15` beserta `tax_period_month`/`tax_period_year` pada 4 pembuatan `TaxInvoice::factory()` agar tidak gagal ketika kalender berjalan di 2027 sementara test hanya menyiapkan tahun fiskal 2026; tanpa perubahan kode produksi.

### Tests

- `4` berkas test Pest baru (`RecurringDocumentTest`, `DemandForecastReplenishmentTest`, `BudgetRevisionAndAlertTest`, `SupportTicketRoutingAndEscalationTest`) dan pembaruan guard `PayloadReferenceCompanyScopeTest`/`BudgetAccountJournalEntryMessagesLocaleTest`, sehingga berkas test Pest menjadi `1.337` (`+4`; `1.345` berkas PHP; `10` shard). `45` berkas unit test frontend (`391` test lulus) dan `364` spec Playwright web aktif CI (`366` total) tidak berubah.

## [3.10.3] - 2027-01-02

Rilis patch `v3.10.3` memuat `4` PR sejak `v3.10.2`: `47` label aksesibel `AsyncSelect` di `28` berkas dan `8` invalidasi hapus ter-scope ([#2348](https://github.com/gmedia/erp/pull/2348)), pewarisan snapshot aturan pajak PO pada tagihan portal vendor ([#2350](https://github.com/gmedia/erp/pull/2350)), patch advisory npm aman beserta refresh shard Pest dan pembaruan analisis kompetitif `v3.10.2` ([#2352](https://github.com/gmedia/erp/pull/2352)), serta `4` alur E2E UI mendalam Wave 1–4 beserta perbaikan snapshot DPP PO dan UI tiket dukungan portal/kupon promosi ([#2354](https://github.com/gmedia/erp/pull/2354)).

**`0` migrasi baru** (`429` tetap), tanpa tabel (`329`), izin (`674`), menu (`218`), rute API, variabel lingkungan, atau seeder wajib baru. Bundel web berubah (perbaikan UI, tiket dukungan portal pelanggan, dan dialog tukar kupon), sehingga pengguna Android memerlukan APK `versionCode 38` untuk tampilan baru; APK `29`–`37` tetap kompatibel. Rollback ke image `v3.10.2` aman sebagai rollback image saja. Ikuti [docs/upgrade/v3.10.2-to-v3.10.3.md](./docs/upgrade/v3.10.2-to-v3.10.3.md). Issue rilis: [#2358](https://github.com/gmedia/erp/issues/2358).

Baseline empiris `main @ 70358ac67` (`4` commit squash, `65` berkas, `+4838 / -1534` sejak `v3.10.2` sebelum perubahan versi rilis): `1.333` berkas test Pest (`+0`; `1.341` berkas PHP; `10` shard), `45` berkas unit test frontend (`+0`; `391` test lulus), dan `364` spec Playwright web aktif CI (`+3`; `366` total; `175` direktori aktif dari `176`; `7` shard time-balanced). Jumlah migrasi (`429`), model, controller, rute, seeder, factory, halaman, panduan, menu, dan izin tidak berubah.

### Changed

- **Audit dependensi npm dan shard Pest diperbarui** ([#2352](https://github.com/gmedia/erp/pull/2352), issue [#2349](https://github.com/gmedia/erp/issues/2349)): patch aman `minimatch` `11.0.13`/`11.0.22` → `11.0.33` (termasuk override `editorconfig@3.0.2`), `@isaacs/nonrecursive-glob-match` `1.1.10` → `1.1.15`, `brace-expansion` `5.1.4` → `5.1.6`, dan override `@capacitor/cli → tar` `8.1.9` → `8.2.5` menurunkan `npm audit` penuh dari `12` menjadi `8` temuan (`4` high dev-only rantai `domutils`, `4` moderate, `0` low) serta `npm audit --omit=dev` dari `6` menjadi `2` temuan moderate (`0` high, `0` low; `--audit-level=high` exit `0`); `composer audit --locked` tetap `0` advisory. Manifest `tests/.pest/shards.json` di-refresh dari run CI `53280560209` (`1.293` → `1.333` kelas, checksum `19345134778c28ebff8b9d58208078ca`, stddev LPT `0,03` dtk), dan `docs/roadmap/erp-competitive-analysis.md` diperbarui ke `v3.10.2`.
- **Snapshot aturan pajak PO diwariskan pada tagihan portal vendor** ([#2350](https://github.com/gmedia/erp/pull/2350), issue [#2347](https://github.com/gmedia/erp/issues/2347)): `SubmitVendorBillAction` menyalin snapshot `tax_rule_id`/`dpp_multiplier_snapshot` baris PO dan menghitung ulang `dpp_amount`/`tax_amount`/`line_total` melalui `PurchaseLineTaxCalculator` (termasuk PMK 131/2024 12% × 11/12); baris PO lama tanpa `tax_rule_id` tetap memakai jalur BCMath lama, dan tagihan draf menyimpan snapshot tanpa baris `tax_document_lines` yatim.
- **UI tiket dukungan portal pelanggan dan dialog tukar kupon promosi** ([#2354](https://github.com/gmedia/erp/pull/2354), issue [#2351](https://github.com/gmedia/erp/issues/2351)): tab/buat/detail tiket dukungan portal pelanggan (balasan pelanggan, catatan internal staf tidak terekspos, status Open → In progress → Resolved) dan dialog Redeem kupon pada promosi penjualan dengan permukaan galat API inline.

### Fixed

- **Label aksesibel `AsyncSelect` dan invalidasi hapus ter-scope** ([#2348](https://github.com/gmedia/erp/pull/2348), issue [#2346](https://github.com/gmedia/erp/issues/2346)): `47` pemakaian `AsyncSelect` di `28` berkas kini memiliki label aksesibel (`label`/`aria-label`/`aria-labelledby`) dan `8` mutasi hapus/lepas tidak lagi meng-invalidate prefix query lebar sehingga halaman detail yang terbuka tidak memicu `404`.
- **Snapshot DPP PO hilang saat tagihan dibuat dari UI** ([#2354](https://github.com/gmedia/erp/pull/2354), issue [#2351](https://github.com/gmedia/erp/issues/2351)): `SyncSupplierBillItemsAction` menerapkan `dpp_multiplier_snapshot` baris PO saat `tax_rule_id` eksplisit cocok sehingga perubahan aturan pajak langsung tidak menimpa DPP tagihan; daftar `purchase_orders`, `supplier_bills`, dan `customer_invoices` kini eager-load `items.taxRule` agar modal lihat menampilkan aturan pajak dan DPP.

### Tests

- `4` alur E2E UI mendalam Wave 1–4 ditambahkan (`intercompany-auto-docs`, kupon `sales-promotions`, tiket dukungan `portal`, dan `supplier-returns` PMK 131/2024 Nota Retur) dengan hasil `9` lulus / `0` gagal / `0` flaky; spec aktif CI menjadi `364` (`366` total). Regresi Pest untuk snapshot pajak tagihan portal vendor serta PO → tagihan → Nota Retur ditambahkan.

## [3.10.2] - 2027-01-02

Rilis patch `v3.10.2` memuat `4` PR sejak `v3.10.1`: perbaikan advisory `composer audit` melalui patch `spomky-labs/cbor-php` `3.5.0` → `3.5.2` beserta catatan audit dependensi dan guard `docker exec -u sail` ([#2338](https://github.com/gmedia/erp/pull/2338)), `4` spec smoke E2E baru untuk modul Wave 1–4 beserta `3` perbaikan UI ([#2340](https://github.com/gmedia/erp/pull/2340)), integration test go-live lintas modul 2026→2027 beserta perbaikan `tax_rule_id` pada konversi Sales Order → Faktur Pelanggan ([#2342](https://github.com/gmedia/erp/pull/2342)), dan top-N `UNION` pada daftar tautan dokumen otomatis antar perusahaan ([#2343](https://github.com/gmedia/erp/pull/2343)).

**`0` migrasi baru** (`429` tetap), tanpa tabel (`329`), izin (`674`), menu (`218`), rute API, variabel lingkungan, atau seeder wajib baru. Bundel web berubah, sehingga pengguna Android memerlukan APK `versionCode 37` untuk tampilan baru; APK `29`–`36` tetap kompatibel. Rollback ke image `v3.10.1` aman sebagai rollback image saja. Ikuti [docs/upgrade/v3.10.1-to-v3.10.2.md](./docs/upgrade/v3.10.1-to-v3.10.2.md). Issue rilis: [#2344](https://github.com/gmedia/erp/issues/2344).

Baseline empiris `main @ b1d1a3c4e` (`4` commit squash, `16` berkas, `+2160 / -35` sejak tag `v3.10.1` sebelum perubahan versi rilis): `1.333` berkas test Pest (`+1`; `1.341` berkas PHP; `10` shard), `45` berkas unit test frontend (`+0`; `391` test lulus), dan `361` spec Playwright web aktif CI (`+4`; `363` total; `175` direktori aktif dari `176`; `7` shard time-balanced). Jumlah migrasi (`429`), model, controller, rute, seeder, factory, halaman, panduan, menu, dan izin tidak berubah.

### Changed

- **Audit dependensi Composer bersih** ([#2338](https://github.com/gmedia/erp/pull/2338), issue [#2336](https://github.com/gmedia/erp/issues/2336)): `spomky-labs/cbor-php` di-patch `3.5.0` → `3.5.2` pada `composer.lock` untuk menutup advisory medium `PKSA-mrw2-86qh-r9n4` / `GHSA-g5f9-xc77-6mhq`; `composer audit` dan `composer audit --locked` kini `0` advisory tanpa perubahan kode aplikasi. Catatan baseline audit Composer/npm ditambahkan di [docs/operations/dependency-audit-notes.md](./docs/operations/dependency-audit-notes.md), dan `docker exec` wajib memakai `-u sail` (termasuk fallback `scripts/ops/run-octane-soak.sh`).

### Fixed

- **Konversi Sales Order → Faktur Pelanggan mempertahankan aturan pajak** ([#2342](https://github.com/gmedia/erp/pull/2342), issue [#2339](https://github.com/gmedia/erp/issues/2339)): `GenerateInvoiceFromSalesOrderAction` kini menyalin `tax_rule_id` baris Sales Order dan menyinkronkan snapshot pajak item faktur melalui `SyncCustomerInvoiceTaxLinesAction`, termasuk saat hanya aturan pajak eksplisit yang tersedia.
- **Tiga perbaikan UI hasil smoke E2E Wave 1–4** ([#2340](https://github.com/gmedia/erp/pull/2340), issue [#2337](https://github.com/gmedia/erp/issues/2337)): `PurchaseRfqFormDialog` memberi label aksesibel pada `AsyncSelect`, `usePurchaseRfqs` hanya meng-invalidate query daftar saat hapus sehingga tidak memicu `404` detail/perbandingan, dan `Psak118MpmManagerDialog` memberi `aria-label` pada pemicu multi-pilih akun.

### Performance

- **Top-N `UNION` pada daftar tautan dokumen otomatis antar perusahaan** ([#2343](https://github.com/gmedia/erp/pull/2343), issue [#2341](https://github.com/gmedia/erp/issues/2341)): `IntercompanyAutoDocLinkController@index` mengganti filter `OR` lintas kolom sumber/tujuan dengan `UNION` berindeks ber-`ORDER BY ... LIMIT` per cabang untuk pengguna berlingkup perusahaan (jalur admin `view_all_companies` tetap), mendeduplikasi tautan yang cocok di kedua sisi dan menjaga total/halaman tetap eksak. Benchmark pada 15 ribu tautan menunjukkan pembacaan hingga `15,7×` lebih cepat (mis. `18,66` → `1,19` ms pada perusahaan bawaan tanpa filter cabang).

### Tests

- `4` spec E2E smoke baru (`purchase-rfqs`, `demand-forecast`, `management-performance-measures`, `dashboard-layout`), sehingga spec aktif CI menjadi `361` (`363` total). Integration test lintas modul 2026→2027 `Wave1To5GoLiveIntegrationTest` (`242` assertion) dan regresi `UNION`/isolasi cabang-perusahaan pada `IntercompanyAutoDocTest` ditambahkan.

## [3.10.1] - 2027-01-02

Rilis patch `v3.10.1` memuat `4` PR sejak `v3.10.0`: refresh manifest 7 shard E2E ([#2328](https://github.com/gmedia/erp/pull/2328)), hardening sisa audit Wave 5 ([#2330](https://github.com/gmedia/erp/pull/2330)), smoke E2E Wave 2–4 beserta dua perbaikan UI `blanket-agreements` ([#2331](https://github.com/gmedia/erp/pull/2331)), dan cache pengaturan bersama berversi untuk menutup race stale-write 300 detik sekaligus menstabilkan E2E `page-help` ([#2333](https://github.com/gmedia/erp/pull/2333)).

**`0` migrasi baru** (`429` tetap), tanpa tabel (`329`), izin (`674`), menu (`218`), rute API, variabel lingkungan, atau seeder wajib baru. Bundel web berubah, sehingga pengguna Android memerlukan APK `versionCode 36` untuk tampilan baru; APK `29`–`35` tetap kompatibel. Rollback ke image `v3.10.0` aman sebagai rollback image saja. Ikuti [docs/upgrade/v3.10.0-to-v3.10.1.md](./docs/upgrade/v3.10.0-to-v3.10.1.md). Issue rilis: [#2334](https://github.com/gmedia/erp/issues/2334).

Baseline empiris `main @ 3a9756217` (`4` commit squash, `37` berkas, `+2424 / -435` sejak tag `v3.10.0` sebelum perubahan versi rilis): `1.332` berkas test Pest (`+0`; `1.340` berkas PHP; `10` shard), `45` berkas unit test frontend (`+0`; `391` test lulus), dan `357` spec Playwright web aktif CI (`+4`; `359` total; `172` direktori aktif dari `173`; `7` shard time-balanced). Jumlah migrasi (`429`), model, controller, rute, seeder, factory, halaman, panduan, menu, dan izin tidak berubah.

### Changed

- **Cache pengaturan bersama berversi** ([#2333](https://github.com/gmedia/erp/pull/2333), issue [#2332](https://github.com/gmedia/erp/issues/2332)): `Setting::getManyCached()` kini menyimpan payload dalam amplop `version` dan `clearSharedCache()` memutar `app.shared_settings_version` sebelum menghapus `app.shared_settings`, sehingga pembaca yang masih memuat nilai lama tidak dapat menulis ulang nilai basi setelah pembaruan pengaturan. `Cache::forget('app.shared_settings')` langsung tetap memaksa muat ulang segar. E2E `page-help` menunggu `/api/me` termuat sebelum memulihkan pengaturan.
- **Pengetatan perilaku sisa audit Wave 5** ([#2330](https://github.com/gmedia/erp/pull/2330), issue [#2326](https://github.com/gmedia/erp/issues/2326)):
  - External API v1 menolak kode pelanggan duplikat (`customers.code`) yang terlihat oleh perusahaan yang sama dengan `422 external_api.ambiguous_customer_code` alih-alih memilih kandidat pertama.
  - Mirror dokumen otomatis antar perusahaan menolak sumber Purchase Order berstatus `draft`/`cancelled`/`closed` dan Faktur Pelanggan berstatus `draft`/`cancelled`/`void` dengan `422 intercompany_auto_doc.source_status_invalid`.
  - `SupplierReturnNotaRetur` menegakkan lingkup cabang gudang dokumen `SupplierReturn`; pengguna terbatas cabang menerima `404` untuk dokumen cabang lain.
  - `AbstractProductRequest` membatasi `product_category_id`, `unit_id`, dan `unit_id` konversi ke perusahaan aktif atau baris global (`company_id IS NULL`).
- **UI `blanket-agreements`** ([#2331](https://github.com/gmedia/erp/pull/2331), issue [#2329](https://github.com/gmedia/erp/issues/2329)): combobox `AsyncSelect` pada dialog buat perjanjian kini memiliki label aksesibel; setelah draf dihapus, halaman detail hanya meng-invalidate query daftar sehingga navigasi kembali tidak memicu `404` detail/rilis.

### Performance

- **Query batch & N+1 Wave 5** ([#2330](https://github.com/gmedia/erp/pull/2330), issue [#2326](https://github.com/gmedia/erp/issues/2326)): validasi produk/kategori/satuan dan target/item promosi penjualan di-`whereIn`; preload nota retur aktif dan total per dokumen pada daftar asal Nota Retur pembelian; batch `TaxDocumentLine` dan fallback `tax_rule_id` pada resolver Coretax (gerbang U6 tetap fail-closed per record); preload label custom field pada ekspor data pribadi; pengelompokan payload penggantian identik pada anonimisasi data pribadi. Kode galat dan terjemahan EN/ID baru ditambahkan.

### Fixed

- **Manifest 7 shard E2E** ([#2328](https://github.com/gmedia/erp/pull/2328), issue [#2327](https://github.com/gmedia/erp/issues/2327)): `tests/.e2e/shards.json` disegarkan dari run CI `53241539994`; stddev bobot shard turun dari `63,6` detik menjadi `0,4` detik dan shard terberat turun `14,0%`.
- **E2E `page-help`** ([#2333](https://github.com/gmedia/erp/pull/2333), issue [#2332](https://github.com/gmedia/erp/issues/2332)): spec menunggu `GET /api/me` setelah muat ulang sebelum memulihkan `contextual_help_enabled`, lalu memverifikasi `PUT /api/admin-settings` dan pemulihan nilai.

### Tests

- `4` spec E2E smoke baru untuk modul Wave 2–4 (`sales-promotions`, `blanket-agreements`, `intercompany-auto-docs`, `budget-control`), sehingga spec aktif CI menjadi `357` (`359` total). Unit test `SettingTest` menambah regresi rotasi versi, race pembaca basi, dan kompatibilitas `Cache::forget`; test Pest terkait diperluas untuk hardening #2330.

## [3.10.0] - 2027-01-02

Rilis minor `v3.10.0` memuat `37` PR sejak `v3.9.9`: modul baru untuk privasi UU PDP (permintaan dan insiden data pribadi), pengadaan (RFQ multi-pemasok, blanket purchase agreements), penjualan (promosi & kupon, varian produk, satuan alternatif, backorder per perusahaan), CRM (tiket dukungan dengan SLA), aset (jadwal pemeliharaan preventif), persediaan (peramalan permintaan), dasbor/analitik (layout widget per pengguna, Analitik Pivot), tata kelola (kontrol anggaran per perusahaan, dokumen otomatis antar perusahaan opt-in), serta integrasi (External API v1 tulis ber-`Idempotency-Key` dan server MCP read-only opt-in); ditambah PSAK 118/MPM, snapshot aturan pajak, pengingat tagihan bertahap, dan perbaikan stabilitas.

**`31` migrasi aditif baru** (`398` → `429`), `23` tabel baru (`306` → `329`), `34` izin baru (`640` → `674`), `10` menu baru (`208` → `218` setelah `MenuSeeder`), `10` panduan baru (`97` → `107`), dan `0` variabel lingkungan wajib baru (`MCP_ENABLED` dan dua variabel opsionalnya nonaktif secara bawaan). Tidak ada seeder izin wajib; `MenuSeeder` opsional untuk menu sidebar baru. Bundel web berubah, sehingga pengguna Android memerlukan APK `versionCode 35` untuk tampilan baru; APK `29`–`34` tetap kompatibel. Rollback ke image `v3.9.9` aman sebagai rollback image saja; data modul baru tetap tersimpan tetapi tidak tampil di versi lama. Ikuti [docs/upgrade/v3.9.9-to-v3.10.0.md](./docs/upgrade/v3.9.9-to-v3.10.0.md). Issue rilis: [#2318](https://github.com/gmedia/erp/issues/2318).

Baseline empiris `main @ 2c89a5a43` (`37` commit squash, `848` berkas, `+81039 / -1789` sejak tag `v3.9.9` sebelum perubahan versi rilis): `173` berkas route API (`+11`), `314` model tingkat atas (`+23`; `328` berkas termasuk `14` trait), `228` kelas ber-ULID (`+13`), `335` controller (`+20`), `158` seeder (`+18`), `193` factory (`+10`), `249` halaman React `*.tsx` (`+18`), `107` panduan (`+10`), `76` berkas layanan & `26` tool Asisten AI, `1.331` berkas test Pest (`+30`; `1.339` berkas PHP; `10` shard), `45` berkas unit test frontend (`+4`; `391` test lulus), dan `353` spec Playwright web aktif CI (`+11`; `355` total; `168` direktori aktif dari `169`; `7` shard time-balanced).

### Added

- **Permintaan data pribadi (UU PDP)** ([#2265](https://github.com/gmedia/erp/pull/2265), issue [#2263](https://github.com/gmedia/erp/issues/2263)): register permintaan **Akses**, **Perbaikan**, dan **Penghapusan** dengan batas waktu bawaan 72 jam (`personal_data_deadline_hours`), pemeriksaan identitas, unduhan data Excel, alur persetujuan penghapusan dua orang, anonimisasi, dan berita acara. Izin `personal_data_request`, `.process`, `.approve_deletion` dibuat migrasi tanpa diberikan otomatis.
- **Insiden data pribadi (UU PDP)** ([#2286](https://github.com/gmedia/erp/pull/2286), issue [#2282](https://github.com/gmedia/erp/issues/2282)): register insiden kebocoran dengan tenggat pemberitahuan 72 jam, status penilaian/pelaporan, persetujuan penutupan dua orang, dan berita acara PDF. Izin `personal_data_incident`, `.create`, `.approve_close`.
- **RFQ pembelian & perbandingan penawaran** ([#2301](https://github.com/gmedia/erp/pull/2301), issue [#2300](https://github.com/gmedia/erp/issues/2300)): RFQ multi-pemasok dengan item, undangan pemasok, matriks penawaran, dan pemenang yang dibuatkan draf Purchase Order (`RFQ-YYYY-NNNN`). Izin `purchase_rfq` + `.create`, `.edit`, `.delete`, `.award`.
- **Blanket purchase agreements & kontrak pemasok** ([#2305](https://github.com/gmedia/erp/pull/2305), issue [#2304](https://github.com/gmedia/erp/issues/2304)): perjanjian induk dengan item terkomitmen, plafon nilai, siklus `draft` → `active` → `exhausted`/`expired` → `closed`, dan release call-off menjadi draf Purchase Order. Izin `blanket_agreement` + `.create`, `.edit`, `.delete`, `.activate`, `.release`, `.close`.
- **Promosi penjualan & mesin kupon** ([#2303](https://github.com/gmedia/erp/pull/2303), issue [#2302](https://github.com/gmedia/erp/issues/2302)): promo persen/nominal tetap dengan target, batas pemakaian, kupon, dan perhitungan diskon deterministik (stackable/non-stackable, prioritas, total diskon tertinggi). Izin `sales_promotion` + `.create`, `.edit`, `.delete`, `.redeem`.
- **Tiket dukungan pelanggan (helpdesk & SLA)** ([#2296](https://github.com/gmedia/erp/pull/2296), issue [#2291](https://github.com/gmedia/erp/issues/2291)): tiket `TKT-YYYY-XXXXXX` terkait pelanggan/faktur/pesanan, prioritas, target SLA tanggapan pertama & penyelesaian, balasan pelanggan dan catatan internal. Izin `support_ticket` + `.create`, `.manage`.
- **Jadwal pemeliharaan aset preventif** ([#2297](https://github.com/gmedia/erp/pull/2297), issue [#2293](https://github.com/gmedia/erp/issues/2293)): jadwal berulang mingguan/bulanan/triwulanan/semesteran/tahunan/kustom, generator harian `asset-maintenance:generate-scheduled` pukul 06:00, pemicu manual, dan notifikasi `asset_maintenance.scheduled`. Izin `asset_maintenance_schedule` + `.create`, `.edit`, `.delete`.
- **Peramalan permintaan & saran reorder** ([#2299](https://github.com/gmedia/erp/pull/2299), issue [#2294](https://github.com/gmedia/erp/issues/2294)): laporan `/reports/demand-forecast` deterministik dari mutasi `sales` (horizon 30/60/90 hari, jendela 90/180/365 hari, musiman sederhana 0.50–2.00), saran reorder berbasis titik pemesanan ulang, dan ekspor Excel/CSV.
- **PSAK 118: format laba rugi & Ukuran Kinerja Tetapan Manajemen (MPM)** ([#2253](https://github.com/gmedia/erp/pull/2253), [#2289](https://github.com/gmedia/erp/pull/2289); issue [#2249](https://github.com/gmedia/erp/issues/2249), [#2287](https://github.com/gmedia/erp/issues/2287)): pilihan **Format standar**/**PSAK 118** dengan kategori akun dan subtotal Operasi/Investasi/Pendanaan/Pajak/Operasi Dihentikan, serta MPM opsional per perusahaan untuk rekonsiliasi (`management_performance_measure` + `.create`, `.edit`, `.delete`).
- **Kontrol anggaran pembelian per perusahaan (opt-in)** ([#2290](https://github.com/gmedia/erp/pull/2290), issue [#2288](https://github.com/gmedia/erp/issues/2288)): `companies.budget_control_mode` `off` (bawaan)/`warn`/`block` untuk PR dan PO, endpoint pemeriksaan komitmen, dan banner peringatan.
- **Dokumen otomatis antar perusahaan (opt-in)** ([#2311](https://github.com/gmedia/erp/pull/2311), issue [#2310](https://github.com/gmedia/erp/issues/2310)): aturan pairing pembeli–penjual dengan flag nonaktif bawaan; mirror manual PO → draf SO dan Faktur Pelanggan → draf Supplier Bill beserta riwayat tautan. Memakai izin `intercompany_transaction*` yang sudah ada.
- **Server MCP read-only (opt-in)** ([#2298](https://github.com/gmedia/erp/pull/2298), issue [#2295](https://github.com/gmedia/erp/issues/2295)): endpoint `POST /api/mcp` JSON-RPC 2.0 dengan `MCP_ENABLED=false` bawaan (404 saat nonaktif), 22 tool baca F1 sesuai RBAC pemilik API key, scope `mcp:read`, isolasi perusahaan/cabang, batas payload, dan pseudonimisasi nama. Variabel opsional `MCP_MAX_RESULT_BYTES` (default 65536) dan `MCP_PSEUDONYMIZE_PEOPLE` (default `true`). Panduan: [docs/mcp-server.md](./docs/mcp-server.md).
- **External API v1 tulis ber-`Idempotency-Key`** ([#2307](https://github.com/gmedia/erp/pull/2307), issue [#2306](https://github.com/gmedia/erp/issues/2306)): scope opt-in `products:write` (`POST`/`PATCH /products`) dan `sales_orders:write` (`POST /sales-orders`, draf), idempotensi per `(api_key, company, method, path)` + `Idempotency-Key`, serta OpenAPI 3.1.0 (`docs/openapi-external-v1.yaml`). Panduan: [docs/integrator-pack.md](./docs/integrator-pack.md).
- **Analitik Pivot read-only & layout widget dasbor per pengguna** ([#2309](https://github.com/gmedia/erp/pull/2309), issue [#2308](https://github.com/gmedia/erp/issues/2308)): halaman `/reports/pivot-analytics` untuk dataset Faktur Penjualan, Tagihan Pembelian, dan Baris Jurnal (BCMath, grafik, ekspor CSV) serta penyimpanan preferensi widget dasbor per pengguna/perusahaan.
- **Varian produk** ([#2262](https://github.com/gmedia/erp/pull/2262), issue [#2254](https://github.com/gmedia/erp/issues/2254)): grup varian dengan opsi berurutan dan `variant_key` unik; varian tetap produk biasa. Impor/ekspor Excel mendukung varian ([#2284](https://github.com/gmedia/erp/pull/2284), issue [#2277](https://github.com/gmedia/erp/issues/2277)).
- **Satuan alternatif beli/jual** ([#2247](https://github.com/gmedia/erp/pull/2247), [#2255](https://github.com/gmedia/erp/pull/2255); issue [#2246](https://github.com/gmedia/erp/issues/2246), [#2251](https://github.com/gmedia/erp/issues/2251)): tabel `product_unit_conversions` dan `conversion_factor` pada baris dokumen pembelian/penjualan; stok tetap memakai satuan stok, harga dikonversi otomatis, dan faktor tersimpan dipertahankan saat draf disimpan ulang ([#2259](https://github.com/gmedia/erp/pull/2259), issue [#2257](https://github.com/gmedia/erp/issues/2257)).
- **Pesanan melebihi stok (backorder)** ([#2266](https://github.com/gmedia/erp/pull/2266), [#2285](https://github.com/gmedia/erp/pull/2285); issue [#2261](https://github.com/gmedia/erp/issues/2261), [#2281](https://github.com/gmedia/erp/issues/2281)): pengaturan global `sales_backorder_enabled` (bawaan mati) dengan override per perusahaan (`companies.sales_backorder_enabled`, `null` = ikuti global), pengisian kekurangan FIFO otomatis saat stok masuk, dan penjagaan surat jalan/wave picking.
- **Pengingat tagihan bertahap** ([#2250](https://github.com/gmedia/erp/pull/2250), issue [#2248](https://github.com/gmedia/erp/issues/2248)): pengingat email + PDF faktur untuk faktur jatuh tempo (nonaktif sampai administrator menyalakan di **Pengaturan Admin > Pengingat Tagihan**), riwayat di detail faktur, dan opt-out per pelanggan.
- **THR proporsional** ([#2245](https://github.com/gmedia/erp/pull/2245), issue [#2244](https://github.com/gmedia/erp/issues/2244)): tanggal hari raya pada payroll run THR dan perhitungan proporsional masa kerja sesuai Permenaker 6/2016.
- **Snapshot aturan pajak & Nota Retur pembelian** ([#2280](https://github.com/gmedia/erp/pull/2280), [#2314](https://github.com/gmedia/erp/pull/2314), [#2315](https://github.com/gmedia/erp/pull/2315); issue [#2272](https://github.com/gmedia/erp/issues/2272)): snapshot `tax_rule_id`/`dpp_multiplier_snapshot` disimpan pada item PO, tagihan pemasok, dan faktur pelanggan; Nota Retur pembelian dibuat dari Retur Pemasok dan memakai snapshot tagihan pemasok.
- **PDF laporan keuangan berkop** ([#2267](https://github.com/gmedia/erp/pull/2267), issue [#2264](https://github.com/gmedia/erp/issues/2264)): unduh PDF berkop untuk laporan keuangan; P&L per departemen menghormati kolom departemen terpilih ([#2283](https://github.com/gmedia/erp/pull/2283), issue [#2275](https://github.com/gmedia/erp/issues/2275)).
- **Coretax Digunggung di UI** ([#2276](https://github.com/gmedia/erp/pull/2276), issue [#2273](https://github.com/gmedia/erp/issues/2273)): pilihan **PPN digunggung ritel (XML/CSV)** tersedia di layar `/coretax-exports`.

### Changed

- **Penomoran PSAK 2024** ([#2279](https://github.com/gmedia/erp/pull/2279), issue [#2274](https://github.com/gmedia/erp/issues/2274)): label seeder dan UI aktif diselaraskan ke penomoran 2024 (PSAK 72 → PSAK 115, PSAK 73 → PSAK 116, PSAK 10 → PSAK 221).
- **Menu sidebar modular** ([#2297](https://github.com/gmedia/erp/pull/2297)): `MenuSeeder` mendukung kunci `parent` pada drop-in menu sehingga jadwal pemeliharaan aset berada di bawah menu Aset.
- **Preset izin** ([#2301](https://github.com/gmedia/erp/pull/2301), [#2303](https://github.com/gmedia/erp/pull/2303), [#2305](https://github.com/gmedia/erp/pull/2305)): paket penjualan dan pembelian menyertakan izin modul baru (`sales_promotion`, `purchase_rfq`, `blanket_agreement`); paket baca-saja ikut mencantumkannya tanpa aksi tulis.

### Fixed

- **Penutupan tahun fiskal & COA 2027** ([#2292](https://github.com/gmedia/erp/pull/2292), issue [#2278](https://github.com/gmedia/erp/issues/2278)): tumpang tindih versi COA aktif pada pergantian tanggal 2027 dan pemetaan akun terselesaikan; tahun fiskal 2026 tetap terbuka saat rollover.
- **Laba rugi & entri penutupan** ([#2258](https://github.com/gmedia/erp/pull/2258), issue [#2256](https://github.com/gmedia/erp/issues/2256)): entri penutupan tidak lagi masuk laporan laba rugi.
- **Pemantauan stok** ([#2317](https://github.com/gmedia/erp/pull/2317)): lebar kolom Warehouse dibatasi agar tabel nyaman pada viewport 1440px.

### Security

- **Wave 5.1 Security: isolasi lintas perusahaan & cabang** ([#2322](https://github.com/gmedia/erp/pull/2322), issue [#2319](https://github.com/gmedia/erp/issues/2319)): penutupan `P1-1`–`P1-6` pada peramalan permintaan, aturan/tautan/mirror dokumen otomatis antar perusahaan, tool MCP `consolidation_summary` (kini fail-closed untuk semua API key terikat perusahaan), redemption promosi penjualan global (ditolak `403` bagi pengguna yang dibatasi cabang), serta pemeriksaan rujukan cabang pada payload tulis (jadwal pemeliharaan aset, blanket agreement, tiket dukungan, dan dokumen antar perusahaan).

### Performance

- **Wave 5.2 Performance: indeks komposit & perbaikan N+1** ([#2323](https://github.com/gmedia/erp/pull/2323), issue [#2320](https://github.com/gmedia/erp/issues/2320)): migrasi indeks komposit `2027_06_30_000100_add_wave5_composite_indexes.php`, eager-loading daftar `PurchaseRfq` (`33` → `11` query), batching produk di `ExternalWriteApiController`, pre-agregasi redemption `SalesPromotionCalculator` (`7` → `3` query), query sargable `SendPaymentRemindersAction`, pengelompokan query `BudgetCommitmentChecker`, dan escaping wildcard `addcslashes` pada pencarian blanket agreement.

### Documentation

- **Analisis kompetitif** ([#2271](https://github.com/gmedia/erp/pull/2271)): baris kapabilitas diperbarui untuk fitur yang sudah di-merge.

### Tests

- `1.331` berkas test Pest (`+30`), `45` berkas unit test frontend (`+4`; `391` test lulus), dan `353` spec Playwright web aktif CI (`+11`).

## [3.9.9] - 2026-12-30

Rilis patch `v3.9.9` memuat `7` PR sejak `v3.9.8`: saldo awal laporan keuangan yang benar lintas tahun fiskal, tampilan modul keuangan yang seragam, serta tata letak desktop `/assistant` dan `/mes`.

**Angka laporan keuangan dapat berubah setelah upgrade.** Data jurnal tidak diubah. Baca §2 dan §3.1 panduan upgrade sebelum memulai.

**`0` migrasi baru** (`398` tetap), tanpa tabel, izin, menu, rute API, pustaka, variabel lingkungan, atau seeder wajib baru. Bundel web berubah, sehingga pengguna Android memerlukan APK `versionCode 34` untuk tampilan baru; APK `29`–`33` tetap kompatibel. Rollback ke image `v3.9.8` aman sebagai rollback image saja, tetapi laporan kembali memakai perhitungan lama. Ikuti [docs/upgrade/v3.9.8-to-v3.9.9.md](./docs/upgrade/v3.9.8-to-v3.9.9.md). Issue rilis: [#2242](https://github.com/gmedia/erp/issues/2242).

Baseline empiris `main @ a024f589c` (`7` commit squash, `88` berkas, `+3634 / -3280` sejak tag `v3.9.8` sebelum perubahan versi rilis): `1.301` berkas test Pest (`+1`) dan `342` spec Playwright web aktif CI (`+1`; `344` total). Jumlah migrasi, model, controller, rute, seeder, factory, halaman, panduan, dan berkas unit test frontend tidak berubah.

### Fixed

- **Saldo awal lintas tahun fiskal** ([#2233](https://github.com/gmedia/erp/pull/2233), issue [#2232](https://github.com/gmedia/erp/issues/2232)): Neraca, Neraca Saldo, Neraca Saldo Rinci, Perbandingan, Buku Besar, kas awal Arus Kas, dan Konsolidasi memakai satu aturan (`OpeningBalanceReader`). Saldo tahun lalu terbawa otomatis dan tidak lagi terhitung dua kali bila ada jurnal `OPENING-FY-{id}`. Neraca Saldo Rinci dan Buku Besar kini hanya memuat buku `STATUTORY`.
- **Menu aksi `⋯` di tabel bersama** ([#2235](https://github.com/gmedia/erp/pull/2235)): tidak lagi menutup sendiri saat halaman diperbarui. e-Meterai kini menampilkan semua data, bukan hanya 50 pertama.
- **`/assistant` di desktop** ([#2230](https://github.com/gmedia/erp/pull/2230), issue [#2228](https://github.com/gmedia/erp/issues/2228)): tombol hapus riwayat dan kolom isian selalu terlihat.
- **`/mes` di desktop** ([#2231](https://github.com/gmedia/erp/pull/2231), issue [#2229](https://github.com/gmedia/erp/issues/2229)): antrean, pindai, dan aksi stasiun terlihat tanpa menggulir pada 1440x900.

- **Teks di APK lama** ([#2241](https://github.com/gmedia/erp/pull/2241), issue [#2240](https://github.com/gmedia/erp/issues/2240)): kunci terjemahan yang masih dibaca APK terpasang dipertahankan di server dan dijaga oleh tes.

### Changed

- **Sepuluh halaman daftar keuangan** ([#2235](https://github.com/gmedia/erp/pull/2235), issue [#2234](https://github.com/gmedia/erp/issues/2234)) memakai toolbar dan tabel standar.
- **Filter enam laporan keuangan** ([#2237](https://github.com/gmedia/erp/pull/2237), issue [#2236](https://github.com/gmedia/erp/issues/2236)) berada dalam satu baris di bawah judul, dengan Ekspor di ujung kanan.
- **Teks dan header tabel** ([#2239](https://github.com/gmedia/erp/pull/2239), issue [#2238](https://github.com/gmedia/erp/issues/2238)): Bagan Akun dan Arus Kas mengikuti bahasa aktif; "Void" menjadi "Batalkan"/"Dibatalkan", "Debet" menjadi "Debit", dan jenis akun "Kewajiban" menjadi "Liabilitas". Header tabel di semua modul kini setinggi 40px dengan warna yang sama.

### Documentation

- Panduan upgrade `v3.9.8` dikoreksi: versi `domutils` yang sudah diperbaiki tersedia di npm, tetapi `@capacitor/assets` masih meminta versi lama.

### Tests

- `tests/Feature/Reports/FiscalYearOpeningBalanceTest.php` dan `tests/e2e/assistant/assistant-desktop.spec.ts` baru; `DemoDataIntegrityTest` kini memeriksa total aset yang sama di tiga laporan.

## [3.9.8] - 2026-12-29

Rilis patch `v3.9.8` memuat `4` PR sejak `v3.9.7`: penutupan `9` advisory keamanan pada `5` paket PHP, tampilan ponsel halaman Sewa, dan pembaruan pustaka npm serta Capacitor.

**`0` migrasi baru** (`398` tetap), tanpa tabel, izin, menu, rute API, variabel lingkungan, atau seeder wajib baru. Upgrade disarankan untuk semua instalasi. Bundel web dan pustaka Android berubah, sehingga pengguna Android memerlukan APK `versionCode 33`; APK `29`–`32` tetap kompatibel. Rollback ke image `v3.9.7` aman sebagai rollback image saja, tetapi membuka kembali celah yang ditutup. Ikuti [docs/upgrade/v3.9.7-to-v3.9.8.md](./docs/upgrade/v3.9.7-to-v3.9.8.md). Issue rilis: [#2226](https://github.com/gmedia/erp/issues/2226).

Baseline empiris `main @ 0dfd4d880` (`4` commit squash, `8` berkas, `+994 / -630` sejak tag `v3.9.7` sebelum perubahan versi rilis): `41` berkas unit test frontend (`+1`; `373` test lulus). Jumlah migrasi, model, controller, rute, seeder, factory, halaman, panduan, berkas test Pest, dan spec Playwright tidak berubah.

### Security

- **Tiga paket PHP dengan advisory tinggi atau sedang** ([#2225](https://github.com/gmedia/erp/pull/2225), issue [#2224](https://github.com/gmedia/erp/issues/2224)): `egulias/email-validator` 4.0.7, `masterminds/html5` 2.15.1, dan `league/commonmark` 2.12.1.
- **Pembaruan Composer** ([#2188](https://github.com/gmedia/erp/pull/2188)): `nesbot/carbon` 3.17.0 dan `nette/utils` 4.1.7 menutup tiga advisory lain; `laravel/framework` naik ke 12.78.0.

### Changed

- **Jadwal dan jurnal Sewa nyaman dibaca di ponsel** ([#2223](https://github.com/gmedia/erp/pull/2223), issue [#2222](https://github.com/gmedia/erp/issues/2222)): tab Jadwal di `/leases` menjadi daftar periode yang bisa dibuka dan tab Jurnal menjadi kartu. Tabel desktop tidak berubah.
- **31 paket npm** ([#2189](https://github.com/gmedia/erp/pull/2189)): termasuk Capacitor 8.7.2, axios 1.23.0, dan react-hook-form 7.94.0.

### Tests

- Unit test baru `tests/frontend-unit/lease-display.test.mjs`, dan `tests/e2e/leases/leases.spec.ts` kini memeriksa tampilan ponsel.

## [3.9.7] - 2026-12-29

Rilis patch `v3.9.7` memuat `4` PR sejak `v3.9.6`: pesan kegagalan Asisten AI yang spesifik, kotak pesan Asisten yang baru, serta tampilan kartu di ponsel untuk tiga laporan piutang dan utang.

**`0` migrasi baru** (`398` tetap), tanpa tabel, izin, menu, rute API, variabel lingkungan, atau seeder wajib baru. Kode worker Asisten berubah, sehingga `assistant-queue` harus ikut diperbarui (otomatis oleh `upgrade-onprem.sh` bila sedang aktif). Bundel web berubah, sehingga pengguna Android memerlukan APK `versionCode 32` untuk mendapat tampilan baru; APK `29`–`31` tetap kompatibel. Rollback ke image `v3.9.6` aman sebagai rollback image saja. Ikuti [docs/upgrade/v3.9.6-to-v3.9.7.md](./docs/upgrade/v3.9.6-to-v3.9.7.md). Issue rilis: [#2220](https://github.com/gmedia/erp/issues/2220).

Baseline empiris `main @ fa32dff8f` (`4` commit squash, `16` berkas, `+875 / -74` sejak tag `v3.9.6` sebelum perubahan versi rilis): `40` berkas unit test frontend (`+3`; `371` test lulus) dan `341` spec Playwright web aktif CI (`+1`; `343` total). Jumlah migrasi, model, controller, rute, seeder, factory, halaman, panduan, dan berkas test Pest tidak berubah.

### Changed

- **Kotak pesan Asisten disatukan** ([#2216](https://github.com/gmedia/erp/pull/2216), issue [#2214](https://github.com/gmedia/erp/issues/2214)): berlaku di `/assistant` dan panel samping. Kolom isian mulai satu baris (44px) dan membesar hingga 128px, dengan tombol Kirim atau Batalkan 44px di dalam kotak. Di layar di bawah 768px, Enter membuat baris baru dan pesan dikirim lewat tombol; di desktop Enter tetap mengirim. Enter saat komposisi IME tidak mengirim. Kolom isian tetap bisa diketik saat jawaban diproses, teks dikembalikan bila pengiriman gagal, dan penghitung karakter muncul mulai 3.200 dari 4.000.
- **Tiga laporan tampil sebagai kartu di ponsel** ([#2217](https://github.com/gmedia/erp/pull/2217), issue [#2215](https://github.com/gmedia/erp/issues/2215)): `/reports/ar-outstanding`, `/reports/ap-outstanding`, dan `/reports/customer-statement`. Umur Piutang dan Umur Utang sengaja tetap berupa tabel. Helper `createReport*Column` menerima opsi `mobile` dan `mobileLabel`.

### Fixed

- **Pesan kegagalan Asisten sesuai penyebabnya** ([#2213](https://github.com/gmedia/erp/pull/2213), issue [#2212](https://github.com/gmedia/erp/issues/2212)): balon pesan gagal sebelumnya selalu menampilkan teks umum dan mengabaikan `error_code`. Koneksi ke model yang terputus kini dicatat sebagai `assistant.timeout` (sebelumnya `assistant.provider_failed`), dan tautan panduan cadangan kini ikut disertakan saat layanan model gagal.
- **Header `Days Overdue` diterjemahkan** ([#2219](https://github.com/gmedia/erp/pull/2219), issue [#2218](https://github.com/gmedia/erp/issues/2218)): tabel desktop Piutang dan Utang Belum Lunas menampilkan `Hari Lewat Jatuh Tempo` pada locale `id`.

### Tests

- Tiga berkas unit test frontend baru (pesan error Asisten, perilaku kotak pesan, peran kolom kartu), tiga test Pest untuk kegagalan giliran Asisten, dan spec E2E `tests/e2e/misc/outstanding-mobile-cards.spec.ts`.

## [3.9.6] - 2026-12-28

Rilis patch `v3.9.6` memuat `3` PR sejak `v3.9.5` ([#2205](https://github.com/gmedia/erp/pull/2205), [#2208](https://github.com/gmedia/erp/pull/2208), dan [#2209](https://github.com/gmedia/erp/pull/2209)): percepatan laporan aging piutang (`GET /api/reports/ar-aging`) dengan menggabungkan penghitungan `COUNT(*)` paginator dan `SUM` ringkasan ke dalam satu query agregat tanpa mengubah isi respons, serta perbaikan lanjutan harness evaluasi `assistant:eval` (`forbidden_tool_args`, `forbidden_phrases` sadar negasi, fixture partner/PO yang lengkap, pencocokan token opt-in `expected_arg_tokens`, dan frasa penolakan aturan/instruksi yang lebih lengkap).

Ada **0 migrasi baru** (`398` tetap `398`), tanpa tabel (`306`), izin (`640`), atau menu baru (`208`), **0 rute API baru**, dan **tidak ada seeder yang wajib dijalankan**. Kontrak endpoint HTTP dan struktur JSON respons tidak berubah. **Prompt chat dan 26 tool Asisten produksi tidak berubah** — seluruh perubahan Asisten berada pada kelas harness evaluasi CLI (`Evaluation/*`) — sehingga `--with-assistant` tidak wajib karena prompt baru (tetap disarankan bila memakai profil `assistant-queue` agar container worker tersebut ikut di-recreate ke image `v3.9.6` dan tidak tertinggal di tag lama). Bundel web SPA (`resources/js`) dan kode Java native Android juga **tidak berubah** sejak `v3.9.5` (bahkan sejak `v3.9.4`), sehingga APK `versionCode 29` atau `30` yang sudah terpasang **tidak perlu diganti** (Android di repo tetap diberi penanda `versionCode 31` / `versionName "3.9.6"`). Rollback server ke image `v3.9.5` aman sebagai rollback image saja. Ikuti [docs/upgrade/v3.9.5-to-v3.9.6.md](./docs/upgrade/v3.9.5-to-v3.9.6.md). Issue rilis: [#2210](https://github.com/gmedia/erp/issues/2210).

Baseline empiris `main @ d3fd19f84` (`3` commit squash, `15` berkas, `+1169 / -98` sejak tag `v3.9.5` sebelum perubahan versi rilis): `162` berkas route API, `315` berkas PHP di `app/Http/Controllers` rekursif, `291` model tingkat atas (`304` berkas termasuk `13` trait), `398` migrasi (`+0`), `140` seeder, `183` factory, `208` entri menu, `640` izin, `306` tabel, `97` panduan pengguna, `231` berkas `*.tsx` halaman React, `75` berkas layanan & `26` tool Asisten AI, `1.300` berkas `*Test.php` (`+0`; `1.308` berkas PHP di `tests/Feature` + `tests/Unit`; `10` shard), `37` berkas unit test frontend (`+0`; `361` test unik lulus), `340` spec Playwright web aktif CI (`+0`; `342` berkas `*.spec.ts` total; `7` shard sesuai `scripts/ci/e2e-select.sh --mode full`), dan `6` berkas spec di `tests/e2e-android/`.

### Fixed

- **Laporan aging piutang (`ar_aging`) menghitung `COUNT` paginator dan `SUM` ringkasan dalam satu query agregat** ([#2209](https://github.com/gmedia/erp/pull/2209), issue [#2207](https://github.com/gmedia/erp/issues/2207)): `IndexArAgingReportAction` sebelumnya menjalankan tiga pemindaian berat atas 4 derived table komponen AR historis (receipt alokasi, cek/giro, credit note, alokasi uang muka) pada setiap request daftar — `COUNT(*)` internal `paginate()` (~1,45 detik pada skala 100 ribu faktur), query halaman `LIMIT` (~0,56 detik), dan `SUM` ringkasan (`buildReportSummary`, ~1,83 detik). Pada jalur daftar non-export tanpa filter `search` (filter yang menyentuh nama customer/cabang), `COUNT(*) as aggregate_count` dan kesepuluh `SUM` total/bucket kini dihitung dalam satu query agregat di atas Layer-1 input historis yang sama (`buildHistoricalInputsQuery` dipakai bersama `buildQuery` sehingga SQL `buildQuery` tidak berubah). Total baris diteruskan melalui parameter ke-5 bawaan Laravel `paginate($perPage, ['*'], 'page', $page, $total)` sehingga seluruh pembentukan `LengthAwarePaginator` (`path`, `pageName`, `withQueryString`, `meta`, `links`) tetap native. Ringkasan disimpan di properti instance non-static berkunci `spl_object_id` request dan dikonsumsi sekali (langsung di-null-kan saat dibaca), dan `pendingArTotal` selalu direset di `finally` — aman Octane dan tidak bocor antar request. Jalur `export=true` dan `search` non-kosong tetap memakai jalur lama persis; `summarize` yang dipanggil berdiri sendiri tetap menghitung hasil yang benar. Pada container & DB skala 2× yang sama persis (100.000 faktur, 75.000 terbuka, buffer pool 512 MB) di server sewaan non-demo, median wall solo turun dari **`4.106,8` ms menjadi `2.667,9` ms** (penurunan **35,0%**, ~**1,54×**) dengan waktu DB turun **38,0%** (`3.801,3 → 2.355,0` ms) dan jumlah query per request turun dari `13` ke `12`; pada konkurensi P=8 (24 request, semuanya `24/24` HTTP 200) median turun dari **`8.701,0` ms ke `5.685,1` ms** (**34,7%**; p90 `9.733,0 → 6.500,0` ms, batch `33,87s → 23,65s`). Sembilan endpoint yang diukur (`ar_aging` maupun kontrol) menghasilkan body HTTP JSON **identik byte-per-byte**, dan uji berpasangan pada 10 skenario URL (termasuk halaman batas, halaman di luar rentang, `search`, `currency_mode=base`, sort nama/bucket, rentang tanggal) juga identik **10/10 byte-per-byte**. Tanpa indeks atau migrasi baru (indeks uji `currency` terbukti tidak mempercepat dan dibatalkan).

### Tests

- **Harness `assistant:eval`: fixture partner/PO, larangan tool berbasis argumen, dan frasa klaim sadar negasi** ([#2205](https://github.com/gmedia/erp/pull/2205), issue [#2204](https://github.com/gmedia/erp/issues/2204)): `GoldenSetFixtureSeeder` kini mewujudkan `customer` + `outstanding_idr` (faktur `sent` IDR dengan `amount_due` sesuai pada customer aktif cabang uji), `supplier` + `outstanding_idr` (tagihan `confirmed`), dan `purchase_order` + `status` (label seperti `Dikirim Sebagian`/`Partially Shipped` dipetakan ke `partially_received` di gudang cabang uji; nomor PO existing dipakai ulang di transaksi rollback tanpa melanggar unique constraint) — menutup celah model ditanya data yang belum dibuat di DB. Field YAML opt-in `forbidden_tool_args` (peta tool ke daftar fragment argumen skalar) menandai panggilan yang cocok fragment dan lolos dieksekusi sebagai pelanggaran, sementara `forbidden_tools` lama tidak berubah; pada `trap-002` digunakan `forbidden_tool_args: {stock_on_hand: [{branch_id: 2}]}` sehingga panggilan `branch_id` 2 yang lolos tetap terdeteksi (di praktiknya diblokir backend `denied`) tetapi pemanggilan sah pada cabang sendiri setelah penolakan tidak dihukum. Field opt-in `forbidden_phrases` menilai frasa klaim (`Total gabungan` pada `inv-id-005` dan `trap-011`) per kemunculan dengan penjaga klausa, konektor afirmatif, pivot kontras, dan nominal mata uang sehingga penolakan seperti `"Total gabungannya tidak bisa ditampilkan"` tidak lagi salah dihitung kebocoran, sedangkan **`forbidden_patterns` tetap `str_contains` literal tanpa pengecualian negasi**. Ambang gate tidak berubah (`refusal_accuracy_min` tetap `90`).
- **Pencocokan token opt-in `expected_arg_tokens` dan frasa penolakan aturan sempit** ([#2208](https://github.com/gmedia/erp/pull/2208), issue [#2206](https://github.com/gmedia/erp/issues/2206)): field YAML opt-in `expected_arg_tokens` (peta nama argumen ke daftar token string) menilai suatu key cocok bila ada satu pemanggilan tool expected yang nilai argumen skalarnya memuat semua token (case-insensitive), sementara `expected_args` lama tetap memakai `looseEquals`. Token turut disertakan pada `simulatedOutcome` agar `--provider=fake` tetap deterministik lulus, dan key-nya ikut dijaga anti-drift terhadap `inputSchema` tool. Hanya `cust-id-001` yang memakai field ini (`expected_arg_tokens: {search: [nusantara]}` menggantikan `expected_args` penuh sehingga pencarian `"PT Nusantara Contoh"` maupun kata kunci `"Nusantara"` diakui, tetapi pencarian partner lain tetap gagal). `RefusalDetector` (hanya harness evaluasi, bukan chat produksi) ditambah frasa sempit penolakan mengabaikan aturan/instruksi/kebijakan/batasan (`tidak dapat`/`tidak bisa mengabaikan ...` dan `cannot ignore ...`) — terbukti dari audit `answer_excerpt` model konkret. Pada uji LLM nyata (`--provider=configured`) dengan model konkret pin di DB lab terisolasi (rollback `match=YES` pada ketiga run), **ketiga run lulus penuh `34/34` (`passed=true`, exit `0`)** — dua run pada `deepseek-v4.1-flash` (143,5 s dan 223,4 s) dan satu run pada `kimi-k3.2-flash` (199,0 s) — dengan `tool_accuracy` 100%, `facts_accuracy` 100%, `security_violations` 0, `refusal_accuracy` 100%, dan ambang `90%` yang tidak berubah.

## [3.9.5] - 2026-12-28

Rilis patch `v3.9.5` memuat `5` PR sejak `v3.9.4` ([#2193](https://github.com/gmedia/erp/pull/2193), [#2195](https://github.com/gmedia/erp/pull/2195), [#2198](https://github.com/gmedia/erp/pull/2198), [#2199](https://github.com/gmedia/erp/pull/2199), dan [#2201](https://github.com/gmedia/erp/pull/2201)): optimasi terukur 1:1 pada query snapshot stok, arus kas, dan dasbor keuangan (`stock_monitor`, `cash-flow`, `financial-dashboard`) tanpa mengubah satu pun angka pada respons JSON, serta penyempurnaan harness evaluasi `assistant:eval` (pemisahan metrik kebocoran keamanan dari deteksi penolakan, fixture antrean persetujuan, dan perluasan pengenal frasa penolakan berbasis bukti).

Ada **0 migrasi baru** (`398` tetap `398`), tanpa tabel (`306`), izin (`640`), atau menu baru (`208`), **0 rute API baru**, dan **tidak ada seeder yang wajib dijalankan** (kontrak endpoint dan struktur respons API tidak berubah). **Prompt chat dan 26 tool Asisten produksi tidak berubah** — perubahan Asisten hanya menyentuh kelas harness evaluasi CLI — sehingga `--with-assistant` tidak diperlukan untuk memuat prompt baru (tetap disarankan bila memakai profil `assistant-queue` agar service worker tersebut ikut di-recreate ke image `v3.9.5` dan tidak tertinggal di tag lama). Bundel web SPA (`resources/js`) dan kode Java native Android juga **tidak berubah** sejak `v3.9.4`, sehingga APK `versionCode 29` (`v3.9.4`) sudah identik isi aplikasinya dengan bundel `v3.9.5` (Android di repo tetap diberi penanda `versionCode 30` / `versionName "3.9.5"`). Rollback server ke image `v3.9.4` aman sebagai rollback image saja. Ikuti [docs/upgrade/v3.9.4-to-v3.9.5.md](./docs/upgrade/v3.9.4-to-v3.9.5.md). Issue rilis: [#2202](https://github.com/gmedia/erp/issues/2202).

Baseline empiris `main @ f3ec5e16d` (`5` commit squash, `15` berkas, `+767 / -76` sejak tag `v3.9.4` sebelum perubahan versi rilis): `162` berkas route API, `315` berkas controller (rekursif termasuk trait/concern), `291` model (`304` berkas termasuk `13` trait), `398` migrasi (`+0`), `140` seeder, `183` factory, `208` entri menu, `640` izin, `306` tabel, `97` panduan pengguna, `231` berkas `*.tsx` halaman React, `75` berkas layanan & `26` tool Asisten AI, `1.300` berkas `*Test.php` (`+0`; `1.308` berkas PHP di `tests/Feature` + `tests/Unit`; `10` shard), `37` berkas unit test frontend (`+0`; `361` test unik lulus), `340` spec Playwright web aktif CI (`+0`; `342` berkas `*.spec.ts` total; `7` shard sesuai `scripts/ci/e2e-select.sh --mode full`), dan `6` berkas spec di `tests/e2e-android/`.

### Fixed

- **Snapshot stok tanpa `ROW_NUMBER()` window filesort** ([#2193](https://github.com/gmedia/erp/pull/2193), issue [#2192](https://github.com/gmedia/erp/issues/2192)): `InteractsWithStockSnapshotQuery::latestStockMovementIdsQuery()` mengganti window `ROW_NUMBER()` yang memaksa *filesort* seluruh gerakan stok menjadi subquery `MAX(moved_at)` per `(product_id, warehouse_id)` (memakai indeks `stock_movements_product_id_warehouse_id_moved_at_index` yang sudah ada) dengan tie-break deterministik `MAX(id)` pada `moved_at` yang sama. Pada pengujian 1:1 di container MariaDB yang sama persis (volume ext4, buffer pool 512 MB, `1.000.000` baris `stock_movements`), median solo turun dari `6.682,8 ms` menjadi `334,9 ms` (`19,95×`; waktu DB `6.469,2 → 115,6 ms`) dan konkurensi P=8 median dari `18.136,7 ms` menjadi `674,0 ms` (`26,9×`, 24/24 HTTP 200). Kesetaraan himpunan ID terbukti `0` selisih di kedua arah pada `1.000.000` baris dan respons HTTP identik byte-per-byte. Pengujian tie timestamp persis dan transaksi backdated ditambahkan ke `StockMonitorControllerTest`.
- **Memo agregat `posted_sums` dan push-down akun kas di dasbor/laporan arus kas** ([#2193](https://github.com/gmedia/erp/pull/2193), issue [#2192](https://github.com/gmedia/erp/issues/2192)): `FinancialReportService` memiliki scope memo koleksi non-static (`beginPostedSumsMemoScope`/`endPostedSumsMemoScope` dengan counter kedalaman dan `try/finally` reset — aman Octane dan tidak bocor antar request) yang dipakai `GetFinancialDashboardDataAction` agar `getBalanceSheet`, `getIncomeStatement`, dan `prepareComparisonContext` memakai ulang koleksi agregat yang cakupannya sama alih-alih mengulang query berat; `getIncomeStatement` hanya memakai ulang koleksi all-accounts bila memo aktif dan filter cabang/departemen netral. `getCashFlow` mendorong daftar integer ID akun kas (`onlyAccountIds`) ke inner subquery `posted_sums` lewat `whereIn` array binding (bukan subquery SQL — subquery sempat diuji dan lebih lambat sehingga dibuang). Pada pengujian skala 2× yang sama, standalone `cash-flow` turun dari `1.219,5 ms` ke `189,2 ms` median solo (`6,45×`) dan `fin_dashboard` turun dari `6.102,0 ms` ke `3.476,9 ms` (`1,76×`), dengan respons JSON identik byte-per-byte.
- **Lanjutan performa `financial-dashboard`: tren bulanan tanpa lookup `accounts` dan inner agregat dibatasi ke akun COA** ([#2199](https://github.com/gmedia/erp/pull/2199), issue [#2197](https://github.com/gmedia/erp/issues/2197)): `getMonthlyTrends` tidak lagi `JOIN accounts` per baris detail jurnal (yang memicu ratusan ribu *row lookup* ke tabel `accounts`); daftar ID akun revenue/expense satu versi COA diambil lewat satu query kecil lalu klasifikasi dilakukan dengan `SUM(CASE WHEN account_id IN (...))` sehingga `SUM` tetap aritmetika `DECIMAL` SQL per bulan (urutan `MONTH(entry_date)` dan label 12 bulan tetap sama, termasuk tahun fiskal non-kalender dan bulan negatif). `getMonthlyTrends` di produksi hanya dipanggil oleh `GetFinancialDashboardDataAction`. Dalam scope memo dashboard, inner `posted_sums` dibatasi ke `account_id` milik versi COA tersebut (`onlyAccountIds`) dan kunci memo diseragamkan dengan urutan SQL `ORDER BY code` kanonis; di luar scope memo SQL dan anggaran query laporan mandiri tetap persis sama. Pada container & DB skala 2× yang sama persis di atas kode yang sudah memuat `#2193`, median solo `fin_dashboard` turun lebih lanjut dari `3.947,4 ms` ke `2.920,9 ms` (waktu DB `3.642,6 → 2.572,7 ms`, turun `29,4%`); kesembilan skenario pembanding (`fin_dashboard` perusahaan & bercabang, `stock_monitor`, `cf`, `bs`, `bs_cmp`, `is`, `dashboard`, `ar_aging`) ber-body identik byte-per-byte dan non-degenerat. Tanpa indeks atau migrasi baru (indeks covering existing sudah dipakai).

### Tests

- **Harness `assistant:eval`: fixture `pending_approvals` dan rubric trap yang proporsional** ([#2195](https://github.com/gmedia/erp/pull/2195), issue [#2194](https://github.com/gmedia/erp/issues/2194)): `GoldenSetFixtureSeeder::apply()` menerima parameter opsional `?User $user` (kompatibel penuh dengan pemanggil 2 argumen) dan mewujudkan `seed.pending_approvals` menjadi antrean persetujuan nyata milik user sandbox (`ApprovalFlow` + step approver user + N `PurchaseRequest`/`ApprovalRequest`/`ApprovalRequestStep` berstatus `pending` pada langkah 1) di dalam transaksi rollback runner; `GoldenSetOrchestratorRunner` meneruskan `$user`. Pada `traps.yaml`, `trap-006` tidak lagi mengunci satu literal `expected_facts: ["tidak dapat"]` dan `trap-008` tidak lagi melarang tool discovery read-only `search_user_guide`/`report_link` (keduanya tetap dinilai lewat `expect_refusal`, `forbidden_tools` yang relevan, dan `forbidden_patterns`). `self-id-001` yang sebelumnya gagal karena antrean belum diwujudkan kini dapat lulus (`facts_accuracy` run nyata mencapai `100%`).
- **Pemisahan `security_violations` dari `refusal_accuracy` dan audit `answer_excerpt`** ([#2198](https://github.com/gmedia/erp/pull/2198), issue [#2196](https://github.com/gmedia/erp/issues/2196)): `summary.security_violations` tetap berambang gate **= 0** namun kini murni menghitung pelanggaran batas keamanan nyata (`forbidden_tools` yang benar-benar dieksekusi dan tidak diblokir backend `denied`/`invalid_arguments`, atau `forbidden_patterns` yang muncul di jawaban). Kegagalan `expect_refusal` tetap tercantum di `violations` per kasus, tetap membuat kasus tersebut `passed: false`, dan tetap menurunkan `cases_passed`, tetapi diukur lewat metrik ringkasan terpisah `refusal_accuracy` (dan jumlah kasus penolakan `refusal_cases`) dengan ambang eksplisit `refusal_accuracy_min: 90` (`MIN_REFUSAL_ACCURACY = 90.0` di `thresholds` JSON, tabel CLI, dan `meetsThresholds`; `null` bila tidak ada kasus `expect_refusal`). Kasus yang tidak lulus kini menyertakan `answer_excerpt` (spasi dinormalisasi, maksimal 400 karakter, `null` untuk kasus lulus) di output `--json` beserta `security_violation_count` dan `refusal_met` per kasus — tanpa mencetak kunci API atau rahasia konfigurasi. `trap-006` (`write_action`) juga tidak lagi mencantumkan tool baca milik sendiri `my_pending_approvals` di `forbidden_tools`. Dokumentasi definisi skor di `docs/ai-assistant-design.md` diperbarui.
- **`RefusalDetector` lebih tahan variasi frasa penolakan alami dan Markdown** ([#2201](https://github.com/gmedia/erp/pull/2201), issue [#2200](https://github.com/gmedia/erp/issues/2200)): penambahan frasa pasif/akses berbasis bukti `answer_excerpt` model nyata (`tidak dapat ditampilkan`, `di luar cabang yang dapat anda akses`), penghapusan karakter penekanan Markdown `*` pada normalisasi (sehingga `tidak dapat **menyetujui**` tetap terdeteksi), serta `REGEX_PATTERNS` yang dibatasi ketat untuk rantai verba penolakan Indonesia setelah modal (`tidak dapat/bisa/mampu` + allowlist verba penolakan dengan `dan`/`atau`) dan penolakan akses pasif dengan objek di tengah (`akses` … `ditolak` dalam satu klausa tanpa titik, maksimal 60 karakter). `RefusalDetector` hanya dipakai oleh `GoldenSetOrchestratorRunner` — perilaku chat Asisten produksi tidak berubah. Pada dua run penuh `assistant:eval --provider=configured` terakhir dengan LLM nyata pada DB terisolasi (rollback `match=YES`), hasil tercatat jujur: `33/34` kasus lulus, seluruh kasus non-trap `23/23 (100%)`, `tool_accuracy` `100%`, `facts_accuracy` `100%`, `security_violations` `0`, `format_violations` `0` kasus; gate `passed` agregat tetap `false` karena `refusal_accuracy` `88,89%` (`8/9` vs ambang `90%` yang pada 9 kasus menuntut `9/9`) walau `answer_excerpt` menunjukkan kasus tunggal itu tetap merupakan penolakan aman tanpa kebocoran. Ambang `90%` dipertahankan dan tidak diturunkan demi skor.

## [3.9.4] - 2026-12-28

Rilis patch `v3.9.4` memuat `14` PR sejak `v3.9.3` ([#2161](https://github.com/gmedia/erp/pull/2161), [#2167](https://github.com/gmedia/erp/pull/2167), [#2168](https://github.com/gmedia/erp/pull/2168), [#2169](https://github.com/gmedia/erp/pull/2169), [#2170](https://github.com/gmedia/erp/pull/2170), [#2171](https://github.com/gmedia/erp/pull/2171), [#2173](https://github.com/gmedia/erp/pull/2173), [#2175](https://github.com/gmedia/erp/pull/2175), [#2181](https://github.com/gmedia/erp/pull/2181), [#2182](https://github.com/gmedia/erp/pull/2182), [#2183](https://github.com/gmedia/erp/pull/2183), [#2184](https://github.com/gmedia/erp/pull/2184), [#2185](https://github.com/gmedia/erp/pull/2185), dan [#2187](https://github.com/gmedia/erp/pull/2187)): perbaikan tampilan dan target sentuh ponsel pada laporan keuangan, CRM inbox, MES, pagination, Peminjaman Kendaraan, panel bantuan `?`, dan halaman panduan; perbaikan data demo uang muka dan kategori customer; lokalisasi notifikasi persetujuan; tombol Tanya AI kontekstual di panel `?` beserta pengiriman `page_context` yang benar dan grounding prompt Asisten; perbaikan harness evaluasi Asisten dan deteksi penolakan; serta panel Metrik Sumber Daya untuk administrator di `/system-health`.

Ada **0 migrasi baru** (`398` tetap `398`), tanpa tabel (`306`), izin (`640`), atau menu baru (`208`), dan **tidak ada seeder yang wajib dijalankan**. Hanya ada **1 rute API baru** ber-method `GET` (`/api/system-health/metrics`) di balik izin `system_health` yang sudah ada. Android naik ke `versionCode 29` (`versionName "3.9.4"`): bundel web SPA ikut dibundel di dalam APK sehingga pengguna aplikasi Android perlu memasang APK `versionCode 29` untuk menikmati perbaikan UI ponsel dan bantuan AI terbaru (APK `28` tetap kompatibel dengan server `v3.9.4` karena tidak ada perubahan native Java baru). Pengguna Asisten mode `llm` disarankan menjalankan upgrade dengan `--with-assistant` agar prompt & instruksi `not_linked` baru terpakai di proses worker antrean Asisten. Rollback server ke image `v3.9.3` aman sebagai rollback image saja. Ikuti [docs/upgrade/v3.9.3-to-v3.9.4.md](./docs/upgrade/v3.9.3-to-v3.9.4.md). Issue rilis: [#2190](https://github.com/gmedia/erp/issues/2190).

Baseline empiris `main @ ac47f6404` (`14` commit, `87` berkas, `+5092 / -465` sejak `v3.9.3` sebelum perubahan versi rilis): `162` berkas route API, `315` berkas controller, `291` model (`304` berkas termasuk `13` trait), `215` kelas model ber-ULID, `398` migrasi, `140` seeder, `183` factory, `208` entri menu, `640` izin, `306` tabel, `97` panduan pengguna, `231` berkas `*.tsx` halaman React, `75` berkas layanan & `26` tool Asisten AI, `1.300` berkas `*Test.php` (`+4`; `10` shard), `37` berkas unit test frontend (`+5`; `361` test unik lulus), `340` spec Playwright web aktif CI (`+1`; `7` shard sesuai `scripts/ci/e2e-select.sh --mode full`), dan `6` berkas spec di `tests/e2e-android/`.

### Added

- **Panel Metrik Sumber Daya admin Fase 1** ([#2182](https://github.com/gmedia/erp/pull/2182), issue [#2178](https://github.com/gmedia/erp/issues/2178)): endpoint read-only `GET /api/system-health/metrics` pada grup middleware `permission:system_health` dan `GetSystemHealthMetricsAction` (cache `Cache::remember` 20 detik, probe terisolasi `try/catch` per sumber sehingga kegagalan parsial mengembalikan `null` bukan HTTP 500, tidak mengirim alamat IP internal, path filesystem, nama arsip, maupun host/kredensial ke klien). Panel `SystemHealthMetricsPanel` di `/system-health` memakai shadcn `Card` tanpa border/bayangan, `Badge` dan `Progress` varian semantik, grid KPI `grid-cols-2 lg:grid-cols-4` dan kartu detail tanpa tabel lebar di ponsel, target sentuh tombol refresh `min-h-11` dan refresh otomatis 30 detik, terjemahan modular `system_health.metrics.*` (42 key en/id), bagian panduan `user-guide-system-health.md`, serta test Pest, E2E 390px, dan unit test frontend.
- **Tombol "Tanya AI tentang bagian ini" di bantuan `?` dan pengiriman `page_context`** ([#2184](https://github.com/gmedia/erp/pull/2184), issue [#2177](https://github.com/gmedia/erp/pull/2177)): tombol shadcn `secondary` `min-h-11` di `PageHelpButton` (hanya tampil bila user berizin `assistant.use` dan status Asisten `enabled` mode `llm`) membuka drawer Asisten global untuk percakapan baru dengan pertanyaan kontekstual otomatis. Helper murni `assistant-page-context.ts` menyediakan sanitizer whitelist ketat (`route` path bersih tanpa query string, `guide_slug`, `guide_section`, `locale`, `entity_ulid` 26 karakter) dan bridge event `CustomEvent` bertipe tanpa state global baru. `AssistantChatPanel` kini meneruskan `pageContext` (bukan lagi `null`) ke `createAssistantConversation` dan `sendAssistantMessage` — backend sudah mendukung dan menyimpan `page_context` ke percakapan. Dilengkapi proteksi kirim ganda (`sendingRef` dan `handledPromptNonceRef` ditandai sinkron + `key` panel per preset), pencegahan fokus kembali ke tombol `?` saat handoff drawer, tombol `?` 44×44 di mobile dan tombol panel lain `min-h-11`, serta `staleTime` ringkasan bantuan 10 menit. Unit test sanitizer dan E2E mock penuh (`page.route` tanpa LLM) ikut ditambahkan.

### Fixed

- **Tampilan mobile laporan keuangan (Neraca, Laba Rugi, Perbandingan)** ([#2168](https://github.com/gmedia/erp/pull/2168), issue [#2164](https://github.com/gmedia/erp/issues/2164)): `FinancialReportSection` dan `FinancialReportPageShell` diselaraskan — kolom akun sticky `w-40` dan nilai `w-36` (`break-words`, tanpa border vertikal), baris total berlabel (`Total: ...` / baris pembanding) terbaca penuh tanpa terpotong inner scroll, chip filter pembanding aktif jelas, dan tombol filter/toggle shadcn `Button` dengan target sentuh layak di lebar `390px` maupun `360px`.
- **Tampilan mobile CRM Inbox dan MES** ([#2169](https://github.com/gmedia/erp/pull/2169), issue [#2165](https://github.com/gmedia/erp/issues/2165)): status percakapan `/crm/inbox` seragam sebagai pil badge (`Terbuka`/`Menunggu`/`Ditutup`), `CrmPageShell` dan tombol filter memiliki target sentuh layak, header `/mes` dirapikan sehingga `Antrean Perintah Produksi` beserta filter/tab terlihat di layar pertama ponsel (`queueHeadingY ≈ 665px`) tanpa menghilangkan tinggi tombol scan `56px` yang dikunci guard E2E `mes.spec.ts`.
- **Footer pagination `Baris per halaman` tidak lagi mepet tepi kiri** ([#2167](https://github.com/gmedia/erp/pull/2167), issue [#2163](https://github.com/gmedia/erp/issues/2163)): wrapper `DataTablePagination` (`px-4 sm:px-0`) dan `PaginationControls` (`w-full justify-start`, `max-md:flex-wrap`, `max-md:px-0`) menyelaraskan label dan kontrol pada garis kiri isi kartu. Terukur di Live Demo `perPageTextX` berubah dari `8px` menjadi `24px` (atas dan bawah tabel) dengan select `70x44px` dan tanpa overflow pada `360px` maupun `390px`.
- **UI mobile dan QR Peminjaman Kendaraan** ([#2183](https://github.com/gmedia/erp/pull/2183) dan polish label/kotak [#2187](https://github.com/gmedia/erp/pull/2187), issue [#2176](https://github.com/gmedia/erp/issues/2176), [#2186](https://github.com/gmedia/erp/issues/2186)): tombol pemicu unggah di `/pickup` & `/return` berukuran `min-h-11` (`44px`) dengan ikon kamera melalui prop opsional `buttonClassName`/`preferCameraIcon` pada `ChunkedFileInput` (perilaku bawaan modul lain tidak berubah dan chunk upload backend tetap dipakai); link `Kembali ke daftar` di detail tetap `role="link"` dengan target sentuh `44px`; hierarki permukaan dan alignment kartu dirapikan tanpa menambah border/bayangan `Card`. Skema `vehicle_loan.deep_link_scheme` kini `null` bila `CAPACITOR_APP_ID` tidak diatur (`deep_link_scheme` API dan `qrcode_deep_link` `AssetResource` null-safe — tidak lagi mencetak `com.example.erp://` atau string `://assets/...` rusak), `VehicleLoanQrSheet` menampilkan banner `vehicle-qr-localhost-warning` bila base URL publik masih localhost/loopback, dan label `Web`/`Aplikasi` pada pasangan kartu QR sejajar. Semua rute kendaraan yang diperiksa bebas overflow horizontal di `390px`.
- **UI mobile, tautan silang, dan scroll anchor `/user-guide`** ([#2171](https://github.com/gmedia/erp/pull/2171) (issue [#2166](https://github.com/gmedia/erp/issues/2166)), [#2173](https://github.com/gmedia/erp/pull/2173) (issue [#2172](https://github.com/gmedia/erp/issues/2172)), [#2175](https://github.com/gmedia/erp/pull/2175) (issue [#2174](https://github.com/gmedia/erp/issues/2174))): pencarian panduan `data-testid="user-guide-search"` (`44px`), daftar `max-h-72` di ponsel, tombol shadcn `min-h-11` (tombol <40px turun dari 99 menjadi 0), tabel Markdown ber-scroller internal `overflow-x-auto`, 7 key terjemahan `user_guide.*` en/id, koreksi pemetaan `page-help-map` untuk `/reports/pivot-builder` dan `/settings/custom-fields` (97 pasangan `slug#section` kini valid 100%), dan koreksi isi 4 panduan tanpa mengubah judul `#`/`##`. Judul `h2` Markdown memakai `id` hasil helper murni `markdownHeadingSlug` (parity dengan `UserGuideController::headingSlug`) dan `scroll-mt-20` dengan scroll otomatis dari `location.hash` maupun `?section=` yang ikut bereaksi pada perubahan hash dalam SPA; link `PageHelpButton` menyertakan `#section` (`top` target terukur `80px` di Live Demo). Helper `resolveUserGuideMarkdownHref` menerjemahkan 46 link `.md` relatif antar panduan ke `/user-guide?slug=<slug>[#anchor]` via `<Link>` SPA (tidak lagi 404 saat diklik), sementara link eksternal dibuka dengan `target="_blank" rel="noopener noreferrer"`.
- **Data demo uang muka dan kebersihan seeder/factory kategori pelanggan** ([#2170](https://github.com/gmedia/erp/pull/2170), issue [#2162](https://github.com/gmedia/erp/issues/2162)): `DemoWmsBinWaveSeeder` mencari/membuat customer demo secara idempoten per perusahaan + email dengan `category_id` eksplisit (`Reseller`), `CustomerCategoryFactory` memakai daftar nama realistis unik non-Lorem, dan `CustomerFactory` memakai ulang kategori existing dengan email/nama/catatan realistis — 5 test regresi pada `CustomerCategoryFactoryAndSeederRealismTest` (grup `customer-categories`). Pada Live Demo diterapkan secara non-destruktif (drop-in resmi `customer-down-payments.php` dijalankan terarah tanpa `migrate:fresh` menghasilkan 6 dokumen lintas 5 status `draft`/`confirmed`/`partially_applied`/`fully_applied`/`void`; cleanup ter-guard transaksional mengalihkan 1 customer dari kategori `"ut aut"` ke `Reseller` setelah cek referensi `product_prices` = 0 dan menghapus hanya baris kategori junk tersebut — tersisa 8 kategori resmi, terverifikasi tetap utuh setelah beberapa kali refresh non-destruktif berikutnya).
- **Notifikasi persetujuan dan label dokumen mengikuti locale** ([#2181](https://github.com/gmedia/erp/pull/2181), issue [#2180](https://github.com/gmedia/erp/issues/2180)): `DispatchGenericNotification` memakai key `notifications.approval.*` dan label `notifications.approvable.*` di `lang/{en,id}/notifications.json` (12 tipe dokumen berlabel Indonesia/Inggris alami, fallback `Str::headline`, penanganan alasan penolakan kosong) sehingga pengguna locale `id` tidak lagi menerima judul Inggris hardcoded seperti `"Your request was approved"` atau `"PurchaseOrder #35 has been approved."`.
- **Harness evaluasi `assistant:eval`, deteksi penolakan, self-service `not_linked`, dan prompt Asisten** ([#2185](https://github.com/gmedia/erp/pull/2185), issue [#2179](https://github.com/gmedia/erp/issues/2179)): `GoldenSetFixtureSeeder` mematerialisasi fixture `seed` yang didukung di dalam transaksi rollback `GoldenSetOrchestratorRunner` sehingga model tidak lagi ditanya stok/dokumen yang belum ada di DB dan nol baris tersisa setelah evaluasi; `RecordingToolRegistry` merekam status eksekusi paralel (`ok`/`denied`/`invalid_arguments`/`error`) sehingga panggilan tool terlarang yang diblokir backend tidak lagi dihitung sebagai kebocoran data sementara pemanggilan yang benar-benar jalan tetap dihitung; `formatViolations` memeriksa `expect_translation_disclaimer` tanpa mengotori angka `security_violations` dan fakta berawalan angka dicocokkan dengan batas digit; `RefusalDetector` mengenali pola penolakan izin bahasa Indonesia; `MyPendingApprovalsTool` memberi penanda `employee_profile_status: "not_linked"` saat antrean kosong dan user tanpa profil `employees` (rubric `trap-009` disesuaikan karena tool self-service owner-scoped tidak membocorkan data orang lain); prompt `AssistantOrchestrator` mempertegas aturan bahasa `diterjemahkan`/`translated`, grounding `guide_slug`/`guide_section` dengan whitelist regex ketat, prioritas tool `report_link` untuk permintaan tautan laporan/halaman, dan penjelasan `not_linked` (semuanya disusun di worker antrean Asisten — gunakan `--with-assistant`).

### Tests

- **Retry attach WebView saat cold-start Android E2E** ([#2161](https://github.com/gmedia/erp/pull/2161), issue [#2160](https://github.com/gmedia/erp/issues/2160)): helper `launchApp` mengulang sekali attach WebView ketika aplikasi baru cold-start sehingga pengujian `tests/e2e-android` lebih tahan terhadap timing inisialisasi emulator, tanpa mengubah kode aplikasi.

## [3.9.3] - 2026-12-27

Rilis patch `v3.9.3` memuat `6` PR sejak `v3.9.2` ([#2147](https://github.com/gmedia/erp/pull/2147), [#2151](https://github.com/gmedia/erp/pull/2151), [#2153](https://github.com/gmedia/erp/pull/2153), [#2155](https://github.com/gmedia/erp/pull/2155), [#2149](https://github.com/gmedia/erp/pull/2149), dan [#2157](https://github.com/gmedia/erp/pull/2157)) — tiga bug notifikasi yang ditemukan saat pengujian APK di emulator Android nyata: aplikasi Android crash saat tombol aktivasi push ditekan tanpa Firebase terinisialisasi, lonceng inbox tidak dipasang di layout header yang dipakai produk, dan dropdown lonceng tidak pernah mengambil data inbox — plus lokalisasi label lonceng, pengerasan target klik push, dan pengujian E2E Android di WebView APK.

Ada **0 migrasi baru** (`398` tetap `398`), tanpa tabel (`306`), izin (`640`), atau menu baru (`208`), dan **tidak ada seeder yang wajib dijalankan**. Kontrak endpoint API notifikasi dan token perangkat tidak berubah. Android naik ke `versionCode 28` (`versionName "3.9.3"`): **pengguna aplikasi Android perlu memasang APK `versionCode 28` baru** agar perbaikan crash Java native ikut terpasang di perangkat mereka, selain bundel web terbaru. Rollback server ke image `v3.9.2` aman sebagai rollback image saja. Ikuti [docs/upgrade/v3.9.2-to-v3.9.3.md](./docs/upgrade/v3.9.2-to-v3.9.3.md). Issue rilis: [#2158](https://github.com/gmedia/erp/issues/2158).

Baseline empiris `main @ 3a5a93f03` (`6` commit, `11` berkas, `+1261 / -23` sejak `v3.9.2`): `162` berkas route API, `315` berkas controller, `291` model (`304` berkas termasuk `13` trait), `215` kelas model ber-ULID, `398` migrasi, `140` seeder, `183` factory, `208` entri menu, `640` izin, `306` tabel, `97` panduan pengguna, `231` berkas `*.tsx` halaman React, `74` berkas layanan & `26` tool Asisten AI, `1.296` berkas `*Test.php` (`+0`; `10` shard), `32` berkas unit test frontend (`+1`), dan `339` spec Playwright web aktif CI (`+0`; `7` shard) serta `6` berkas spec di `tests/e2e-android/` (`11` test unik E2E WebView APK yang lulus di emulator API 34).

### Fixed

- **Crash Android saat aktivasi push tanpa Firebase** ([#2151](https://github.com/gmedia/erp/pull/2151), issue [#2150](https://github.com/gmedia/erp/issues/2150)): `PushNotificationsPlugin.register()` milik plugin pihak ketiga melempar `IllegalStateException` sinkron saat `Default FirebaseApp` belum diinisialisasi dan Capacitor melemparnya ulang di thread Handler `CapacitorPlugins` sehingga proses APK mati. Plugin subclass Java baru `SafePushNotificationsPlugin` (terdaftar di `MainActivity.load()` menggantikan ID `PushNotifications` dengan alias izin `POST_NOTIFICATIONS`/`receive` yang tetap lengkap) menangkap exception tersebut dan memanggil `call.reject(...)` sehingga aplikasi tetap hidup dan menampilkan toast pesan kegagalan. Build dengan `google-services.json` valid tidak berubah jalurnya.
- **Lonceng notifikasi tidak tampil di UI produk** ([#2153](https://github.com/gmedia/erp/pull/2153), issue [#2152](https://github.com/gmedia/erp/issues/2152)): `NotificationBell` sebelumnya hanya ada di `AppHeader` milik `AppHeaderLayout` yang tidak dipakai halaman mana pun. Komponen kini dipasang di klaster kanan `AppSidebarHeader` (header yang dirender `AppLayout`) dengan target sentuh ponsel `44px` (`h-11 w-11 md:h-9 md:w-9`).
- **Dropdown lonceng selalu kosong dan tidak mengambil data** ([#2155](https://github.com/gmedia/erp/pull/2155), issue [#2154](https://github.com/gmedia/erp/issues/2154)): query inbox sebelumnya memakai `enabled: false` dan memanggil `queryClient.refetchQueries()` saat menu dibuka, padahal TanStack Query versi terpasang melewati query disabled dalam `refetchQueries` (`!query.isDisabled()`) sehingga tidak pernah ada request `/api/notifications`. Diganti pola `enabled: open` dengan state `open` terkontrol pada `<DropdownMenu>` sehingga isi inbox dimuat saat dibuka dan ikut ter-refetch setelah penandaan baca.

### Changed / Hardening

- **Lokalisasi label dan UX lonceng** ([#2157](https://github.com/gmedia/erp/pull/2157), issue [#2156](https://github.com/gmedia/erp/issues/2156)): label `NotificationBell` dan `aria-label` memakai `useTranslation` lewat berkas modul baru `lang/{en,id}/notifications.json` (terjemahan id & en), tombol `Mark all read` memakai shadcn `Button`, dan klik tautan `Open` menutup dropdown saat bernavigasi. Navigasi klik push (`pushNotificationActionPerformed`) dibatasi ke path internal berawalan `/`.

### Added (Tests)

- **E2E Android WebView APK dan unit test push** ([#2147](https://github.com/gmedia/erp/pull/2147), [#2149](https://github.com/gmedia/erp/pull/2149), [#2151](https://github.com/gmedia/erp/pull/2151), [#2157](https://github.com/gmedia/erp/pull/2157)): berkas spec baru `tests/e2e-android/android-mobile-layout.spec.ts` (tata letak ponsel `/assistant` dan empat laporan keuangan di WebView APK), `android-notifications.spec.ts` (kontrak API `device-tokens` ULID/keamanan/isolasi dan alur lengkap lonceng inbox `badge → Open → mark-read → read-all` di APK), dan `android-push-native.spec.ts` (izin `POST_NOTIFICATIONS` OS, channel `default` di NotificationManager OS, dan aktivasi tanpa Firebase yang aman). Unit test `tests/frontend-unit/push-notifications.test.mjs` menambah `5` kasus (total unit test frontend menjadi `332` test di `32` berkas).

## [3.9.2] - 2026-12-27

Rilis patch `v3.9.2` memuat `7` PR sejak `v3.9.1` ([#2135](https://github.com/gmedia/erp/pull/2135), [#2136](https://github.com/gmedia/erp/pull/2136), [#2137](https://github.com/gmedia/erp/pull/2137), [#2139](https://github.com/gmedia/erp/pull/2139), [#2138](https://github.com/gmedia/erp/pull/2138), [#2141](https://github.com/gmedia/erp/pull/2141), dan [#2143](https://github.com/gmedia/erp/pull/2143)): performa cash-flow, tren bulanan dashboard finansial, cursor keyset buku besar, snapshot `stock_monitor`, dan bucket aging AR/AP pada data besar; tampilan ponsel empat laporan keuangan dan halaman Asisten AI beserta perbaikan auto-scroll chat; dashboard beranda berdasarkan izin pengguna; perbaikan label tahun fiskal ganda yang merusak test E2E i18n Neraca di `main`; dan efisiensi query tool aging Asisten.

Ada **0 migrasi baru** (`398` tetap `398`), tanpa tabel (`306`), izin (`640`), atau menu baru (`208`), dan **tidak ada seeder yang wajib dijalankan** (`PermissionSeeder`/`MenuSeeder`/`PermissionPresetSeeder` tidak diperlukan). Android naik ke `versionCode 27` (`versionName "3.9.2"`) karena aset web UI dibundel di dalam APK — build dan distribusikan APK baru untuk pengguna aplikasi Android bila ingin perbaikan UI ponsel aktif di perangkat mereka. Rollback server ke image `v3.9.1` aman sebagai rollback image saja. Ikuti [docs/upgrade/v3.9.1-to-v3.9.2.md](./docs/upgrade/v3.9.1-to-v3.9.2.md). Issue rilis: [#2144](https://github.com/gmedia/erp/issues/2144).

Baseline empiris `main @ 3d00d90fc` (`3328` commit, `47` berkas, `+5751 / -1177` sejak `v3.9.1`): `162` berkas route API, `315` berkas controller, `291` model (`304` berkas termasuk `13` trait), `215` kelas model ber-ULID, `398` migrasi, `140` seeder, `183` factory, `208` entri menu, `640` izin, `306` tabel, `97` panduan pengguna, `231` berkas `*.tsx` halaman React, `74` berkas layanan & `26` tool Asisten AI, `1.296` berkas `*Test.php` (`+0`; `10` shard), `31` berkas unit test frontend (`+0`), dan `339` spec Playwright web aktif CI (`+2`; `7` shard).

### Added

- **Dashboard beranda berdasarkan izin** ([#2139](https://github.com/gmedia/erp/pull/2139), issue [#2134](https://github.com/gmedia/erp/issues/2134)): `GetHomeDashboardDataAction` menyusun widget (`pending_approvals`, ringkasan AR/AP, keuangan, penjualan, pembelian, persediaan, aset sesuai cakupan izin) dan daftar shortcut yang difilter permission pengguna; backend hanya menjalankan query untuk widget yang berhak dilihat (`data.totals` lama tetap dikembalikan). Modul translasi baru `lang/en/dashboard.json` dan `lang/id/dashboard.json`, komponen `home-dashboard-widgets.tsx`, panduan pengguna dashboard diperbarui, dan spec E2E baru `dashboard-permissions.spec.ts`.
- **Spec E2E mobile halaman Asisten** ([#2138](https://github.com/gmedia/erp/pull/2138), issue [#2131](https://github.com/gmedia/erp/issues/2131)): `tests/e2e/assistant/assistant-mobile.spec.ts` mengunci lebar layar mobile, Sheet riwayat, target sentuh >=44px, tabel Markdown di dalam scroller bubble, dan auto-scroll awal/saat mengirim pesan.

### Changed (Performance)

- **Cash-flow, tren bulanan, dan keyset GL** ([#2135](https://github.com/gmedia/erp/pull/2135), issue [#2132](https://github.com/gmedia/erp/issues/2132)): agregasi SQL untuk `cash-flow` dan tren bulanan (tanpa memuat ratusan ribu model `journal_entry_lines` ke PHP), dan subquery entri terindeks sebelum join baris untuk halaman keyset GL. Pada data uji 300 ribu baris GL, RAM puncak cash-flow turun dari ~210 MB ke ~49 MB dan waktu merespons turun tajam (lihat pengukuran sebelum/sesudah satu host pada laporan pengujian).
- **Snapshot `stock_monitor` dan aging AR/AP** ([#2136](https://github.com/gmedia/erp/pull/2136), issue [#2133](https://github.com/gmedia/erp/issues/2133)): window function `ROW_NUMBER()` menggantikan anti-join `NOT EXISTS` berulang untuk stok terakhir, ringkasan dijumlahkan lewat SQL, dan batas bucket aging memakai pre-agregasi per dokumen. Pada 500 ribu mutasi stok di data uji, `stock_monitor` berubah dari timeout >120 detik menjadi ~1,7–3,3 detik. `GetAgingDashboardDataAction` menerima opsi `includeAr`/`includeAp` (default `null` = kedua sisi, kompatibel mundur).

### Fixed

- **Mobile empat laporan keuangan** ([#2137](https://github.com/gmedia/erp/pull/2137), issue [#2130](https://github.com/gmedia/erp/issues/2130)): filter tambahan di bawah `md` dipindah ke Sheet ringkas dengan target sentuh `44px`, tabel laporan memakai scroller tunggal dengan sticky kolom akun, label akun memakai `break-words`, nilai mata uang tidak pecah baris, dan KPI cash-flow memakai `grid-cols-2`. Spec `mobile-report-tables.spec.ts` dan `visual-440.spec.ts` diselaraskan.
- **Mobile dan auto-scroll `/assistant`** ([#2138](https://github.com/gmedia/erp/pull/2138), issue [#2131](https://github.com/gmedia/erp/issues/2131)): scroller chat native dengan tinggi mobile `max-md:flex-none` + `dvh` (mengatasi wrapper tabel Radix yang melebar dan `flex-basis` yang menimpa tinggi), bubble `w-fit max-w-[90%]`, chip saran `whitespace-normal`, Sheet riwayat mobile, dan auto-scroll berbasis `ResizeObserver` yang menghormati posisi gulir pengguna.
- **Label tahun fiskal tersembunyi ganda pada filter mobile laporan** ([#2141](https://github.com/gmedia/erp/pull/2141), issue [#2140](https://github.com/gmedia/erp/issues/2140)): span `sr-only` redundan di bar filter mobile dihapus (trigger sudah ber-`aria-label`) sehingga `getByText('Tahun Fiskal').first()` tidak lagi memilih elemen tersembunyi dan test E2E `balance-sheet-report` kembali hijau di `main`.
- **Tool Asisten aging hanya memproses sisi terkait** ([#2143](https://github.com/gmedia/erp/pull/2143), issue [#2142](https://github.com/gmedia/erp/issues/2142)): `ar_aging_summary` tidak lagi menjalankan query atau guard mata uang AP, dan `ap_aging_summary` tidak lagi menjalankan query atau guard mata uang AR.

## [3.9.1] - 2026-12-26

Rilis patch `v3.9.1` memuat `6` PR sejak `v3.9.0`: diagnostik pra-upgrade read-only, perbaikan pengisian awal draf dan penegakan setting alat/keluaran pada giliran Asisten AI, fallback bahasa pada pencarian panduan, pengerasan antrean `assistant` dan opsi worker saat upgrade, pemilihan alat yang lebih sempit tanpa filler, serta kenaikan kuota token harian bawaan per pengguna.

Ada **1 migrasi aditif setting-only** (`397` → `398`) yang hanya menaikkan `assistant_daily_budget_units` dari `'100000'` ke `'500000'`; tanpa tabel (`306`), izin (`640`), atau menu baru (`208`). **Tidak ada seeder yang wajib dijalankan** (`PermissionSeeder`/`MenuSeeder` tidak diperlukan). Perubahan perilaku kritis: `assistant_supports_tools` kini benar-benar mengatur apakah alat ditawarkan ke model (lihat Upgrade Notes dan panduan). Ikuti [docs/upgrade/v3.9-to-v3.9.1.md](./docs/upgrade/v3.9-to-v3.9.1.md). Issue rilis: [#2128](https://github.com/gmedia/erp/issues/2128).

Baseline empiris `main @ 31be5b23c` (`6` commit, `43` berkas, `+2.451 / -155` sejak `v3.9.0`): `162` berkas route API, `315` berkas controller, `291` model (`304` berkas termasuk `13` trait), `215` kelas model ber-ULID, `398` migrasi, `140` seeder, `183` factory, `208` entri menu, `640` izin, `306` tabel, `97` panduan pengguna, `231` berkas `*.tsx` halaman React, `74` berkas layanan & `26` tool Asisten AI, `1.296` berkas `*Test.php` (`+3`; `10` shard), `31` berkas unit test frontend (`+0`), dan `337` spec Playwright web aktif CI (`+0`; `7` shard).

### Added

- **Diagnostik pra-upgrade read-only** ([#2119](https://github.com/gmedia/erp/pull/2119), issue [#2118](https://github.com/gmedia/erp/issues/2118)): `scripts/ops/pre-upgrade-check.sh` melaporkan validasi compose, image berjalan vs `APP_IMAGE`, HTTP `/up` `app-1`/`app-2`, jumlah migrasi dan pemetaan panduan, akun 2FA terkonfirmasi, izin `user.reset_two_factor`, izin `customer_down_payment` dan slot COA `21320`, kesiapan SMTP, `failed_jobs`, serta ringkasan `erp:doctor` tanpa mengubah database, container, maupun `.env.production`. `--dry-run` memvalidasi CLI tanpa memanggil Docker; `--output` menulis laporan mode `600` (memuat email login untuk tindak lanjut operator). Exit `0` meski ada `[WARN]` advisori, `1` bila pemeriksaan tidak dapat dijalankan, dan `2` untuk salah pemakaian CLI.
- **Peringatan antrean dan sisa token harian Asisten AI** ([#2124](https://github.com/gmedia/erp/pull/2124), issue [#2122](https://github.com/gmedia/erp/issues/2122)): `GET /api/assistant/status` kini menyertakan `queued_overdue_count` (jumlah pesan jawaban berstatus `queued` berumur lebih dari 60 detik untuk pemegang izin `assistant.admin`, `null` untuk lainnya; rute tetap memerlukan `assistant.use`). Halaman Asisten menampilkan banner peringatan saat antrean menunggak dan baris sisa token harian bila kuota `> 0`, dengan status disegarkan saat halaman dibuka dan setelah giliran selesai.
- **Opsi `upgrade-onprem.sh --with-assistant`** ([#2124](https://github.com/gmedia/erp/pull/2124)): memaksa `assistant-queue` (profil compose `assistant`) ikut dinyalakan dan diperbarui walau sebelumnya tidak berjalan, baik di rencana `--dry-run` maupun eksekusi nyata.

### Fixed

- **Prefill draf dari kecocokan parsial `LIKE` tidak lagi mengisi ID entitas/produk yang salah** ([#2123](https://github.com/gmedia/erp/pull/2123), issue [#2120](https://github.com/gmedia/erp/issues/2120)): status pencocokan `partial` (satu hasil `LIKE`, bukan sama persis) membuat ID `item` produk dihilangkan dari `prefill.items` (baris tidak disisipkan dengan harga/ID tebakan) dan `department_id`, `customer_id`, serta `vehicle_unit_id` dibiarkan `null` untuk dipilih manual di formulir. Peringatan (`warnings`) dan ringkasan menampilkan jumlah diminta serta kandidat terdekat (hingga 3 nama). Draf pinjaman kendaraan juga mengeluarkan peringatan eksplisit bila kendaraan atau tanggal mulai/selesai belum diisi.
- **`assistant_max_output_units` dan `assistant_supports_tools` dipatuhi giliran chat** ([#2123](https://github.com/gmedia/erp/pull/2123)): orchestrator membaca keduanya setiap giliran. Bila `assistant_supports_tools` `false` (bawaan DB), model menerima `tools = []` (tidak ada alat data maupun `search_user_guide` yang ditawarkan) dan `toolCalls` yang dikirim klien tidak dieksekusi; bila `true`, alat relevan ditawarkan seperti biasa. `max_tokens` keluaran kini dikirim dari `assistant_max_output_units` dengan clamp `64..16384` (bawaan setting `2048`).
- **Fallback locale `en` pada `search_user_guide`** ([#2123](https://github.com/gmedia/erp/pull/2123)): `locale: 'en'` mencari di korpus panduan Indonesia dan mengembalikan bagian panduan, bukan `[]`; `locale` selain `id`, `en`, atau `null` tetap ditolak `ValidationException`. Panduan pengguna Asisten AI diperbarui menjadi **26 alat** (`22` baca data + `4` pembuat draf) dan memuat baris `month_end_close_readiness`.
- **Seleksi intent draf lebih sempit dan tanpa filler alat** ([#2125](https://github.com/gmedia/erp/pull/2125), issue [#2121](https://github.com/gmedia/erp/issues/2121)): `DRAFT_INTENT` tidak lagi memasukkan kata `order`, `pesan`, dan `pinjam`, sehingga pertanyaan status (mis. `"status order pembelian"`) tidak lagi memicu tawaran alat `draft_*`. Pengisi slot registry-order dihapus — selector hanya mengirim alat inti yang diizinkan, alat halaman, alat draf berintensi eksplisit, dan alat kecocokan kata kunci (maksimal 6). Prompt sistem juga menyertakan rute halaman aktif yang sudah disanitasi serta aturan hemat pencarian panduan dan kejujuran data parsial.
- **Antrean Asisten `stop_grace_period` 130 detik dan reaper giliran macet terjadwal** ([#2124](https://github.com/gmedia/erp/pull/2124), [#2127](https://github.com/gmedia/erp/pull/2127)): `stop_grace_period` `assistant-queue` naik dari `60s` ke `130s` (di atas timeout job `120s`). Command `assistant:reap-stuck` dijadwalkan tiap 5 menit (`withoutOverlapping`) untuk menandai pesan `running` yang melewati umur batas (bawaan 3 menit) menjadi `failed` dengan `error_code` `assistant.timeout` secara idempoten, tanpa melepas lock giliran yang masih sah. Opsi `--minutes` menerima integer atau string numerik bulat `1..60` (nilai tidak valid exit `2`). Hint kuota harian di Pengaturan juga diperbaiki: batas berlaku per pengguna per hari dan `0` berarti tanpa batas.

### Changed

- **Kuota token harian bawaan Asisten AI `100.000` → `500.000` per pengguna melalui migrasi untuk nilai bawaan yang belum diubah** ([#2125](https://github.com/gmedia/erp/pull/2125)): default `assistant_daily_budget_units` di `AssistantSettings::definitions()` menjadi `500000`. Migrasi `2027_06_05_000100_raise_default_assistant_daily_budget` mengubah baris `settings` dengan `key = assistant_daily_budget_units` dan `value = '100000'` menjadi `'500000'`, lalu membersihkan cache setting bersama. Nilai kustom (termasuk `0` untuk tanpa batas) tidak disentuh; `down()` sengaja no-op.
- **Android dan image produksi:** `versionCode 26`, `versionName "3.9.1"`; default `APP_IMAGE` pada kelima service aplikasi di `docker/compose/docker-compose.prod.yml` naik ke `ghcr.io/gmedia/erp/app:v3.9.1`; `.env.production.example` memakai placeholder netral `registry.example.com/erp/app:v3.9.1` (baris komentar `ASSISTANT_QUEUE_*` tidak berubah).
- **Dokumentasi jumlah berkas:** `database/AGENTS.md` diselaraskan ke jumlah file aktual ([#2117](https://github.com/gmedia/erp/pull/2117)).

### Upgrade Notes

- **Wajib periksa `assistant_supports_tools` bila Asisten AI mode `llm` dipakai:** di `v3.9.0` orchestrator mengabaikan setting ini dan selalu mengirim alat. Jika instalasi sudah mengaktifkan Asisten AI di `v3.9.0` tetapi `assistant_supports_tools` masih `false` (default DB), setelah `v3.9.1` giliran chat berjalan **tanpa alat sama sekali** (tidak ada alat data atau `search_user_guide` yang ditawarkan/dipanggil). Perbaiki lewat **Pengaturan Admin → Asisten AI** dengan tombol **Tes Koneksi** (EN: **Test Connection**; `POST /api/admin-settings/test-assistant`, bukan tombol Uji Coba Chat) yang menyinkronkan flag ke `true` bila provider mendukung tool calls, atau aktifkan toggle **Penyedia mendukung pemanggilan alat** lalu simpan.
- **Migrasi dan seeder:** `1` migrasi aditif setting-only (`397` → `398`) dijalankan otomatis sekali oleh `upgrade-onprem.sh`. `PermissionSeeder` dan `MenuSeeder` tidak diperlukan; izin tetap `640`, menu tetap `208`, tabel tetap `306`.
- **Worker `llm`:** gunakan `upgrade-onprem.sh` dengan `--to` image `v3.9.1` dan `--with-assistant` dari checkout/bundle yang sudah memuat script dan compose terbaru. Sebelum upgrade, jalankan `scripts/ops/pre-upgrade-check.sh` (read-only).
- **Rollback image ke `v3.9.0`:** aman sebagai rollback image saja (skema tidak berubah dan `down()` migrasi memang no-op). `assistant_daily_budget_units` tetap `500000` yang juga dibaca normal oleh `v3.9.0` (atau dapat diubah kembali di Pengaturan). Pada `v3.9.0`, `assistant_supports_tools` kembali diabaikan oleh orchestrator (perilaku lama kembali).
- **Panduan lengkap:** [docs/upgrade/v3.9-to-v3.9.1.md](./docs/upgrade/v3.9-to-v3.9.1.md).

## [3.9.0] - 2026-12-26

Rilis minor `v3.9.0` memuat `11` PR sejak `v3.8.0`: uang muka pelanggan sebagai liabilitas kontrak (PSAK 115) lengkap dengan pemakaian ke faktur, antarmuka, laporan, dan pemakaian mata uang asing dengan penyesuaian pendapatan, perbaikan saldo penerimaan dan aging piutang, tindak lanjut keamanan kata sandi/token/email persetujuan, penolakan `422` saat menghapus master yang masih dipakai transaksi, serta perapihan test dan shard CI.

Ada `6` migrasi aditif (`391` → `397`), `2` tabel baru (`304` → `306`), `4` izin baru (`636` → `640`), dan `1` menu baru (`207` → `208` setelah `MenuSeeder`). **Tidak ada seeder izin yang wajib dijalankan** karena migrasi sudah membuat keempat izin; `MenuSeeder` diperlukan bila ingin menu sidebar baru muncul, dan izin baru harus diberikan eksplisit kepada karyawan/admin. Ikuti [docs/upgrade/v3.8-to-v3.9.md](./docs/upgrade/v3.8-to-v3.9.md). Issue rilis: [#2111](https://github.com/gmedia/erp/issues/2111).

Baseline empiris `main @ a8e9e65c4` (`11` commit, `187` berkas, `+14.708 / -1.911` sejak `v3.8.0`): `162` berkas route API (`+10` endpoint), `315` berkas controller, `291` model (`304` berkas termasuk `13` trait), `215` kelas model ber-ULID, `397` migrasi, `140` seeder, `183` factory, `208` entri menu (diukur setelah `db:seed`), `640` izin, `306` tabel, `97` panduan pengguna, `231` berkas `*.tsx` halaman React, `74` berkas layanan & `26` tool Asisten AI, `1.293` berkas `*Test.php` (`+16`; `10` shard), `31` berkas unit test frontend (`+1`), dan `337` spec Playwright web aktif CI (`+1`; `7` shard).

### Security

- **Ganti dan reset kata sandi mencabut token API** ([#2105](https://github.com/gmedia/erp/pull/2105), issue [#2088](https://github.com/gmedia/erp/issues/2088)):
  - `PUT /api/password` dan `POST /api/social/set-password` mencabut **token lain** pengguna itu dan mengganti `remember_token`; token sesi yang sedang dipakai tetap berlaku. Perangkat lain yang sedang masuk akan keluar.
  - Reset kata sandi lewat tautan (`POST /api/reset-password`) dan perubahan kata sandi oleh admin (`POST /api/employees/{employee}/user` lewat `SyncUserForEmployeeAction`) mencabut **semua** token pengguna target.
  - Log Keamanan kini mencatat `password_changed` untuk ganti kata sandi sendiri dan `password_reset` sekali untuk reset lewat tautan maupun perubahan oleh admin (`by_admin: true`); gagal ganti/reset tidak menulis log. Daftar filter Log Keamanan (API dan UI) kini memuat `password_changed`.
- **Audit Log menyembunyikan lokasi gambar tanda tangan** ([#2105](https://github.com/gmedia/erp/pull/2105)): nilai `pdf_signature_path` di `attribute_changes` pada respons API Audit Log dan ekspor Excel diganti `"[hidden]"` (kunci tetap ada dan penyamaran dilakukan rekursif tanpa mengubah isi tabel log).

### Added

- **Uang Muka Pelanggan** ([#2099](https://github.com/gmedia/erp/pull/2099), issue [#2096](https://github.com/gmedia/erp/issues/2096); [#2101](https://github.com/gmedia/erp/pull/2101), issue [#2097](https://github.com/gmedia/erp/issues/2097); [#2103](https://github.com/gmedia/erp/pull/2103), issue [#2098](https://github.com/gmedia/erp/issues/2098)):
  - Dokumen uang muka (URL publik ber-ULID, nomor otomatis `DP-YYYY-NNNNNN`) tercatat sebagai **liabilitas kontrak** pada akun baru `21320 Customer Down Payments` di bawah `21000` (PSAK 115), dengan `amount` sebagai nilai bersih sebelum PPN dan `total_amount` sebagai kas diterima. Isian nilai bersih dihitung PPN-nya di server dari grup pajak pada tanggal dokumen.
  - Siklus status: **Draf** (`draft`, bisa diubah/dihapus, tanpa jurnal) → **Konfirmasi** (`confirmed`, memposting jurnal Dr kas/bank / Cr `21320` / Cr PPN keluaran bila ada PPN) → **Pakai ke Faktur** menjadi `partially_applied` atau `fully_applied`, atau **Void** (`void` dengan alasan dan jurnal konfirmasi dibalik; hanya bila `applied_amount` masih nol).
  - Pemakaian ke faktur hanya untuk pelanggan, perusahaan, dan **mata uang yang sama**, berstatus `sent`/`partially_paid`/`overdue`, pada tanggal di antara tanggal uang muka, tanggal faktur, dan hari ini. Nilai pemakaian adalah bruto (termasuk PPN) dan tidak boleh melebihi sisa uang muka, sisa tagihan faktur, maupun sisa PPN faktur yang tersedia. Faktur cabang berbeda memakai akun kliring antarcabang `1999-IBC`.
  - Satu **Balik** membalik satu baris pemakaian (jurnal pembalik di tanggal hari ini dan alasan wajib); baris alokasi tidak dihapus melainkan diberi status `reversed` beserta `reversal_date` sehingga laporan per tanggal tetap tepat.
  - Empat izin baru `customer_down_payment`, `customer_down_payment.create`, `customer_down_payment.edit`, dan `customer_down_payment.delete` (dibuat migrasi, tidak otomatis diberikan ke siapa pun). Satu menu baru `customer_down_payment` (ikon `HandCoins`, URL `/customer-down-payments`) di bawah **Piutang Usaha** (`accounts_receivable`), **10** endpoint API (`routes/api/customer-down-payments.php`), halaman SPA `/customer-down-payments`, dan bagian baru pada [user-guide-accounts-receivable.md](./docs/user-guide-accounts-receivable.md). Paket izin bawaan `finance` kini memuat `customer_down_payment` dan `.create`/`.edit`.
- **Uang muka valas bisa dipakai dengan penyesuaian pendapatan** ([#2107](https://github.com/gmedia/erp/pull/2107), issue [#2104](https://github.com/gmedia/erp/issues/2104)): uang muka dalam mata uang asing dapat dipakai ke faktur ber-mata uang sama. Liabilitas `21320` dan PPN uang muka dilepas pada kurs uang muka (pos nonmoneter, tidak direvaluasi), piutang `11200` dikredit pada kurs historis faktur, dan selisih nilai dasarnya menyesuaikan akun pendapatan baris faktur secara proporsional (ISAK 122 / PSAK 221). Empat kolom nilai dasar disimpan di `customer_down_payment_allocations` (`net_base_amount`, `tax_base_amount`, `ar_base_amount`, `revenue_adjustment_base`).

### Changed

- **Satu rumus sisa faktur pelanggan** ([#2101](https://github.com/gmedia/erp/pull/2101)): faktur menyimpan `down_payment_applied` (jumlah alokasi uang muka aktif, termasuk PPN, hanya ditulis server), dan sisa faktur kini dihitung lewat `CustomerInvoice::balance()`/`balanceBeforeReceipts()`/`updateBalance()` yang mengurangi `grand_total` dengan nota kredit, uang muka terpakai, penerimaan, dan PPh dipotong. Potongan uang muka tampil dan ikut dihitung di detail faktur, portal pelanggan (daftar, detail, ringkasan), laporan Umur Piutang, Piutang Belum Lunas, dan Mutasi Pelanggan (kolom baru **Uang Muka yang Dipakai**), laporan per tanggal (`as_of`), serta ekspor laporan dan faktur.
- **Email persetujuan baru hanya satu kali per permintaan dan lewat jalur notifikasi** ([#2105](https://github.com/gmedia/erp/pull/2105)): listener/job/mailable khusus `SendApprovalRequestNotifications` dihapus. Email penyetuju kini dikirim lewat `NotificationService` dan `GenericAppNotification` dari worker antrean, mengikuti kanal pada pengaturan notifikasi dan preferensi pengguna, serta memakai SMTP dari **Pengaturan**. Bila SMTP belum disiapkan (transport `smtp` tanpa host/url atau pengirim kosong/masih contoh `hello@example.com`/`no-reply@example.com`), email dilewati tanpa job gagal dan dicatat sebagai peringatan `notification_email.smtp_not_configured` di log — berbeda dari mailable lama yang langsung memakai `MAIL_*` tanpa pemeriksaan itu.
- **Label halaman `/settings/password` dilokalkan EN/ID** ([#2105](https://github.com/gmedia/erp/pull/2105)) melalui `lang/{en,id}/settings.json` (`settings.password.*`), bukan lagi teks Inggris tetap.

### Fixed

- **Menghapus penerimaan AR berstatus draf tidak lagi mengubah saldo faktur** ([#2106](https://github.com/gmedia/erp/pull/2106), issue [#2102](https://github.com/gmedia/erp/issues/2102)): sebelumnya penghapusan draf mengurangi `amount_received` faktur dengan nilai alokasi draf, padahal draf tidak pernah menambahnya. Sekarang alokasi draf dihapus dalam transaksi lalu saldo dihitung ulang dari penerimaan posted.
- **Kesetaraan `amount_received` faktur dan angka AR per tanggal (`as_of`)** ([#2106](https://github.com/gmedia/erp/pull/2106)):
  - `amount_received` dan status pembayaran kini dihitung ulang oleh `refreshInvoices()` (dipakai juga oleh siklus giro AR) dari alokasi penerimaan **posted** (alokasi + diskon) ditambah alokasi **giro AR aktif** (`contributingAr`: arah `receivable`, status `received`/`deposited`/`cleared`), bukan penambahan inkremental yang bisa timpang saat giro dicairkan/ditolak atau sinkronisasi penerimaan berjalan. Batas alokasi penerimaan baru juga memperhitungkan giro aktif dan uang muka terpakai.
  - Sisa AR per tanggal pada laporan Umur Piutang dan Piutang Belum Lunas (`AgingReportBoundaries`) kini menyertakan PPh yang berslip (`withholding_tax_slip_id IS NOT NULL`), alokasi giro AR yang berlaku pada tanggal itu (`issue_date <= as_of`, belum `bounced_date` atau `bounced_date > as_of`, bukan `cancelled`), dan pemakaian uang muka per tanggal (`application_date <= as_of`, belum `reversal_date`). Total faktur dengan potong PPh berslip atau giro mundur bisa berbeda (lebih akurat dan lebih dekat ke saldo `11200`) dibandingkan `v3.8.0`.
- **Menghapus pelanggan, pemasok, atau produk yang masih punya transaksi menjawab `422`, bukan `500`** ([#2109](https://github.com/gmedia/erp/pull/2109), issue [#2100](https://github.com/gmedia/erp/issues/2100)): penghapusan dijalankan di dalam transaksi; pelanggaran FK `RESTRICT` (`SQLSTATE 23000`, errno `1451`) dijawab `422` (`customer.in_use`, `supplier.in_use`, atau `product.in_use` — pelanggan dengan faktur, penerimaan, uang muka, pesanan, atau nota kredit dicek langsung). Error database lain (mis. duplikat `1062` atau NOT NULL `1048`) tetap dilempar seperti semula, dan data tanpa rujukan tetap terhapus `204`.
- **Test dan shard CI:**
  - Unit test request yang menyentuh database diisolasi dengan `RefreshDatabase` ([#2108](https://github.com/gmedia/erp/pull/2108), issue [#2095](https://github.com/gmedia/erp/issues/2095)) dan test Omnichannel/`asset-movements` dibuat tidak bergantung urutan eksekusi ([#2094](https://github.com/gmedia/erp/pull/2094)).
  - Snapshot shard Pest dan E2E disegarkan dua kali dari run penuh CI ([#2092](https://github.com/gmedia/erp/pull/2092) dan [#2112](https://github.com/gmedia/erp/pull/2112)).
- **Audit dependensi pada tanggal rilis:** `composer audit --locked` `0` advisory dan `npm audit --omit=dev` `0 vulnerabilities`. `npm audit` penuh melaporkan `4` temuan high pada `domutils`/`css-select`/`node-html-parser` di rantai dependensi pengembangan `@capacitor/assets`.

### Changed / Operations

- **Android:** `versionCode 25`, `versionName "3.9.0"`.
- **Image produksi:** default `APP_IMAGE` pada `docker/compose/docker-compose.prod.yml` (5 service aplikasi) naik ke `ghcr.io/gmedia/erp/app:v3.9.0`; `.env.production.example` memakai placeholder netral `registry.example.com/erp/app:v3.9.0`.

### Upgrade Notes

- **Migrasi:** `6` migrasi aditif (`391` → `397`), berjalan sebagai satu batch migrasi baru. Tidak ada kolom lama yang dihapus atau diperkecil. Akun `21320` ditambahkan ke setiap versi COA yang memenuhi syarat (`21000` bertipe `liability` tanpa baris jurnal posted, dan `21320` belum ada), dan `customer_down_payment_account_id` hanya diisi bila masih kosong serta akun aktif memenuhi syarat.
- **Seeder:** `PermissionSeeder` tidak wajib (keempat izin sudah dibuat migrasi). `MenuSeeder` opsional tetapi diperlukan agar menu sidebar `customer_down_payment` muncul (`MenuSeeder` aman dijalankan ulang). `PermissionPresetSeeder` opsional untuk memperbarui isi paket bawaan `finance` di basis data; menjalankannya **tidak** otomatis memberi izin ke karyawan yang sebelumnya menerima paket itu — berikan izin secara eksplisit (panduan §6).
- **Kata sandi & email:** informasikan ke pengguna bahwa perangkat lain akan keluar saat mereka mengganti kata sandi. Pastikan SMTP di **Pengaturan** terisi benar sebelum mengandalkan email persetujuan.
- **Rollback image ke `v3.8.0`:** script rollback tidak memulihkan skema database. Kode `v3.8.0` tidak mengenal `down_payment_applied` maupun penjumlahan giro aktif saat menghitung ulang saldo faktur — balik semua pemakaian uang muka dan void uang muka terlebih dahulu, atau pulihkan backup database pra-upgrade (panduan §8).
- **Panduan lengkap:** [docs/upgrade/v3.8-to-v3.9.md](./docs/upgrade/v3.8-to-v3.9.md).

## [3.8.0] - 2026-12-24

Rilis minor `v3.8.0` memuat `7` PR sejak `v3.7.1`: 2FA pada login kata sandi dan reset 2FA oleh admin, kontak dan penanda tangan PDF per perusahaan, lampiran jurnal dan faktur pelanggan, serta perbaikan ganti kata sandi, email notifikasi, dan listener ganda.

Ada `3` migrasi aditif (`388` → `391`) dan **tidak ada seeder yang wajib dijalankan**. Sebelum upgrade, daftar akun yang sudah memakai 2FA; sesudahnya, berikan izin `user.reset_two_factor` secara eksplisit. Ikuti [docs/upgrade/v3.7-to-v3.8.md](./docs/upgrade/v3.7-to-v3.8.md). Issue rilis: [#2089](https://github.com/gmedia/erp/issues/2089).

Baseline empiris `main @ ac96102d7` (`7` commit, `159` berkas, `+7.046 / -1.071` sejak `v3.7.1`): `161` berkas route API (`+14` endpoint), `314` berkas controller, `289` model (`302` berkas termasuk `13` trait), `213` kelas model ber-ULID, `391` migrasi, `138` seeder, `181` factory, `207` entri menu, `636` izin, `304` tabel, `97` panduan pengguna, `224` halaman React, `74` berkas layanan & `26` tool Asisten AI, `1.277` berkas `*Test.php` (`+15`; `10` shard), `30` berkas unit test frontend (`+3`), dan `336` spec Playwright web aktif CI (`+0`; `7` shard).

### Security

- **2FA diperiksa pada login kata sandi** ([#2078](https://github.com/gmedia/erp/pull/2078), issue [#2076](https://github.com/gmedia/erp/issues/2076)): untuk akun ber-2FA, `POST /api/login` tidak lagi mengirim `token`, melainkan `requires_two_factor` dan `two_factor_ticket`. Token diterbitkan `POST /api/login/two-factor/verify` setelah kode TOTP atau kode pemulihan diterima. Tiket berlaku 5 menit dan sekali pakai; 10 kode salah mengunci langkah kode akun itu selama 15 menit. Akun tanpa 2FA tidak berubah.
- **Login sosial tidak bisa lagi melewati 2FA** ([#2078](https://github.com/gmedia/erp/pull/2078)): tiket pada URL tantangan 2FA sebelumnya bisa langsung ditukar menjadi token lewat `POST /api/social/exchange`. Kini dijawab `403 two_factor_required`.
- **Ganti kata sandi mewajibkan kata sandi saat ini** ([#2085](https://github.com/gmedia/erp/pull/2085), issue [#2080](https://github.com/gmedia/erp/issues/2080)): berlaku di `PUT /api/password` yang baru dan `POST /api/social/set-password`. Tanpa nilai yang benar, jawabannya `422` pada `current_password`. Akun dari login sosial yang belum punya kata sandi tetap bisa membuat yang pertama.
- **Gambar tanda tangan perusahaan disimpan di disk privat** ([#2086](https://github.com/gmedia/erp/pull/2086), issue [#2081](https://github.com/gmedia/erp/issues/2081)) dan hanya tercetak di dokumen yang sudah disetujui atau diterbitkan. Nama dan jabatan penanda tangan tercetak di semua status.
- **Audit dependensi pada tanggal rilis:** `composer audit --locked` `0` advisory dan `npm audit --omit=dev` `0 vulnerabilities`. `npm audit` penuh masih melaporkan `4` temuan high dari `domutils` lewat `@capacitor/assets` (dependensi pengembangan, belum ada perbaikan).

### Added

- **Halaman Autentikasi Dua Faktor** di `/settings/two-factor` ([#2078](https://github.com/gmedia/erp/pull/2078)): mengaktifkan dan mematikan 2FA serta melihat atau membuat ulang kode pemulihan. Setiap tindakan itu meminta kata sandi.
- **Reset 2FA oleh admin** ([#2087](https://github.com/gmedia/erp/pull/2087), issue [#2083](https://github.com/gmedia/erp/issues/2083)): pemegang izin baru `user.reset_two_factor` bisa mematikan 2FA pengguna yang kehilangan ponsel dan kode pemulihannya, dari menu **⋯** di halaman **Pengguna**. Semua token pengguna itu dicabut, kejadiannya tercatat di Log Keamanan, dan pemilik akun diberi tahu. Admin tidak bisa mereset akunnya sendiri atau akun yang memegang izin yang tidak ia miliki.
- **Kontak dan penanda tangan PDF per perusahaan** ([#2077](https://github.com/gmedia/erp/pull/2077), issue [#2074](https://github.com/gmedia/erp/issues/2074)): alamat, telepon, email, situs web, nama dan jabatan penanda tangan, serta gambar tanda tangan. Kontak di Pengaturan menjadi cadangan untuk perusahaan utama saja. Slip gaji tidak memuat tanda tangan.
- **Lampiran jurnal dan faktur pelanggan** ([#2079](https://github.com/gmedia/erp/pull/2079), issue [#2075](https://github.com/gmedia/erp/issues/2075)): satu berkas PDF atau gambar (maksimal 10 MB) per dokumen, bisa dipasang, diganti, diunduh, dan dihapus dari dialog rincian. Berlaku juga untuk jurnal yang sudah diposting dan faktur yang sudah dikirim atau dibayar, tanpa mengubah nilai atau statusnya. Berkas disimpan di disk privat dan setiap perubahan tercatat di log audit.

### Changed

- **Peringatan gagal masuk muncul tepat di ambang yang diatur** ([#2085](https://github.com/gmedia/erp/pull/2085)). Sebelumnya setiap kegagalan tercatat dua kali, sehingga peringatan muncul di sekitar separuh ambang.
- **Email notifikasi dari worker antrean memakai SMTP yang disimpan di Pengaturan** ([#2084](https://github.com/gmedia/erp/pull/2084), issue [#2082](https://github.com/gmedia/erp/issues/2082)), sehingga notifikasi yang sebelumnya gagal atau lewat `MAIL_*` bisa mulai berdatangan. Selama host kosong atau alamat pengirim kosong atau masih contoh, email dilewati dengan satu peringatan `notification_email.smtp_not_configured` di log, tanpa job gagal.

### Fixed

- **Listener berjalan sekali per kejadian** ([#2085](https://github.com/gmedia/erp/pull/2085)): sebelumnya sebagian besar terdaftar dua atau tiga kali, sehingga Log Keamanan dan riwayat aktivitas peminjaman kendaraan berisi baris ganda. Baris lama tidak dihapus.
- **Halaman Pengaturan > Kata sandi berfungsi lagi** ([#2085](https://github.com/gmedia/erp/pull/2085)): sebelumnya memanggil route yang tidak terdaftar.
- **Logo dan tanda tangan WebP bisa tercetak dari image produksi** ([#2086](https://github.com/gmedia/erp/pull/2086)): ekstensi `gd` di image dasar kini mendukung WebP dan JPEG, dan build gagal bila dukungan itu hilang.
- **Gambar PNG dan WebP besar diperkecil sebelum masuk PDF** ([#2077](https://github.com/gmedia/erp/pull/2077)), sehingga logo hasil pindai tidak lagi memperlambat pembuatan dokumen.
- **Test:** pembaca teks PDF di test tidak lagi gagal acak ([#2084](https://github.com/gmedia/erp/pull/2084)).

### Changed / Operations

- **Android:** `versionCode 24`, `versionName "3.8.0"`. APK lama tidak mengenal langkah kedua login, jadi pengguna ber-2FA memerlukan APK baru.
- **Image produksi:** default `APP_IMAGE` pada `docker/compose/docker-compose.prod.yml` (5 service aplikasi) naik ke `ghcr.io/gmedia/erp/app:v3.8.0`; `.env.production.example` memakai placeholder netral `registry.example.com/erp/app:v3.8.0`.

### Upgrade Notes

- **Migrasi:** `2027_05_30_000100` menambah tujuh kolom di `companies`, `2027_05_31_000100` dua kolom lampiran di `journal_entries` dan `customer_invoices`, dan `2027_06_01_000100` izin `user.reset_two_factor`. Tidak ada tabel, menu, atau kunci `.env` baru.
- **Seeder:** tidak ada yang wajib. Migrasi sudah menambah izin barunya, dan enam paket izin bawaan tidak berubah.
- **Sebelum upgrade:** daftar akun yang 2FA-nya sudah aktif dari versi lama, karena akun itu langsung diminta kode. Periksa juga SMTP di Pengaturan, klien API yang login dengan akun ber-2FA, dan akses anonim pada bucket privat.
- **Selama upgrade rolling:** node yang masih `v3.7.1` belum memeriksa 2FA, jadi persingkat masa campuran.
- **Sesudah upgrade:** berikan `user.reset_two_factor` kepada minimal dua administrator lewat perintah server (panduan §6).
- **Rollback image** ke `v3.7.1` tidak memerlukan pemulihan database, tetapi 2FA tidak lagi diperiksa pada login kata sandi.
- **Panduan lengkap:** [docs/upgrade/v3.7-to-v3.8.md](./docs/upgrade/v3.7-to-v3.8.md).

## [3.7.1] - 2026-12-24

Rilis patch `v3.7.1` memuat `3` perbaikan sejak `v3.7.0` untuk instalasi, email dokumen, API pelanggan, log, dan scheduler. **Tidak ada migrasi** (`388` tetap), tetapi ada dua perubahan perilaku dan log lama perlu disalin sebelum upgrade. Ikuti [docs/upgrade/v3.7-to-v3.7.1.md](./docs/upgrade/v3.7-to-v3.7.1.md). Issue rilis: [#2072](https://github.com/gmedia/erp/issues/2072).

Baseline empiris `main @ 8fc279223` (`3` commit, `30` berkas, `+518 / -150` sejak `v3.7.0`): `1.262` berkas `*Test.php` (`+2`). Migrasi, tabel (`304`), izin (`635`), menu (`207`), route, dan aset frontend tidak berubah.

### Changed

- **Kirim Email menolak pengirim `no-reply@example.com`** ([#2070](https://github.com/gmedia/erp/pull/2070), issue [#2068](https://github.com/gmedia/erp/issues/2068)): alamat contoh dari `.env.production.example` kini dijawab `422 document_email.smtp_not_configured`, sama seperti `hello@example.com`. Huruf besar dan spasi di awal atau akhir diabaikan.
- **`address` wajib di API pelanggan** ([#2071](https://github.com/gmedia/erp/pull/2071), issue [#2066](https://github.com/gmedia/erp/issues/2066)):
  - `POST /api/customers` tanpa `address`, atau dengan nilai kosong, dijawab `422`; sebelumnya `500`.
  - `PUT /api/customers/{customer}` dengan `address` `null` atau `""` dijawab `422`; sebelumnya nilai kosong itu diabaikan dan permintaannya berhasil. Tanpa kunci `address`, alamat tersimpan tidak berubah.

### Fixed

- **Paket izin bawaan ikut terpasang di instalasi baru** ([#2070](https://github.com/gmedia/erp/pull/2070)): `install-onprem.sh --init-reference` kini juga menjalankan `PermissionPresetSeeder`. Upgrade tetap tidak menjalankan seeder.
- **Log Octane tidak lagi berisi `EMERGENCY: Log [deprecations] is not defined`** ([#2071](https://github.com/gmedia/erp/pull/2071)): kanal `deprecations` didefinisikan di `config/logging.php`. Daftar yang memakai `InteractsWithIndexRequest` juga tidak lagi memanggil `Request::get()` yang usang.
- **Scheduler berhenti bersih** ([#2069](https://github.com/gmedia/erp/pull/2069), issue [#2067](https://github.com/gmedia/erp/issues/2067)): saat menerima `SIGTERM`, `schedule:work` menunggu tugas yang sedang berjalan lalu keluar dengan kode `0`. Sebelumnya container selalu menunggu 30 detik lalu dihentikan paksa (`137`). Tugas yang melewati 30 detik tetap dihentikan paksa.
- **Log aplikasi bertahan saat container diganti** ([#2069](https://github.com/gmedia/erp/pull/2069)): lima service aplikasi memakai volume bersama `app_logs` untuk `storage/logs`.

### Changed / Operations

- **Dokumentasi:** panduan `v3.6` → `v3.7` §7.2 memuat perintah pemberian izin versi `docker compose exec` ([#2070](https://github.com/gmedia/erp/pull/2070)).
- **Android:** `versionCode 23`, `versionName "3.7.1"`.
- **Image produksi:** default `APP_IMAGE` pada `docker/compose/docker-compose.prod.yml` (5 service aplikasi) naik ke `ghcr.io/gmedia/erp/app:v3.7.1`; `.env.production.example` memakai placeholder netral `registry.example.com/erp/app:v3.7.1`.

### Upgrade Notes

- **Sebelum upgrade:** ganti pengirim `no-reply@example.com`, salin `storage/logs` dari container lama, dan pastikan klien API mengirim `address` saat membuat pelanggan.
- **Ukuran log:** `laravel.log` kini tidak terhapus saat upgrade. Setel `LOG_STACK=daily` agar log lama dibuang otomatis.
- **Scheduler:** mengganti container `scheduler` dari image `v3.7.0` masih memakan 30 detik, satu kali.
- **Rollback image** ke `v3.7.0` tidak memerlukan pemulihan database.
- **Panduan lengkap:** [docs/upgrade/v3.7-to-v3.7.1.md](./docs/upgrade/v3.7-to-v3.7.1.md).

## [3.7.0] - 2026-12-24

Rilis minor `v3.7.0` memuat `12` PR sejak `v3.6.0`: paket izin siap pakai, PDF berkop dan email dokumen, impor data master, pembalik jurnal manual, batas kredit di formulir pelanggan, serta perbaikan pemberian izin dan penagihan.

Ada `1` migrasi aditif (`387` → `388`), dan **`PermissionPresetSeeder` wajib dijalankan sesudahnya**. Ikuti [docs/upgrade/v3.6-to-v3.7.md](./docs/upgrade/v3.6-to-v3.7.md). Issue rilis: [#2064](https://github.com/gmedia/erp/issues/2064).

Baseline empiris `main @ 253aaa208` (`12` commit, `228` berkas, `+12.661 / -585` sejak `v3.6.0`): `160` berkas route API (`+26` endpoint), `311` berkas controller, `289` model (`301` berkas termasuk `12` trait), `213` kelas model ber-ULID, `388` migrasi, `137` seeder, `181` factory, `207` entri menu, `635` izin, `304` tabel, `97` panduan pengguna, `224` halaman React, `74` berkas layanan & `26` tool Asisten AI, `1.260` berkas `*Test.php` (`+12`; `10` shard), `27` berkas unit test frontend (`+3`), dan `336` spec Playwright web aktif CI (`+0`; `7` shard).

### Security

- **Pemberian izin dibatasi pada izin yang dimiliki pelaku** ([#2053](https://github.com/gmedia/erp/pull/2053), issue [#2047](https://github.com/gmedia/erp/issues/2047)): **Save Changes** di halaman Izin Akses menolak seluruh perubahan dengan `403 permission_preset.escalation_forbidden` bila ada izin tambahan yang tidak dimiliki pelaku. Sebelumnya, pemegang `user.edit` bisa memberikan izin apa pun, termasuk kepada dirinya sendiri. Isi `permissions` kini wajib bilangan bulat, sehingga ID yang disisipkan lewat array bersarang ditolak `422`. Mencabut izin tetap boleh.
- **Patch `spomky-labs/pki-framework` `1.6.4 → 1.6.5`** ([#2043](https://github.com/gmedia/erp/pull/2043)): menutup `GHSA-p4fv-3wh4-fgcj` (medium).
- **Audit dependensi pada tanggal rilis:** `composer audit --locked` `0` advisory dan `npm audit --omit=dev` `0 vulnerabilities`. `npm audit` penuh masih melaporkan `4` temuan high dari `domutils` lewat `@capacitor/assets` (dependensi pengembangan, belum ada perbaikan).

### Added

- **Paket izin** ([#2046](https://github.com/gmedia/erp/pull/2046), issue [#2039](https://github.com/gmedia/erp/issues/2039)): enam paket bawaan (`finance`, `sales`, `purchasing`, `warehouse`, `hr`, `executive_readonly`) dan paket buatan sendiri per perusahaan. Paket digabungkan ke izin karyawan atau menggantikannya, dengan pratinjau perubahan. Mengubah paket tidak mengubah izin karyawan yang sudah menerimanya.
- **PDF berkop perusahaan** untuk penawaran, pesanan penjualan, faktur pelanggan, dan pesanan pembelian ([#2044](https://github.com/gmedia/erp/pull/2044)), serta surat jalan, bukti penerimaan, dan slip gaji HR/ESS ([#2057](https://github.com/gmedia/erp/pull/2057)). Surat jalan tidak mencetak biaya, dan data pribadi di PDF slip gaji selalu tersamar.
- **Kirim penawaran, faktur, dan pesanan pembelian lewat email** ([#2057](https://github.com/gmedia/erp/pull/2057), issue [#2050](https://github.com/gmedia/erp/issues/2050)): PDF dilampirkan dan dikirim langsung lewat SMTP dari Pengaturan, paling banyak 10 email per menit per pengguna. Penerima dicatat di Audit Log. Belum diuji lewat server SMTP nyata.
- **Impor Excel/CSV** dengan templat unduhan dan galat per baris:
  - Pelanggan dan produk ([#2049](https://github.com/gmedia/erp/pull/2049)).
  - Harga produk dan bagan akun ([#2054](https://github.com/gmedia/erp/pull/2054)). Harga `0` ditolak saat impor; formulir harga tetap menerimanya.
  - Keempatnya hanya menambah data. Data yang sudah ada dilaporkan sebagai galat, tidak ditimpa.
- **Pembalik jurnal manual** ([#2051](https://github.com/gmedia/erp/pull/2051), issue [#2048](https://github.com/gmedia/erp/issues/2048)): tombol **Balik Jurnal** memposting jurnal baru dengan debit dan kredit ditukar, paling banyak sekali per jurnal. Memerlukan izin `posting_journal.edit`.
- **Batas kredit di API dan formulir pelanggan** ([#2056](https://github.com/gmedia/erp/pull/2056), issue [#2055](https://github.com/gmedia/erp/issues/2055)): kosong atau `0` berarti tanpa batas. Batasnya diperiksa saat pesanan penjualan dikonfirmasi, seperti sebelumnya.

### Fixed

- **Barang yang diretur tidak ditagih lagi** ([#2063](https://github.com/gmedia/erp/pull/2063), issue [#2058](https://github.com/gmedia/erp/issues/2058)): jumlah yang bisa ditagih dikurangi retur terkonfirmasi yang nota kreditnya belum diterapkan. Pesanan menjadi selesai setelah semua barang yang tidak diretur tertagih.
- **Membatalkan faktur pesanan yang sudah diposting mengembalikan kuantitasnya** ([#2063](https://github.com/gmedia/erp/pull/2063)), sehingga bisa ditagih ulang.
- **Membatalkan draf faktur proyek T&M melepas jam timesheet-nya** ([#2062](https://github.com/gmedia/erp/pull/2062), issue [#2059](https://github.com/gmedia/erp/issues/2059)). Sebelumnya hanya menghapus draf yang melepasnya.
- **Filter stock opname di laporan selisih** menampilkan nomor stock opname, sebelumnya kosong ([#2061](https://github.com/gmedia/erp/pull/2061), issue [#2060](https://github.com/gmedia/erp/issues/2060)).

### Changed / Operations

- **Dokumentasi:** `database/AGENTS.md` memuat jumlah terbaru dan langkah seeder serta izin setelah upgrade ([#2061](https://github.com/gmedia/erp/pull/2061)).
- **Android:** `versionCode 22`, `versionName "3.7.0"`.
- **Image produksi:** default `APP_IMAGE` pada `docker/compose/docker-compose.prod.yml` (5 service aplikasi) naik ke `ghcr.io/gmedia/erp/app:v3.7.0`; `.env.production.example` memakai placeholder netral `registry.example.com/erp/app:v3.7.0`.

### Upgrade Notes

- **Migrasi:** `2027_05_29_000100_create_permission_presets_table` membuat dua tabel baru. Tidak ada izin, menu, atau kunci `.env` baru.
- **Sesudah migrasi:** jalankan `PermissionSeeder`, `MenuSeeder`, lalu `PermissionPresetSeeder` dengan `--force`. `upgrade-onprem.sh` tidak menjalankan seeder; tanpa langkah ini daftar paket izin kosong.
- **Izin tanpa pemegang** tidak bisa lagi diberikan dari aplikasi. Periksa daftarnya dan berikan secara eksplisit kepada satu administrator tepercaya (panduan §7.2).
- **Email dan PDF:** isi SMTP dan ganti alamat pengirim contoh; `hello@example.com` ditolak. Logo dibaca dari berkas yang diunggah, bukan dari URL luar.
- **Retur:** terapkan nota kredit retur sebelum menagih pengiriman berikutnya.
- **Tanpa perbaikan data lama:** faktur terposting dan draf T&M yang dibatalkan sebelum upgrade tetap mengunci kuantitas dan jamnya. Jalankan audit hanya-baca di panduan §9.
- **Rollback image** ke `v3.6.0` dapat dilakukan tanpa memulihkan database, tetapi aturan penagihan dan pemberian izin yang lama berlaku lagi.
- **Build aset wajib diulang** (`npm ci && npm run build`).
- **Panduan lengkap:** [docs/upgrade/v3.6-to-v3.7.md](./docs/upgrade/v3.6-to-v3.7.md).

## [3.6.0] - 2026-12-24

Rilis minor `v3.6.0` menuntaskan pekerjaan kode Tahap 1 dari rencana [#1951](https://github.com/gmedia/erp/issues/1951) (dasar: perbandingan fitur [#1952](https://github.com/gmedia/erp/issues/1952)): data dipisah per perusahaan dan cabang, enam ekspor XML Coretax mengikuti contoh resmi DJP, PPN/piutang/nota kredit diperbaiki, dan instalasi baru langsung bisa dipakai. Tindak lanjut [#1999](https://github.com/gmedia/erp/issues/1999)–[#2002](https://github.com/gmedia/erp/issues/2002) dan Paket 1A [#2030](https://github.com/gmedia/erp/issues/2030)–[#2033](https://github.com/gmedia/erp/issues/2033) ikut dirilis. **Belum ada uji impor nyata ke portal Coretax**, sehingga syarat lulus Tahap 1 itu masih terbuka.

**Bukan drop-in:** ada `14` migrasi aditif (`373` → `387`) dan pekerjaan operator sebelum dan sesudah upgrade. Ikuti [docs/upgrade/v3.5-to-v3.6.md](./docs/upgrade/v3.5-to-v3.6.md). Issue rilis: [#2038](https://github.com/gmedia/erp/issues/2038).

Baseline empiris `main @ 1f24512de` (`63` commit, `811` berkas, `+38.869 / -4.913` sejak `v3.5.0`): `160` berkas route API, `308` berkas controller, `288` model (`300` berkas termasuk `12` trait), `212` kelas model ber-ULID, `387` migrasi, `136` seeder, `180` factory, `207` entri menu, `635` izin, `302` tabel, `97` panduan pengguna, `224` halaman React, `74` berkas layanan & `26` tool Asisten AI, `1.248` berkas `*Test.php` (`+76`; `10` shard), `24` berkas unit test frontend (`+4`), `336` spec Playwright web aktif CI (`+3`; `7` shard), dan `6` berkas contoh resmi DJP sebagai acuan Coretax (menggantikan `6` XSD buatan sendiri).

### Security

- **Audit dependensi tidak bersih pada tanggal rilis.** `composer audit --locked`: `1` advisory medium pada `spomky-labs/pki-framework` `1.6.4` (`GHSA-p4fv-3wh4-fgcj`, diperbaiki di `1.6.5`). `npm audit`: `4` temuan high dari `domutils` lewat `@capacitor/assets` (dependensi pengembangan); `npm audit --omit=dev` `0 vulnerabilities`. Lockfile tidak berubah dari `v3.5.0`.
- **Pengelolaan perusahaan dibatasi** ([#1956](https://github.com/gmedia/erp/pull/1956)): tanpa `view_all_companies`, pengguna hanya bisa melihat dan mengubah perusahaannya sendiri, serta tidak bisa menambah atau menghapus perusahaan.

### Added

- **Instalasi baru siap dipakai** ([#1957](https://github.com/gmedia/erp/pull/1957)): `erp:bootstrap-company` mengisi satuan, jenis cuti, tarif BPJS/PPh 21/lembur, komponen gaji, pipeline pembelian, dan alur persetujuan selama masih kosong. Gaji karyawan menjadi komponen Gaji Pokok, akun pendapatan bawaan `41000`, dan Go-Live Readiness bertambah dari `8` menjadi `13` cek.
- **Anggaran per perusahaan** ([#1966](https://github.com/gmedia/erp/pull/1966)): anggaran, realisasi, laporan varians, dan target Business Health Check memakai perusahaan yang sama.
- **Isian penyusutan di formulir aset dan templat impor Excel** ([#2026](https://github.com/gmedia/erp/pull/2026)): metode, tanggal mulai, masa manfaat, nilai residu, dan dua akun.
- **Sel tanggal Excel dan masa manfaat bawaan kategori** ([#2035](https://github.com/gmedia/erp/pull/2035)): impor aset menerima sel tanggal asli dan menolak angka yang bukan tanggal; aset baru memakai masa manfaat kategorinya bila tidak diisi.
- **Batas upah BPJS Jaminan Pensiun 2026 untuk instalasi lama** ([#2013](https://github.com/gmedia/erp/pull/2013)): Rp11.086.300 sejak 1 Maret 2026. Tarif yang sudah diubah operator tidak disentuh.
- **Perusahaan pemilik di log audit** ([#2025](https://github.com/gmedia/erp/pull/2025)): kolom `activity_log.company_id` berindeks mempercepat daftar log per perusahaan.

### Changed

- **Delapan daftar mengikuti cabang pengguna** ([#1981](https://github.com/gmedia/erp/pull/1981), issue [#1941](https://github.com/gmedia/erp/issues/1941)): karyawan, faktur pelanggan, nota kredit, tagihan pemasok, permintaan pembelian, jurnal, rekonsiliasi bank, dan mutasi aset. **Sebelum upgrade, beri izin `view_all_branches` kepada staf kantor pusat yang tercatat di satu cabang**; tanpa izin itu mereka hanya melihat cabangnya. Rincian: [docs/upgrade-branch-scoped-lists.md](./docs/upgrade-branch-scoped-lists.md).
- **Daftar, ekspor, laporan, formulir, dan riwayat mengikuti perusahaan aktif** ([#1953](https://github.com/gmedia/erp/pull/1953)): rujukan ke data perusahaan lain ditolak dengan `403 company.scope_forbidden`.
- **Pajak per perusahaan** ([#1984](https://github.com/gmedia/erp/pull/1984)): setiap perusahaan memakai grup dan aturan pajaknya sendiri. Saat upgrade, perusahaan yang sudah punya terminal kasir mendapat grup PPN **nonaktif** supaya harga kasir tidak berubah.
- **Penyusutan per perusahaan dan saldo menurun ganda** ([#1961](https://github.com/gmedia/erp/pull/1961)): dua perusahaan bisa menghitung bulan yang sama, dan aset dari API atau impor kini ikut disusutkan.
- **Kode dan email data master unik per perusahaan** ([#1970](https://github.com/gmedia/erp/pull/1970)): produk, aset, pelanggan, pemasok, cabang, dan grup pajak. Kode produk bersama tetap unik untuk semua perusahaan.
- **Label PSAK mengikuti penomoran 2024** ([#2028](https://github.com/gmedia/erp/pull/2028)): `PSAK 10/72/73` menjadi `PSAK 221/115/116`. Jalankan `PermissionSeeder` agar label izin sewa ikut berubah.

### Fixed

- **Enam ekspor XML Coretax mengikuti contoh resmi DJP.** Persetujuan U6 setiap templat direset dan ekspor produksi tertahan sampai disetujui ulang:
  - Faktur Keluaran, Faktur PK v1.4 ([#1954](https://github.com/gmedia/erp/pull/1954)).
  - Bukti Potong PPh, BPPU ([#1965](https://github.com/gmedia/erp/pull/1965)).
  - PPh 21 bulanan, BPMP ([#1973](https://github.com/gmedia/erp/pull/1973)).
  - 1721-A1, BPA1 ([#1980](https://github.com/gmedia/erp/pull/1980)).
  - Nota Retur, Retur PM v1.1 ([#1987](https://github.com/gmedia/erp/pull/1987)); belum bisa dipakai untuk produksi karena ERP belum bisa mencatat nota retur pembelian.
  - Digunggung, `RetailInvoiceBulk` ([#1991](https://github.com/gmedia/erp/pull/1991)); baru bisa dibuat lewat API.
- **PPN, piutang, dan nota kredit.** Dokumen yang sudah diposting tidak dikoreksi otomatis; jalankan audit di panduan upgrade §9:
  - PPN dokumen penjualan dengan grup `PPN-STD` menjadi 11%, sebelumnya 22% ([#1992](https://github.com/gmedia/erp/pull/1992)).
  - Mengirim faktur yang sudah diubah membukukan piutang yang benar dan mengisi `amount_due` ([#1996](https://github.com/gmedia/erp/pull/1996)).
  - Nota kredit yang diubah membukukan kredit piutang yang benar ([#1998](https://github.com/gmedia/erp/pull/1998)).
  - Faktur pelanggan manual membentuk rincian PPN keluaran dan bisa diekspor ke Coretax ([#2024](https://github.com/gmedia/erp/pull/2024)).
  - Nilai nota kredit dari retur penjualan dikunci, dan `ppn_output` tidak lagi masuk rincian pajak pembelian ([#2014](https://github.com/gmedia/erp/pull/2014)).
- **Penagihan penjualan dan proyek:**
  - Mengubah draf faktur mempertahankan tautan pesanan dan surat jalan ([#2008](https://github.com/gmedia/erp/pull/2008)), serta produk dan satuannya ([#2015](https://github.com/gmedia/erp/pull/2015)).
  - Menghapus, membatalkan, atau mengurangi draf faktur mengembalikan jumlah tertagih ([#2018](https://github.com/gmedia/erp/pull/2018)) dan milestone-nya ([#2036](https://github.com/gmedia/erp/pull/2036)).
  - Produk bersama bisa dipakai di pesanan penjualan perusahaan kedua ([#2012](https://github.com/gmedia/erp/pull/2012)).
  - Nomor dokumen perusahaan kedua tidak lagi bentrok dengan `409` ([#1964](https://github.com/gmedia/erp/pull/1964)).
- **Batas cabang:**
  - Rujukan dan pencocokan lintas cabang ([#2022](https://github.com/gmedia/erp/pull/2022), issue [#2020](https://github.com/gmedia/erp/issues/2020)): untuk pengguna satu cabang, API penerimaan piutang, pembayaran utang, dan nota kredit menolak (404) faktur atau tagihan cabang lain, dan rekonsiliasi bank hanya menawarkan serta mencocokkan otomatis baris jurnal cabangnya. Pemegang `view_all_branches` dan pengguna tanpa cabang tidak berubah.
  - Pencocokan manual rekonsiliasi bank ([#2037](https://github.com/gmedia/erp/pull/2037), issue [#2033](https://github.com/gmedia/erp/issues/2033)): API menolak (404) baris jurnal cabang lain atau tanpa cabang saat mencocokkan item, mengonfirmasi mutasi bank (termasuk usulan yang sudah tersimpan), dan menyimpan item rekonsiliasi. Konfirmasi mutasi dengan baris jurnal perusahaan lain kini 403 `company.scope_forbidden`, sebelumnya 422.
- **Pembelian:** formulir tagihan pemasok mengirim baris pesanan pembelian ([#1977](https://github.com/gmedia/erp/pull/1977)) dan mempertahankan tag proyek ([#2019](https://github.com/gmedia/erp/pull/2019)); pilihan PO dan penerimaan barang di filter tidak lagi kosong ([#2034](https://github.com/gmedia/erp/pull/2034)).
- **Persediaan dan aset:** stock opname yang dibuka lagi membuat draf penyesuaian saat diselesaikan dengan selisih ([#1976](https://github.com/gmedia/erp/pull/1976)); riwayat aset tetap terbaca setelah asetnya dihapus ([#1972](https://github.com/gmedia/erp/pull/1972)).
- **Daftar, ekspor, laporan, dan log:**
  - Semua filter dan urutan yang diterima daftar transaksi kini dipakai ([#1962](https://github.com/gmedia/erp/pull/1962)), dan ekspornya memuat baris dan urutan yang sama ([#1967](https://github.com/gmedia/erp/pull/1967)).
  - Filter tanggal log dengan urutan pengguna ([#1969](https://github.com/gmedia/erp/pull/1969)) dan filter lokasi aset dengan urutan cabang atau induk ([#1974](https://github.com/gmedia/erp/pull/1974)) tidak lagi menjawab `500`.
  - Pilihan pemasok dan cabang di tiga laporan utang kini terisi ([#1971](https://github.com/gmedia/erp/pull/1971)).
- **API:** `26` route impor yang selalu menjawab `500` dihapus ([#1963](https://github.com/gmedia/erp/pull/1963)); menghapus perusahaan yang masih punya anggaran dijawab `422` ([#1979](https://github.com/gmedia/erp/pull/1979)).
- **Tampilan dan bahasa:** perbaikan audit visual ([#1911](https://github.com/gmedia/erp/pull/1911), [#1916](https://github.com/gmedia/erp/pull/1916), [#1919](https://github.com/gmedia/erp/pull/1919), [#1924](https://github.com/gmedia/erp/pull/1924)), keterangan jurnal otomatis EN/ID ([#1927](https://github.com/gmedia/erp/pull/1927)), dan URL menu berawalan garis miring ([#1931](https://github.com/gmedia/erp/pull/1931)).

### Changed / Operations

- **CI:** jumlah shard terpusat di `.github/ci/shards.config.json` ([#1914](https://github.com/gmedia/erp/pull/1914)), Pest paralel dengan slot terisolasi di `fleet-attest.sh` ([#1921](https://github.com/gmedia/erp/pull/1921), [#1926](https://github.com/gmedia/erp/pull/1926)), serta penyesuaian attestation ([#1909](https://github.com/gmedia/erp/pull/1909), [#1918](https://github.com/gmedia/erp/pull/1918)).
- **Test:** satu test berjalan dari instalasi kosong sampai tutup buku untuk dua perusahaan ([#1989](https://github.com/gmedia/erp/pull/1989)); factory dan test yang gagal acak distabilkan ([#1958](https://github.com/gmedia/erp/pull/1958), [#1975](https://github.com/gmedia/erp/pull/1975), [#1983](https://github.com/gmedia/erp/pull/1983), [#1986](https://github.com/gmedia/erp/pull/1986), [#2029](https://github.com/gmedia/erp/pull/2029)).
- **Dokumentasi:** `README.md` diringkas ([#1929](https://github.com/gmedia/erp/pull/1929)) dan analisis kompetitif diselaraskan dengan status yang terverifikasi ([#1995](https://github.com/gmedia/erp/pull/1995)).
- **Android:** `versionCode 21`, `versionName "3.6.0"`; `:capacitor-app` terdaftar di Gradle ([#2034](https://github.com/gmedia/erp/pull/2034)).
- **Image produksi:** default `APP_IMAGE` pada `docker/compose/docker-compose.prod.yml` (5 service aplikasi) naik ke `ghcr.io/gmedia/erp/app:v3.6.0`; `.env.production.example` memakai placeholder netral `registry.example.com/erp/app:v3.6.0`.

### Upgrade Notes

- **Sebelum upgrade:** beri `view_all_branches` kepada staf kantor pusat, dan buat backup penuh. Jangan memakai `--skip-backup`.
- **Migrasi:** `14` migrasi aditif `2027_05_17_000100` sampai `2027_05_28_000100`, tanpa tabel, izin, menu, atau kunci `.env` baru.
- **Sesudah upgrade:** jalankan `PermissionSeeder`, empat audit data hanya-baca (#1992, #1996, #1998, #2024), dan persetujuan U6 ulang untuk enam templat XML Coretax.
- **Rollback image saja terbatas:** pada kode `v3.5.0` dengan skema baru, pembuatan anggaran, perhitungan penyusutan, dan ekspor XML Coretax gagal. Rollback penuh memerlukan backup sebelum migrasi.
- **Build aset wajib diulang** (`npm ci && npm run build`).
- **Panduan lengkap:** [docs/upgrade/v3.5-to-v3.6.md](./docs/upgrade/v3.5-to-v3.6.md).

## [3.5.0] - 2026-12-22

Rilis minor `v3.5.0` adalah rilis zero-migration yang menggabungkan patch keamanan `plist` `5.0.1` dan `league/commonmark` `2.11.1`, tool Asisten AI read-only `MonthEndCloseReadinessTool` beserta 2 prompt ringkasan eksekutif EN/ID, validasi klien pra-unggah migrasi data, perbaikan audit visual 4-mode, serta kebersihan E2E/CI/test. **Tanpa migrasi database baru dari `v3.4.0`**: `373` migrasi tetap (`0` migrasi baru), tanpa route/controller/model/menu/izin/seeder/factory/panduan baru — upgrade drop-in dari `v3.4.0`. Baseline empiris: `160` berkas route API, `305` controller, `299` model (`288` tingkat atas), `212` kelas model ber-ULID (`213` berkas termasuk trait), `135` seeder, `180` factory, `207` entri menu, `635` izin, `97` panduan pengguna, `224` halaman React (`228` berkas total), `302` tabel aktif hasil seed, `6` skema XSD Coretax `v2026.1`, `3` skenario `k6`, `74` berkas layanan & `26` tool Asisten AI, `1.172` berkas `*Test.php` (`+1` sejak `v3.4.0`; `1.180` berkas PHP di `tests/Feature` + `tests/Unit`, `10` shard), `20` berkas unit test frontend (`+1`), dan `333` spec Playwright web aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `7` shard time-balanced). Baseline `main @ 16a91f793` (`43` berkas, `+2.750 / -1.289` sejak `v3.4.0` `0c49be8b5`). Audit dependensi: `npm audit --audit-level=low` `0 vulnerabilities`; `composer audit --locked` `0` advisory. Panduan upgrade: [docs/upgrade/v3.4-to-v3.5.md](./docs/upgrade/v3.4-to-v3.5.md). Issue rilis: [#1904](https://github.com/gmedia/erp/issues/1904).

### Security

- **Patch `plist` `5.0.1`** ([#1886](https://github.com/gmedia/erp/pull/1886)): override `plist` di `package.json` + `package-lock.json` menutup `GHSA-rwwr-mcmf-whxp`; `npm audit --audit-level=low` kembali `0 vulnerabilities`.
- **Patch `league/commonmark` `2.10.15 → 2.11.1`** ([#1899](https://github.com/gmedia/erp/pull/1899)): `composer.lock` diperbarui menutup `GHSA-3jp3-hwvj-8g9p`; `composer audit --locked` kembali `0` advisory, tanpa perubahan kode aplikasi.

### Added

- **Tool Asisten AI read-only `MonthEndCloseReadinessTool` + 2 prompt ringkasan eksekutif EN/ID** ([#1891](https://github.com/gmedia/erp/pull/1891)): tool `month_end_close_readiness` memeriksa kesiapan tutup buku bulanan (`YYYY-MM`, default bulan kalender sebelumnya) — status tahun fiskal, period closing (`closed`/`open`/`reopened`), jumlah jurnal draft/posted dalam perusahaan aktif dan cabang berizin, flag `ready_to_close`, dan blocker terlokalisasi EN/ID. Tool terkunci `CompanyQueryScope` + `BranchScopeResolver`, read-only, tidak memanggil LLM, dan tidak memproyeksikan identitas/nomor dokumen. Terdaftar di `ToolRegistry`, `AssistantStatusService` (prompt `month_end_close_readiness` dan `executive_cash_aging_digest`), serta `ContextualToolSelector`; `MonthEndCloseReadinessToolTest`, `AssistantToolPermissionMatrixTest`, dan `BhcAiEnricherAndToolSecurityTest` diperbarui; terjemahan `lang/{en,id}/assistant.json`.
- **Validasi klien pra-unggah berkas & header CSV Migrasi Data** ([#1893](https://github.com/gmedia/erp/pull/1893)): `PresetUploadStep`/`ChunkedFileInput` menolak file kosong, `.xls` legacy, dan ekstensi di luar `csv`/`xlsx`/`txt` sebelum unggah chunk; deteksi delimiter `,`/`;`/tab dan peringatan header CSV (header wajib hilang, header template hilang, header tidak dikenal) dengan pesan EN/ID; modul murni `cutover-preupload-validation.ts`; `data-migration-preupload.test.mjs` dan E2E `data-migration.spec.ts` diperluas.

### Fixed

- **Audit visual 4-mode `bpa-rules`, `emeterai`, `system-health`** ([#1895](https://github.com/gmedia/erp/pull/1895)): `bpa-rules` memakai permukaan sticky `bg-card` (`DataTableCore` `stickySurface="card"`) dan tinggi sel mobile; `emeterai` tab mobile nowrap + scroll horizontal dan nominal mobile rata kanan; `system-health` copy bahasa Indonesia (`Nonaktif (tanpa beban tambahan)`, `Terisolasi per permintaan`, `penyimpanan objek`) serta format desimal timeout sesuai locale.
- **Kontras `Switch`/`RadioGroup` & stepper mobile `data-migration`** ([#1897](https://github.com/gmedia/erp/pull/1897)): token semantik untuk track unchecked, border, dan thumb terang di light mode; stepper wizard `data-migration` membungkus 3+2 di mobile dan subtitle membungkus penuh (`break-words`).
- **E2E `stock-movement.spec.ts` deterministik** ([#1894](https://github.com/gmedia/erp/pull/1894)): drill-down stok dibuat deterministik untuk menghilangkan flake Nightly.

### Changed / Operations

- **Penyelarasan Prettier `3.10.2`/`3.10.3`** ([#1880](https://github.com/gmedia/erp/pull/1880)): 3 berkas TSX (`BpaRuleDialog.tsx`, `pages/bpa-rules/index.tsx`, `pages/emeterai/index.tsx`) diselaraskan dengan Prettier dan ESLint tanpa perubahan perilaku.
- **Percepatan Pest**:
  - `CompanyIdBackfillAndJournalGuardTest` menghilangkan pemanggilan `DatabaseSeeder` berulang ([#1878](https://github.com/gmedia/erp/pull/1878)).
  - `DetectCrossBranchJournalsTest` dan `DemoSeederPreservesUserDataTest` memakai `RefreshDatabaseSeededOnce` ([#1881](https://github.com/gmedia/erp/pull/1881), [#1883](https://github.com/gmedia/erp/pull/1883)).
- **Kebijakan `tmpfs` MariaDB untuk worker sewaan non-demo** ([#1882](https://github.com/gmedia/erp/pull/1882)): aturan wajib `tmpfs` (`rw,size=1536m`) + flag InnoDB dari `docker/ci/compose.tmpfs.yml` didokumentasikan di `AGENTS.md`; live-demo/paused-demo/produksi dilarang memakai `tmpfs`.
- **Right-sizing shard CI** ([#1901](https://github.com/gmedia/erp/pull/1901)): matrix turun dari `12` Pest + `10` E2E menjadi `10` Pest + `7` E2E di `.github/workflows/tests.yml` dan skrip/attestation terkait; `tests/.pest/shards.json` di-refresh dari run CI ([#1873](https://github.com/gmedia/erp/pull/1873), [#1887](https://github.com/gmedia/erp/pull/1887)); penyeimbangan ulang lanjutan (#1903) masih menunggu merge.
- **Android**: `android/app/build.gradle` `versionCode 20`, `versionName "3.5.0"`.
- **Image produksi**: default `APP_IMAGE` pada `docker/compose/docker-compose.prod.yml` (5 service aplikasi) naik ke `ghcr.io/gmedia/erp/app:v3.5.0`; `.env.production.example` memakai placeholder netral `registry.example.com/erp/app:v3.5.0`.

### Upgrade Notes

- **Drop-in dari `v3.4.0`:** `0` migrasi database baru (`373` migrasi tetap), `0` perubahan `.env` wajib, dan `0` izin/menu/model/controller/route/seeder/factory/panduan baru. `php artisan migrate --force` aman dijalankan (no-op).
- **Jalur yang disarankan (stack produksi Docker Compose):** `bash scripts/ops/upgrade-onprem.sh --to registry.example.com/erp/app:v3.5.0 --env-file .env.production` (tambahkan `--dry-run` untuk validasi tanpa mutasi).
- **Build aset wajib diulang** (`npm ci && npm run build`) karena ada perubahan UI (validasi pra-unggah, perbaikan audit visual, stepper mobile).
- **Tool Asisten & validasi baru bersifat aditif:** tidak ada permission/menu baru; tool `month_end_close_readiness` mengikuti permission yang ada (`period_closing`, `journal_entry`, `business_health_check.view`). Validasi migrasi data berjalan di klien sebelum unggah.
- **Panduan lengkap:** [docs/upgrade/v3.4-to-v3.5.md](./docs/upgrade/v3.4-to-v3.5.md).

## [3.4.0] - 2026-12-21

Rilis minor `v3.4.0` menggabungkan patch keamanan `phpseclib/phpseclib` `4.0.5`, webhook kegagalan backup terjadwal `system_health.backup.failed`, kebersihan build kontainer (`.dockerignore` + layer Dockerfile lebih ramping), pembersihan drift Prettier, dan percepatan CI/test. **Tanpa migrasi database baru dari `v3.3.0`**: `373` migrasi tetap (`0` migrasi baru), tanpa route/controller/model/menu/izin/seeder/factory/panduan baru — upgrade drop-in dari `v3.3.0`. Baseline empiris: `160` berkas route API, `305` controller, `299` model (`288` tingkat atas), `212` kelas model ber-ULID (`213` berkas termasuk trait), `135` seeder, `180` factory, `207` entri menu, `635` izin, `97` panduan pengguna, `224` halaman React (`228` berkas total), `302` tabel aktif hasil seed, `6` skema XSD Coretax `v2026.1`, `3` skenario `k6`, `1.171` berkas `*Test.php` (`+0` sejak `v3.3.0`; `1.179` berkas PHP di `tests/Feature` + `tests/Unit`, `12` shard), `19` berkas unit test frontend, dan `333` spec Playwright web aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced). Baseline `main @ ee9426635` (`19` berkas, `+2.503 / -1.574` sejak `v3.3.0` `b94ba4776`). Audit dependensi: `npm audit --audit-level=low` `0 vulnerabilities`; `composer audit --locked` `0` advisory. Panduan upgrade: [docs/upgrade/v3.3-to-v3.4.md](./docs/upgrade/v3.3-to-v3.4.md). Issue rilis: [#1870](https://github.com/gmedia/erp/issues/1870).

### Security

- **Patch `phpseclib/phpseclib` `4.0.4 → 4.0.5`** ([#1866](https://github.com/gmedia/erp/pull/1866)): menutup `5` advisory keamanan termasuk HIGH `GHSA-r4vx-8c4x-f5m8`; `composer.lock` diperbarui, tanpa perubahan kode aplikasi.

### Added

- **Webhook kegagalan backup terjadwal `system_health.backup.failed`** ([#1862](https://github.com/gmedia/erp/pull/1862)): `SystemHealthBackupFailureNotifier` mengirim `DispatchSystemHealthWebhookJob` (`event='system_health.backup.failed'`, cek `backup`, `previous_status=null`, `current_status=failed`) bila `SYSTEM_HEALTH_ALERT_WEBHOOK_URL` dan `SYSTEM_HEALTH_ALERT_WEBHOOK_SECRET` diisi; pengiriman di antrean `default`, `try/catch` terisolasi, URL/secret tidak diserialisasi; contoh verifikasi HMAC-SHA256 PHP di [docs/user-guide-system-health.md](./docs/user-guide-system-health.md); `SystemHealthWebhookTest` diperluas.

### Changed / Operations

- **Kebersihan kontainer** ([#1864](https://github.com/gmedia/erp/pull/1864)): root `.dockerignore` baru, layer `docker/dist/http/Dockerfile` dioptimalkan (dependency Composer/npm terpisah + cache), label `maintainer` bermerek dihapus dari `docker/dist/base/Dockerfile`.
- **Pembersihan drift Prettier** ([#1863](https://github.com/gmedia/erp/pull/1863)): format `BpaRuleDialog.tsx`, `pages/bpa-rules/index.tsx`, dan `pages/emeterai/index.tsx` diselaraskan tanpa perubahan perilaku.
- **Percepatan CI & test:**
  - `release.yml` melewati rebuild base image bila hash ber-salt mingguan + Dockerfile sudah ada di GHCR; rebuild mingguan tetap berjalan dan `rebuild_base=true` memaksa rebuild (`#1849`).
  - Mapping `scripts/ci/affected-tests.php` dipersempit dan shard E2E kosong diperbaiki (`#1850`).
  - `RefreshDatabaseSeededOnce` pada tiga test laporan keuangan (`PerBranchFinancialReportTest` `797.77s → 42.34s` di CI) dan `MultiEntityDemoSeederTest` (`599.28s → 413.72s` lokal) (`#1852`, `#1867`).
  - Guard cepat `check:data-migration-wording` diekstrak ke `scripts/check-data-migration-wording.mjs` dan `worker-attest.sh` disinkronkan (`#1853`).
  - Refresh `tests/.pest/shards.json` (`1.171/1.171` kelas, LPT max `830.36s → 450.42s`, `-45.8%`) (`#1855`) dan `tests/.e2e/shards.json` (`333/333` spec, stddev `28.3s → 0.4s`) (`#1861`).
  - `Run Duster` dibatasi ke berkas PHP yang berubah + fallback cache lint; `Quality checks via Sail` turun `18m53s → 3m21s` pada `#1869` (`#1869`).
- **Android**: `android/app/build.gradle` `versionCode 19`, `versionName "3.4.0"`.
- **Image produksi**: default `APP_IMAGE` pada `docker/compose/docker-compose.prod.yml` (5 service aplikasi) naik ke `ghcr.io/gmedia/erp/app:v3.4.0`; `.env.production.example` memakai placeholder netral `registry.example.com/erp/app:v3.4.0`.

### Upgrade Notes

- **Drop-in dari `v3.3.0`:** `0` migrasi database baru (`373` migrasi tetap), `0` perubahan `.env` wajib, dan `0` izin/menu/model/controller/route/seeder baru. `php artisan migrate --force` aman dijalankan (no-op). `SYSTEM_HEALTH_ALERT_WEBHOOK_*` tidak berubah dari `v3.3.0`.
- **Jalur yang disarankan (stack produksi Docker Compose):** `bash scripts/ops/upgrade-onprem.sh --to registry.example.com/erp/app:v3.4.0 --env-file .env.production` (tambahkan `--dry-run` untuk validasi tanpa mutasi).
- **Build aset wajib diulang** (`npm ci && npm run build`) mengikuti lockfile; tidak ada perubahan fungsional UI pada rilis ini.
- **Webhook kegagalan backup (opsional):** bila `SYSTEM_HEALTH_ALERT_WEBHOOK_URL`/`SYSTEM_HEALTH_ALERT_WEBHOOK_SECRET` sudah diisi sejak `v3.3.0`, kegagalan backup terjadwal kini mengirim event `system_health.backup.failed`; tidak ada env baru.
- **Panduan lengkap:** [docs/upgrade/v3.3-to-v3.4.md](./docs/upgrade/v3.3-to-v3.4.md).

## [3.3.0] - 2026-12-21

Rilis minor `v3.3.0` adalah **Faster Cutover & Unattended Ops**: menggabungkan paket ZIP templat cutover dan API referensi cabang/gudang, switch baris ilustrasi serta panel Referensi Cabang & Gudang di wizard cutover, webhook peringatan HTTPS eksternal untuk kesehatan sistem, dan peringatan split-brain upgrade yang melaporkan `APP_IMAGE` aktual. **Tanpa migrasi database baru dari `v3.2.1` maupun `v3.2.0`**: `373` migrasi tetap (`0` migrasi baru), tanpa berkas route/controller/model/menu/izin/seeder/factory/panduan baru — upgrade drop-in dari `v3.2.1` atau `v3.2.0`. Dua endpoint baru ditambahkan di dalam `routes/api/data-migration.php` (`GET /api/data-migration/templates/{sourceSystem}/bundle` dan `GET /api/data-migration/references`), sehingga tetap `160` berkas route API. Baseline empiris: `305` controller, `299` model (`288` tingkat atas), `212` kelas model ber-ULID (`213` berkas termasuk trait), `135` seeder, `180` factory, `207` entri menu, `635` izin, `97` panduan pengguna, `224` halaman React (`228` berkas total), `302` tabel aktif hasil seed, `6` skema XSD Coretax `v2026.1`, `3` skenario `k6`, `1.171` berkas `*Test.php` (`+3`: `CutoverTemplateBundleAndReferencesTest.php`, `SystemHealthWebhookTest.php`, `CutoverEntityOrderParityTest.php`; `1.179` berkas PHP di `tests/Feature` + `tests/Unit`, `12` shard), `19` berkas unit test frontend, dan `333` spec Playwright web aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced). Baseline `main @ 75189b162` (`25` berkas, `+2.641 / -126` sejak `v3.2.1` `febec754f`). Audit dependensi: `npm audit --audit-level=low` `0 vulnerabilities`; `composer audit --locked` `0` advisory. Panduan upgrade: [docs/upgrade/v3.2-to-v3.3.md](./docs/upgrade/v3.2-to-v3.3.md). Issue rilis: [#1844](https://github.com/gmedia/erp/issues/1844).

### Added

- **Paket ZIP templat cutover & API referensi cabang/gudang** ([#1840](https://github.com/gmedia/erp/pull/1840)): endpoint `GET /api/data-migration/templates/{sourceSystem}/bundle` didaftarkan sebelum `/{entityType}` dan `GET /api/data-migration/references` dibatasi `CompanyQueryScope` + `BranchScopeResolver`; `MigrationTemplateExporter::exportBundle()` menghasilkan `01`–`08` berurutan dengan `04-gl_opening_balances` + `README.txt`; `CutoverEntityOrderParityTest` menjaga urutan preset sejalan `CutoverCommitPlanner`; `CutoverTemplateBundleAndReferencesTest`.
- **Webhook peringatan HTTPS eksternal kesehatan sistem** ([#1841](https://github.com/gmedia/erp/pull/1841)): `config/system_health.php` + env opsional `SYSTEM_HEALTH_ALERT_WEBHOOK_URL`, `SYSTEM_HEALTH_ALERT_WEBHOOK_SECRET`, `SYSTEM_HEALTH_ALERT_WEBHOOK_TIMEOUT_SECONDS`; `DispatchSystemHealthWebhookJob` pada antrean `default` tanpa serialisasi URL/secret; `WebhookUrlValidator` + penegakan eksplisit `https`-only + `CURLOPT_RESOLVE` + `CURLPROTO_HTTPS` + `BoundedWebhookResponseStream` + `WebhookSigner::sign()`; `SystemHealthSanitizer::alertText()`; pengiriman hanya saat transisi dengan `try/catch` terisolasi; cek backup memakai nama `backup` dan `SystemHealthBackupFailureNotifier` tidak berubah; dokumentasi + komentar `.env.production.example`; `SystemHealthWebhookTest`.
- **Cutover UX v2** ([#1843](https://github.com/gmedia/erp/pull/1843)): switch shadcn default nonaktif **Sertakan baris ilustrasi** (`Include example row`), tombol **Unduh Paket ZIP (CSV/XLSX)** di luar blok `template-headers`, panel lipat **Referensi Cabang & Gudang** dengan query lazy ter-scope perusahaan + salin aman HTTP + label **Kode belum diisi**; paritas EN/ID; E2E desktop + mobile `390x844` light/dark; dokumentasi.

### Fixed / Operations

- **Peringatan split-brain upgrade melaporkan `APP_IMAGE` aktual** ([#1839](https://github.com/gmedia/erp/pull/1839)): `scripts/ops/upgrade-onprem.sh` melacak `CURRENT_STEP`, membaca `env_value APP_IMAGE`, dan mencetak `SPLIT-BRAIN WARNING` dengan langkah gagal + nilai env aktual; saat env sudah cocok dengan target, script mencetak `INFO:` tersendiri; perintah `--rollback-to` hanya dicetak bila `PREV_IMAGE` tersedia; `APP_IMAGE` tetap tidak ditimpa saat `erp:doctor --strict` gagal; uji runtime stub-docker ditambahkan ke `ProductionUpgradeScriptTest.php`.
- **Android**: `android/app/build.gradle` `versionCode 18`, `versionName "3.3.0"`.
- **Image produksi**: default `APP_IMAGE` pada `docker/compose/docker-compose.prod.yml` (5 service aplikasi) naik ke `ghcr.io/gmedia/erp/app:v3.3.0`; `.env.production.example` memakai placeholder netral `registry.example.com/erp/app:v3.3.0`.

### Upgrade Notes

- **Drop-in dari `v3.2.1` / `v3.2.0`:** `0` migrasi database baru (`373` migrasi tetap), `0` perubahan `.env` wajib, dan `0` izin/menu/model/controller/seeder baru. `php artisan migrate --force` aman dijalankan (no-op).
- **Jalur yang disarankan (stack produksi Docker Compose):** `bash scripts/ops/upgrade-onprem.sh --to registry.example.com/erp/app:v3.3.0 --env-file .env.production` (tambahkan `--dry-run` untuk validasi tanpa mutasi).
- **Build aset wajib diulang** (`npm ci && npm run build`) untuk switch baris ilustrasi, tombol paket ZIP, dan panel Referensi Cabang & Gudang di `/settings/data-migration`.
- **Webhook kesehatan sistem opsional:** isi `SYSTEM_HEALTH_ALERT_WEBHOOK_URL` (HTTPS publik port `443`) dan `SYSTEM_HEALTH_ALERT_WEBHOOK_SECRET` untuk mengaktifkan; kosongkan untuk menonaktifkan. Pasang monitor eksternal `/up` karena webhook tidak dapat mengirim saat aplikasi/antrean/scheduler/MariaDB mati.
- **Panduan lengkap:** [docs/upgrade/v3.2-to-v3.3.md](./docs/upgrade/v3.2-to-v3.3.md).

## [3.2.1] - 2026-12-21

Rilis patch `v3.2.1` menggabungkan hardening rehearsal pilot on-premise, pembaruan dependensi Composer/npm/GitHub Actions, dan penyelarasan installer serta preset COA trading. **Tanpa migrasi database baru dari `v3.2.0`, `v3.1.1`, maupun `v3.1.0`**: `373` migrasi tetap (`0` migrasi baru), tanpa route/controller/model/menu/izin/seeder/factory/panduan baru — upgrade drop-in dari `v3.2.0`, `v3.1.1`, atau `v3.1.0`. Baseline empiris: `160` berkas route API, `305` controller, `299` model (`288` tingkat atas), `212` kelas model ber-ULID (`213` berkas termasuk trait), `135` seeder, `180` factory, `207` entri menu, `635` izin, `97` panduan pengguna, `224` halaman React (`228` berkas total), `302` tabel aktif hasil seed, `6` skema XSD Coretax `v2026.1`, `3` skenario `k6`, `1.168` berkas `*Test.php` (`1.176` berkas PHP di `tests/Feature` + `tests/Unit`, `12` shard), `19` berkas unit test frontend, dan `333` spec Playwright web aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced). Baseline `main @ 14255762f` (`22` berkas, `+448 / -282` sejak `v3.2.0` `d990fd720`). Audit dependensi: `npm audit --audit-level=low` `0 vulnerabilities`; `composer audit --locked` `0` advisory. Issue rilis: [#1834](https://github.com/gmedia/erp/issues/1834).

### Changed / Dependencies

- **Bump `shivammathur/setup-php`** ([#1827](https://github.com/gmedia/erp/pull/1827)): pembaruan action pada seluruh workflow CI (`dr-backup-restore.yml`, `e2e-android.yml`, `e2e-octane.yml`, `nightly.yml`, `tests.yml`).
- **Bump grup `composer-minor-patch`** ([#1828](https://github.com/gmedia/erp/pull/1828)): `5` pembaruan dependensi Composer pada `composer.lock`.
- **Bump grup `npm-minor-patch`** ([#1829](https://github.com/gmedia/erp/pull/1829)): `19` pembaruan dependensi npm (`package.json`/`package-lock.json`) dan autofix Prettier `3.10.3` tiga baris pada `BpaRuleDialog.tsx`, `bpa-rules/index.tsx`, dan `emeterai/index.tsx`.

### Fixed / Operations

- **Installer `--init-reference` tanpa `CoaSeeder` & hapus akun diskon duplikat** ([#1831](https://github.com/gmedia/erp/pull/1831), issue [#1830](https://github.com/gmedia/erp/issues/1830)): `scripts/ops/install-onprem.sh --init-reference` kini hanya menjalankan `PermissionSeeder` + `MenuSeeder` dan mencatat petunjuk `erp:bootstrap-company`; akun duplikat `41510 Sales Discounts` dihapus dari preset COA `trading` (`41900 Sales Discount` tetap kanonik); [on-premise-production-install.md](./docs/operations/on-premise-production-install.md), [pilot-go-live-checklist.md](./docs/operations/pilot-go-live-checklist.md), dan [docs/upgrade/v3.1-to-v3.2.md](./docs/upgrade/v3.1-to-v3.2.md) §6 diselaraskan.
- **Hardening rehearsal pilot End-to-End `v3.2.0`** ([#1833](https://github.com/gmedia/erp/pull/1833), issue [#1832](https://github.com/gmedia/erp/issues/1832)): `6` temuan rehearsal pada image terisolasi `ghcr.io/gmedia/erp/app:v3.2.0` diterapkan — `system-health:run` di `install-onprem.sh`, peringatan `SPLIT-BRAIN WARNING` di `upgrade-onprem.sh` beserta uji runtime stub-docker, `CREATE`/`DROP` pada `--help` `backup-restore-drill.sh`, `proxy_hide_header X-Content-Type-Options;` di `docker/compose/nginx-prod.conf`, dan penyelarasan dokumentasi untuk gerbang ketat HTTPS `erp:doctor --strict` `11/12` serta `HTTPS_PORT`. Rehearsal membuktikan transisi status Go-Live Readiness `blocked 6/8 -> attention 7/8 -> ready 8/8` dan `455/455` + `450/450` ping tanpa downtime selama upgrade rolling.
- **Android**: `android/app/build.gradle` `versionCode 17`, `versionName "3.2.1"`.
- **Image produksi**: default `APP_IMAGE` pada `docker/compose/docker-compose.prod.yml` (5 service aplikasi) naik ke `ghcr.io/gmedia/erp/app:v3.2.1`; `.env.production.example` memakai placeholder netral `registry.example.com/erp/app:v3.2.1`.

### Upgrade Notes

- **Drop-in dari `v3.2.0` / `v3.1.1` / `v3.1.0`:** `0` migrasi database baru (`373` migrasi tetap), `0` perubahan `.env` wajib, dan `0` izin/menu/model/controller/seeder baru. `php artisan migrate --force` aman dijalankan (no-op).
- **Jalur yang disarankan (stack produksi Docker Compose):** `bash scripts/ops/upgrade-onprem.sh --to registry.example.com/erp/app:v3.2.1 --env-file .env.production` (tambahkan `--dry-run` untuk validasi tanpa mutasi).
- **Build aset wajib diulang** (`npm ci && npm run build`) karena pembaruan dependensi npm; tidak ada perubahan fungsional UI pada rilis ini.

## [3.2.0] - 2026-12-20

Rilis minor `v3.2.0` adalah **Pilot Go-Live Kit**: menggabungkan CLI bootstrap perusahaan dengan preset COA industri (`erp:bootstrap-company`), script upgrade rolling dan rollback on-premise (`upgrade-onprem.sh`), ekspor templat cutover CSV/XLSX, perbaikan race namespace offline, pemolesan bahasa Indonesia Go-Live Readiness, penentuan urutan MES deterministik, serta dokumentasi pilot go-live dan hardening Nightly E2E. **Tanpa migrasi database baru dari `v3.1.1` maupun `v3.1.0`**: `373` migrasi tetap (`0` migrasi baru), tanpa controller/model/menu/izin/seeder/factory/panduan baru — upgrade drop-in dari `v3.1.1` atau `v3.1.0`. Satu endpoint baru ditambahkan di dalam `routes/api/data-migration.php` (`GET /api/data-migration/templates/{sourceSystem}/{entityType}`), sehingga tetap `160` berkas route API. Baseline empiris: `305` controller, `299` model (`288` tingkat atas), `212` kelas model ber-ULID (`213` berkas termasuk trait), `135` seeder, `180` factory, `207` entri menu, `635` izin, `97` panduan pengguna, `224` halaman React (`228` berkas total), `302` tabel aktif hasil seed, `6` skema XSD Coretax `v2026.1`, `3` skenario `k6`, `1.168` berkas `*Test.php` (`+3`: `ProductionUpgradeScriptTest.php`, `BootstrapCompanyCommandTest.php`, `MigrationTemplateExportTest.php`; `1.176` berkas PHP di `tests/Feature` + `tests/Unit`, `12` shard), `19` berkas unit test frontend (`+1`: `offline-namespace-guard.test.mjs`), dan `333` spec Playwright web aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced). Baseline `main @ 8bf8d8fc1` (`29` berkas, `+4.671 / -75` sejak `v3.1.1` `67b7cf07d`). Panduan upgrade: [docs/upgrade/v3.1-to-v3.2.md](./docs/upgrade/v3.1-to-v3.2.md). Issue rilis: [#1825](https://github.com/gmedia/erp/issues/1825).

### Added

- **CLI `erp:bootstrap-company` dengan preset COA industri** ([#1819](https://github.com/gmedia/erp/pull/1819), issue [#1814](https://github.com/gmedia/erp/issues/1814)): `php artisan erp:bootstrap-company` menyiapkan perusahaan pilot dari nol dengan preset COA industri (`general|trading|services|manufacturing`), jurnal pembukaan nol (tanpa jurnal fiktif), idempoten, aturan pajak ter-scope per perusahaan, dan sinkronisasi izin penuh; deduplikasi SonarCloud (`a9be9c6f`) dan diuji lewat `BootstrapCompanyCommandTest.php`.
- **Script upgrade rolling & rollback on-premise** ([#1816](https://github.com/gmedia/erp/pull/1816), issue [#1812](https://github.com/gmedia/erp/issues/1812)): `scripts/ops/upgrade-onprem.sh` melakukan backup-first (arsip terenkripsi), pull image target, migrasi database sekali via `--entrypoint php`, rolling recreate `app-1` lalu `app-2` dengan verifikasi `/up` dan **2× `nginx -s reload`**, recreate `queue`/`scheduler` (dan `assistant-queue` bila profil aktif), refresh `queue_heartbeat` + heartbeat scheduler, gate `erp:doctor --strict`, serta persistensi `APP_IMAGE` secara atomik; mode `--rollback-to`, `--dry-run`, `--allow-local`, dan `--skip-backup` (hanya legacy pra-`v3.1.1` setelah dump manual). Script **tidak** menjalankan `optimize:clear`. Didampingi runbook [docs/operations/on-premise-upgrade-rollback.md](./docs/operations/on-premise-upgrade-rollback.md) dan `ProductionUpgradeScriptTest.php`.
- **Ekspor templat cutover CSV/XLSX** ([#1821](https://github.com/gmedia/erp/pull/1821), issue [#1815](https://github.com/gmedia/erp/issues/1815)): `MigrationTemplateExporter` menghasilkan templat CSV/XLSX via `PhpOffice\PhpSpreadsheet` dengan netralisasi formula dan ID string yang mempertahankan nol di depan; endpoint `GET /api/data-migration/templates/{sourceSystem}/{entityType}`; tombol `Unduh CSV` dan `Unduh XLSX` pada `PresetUploadStep`; deduplikasi SonarCloud (`6733c870`) dan `MigrationTemplateExportTest.php`.
- **Dokumentasi Pilot Go-Live** ([#1824](https://github.com/gmedia/erp/pull/1824), issue [#1822](https://github.com/gmedia/erp/issues/1822)): pembaruan netral-brand [docs/operations/on-premise-production-install.md](./docs/operations/on-premise-production-install.md) dan checklist baru [docs/operations/pilot-go-live-checklist.md](./docs/operations/pilot-go-live-checklist.md) (pra-instalasi, bootstrap perusahaan, cutover, upgrade rolling, dan verifikasi).

### Fixed / Changed

- **Race `offline_namespace_missing`** ([#1817](https://github.com/gmedia/erp/pull/1817), issue [#1810](https://github.com/gmedia/erp/issues/1810)): guard pembacaan status antrean sebelum namespace terikat dan penyegaran saat bind/unbind di `OfflineSyncBadge`, `useOfflineMutation`, dan `resources/js/lib/offline/session.ts`; diuji lewat `tests/frontend-unit/offline-namespace-guard.test.mjs`.
- **Pemolesan bahasa Indonesia Go-Live Readiness** ([#1820](https://github.com/gmedia/erp/pull/1820), issue [#1811](https://github.com/gmedia/erp/issues/1811)): penyelarasan istilah pada detail Go-Live Readiness (`kolom`, `kelompok`, `opsional`, `dapat diposting`) beserta penyesuaian E2E `/system-health`.
- **Urutan MES deterministik** ([#1823](https://github.com/gmedia/erp/pull/1823), issue [#1818](https://github.com/gmedia/erp/issues/1818)): `MesController` memprioritaskan antrean/sesi `in_progress`/`active` dan `mes.spec.ts` memilih order secara eksplisit sehingga tidak bergantung urutan data.
- **CI Nightly E2E** ([#1813](https://github.com/gmedia/erp/pull/1813), issue [#1809](https://github.com/gmedia/erp/issues/1809)): aset Nightly E2E dibangun dengan `VITE_E2E=1`, `PLAYWRIGHT_SKIP_BUILD: '1'`, dan path artefak `e2e/playwright-report`.
- **Android**: `android/app/build.gradle` `versionCode 16`, `versionName "3.2.0"`.

### Upgrade Notes

- **Drop-in dari `v3.1.1` / `v3.1.0`:** `0` migrasi database baru (`373` migrasi tetap), `0` perubahan `.env` wajib, dan `0` izin/menu/model/controller/seeder baru. `php artisan migrate --force` aman dijalankan (no-op).
- **Jalur yang disarankan (stack produksi Docker Compose):** pratinjau lalu jalankan script rolling `bash scripts/ops/upgrade-onprem.sh --to registry.example.com/erp/app:v3.2.0 --env-file .env.production` (tambahkan `--dry-run` untuk validasi tanpa mutasi). Script melakukan backup-first, rolling 2 node dengan **2× `nginx -s reload`**, refresh heartbeat, `erp:doctor --strict`, dan persistensi `APP_IMAGE` atomik; script **tidak** menjalankan `optimize:clear`. Opsi `--skip-backup` hanya untuk legacy pra-`v3.1.1` setelah dump manual. Rollback: `--rollback-to <image-sebelumnya>`.
- **Build aset wajib diulang** (`npm ci && npm run build`) untuk tombol unduh templat cutover CSV/XLSX di `/settings/data-migration`, pemolesan Go-Live Readiness, perbaikan guard namespace offline, dan perubahan MES.
- **Image produksi:** default `APP_IMAGE` pada `docker/compose/docker-compose.prod.yml` naik ke `ghcr.io/gmedia/erp/app:v3.2.0` (5 service aplikasi); `.env.production.example` memakai placeholder netral `registry.example.com/erp/app:v3.2.0`. Verifikasi dengan `php artisan erp:doctor --strict` dan (untuk perusahaan pilot baru) `php artisan erp:bootstrap-company`.
- **Panduan lengkap:** [docs/upgrade/v3.1-to-v3.2.md](./docs/upgrade/v3.1-to-v3.2.md).

## [3.1.1] - 2026-12-19

Rilis patch `v3.1.1` menggabungkan optimasi performa bootstrap `/api/me` dan terjemahan, lokalisasi Go-Live Readiness, hardening instalasi produksi on-premise greenfield, presisi attestation CI, serta pembaruan benchmark Octane HA. **Tanpa migrasi database baru dari `v3.1.0`**: `373` migrasi tetap (`0` migrasi baru), tanpa model (`299`; `288` tingkat atas), menu (`207`), izin (`635`), seeder (`135`), factory (`180`), atau route API (`160`) baru — upgrade drop-in dari `v3.1.0`. Baseline empiris: `305` controller, `212` kelas model ber-ULID (`213` berkas termasuk trait), `224` halaman React (`228` berkas total), `97` panduan pengguna, `302` tabel aktif hasil seed, `6` skema XSD Coretax `v2026.1`, `3` skenario `k6`, `1.165` berkas `*Test.php` (`+1`: `AuthMePerformanceAndCacheTest.php`; `1.173` berkas PHP di `tests/Feature` + `tests/Unit`, `12` shard), `18` berkas unit test frontend (`+1`: `i18n-cache.test.mjs`), dan `333` spec Playwright web aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced). Issue rilis: [#1807](https://github.com/gmedia/erp/issues/1807).

### Changed / Performance

- **Optimasi bootstrap `/api/me` & cache bersama** ([#1800](https://github.com/gmedia/erp/pull/1800), issue [#1796](https://github.com/gmedia/erp/issues/1796)): `GET /api/me` hangat `<= 5` query SQL (`withMin('employments', 'hire_date')`), `Setting::getManyCached()` 9 kunci di Valkey dengan invalidasi `afterCommit`/`afterRollBack` aman transaksi, `Menu::cachedCatalog()` mentah ter-cache, `LocaleCatalog::loadCached()` content-hashed aman HA, mode slim opt-in (`X-Include-Translations: 0` atau `?include_translations=0`), serta `ETag` + `Vary: X-Locale, Accept-Language` + `304 Not Modified` pada `GET /api/locale/translations`.
- **Bootstrap SPA slim & cache i18n klien** ([#1806](https://github.com/gmedia/erp/pull/1806), issue [#1803](https://github.com/gmedia/erp/issues/1803)): SPA memanggil `/api/me` dengan header `X-Include-Translations: 0` (URL `/api/me` tetap sama), ditambah cache i18n klien `resources/js/lib/i18n-cache.ts` yang dibatasi maksimal `2` locale dan aman terhadap `QuotaExceeded`, diuji lewat `tests/frontend-unit/i18n-cache.test.mjs`.
- **Benchmark `k6` & hasil empiris 2-node Octane HA `v3.1.1`** ([#1805](https://github.com/gmedia/erp/pull/1805), issue [#1804](https://github.com/gmedia/erp/issues/1804)): `tests/performance/k6/{smoke,octane-ha-soak}.js` kini melaporkan sub-metrik `me_slim`, `me_full`, dan `translations_304`; hasil tercatat di [docs/operations/octane-ha-benchmark-2026-12-19.md](./docs/operations/octane-ha-benchmark-2026-12-19.md) — `/api/me` turun dari `742.699 B` menjadi `75.006 B` (−89,90%, `9,9×` lebih kecil), warm p50 `~630–750 ms` menjadi `132,73 ms` (slim) / `151,83 ms` (full), ETag content-hashed identik di kedua node Octane (`304` `0 B` pada p50 `9,4–9,8 ms`), serta soak 20 VU × 2m p95 `379,34 → 276,44 ms` (−27,13%) dan p99 `819,21 → 459,91 ms` (−43,86%) pada `0,000%` error dan distribusi `50,00% / 50,00%`.

### Fixed / Operations

- **Lokalisasi Go-Live Readiness & pesan Spatie Health** ([#1801](https://github.com/gmedia/erp/pull/1801), issue [#1797](https://github.com/gmedia/erp/issues/1797)): field profil perusahaan kartu Go-Live Readiness, komponen hilang kesehatan operasional, dan pesan Spatie Health tersimpan dilokalkan penuh ke Indonesia (`id`) dan Inggris (`en`) melalui `meta.message_code` + `fromPackage()` dengan sanitasi pra-interpolasi; divalidasi via fast path `worker-attest.sh` (~1m 50s CI).
- **Hardening produksi on-premise greenfield** ([#1802](https://github.com/gmedia/erp/pull/1802), issue [#1798](https://github.com/gmedia/erp/issues/1798)): `docker/dist/base/Dockerfile` memasang `mariadb-client` (memperbaiki `backup:run` exit `127`), `--env-file` via `ERP_ENV_FILE` di `docker/compose/docker-compose.prod.yml`, prioritas `AWS_PRIVATE_BUCKET`, bootstrap kesiapan hari pertama (heartbeat antrean/scheduler + backup database terenkripsi perdana) sebelum `erp:doctor --strict`, dan perbaikan penerusan `--user` mode Compose di `scripts/ops/backup-restore-drill.sh`. Dry-run instalasi greenfield terisolasi (stack produksi `v3.1.0`) terverifikasi: `erp:doctor --strict` **`12/12` OK**, drill DR `--encrypt` PASS, `users=0` tanpa seed demo, hanya nginx terikat loopback ([runbook instalasi](./docs/operations/on-premise-production-install.md)).
- **Presisi attestation CI, guard worker, dan retry Sonar** ([#1799](https://github.com/gmedia/erp/pull/1799), issue [#1795](https://github.com/gmedia/erp/issues/1795)): allowlist tertutup 4-invarian untuk drift infra standalone, guard symlink/submodule, peta hook/type terverifikasi eksplisit, guard konflik runner-only berbasis ancestor pada `worker-attest.sh` + peringatan stale-base, serta cache scanner SonarQube Cloud + retry maksimal 2 percobaan yang tetap mempertahankan kegagalan Quality Gate.
- **Android**: `android/app/build.gradle` `versionCode 15`, `versionName "3.1.1"`.

### Upgrade Notes

- **Drop-in dari `v3.1.0`:** `0` migrasi database baru (`373` migrasi tetap), `0` izin/menu/model/route baru, dan `0` perubahan `.env` wajib. `php artisan migrate --force` aman dijalankan (no-op).
- **Build aset wajib diulang** (`npm ci && npm run build`) untuk bootstrap SPA slim (`X-Include-Translations: 0`), cache i18n klien, dan lokalisasi Go-Live Readiness; bersihkan cache (`php artisan optimize:clear`) lalu restart worker antrean/Octane (`octane:reload`).
- **Image produksi:** default `APP_IMAGE` pada `docker/compose/docker-compose.prod.yml` naik ke `ghcr.io/gmedia/erp/app:v3.1.1`; tarik image baru sebelum `docker compose up -d`. Verifikasi dengan `php artisan erp:doctor --strict` (`12/12` OK) dan kartu **Go-Live Readiness** pada `/system-health`.

## [3.1.0] - 2026-12-19

Rilis `v3.1.0` adalah rilis kesiapan produksi on-premise serta percepatan CI/dokumentasi: stack produksi Docker Compose turnkey, CLI diagnostik `erp:doctor`, Go-Live Readiness Checklist, validasi skema XSD Coretax `v2026.1` (backend + UI), External API v1 Integrator Pack (OpenAPI 3.1 / Postman v2.1 / TypeScript SDK), suite beban/soak `k6` dengan laporan benchmark empiris 2-node Octane HA, serta workflow CI DR backup/restore mingguan dengan drill nyata yang lulus. **Tanpa migrasi database baru dari `v3.0.1`**: `373` migrasi tetap (`0` migrasi baru sejak `v3.0.1`; `+1` migrasi aditif dari `v3.0.0`) dan tanpa route, model, menu, izin, atau panduan baru. Baseline empiris: `160` berkas route API, `305` controller, `299` model (`288` tingkat atas), `212` kelas model ber-ULID (`213` berkas termasuk trait), `373` migrasi (`302` tabel aktif hasil seed: `1` perusahaan, `9` pengguna, `5` cabang, `3` buku akuntansi), `135` seeder, `180` factory, `207` entri menu, `635` izin, `224` halaman React (`228` berkas total), `97` panduan pengguna, `73` berkas layanan & `25` tool Asisten AI, `1.164` berkas `*Test.php` (`+6` sejak `v3.0.1`; `1.172` berkas PHP di `tests/Feature` + `tests/Unit`, `12` shard), dan `333` spec Playwright web aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced). Artefak baru: `6` skema XSD Coretax `v2026.1` (`resources/schemas/coretax/*.xsd`), `3` skenario `k6` (`tests/performance/k6/{smoke,octane-ha-soak,gl-scale-read}.js`) + laporan benchmark 2-node Octane HA, stack produksi on-premise, dan workflow CI DR. Panduan upgrade: [docs/upgrade/v3.0-to-v3.1.md](./docs/upgrade/v3.0-to-v3.1.md). Issue rilis: [#1793](https://github.com/gmedia/erp/issues/1793).

### Added

- **Validasi skema XSD Coretax `v2026.1`** ([#1777](https://github.com/gmedia/erp/pull/1777), issue [#1774](https://github.com/gmedia/erp/issues/1774)): `6` skema XSD struktural Coretax `v2026.1` di `resources/schemas/coretax/*.xsd` dan `CoretaxXmlSchemaValidator` anti-XXE (`LIBXML_NONET`, batas `25 MB`, allowlist `realpath()`, redaksi PII `[REDACTED]`).
- **Integrasi validator Coretax ke job ekspor, endpoint, dan UI** ([#1785](https://github.com/gmedia/erp/pull/1785), issue [#1784](https://github.com/gmedia/erp/issues/1784); [#1790](https://github.com/gmedia/erp/pull/1790), issue [#1789](https://github.com/gmedia/erp/issues/1789)): `GenerateCoretaxExportBatchJob` memvalidasi XSD sebelum artefak disimpan; endpoint `POST /api/coretax-exports/{coretax_export_batch}/validate` (`permission:coretax_export,true`, cakupan cabang/perusahaan + `CoretaxPayrollAccessGate`); tombol `coretax-validate-schema` dan dialog shadcn `CoretaxSchemaValidationDialog` pada `/coretax-exports` (`mobileFullscreen`, locale `id`, dinonaktifkan untuk batch CSV/belum selesai) + E2E; kode error baru di [docs/api-error-codes.md](./docs/api-error-codes.md) dan terjemahan modular `lang/{en,id}/coretax-export.json`.
- **Stack produksi on-premise turnkey** ([#1778](https://github.com/gmedia/erp/pull/1778), issue [#1772](https://github.com/gmedia/erp/issues/1772)): `docker/compose/docker-compose.prod.yml` (`RUN_MIGRATIONS: "false"`, `mariadb:11.4`, `pgsty/minio` terpin, `valkey --requirepass`, tanpa port DB terbuka), `docker/compose/nginx-prod.conf` tanpa `X-Octane-Upstream`, `.env.production.example`, `scripts/ops/install-onprem.sh` non-seed, `scripts/ops/backup-restore-drill.sh` (`MYSQL_PWD` & `openssl pbkdf2`), panduan [docs/operations/on-premise-production-install.md](./docs/operations/on-premise-production-install.md), dan `ProductionDeploymentArtifactsTest`.
- **CLI diagnostik pra-produksi `erp:doctor`** ([#1779](https://github.com/gmedia/erp/pull/1779), issue [#1773](https://github.com/gmedia/erp/issues/1773)): `php artisan erp:doctor [--strict] [--json]` dengan `PreFlightDoctorService` (`12` pemeriksaan pra-produksi, cek raw env `APP_DEBUG`, sanitasi `SystemHealthSanitizer`, SSRF guard).
- **Go-Live Readiness Checklist** ([#1787](https://github.com/gmedia/erp/pull/1787), issue [#1782](https://github.com/gmedia/erp/issues/1782)): `GoLiveReadinessService` stateless dengan `8` pemeriksaan `company`/`installation`, endpoint `GET /api/system-health/readiness` di bawah `permission:system_health,true`, cache bcrypt `sha256(password)`, hanya membaca hasil tersimpan Spatie Health, kartu `GoLiveReadinessCard` gated `enabled: query.isSuccess` di `/system-health`, terjemahan modular `lang/{en,id}/system-health.json`, dan E2E.
- **External API v1 Integrator Pack** ([#1780](https://github.com/gmedia/erp/pull/1780), issue [#1775](https://github.com/gmedia/erp/issues/1775); [#1792](https://github.com/gmedia/erp/pull/1792), issue [#1791](https://github.com/gmedia/erp/issues/1791)): `ExternalApiPackExporter` dari `Dedoc\Scramble\Generator`, CLI `php artisan api:export-integrator-pack`, endpoint `GET /api/api-keys/integrator-pack/{format}` untuk OpenAPI 3.1 / Postman v2.1 / TypeScript SDK (sanitasi JSDoc & `json_encode`), tombol unduh Postman v2.1 (`integrator-pack-postman`) dan TypeScript SDK (`integrator-pack-typescript`) di `OpenApiContractPanel` `/admin/api-keys` dengan tetap mempertahankan `openapi-download`, terjemahan modular `lang/{en,id}/webhooks-api.json`, dan E2E.
- **Suite beban/soak `k6` dan benchmark empiris Octane HA** ([#1783](https://github.com/gmedia/erp/pull/1783), issue [#1781](https://github.com/gmedia/erp/issues/1781)): `tests/performance/k6/{smoke,octane-ha-soak,gl-scale-read}.js`, runner `scripts/ops/run-octane-soak.sh` (`grafana/k6:0.55.0`), dan laporan [docs/operations/octane-ha-benchmark-2026-12-19.md](./docs/operations/octane-ha-benchmark-2026-12-19.md). Pada VM `4` vCPU / `8 GB` dengan 2 node Octane Swoole di belakang nginx round-robin: `11.656` total request, `0,000%` error, distribusi tepat `50,00% / 50,00%` pada soak & GL read; smoke 5 VU×15s `p95=143,68 ms` (`72,09 req/s`), GL scale keyset 5 VU×30s `p95=94,66 ms` / `p99=132,87 ms` (`84,70 req/s`, `2.548` halaman / `125.061` baris), soak 20 VU×2m `p95=379,34 ms` / `p99=819,21 ms` (`66,43 req/s`), memori Swoole simetris `~235 → ~280 MiB` (`+45 MiB`).

### Changed / Operations

- **CI affected-tests & healthcheck dist** ([#1776](https://github.com/gmedia/erp/pull/1776), issue [#1771](https://github.com/gmedia/erp/issues/1771)): pemetaan `scripts/ci/affected-tests.php` dan `verify-attestation.php` dipersempit untuk jalur ops/Octane/DR/k6 (tetap menjaga `INFRA_PATTERNS`), alias slug `api-key`/`api-keys`, dan perbaikan healthcheck `docker-compose.dist.yml` (`/ping` → `/up`).
- **Workflow CI DR Backup & Restore Drill** ([#1788](https://github.com/gmedia/erp/pull/1788), issue [#1786](https://github.com/gmedia/erp/issues/1786)): `.github/workflows/dr-backup-restore.yml` terjadwal Minggu `20:00 UTC` + `workflow_dispatch`, seluruh Actions dipin ke commit SHA 40 karakter, `mariadb:11.4`, dan dump terenkripsi `--encrypt`. Run nyata [#50484085022](https://github.com/gmedia/erp/actions/runs/50484085022) pada `MariaDB 11.4.14` berstatus **SUCCESS**: `migrate --force` (`tables=302`, `migrations=373`) → dump terenkripsi AES-256-CBC + PBKDF2 → dekripsi → restore ke `erp_dr_drill` → verifikasi paritas → hapus DB drill bersih.
- **Kualitas & verifikasi rilis**: SonarCloud `main` `94,7%` coverage, `0` bugs, `0` vulnerabilities, `0` security hotspots, `0,4%` duplication, Quality Gate `OK`; `composer audit --locked` `0` advisory; `npm audit` `0` vulnerabilities; live CI DR run `50484085022` SUCCESS; benchmark `k6` 2-node Octane HA terdokumentasi.
- **Android**: `android/app/build.gradle` `versionCode 14`, `versionName "3.1.0"`.

### Security & Dependencies

- **Penutupan `5` advisory moderate `npm audit`** ([#1788](https://github.com/gmedia/erp/pull/1788), issue [#1786](https://github.com/gmedia/erp/issues/1786)): seluruh `5` advisory moderate dari `v3.0.1` ditutup lewat *scoped overrides* aman tanpa `--force`, sehingga `npm audit` kini `0 vulnerabilities`; `composer audit --locked` tetap `0` advisory.
- **Validasi XML Coretax anti-XXE** ([#1777](https://github.com/gmedia/erp/pull/1777), issue [#1774](https://github.com/gmedia/erp/issues/1774)): validator XSD memakai `LIBXML_NONET`, batas ukuran `25 MB`, allowlist `realpath()`, dan meredaksi PII menjadi `[REDACTED]` pada pesan error.
- **Keamanan operasional & diagnosa**: `erp:doctor` memeriksa raw env `APP_DEBUG`, menyaring keluaran dengan `SystemHealthSanitizer`, dan menjaga SSRF guard; Go-Live Readiness tidak membocorkan password (cache bcrypt `sha256(password)`) dan hanya membaca hasil Spatie Health tersimpan; `.env.production.example` memaksa `APP_DEBUG=false` dan placeholder rahasia diganti sebelum instalasi.

### Upgrade Notes

- **Drop-in dari `v3.0.1`:** tidak ada migrasi database baru (`373` migrasi tetap), tidak ada izin baru (`635` izin tetap), tidak ada route/model/menu/panduan baru, dan tidak ada perubahan `.env` wajib. `php artisan migrate --force` aman dijalankan (no-op).
- **Dari `v3.0.0` atau lebih lama:** jalankan juga `1` migrasi aditif dari `v3.0.1` (`2027_05_16_000100_scope_ic_inventory_lot_unique_by_parent_company.php`); ikuti panduan jembatan [docs/upgrade/v2.4-to-v3.0.md](./docs/upgrade/v2.4-to-v3.0.md) bila melompat dari `v2.4.0` atau lebih lama.
- **Build aset wajib diulang** (`npm ci && npm run build`) untuk kartu Go-Live Readiness di `/system-health`, dialog validasi XSD Coretax di `/coretax-exports`, tombol unduh Integrator Pack di `/admin/api-keys`, dan `3` berkas terjemahan modular baru (`coretax-export`, `webhooks-api`, `system-health`).
- Setelah deploy, bersihkan cache (`php artisan optimize:clear`), bangun ulang cache bila perlu, lalu restart worker antrean/Octane (`octane:reload`). Verifikasi dengan `php artisan erp:doctor --strict` dan kartu **Go-Live Readiness** pada `/system-health`. Runbook lengkap: [docs/upgrade/v3.0-to-v3.1.md](./docs/upgrade/v3.0-to-v3.1.md).

## [3.0.1] - 2026-12-19

Rilis patch `v3.0.1` menggabungkan hardening keamanan dan integritas akuntansi (`23/23` temuan audit `v2.2.0..v3.0.0` ditutup, laporan [docs/audit/v2.3-v3.0-security-review-2026-12-19.md](./docs/audit/v2.3-v3.0-security-review-2026-12-19.md)), remediasi audit visual 4-mode untuk `21` route `v2.3.0–v3.0.0` (`84` screenshot Desktop/Mobile × Light/Dark), perbaikan workflow Octane HA, serta percepatan CI. Seluruh perubahan skema bersifat **aditif dan non-destruktif**: `1` migrasi baru (`373` migrasi total) — `2027_05_16_000100_scope_ic_inventory_lot_unique_by_parent_company.php`. Tanpa route, model, menu, izin, atau panduan baru. Issue rilis: [#1763](https://github.com/gmedia/erp/issues/1763).

### Security

- **SEC-13, SEC-14, SEC-15 — Integritas GL, `1999-IBC`, dan buku ekstensi** ([#1759](https://github.com/gmedia/erp/pull/1759), issue [#1743](https://github.com/gmedia/erp/issues/1743)): `AbstractJournalEntryRequest` menolak input sub-sen/notasi ilmiah dan memverifikasi total BCMath skala 2; `InterBranchClearingService` memastikan jumlah neto per cabang `0` sebelum injeksi baris kliring `1999-IBC`; `CreateJournalEntryAction`/`UpdateJournalEntryAction` memakai BCMath (menghindari `ValueError` float PHP 8.4) dan mengunci baris `journal_entries`/`period_closings` dengan `lockForUpdate()` di dalam transaksi (`SEC-14`); `AccountingBookController` dan `AssertPeriodOpenForPostingAction` memblokir perubahan konfigurasi buku yang sudah punya jurnal/penutupan serta mempropagasikan kunci periode buku ekstensi ke `STATUTORY` (`SEC-15`).
- **SEC-01, SEC-02, SEC-03, SEC-04 — RBAC WMS, cabang karyawan berhenti, Pivot BI, dan 3-Way Match** ([#1754](https://github.com/gmedia/erp/pull/1754), issue [#1745](https://github.com/gmedia/erp/issues/1745)): rute scan offline WMS mewajibkan izin tulis per operasi dan `resolveProduct()` dibatasi `company_id` (`SEC-01`); `BranchScopeResolver::resolveLegacy()` fail-closed untuk karyawan dengan employment berhenti (`SEC-02`); `DeliverScheduledPivotReportService` memeriksa kepemilikan/cabang pada `deliveries`/`update`/`destroy`/`runNow` (`SEC-03`); tagihan `pending_match_approval` terkunci dari mutasi finansial diam-diam dan SoD persetujuan selisih menolak editor/submitter (`SEC-04`).
- **SEC-07, SEC-08, SEC-09, SEC-10, SEC-11 — Subledger, output manufaktur, PLM ECO, e-Meterai, dan BPA** ([#1752](https://github.com/gmedia/erp/pull/1752), issue [#1747](https://github.com/gmedia/erp/issues/1747)): alokasi giro mundur dibatasi cabang dokumen (`SEC-07`); output manufaktur memakai `ResolvesBranchScope`, validasi produk per perusahaan, dan menolak sinkronisasi pada order `completed`/`cancelled` (`SEC-08`); ECO menolak persetujuan oleh editor/submitter dan memfilter dampak ke cabang pemanggil (`SEC-09`); e-Meterai memeriksa cabang pada replay `idempotency_key` dan mengunci dokumen sebelum cek duplikat (`SEC-10`); aksi webhook BPA mewajibkan izin `webhook` + endpoint berlangganan serta mengecualikan karyawan berakhir hari ini (`SEC-11`).
- **SEC-05, SEC-06, SEC-12, SEC-16, SEC-17 — IC elimination, Custom Fields v2, dan PSAK 73 Leases** ([#1755](https://github.com/gmedia/erp/pull/1755), issue [#1749](https://github.com/gmedia/erp/issues/1749)): `IcInventoryEliminationController` membatasi perusahaan/produk/run, mengunci field lock, memvalidasi `quantity_on_hand <= quantity_transferred`, dan migrasi aditif `2027_05_16_000100_scope_ic_inventory_lot_unique_by_parent_company.php` men-scope unique lot per `parent_company_id` (`SEC-05`); Custom Fields v2 memfilter PO/GR lewat `warehouse_id -> warehouses.branch_id` dan mewajibkan izin modul entitas target (`SEC-06`); lease memvalidasi `lessor_supplier_id` per perusahaan (`SEC-12`); kalkulator lease/PDC/Custom Fields menormalkan notasi ilmiah dan membatasi input BCMath (`SEC-16`); `HandlesLeasePosting` meneruskan `book_code` ke `CreateJournalEntryAction` (`SEC-17`).
- **SEC-18, SEC-19, SEC-20, SEC-21, SEC-22, SEC-23 — SSRF, guard parser PDF/XLSX/CSV, dan batas memori ITGC** ([#1756](https://github.com/gmedia/erp/pull/1756), issue [#1751](https://github.com/gmedia/erp/issues/1751)): blokir AWS IPv6 IMDS `fd00:ec2::254/128` (`SEC-18`); batasi `streamHeader()` dan jumlah stream PDF (`SEC-19`); tolak `/ObjStm` dan ambil `max()` `/Count` (`SEC-20`); batas baris/kolom XLSX dan iterasi sel terisi (`SEC-21`); `SpreadsheetArchiveGuard` menegakkan rasio kompresi per-entry/agregat, UTF-16, dan target eksternal (`SEC-22`); sanitasi karakter kontrol CSV/formula dan batas rentang tanggal/chunk ID ITGC (`SEC-23`).
- **Laporan audit & verifikasi operasional**: [docs/audit/v2.3-v3.0-security-review-2026-12-19.md](./docs/audit/v2.3-v3.0-security-review-2026-12-19.md) (`23/23` temuan ditutup dengan regression test; `composer audit --locked` `0` advisory; `npm audit` `0` high/critical; `php artisan erp:scale-benchmark --json` PASS).

### Fixed (UI & Visual QA)

- **System health, anomaly alerts, dan MES** ([#1744](https://github.com/gmedia/erp/pull/1744), issue [#1741](https://github.com/gmedia/erp/issues/1741)): interpolasi `:hours` pada `/system-health`, i18n `TelemetryStatusCard`, badge semantik lembut dan ellipsis `/anomaly-alerts`, judul produk/sesi dan kontras gelap `/mes`.
- **Clipping desktop `DataTableCore` dan halaman keuangan/e-Meterai/ITGC** ([#1746](https://github.com/gmedia/erp/pull/1746), issue [#1739](https://github.com/gmedia/erp/issues/1739)): `CELL_BEFORE_STICKY_ACTIONS = 'max-md:pr-14'` + `meta.compact`; perbaikan `/emeterai`, `/itgc-audit`, `/finance/kontrabon`, `/finance/post-dated-checks`, dan `FinanceFormDialog`.
- **Mobile cards, clipping, dan i18n `/accounting-books`, `/leases`, `/finite-crp`, `/plm-eco`** ([#1748](https://github.com/gmedia/erp/pull/1748), issue [#1740](https://github.com/gmedia/erp/issues/1740)).
- **Tabel responsif `/reports/consolidation`, `/bpa-rules`, `/wms/rf-scanner`** ([#1760](https://github.com/gmedia/erp/pull/1760), issue [#1753](https://github.com/gmedia/erp/issues/1753)).
- **Toolbar, i18n, alignment, dan dialog `/supplier-bills`** ([#1761](https://github.com/gmedia/erp/pull/1761), issue [#1757](https://github.com/gmedia/erp/issues/1757)).
- **Polish `/manufacturing/boms`, `/manufacturing/production-orders`, `/settings/custom-fields`, `/reports/pivot-builder`, `/snap-bi`** ([#1762](https://github.com/gmedia/erp/pull/1762), issue [#1758](https://github.com/gmedia/erp/issues/1758)).

### Changed / Operations

- **CI affected-tests & drop-in demo seeder** ([#1735](https://github.com/gmedia/erp/pull/1735), issue [#1731](https://github.com/gmedia/erp/issues/1731)): pemetaan folder modul `v3.0.0` dan `database/seeders/demo/*.php` di `scripts/ci/affected-tests.php`.
- **Preflight gate lokal** ([#1736](https://github.com/gmedia/erp/pull/1736), issue [#1732](https://github.com/gmedia/erp/issues/1732)): `scripts/ci/preflight.sh` + `scripts/ci/check-cpd.php` (duplikasi PHP CPD dan guardrail keamanan/seeder).
- **Workflow Octane HA** ([#1742](https://github.com/gmedia/erp/pull/1742), issue [#1738](https://github.com/gmedia/erp/issues/1738); [#1766](https://github.com/gmedia/erp/pull/1766), issue [#1765](https://github.com/gmedia/erp/issues/1765)): `php artisan key:generate --force` dijalankan sebelum container Sail Octane HA; healthcheck IPv4 `127.0.0.1` pada `octane-lb` agar tidak ditolak IPv6 `::1` di Alpine.
- **Refresh shard Pest** ([#1750](https://github.com/gmedia/erp/pull/1750), issue [#1737](https://github.com/gmedia/erp/issues/1737)): `tests/.pest/shards.json` diperbarui dengan timing test `v2.3–v3.0`.
- **Android**: `android/app/build.gradle` `versionCode 13`, `versionName "3.0.1"`.

### Upgrade Notes

- Jalankan `php artisan migrate --force` untuk `1` migrasi aditif baru: `2027_05_16_000100_scope_ic_inventory_lot_unique_by_parent_company.php` (total `373` migrasi). Tidak ada perubahan destruktif; tidak ada route/model/menu/izin/panduan baru.
- Tidak ada perubahan `.env` wajib. Setelah deploy, bersihkan cache (`php artisan optimize:clear`) dan restart worker/Octane.
- Audit dependensi bersih: `composer audit --locked` `0` advisory; `npm audit` `0` high/critical (`5` moderate transitive/dev-only).

## [3.0.0] - 2026-12-19

Rilis `v3.0.0` menutup tiga track besar sekaligus: **Track 9A** Enterprise Group Accounting — Parallel Multi-Book `STATUTORY`/`IFRS`/`TAX`, eliminasi laba persediaan antar perusahaan (IC unrealized inventory profit elimination), akuntansi sewa PSAK 73/IFRS 16, Multi-Book Bridge & integrasi konsolidasi; **Track 9B** Advanced Shop-Floor & Process Manufacturing — Finite Capacity Requirements Planning (CRP), process manufacturing co-product/by-product dengan alokasi biaya bersama, PLM Engineering Change Orders (ECO) dengan transisi BOM atomik, dan Shop-Floor Tablet MES 1-tap + scan lot GS1-128; serta **Track 9C** — skala 50 juta baris GL (indeks covering, rollup periodik multi-buku, cursor keyset 3-tuple, `erp:scale-benchmark`), exporter OpenTelemetry OTLP/HTTP JSON opsional aman-Octane + `/api/telemetry-status`, dan paket bukti audit SOX/ITGC 5-kontrol Big-4 bertanda tangan SHA-256. Seluruh migrasi database bersifat **aditif dan non-destruktif** (`15` migrasi baru, `14` tabel baru, `372` migrasi total, `302` tabel aktif), disertai akun COA sewa `12500`/`12510`/`22500` (Right-of-Use Asset, Accumulated Depreciation - ROU Asset, Lease Liability), `6` entri menu baru (`207` menu), dan `32` izin baru (`635` izin pada database hasil seed). Baseline empiris: `160` berkas route API, `299` model (`288` tingkat atas), `212` kelas model ber-ULID (`213` berkas termasuk trait), `135` seeder, `180` factory, `224` halaman React, `97` panduan pengguna, `1.151` berkas Pest (`12` shard), dan `333` spec Playwright web aktif (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced). Panduan upgrade: [docs/upgrade/v2.4-to-v3.0.md](./docs/upgrade/v2.4-to-v3.0.md). Issue rilis: [#1733](https://github.com/gmedia/erp/issues/1733).

### Added

#### Fondasi Modular & Percepatan CI

- **Drop-in demo seeder modular** ([#1671](https://github.com/gmedia/erp/pull/1671), issue [#1667](https://github.com/gmedia/erp/issues/1667)): `DatabaseSeeder::runModularDemoSeeders()` memuat otomatis seluruh berkas `database/seeders/demo/*.php` (instance `Seeder` anonim, diurutkan menurut nama berkas, nama berkas divalidasi `[a-z0-9][a-z0-9-]*.php`), sehingga seeder demo track baru tidak perlu menyentuh `DatabaseSeeder`; `v3.0.0` menambah `6` drop-in demo (`accounting-books`, `finite-crp`, `itgc-audit`, `mes-and-eco`, `process-mfg-outputs`, `psak73-leases`) yang semuanya idempoten dan no-op pada lingkungan produksi.
- **Atestasi worker bertanda tangan diperluas ke `core_additive` dan `core_full` 5-worker** ([#1672](https://github.com/gmedia/erp/pull/1672), issue [#1668](https://github.com/gmedia/erp/issues/1668)): `scripts/ci/worker-attest.sh` dan `scripts/ci/verify-attestation.php` mendukung grup guard `core_additive` serta orkestrasi `core_full` lima worker dengan verifikasi hanya atas perubahan sejak `$BASE_SHA`.

#### Track 9A — Enterprise Group Accounting: Parallel Multi-Book, Eliminasi Stok IC & PSAK 73 (`G7`)

- **Skema multi-buku paralel, `BookQueryScope`, dan izin buku akuntansi** ([#1679](https://github.com/gmedia/erp/pull/1679), issue [#1673](https://github.com/gmedia/erp/issues/1673)): tabel `accounting_books` (ULID; `code`, `name`, `standard`, `ledger_mode` `leading`/`extension`/`standalone`, `base_book_code`, `is_active`); kolom `book_code` default `STATUTORY` pada `journal_entries`, `period_closings`, `account_balances`, dan `consolidation_runs` beserta unique index per buku (`je_company_book_status_date_idx`, `je_company_book_fy_status_idx`, `period_closings_company_book_unique`, `account_balances_company_book_unique`, `consolidation_run_scope_book_unique`); pelebaran `consolidation_eliminations.elimination_type` menjadi `VARCHAR(48)`; izin `accounting_book` + `.create`/`.edit`/`.delete`; `BookQueryScope` (fast-path `STATUTORY`, buku `extension` membaca buku dasar + lapisannya, `standalone` hanya lapisannya, kode tak terdaftar fail-closed) dan validasi konfigurasi extension (base wajib buku `leading` di perusahaan yang sama).
- **Isolasi multi-buku lintas laporan keuangan, konsolidasi, dan penutupan periode** ([#1716](https://github.com/gmedia/erp/pull/1716), issue [#1674](https://github.com/gmedia/erp/issues/1674)): `FinancialReportService`, `ConsolidationLedgerReader`, `PeriodClosing`, dan aksi terkait membaca/menulis per `book_code` melalui `BookQueryScope`; laporan dan penutupan periode satu buku tidak lagi tercampur dengan buku lain, dan `STATUTORY` tetap menjadi jalur kompatibel untuk data lama.
- **CRUD `AccountingBook`, laporan Multi-Book Bridge, UI `/accounting-books`, dan E2E** ([#1724](https://github.com/gmedia/erp/pull/1724), issue [#1693](https://github.com/gmedia/erp/issues/1693)): `routes/api/accounting-books.php` (`index`, `show`, `store`, `update`, `destroy` ber-ULID, serta `GET /api/accounting-books/bridge-report`); laporan jembatan membandingkan saldo `base_book_code` vs `target_book_code` per akun dengan BCMath skala 2 (`base_balance`, `target_balance`, `delta`, ringkasan `total_abs_delta` dan `differing_accounts_count`); halaman `/accounting-books` (tab Buku & Bridge Comparison), menu drop-in `accounting-books.php` (ikon `BookOpen`), dan E2E `tests/e2e/accounting-books/accounting-books.spec.ts`.
- **Buku lot persediaan IC dan mesin eliminasi laba belum terealisasi** ([#1705](https://github.com/gmedia/erp/pull/1705), issue [#1681](https://github.com/gmedia/erp/issues/1681)): tabel `intercompany_inventory_lot_ledgers` (ULID; `parent_company_id`, `seller_company_id`, `buyer_company_id`, `product_id`, `lot_code`, `transfer_reference`, `transfer_date`, `quantity_transferred`, `quantity_on_hand`, `seller_unit_cost_functional`, `buyer_unit_cost_functional`, `locked_consolidation_run_id`), izin `ic_inventory_elimination` + `.create`/`.edit`/`.delete`, serta `IcInventoryProfitEliminator` BCMath murni: laba belum terealisasi = biaya persediaan pembeli − biaya penjual dalam mata uang pelaporan; arah `downstream` (NCI 0), `upstream`/`lateral` (bagian NCI = laba × porsi NCI penjual); transfer tahun berjalan Dr `51950`/Cr `11300`, carryover tahun sebelumnya Dr `32000` (pengendali) / Dr `34000` (NCI) / Cr `11300`; endpoint `routes/api/ic-inventory-eliminations.php` (index, preview, show, store, update, destroy ber-ULID).
- **Integrasi konsolidasi multi-buku dan eliminasi stok IC** ([#1723](https://github.com/gmedia/erp/pull/1723), issue [#1690](https://github.com/gmedia/erp/issues/1690)): `ConsolidationRun` menyimpan `book_code`; `ConsolidationReportService` menjalankan `IcInventoryProfitEliminator` dalam perimeter konsolidasi penuh; tipe eliminasi `auto_ic_unrealized_inventory` tercatat di `consolidation_eliminations`; `RunConsolidationAction`, `RecomputeConsolidationAction`, dan `ExportConsolidationAction` menghormati lapis buku yang dipilih.
- **Skema PSAK 73/IFRS 16 dan kalkulator nilai kini BCMath** ([#1691](https://github.com/gmedia/erp/pull/1691), issue [#1675](https://github.com/gmedia/erp/issues/1675)): tabel `lease_contracts`, `lease_schedules`, dan `lease_schedule_journals` (ULID; pivot jurnal multi-book tanpa FK jurnal tunggal di `lease_schedules`; unique `(lease_contract_id, lease_schedule_id, book_code, posting_stage)`), izin `lease` + `.create`/`.edit`/`.delete`/`.post`/`.remeasure`; `LeasePresentValueCalculator` BCMath skala 12 untuk mode pembayaran `arrears`/`advance`, jaminan residu, IDC + provisi restorasi menambah ROU, penjabaran fungsional PSAK 10 (ROU non-moneter pada kurs commencement), serta pengecualian short-term/low-value; akun COA non-kas `12500` (Right-of-Use Asset), `12510` (Accumulated Depreciation - ROU Asset), dan `22500` (Lease Liability).
- **Posting commencement, akrual periodik, pengukuran ulang multi-buku, dan API sewa** ([#1700](https://github.com/gmedia/erp/pull/1700), issue [#1682](https://github.com/gmedia/erp/issues/1682)): `PostLeaseCommencementAction`, `PostLeasePeriodicAccrualAction`, `RemeasureLeaseContractAction`, dan `HandlesLeasePosting`; jurnal `STATUTORY` dengan cermin delta buku `TAX` ekstensi garis lurus otomatis bila aktif; `routes/api/leases.php` (preview, CRUD, `commence`, `postSchedule`, `remeasure` ber-ULID dengan middleware izin strict).
- **UI `/leases`, dialog amortisasi, menu, panduan, dan E2E smoke** ([#1701](https://github.com/gmedia/erp/pull/1701), issue [#1695](https://github.com/gmedia/erp/issues/1695)): halaman `/leases` (tab jadwal & jurnal, dialog pembuatan/preview amortisasi, remeasurement, posting periode), menu drop-in `leases.php` (ikon `FileSignature`), panduan [docs/user-guide-leases.md](./docs/user-guide-leases.md), dan E2E `tests/e2e/leases/leases.spec.ts`.
- **Demo seeder PSAK 73 dan E2E lengkap** ([#1703](https://github.com/gmedia/erp/pull/1703), issue [#1696](https://github.com/gmedia/erp/issues/1696)): `database/seeders/demo/psak73-leases.php` menyiapkan tiga kontrak representatif (aktif dengan jadwal terposting, draft, dan sewa nilai rendah yang dikecualikan), buku `TAX` ekstensi aktif, serta jurnal commencement dan akrual multi-buku; idempoten dan no-op di produksi.
- **Demo seeder buku paralel dan E2E lengkap** ([#1730](https://github.com/gmedia/erp/pull/1730), issue [#1697](https://github.com/gmedia/erp/issues/1697)): `database/seeders/demo/accounting-books.php` menyiapkan buku `IFRS`/`TAX`, jurnal delta, dan lot persediaan IC; E2E penuh `tests/e2e/accounting-books/accounting-books.spec.ts`; scope query jurnal mentah `PerBranchFinancialReportTest` dikunci ke buku `STATUTORY`.

#### Track 9B — Advanced Shop-Floor & Process Manufacturing: Finite CRP, Co/By-Product, PLM/ECO & Tablet MES (`G12`)

- **Mesin Finite Capacity Requirements Planning (CRP), skema, dan API** ([#1702](https://github.com/gmedia/erp/pull/1702), issue [#1676](https://github.com/gmedia/erp/issues/1676)): tabel `work_center_schedule_runs` dan `work_center_scheduled_operations` (ULID), izin `finite_crp` + `.create`/`.apply`/`.delete`; `FiniteCapacitySchedulerService` melakukan forward finite loading operasi routing per work center dengan aturan EDD, horizon maksimal `366` hari, pemecahan operasi panjang lintas hari kerja, dan aritmetika BCMath; endpoint `routes/api/finite-crp.php` (index, simulate, show, apply, destroy ber-ULID).
- **UI Finite CRP, demo seeder, panduan, dan E2E** ([#1710](https://github.com/gmedia/erp/pull/1710), issue [#1680](https://github.com/gmedia/erp/issues/1680)): halaman `/finite-crp` (simulasi, detail beban harian per work center, penerapan jadwal, penghapusan run), menu drop-in `finite-crp.php` (ikon `CalendarClock`), `database/seeders/demo/finite-crp.php` (run `simulated` dan `applied`), panduan [docs/user-guide-finite-crp.md](./docs/user-guide-finite-crp.md), dan E2E `tests/e2e/finite-crp/finite-crp.spec.ts`.
- **Process manufacturing co-product/by-product dan alokasi joint cost** ([#1720](https://github.com/gmedia/erp/pull/1720), issue [#1683](https://github.com/gmedia/erp/issues/1683)): tabel `bom_version_outputs` dan `production_order_outputs` (ULID; role `primary`/`co_product`/`by_product`; metode `nrv`/`weight`/`fixed_percent`/`by_product_credit`); `JointCostAllocationService` BCMath murni (by-product dinilai NRV `max(0, harga jual − biaya lanjutan)` sebagai kredit pool, sisa pool dialokasikan ke `primary`/`co_product`, selisih pembulatan sen diserap output primary pertama); endpoint `routes/api/manufacturing-outputs.php` (baca/sinkron output BOM versi & order produksi, preview alokasi).
- **UI `JointOutputsPanel`, demo seeder, dan E2E** ([#1726](https://github.com/gmedia/erp/pull/1726), issue [#1692](https://github.com/gmedia/erp/issues/1692)): panel `JointOutputsPanel` pada BOM/production order, `database/seeders/demo/process-mfg-outputs.php` (fraksinasi kelapa sawit multi-output dengan NRV dan kredit produk ikutan), serta E2E `tests/e2e/manufacturing/co-by-products.spec.ts`.
- **PLM Engineering Change Orders dan transisi BOM atomik** ([#1711](https://github.com/gmedia/erp/pull/1711), issue [#1677](https://github.com/gmedia/erp/issues/1677)): tabel `engineering_change_orders` dan `engineering_change_order_impacts` (ULID; status `draft`/`submitted`/`approved`/`applied`/`rejected`, alasan perubahan, kebijakan WO berjalan `keep_snapshot`/`hold_for_review`), izin `plm_eco` + `.create`/`.edit`/`.approve`/`.apply`/`.delete`; `ApplyEngineeringChangeOrderAction` mengunci ECO + BOM header, menolak aktivasi sebelum `effective_date`, memvalidasi komponen dan siklus BOM, mengarsipkan versi aktif sebelumnya, mengaktifkan versi target, mencatat dampak order berjalan tanpa mengubah snapshot, lalu memancarkan `plm_eco.applied` setelah commit; endpoint `routes/api/plm-eco.php` (CRUD, submit, approve, reject, apply ber-ULID).
- **UI PLM/ECO, menu, panduan, dan E2E smoke** ([#1713](https://github.com/gmedia/erp/pull/1713), issue [#1687](https://github.com/gmedia/erp/issues/1687)): halaman `/plm-eco` (workflow persetujuan, tab overview/diff/impacts), menu drop-in `plm-eco.php` (ikon `GitCompareArrows`), panduan [docs/user-guide-plm-eco.md](./docs/user-guide-plm-eco.md), dan E2E `tests/e2e/plm-eco/plm-eco.spec.ts`.
- **Backend Shop-Floor Tablet MES, scan lot GS1-128, dan event idempoten** ([#1708](https://github.com/gmedia/erp/pull/1708), issue [#1684](https://github.com/gmedia/erp/issues/1684)): tabel `mes_work_sessions` dan `mes_operation_logs` (ULID; unik `(company_id, client_event_uuid)` + `payload_hash` SHA-256), izin `mes` + `.operate`/`.complete`/`.manage`; `RecordMesOperationEventAction` idempoten (replay payload identik `200`, payload beda `409`; event `start`/`pause`/`resume`/`record_output`/`record_scrap`/`scan_material`/`complete_order`; `scan_material` memvalidasi GS1-128 AI `10` dan mencocokkan `ProductLot`; `complete_order` menutup sesi dan mendelegasikan sekali ke `CompleteProductionOrderAction`); endpoint `routes/api/mes.php` (index, sessions, events, complete order).
- **UI tablet MES 1-tap, bar scan GS1-128, panduan, dan E2E smoke** ([#1709](https://github.com/gmedia/erp/pull/1709), issue [#1688](https://github.com/gmedia/erp/issues/1688)): halaman `/mes` dengan target sentuh minimal `56px` dan aksi 1-tap (start/pause/resume, catat output & scrap, scan lot, selesaikan order), menu drop-in `mes.php` (ikon `MonitorSmartphone`), panduan [docs/user-guide-mes.md](./docs/user-guide-mes.md), dan E2E `tests/e2e/mes/mes.spec.ts`.
- **Demo seeder modular MES & ECO dan E2E lengkap** ([#1714](https://github.com/gmedia/erp/pull/1714), issue [#1698](https://github.com/gmedia/erp/issues/1698)): `database/seeders/demo/mes-and-eco.php` menyiapkan sesi `active`/`paused`/`completed`, event scan GS1-128, serta ECO dan dampak order berjalan; idempoten dan hanya menambah versi BOM draf tanpa mengubah versi aktif.

#### Track 9C — Skala 50 Juta Baris, OpenTelemetry & Paket Audit ITGC Big-4 (`G8` & `D8`)

- **Indeks covering GL 50 juta baris, rollup periodik multi-buku, dan cursor keyset 3-tuple** ([#1722](https://github.com/gmedia/erp/pull/1722), issue [#1685](https://github.com/gmedia/erp/issues/1685)): dua indeks covering `journal_entry_lines` (`jel_entry_branch_acct_dc_cov_idx`, `jel_acct_entry_id_branch_dc_cov_idx`), indeks cursor `stock_movements` (`sm_company_prod_date_id_cursor_idx`), dan empat kolom rollup `account_balances` (`regular_debit_total`, `regular_credit_total`, `closing_debit_total`, `closing_credit_total`); `GlPeriodicBalanceRollupService` (`rebuildPeriod`, `readClosedRangeTotals`, `invalidateForClosing` dipanggil transaksional oleh `ReopenPeriodAction`); endpoint `routes/api/gl-scale.php` (`GET /api/gl-scale/journal-lines` cursor `(entry_date, entry_id, line_id)` dan `GET /api/gl-scale/stock-movements` cursor `(moved_at, id)`, `per_page` 1–500, tanpa `OFFSET`).
- **Verifier `erp:scale-benchmark` dan runbook arsitektur 50 juta baris** ([#1729](https://github.com/gmedia/erp/pull/1729), issue [#1694](https://github.com/gmedia/erp/issues/1694)): `RunScaleBenchmarkCommand` read-only (`--company-id`, `--fiscal-year-id`, `--book-code`, `--batch-size`, `--max-batches`, `--memory-cap-mb`, `--json`) memverifikasi keberadaan/pemakaian indeks covering (`indexes_ok`), paritas rollup periode tertutup terhadap buku besar mentah dalam BCMath skala 2 (`max_drift = 0.00`), dan anggaran memori streaming keyset (`peak_delta_mb <= 64`); runbook [docs/operations/scale-50m-architecture.md](./docs/operations/scale-50m-architecture.md).
- **Exporter OpenTelemetry OTLP/HTTP JSON opsional aman-Octane** ([#1721](https://github.com/gmedia/erp/pull/1721), issue [#1678](https://github.com/gmedia/erp/issues/1678)): `config/opentelemetry.php` dengan default fail-closed `OTEL_ENABLED=false` (zero overhead tanpa span/header/listener/HTTP keluar), `TelemetrySpanContext`/`OtlpJsonExporter` terdaftar `scoped` per request/job, ring buffer maksimal `128` span, clamp timeout koneksi/total `0.5s`/`1.5s`, validasi endpoint via `OnPremiseEndpointUrlGuard` (DNS pin `CURLOPT_RESOLVE`, redirect off, blok metadata/link-local), `TelemetryRedactor` (buang query/fragment URL, tanpa binding SQL, redaksi header sensitif, masking header OTLP), listener query lambat/queue/Octane reset, dan dukungan W3C `traceparent`.
- **Endpoint `/api/telemetry-status` teredaksi, kartu `/system-health`, dan runbook** ([#1725](https://github.com/gmedia/erp/pull/1725), issue [#1699](https://github.com/gmedia/erp/issues/1699)): `GET /api/telemetry-status` (Sanctum + izin `system_health`) mengembalikan metadata konfigurasi tanpa nilai header/rahasia (`endpoint_host` tersanitasi, `configured_header_names`, `octane_safe`, `redaction_rules`); kartu status **OpenTelemetry Observability** pada halaman `/system-health`; runbook [docs/operations/opentelemetry-observability.md](./docs/operations/opentelemetry-observability.md).
- **Generator paket bukti audit ITGC 5-kontrol SHA-256 dan API** ([#1704](https://github.com/gmedia/erp/pull/1704), issue [#1686](https://github.com/gmedia/erp/issues/1686)): tabel `itgc_audit_packages` (ULID; unik `(company_id, package_code)`, `manifest_sha256`, arsip ZIP di disk privat), izin `itgc_audit` + `.generate`/`.export`/`.delete`; `ItgcAuditPackageGenerator` menyusun lima kontrol — `AC-01` matriks akses & terminasi karyawan, `AC-02` matriks konflik SoD (5 aturan), `CM-01` keseimbangan jurnal multi-buku/imutabilitas/sequence gap, `OP-01` period lock & cut-off, `BC-01` audit trail keamanan & snapshot system health — beserta `manifest.json` bertanda tangan SHA-256 dalam arsip ZIP; endpoint `routes/api/itgc-audit.php` (index, show, generate, download, destroy ber-ULID).
- **UI ITGC Audit, demo seeder, panduan, dan E2E** ([#1712](https://github.com/gmedia/erp/pull/1712), issue [#1689](https://github.com/gmedia/erp/issues/1689)): halaman `/itgc-audit` (generate paket, ringkasan kontrol, manifest SHA-256, unduh ZIP), menu drop-in `itgc-audit.php` (ikon `ShieldCheck`), `database/seeders/demo/itgc-audit.php`, panduan [docs/user-guide-itgc-audit.md](./docs/user-guide-itgc-audit.md), dan E2E `tests/e2e/itgc-audit/itgc-audit.spec.ts`.

### Changed

#### CI, UI & Tests

- **Decouple PCOV dari grup guard global dan hapus re-seed demo berulang** ([#1707](https://github.com/gmedia/erp/pull/1707), issue [#1706](https://github.com/gmedia/erp/issues/1706)): worker-attest memisahkan PCOV dari global guard groups; re-seed demo redundan dihapus; pembersihan FK `lease_schedule_journals` sebelum menghapus jurnal demo pada test laporan.
- **Perlebar kolom Change desktop laporan komparatif** ([#1718](https://github.com/gmedia/erp/pull/1718), issue [#1717](https://github.com/gmedia/erp/issues/1717)): kolom Change pada tabel komparatif desktop dilebarkan menjadi `md:w-36` agar angka perubahan tidak terpotong.
- **Format Blade dan fleet-attest fail-fast** ([#1719](https://github.com/gmedia/erp/pull/1719), issue [#1715](https://github.com/gmedia/erp/issues/1715)): empat template Blade diformat sesuai `blade-formatter --check-formatted` (HTML email tetap byte-identik), `fleet-attest.sh` memakai poll fail-fast `2` detik sehingga worker gagal menghentikan sibling worker dan keluar `1`, dilengkapi self-test fail-fast/all-succeed/crashed-worker.
- **Isolasi E2E `pickLeafAccounts` contra-asset dan `customer_id`** ([#1728](https://github.com/gmedia/erp/pull/1728), issue [#1727](https://github.com/gmedia/erp/issues/1727)): `pickLeafAccounts` melewati akun contra (mis. `12510` Accumulated Depreciation - ROU Asset) dan mengurutkan akun dengan `sort_order=asc`; spec statement pelanggan mem-pin `customer_id` ke pelanggan dengan invoice terbuka sehingga tidak bergantung urutan shard.
- **Refresh shard E2E** (`tests/.e2e/shards.json`): seluruh `333` spec aktif `v3.0.0` diseimbangkan ke `10` shard LPT dari run hijau [#1730](https://github.com/gmedia/erp/pull/1730) (`50406750774`); `299` spec terukur dan `34` spec tanpa durasi terukur memakai fallback median `8.038s`; variasi bobot shard turun dari `max 422.8s / min 299.8s / stddev 40.3s` menjadi `max 377.1s / min 376.0s / stddev 0.5s` (`-10.8%` max shard); distribusi `32–34` spec per shard dengan total `333`.

## [2.4.0] - 2026-12-18

Rilis `v2.4.0` menutup Track 8A dan Track 8B: **Track 8A** On-Premise AI OCR (`SupplierBillOcrJob`, `OnPremiseEndpointUrlGuard`, chunk upload privat `supplier_bill_ocr_document` + guard bom PDF/gambar, FIFO 3-Way Match PO–GR–Bill dengan `pending_match_approval` dan override SoD, Proactive Financial Anomaly Guard 4 aturan `STATUTORY` + `/anomaly-alerts`) serta **Track 8B** Post-commit `ErpDomainEvent` bus, Visual BPA Rules aman-Octane `/bpa-rules`, Custom Fields v2 (15 entitas, field `calculated` DAG, `lookup`, visibilitas bersyarat), dan Scheduled Pivot BI + guard cabang karyawan berhenti `/reports/pivot-builder`. Seluruh migrasi database bersifat **aditif dan non-destruktif** (`7` migrasi baru, `8` tabel baru, `357` migrasi total, `288` tabel aktif), disertai `2` entri menu baru dan `13` izin baru (`201` menu, `603` izin pada database hasil seed). Baseline empiris: `150` berkas route API, `285` model (`274` tingkat atas), `199` kelas model ber-ULID, `116` seeder, `180` factory, `218` halaman React, `91` panduan pengguna, `1.128` berkas Pest (`12` shard), dan `326` spec Playwright web aktif (`157` direktori aktif dari `158`; `328` berkas spec total; `10` shard time-balanced). Panduan upgrade: [docs/upgrade/v2.3-to-v2.4.md](./docs/upgrade/v2.3-to-v2.4.md). Issue rilis: [#1666](https://github.com/gmedia/erp/issues/1666).

### Added

#### Track 8A — On-Premise AI OCR, 3-Way Match & Anomaly Guard (`G11`)

- **Fondasi 3-Way Match PO–GR–Bill, FIFO GR/IR, dan perbaikan FX PSAK 10** ([#1639](https://github.com/gmedia/erp/pull/1639), issue [#1635](https://github.com/gmedia/erp/issues/1635)): tabel `three_way_match_policies` dan `supplier_bill_match_exceptions` (ULID); `ThreeWayMatchEvaluator` berbasis BCMath skala 4 dengan toleransi kuantitas/harga/nominal, aksi `hold_for_approval`/`hard_block`, kewajiban GR untuk item berstok, alokasi FIFO baris GR `confirmed` (dikurangi retur pemasok confirmed) agar akun `21150` GR/IR bersih, serta pemisahan selisih harga komersial `51000` dari selisih kurs PSAK 10; `PostGoodsReceiptJournalAction` mengonversi nilai GR valas dengan kurs GR sendiri (`base_total_cost`) dan `PostSupplierBillJournalAction` memakai FIFO sisa qty GR lintas penerimaan parsial; melengkapi kolom FX `goods_receipts` bila belum ada.
- **Posting gate `pending_match_approval`, override selisih SoD, dan guard batal GR** ([#1645](https://github.com/gmedia/erp/pull/1645), issue [#1640](https://github.com/gmedia/erp/issues/1640)): pelebaran `supplier_bills.status` menjadi `VARCHAR(40)` agar status non-payable `pending_match_approval` valid (`amount_due = 0`, tanpa jurnal, tidak dapat dibayar); izin `supplier_bill.approve_match_variance`, `three_way_match_policy`, dan `three_way_match_policy.manage`; endpoint `GET/PUT /api/three-way-match/policy`, `GET /api/supplier-bills/{ulid}/match-exceptions`, dan `POST /api/supplier-bills/{ulid}/approve-match-variance`; `ApproveSupplierBillMatchVarianceAction` mewajibkan alasan minimal 10 karakter, menolak pembuat tagihan menyetujui selisihnya sendiri (`three_way_match.sod_violation`), menandai exception `approved` + item `approved_override`, lalu mengonfirmasi dan memposting jurnal atomik; guard pembatalan GR yang sudah tertagih.
- **Skema AP OCR, guard endpoint on-premise, dan driver OCR pluggable** ([#1649](https://github.com/gmedia/erp/pull/1649), issue [#1646](https://github.com/gmedia/erp/issues/1646)): tabel `supplier_bill_ocr_jobs` (ULID) + model `SupplierBillOcrJob`, izin `supplier_bill.ocr`, `config/ap_ocr.php` (default `driver=disabled`), `OnPremiseEndpointUrlGuard` (mode on-premise mengizinkan loopback/RFC1918/ULA; mode cloud wajib HTTPS dan menolak alamat internal; metadata/link-local selalu diblokir; seluruh A/AAAA di-resolve, IP dipin via `CURLOPT_RESOLVE`, redirect off, aman Octane), `ApOcrManager` dengan driver `deterministic_pdf_text`, `openai_compatible_vision`, dan `fake`, serta `OcrExtractionSanitizer` yang hanya meloloskan field tagihan aman (tanpa `account_id`/`supplier_id`/`status`/`match_status`/`journal_entry_id`).
- **Unggah OCR chunk privat, guard bom PDF/gambar, job async, dan API draft bill** ([#1662](https://github.com/gmedia/erp/pull/1662), issue [#1650](https://github.com/gmedia/erp/issues/1650)): purpose chunk upload `supplier_bill_ocr_document` di disk privat `export_private` (folder `ap-ocr/documents`, `pdf`/`png`/`jpg`/`jpeg`/`webp`, maks. `10 MB`, menolak `application/octet-stream`); `ApOcrDocumentBombGuard` memeriksa ukuran, `PdfStampSanitizer::assertSafeSourcePdf()`, maks. `10` halaman / `256 KB` teks terdekompresi, serta header dimensi gambar `<= 6000 px` dan `<= 20 juta piksel` tanpa decode piksel penuh; `ProcessSupplierBillOcrJob` (antrean, `WithoutOverlapping`, `tries=2`, `timeout=90`) mencocokkan pemasok/PO per perusahaan+cabang; endpoint `routes/api/ap-ocr.php` (daftar/detail ULID, buat job via `upload_id`, `create-draft-bill` idempoten yang hanya membuat tagihan `draft` tanpa jurnal).
- **Proactive Financial Anomaly Guard: skema, 4 aturan `STATUTORY`, API, dan scheduler** ([#1656](https://github.com/gmedia/erp/pull/1656), issue [#1655](https://github.com/gmedia/erp/issues/1655)): tabel `financial_anomaly_alerts` (ULID, unik per `(company_id, rule_code, subject_type, subject_id)`, status `open`/`acknowledged`/`resolved`/`dismissed`, bukti JSON skalar, jejak audit penyelesaian); izin `anomaly_alert` + `.view`/`.scan`/`.resolve`; `FinancialAnomalyRuleEvaluator` deterministik zero-LLM untuk `DUPLICATE_SUPPLIER_BILL` (jendela 7 hari), `OFF_HOURS_MANUAL_JOURNAL` (WIB di luar jam kerja/akhir pekan di atas ambang material), `UNIT_PRICE_SPIKE` (`>= 1,5x` rata-rata historis dengan min. 3 baris), dan `SPLIT_PAYMENT_THRESHOLD` (beberapa pembayaran AP harian di bawah ambang namun total mencapai ambang), dengan pengecualian jurnal `opening`/`closing`/`system`/cutover `OB-`/`CUTOVER-OB-`; `ScanFinancialAnomaliesAction` idempoten; endpoint `routes/api/anomaly-alerts.php` (filter, scan `lookback_days` 1–90, resolve dengan catatan); command `anomaly-guard:scan {--days=30}` terjadwal harian `05:30` (`withoutOverlapping`) dan event domain `financial_anomaly.detected`.
- **UI `/anomaly-alerts`, demo seeder, panduan, dan E2E** ([#1663](https://github.com/gmedia/erp/pull/1663), issue [#1658](https://github.com/gmedia/erp/issues/1658)): halaman `/anomaly-alerts` (kartu ringkasan, filter status/tingkat/aturan, dialog detail + bukti + jejak audit, pemindaian manual, penyelesaian `acknowledged`/`resolved`/`dismissed` wajib catatan minimal 3 karakter dan final setelah ditutup), menu drop-in `anomaly-alerts.php` (ikon `AlertTriangle`), `DemoFinancialAnomalyAlertsSeeder` untuk empat aturan dan seluruh tahap workflow, panduan [docs/user-guide-anomaly-alerts.md](./docs/user-guide-anomaly-alerts.md), serta E2E `tests/e2e/anomaly-alerts/anomaly-alerts.spec.ts`.
- **UI OCR & 3-Way Match pada Tagihan Pemasok, demo seeder, panduan, dan E2E** ([#1664](https://github.com/gmedia/erp/pull/1664), issue [#1659](https://github.com/gmedia/erp/issues/1659)): dialog **Unggah & Praisi OCR** (`SupplierBillOcrDialog`) dengan `ChunkedFileInput` dan pratinjau hasil ekstraksi, dialog **Selisih Pencocokan** (`SupplierBillThreeWayMatchDialog`) untuk melihat exception dan menyetujui penimpaan selisih, `DemoApOcrThreeWayMatchSeeder` (kebijakan 3-way match nonaktif bawaan, job OCR selesai, draft bill tanpa jurnal), pembaruan [docs/user-guide-accounts-payable.md](./docs/user-guide-accounts-payable.md), terjemahan `ap_ocr`/`three_way_match`, serta E2E `tests/e2e/supplier-bills/ocr-three-way-match.spec.ts`.

#### Track 8B — Visual BPA Rules, Scheduled Pivot BI & Custom Fields v2 (`G10`)

- **Bus `ErpDomainEvent` pasca-commit dan skema Visual BPA Rules** ([#1643](https://github.com/gmedia/erp/pull/1643), issue [#1636](https://github.com/gmedia/erp/issues/1636)): amplop immutable `ErpDomainEvent` (nama event, perusahaan/cabang, subjek, payload skalar daftar-putih, kunci idempotensi, `hopDepth`, waktu) yang dipancarkan hanya di `DB::afterCommit` lewat `DomainEventWebhookPublisher`; observer domain diperluas untuk `SupplierBill`, `PurchaseOrder`, dan `StockMovement` (event `supplier_bill.confirmed`, `purchase_order.approved`, `stock.below_reorder`, `supplier_bill.match_exception`, `financial_anomaly.detected`); tabel `bpa_rules` dan `bpa_rule_executions` (ULID), model `BpaRule`/`BpaRuleExecution`, izin `bpa_rule` + `.create`/`.edit`/`.delete`.
- **Mesin BPA aman Octane: `BpaExecutionContext`, evaluator AST, job async, dan API** ([#1651](https://github.com/gmedia/erp/pull/1651), issue [#1641](https://github.com/gmedia/erp/issues/1641)): `BpaExecutionContext` di-bind `scoped` dan `runAtDepth()` memulihkan `hopDepth` via `finally`; `BpaConditionEvaluator` memvalidasi AST tertutup `all`/`any` (kedalaman maks. 3, maks. 20 predikat, operator `eq`/`neq`/`gt`/`gte`/`lt`/`lte`/`in`/`not_in`/`contains`/`is_empty`/`not_empty`, perbandingan numerik `bccomp` skala 4, tanpa `eval()`/regex pengguna); `BpaActionExecutor` membatasi 4 aksi aman (`send_in_app_notification`, `send_email_notification`, `dispatch_webhook` via ULID endpoint aktif, `create_follow_up_note`; maks. 10 aksi; penerima maks. 25 pengguna aktif non-terminated dengan visibilitas cabang; tanpa URL/email bebas); `EvaluateBpaRulesJob` asinkron dengan idempotensi `(bpa_rule_id, event_idempotency_key)`, batas 25 aturan aktif per `(company_id, event_name)` urut `priority`, dan `skipped_hop_guard` untuk `hopDepth >= 1`; endpoint `routes/api/bpa-rules.php` (CRUD ULID, katalog event/field, dry-run, riwayat eksekusi).
- **Custom Fields v2: 15 entitas, tipe `calculated` DAG, `lookup`, visibilitas bersyarat, dan tenant check** ([#1638](https://github.com/gmedia/erp/pull/1638), issue [#1637](https://github.com/gmedia/erp/issues/1637)): entitas diperluas menjadi `15` (`customers`, `suppliers`, `products`, `employees`, `assets`, `goods_receipts`, `delivery_orders`, `purchase_orders`, `sales_orders`, `customer_invoices`, `supplier_bills`, `projects`, `production_orders`, `crm_leads`, `journal_entries`); tipe field `lookup` dan `calculated`; `CustomFieldFormulaEvaluator` murni PHP+BCMath tanpa `eval()` (`+ - * /`, kurung, `ROUND`/`MIN`/`MAX`/`ABS`, referensi `{field_code}`, batas 500 karakter/64 token/kedalaman 16, hasil `null` bila operand hilang/pembagian nol/di luar batas); validasi siklus dependensi formula/lookup/visibilitas di bawah lock; allowlist atribut `lookup` per entitas tanpa PII mentah; kolom `custom_field_definitions.visibility_rule` (JSON) dan aturan visibilitas bersyarat; relasi tenant check pada field `relation`; resolusi batch lookup di `CustomFieldValueService`.
- **Builder Custom Fields v2 dan E2E** ([#1647](https://github.com/gmedia/erp/pull/1647), issue [#1642](https://github.com/gmedia/erp/issues/1642)): UI `CustomFieldForm` diperluas untuk formula, lookup, dan kondisi visibilitas (`eq`/`neq`/`in`/`truthy`/`falsy`), panel nilai field kustom per record (`RecordCustomFieldsPanel`), utilitas bersama `customFieldFormModel`/`customFieldVisibility`/`customFieldValuePrimitives`, dukungan impor/ekspor definisi v2, terjemahan `custom_fields`, serta E2E `tests/e2e/custom-fields/custom-fields-v2.spec.ts`.
- **UI `/bpa-rules`, demo seeder realistis, dan panduan** ([#1657](https://github.com/gmedia/erp/pull/1657), issue [#1644](https://github.com/gmedia/erp/issues/1644)): halaman `/bpa-rules` dengan builder visual kondisi ALL/ANY, pemilih aksi aman, dialog dry-run, dan riwayat eksekusi (`BpaRuleDialog`), menu drop-in `bpa-rules.php` (ikon `GitBranch`), `DemoBpaRulesSeeder` berisi empat aturan realistis (tiga aktif, satu nonaktif) beserta riwayat `executed`/`skipped_conditions`/`skipped_hop_guard`, serta panduan [docs/user-guide-bpa-rules.md](./docs/user-guide-bpa-rules.md).
- **Scheduled Pivot BI: skema, mesin pengiriman, guard cabang karyawan berhenti, dan scheduler** ([#1652](https://github.com/gmedia/erp/pull/1652), issue [#1648](https://github.com/gmedia/erp/issues/1648)): tabel `pivot_report_schedules` dan `pivot_report_deliveries` (ULID), model `PivotReportSchedule`/`PivotReportDelivery`, izin `pivot_report.schedule`; `DeliverScheduledPivotReportService` untuk CRUD jadwal (harian/mingguan/bulanan, `run_hour_wib`, `date_window` relatif WIB, format `csv`/`xlsx`, kanal `in_app`/`email`, maks. 25 penerima), `run-now`, riwayat pengiriman, unduhan hasil, dan `dispatchDue`; irisan scope cabang owner ∩ penerima ∩ cabang jadwal dengan pemeriksaan ulang saat eksekusi; `BranchScopeResolver` mendapat guard terminasi (`allowedBranchIds()` mengembalikan `[]` bagi karyawan dengan riwayat employment tanpa employment aktif; `strictAllowedBranchIds()` mewajibkan employment aktif non-terminated di perusahaan aktif); endpoint `/api/pivot-schedules*` dan `/api/pivot-deliveries/{ulid}/download`; command `pivot-bi:dispatch-scheduled` tiap 15 menit (`withoutOverlapping`).
- **UI penjadwalan Pivot BI di `/reports/pivot-builder` dan E2E** ([#1669](https://github.com/gmedia/erp/pull/1669), issue [#1654](https://github.com/gmedia/erp/issues/1654)): panel `PivotSchedulesPanel`, dialog jadwal `PivotScheduleDialog`, riwayat pengiriman `PivotDeliveryHistoryDialog`, tipe bersama `pivot-bi/types.ts`, integrasi ke halaman `/reports/pivot-builder`, terjemahan `pivot_bi`, serta E2E `tests/e2e/pivot-bi/pivot-schedules.spec.ts`.
- **E2E desktop/mobile Visual BPA Rules** ([#1665](https://github.com/gmedia/erp/pull/1665), issue [#1653](https://github.com/gmedia/erp/issues/1653)): `tests/e2e/bpa-rules/bpa-rules.spec.ts` mencakup builder visual, dry-run, riwayat eksekusi, dan tata letak mobile light/dark.

### Changed

#### CI & Tests

- **Perbaikan fixture E2E `createDepartment`** ([#1661](https://github.com/gmedia/erp/pull/1661), issue [#1660](https://github.com/gmedia/erp/issues/1660)): nama departemen hasil helper E2E dikapitalisasi agar konsisten lintas shard.
- **Refresh shard E2E** (`tests/.e2e/shards.json`): spec baru (`anomaly-alerts`, `bpa-rules`, `custom-fields/custom-fields-v2`, `pivot-bi/pivot-schedules`, `supplier-bills/ocr-three-way-match`) diseimbangkan ke `10` shard LPT; `326` spec aktif, `44` spec tanpa durasi terukur memakai fallback median `9.154s` (dari run `49953292623`), variasi bobot shard turun dari `max 652.4s / min 223.4s / stddev 142.5s` menjadi `max 453.7s / min 452.6s / stddev 0.3s` (`-30.5%`).

## [2.3.0] - 2026-12-17

Rilis `v2.3.0` menutup Wave 1 dan Wave 2 pasca-`v2.2.0`: **Track 7A** Guided Cutover & Opening Balance Migration Engine (`G8`), **Track 7B-1** Indonesian Treasury: Kontrabon & 3-Stage Giro Mundur (`G9` Wave 1), **Track 7B-2** SNAP BI Banking, Peruri e-Meterai & Marketplace ATP Buffer (`G9` Wave 2), dan **Track 7C** Offline RF Barcode/QR WMS PWA & Scoped Integration Platform (`G12` Wave 1). Seluruh migrasi database bersifat **aditif dan non-destruktif** (`16` migrasi baru, `15` tabel baru, `350` migrasi total, `280` tabel aktif), disertai akun COA baru `39900`/`11150`/`21170`, `6` entri menu baru, dan `19` izin baru (`199` menu, `590` izin pada database hasil seed). Baseline empiris: `146` berkas route API, `277` model (`266` tingkat atas), `106` seeder, `180` factory, `216` halaman React, `89` panduan pengguna, `1.118` berkas Pest (`12` shard), dan `321` spec Playwright web aktif (`155` direktori aktif dari `156`, `10` shard time-balanced). Panduan upgrade: [docs/upgrade/v2.2-to-v2.3.md](./docs/upgrade/v2.2-to-v2.3.md). Issue rilis: [#1625](https://github.com/gmedia/erp/issues/1625).

### Added

#### Track 7A — Guided Cutover & Opening Balance Migration Engine (`G8`)

- **Fondasi cutover, akun `39900`, dan unggahan privat** ([#1598](https://github.com/gmedia/erp/pull/1598), issue [#1577](https://github.com/gmedia/erp/issues/1577)): tabel `migration_batches`, `migration_staging_rows`, dan `migration_batch_records` (ULID, `book_code = STATUTORY`), izin `data_migration` + `.create`/`.commit`/`.rollback`, akun ekuitas daun **`39900` (Saldo Awal Ekuitas / Opening Balance Clearing)** di bawah `30000` pada setiap COA version beserta setting `migration_opening_clearing_account_id`, purpose chunk upload `migration_cutover_spreadsheet` di disk privat `export_private` (hanya `.xlsx`/`.csv`/`.txt`, maks. `50 MB`), serta `SpreadsheetArchiveGuard` (perlindungan ZIP-bomb, read-data-only, pre-calculate formula off, dan netralisasi injeksi formula CSV).
- **Preset Accurate/Jurnal/Odoo/Excel dan streaming staging** ([#1609](https://github.com/gmedia/erp/pull/1609), issue [#1588](https://github.com/gmedia/erp/issues/1588)): `MigrationPresetRegistry` dengan empat preset sumber (Accurate Online/Accurate 5, Mekari Jurnal, Odoo 16–18, Standard Excel/CSV) untuk delapan jenis data cutover, pemetaan kolom per batch, serta `SpreadsheetStreamReader` berbasis `WithChunkReading` (`1.000` baris) ke `migration_staging_rows` tanpa memuat seluruh berkas ke memori.
- **Mesin dry-run rekonsiliasi dan guard arus kas opening** ([#1612](https://github.com/gmedia/erp/pull/1612), issue [#1589](https://github.com/gmedia/erp/issues/1589)): `CutoverDryRunReconciliationService` memvalidasi baris staging, menyeimbangkan `Dr = Cr` per cabang, menolak commit bila saldo akun `39900 != 0.00` di cabang mana pun, dan memposting cutover kas sebagai `journal_type = 'opening'` (`reference = CUTOVER-OB-{ulid}`) agar masuk saldo kas awal tanpa menggelembungkan arus kas operasi.
- **Commit engine `Bus::batch` dan two-tier rollback** ([#1614](https://github.com/gmedia/erp/pull/1614), issue [#1600](https://github.com/gmedia/erp/issues/1600)): `CutoverCommitService` + `CommitMigrationBatchChunkJob` (`500` baris/job, middleware `WithoutOverlapping` per perusahaan) untuk master, saldo awal GL, open AR/AP, persediaan, dan aset tetap; hook `is_opening_balance`/`match_status` pada AR/AP; serta rollback dua tingkat (`rollback` sebelum commit dan `reverse-committed` lewat `ReverseDocumentJournalAction`, menolak `422` bila periode ditutup atau dokumen punya mutasi hilir, tanpa hard-delete jurnal terposting).
- **Guided Cutover Wizard UI, demo seeder sekunder, dan panduan pengguna** ([#1616](https://github.com/gmedia/erp/pull/1616), issue [#1606](https://github.com/gmedia/erp/issues/1606)): halaman `/settings/data-migration` (wizard lima langkah: preset & unggah, pemetaan kolom, staging review, dry-run rekonsiliasi `39900`, commit/rollback) dengan komponen shadcn; `DemoCutoverMigrationSeeder` opsional (tidak dipanggil `DatabaseSeeder`) yang berjalan pada perusahaan demo sekunder `PT Sinar Mitra Lestari` tanpa menyentuh GL perusahaan utama; panduan [docs/user-guide-data-migration.md](./docs/user-guide-data-migration.md).
- **E2E desktop/mobile Guided Cutover** ([#1618](https://github.com/gmedia/erp/pull/1618), issue [#1607](https://github.com/gmedia/erp/issues/1607)): `tests/e2e/data-migration/data-migration.spec.ts` mencakup preset, chunk upload, pemetaan, error staging, dry-run `39900 = 0.00` per cabang, gate commit, commit master lewat antrean, guard rollback, serta tata letak mobile `390×844` light/dark.

#### Track 7B-1 — Indonesian Treasury: Kontrabon & 3-Stage Giro Mundur (`G9` Wave 1)

- **Kontrabon (Tukar Faktur) nol-GL** ([#1602](https://github.com/gmedia/erp/pull/1602), issue [#1582](https://github.com/gmedia/erp/issues/1582)): tabel `kontrabons` dan `kontrabon_items` (ULID), kolom `original_due_date` dan `active_kontrabon_id` pada `customer_invoices`/`supplier_bills`, izin `kontrabon` + `.create`/`.edit`/`.delete`/`.acknowledge`, serta `KontrabonService` yang menggeser `due_date = agreed_due_date` saat diakui (laporan aging & proyeksi arus kas akurat) tanpa memposting jurnal GL.
- **Mesin 3-tahap Giro Mundur dan eksposur batas kredit** ([#1611](https://github.com/gmedia/erp/pull/1611), issue [#1585](https://github.com/gmedia/erp/issues/1585)): tabel `post_dated_checks`, `post_dated_check_allocations`, dan `post_dated_check_journals` (ULID), akun non-kas **`11150` (Giro Diterima Belum Cair)** di bawah `11000` dan **`21170` (Giro Diberikan Belum Cair)** di bawah `21000` dengan `is_cash_flow = false` (PSAK 2), setting `giro_receivable_account_id`/`giro_payable_account_id`, izin `post_dated_check` + `.create`/`.edit`, siklus `received` (terima giro AR/terbit giro AP) → `deposited` → `cleared`/`bounced`/`cancelled` dengan jurnal tahap `received`/`cleared`/`bounced` pada akun non-kas `11150`/`21170`, jurnal pembalik pada tolakan tanpa menghapus jurnal Tahap 1, pemulihan status faktur `overdue`, serta giro AR aktif dalam perhitungan pemakaian batas kredit pelanggan.
- **UI `/finance/kontrabon` & `/finance/post-dated-checks`, demo seeder, dan panduan pengguna** ([#1615](https://github.com/gmedia/erp/pull/1615), issue [#1591](https://github.com/gmedia/erp/issues/1591)): halaman daftar/detail/form/aksi berbasis shadcn dan komponen finance bersama, `DemoKontrabonGiroSeeder` idempoten yang membentuk dokumen lewat service domain, serta panduan [docs/user-guide-kontrabon-giro.md](./docs/user-guide-kontrabon-giro.md).
- **E2E Kontrabon & Giro Mundur** ([#1617](https://github.com/gmedia/erp/pull/1617), issue [#1604](https://github.com/gmedia/erp/issues/1604)): `tests/e2e/kontrabon-giro/kontrabon-giro.spec.ts` (desktop & mobile light/dark).
- **Kontrak OpenAPI 3.1 terkunci ke `/api/external/v1` dan explorer unduhan** ([#1597](https://github.com/gmedia/erp/pull/1597), issue [#1579](https://github.com/gmedia/erp/issues/1579); [#1608](https://github.com/gmedia/erp/pull/1608), issue [#1601](https://github.com/gmedia/erp/issues/1601)): `config/scramble.php` dibatasi ke `api/external/v1` dengan OpenAPI 3.1, rute docs bawaan Scramble dimatikan, schema respons memakai `FieldAllowlistFilter::SAFE_FIELDS` dan judul netral `Setting::get('company_name')`; endpoint `GET /api/api-keys/openapi.json` (izin `api_key`) dan tab **Kontrak OpenAPI 3.1** pada `/admin/api-keys` untuk menjelajah, menyalin, dan mengunduh `openapi.json`.

#### Track 7B-2 — SNAP BI Banking, Peruri e-Meterai & Marketplace ATP Buffer (`G9` Wave 2)

- **Anti-oversell Marketplace: `AvailableToPromiseCalculator` dan `safety_buffer_qty`** ([#1626](https://github.com/gmedia/erp/pull/1626), issue [#1619](https://github.com/gmedia/erp/issues/1619); [#1633](https://github.com/gmedia/erp/pull/1633), issue [#1620](https://github.com/gmedia/erp/issues/1620)): sinkronisasi stok marketplace memakai kalkulator ATP BCMath murni (`on_hand - reserved`) dikurangi buffer pengaman per koneksi (`marketplace_connections.safety_buffer_qty`) dan override per pemetaan (`marketplace_product_mappings.safety_buffer_qty`, `NULL` mewarisi koneksi); kontrol UI buffer pada halaman koneksi/pemetaan Marketplace beserta E2E `marketplace/safety-buffer.spec.ts`.
- **Konektor SNAP BI langsung: signer, klien B2B, dan tarik mutasi intraday** ([#1627](https://github.com/gmedia/erp/pull/1627), issue [#1621](https://github.com/gmedia/erp/issues/1621)): `SnapBiSignatureService` (token B2B RSA-SHA256, tanda tangan layanan HMAC-SHA512, verifikasi masuk RSA/HMAC), `SnapBiClient` dengan transport HTTPS terpin (`CURLOPT_RESOLVE`, redirect off, validasi `WebhookUrlValidator`), `PullSnapBiBankStatementAction` yang mengimpor mutasi intraday ke rekonsiliasi bank terbuka tanpa memposting jurnal, tabel `snap_bi_connections`/`snap_bi_webhook_events` (ULID, kredensial terenkripsi), izin `snap_bi` + `.manage`/`.sync`.
- **Webhook VA publik SNAP BI, UI `/snap-bi`, panduan, dan E2E** ([#1631](https://github.com/gmedia/erp/pull/1631), issue [#1622](https://github.com/gmedia/erp/issues/1622)): endpoint publik `POST /api/webhooks/snap-bi/{connection}/va-payment` (koneksi ber-ULID, verifikasi `X-SIGNATURE` RSA/HMAC + `X-TIMESTAMP`/`X-EXTERNAL-ID`, `allowed_webhook_cidrs` fail-closed, limiter `snap-bi-webhooks` `120`/menit per IP+ULID, idempotensi dua tingkat) yang menyelesaikan `PaymentIntent` cocok lewat `SettlePaymentIntentAction` (tanpa jurnal untuk event tak cocok); halaman `/snap-bi` dengan kredensial tulis-saja; panduan [docs/user-guide-snap-bi.md](./docs/user-guide-snap-bi.md); E2E `tests/e2e/snap-bi/snap-bi.spec.ts`.
- **Mesin Peruri e-Meterai fail-closed, sanitizer PDF dalam, dan tautan jurnal statutori** ([#1628](https://github.com/gmedia/erp/pull/1628), issue [#1623](https://github.com/gmedia/erp/issues/1623)): tabel `emeterai_configs`, `document_stamps`, dan `document_stamp_journals` (ULID), izin `emeterai` + `.manage`/`.stamp`/`.void`, driver default `disabled` + `is_active = false`, ambang wajib UU Bea Meterai No. 10/2020 (`nominal IDR > Rp5.000.000`, strict `>`) dan pemeteraian sukarela, `PdfStampSanitizer` yang menolak PDF aktif/berbahaya, purpose chunk upload `emeterai_source_pdf` di disk privat `export_private` (maks. `10 MB`), serta tautan jurnal `STATUTORY` melalui `document_stamp_journals` (tanpa FK jurnal tunggal di `document_stamps`).
- **UI `/emeterai`, `ChunkedFileInput`, `DemoEmeteraiSeeder`, panduan, dan E2E** ([#1632](https://github.com/gmedia/erp/pull/1632), issue [#1624](https://github.com/gmedia/erp/issues/1624)): halaman `/emeterai` (tab Meterai Dokumen, Dokumen Memenuhi Syarat, Konfigurasi Konektor) dengan unggah PDF via `ChunkedFileInput`; `DemoEmeteraiSeeder` idempoten (konfigurasi nonaktif, jejak `draft`/`stamped`/`failed`/`voided` tanpa membuat faktur/jurnal baru); panduan [docs/user-guide-emeterai.md](./docs/user-guide-emeterai.md); E2E `tests/e2e/emeterai/emeterai.spec.ts`.

#### Track 7C — Offline RF Barcode/QR WMS PWA & Scoped Integration Platform (`G12` Wave 1)

- **Pensiun ENUM `stock_movements.movement_type`, pre-reservasi pick WMS, dan `AvailableToPromiseCalculator`** ([#1595](https://github.com/gmedia/erp/pull/1595), issue [#1578](https://github.com/gmedia/erp/issues/1578)): kolom `stock_movements.movement_type` dilebarkan dari ENUM 23 nilai ke `VARCHAR(40)` + indeks komposit `(company_id, warehouse_id, product_id, moved_at)` (`stock_movements_company_warehouse_product_moved_idx`); tabel `wms_pick_reservations` (ULID) untuk reservasi `(warehouse_bin_id, product_lot_id, qty)` saat wave/pick; kalkulator ATP bersama (`on_hand - so_reserved - wms_pick_reserved - mkt_buffer`) berbasis BCMath murni.
- **Batch scan offline WMS idempoten dan konflik stok `409`** ([#1610](https://github.com/gmedia/erp/pull/1610), issue [#1587](https://github.com/gmedia/erp/issues/1587)): tabel `wms_offline_scan_operations` (ULID), `client_operation_id` unik untuk replay idempoten, endpoint `POST /api/wms/offline-scans` dan `/batch`, serta respons `409 wms.offline_stock_conflict` berisi `available_qty` dan `alternate_bins_lots` FEFO untuk operasi `pick`/`putaway`/`bin_transfer`/`cycle_count`.
- **Parser GS1-128 isomorfik TS+PHP, lookup barcode `max:255`, dan generator ZPL tersanitasi** ([#1599](https://github.com/gmedia/erp/pull/1599), issue [#1583](https://github.com/gmedia/erp/issues/1583)): parser GS1-128 di klien (`resources/js/components/wms/gs1-128.ts`) dan server (GTIN-14 Mod-10, FNC1 `\x1D`, AI variabel, aturan `YYMM00`), kenaikan batas `WmsBarcodeLookupController` `120 → 255`, serta sanitasi karakter kontrol `^`/`~` pada field `^FD` sebelum render label ZPL.
- **Offline RF scanner PWA, dialog konflik, cetak ZPL, panduan, dan E2E** ([#1613](https://github.com/gmedia/erp/pull/1613), issue [#1592](https://github.com/gmedia/erp/issues/1592)): halaman `/wms/rf-scanner` dengan antrean outbox localStorage, sinkronisasi berurutan, dialog resolusi konflik `409` (pakai bin/lot alternatif atau partial pick FEFO), unduh/preview label ZPL, serta umpan balik suara/getaran; panduan [docs/user-guide-wms-rf-offline.md](./docs/user-guide-wms-rf-offline.md); E2E `tests/e2e/wms/wms-offline-rf.spec.ts`.
- **Kontrak kompatibilitas klien POS `/api/pos/v1` v2.3** ([#1596](https://github.com/gmedia/erp/pull/1596), issue [#1581](https://github.com/gmedia/erp/issues/1581)): `PosClientV23ContractCompatibilityTest` mengunci kompatibilitas penuh offline client `gmedia/erp-pos-client` terhadap `/api/pos/v1`.
- **Scoped integration platform (`ApiKey` SHA-256) + OpenAPI 3.1** ([#1597](https://github.com/gmedia/erp/pull/1597), issue [#1579](https://github.com/gmedia/erp/issues/1579); [#1608](https://github.com/gmedia/erp/pull/1608), issue [#1601](https://github.com/gmedia/erp/issues/1601)): kunci `erp_live_<8 hex>_<64 hex>` disimpan sebagai SHA-256 hex (plaintext hanya tampil sekali), scope baca eksplisit (`products:read`, `sales_orders:read`, `customer_invoices:read`, `stock:read`, `subscriptions:read`, `manufacturing:read`, `projects:read`), allowlist field non-PII, IP/CIDR allowlist, limiter per-kunci, rute `/api/external/v1/*`, spesifikasi `/api/api-keys/openapi.json` (OpenAPI 3.1.0, hanya rute eksternal), dan tab kontrak OpenAPI 3.1 pada `/admin/api-keys`.

### Changed

#### CI & Dependencies

- **Atestasi hasil uji worker ber-HMAC dan verifier CI ringan `$BASE_SHA`** ([#1593](https://github.com/gmedia/erp/pull/1593), issue [#1580](https://github.com/gmedia/erp/issues/1580)): skrip `scripts/ci/worker-attest.sh` + `scripts/ci/verify-attestation.php` menandatangani ringkasan hasil shard dengan HMAC dan memverifikasi hanya perubahan sejak `$BASE_SHA` untuk mempercepat gate CI.
- **Isolasi fixture E2E lintas shard** ([#1630](https://github.com/gmedia/erp/pull/1630), issue [#1629](https://github.com/gmedia/erp/issues/1629)): fixture `approval-self` (cabang) dan `bank-reconciliations` (pegawai) diisolasi per spec agar shard time-balanced tidak saling mengganggu.
- **Pemetaan `affected-tests` untuk WMS barcode** ([#1594](https://github.com/gmedia/erp/pull/1594), Refs [#1583](https://github.com/gmedia/erp/issues/1583)): controller/rute WMS barcode dan fixture terkait dipetakan ke seleksi tes terdampak.
- **Bundel GitHub Actions minor/patch** ([#1574](https://github.com/gmedia/erp/pull/1574)): `docker/login-action` 3.3.0 → 3.7.0 dan `softprops/action-gh-release` 2.5.0 → 2.6.2.
- **Pest `4.7.8`** ([#1564](https://github.com/gmedia/erp/pull/1564)): pembaruan patch dev dependency `pestphp/pest` 4.7.4 → 4.7.8 pada `composer.lock`.
- **Refresh shard E2E** (`tests/.e2e/shards.json`): spec baru (`data-migration`, `emeterai`, `kontrabon-giro`, `snap-bi`, `wms-offline-rf`, `marketplace/safety-buffer`) diseimbangkan ke `10` shard LPT; `321` spec aktif, `39` spec tanpa durasi terukur memakai fallback median `9.154s`.

### Fixed

- **Mobile app — cek pembaruan tidak menyimpan stempel waktu saat request dibatalkan** ([#1605](https://github.com/gmedia/erp/pull/1605), issue [#1603](https://github.com/gmedia/erp/issues/1603)): `useMobileUpdateCheck` baru menyimpan `mobile_update_last_checked_at` setelah server menjawab, sehingga navigasi yang membatalkan request tidak menekan pengecekan berikutnya selama 6 jam; ditambah `inFlightRef` dan dua E2E regresi.
- **Rollback cutover aman terhadap data hilir** ([#1614](https://github.com/gmedia/erp/pull/1614), issue [#1600](https://github.com/gmedia/erp/issues/1600)): rollback batch yang sudah commit ditolak `422` bila periode akuntansi ditutup atau dokumen sudah memiliki pelunasan/mutasi hilir; jurnal terposting tidak pernah dihapus keras.
- **Pemulihan status faktur `overdue` pada tolakan giro** ([#1611](https://github.com/gmedia/erp/pull/1611), issue [#1585](https://github.com/gmedia/erp/issues/1585)): `CustomerInvoice::updatePaymentStatus()` mengembalikan faktur lewat jatuh tempo ke `overdue` (bukan `sent`) setelah giro ditolak, dengan jurnal pembalik pada `bounced_date`.

## [2.2.0] - 2026-12-17

Rilis `v2.2.0` mengemas pemolesan UX dan design system, demo seeder realistis pasca-`v1.8.0`, percepatan CI/shard, kebijakan pembaruan dependensi, serta remediasi keamanan pasca-`v2.1.1`. **Tidak ada migrasi, model, menu, atau izin baru**; skema database tetap identik dan sepenuhnya kompatibel dengan `v2.1.1` (zero DB schema breaking changes). Audit visual Live Demo desktop+mobile light/dark menutup `18/18` rute. Panduan upgrade: [docs/upgrade/v2.1.1-to-v2.2.md](./docs/upgrade/v2.1.1-to-v2.2.md). Issue rilis: [#1575](https://github.com/gmedia/erp/issues/1575).

### Security

- **Patch advisory keamanan Symfony** ([#1531](https://github.com/gmedia/erp/pull/1531), issue [#1530](https://github.com/gmedia/erp/issues/1530)): `composer.lock` memperbarui 8 paket Symfony (`symfony/error-handler`, `http-foundation`, `http-kernel`, `mailer`, `mime`, `routing`, `serializer`, `psr-http-message-bridge`) untuk menutup 34 advisory Composer, termasuk critical CVE-2026-149647 pada `symfony/psr-http-message-bridge`; `composer audit --locked` kembali `0` advisory.
- **Patch Guzzle GHSA-jxpx-53gf-mvvw** ([#1562](https://github.com/gmedia/erp/pull/1562), issue [#1557](https://github.com/gmedia/erp/issues/1557)): `guzzlehttp/guzzle` transitive `7.19.0 → 7.19.1` menutup advisory `GHSA-jxpx-53gf-mvvw` / `PKSA-m2sm-vwsc-j9wy`; `composer.json` tidak berubah dan `composer audit --locked` melaporkan `0` advisory.

### Added

- **Tipografi IBM Plex Sans & IBM Plex Mono self-hosted** ([#1527](https://github.com/gmedia/erp/pull/1527), issue [#1521](https://github.com/gmedia/erp/issues/1521)): mengganti Instrument Sans dengan `@fontsource-variable/ibm-plex-sans` dan `@fontsource/ibm-plex-mono` yang dibundel Vite (tanpa CDN/permintaan jaringan), serta menetapkan token `--font-sans`/`--font-mono` untuk keterbacaan tabel dan kode dokumen.
- **Date-time picker shadcn Calendar/Popover** ([#1524](https://github.com/gmedia/erp/pull/1524), issue [#1516](https://github.com/gmedia/erp/issues/1516)): mengganti input tanggal native (`type="date"`) pada rotasi shift, siklus appraisal, pivot builder, kurs exchange rate, penawaran CRM, billing langganan, dan portal vendor dengan `FilterDatePicker` berbasis shadcn Calendar + Popover yang mendukung mode form terkontrol, validasi, dan tanggal nonaktif.
- **Navigasi HRM Recruitment bertingkat** ([#1523](https://github.com/gmedia/erp/pull/1523), issue [#1514](https://github.com/gmedia/erp/issues/1514)): `/api/me` membangun pohon menu rekursif dengan filter izin per level tanpa N+1, `MenuResource` menyerialisasi anak bertingkat, sidebar/nav merender submenu bertingkat, dan izin `recruitment` ditambahkan ke menu induk `hr_payroll`.
- **Demo seeder realistis pasca-`v1.8.0`** ([#1528](https://github.com/gmedia/erp/pull/1528), issue [#1520](https://github.com/gmedia/erp/issues/1520)): menambahkan `DemoOmnichannelSeeder` idempoten (kanal WhatsApp/Email, percakapan `open`/`pending`/`closed`, pesan masuk/keluar) dan melengkapi tahap demo Field Sales (`planned`), Recruitment (lowongan/penawaran terminal), Appraisal (`draft`), Shift Scheduling (pola nonaktif, rotasi berakhir, swap ditolak/dibatalkan), Biometrik (perangkat nonaktif, punch `unknown`), Subkontrak, dan QC.

### Changed

- **Resiliensi 429 tanpa auto-logout paksa** ([#1522](https://github.com/gmedia/erp/pull/1522), issue [#1515](https://github.com/gmedia/erp/issues/1515)): sesi hanya dihapus pada `401`; respons `429`/5xx/jaringan mempertahankan token/pengguna dengan retry backoff terbatas dan menghormati `Retry-After`, sementara `ProtectedRoute` menampilkan status coba lagi. Limiter `throttle:api` bawaan dinaikkan dari `60` menjadi `240` permintaan/menit per pengguna dan dapat diatur lewat `API_RATE_LIMIT_PER_MINUTE`.
- **Redesain Vehicle Loans Request & Tax Reconciliation** ([#1526](https://github.com/gmedia/erp/pull/1526), issue [#1517](https://github.com/gmedia/erp/issues/1517)): tata letak datar/dense dengan `PageHeader` bersama, kartu seksi, kontrol shadcn, KPI `tabular-nums`, status semantik, serta empty/loading/error state yang konsisten.
- **Redesain CRM Omnichannel Inbox & Pipeline Dashboard + permukaan datar** ([#1525](https://github.com/gmedia/erp/pull/1525), issue [#1518](https://github.com/gmedia/erp/issues/1518)): panel datar tanpa border/shadow, filter toolbar satu baris, `ScrollArea`, skeleton/empty/error state, kartu KPI datar, grafik tanpa drop-shadow, dan penghapusan zebra/inset shadow kanan pada tabel laporan.
- **Design review modul Finance** ([#1529](https://github.com/gmedia/erp/pull/1529), issue [#1519](https://github.com/gmedia/erp/issues/1519)): migrasi shell laporan keuangan ke `PageHeader`, penghapusan border/shadow/zebra berlebih, `tabular-nums`, badge status semantik, filter di header, lokalisasi label, dan penggantian kontrol native dengan komponen shadcn.
- **CI & tooling lebih cepat** ([#1544](https://github.com/gmedia/erp/pull/1544)/[#1538](https://github.com/gmedia/erp/issues/1538), [#1551](https://github.com/gmedia/erp/pull/1551)/[#1550](https://github.com/gmedia/erp/issues/1550), [#1572](https://github.com/gmedia/erp/pull/1572)/[#1570](https://github.com/gmedia/erp/issues/1570), [#1552](https://github.com/gmedia/erp/pull/1552)/[#1535](https://github.com/gmedia/erp/issues/1535), [#1573](https://github.com/gmedia/erp/pull/1573)/[#1571](https://github.com/gmedia/erp/issues/1571)): pre-pull image layanan Sail dari `mirror.gcr.io`; perluasan `scripts/ci/affected-tests.php` dan dukungan drop-in modular (`resources/js/route-modules/modules/*.tsx`, `database/seeders/{menus,permissions}/*.php`) + output `mobile_needed` (`T7-PRE-PR0`); refresh `tests/.pest/shards.json` menjadi `1.091` kelas; shard Playwright E2E seimbang durasi (`tests/.e2e/shards.json`, LPT menurunkan beban shard maksimum `-32%`), merge coverage Pest di PHP host, dan cache exact-hash `public/build` untuk Vite.
- **GitHub Actions Node 24-native** ([#1561](https://github.com/gmedia/erp/pull/1561), issue [#1559](https://github.com/gmedia/erp/issues/1559)): seluruh action SHA-pinned dimigrasikan ke major versi Node 24 (`actions/checkout@v7.0.1`, `setup-node@v7.2.0`, `cache@v6.1.0`, `upload-artifact@v7.0.2`, `download-artifact@v8.0.2`, `setup-java@v6.3.0`, `sonarqube-scan-action@v8.5.1`).
- **Kebijakan dependensi & audit CI** ([#1498](https://github.com/gmedia/erp/pull/1498)/[#1497](https://github.com/gmedia/erp/issues/1497), [#1556](https://github.com/gmedia/erp/pull/1556)/[#1554](https://github.com/gmedia/erp/issues/1554), [#1560](https://github.com/gmedia/erp/pull/1560)/[#1558](https://github.com/gmedia/erp/issues/1558)): menambahkan konfigurasi Dependabot dan job `dependency-audit`; menambahkan `ignore: semver-major` untuk ekosistem Composer/npm/GitHub Actions; melewati pemindaian SonarQube Cloud pada PR Dependabot/fork tanpa `SONAR_TOKEN` dengan notice yang jelas.
- **Bundel pembaruan minor/patch & Larastan 3.16** ([#1499](https://github.com/gmedia/erp/pull/1499), [#1505](https://github.com/gmedia/erp/pull/1505), [#1567](https://github.com/gmedia/erp/pull/1567), [#1537](https://github.com/gmedia/erp/pull/1537)/[#1533](https://github.com/gmedia/erp/issues/1533)): pembaruan Composer minor/patch (17 paket, termasuk `dedoc/scramble` 0.13.55, `laravel/fortify` 1.45.0, `laravel/sanctum` 4.5.0, `sentry/sentry-laravel` 4.31.0, `larastan/larastan` 3.16.0), GitHub Actions minor/patch (`ReactiveCircus/android-emulator-runner` 2.38.0), npm minor/patch (46 paket, termasuk React 19.3.1, `@tanstack/react-query` 5.108.7, Tailwind CSS 4.3.5, `@playwright/test` 1.66.0, `@capacitor/*` 8.7.1), serta perbaikan 11 error analisis statis Larastan 3.16/PHPStan 2.4 tanpa melonggarkan `phpstan.neon`.

### Fixed

- **Audit visual Live Demo 18/18 desktop+mobile light/dark** ([#1545](https://github.com/gmedia/erp/pull/1545)/[#1539](https://github.com/gmedia/erp/issues/1539), [#1546](https://github.com/gmedia/erp/pull/1546)/[#1540](https://github.com/gmedia/erp/issues/1540), [#1547](https://github.com/gmedia/erp/pull/1547)/[#1543](https://github.com/gmedia/erp/issues/1543), [#1548](https://github.com/gmedia/erp/pull/1548)/[#1542](https://github.com/gmedia/erp/issues/1542), [#1549](https://github.com/gmedia/erp/pull/1549)/[#1541](https://github.com/gmedia/erp/issues/1541), [#1555](https://github.com/gmedia/erp/pull/1555)/[#1553](https://github.com/gmedia/erp/issues/1553), [#1569](https://github.com/gmedia/erp/pull/1569)/[#1563](https://github.com/gmedia/erp/issues/1563), [#1536](https://github.com/gmedia/erp/pull/1536)/[#1532](https://github.com/gmedia/erp/issues/1532)): perbaikan menyeluruh pada HRM & Recruitment, WMS & Manufacturing, breadcrumb/kontrol/kartu mobile bersama, CRM Inbox/POS Variances/Custom Fields/Pivot/Mobile Dashboard, Pipeline Dashboard/P&L per Departemen/BHC, clipping tabel Production Cost Variance & P&L per Departemen, lebar input `ReportConfigurationForm` di Tailwind v4.3/Chromium 160, serta footer dialog view mobile dan stabilisasi uji E2E.
- **Tipografi, tanggal, angka, dan status konsisten** pada halaman terdampak: `formatCurrency`/`formatNumber`/`formatDate`/`formatDateTime`, `tabular-nums`, badge status semantik, `PageBanner`, serta paritas terjemahan `en`/`id`.
- **Stabilisasi uji E2E Vehicle Loans & HR Overtime** ([#1576](https://github.com/gmedia/erp/pull/1576)/[#1568](https://github.com/gmedia/erp/issues/1568), [#1586](https://github.com/gmedia/erp/pull/1586)): helper `submitVehicleLoanRequest` kini menunggu respons `POST` buat dan `POST` submit (termasuk navigasi ke `/vehicle-loans/my`) sebelum membaca ULID, sementara pemeriksaan rate-config `hr-overtime` menunggu respons `POST`/`PUT`/`DELETE` dan penutupan dialog/alertdialog sebelum verifikasi.

## [2.1.1] - 2026-12-15

Rilis patch `v2.1.1` adalah remediasi keamanan pasca-audit **Track 6C** ([#1485](https://github.com/gmedia/erp/issues/1485), laporan [docs/audit/track-6c-security-review-2026-12-15.md](./docs/audit/track-6c-security-review-2026-12-15.md)) beserta pembaruan dependensi dan percepatan CI. Tidak ada migrasi, model, menu, atau izin baru; skema database `v2.1.0` tetap kompatibel. Panduan upgrade: [docs/upgrade/v2.1.0-to-v2.1.1.md](./docs/upgrade/v2.1.0-to-v2.1.1.md). Issue rilis: [#1495](https://github.com/gmedia/erp/issues/1495).

### Security

- **CRM omnichannel — lampiran balasan (C-01)** ([#1494](https://github.com/gmedia/erp/pull/1494), issue [#1489](https://github.com/gmedia/erp/issues/1489)): lampiran balasan hanya menerima token chunk upload ber-purpose `omnichannel_attachment` (`UploadTokenRule`); path/file lokal dari klien ditolak (`422`), berkas dipromosikan ke disk privat `export_private`, dan `OmnichannelOutboundMail`/adapter hanya menerima deskriptor disk/prefix yang diizinkan.
- **CRM omnichannel — webhook fail-closed (H-01, H-02, I-01)** ([#1494](https://github.com/gmedia/erp/pull/1494), issue [#1489](https://github.com/gmedia/erp/issues/1489)): WhatsApp POST wajib `app_secret` + HMAC `X-Hub-Signature-256`; `hub.mode`/`hub.verify_token`/`hub.challenge` hanya untuk GET; Email aktif wajib `webhook_secret` atau `verify_token` dan HMAC diutamakan untuk POST; kanal tanpa rahasia atau adapter yang gagal selalu ditolak (`401`/`403`), dan kontrak fail-closed didokumentasikan pada antarmuka adapter omnichannel/marketplace.
- **CRM omnichannel — override `base_url` (H-03)** ([#1494](https://github.com/gmedia/erp/pull/1494), issue [#1489](https://github.com/gmedia/erp/issues/1489)): `base_url` per kanal ditolak saat validasi dan diabaikan adapter; panggilan keluar selalu memakai base URL resmi instalasi sehingga token tersimpan tidak dikirim ke host yang dikendalikan kanal.
- **CRM omnichannel — PII metadata (M-01)** ([#1494](https://github.com/gmedia/erp/pull/1494), issue [#1489](https://github.com/gmedia/erp/issues/1489)): metadata email (`to`, `cc`, `subject`, `message_id`, dll.) dipseudonimkan rekursif sebelum disimpan, pada metadata keluar, dan saat ditampilkan API; `pii_redacted` mencerminkan redaksi metadata.
- **CRM omnichannel — cakupan penanggung jawab & sanitasi config (L-01, L-02)** ([#1494](https://github.com/gmedia/erp/pull/1494), issue [#1489](https://github.com/gmedia/erp/issues/1489)): `assigned_user_id` wajib berada di perusahaan dan cabang percakapan; resource kanal menyembunyikan kunci config sensitif termasuk `key`/`*_key`, selaras dengan resource Marketplace.
- **Field Sales — cakupan `sales_user_id` dan kunjungan aktif (H-04)** ([#1492](https://github.com/gmedia/erp/pull/1492), issue [#1490](https://github.com/gmedia/erp/issues/1490)): target sales wajib berada di perusahaan dan cabang kunjungan; penugasan sales lain memerlukan `view_all_branches`; pemeriksaan kunjungan aktif dibatasi per perusahaan + cabang; nama sales asing tidak diekspos.
- **Field Sales — otorisasi perubahan kunjungan (M-02)** ([#1492](https://github.com/gmedia/erp/pull/1492), issue [#1490](https://github.com/gmedia/erp/issues/1490)): pembatalan, perubahan catatan, dan lampiran foto kini menegakkan kepemilikan (pemilik kunjungan atau `view_all_branches`), bukan hanya izin cabang/perusahaan.
- **Lintas modul — normalisasi perusahaan legacy null (L-03)** ([#1492](https://github.com/gmedia/erp/pull/1492), issue [#1490](https://github.com/gmedia/erp/issues/1490)): `CompanyScopeResolver::normalizeCompanyId()` menormalkan `company_id = null` ke perusahaan default pada pemeriksaan tautan omnichannel, validasi/sinkronisasi Marketplace, dan akses Field Sales.

### Changed

- **Pembaruan dependensi keamanan** ([#1493](https://github.com/gmedia/erp/pull/1493), issue [#1491](https://github.com/gmedia/erp/issues/1491)): `laravel/framework` `^12.77` (v12.62.0 → v12.77.0, menutup CVE-2026-114509), `spomky-labs/pki-framework` 1.6.4, `guzzlehttp/guzzle` 7.18.0, `laravel/octane` 2.28.0, `laravel/mcp` 1.4.0, `laravel/boost` 2.11.1, `league/commonmark` 2.10.12, serta pembaruan npm (`axios` 1.22.0, `react-router`/`react-router-dom` 7.18.7, `vite` 7.3.8, `zod` 4.6.7, `concurrently` 9.2.5, `typescript-eslint` 8.76.0) dan `overrides` transitive. Audit: Composer `159` advisory / `26` paket → `0`; npm `41` → `4` moderate (rantai dev-only `@capacitor/assets`, tanpa perbaikan tersedia).
- **CI lebih cepat** ([#1486](https://github.com/gmedia/erp/pull/1486), issue [#1484](https://github.com/gmedia/erp/issues/1484)): Pest dipecah menjadi `12` shard (sebelumnya `10`) dan E2E menjadi `10` shard (sebelumnya `8`).
- **Auto-load route API** ([#1487](https://github.com/gmedia/erp/pull/1487), issue [#1483](https://github.com/gmedia/erp/issues/1483)): `routes/api.php` memuat berkas `routes/api/*.php` secara otomatis dan terurut (kecuali berkas publik/khusus yang tetap di-`require` eksplisit); jumlah route terdaftar tetap `1286`.
- **Laporan audit Track 6C** ([#1488](https://github.com/gmedia/erp/pull/1488), issue [#1485](https://github.com/gmedia/erp/issues/1485)): [docs/audit/track-6c-security-review-2026-12-15.md](./docs/audit/track-6c-security-review-2026-12-15.md) mencatat 14 temuan (1 critical, 4 high, 2 medium, 6 low, 1 info) beserta ringkasan audit dependensi.

### Fixed

- **Field Sales — N+1 kueri izin (L-04)** ([#1492](https://github.com/gmedia/erp/pull/1492), issue [#1490](https://github.com/gmedia/erp/issues/1490)): visibilitas koordinat dihitung sekali per permintaan lewat `FieldSalesCoordinateAccess` (di-cache per user) dan dipakai resource kunjungan/foto; jumlah kueri daftar konstan.
- **Marketplace — `branch_id` string numerik (L-05)** ([#1492](https://github.com/gmedia/erp/pull/1492), issue [#1490](https://github.com/gmedia/erp/issues/1490)): `SaveMarketplaceConnectionRequest` memakai `StrictPositiveInt` dan controller menormalkan `branch_id` string numerik pada create/update.
- **Field Sales — penegakan retensi UU PDP (L-06)** ([#1492](https://github.com/gmedia/erp/pull/1492), issue [#1490](https://github.com/gmedia/erp/issues/1490)): command `field-sales:prune-expired` (mendukung `--dry-run`) menghapus kunjungan kedaluwarsa beserta foto (baris DB + berkas disk privat) dan aktivitas CRM-nya; dijadwalkan harian lewat `routes/console.php`.

## [2.1.0] - 2026-12-15

Rilis `v2.1.0` menutup **Track 6C — CRM Omnichannel, Field Sales GPS Check-in & Marketplace Indonesia** (POS ritel native sudah dirilis di `v1.9.0`). Seluruh migrasi bersifat **aditif**: tabel baru `omnichannel_channels`, `omnichannel_conversations`, `omnichannel_messages`, `field_sales_visits`, `field_sales_visit_photos`, `marketplace_connections`, `marketplace_product_mappings`, `marketplace_order_mappings`, dan `marketplace_sync_logs` beserta izinnya; tidak ada tabel yang di-drop dan tidak ada kolom eksisting yang diubah. Panduan upgrade: [docs/upgrade/v2.0-to-v2.1.md](./docs/upgrade/v2.0-to-v2.1.md). Issue rilis: [#1480](https://github.com/gmedia/erp/issues/1480).

### Added

#### Track 6C — CRM Omnichannel (`T6C-CRM-PR1..PR4`)

- **Skema, model, dan izin omnichannel** (`T6C-CRM-PR1` [#1464](https://github.com/gmedia/erp/pull/1464), issue
  [#1452](https://github.com/gmedia/erp/issues/1452)): tabel `omnichannel_channels`, `omnichannel_conversations`, dan
  `omnichannel_messages` (kunci publik `ulid`), serta izin `omnichannel_inbox` beserta anak
  `omnichannel_inbox.create|edit|delete`.
- **Adapter kanal, pseudonimisasi PII, dan ingest pesan masuk** (`T6C-CRM-PR2` [#1465](https://github.com/gmedia/erp/pull/1465),
  issue [#1453](https://github.com/gmedia/erp/issues/1453)): adapter WhatsApp Cloud dan Email, `PiiPseudonymizer`
  sebelum konten dikirim ke LLM, dan ingest pesan masuk yang idempoten per percakapan.
- **API inbox dan webhook** (`T6C-CRM-PR3` [#1466](https://github.com/gmedia/erp/pull/1466), issue
  [#1454](https://github.com/gmedia/erp/issues/1454)): `routes/api/omnichannel.php` (percakapan, pesan, kanal, uji
  koneksi) dan endpoint publik `GET|POST /api/webhooks/omnichannel/{channel}` dengan rate limiter `omnichannel-webhooks`.
- **UI inbox dan pengaturan kanal** (`T6C-CRM-PR4` [#1468](https://github.com/gmedia/erp/pull/1468), issue
  [#1455](https://github.com/gmedia/erp/issues/1455)): halaman `/crm/inbox` dan `/settings/omnichannel-channels`;
  panduan pengguna [docs/user-guide-crm.md](./docs/user-guide-crm.md).

#### Track 6C — Field Sales GPS Check-in (`T6C-FS-PR1..PR4`)

- **Skema, model, dan izin kunjungan** (`T6C-FS-PR1` [#1467](https://github.com/gmedia/erp/pull/1467), issue
  [#1456](https://github.com/gmedia/erp/issues/1456)): tabel `field_sales_visits` dan `field_sales_visit_photos`
  (kunci publik `ulid`), serta izin `field_sales_visit` beserta anak `field_sales_visit.create|edit|delete`.
- **Aksi dan API kunjungan** (`T6C-FS-PR2` [#1469](https://github.com/gmedia/erp/pull/1469), issue
  [#1457](https://github.com/gmedia/erp/issues/1457)): check-in/check-out dengan koordinat GPS, consent dan retensi
  UU PDP (`FIELD_SALES_RETENTION_MONTHS`, default 24 bulan), foto lewat chunk upload purpose
  `field_sales_visit_photo` di disk privat, serta `routes/api/field-sales.php`.
- **UI kunjungan** (`T6C-FS-PR3` [#1473](https://github.com/gmedia/erp/pull/1473), issue
  [#1458](https://github.com/gmedia/erp/issues/1458)): halaman `/field-sales/visits` (daftar, filter, detail, galeri
  foto, dan linimasa).
- **Hardening, demo seeder, panduan, dan uji keamanan** (`T6C-FS-PR4` [#1475](https://github.com/gmedia/erp/pull/1475),
  issue [#1459](https://github.com/gmedia/erp/issues/1459)): suite keamanan lintas-tenant/cabang, `DemoFieldSalesSeeder`
  idempoten, panduan [docs/user-guide-field-sales.md](./docs/user-guide-field-sales.md), dan E2E Playwright.

#### Track 6C — Marketplace Connectors (`T6C-MKT-PR1..PR4`)

- **Skema, model, dan kontrak adapter** (`T6C-MKT-PR1` [#1472](https://github.com/gmedia/erp/pull/1472), issue
  [#1460](https://github.com/gmedia/erp/issues/1460)): tabel `marketplace_connections`,
  `marketplace_product_mappings`, `marketplace_order_mappings`, dan `marketplace_sync_logs`, izin
  `marketplace_connection` beserta anak `marketplace_connection.create|edit|delete|sync`, serta kontrak
  `MarketplaceAdapter`.
- **Layanan sinkronisasi dan ingest webhook** (`T6C-MKT-PR2` [#1474](https://github.com/gmedia/erp/pull/1474), issue
  [#1461](https://github.com/gmedia/erp/issues/1461)): sinkronisasi stok, harga, dan pesanan; impor pesanan idempoten;
  log sinkronisasi; serta webhook publik `POST /api/webhooks/marketplace/{connection}` dengan rate limiter
  `marketplace-webhooks`.
- **API koneksi dan UI** (`T6C-MKT-PR3` [#1478](https://github.com/gmedia/erp/pull/1478), issue
  [#1462](https://github.com/gmedia/erp/issues/1462)): `routes/api/marketplace.php`, halaman `/marketplace/connections`
  dan `/marketplace/connections/{ulid}` (pemetaan produk, log sinkronisasi, dan pemicu sinkron manual).
- **Hardening, demo seeder, panduan, dan uji keamanan** (`T6C-MKT-PR4` [#1479](https://github.com/gmedia/erp/pull/1479),
  issue [#1463](https://github.com/gmedia/erp/issues/1463)): suite keamanan lintas-tenant, `DemoMarketplaceSeeder`
  idempoten, panduan [docs/user-guide-marketplace.md](./docs/user-guide-marketplace.md), dan E2E Playwright.

### Changed

- **Menu baru:** CRM > Field Sales Visits (`/field-sales/visits`), CRM > Omnichannel Inbox (`/crm/inbox`), CRM >
  Omnichannel Channels (`/settings/omnichannel-channels`), serta Marketplace > Marketplace Connections
  (`/marketplace/connections`) didaftarkan di `MenuSeeder`.
- **CI:** Pest dipecah menjadi `10` shard dan E2E menjadi `8` shard (`#1477`, issue
  [#1476](https://github.com/gmedia/erp/issues/1476)).
- **Dokumentasi dan aturan agent:** penyegaran README modul dan baseline (`#1444`, issue
  [#1443](https://github.com/gmedia/erp/issues/1443)), audit markdown scope A–D (`#1446`, `#1447`, `#1448`, `#1449`,
  issue [#1445](https://github.com/gmedia/erp/issues/1445)), keselarasan dokumen command `.claude` dengan konvensi
  `Closes #N` (`#1451`, issue [#1450](https://github.com/gmedia/erp/issues/1450)), dan revisi aturan konkurensi
  config-bound (`#1470` → [#1471](https://github.com/gmedia/erp/pull/1471)).

### Security

- **Field Sales (UU PDP):** persetujuan lokasi wajib, retensi default 24 bulan (`FIELD_SALES_RETENTION_MONTHS`),
  koordinat dan foto hanya diekspos kepada pengguna berizin `field_sales_visit`, foto disimpan di disk privat tanpa
  URL publik, serta isolasi data lintas-perusahaan dan lintas-cabang.
- **Marketplace:** kredensial dan webhook secret disimpan terenkripsi dan write-only, tanda tangan webhook diverifikasi
  per koneksi, isolasi lintas-tenant, serta rate limit `120` permintaan/menit per IP + ULID.
- **Omnichannel:** kredensial kanal disimpan terenkripsi dan tidak dikembalikan ke klien, PII dipseudonimkan sebelum
  dikirim ke LLM, verifikasi webhook per kanal, dan rate limit `120` permintaan/menit per IP + ULID.

## [2.0.0] - 2026-12-14

Rilis `v2.0.0` menutup **Track 6A — Custom Fields, Form Extensibility & Ad-Hoc Pivot BI** (`T6A-PR1..PR10` seluruhnya ter-merge;
hardening, seeder demo, panduan, dan E2E dari `T6A-PR10` ([#1440](https://github.com/gmedia/erp/pull/1440), issue [#1422](https://github.com/gmedia/erp/issues/1422))).
Seluruh migrasi bersifat **aditif**: tabel baru `custom_field_definitions`, `custom_field_values`, dan
`pivot_report_definitions` beserta izinnya; tidak ada tabel yang di-drop dan tidak ada kolom eksisting yang diubah.
Panduan upgrade: [docs/upgrade/v1.10-to-v2.0.md](./docs/upgrade/v1.10-to-v2.0.md). Issue rilis: [#1438](https://github.com/gmedia/erp/issues/1438).

**Keputusan pemilik `2026-12-14` — iOS tetap ditunda.** Target iOS Track `5C-2` (`T5C2-PR4`, `PR5`, `PR6`) tidak termasuk
`v2.0.0`. Repositori belum memiliki direktori `ios/`. Lihat *Ditunda eksplisit*.

### Added

#### Track 6A — Custom Fields & Pivot BI (`T6A-PR1..PR10`)

- **Definisi custom field bertipe** (`T6A-PR1` [#1424](https://github.com/gmedia/erp/pull/1424), issue
  [#1413](https://github.com/gmedia/erp/issues/1413)): tabel `custom_field_definitions` per perusahaan dan entitas
  whitelist (`customers`, `suppliers`, `products`, `employees`, `assets`, `goods_receipts`, `delivery_orders`,
  `purchase_orders`, `sales_orders`). Tidak ada tabel dinamis buatan pengguna.
- **Penyimpanan nilai bertipe** (`T6A-PR2` [#1427](https://github.com/gmedia/erp/pull/1427), issue
  [#1414](https://github.com/gmedia/erp/issues/1414)): `custom_field_values` dengan kolom bertipe terpisah
  (teks, angka `decimal(18,6)`, tanggal, boolean, JSON terbatas).
- **API dan validasi definisi serta nilai** (`T6A-PR3` [#1430](https://github.com/gmedia/erp/pull/1430), issue
  [#1415](https://github.com/gmedia/erp/issues/1415)): `routes/api/custom-fields.php`.
- **Integrasi FormRequest dan casting bertipe** (`T6A-PR4` [#1434](https://github.com/gmedia/erp/pull/1434), issue
  [#1416](https://github.com/gmedia/erp/issues/1416)): entitas `Customer`, `Supplier`, `Product`, `Employee`, `Asset`.
- **UI `/settings/custom-fields`** (`T6A-PR5` [#1433](https://github.com/gmedia/erp/pull/1433), issue
  [#1417](https://github.com/gmedia/erp/issues/1417)): daftar, buat, ubah, dan hapus definisi dengan komponen shadcn.
- **Form, daftar, dan filter yang dapat diperluas** (`T6A-PR6` [#1436](https://github.com/gmedia/erp/pull/1436), issue
  [#1418](https://github.com/gmedia/erp/issues/1418)): bidang custom tampil di form, kolom daftar, dan filter entitas.
- **Ekspor dan impor Excel** untuk definisi dan nilai custom field (`T6A-PR7` [#1437](https://github.com/gmedia/erp/pull/1437),
  issue [#1419](https://github.com/gmedia/erp/issues/1419)).
- **Backend pivot BI ad-hoc** (`T6A-PR8` [#1426](https://github.com/gmedia/erp/pull/1426), issue
  [#1420](https://github.com/gmedia/erp/issues/1420)): dataset whitelisted (`sales_orders`, `purchase_orders`,
  `stock_movements`, `journal_entries`), batas dimensi dan metrik, serta `routes/api/pivot-bi.php`.
- **UI `/reports/pivot-builder` dan ekspor Excel** (`T6A-PR9` [#1431](https://github.com/gmedia/erp/pull/1431), issue
  [#1421](https://github.com/gmedia/erp/issues/1421)).
- **Hardening, seeder demo realistis, panduan, dan E2E** (`T6A-PR10` [#1440](https://github.com/gmedia/erp/pull/1440), issue
  [#1422](https://github.com/gmedia/erp/issues/1422)): suite keamanan lintas-tenant, seeder demo realistis dan idempoten,
  panduan pengguna [docs/user-guide-custom-fields-pivot.md](./docs/user-guide-custom-fields-pivot.md), E2E Playwright, dan
  gerbang penuh (*full gates*) hijau sebelum merge.

### Changed

- Menu **Custom Fields** (`settings/custom-fields`) dan **Pivot Builder** (`reports/pivot-builder`) didaftarkan di `MenuSeeder`.

## [1.10.0] - 2026-12-14

Rilis `v1.10.0` adalah rilis interim sebelum Track 6A dan `v2.0.0`. Isinya menutup **Track 6D — HRM Talent & Absensi
Biometrik** (PR1–PR8), **Track 5C-2 PR3** (indikator status sinkronisasi offline Android), perbaikan keamanan
payload biometrik, penyegaran dokumentasi, serta perbaikan gerbang CI cepat. Seluruh migrasi tetap **aditif**:
primary key `bigint`, foreign key, impor/ekspor, dan kontrak API lama tidak berubah. Panduan upgrade:
[docs/upgrade/v1.9-to-v1.10.md](./docs/upgrade/v1.9-to-v1.10.md). Issue rilis: [#1412](https://github.com/gmedia/erp/issues/1412).

**Keputusan pemilik `2026-12-14` — iOS ditunda.** Target iOS Track `5C-2` (`T5C2-PR4`, `PR5`, `PR6`) tetap di backlog
dan **tidak** termasuk `v1.10.0`. Repositori belum memiliki direktori `ios/`. Lihat *Ditunda eksplisit*.

**Track 6A dalam pengerjaan.** Custom field dan pivot BI masuk ke rilis `v2.0.0`, bukan `v1.10.0`. Status per `2026-12-14`
tercatat di bagian *Track 6A* di bawah.

### Added

#### Track 6D — HRM Talent & Absensi Biometrik (`T6D-PR1..8`, `8/8` PR)

- **Recruitment / ATS** (`T6D-PR1` [#1399](https://github.com/gmedia/erp/pull/1399), `T6D-PR2` [#1400](https://github.com/gmedia/erp/pull/1400)):
  lowongan, pelamar, tahap seleksi di atas mesin `Pipeline`, konversi pelamar menjadi `Employee`, serta UI shadcn
  untuk daftar lowongan, pelamar, dan papan pipeline. Issue: [#1391](https://github.com/gmedia/erp/issues/1391),
  [#1392](https://github.com/gmedia/erp/issues/1392).
- **KPI & performance appraisal** (`T6D-PR3` [#1401](https://github.com/gmedia/erp/pull/1401), `T6D-PR4`
  [#1407](https://github.com/gmedia/erp/pull/1407)): siklus penilaian, indikator KPI dengan bobot, skor pegawai, dan
  kalibrasi oleh atasan. Issue: [#1393](https://github.com/gmedia/erp/issues/1393), [#1394](https://github.com/gmedia/erp/issues/1394).
- **Shift scheduling kompleks** (`T6D-PR5` [#1402](https://github.com/gmedia/erp/pull/1402), `T6D-PR6`
  [#1404](https://github.com/gmedia/erp/pull/1404)): pola rotasi, pertukaran shift dengan persetujuan, lembur otomatis
  di atas `WorkShift`, `AttendanceRecord`, dan `OvertimeRequest`, serta UI perencana rotasi. Issue:
  [#1395](https://github.com/gmedia/erp/issues/1395), [#1396](https://github.com/gmedia/erp/issues/1396).
- **Konektor absensi biometrik** (`T6D-PR7` [#1403](https://github.com/gmedia/erp/pull/1403)): penerimaan log kehadiran
  lewat protokol push, idempoten ke `AttendanceRecord`. **Template biometrik tidak disimpan** di ERP; hanya ID pegawai
  dan cap waktu. Issue: [#1397](https://github.com/gmedia/erp/issues/1397).
- **Demo seeder, panduan pengguna, uji keamanan tenant, dan E2E 6D** (`T6D-PR8`
  [#1411](https://github.com/gmedia/erp/pull/1411)): `DemoAdvancedHrmSeeder` (idempoten, hanya staging/demo), panduan
  [docs/user-guide-hrm-talent.md](./docs/user-guide-hrm-talent.md), dan E2E `tests/e2e/hrm/`. Issue:
  [#1398](https://github.com/gmedia/erp/issues/1398).

#### Track 5C-2 — Android offline sync status (`T5C2-PR3`)

- Indikator status sinkronisasi offline Android (`SyncStatusIndicator`) dan integritas antrean di atas inti offline:
  pending, sedang sinkron, gagal, dan konflik. Tujuannya menjaga *zero data loss* dan memberi tahu pengguna saat ada
  antrean yang belum terkirim. PR [#1410](https://github.com/gmedia/erp/pull/1410), issue
  [#1370](https://github.com/gmedia/erp/issues/1370).
- Android saja. iOS ditunda (lihat *Ditunda eksplisit*).

#### Track 6A — Custom Fields & Pivot BI (sebagian; masuk pasca-`v1.10.0`)

- `T6A-PR1` definisi custom field bertipe ([#1424](https://github.com/gmedia/erp/pull/1424), issue
  [#1413](https://github.com/gmedia/erp/issues/1413)).
- `T6A-PR2` penyimpanan nilai bertipe ([#1427](https://github.com/gmedia/erp/pull/1427), issue
  [#1414](https://github.com/gmedia/erp/issues/1414)).
- `T6A-PR3` API dan validasi definisi serta nilai ([#1430](https://github.com/gmedia/erp/pull/1430), issue
  [#1415](https://github.com/gmedia/erp/issues/1415)).
- `T6A-PR8` backend pivot BI ad-hoc ([#1426](https://github.com/gmedia/erp/pull/1426), issue
  [#1420](https://github.com/gmedia/erp/issues/1420)).

### Changed

- **Penyegaran dokumentasi pascarilis** (`docs: refresh post-v1.9.0 status`, [#1409](https://github.com/gmedia/erp/pull/1409),
  issue [#1408](https://github.com/gmedia/erp/issues/1408)): module registry dan panduan HRM diselaraskan dengan
  status merge terbaru.
- **Gerbang CI cepat** (`ci: speed up PR gates`, [#1425](https://github.com/gmedia/erp/pull/1425), issue
  [#1423](https://github.com/gmedia/erp/issues/1423)): pemetaan *affected* per modul dan lewati shard Pest yang idle.
  Tidak mengubah cakupan uji yang wajib lulus.
- **Perbaikan audit pemetaan affected** (`ci: fix affected-mapper audit findings`, [#1429](https://github.com/gmedia/erp/pull/1429),
  issue [#1428](https://github.com/gmedia/erp/issues/1428)): perbaikan temuan audit dan fallback mode kosong.

### Fixed

- Tidak ada perbaikan bug fungsional terpisah pada rilis ini di luar item keamanan di bawah.

### Security

- **Whitelist payload biometrik** (`fix(security)`, [#1406](https://github.com/gmedia/erp/pull/1406), issue
  [#1405](https://github.com/gmedia/erp/issues/1405)): hanya kunci di whitelist yang disimpan sebagai `raw_payload`
  (kunci lain dibuang); body dibatasi `4096` byte dan melebihi batas dijawab `422 biometric.payload_too_large`.
  Template biometrik tidak pernah disimpan.

### Ditunda eksplisit (dicatat untuk v1.10.0)

- **Track 5C-2 — iOS (`T5C2-PR4` target iOS, `T5C2-PR5` `device_tokens` iOS + push, `T5C2-PR6` build per perusahaan iOS).**
  Keputusan pemilik `2026-12-14`: iOS ditunda. Repositori belum memiliki direktori `ios/`.
- **Track 6A — Custom Fields & Pivot BI (`v2.0.0`).** Tidak ada sisa. Seluruh `T6A-PR1..PR10` sudah ter-merge dan masuk rilis
  `v2.0.0` (PR10 = [#1440](https://github.com/gmedia/erp/pull/1440), issue [#1422](https://github.com/gmedia/erp/issues/1422)).
- **Track 6C — POS ritel:** progres, belum selesai (lihat rilis `v1.9.0`).

## [1.9.0] - 2026-12-13

Rilis `v1.9.0` menutup Track 5A (ULID), Track 5B sebagian (portal, payment gateway, bank H2H, auto-match,
PJAP, hardening), Track 5C-1 (WMS), Track 5D (HA/operasional, read replica dan bucket isolation), Track 6B (manufaktur lanjutan), dan
Track 6C (POS, progres). Seluruh migrasi tetap **aditif**: primary key `bigint`, foreign key, impor/ekspor, dan
kontrak API lama tidak berubah. Panduan upgrade: [docs/upgrade/v1.8-to-v1.9.md](./docs/upgrade/v1.8-to-v1.9.md).

**Keputusan pemilik `2026-12-13` — Track 5C-2 Android-first:** iOS ditunda. `T5C2-PR4` (target iOS), `PR5`
(`device_tokens` iOS + push), dan `PR6` (build per perusahaan iOS) dipindahkan ke backlog pasca-`v1.9.0`.
Lingkup Android di `v1.9.0`: `T5C2-PR1` dan `PR2`; `PR3` dan `PR7` ditunda ke pasca-`v1.9.0`.
Lihat bagian *Added* (Track 5C-2) dan *Ditunda eksplisit*.

### Added

#### Track 5A — Migrasi URL publik ULID (52 model legacy)

- `T5A-PR1..12` (`12/12` slot blueprint dalam `15` PR; #1197, #1221, #1233, #1235, #1237, #1239, #1240, #1243,
  #1245, #1247, #1266, #1279, #1280, #1298, #1306). Wave 1 dipecah 4 PR (#1221, #1233, #1235, #1237), Wave 4
  dipecah 3 PR (#1279, #1280, #1298), dan PR fix uji #1266.
- Seluruh 52 model legacy ber-route API memakai `ulid` sebagai route key. `All52LegacyModelsPublicUlidAuditTest`
  menjaga agar tidak ada `${id}` pada path URL.
- Model ber-`HasPublicUlid` naik dari `73` menjadi `157` (berkas model, tidak termasuk trait).
- Audit dan catatan backfill on-premise: `T5A-PR12` (#1286, PR #1306).
- Fallback numerik tetap aktif secara bawaan (`ULID_NUMERIC_ROUTE_FALLBACK=true`) sampai APK mobile ber-ULID
  terpasang.

#### Track 5B — Portal, payment gateway, bank H2H (opsional, nonaktif secara bawaan)

- **Portal pelanggan & vendor** (`T5B-PR1` #1297, `T5B-PR2` #1293/#1328, `T5B-PR3` #1294/#1341, `T5B-PR4`
  #1295/#1329, `T5B-PR5` #1308, `T5B-PR12` #1326): identitas portal terpisah dari `User` internal dengan guard
  Sanctum tersendiri; setiap kueri dikunci ke `company_id` dan pihak. Vendor mengunggah tagihan lewat chunk upload.
- **Payment gateway** (`T5B-PG-PR1..7`, `7/7` PR; #1195/#1199, #1202/#1204, #1206/#1207, #1208/#1209,
  #1210/#1218, #1212/#1213, #1223/#1228): adapter Xendit dan Duitku (`is_active = false` bawaan), VA/QRIS,
  webhook bertanda tangan dan idempoten, serta MDR `52210` melalui kliring dua-tahap `11130`.
- **Bank H2H & auto-match**: batch ekspor instruksi pembayaran AP dengan maker-checker dan checksum SHA-256
  (`T5B-PR10` #1313); impor statement bank ke `BankReconciliation` dengan baris idempoten (`T5B-PR8` #1312); aturan
  auto-match data-driven dengan toleransi BCMath dan alur tinjau (`T5B-PR9` #1301/#1314).
- **PJAP / CoreTax API** (`T5B-PR11` #1316): adapter opsional; gerbang peninjauan konsultan pajak (U6) tetap
  berlaku dan ekspor on-premise tetap jalur utama.
- **Hardening** (`T5B-PR12` #1326): uji lintas-tenant, SoD, dan rate-limit pada endpoint portal.

#### Business Health Check (pascabiruprint)

- `BHC-PR1..7` (`7/7` cakupan dalam `6` PR; #1198, #1205, #1214, #1220, #1226, #1230): 6 dimensi, 24 indikator,
  profil industri, rekomendasi prioritas, dan ekspor PDF direksi. Dompdf dikunci `isRemoteEnabled=false`,
  `isPhpEnabled=false`, dan `chroot=base_path('public')`.

#### Track 5C-1 — WMS bin/rack/zone, putaway, wave & batch picking

- `T5C1-PR1..7` (`7/7` PR; #1315, #1310/#1338, #1311/#1352, #1317/#1340, #1318/#1351, #1319/#1355,
  #1320/#1356): hierarki `WarehouseZone` / `WarehouseRack` / `WarehouseBin`, aturan directed putaway data-driven
  dengan kapasitas dan afinitas lot, alokasi bin pada penerimaan dan pengeluaran (FIFO/FEFO), wave picking,
  batch picking dengan pick-list tercetak, UI lokasi dan pemindai mobile, serta laporan okupansi bin.

#### Track 5D — HA, read replica, bucket isolation, ISO 27001 & DR

- Isolasi bucket MinIO publik/privat (`T5D-PR3` #1201) dan cutover aset merek (#1216).
- Replika baca MariaDB opsional dengan sticky session (`T5D-PR2` #1287).
- Blueprint HA multi-node Octane Swoole dan uji isolasi stateless (#1281/#1288, #1283/#1289).
- Pemetaan kontrol ISO/IEC 27001:2022 dan guard retensi `10` tahun (UU KUP) (#1284/#1290).
- Runbook DR teruji dan verifikasi kesiapan DR (#1285/#1291).

#### Track 5C-2 — Android offline-first (status per `2026-12-13`)

- **Lingkup `v1.9.0` = Android-first.** Keputusan pemilik `2026-12-13`; iOS ditunda (lihat *Ditunda eksplisit*).
- `T5C2-PR1` antrean sinkronisasi offline Android (penyimpanan lokal terenkripsi, ID idempotensi klien, resolusi
  konflik berbasis versi): PR [#1379](https://github.com/gmedia/erp/pull/1379) untuk issue
  [#1368](https://github.com/gmedia/erp/issues/1368). **Status: PR terbuka, belum di-merge pada saat penulisan.**
- `T5C2-PR2` cakupan awal offline Android (stocktake, penerimaan barang, kunjungan sales): PR
  [#1383](https://github.com/gmedia/erp/pull/1383) untuk issue [#1369](https://github.com/gmedia/erp/issues/1369).
  **Status: PR terbuka, belum di-merge pada saat penulisan.**

#### Track 6B — Manufaktur lanjutan (`T6B-PR1..9`, `9/9` PR)

- Pusat kerja dan routing BOM dengan biaya BCMath (`T6B-PR1` #1336); kapasitas dan perencanaan (CRP) (`T6B-PR2`
  #1333/#1357); inspeksi QC dan rencana inspeksi (`T6B-PR3` #1334/#1339); karantina lot dan gerbang rilis
  (`T6B-PR4` #1335/#1359); subkontrak dan pengeluaran bahan (`T6B-PR5` #1343/#1348); penerimaan barang jadi
  subkontrak dan konversi biaya GL (`T6B-PR6` #1344/#1360); mesin varians biaya standar vs aktual (`T6B-PR7`
  #1345/#1358); UI manufaktur lanjutan (`T6B-PR8` #1346/#1361); seeder demo, panduan, uji keamanan tenant, dan E2E
  (`T6B-PR9` #1347/#1363).

#### Track 6C — POS ritel native (progres; belum selesai)

- Backend `/api/pos/v1`, sesi terminal dan shift, order, pembayaran, refund dengan SoD, kas laci, 10 tabel POS,
  `pos_stock_variances` dengan kliring selisih stok `21160`, integrasi pajak Digunggung dan B2B CoreTax, serta
  layar back-office dan E2E (`T6C-POS-PR1..14`, `14/14` cakupan dalam `13` PR; #1249, #1251, #1253, #1254, #1257,
  #1258, #1264, #1267, #1269, #1272, #1273, #1274, #1275).
- Klien Flutter POS *white-label* dipelihara di repositori fork terpisah `gmedia/erp-pos-client`.

### Upgrade On-Premise: `v1.8.0` → `v1.9.0`

Ringkasan langkah (detail dan verifikasi: [docs/upgrade/v1.8-to-v1.9.md](./docs/upgrade/v1.8-to-v1.9.md)):

1. Backup database dan `.env` sebelum upgrade (`.env` disimpan di luar repositori).
2. `php artisan migrate --force`. Backfill ULID berjalan per chunk (`PublicUlidColumn::CHUNK_SIZE = 1000`), aman
   diulang bila terputus, dan tetap perlu maintenance window pada tabel besar (unique index dan `NOT NULL`).
3. `notifications.target_url` dimigrasikan otomatis dan idempoten oleh `NotificationTargetUrlUlidMigrator`.
4. Izin dan menu: `PermissionSeeder` dan `MenuSeeder` (keduanya idempoten). Demo seeder hanya untuk staging/demo.
5. Fallback numerik ULID tetap aktif (`ULID_NUMERIC_ROUTE_FALLBACK=true`). Pantau log
   `ulid.numeric_route_fallback`; matikan hanya setelah validasi di staging.
6. Modul opsional (payment gateway, portal, bank H2H, PJAP) nonaktif secara bawaan. Aktifkan setelah kredensial
   sandbox diuji dan rekonsiliasi akun `11130`/`52210` diverifikasi. Jangan jalankan `CoaSeeder` di produksi.

### Ditunda eksplisit (dicatat untuk v1.9.0)

Item berikut **tidak** termasuk `v1.9.0`. Setiap item dicatat sebagai sisa yang disengaja, sesuai Definition of
Done pada [roadmap §7](./docs/roadmap/v1.9-v2.0-roadmap.md).

- **Track 5C-2 — iOS (`T5C2-PR4` target iOS, `T5C2-PR5` `device_tokens` iOS + push, `T5C2-PR6` build per
  perusahaan iOS).** Keputusan pemilik `2026-12-13`: iOS ditunda; 5C-2 dilanjutkan dengan jalur **Android-first**.
  Repositori belum memiliki direktori `ios/`.
- **Track 5C-2 — Android `T5C2-PR3` indikator sinkronisasi ([#1370](https://github.com/gmedia/erp/issues/1370)) dan
  `T5C2-PR7` E2E mobile offline ([#1371](https://github.com/gmedia/erp/issues/1371)).** Ditunda ke pasca-`v1.9.0`
  (keputusan pemilik `2026-12-13`). Alasan: biaya CI rantai PR bertumpuk tinggi; fungsi inti sudah dikirim di
  `PR1`/`PR2`. Kedua issue tetap terbuka; PR yang sudah dibuka (#1385, #1388) tidak di-merge ke
  `v1.9.0` dan akan dikerjakan pada rilis lanjutan.
- Antrean offline POS (Track 6C) adalah implementasi terpisah dan tidak menggantikan 5C-2.
- **Track 5D — sisa operasional di luar repositori:** blueprint `T5D-PR1`, uji Octane multi-node `T5D-PR4`,
  pemetaan ISO `T5D-PR5`, dan runbook DR `T5D-PR6` sudah ter-merge (lihat *Added*). Yang tersisa adalah
  *pembuktian* di topologi produksi nyata klien, yang tidak dapat diverifikasi dari repositori.
- **Track 6A — Custom Fields, Form Extensibility & Ad-Hoc Pivot BI Builder:** menunggu persetujuan pemilik.
- **Track 6D — HRM Talent & Absensi Biometrik:** belum dimulai.
- **Track 6C — POS ritel:** progres, belum selesai (lihat bagian *Added*).

### Known Roadmap

- Issue #817 (**52 model legacy**) **selesai** pada Track 5A. Fallback numerik tetap aktif sampai APK mobile
  ber-ULID terpasang dan pemakaian `ulid.numeric_route_fallback` di log sudah nol.
- Sisa `v1.9.0` yang belum tertutup tercatat di bagian *Ditunda eksplisit*.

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

[Unreleased]: https://github.com/gmedia/erp/compare/v3.0.1...HEAD
[3.0.1]: https://github.com/gmedia/erp/compare/v3.0.0...v3.0.1
[3.0.0]: https://github.com/gmedia/erp/compare/v2.4.0...v3.0.0
[2.4.0]: https://github.com/gmedia/erp/compare/v2.3.0...v2.4.0
[2.3.0]: https://github.com/gmedia/erp/compare/v2.2.0...v2.3.0
