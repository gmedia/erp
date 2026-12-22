# ERP

[![Quality Gate Status](https://sonarcloud.io/api/project_badges/measure?project=gmedia_erp&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=gmedia_erp)
[![Security Rating](https://sonarcloud.io/api/project_badges/measure?project=gmedia_erp&metric=security_rating)](https://sonarcloud.io/summary/new_code?id=gmedia_erp)
[![Technical Debt](https://sonarcloud.io/api/project_badges/measure?project=gmedia_erp&metric=sqale_index)](https://sonarcloud.io/summary/new_code?id=gmedia_erp)
[![Maintainability Rating](https://sonarcloud.io/api/project_badges/measure?project=gmedia_erp&metric=sqale_rating)](https://sonarcloud.io/summary/new_code?id=gmedia_erp)
[![Vulnerabilities](https://sonarcloud.io/api/project_badges/measure?project=gmedia_erp&metric=vulnerabilities)](https://sonarcloud.io/summary/new_code?id=gmedia_erp)

## Project Overview

This Enterprise Resource Planning (ERP) system is a comprehensive business management platform designed to streamline and integrate core business operations across multiple departments. Built with modern web technologies, the system provides a unified solution for managing financial records, assets, customers, suppliers, products, employees, and organizational branches.

## Cakupan Modul (`v3.5.0`)

Seluruh roadmap Phase 1–4 telah selesai dan ter-merge (`92/92` PR atomik: Phase 1 `16/16`, Phase 2 `23/23`, Phase 3 `19/19`, Phase 4 `34/34`). Sejak `v1.8.0`, rilis `v1.9.0` → `v1.10.0` → `v2.0.0` → `v2.1.0` → `v2.1.1` → `v2.2.0` → `v2.3.0` → `v2.4.0` → `v3.0.0` → `v3.0.1` → `v3.1.0` → `v3.1.1` → `v3.2.0` → `v3.2.1` menambahkan Track 5A–5D (URL ULID, portal & payment gateway/bank H2H, WMS bin/wave, sinkronisasi offline Android, HA/replika baca), Track 6A–6D (custom fields & BI builder, manufaktur lanjutan, POS ritel native, CRM omnichannel, Field Sales GPS check-in, konektor marketplace, HRM talent & absensi biometrik), Business Health Check (BHC) dengan PDF direksi, pengerasan keamanan `v2.1.1`, pemolesan UX/design system `v2.2.0` (tipografi IBM Plex self-hosted, shadcn date-time picker, audit visual `18/18` desktop+mobile light/dark, demo seeder realistis, CI/shard lebih cepat, dan patch keamanan dependensi), Wave 1–2 `v2.3.0`: Guided Cutover & Opening Balance Migration Engine (Track 7A), Kontrabon & 3-Stage Giro Mundur (Track 7B-1), SNAP BI Banking, Peruri e-Meterai & Marketplace ATP Buffer (Track 7B-2), dan Offline RF WMS PWA & Scoped Integration Platform/OpenAPI 3.1 (Track 7C), Track 8A–8B `v2.4.0`: On-Premise AI OCR, 3-Way Match & Proactive Financial Anomaly Guard (Track 8A), Visual BPA Rules, Scheduled Pivot BI & Custom Fields v2 (Track 8B), serta Track 9A–9C `v3.0.0`: Enterprise Group Accounting (Parallel Multi-Book `STATUTORY`/`IFRS`/`TAX`, IC Unrealized Inventory Profit Elimination, PSAK 73 Leases, Multi-Book Bridge & Konsolidasi — Track 9A), Advanced Shop-Floor & Process Manufacturing (Finite CRP, Process Co/By-Product Joint Cost Allocation, PLM Engineering Change Orders, Shop-Floor Tablet MES 1-tap + GS1-128 — Track 9B), dan Skala 50 Juta Baris GL + OpenTelemetry OTLP + Paket Audit ITGC Big-4 (Track 9C). Patch `v3.0.1` menutup `23/23` temuan audit keamanan & integritas `v2.2.0..v3.0.0` serta remediasi audit visual 4-mode `21` route `v2.3.0–v3.0.0` (laporan [docs/audit/v2.3-v3.0-security-review-2026-12-19.md](docs/audit/v2.3-v3.0-security-review-2026-12-19.md)). Rilis `v3.1.0` menuntaskan kesiapan produksi on-premise dan percepatan CI/dokumentasi: stack produksi Docker Compose turnkey, `php artisan erp:doctor`, Go-Live Readiness Checklist, validasi skema XSD Coretax `v2026.1` (backend + UI), External API v1 Integrator Pack (OpenAPI 3.1 / Postman v2.1 / TypeScript SDK), suite beban/soak `k6` + laporan benchmark 2-node Octane HA, workflow CI DR mingguan dengan drill nyata `50484085022` SUCCESS, serta `0` advisory npm/composer. Patch `v3.1.1` mengoptimalkan bootstrap `/api/me` (mode slim `X-Include-Translations: 0`), menambahkan cache i18n klien, melokalkan Go-Live Readiness, menghardening instalasi produksi on-premise greenfield (`erp:doctor --strict` `12/12` OK), dan memperbarui benchmark Octane HA (soak p95 −27,13%, p99 −43,86%). Rilis `v3.2.0` (Pilot Go-Live Kit) menambahkan CLI `erp:bootstrap-company` dengan preset COA industri, script upgrade rolling & rollback on-premise `upgrade-onprem.sh`, ekspor templat cutover CSV/XLSX, perbaikan race namespace offline, pemolesan bahasa Indonesia Go-Live Readiness, urutan MES deterministik, serta dokumentasi pilot go-live. Patch `v3.2.1` menghardening temuan rehearsal pilot End-to-End (`system-health:run` di installer, `SPLIT-BRAIN WARNING` di upgrade rolling, `CREATE`/`DROP` pada `--help` drill, header nginx produksi, dokumentasi gerbang ketat HTTPS `11/12` & `HTTPS_PORT`), menghapus `CoaSeeder` dari `--init-reference` dan akun diskon duplikat preset COA `trading`, serta memperbarui dependensi Composer/npm/GitHub Actions. Rilis `v3.3.0` (Faster Cutover & Unattended Ops) menambahkan paket ZIP templat cutover + API referensi cabang/gudang, switch baris ilustrasi dan panel Referensi Cabang & Gudang di wizard cutover, webhook peringatan HTTPS eksternal untuk kesehatan sistem, serta peringatan split-brain upgrade yang melaporkan `APP_IMAGE` aktual; tetap `0` migrasi baru (drop-in dari `v3.2.1`/`v3.2.0`). Rilis `v3.4.0` (ops completeness, phpseclib patch, container hygiene, CI speedup) menggabungkan patch keamanan `phpseclib/phpseclib` `4.0.5`, webhook kegagalan backup terjadwal `system_health.backup.failed`, kebersihan build kontainer (`.dockerignore` + layer Dockerfile lebih ramping), pembersihan drift Prettier, dan percepatan CI/test; tetap `0` migrasi baru (drop-in dari `v3.3.0`). Rilis `v3.5.0` (zero-migration minor: patch keamanan `plist 5.0.1` & `league/commonmark 2.11.1`, tool Asisten AI read-only `MonthEndCloseReadinessTool` + 2 prompt ringkasan eksekutif EN/ID, validasi klien pra-unggah migrasi data, perbaikan audit visual 4-mode, serta kebersihan E2E/CI/test) menambahkan patch keamanan dependensi, validasi pra-unggah, perbaikan visual, dan right-sizing shard CI `10` Pest + `7` E2E; tetap `0` migrasi baru (drop-in dari `v3.4.0`). Ringkasan rilis: [CHANGELOG.md](CHANGELOG.md#350---2026-12-22) (`## [3.5.0]`); panduan upgrade terbaru: [docs/upgrade/v3.4-to-v3.5.md](docs/upgrade/v3.4-to-v3.5.md); peta jalan: [docs/roadmap/v1.9-v2.0-roadmap.md](docs/roadmap/v1.9-v2.0-roadmap.md) dan [docs/roadmap/v2.3-v3.0-roadmap.md](docs/roadmap/v2.3-v3.0-roadmap.md). Status per modul: [docs/database/IMPLEMENTATION_STATUS.md](docs/database/IMPLEMENTATION_STATUS.md); peta jalan Fase 1–4: [docs/roadmap/module-priority-roadmap.md](docs/roadmap/module-priority-roadmap.md); indeks dokumentasi: [docs/README.md](docs/README.md).

Baseline empiris `v3.5.0` (`main @ 16a91f793`): `160` berkas route API, `305` controller, `207` entri menu, `635` izin, `97` panduan pengguna, `299` model (`288` tingkat atas), `373` migrasi (`0` migrasi baru sejak `v3.4.0`), `135` seeder, `180` factory, `212` model ber-ULID (`213` berkas termasuk trait), `224` halaman React (`228` berkas total), `302` tabel aktif hasil seed (`1` perusahaan, `9` pengguna, `5` cabang, `3` buku akuntansi), `74` berkas layanan & `26` tool Asisten AI, `1.172` berkas test (`+1` sejak `v3.4.0`; `10` shard), `20` berkas unit test frontend (`+1` sejak `v3.4.0`), `333` spec E2E aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `7` shard time-balanced), `6` skema XSD Coretax `v2026.1`, `3` skenario `k6`, dan `0` advisory npm/composer. Baseline empiris `v3.4.0` (`main @ ee9426635`): `160` berkas route API, `305` controller, `207` entri menu, `635` izin, `97` panduan pengguna, `299` model (`288` tingkat atas), `373` migrasi (`0` migrasi baru sejak `v3.3.0`), `135` seeder, `180` factory, `212` model ber-ULID (`213` berkas termasuk trait), `224` halaman React (`228` berkas total), `302` tabel aktif hasil seed (`1` perusahaan, `9` pengguna, `5` cabang, `3` buku akuntansi), `1.171` berkas test (`+0` sejak `v3.3.0`; `12` shard), `19` berkas unit test frontend, `333` spec E2E aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced), `6` skema XSD Coretax `v2026.1`, `3` skenario `k6`, dan `0` advisory npm/composer. Baseline empiris `v3.3.0` (`main @ 75189b162`): `160` berkas route API (`+2` endpoint di `routes/api/data-migration.php`), `305` controller, `207` entri menu, `635` izin, `97` panduan pengguna, `299` model (`288` tingkat atas), `373` migrasi (`0` migrasi baru sejak `v3.2.1`), `135` seeder, `180` factory, `212` model ber-ULID (`213` berkas termasuk trait), `224` halaman React (`228` berkas total), `302` tabel aktif hasil seed (`1` perusahaan, `9` pengguna, `5` cabang, `3` buku akuntansi), `1.171` berkas test (`+3` sejak `v3.2.1`; `12` shard), `19` berkas unit test frontend, `333` spec E2E aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced), `6` skema XSD Coretax `v2026.1`, `3` skenario `k6`, dan `0` advisory npm/composer. Baseline empiris `v3.2.1` (`main @ 14255762f`): `160` berkas route API, `305` controller, `207` entri menu, `635` izin, `97` panduan pengguna, `299` model (`288` tingkat atas), `373` migrasi (`0` migrasi baru sejak `v3.2.0`), `135` seeder, `180` factory, `212` model ber-ULID (`213` berkas termasuk trait), `224` halaman React (`228` berkas total), `302` tabel aktif hasil seed (`1` perusahaan, `9` pengguna, `5` cabang, `3` buku akuntansi), `1.168` berkas test (`12` shard), `19` berkas unit test frontend, `333` spec E2E aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced), `6` skema XSD Coretax `v2026.1`, `3` skenario `k6`, dan `0` advisory npm/composer. Baseline empiris `v3.2.0` (`main @ 8bf8d8fc1`): `160` berkas route API (`+1` endpoint di `routes/api/data-migration.php`), `305` controller, `207` entri menu, `635` izin, `97` panduan pengguna, `299` model (`288` tingkat atas), `373` migrasi (`0` migrasi baru sejak `v3.1.1`), `135` seeder, `180` factory, `212` model ber-ULID (`213` berkas termasuk trait), `224` halaman React (`228` berkas total), `302` tabel aktif hasil seed (`1` perusahaan, `9` pengguna, `5` cabang, `3` buku akuntansi), `1.168` berkas test (`+3` sejak `v3.1.1`; `12` shard), `19` berkas unit test frontend (`+1` sejak `v3.1.1`), `333` spec E2E aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced), `6` skema XSD Coretax `v2026.1`, `3` skenario `k6`, dan `0` advisory npm/composer. Baseline empiris `v3.1.1` (`main @ ea01ea15e`): `160` berkas route API, `305` controller, `207` entri menu, `635` izin, `97` panduan pengguna, `299` model (`288` tingkat atas), `373` migrasi (`0` migrasi baru sejak `v3.1.0`), `135` seeder, `180` factory, `212` model ber-ULID (`213` berkas termasuk trait), `224` halaman React (`228` berkas total), `302` tabel aktif hasil seed (`1` perusahaan, `9` pengguna, `5` cabang, `3` buku akuntansi), `1.165` berkas test (`+1` sejak `v3.1.0`; `12` shard), `18` berkas unit test frontend (`+1` sejak `v3.1.0`), `333` spec E2E aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced), `6` skema XSD Coretax `v2026.1`, `3` skenario `k6`, dan `0` advisory npm/composer. Baseline empiris `v3.1.0` (`main @ a63328dfd`): `160` berkas route API, `305` controller, `207` entri menu, `635` izin, `97` panduan pengguna, `299` model (`288` tingkat atas), `373` migrasi (`0` migrasi baru sejak `v3.0.1`; `+1` aditif dari `v3.0.0`), `135` seeder, `180` factory, `212` model ber-ULID (`213` berkas termasuk trait), `224` halaman React (`228` berkas total), `302` tabel aktif hasil seed (`1` perusahaan, `9` pengguna, `5` cabang, `3` buku akuntansi), `1.164` berkas test (`+6` sejak `v3.0.1`; `12` shard), `333` spec E2E aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced), `6` skema XSD Coretax `v2026.1`, `3` skenario `k6`, dan `0` advisory npm/composer. Baseline empiris `v3.0.1` (`main @ a957fcc36`): `160` berkas route API, `207` entri menu, `635` izin, `97` panduan pengguna, `299` model (`288` tingkat atas), `373` migrasi, `135` seeder, `180` factory, `212` model ber-ULID (`213` berkas termasuk trait), `224` halaman React, `302` tabel aktif hasil seed (`1` perusahaan, `9` pengguna, `5` cabang, `3` buku akuntansi), `1.158` berkas test (`12` shard), dan `333` spec E2E aktif CI (`163` direktori aktif dari `164`; `335` berkas spec total; `10` shard time-balanced). Baseline `v3.0.0` (`main @ f8c730e5b`): `160` route, `207` menu, `635` izin, `97` panduan, `299` model, `372` migrasi, `135` seeder, `180` factory, `212` model ber-ULID, `224` halaman React, `302` tabel aktif, `1.151` berkas test, `333` spec E2E. Baseline `v2.4.0` (`main @ fd92e64a`): `150` route, `201` menu, `603` izin, `91` panduan, `285` model, `357` migrasi, `116` seeder, `199` model ber-ULID, `218` halaman React, `288` tabel aktif, `1.128` berkas test, `326` spec E2E. Baseline `v2.3.0` (`main @ 7e62bbc3`): `146` route, `199` menu, `590` izin, `89` panduan, `277` model, `350` migrasi, `106` seeder, `191` model ber-ULID, `216` halaman React, `1.118` berkas test, `321` spec E2E. Baseline `v2.2.0` (`main @ 7d2b9caf`): `139` route, `193` menu, `571` izin, `84` panduan, `262` model, `334` migrasi, `93` seeder, `180` model ber-ULID, `198` halaman React, `1.091` berkas test, `317` spec E2E. Baseline `v2.1.1` (`main @ f0bd6b74`): `139` route, `193` menu, `84` panduan, `262` model, `334` migrasi, `92` seeder, `181` berkas ber-ULID, `1.088` berkas test, `152` direktori E2E. Angka dihitung rekursif dengan `find`/`rg` pada `routes/api`, `app/Models`, `database/seeders`, dan `tests/Feature` + `tests/Unit`; menu dihitung dari seluruh node `child` di `MenuSeeder` + drop-in `database/seeders/menus/` (lihat [IMPLEMENTATION_STATUS.md](docs/database/IMPLEMENTATION_STATUS.md)).

- [x] Master data: produk, kategori, satuan, pelanggan, pemasok, karyawan, cabang, perusahaan (multi-entitas), gudang.
- [x] Akuntansi & keuangan: bagan akun berversi, jurnal umum/posting/berulang, tahun fiskal & penutupan periode, kliring antar cabang, rekonsiliasi bank, anggaran, utang usaha (AP), piutang usaha (AR), laporan keuangan, dasbor keuangan & umur piutang/utang.
- [x] Pajak Indonesia & Coretax (Phase 1A): mesin pajak data-driven, Faktur Pajak, Bukti Potong PPh, ekspor Coretax.
- [x] Order-to-Cash & penomoran dokumen (Phase 1B): penawaran, pesanan penjualan, surat jalan, faktur, retur & nota kredit, harga produk V2, `document_sequences`.
- [x] Multi-Currency FX (Phase 2A): mata uang, kurs pajak & komersial, revaluasi kurs.
- [x] Treasury & beban (Phase 3B): kas kecil, uang muka, klaim beban, proyeksi arus kas.
- [x] Pembelian & persediaan: permintaan/pesanan pembelian, penerimaan & retur pemasok, mutasi/penyesuaian/transfer/opname stok.
- [x] WMS lanjutan (Phase 2B): lot/serial, FIFO/FEFO, biaya tambahan (*landed cost*), titik pemesanan ulang, barcode.
- [x] SDM, penggajian & ESS (Phase 3A): absensi, cuti, lembur, penggajian (PPh 21 TER, BPJS), portal karyawan.
- [x] CRM (Phase 2C): prospek, peluang, aktivitas.
- [x] Langganan & penagihan berulang (Phase 4A).
- [x] Manufaktur & MRP (Phase 4B): BOM berversi, perintah produksi, perencana MRP.
- [x] Akuntansi proyek & PSA (Phase 4C): tugas, timesheet, penagihan, pengakuan pendapatan.
- [x] Konsolidasi multi-entitas (Phase 4D): transaksi antar perusahaan, eliminasi, laporan konsolidasi.
- [x] Webhook & kunci API terlingkup (Phase 4E).
- [x] Aset, kendaraan, persetujuan (approval), pipeline, notifikasi, Asisten AI, aplikasi mobile Android (Capacitor), kesehatan sistem, audit & log keamanan.
- [x] Business Health Check (BHC) & PDF Direksi: 6 dimensi, 24 indikator, profil industri, ekspor PDF ([panduan](docs/user-guide-business-health-check.md)).
- [x] URL publik ULID (Track 5A): route key ULID untuk entitas API dan halaman detail; PK `bigint` tetap untuk FK.
- [x] Portal pelanggan & pemasok (Track 5B), payment gateway/QRIS, dan bank H2H/PJAP ([panduan portal](docs/user-guide-external-portals.md), [panduan pembayaran](docs/user-guide-payment-gateways.md)).
- [x] WMS bin/rack & wave picking (Track 5C-1).
- [x] Sinkronisasi offline Android (Track 5C-2, Android-first; iOS ditunda).
- [x] HA & replika baca database (Track 5D).
- [x] Custom fields bertipe & pivot BI builder (Track 6A): definisi field per modul dan laporan pivot ([panduan](docs/user-guide-custom-fields-pivot.md)).
- [x] Manufaktur lanjutan (Track 6B): work center, routing, CRP, QC, subkontrak, dan analisis variance ([panduan](docs/user-guide-advanced-manufacturing.md)).
- [x] POS ritel native (Track 6C): API `/api/pos/v1` ([panduan](docs/user-guide-pos-retail.md)).
- [x] CRM omnichannel (Track 6C): kotak masuk WhatsApp & Email, kanal per perusahaan, adapter opsional, pseudonimisasi PII, dan webhook masuk ([panduan](docs/user-guide-crm.md)).
- [x] Field Sales GPS check-in (Track 6C): kunjungan sales dengan koordinat GPS, foto chunk upload di disk privat, consent & retensi UU PDP ([panduan](docs/user-guide-field-sales.md)).
- [x] Konektor marketplace (Track 6C): koneksi per perusahaan, pemetaan produk, sinkronisasi stok/harga/pesanan, webhook, dan log sinkronisasi ([panduan](docs/user-guide-marketplace.md)).
- [x] HRM talent & absensi biometrik (Track 6D) ([panduan](docs/user-guide-hrm-talent.md)).
- [x] Pemolesan UX & design system `v2.2.0`: tipografi IBM Plex Sans/Mono self-hosted, date-time picker shadcn, navigasi HRM Rekrutmen bertingkat, resiliensi `429` tanpa auto-logout, redesain CRM/Finance/Vehicle Loans/Tax Reconciliation, audit visual `18/18` desktop+mobile light/dark, dan demo seeder realistis pasca-`v1.8.0`.
- [x] Guided Cutover & Opening Balance Migration Engine `v2.3.0` (Track 7A): wizard `/settings/data-migration`, 4 preset sumber Excel/CSV (Accurate Online/Accurate 5, Mekari Jurnal, Odoo 16–18, Standard Excel/CSV) untuk 8 jenis data, akun `39900` (Saldo Awal Ekuitas), dry-run rekonsiliasi, commit `Bus::batch`, dan rollback dua tingkat ([panduan](docs/user-guide-data-migration.md)).
- [x] Kontrabon (Tukar Faktur) & 3-Stage Giro Mundur `v2.3.0` (Track 7B-1): subledger nol-GL `/finance/kontrabon`, siklus giro `11150`/`21170` non-kas `/finance/post-dated-checks`, eksposur batas kredit, dan jurnal pembalik tolakan ([panduan](docs/user-guide-kontrabon-giro.md)).
- [x] SNAP BI Banking, Peruri e-Meterai & Marketplace ATP Buffer `v2.3.0` (Track 7B-2): konektor SNAP BI langsung (RSA-SHA256/HMAC-SHA512, tarik mutasi intraday, webhook VA publik `/api/webhooks/snap-bi/{connection}/va-payment`), mesin e-Meterai fail-closed (UU 10/2020, sanitizer PDF, jurnal `STATUTORY`), dan `AvailableToPromiseCalculator` + `safety_buffer_qty` anti-oversell ([panduan SNAP BI](docs/user-guide-snap-bi.md), [panduan e-Meterai](docs/user-guide-emeterai.md)).
- [x] Offline RF WMS PWA & Scoped Integration Platform `v2.3.0` (Track 7C): outbox offline `/wms/rf-scanner`, batch scan idempoten + konflik `409`, parser GS1-128 isomorfik & label ZPL, API key SHA-256 `erp_live_*` dengan scope/CIDR/rate limit, serta kontrak OpenAPI 3.1 `/api/api-keys/openapi.json` ([panduan RF](docs/user-guide-wms-rf-offline.md), [panduan API key](docs/user-guide-webhooks-api-keys.md)).
- [x] On-Premise AI OCR, 3-Way Match & Anomaly Guard `v2.4.0` (Track 8A): unggah dokumen tagihan via chunk upload privat `supplier_bill_ocr_document` dengan guard bom PDF/gambar dan driver OCR pluggable default nonaktif, pencocokan tiga arah PO–GR–Bill FIFO dengan `pending_match_approval` dan override selisih SoD, serta Proactive Financial Anomaly Guard empat aturan `STATUTORY` dan halaman `/anomaly-alerts` ([panduan anomali](docs/user-guide-anomaly-alerts.md), [panduan utang usaha](docs/user-guide-accounts-payable.md)).
- [x] Visual BPA Rules, Scheduled Pivot BI & Custom Fields v2 `v2.4.0` (Track 8B): bus `ErpDomainEvent` pasca-commit, aturan otomasi aman-Octane `/bpa-rules` dengan AST tertutup dan aksi terbatas, Custom Fields v2 untuk 15 entitas (field `calculated` DAG, `lookup`, dan visibilitas bersyarat), serta penjadwalan laporan pivot `/reports/pivot-builder` dengan guard cabang karyawan berhenti ([panduan BPA](docs/user-guide-bpa-rules.md), [panduan field kustom & pivot](docs/user-guide-custom-fields-pivot.md)).
- [x] Enterprise Group Accounting `v3.0.0` (Track 9A): Parallel Multi-Book `STATUTORY`/`IFRS`/`TAX` + Multi-Book Bridge `/accounting-books`, eliminasi laba persediaan antar perusahaan (IC unrealized inventory) terintegrasi konsolidasi multi-buku, dan PSAK 73/IFRS 16 Leases `/leases` dengan akun `12500`/`12510`/`22500` serta jurnal `STATUTORY` + cermin delta `TAX` ([panduan buku akuntansi](docs/user-guide-accounting-books.md), [panduan sewa](docs/user-guide-leases.md)).
- [x] Advanced Shop-Floor & Process Manufacturing `v3.0.0` (Track 9B): Finite Capacity Scheduling `/finite-crp`, process manufacturing co-product/by-product dengan alokasi joint cost + `JointOutputsPanel`, PLM Engineering Change Orders `/plm-eco` dengan transisi BOM atomik, dan Shop-Floor Tablet MES 1-tap + scan lot GS1-128 `/mes` ([panduan Finite CRP](docs/user-guide-finite-crp.md), [panduan PLM/ECO](docs/user-guide-plm-eco.md), [panduan MES](docs/user-guide-mes.md)).
- [x] Skala 50 Juta Baris, OpenTelemetry & Paket Audit ITGC Big-4 `v3.0.0` (Track 9C): indeks covering GL + rollup saldo periodik multi-buku + cursor keyset 3-tuple + verifier `erp:scale-benchmark`, exporter OpenTelemetry OTLP/HTTP JSON opsional aman-Octane + `/api/telemetry-status` + kartu `/system-health`, dan paket bukti audit SOX/ITGC 5-kontrol SHA-256 `/itgc-audit` ([runbook skala 50 juta baris](docs/operations/scale-50m-architecture.md), [runbook OpenTelemetry](docs/operations/opentelemetry-observability.md), [panduan ITGC Audit](docs/user-guide-itgc-audit.md)).
- [x] Hardening keamanan & audit visual `v3.0.1`: remediasi `23/23` temuan audit `v2.2.0..v3.0.0` (GL/IBC, RBAC WMS, tenancy, parser guard PDF/XLSX/CSV, batas memori ITGC), `1` migrasi aditif unique lot IC per perusahaan induk, dan perbaikan visual 4-mode `21` route `v2.3.0–v3.0.0` ([laporan audit](docs/audit/v2.3-v3.0-security-review-2026-12-19.md)).
- [x] Kesiapan produksi on-premise & CI/dokumentasi `v3.1.0`: stack produksi Docker Compose turnkey + installer non-seed + drill backup/restore terenkripsi ([panduan instalasi](docs/operations/on-premise-production-install.md)), `php artisan erp:doctor --strict`, Go-Live Readiness Checklist di `/system-health`, validasi XSD Coretax `v2026.1` anti-XXE + dialog `/coretax-exports`, External API v1 Integrator Pack (OpenAPI 3.1 / Postman v2.1 / TypeScript SDK), benchmark empiris 2-node Octane HA ([laporan](docs/operations/octane-ha-benchmark-2026-12-19.md)), workflow CI DR mingguan dengan run `50484085022` SUCCESS, serta `npm audit` `0 vulnerabilities` ([panduan upgrade](docs/upgrade/v3.0-to-v3.1.md)).
- [x] Patch performa & hardening produksi `v3.1.1`: bootstrap `/api/me` slim (`X-Include-Translations: 0`) + cache bersama Valkey + `ETag`/`304` terjemahan, cache i18n klien aman `QuotaExceeded`, lokalisasi Go-Live Readiness `id`/`en`, hardening instalasi greenfield (`mariadb-client`, `--env-file`, prioritas `AWS_PRIVATE_BUCKET`, bootstrap kesiapan hari pertama; verifikasi `12/12` `erp:doctor --strict` di [runbook instalasi](docs/operations/on-premise-production-install.md)), presisi attestation CI, dan benchmark empiris 2-node Octane HA `v3.1.1` ([laporan](docs/operations/octane-ha-benchmark-2026-12-19.md)).
- [x] Pilot Go-Live Kit `v3.2.0`: CLI `php artisan erp:bootstrap-company` dengan preset COA industri (`general|trading|services|manufacturing`, jurnal pembukaan nol, idempoten, aturan pajak per perusahaan, sinkronisasi izin penuh), script upgrade rolling & rollback on-premise [`scripts/ops/upgrade-onprem.sh`](scripts/ops/upgrade-onprem.sh) (backup-first, 2× `nginx -s reload`, tanpa `optimize:clear`, `erp:doctor --strict`, `APP_IMAGE` atomik), ekspor templat cutover CSV/XLSX di `/settings/data-migration`, perbaikan race `offline_namespace_missing`, pemolesan bahasa Indonesia Go-Live Readiness, urutan MES deterministik, dan dokumentasi [checklist pilot go-live](docs/operations/pilot-go-live-checklist.md) ([panduan upgrade](docs/upgrade/v3.1-to-v3.2.md)).
- [x] Patch hardening rehearsal pilot & dependensi `v3.2.1`: `6` temuan rehearsal End-to-End image `v3.2.0` diterapkan (`system-health:run` di installer, `SPLIT-BRAIN WARNING` di `upgrade-onprem.sh`, `CREATE`/`DROP` pada `--help` drill, `proxy_hide_header X-Content-Type-Options;` di nginx produksi, dokumentasi gerbang ketat HTTPS `11/12` & `HTTPS_PORT`), `--init-reference` hanya `PermissionSeeder` + `MenuSeeder`, akun duplikat `41510 Sales Discounts` dihapus dari preset COA `trading`, bump `shivammathur/setup-php`, grup Composer (`5` update) dan npm (`19` update), serta `0` migrasi baru (drop-in dari `v3.2.0`/`v3.1.1`/`v3.1.0`).
- [x] Release cut Faster Cutover & Unattended Ops `v3.3.0`: paket ZIP templat cutover `01`–`08` + `README.txt`, API referensi cabang/gudang ter-scope perusahaan/cabang, switch **Sertakan baris ilustrasi** dan panel **Referensi Cabang & Gudang** di `/settings/data-migration`, webhook peringatan HTTPS eksternal `SYSTEM_HEALTH_ALERT_WEBHOOK_*` dengan guard SSRF + tanda tangan HMAC, serta `SPLIT-BRAIN WARNING` upgrade yang melaporkan `APP_IMAGE` aktual; `0` migrasi baru (drop-in dari `v3.2.1`/`v3.2.0`) ([panduan upgrade](docs/upgrade/v3.2-to-v3.3.md)).
- [x] Release cut ops completeness, phpseclib patch, container hygiene & CI speedup `v3.4.0`: patch keamanan `phpseclib/phpseclib` `4.0.5` (`5` advisory termasuk HIGH `GHSA-r4vx-8c4x-f5m8`), webhook kegagalan backup terjadwal `system_health.backup.failed` + verifikasi HMAC PHP, root `.dockerignore` + layer `http/Dockerfile` lebih ramping + penghapusan label `maintainer` bermerek, pembersihan drift Prettier, serta percepatan CI/test (skip rebuild base image, mapping affected-tests, `RefreshDatabaseSeededOnce`, refresh shard Pest/E2E, `Run Duster` ter-scope); `0` migrasi baru (drop-in dari `v3.3.0`) ([panduan upgrade](docs/upgrade/v3.3-to-v3.4.md)).
- [x] Release cut zero-migration `v3.5.0`: patch keamanan `plist 5.0.1` & `league/commonmark 2.11.1`, tool Asisten AI read-only `MonthEndCloseReadinessTool` + 2 prompt ringkasan eksekutif EN/ID, validasi klien pra-unggah berkas & header CSV migrasi data, perbaikan audit visual 4-mode (`bpa-rules`, `emeterai`, `system-health`, `Switch`/`RadioGroup`, stepper mobile `data-migration`), E2E `stock-movement` deterministik, percepatan Pest/Prettier/tmpfs, serta right-sizing shard CI `10` Pest + `7` E2E; `0` migrasi baru (drop-in dari `v3.4.0`) ([panduan upgrade](docs/upgrade/v3.4-to-v3.5.md)).

---

## Local development setup
- Apply permission setup (Linux/macOS)
    ```
    sudo bash permission_setup.sh
    ```
- Apply permission setup (Windows 11)
    ```
    bash ./permission_setup.sh
    ```
    > Run from Git Bash, or from PowerShell if Git Bash is installed.
- Pasang pre-push guard untuk koordinasi multi-server (sekali per clone)
    ```
    git config core.hooksPath .githooks
    ```
    > Guard menolak push dari branch tanpa pola `issue-N-slug`, issue yang belum
    > `status:claimed`, atau yang tidak di-assign ke akun `gh` Anda. Fail-open
    > saat offline. `project_setup.sh` juga memasangnya otomatis (non-fatal).
- Siapkan identitas kerja sebelum klaim issue
    ```
    gh auth status                       # harus akun tim, mis. oppytut
    git config user.name
    git config user.email
    ```
    > `gh issue list --assignee @me` dan pre-push guard memakai identitas ini.
    > Lihat https://github.com/gmedia/erp/issues dan prompt `/claim-issue`.
- Apply project setup
    ```
    bash project_setup.sh
    ```
- Gejala unggah logo 422 / object storage gagal / cek Kesehatan `object_storage` merah
    > Biasanya `AWS_SECRET_ACCESS_KEY` di `.env` kosong atau bucket `local` belum dibuat.
    > Perbaikan untuk server yang sudah berjalan (idempoten):
    ```
    bash scripts/minio-bucket.sh
    ```
- Apply project setup (Windows 11)
    ```
    bash ./project_setup.sh
    ```
- Open App
    ```
    http://localhost:82
    ```
- Generate autocompletion for Facades
    ```
    sail artisan ide-helper:generate
    ```
- Add PHPDoc for your models
    ```
    sail artisan ide-helper:models -RW
    ```
- Start analyzing your code using the PHPStan console command
    ```
    sail bin phpstan analyze
    ```
- Fix everything at once
    ```
    sail bin duster fix
    ```
- Format and overwrite blade files
    ```
    sail npm run blade:formatter
    ```
- Run Prettier and ESLint
    ```
    sail npm run format
    sail npm run lint
    ```
- Run PHPUnit test
    ```
    sail test --coverage-clover=coverage.xml --coverage-html=coverage-html
    ```
- Run Playwright e2e test
    ```
    sail npm run test:e2e
    ```
## Technologies
- [x] Laravel, React.js, Vite.js, Shadcn UI, Tailwind CSS, TypeScript, ESLint, Prettier, PHPUnit, Pest, FakerPHP. ([Link](https://ui.shadcn.com/docs/installation/laravel))
- [x] Sail. ([Link](https://laravel.com/docs/12.x/sail))
- [x] Laravel IDE Helper. ([Link](https://github.com/barryvdh/laravel-ide-helper))
- [x] Larastan, PHPStan. ([Link](https://github.com/larastan/larastan))
- [x] Duster (TLint, PHP_CodeSniffer, PHP CS Fixer, Pint). ([Link](https://github.com/tighten/duster))
- [x] blade-formatter. ([Link](https://github.com/shufo/blade-formatter))
- [x] Playwright. ([Link](https://playwright.dev/docs/intro))
- [ ] Security Advisories Health Check. ([Link](https://github.com/spatie/security-advisories-health-check))
- [ ] npm-check-updates. ([Link](https://github.com/raineorshine/npm-check-updates))
- [ ] Laravel CSP. ([Link](https://github.com/spatie/laravel-csp))
- [x] SonarQube. ([Link](https://docs.sonarsource.com/sonarqube-community-build/server-installation/from-docker-image/installation-overview))
- [x] Scramble. ([Link](https://github.com/dedoc/scramble))
- [x] Octane. ([Link](https://laravel.com/docs/12.x/octane))
- [ ] Buggregator (XHProf, VarDumper, Ray, Sentry, SMTP Server, Monolog, Inspector). ([Link](https://docs.buggregator.dev))
- [x] Sentry. ([Link](https://docs.sentry.io/platforms/php/guides/laravel))
- [ ] Paratest. ([Link](https://github.com/paratestphp/paratest))
- [ ] JWT Auth. ([Link](https://github.com/tymondesigns/jwt-auth))
- [ ] Socialite. ([Link](https://laravel.com/docs/12.x/socialite))
- [ ] Socialite Providers. ([Link](https://socialiteproviders.com/usage))
- [ ] Scout. ([Link](https://laravel.com/docs/12.x/scout))
- [x] Sanctum. ([Link](https://laravel.com/docs/12.x/sanctum))
- [ ] Image. ([Link](https://github.com/spatie/image))
- [ ] Image Optimizer. ([Link](https://github.com/spatie/image-optimizer))
- [ ] Laravel Backup. ([Link](https://github.com/spatie/laravel-backup))
- [ ] Laravel Health. ([Link](https://github.com/spatie/laravel-health))
- [ ] Laravel Migration Generator. ([Link](https://github.com/kitloong/laravel-migrations-generator))
- [ ] codemod. ([Link](https://docs.codemod.com/guides/migrations/react-18-19))
- [ ] Period. ([Link](https://github.com/spatie/period))
- [ ] Laravel Chunk Upload. ([Link](https://github.com/pionl/laravel-chunk-upload))
- [x] Zustand. ([Link](https://github.com/pmndrs/zustand))
- [ ] Bref. ([Link](https://bref.sh/docs/laravel/getting-started))
- [ ] Bref Extra PHP Extension. ([Link](https://github.com/brefphp/extra-php-extensions))
- [ ] AWS CLI. ([Link](https://github.com/aws/aws-cli))
- [ ] Terraform. ([Link](https://developer.hashicorp.com/terraform/tutorials/aws-get-started/install-cli))
- [ ] Ansible. ([Link](https://docs.ansible.com/ansible/latest/installation_guide/installation_distros.html#installing-ansible-on-ubuntu))
- [ ] MinIO Client. ([Link](https://github.com/minio/mc))
- [ ] Builder Ubuntu Packages (build-essential).
- [ ] Deployment/Debugging Ubuntu Packages (redis-tools, cron).
- [ ] Development Ubuntu Packages (wget, software-properties-common, openssh-client, mandoc, lsb-release, docker.io).
- [ ] Deployment/Debugging Node.js Global Packages (serverless@3).
- [ ] Serverless Lift. ([Link](https://www.serverless.com/plugins/serverless-lift))
- [ ] Serverless Domain Manager. ([Link](https://www.serverless.com/plugins/serverless-domain-manager))
- [ ] Serverless Prune Plugin. ([Link](https://www.serverless.com/plugins/serverless-prune-plugin))
- [ ] Serverless Plugin Log Retention. ([Link](https://www.serverless.com/plugins/serverless-plugin-log-retention))
- [ ] Prometheus Node Exporter. ([Link](https://github.com/prometheus/node_exporter))
- [ ] Prometheus Postgres Exporter. ([Link](https://github.com/wrouesnel/postgres_exporter))
- [ ] Grafana Node Exporter Full. ([Link](https://grafana.com/grafana/dashboards/1860-node-exporter-full))
- [ ] Grafana PostgreSQL Database. ([Link](https://grafana.com/grafana/dashboards/9628-postgresql-database))
