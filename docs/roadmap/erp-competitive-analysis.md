# Analisis Kompetitif ERP & Kepatuhan Regulasi Indonesia

> **Edisi:** `v2.4.0` — baseline empiris `main @ fd92e64a` (`2026-12-18`, rilis `v2.4.0`)
>
> **Baseline historis pembanding:** `v2.3.0` (`main @ 7e62bbc3`, 2026-12-17), `v2.2.0` (`main @ 7d2b9caf`, 2026-12-17), `v1.9.0` (`main @ 71324628`, 2026-12-13), snapshot pascabiruprint `main @ b7dedd6e` (2026-12-11), `v1.8.0` (`6c6c7993`), dan `v1.4.0` (`a57cc6bc`)
>
> **Periode Referensi Benchmark Industri:** `2025–2026`
>
> **Catatan Metodologi:** Seluruh angka dan kapabilitas internal ERP ini dihitung langsung dari repositori pada `main @ fd92e64a`; metode hitung dicantumkan pada §1.1. Penilaian komparatif, harga, kapabilitas rilis 2025–2026, dan skor lima produk kompetitor ditandai `[inferred]` sebagai estimasi dari dokumentasi publik vendor/mitra (tanpa akses lisensi tertutup masing-masing vendor). Skor ERP ini bersandar pada bukti repo; skor pembanding seluruhnya `[inferred]`.
>
> **Konteks edisi ini:** Edisi `v1.8.0` mencatat celah `G1–G6` (portal/ekosistem, WMS dalam, mobile offline/iOS, HA & sertifikasi, low-code/BI, vertikal lanjutan). Sejak itu proyek menuntaskan Track `5A`–`5D`, `6A`–`6D` (termasuk POS, CRM omnichannel, Field Sales GPS, Marketplace, HRM Talent & Biometrik), pengerasan keamanan `v2.1.1`, audit visual `18/18` rute desktop+mobile light/dark pada `v2.2.0`, Wave 1–2 `v2.3.0`: Guided Cutover (`G8`), Kontrabon/Giro Mundur/SNAP BI/e-Meterai/ATP Buffer (`G9`), Offline RF Scanner + Scoped API Keys + OpenAPI 3.1 (`G12` Wave 1), serta Track 8A–8B `v2.4.0`: On-Premise AI OCR, 3-Way Match & Anomaly Guard (`G11`), Visual BPA Rules, Scheduled Pivot BI & Custom Fields v2 (`G10`). Seluruh `G1–G6`, `G8`/`G9`/`G12` Wave 1, serta `G10`/`G11` kini tertutup; sisa celah bergeser ke `G7` (multi-book), sisa `G8` (skala/OTel/ITGC), dan sisa `G12` (MES/CRP/PLM) pada `v3.0.0` yang menjadi dasar [v2.3-v3.0-roadmap.md](./v2.3-v3.0-roadmap.md).

---

## 1. Ringkasan Eksekutif & Inventaris Empiris `v2.4.0`

ERP ini adalah sistem manajemen sumber daya perusahaan berbasis **Laravel 12 / PHP 8.4, MariaDB, Valkey, MinIO, React 19 + TypeScript + shadcn-ui, serta Capacitor Mobile (Android-first)** yang dirancang untuk operasi **on-premise / self-hosted, multi-cabang, dan multi-perusahaan**. Pada `v2.4.0`, sistem telah menutup seluruh celah komersial dan regulasi `P0`/`P1`/`P2` edisi `v1.4.0`, menyelesaikan seluruh roadmap Phase 1–4 (`92/92` PR) dan Track pasca-`v1.8.0`, serta mengirim Track 8A/8B yang menutup celah knock-out otomasi/AI on-premise dan ekstensibilitas low-code. Fokus `v2.4.0` adalah **otomasi cerdas ramah privasi & perluasan platform**: On-Premise AI OCR faktur pemasok, 3-Way Match PO–GR–Bill dengan override SoD, Proactive Financial Anomaly Guard deterministik, Visual BPA Rules aman-Octane, Scheduled Pivot BI, dan Custom Fields v2 untuk 15 entitas.

### 1.1 Metrik Empiris Kodebase (Terverifikasi di Repo)

| Komponen Artefak | Metode Hitung | `v1.4.0` | `v1.8.0` | `v1.9.0` (`71324628`) | `v2.3.0` (`7e62bbc3`) | **`v2.4.0` (`fd92e64a`)** | Delta vs `v1.8.0` |
|---|---|---:|---:|---:|---:|---:|---:|
| Berkas Rute API | `find routes/api -name '*.php'` (auto-glob `routes/api.php`) | 74 | 113 | 127 | 146 | **150** | **+37** |
| Controller | `find app/Http/Controllers -name '*.php'` | 122 | 208 | ~245 | 292 | **295** | **+87** |
| Model Eloquent (tingkat atas / total) | `find app/Models` (`-maxdepth 1` / rekursif) | 109 | 187 | 225 / 236 | 266 / 277 | **274 / 285** | **+98** |
| Kelas Model Publik Ber-ULID | `rg -l 'HasPublicUlid' app/Models` *(200 berkas termasuk trait)* | 5 | 73 | 157 | 191 | **199** | **+126** |
| Migrasi Database | `find database/migrations -name '*.php'` | 157 | 242 | 305 | 350 | **357** | **+115** |
| Seeder Demo & Master | `find database/seeders -name '*.php'` | 46 | 81 | 88 | 106 | **116** | **+35** |
| Entri Menu Navigasi & Permission | `MenuSeeder` + drop-in (`0 missing` ikon) / `PermissionSeeder` | 107 / — | 158 / — | 175 / — | 199 / 590 | **201 / 603** | **+43 menu** |
| Halaman Frontend React (`.tsx`) | `find resources/js/pages -name '*.tsx'` | 114 | 159 | ~176 | 216 | **218** | **+59** |
| Panduan Pengguna (`user-guide-*.md`) | `find docs -name 'user-guide-*.md'` | 62 | 74 | 80 | 89 | **91** | **+17** |
| Layanan & Tool Asisten AI On-Premise | `app/Services/Assistant` / RBAC Tools | 55 / 11 | 72 / 24 | 73 / 25 | 73 / 25 | **73 / 25** | **+1 tool** |
| Kelas Uji Otomatis Pest (`*Test.php`) | `find tests/Feature tests/Unit -name '*Test.php'` (`12` shard CI) | ~850 | 967 | 1.039 | 1.118 | **1.128** | **+161** |
| Spec Playwright Web E2E | `find tests/e2e -name '*.spec.ts'` *(326 aktif CI; 157 dir aktif dari 158; `10` shard)* | 258 | 294 | ~305 | 321 aktif / 323 total | **326 aktif / 328 total** | **+32 aktif** |

**Catatan metode:**

- `HasPublicUlid`: `rg -l 'HasPublicUlid' app/Models` menghasilkan **200 berkas** karena ikut menghitung berkas trait `app/Models/Concerns/HasPublicUlid.php`; kelas model yang benar-benar memakai trait berjumlah **199**. Seluruh 52 model legacy ber-route API sudah dimigrasikan pada Track `5A` dan dijaga audit otomatis.
- **Menu & permission:** `201` node menu dihitung dari seluruh node `name` pada `MenuSeeder` + drop-in `database/seeders/menus/*.php` (termasuk `child` rekursif; `7` berkas drop-in pada `v2.4.0`) dan `603` baris `permissions` pada database hasil seed (`PermissionSeeder` + `11` drop-in `database/seeders/permissions/*.php`, termasuk `portal.php`).
- **E2E:** `326` spec aktif CI tersebar pada `158` direktori tingkat pertama; CI mengecualikan `visual-audit` (`.github/ci/e2e-excluded.txt`) sehingga ada `157` direktori aktif, ditambah `328` berkas `*.spec.ts` total (termasuk `1` spec top-level `debug-table.spec.ts` di luar direktori CI). Sejak `v2.2.0`, E2E dipecah menjadi `10` shard **time-balanced** berbasis `tests/.e2e/shards.json` (LPT), dan Pest menjadi `12` shard dengan `tests/.pest/shards.json` (`1.128` kelas).
- **Tabel & seed:** `288` tabel aktif (`DB::select('SHOW TABLES')` pada database hasil `migrate:fresh --seed`), `1` perusahaan default, `9` pengguna, dan `5` cabang. Sejak `v2.3.0`: `+7` migrasi, `+8` model, `+8` kelas ber-ULID, `+10` seeder, `180` factory (`+0`), `+10` berkas test, `+5` spec E2E (`+2` direktori), `+2` halaman React, `+2` panduan, `+2` menu, `+13` izin, `+8` tabel.
- Angka dihitung rekursif dengan `find`/`rg` pada `main @ fd92e64a`; untuk perbandingan lintas rilis gunakan metode yang sama pada kedua sisi.

### 1.2 Evaluasi Penutupan 6 Celah Lama (`G1–G6` dari Edisi `v1.8.0`)

| Kode | Celah Lama pada Edisi `v1.8.0` / `b7dedd6e` | Status per `2026-12-17` | Bukti Penutupan Faktual di Repo |
|---|---|---|---|
| **G1** | Portal pelanggan/vendor penuh, impor mutasi bank/auto-match, adapter PJAP | **TERTUTUP (Fondasi & Adapter Lengkap)** | Track `5B` (`v1.9.0`): `routes/api/portal.php`, rekonsiliasi & auto-match mutasi bank, batch H2H AP, adapter opsional Xendit/Duitku & PJAP + isolasi lintas-perusahaan. |
| **G2** | WMS volume tinggi (bin/rack/zone, directed putaway, wave/batch picking, scanner UI) | **TERTUTUP PENUH** | Track `5C-1` (`v1.9.0`): `routes/api/wms-*.php`, bin/zone, directed putaway, wave & batch picking, laporan okupansi bin, UI scanner mobile. |
| **G3** | Mobile offline-first & dukungan iOS | **TERTUTUP SEBAGIAN (Android Offline Aktif)** | Capacitor v8 Android + indikator sync + offline-first kunjungan sales lapangan; iOS (`T5C2-PR4..6`) sengaja ditunda oleh keputusan owner. |
| **G4** | High Availability multi-node & kesiapan ISO 27001 / DR | **TERTUTUP DI LEVEL ARSITEKTUR** | Track `5D` (`v1.9.0`): Octane Swoole HA multi-node (`6/6` shard E2E mingguan), read-replica, dual-bucket MinIO, runbook DR & pemetaan kontrol ISO/IEC 27001:2022. |
| **G5** | Ekstensibilitas low-code (Custom Fields) & Ad-hoc Pivot BI | **TERTUTUP (Cakupan Awal 9 Entitas)** | Track `6A` (`v2.0.0`): `custom_field_definitions`/`values` pada 9 entitas utama + impor/ekspor XLSX + `pivot_report_definitions` (Pivot BI builder). |
| **G6** | Vertikal lanjutan: Manufaktur mendalam, POS, CRM Omnichannel, Field Sales GPS, Marketplace, HRM Talent & Biometrik | **TERTUTUP (Inti Lengkap; Driver Live Marketplace Pluggable)** | Track `6B` (`v1.9.0`), `6D` (`v1.10.0`), `6C` (`v2.1.0` + `v2.1.1`): CRP, routing, QC, subkontrak, varians biaya; POS `/api/pos/v1` + klien Flutter offline-first `gmedia/erp-pos-client`; inbox WhatsApp/Email; GPS check-in; kerangka sinkronisasi & webhook Shopee/Tokopedia/TikTok Shop (`config/marketplace.php`, driver HTTP vendor opsional); ATS Rekrutmen, KPI/Appraisal, Shift kompleks, push log biometrik. |

### 1.3 Penutupan Celah *Knock-Out* `v2.3.0`–`v2.4.0` (`G8`, `G9`, `G10`, `G11`, `G12` Wave 1)

| Kode | Celah *Knock-Out* | Status per `v2.4.0` | Bukti Penutupan Faktual di Repo |
|---|---|---|---|
| **G8** | Guided Cutover & Opening Balance Migration Engine | **TERTUTUP — Wave 1 (`2026-12-17`)** | Track 7A (`#1598`, `#1609`, `#1612`, `#1614`, `#1616`, `#1618`): `MigrationBatch`, `MigrationStagingRow`, `MigrationBatchRecord`, `MigrationPresetRegistry` (4 preset sumber: Accurate, Mekari Jurnal, Odoo, Standard Excel/CSV; 8 jenis data), akun COA `39900` (*Saldo Awal Ekuitas / Opening Balance Equity*), dry-run `Dr=Cr` & `39900 = 0.00` per cabang, commit `Bus::batch`, two-tier rollback (`rollback` / `reverse-committed`), `/settings/data-migration` wizard, `DemoCutoverMigrationSeeder`, user guide & E2E. |
| **G9** | Kontrabon, 3-Stage Giro Mundur, Direct SNAP BI, Peruri e-Meterai & Marketplace ATP Buffer | **TERTUTUP (`2026-12-17`)** | Track 7B-1 (`#1597`, `#1608`, `#1602`, `#1611`, `#1615`, `#1617`) + Track 7B-2 (`#1626`, `#1633`, `#1627`, `#1631`, `#1628`, `#1632`): Kontrabon zero-GL (`kontrabons`/`kontrabon_items`), 3-stage `PostDatedCheck` (`received` → `deposited` → `cleared`/`bounced`/`cancelled`; jurnal tahap `received`/`cleared`/`bounced` pada akun `11150`/`21170` non-kas), `SnapBiSignatureService` RSA-SHA256/HMAC-SHA512 + `SnapBiClient` pinned HTTPS + intraday `BankStatementImport` + webhook VA publik penyelesai `PaymentIntent`, mesin e-Meterai fail-closed UU 10/2020 (`>` Rp5.000.000 IDR, `PdfStampSanitizer`, `document_stamp_journals` `STATUTORY`), `AvailableToPromiseCalculator` BCMath + `safety_buffer_qty`, UI `/finance/kontrabon`, `/finance/post-dated-checks`, `/snap-bi`, `/emeterai`, panduan & E2E. |
| **G10** | Visual BPA rules, scheduled BI, Custom Fields v2 | **TERTUTUP (`2026-12-18`)** | Track 8B (`#1643`, `#1651`, `#1638`, `#1647`, `#1657`, `#1652`, `#1665`, `#1669`): `ErpDomainEvent` pasca-commit (`app/Support/DomainEvents/ErpDomainEvent.php`), Visual BPA Rules (`bpa_rules`/`bpa_rule_executions`, `BpaConditionEvaluator`, `BpaActionExecutor`, `BpaExecutionContext`, `EvaluateBpaRulesJob`, `routes/api/bpa-rules.php`, `/bpa-rules`, 4 aksi aman, hop-depth guard, dry-run), Scheduled Pivot BI (`pivot_report_schedules`/`pivot_report_deliveries`, `DeliverScheduledPivotReportService`, `pivot-bi:dispatch-scheduled`, panel `/reports/pivot-builder`), Custom Fields v2 (15 entitas, `CustomFieldFormulaEvaluator` BCMath tanpa `eval`, field `lookup`/`calculated`, `visibility_rule`), `BranchScopeResolver` guard karyawan berhenti, panduan & E2E. |
| **G11** | AI OCR dokumen/faktur vendor, 3-way match PO-GR-Bill, anomaly guard proaktif | **TERTUTUP (`2026-12-18`)** | Track 8A (`#1639`, `#1645`, `#1649`, `#1662`, `#1656`, `#1663`, `#1664`): On-Premise AI OCR (`SupplierBillOcrJob`, `ApOcrManager` driver `deterministic_pdf_text`/`openai_compatible_vision`/`disabled`, `OnPremiseEndpointUrlGuard`, `ApOcrDocumentBombGuard`, `ProcessSupplierBillOcrJob`, purpose chunk upload privat `supplier_bill_ocr_document`, `routes/api/ap-ocr.php`), 3-Way Match (`ThreeWayMatchEvaluator` BCMath FIFO GR/IR, `ThreeWayMatchPolicy`, `SupplierBillMatchException`, `pending_match_approval`, `ApproveSupplierBillMatchVarianceAction` SoD, perbaikan FX PSAK 10 GR), Proactive Financial Anomaly Guard (`FinancialAnomalyAlert`, `FinancialAnomalyRuleEvaluator` 4 aturan `STATUTORY`, `ScanFinancialAnomaliesAction`, `routes/api/anomaly-alerts.php`, `anomaly-guard:scan`, `/anomaly-alerts`), panduan & E2E. |
| **G12** | Offline RF Scanner PWA + Scoped API Keys + OpenAPI 3.1 | **TERTUTUP — Wave 1 (`2026-12-17`)** | Track 7C (`#1595`, `#1610`, `#1599`, `#1613`, `#1596`): `stock_movements.movement_type` `VARCHAR(40)` + `wms_pick_reservations` + `wms_offline_scan_operations`, outbox IndexedDB/localStorage + `POST /api/wms/offline-scans/batch` idempoten + konflik `409 wms.offline_stock_conflict`, parser GS1-128 isomorfik & ZPL tersanitasi, `/wms/rf-scanner`; scoped SHA-256 `ApiKey` (`erp_live_*`, scope baca eksplisit, IP/CIDR allowlist, limiter per-kunci) pada `/api/external/v1/*`, OpenAPI 3.1.0 terkunci `GET /api/api-keys/openapi.json`, `/admin/api-keys` UI. |

Sisa celah setelah `v2.4.0`: `G7` (Multi-Book paralel/PSAK 73, Track 9A `v3.0.0` — aktif berikutnya), sisa `G8` (skala 50 juta baris/OpenTelemetry/ITGC, Track 9C `v3.0.0`), dan sisa `G12` (tablet MES 1-tap/finite CRP/co-by-product/PLM/ECO, Track 9B `v3.0.0`). `G10` dan `G11` dinyatakan **TERTUTUP (`2026-12-18`)**.

### 1.4 Kapabilitas Kelas Produksi `v2.4.0`

1. **R2R, Multi-Currency & Konsolidasi:** COA berversi, `Budget`, `BankReconciliation`, `PeriodClosing`, kliring antar-cabang `1999-IBC`, kurs komersial vs pajak `tax_kmk`, `FxRevaluation`, multi-company, transaksi intercompany, `ConsolidationRun` (COA `33000` CTA & `34000` NCI), serta **Guided Cutover & Opening Balance Migration Engine** (preset Accurate/Jurnal/Odoo/Excel, akun `39900`, dry-run, `Bus::batch`, rollback dua tingkat). **Belum:** *Multi-Book* paralel, eliminasi laba stok IC/NCI/CTA otomatis, PSAK 73.
2. **P2P & O2C:** PR → PO → GR → Supplier Return → Supplier Bill → AP Payment serta Quotation → SO → DO (HPP) → Customer Invoice → AR Receipt → Sales Return/Credit Note; milestone jasa, `document_sequences`, `ProductPrice` V2, batas kredit, portal pelanggan/vendor (`PortalAccount`), pembayaran VA/QRIS, bank H2H AP batch, **Kontrabon (Tukar Faktur) zero-GL**, **3-Stage Giro Mundur** (`11150`/`21170` non-kas, eksposur batas kredit, bounce recovery), **On-Premise AI OCR** faktur pemasok (chunk upload privat, guard bom PDF/gambar, driver pluggable default nonaktif), dan **3-Way Match PO–GR–Bill** FIFO (`pending_match_approval`, override selisih SoD, perbaikan FX PSAK 10 GR).
3. **Pajak, Perbankan & Regulasi Indonesia:** Tax Engine data-driven (`TaxRule` bertanggal efektif, `dpp_multiplier_snapshot` PMK 131/2024), Faktur Pajak Normal/Pengganti/Nota Retur, Bukti Potong PPh, PPh 21 TER, PPh 23/4(2)/22, BPJS, ekspor Coretax XML/CSV + gerbang U6, pajak POS Digunggung/B2B, adapter PJAP opsional, **Direct SNAP BI connector** (RSA-SHA256 B2B token + HMAC-SHA512 service call, transport HTTPS terpin, tarik mutasi intraday, webhook VA publik `POST /api/webhooks/snap-bi/{connection}/va-payment` yang menyelesaikan `PaymentIntent`), **Peruri e-Meterai fail-closed** (UU 10/2020 `>` Rp5.000.000 IDR + sukarela, `PdfStampSanitizer`, `document_stamp_journals` `STATUTORY`), dan **Proactive Financial Anomaly Guard** deterministik zero-LLM (4 aturan `STATUTORY`: tagihan ganda, jurnal manual di luar jam kerja, lonjakan harga satuan, pembayaran terpecah). **Belum:** sertifikasi PJAP/Peruri produksi per instalasi (kredensial mitra tetap wajib).
4. **WMS, Manufaktur & POS:** multi-gudang, zone/rack/bin, directed putaway, wave & batch picking, lot/serial FIFO/FEFO, landed cost, reorder point, scanner mobile, **Offline RF Scanner PWA** (`/wms/rf-scanner`, outbox offline, batch sync idempoten, konflik `409` + resolusi FEFO, GS1-128/ZPL), **kalkulator ATP** + pre-reservasi pick, `stock_movements.movement_type` `VARCHAR(40)`; BOM berversi, MRP, work center/routing, CRP bucketed, QC & karantina lot, subkontrak, varians biaya standar vs aktual; POS native `/api/pos/v1` (10 tabel, shift, laci kas, refund SoD, selisih stok `21160`) + klien Flutter *white-label* offline-first + kontrak kompatibilitas v2.3. **Belum:** finite CRP, tablet MES 1-tap, co/by-product, PLM/ECO.
5. **CRM, Field Sales & Marketplace:** CRM Pipeline + Inbox Omnichannel (WhatsApp Cloud & Email, masking PII) + Field Sales GPS (offline Android, retensi UU PDP 24 bulan) + Marketplace sync/webhook Shopee/Tokopedia/TikTok Shop (`config/marketplace.php`) dengan **`AvailableToPromiseCalculator` BCMath** dan **`safety_buffer_qty`** per koneksi/pemetaan untuk anti-oversell.
6. **HRM, Talent & Payroll:** profil, absensi, cuti, lembur, payroll PPh 21 TER & BPJS, ESS, ATS Rekrutmen (navigasi bertingkat `v2.2.0`), KPI/Appraisal, shift rotasi/swap, push log mesin biometrik (patuh UU PDP).
7. **EAM, Fleet, PSA & Subscription:** Fixed Assets + Vehicle Loan ber-QR checkpoint, Project/PSA (WBS, timesheet, rev-rec), Subscription (MRR/ARR, deferred revenue), Business Health Check 24 indikator + PDF Direksi.
8. **Platform, AI & Developer Experience:** **Custom Fields v2** (15 entitas, field `calculated` DAG BCMath tanpa `eval`, `lookup`, visibilitas bersyarat), **Visual BPA Rules** (AST tertutup `all`/`any`, 4 aksi aman, hop-depth guard, `/bpa-rules`), **Scheduled Pivot BI** (harian/mingguan/bulanan, CSV/XLSX, in-app/email, `/reports/pivot-builder`), **On-Premise AI OCR** + **Anomaly Guard**, Asisten AI on-premise (73 berkas layanan, 25 tool RBAC, BYO/local LLM, SSRF & PII guard), Webhook HMAC + bus `ErpDomainEvent`, **Scoped API Key SHA-256** (`erp_live_*`, scope eksplisit, IP/CIDR, limiter per-kunci) + **OpenAPI 3.1.0 terkunci `/api/external/v1`** + explorer `/admin/api-keys`, `199` kelas model ber-ULID, `150` rute API modular (auto-glob), `1.128` Pest + `326` E2E aktif, serta UI React 19 + shadcn-ui datar (IBM Plex Sans/Mono, dark/light teraudit 18/18). **Belum:** agen LLM otonom multi-langkah.

### 1.5 Kualitas, Skala Uji & Keamanan

- **Pest:** `1.128` berkas `*Test.php` (`12` shard, `tests/.pest/shards.json` lengkap tanpa kelas hilang); **Playwright Web:** `326` spec aktif CI (`157` direktori aktif dari `158`, `328` berkas spec total, `10` shard time-balanced); **Android:** `3` spec; **Octane Swoole E2E:** `6/6` shard mingguan.
- **Keamanan `v2.1.1` + `v2.2.0` + `v2.3.0` + `v2.4.0`:** remediasi audit Track 6C (lampiran chunk upload privat, webhook fail-closed, override `base_url`, PII metadata, otorisasi Field Sales, retensi UU PDP, normalisasi `company_id` legacy); patch 8 paket Symfony (34 advisory termasuk CVE-2026-149647) dan `guzzlehttp/guzzle` 7.19.1 (GHSA-jxpx-53gf-mvvw); `composer audit` `0` advisory; `SpreadsheetArchiveGuard` (ZIP-bomb/formula injection), `PdfStampSanitizer` + e-Meterai fail-closed default `disabled`, verifikasi webhook SNAP BI RSA/HMAC + `allowed_webhook_cidrs` fail-closed, API key SHA-256 constant-time + IP/CIDR allowlist, Scramble yang hanya mempublikasikan `/api/external/v1` dengan allowlist field non-PII; ditambah `OnPremiseEndpointUrlGuard` (on-prem/cloud URL guard, DNS pin `CURLOPT_RESOLVE`, redirect off, blok metadata/link-local), `ApOcrDocumentBombGuard` (PDF 1–10 halaman/≤256 KB teks, gambar ≤6000 px & ≤20 MP tanpa decode penuh), `OcrExtractionSanitizer` allowlist field, purpose chunk upload privat `supplier_bill_ocr_document` maks. 10 MB, BPA AST tertutup tanpa `eval`/regex pengguna + tanpa URL/email bebas + hop-depth guard, SoD override 3-way match, dan anomaly guard zero-LLM dengan bukti skalar.
- **Resiliensi operasional:** `throttle:api` default `240` permintaan/menit per pengguna; SPA tidak logout paksa pada `429`/5xx/jaringan (retry terbatas + `Retry-After`), hanya `401` yang membersihkan sesi; webhook publik memiliki limiter khusus (termasuk `snap-bi-webhooks` `120`/menit per IP+ULID); scheduler menjalankan `anomaly-guard:scan` harian `05:30` dan `pivot-bi:dispatch-scheduled` tiap 15 menit (`withoutOverlapping`).
- **Design system:** IBM Plex Sans/Mono self-hosted (tanpa CDN), date picker shadcn Calendar/Popover, permukaan kartu/tabel datar, target sentuh mobile 44px, audit visual desktop+mobile light/dark `18/18` rute, serta halaman baru `/settings/data-migration`, `/finance/kontrabon`, `/finance/post-dated-checks`, `/wms/rf-scanner`, `/snap-bi`, `/emeterai`, `/bpa-rules`, `/anomaly-alerts`, panel jadwal `/reports/pivot-builder`, dan dialog OCR/3-way match `/supplier-bills` mengikuti aturan UI shadcn.

---

## 2. Profil 5 Edisi ERP Pembanding Terkunci (`2025–2026`)

Benchmark disusun terhadap lima edisi ERP yang umum dievaluasi organisasi UKM hingga menengah-atas dan korporasi di Indonesia pada periode referensi **2025–2026**. Seluruh klaim kapabilitas, harga, dan skor vendor di bawah ini `[inferred]` kecuali dinyatakan lain.

### 2.1 Oracle NetSuite OneWorld

- **Target Pasar:** Perusahaan menengah hingga *upper-mid* dan anak usaha multinasional (*fast-growing mid-market* hingga korporasi multi-negara) `[inferred]`.
- **Model Deployment & Lisensi:** *True Multi-Tenant SaaS* (cloud-only, **nol on-premise**); biaya dasar + subsidiary + *seat* pengguna + modul tambahan (`SuiteBilling`, WMS, OneWorld, PSA) dalam USD `[inferred]`.
- **Kekuatan Inti:** Konsolidasi multi-entitas/multi-mata uang *real-time* via **OneWorld** dengan *Elimination Subsidiary* otomatis dan *Multi-Book* paralel; P2P/O2C + *Vendor/Customer Center* + `SuiteBilling` + ARM (IFRS 15); WMS (wave, FEFO, RF) atau **RF-SMART**; SuiteAnalytics + NSPB + *Text Enhance* (cloud OCI) `[inferred]`.
- **Postur Kepatuhan Indonesia:** **Nol native ID**; ekspor Coretax, e-Faktur, PPh 21 TER, BPJS, dan SNAP BI umumnya memerlukan *SuiteApp*/PJAP mitra `[inferred]`. **SCIS & NSPOS EOL Februari 2026**; pelanggan POS diarahkan ke POS pihak ketiga `[inferred]`.

### 2.2 SAP S/4HANA Cloud (Public / Grow / RISE)

- **Target Pasar:** Perusahaan menengah-atas (*GROW with SAP* / *Public Edition*) hingga korporasi besar/multinasional (*Private Cloud* / RISE) `[inferred]`.
- **Model Deployment & Lisensi:** SaaS Public Cloud (region Jakarta tersedia) atau Private RISE/AnyPremise; lisensi **FUE** korporat dan kontrak multi-tahun `[inferred]`.
- **Kekuatan Inti:** *Universal Journal* (`ACDOCA`) + *Parallel Ledgers* + *Group Reporting* otomatis; rantai pasok & manufaktur kelas berat (`MM`, `EWM`, `PP/QM`, `PP/DS` finite, *Digital Manufacturing*/MES, *Material Ledger*); `PS/EPPM`; treasury korporat; `SuccessFactors`; asisten **Joule** (cloud SAP) `[inferred]`.
- **Postur Kepatuhan Indonesia:** Kerangka *Document and Reporting Compliance* (DRC) kuat untuk Coretax XML, ODN, dan e-Bupot; SNAP BI/e-Meterai via middleware BTP; implementasi detail dan TCO tinggi untuk segmen UKM–menengah `[inferred]`.

### 2.3 Microsoft Dynamics 365 Business Central *(serta catatan pembeda Enterprise F&O)*

- **Target Pasar:** UKM hingga menengah (*SMB–Mid-Market*) yang mengandalkan ekosistem Microsoft 365, Teams, dan Power BI. *(Untuk manufaktur kompleks multi-pabrik, rantai pasok global, dan konsolidasi lintas benua, Microsoft memosisikan **Dynamics 365 Finance & Supply Chain Management / F&O** dengan TCO dan lisensi per-user jauh lebih tinggi.)* `[inferred]`
- **Model Deployment & Lisensi:** Azure SaaS + opsi **On-Premise** (tanpa Copilot); sekitar **$80 Essentials / $110 Premium / pengguna / bulan** `[inferred]`.
- **Kekuatan Inti:** Integrasi native Excel, Outlook, Teams, Power BI; keuangan, P2P, O2C; manufaktur ringan–menengah (paket Premium, finite loading dasar); multi-company IC Inbox/Outbox + *Dimensions* kuat; **tanpa Multi-Book native**; Analysis Mode + **Power BI** + **Copilot & Agents** (hanya Cloud); MES/QC/PLM via ISV `[inferred]`.
- **Postur Kepatuhan Indonesia:** **Nol native Microsoft (W1)** untuk Coretax/e-Bupot/PPh 21 TER/BPJS; bergantung paket *AppSource* mitra lokal. **Nol POS native** — umumnya memakai **LS Central** (ISV) `[inferred]`.

### 2.4 Odoo Enterprise / SaaS (v18/v19) *(serta catatan Community vs Enterprise)*

- **Target Pasar:** Startup, UKM, hingga perusahaan menengah lintas industri yang mengutamakan fleksibilitas modular dan kecepatan implementasi `[inferred]`.
- **Model Deployment & Lisensi:** Odoo Online (SaaS), Odoo.sh, atau **On-Premise** untuk Enterprise; lisensi per-user bulanan/tahunan. *(Community gratis tetapi tidak menyertakan Accounting penuh, Studio, Barcode WMS UI, Helpdesk, Payroll, MRP lanjutan, maupun dukungan resmi.)* `[inferred]`
- **Kekuatan Inti:** UX modular "Lego": CRM, Sales, Subscriptions, Inventory barcode/lot/serial FEFO/FIFO, MRP (standar masih *infinite capacity*), **Shop Floor** tablet, PLM/ECO, QC, Subkontrak, **POS PWA offline-capable** (IndexedDB), **Odoo Spreadsheet** live, **Odoo 19 AI** (OCR tagihan, AI agents), **Studio**; Python + OWL + `JSON-2` API (`/doc`) `[inferred]`.
- **Postur Kepatuhan Indonesia:** Kuat di v18/19 dengan `l10n_id_efaktur_coretax` dan `l10n_id_hr_payroll` native; SNAP BI/e-Meterai dan penyesuaian PMK terbaru via mitra/modul 3P `[inferred]`. Marketplace: **Shopee, Lazada, WhatsApp native**; Tokopedia, TikTok & GPS SFA via modul 3P `[inferred]`.

### 2.5 HashMicro Core

- **Target Pasar:** UKM hingga menengah-atas di Indonesia dan Asia Tenggara (distribusi, manufaktur lokal, konstruksi, ritel, jasa) `[inferred]`.
- **Model Deployment & Lisensi:** Cloud utama + opsi **On-Premise** korporat; proposisi **unlimited users** per paket modul, **closed-source**, biaya implementasi vendor `[inferred]`.
- **Kekuatan Inti:** Kedalaman praktik bisnis Indonesia: P2P/O2C lokal termasuk Tukar Faktur/Kontrabon & Giro Mundur; WMS barcode/RFID berbasis web; manufaktur + MES/QC terhubung WMS; CRM lapangan GPS; POS ritel/F&B dengan sinkronisasi offline; HRM, KPI, biometrik, PPh 21 TER & BPJS native; **Hashy AI** (chat & alert anomali) `[inferred]`.
- **Postur Kepatuhan Indonesia:** Lokalisasi regulasi sebagai nilai jual inti — Coretax, PPh/BPJS, **e-Meterai Peruri**, **SNAP BI** dikelola vendor `[inferred]`.

---

## 3. Matriks Komparatif 12 Domain (`v2.4.0` vs 5 Kompetitor `[inferred]`)

Label posisi jujur ERP ini:
- **Unggul:** keunggulan struktural yang sulit/mahal ditiru kompetitor pada model lisensi mereka.
- **Paritas Kuat:** fungsi inti setara ERP menengah, dengan bukti kode dan uji di repo.
- **Paritas Menengah:** fungsi inti tersedia dan teruji, tetapi kedalaman/ekosistem di bawah pemimpin pasar.
- **Tertinggal:** celah nyata yang dijadwalkan pada [v2.3-v3.0-roadmap.md](./v2.3-v3.0-roadmap.md).

Kolom kompetitor seluruhnya kualitatif `[inferred]` (periode `2025–2026`) kecuali dinyatakan lain; kolom ERP ini bersandar pada bukti repo.

### 3.1 Peta Posisi Strategis

```mermaid
flowchart TB
    subgraph SOVEREIGN["Kedaulatan Data On-Premise & Bebas Biaya Per-User Operasional"]
        direction LR
        THIS["ERP Ini (v2.4.0)<br/>• 100% On-Premise / Private VPC<br/>• Nol biaya per-seat + Full Source<br/>• Native ID Tax, Payroll, POS, WMS, Mfg, CRM/Mkt<br/>• Guided Cutover + SNAP BI/e-Meterai + Offline RF<br/>• Self-Hosted AI OCR + Anomaly Guard + Visual BPA<br/>• CF v2 + Scheduled BI + PII Masking"]
        HM["HashMicro Core [inferred]<br/>• Unlimited Users (Paket Modul)<br/>• Lokalisasi ID Kuat + Hashy AI<br/>• Closed-Source Vendor Lock-in"]
    end

    subgraph HYBRID["Fleksibel Cloud / On-Premise tetapi Berlisensi Per-User / ISV Tax"]
        direction LR
        ODOO["Odoo Enterprise v18/v19 [inferred]<br/>• Lisensi per-user, 40+ App + Studio<br/>• Native CoreTax XML & PPh 21 TER + Shopee/WA<br/>• MRP Infinite, Konsolidasi Manual"]
        BC["Microsoft D365 Business Central [inferred]<br/>• $80-$110/user/bln + Ekosistem M365/Power BI<br/>• Lokalisasi ID (Pajak, Payroll, POS, RF WMS) via ISV<br/>• Copilot Hanya di Cloud"]
    end

    subgraph CLOUD_CORP["Korporasi Multinasional & TCO Tinggi (USD / FUE)"]
        direction LR
        NS["Oracle NetSuite OneWorld [inferred]<br/>• Cloud-Only SaaS<br/>• Standar Emas Multi-Entity & Multi-Book<br/>• POS Native (SCIS/NSPOS) EOL Feb 2026; Pajak/HR ID via Partner"]
        SAP["SAP S/4HANA Cloud (GROW / RISE) [inferred]<br/>• Lisensi FUE Korporat<br/>• ACDOCA + Parallel Ledger + DRC CoreTax + EWM/PP-DS<br/>• Siklus SI Panjang; Marketplace/WA SEA via BTP/3P"]
    end

    THIS ---|"Unggul DX, UI Modern & Open Extensibility"| HM
    THIS ---|"Unggul TCO >100 User & AI On-Prem"| ODOO
    THIS ---|"Unggul All-in-One Tanpa ISV Tax"| BC
    NS ---|"Masih Unggul Multi-Book & Eliminasi Grup Global"| THIS
    SAP ---|"Masih Unggul Pabrik Berat (PP/DS, MES, Material Ledger)"| THIS
```

### 3.2 Matriks 12 Domain

| # | Domain | **ERP Ini (`v2.4.0`)** | **Oracle NetSuite OneWorld** `[inferred]` | **SAP S/4HANA Cloud** `[inferred]` | **D365 Business Central** `[inferred]` | **Odoo Enterprise (v18/v19)** `[inferred]` | **HashMicro Core** `[inferred]` | Posisi ERP Ini Saat Ini |
|---|---|---|---|---|---|---|---|---|
| 1 | **Deployment, Kedaulatan Data & Lisensi** | **100% On-Premise / Self-Hosted**, **nol biaya per-seat**, kode sumber penuh (Laravel 12 + React 19 + Octane HA), **Guided Cutover** saldo awal/master dari Accurate/Jurnal/Odoo/Excel, konektor SNAP BI & e-Meterai berjalan di infrastruktur sendiri. | **Cloud-only SaaS** (**nol on-prem**). Biaya dasar + subsidiary + per-user USD. | Public SaaS atau Private RISE (region Jakarta tersedia) / AnyPremise. Lisensi **FUE** korporat. | Azure SaaS + **On-Premise** (tanpa Copilot). ~$80 Essentials / ~$110 Premium / user / bln. | SaaS, Odoo.sh, atau **On-Premise**. Berlisensi per-user bulanan/tahunan. | Cloud utama + opsi **On-Premise** korporat. **Unlimited users** per paket, *closed-source*. | **Unggul Telak** *(TCO user besar, kedaulatan data, cutover & kepemilikan kode)* |
| 2 | **R2R, Multi-Entity & Konsolidasi** | Multi-company, kliring cabang `1999-IBC`, multi-currency (komersial vs KMK), `FxRevaluation`, transaksi IC & `ConsolidationRun` (COA `33000` CTA & `34000` NCI sudah tersedia). **Belum:** *Multi-Book* paralel, mesin eliminasi otomatis laba stok IC/NCI/CTA, PSAK 73. | **Standar emas:** *Elimination Subsidiary* otomatis, *Multi-Book* paralel, translasi CTA *real-time*. | **Terkuat:** `ACDOCA` Universal Journal + *Parallel Ledgers* + *Group Reporting* otomatis. | Multi-company IC Inbox/Outbox & *Dimensions* kuat; **tanpa Multi-Book native**. | Multi-branch & multi-company; eliminasi PSAK 65/IFRS 10, NCI & CTA masih bertumpu pada jurnal manual. | Konsolidasi multi-PT & laporan PSAK; kedalaman eliminasi kompleks di bawah SAP/NetSuite. | **Paritas Kuat** vs Odoo/BC/HashMicro; **Tertinggal** vs NetSuite/SAP |
| 3 | **Pajak, Perbankan & Regulasi Indonesia** | **Native data-driven:** CoreTax XML/CSV + gate U6, PMK 131/2024 DPP Nilai Lain, PPh 21 TER, PPh 23/4(2)/22, BPJS, pajak POS Digunggung/B2B, batch H2H AP, Xendit/Duitku VA/QRIS, adapter PJAP, **Direct SNAP BI** (RSA-SHA256/HMAC-SHA512, tarik mutasi intraday, webhook VA publik penyelesai `PaymentIntent`), **Peruri e-Meterai fail-closed** (UU 10/2020 `>` Rp5.000.000 IDR + sukarela, sanitizer PDF, jurnal `STATUTORY`), dan **Proactive Financial Anomaly Guard** deterministik zero-LLM (4 aturan `STATUTORY`). | **Nol native ID:** wajib SuiteApp/PJAP mitra. | **DRC native kuat** untuk CoreTax XML, ODN & e-Bupot; SNAP BI/e-Meterai via middleware BTP. | **Nol native Microsoft (W1):** bergantung paket AppSource mitra lokal. | **Kuat di v18/19:** native `l10n_id_efaktur_coretax` & `l10n_id_hr_payroll`; SNAP BI/e-Meterai via mitra. | **Lengkap lokal:** CoreTax, PPh/BPJS, e-Meterai Peruri, SNAP BI dikelola vendor. | **Unggul** vs NetSuite/BC; **Paritas Kuat** vs Odoo/SAP/HashMicro *(kredensial mitra produksi tetap wajib)* |
| 4 | **P2P, O2C & Portal Eksternal** | End-to-end PR→PO→GR→Bill→AP & Quotation→SO→DO (HPP)→Invoice→AR, batas kredit, milestone jasa, **Portal Pelanggan & Vendor** (`PortalAccount`), pembayaran VA/QRIS, **Kontrabon (Tukar Faktur) zero-GL**, **3-Stage Giro Mundur** (`11150`/`21170` non-kas, eksposur batas kredit, bounce recovery), **On-Premise AI OCR** faktur pemasok, dan **3-Way Match PO–GR–Bill** FIFO (`pending_match_approval`, override SoD). | P2P/O2C matang + *Vendor/Customer Center* + *SuiteBilling* + *ARM* (IFRS 15). | Sourcing/kontrak & SD/ATP kelas industri berat. | P2P/O2C rapi + integrasi native Outlook/Excel; portal eksternal butuh Power Pages/ISV. | P2P/O2C cepat + tanda tangan & pembayaran portal pelanggan bawaan. | P2P/O2C lokal lengkap termasuk alur Tukar Faktur/Kontrabon & Giro Mundur. | **Paritas Kuat** *(Kontrabon/Giro `v2.3.0` + OCR/3-Way Match `v2.4.0`)* |
| 5 | **WMS & Distribusi** | Multi-gudang, zone/rack/bin, *directed putaway*, *wave & batch picking*, lot/serial FIFO/FEFO, *landed cost*, *reorder point*, UI scanner mobile, **Offline RF Scanner PWA** (outbox offline, batch sync idempoten, konflik `409` + resolusi FEFO), **GS1-128/ZPL**, kalkulator ATP + pre-reservasi pick. | NetSuite WMS (wave, FEFO, RF) atau **RF-SMART**. | **SAP EWM** (slotting, RF/voice, conveyor/ASRS). | Directed Put-Away/Pick bawaan; scanner RF mobile via ISV (**Tasklet/Insight Works**). | Wave/batch/cluster + FEFO kuat; aplikasi Barcode berbasis web/PWA online. | Multi-WH, FEFO, barcode/RFID berbasis koneksi web. | **Unggul** *(Offline RF + GS1-128/ZPL + ATP `v2.3.0`)* |
| 6 | **Manufaktur (MRP, CRP, QC, MES)** | BOM berversi, MRP, Work Center & Routing, CRP bucketed, QC & karantina lot, Subkontrak, Varians Biaya Standar vs Aktual. **Belum:** *finite solver*, tablet MES 1-tap, *co/by-product*, PLM/ECO. | *Advanced Mfg* add-on mendukung *finite scheduling* & eksekusi lantai pabrik. | **Standar tertinggi:** PP + **PP/DS** (*finite*) + **Digital Mfg (MES)** + **Material Ledger**. | Tier **Premium** (*finite loading* dasar); MES/QC/PLM via ISV. | BOM, **Shop Floor** tablet, PLM/ECO, QC, Subkontrak; **MRP standar masih infinite capacity**. | BOM, MRP, MES, QC terhubung WMS; kustomisasi proses pabrik bergantung vendor. | **Paritas Kuat** manufaktur diskrit menengah; **Tertinggal** vs SAP/Odoo Shop Floor |
| 7 | **POS Ritel & Klien Kasir Offline** | **Native `/api/pos/v1`** (10 tabel, shift, laci kas, refund SoD, selisih stok `21160`, Digunggung/B2B CoreTax) + **klien Flutter *white-label* offline-first** (`gmedia/erp-pos-client`) + kontrak kompatibilitas v2.3. | **SCIS & NSPOS EOL Feb 2026**; pelanggan diarahkan ke POS pihak ketiga. | **SAP Customer Checkout** (terminal terpisah). | **Nol POS native** — umumnya memakai **LS Central** (ISV). | **POS PWA offline-capable** (IndexedDB) matang untuk ritel & F&B. | POS ritel & F&B dengan sinkronisasi offline. | **Unggul** vs NetSuite/BC; **Paritas Kuat** vs Odoo/HashMicro |
| 8 | **CRM Omnichannel, Field Sales & Marketplace SEA** | CRM Pipeline + **Inbox Omnichannel** (WhatsApp Cloud & Email, masking PII) + **Field Sales GPS** (offline Android, retensi PDP 24 bln) + Marketplace sync/webhook Shopee/Tokopedia/TikTok Shop (`config/marketplace.php`) dengan **ATP buffer anti-oversell** (`AvailableToPromiseCalculator` BCMath + `safety_buffer_qty`). | Marketplace SEA / WA / GPS SFA via iPaaS/mitra. | Sales Cloud terpisah; marketplace SEA & WA via BTP/mitra. | Dynamics Sales terpisah; marketplace SEA/WA/SFA via ISV. | Odoo 18/19 punya **Shopee, Lazada & WhatsApp native**; **Tokopedia, TikTok & GPS SFA** via modul 3P. | Konektor Shopee/Tokopedia/TikTok + WA + GPS SFA tersedia dalam paket vendor. | **Unggul** atas vendor global *(anti-oversell ATP ditutup `v2.3.0`)* |
| 9 | **HRM, Talent & Payroll Indonesia** | Profil, absensi, cuti, lembur, **Payroll PPh 21 TER & BPJS**, ESS, **ATS Rekrutmen**, **KPI & Appraisal**, **Shift Rotasi/Swap**, push log mesin biometrik (patuh UU PDP). | Payroll native hanya negara tertentu; di ID memakai HRIS pihak ketiga. | **SuccessFactors** terpisah; banyak implementasi ID memakai HRIS lokal pendamping. | Hanya tabel *Employee* dasar (**nol payroll/BPJS/absensi**). | HR lengkap + **`l10n_id_hr_payroll`** native; biometrik/GPS via add-on. | HRM, KPI, biometrik/GPS, PPh 21 TER & BPJS native lengkap. | **Unggul** atas NetSuite/BC/SAP mid-market; **Paritas Kuat** vs HashMicro/Odoo |
| 10 | **EAM, Fleet, PSA & Subscription** | **Fixed Assets** + **Vehicle Loan ber-QR checkpoint** + **Project/PSA** (WBS, timesheet, rev-rec) + **Subscription** (MRR/ARR, *deferred revenue*). | *SuiteBilling* & *SuiteProjects* dalam; Fleet tidak native. | EAM & EPPM kelas korporat berat. | Fixed Assets & Jobs dasar; Subscription & Fleet via ekstensi. | Subscription, Project & Fleet tersedia native. | Asset, Fleet & Proyek kuat; Subscription SaaS terbatas. | **Unggul** di kelengkapan *All-in-One* tanpa biaya modul tambahan |
| 11 | **BI, Custom Fields & AI Tersemat** | **Custom Fields v2** (15 entitas, field `calculated` DAG BCMath tanpa `eval`, `lookup`, visibilitas bersyarat), **Visual BPA Rules** (`/bpa-rules`, AST tertutup, 4 aksi aman, hop-depth guard), **Scheduled Pivot BI** (`/reports/pivot-builder`), **BHC 24 indikator + PDF Direksi**, **On-Premise AI OCR** (`SupplierBillOcrJob`, driver pluggable default `disabled`, guard bom PDF/gambar), **Proactive Financial Anomaly Guard** deterministik zero-LLM (4 aturan `STATUTORY`), dan **Asisten AI On-Premise** (25 tool RBAC, BYO/local LLM, SSRF & PII guard). **Belum:** agen LLM otonom multi-langkah. | SuiteAnalytics + NSPB + *Text Enhance* (cloud OCI). | HANA CDS + SAC + **Joule** (cloud SAP). | Analysis Mode + **Power BI** + **Copilot & Agents** (hanya Cloud). | **Odoo Spreadsheet** live + **Odoo 19 AI** (OCR tagihan, AI agents) + **Studio**. | **Hashy AI** (chat & alert anomali), tanpa ekstensibilitas kode mandiri. | **Unggul** di *kedaulatan AI & otomasi on-premise*; **Paritas Kuat** di AI OCR/anomaly *(agen otonom penuh belum)* |
| 12 | **Arsitektur, UX & Developer Experience** | React 19 + shadcn-ui datar (IBM Plex Sans/Mono, dark/light teraudit 18/18), Webhook HMAC + bus `ErpDomainEvent`, Scoped API Key SHA-256 (`erp_live_*`, scope/CIDR/limiter), **OpenAPI 3.1.0 terkunci `/api/external/v1`** + explorer, Visual BPA & Scheduled BI, `199` kelas model ULID, `1.128` Pest + `326` E2E aktif. **Belum:** benchmark skala 50 juta baris/OpenTelemetry/ITGC. | SuiteScript 2.1 (kuota governance ketat, **tanpa UI webhook native**). | Clean Core ABAP Cloud + BTP + OData v4 + Event Mesh. | **AL Extensions (VS Code)** + API Pages + Webhooks + Power Automate. | Python + OWL + Studio + **`JSON-2` API (`/doc`)** di Odoo 19. | **Closed-source**; Open API ada, perubahan logika bisnis melalui vendor. | **Unggul** di kualitas kode modern, testabilitas & UI bersih |

---

## 4. Skor 8 Dimensi & Kepatuhan 7 Pilar Regulasi Indonesia

### 4.1 Rekalibrasi Jujur Skor 8 Dimensi (`v1.4.0` → `v1.8.0` → `b7dedd6e` → `v2.2.0` → `v2.3.0` → `v2.4.0`)

**Konteks penilaian:** perusahaan Indonesia segmen UKM hingga menengah-atas (distribusi/trading, jasa/operasional, multi-cabang). Skor `10` = terbaik di kelasnya untuk konteks tersebut; skor bukan ukuran mutlak mutu produk. **Skor ERP ini** berdasarkan bukti repo; **skor lima pembanding seluruhnya `[inferred]`**.

| # | Dimensi Penilaian | ERP Ini `v1.4.0` | ERP Ini `v1.8.0` | Snapshot `b7dedd6e` | **ERP Ini `v2.2.0`** | **ERP Ini `v2.3.0` (`2026-12-17`)** | **ERP Ini `v2.4.0` (`2026-12-18`)** | NetSuite `[inferred]` | SAP S/4 Cloud `[inferred]` | D365 BC `[inferred]` | Odoo Ent v18/19 `[inferred]` | HashMicro `[inferred]` | Bukti Kenaikan `v2.3.0 → v2.4.0` |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---|
| **D1** | Kepatuhan regulasi & pajak Indonesia | 3 | 8 | 9 | 9 | 10 | **10** | 4 | 8 | 4 | 8 | 9 | Tetap `10/10` — SNAP BI/e-Meterai dari `v2.3.0` dipertahankan; `v2.4.0` menambah Proactive Financial Anomaly Guard deterministik (4 aturan `STATUTORY`) untuk integritas jurnal, tagihan pemasok, dan pembayaran AP. |
| **D2** | Kedalaman fungsional keuangan & operasional | 5 | 7 | 8 | 9 | 10 | **10** | 9 | 10 | 8 | 8 | 8 | Tetap `10/10` — On-Premise AI OCR, 3-Way Match PO–GR–Bill FIFO (`pending_match_approval`, override SoD, perbaikan FX PSAK 10), dan 4 aturan anomaly guard memperdalam P2P/AP di atas Kontrabon/Giro/Cutover `v2.3.0`. |
| **D3** | Multi-entitas, multi-currency & konsolidasi | 3 | 6 | 7 | 7 | 7 | **7** | 10 | 10 | 7 | 7 | 6 | Tetap `7/10` — belum ada *Parallel Multi-Book* (PSAK+IFRS), mesin eliminasi laba persediaan IC/NCI/CTA otomatis, dan PSAK 73 (Track 9A `v3.0.0`). |
| **D4** | TCO & ekonomi lisensi *(tinggi = makin hemat)* | 9 | 9 | 9 | 9 | 9 | **9** | 3 | 2 | 4 | 6 | 7 | Tetap `9/10` — nol biaya per-seat & tanpa biaya lisensi vendor tertutup; OCR on-prem, Visual BPA, scheduled BI, dan anomaly guard tidak menambah langganan pihak ketiga. |
| **D5** | Kedaulatan data & fleksibilitas deployment | 9 | 9 | 9 | 9 | 10 | **10** | 2 | 5 | 6 | 8 | 7 | Tetap `10/10` — seluruh OCR (driver lokal/kompatibel atau endpoint internal terpinned), BPA, scheduled BI, dan anomaly guard berjalan on-premise; tidak ada data yang wajib keluar dari infrastruktur klien. |
| **D6** | AI tersemat & otomasi | 6 | 7 | 7 | 7 | 7 | **8** | 7 | 8 | 8 | 8 | 7 | **+1** *(AI & Automation)* — On-Premise AI OCR (`deterministic_pdf_text`/`openai_compatible_vision`, default `disabled`), 3-Way Match deterministik, Anomaly Guard zero-LLM, Visual BPA Rules, dan Scheduled Pivot BI terimplementasi & teruji; agen LLM otonom multi-langkah belum ada. |
| **D7** | Ekosistem, integrasi & ekstensibilitas | 3 | 4 | 6 | 8 | 9 | **10** | 9 | 9 | 9 | 9 | 5 | **+1** *(Extensibility & Automation)* — Custom Fields v2 (15 entitas, formula DAG BCMath tanpa `eval`, `lookup`, visibilitas bersyarat), Visual BPA Rules (AST tertutup + 4 aksi aman), bus `ErpDomainEvent`, dan Scheduled Pivot BI di atas OpenAPI 3.1/API key/webhook yang sudah ada. |
| **D8** | Kematangan operasional, HA & sertifikasi | 4 | 5 | 7 | 7 | 7 | **7** | 9 | 10 | 9 | 7 | 6 | Tetap `7/10` — telemetri OpenTelemetry, benchmark 50 juta baris, dan audit eksternal belum tersedia (Track 9C `v3.0.0`). |
| | **Total Indikatif (maks. 80)** | **42** | **55** | **62** | **65** | **69** | **71** | **53** | **62** | **55** | **61** | **55** | *Catatan: skor total hanya indikator keluasan; keputusan tender korporat tetap ditentukan oleh syarat knock-out `G7–G12` di §5.2.* |

**Pembacaan jujur:**

- Lompatan `+2` dari `69 → 71` berasal dari D6 (`7 → 8`) dan D7 (`9 → 10`); D1–D5 dan D8 tetap. D6 naik karena On-Premise AI OCR, 3-Way Match, anomaly guard, Visual BPA, dan scheduled BI menutup celah otomasi `v2.3.0`; D7 naik karena Custom Fields v2, Visual BPA, bus `ErpDomainEvent`, dan scheduled BI memperluas ekstensibilitas low-code tanpa meninggalkan model on-premise.
- Total `71` tidak berarti ERP ini unggul secara umum: ia kompetitif pada konteks on-premise/UKM (D4/D5), kepatuhan lokal (D1), dan ekstensibilitas (D7), tetapi masih di bawah pemimpin pasar pada multi-book/konsolidasi grup (D3), agen AI otonom (D6), dan sertifikasi/operasional skala besar (D8).
- Skor pembanding `[inferred]` hanya indikatif; keputusan tender korporat lebih ditentukan oleh kemampuan memenuhi syarat knock-out (multi-book, audit ITGC, migrasi cutover, skala data, sertifikasi) daripada rerata skor.

### 4.2 Kepatuhan 7 Pilar Regulasi Indonesia — **Terimplementasi & Teruji di `v2.4.0`**

"Teruji" berarti diverifikasi oleh uji Pest di repo; **bukan** pengganti tinjauan konsultan pajak/hukum pada instalasi pelanggan.

| # | Pilar | Status `v1.4.0` | Status `v2.4.0` | Bukti implementasi & uji (path repo) |
|---|---|---|---|---|
| 1 | **CoreTax DJP** (NPWP 16/NITKU 22, Faktur Pajak Normal/Pengganti/Batal, Nota Retur, ekspor XML/CSV) | Belum ada | **Terimplementasi & Teruji** | `app/Models/TaxInvoice.php`, `app/Models/CoretaxExportBatch.php`, `routes/api/coretax-exports.php`, `routes/api/tax-invoices.php`; uji: `tests/Feature/Tax/PartyTaxIdentityTest.php`, `TaxInvoiceLifecycleTest.php`, `CoretaxExportAndU6GateTest.php`; panduan [user-guide-tax-coretax.md](../user-guide-tax-coretax.md) |
| 2 | **PPN PMK 131/2024 (DPP Nilai Lain)** | Hanya kolom datar `tax_percent` | **Terimplementasi & Teruji** | `app/Models/TaxRule.php` (aturan bertanggal efektif, data-driven), `app/Models/TaxDocumentLine.php` (`dpp_amount`, `dpp_multiplier_snapshot`); uji: `TaxMasterTest.php`, `TaxDualModeJournalPostingTest.php`, `TaxSchemaFoundationTest.php` |
| 3 | **PPh 21 TER, PPh 23 / 4(2) / 22** | Belum ada | **Terimplementasi & Teruji** | `app/Models/Pph21TerBracket.php`, `app/Models/WithholdingTaxSlip.php`, `database/seeders/Pph21TerSeeder.php`; jenis pajak `pph_23`, `pph_4_2`, `pph_22` didukung engine (`app/Http/Requests/Tax/StoreTaxRuleRequest.php`); aturan PPh 4(2)/22 dikonfigurasi sebagai data oleh administrator; uji: `tests/Feature/Tax/WithholdingTaxSettlementTest.php`, `tests/Feature/Hr/PayrollRulesAndCalculatorsTest.php`, `CoretaxBupot21ExportTest.php` |
| 4 | **BPJS Kesehatan & Ketenagakerjaan** | Belum ada | **Terimplementasi & Teruji** | `app/Models/BpjsRateConfig.php`, `database/seeders/BpjsRateSeeder.php`, `app/Services/Hr/PayrollItemCalculator.php`; uji: `tests/Feature/Hr/PayrollRunTest.php`, `PayrollGlPostingTest.php` |
| 5 | **PSAK 115 / 202 / 210 + Kurs KMK** | Pembatasan IDR-only; HPP di DO belum ada | **Terimplementasi & Teruji** | HPP saat penyerahan: `app/Actions/AccountingPosting/PostDeliveryOrderCogsJournalAction.php`; pemisahan kurs komersial vs pajak: `app/Models/ExchangeRate.php` (`TYPE_TAX_KMK`), `FxRevaluation`; pengakuan pendapatan: `ProjectRevenueRecognition`, `SubscriptionRevenueSchedule`; uji: `tests/Feature/DeliveryOrders/DeliveryOrderCogsAndInterBranchTest.php`, `tests/Feature/Currency/RealizedFxGainLossTest.php`, `FxRevaluationTest.php` |
| 6 | **UU KUP** (integritas & retensi dokumen pajak/akuntansi) | Hanya `AuditLog` & `PeriodClosing` | **Terimplementasi & Teruji** | Rantai Faktur Pajak non-destruktif (`app/Actions/Tax/DeleteTaxInvoiceAction.php` menolak hapus bila ada pengganti), penguncian periode (`PeriodClosing`), ekspor CoreTax pada disk privat; panduan operasional [phase-1-rollout-and-operations.md](./phase-1-rollout-and-operations.md). Operator wajib menetapkan kebijakan arsip yang memenuhi retensi UU KUP. |
| 7 | **UU PDP** | Fondasi (`AuditLog`, `SecurityLog`, `PersonPseudonymizer`) | **Terimplementasi & Teruji** | `app/Services/Assistant/PersonPseudonymizer.php`, `app/Services/Assistant/Llm/AssistantUrlGuard.php`, izin per endpoint, isolasi company/cabang, retensi Field Sales 24 bulan (`field-sales:prune-expired`), pseudonimisasi metadata omnichannel; uji: `tests/Feature/Assistant/AssistantRuntimeConfigAndPseudonymizerTest.php`, `tests/Feature/Security/*`, `tests/Feature/FieldSales/*` |

> **Catatan kehati-hatian:** status "Terimplementasi & Teruji" menyatakan cakupan kode dan uji otomatis di repositori. Sebelum pelaporan produksi, setiap instalasi tetap wajib melewati **gerbang peninjauan konsultan pajak (U6)** (`CoretaxExportAndU6GateTest.php`) karena ketentuan DJP dan tarif dapat berubah. Dokumen ini bukan nasihat hukum atau pajak. `v2.3.0` menambah konektor SNAP BI langsung (RSA-SHA256/HMAC-SHA512, webhook VA publik, `allowed_webhook_cidrs`) dan mesin Peruri e-Meterai fail-closed (UU Bea Meterai No. 10/2020, ambang strict `>` Rp5.000.000 IDR + sukarela, `PdfStampSanitizer`, jurnal `STATUTORY`); `v2.4.0` menambah Proactive Financial Anomaly Guard deterministik zero-LLM atas 4 aturan `STATUTORY` (`DUPLICATE_SUPPLIER_BILL`, `OFF_HOURS_MANUAL_JOURNAL`, `UNIT_PRICE_SPIKE`, `SPLIT_PAYMENT_THRESHOLD`), On-Premise AI OCR, dan 3-Way Match PO–GR–Bill dengan override SoD. Seluruhnya tetap wajib melewati gerbang U6 dan bukan pengganti audit eksternal.

---

## 5. Evaluasi Jujur Pasca-`v2.4.0` & Celah `G7–G12`

### 5.1 Lima Keunggulan Struktural

1. **Ekonomi lisensi nol biaya per-seat** — berbeda dari NetSuite, SAP S/4HANA Cloud, D365 BC, dan Odoo Enterprise/SaaS yang menagih per pengguna/FUE `[inferred]`; kuat untuk perusahaan dengan banyak pengguna operasional (gudang, kasir cabang, driver).
2. **Kedaulatan data & AI on-premise** — 73 berkas layanan AI, 25 tool RBAC, `AssistantUrlGuard`, `PersonPseudonymizer`, BYO/self-hosted LLM; ditambah On-Premise AI OCR (`OnPremiseEndpointUrlGuard` + `ApOcrDocumentBombGuard`), anomaly guard zero-LLM, Visual BPA Rules, dan Scheduled Pivot BI yang seluruhnya berjalan di infrastruktur klien, Guided Cutover on-premise, SNAP BI/e-Meterai dengan kredensial terenkripsi lokal, dan offline RF scanner.
3. **Kepatuhan Indonesia native & data-driven** — Tax Engine, Coretax, PPh 21 TER, BPJS, kurs KMK sebagai bagian inti (bukan add-on mitra), ditambah POS Digunggung/B2B CoreTax, portal pembayaran, bank H2H, **Direct SNAP BI**, **Peruri e-Meterai fail-closed UU 10/2020**, dan **Proactive Financial Anomaly Guard** deterministik 4 aturan `STATUTORY`.
4. **Fondasi operasional khas yang teruji** — `1999-IBC`, Asset + VehicleLoan ber-QR, Pipeline + ApprovalFlow berdelegasi, BHC 24 indikator + PDF Direksi, POS native, WMS bin/wave + Offline RF + GS1-128/ZPL + ATP, Kontrabon/Giro Mundur, 3-Way Match FIFO PO–GR–Bill + override SoD, manufaktur CRP/QC/varians, HRM talent/biometrik, serta konsolidasi multi-entitas.
5. **Platform terbuka & UX modern** — Webhook HMAC-SHA256 + bus `ErpDomainEvent`, Scoped API Key SHA-256 `erp_live_*` + OpenAPI 3.1.0 terkunci `/api/external/v1` + explorer, Custom Fields v2 (15 entitas, formula/lookup/visibility), Visual BPA Rules, adapter opsional, `199` kelas model ber-ULID, `1.128` Pest + `326` E2E aktif, UI React 19 + shadcn-ui datar dengan audit visual `18/18` desktop+mobile light/dark, dan CI 12/10 shard yang cepat.

### 5.2 Enam Celah *Knock-Out* Generasi Baru (`G7–G12`) & Matriks Prioritas (`K1–K5`)

Formula prioritas kanonis repositori:

$$\text{Skor} = 0{,}25\cdot K1_{\text{Win-Rate RFP}} + 0{,}25\cdot K2_{\text{Retensi/Operasi}} + 0{,}20\cdot K3_{\text{Kesiapan Fondasi}} + 0{,}15\cdot K4_{\text{Kemandirian Eksternal}} + 0{,}15\cdot K5_{\text{Efisiensi Usaha}}$$

Ukuran pita PR kanonis: **`S` = 1–3 PR**, **`M` = 4–6 PR**, **`L` = 7–8 PR**, **`XL` ≥ 9 PR**.

| Track | Rilis Target | Menutup Celah | K1 | K2 | K3 | K4 | K5 | **Skor Tertimbang** | Pita PR | `Depends_On` |
|---|---|---|---:|---:|---:|---:|---:|---:|---|---|
| **Release Cut `v2.2.0`** | **`v2.2.0`** | Pengemasan visual, CI cepat, keamanan & baseline dokumen | 9 | 10 | 10 | 10 | 10 | **9,75** | **S (1 PR)** | `#1561`, `#1562`, `#1563`, `#1568`, `npm-minor-patch` |
| **Release Cut `v2.4.0`** | **`v2.4.0` — RELEASED (`2026-12-18`)** | Pengemasan Track 8A+8B, 10 berkas rilis + shard refresh (issue `#1666`) | 9 | 10 | 10 | 10 | 10 | **9,75** | **S (1 PR)** | `#1639`, `#1645`, `#1649`, `#1662`, `#1656`, `#1663`, `#1664`, `#1643`, `#1651`, `#1638`, `#1647`, `#1657`, `#1652`, `#1665`, `#1669`, `#1661` |
| **Track 7A — Guided Cutover & Opening Balance Migration Engine** | **`v2.3.0` Wave 1 — RELEASED (`2026-12-17`)** | `G8` — Migrasi saldo awal & master pelanggan baru dari Accurate/Jurnal/Odoo/Excel | 9 | 10 | 9 | 10 | 8 | **9,25** | **M (6 PR)** | `#1598`, `#1609`, `#1612`, `#1614`, `#1616`, `#1618` |
| **Track 7B-1 — Kontrabon, Giro Mundur & OpenAPI 3.1** | **`v2.3.0` Wave 1 — RELEASED (`2026-12-17`)** | `G9` — Operasi AP/AR distribusi Indonesia & kontrak API eksternal interaktif | 9 | 9 | 9 | 10 | 8 | **9,00** | **M (6 PR)** | `#1597`, `#1608`, `#1602`, `#1611`, `#1615`, `#1617` |
| **Track 7C — Offline RF WMS, GS1-128/ZPL & Kontrak POS** | **`v2.3.0` Wave 1 — RELEASED (`2026-12-17`)** | `G12` — Eksekusi gudang area *dead-zone* Wi-Fi, kalkulator ATP & paritas klien POS | 9 | 9 | 9 | 9 | 8 | **8,85** | **M (5 PR)** | `#1595`, `#1610`, `#1599`, `#1613`, `#1596` |
| **Track 7B-2 — SNAP BI, Peruri e-Meterai & Anti-Oversell Marketplace** | **`v2.3.0` Wave 2 — RELEASED (`2026-12-17`)** | `G9` — Konektor bank/regulasi/marketplace live berbasis sandbox kredensial mitra | 9 | 8 | 8 | 5 | 7 | **7,65** | **M (5 PR)** | `#1626`, `#1633`, `#1627`, `#1631`, `#1628`, `#1632` |
| **Track 8A — On-Premise AI OCR, 3-Way Match & Anomaly Guard** | **`v2.4.0` — RELEASED (`2026-12-18`)** | `G11` — AI proaktif ramah privasi (OCR faktur vendor, toleransi PO-GR-Bill, deteksi anomali) | 9 | 8 | 8 | 8 | 7 | **8,10** | **L (7 PR)** | `#1639`, `#1645`, `#1649`, `#1662`, `#1656`, `#1663`, `#1664` |
| **Track 8B — Visual BPA Rules, Scheduled BI & Custom Fields v2** | **`v2.4.0` — RELEASED (`2026-12-18`)** | `G10` — Otomasi aturan tanpa ubah kode PHP, pengiriman laporan terjadwal & perluasan CF | 8 | 8 | 8 | 9 | 7 | **8,00** | **L (8 PR)** | `#1643`, `#1651`, `#1638`, `#1647`, `#1657`, `#1652`, `#1665`, `#1669` |
| **Track 9A — Parallel Multi-Book, Eliminasi Grup & PSAK 73** | **`v3.0.0` — AKTIF BERIKUTNYA** | `G7` — Akuntansi grup holding/pre-IPO/BUMN setara NetSuite OneWorld & SAP | 10 | 8 | 7 | 9 | 5 | **8,00** | **XL (10 PR)** | `v2.4.0` (konvensi `book_code` tanpa FK tunggal baru) |
| **Track 9B — Shop-Floor Tablet MES, Finite CRP, Process Mfg & ECO** | **`v3.0.0` — AKTIF BERIKUTNYA** | `G12` — Eksekusi lantai pabrik 1-tap, penjadwalan kapasitas terbatas, co/by-product & PLM | 9 | 8 | 7 | 9 | 5 | **7,75** | **XL (9 PR)** | `T7C` (GS1-128 & reservasi stok) |
| **Track 9C — Skala 50 Juta Baris, OpenTelemetry & Paket Audit ITGC** | **`v3.0.0` — AKTIF BERIKUTNYA** | `G8` & `D8` — Pembuktian performa 5–10 tahun operasi & kesiapan audit KAP Big-4 | 8 | 9 | 8 | 9 | 6 | **8,10** | **M (6 PR)** | `T9A` (skema jurnal multi-book final) |

Spesifikasi arsitektur mengikat (`oracle`), dekomposisi 18 PR paralel 3 worker untuk `v2.3.0` Wave 1 (`T7-PRE-PR0` + Track 7A/7B-1/7C), DAG lengkap, dan Non-Goals dirinci pada [v2.3-v3.0-roadmap.md](./v2.3-v3.0-roadmap.md). Status rilis: Track 7A, 7B-1, 7C, 7B-2, 8A, dan 8B **RELEASED (`2026-12-17`–`2026-12-18`)**; milestone aktif berikutnya **`v3.0.0` (Track 9A, Track 9B, Track 9C)**.

### 5.3 Non-Goals Utama

1. **Rewrite ke Laravel Rust (`#816`)** tetap `status:blocked` hingga ekosistem `laravel-rust` stabil (±akhir Jan 2027); bila dievaluasi hanya sebagai *sidecar solver* komputasi berat.
2. **Aplikasi native iOS** tetap ditunda sampai ada kontrak pelanggan korporat yang mewajibkan.
3. **Shared-DB multi-tenant public SaaS** tetap ditolak; arsitektur dipertahankan **single-tenant / multi-company per instalasi**.

---

## 6. Navigasi Dokumen Terkait

- **Peta Jalan Strategis `v2.3.0 → v3.0.0`:** [v2.3-v3.0-roadmap.md](./v2.3-v3.0-roadmap.md) (`v2.3.0` RELEASED `2026-12-17`; `v2.4.0` RELEASED `2026-12-18`; `v3.0.0` aktif berikutnya)
- **Peta Jalan Historis `v1.9.0`–`v2.1.0`:** [v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md)
- **Peta Jalan Fase 1–4 (selesai `92/92` PR):** [module-priority-roadmap.md](./module-priority-roadmap.md)
- **Status Aktual Kodebase:** [IMPLEMENTATION_STATUS.md](../database/IMPLEMENTATION_STATUS.md)
- **Panduan Upgrade `v2.3.0 → v2.4.0`:** [upgrade/v2.3-to-v2.4.md](../upgrade/v2.3-to-v2.4.md)
- **Catatan Rilis:** [CHANGELOG.md](../../CHANGELOG.md)
- **Strategi Diferensiasi AI, Mobile Capacitor & Multi-Company:** [platform-differentiation-strategy.md](./platform-differentiation-strategy.md)
