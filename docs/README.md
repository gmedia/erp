# Docs index

Index for agents and developers. Prefer these paths over inventing new status docs.

## Active (keep current)

| Doc | Role |
|-----|------|
| [../CHANGELOG.md](../CHANGELOG.md) | Catatan rilis (`v3.11.0`, `v3.10.3`, `v3.10.2`, `v3.10.1`, `v3.10.0`, `v3.9.9`, `v3.9.8`, `v3.9.7`, `v3.9.6`, `v3.9.5`, `v3.9.4`, `v3.9.3`, `v3.9.2`, `v3.9.1`, `v3.9.0`, `v3.8.0`, `v3.7.1`, `v3.7.0`, `v3.6.0`, `v3.5.0`, `v3.4.0`, `v3.3.0`, `v3.2.1`, `v3.2.0`, `v3.1.1`, `v3.1.0`, `v3.0.1`, `v3.0.0`, `v2.4.0`, `v2.3.0`, `v2.2.0`, `v2.1.1`, `v2.1.0`, `2026-12-19`; riwayat `v2.0.0`, `v1.10.0`, `v1.9.0`, `v1.8.0`), panduan upgrade on-premise per rilis (terbaru: [upgrade/v3.10.3-to-v3.11.0.md](./upgrade/v3.10.3-to-v3.11.0.md); `v3.11.0` rilis minor dengan `7` migrasi aditif baru (`429` → `436`), `9` tabel baru (`329` → `338`), `11` izin baru (`674` → `685`), `1` menu baru (`218` → `219`), `1` panduan baru (`107` → `108`), tanpa seeder wajib: dokumen berulang AR/AP (Faktur Pelanggan & Tagihan Pemasok), pengisian ulang draf PR/RFQ dari peramalan permintaan opt-in, revisi anggaran & peringatan ambang 80/90/100%, serta aturan routing & eskalasi SLA tiket dukungan; mini-audit P1-1/P1-2/P2-1/P2-2/P3, P2-3, P1-3/P2-4, P2-5/P2-6/P2-7/P3 ditutup; APK baru `versionCode 39` diperlukan) |
| [development-patterns.md](./development-patterns.md) | Canonical implementation patterns (CRUD, reports, FY auto-select) |
| [ui-design-rules.md](./ui-design-rules.md) | Aturan UI: page shell, toolbar, tabel, warna status, form, modal |
| [api-error-codes.md](./api-error-codes.md) | Kode error API dan format respons |
| [mcp-server.md](./mcp-server.md) | Server MCP HTTP JSON-RPC 2.0 read-only opt-in (`POST /api/mcp`, scope `mcp:read`) |
| [integrator-pack.md](./integrator-pack.md) | Panduan integrasi External API v1 (`/api/external/v1/*`, endpoint tulis ber-`Idempotency-Key`, OpenAPI 3.1.0) |
| [module-registry.md](./module-registry.md) | E2E + Pest registry — **counts = table/YAML rows** |
| [database/IMPLEMENTATION_STATUS.md](./database/IMPLEMENTATION_STATUS.md) | Implementation status SSOT (baseline `v3.11.0`, `main @ 6972d1148`: `174` route API, `219` menu, `685` izin, `108` panduan, `323` model, `436` migrasi [`7` baru vs `v3.10.3`], `161` seeder, `338` tabel, `1.337` test [`1.345` berkas PHP], `45` unit test frontend, `364` spec E2E aktif, `6` contoh resmi DJP untuk Coretax, `3` skenario `k6`) |
| [refactor-sonar-progress.md](./refactor-sonar-progress.md) | **FROZEN** Sonar batch A–G history |
| [prompt-recommendations.md](./prompt-recommendations.md) | Template prompt untuk agent (create/refactor/test) |
| `user-guide-*.md` | End-user guides served via `/api/user-guide` — indeks lengkap `108` panduan per domain di bagian [Panduan pengguna](#panduan-pengguna-user-guide-md) |

## Roadmap & Analisis Kompetitif

| Dokumen | Peran |
|---------|-------|
| [database/IMPLEMENTATION_STATUS.md](./database/IMPLEMENTATION_STATUS.md) | Sumber kebenaran status implementasi aktual repositori (baseline `v3.11.0`, Phase 1–4 selesai `92/92` PR: baseline empiris & status seluruh modul) |
| [roadmap/erp-competitive-analysis.md](./roadmap/erp-competitive-analysis.md) | Analisis kompetitif edisi `v3.1.0` (`main @ a63328dfd`): metrik empiris, penutupan `G1–G6` serta `G7–G12` (seluruh knock-out gap tertutup; `G3` Android offline/iOS ditunda), matriks 12 domain vs 5 ERP pembanding (`[inferred]`), status faktual 8 dimensi (skor angka dihapus), kepatuhan 7 pilar regulasi Indonesia, status ekspor XML Coretax (belum diuji impor ke portal), serta bukti kesiapan produksi `v3.0.1`–`v3.1.1` (turnkey prod stack + verifikasi greenfield `12/12` `erp:doctor --strict`, live CI DR drill `50484085022`, `erp:doctor`, Go-Live Readiness, Integrator Pack, benchmark Octane HA `k6` `v3.1.1`) |
| [roadmap/v2.3-v3.0-roadmap.md](./roadmap/v2.3-v3.0-roadmap.md) | Peta jalan strategis pasca-`v2.2.0`: **`v2.3.0` RELEASED (`2026-12-17`)**, **`v2.4.0` RELEASED (`2026-12-18`)**, **`v3.0.0` RELEASED (`2026-12-19`)** (Track 9A Multi-Book/PSAK 73/IC Elimination, 9B Finite CRP/MES/Co-By-Product/PLM-ECO, 9C Skala 50 Juta Baris/OpenTelemetry/ITGC); seluruh `G7–G12` tertutup penuh; memuat K1–K5, DAG 18 PR paralel 3 worker, 7 amandemen arsitektur mengikat `oracle`, dan Non-Goals |
| [roadmap/v1.9-v2.0-roadmap.md](./roadmap/v1.9-v2.0-roadmap.md) | Peta jalan strategis pasca-`v1.8.0`: rilis `v1.9.0` (migrasi ULID 52 model, portal & payment gateway/bank H2H, WMS bin/wave, mobile offline/iOS, HA), `v2.0.0` (custom field & BI, manufaktur lanjutan, POS, HRM talent & biometrik), dan `v2.1.0` (CRM omnichannel, Field Sales GPS, marketplace), skor prioritas berbobot & DAG |
| [roadmap/dokfin-capability-blueprint.md](./roadmap/dokfin-capability-blueprint.md) | Blueprint arsitektur & backlog PR atomik pemanenan kapabilitas `v1.9.0`–`v2.0.0` (**disetujui & terkunci pemilik `2026-12-10`, #1192**): Payment Gateway adapter (`T5B-PG-PR1..7`), Business Health Check 24 indikator & PDF direksi (`BHC-PR1..7`), strategi mobile Capacitor v8 (`5C-2`), serta backend POS native `/api/pos/v1` (`T6C-POS-PR1..14`) + fork mandiri klien Flutter POS white-label |
| [roadmap/module-priority-roadmap.md](./roadmap/module-priority-roadmap.md) | Peta jalan kanonis Fase 1–4 (**selesai `92/92` PR pada `v1.8.0`**; Track 5–6 pasca-`v1.8.0` dirilis `v1.9.0`–`v2.1.0`), matriks skor prioritas berbobot, graf DAG, kontrak `company_id`, & Non-Goals |
| [roadmap/platform-differentiation-strategy.md](./roadmap/platform-differentiation-strategy.md) | Strategi diferensiasi on-premise Fase 2–4: Asisten AI (optimasi token/SSE/F2), Mobile Barcode/Offline, & Hub Fase 4 |
| [roadmap/phase-1a-tax-coretax-blueprint.md](./roadmap/phase-1a-tax-coretax-blueprint.md) | Cetak biru teknis Track 1A: Tax Engine data-driven, dual-mode jurnal `v1.4.0`, Faktur Pajak/Bupot, & ekspor Coretax DJP (`T1A-PR1`–`T1A-PR8`) |
| [roadmap/phase-1b-o2c-pricing-blueprint.md](./roadmap/phase-1b-o2c-pricing-blueprint.md) | Cetak biru teknis Track 1B: `document_sequences`, `ProductPrice` V2, & Order-to-Cash barang/jasa (`T1B-PR1`–`T1B-PR8`) |
| [roadmap/phase-1-rollout-and-operations.md](./roadmap/phase-1-rollout-and-operations.md) | Panduan operasional on-premise: Setup klien (`U4`), IT Ops & Octane (`U5`), Audit/Sign-off Pajak (`U6`), & tata kelola UU PDP/UU KUP |

## Panduan pengguna (`user-guide-*.md`)

Seluruh `108` panduan disajikan lewat `/api/user-guide` (halaman Panduan Pengguna) dan dikelompokkan menurut domain berikut.

### Umum, Dasbor & Master Data

| Panduan | Topik |
|---------|-------|
| [user-guide-dashboard.md](./user-guide-dashboard.md) | Dasbor |
| [user-guide-master-data.md](./user-guide-master-data.md) | Master Data Sederhana |
| [user-guide-units.md](./user-guide-units.md) | Satuan |
| [user-guide-product-categories.md](./user-guide-product-categories.md) | Kategori Produk |
| [user-guide-products.md](./user-guide-products.md) | Produk |
| [user-guide-customer.md](./user-guide-customer.md) | Pelanggan |
| [user-guide-supplier.md](./user-guide-supplier.md) | Pemasok |
| [user-guide-employee.md](./user-guide-employee.md) | Karyawan |
| [user-guide-warehouses.md](./user-guide-warehouses.md) | Gudang |

### Administrasi, Keamanan & Platform

| Panduan | Topik |
|---------|-------|
| [user-guide-admin-settings.md](./user-guide-admin-settings.md) | Pengaturan Admin |
| [user-guide-users.md](./user-guide-users.md) | Pengguna |
| [user-guide-permissions.md](./user-guide-permissions.md) | Izin Akses |
| [user-guide-audit-logs.md](./user-guide-audit-logs.md) | Audit Log |
| [user-guide-security-logs.md](./user-guide-security-logs.md) | Log Keamanan |
| [user-guide-personal-data-requests.md](./user-guide-personal-data-requests.md) | Permintaan Data Pribadi |
| [user-guide-personal-data-incidents.md](./user-guide-personal-data-incidents.md) | Insiden Data Pribadi |
| [user-guide-system-health.md](./user-guide-system-health.md) | Kesehatan Sistem |
| [user-guide-backup.md](./user-guide-backup.md) | Pencadangan & Pemulihan |
| [user-guide-ai-assistant.md](./user-guide-ai-assistant.md) | Asisten AI |
| [user-guide-mobile-install.md](./user-guide-mobile-install.md) | Pasang Aplikasi Android |
| [user-guide-mobile-app.md](./user-guide-mobile-app.md) | Rilis & Unduh Aplikasi Mobile |
| [user-guide-webhooks-api-keys.md](./user-guide-webhooks-api-keys.md) | Kunci API Terlingkup & Webhook |
| [user-guide-payment-gateways.md](./user-guide-payment-gateways.md) | Payment Gateway (Pembayaran Online) |
| [user-guide-external-portals.md](./user-guide-external-portals.md) | Portal Eksternal Pelanggan & Vendor (Login, Faktur & Pembayaran Online, Pesanan, Tagihan & Pencairan Vendor, Akun Portal) |
| [user-guide-data-migration.md](./user-guide-data-migration.md) | Migrasi Data / Cutover Terpandu (Accurate, Mekari Jurnal, Odoo, Excel/CSV) |
| [user-guide-custom-fields-pivot.md](./user-guide-custom-fields-pivot.md) | Field Kustom & Pivot Builder |
| [user-guide-pivot-analytics.md](./user-guide-pivot-analytics.md) | Analitik Pivot & Pengaturan Widget Dasbor |
| [user-guide-bpa-rules.md](./user-guide-bpa-rules.md) | Aturan Otomasi BPA (Visual BPA Rules) |
| [user-guide-itgc-audit.md](./user-guide-itgc-audit.md) | Bukti Audit ITGC 5-Kontrol (Paket SHA-256, Verifikasi Manifest & Unduhan ZIP) |

### Persetujuan & Pipeline

| Panduan | Topik |
|---------|-------|
| [user-guide-approvals.md](./user-guide-approvals.md) | Alur Persetujuan |
| [user-guide-my-approvals.md](./user-guide-my-approvals.md) | Persetujuan Saya |
| [user-guide-pipeline.md](./user-guide-pipeline.md) | Pipeline |
| [user-guide-pipeline-dashboard.md](./user-guide-pipeline-dashboard.md) | Dasbor Pipeline |
| [user-guide-pipeline-audit-trail.md](./user-guide-pipeline-audit-trail.md) | Jejak Audit Pipeline |

### Akuntansi, Keuangan & Pajak

| Panduan | Topik |
|---------|-------|
| [user-guide-fiscal-years.md](./user-guide-fiscal-years.md) | Tahun Fiskal |
| [user-guide-coa-versions.md](./user-guide-coa-versions.md) | Versi Bagan Akun |
| [user-guide-accounts.md](./user-guide-accounts.md) | Bagan Akun |
| [user-guide-account-mappings.md](./user-guide-account-mappings.md) | Pemetaan Akun |
| [user-guide-journal-entries.md](./user-guide-journal-entries.md) | Jurnal Umum |
| [user-guide-posting-journals.md](./user-guide-posting-journals.md) | Jurnal Posting |
| [user-guide-recurring-journals.md](./user-guide-recurring-journals.md) | Jurnal Berulang |
| [user-guide-recurring-documents.md](./user-guide-recurring-documents.md) | Dokumen Berulang AR/AP (Faktur Pelanggan & Tagihan Pemasok Berkala) |
| [user-guide-period-closings.md](./user-guide-period-closings.md) | Penutupan Periode |
| [user-guide-inter-branch-clearing.md](./user-guide-inter-branch-clearing.md) | Kliring Antar Cabang |
| [user-guide-bank-reconciliations.md](./user-guide-bank-reconciliations.md) | Rekonsiliasi Bank |
| [user-guide-budgets.md](./user-guide-budgets.md) | Anggaran |
| [user-guide-report-configurations.md](./user-guide-report-configurations.md) | Konfigurasi Laporan |
| [user-guide-financial-reports.md](./user-guide-financial-reports.md) | Laporan Keuangan |
| [user-guide-business-health-check.md](./user-guide-business-health-check.md) | Business Health Check (6 Dimensi, 24 Indikator, Profil Industri, Ekspor PDF) |
| [user-guide-financial-dashboard.md](./user-guide-financial-dashboard.md) | Dasbor Keuangan |
| [user-guide-accounts-payable.md](./user-guide-accounts-payable.md) | Utang Usaha |
| [user-guide-accounts-receivable.md](./user-guide-accounts-receivable.md) | Piutang Usaha |
| [user-guide-kontrabon-giro.md](./user-guide-kontrabon-giro.md) | Kontrabon (Tukar Faktur) & Giro Mundur (Post-Dated Check) |
| [user-guide-snap-bi.md](./user-guide-snap-bi.md) | SNAP BI Banking (Koneksi, Tarik Mutasi Intraday & Webhook VA) |
| [user-guide-emeterai.md](./user-guide-emeterai.md) | e-Meterai (Pemeteraian Dokumen UU 10/2020, Konektor & Jurnal Statutori) |
| [user-guide-anomaly-alerts.md](./user-guide-anomaly-alerts.md) | Peringatan Anomali Keuangan (Proactive Financial Anomaly Guard) |
| [user-guide-accounting-books.md](./user-guide-accounting-books.md) | Buku Akuntansi Paralel & Perbandingan Jembatan Multi-Buku |
| [user-guide-leases.md](./user-guide-leases.md) | Sewa PSAK 116 / IFRS 16 (Kontrak, Jadwal Amortisasi, Multi-Buku & Remeasurement) |
| [user-guide-ap-ar-reports.md](./user-guide-ap-ar-reports.md) | Laporan Utang & Piutang |
| [user-guide-aging-dashboard.md](./user-guide-aging-dashboard.md) | Dasbor Umur Piutang & Utang |
| [user-guide-multi-currency.md](./user-guide-multi-currency.md) | Multi-Mata Uang & Kurs |
| [user-guide-tax-coretax.md](./user-guide-tax-coretax.md) | Pajak & Coretax |
| [user-guide-treasury-expense.md](./user-guide-treasury-expense.md) | Treasuri & Beban (Kas Kecil, Uang Muka, Klaim, Proyeksi Arus Kas) |
| [user-guide-multi-entity-consolidation.md](./user-guide-multi-entity-consolidation.md) | Multi-Entitas, Transaksi Antar Perusahaan & Konsolidasi |
| [user-guide-intercompany-auto-docs.md](./user-guide-intercompany-auto-docs.md) | Dokumen Otomatis Antar Perusahaan (Mirror PO→SO & Faktur→Tagihan) |

### Penjualan & CRM

| Panduan | Topik |
|---------|-------|
| [user-guide-sales-o2c.md](./user-guide-sales-o2c.md) | Order-to-Cash (O2C) Penjualan |
| [user-guide-crm.md](./user-guide-crm.md) | CRM (Prospek, Peluang, Kotak Masuk Omnichannel & Kanal) |
| [user-guide-field-sales.md](./user-guide-field-sales.md) | Kunjungan Field Sales (GPS Check-in, Foto, Consent & Retensi UU PDP) |
| [user-guide-marketplace.md](./user-guide-marketplace.md) | Marketplace (Koneksi, Pemetaan Produk, Sinkronisasi Stok/Harga/Pesanan, Webhook & Log) |
| [user-guide-pos-retail.md](./user-guide-pos-retail.md) | POS Ritel (Terminal Kasir, PKCE, Shift & Z-Report, Pajak Ritel, Selisih Stok Offline) |
| [user-guide-subscriptions.md](./user-guide-subscriptions.md) | Langganan Berulang (Paket, Langganan Pelanggan, Penagihan Berkala & Analitik MRR) |
| [user-guide-sales-promotions.md](./user-guide-sales-promotions.md) | Promosi Penjualan & Mesin Kupon |
| [user-guide-support-tickets.md](./user-guide-support-tickets.md) | Tiket Dukungan Pelanggan (Helpdesk & SLA) |

### Pembelian, Persediaan & Manufaktur

| Panduan | Topik |
|---------|-------|
| [user-guide-purchase-requests.md](./user-guide-purchase-requests.md) | Permintaan Pembelian |
| [user-guide-purchase-orders.md](./user-guide-purchase-orders.md) | Pesanan Pembelian |
| [user-guide-purchase-rfqs.md](./user-guide-purchase-rfqs.md) | RFQ Pembelian & Perbandingan Penawaran |
| [user-guide-blanket-agreements.md](./user-guide-blanket-agreements.md) | Perjanjian Pembelian Blanket & Kontrak Pemasok |
| [user-guide-goods-receipts.md](./user-guide-goods-receipts.md) | Penerimaan Barang |
| [user-guide-supplier-returns.md](./user-guide-supplier-returns.md) | Retur Pemasok |
| [user-guide-stock-monitor.md](./user-guide-stock-monitor.md) | Pemantauan Stok |
| [user-guide-demand-forecast.md](./user-guide-demand-forecast.md) | Peramalan Permintaan & Saran Reorder |
| [user-guide-stock-movements.md](./user-guide-stock-movements.md) | Mutasi Stok |
| [user-guide-stock-adjustments.md](./user-guide-stock-adjustments.md) | Penyesuaian Stok |
| [user-guide-stock-transfers.md](./user-guide-stock-transfers.md) | Transfer Stok |
| [user-guide-inventory-stocktakes.md](./user-guide-inventory-stocktakes.md) | Stock Opname Persediaan |
| [user-guide-wms-advanced.md](./user-guide-wms-advanced.md) | WMS Lanjutan (Lot, Titik Pemesanan Ulang, Biaya Tambahan) |
| [user-guide-wms-locations-waves.md](./user-guide-wms-locations-waves.md) | WMS Lokasi Gudang, Wave Picking, dan Pemindai Seluler |
| [user-guide-wms-rf-offline.md](./user-guide-wms-rf-offline.md) | Pemindai RF WMS dan Outbox Offline |
| [user-guide-inventory-purchase-asset-reports.md](./user-guide-inventory-purchase-asset-reports.md) | Laporan Persediaan, Pembelian & Aset |
| [user-guide-manufacturing-mrp.md](./user-guide-manufacturing-mrp.md) | Manufaktur, Perintah Produksi, dan Perencana MRP |
| [user-guide-advanced-manufacturing.md](./user-guide-advanced-manufacturing.md) | Manufaktur Lanjutan (Work Center, Routing, CRP, QC, Subkontrak, Varians Biaya) |
| [user-guide-finite-crp.md](./user-guide-finite-crp.md) | Penjadwalan Kapasitas Terbatas (Finite CRP) |
| [user-guide-plm-eco.md](./user-guide-plm-eco.md) | Perubahan Rekayasa BOM (PLM Engineering Change Orders) |
| [user-guide-mes.md](./user-guide-mes.md) | Shop-Floor Tablet MES (Aksi 1-Tap, Output/Scrap WIP, Scan Lot GS1-128) |

### Aset & Kendaraan

| Panduan | Topik |
|---------|-------|
| [user-guide-assets.md](./user-guide-assets.md) | Aset |
| [user-guide-asset-categories.md](./user-guide-asset-categories.md) | Kategori Aset |
| [user-guide-asset-models.md](./user-guide-asset-models.md) | Model Aset |
| [user-guide-asset-locations.md](./user-guide-asset-locations.md) | Lokasi Aset |
| [user-guide-asset-movements.md](./user-guide-asset-movements.md) | Mutasi Aset |
| [user-guide-asset-maintenances.md](./user-guide-asset-maintenances.md) | Pemeliharaan Aset |
| [user-guide-asset-maintenance-schedules.md](./user-guide-asset-maintenance-schedules.md) | Jadwal Pemeliharaan Aset Preventif |
| [user-guide-asset-stocktakes.md](./user-guide-asset-stocktakes.md) | Stock Opname Aset |
| [user-guide-asset-dashboard.md](./user-guide-asset-dashboard.md) | Dasbor Aset |
| [user-guide-depreciation-run.md](./user-guide-depreciation-run.md) | Penyusutan Aset |
| [user-guide-vehicle-loans.md](./user-guide-vehicle-loans.md) | Peminjaman Kendaraan |

### SDM & Proyek

| Panduan | Topik |
|---------|-------|
| [user-guide-hrm-payroll.md](./user-guide-hrm-payroll.md) | SDM & Penggajian (HRM & Payroll) dan Portal Karyawan (ESS) |
| [user-guide-hrm-talent.md](./user-guide-hrm-talent.md) | SDM Talent & Absensi Biometrik (Rekrutmen, KPI/Appraisal, Shift, Biometrik) |
| [user-guide-projects-psa.md](./user-guide-projects-psa.md) | Proyek & PSA (Timesheet, Penagihan, dan Pengakuan Pendapatan) |

## Deployment

| Doc | Role |
|-----|------|
| [deployment.md](./deployment.md) | Stack produksi Docker Swarm: app/queue/scheduler, upgrade, verifikasi |

## Operasional

| Doc | Role |
|-----|------|
| [operations/scale-50m-architecture.md](./operations/scale-50m-architecture.md) | Arsitektur skala 50 juta baris GL & mutasi stok: indeks covering, rollup multi-buku, cursor keyset 3-tuple, tuning MariaDB, `erp:scale-benchmark` |
| [operations/opentelemetry-observability.md](./operations/opentelemetry-observability.md) | Observability OpenTelemetry OTLP/HTTP JSON opsional: variabel `.env`, proteksi SSRF, redaksi, `/api/telemetry-status`, setup collector |
| [operations/on-premise-production-install.md](./operations/on-premise-production-install.md) | Instalasi produksi on-premise greenfield: Docker Compose turnkey 2-node Octane HA, nginx, MariaDB 11.4, Valkey, MinIO, `.env.production.example`, installer non-seed, drill backup/restore terenkripsi, bootstrap kesiapan hari pertama, dan verifikasi empiris greenfield (`12/12` `erp:doctor --strict`, `users=0`, nginx loopback-only, drill `--encrypt` PASS) |
| [operations/on-premise-upgrade-rollback.md](./operations/on-premise-upgrade-rollback.md) | Runbook upgrade rolling dan rollback image aplikasi on-premise via `scripts/ops/upgrade-onprem.sh` (backup-first, rolling `app-1`/`app-2` + 2× `nginx -s reload`, heartbeat, `erp:doctor --strict`, persistensi `APP_IMAGE` atomik; tanpa `optimize:clear`) |
| [operations/pilot-go-live-checklist.md](./operations/pilot-go-live-checklist.md) | Checklist pilot go-live on-premise `v3.11.0`: pra-instalasi & rahasia, instalasi stack + `PermissionSeeder`/`MenuSeeder`/`PermissionPresetSeeder`, uji SMTP, dua pemegang izin reset 2FA, bootstrap perusahaan `erp:bootstrap-company`, cutover data (paket ZIP, referensi cabang/gudang, baris ilustrasi), upgrade rolling, webhook kesehatan & kegagalan backup opsional, dan verifikasi |
| [operations/octane-ha-benchmark-2026-12-19.md](./operations/octane-ha-benchmark-2026-12-19.md) | Laporan benchmark empiris 2-node Octane HA (`k6` smoke/soak/GL scale read): throughput, latency p95/p99, distribusi round-robin, memori Swoole; bagian 6 memuat re-benchmark `v3.1.1` pasca-optimasi `/api/me` & `ETag` `/api/locale/translations` (`v3.1.0 -> v3.1.1` payload/latency deltas, `304` parity) |
| [operations/dependency-audit-notes.md](./operations/dependency-audit-notes.md) | Catatan audit dependensi Composer & npm: perbaikan `spomky-labs/cbor-php` `3.5.0 → 3.5.2`, patch npm aman `minimatch`/`brace-expansion`/`tar` (`npm audit` `12 → 8`, `--omit=dev` `6 → 2`), rantai `domutils` dev-only via `@capacitor/assets@4.0.0`, dan catatan PR rilis tanpa auto-merge |

## Audit

| Doc | Role |
|-----|------|
| [audit/v2.3-v3.0-security-review-2026-12-19.md](./audit/v2.3-v3.0-security-review-2026-12-19.md) | Audit keamanan & integritas `v2.2.0..v3.0.0` (`299` file backend, `23/23` temuan ditutup di `v3.0.1`) + verifikasi `composer audit`, `npm audit`, `erp:scale-benchmark` |
| [audit/track-6c-security-review-2026-12-15.md](./audit/track-6c-security-review-2026-12-15.md) | Audit keamanan Track 6C (CRM omnichannel, Field Sales GPS, Marketplace) |

## CI

| Doc | Role |
|-----|------|
| [ci/affected-tests-evaluation.md](./ci/affected-tests-evaluation.md) | Evaluasi seleksi tes terdampak |
| [ci/tiered-gates.md](./ci/tiered-gates.md) | Gerbang CI bertingkat |

## Mobile

| Doc | Role |
|-----|------|
| [mobile-multi-company-build.md](./mobile-multi-company-build.md) | Build per perusahaan, distribusi APK privat, & pembuatan APK Android |
| [mobile-e2e.md](./mobile-e2e.md) | Prasyarat & langkah E2E Android emulator (Capacitor) |
| [capacitor-mobile-implementation-plan.md](./capacitor-mobile-implementation-plan.md) | Rencana implementasi Capacitor |

## Social login

| Doc | Role |
|-----|------|
| [social-login-design.md](./social-login-design.md) | Desain social login |
| [social-login-deployment.md](./social-login-deployment.md) | Langkah deployment social login |

## Dashboards (do not confuse)

| Surface | Route | Guide |
|---------|-------|-------|
| Home / main | `/dashboard` | [user-guide-dashboard.md](./user-guide-dashboard.md) — entity totals only |
| Financial | `/financial-dashboard` | [user-guide-financial-dashboard.md](./user-guide-financial-dashboard.md) — KPI / YoY |
| Aging AR/AP | `/aging-dashboard` | [user-guide-aging-dashboard.md](./user-guide-aging-dashboard.md) |
| Asset | `/asset-dashboard` | [user-guide-asset-dashboard.md](./user-guide-asset-dashboard.md) |
| Pipeline | `/pipeline-dashboard` | [user-guide-pipeline-dashboard.md](./user-guide-pipeline-dashboard.md) |

## Design docs

| Doc | Status |
|-----|--------|
| [budget-management-design.md](./budget-management-design.md) | **Implemented** (2026-06-22); Pest OK; E2E #72 (CRUD) + #75 (variance report) |
| [vehicle-loan-design.md](./vehicle-loan-design.md) | **Implemented** — modul `vehicle-loans` (lihat #568, #569) |
| [profit-loss-by-department-design.md](./profit-loss-by-department-design.md) | Fase 1–2 merged (PR #546, #549); fase 3 pivot per departemen **implemented** (#114) |
| [visual-audit-plan.md](./visual-audit-plan.md) | **In progress** — wave berjalan, lihat [visual-audit/FINDINGS.md](./visual-audit/FINDINGS.md) & [BACKLOG.md](./visual-audit/BACKLOG.md) |
| [database/\*_design.md](./database/) | Module design specs (see IMPLEMENTATION_STATUS) |

## Catatan upgrade

| Doc | Role |
|-----|------|
| [upgrade/v3.10.3-to-v3.11.0.md](./upgrade/v3.10.3-to-v3.11.0.md) | Panduan upgrade on-premise `v3.10.3 → v3.11.0` (`7` migrasi aditif — `429` → `436`, `9` tabel baru, `11` izin baru, `1` menu baru, `1` panduan baru, tanpa seeder wajib; dokumen berulang AR/AP, pengisian ulang draf PR/RFQ dari peramalan permintaan opt-in, revisi anggaran & peringatan ambang 80/90/100%, aturan routing & eskalasi SLA tiket dukungan; mini-audit P1/P2/P3 ditutup; build APK `versionCode 39`, verifikasi, rollback image `v3.10.3` aman) |
| [upgrade/v3.10.2-to-v3.10.3.md](./upgrade/v3.10.2-to-v3.10.3.md) | Panduan upgrade on-premise `v3.10.2 → v3.10.3` (`0` migrasi — `429` tetap tanpa seeder wajib; `47` label aksesibel `AsyncSelect` di `28` berkas + `8` invalidasi hapus ter-scope, pewarisan snapshot aturan pajak PO pada tagihan portal vendor, patch advisory npm aman (`npm audit` 12 → 8; `--omit=dev` 6 → 2) + refresh shard Pest (`1.333` kelas, stddev 0,03 dtk), serta `4` alur E2E UI mendalam Wave 1–4 (9 lulus / 0 gagal / 0 flaky) + perbaikan snapshot DPP PO UI dan UI tiket dukungan portal/kupon promosi; build APK `versionCode 38`, verifikasi, rollback image `v3.10.2` aman) |
| [upgrade/v3.10.1-to-v3.10.2.md](./upgrade/v3.10.1-to-v3.10.2.md) | Panduan upgrade on-premise `v3.10.1 → v3.10.2` (`0` migrasi — `429` tetap tanpa seeder wajib; patch kualitas & performa: `spomky-labs/cbor-php` `3.5.0 → 3.5.2` + `composer audit` 0 advisory, 4 smoke E2E baru + 3 perbaikan UI, integration test go-live 2026→2027 + perbaikan `tax_rule_id` konversi SO → Faktur Pelanggan, dan top-N `UNION` daftar tautan antar perusahaan hingga 15,7× lebih cepat; build APK `versionCode 37`, verifikasi, rollback image `v3.10.1` aman) |
| [upgrade/v3.10.0-to-v3.10.1.md](./upgrade/v3.10.0-to-v3.10.1.md) | Panduan upgrade on-premise `v3.10.0 → v3.10.1` (`0` migrasi — `429` tetap tanpa seeder wajib; refresh manifest 7 shard E2E, hardening sisa audit Wave 5 (query batching; penolakan `customers.code` duplikat di External API v1, status sumber mirror antar perusahaan, 404 cabang `SupplierReturnNotaRetur`), smoke E2E Wave 2–4 + 2 perbaikan UI `blanket-agreements`, cache `Setting::getManyCached()` berversi (`app.shared_settings_version`) + stabilisasi `page-help` E2E; build APK `versionCode 36`, verifikasi, rollback image `v3.10.0` aman) |
| [upgrade/v3.9.9-to-v3.10.0.md](./upgrade/v3.9.9-to-v3.10.0.md) | Panduan upgrade on-premise `v3.9.9 → v3.10.0` (`31` migrasi aditif — `398` → `429`, `23` tabel baru, `34` izin baru, `10` menu baru, tanpa seeder wajib; PSAK 118/MPM, varian produk & satuan alternatif, RFQ/blanket/promosi/backorder per perusahaan, register UU PDP, tiket dukungan, jadwal pemeliharaan aset, peramalan permintaan, kontrol anggaran opt-in, dokumen antar perusahaan opt-in, External API v1 tulis, server MCP read-only opt-in; build APK `versionCode 35`, verifikasi, rollback image `v3.9.9` aman) |
| [upgrade/v3.9.8-to-v3.9.9.md](./upgrade/v3.9.8-to-v3.9.9.md) | Panduan upgrade on-premise `v3.9.8 → v3.9.9` (`0` migrasi — `398` tetap tanpa seeder wajib; perbaikan saldo awal lintas tahun fiskal di laporan keuangan (angka laporan dapat berubah), tampilan modul keuangan yang seragam, serta tata letak desktop `/assistant` dan `/mes`; build APK `versionCode 34`, verifikasi, rollback image `v3.9.8` aman tetapi laporan kembali memakai perhitungan lama) |
| [upgrade/v3.9.7-to-v3.9.8.md](./upgrade/v3.9.7-to-v3.9.8.md) | Panduan upgrade on-premise `v3.9.7 → v3.9.8` (`0` migrasi — `398` tetap tanpa seeder wajib; penutupan `9` advisory keamanan pada `5` paket PHP (validasi email, pembuat PDF, Markdown, tanggal, utilitas), tab Jadwal dan Jurnal `/leases` yang nyaman dibaca di ponsel, serta pembaruan pustaka npm dan Capacitor 8.7.2; build APK `versionCode 33`, verifikasi, rollback image `v3.9.7` aman tetapi membuka kembali celah) |
| [upgrade/v3.9.6-to-v3.9.7.md](./upgrade/v3.9.6-to-v3.9.7.md) | Panduan upgrade on-premise `v3.9.6 → v3.9.7` (`0` migrasi — `398` tetap tanpa seeder wajib; pesan kegagalan Asisten AI sesuai penyebab dengan tautan panduan cadangan, kotak pesan Asisten baru (Enter membuat baris baru di ponsel), kartu ponsel untuk Piutang/Utang Belum Lunas dan Mutasi Pelanggan, serta header `Hari Lewat Jatuh Tempo`; build APK `versionCode 32`, verifikasi, rollback image `v3.9.6` aman) |
| [upgrade/v3.9.5-to-v3.9.6.md](./upgrade/v3.9.5-to-v3.9.6.md) | Panduan upgrade on-premise `v3.9.5 → v3.9.6` (`0` migrasi — `398` tetap tanpa seeder wajib; laporan `ar_aging` sekitar 35,0% lebih cepat dengan menggabungkan `COUNT` paginator & `SUM` ringkasan dalam satu agregat dan body JSON identik byte-per-byte; harness `assistant:eval` memperoleh `expected_arg_tokens`, fixture partner/PO, `forbidden_tool_args` & `forbidden_phrases` dengan hasil LLM 3/3 lulus 34/34 pada model pin; prompt chat & bundel UI tidak berubah sehingga APK `29`/`30` tetap dipakai, `versionCode` repo `31`, verifikasi, rollback image `v3.9.5` aman) |
| [upgrade/v3.9.4-to-v3.9.5.md](./upgrade/v3.9.4-to-v3.9.5.md) | Panduan upgrade on-premise `v3.9.4 → v3.9.5` (`0` migrasi — `398` tetap tanpa seeder wajib; snapshot stok ~20× lebih cepat, arus kas & dasbor keuangan lebih cepat dengan JSON identik, `assistant:eval` memisahkan `security_violations` dari `refusal_accuracy` + `answer_excerpt`, prompt chat & bundel UI tidak berubah sehingga APK `29` tetap dipakai, `versionCode` repo `30`, verifikasi, rollback image `v3.9.4` aman) |
| [upgrade/v3.9.3-to-v3.9.4.md](./upgrade/v3.9.3-to-v3.9.4.md) | Panduan upgrade on-premise `v3.9.3 → v3.9.4` (`0` migrasi — `398` tetap tanpa seeder wajib; UI mobile laporan/CRM inbox/MES/pagination/kendaraan/panduan lebih rapi, QR deep link null-safe dan peringatan localhost, notifikasi persetujuan id/en, tombol Tanya AI di bantuan `?` dan grounding `page_context` di worker Asisten (`--with-assistant`), panel Metrik Sumber Daya admin, harness `assistant:eval` lebih adil, build APK `versionCode 29`, verifikasi, rollback image `v3.9.3` aman) |
| [upgrade/v3.9.2-to-v3.9.3.md](./upgrade/v3.9.2-to-v3.9.3.md) | Panduan upgrade on-premise `v3.9.2 → v3.9.3` (`0` migrasi — `398` tetap tanpa seeder wajib; fix crash native push Android tanpa Firebase, lonceng inbox kembali tampil di header aktif dan memuat isi dropdown, label lonceng terjemahan id/en, navigasi push dibatasi path internal, build APK `versionCode 28`, verifikasi, rollback image `v3.9.2` aman) |
| [upgrade/v3.9.1-to-v3.9.2.md](./upgrade/v3.9.1-to-v3.9.2.md) | Panduan upgrade on-premise `v3.9.1 → v3.9.2` (`0` migrasi — `398` tetap tanpa seeder wajib; dashboard berdasarkan izin, mobile 4 laporan keuangan, mobile `/assistant` dan perbaikan auto-scroll, performa cash-flow/keyset GL/stock-monitor/aging, isolasi sisi tool aging Asisten, build APK `versionCode 27`, verifikasi, rollback image `v3.9.1` aman) |
| [upgrade/v3.9-to-v3.9.1.md](./upgrade/v3.9-to-v3.9.1.md) | Panduan upgrade on-premise `v3.9.0 → v3.9.1` (`1` migrasi aditif setting-only `397` → `398` tanpa seeder wajib; cek `assistant_supports_tools` wajib untuk mode `llm`, diagnostik `pre-upgrade-check.sh`, upgrade dengan `--with-assistant`, fallback compose worker `assistant`, keamanan URL/privasi LLM, perbaikan prefill & selector, verifikasi, rollback image `v3.9.0`) |
| [upgrade/v3.8-to-v3.9.md](./upgrade/v3.8-to-v3.9.md) | Panduan upgrade on-premise `v3.8.0 → v3.9.0` (`6` migrasi aditif; 4 izin dibuat oleh migrasi tanpa seeder izin wajib; `MenuSeeder` dan `PermissionPresetSeeder` opsional; pemberian `customer_down_payment`/`create`/`edit`/`delete` ke karyawan, akun `21320` & setting, email persetujuan tunggal wajib cek SMTP Pengaturan, perubahan saldo/aging AR, pencabutan token kata sandi, rollback image dan batasannya) |
| [upgrade/v3.7-to-v3.8.md](./upgrade/v3.7-to-v3.8.md) | Panduan upgrade on-premise `v3.7.1 → v3.8.0` (`3` migrasi aditif, tanpa seeder wajib; daftar akun ber-2FA sebelum upgrade, langkah kedua login untuk klien API dan Android, SMTP Pengaturan untuk email notifikasi, akses anonim bucket privat, pemberian `user.reset_two_factor` dan reset darurat dari server, rollback image) |
| [upgrade/v3.7-to-v3.7.1.md](./upgrade/v3.7-to-v3.7.1.md) | Panduan upgrade on-premise `v3.7.0 → v3.7.1` (tanpa migrasi, `388` tetap; ganti pengirim `no-reply@example.com`, salin log lama sebelum volume `app_logs` dipakai, `LOG_STACK=daily`, `address` wajib di API pelanggan, scheduler berhenti bersih, rollback image) |
| [upgrade/v3.6-to-v3.7.md](./upgrade/v3.6-to-v3.7.md) | Panduan upgrade on-premise `v3.6.0 → v3.7.0` (`1` migrasi aditif, `PermissionPresetSeeder` wajib untuk enam paket izin bawaan, izin tanpa pemegang dan batas pemberian izin, SMTP & logo untuk dokumen PDF/email, nota kredit retur sebelum menagih pengiriman berikutnya, audit data hanya-baca, rollback) |
| [upgrade/v3.5-to-v3.6.md](./upgrade/v3.5-to-v3.6.md) | Panduan upgrade on-premise `v3.5.0 → v3.6.0` (**bukan drop-in**: `14` migrasi aditif, izin `view_all_branches` untuk staf pusat sebelum upgrade, `PermissionSeeder` untuk label `PSAK 116`, empat audit data hanya-baca, persetujuan U6 ulang enam templat XML Coretax, grup PPN kasir nonaktif, batasan rollback) |
| [upgrade/v3.4-to-v3.5.md](./upgrade/v3.4-to-v3.5.md) | Panduan upgrade on-premise `v3.4.0 → v3.5.0` (drop-in dari `v3.4.0`: `0` migrasi baru, `373` migrasi tetap, `0` izin/menu/route baru, `0` perubahan `.env` wajib, `plist 5.0.1` & `league/commonmark 2.11.1`, `MonthEndCloseReadinessTool`, validasi pra-unggah migrasi data, perbaikan audit visual, right-sizing shard CI `10`/`7`; verifikasi, rollback) |
| [upgrade/v3.3-to-v3.4.md](./upgrade/v3.3-to-v3.4.md) | Panduan upgrade on-premise `v3.3.0 → v3.4.0` (drop-in dari `v3.3.0`: `0` migrasi baru, `373` migrasi tetap, `0` izin/menu/route baru, `0` perubahan `.env` wajib, `phpseclib 4.0.5`, webhook kegagalan backup `system_health.backup.failed`, kebersihan kontainer, percepatan CI/test; verifikasi, rollback) |
| [upgrade/v3.2-to-v3.3.md](./upgrade/v3.2-to-v3.3.md) | Panduan upgrade on-premise `v3.2.1 → v3.3.0` (drop-in dari `v3.2.1`/`v3.2.0`: `0` migrasi baru, `373` migrasi tetap, `0` izin/menu baru, `0` perubahan `.env` wajib, `+2` endpoint cutover/referensi; cutover UX v2 + paket ZIP, webhook kesehatan HTTPS eksternal opsional, `SPLIT-BRAIN WARNING` upgrade akurat, verifikasi, rollback) |
| [upgrade/v3.1-to-v3.2.md](./upgrade/v3.1-to-v3.2.md) | Panduan upgrade on-premise `v3.1.1 → v3.2.0` (drop-in dari `v3.1.1`/`v3.1.0`: `0` migrasi baru, `373` migrasi tetap, `0` izin/menu baru, `0` perubahan `.env` wajib, `+1` endpoint templat cutover; upgrade rolling `upgrade-onprem.sh` dengan 2× `nginx -s reload` dan tanpa `optimize:clear`; verifikasi, rollback) |
| [upgrade/v3.0-to-v3.1.md](./upgrade/v3.0-to-v3.1.md) | Panduan upgrade on-premise `v3.0.1 → v3.1.0` (drop-in: `0` migrasi baru dari `v3.0.1`; `+1` migrasi aditif dari `v3.0.0`; `0` izin baru; `0` perubahan `.env` wajib; rebuild aset untuk Go-Live Readiness, CoreTax XSD, Integrator Pack; verifikasi `erp:doctor --strict`; rollback) |
| [upgrade/v2.4-to-v3.0.md](./upgrade/v2.4-to-v3.0.md) | Panduan upgrade on-premise `v2.4.0 → v3.0.0` (15 migrasi aditif, 14 tabel baru, akun COA sewa `12500`/`12510`/`22500`, 32 izin & 6 menu baru, env OpenTelemetry opsional fail-closed, `erp:scale-benchmark`, verifikasi, rollback) |
| [upgrade/v2.3-to-v2.4.md](./upgrade/v2.3-to-v2.4.md) | Panduan upgrade on-premise `v2.3.0 → v2.4.0` (7 migrasi aditif, 8 tabel baru, purpose OCR privat `supplier_bill_ocr_document`, env OCR opsional fail-closed, 13 izin & 2 menu baru, scheduler anomaly guard & pivot terjadwal, verifikasi, rollback) |
| [upgrade/v2.2-to-v2.3.md](./upgrade/v2.2-to-v2.3.md) | Panduan upgrade on-premise `v2.2.0 → v2.3.0` (16 migrasi aditif termasuk pelebaran `stock_movements.movement_type`, akun COA `39900`/`11150`/`21170`, SNAP BI/e-Meterai opsional fail-closed, scoped API key & OpenAPI 3.1, verifikasi, rollback) |
| [upgrade/v2.1.1-to-v2.2.md](./upgrade/v2.1.1-to-v2.2.md) | Panduan upgrade on-premise `v2.1.1 → v2.2.0` (rebuild aset IBM Plex/UI, dependensi & patch keamanan, sinkronisasi MenuSeeder, verifikasi, rollback; tanpa migrasi baru; catatan jembatan dari `v2.1.0`) |
| [upgrade/v2.1.0-to-v2.1.1.md](./upgrade/v2.1.0-to-v2.1.1.md) | Panduan upgrade on-premise `v2.1.0 → v2.1.1` (patch keamanan audit Track 6C, dependensi, verifikasi, rollback; tanpa migrasi baru) |
| [upgrade/v2.0-to-v2.1.md](./upgrade/v2.0-to-v2.1.md) | Panduan upgrade on-premise `v2.0.0 → v2.1.0` (migrasi aditif Track 6C CRM omnichannel, Field Sales GPS, Marketplace, verifikasi, rollback) |
| [upgrade/v1.10-to-v2.0.md](./upgrade/v1.10-to-v2.0.md) | Panduan upgrade on-premise `v1.10.0 → v2.0.0` (migrasi aditif Track 6A, verifikasi, rollback) |
| [upgrade/v1.9-to-v1.10.md](./upgrade/v1.9-to-v1.10.md) | Panduan upgrade on-premise `v1.9.0 → v1.10.0` (Track 6D HRM) |
| [upgrade/v1.8-to-v1.9.md](./upgrade/v1.8-to-v1.9.md) | Panduan upgrade on-premise `v1.8.0 → v1.9.0` (backup, migrasi, backfill ULID, seeder, verifikasi, rollback) |
| [upgrade-aging-as-of-journal-discount.md](./upgrade-aging-as-of-journal-discount.md) | Aging as-of, jurnal, dan diskon |
| [upgrade-asset-disposal-journal.md](./upgrade-asset-disposal-journal.md) | Jurnal pelepasan aset |
| [upgrade-branch-scoped-lists.md](./upgrade-branch-scoped-lists.md) | Delapan daftar mengikuti cabang pengguna; beri `view_all_branches` kepada staf pusat sebelum upgrade |
| [upgrade-group-account-posting.md](./upgrade-group-account-posting.md) | Posting akun grup |
| [upgrade-inventory-average-cost-in-transit.md](./upgrade-inventory-average-cost-in-transit.md) | Average cost & barang dalam perjalanan |
| [upgrade-journal-failure-rollback.md](./upgrade-journal-failure-rollback.md) | Rollback kegagalan jurnal |
| [upgrade-period-lock.md](./upgrade-period-lock.md) | Kunci periode |
| [upgrade-permission-route-alignment.md](./upgrade-permission-route-alignment.md) | Keselarasan permission & route |
| [upgrade-posted-document-cancellation.md](./upgrade-posted-document-cancellation.md) | Pembatalan dokumen terposting |
| [upgrade-purchasing-stock-integrity.md](./upgrade-purchasing-stock-integrity.md) | Integritas stok pembelian |
| [upgrade-report-config-account-codes.md](./upgrade-report-config-account-codes.md) | Upgrade aman konfigurasi |

## Archive

- [archive/](./archive/) — historical refactor, SPA migration, Sonar progress archive

## Handoff (repo root) — deprecated

Koordinasi aktif sejak 2026-11-17 berada di **https://github.com/gmedia/erp/issues** (label `status:*`, komentar `<!-- claim -->` / `<!-- checkpoint -->`). Berkas handoff berbasis berkas di root repositori **sudah deprecated** dan hanya arsip historis (jangan dijadikan acuan status aktif):

- `task.md` — handoff sesi lama (deprecated)
- `task.changelog.md` — changelog produk
- `task.handoff-archive.md` — arsip handoff E2E

Rute API dipisah per modul: setiap modul punya berkas sendiri di `routes/api/{module-slug}.php` (`162` berkas). Sejak #1487, `routes/api.php` memuat berkas-berkas tersebut secara otomatis dan terurut di dalam grup `auth:sanctum` (kecuali berkas publik/khusus yang tetap di-`require` eksplisit); berkas baru di `routes/api/*.php` otomatis terdaftar tanpa menambah `require` manual.
