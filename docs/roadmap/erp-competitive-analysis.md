# Analisis Kompetitif ERP & Kepatuhan Regulasi Indonesia

> **Edisi:** `v1.8.0` — baseline empiris resmi rilis `v1.8.0` ([`6c6c7993`](https://github.com/gmedia/erp/commit/6c6c79934fc885b2bb80cfbd19915ef1611aa33d), `main @ 6c6c7993`, tag `v1.8.0`)  
> **Snapshot pascabiruprint:** `main @ b7dedd6e` (2026-12-11, pra-`v1.9.0`) — pembaruan empiris §1.4 dan skor §4.3; seluruh angka dihitung ulang langsung dari `main`.
> **Baseline historis pembanding:** `v1.4.0` — `HEAD` [`a57cc6bc`](https://github.com/gmedia/erp/commit/a57cc6bcab45367d9e1e8b89d2a34a784d007630) (edisi sebelumnya dokumen ini)  
> **Periode Referensi Benchmark Industri:** `2025–2026`  
> **Catatan Metodologi:** Seluruh angka dan kapabilitas internal ERP ini dihitung langsung dari repositori pada `main @ 6c6c7993` (`v1.8.0`) dan dihitung ulang pada `main @ b7dedd6e` (§1.4); metode hitung dicantumkan pada §1.1 dan §1.4. Penilaian komparatif atau kualitatif terhadap kapabilitas vendor eksternal yang tidak merujuk spesifikasi teknis spesifik ditandai dengan `[inferred]`. Skor pada §4 untuk ERP ini bersandar pada bukti repo; skor pembanding bersifat `[inferred]`.

> **Konteks edisi ini:** Edisi `v1.4.0` menempatkan Tax Engine/Coretax, hulu O2C, WMS, CRM, HRM/Payroll, FX, dan Manufaktur/Subscription sebagai **celah** (`P0`/`P1`/`P2`). Seluruhnya kini telah dikerjakan pada Fase 1–4 (`92/92` PR, lihat [module-priority-roadmap.md](./module-priority-roadmap.md)). Dokumen ini mengukur ulang posisi kompetitif secara jujur dan menurunkan peta jalan lanjutan di [v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md).

---

## 1. Ringkasan Eksekutif & Inventaris Empiris `v1.8.0` + Snapshot Pascabiruprint

ERP ini adalah sistem manajemen sumber daya perusahaan berbasis **Laravel 12 / PHP 8.4, MariaDB, Valkey, MinIO, React + TypeScript + shadcn-ui, serta Capacitor Mobile (Android-first)** yang dirancang untuk operasi **on-premise / self-hosted, multi-cabang, dan multi-perusahaan**. Pada `v1.8.0`, sistem telah menutup seluruh celah komersial dan regulasi yang ditandai `P0`/`P1` pada edisi `v1.4.0`: Tax Engine & ekspor Coretax DJP, Order-to-Cash lengkap, WMS lot/serial/landed cost, CRM, HRM/Payroll (PPh 21 TER & BPJS), multi-currency FX (kurs komersial vs kurs pajak KMK), Treasury, Subscription, Manufaktur/MRP, Proyek/PSA, konsolidasi multi-entitas, serta Webhook & API Key ber-scope. Celah tersisa bergeser dari *kelengkapan modul* ke *kedalaman & ekosistem* (portal eksternal, integrasi bank/payment gateway, WMS bin/wave, manufaktur lanjutan, low-code/BI, mobile offline/iOS, HA tersertifikasi) — lihat §5.2. Snapshot pascabiruprint `main @ b7dedd6e` (§1.4) menambahkan BHC, payment gateway opsional, POS native, portal identity + bank H2H, ULID 52 model legacy, dan HA/DR/ISO; skor 8 dimensi naik `55 → 62` (§4.3).

### 1.1 Tabel Perbandingan Metrik Empiris `v1.4.0` → `v1.8.0`

| Komponen Artefak | Cara Hitung (dapat diulang) | `v1.4.0` (`a57cc6bc`) | `v1.8.0` (`6c6c7993`) | Delta |
|---|---|---:|---:|---:|
| Berkas Rute API | `ls routes/api/*.php \| wc -l` | **74** | **113** | +39 |
| Controller | `find app/Http/Controllers -name '*.php'` (rekursif) | **122** | **208** | +86 |
| Model Eloquent tingkat atas | `ls app/Models/*.php \| wc -l` | **109** | **187** | +78 |
| Model memakai `HasPublicUlid` (URL publik ULID) | model di `app/Models/` yang memakai trait (trait sendiri tidak dihitung) | **5** | **73** `*` | +68 |
| Model stub V2 berstatus DB-only (`0` controller/route/UI) | `rg` referensi di `app/Http/Controllers`, `routes`, `resources/js` | **5** | **0** | −5 |
| Berkas migrasi | `ls database/migrations/*.php \| wc -l` | **157** | **242** | +85 |
| Tabel aktif | `v1.8.0`: `Schema::getTableListing()` unik pada DB hasil `migrate` + seed; `v1.4.0`: nama `Schema::create` unik (bruto, tanpa dikurangi `drop`) | **122** | **201** | +79 |
| Berkas seeder | `find database/seeders -name '*.php'` (rekursif) | **46** | **81** | +35 |
| Entri menu navigasi | baris tabel `menus` setelah `MenuSeeder` | **107** | **158** | +51 |
| Ikon menu tak terdaftar | `npm run check:menu-icons` | n/a | **0 missing** | — |
| Halaman React | `find resources/js/pages -name '*.tsx'` | **114** | **159** | +45 |
| Panduan Pengguna | `ls docs/user-guide-*.md \| wc -l` | **62** | **74** | +12 |
| Tool Asisten AI aktif (terdaftar di `AssistantServiceProvider`) | `Tool::class` pada provider | **11** | **24** | +13 |
| Berkas layanan Asisten AI | `find app/Services/Assistant -name '*.php'` | **55** | **72** | +17 |
| Berkas Pest (`tests/Feature` + `tests/Unit`) | `find … -name '*.php'` (`967` di antaranya `*Test.php`) | **859** | **974** | +115 |
| Spec Playwright Web E2E | `find tests/e2e -name '*.spec.ts'` | **258** | **294** | +36 |
| Spec Android E2E | `find tests/e2e-android -name '*.spec.ts'` | **3** | **3** | 0 |
| Shard E2E Octane Swoole (mingguan) | `.github/workflows/e2e-octane.yml` (matrix `shard: [1..6]`) | — | **6/6 hijau** (`CHANGELOG.md` `v1.8.0`) | — |
| Audit keamanan pra-rilis | Gelombang S1–S4 (issue [#1178](https://github.com/gmedia/erp/issues/1178)–[#1181](https://github.com/gmedia/erp/issues/1181)); PR #1184, #1186, #1188, #1189 | — | **Seluruh temuan tertutup (`16/16`)** `**` | — |

`*` **Catatan hitung `HasPublicUlid`:** `rg -l HasPublicUlid app/Models` menghasilkan **74** berkas karena ikut menghitung berkas trait `app/Models/Concerns/HasPublicUlid.php`; kelas model yang memakainya berjumlah **73** (angka `74` pada `CHANGELOG.md` `v1.8.0` mengikuti hitungan berkas). Sisanya (`187 − 73 = 114`) adalah model tanpa ULID publik, termasuk **52 model legacy ber-route API** yang dijadwalkan pada Track 5A ([v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md)).  
`**` **Catatan audit `16/16`:** rincian temuan per butir tidak terdokumentasi di repositori; angka `16/16` mengikuti ringkasan audit pra-rilis pada brief issue [#1190](https://github.com/gmedia/erp/issues/1190). Bukti yang dapat diverifikasi di repo: ke-4 gelombang audit di atas berstatus *merged/closed* dan memiliki Pest regresi di `tests/Feature/Security/` (`4` berkas). Hitungan `16` yang terkait dan **dapat** diverifikasi adalah **16 tool Asisten AI** yang diperkeras terhadap kebocoran lintas perusahaan pada [#1178](https://github.com/gmedia/erp/issues/1178).

### 1.2 Kapabilitas Kelas Produksi `v1.8.0`

1. **R2R, Multi-Currency & Konsolidasi:** COA multi-versi, `Budget`, `BankReconciliation`, `PeriodClosing`, kliring antar-cabang `1999-IBC` ([panduan](../user-guide-inter-branch-clearing.md)), kurs bertanggal efektif dengan pemisahan kurs komersial dan kurs pajak `tax_kmk` (`app/Models/ExchangeRate.php`), revaluasi FX (`FxRevaluation`), multi-company (`Company` aktif di controller/route/UI), intercompany + aturan eliminasi, dan engine konsolidasi ([panduan](../user-guide-multi-currency.md), [panduan konsolidasi](../user-guide-multi-entity-consolidation.md)). **Kebijakan IDR-only edisi `v1.4.0` tidak berlaku lagi.**
2. **P2P & Persediaan:** PR → PO → GR → Supplier Return → Supplier Bill → AP Payment dengan auto-posting jurnal; `stock_movements` per `warehouse_id` dengan *moving average*; transfer, penyesuaian, stocktake; **WMS lanjutan**: `ProductLot`, `ProductSerial`, alokasi FIFO/FEFO (`AllocateStockLotsService`), `LandedCost`, `WarehouseReorderPoint`, dan pencarian barcode (`routes/api/wms-barcode.php`) — [panduan](../user-guide-wms-advanced.md).
3. **O2C & Pajak:** `SalesQuotation` → `SalesOrder` → `DeliveryOrder` (jurnal HPP) → `CustomerInvoice` → `ArReceipt` / `SalesReturn` + `CreditNote`, jalur jasa non-stok (milestone billing), `document_sequences`, `ProductPrice` V2 ([panduan O2C](../user-guide-sales-o2c.md)). Tax Engine data-driven (`TaxRule`, `TaxDocumentLine` dengan `dpp_multiplier_snapshot`), `TaxInvoice` (Faktur Pajak/Pengganti/Nota Retur), `WithholdingTaxSlip`, ekspor Coretax XML/CSV ([panduan pajak](../user-guide-tax-coretax.md)).
4. **HRM, Payroll & Treasury:** absensi/shift, cuti, lembur, `PayrollRun` dengan **PPh 21 TER** (`Pph21TerBracket`) & **BPJS** (`BpjsRateConfig`), ESS, jurnal beban gaji; kas kecil, klaim biaya, uang muka, dan proyeksi arus kas ([HRM & Payroll](../user-guide-hrm-payroll.md), [Treasury](../user-guide-treasury-expense.md)).
5. **CRM, Subscription, Manufaktur & Proyek:** `CrmLead`/`CrmOpportunity`/`CrmActivity` di atas mesin `Pipeline`; `SubscriptionPlan`/`CustomerSubscription` dengan *deferred revenue*; BOM berversi, `ProductionOrder`, MRP; `Project` (WBS, timesheet, pengakuan pendapatan) — panduan: [CRM](../user-guide-crm.md), [Subscription](../user-guide-subscriptions.md), [Manufaktur & MRP](../user-guide-manufacturing-mrp.md), [Proyek & PSA](../user-guide-projects-psa.md).
6. **Platform & Integrasi:** Outbound Webhook (HMAC-SHA256 + penjaga SSRF) dan **API Key ber-scope** (`/api/external/v1`) — [panduan](../user-guide-webhooks-api-keys.md); `Pipeline` + `ApprovalFlow` berdelegasi; `AuditLog` dan `SecurityLog`; unggahan chunk lewat backend; mobile Capacitor v8 Android dengan build per perusahaan ([panduan build](../mobile-multi-company-build.md)).
7. **Asisten AI Tersemat On-Premise:** `72` berkas layanan (`app/Services/Assistant/`), **24 tool** berizin RBAC (termasuk draf aksi, ringkasan pajak/payroll/konsolidasi/proyek), `AssistantUrlGuard` (SSRF), `PersonPseudonymizer`, dan mode BYO/self-hosted LLM ([panduan](../user-guide-ai-assistant.md), [desain](../ai-assistant-design.md)).

### 1.3 Kualitas, Skala Uji & Keamanan `v1.8.0`

- **Pest:** `974` berkas PHP di `tests/Feature` + `tests/Unit` (`+115` dari `v1.4.0`); **Playwright Web:** `294` spec (`+36`); **Android:** `3` spec; **Octane Swoole E2E:** `6/6` shard hijau.
- **Isolasi multi-perusahaan & cabang** ditegakkan di controller Fase 1–3, `ResolvesBranchScope`, dan 16 tool Asisten (`tests/Feature/Security/`).
- **Pengerasan lain:** allowlist ekstensi & validator SVG pada unggah chunk, perbaikan XSS cetak QR aset, berkas ekspor CoreTax pada disk privat, masking password SMTP, penjaga ZIP-bomb impor XLSX, allowlist action Pipeline, isolasi delegasi approval, SoD Cuti/Lembur, serta penjaga SSRF & eksfiltrasi API key pada Asisten.

### 1.4 Snapshot Empiris Pascabiruprint: `v1.8.0` → `main @ b7dedd6e`

Snapshot ini dihitung ulang langsung dari `main @ b7dedd6e` (2026-12-11) setelah track pascabiruprint ter-merge. Metode hitung sama dengan §1.1; angka `v1.8.0` dipertahankan sebagai pembanding.

| Komponen Artefak | Cara Hitung (dapat diulang) | `v1.8.0` | `b7dedd6e` | Delta |
|---|---|---:|---:|---:|
| Berkas Rute API | `find routes/api -name '*.php' \| wc -l` | **113** | **119** | +6 |
| Controller | `find app/Http/Controllers -name '*.php'` (rekursif) | **208** | **227** | +19 |
| Model Eloquent tingkat atas | `find app/Models -maxdepth 1 -name '*.php' \| wc -l` | **187** | **204** | +17 |
| Model memakai `HasPublicUlid` | `rg -l 'HasPublicUlid' app/Models` tanpa berkas trait | **73** | **138** | +65 |
| Berkas migrasi | `find database/migrations -name '*.php' \| wc -l` | **242** | **273** | +31 |
| Tabel aktif | `Schema::getTableListing()` pada DB bersih hasil `migrate` + seed (`199` tabel app aktif + `migrations` + `sqlite_sequence` = `201` di `v1.8.0`, `+17` tabel baru tanpa `drop` di `6c6c7993..b7dedd6e` = `218`; pada MariaDB bersih tanpa `sqlite_sequence`: `200 → 217`) | **201** | **218** | +17 |
| Berkas seeder | `find database/seeders -name '*.php'` (rekursif) | **81** | **85** | +4 |
| Entri menu navigasi | baris tabel `menus` setelah `MenuSeeder` | **158** | **167** | +9 |
| Ikon menu tak terdaftar | `npm run check:menu-icons` | **0 missing** | **0 missing** (`97` ikon) | — |
| Halaman React | `find resources/js/pages -name '*.tsx'` | **159** | **166** | +7 |
| Panduan Pengguna | `find docs -name 'user-guide-*.md' \| wc -l` | **74** | **77** | +3 |
| Tool Asisten AI aktif | `Tool::class` pada `AssistantServiceProvider` | **24** | **25** | +1 |
| Berkas layanan Asisten AI | `find app/Services/Assistant -name '*.php'` | **72** | **73** | +1 |
| Berkas Pest (`tests/Feature` + `tests/Unit`) | `find … -name '*.php'` (`*Test.php` di dalam kurung) | **974** (`967`) | **1.022** (`1.015`) | +48 |
| Spec Playwright Web E2E | `find tests/e2e -name '*.spec.ts'` | **294** | **298** | +4 |
| Spec Android E2E | `find tests/e2e-android -name '*.spec.ts'` | **3** | **3** | 0 |

**Catatan hitung `HasPublicUlid` (138):** `73` model pada `v1.8.0` + `52` model legacy Track 5A + `13` model baru (POS, payment gateway, portal, AP disbursement, BHC). Dari `204` model top-level, **66** belum memakai ULID publik; **seluruh 52 model legacy ber-route API sudah dimigrasikan** dan dijaga `All52LegacyModelsPublicUlidAuditTest`.

**Track pascabiruprint yang terverifikasi di `main`:**

- **Business Health Check & Executive Board PDF** (`BHC-PR1..7`, `7/7` cakupan dalam `6` PR; #1198, #1205, #1214, #1220, #1226 [menggabungkan `BHC-PR5` zero-PII AI enricher + `BHC-PR6` API/PDF], #1230): 6 dimensi/24 indikator, profil industri, rekomendasi prioritas, ekspor PDF direksi (Dompdf `isRemoteEnabled=false`, `isPhpEnabled=false`, `chroot=base_path('public')`).
- **Payment Gateway opsional** (`T5B-PG-PR1..7`, `7/7` PR; #1199, #1204, #1207, #1209, #1213, #1218, #1228): adapter Xendit & Duitku (`is_active=false` bawaan), VA/QRIS, webhook bertanda tangan, MDR `52210` via kliring dua-tahap `11130`.
- **Track 5A — ULID 52 model legacy** (`T5A-PR1..12`, `12/12` slot blueprint dalam `15` PR; #1197, #1221, #1233, #1235, #1237, #1239, #1240, #1243, #1245, #1247, #1266, #1279, #1280, #1298, #1306 — Wave 1 dipecah 4 PR `#1221, #1233, #1235, #1237`, Wave 4 dipecah 3 PR `#1279, #1280, #1298`, ditambah PR fix uji `#1266`).
- **Track 5D — HA, read-replica, dual-bucket MinIO, multi-node Octane, ISO 27001 & DR teruji** (`T5D-PR1..6`, `6/6` item blueprint dalam `7` PR; #1201, #1216, #1287, #1288, #1289, #1290, #1291 — `T5D-PR3` dipecah menjadi `#1201` isolasi bucket MinIO + `#1216` cutover aset merek).
- **Track 6C — POS ritel native** (`T6C-POS-PR1..14`, `14/14` cakupan dalam `13` PR; #1249, #1251, #1253, #1254, #1257, #1258, #1264 [menggabungkan `T6C-POS-PR7+PR8`], #1267, #1269, #1272, #1273, #1274, #1275): `/api/pos/v1`, 10 tabel POS, `pos_stock_variances` + kliring `21160`, Digunggung/B2B CoreTax, back-office & E2E; klien Flutter *white-label* fork `gmedia/erp-pos-client` (PR #1–#6).
- **Track 5B — sebagian** (`T5B-PR1` #1297 identitas portal; `T5B-PR10` #1313 batch ekspor bank H2H AP). Sisa portal/bank/PJAP masih dalam antrean merge.

### 1.5 Snapshot Empiris Rilis `v1.9.0` (`main @ 71324628`, 2026-12-13)

Dihitung ulang langsung dari `main @ 71324628` dengan perintah yang sama seperti §1.1 dan §1.4 (rekursif kecuali disebut). Hanya kapabilitas yang sudah ter-merge di repositori yang dicatat; tidak ada klaim pasar atau kepatuhan di luar bukti repo.

| Komponen Artefak | Cara Hitung (dapat diulang) | `b7dedd6e` | `71324628` | Delta |
|---|---|---:|---:|---:|
| Berkas Rute API | `find routes/api -name '*.php' \| wc -l` | **119** | **127** | +8 |
| Model Eloquent (rekursif) | `find app/Models -name '*.php' \| wc -l` | **204** (tingkat atas) | **236** (tingkat atas `225`) | — (metode berbeda; lihat catatan) |
| Model memakai `HasPublicUlid` | `rg -l 'HasPublicUlid' app/Models` tanpa berkas trait | **138** | **157** | +19 |
| Berkas migrasi | `find database/migrations -name '*.php' \| wc -l` | **273** | **305** | +32 |
| Berkas seeder (rekursif) | `find database/seeders -name '*.php' \| wc -l` | **85** | **88** | +3 |
| Entri menu navigasi | baris tabel `menus` setelah `MenuSeeder` | **167** | **175** | +8 |
| Panduan Pengguna | `find docs -name 'user-guide-*.md' \| wc -l` | **77** | **80** | +3 |
| Berkas Pest (`tests/Feature` + `tests/Unit`) | `find … -name '*Test.php'` | **1.015** | **1.039** | +24 |
| Direktori E2E (tingkat pertama) | `find tests/e2e -mindepth 1 -maxdepth 1 -type d \| wc -l` | — | **146** | — |

**Catatan metode:** angka `204`/`236` berbeda karena baseline `§1.4` memakai `-maxdepth 1` sedangkan baris `v1.9.0` memakai rekursif. Dengan metode yang sama (tingkat atas), model naik `204 → 225`. Untuk perbandingan lintas rilis gunakan metode yang sama pada kedua sisi.

**Yang terverifikasi di repositori sampai `v1.9.0`:**

- **Track 5A (ULID):** seluruh 52 model legacy ber-route API memakai `ulid` (`T5A-PR1..12`, #1306 audit).
- **Track 5B:** portal pelanggan & vendor, payment gateway (Xendit & Duitku, nonaktif bawaan), bank H2H (ekspor AP, impor statement, auto-match), PJAP/CoreTax API opsional, dan hardening lintas-tenant (`T5B-PR12`).
- **Track 5C-1 (WMS):** bin/rack/zone, directed putaway, wave & batch picking, pick-list, UI pemindai mobile, laporan okupansi bin (`T5C1-PR1..7`).
- **Track 5D:** replika baca MariaDB opsional, isolasi bucket publik/privat MinIO, blueprint dan uji Octane multi-node, pemetaan ISO/IEC 27001:2022, dan runbook DR teruji (#1287, #1201/#1216, #1281/#1288, #1283/#1289, #1284/#1290, #1285/#1291).
- **Track 6B (manufaktur lanjutan):** pusat kerja dan routing, CRP, inspeksi QC dan karantina lot, subkontrak, varians biaya standar vs aktual, UI, seeder dan E2E (`T6B-PR1..9`).
- **Track 6C (POS ritel, progres):** backend `/api/pos/v1`, shift, pembayaran, refund dengan SoD, offline order sync dengan kliring `21160`, pajak Digunggung & B2B CoreTax, serta back-office dan E2E (`T6C-POS-PR1..14`). **Belum selesai:** CRM omnichannel, field sales GPS check-in, dan marketplace (bagian 6C yang belum dikerjakan).

**Belum dimulai pada `v1.9.0` (tidak diklaim sebagai kapabilitas):**

- **Track 5C-2 (mobile offline-first):** `T5C2-PR1..3` dan `PR7` belum ada; iOS (`PR4–PR6`) ditunda oleh keputusan pemilik `2026-12-13` dan masuk backlog pasca-`v1.9.0`.
- **Track 6A (custom fields, pivot BI builder):** menunggu persetujuan pemilik.
- **Track 6D (HRM talent & absensi biometrik):** belum dimulai.

**17 tabel baru (`201 + 17 = 218`, tanpa tabel di-drop di `6c6c7993..b7dedd6e`):** `business_health_checks`, `payment_gateway_configs`, `payment_intents`, `payment_webhook_events`, `portal_accounts`, `ap_disbursement_batches`, `ap_disbursement_batch_items`, `pos_terminals`, `pos_auth_sessions`, `pos_shifts`, `pos_orders`, `pos_order_items`, `pos_payments`, `pos_refunds`, `pos_refund_items`, `pos_cash_movements`, `pos_stock_variances`.

---

## 2. Profil 5 Edisi ERP Pembanding Terkunci (`2025–2026`)

Benchmark disusun terhadap lima edisi ERP yang umum dievaluasi oleh organisasi UKM hingga menengah-atas dan korporasi di Indonesia pada periode referensi **2025–2026**.

### 2.1 Oracle NetSuite OneWorld
- **Target Pasar:** Perusahaan menengah hingga *upper-mid* dan anak usaha multinasional (*fast-growing mid-market* hingga korporasi multi-negara).
- **Model Deployment & Lisensi:** *True Multi-Tenant SaaS* (Cloud-only); lisensi langganan tahunan berbasis *platform fee* + jumlah *seat* pengguna + modul tambahan (*add-on* SuiteBilling, WMS, OneWorld, PSA).
- **Kekuatan Inti:** Konsolidasi multi-entitas/multi-mata uang secara *real-time* via **OneWorld**; alur terpadu R2R/P2P/O2C; manajemen langganan (*SuiteBilling*); *Professional Services Automation* (PSA); WMS dengan *landed cost*; serta kapabilitas AI generatif (*NetSuite Text Enhance* & asisten analitik) `[inferred]`.
- **Postur Kepatuhan Indonesia:** Mendukung akuntansi multi-mata uang dan pelaporan grup berstandar IFRS/PSAK secara arsitektural, tetapi kepatuhan pajak lokal spesifik Indonesia (ekspor Coretax DJP, Faktur Pajak, PPh 21 TER, BPJS) umumnya memerlukan modul lokalisasi mitra (*SuiteApp* pihak ketiga) atau integrasi PJAP `[inferred]`.

### 2.2 SAP S/4HANA Cloud (Public / Grow)
- **Target Pasar:** Perusahaan menengah-atas yang tumbuh cepat (*GROW with SAP* / *Public Edition*) hingga korporasi besar/multinasional (*Private Cloud* sebagai opsi perluasan).
- **Model Deployment & Lisensi:** *SaaS Public Cloud* dengan pembaruan standar otomatis (*clean core*); skema langganan berbasis paket *Full Use Equivalent* (FUE) dan kontrak multi-tahun.
- **Kekuatan Inti:** *Universal Journal* (penyatuan FI/CO secara *real-time*), rantai pasok & manufaktur mendalam (MM/EWM, PP/QM, SD), manajemen proyek (PS/EPPM), manajemen kas/treasury korporat, integrasi *SuccessFactors* untuk HCM, serta asisten AI **SAP Joule** `[inferred]`.
- **Postur Kepatuhan Indonesia:** SAP menyediakan kerangka lokalisasi global (*Document and Reporting Compliance* / DRC) untuk berbagai yurisdiksi, namun implementasi detail e-Faktur/Coretax DJP, PPh 21 TER, dan BPJS di Indonesia umumnya membutuhkan konfigurasi konsultan lokalisasi atau konektor mitra bersertifikat, dengan biaya implementasi dan TCO yang tinggi untuk segmen UKM–menengah `[inferred]`.

### 2.3 Microsoft Dynamics 365 Business Central *(serta catatan pembeda Enterprise F&O)*
- **Target Pasar:** Segmen UKM hingga menengah (*SMB–Mid-Market*) yang mengandalkan ekosistem Microsoft 365, Teams, dan Power BI. *(Catatan pembeda: untuk operasi manufaktur kompleks multi-pabrik, rantai pasok global berskala besar, dan konsolidasi korporat lintas benua, Microsoft memosisikan edisi terpisah yakni **Dynamics 365 Finance & Supply Chain Management / F&O**, yang memiliki TCO, kompleksitas implementasi, dan skema lisensi per-user jauh lebih tinggi daripada Business Central).*
- **Model Deployment & Lisensi:** *Cloud SaaS* utama (tersedia opsi *on-premise* terbatas untuk transisi warisan pada edisi tertentu), berbasis langganan *per-user/month* (Essential/Premium + Team Member).
- **Kekuatan Inti:** Integrasi native dengan Excel, Outlook, Teams, dan Power BI; manajemen keuangan, P2P, O2C, perakitan/manufaktur ringan–menengah (pada paket Premium), manajemen proyek dasar, serta asisten **Copilot** untuk draf dokumen, rekonsiliasi, dan ringkasan data `[inferred]`.
- **Postur Kepatuhan Indonesia:** Mesin pajak/VAT dasar cukup fleksibel, namun format pelaporan pajak Indonesia (Coretax DJP, e-Bupot, PPh 21 TER, BPJS) tidak seluruhnya tersedia *out-of-the-box* secara native tanpa ekstensi *AppSource* mitra lokal Indonesia `[inferred]`.

### 2.4 Odoo Enterprise / SaaS (v18/19) *(serta catatan Community vs Enterprise/SaaS)*
- **Target Pasar:** Startup, UKM, hingga perusahaan menengah lintas industri yang mengutamakan fleksibilitas modular dan kecepatan implementasi.
- **Model Deployment & Lisensi:** *Odoo Online (SaaS)*, *Odoo.sh*, atau *On-Premise* untuk edisi **Enterprise** (berbasis biaya langganan *per-user/month*). *(Catatan trade-off: **Odoo Community** gratis dan open-source, tetapi tidak menyertakan modul kunci bisnis seperti Accounting penuh, Studio, Barcode WMS UI, Helpdesk, Payroll, MRP lanjutan, maupun dukungan resmi — sehingga dalam praktik komersial Indonesia dibandingkan terhadap edisi **Odoo Enterprise/SaaS v18/19**).*
- **Kekuatan Inti:** UX modular terpadu ("Lego"): CRM, Sales/Quotation, Subscriptions, Inventory dengan *barcode*, *lot/serial*, FEFO/FIFO, MRP, POS, eCommerce, dan Accounting yang saling terhubung erat dengan ekosistem aplikasi komunitas yang luas `[inferred]`.
- **Postur Kepatuhan Indonesia:** Tersedia paket lokalisasi COA dasar Indonesia (`l10n_id`) serta dukungan faktur pajak berbasis komunitas/mitra, namun adaptasi penuh **Coretax DJP**, PPh 21 TER, BPJS, serta penyesuaian skema pajak terbaru (seperti PMK 131/2024) sangat bergantung pada pembaruan versi atau modul kustomisasi mitra lokal `[inferred]`.

### 2.5 HashMicro Core
- **Target Pasar:** Perusahaan UKM hingga menengah-atas di Indonesia dan Asia Tenggara (khususnya sektor distribusi, manufaktur lokal, konstruksi, ritel, dan jasa).
- **Model Deployment & Lisensi:** Umumnya *Cloud* atau *Private Cloud/On-Premise* dengan proposisi nilai utama **model lisensi *unlimited users*** berbasis paket modul dan biaya implementasi.
- **Kekuatan Inti:** Kedalaman adaptasi praktik bisnis Indonesia: CRM lapangan dengan pelacakan GPS, WMS dengan pemindaian *barcode*, akuntansi dan HPP manufaktur lokal, serta modul HRM & *Payroll* terintegrasi `[inferred]`.
- **Postur Kepatuhan Indonesia:** Menjadikan lokalisasi regulasi Indonesia sebagai nilai jual inti — mencakup integrasi e-Faktur/Coretax DJP, perhitungan PPN/PPh, **PPh 21 TER**, serta **BPJS Kesehatan & Ketenagakerjaan** secara native untuk pasar domestik `[inferred]`.

---

## 3. Matriks Komparatif 12 Domain

Label posisi jujur ERP ini pada snapshot pascabiruprint (`v1.8.0` + `main @ b7dedd6e`, menggantikan skala `P0/P1/P2` edisi `v1.4.0`):
- **Unggul**: keunggulan struktural yang sulit/mahal ditiru kompetitor pada model lisensi mereka.
- **Paritas Kuat**: fungsi inti setara ERP menengah, dengan bukti kode dan uji di repo.
- **Paritas Menengah**: fungsi inti tersedia dan teruji, tetapi kedalaman/ekosistem di bawah pemimpin pasar.
- **Tertinggal**: celah nyata yang dijadwalkan pada [v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md).

Kolom kompetitor seluruhnya bersifat kualitatif `[inferred]` (periode `2025–2026`) kecuali dinyatakan lain; kolom ERP ini bersandar pada bukti repo.

| # | Domain | ERP Ini (`v1.8.0` + pascabiruprint `b7dedd6e`) | NetSuite OneWorld | SAP S/4HANA Cloud | Dynamics 365 BC *(F&O note)* | Odoo Enterprise/SaaS (v18/19) | HashMicro Core | Posisi (snapshot `b7dedd6e`) |
|---|---|---|---|---|---|---|---|---|
| 1 | **R2R, Multi-Currency FX & Multi-Entity** | COA multi-versi, `Budget`, rekonsiliasi bank, `PeriodClosing`, `1999-IBC`; **kini** multi-currency (kurs komersial vs `tax_kmk`), `FxRevaluation`, multi-company, intercompany, konsolidasi. *(`v1.4.0`: IDR-only, 1 perusahaan — celah `P1`/`P2` tertutup.)* | Konsolidasi multi-entitas/multi-currency *real-time* sebagai fitur inti `[inferred]` | *Universal Journal*, buku paralel, konsolidasi grup `[inferred]` | Multi-currency + *inter-company*; konsolidasi korporat lebih kuat di F&O `[inferred]` | Multi-company + multi-currency; konsolidasi lanjutan sering via modul tambahan `[inferred]` | Multi-cabang/perusahaan sesuai paket `[inferred]` | **Paritas Menengah** *(fungsi lengkap; belum ada buku paralel/IFRS multi-ledger penuh dan portal grup)* |
| 2 | **P2P (Purchasing & AP)** | PR → PO → GR → Return → Bill → AP Payment + auto-posting, approval berjenjang, laporan status PO/AP. Belum ada portal vendor. | P2P + *3-way match* + portal vendor `[inferred]` | Sourcing/contract mendalam `[inferred]` | P2P + *approval* `[inferred]` | P2P + *blanket order* `[inferred]` | P2P + portal supplier `[inferred]` | **Paritas Kuat** *(portal vendor = celah, Track 5B)* |
| 3 | **O2C (Quotation → SO → DO → Invoice → Return)** | **Kini lengkap:** `SalesQuotation`, `SalesOrder` (batas kredit, reservasi stok), `DeliveryOrder` (HPP), `SalesReturn`, `CreditNote`, jalur jasa/milestone, `ProductPrice` V2; **pascabiruprint** menambah payment gateway opsional (VA/QRIS Xendit/Duitku) + kliring `11130`/`52210` dan fondasi portal pelanggan (Track 5B). *(`v1.4.0`: terputus di hulu, `P0`.)* | O2C terpadu + *revenue recognition* `[inferred]` | SD end-to-end + ATP `[inferred]` | O2C lengkap `[inferred]` | O2C cepat + portal tanda tangan online `[inferred]` | O2C lokal + Surat Jalan `[inferred]` | **Paritas Kuat** *(payment gateway opsional tersedia; alur portal pelanggan penuh masih Track 5B)* |
| 4 | **Tax Engine & Coretax DJP** | **Kini terimplementasi:** `TaxRule` bertanggal efektif, `dpp_multiplier_snapshot` (DPP Nilai Lain), `TaxInvoice` (Normal/Pengganti/Nota Retur), `WithholdingTaxSlip`, ekspor Coretax XML/CSV mandiri + gerbang tinjau konsultan pajak (U6); **pascabiruprint** menambah integrasi pajak POS Digunggung & B2B CoreTax. *(`v1.4.0`: minimal, `P0`.)* | *SuiteTax* global; Coretax ID via *SuiteApp*/mitra `[inferred]` | Kerangka DRC global; Coretax ID via mitra `[inferred]` | VAT/WHT dasar; Coretax via ekstensi mitra `[inferred]` | `l10n_id` dasar; Coretax/PMK terbaru via mitra `[inferred]` | Native e-Faktur/Coretax & PPh lokal `[inferred]` | **Paritas Kuat** *(tanpa konektor PJAP/CoreTax API langsung — Track 5B)* |
| 5 | **WMS & Inventory Depth** | **Kini:** `ProductLot`, `ProductSerial`, alokasi FIFO/FEFO, `LandedCost`, `WarehouseReorderPoint`, pencarian barcode, multi-gudang + transfer in-transit. **Belum:** bin/rack/zone, directed putaway, wave/batch picking, scanner RF. | WMS + *bin*, *lot/serial*, *landed cost* `[inferred]` | EWM sangat mendalam `[inferred]` | *Bin*, *lot/serial*, FEFO *(F&O untuk WMS lanjutan)* `[inferred]` | Barcode UI kuat + lot/serial, *routes* `[inferred]` | WMS + barcode + lot/expiry `[inferred]` | **Paritas Menengah** *(Track 5C)* |
| 6 | **CRM & Sales Pipeline** | **Kini:** `CrmLead`, `CrmOpportunity`, `CrmActivity` di atas `Pipeline`, konversi ke `SalesQuotation`, tool AI ringkasan. **Belum:** inbox omnichannel (WhatsApp/Email), check-in GPS sales lapangan. | CRM + *forecasting* `[inferred]` | *Sales Cloud* terpisah `[inferred]` | Integrasi *Dynamics 365 Sales* `[inferred]` | CRM kanban populer `[inferred]` | CRM lapangan + *check-in* GPS `[inferred]` | **Paritas Menengah** *(Track 6C)* |
| 7 | **HRM & Payroll Indonesia** | **Kini:** absensi + `WorkShift`, cuti, lembur, `PayrollRun` dengan **PPh 21 TER** & **BPJS** data-driven, slip, ESS, jurnal gaji, bukti potong. **Belum:** rekrutmen/ATS, KPI/penilaian kinerja, penjadwalan shift kompleks, konektor mesin absensi. | *SuitePeople*, payroll ID via pihak ketiga `[inferred]` | *SuccessFactors* + mitra payroll ID `[inferred]` | Payroll via ekstensi mitra `[inferred]` | HR luas; payroll ID via modul mitra `[inferred]` | Native HRM + payroll ID + absensi `[inferred]` | **Paritas Kuat** *(inti payroll/BPJS)* / **Tertinggal** *(talent & biometrik, Track 6D)* |
| 8 | **Manufacturing & Subscription Billing** | **Kini:** BOM berversi, `ProductionOrder`, MRP, `SubscriptionPlan`/`CustomerSubscription`, *deferred revenue*, MRR/ARR. **Belum:** work center, routing, CRP kapasitas, QC inspeksi, subkontrak, varians biaya standar vs aktual. | *SuiteBilling* matang + manufaktur ringan `[inferred]` | PP/QM industri berat `[inferred]` | Assembly/Production Orders (Premium) `[inferred]` | MRP + Shop Floor + *Subscriptions* matang `[inferred]` | MRP + HPP manufaktur lokal `[inferred]` | **Paritas Menengah** *(subscription kuat; manufaktur lanjutan = Track 6B)* |
| 9 | **EAM & Fleet Management** | `Asset` lengkap (mutasi, pemeliharaan, stocktake, penyusutan) + `VehicleLoan` dengan **QR security checkpoint**. Tidak berubah dari `v1.4.0`. | Fixed Assets standar `[inferred]` | Asset Accounting + EAM korporat `[inferred]` | Fixed Assets standar `[inferred]` | Assets + *Fleet* dasar `[inferred]` | Fixed Assets + *Fleet* `[inferred]` | **Unggul** |
| 10 | **PSA, Treasury & Proyek** | **Kini:** `Project` (WBS, timesheet, pengakuan pendapatan), kas kecil, klaim biaya, uang muka, proyeksi arus kas; **pascabiruprint** menambah batch ekspor instruksi bank H2H untuk AP (maker-checker, checksum SHA-256, disk privat). *(`v1.4.0`: tidak ada, `P2`.)* | PSA + Treasury matang `[inferred]` | EPPM + Treasury korporat `[inferred]` | Modul *Project/Timesheet* `[inferred]` | Project/Timesheet `[inferred]` | Proyek konstruksi/jasa `[inferred]` | **Paritas Kuat** *(bank H2H batch AP tersedia; impor statement/auto-match & PJAP tetap Track 5B)* |
| 11 | **Embedded AI, Mobile & Integrasi** | **Asisten AI** `73` berkas / **25 tool** RBAC, `AssistantUrlGuard`, `PersonPseudonymizer`, BYO/self-hosted LLM; **Capacitor Android** per perusahaan + FCM; **Webhook HMAC + API Key ber-scope**; **pascabiruprint** menambah API POS `/api/pos/v1`, identitas portal eksternal, dan klien Flutter POS *white-label*. **Belum:** iOS, mode offline-first, alur portal penuh/PJAP. | AI terikat cloud Oracle `[inferred]` | *Joule* terikat cloud SAP `[inferred]` | *Copilot* terikat cloud Microsoft `[inferred]` | AI via konektor eksternal; app mobile resmi iOS/Android `[inferred]` | Belum menonjolkan AI self-hosted `[inferred]` | **Unggul** *(AI on-premise, API & POS)* / **Tertinggal** *(iOS & offline)* |
| 12 | **Keamanan, Arsitektur & TCO** *(domain baru)* | 100% on-premise, **nol biaya per-seat**, Laravel Octane (Swoole) lulus `6/6` shard E2E; audit keamanan 4 gelombang (isolasi company/cabang, SoD, SSRF, unggah, XSS); **pascabiruprint** menambah blueprint HA multi-node + read-replica, dual-bucket MinIO, E2E Octane multi-node, pemetaan ISO/IEC 27001:2022, runbook DR teruji, retensi fiskal `10` tahun, dan `138` model ULID publik. **Belum:** sertifikasi ISO/audit eksternal. | SaaS multi-tenant; SOC/ISO oleh vendor, biaya per-seat tinggi `[inferred]` | SaaS; sertifikasi vendor matang, TCO tinggi `[inferred]` | SaaS; sertifikasi vendor, lisensi per-user `[inferred]` | SaaS atau on-premise Enterprise; lisensi per-user `[inferred]` | Cloud/private cloud; lisensi *unlimited user* per paket `[inferred]` | **Unggul** *(TCO & kedaulatan data)* / **Paritas Menengah** *(HA/ISO blueprint teruji; sertifikasi eksternal belum)* |

> **Catatan snapshot:** tabel §3 memperbarui kolom "ERP Ini" dan "Posisi" ke snapshot pascabiruprint (`main @ b7dedd6e`), sedangkan §3.1 tetap mencatat evolusi murni `v1.4.0 → v1.8.0` (`6c6c7993`). Kolom kompetitor tetap `[inferred]`.

### 3.1 Evolusi Posisi `v1.4.0` → `v1.8.0`

| Domain | `v1.4.0` (`a57cc6bc`) | `v1.8.0` (`6c6c7993`) |
|---|---|---|
| 1 R2R/FX/Multi-Entity | `P1` (IDR-only) + `P2` (1 perusahaan) | Paritas Menengah |
| 2 P2P | Keunggulan / Paritas | Paritas Kuat |
| 3 O2C | `P0` | Paritas Kuat |
| 4 Tax & Coretax | `P0` | Paritas Kuat |
| 5 WMS | `P1` | Paritas Menengah |
| 6 CRM | `P1` | Paritas Menengah |
| 7 HRM & Payroll | `P1` | Paritas Kuat (inti) / Tertinggal (talent & biometrik) |
| 8 Manufaktur & Subscription | `P2` (stub DB) | Paritas Menengah |
| 9 EAM & Fleet | Keunggulan | Unggul |
| 10 PSA/Treasury/Proyek | `P2` | Paritas Menengah |
| 11 AI, Mobile & Integrasi | Keunggulan | Unggul (AI/API) / Tertinggal (iOS & offline) |
| 12 Keamanan, Arsitektur & TCO | (belum dinilai) | Unggul (TCO) / Tertinggal (HA & sertifikasi) |

---

## 4. Skor Obyektif 8 Dimensi & Kepatuhan 7 Pilar Regulasi Indonesia

### 4.1 Skor 8 Dimensi (Skala 1–10)

**Konteks penilaian:** perusahaan Indonesia segmen UKM hingga menengah-atas (distribusi/trading, jasa/operasional, multi-cabang). Skor `10` = terbaik di kelasnya untuk konteks tersebut; skor bukan ukuran mutlak mutu produk. **Skor ERP ini** berdasarkan bukti repo (§1); **skor lima pembanding seluruhnya `[inferred]`** dari posisi pasar publik periode `2025–2026`, bukan hasil uji langsung. Skor ERP ini `v1.4.0` ditunjukkan sebagai pembanding evolusi.

| # | Dimensi (makin tinggi = makin baik bagi konteks target) | ERP Ini `v1.4.0` | **ERP Ini `v1.8.0`** | NetSuite `[inferred]` | SAP S/4 Cloud `[inferred]` | D365 BC `[inferred]` | Odoo Ent/SaaS `[inferred]` | HashMicro `[inferred]` |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| D1 | Kepatuhan regulasi & pajak Indonesia | 3 | **8** | 4 | 5 | 5 | 6 | 8 |
| D2 | Kedalaman fungsional keuangan & operasional | 5 | **7** | 9 | 10 | 8 | 8 | 7 |
| D3 | Multi-entitas, multi-currency & konsolidasi | 3 | **6** | 10 | 10 | 8 | 7 | 5 |
| D4 | TCO & ekonomi lisensi (tinggi = lebih murah) | 9 | **9** | 3 | 2 | 4 | 6 | 6 |
| D5 | Kedaulatan data & fleksibilitas deployment | 9 | **9** | 2 | 3 | 4 | 8 | 6 |
| D6 | AI tersemat & otomasi | 6 | **7** | 7 | 8 | 7 | 5 | 5 |
| D7 | Ekosistem, integrasi & ekstensibilitas | 3 | **4** | 9 | 9 | 9 | 9 | 5 |
| D8 | Kematangan operasional, HA & sertifikasi | 4 | **5** | 9 | 10 | 9 | 7 | 6 |
| | **Total (maks. 80)** | **42** | **55** | 53 | 57 | 54 | 56 | 48 |
| | **Rerata** | 5,3 | **6,9** | 6,6 | 7,1 | 6,8 | 7,0 | 6,0 |

**Pembacaan jujur:**
- Lompatan `+13` poin (`42 → 55`) berasal dari D1 (+5), D3 (+3), D2 (+2), D6 (+1), D7 (+1), D8 (+1).
- Total tidak menunjukkan ERP ini "terbaik" secara umum; ia **kompetitif** di total tetapi **sangat tidak merata**: unggul di D4/D5, kuat di D1, dan **terendah** di D7 (ekosistem) dan D8 (kematangan/HA/sertifikasi). Dua dimensi itulah target [v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md).
- Rerata tak berbobot menyembunyikan bahwa bobot dimensi berbeda antar perusahaan; perusahaan sadar-biaya/kedaulatan data akan memberi bobot tinggi pada D4/D5, sedangkan grup multinasional pada D3/D7/D8.

### 4.2 Kepatuhan 7 Pilar Regulasi Indonesia — **Terimplementasi & Teruji di `v1.8.0`**

Pada edisi `v1.4.0` ketujuh pilar berstatus *belum ada* atau *fondasi saja*. Pada `v1.8.0` seluruhnya **terimplementasi dan memiliki uji otomatis**. "Teruji" berarti diverifikasi oleh uji Pest di repo; **bukan** pengganti tinjauan konsultan pajak/hukum pada instalasi pelanggan (lihat catatan kehati-hatian di bawah).

| # | Pilar | Status `v1.4.0` | Status `v1.8.0` | Bukti implementasi & uji (path repo) |
|---|---|---|---|---|
| 1 | **CoreTax DJP** (NPWP 16/NITKU 22, Faktur Pajak Normal/Pengganti/Batal, Nota Retur, ekspor XML/CSV) | Belum ada | **Terimplementasi & Teruji** | `app/Models/TaxInvoice.php`, `app/Models/CoretaxExportBatch.php`, `routes/api/coretax-exports.php`, `routes/api/tax-invoices.php`; uji: `tests/Feature/Tax/PartyTaxIdentityTest.php`, `TaxInvoiceLifecycleTest.php`, `CoretaxExportAndU6GateTest.php`; panduan [user-guide-tax-coretax.md](../user-guide-tax-coretax.md) |
| 2 | **PPN PMK 131/2024 (DPP Nilai Lain)** | Hanya kolom datar `tax_percent` | **Terimplementasi & Teruji** | `app/Models/TaxRule.php` (aturan bertanggal efektif, data-driven), `app/Models/TaxDocumentLine.php` (`dpp_amount`, `dpp_multiplier_snapshot`); uji: `TaxMasterTest.php`, `TaxDualModeJournalPostingTest.php`, `TaxSchemaFoundationTest.php` |
| 3 | **PPh 21 TER, PPh 23 / 4(2) / 22** | Belum ada | **Terimplementasi & Teruji** | `app/Models/Pph21TerBracket.php`, `app/Models/WithholdingTaxSlip.php`, `database/seeders/Pph21TerSeeder.php`; jenis pajak `pph_23`, `pph_4_2`, `pph_22` didukung engine (`app/Http/Requests/Tax/StoreTaxRuleRequest.php`); `TaxRuleSeeder.php` hanya menyemai PPN dan PPh 23 — aturan PPh 4(2)/22 dikonfigurasi sebagai data oleh administrator; uji: `tests/Feature/Tax/WithholdingTaxSettlementTest.php`, `tests/Feature/Hr/PayrollRulesAndCalculatorsTest.php`, `CoretaxBupot21ExportTest.php` |
| 4 | **BPJS Kesehatan & Ketenagakerjaan** | Belum ada | **Terimplementasi & Teruji** | `app/Models/BpjsRateConfig.php`, `database/seeders/BpjsRateSeeder.php`, `app/Services/Hr/PayrollItemCalculator.php`; uji: `tests/Feature/Hr/PayrollRunTest.php`, `PayrollGlPostingTest.php` |
| 5 | **PSAK 115 / 202 / 210 + Kurs KMK** | Pembatasan IDR-only; HPP di DO belum ada | **Terimplementasi & Teruji** | HPP saat penyerahan: `app/Actions/AccountingPosting/PostDeliveryOrderCogsJournalAction.php`; pemisahan kurs komersial vs pajak: `app/Models/ExchangeRate.php` (`TYPE_TAX_KMK`), `FxRevaluation`; pengakuan pendapatan: `ProjectRevenueRecognition`, `SubscriptionRevenueSchedule`; uji: `tests/Feature/DeliveryOrders/DeliveryOrderCogsAndInterBranchTest.php`, `tests/Feature/Currency/RealizedFxGainLossTest.php`, `FxRevaluationTest.php` |
| 6 | **UU KUP** (integritas & retensi dokumen pajak/akuntansi) | Hanya `AuditLog` & `PeriodClosing` | **Terimplementasi & Teruji** | Rantai Faktur Pajak non-destruktif (`app/Actions/Tax/DeleteTaxInvoiceAction.php` menolak hapus bila ada pengganti), penguncian periode (`PeriodClosing`), ekspor CoreTax pada disk privat; panduan operasional [phase-1-rollout-and-operations.md](./phase-1-rollout-and-operations.md). **Catatan:** retensi `AuditLog`/`SecurityLog` dapat diatur (bawaan `365` hari, `audit_log_retention_days`); operator wajib menetapkan kebijakan arsip yang memenuhi retensi UU KUP. |
| 7 | **UU PDP** | Fondasi (`AuditLog`, `SecurityLog`, `PersonPseudonymizer`) | **Terimplementasi & Teruji** | `app/Services/Assistant/PersonPseudonymizer.php`, `app/Services/Assistant/Llm/AssistantUrlGuard.php`, izin per endpoint, isolasi company/cabang; uji: `tests/Feature/Assistant/AssistantRuntimeConfigAndPseudonymizerTest.php`, `tests/Feature/Security/*` |

> **Catatan kehati-hatian:** status "Terimplementasi & Teruji" menyatakan cakupan kode dan uji otomatis di repositori. Sebelum pelaporan produksi, setiap instalasi tetap wajib melewati **gerbang peninjauan konsultan pajak (U6)** (`CoretaxExportAndU6GateTest.php`) karena ketentuan DJP dan tarif dapat berubah dan skema ekspor harus diverifikasi terhadap versi Coretax yang berlaku. Dokumen ini bukan nasihat hukum atau pajak.

Pascabiruprint menambah integrasi pajak POS Digunggung & B2B CoreTax, tetapi **belum** menambah konektor PJAP/CoreTax API; gerbang U6 tetap wajib.

### 4.3 Skor 8 Dimensi Snapshot Pascabiruprint (`main @ b7dedd6e`)

Skor `v1.8.0` dipertahankan sebagai pembanding. Perubahan hanya diberikan bila ada artefak yang dapat diverifikasi di `main` (§1.4); skor pembanding tetap `[inferred]`.

| # | Dimensi | `v1.8.0` | **Pascabiruprint** | Delta | Bukti utama di repo |
|---|---|---:|---:|---:|---|
| D1 | Kepatuhan regulasi & pajak Indonesia | 8 | **9** | +1 | Tax Engine/Coretax/PPh/BPJS tetap; integrasi pajak POS Digunggung & B2B CoreTax (`tests/Feature/Pos/`); retensi fiskal `10` tahun dipetakan di `docs/operations/iso-27001-control-mapping.md`. Skor `9` = cakupan native + uji repo, **bukan** audit pajak per instalasi. |
| D2 | Kedalaman fungsional keuangan & operasional | 7 | **8** | +1 | POS native `/api/pos/v1` (10 tabel, shift/kas laci/refund), payment gateway VA/QRIS opsional, BHC 24 indikator, bank H2H AP disbursement batch. |
| D3 | Multi-entitas, multi-currency & konsolidasi | 6 | **7** | +1 | Seluruh surface baru company-scoped (`AssignsCompanyId`/`EnsureExternalPortalContext`); portal selalu terkunci `company_id` + pihak; batch bank per perusahaan/mata uang. Engine konsolidasi belum berubah. |
| D4 | TCO & ekonomi lisensi (tinggi = lebih murah) | 9 | **9** | 0 | Tetap 100% on-premise, nol biaya per-seat; tidak ada perubahan model lisensi. |
| D5 | Kedaulatan data & fleksibilitas deployment | 9 | **9** | 0 | Tetap self-hosted; ditambah isolasi bucket publik/privat dan replika baca, bukan perubahan kedaulatan. |
| D6 | AI tersemat & otomasi | 7 | **7** | 0 | Tool Asisten naik `24 → 25` (`BusinessHealthSummaryTool`), tetapi belum ada lompatan kemampuan AI/otomasi. |
| D7 | Ekosistem, integrasi & ekstensibilitas | 4 | **6** | +2 | Kontrak adapter payment gateway (Xendit/Duitku), API portal eksternal, ekspor bank H2H AP, API POS `/api/pos/v1` + fork klien Flutter. PJAP, portal penuh, dan marketplace integrasi belum ada. |
| D8 | Kematangan operasional, HA & sertifikasi | 5 | **7** | +2 | Blueprint HA multi-node, replika baca, dual-bucket MinIO, E2E Octane multi-node, pemetaan ISO/IEC 27001:2022, runbook DR teruji, retensi fiskal `10` tahun. **Belum** ada sertifikasi/audit eksternal. |
| | **Total (maks. 80)** | **55** | **62** | **+7** | |
| | **Rerata** | 6,9 | **7,8** | +0,9 | |

**Pembacaan jujur:**

- Lompatan `+7` berasal dari D1 (+1), D2 (+1), D3 (+1), D7 (+2), dan D8 (+2); D4/D5/D6 tidak berubah.
- Total `62` menyalip SAP S/4 Cloud (`57`) pada skor mentah, tetapi **bukan** berarti ERP ini unggul secara umum: D7 (ekosistem) dan D8 (sertifikasi eksternal) masih di bawah pemimpin pasar, dan D4/D5 menopang total karena konteks on-premise/UKM.
- Kenaikan D1/D2 bergantung pada konteks ritel internal dan pembayaran online; instalasi yang tidak mengaktifkan payment gateway/POS tidak otomatis memperoleh manfaat operasionalnya.

---

## 5. Evaluasi Jujur Pasca-`v1.8.0`

### 5.1 Lima Keunggulan Struktural

1. **Ekonomi lisensi nol biaya per-seat** — berbeda dari NetSuite, SAP S/4HANA Cloud, Dynamics 365 BC, dan Odoo Enterprise/SaaS yang menagih per pengguna/FUE `[inferred]`; kuat untuk perusahaan dengan banyak pengguna operasional (gudang, kasir cabang, driver).
2. **Kedaulatan data & AI on-premise** — `73` berkas layanan AI, **25 tool** RBAC, `AssistantUrlGuard`, `PersonPseudonymizer`, BYO/self-hosted LLM; data keuangan/PII tidak wajib keluar dari infrastruktur klien.
3. **Kepatuhan Indonesia native & data-driven** — Tax Engine, Coretax, PPh 21 TER, BPJS, kurs KMK sebagai bagian inti (bukan add-on mitra) dengan aturan bertanggal efektif tanpa hardcode tarif (§4.2), kini termasuk pajak POS Digunggung & B2B CoreTax.
4. **Fondasi operasional khas yang sudah teruji** — `1999-IBC`, `Asset` + `VehicleLoan` ber-QR, `Pipeline` + `ApprovalFlow` berdelegasi, Business Health Check 24 indikator, POS ritel native, serta konsolidasi multi-entitas dalam satu basis kode.
5. **Platform terbuka tanpa vendor lock-in** — Webhook HMAC-SHA256, API Key ber-scope `/api/external/v1`, adapter payment gateway opsional, API portal & bank H2H, `HasPublicUlid` (138 model) untuk URL publik tak-tertebak, dan Octane Swoole terverifikasi `6/6` shard.

### 5.2 Enam Celah Pasca-`v1.8.0` — Status Snapshot Pascabiruprint

| # | Celah | Bukti repo | Status / Ditutup oleh |
|---|---|---|---|
| G1 | **Ekosistem eksternal & portal**: identitas portal pelanggan/pemasok dan payment gateway VA/QRIS opsional sudah ada; bank H2H batch AP sudah ada. **Belum:** alur portal penuh, impor statement bank/auto-match, dan konektor PJAP/CoreTax API | `routes/api/portal.php`, `payment-gateways.php`, `ap-disbursement-batches.php`; belum ada adapter PJAP | **Sebagian tertutup** — Track 5B (sisa) |
| G2 | **Kedalaman WMS distribusi volume tinggi**: tidak ada bin/rack/zone, directed putaway, wave/batch picking | `rg -i 'putaway\|warehouse_bins'` = `0` berkas | Track 5C |
| G3 | **Mobile**: hanya Android; tanpa iOS dan tanpa antrean sinkronisasi offline | tidak ada direktori `ios/`; tidak ada service worker/IndexedDB/outbox di `resources/js`; iOS ditunda pada keputusan pemilik `2026-12-13` ([v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md) §3.3) | **Terbuka** — Track 5C-2 Android-first (`PR1–PR3`, `PR7`) belum dimulai; iOS (`PR4–PR6`) ke backlog pasca-`v1.9.0` |
| G4 | **HA & sertifikasi**: blueprint HA multi-node, replika baca, isolasi bucket publik/privat, pemetaan ISO/IEC 27001:2022, dan runbook DR sudah ada & teruji. **Belum:** audit eksternal/sertifikasi ISO | `docs/operations/high-availability-blueprint.md`, `disaster-recovery-runbook.md`, `iso-27001-control-mapping.md`; `HighAvailabilityBlueprintTest` & `DisasterRecoveryReadinessTest` | **Sebagian tertutup** — Track 5D selesai; sertifikasi eksternal di luar lingkup |
| G5 | **Ekstensibilitas low-code & BI**: tanpa custom field/form extensibility dan ad-hoc pivot/BI builder (kontras Odoo Studio, NetSuite SuiteAnalytics, Power BI) | `rg -i 'custom_field' app routes database/migrations resources/js` = `0` berkas; laporan hanya berupa agregasi tetap per-laporan (mis. `GetProfitLossByDepartmentAction`), bukan pivot ad-hoc | Track 6A |
| G6 | **Vertikal lanjutan**: POS ritel native sudah dibangun (`T6C-POS-PR1..14`) dan manufaktur lanjutan (`T6B-PR1..9`: routing/pusat kerja, CRP, QC, subkontrak, varians biaya) sudah ter-merge di `v1.9.0`. **Belum:** CRM omnichannel/field sales/marketplace (Track 6C sisa), dan HR talent & absensi biometrik (6D) | `routes/api/manufacturing-routing.php`, `manufacturing-crp.php`, `qc-inspections.php`, `subcontracting.php`, `manufacturing-cost-variance.php`, `pos-v1.php`; uji `tests/Feature/Pos/` | **Sebagian tertutup** — 6B selesai; 6C progres (POS dibangun, omnichannel belum); 6D belum dimulai |

Tambahan utang teknis fondasi: **66** dari **204** model belum memakai `HasPublicUlid`. **52 model legacy ber-route API sudah dimigrasikan** ke URL `ulid` pada Track 5A (`All52LegacyModelsPublicUlidAuditTest`); sisa model tanpa ULID publik perlu diaudit bila kelak memperoleh route publik.

### 5.3 Peta Posisi Strategis & Sweet Spot

```
                 Kedaulatan Data On-Premise & TCO Non-Per-Seat
                                     ▲
                                     │
        [ERP Ini pascabiruprint] ★  │
        • Nol biaya per-seat         │
        • AI self-hosted + PII mask  │        [HashMicro Core]
        • Pajak/Payroll/POS native   │        • Unlimited user (paket)
        • BHC + PG + bank H2H        │        • Native ID Tax & HR
 ◄───────────────────────────────────┼───────────────────────────────────►
 Fokus Lokal & Operasional           │          Kedalaman Global & Ekosistem
                                     │
              [Odoo Ent/SaaS]        │      [D365 BC]      [NetSuite / SAP]
              • Ekosistem modul luas │      • Ekosistem    • Konsolidasi global
                (per-seat)           │        M365/Copilot • TCO tertinggi
                                     ▼
                  Ketergantungan Cloud Vendor & Lisensi Per-Seat
```

**Kapan memilih ERP ini (`v1.8.0` / pascabiruprint) vs kompetitor** (seluruh kolom kompetitor `[inferred]`):

| Situasi perusahaan | Pilihan yang paling masuk akal | Alasan singkat |
|---|---|---|
| Distribusi/jasa Indonesia, puluhan–ratusan pengguna operasional, sensitif biaya & data | **ERP ini pascabiruprint** | Nol biaya per-seat, pajak/payroll/BPJS native, data tetap on-premise |
| Perlu AI operasional tanpa mengirim data ke cloud vendor | **ERP ini pascabiruprint** | AI self-hosted + pseudonymizer |
| Butuh laporan direksi & skor kesehatan bisnis 24 indikator | **ERP ini pascabiruprint** | Business Health Check + ekspor PDF direksi |
| Ritel cabang internal butuh POS terintegrasi ERP | **ERP ini pascabiruprint** | POS native `/api/pos/v1`, Digunggung/B2B CoreTax, klien Flutter *white-label* |
| Kewajiban payment gateway & batch bank H2H **hari ini** | **ERP ini** (adapter opsional) atau Odoo/HashMicro/D365 BC untuk ekosistem mitra | Payment gateway VA/QRIS + bank H2H batch AP tersedia; portal penuh & PJAP masih Track 5B |
| Gudang volume tinggi dengan bin/wave/RF scanner | NetSuite WMS, SAP EWM, D365 BC (F&O), atau Odoo | Celah G2 |
| Grup multinasional, buku paralel IFRS, banyak negara | **NetSuite OneWorld** atau **SAP S/4HANA Cloud** | Konsolidasi/lokalisasi global lebih matang |
| Ekosistem Microsoft 365/Teams/Power BI sudah menjadi standar | **Dynamics 365 Business Central** | Integrasi native |
| Butuh kustomisasi cepat tanpa kode & komunitas modul besar | **Odoo Enterprise/SaaS** | Studio + ekosistem aplikasi |
| Butuh paket lokal Indonesia berlisensi *unlimited user* dengan implementasi oleh vendor | **HashMicro Core** | Layanan implementasi lokal `[inferred]` |
| Wajib sertifikasi ISO 27001/SOC vendor atau jaminan HA tersertifikasi **hari ini** | SaaS enterprise (NetSuite/SAP/D365) | ERP ini sudah punya blueprint HA/DR + pemetaan ISO, tetapi **belum** sertifikasi eksternal (Celah G4) |

---

## 6. Navigasi Dokumen Terkait

- **Peta Jalan Strategis Pasca-`v1.8.0` (`v1.9.0` & `v2.0.0`):** [v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md)
- **Status Aktual Kodebase:** [IMPLEMENTATION_STATUS.md](../database/IMPLEMENTATION_STATUS.md)
- **Urutan Prioritas Modul Fase 1–4 (selesai), DAG & Non-Goals:** [module-priority-roadmap.md](./module-priority-roadmap.md)
- **Strategi Diferensiasi AI, Mobile Capacitor & Multi-Company:** [platform-differentiation-strategy.md](./platform-differentiation-strategy.md)
- **Blueprint Track 1A (Tax Engine & Coretax DJP):** [phase-1a-tax-coretax-blueprint.md](./phase-1a-tax-coretax-blueprint.md)
- **Blueprint Track 1B (`document_sequences`, `ProductPrice` V2 & O2C):** [phase-1b-o2c-pricing-blueprint.md](./phase-1b-o2c-pricing-blueprint.md)
- **Rollout, Operasional On-Premise (`U4–U6`) & Tata Kelola UU PDP/UU KUP:** [phase-1-rollout-and-operations.md](./phase-1-rollout-and-operations.md)
- **Blueprint Kapabilitas Pascabiruprint (BHC, Payment Gateway, POS, Portal, HA/DR):** [dokfin-capability-blueprint.md](./dokfin-capability-blueprint.md)
- **HA Multi-Node:** [high-availability-blueprint.md](../operations/high-availability-blueprint.md)
- **Runbook DR Teruji:** [disaster-recovery-runbook.md](../operations/disaster-recovery-runbook.md)
- **Pemetaan ISO/IEC 27001:2022 & Retensi Fiskal `10` Tahun:** [iso-27001-control-mapping.md](../operations/iso-27001-control-mapping.md)
- **Catatan Rilis & Upgrade `v1.5.0 → v1.9.0`:** [CHANGELOG.md](../../CHANGELOG.md)
