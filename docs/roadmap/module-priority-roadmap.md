# Master Roadmap Prioritas Modul ERP (Fase 1–4)

> **✅ STATUS PENYELESAIAN `v1.8.0`:** Seluruh Fase 1–4 telah **selesai dan ter-merge** ke `main` — Fase 1: `16/16` PR, Fase 2: `23/23` PR, Fase 3: `19/19` PR, Fase 4: `34/34` PR (**total `92/92` PR**). Status implementasi aktual per modul: [IMPLEMENTATION_STATUS.md](../database/IMPLEMENTATION_STATUS.md) (baseline empiris `v1.8.0`: `113` berkas route API, `159` entri menu, `74` panduan pengguna, `187` model, `241` migrasi, `67` seeder).
>
> **Catatan konteks historis:** Seluruh rujukan ke baseline `HEAD a57cc6bc` (`v1.4.0`) di bawah — termasuk bagian *Koreksi Faktual dari Audit Kode Aktual*, status stub V2, dan `document_sequences` "masih terbuka" — adalah **potret historis sebelum Fase 1–4 dikerjakan** dan dipertahankan sebagai konteks keputusan perencanaan, **bukan** kondisi repositori saat ini.

> **Status:** Kanonis — Pemilik Tunggal Peta Jalan Produk (`Canonical Roadmap Owner`)  
> **Menggantikan:** Bagian historis `## Roadmap Implementasi` (`### Fase 1`–`### Fase 4`) pada [IMPLEMENTATION_STATUS.md](../database/IMPLEMENTATION_STATUS.md)  
> **Baseline Audit Kode (historis, pra-Fase 1):** `HEAD a57cc6bcab45367d9e1e8b89d2a34a784d007630` (`v1.4.0`, `74` berkas route API, `107` entri menu, `62` panduan pengguna, `109` model, `157` migrasi)  
> **Dokumen Terkait:** [erp-competitive-analysis.md](./erp-competitive-analysis.md) | [phase-1a-tax-coretax-blueprint.md](./phase-1a-tax-coretax-blueprint.md) | [phase-1b-o2c-pricing-blueprint.md](./phase-1b-o2c-pricing-blueprint.md) | [platform-differentiation-strategy.md](./platform-differentiation-strategy.md) | [phase-1-rollout-and-operations.md](./phase-1-rollout-and-operations.md)

---

## 1. Keputusan Strategis Pemilik

Dokumen ini merupakan satu-satunya acuan kanonis (*single source of truth*) untuk urutan investasi fitur, batas lingkup rilis, kontrak evolusi skema basis data, serta tata kelola dependensi lintas modul mulai dari baseline `v1.4.0` ke atas.

### 1.1 Segmen Target & Prinsip Penyelenggaraan

| Dimensi Strategis | Keputusan Pemilik (Kanonis) | Implikasi Arsitektur & Produk |
|---|---|---|
| **Segmen Target Utama** | **Distribusi / Trading + Jasa / Operasional Indonesia (UKM hingga Menengah-Atas)** | Siklus penjualan wajib mendukung barang fisik (stok gudang, Surat Jalan) **dan** transaksi jasa/operasional non-stok sejak Fase 1 tanpa memaksa alur gudang. |
| **Model Deployment** | **100% On-Premise Self-Hostable** | Seluruh modul inti (akuntansi, pajak/Coretax XML-CSV, O2C, WMS, HRM, hingga Asisten AI lokal) harus berjalan mandiri di infrastruktur klien tanpa ketergantungan SaaS berbayar atau PJAP berbayar wajib. |
| **Arsitektur Entitas** | **1 Perusahaan Multi-Cabang (`1999-IBC`) s.d. Fase 2 → Multi-Entity Consolidation di Fase 4** | Memanfaatkan mekanisme kliring antar-cabang [user-guide-inter-branch-clearing.md](../user-guide-inter-branch-clearing.md) untuk operasi multi-cabang hingga Fase 2, lalu mengaktifkan konsolidasi multi-perusahaan di Fase 4 tanpa migrasi destruktif. |
| **Netralitas Produk** | **Zero Brand Hardcoding** | Nama perusahaan, logo, konfigurasi fiskal, dan tarif pajak disimpan di `Setting::get(...)`, tabel konfigurasi data-driven, atau `.env` — bukan konstanta kode. |

### 1.2 Koreksi Faktual dari Audit Kode Aktual (`HEAD a57cc6bc`) — *historis, pra-Fase 1*

Sebelum menyusun prioritas Fase 1–4, hasil audit empiris terhadap repositori pada `HEAD a57cc6bc` mengoreksi beberapa asumsi dokumen desain lama (seperti [00_products_design.md](../database/00_products_design.md)) agar tidak terjadi salah urutan maupun duplikasi skema:

1. **Kebijakan Mata Uang Saat Ini adalah IDR-Only (`H3-Wave2` di Fase 2):**
   [user-guide-multi-currency.md](../user-guide-multi-currency.md) mendokumentasikan pembatasan **IDR-only** di seluruh form manual dan impor Excel untuk Purchase Order, Supplier Bill, Customer Invoice, AP Payment, AR Receipt, dan Asset. Dukungan penuh multi-currency FX (`H3-Wave2`, termasuk pemisahan Kurs Pajak KMK dan kurs komersial PSAK 10) dijadwalkan secara eksplisit pada **Fase 2**.
2. **`product_stocks` Sudah Dihapus dan Digantikan `stock_movements.warehouse_id`:**
   Tabel `product_stocks` (yang masih disebut pada dokumen desain awal [00_products_design.md](../database/00_products_design.md)) telah dihapus oleh migrasi `database/migrations/2026_05_24_000929_drop_product_stocks_table.php`. Saldo kuantitas dan biaya rata-rata bergerak kini dilacak per `warehouse_id` di `stock_movements` (`app/Models/StockMovement.php`) melalui `balance_after` dan `average_cost_after` pada 15 nilai enum `movement_type` (termasuk `sales`, `sales_return`, dan `*_reversal`). Seluruh desain reservasi stok Order-to-Cash Fase 1 dan WMS Fase 2 wajib dibangun di atas `stock_movements.warehouse_id`, bukan `product_stocks`.
3. **`journal_entry_id` Inventory/Purchasing & Auto-Posting AR/AP Sudah Tersedia:**
   - Kolom `journal_entry_id` (nullable FK ke `journal_entries`) sudah hadir di keempat tabel & model: `GoodsReceipt`, `SupplierReturn`, `StockAdjustment`, dan `StockTransfer`.
   - Auto-posting jurnal AR/AP sudah berjalan melalui `PostCustomerInvoiceJournalAction`, `PostArReceiptJournalAction`, `PostCreditNoteJournalAction`, `PostSupplierBillJournalAction`, dan `PostApPaymentJournalAction` (memakai `ResolveControlAccountAction` dan `AccountMapping`; teruji di `tests/Feature/AccountingPosting/ArJournalPostingTest.php` dan `tests/Feature/AccountingPosting/ApJournalPostingTest.php`).
   - Perilaku saat ini memposting `item->line_total` yang sudah inklusif `tax_percent` langsung ke akun item terhadap akun kontrol AR `11200` / AP `21100` tanpa memisahkan baris PPN/PPh terpisah. Pemisahan baris jurnal nilai dasar komersial (`base_amount`, bukan `dpp_amount` saat `DPP Nilai Lain`) vs PPN/PPh ditambahkan secara aditif di **Fase 1 Track 1A** dengan tetap menjaga kompatibilitas dokumen lama.
4. **`document_sequences` Masih Terbuka:**
   Belum ada migrasi `document_sequences` maupun model `DocumentSequence` di `database/migrations/` dan `app/Models/`. Kebutuhan penomoran dokumen terpusat (per cabang, prefix, periode, reset tahunan/bulanan, aman konkurensi) masuk sebagai prasyarat fondasi di **Fase 1 Track 1B**.
5. **Status Aktual 5 Model Stub V2 (`0` Hit Controller/Route/UI):**
   Kelima model hasil penyelarasan skema V2 (`ProductPrice`, `BillOfMaterial`, `ProductionOrder`, `SubscriptionPlan`, `CustomerSubscription`) sudah memiliki tabel migrasi dan kelas Eloquent, namun memiliki `0` referensi pada controller, route API, maupun antarmuka pengguna:
   - `ProductPrice` (`product_prices`: `product_id`, `customer_category_id`, `price`, `effective_from`, `effective_until`) diaktifkan pada **Fase 1 Track 1B**.
   - `BillOfMaterial`, `ProductionOrder`, `SubscriptionPlan`, dan `CustomerSubscription` dipertahankan sebagai skema pasif hingga diaktifkan pada **Fase 4**.

---

## 2. Matriks Skor Prioritas Berbobot (5 Kriteria)

Penentuan urutan modul di seluruh Fase 1–4 menggunakan model evaluasi berbobot 5 kriteria (skala **1–5** per kriteria) untuk menghilangkan bias subjektif. Kompleksitas implementasi dinyatakan melalui **Band Ukuran PR Atomik** (`<=300 LOC / <=12 files` per PR sesuai standar eksekusi repo), bukan estimasi jam, hari, atau minggu kalender.

### 2.1 Definisi Kriteria & Bobot

| Kode | Kriteria | Bobot | Skala Skor `1` | Skala Skor `5` |
|---|---|---|---|---|
| **K1** | **Dampak Bisnis (Segmen Distribusi + Jasa ID)** | `25%` | Dampak niche/sekunder bagi segmen target | Membuka alur pendapatan utama perusahaan distribusi & jasa |
| **K2** | **Kepatuhan Legal & Regulasi Indonesia** | `25%` | Tidak berdampak langsung ke kepatuhan statutori | Prasyarat hukum wajib (PPN/PPh/Coretax/PPh 21/UU KUP/UU PDP) |
| **K3** | **Ketergantungan Teknis (Daya Ungkit Hilir)** | `20%` | Modul daun (*leaf*) tanpa modul hilir bergantung | Fondasi wajib bagi banyak modul di fase berikutnya |
| **K4** | **Leverage Skema & Mesin Eksisting `v1.4.0`** | `15%` | Membutuhkan subsistem baru dari nol | Memanfaatkan penuh tabel stub V2, `Pipeline`, `ApprovalFlow`, `1999-IBC`, atau AR/GL eksisting |
| **K5** | **Efisiensi Kompleksitas (Band PR Atomik)** | `15%` | Kompleksitas sangat tinggi (`Band XL`: `>= 9 PR` atau lintas banyak subsistem) | Kompleksitas ringkas (`Band S`: `1–3 PR` @ `<=300 LOC / <=12 files`) |

**Rumus Skor Tertimbang:** `Skor = 0.25*K1 + 0.25*K2 + 0.20*K3 + 0.15*K4 + 0.15*K5`

**Konvensi Band Ukuran PR Atomik (`<=300 LOC / <=12 files` per PR):**
- **Band S:** `1–3` PR atomik
- **Band M:** `4–6` PR atomik
- **Band L:** `7–8` PR atomik
- **Band XL:** `9–12` PR atomik

### 2.2 Tabel Skor Prioritas Seluruh Modul (Fase 1–4)

| Modul | Fase | K1 Bisnis (25%) | K2 Legal ID (25%) | K3 Fondasi (20%) | K4 Leverage (15%) | K5 Efisiensi (15%) | Skor Total | Band Ukuran PR (`<=300 LOC / <=12 files`) |
|---|---|---|---|---|---|---|---|---|
| **Tax Engine & Coretax** | Fase 1 (1A) | 5 | 5 | 5 | 4 | 2 | **4.40** | **Band L** (`8` PR atomik: `T1A-PR1`–`T1A-PR8`) |
| **Order-to-Cash (O2C)** | Fase 1 (1B) | 5 | 4 | 5 | 5 | 2 | **4.30** | **Band L** (amplop gabungan Track 1B: `8` PR atomik `T1B-PR1`–`T1B-PR8`; inti O2C menempati `T1B-PR4`–`T1B-PR8` termasuk jalur jasa) |
| **Document Sequences** | Fase 1 (1B) | 4 | 3 | 5 | 4 | 5 | **4.10** | **Band S** (`1` PR atomik: `T1B-PR1` dalam amplop Track 1B) |
| **Product Pricing V2** | Fase 1 (1B) | 5 | 2 | 4 | 5 | 5 | **4.05** | **Band S** (`2` PR atomik: `T1B-PR2`–`T1B-PR3` di atas tabel `product_prices` dalam amplop Track 1B) |
| **WMS Lanjutan** | Fase 2 | 5 | 2 | 3 | 4 | 2 | **3.25** | **Band L** (`7–8` PR atomik aditif atas `stock_movements`) |
| **Multi-Currency FX (H3-Wave2)** | Fase 2 | 4 | 4 | 3 | 3 | 3 | **3.50** | **Band M** (`5–6` PR atomik: Kurs Pajak KMK + PSAK 10) |
| **Asisten AI Gelombang 2** | Fase 2 | 4 | 3 | 2 | 5 | 4 | **3.50** | **Band M** (`4–6` PR atomik di atas F0–F1 eksisting: Pilar 1A `2` PR + Pilar 1B `4` PR) |
| **CRM Pipeline** | Fase 2 | 4 | 1 | 2 | 4 | 4 | **2.85** | **Band M** (`4` PR atomik memanfaatkan `Pipeline`) |
| **HRM & Payroll Indonesia** | Fase 3 | 4 | 5 | 2 | 3 | 1 | **3.25** | **Band XL** (`9–11` PR atomik: PPh 21 TER, BPJS, ESS, UU PDP) |
| **Expense Petty Cash & Cash Flow Forecast** | Fase 3 | 4 | 2 | 2 | 4 | 4 | **3.10** | **Band M** (`4–5` PR atomik di atas GL & `1999-IBC`) |
| **Subscription & Recurring Billing** | Fase 4 | 3 | 2 | 1 | 5 | 4 | **2.80** | **Band M** (`4` PR atomik di atas stub `subscription_*`) |
| **Manufacturing & MRP (BOM / ProductionOrder)** | Fase 4 | 3 | 1 | 1 | 5 | 2 | **2.25** | **Band L** (`7–8` PR atomik di atas stub `bill_of_materials` & `production_orders`) |
| **Multi-Entity Consolidation** | Fase 4 | 3 | 3 | 2 | 3 | 1 | **2.50** | **Band XL** (`9–10` PR atomik: aktivasi `Company` & eliminasi) |
| **Project Accounting & PSA** | Fase 4 | 3 | 1 | 1 | 3 | 2 | **1.95** | **Band M** (`5–6` PR atomik) |
| **Webhook & Scoped API Key Hub** | Fase 4 | 2 | 2 | 1 | 4 | 4 | **2.40** | **Band S** (`3` PR atomik on-premise event dispatcher) |

> **Catatan Penyelarasan Skor vs Urutan Fase:** Pada Fase 2, `Multi-Currency FX (H3-Wave2)` dan `Asisten AI Gelombang 2` memiliki skor sangat kompetitif (`3.50`) namun tetap dieksekusi di Fase 2 karena membutuhkan fondasi O2C + Tax Engine Fase 1. Sebaliknya, `HRM & Payroll Indonesia` (`3.25`) berada di Fase 3 karena kompleksitas Band XL (`PPh 21 TER`, `BPJS`, `UU PDP`) dan tidak menjadi pemblokir langsung siklus penjualan/pajak inti Fase 1–2.

---

## 3. Urutan Resmi Fase 1–4

### 3.1 Fase 1 — Pondasi Komersial & Kepatuhan Legal Indonesia

Fase 1 menutup celah komersial dan kepatuhan regulasi paling kritis terhadap kompetitor sekaligus membuka siklus pendapatan lengkap bagi perusahaan distribusi/trading dan jasa/operasional Indonesia.

#### Track 1A: Tax Engine Data-Driven & Ekspor Coretax DJP
Rujukan cetak biru teknis dan backlog PR atomik: **[phase-1a-tax-coretax-blueprint.md](./phase-1a-tax-coretax-blueprint.md)**.
- **Tax Engine bertanggal efektif (`effective_from` / `effective_to`):** konfigurasi data-driven 100% tanpa hardcode tarif statutori dalam kode untuk PPN, `DPP Nilai Lain`, serta pemotongan/pemungutan PPh 23, PPh 4(2), dan PPh 22.
- **Identitas Pajak Indonesia:** kolom aditif nullable pada pelanggan, pemasok, dan cabang untuk NPWP 16-digit, NIK, NITKU 22-digit, serta status PKP.
- **Siklus Dokumen Pajak:** penerbitan Faktur Pajak, Faktur Pengganti, Nota Retur, dan Bukti Potong PPh (termasuk alokasi kredit potong pada pelunasan `ArReceipt`/`ApPayment`).
- **Ekspor Coretax DJP Mandiri:** generator XML/CSV berversi secara native PHP melalui antrean asinkron (`queue:work` ke MinIO agar aman Laravel Octane) tanpa ketergantungan PJAP berbayar wajib, dilengkapi gerbang peninjauan konsultan pajak sebelum pelaporan produksi.
- **Kompatibilitas Mundur & Dual-Mode Jurnal `v1.4.0`:** sinkronisasi kolom `tax_amount` eksisting dan guard `tax_document_lines` pada action auto-posting AR/AP agar jurnal lama tetap memposting `line_total` tanpa regresi.

#### Track 1B: `document_sequences`, Aktivasi `ProductPrice` V2, & Order-to-Cash (O2C)
Rujukan cetak biru teknis dan backlog PR atomik: **[phase-1b-o2c-pricing-blueprint.md](./phase-1b-o2c-pricing-blueprint.md)**.
- **`document_sequences`:** tabel dan layanan penomoran dokumen atomik terpusat (per cabang/tipe dokumen/periode) yang dibutuhkan seluruh dokumen O2C dan pajak.
- **Aktivasi UI/API `ProductPrice` V2:** membangun antarmuka dan endpoint di atas tabel `product_prices` yang sudah ada (ekstensi aditif minimal untuk cabang, tier kuantitas minimum, mata uang, dan indikator inklusif pajak).
- **Siklus Order-to-Cash Lengkap (Barang Fisik):** `SalesQuotation` → `SalesOrder` (validasi batas kredit & reservasi stok di atas `stock_movements.warehouse_id`) → `DeliveryOrder` (Surat Jalan, pengurangan stok & jurnal HPP/COGS) → `CustomerInvoice` → `ArReceipt` / `SalesReturn` + `CreditNote`.
- **Dukungan Eksplisit Transaksi `Jasa / Operasional` Non-Stok:** `SalesQuotation` dan `SalesOrder` dengan baris produk bertipe `service` atau item non-stok dapat ditagihkan langsung maupun bertahap (*milestone billing* / persentase progres termin) ke `CustomerInvoice` **tanpa wajib membuat `DeliveryOrder`**, sekaligus mendukung pemotongan PPh 23 / PPh 4(2) saat pelunasan `ArReceipt`.
- **Kompatibilitas Standalone `CustomerInvoice` `v1.4.0`:** `CustomerInvoice` dan `CreditNote` tetap dapat dibuat langsung secara standalone (`sales_order_id` dan `delivery_order_id` bersifat nullable) agar alur kerja pengguna `v1.4.0` tetap utuh.

### 3.2 Fase 2 — Kedalaman Operasional, Penjualan, FX & Keunggulan AI

Fase 2 memperdalam kapabilitas gudang, saluran penjualan hulu, transaksi lintas mata uang, dan diferensiasi platform on-premise AI/Mobile:

- **WMS Lanjutan (Ekstensi Aditif):** dibangun di atas `stock_movements.warehouse_id`, Purchase Order, Goods Receipt, dan Delivery Order tanpa menulis ulang modul Inventory/P2P eksisting. Mencakup pelacakan Lot/Batch, Serial Produk, Expiry Date, strategi pengeluaran FIFO/FEFO, pemindaian Barcode Mobile, titik pemesanan ulang (*Reorder Point*), dan alokasi *Landed Cost* impor/pengiriman ke harga pokok persediaan.
- **CRM Pipeline:** pengelolaan Lead, Opportunity, riwayat aktivitas prospek, serta konversi langsung menjadi `SalesQuotation` Track 1B dengan memanfaatkan kembali mesin `Pipeline` dan `ApprovalFlow` eksisting.
- **Full Multi-Currency FX (`H3-Wave2`):** mencabut kebijakan IDR-only pada [user-guide-multi-currency.md](../user-guide-multi-currency.md) menjadi dukungan penuh transaksi valuta asing, pemeliharaan **Kurs Pajak KMK** terpisah dari **kurs komersial PSAK 10** (selisih kurs terealisasi pada pelunasan dan revaluasi akhir periode).
- **Asisten AI Gelombang 2 & Mobile Barcode/Offline:** mengoptimalkan konsumsi token baseline observasi `10k–12k` menuju target `<=3k–4k tokens_in`/giliran, aktivasi opt-in SSE streaming F0d yang aman Laravel Octane (`<=3 detik` hold), serta F2 Draft Actions (*prefill* formulir dengan konfirmasi manusia, *zero auto-write DB*). Rujukan strategi lengkap: **[platform-differentiation-strategy.md](./platform-differentiation-strategy.md)**.

### 3.3 Fase 3 — SDM & Kas Indonesia

Fase 3 melengkapi kebutuhan operasional internal perusahaan Indonesia yang berdampak pada beban operasional dan kontrol likuiditas:

- **HRM & Payroll Indonesia:** pengelolaan absensi, cuti, lembur, perhitungan gaji berbasis aturan data-driven **PPh 21 TER** & iuran **BPJS Kesehatan / Ketenagakerjaan**, penerbitan Slip Gaji, portal *Employee Self-Service* (ESS), jurnal otomatis beban gaji ke GL per cabang (`1999-IBC`), serta masking ketat data pribadi sensitif sesuai **UU PDP**.
- **Expense / Petty Cash & Cash Flow Forecast:** pengelolaan kas kecil per cabang, klaim biaya/reimburse karyawan dan uang muka operasional (*cash advance*), serta proyeksi arus kas (*Cash Flow Forecast*) berbasis jadwal jatuh tempo AR, AP, PO, SO, dan jadwal penggajian.

### 3.4 Fase 4 — Ekspansi Vertikal & Grup Enterprise

Fase 4 mengaktifkan modul vertikal khusus dan skala grup multi-entitas setelah fondasi komersial, operasional, dan kepatuhan Indonesia stabil:

- **Manufacturing & MRP:** aktivasi penuh stub `BillOfMaterial` (`bill_of_materials`) dan `ProductionOrder` (`production_orders`) untuk perencanaan kebutuhan material (*MRP*), konsumsi bahan baku (`production_consume`), dan keluaran barang jadi (`production_output`) di `stock_movements`.
- **Subscription & Recurring Billing:** aktivasi penuh stub `SubscriptionPlan` (`subscription_plans`) dan `CustomerSubscription` (`customer_subscriptions`) untuk penagihan berulang terjadwal yang otomatis menerbitkan `CustomerInvoice` Track 1B beserta Faktur Pajak Track 1A.
- **Project Accounting & PSA:** struktur rincian kerja (*WBS*), pencatatan jam kerja (*timesheet*) dari modul HRM, alokasi biaya proyek, dan pengakuan pendapatan berbasis progres proyek jasa skala besar.
- **Multi-Entity Consolidation:** aktivasi model `Company` dari status stub menjadi entitas hukum multi-perusahaan penuh, eliminasi transaksi antar-perusahaan (*intercompany elimination*), dan laporan keuangan konsolidasi grup.
- **On-Premise Webhook & Scoped API Key Hub:** dispatcher event asinkron berbasis antrean lokal dan pengelolaan *Scoped API Key* per modul/entitas untuk integrasi aman dengan sistem eksternal klien tanpa ketergantungan iPaaS SaaS eksternal.

---

## 4. Graf Dependensi DAG Asiklik (Fase 1–4)

Graf di bawah menjamin seluruh pengembangan bergerak satu arah (**0 siklus**) dan tidak ada modul pada fase ke-$k$ yang bergantung pada modul di fase $> k$.

### 4.1 Diagram Alur Ketergantungan (`mermaid flowchart TD`)

```mermaid
flowchart TD
    %% Fase 1
    P1_TAX["F1: Tax Engine & Coretax"]
    P1_SEQ["F1: Document Sequences"]
    P1_PRC["F1: Product Pricing V2"]
    P1_O2C["F1: Order-to-Cash (O2C)"]

    P1_TAX --> P1_O2C
    P1_SEQ --> P1_O2C
    P1_PRC --> P1_O2C

    %% Fase 2
    P2_WMS["F2: WMS Lanjutan"]
    P2_CRM["F2: CRM Pipeline"]
    P2_FX["F2: Multi-Currency FX (H3-Wave2)"]
    P2_AI["F2: Asisten AI Gelombang 2"]

    P1_SEQ --> P2_WMS
    P1_O2C --> P2_WMS
    P1_O2C --> P2_CRM
    P1_TAX --> P2_FX
    P1_O2C --> P2_FX
    P1_O2C --> P2_AI
    P2_CRM --> P2_AI

    %% Fase 3
    P3_HRM["F3: HRM & Payroll Indonesia"]
    P3_EXP["F3: Expense Petty Cash & Cash Flow Forecast"]

    P1_TAX --> P3_HRM
    P1_SEQ --> P3_HRM
    P1_SEQ --> P3_EXP
    P1_O2C --> P3_EXP
    P2_FX --> P3_EXP

    %% Fase 4
    P4_MRP["F4: Manufacturing & MRP (BOM / ProductionOrder)"]
    P4_SUB["F4: Subscription & Recurring Billing"]
    P4_PSA["F4: Project Accounting & PSA"]
    P4_MEC["F4: Multi-Entity Consolidation"]
    P4_WHB["F4: Webhook & Scoped API Key Hub"]

    P1_O2C --> P4_MRP
    P2_WMS --> P4_MRP
    P1_TAX --> P4_SUB
    P1_PRC --> P4_SUB
    P1_O2C --> P4_SUB
    P1_O2C --> P4_PSA
    P3_HRM --> P4_PSA
    P3_EXP --> P4_PSA
    P1_TAX --> P4_MEC
    P2_FX --> P4_MEC
    P3_EXP --> P4_MEC
    P1_O2C --> P4_WHB
    P4_MEC --> P4_WHB
```

### 4.2 Matriks Dependensi Terstruktur (Kanonis & Terverifikasi DAG)

Setiap baris pada tabel berikut menggunakan nama modul persis sama untuk validasi graf asiklik otomatis (`Depends_On_Phase <= Phase`, `0` siklus):

| Module | Phase | Depends_On_Modules | Depends_On_Phase |
|---|---|---|---|
| Tax Engine & Coretax | 1 | - | - |
| Document Sequences | 1 | - | - |
| Product Pricing V2 | 1 | - | - |
| Order-to-Cash (O2C) | 1 | Tax Engine & Coretax, Document Sequences, Product Pricing V2 | 1 |
| WMS Lanjutan | 2 | Document Sequences, Order-to-Cash (O2C) | 1 |
| CRM Pipeline | 2 | Order-to-Cash (O2C) | 1 |
| Multi-Currency FX (H3-Wave2) | 2 | Tax Engine & Coretax, Order-to-Cash (O2C) | 1 |
| Asisten AI Gelombang 2 | 2 | Order-to-Cash (O2C), CRM Pipeline | 1, 2 |
| HRM & Payroll Indonesia | 3 | Tax Engine & Coretax, Document Sequences | 1 |
| Expense Petty Cash & Cash Flow Forecast | 3 | Document Sequences, Order-to-Cash (O2C), Multi-Currency FX (H3-Wave2) | 1, 2 |
| Manufacturing & MRP (BOM / ProductionOrder) | 4 | Order-to-Cash (O2C), WMS Lanjutan | 1, 2 |
| Subscription & Recurring Billing | 4 | Tax Engine & Coretax, Product Pricing V2, Order-to-Cash (O2C) | 1 |
| Project Accounting & PSA | 4 | Order-to-Cash (O2C), HRM & Payroll Indonesia, Expense Petty Cash & Cash Flow Forecast | 1, 3 |
| Multi-Entity Consolidation | 4 | Tax Engine & Coretax, Multi-Currency FX (H3-Wave2), Expense Petty Cash & Cash Flow Forecast | 1, 2, 3 |
| Webhook & Scoped API Key Hub | 4 | Order-to-Cash (O2C), Multi-Entity Consolidation | 1, 4 |

---

## 5. Kontrak Evolusi Skema `branch_id` / `company_id` & Disposisi Stub `Company`

### 5.1 Fakta Aktual `App\Models\Company` pada `HEAD a57cc6bc` — *historis, pra-Fase 1*

Audit empiris kode menunjukkan kondisi aktual model `Company` (`app/Models/Company.php`, migrasi `database/migrations/2026_07_10_000000_create_companies_table.php`):
- Kolom tabel `companies` hanya terdiri dari: `id`, `name`, `created_at`, `updated_at`.
- `App\Models\Company` memiliki **`0` import langsung** di controller, route API, maupun UI pengguna akhir.
- Model ini hanya direferensikan secara internal oleh empat berkas: `app/Models/Branch.php`, `app/Models/Employment.php`, `app/Models/VehicleLoan.php`, dan `app/Imports/EmployeeImport.php`.

### 5.2 Kontrak Wajib Skema Fase 1–4

Untuk memungkinkan transisi mulus dari arsitektur **1 Perusahaan Multi-Cabang (`1999-IBC`)** menuju **Multi-Entity Consolidation (Fase 4)** tanpa migrasi destruktif maupun penulisan ulang kueri inti:

1. **Kolom Wajib pada Seluruh Tabel Baru Fase 1–3:**
   Setiap tabel transaksi dan master ekstensi baru yang dibuat pada Fase 1–3 (mis. `sales_quotations`, `sales_orders`, `delivery_orders`, `sales_returns`, `tax_invoices`, `withholding_tax_slips`, `coretax_export_batches`, `stock_lots`, `crm_leads`, `payroll_runs`, `expense_claims`) **wajib** menyertakan:
   - `branch_id` (referensi ke `branches`, non-null pada dokumen transaksi agar kompatibel penuh dengan kliring antar-cabang `1999-IBC` per baris jurnal); dan
   - Kolom cadangan `company_id` (`nullable()->default(1)` dengan indeks / FK ke `companies`, otomatis terisi dari `branch.company_id` atau default entitas `1`).
2. **Disposisi Pembekuan Stub `Company` hingga Fase 4:**
   - Hingga berakhirnya Fase 3, stub `App\Models\Company` **dibekukan**: tidak dibuatkan CRUD UI, menu sidebar di `MenuSeeder`, maupun pengalih entitas (*tenant switcher*) di antarmuka pengguna akhir.
   - Pengaturan identitas perusahaan tetap menggunakan `Setting::get('company_name')` dan `Setting::get('company_logo_path')` sesuai Core Rule 0.
   - Aktivasi penuh multi-entitas (isolasi scope query per `company_id`, pemetaan `1999-IBC` intra-entitas vs akun antar-perusahaan terpisah, serta eliminasi konsolidasi) baru dibuka pada **Fase 4**.

---

## 6. Profil Skala Target, Aturan Ekstensi Aditif `v1.4.0`, & Kontrol UU PDP

### 6.1 Profil Skala Target On-Premise

Seluruh desain indeks basis data, paginasi server-side, pemrosesan antrean (`queue:work`), serta kompatibilitas Laravel Octane pada Fase 1–4 wajib menargetkan batas skala operasional berikut:

| Parameter Skala | Target Desain Minimum | Implikasi Arsitektur |
|---|---|---|
| **Cabang / Gudang** | `10–50` cabang/gudang | Indeks komposit `(branch_id, ...)` & `(warehouse_id, product_id)` pada transaksi dan `stock_movements`; kliring `1999-IBC` otomatis per jurnal. |
| **Katalog Produk (SKU)** | `5.000–50.000` (`5k–50k`) SKU | Pencarian & lookup `ProductPrice` wajib memakai indeks `(product_id, customer_category_id, effective_from, effective_until)` dan paginasi server-side. |
| **Pengguna Serentak** | `50–300` *concurrent users* | Layanan PHP wajib stateless (kompatibel **Laravel Octane**), cache lookup aturan pajak via Valkey/Redis, dan kunci sekuens dokumen bebas *deadlock*. |
| **Volume Dokumen Bulanan** | `<= 50.000` (`<=50k`) baris invoice / DO per bulan | Posting jurnal masif, kalkulasi HPP/FX, dan pembuatan XML/CSV Coretax dijalankan asinkron via Laravel Queue ke object storage MinIO. |
| **Retensi Data Pajak & Akuntansi** | **10 tahun wajib sesuai UU KUP** | Arsip dokumen akuntansi/pajak terposting dan jejak audit dipertahankan minimal 10 tahun dengan strategi partisi/arsip indeks yang tidak melambatkan kueri operasional harian. |

### 6.2 Aturan Ekstensi Aditif `v1.4.0` (Zero Destructive Rewrite)

Seluruh penambahan modul Fase 1–4 wajib mematuhi prinsip ekstensi aditif di atas fondasi `v1.4.0` yang telah terbukti stabil:
1. **Modul Stabil yang Dilarang Ditulis Ulang Secara Destruktif:** R2R (`JournalEntry`, `CoaVersion`, `PeriodClosing`, `ReportConfiguration`), P2P (`PurchaseRequest`, `PurchaseOrder`, `GoodsReceipt`, `SupplierBill`, `SupplierReturn`, `ApPayment`), Inventory (`StockMovement`, `StockAdjustment`, `StockTransfer`), AR (`CustomerInvoice`, `ArReceipt`, `CreditNote`), EAM (`Asset`, pemeliharaan aset), Vehicle Loans, `ApprovalFlow`, `Pipeline`, serta backend Asisten AI F0–F1 (`app/Services/Assistant/`).
2. **Kompatibilitas Kontrak Eksisting:**
   - Kolom `tax_amount` pada tabel transaksi P2P/AR tetap diisi dan tersinkron otomatis dari total baris pajak Track 1A.
   - Pembuatan `CustomerInvoice` dan `CreditNote` secara standalone tanpa `SalesOrder` maupun `DeliveryOrder` tetap dipertahankan (`nullable` FK).
   - Perubahan skema pada tabel eksisting hanya menambah kolom nullable/bernilai bawaan atau tabel anak baru, disertai backfill aman tanpa mengunci tabel produksi dalam waktu lama.

### 6.3 Kontrol Kepatuhan UU PDP (UU No. 27 Tahun 2022) Lintas-Fase

| Fase | Subjek & Data Pribadi (PII) | Kontrol Teknis & Hukum Wajib |
|---|---|---|
| **Fase 1** | NPWP 16-digit, NIK/KTP (untuk wajib pajak orang pribadi/e-Faktur/Coretax), NITKU 22-digit, kontak pelanggan/pemasok | Pembatasan akses berbasis izin granular (`tax_master.*`, `tax_report.*`), pencatatan akses & perubahan melalui `AuditLogController` / `Spatie\Activitylog\Models\Activity`, serta aturan **retensi wajib 10 tahun UU KUP** yang secara hukum mengesampingkan hak penghapusan UU PDP pada dokumen akuntansi dan pajak yang telah terposting. |
| **Fase 2** | Nama orang, identitas kontak, dan teks bebas transaksi yang diproses Asisten AI & Mobile | Redaksi/pseudonimisasi otomatis via `PersonPseudonymizer` sebelum panggilan endpoint LLM eksternal, dukungan mode 100% lokal (`ASSISTANT_ALLOW_CLOUD=false`), dan enkripsi penyimpanan lokal/antrean sinkronisasi offline perangkat mobile. |
| **Fase 3** | NIK karyawan, NPWP pribadi, nomor rekening bank, status PTKP, komponen gaji, BPJS, serta lampiran cuti sakit/medis | Enkripsi/masking pada kolom sensitif di UI & ekspor, pemisahan izin khusus HR Payroll vs manajer lini di ESS, dan retensi terpisah untuk dokumen non-fiskal vs bukti potong PPh 21 (tunduk 10 tahun UU KUP). |
| **Fase 4** | Data lintas-entitas grup perusahaan & payload integrasi eksternal | Isolasi kueri ketat berbasis `company_id`, daftar putih (*allowlist*) field per *Scoped API Key*, dan penandatanganan HMAC serta penolakan *wildcard* PII pada payload Webhook Hub. |

---

## Non-Goals

Tabel berikut menetapkan ruang lingkup yang **secara tegas ditolak** dari roadmap agar investasi pengembangan tetap fokus pada segmen Distribusi/Trading + Jasa/Operasional Indonesia serta prinsip 100% on-premise mandiri:

| Area yang Ditolak | Alasan Strategis & Keputusan | Status |
|---|---|---|
| **POS** (Point of Sale kasir ritel/toko fisik, laci kasir, struk thermal ritel B2C) | Di luar segmen target distribusi B2B dan jasa operasional; membutuhkan topologi kasir *real-time* ritel yang berbeda dari siklus Quotation–SO–DO–Invoice. | **Ditolak (Out of Scope)** |
| **e-Commerce** (etalase toko daring B2C, keranjang belanja publik, *payment gateway* marketplace konsumen) | ERP ini berfokus pada sistem back-office, penjualan B2B, dan operasional internal; integrasi eksternal yang diperlukan ditangani di Fase 4 melalui Webhook & Scoped API Key Hub. | **Ditolak (Out of Scope)** |
| **no-code Studio** (pembangun aplikasi, form designer, atau skema tabel dinamis tanpa kode bagi pengguna akhir) | Menambah kompleksitas perawatan skema, performa kueri, dan risiko keamanan tipe data di luar kendali migrasi Laravel teruji. | **Ditolak (Out of Scope)** |
| **Ketergantungan Layanan SaaS / PJAP Berbayar Wajib** | Melanggar prinsip 100% on-premise self-hostable; pelaporan pajak menggunakan ekspor XML/CSV Coretax DJP standar secara native PHP (integrasi PJAP eksternal hanya mungkin sebagai adapter opsional di luar inti). | **Ditolak (Out of Scope)** |
