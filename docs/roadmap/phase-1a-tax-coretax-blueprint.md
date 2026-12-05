# Cetak Biru Arsitektur Fase 1 Track 1A: Tax Engine Data-Driven & Ekspor Coretax DJP

> **Status:** Cetak Biru Teknis Kanonis — Track 1A (Fase 1)  
> **Baseline Audit Kode:** `HEAD a57cc6bcab45367d9e1e8b89d2a34a784d007630` (`v1.4.0`)  
> **Dokumen Induk:** [module-priority-roadmap.md](./module-priority-roadmap.md) (`Band L`: 8 PR atomik `T1A-PR1`–`T1A-PR8`, skor prioritas `4.40`)  
> **Dokumen Terkait:** [erp-competitive-analysis.md](./erp-competitive-analysis.md) | [platform-differentiation-strategy.md](./platform-differentiation-strategy.md) | [phase-1b-o2c-pricing-blueprint.md](./phase-1b-o2c-pricing-blueprint.md) | [phase-1-rollout-and-operations.md](./phase-1-rollout-and-operations.md)

---

## 1. Ringkasan Eksekutif & Posisi di Roadmap

Track 1A membangun mesin perpajakan Indonesia (*Tax Engine*) yang bersifat **data-driven 100%**, kompatibel mundur penuh dengan perilaku posting jurnal `v1.4.0`, serta siap mengekspor pelaporan **Coretax DJP** (XML/CSV) secara mandiri (*self-hosted*, *zero* ketergantungan SaaS PJAP berbayar wajib).

Dalam graf ketergantungan asiklik [module-priority-roadmap.md](./module-priority-roadmap.md), Track 1A merupakan prasyarat hulu (*upstream*) bagi:
- **Fase 1 Track 1B:** `Order-to-Cash (O2C)` (faktur penjualan barang & jasa non-stok beserta Faktur Pajak & PPh);
- **Fase 2:** `Multi-Currency FX (H3-Wave2)` (integrasi penuh Kurs Pajak KMK vs kurs komersial PSAK 10);
- **Fase 3:** `HRM & Payroll Indonesia` (pola mesin aturan pajak bertanggal efektif);
- **Fase 4:** `Subscription & Recurring Billing` dan `Multi-Entity Consolidation`.

---

## 2. Prinsip Kepatuhan & Larangan Hardcode Tarif Statutori

Seluruh implementasi Track 1A wajib mematuhi empat aturan kepatuhan non-negosiable berikut:

1. **Larangan Keras Hardcode Tarif & Skema Pajak dalam Kode:**
   - **DILARANG KERAS** menanam (*hardcode*) tarif PPN, faktor pengali **`DPP Nilai Lain`** (misalnya penyesuaian dasar pengenaan pajak sesuai PMK 131/2024 atau regulasi penerusnya), tarif pemotongan/pemungutan PPh 21 TER, PPh 23, PPh Pasal 4(2), PPh 22, kode objek pajak DJP, maupun versi skema XML/CSV Coretax sebagai konstanta PHP, *enum* PHP, ataupun konstanta TypeScript.
   - Nilai contoh seperti tarif atau faktor pengali hanya boleh muncul di dokumentasi/seeder awal sebagai konfigurasi awal yang sepenuhnya dapat diubah admin/konsultan pajak melalui antarmuka master pajak tanpa *deployment* kode.

2. **Aturan Data-Driven Bertanggal Efektif (`effective_from` / `effective_to`):**
   - Setiap tarif dan formula perhitungan disimpan sebagai baris aturan di tabel `tax_rules (planned)` dengan rentang tanggal berlaku inklusif **`effective_from`** (wajib) dan **`effective_to`** (nullable untuk aturan yang masih berlaku).
   - Resolusi aturan pajak pada saat transaksi selalu dievaluasi berdasarkan **tanggal faktur/dokumen pajak** (*tax point*), bukan tanggal input sistem saat ini, sehingga dokumen mundur (*backdated*) pada periode yang belum ditutup tetap menggunakan tarif yang sah pada tanggal transaksinya.
   - Perhitungan `DPP Nilai Lain` dijalankan menggunakan parameter data-driven (`dpp_basis_type`, `dpp_multiplier`, dan `calculation_formula` JSON untuk aturan pembulatan DJP) yang tersimpan di `tax_rules (planned)`, lalu hasil parameter tersebut dibekukan (*snapshot*) ke `tax_document_lines (planned)` saat dokumen diterbitkan.

3. **Template Ekspor Coretax Berversi (*Versioned Export Templates*):**
   - Struktur XML dan CSV Coretax DJP tidak boleh ditanam permanen sebagai string statis di satu kelas *exporter*.
   - Pemetaan elemen XML/CSV, *namespace*, kode transaksi faktur, serta versi skema (mis. `schema_version`) dikelola sebagai konfigurasi template berversi (`coretax_export_templates (planned)` atau entri `Setting` terstruktur berversi) sehingga penyesuaian format DJP dapat dilakukan secara aditif atau lewat pembaruan template tanpa merusak arsip historis batch lama.

4. **Gerbang Wajib Tanda Tangan / Review Konsultan Pajak Eksternal (`U6`):**
   - **Gerbang `U6` (External Tax Consultant Sign-off Gate):** Sebelum aturan pajak (`tax_rules (planned)`) maupun versi template ekspor Coretax diizinkan untuk pelaporan produksi ke DJP, sistem wajib menegakkan alur persetujuan konsultan pajak eksternal.
   - Setiap paket aturan / versi template ekspor menyimpan jejak verifikasi: `consultant_approved_at`, `consultant_approved_by_name`, `consultant_license_ref`, `schema_version`, dan `u6_verification_notes`.
   - Batch ekspor produksi (`coretax_export_batches (planned)`) menolak pengunduhan berstatus *production-ready* apabila ada aturan pajak atau versi template di dalam batch yang belum memiliki status persetujuan **`U6`** aktif (mode simulasi/sandbox tetap diizinkan untuk pengujian konsultan dengan penanda `is_simulation = true`).

5. **Kepatuhan Retensi UU KUP & Perlindungan PII (UU PDP):**
   - Dokumen pajak dan jurnal terkait wajib dipertahankan minimal **10 tahun sesuai UU KUP** (mengesampingkan permintaan penghapusan data UU PDP untuk catatan fiskal terposting).
   - Kolom PII pajak (`npwp_16`, `nik`, `nitku_22`) dilindungi oleh kontrol akses granular (`tax_master.*`, `tax_report.*`, `coretax_export.*`) dan seluruh mutasi master pajak/faktur/ekspor tercatat melalui `LogsFinancialActivity` / `Spatie\Activitylog\Models\Activity` seperti pada `app/Models/CustomerInvoice.php` dan `app/Models/Setting.php`.

---

## 3. Spesifikasi Skema & Ekstensi Aditif

Seluruh perubahan skema wajib mematuhi **Aturan Ekstensi Aditif `v1.4.0`** dan **Kontrak Evolusi Skema (§5)** pada [module-priority-roadmap.md](./module-priority-roadmap.md):
- Setiap tabel transaksi dan batch baru wajib memiliki `branch_id` (referensi ke `branches`, non-null pada transaksi operasional agar kompatibel dengan kliring antar-cabang `1999-IBC`) serta kolom cadangan `company_id` (`nullable()->default(1)`, indeks/FK ke `companies`, otomatis diisi dari `branch.company_id` atau default `1`).
- Semua berkas migrasi, model, tabel, dan kelas baru di bawah ini bertanda **`(planned)`**.

### 3.1 Ekstensi Kolom Nullable Aditif pada Tabel Master Eksisting

| Tabel Eksisting | Model Eksisting | Kolom Aditif `(planned)` | Tipe & Aturan | Tujuan Coretax DJP |
|---|---|---|---|---|
| `customers` | `app/Models/Customer.php` | `npwp_16`, `nik`, `nitku_22`, `is_pkp`, `pkp_number`, `pkp_registered_at`, `tax_address` | `string(16)` nullable, `string(16)` nullable, `string(22)` nullable, `boolean` default `false`, `string(64)` nullable, `date` nullable, `text` nullable | Identitas lawan transaksi Faktur Pajak Keluaran & pemotong PPh pelanggan (NPWP 16-digit / NIK OP / NITKU cabang 22-digit). |
| `suppliers` | `app/Models/Supplier.php` | `npwp_16`, `nik`, `nitku_22`, `is_pkp`, `pkp_number`, `pkp_registered_at`, `tax_address` | `string(16)` nullable, `string(16)` nullable, `string(22)` nullable, `boolean` default `false`, `string(64)` nullable, `date` nullable, `text` nullable | Identitas PKP penerbit Faktur Pajak Masukan & penerima Bukti Potong PPh 23/4(2)/22. |
| `branches` | `app/Models/Branch.php` | `npwp_16`, `nitku_22`, `is_pkp`, `tax_office_code`, `tax_address` | `string(16)` nullable, `string(22)` nullable, `boolean` default `false`, `string(16)` nullable, `text` nullable | Identitas Tempat Kegiatan Usaha (TKU / NITKU 22-digit) cabang penerbit Faktur Pajak & Bukti Potong Coretax. |

> **Validasi Format Identitas:** Validasi panjang digit (`npwp_16` = 16 digit numerik, `nik` = 16 digit numerik, `nitku_22` = 22 digit numerik) diterapkan di *Form Request* saat nilai diisi, dengan tetap membolehkan `null` agar pelanggan/pemasok lama pada `v1.4.0` tidak rusak saat transaksi non-faktur pajak.

### 3.2 Tabel Baru `(planned)`

#### A. `tax_groups (planned)` — Pengelompokan Pajak Produk/Jasa
- **Model:** `app/Models/TaxGroup.php (planned)`
- **Kolom inti:** `id`, `company_id` (`nullable()->default(1)`, FK `companies`), `code` (unique, mis. `PPN-STD`, `PPN-NILAI-LAIN`, `JASA-PPH23`), `name`, `tax_category` (`vat` | `withholding` | `composite`), `description` (nullable), `is_active` (`boolean`, default `true`), `created_at`, `updated_at`.
- **Relasi:** `hasMany(TaxRule::class)`. (Catatan: penautan opsional ke produk/jasa dan item O2C melalui `tax_group_id` nullable di tabel produk/item diaktifkan secara aditif tanpa memaksa baris lama memiliki `tax_group_id`).

#### B. `tax_rules (planned)` — Aturan Tarif, Formula DPP & Akun GL Bertanggal Efektif
- **Model:** `app/Models/TaxRule.php (planned)`
- **Kolom inti:**
  - `id`, `company_id` (`nullable()->default(1)`, FK `companies`), `tax_group_id` (FK ke `tax_groups (planned)`), `code` (`string(64)`), `name` (`string(150)`),
  - `tax_type` (`ppn_output` | `ppn_input` | `pph_23` | `pph_4_2` | `pph_22` | `ppnbm`),
  - `tax_object_code` (`string(32)` nullable — kode objek pajak DJP dari data master),
  - `rate_percent` (`decimal(8,4)` — tarif persentase dari tabel, bukan konstanta kode),
  - `dpp_basis_type` (`full_price` | `dpp_nilai_lain` | `custom_formula`),
  - `dpp_multiplier` (`decimal(12,8)` default `1.00000000` — faktor pengali `DPP Nilai Lain` berbasis data, mis. faktor pengali sesuai regulasi yang aktif pada tanggalnya),
  - `calculation_formula` (`json` nullable — parameter metode pembulatan, urutan diskon, dan basis DPP khusus),
  - `is_inclusive` (`boolean` default `false`), `is_withholding` (`boolean` default `false`), `is_creditable` (`boolean` default `true`),
  - **`account_id`** (`foreignId` wajib ke `accounts.id` — akun GL pajak seperti PPN Keluaran, PPN Masukan, Piutang/Prepaid PPh, atau Utang PPh),
  - **`effective_from`** (`date`), **`effective_to`** (`date` nullable),
  - `is_active` (`boolean` default `true`),
  - `consultant_approved_at` (`timestamp` nullable — jejak gerbang `U6`), `consultant_approved_by_name` (`string(150)` nullable), `consultant_license_ref` (`string(100)` nullable), `u6_verification_notes` (`text` nullable),
  - `created_at`, `updated_at`.
- **Indeks & Kendala:** Indeks komposit `(tax_group_id, effective_from, effective_to, is_active)` dan `(tax_type, effective_from, effective_to)`; validasi overlap tanggal per `(tax_group_id, tax_type)` agar resolusi tarif selalu deterministik.

#### C. `tax_document_lines (planned)` — Rincian Pajak per Dokumen & Baris Transaksi
- **Model:** `app/Models/TaxDocumentLine.php (planned)`
- **Kolom inti:**
  - `id`, `branch_id` (FK `branches`), `company_id` (`nullable()->default(1)`, FK `companies`),
  - `taxable_type` + `taxable_id` (`morphs('taxable')` — menunjuk `PurchaseOrder`, `SupplierBill`, `CustomerInvoice`, `CreditNote`),
  - `taxable_item_type` + `taxable_item_id` (`nullableMorphs('taxable_item')` — menunjuk baris item dokumen),
  - `tax_rule_id` (FK `tax_rules (planned)`), `account_id` (snapshot FK `accounts.id`),
  - `tax_type` (`string(32)`), `is_withholding` (`boolean`), `is_creditable` (`boolean`),
  - `base_amount` (`decimal(18,2)` — nilai dasar transaksi komersial sebelum pajak),
  - `dpp_multiplier_snapshot` (`decimal(12,8)`), `dpp_amount` (`decimal(18,2)`),
  - `rate_percent_snapshot` (`decimal(8,4)`), `tax_amount` (`decimal(18,2)`),
  - `transaction_currency` (`string(3)` default `'IDR'`), `tax_exchange_rate` (`decimal(18,6)` default `1.000000`),
  - `dpp_idr` (`decimal(18,2)`), `tax_amount_idr` (`decimal(18,2)`),
  - `created_at`, `updated_at`.
- **Indeks:** `(taxable_type, taxable_id)`, `(branch_id, tax_type)`, `(tax_rule_id)`.

#### D. `tax_invoices (planned)` — Faktur Pajak, Faktur Pengganti & Nota Retur
- **Model:** `app/Models/TaxInvoice.php (planned)`
- **Kolom inti:**
  - `id`, `branch_id` (FK `branches`), `company_id` (`nullable()->default(1)`, FK `companies`),
  - `direction` (`output` | `input`),
  - `document_kind` (`faktur_pajak` | `faktur_pengganti` | `nota_retur`),
  - `source_type` + `source_id` (`morphs('source')` — `CustomerInvoice`, `SupplierBill`, atau `CreditNote`),
  - `replaced_tax_invoice_id` (nullable self-FK ke `tax_invoices.id` untuk menautkan rantai **Faktur Pengganti** ke faktur asal maupun **Nota Retur** ke Faktur Pajak yang diretur),
  - `tax_invoice_number` (`string(64)`), `transaction_code` (`string(16)` nullable — kode transaksi dari konfigurasi data-driven), `replacement_sequence` (`unsignedInteger` default `0`; `0` untuk normal/Nota Retur, `>= 1` untuk Faktur Pengganti),
  - `tax_date` (`date`), `tax_period_month` (`unsignedTinyInteger`), `tax_period_year` (`unsignedSmallInteger`),
  - `counterparty_name` (`string(255)`), `counterparty_npwp_16` (`string(16)` nullable), `counterparty_nik` (`string(16)` nullable), `counterparty_nitku_22` (`string(22)` nullable), `counterparty_address` (`text` nullable),
  - `currency` (`string(3)` default `'IDR'`),
  - **`tax_exchange_rate`** (`decimal(18,6)` default `1.000000` — **Kurs Pajak KMK** yang terpisah dari kurs komersial PSAK 10 pada dokumen akuntansi),
  - **`dpp_idr`** (`decimal(18,2)`), **`ppn_idr`** (`decimal(18,2)`), `ppnbm_idr` (`decimal(18,2)` default `0.00`),
  - `status` (`draft` | `ready_to_export` | `exported` | `reported` | `replaced` | `cancelled`),
  - `coretax_export_batch_id` (nullable FK ke `coretax_export_batches (planned)`),
  - `journal_entry_id` (nullable FK ke `journal_entries` — untuk jurnal selisih/koreksi PPN khusus saat Faktur Pengganti diterbitkan terpisah dari invoice asal),
  - `created_by`, `approved_by`, `approved_at`, `created_at`, `updated_at`.
- **Aturan Rantai Faktur Pengganti & Nota Retur:**
  - Penerbitan **Faktur Pengganti** mengunci status Faktur Pajak asal menjadi `replaced` (tidak dihapus, menjaga audit trail 10 tahun UU KUP) dan membuat baris `tax_invoices` baru dengan `document_kind = 'faktur_pengganti'`, `replaced_tax_invoice_id = parent.id`, serta `replacement_sequence = parent.replacement_sequence + 1`.
  - Penerbitan **Nota Retur** tertaut ke `CreditNote` (`app/Models/CreditNote.php`) dan referensi Faktur Pajak asal via `replaced_tax_invoice_id`, menurunkan DPP & PPN masa pajak retur secara terdokumentasi.

#### E. `withholding_tax_slips (planned)` — Bukti Potong PPh & Alokasi Kredit Potong Pelunasan
- **Model:** `app/Models/WithholdingTaxSlip.php (planned)`
- **Kolom inti:**
  - `id`, `branch_id` (FK `branches`), `company_id` (`nullable()->default(1)`, FK `companies`),
  - `direction` (`receivable_credit` — Bukti Potong diterima dari pelanggan atas `CustomerInvoice` | `payable_withheld` — Bukti Potong diterbitkan ke pemasok atas `SupplierBill`),
  - `slip_number` (`string(64)`), `slip_date` (`date`), `tax_period_month` (`unsignedTinyInteger`), `tax_period_year` (`unsignedSmallInteger`),
  - `tax_rule_id` (FK `tax_rules (planned)`), `account_id` (snapshot FK `accounts.id`),
  - `customer_invoice_id` (nullable FK `customer_invoices.id`), `supplier_bill_id` (nullable FK `supplier_bills.id`),
  - `ar_receipt_id` (nullable FK `ar_receipts.id`), `ap_payment_id` (nullable FK `ap_payments.id`),
  - `counterparty_name`, `counterparty_npwp_16`, `counterparty_nik`, `counterparty_nitku_22`,
  - `dpp_amount` (`decimal(18,2)`), `rate_percent_snapshot` (`decimal(8,4)`), `withholding_amount` (`decimal(18,2)`),
  - `currency` (`string(3)` default `'IDR'`), `tax_exchange_rate` (`decimal(18,6)` default `1.000000`), `withholding_amount_idr` (`decimal(18,2)`),
  - `status` (`draft` | `issued` | `allocated` | `exported` | `void`),
  - `coretax_export_batch_id` (nullable FK `coretax_export_batches (planned)`), `created_by`, `created_at`, `updated_at`.
- **Ekstensi Alokasi Pelunasan agar Invoice/Bill Lunas Tidak Nyangkut `partially_paid`:**
  - Tambah kolom aditif default `0`:
    - `ar_receipt_allocations`: `withholding_amount` (`decimal(18,2)` default `0`), `withholding_tax_slip_id` (nullable FK `withholding_tax_slips (planned)`).
    - `ap_payment_allocations`: `withholding_amount` (`decimal(18,2)` default `0`), `withholding_tax_slip_id` (nullable FK `withholding_tax_slips (planned)`).
    - `customer_invoices` & `supplier_bills`: `withholding_tax_amount` (`decimal(18,2)` default `0`).
  - Pada `app/Actions/ArReceipts/SyncArReceiptAllocationsAction.php` (`refreshInvoices` & `assertWithinOutstanding`) serta `app/Models/CustomerInvoice.php` (`updatePaymentStatus`): `SyncArReceiptAllocationsAction` mengagregasi `amount_received = SUM(allocated_amount + discount_given)` dan `withholding_tax_amount = SUM(withholding_amount)` dari alokasi berstatus posted, lalu menghitung `amount_due = grand_total - amount_received - credit_note_amount - withholding_tax_amount`, sementara `CustomerInvoice::updatePaymentStatus()` menghitung `$totalSettled = amount_received + credit_note_amount + withholding_tax_amount`. Contoh: tagihan `11.100.000` dengan kas diterima `10.900.000` dan kredit potong PPh 23 `200.000` menghasilkan `amount_due = 0.00` dan status langsung **`paid`**, tidak nyangkut `partially_paid`.
  - Hal yang sama berlaku simetris pada `app/Actions/ApPayments/SyncApPaymentAllocationsAction.php` (`refreshBills` & `assertWithinOutstanding`) dan `app/Models/SupplierBill.php` (`updatePaymentStatus`): `amount_paid = SUM(allocated_amount + discount_taken)`, `withholding_tax_amount = SUM(withholding_amount)`, `amount_due = grand_total - amount_paid - withholding_tax_amount`, serta `amount_paid + withholding_tax_amount >= grand_total` menggeser tagihan ke status **`paid`**.

#### F. `coretax_export_batches (planned)` & `coretax_export_templates (planned)`
- **Model:** `app/Models/CoretaxExportBatch.php (planned)`, `app/Models/CoretaxExportTemplate.php (planned)`
- **Kolom inti `coretax_export_batches (planned)`:** `id`, `branch_id` (FK `branches`), `company_id` (`nullable()->default(1)`, FK `companies`), `batch_number` (`string(64)` unique), `export_type` (`vat_output_xml` | `vat_input_csv` | `nota_retur_xml` | `withholding_bupot_xml` | `withholding_bupot_csv`), `coretax_export_template_id` (FK), `schema_version` (`string(50)`), `tax_period_month`, `tax_period_year`, `is_simulation` (`boolean` default `false`), `record_count` (`unsignedInteger`), `total_dpp_idr` (`decimal(18,2)`), `total_tax_idr` (`decimal(18,2)`), `status` (`queued` | `processing` | `completed` | `failed`), `storage_disk` (`string(32)`), `storage_path` (`string(255)` nullable), `checksum_sha256` (`string(64)` nullable), `consultant_signoff_ref` (`string(100)` nullable), `error_message` (`text` nullable), `requested_by`, `completed_at`, `created_at`, `updated_at`.
- **Stateless Laravel Octane, Queue `queue:work` & Cache Valkey:**
  - Job `app/Jobs/GenerateCoretaxExportBatchJob.php (planned)` memproses batch XML/CSV secara asinkron di `queue:work` dan mengunggah hasil langsung ke object storage **MinIO** (`Storage::disk(...)`), tanpa menulis berkas persisten di worker atau menyimpan state di memori PHP antar-request sehingga aman penuh untuk **Laravel Octane**.
  - Lookup aturan pajak aktif (`TaxRuleRepository (planned)` / `TaxRuleLookupService (planned)`) di-cache di **Valkey** dengan kunci terparameter `(branch/group, tax_date)` dan diinvalidasi atomik melalui `TaxRuleObserver (planned)` serta `TaxGroupController (planned)` setiap kali data aturan atau grup pajak berubah maupun mendapat persetujuan `U6`.

---

## 4. Kompatibilitas Mundur & Aturan Dual-Mode Jurnal `v1.4.0`

Bagian ini bersifat **kritis**: seluruh tes eksisting pada `tests/Feature/AccountingPosting/ArJournalPostingTest.php` dan `tests/Feature/AccountingPosting/ApJournalPostingTest.php` **wajib tetap hijau 100% tanpa modifikasi asersi eksisting**.

### 4.1 Fakta Aktual `v1.4.0` & Sinkronisasi Kolom `tax_amount`

Pada baseline `v1.4.0`:
- `app/Actions/AccountingPosting/PostCustomerInvoiceJournalAction.php` mengagregasi `$item->line_total` (yang sudah inklusif `tax_percent`) ke baris kredit akun item terhadap debit AR `11200`.
- `app/Actions/AccountingPosting/PostSupplierBillJournalAction.php` mengagregasi `$item->line_total` (atau nilai GR + selisih harga `51000` untuk item terkait `goods_receipt_item_id`) ke baris debit terhadap kredit AP `21100`.
- `app/Actions/AccountingPosting/PostCreditNoteJournalAction.php` mengagregasi `$item->line_total` ke baris debit terhadap kredit AR `11200`.

**Aturan Sinkronisasi Kolom `tax_amount`:**
- Kolom `tax_amount` yang sudah ada pada model `app/Models/PurchaseOrder.php`, `app/Models/SupplierBill.php`, `app/Models/CustomerInvoice.php`, dan `app/Models/CreditNote.php` **tetap dipertahankan**.
- Ketika `SyncDocumentTaxLinesAction (planned)` dipanggil pada dokumen yang menggunakan `tax_rules (planned)`, kolom header `tax_amount` otomatis disinkronkan dari jumlah `tax_document_lines.tax_amount` untuk pajak transaksi non-withholding (sehingga laporan ringkasan, `grand_total`, dan integrasi lama yang membaca `$doc->tax_amount` tetap konsisten).
- Dokumen lama atau input manual tanpa `tax_document_lines` tetap mengisi `tax_amount` dengan alur `v1.4.0`.

### 4.2 Matriks Dual-Mode Guard pada Action Posting Jurnal

| Action Posting Jurnal | Kondisi `tax_document_lines` / Slip Potong | Perilaku Jurnal Mode Legacy (`v1.4.0`) | Perilaku Jurnal Mode Tax Engine (`Track 1A`) |
|---|---|---|---|
| `app/Actions/AccountingPosting/PostCustomerInvoiceJournalAction.php` | `taxDocumentLines` kosong vs terisi | **Identik `v1.4.0`:** Debit AR `11200` = `SUM(item.line_total)`, Kredit akun pendapatan item = `item.line_total`. | **Pemisahan Nilai Komersial (`base_amount`) vs PPN:** Debit AR `11200` = `base_amount + tax_amount`; Kredit akun pendapatan item = **`base_amount`** (nilai dasar komersial bersih sebelum pajak, **BUKAN `dpp_amount`** saat `DPP Nilai Lain`, bebas *double-counting* dari `line_total`); Kredit akun PPN Keluaran (`tax_line.account_id`) = `tax_line.tax_amount` (dihitung dari `dpp_amount = base_amount * dpp_multiplier`, sementara `dpp_amount` dipakai khusus untuk menghitung `tax_amount` dan mengisi kolom DPP pada Faktur Pajak / ekspor Coretax). |
| `app/Actions/AccountingPosting/PostSupplierBillJournalAction.php` | `taxDocumentLines` kosong vs terisi | **Identik `v1.4.0`:** Debit akun beban / GR-IR + selisih `51000` = `SUM(item.line_total)`, Kredit AP `21100`. | **Pemisahan Nilai Komersial (`base_amount`) vs PPN Masukan:** Debit akun beban / GR-IR = **`base_amount`** (nilai dasar komersial bersih sebelum pajak, **BUKAN `dpp_amount`** saat `DPP Nilai Lain`; ditambah PPN non-creditable jika `is_creditable = false`); selisih harga GR vs bill dibandingkan pada basis `base_amount` bersih ke `51000`; Debit PPN Masukan (`tax_line.account_id`) = `tax_line.tax_amount` (dihitung dari `dpp_amount = base_amount * dpp_multiplier`, jika `is_creditable = true`); Kredit AP `21100` = `base_amount + tax_amount` (sementara `dpp_amount` dipakai khusus untuk menghitung `tax_amount` dan kolom DPP Faktur Pajak Masukan / Coretax). |
| `app/Actions/AccountingPosting/PostCreditNoteJournalAction.php` | `taxDocumentLines` kosong vs terisi | **Identik `v1.4.0`:** Debit akun retur/allowance = `SUM(item.line_total)`, Kredit AR `11200`. | **Pemisahan Retur Komersial (`base_amount`) vs Koreksi PPN:** Debit akun retur/allowance = **`base_amount`** (nilai dasar komersial bersih sebelum pajak, **BUKAN `dpp_amount`** saat `DPP Nilai Lain`); Debit akun PPN Keluaran (`tax_line.account_id`) = `tax_line.tax_amount` (dihitung dari `dpp_amount = base_amount * dpp_multiplier`, sementara `dpp_amount` dipakai khusus untuk menghitung `tax_amount` dan kolom DPP Nota Retur / Coretax); Kredit AR `11200` = `base_amount + tax_amount`. |
| `app/Actions/AccountingPosting/PostArReceiptJournalAction.php` | Alokasi `withholding_tax_slip_id IS NULL` / `withholding_amount == 0` vs `withholding_tax_slip_id IS NOT NULL` AND `withholding_amount > 0` | **Identik `v1.4.0`:** Debit Bank `amount`, Debit Diskon AR `41900` (jika `> 0`), Kredit AR `11200` (`amount + discount`). | **Additive Guard Bukti Potong (hanya aktif bila `withholding_tax_slip_id IS NOT NULL` AND `withholding_amount > 0`):** Tambah baris Debit akun Prepaid/Piutang Kredit Potong PPh (`slip.account_id`, dengan fallback ke `Setting` default `tax_pph_prepaid_default_account_id` jika slip terlepas/null) = `withholdingTotal`, dan Kredit AR `11200` = `amount + discount + withholdingTotal`. |
| `app/Actions/AccountingPosting/PostApPaymentJournalAction.php` | Alokasi `withholding_tax_slip_id IS NULL` / `withholding_amount == 0` vs `withholding_tax_slip_id IS NOT NULL` AND `withholding_amount > 0` | **Identik `v1.4.0`:** Debit AP `21100` (`amount + discount`), Kredit Bank `amount`, Kredit Diskon AP `51900` (jika `> 0`). | **Additive Guard Bukti Potong (hanya aktif bila `withholding_tax_slip_id IS NOT NULL` AND `withholding_amount > 0`):** Debit AP `21100` = `amount + discount + withholdingTotal`, Kredit Bank `amount`, Kredit Diskon AP `51900` (jika `> 0`), dan tambah baris Kredit akun Utang PPh (`slip.account_id`, dengan fallback ke `Setting` default `tax_pph_payable_default_account_id` jika slip terlepas/null) = `withholdingTotal`. |

**Jaminan Anti-Double-Counting & Konsistensi `DPP Nilai Lain` pada Mode Tax Engine:**
- Ketika `taxDocumentLines` ada pada `CustomerInvoice`, `SupplierBill`, atau `CreditNote`, baris pendapatan/beban/GR-variance/retur pada General Ledger **wajib selalu** menggunakan **`base_amount`** (nilai dasar komersial bersih sebelum pajak, **BUKAN `dpp_amount`** saat `DPP Nilai Lain`), sedangkan **`dpp_amount`** (`dpp_amount = base_amount * dpp_multiplier`, misalnya sesuai PMK 131/2024) dipakai khusus untuk menghitung `tax_amount` dan mengisi kolom DPP pada Faktur Pajak / Nota Retur / ekspor Coretax. Dengan demikian `base_amount + tax_amount === total_piutang_atau_utang`, sehingga seluruh perhitungan melewati `RoundsLineAmounts` dan `CreateJournalEntryAction` tetap seimbang (`SUM(debit) === SUM(credit)`) dan `DepartmentPostingRule` tetap berlaku khusus untuk akun pendapatan/beban (bukan akun pajak maupun akun kontrol AR/AP).

---

## 5. Resolusi Akun GL, PeriodClosing, Izin, Menu, UI & Native XML/CSV

### 5.1 Resolusi Akun GL Pajak & Batasan Tegas `AccountMapping`

Urutan resolusi akun GL pajak (PPN Masukan, PPN Keluaran, Prepaid/Piutang PPh, Utang PPh) diatur deterministik sebagai berikut:

1. **Primer (`tax_rules.account_id`):** Setiap baris di `tax_rules (planned)` menunjuk langsung ke `account_id` pada COA aktif.
2. **Default Sistem (`Setting` dengan `group = 'accounting'`):** Menggunakan mekanisme yang sudah terbukti di `app/Models/Setting.php`, `database/seeders/CoaSeeder.php`, dan `app/Http/Controllers/Admin/AdminSettingController.php` (mengikuti pola `asset_disposal_gain_account_id` & `inventory_in_transit_account_id`) untuk kunci default:
   - `tax_ppn_output_default_account_id`
   - `tax_ppn_input_default_account_id`
   - `tax_pph_prepaid_default_account_id`
   - `tax_pph_payable_default_account_id`
3. **Resolusi Lintas `CoaVersion` via `ResolveControlAccountAction`:** Ketika tanggal transaksi jatuh pada `CoaVersion` yang berbeda dari `CoaVersion` pemilik `tax_rules.account_id`, action posting mencari kode akun tersebut di `CoaVersion` tanggal jurnal lewat `app/Actions/AccountingPosting/ResolveControlAccountAction.php`.
4. **Batasan Tegas `AccountMapping` (`app/Models/AccountMapping.php`):**
   - **DILARANG menyimpan mapping akun pajak (`PPN`/`PPh`) ke dalam tabel `account_mappings`!**
   - Tabel `account_mappings` beserta `app/Models/AccountMapping.php` **HANYA dipakai sebagai fallback migrasi lintas `CoaVersion`** di dalam `ResolveControlAccountAction::resolveThroughMapping()` (misalnya saat kode akun pajak di COA tahun baru berbeda kode dengan COA tahun sebelumnya).

### 5.2 Integrasi `PeriodClosing` Lock

- Penerbitan, pembatalan, atau pembuatan Faktur Pengganti / Nota Retur pada `tax_invoices (planned)` dan `withholding_tax_slips (planned)` wajib memanggil `app/Actions/PeriodClosings/AssertPeriodOpenForPostingAction.php` terhadap `tax_date` / `slip_date` dan `fiscal_year_id`.
- Apabila periode bulanan (`closing_type = 'monthly'`) atau tahunan (`closing_type = 'annual'`) pada `app/Models/PeriodClosing.php` berstatus `closed`, operasi ditolak HTTP `422` sebelum menyentuh data maupun jurnal.

### 5.3 Izin (`PermissionSeeder`), Navigasi (`MenuSeeder`), `icon-map.ts`, `shadcn-ui` & i18n

- **Izin Granular di `database/seeders/PermissionSeeder.php`:**
  - `tax_master`, `tax_master.create`, `tax_master.edit`, `tax_master.delete`, `tax_master.approve_u6` (otorisasi persetujuan konsultan `U6`).
  - `tax_report`, `tax_report.create`, `tax_report.edit`, `tax_report.delete` (mencakup Faktur Pajak, Faktur Pengganti, Nota Retur, Bukti Potong PPh, dan Laporan SPT Masa).
  - `coretax_export`, `coretax_export.create` (antrean & unduh batch XML/CSV Coretax).
  - Seluruh `permissionPrefix` di `resources/js/utils/entityConfigs.ts` dan middleware route di `routes/api/` (`routes/api/tax-master.php (planned)`, `routes/api/tax-invoices.php (planned)` termasuk grup endpoint `withholding-tax-slips`, dan `routes/api/coretax-exports.php (planned)`) wajib sinkron dan lolos `npm run check:permission-prefixes`.
- **Menu Sidebar di `database/seeders/MenuSeeder.php` & `resources/js/lib/icon-map.ts`:**
  - Tambah grup/anak menu `Tax & Coretax` (`Tax Groups`, `Tax Rules`, `Tax Invoices`, `Withholding Slips`, `Coretax Exports`, `Tax Reconciliation Report`) dengan nama ikon Lucide valid (mis. `Receipt`, `FileCheck2`, `Scale`, `FileSpreadsheet`, `Download`, `ShieldCheck`).
  - Setiap ikon baru yang belum terdaftar (mis. `Receipt`, `FileCheck2`, `FileSpreadsheet`) **wajib** ditambahkan ke **dua tempat** di `resources/js/lib/icon-map.ts`: daftar `import { ... } from 'lucide-react'` dan objek `iconMap`. Dilarang mengandalkan fallback `CircleHelp`; wajib lolos `npm run check:menu-icons` (`0 missing`).
- **UI `shadcn-ui` & Theme Tokens (`0` Raw Colors):**
  - Seluruh halaman, formulir, filter, dan modal menggunakan primitives di `resources/js/components/ui/` (`Button`, `Input`, `Select`, `Dialog`, `Tabs`, `Table`, `Badge`, `Calendar`, `DropdownMenu`) serta komponen pola bersama seperti `createEntityCrudPage` dan `ReportDataTablePage` sesuai `docs/ui-design-rules.md`.
  - Wajib `0` pelanggaran pada `npm run check:raw-colors` (memakai token semantik seperti `text-success`, `bg-warning-soft`, `text-destructive`).
- **Paritas i18n `lang/id.json` & `lang/en.json`:**
  - Semua teks UI, label status (`faktur_pajak`, `faktur_pengganti`, `nota_retur`, status ekspor, status `U6`), serta pesan error validasi backend memiliki kunci identik di kedua berkas bahasa dan lolos `npm run check:backend-lang-keys`.

### 5.4 Generator XML/CSV Coretax Native PHP (Tanpa Ketergantungan PJAP Wajib)

- **Arsitektur Native On-Premise:**
  - Generasi XML (Faktur Pajak Keluaran, Nota Retur, Bukti Potong) dan CSV (Faktur Pajak Masukan, rekapitulasi Bukti Potong) dibangun menggunakan ekstensi PHP standar (`XMLWriter` / `DOMDocument` dan writer CSV stream) di `app/Services/Tax/CoretaxXmlExporter.php (planned)` dan `app/Services/Tax/CoretaxCsvExporter.php (planned)`.
  - Validasi XSD/skema dijalankan terhadap definisi skema lokal berversi sebelum status batch ditandai `completed`, lalu file disimpan ke MinIO dengan hash `SHA-256`.
  - **Zero SaaS PJAP Wajib:** Tidak ada panggilan API ke vendor PJAP berbayar dalam Track 1A. Apabila klien membutuhkan integrasi PJAP di kemudian hari, ekspansi hanya diizinkan melalui adapter kontrak opsional (`TaxSubmissionGatewayInterface (planned)`) di luar ruang lingkup Track 1A yang nonaktif secara default.

---

## 6. Backlog Kartu PR Atomik (`T1A-PR1` s.d. `T1A-PR8`)

Setiap kartu PR dibatasi ketat **`<=300 LOC / <=12 files`** (tidak termasuk berkas kunci/build otomatis) agar tinjauan kode, pengujian Pest/Playwright, dan kualitas SonarCloud tetap terkendali. Setiap kartu yang menambahkan berkas route baru di `routes/api/*.php` wajib mendaftarkannya secara eksplisit di `routes/api.php` (`require __DIR__ . '/api/<slug>.php';`).

| ID Kartu | Judul Singkat | `blocked_by` | Estimasi Ukuran |
|---|---|---|---|
| **T1A-PR1** | Fondasi Skema Pajak, Identitas Pajak Master & Setting GL Default | `-` | `<=280 LOC / <=11 files` |
| **T1A-PR2** | Backend API Master Tax Group & Tax Rule (`U6`), Setting GL Pajak & Cache Valkey | `T1A-PR1` | `<=290 LOC / <=10 files` |
| **T1A-PR3** | Kalkulator Pajak Data-Driven (`DPP Nilai Lain`), `tax_document_lines` & Dual-Mode Jurnal `v1.4.0` | `T1A-PR1`, `T1A-PR2` | `<=295 LOC / <=12 files` |
| **T1A-PR4** | Backend Faktur Pajak, Faktur Pengganti, Nota Retur, Kurs Pajak KMK, `PeriodClosing` Lock & Skema `withholding_tax_slips` | `T1A-PR2`, `T1A-PR3` | `<=290 LOC / 12 files` |
| **T1A-PR5** | Backend Bukti Potong PPh (`WithholdingTaxSlipController`) & Alokasi Kredit Potong Pelunasan `ArReceipt`/`ApPayment` | `T1A-PR3`, `T1A-PR4` | `<=295 LOC / 11 files` |
| **T1A-PR6** | Backend Generator XML/CSV Coretax Native (Queue + MinIO), Laporan SPT & Gerbang `U6` | `T1A-PR4`, `T1A-PR5` | `<=295 LOC / <=11 files` |
| **T1A-PR7** | Frontend UI Master Pajak (`TaxGroup`/`TaxRule`/`U6`), Menu, Ikon & Identitas Pajak Customer/Supplier/Branch | `T1A-PR2` | `<=295 LOC / <=11 files` |
| **T1A-PR8** | Frontend UI Faktur Pajak, Bukti Potong, Ekspor Coretax, Laporan SPT & User Guide | `T1A-PR4`, `T1A-PR5`, `T1A-PR6`, `T1A-PR7` | `<=295 LOC / <=10 files` |

---

### Kartu `T1A-PR1` — Fondasi Skema Pajak, Identitas Pajak Master & Setting GL Default
- **`blocked_by`:** `-`
- **Estimasi:** `<=280 LOC / <=11 files`
- **Daftar Path Terkait:**
  - `database/migrations/2026_12_10_000001_add_tax_identity_columns_to_customers_suppliers_branches.php (planned)`
  - `database/migrations/2026_12_10_000002_create_tax_groups_and_tax_rules_tables.php (planned)`
  - `database/migrations/2026_12_10_000003_add_default_tax_account_settings.php (planned)`
  - `app/Models/TaxGroup.php (planned)`
  - `app/Models/TaxRule.php (planned)`
  - `app/Models/Customer.php`
  - `app/Models/Supplier.php`
  - `app/Models/Branch.php`
  - `database/factories/TaxGroupFactory.php (planned)`
  - `database/factories/TaxRuleFactory.php (planned)`
  - `database/seeders/TaxRuleSeeder.php (planned)`
- **`Must-NOT-Have`:**
  - Dilarang menulis konstanta tarif PPN/PPh atau faktor `DPP Nilai Lain` di kode PHP.
  - Dilarang menyimpan mapping akun pajak di `account_mappings` (`app/Models/AccountMapping.php`).
  - Dilarang menulis string brand korporat atau nilai dummy (`sample`, `dummy`, `test`) di seeder.

### Kartu `T1A-PR2` — Backend API Master Tax Group & Tax Rule (`U6`), Setting GL Pajak & Cache Valkey
- **`blocked_by`:** `T1A-PR1`
- **Estimasi:** `<=290 LOC / <=10 files`
- **Daftar Path Terkait:**
  - `app/Http/Controllers/Tax/TaxGroupController.php (planned)`
  - `app/Http/Controllers/Tax/TaxRuleController.php (planned)`
  - `app/Http/Controllers/Admin/AdminSettingController.php` (ekspos & validasi 4 kunci default akun GL pajak di `group = 'accounting'`)
  - `app/Http/Requests/Tax/StoreTaxRuleRequest.php (planned)`
  - `app/Observers/TaxRuleObserver.php (planned)` (invalidasi cache Valkey atomik)
  - `app/Services/Tax/TaxRuleLookupService.php (planned)` (resolusi aturan bertanggal efektif + cache Valkey)
  - `routes/api/tax-master.php (planned)`
  - `routes/api.php` (registrasi `require __DIR__ . '/api/tax-master.php';`)
  - `database/seeders/PermissionSeeder.php` (izin `tax_master*`, `tax_report*`, `coretax_export*`)
  - `tests/Feature/Tax/TaxMasterTest.php (planned)` (`->group('tax-master')`)
- **`Must-NOT-Have`:**
  - Dilarang membuka endpoint mutasi produksi aturan pajak tanpa pengecekan izin granular dan gerbang persetujuan `U6`.
  - Dilarang menambahkan berkas route `routes/api/tax-master.php` (planned) tanpa mendaftarkannya di `routes/api.php`.

### Kartu `T1A-PR3` — Kalkulator Pajak Data-Driven (`DPP Nilai Lain`), `tax_document_lines` & Dual-Mode Jurnal `v1.4.0`
- **`blocked_by`:** `T1A-PR1`, `T1A-PR2`
- **Estimasi:** `<=295 LOC / <=12 files`
- **Daftar Path Terkait:**
  - `database/migrations/2026_12_10_000004_create_tax_document_lines_table.php (planned)`
  - `app/Models/TaxDocumentLine.php (planned)`
  - `app/Services/Tax/TaxCalculatorService.php (planned)`
  - `app/Actions/Tax/SyncDocumentTaxLinesAction.php (planned)`
  - `app/Models/PurchaseOrder.php`
  - `app/Models/SupplierBill.php`
  - `app/Models/CustomerInvoice.php`
  - `app/Models/CreditNote.php`
  - `app/Actions/AccountingPosting/PostCustomerInvoiceJournalAction.php`
  - `app/Actions/AccountingPosting/PostSupplierBillJournalAction.php`
  - `app/Actions/AccountingPosting/PostCreditNoteJournalAction.php`
  - `tests/Feature/Tax/TaxDualModeJournalPostingTest.php (planned)` (`->group('tax-engine')`)
- **`Must-NOT-Have`:**
  - Dilarang mengubah perilaku atau hasil jurnal dokumen tanpa `tax_document_lines` (regresi `ArJournalPostingTest` & `ApJournalPostingTest` harus 0).
  - Dilarang memakai `dpp_amount` (`DPP Nilai Lain`) pada baris pendapatan/beban/GR-variance/retur GL atau melakukan *double-counting* dari `line_total` bruto (baris GL wajib memakai `base_amount`).

### Kartu `T1A-PR4` — Backend Faktur Pajak, Faktur Pengganti, Nota Retur, Kurs Pajak KMK, `PeriodClosing` Lock & Skema `withholding_tax_slips`
- **`blocked_by`:** `T1A-PR2`, `T1A-PR3`
- **Estimasi:** `<=290 LOC / 12 files` (`<=12 files`)
- **Daftar Path Terkait:**
  - `database/migrations/2026_12_10_000005_create_tax_invoices_table.php (planned)`
  - `app/Models/TaxInvoice.php (planned)`
  - `database/factories/TaxInvoiceFactory.php (planned)`
  - `database/migrations/2026_12_10_000006_create_withholding_tax_slips_table.php (planned)`
  - `app/Models/WithholdingTaxSlip.php (planned)`
  - `app/Actions/Tax/CreateTaxInvoiceAction.php (planned)`
  - `app/Actions/Tax/ReplaceTaxInvoiceAction.php (planned)` (Faktur Pengganti)
  - `app/Actions/Tax/CreateNotaReturAction.php (planned)` (Nota Retur + `AssertPeriodOpenForPostingAction`)
  - `app/Http/Controllers/Tax/TaxInvoiceController.php (planned)`
  - `routes/api/tax-invoices.php (planned)` *(juga menjadi host grup endpoint `withholding-tax-slips` yang ditambahkan pada `T1A-PR5`)*
  - `routes/api.php` (registrasi `require __DIR__ . '/api/tax-invoices.php';`)
  - `tests/Feature/Tax/TaxInvoiceLifecycleTest.php (planned)` (`->group('tax-invoices')`)
- **`Must-NOT-Have`:**
  - Dilarang menghapus atau menimpa baris Faktur Pajak asal saat membuat Faktur Pengganti (`replaced` harus dipertahankan demi audit 10 tahun UU KUP).
  - Dilarang mencampur `tax_exchange_rate` (Kurs Pajak KMK) ke dalam kurs komersial PSAK 10.
  - Dilarang mengimplementasikan logika alokasi/pelunasan bukti potong AR/AP (`ArReceipt`/`ApPayment`) maupun `WithholdingTaxSlipController` pada PR ini (PR ini hanya menyiapkan skema `withholding_tax_slips` & model `WithholdingTaxSlip`; alokasi & controller dikerjakan di `T1A-PR5`).

### Kartu `T1A-PR5` — Backend Bukti Potong PPh (`WithholdingTaxSlipController`) & Alokasi Kredit Potong Pelunasan `ArReceipt`/`ApPayment`
- **`blocked_by`:** `T1A-PR3`, `T1A-PR4`
- **Estimasi:** `<=295 LOC / 11 files` (`<=11 files`)
- **Daftar Path Terkait:**
  - `app/Models/ArReceiptAllocation.php` (tambah `withholding_amount` & `withholding_tax_slip_id` ke `$fillable` untuk `$relation->createMany(...)`)
  - `app/Models/ApPaymentAllocation.php` (tambah `withholding_amount` & `withholding_tax_slip_id` ke `$fillable` untuk `$relation->createMany(...)`)
  - `app/Actions/ArReceipts/SyncArReceiptAllocationsAction.php`
  - `app/Actions/ApPayments/SyncApPaymentAllocationsAction.php`
  - `app/Models/CustomerInvoice.php` (inklusif `withholding_tax_amount` pada `$fillable` & `updatePaymentStatus`)
  - `app/Models/SupplierBill.php` (inklusif `withholding_tax_amount` pada `$fillable` & `updatePaymentStatus`)
  - `app/Actions/AccountingPosting/PostArReceiptJournalAction.php` (Additive Guard: `withholding_tax_slip_id IS NOT NULL` AND `withholding_amount > 0`)
  - `app/Actions/AccountingPosting/PostApPaymentJournalAction.php` (Additive Guard: `withholding_tax_slip_id IS NOT NULL` AND `withholding_amount > 0`)
  - `app/Http/Controllers/Tax/WithholdingTaxSlipController.php (planned)` *(endpoint `withholding-tax-slips` dipasang pada grup rute faktur pajak `T1A-PR4` yang sudah terhubung ke `routes/api.php`)*
  - `routes/api/tax-invoices.php (planned)` *(penambahan grup endpoint `withholding-tax-slips` pada berkas rute yang sudah didaftarkan ke `routes/api.php` oleh `T1A-PR4`)*
  - `tests/Feature/Tax/WithholdingTaxSettlementTest.php (planned)` (`->group('withholding-tax')`)
- **`Must-NOT-Have`:**
  - Dilarang membiarkan `CustomerInvoice` / `SupplierBill` yang lunas dengan kombinasi kas + kredit potong PPh tetap berstatus `partially_paid`.
  - Dilarang mengubah perilaku jurnal `ArReceipt`/`ApPayment` saat `withholding_tax_slip_id IS NULL` atau `withholding_amount == 0`.
  - Dilarang membuat berkas rute terpisah untuk bukti potong PPh; pasang endpoint `WithholdingTaxSlip` ke dalam `routes/api/tax-invoices.php (planned)` yang sudah dibuat dan didaftarkan ke `routes/api.php` oleh `T1A-PR4`.

### Kartu `T1A-PR6` — Backend Generator XML/CSV Coretax Native (Queue + MinIO), Laporan SPT & Gerbang `U6`
- **`blocked_by`:** `T1A-PR4`, `T1A-PR5`
- **Estimasi:** `<=295 LOC / <=11 files`
- **Daftar Path Terkait:**
  - `database/migrations/2026_12_10_000007_create_coretax_export_batches_and_templates_tables.php (planned)`
  - `app/Models/CoretaxExportBatch.php (planned)`
  - `app/Models/CoretaxExportTemplate.php (planned)`
  - `app/Services/Tax/CoretaxXmlExporter.php (planned)`
  - `app/Services/Tax/CoretaxCsvExporter.php (planned)`
  - `app/Jobs/GenerateCoretaxExportBatchJob.php (planned)`
  - `app/Http/Controllers/Tax/CoretaxExportController.php (planned)`
  - `app/Actions/Reports/TaxReconciliationReportAction.php (planned)`
  - `routes/api/coretax-exports.php (planned)`
  - `routes/api.php` (registrasi `require __DIR__ . '/api/coretax-exports.php';`)
  - `tests/Feature/Tax/CoretaxExportAndU6GateTest.php (planned)` (`->group('coretax-export')`)
- **`Must-NOT-Have`:**
  - Dilarang memanggil layanan SaaS PJAP eksternal wajib atau menulis file ekspor sementara persisten ke disk lokal container (wajib MinIO via `queue:work`, stateless Laravel Octane).
  - Dilarang mengizinkan ekspor Coretax berstatus produksi (`is_simulation = false`) tanpa persetujuan gerbang **`U6`** aktif.

### Kartu `T1A-PR7` — Frontend UI Master Pajak (`TaxGroup`/`TaxRule`/`U6`), Menu, Ikon & Identitas Pajak Customer/Supplier/Branch
- **`blocked_by`:** `T1A-PR2`
- **Estimasi:** `<=295 LOC / <=11 files`
- **Daftar Path Terkait:**
  - `database/seeders/MenuSeeder.php`
  - `resources/js/lib/icon-map.ts` (import Lucide + entry `iconMap` untuk seluruh ikon pajak baru)
  - `resources/js/utils/entityConfigs.ts` (registrasi `permissionPrefix` pajak + peningkatan form `branches`)
  - `resources/js/pages/tax-rules/index.tsx (planned)` (`TaxGroup`, `TaxRule`, aksi persetujuan `U6`)
  - `resources/js/components/tax/TaxRuleFormDialog.tsx (planned)` (`shadcn-ui`, `0` raw colors)
  - `resources/js/components/customers/CustomerForm.tsx` (ekstensi `npwp_16`, `nik`, `nitku_22`, `is_pkp`, `pkp_number`, `tax_address`)
  - `resources/js/components/suppliers/SupplierForm.tsx` (ekstensi `npwp_16`, `nik`, `nitku_22`, `is_pkp`, `pkp_number`, `tax_address`)
  - `resources/js/components/branches/BranchForm.tsx (planned)` (ekstensi `npwp_16`, `nitku_22`, `is_pkp`, `tax_office_code`, `tax_address`)
  - `lang/id.json`
  - `lang/en.json`
  - `tests/e2e/tax-master/tax-master.spec.ts (planned)`
- **`Must-NOT-Have`:**
  - Dilarang memakai `<input>`/`<select>` mentah di luar komponen `resources/js/components/ui/*` atau kelas warna Tailwind mentah.
  - Dilarang menambahkan ikon di `MenuSeeder` tanpa mendaftarkannya di kedua bagian `resources/js/lib/icon-map.ts` (wajib `npm run check:menu-icons` = `0 missing`).

### Kartu `T1A-PR8` — Frontend UI Faktur Pajak, Bukti Potong, Ekspor Coretax, Laporan SPT & User Guide
- **`blocked_by`:** `T1A-PR4`, `T1A-PR5`, `T1A-PR6`, `T1A-PR7`
- **Estimasi:** `<=295 LOC / <=10 files`
- **Daftar Path Terkait:**
  - `resources/js/pages/tax-invoices/index.tsx (planned)`
  - `resources/js/components/tax/TaxInvoiceDetailDialog.tsx (planned)`
  - `resources/js/pages/withholding-tax-slips/index.tsx (planned)`
  - `resources/js/pages/coretax-exports/index.tsx (planned)`
  - `resources/js/pages/reports/tax-reconciliation/index.tsx (planned)`
  - `docs/user-guide-tax-coretax.md (planned)`
  - `lang/id.json`
  - `lang/en.json`
  - `tests/e2e/tax-invoices/tax-invoice.spec.ts (planned)`
  - `tests/e2e/coretax-exports/coretax-export.spec.ts (planned)`
- **`Must-NOT-Have`:**
  - Dilarang memakai raw colors, komponen non-`shadcn-ui`, atau merilis UI tanpa paritas kunci terjemahan penuh `lang/id.json` & `lang/en.json`.
  - Dilarang melepas mode unduhan Coretax produksi di UI ketika batch belum memiliki persetujuan **`U6`** aktif.

---

### Template Definition of Done (DoD) Kode Wajib `AGENTS.md` (untuk setiap PR `T1A-PR1`–`T1A-PR8`)

Setiap PR implementasi Track 1A wajib menyertakan bukti lulus seluruh gerbang berikut sebelum PR ditandai siap tinjau:
- [ ] **Pest Unit & Feature Tests:** `./vendor/bin/sail test --group {slug}` lulus 100%, serta regresi wajib `./vendor/bin/sail test --group ar-journal-posting` dan `./vendor/bin/sail test --group ap-journal-posting` lulus pada PR yang menyentuh posting/alokasi (`T1A-PR3`, `T1A-PR5`).
- [ ] **Static Analysis PHPStan:** `./vendor/bin/sail bin phpstan analyze` keluar dengan exit code `0`.
- [ ] **Formatting PHP Duster (hanya berkas berubah):** `timeout 900 ./vendor/bin/sail bin duster fix $(git diff --name-only origin/main...HEAD -- '*.php')` bersih.
- [ ] **TypeScript & ESLint:** `npm run types` dan `npm run lint:check` lulus tanpa error maupun warning.
- [ ] **Guard UI & Desain:** `npm run check:raw-colors` = `0` pelanggaran; `npm run check:menu-icons` = `0 missing`; `npm run check:permission-prefixes` & `npm run check:backend-lang-keys` lulus.
- [ ] **Playwright E2E (untuk PR yang menyentuh UI/alur `T1A-PR7`, `T1A-PR8`):** `npm run build` (pastikan `public/hot` tidak ada), jalankan `npx playwright test tests/e2e/{slug}/` dengan locale `id` dan sertakan bukti screenshot PNG terverifikasi.
- [ ] **Dokumentasi & Panduan Pengguna:** Perbarui/tambahkan `docs/user-guide-*.md` (`docs/user-guide-tax-coretax.md (planned)` pada `T1A-PR8`) serta pastikan paritas penuh `lang/id.json` dan `lang/en.json` (`T1A-PR7`, `T1A-PR8`).
- [ ] **Kebersihan Kepatuhan & Core Rule 0:** Zero hardcode brand/perusahaan, zero konstanta tarif statutori PHP/TS, serta bukti persetujuan konsultan pajak **`U6`** sebelum aktivasi ekspor Coretax produksi.
