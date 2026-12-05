# Analisis Kompetitif ERP & Kepatuhan Regulasi Indonesia

> **Snapshot Basis Kode:** `HEAD` [`a57cc6bcab45367d9e1e8b89d2a34a784d007630`](https://github.com/gmedia/erp/commit/a57cc6bcab45367d9e1e8b89d2a34a784d007630) (`a57cc6bc`, branch `docs/issue-956-erp-competitive-roadmap`)  
> **Periode Referensi Benchmark Industri:** `2025–2026`  
> **Catatan Metodologi:** Seluruh inventaris dan kapabilitas internal ERP ini didasarkan pada bukti langsung di repositori pada `HEAD a57cc6bc`. Penilaian komparatif atau kualitatif terhadap kapabilitas vendor eksternal yang tidak merujuk spesifikasi teknis spesifik ditandai dengan `[inferred]`.

---

## 1. Ringkasan Eksekutif & Inventaris Aktual ERP Ini (`HEAD a57cc6bc`)

ERP ini adalah sistem manajemen sumber daya perusahaan berbasis **Laravel 12 / PHP 8.4, MariaDB, Valkey, MinIO, React + TypeScript + shadcn-ui, serta Capacitor Mobile (Android-first)** yang dirancang untuk operasi **on-premise / self-hosted multi-cabang**. Pada posisi `HEAD a57cc6bc`, sistem telah melampaui tahap kerangka dasar (*boilerplate*) untuk inti keuangan, pengadaan, persediaan multi-gudang, manajemen aset/armada, tata kelola persetujuan, dan asisten AI tersemat, namun masih memiliki celah komersial dan kepatuhan regulasi Indonesia yang krusial di sisi hulu penjualan (*Order-to-Cash*), mesin pajak (*Tax Engine* & Coretax DJP), kedalaman WMS, CRM, serta HRM/Payroll.

### 1.1 Metrik Inventaris Terverifikasi (`HEAD a57cc6bc`)

| Komponen Artefak | Lokasi Repositori | Jumlah Terverifikasi | Catatan |
|---|---|---:|---|
| Berkas Rute API | `routes/api/*.php` | **74** | Mencakup modul akuntansi, pengadaan, AR hilir, inventaris, aset, armada, tata kelola, upload, dan asisten AI |
| Entri Menu Navigasi | `database/seeders/MenuSeeder.php` | **107** | Struktur menu lintas modul beserta hierarki submenu |
| Panduan Pengguna | `docs/user-guide-*.md` | **62** | Dokumentasi operasional per fitur (termasuk kendala mata uang & *inter-branch clearing*) |
| Model Eloquent Tingkat Atas | `app/Models/*.php` | **109** | Termasuk 5 model V2 berstatus *stub* DB-only dan `Company` dengan integrasi minimal |
| Berkas Migrasi Database | `database/migrations/*.php` | **157** | Skema lengkap R2R, P2P, AR hilir, EAM, `VehicleLoan`, `stock_movements`, serta stub V2 |
| Berkas Layanan Asisten AI | `app/Services/Assistant/` | **55** | Implementasi backend F0+F1 beserta orchestrator, guard, LLM client, pseudonymizer, dan 11 tool |

### 1.2 Kekuatan Kelas Produksi (*Production-Grade*) Saat Ini

1. **R2R Core Accounting & Pelaporan Keuangan**:
   - Mendukung **COA multi-versi** (`coa-versions`), penyusunan anggaran & analisis varians (`app/Models/Budget.php`), rekonsiliasi bank (`app/Models/BankReconciliation.php`) dengan unggahan berkas besar terpecah (`routes/api/uploads.php`, `app/Models/ChunkedUpload.php`), serta penutupan & penguncian periode akuntansi (`app/Models/PeriodClosing.php`).
   - **Inter-Branch Clearing (`1999-IBC`)**: didokumentasikan di [`docs/user-guide-inter-branch-clearing.md`](../user-guide-inter-branch-clearing.md). Setiap baris jurnal membawa `branch_id`, dan entri jurnal lintas-cabang otomatis menyisipkan baris penyeimbang *Due From* (aset) / *Due To* (kewajiban) pada akun kliring `1999-IBC` sehingga neraca setiap cabang seimbang (*self-balanced*) dan saldo kliring tingkat perusahaan bersih menjadi nol.
   - Menyediakan **20+ laporan keuangan dan operasional** pada `routes/api/reports.php` (seperti Neraca, Laba Rugi, *Profit & Loss by Department*, Arus Kas, Laporan Komparatif, Buku Besar, Neraca Saldo, Valuasi & Mutasi Persediaan, Status PO, serta Aging/Statement AR/AP).
2. **P2P (*Procure-to-Pay*) & Persediaan Multi-Gudang**:
   - Alur lengkap mulai dari `PurchaseRequest`, `PurchaseOrder` (`app/Models/PurchaseOrder.php`, `routes/api/purchase-orders.php`), `GoodsReceipt` (`app/Models/GoodsReceipt.php`, `routes/api/goods-receipts.php`), `SupplierReturn` (`app/Models/SupplierReturn.php`), `SupplierBill` (`app/Models/SupplierBill.php`, `routes/api/supplier-bills.php`), hingga `ApPayment` (`routes/api/ap-payments.php`) beserta auto-posting jurnal.
   - Tabel lama `product_stocks` telah digantikan oleh pencatatan terperinci per `warehouse_id` di [`app/Models/StockMovement.php`](../../app/Models/StockMovement.php) dengan perhitungan *moving average cost* (`balance_after`, `average_cost_after`) melintasi **15 nilai `movement_type`** (termasuk pembalikan/*reversal*), transfer antar-gudang (`app/Models/StockTransfer.php`, `routes/api/stock-transfers.php`), penyesuaian (`app/Models/StockAdjustment.php`), dan *stocktake*. Seluruh dokumen inti (`GoodsReceipt`, `SupplierReturn`, `StockAdjustment`, `StockTransfer`) telah terhubung ke `journal_entry_id`.
3. **AR Hilir (*Accounts Receivable Downstream*)**:
   - Tersedia `CustomerInvoice` (`app/Models/CustomerInvoice.php`, `routes/api/customer-invoices.php`), `ArReceipt` (`app/Models/ArReceipt.php`, `routes/api/ar-receipts.php`), dan `CreditNote` (`app/Models/CreditNote.php`, `routes/api/credit-notes.php`), lengkap dengan auto-posting jurnal (`PostCustomerInvoiceJournalAction`, `PostArReceiptJournalAction`, `PostCreditNoteJournalAction` via `ResolveControlAccountAction` dan `app/Models/AccountMapping.php`) serta laporan `ar-aging`, `ar-outstanding`, dan `customer-statement`.
4. **EAM (*Enterprise Asset Management*) & Manajemen Armada (*Fleet*)**:
   - Siklus hidup penuh aset (`app/Models/Asset.php`, `routes/api/assets.php`) mencakup kategori, model, lokasi, mutasi, pemeliharaan, *stocktake* aset, dan penyusutan berkala.
   - Modul peminjaman kendaraan (`app/Models/VehicleLoan.php`, `routes/api/vehicle-loans.php`) dilengkapi titik pemeriksaan keamanan berbasis QR (*QR security checkpoints*), pengemudi, dan unit kendaraan.
5. **Platform, Tata Kelola (*Governance*) & Mobile**:
   - Mesin status alur kerja generik `Pipeline` (`app/Models/Pipeline.php`, `routes/api/pipelines.php`) dan `ApprovalFlow` multi-tahap dengan delegasi persetujuan (`app/Models/ApprovalFlow.php`, `routes/api/approval-flows.php`).
   - Jejak audit dan keamanan terpusat melalui `AuditLogController` (`app/Http/Controllers/AuditLogController.php`, `routes/api/audit-logs.php`), `SecurityLog` (`app/Models/SecurityLog.php`, `routes/api/security-logs.php`), dan pemantauan kesehatan sistem (`routes/api/system-health.php`).
   - Rencana dan panduan build mobile **Capacitor v8 Android-first** dengan injeksi konfigurasi Firebase/FCM per perusahaan di waktu build (`docs/capacitor-mobile-implementation-plan.md`, `docs/mobile-multi-company-build.md`).
6. **Asisten AI Tersemat On-Premise (F0+F1)**:
   - Terdiri dari rancangan arsitektur (`docs/ai-assistant-design.md`), API percakapan & streaming (`routes/api/assistant.php`), serta **55 berkas layanan** di `app/Services/Assistant/` yang mencakup *Orchestrator*, *StreamBuffer*, *Guard* (`TurnLock`, `UsageTracker`), *Knowledge* (`GuideParser`, `KnowledgeSearch`), *Llm* (`OpenAiCompatibleClient`, `FakeLlmClient`, `AssistantUrlGuard` untuk proteksi SSRF/outbound endpoint), *Evaluation* (`GoldenSetEvaluator`), *privacy masking* (`app/Services/Assistant/PersonPseudonymizer.php`), serta **11 tool berizin RBAC** di `app/Services/Assistant/Tools/` (`ApAgingSummaryTool`, `ArAgingSummaryTool`, `AssetLookupTool`, `CustomerOutstandingTool`, `MyPendingApprovalsTool`, `MyVehicleLoansTool`, `PurchaseOrderStatusTool`, `ReportLinkTool`, `SearchUserGuideTool`, `StockOnHandTool`, `SupplierOutstandingTool`) yang mendukung **self-hosted / BYO LLM**.

### 1.3 Celah Faktual yang Teridentifikasi Secara Jujur

1. **Mata Uang (*Currency*) — IDR-Only**:
   - [`docs/user-guide-multi-currency.md`](../user-guide-multi-currency.md) secara eksplisit menegakkan **IDR-only** di seluruh modul transaksi (`PurchaseOrder`, `SupplierBill`, `CustomerInvoice`, `ApPayment`, `ArReceipt`, `Asset`), baik melalui formulir UI maupun impor Excel (masukan non-IDR ditolak dengan galat validasi 422). Dukungan *multi-currency FX* penuh ditunda ke **H3-Wave2** dan **belum tersedia** di `HEAD a57cc6bc`.
2. **O2C Hulu (*Order-to-Cash Upstream*) & CRM**:
   - Terdapat **0** berkas migrasi, model, atau rute untuk *Quotation* (Penawaran), *Sales Order* (Pesanan Penjualan), *Delivery Order* (Surat Jalan), *Sales Return* (Retur Penjualan), maupun *CRM* (*Lead*, *Opportunity*, *Activity Pipeline* penjualan). `CustomerInvoice` saat ini berdiri sebagai faktur hilir tanpa rantai dokumen hulu.
3. **Tax Engine & Kepatuhan Perpajakan Indonesia**:
   - Dokumen transaksi (`PurchaseOrder`, `CustomerInvoice`, `SupplierBill`, `CreditNote`) hanya memiliki kolom datar `tax_amount` / `tax_percent`.
   - Diverifikasi pada [`PostCustomerInvoiceJournalAction.php`](../../app/Actions/AccountingPosting/PostCustomerInvoiceJournalAction.php), [`PostSupplierBillJournalAction.php`](../../app/Actions/AccountingPosting/PostSupplierBillJournalAction.php), [`PostCreditNoteJournalAction.php`](../../app/Actions/AccountingPosting/PostCreditNoteJournalAction.php), serta pengujian `ArJournalPostingTest.php` dan `ApJournalPostingTest.php`: posting jurnal saat ini membukukan `item->line_total` yang sudah inklusif pajak (misal `subtotal = 1.000.000`, `tax_percent = 11`, `tax_amount = 110.000`, `line_total = 1.110.000`) langsung ke akun item (atau GR/IR + akun varian harga `51000` pada tagihan terkait GR) terhadap akun kontrol AR `11200` / AP `21100`, **tanpa memecah baris jurnal PPN/PPh terpisah**.
   - Belum ada *Tax Master* berbasis aturan, validasi NPWP 16-digit / NITKU 22-digit, penomoran & status Faktur Pajak / Nota Retur, maupun ekspor skema **Coretax DJP**.
4. **Kedalaman WMS (*Warehouse Management System*)**:
   - Belum tersedia pelacakan *lot/batch*, nomor seri produk, tanggal kedaluwarsa, alokasi **FIFO/FEFO**, pemindaian *barcode* gudang, *reorder point* otomatis, maupun *landed cost*. Atribut `serial_number` dan `barcode` hanya ada pada `app/Models/Asset.php` (aset tetap), bukan pada master produk atau mutasi stok gudang. Selain itu, tabel penomoran terpusat `document_sequences` belum dibuat.
5. **HRM & Penggajian (*Payroll*) Indonesia**:
   - Terdapat **0** berkas untuk absensi, manajemen cuti, lembur, perhitungan *payroll*, **PPh 21 TER**, maupun **BPJS**. Cakupan SDM eksisting terbatas pada direktori `Employee` (`app/Models/Employee.php`, `routes/api/employees.php`) dan `Employment` (`app/Models/Employment.php`).
6. **5 Model Stub V2 Berbasis DB-Only (`0` Controller/Route/UI) & Struktur `Company`**:
   - Lima model berikut sudah memiliki berkas model dan migrasi di `database/migrations/`, namun memiliki **0 referensi** di `app/Http/Controllers/`, `routes/`, dan `resources/js/`:
     - `app/Models/ProductPrice.php` (*tiered/customer-category pricing*)
     - `app/Models/BillOfMaterial.php` (struktur BOM)
     - `app/Models/ProductionOrder.php` (perintah produksi)
     - `app/Models/SubscriptionPlan.php` (paket langganan)
     - `app/Models/CustomerSubscription.php` (langganan pelanggan)
   - Model `app/Models/Company.php` memiliki **`0` import langsung** di controller, route API, maupun UI, serta hanya **4 referensi internal model/import** (`Branch`, `Employment`, `VehicleLoan`, `EmployeeImport`) karena arsitektur aktif berjalan sebagai **1 perusahaan multi-cabang** (bukan konsolidasi multi-entitas legal).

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

## 3. Matriks Komparatif 11 Domain

Skala tingkat kesenjangan (*Gap Severity*) untuk posisi ERP ini pada `HEAD a57cc6bc`:
- **P0 (Kritis / Penghalang Komersial & Legal)**: Celah langsung memblokir adopsi pasar target Distribusi/Trading & Jasa/Operasional Indonesia atau melanggar kepatuhan wajib.
- **P1 (Tinggi / Diferensiator Kompetitif & Skalabilitas)**: Diperlukan agar setara dengan ERP menengah dan memperluas segmen pasar setelah fondasi P0 tertutup.
- **P2 (Menengah / Ekspansi Lanjutan)**: Dibutuhkan untuk korporasi kompleks, manufaktur penuh, langganan berulang, atau konsolidasi multi-entitas.
- **Keunggulan**: Area di mana ERP ini sudah kompetitif atau unggul secara struktural dibanding model SaaS/lisensi per-kursi.

| # | Domain | ERP Ini (`HEAD a57cc6bc`) | NetSuite OneWorld | SAP S/4HANA Cloud | Dynamics 365 BC *(F&O note)* | Odoo Enterprise/SaaS (v18/19) | HashMicro Core | Gap Severity |
|---|---|---|---|---|---|---|---|---|
| 1 | **R2R & Core Finance** *(termasuk Multi-Currency FX)* | **Kuat di R2R inti**: COA multi-versi, `Budget`, `BankReconciliation`, `PeriodClosing`, `1999-IBC`, 20+ laporan. **Celah FX**: `docs/user-guide-multi-currency.md` saat ini **IDR-only** (FX ditunda ke H3-Wave2). | R2R global matang + konsolidasi multi-currency *real-time* penuh `[inferred]` | *Universal Journal* (FI/CO) sangat matang + multi-currency & buku paralel `[inferred]` | R2R solid + multi-currency + integrasi Excel/Power BI *(F&O untuk multi-ledger korporat)* `[inferred]` | Accounting terpadu + multi-currency + rekonsiliasi bank AI `[inferred]` | R2R berorientasi PSAK & pelaporan lokal Indonesia `[inferred]` | **P1** *(inti kuat, namun **IDR-only** perlu ditutup di H3-Wave2 untuk klien ekspor-impor)* |
| 2 | **P2P (Purchasing & AP)** | **Produksi siap pakai**: PR → PO → GR → Supplier Return → Supplier Bill → AP Payment + auto-posting jurnal (`PostSupplierBillJournalAction`) + laporan status PO/AP. | P2P lengkap + *3-way match* + portal vendor `[inferred]` | P2P enterprise + *sourcing/contract* mendalam `[inferred]` | P2P lengkap + *approval* + *3-way match* `[inferred]` | P2P lengkap + *blanket order* + *vendor pricelist* `[inferred]` | P2P lengkap + portal supplier & perbandingan penawaran `[inferred]` | **Keunggulan / Paritas** *(tinggal pengayaan *tax split* di posting AP)* |
| 3 | **O2C (Sales/Quotation/SO/DO/AR)** | **Terputus di hulu**: AR hilir (`CustomerInvoice`, `ArReceipt`, `CreditNote`) ada, tetapi **0** modul Quotation, Sales Order, Delivery Order (Surat Jalan), Sales Return, dan UI `ProductPrice` (masih stub DB). | O2C end-to-end terpadu + kontrak & *revenue recognition* `[inferred]` | SD end-to-end + ATP check + penagihan kompleks `[inferred]` | O2C lengkap (Quote → Order → Shipment → Invoice) `[inferred]` | O2C cepat & intuitif + portal tanda tangan online `[inferred]` | O2C lokal lengkap dengan Surat Jalan & penagihan bertahap `[inferred]` | **P0** *(celah komersial utama untuk distribusi & jasa)* |
| 4 | **Tax Engine & Coretax DJP** | **Minimal**: hanya kolom datar `tax_amount`/`tax_percent`; posting jurnal memakai `line_total` inklusif pajak tanpa baris PPN/PPh terpisah; **0** Tax Master, NPWP 16 / NITKU 22, Faktur Pajak, atau ekspor Coretax DJP. | Mesin pajak *SuiteTax* global; Coretax ID butuh *SuiteApp* mitra `[inferred]` | Kerangka DRC global; lokalisasi Coretax ID butuh mitra/implementasi `[inferred]` | VAT/WHT dasar kuat; Coretax DJP butuh ekstensi mitra lokal `[inferred]` | `l10n_id` dasar tersedia; Coretax/PMK terbaru bergantung mitra `[inferred]` | Native e-Faktur/Coretax, PPN, dan pemotongan PPh lokal `[inferred]` | **P0** *(penghambat kepatuhan legal wajib di Indonesia)* |
| 5 | **WMS & Inventory Depth** | **Dasar multi-gudang kuat**: `stock_movements` per `warehouse_id` dengan *moving average*, 15 `movement_type`, transfer in-transit, stocktake. **Celah**: 0 lot/batch, serial produk, expiry, FIFO/FEFO, barcode gudang, reorder point, landed cost. | WMS + *lot/serial*, *bin*, dan *landed cost* matang `[inferred]` | EWM sangat mendalam (RF, *wave/slotting*, *serial/batch*) `[inferred]` | *Bin*, *lot/serial*, FEFO *(F&O untuk Adv. WMS skala besar)* `[inferred]` | Barcode UI unggulan + *lot/serial*, FEFO/FIFO, *routes* `[inferred]` | WMS + *barcode scanner*, *lot/expiry*, dan *multi-warehouse* `[inferred]` | **P1** *(fondasi `StockMovement` sudah benar, butuh lapisan lot/serial/barcode/landed cost)* |
| 6 | **CRM & Sales Pipeline** | **Nol untuk penjualan**: tidak ada Lead, Opportunity, Contact activity, atau Sales Funnel (`Pipeline` saat ini adalah mesin status dokumen internal). | CRM + *marketing automation* + *forecasting* terpadu `[inferred]` | *Sales Cloud* terpisah atau *lightweight lead* di S/4 `[inferred]` | Integrasi ke *Dynamics 365 Sales* terpisah (atau kontak dasar di BC) `[inferred]` | CRM visual *kanban* yang sangat populer & terhubung langsung ke Quotation `[inferred]` | CRM lapangan + *check-in GPS* & pelacakan prospek `[inferred]` | **P1** *(krusial untuk menopang hulu Quotation/O2C)* |
| 7 | **HRM & Payroll Indonesia** | **Direktori saja**: hanya `Employee` & `Employment`; **0** absensi, cuti, lembur, *payroll*, **PPh 21 TER**, dan **BPJS**. | *SuitePeople* (fokus US/global), payroll ID butuh pihak ketiga `[inferred]` | *SuccessFactors* + lokalisasi payroll ID via mitra `[inferred]` | Payroll tidak native di BC inti; butuh ekstensi ISV/mitra `[inferred]` | HR lengkap, namun payroll ID (TER/BPJS) butuh modul kustom/mitra `[inferred]` | Native HRM + absensi + **PPh 21 TER** & **BPJS** Indonesia `[inferred]` | **P1** *(sangat dicari perusahaan lokal yang ingin satu sistem terpadu)* |
| 8 | **Manufacturing & Subscription Billing** | **Stub DB saja**: `BillOfMaterial`, `ProductionOrder`, `SubscriptionPlan`, `CustomerSubscription` ada di DB/Model, tetapi **0** controller, route, dan UI. | *Light/WIP Manufacturing* + *SuiteBilling* yang sangat matang `[inferred]` | PP/QM kelas industri berat + *Subscription Billing* terpisah `[inferred]` | Assembly/Production Orders (Premium); billing berulang dasar `[inferred]` | MRP + Shop Floor + modul *Subscriptions* yang matang `[inferred]` | MRP + HPP manufaktur lokal; langganan sesuai paket industri `[inferred]` | **P2** *(prioritas setelah O2C, Pajak, WMS, dan HR; skema DB V2 sudah tersedia)* |
| 9 | **EAM & Fleet Management** | **Sangat kuat**: `Asset` lengkap (lokasi, mutasi, pemeliharaan, *stocktake*, depresiasi) + `VehicleLoan` dengan **QR security checkpoints**, driver, dan unit kendaraan. | Fixed Assets standar; manajemen pinjaman armada butuh *add-on* `[inferred]` | *Asset Accounting* + EAM korporat (kompleks & mahal) `[inferred]` | Fixed Assets standar; *fleet/loan checkpoint* tidak native `[inferred]` | Assets + *Fleet* dasar (pencatatan servis/odometer, tanpa QR *gate check* khusus) `[inferred]` | Fixed Assets + modul *Fleet* terpisah `[inferred]` | **Keunggulan** *(lebih siap pakai untuk operasional lapangan/armada Indonesia)* |
| 10 | **Multi-Entity, PSA & Treasury** | **1 Perusahaan Multi-Cabang**: `1999-IBC` otomatis sangat rapi per cabang; `Company` memiliki `0` import langsung di controller/route/UI dan hanya `4` referensi internal model/import (`Branch`, `Employment`, `VehicleLoan`, `EmployeeImport`, belum konsolidasi multi-PT). Belum ada PSA/timesheet proyek maupun *cash flow forecasting* lanjutan. | **Unggul mutlak** via *OneWorld* (konsolidasi multi-PT/eliminasi) + PSA + Treasury `[inferred]` | Konsolidasi grup, EPPM, dan *Treasury* kelas enterprise `[inferred]` | Multi-company dasar + proyek/jobs dasar *(F&O untuk treasury/eliminasi kompleks)* `[inferred]` | Multi-company & *inter-company rules* + modul *Project/Timesheet* `[inferred]` | Multi-branch/company sesuai lisensi paket + proyek konstruksi/jasa `[inferred]` | **P2** *(pertahankan `1999-IBC` di Fase 1–2, naik ke konsolidasi multi-PT di Fase 4)* |
| 11 | **Embedded AI, Mobile & On-Premise Architecture** | **Keunggulan unik**: 100% *on-premise* tanpa biaya per-*seat*, **Asisten AI F0+F1** (55 berkas, 11 tool RBAC, `AssistantUrlGuard`, `PersonPseudonymizer`, dukungan self-hosted/BYO LLM), plus **Capacitor Mobile APK** per perusahaan + FCM. | *Cloud-only* + biaya *per-seat* tinggi; AI (*Text Enhance*) terikat cloud Oracle `[inferred]` | *Cloud-first* mahal; *SAP Joule* terikat cloud SAP `[inferred]` | *Cloud-first* + per-*seat*; *Copilot* terikat cloud Microsoft `[inferred]` | *On-premise* memungkinkan di Enterprise, tetapi tetap berbiaya *per-seat* & AI bergantung konektor eksternal `[inferred]` | *Unlimited user* serupa di sisi lisensi, namun belum menonjolkan arsitektur asisten AI self-hosted dengan pseudonymization terintegrasi `[inferred]` | **Keunggulan** *(diferensiator strategis utama untuk perusahaan sadar biaya & kedaulatan data)* |

---

## 4. Analisis Kepatuhan Regulasi Indonesia & Posisi Strategis

### 4.1 Lensa Regulasi Indonesia (*Compliance Readiness*)

Agar ERP ini layak diadopsi sebagai sistem pencatatan utama (*system of record*) di Indonesia tanpa ketergantungan spreadsheet eksternal yang rawan kesalahan audit, arsitektur berikutnya wajib menjawab tujuh pilar regulasi berikut:

1. **Coretax DJP (Administrasi Pajak Terpadu)**:
   - Seiring transisi DJP menuju sistem **Coretax**, pelaku usaha membutuhkan manajemen identitas pajak terstandar (**NPWP 16-digit** dan **NITKU 22-digit** per cabang/lokasi penyerahan), pengelolaan status Faktur Pajak Normal, **Faktur Pengganti**, **Faktur Batal**, dan **Nota Retur**, serta ekspor berkas **XML/CSV** yang sesuai skema impor Coretax DJP.
   - ERP ini belum memiliki struktur data maupun generator ekspor tersebut; penempatannya sebagai **Track 1A (P0)** adalah prasyarat komersial mutlak.
2. **PPN & DPP Nilai Lain (PMK 131/2024)**:
   - Implementasi tarif PPN umum (12% dengan mekanisme **DPP Nilai Lain 11/12** untuk barang/jasa non-mewah sesuai PMK 131/2024, maupun barang mewah dengan tarif efektif penuh, serta skema PPN dibebaskan/tidak dipungut) membuktikan bahwa tarif dan formula DPP **tidak boleh di-hardcode** di kode PHP/TSX.
   - *Tax Engine* harus bersifat *data-driven* (memisahkan nilai dasar komersial `base_amount (planned)`, DPP `dpp_amount (planned)`, faktor DPP Nilai Lain `dpp_multiplier (planned)`, tarif `rate_percent_snapshot (planned)`, dan nilai pajak `tax_amount`), sekaligus memperbaiki mekanisme posting jurnal AR/AP agar PPN Keluaran dan PPN Masukan tercatat ke akun liabilitas/aset pajak terpisah — sambil menjaga kompatibilitas mundur (*backward compatibility*) bagi data `v1.4.0` yang belum memakai baris pajak terstruktur.
3. **PPh 21 TER (PP 58/2023 & PMK 168/2023), PPh 23, PPh 4(2), & PPh 22**:
   - **PPh 23 / 4(2) / 22** berdampak langsung pada transaksi jasa, sewa, pemeliharaan aset, dan pembelian/penjualan tertentu (pemotongan utang pajak pada saat tagihan/pembayaran AP dan pencatatan pajak dibayar di muka pada penerimaan AR).
   - **PPh 21 Tarif Efektif Rata-Rata (TER)** kategori A, B, dan C wajib tersedia ketika modul *Payroll* dibangun di Fase 3 agar perusahaan tidak lagi menghitung gaji dan bukti potong bulanan di luar sistem.
4. **BPJS Kesehatan & BPJS Ketenagakerjaan**:
   - Kepatuhan ketenagakerjaan Indonesia mewajibkan perhitungan iuran JKN (Kesehatan), JKK, JKM, JHT, dan JP dengan porsi pemberi kerja vs potongan karyawan serta batas atas upah yang dapat dikonfigurasi tanpa perubahan kode.
5. **PSAK (Standar Akuntansi Keuangan Indonesia)**:
   - **Pengakuan Pendapatan & Beban Pokok (PSAK 115 / ex-PSAK 72 & PSAK 202 / ex-PSAK 14)**: dengan hadirnya modul Delivery Order (Surat Jalan) di Fase 1, sistem perlu menyelaraskan pengakuan HPP (*moving average* dari `StockMovement`) pada saat penyerahan barang dan pengakuan pendapatan saat kewajiban pelaksanaan terpenuhi.
   - **Transaksi Mata Uang Asing (PSAK 210 / ex-PSAK 10 vs Kurs Pajak KMK)**: saat *multi-currency FX* diaktifkan pada H3-Wave2, sistem wajib membedakan **kurs transaksi/kurs tengah BI** untuk pembukuan akuntansi PSAK dan **Kurs Pajak mingguan KMK** untuk perhitungan PPN pada Faktur Pajak — celah yang kerap terlewat pada ERP asing tanpa lokalisasi mendalam.
6. **UU KUP (Ketentuan Umum dan Tata Cara Perpajakan — Retensi 10 Tahun)**:
   - UU KUP mewajibkan penyimpanan buku, catatan, dan dokumen dasar perpajakan sekurang-kurangnya **10 tahun**. Arsitektur on-premise ERP ini (MariaDB + MinIO + `AuditLog` + `PeriodClosing`) perlu menetapkan kebijakan arsip non-destruktif (*soft-delete* / *immutable ledger* untuk jurnal terposting & dokumen pajak) serta strategi penyimpanan lampiran Faktur/Bukti Potong jangka panjang.
7. **UU PDP (UU No. 27 Tahun 2022 — Pelindungan Data Pribadi)**:
   - Mengelola data KTP/NPWP karyawan, pelanggan perorangan, pengemudi armada, dan log akses menempatkan ERP di bawah rezim UU PDP.
   - Sistem sudah memiliki fondasi kuat melalui `AuditLogController`, `SecurityLog`, kontrol izin per endpoint, serta **`PersonPseudonymizer`** + **`AssistantUrlGuard`** pada Asisten AI yang mencegah pengiriman data pribadi mentah ke endpoint LLM sembarangan dan memungkinkan seluruh inferensi AI berjalan di **LLM self-hosted on-premise**.

### 4.2 Peta Posisi Strategis: Di Mana ERP Ini Menang vs Tertinggal

```
                  Kedaulatan Data On-Premise & TCO Non-Per-Seat
                                      ▲
                                      │
          [ERP Ini (Target Fase 1–3)] ★
          • Nol biaya per-seat SaaS   │
          • Self-hosted AI + PII Mask │
          • 1999-IBC + EAM/Fleet QR   │
                                      │         [HashMicro Core]
                                      │         • Unlimited user (paket)
                                      │         • Native ID Tax & HR
                                      │
  ◄───────────────────────────────────┼───────────────────────────────────►
  Fokus Inti Lokal & Operasional      │      Kedalaman Global & Enterprise
                                      │
                  [Odoo Ent/SaaS]     │     [D365 BC]      [NetSuite / SAP]
                  • UX cepat & modul  │     • Ekosistem    • Konsolidasi global
                    luas (per-seat)   │       M365/Copilot   & kompleksitas tinggi
                                      │                    • Biaya TCO tertinggi
                                      ▼
                    Ketergantungan Cloud Vendor & Lisensi Per-Seat
```

#### Keunggulan Struktural yang Harus Dipertahankan
1. **Ekonomi Lisensi Nol Biaya *Per-Seat***: Berbeda dari Oracle NetSuite, SAP S/4HANA Cloud, Dynamics 365 Business Central, maupun Odoo Enterprise/SaaS yang membebankan biaya bulanan/tahunan per pengguna, model *on-premise* ERP ini sangat kompetitif bagi perusahaan distribusi, jasa, dan multi-cabang Indonesia yang memiliki puluhan hingga ratusan staf gudang, kasir cabang, driver, dan tim operasional lapangan.
2. **Kedaulatan Data Penuh & AI Tersemat Self-Hosted**: Dengan **55 berkas** layanan asisten AI (F0+F1, 11 tool terintegrasi RBAC, `AssistantUrlGuard`, `PersonPseudonymizer`), perusahaan teregulasi (kesehatan, logistik, energi, jasa B2B) memperoleh kecerdasan AI operasional tanpa mengirim data keuangan atau PII ke cloud publik vendor ERP asing.
3. **Fondasi Operasional Khusus yang Sudah Jadi**: `1999-IBC` (*Inter-Branch Clearing*), `Asset` + `VehicleLoan` berbasis QR *security checkpoint*, serta mesin `Pipeline` & `ApprovalFlow` dengan delegasi sudah teruji di produksi — sesuatu yang pada pesaing sering memerlukan kustomisasi atau *add-on* mahal.

#### 5 Penghambat Teratas Adopsi Pasar Indonesia (Penentu Prioritas Roadmap)
1. **Tidak adanya Tax Engine & Coretax DJP** (`P0` legal blocker).
2. **Terputusnya hulu Order-to-Cash** — belum ada Quotation, Sales Order, Delivery Order, Sales Return, dan UI `ProductPrice` (`P0` commercial blocker).
3. **Ketiadaan kedalaman WMS** — belum ada *lot/serial*, *expiry*, *barcode* gudang mobile, *reorder point*, dan *landed cost* (`P1` operational blocker).
4. **Tidak adanya CRM & Sales Pipeline** untuk mengonversi prospek menjadi penawaran (`P1`).
5. **Tidak adanya HRM/Payroll Indonesia** — absensi, cuti, **PPh 21 TER**, dan **BPJS** (`P1`), diikuti kebutuhan lanjutan Multi-Currency FX (H3-Wave2), MRP/Subscriptions (aktivasi stub V2), serta konsolidasi multi-PT (`P2`).

---

## 5. Navigasi Dokumen Terkait

- **Status Aktual Kodebase & Model Stub V2:** [IMPLEMENTATION_STATUS.md](../database/IMPLEMENTATION_STATUS.md)
- **Urutan Prioritas Modul, DAG Ketergantungan & Non-Goals (Fase 1–4):** [module-priority-roadmap.md](./module-priority-roadmap.md)
- **Strategi Diferensiasi AI, Mobile Capacitor & Multi-Company:** [platform-differentiation-strategy.md](./platform-differentiation-strategy.md)
- **Blueprint Eksekusi Fase 1 Track 1A (Tax Engine & Coretax DJP):** [phase-1a-tax-coretax-blueprint.md](./phase-1a-tax-coretax-blueprint.md)
- **Blueprint Eksekusi Fase 1 Track 1B (`document_sequences`, `ProductPrice` V2 & O2C):** [phase-1b-o2c-pricing-blueprint.md](./phase-1b-o2c-pricing-blueprint.md)
- **Panduan Rollout, Operasional On-Premise (`U4–U6`), & Tata Kelola UU PDP/UU KUP:** [phase-1-rollout-and-operations.md](./phase-1-rollout-and-operations.md)
