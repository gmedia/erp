# Cetak Biru Teknis Fase 1 Track 1B: `document_sequences`, `ProductPrice` V2, & Siklus Order-to-Cash (O2C)

> **Status:** Cetak Biru Arsitektur & Backlog Eksekusi PR Atomik (`Track 1B`)  
> **Rujukan Induk:** [module-priority-roadmap.md](./module-priority-roadmap.md) | [platform-differentiation-strategy.md](./platform-differentiation-strategy.md) | [erp-competitive-analysis.md](./erp-competitive-analysis.md) | [phase-1-rollout-and-operations.md](./phase-1-rollout-and-operations.md)  
> **Rujukan Lintas-Track:** [phase-1a-tax-coretax-blueprint.md](./phase-1a-tax-coretax-blueprint.md) (`Track 1A: T1A-PR1–T1A-PR8`)  
> **Baseline Audit Kode:** `HEAD a57cc6bcab45367d9e1e8b89d2a34a784d007630` (`v1.4.0`, `74` berkas route API, `107` entri menu, `62` panduan pengguna, `109` model, `157` migrasi)

---

## 1. Rekonsiliasi Prasyarat Eksisting (`HEAD a57cc6bc`)

Sebelum merancang tabel maupun backlog implementasi, seluruh asumsi desain lama di [00_products_design.md](../database/00_products_design.md), [14_inventory_design.md](../database/14_inventory_design.md), dan [16_accounts_receivable_design.md](../database/16_accounts_receivable_design.md) direkonsiliasi terhadap kondisi aktual kode pada `HEAD a57cc6bc`:

| Prasyarat / Artefak | Status Aktual pada `HEAD a57cc6bc` | Bukti Empiris di Repositori | Implikasi Desain Track 1B |
|---|---|---|---|
| **Pelacakan Stok (`product_stocks` → `stock_movements`)** | **Terselesaikan (Dihapus & Diganti)** | `database/migrations/2026_05_24_000929_drop_product_stocks_table.php` menghapus `product_stocks`; digantikan `stock_movements` (`database/migrations/2026_03_03_000000_create_stock_movements_table.php`, `database/migrations/2026_11_23_100000_add_source_line_id_to_stock_movements_table.php`, `database/migrations/2026_11_23_100100_add_reversal_movement_types_to_stock_movements_table.php`, `app/Models/StockMovement.php`, `app/Services/StockPostingService.php`). | **Dilarang** mengasumsikan `product_stocks` masih ada. Saldo stok dan biaya rata-rata bergerak dilacak per `(product_id, warehouse_id)` lewat `balance_after` dan `average_cost_after` pada 15 enum `movement_type` (termasuk `sales`, `sales_return`, serta `*_reversal`). Reservasi stok `SalesOrder` dibangun di atas `stock_movements` + tabel baru `stock_reservations (planned)`. |
| **`journal_entry_id` Inventory & Auto-Posting AR/AP** | **Terselesaikan (Aktif)** | `GoodsReceipt`, `SupplierReturn`, `StockAdjustment`, dan `StockTransfer` (`app/Models/GoodsReceipt.php`, `app/Models/SupplierReturn.php`, `app/Models/StockAdjustment.php`, `app/Models/StockTransfer.php`, beserta migrasi `2026_05_23_131914_add_journal_entry_id_to_goods_receipts_and_supplier_returns.php`, `2026_02_27_050000_create_stock_adjustments_table.php`, `2026_11_23_110000_add_journal_entry_id_to_stock_transfers.php`) sudah memiliki `journal_entry_id`. Auto-posting AR/AP berjalan lewat `PostCustomerInvoiceJournalAction`, `PostArReceiptJournalAction`, `PostCreditNoteJournalAction`, `PostSupplierBillJournalAction`, `PostApPaymentJournalAction`, `ResolveControlAccountAction`, dan `AccountMapping` (teruji di `tests/Feature/AccountingPosting/ArJournalPostingTest.php` & `ApJournalPostingTest.php`). | `DeliveryOrder (planned)` dan `SalesReturn (planned)` wajib menyertakan `journal_entry_id` FK nullable ke `journal_entries` dan memposting HPP/COGS secara atomik. Saat ini `PostCustomerInvoiceJournalAction` & `PostCreditNoteJournalAction` memposting `item->line_total` (sudah inklusif `tax_percent`) langsung ke akun item vs akun kontrol AR `11200`; pemisahan baris pajak PPN/PPh secara aditif bergantung pada Track 1A Tax Engine (`tax_document_lines (planned)`). |
| **Penomoran Dokumen (`document_sequences`)** | **Terbuka (`0` migrasi / `0` model)** | Belum terdapat tabel `document_sequences` di `database/migrations/` maupun model `DocumentSequence` di `app/Models/`. | Dijadikan PR pembuka **`T1B-PR1`** untuk menyediakan layanan penomoran atomik bebas *race-condition* bagi `SalesQuotation`, `SalesOrder`, `DeliveryOrder`, `SalesReturn`, serta kompatibel dengan `CustomerInvoice`, `CreditNote`, dan `ArReceipt`. |
| **Stub `ProductPrice` V2** | **Tabel & Model Ada (`0` Controller/Route/UI)** | `app/Models/ProductPrice.php`, `database/migrations/2026_01_29_114414_create_product_prices_table.php`, `database/migrations/2026_05_02_000001_align_products_core_to_v2.php` memiliki kolom `id`, `product_id`, `customer_category_id`, `price`, `effective_from`, `effective_until`, `created_at`, `updated_at`, namun `0` hit pada controller, rute API, maupun UI. | Diaktifkan melalui ekstensi kolom aditif minimal, layanan `ResolveProductPriceAction (planned)`, endpoint `routes/api/product-prices.php (planned)`, dan UI manajemen harga (`T1B-PR2`–`T1B-PR3`). |
| **Batas Kredit Pelanggan (`credit_limit`)** | **Belum Ada di `customers`** | `app/Models/Customer.php` hanya memiliki `name`, `email`, `phone`, `address`, `branch_id`, `category_id`, `status`, `notes`. | Ditambahkan secara aditif nullable/default-0 di `customers` (`credit_limit`, `payment_terms_days`, `credit_hold`) pada `T1B-PR5` tanpa memecah skema `v1.4.0`. |
| **Kebijakan Mata Uang & Entitas** | **IDR-Only & 1 Perusahaan Multi-Cabang (`1999-IBC`)** | [user-guide-multi-currency.md](../user-guide-multi-currency.md) mendokumentasikan kebijakan **IDR-only** hingga Fase 2 (`H3-Wave2`). `app/Models/Company.php` (`database/migrations/2026_07_10_000000_create_companies_table.php`) dibekukan hingga Fase 4; transaksi lintas cabang menyeimbangkan diri lewat `app/Services/InterBranchClearingService.php` (`1999-IBC`). | Dokumen O2C Fase 1 beroperasi pada mata uang `IDR` (sambil menyimpan kolom `currency` default `'IDR'` agar siap `H3-Wave2`), menyertakan `branch_id` + cadangan `company_id` pada semua tabel baru, serta mengandalkan `1999-IBC` untuk pengiriman lintas cabang. |

---

## 2. Aktivasi Skema `ProductPrice` V2 (`app/Models/ProductPrice.php`)

### 2.1 Kondisi Eksisting vs Ekstensi Kolom Aditif `(planned)`

Model `app/Models/ProductPrice.php` sudah menyediakan relasi `product()`, `customerCategory()`, dan `scopeEffective($query)`. Untuk memenuhi kebutuhan penetapan harga B2B distribusi & jasa di Indonesia (harga bertingkat berdasarkan volume, perbedaan harga antar cabang/wilayah, serta kesiapan PPN inklusif/eksklusif dan multi-currency Fase 2), dilakukan ekstensi aditif berikut pada tabel `product_prices`:

| Kolom | Status | Tipe & Default `(planned)` | Peran Bisnis |
|---|---|---|---|
| `id`, `product_id`, `customer_category_id`, `price`, `effective_from`, `effective_until`, `created_at`, `updated_at` | **Eksisting** | Sudah terpasang (`price` `decimal(15,2)`) | Basis harga per produk & kategori pelanggan (`customer_category_id = null` berarti harga dasar semua kategori). |
| `min_qty` | **Aditif `(planned)`** | `decimal(15,2)->default(1.00)` | Mendukung harga bertingkat (*volume tier pricing*), misalnya beli `>= 1`, `>= 10`, `>= 100` unit. |
| `branch_id` | **Aditif `(planned)`** | `foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete()` | Override harga spesifik cabang (`null` = berlaku di semua cabang). |
| `company_id` | **Aditif `(planned)`** | `foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete()` | Kontrak skema pada [module-priority-roadmap.md](./module-priority-roadmap.md) (§5) untuk kesiapan konsolidasi Fase 4 tanpa memicu UI multi-company. |
| `currency` | **Aditif `(planned)`** | `string('currency', 3)->default('IDR')` | Terkunci `'IDR'` pada Fase 1 sesuai [user-guide-multi-currency.md](../user-guide-multi-currency.md); siap diaktifkan untuk `H3-Wave2` Fase 2. |
| `is_tax_inclusive` | **Aditif `(planned)`** | `boolean('is_tax_inclusive')->default(false)` | Menandai apakah `price` sudah termasuk PPN atau belum, diteruskan ke kalkulasi pajak Track 1A saat membuat baris Quotation/SO. |
| `priority` | **Aditif `(planned)`** | `integer('priority')->default(0)` | Penentu urutan deterministik (*tie-breaker*) bila terdapat dua aturan harga aktif yang rentang tanggal dan `min_qty`-nya bertumpuk. |
| `is_active` | **Aditif `(planned)`** | `boolean('is_active')->default(true)` | Menonaktifkan aturan harga lama secara aman tanpa menghapus jejak audit historis. |

**Indeks Kinerja (`5k–50k` SKU):** indeks komposit `(product_id, is_active, currency, effective_from, effective_until)` dan `(product_id, customer_category_id, branch_id, min_qty)` memastikan resolusi harga di layar Quotation/SO tetap sub-detik pada katalog besar.

### 2.2 Resolver Harga Otomatis & CRUD API/UI (`ResolveProductPriceAction (planned)`)

Saat pengguna atau Asisten AI F2 memilih produk, pelanggan, cabang, tanggal transaksi, dan kuantitas pada `SalesQuotation` atau `SalesOrder`, layanan `app/Actions/ProductPrices/ResolveProductPriceAction.php (planned)` menyelesaikan harga satuan dengan urutan deterministik berikut:

1. **Filter Wajib:** `product_id`, `is_active = true`, `currency = 'IDR'`, `effective_from <= transaction_date`, `(effective_until IS NULL OR effective_until >= transaction_date)`, dan `min_qty <= quantity`.
2. **Urutan Spesifisitas & Prioritas:**
   - Kecocokan cabang spesifik (`branch_id = doc.branch_id`) mengungguli wildcard cabang (`branch_id IS NULL`);
   - Kecocokan kategori pelanggan (`customer_category_id = customer.category_id`) mengungguli wildcard kategori (`customer_category_id IS NULL`);
   - `min_qty` terbesar yang memenuhi `<= quantity` mengungguli tier lebih kecil;
   - `priority` tertinggi, lalu `effective_from` terbaru dan `id` terbaru.
3. **Fallback Aman:** jika tidak ada baris `product_prices` yang cocok, sistem memakai `products.selling_price` (`app/Models/Product.php`) dengan `is_tax_inclusive = false` dan sumber harga ditandai `catalog_default` (bukan `price_list`) untuk transparansi audit diskon.
4. **Pengisian ke Baris Dokumen & Pengawasan Diskon:** nilai `unit_price` dan `price_source` (`price_list` | `catalog_default` | `manual_override`) disimpan sebagai snapshot pada item Quotation/SO sehingga perubahan daftar harga di masa depan tidak mengubah dokumen historis. Jika staf penjualan mengubah `unit_price` di bawah harga daftar atau memberi `discount_percent` di atas ambang peran, `SalesOrder` memicu alur persetujuan `ApprovalFlow`.
5. **Endpoint & UI `(planned)`:** CRUD lengkap via `routes/api/product-prices.php (planned)` (termasuk `GET /api/product-prices/resolve` untuk auto-resolve harga di form UI) serta halaman manajemen & tab harga di detail produk berbasis `shadcn-ui`.

---

## 3. Arsitektur Siklus O2C Ganda (Barang Fisik + Jasa/Operasional Non-Stok)

Mengacu keputusan strategis segmen target pada [module-priority-roadmap.md](./module-priority-roadmap.md) §1.1, seluruh siklus O2C Fase 1 mendukung **alur barang fisik** dan **alur jasa/operasional non-stok** dalam satu model dokumen terpadu tanpa memaksa pengiriman gudang untuk transaksi jasa.

### 3.1 Diagram Alur Ganda & Integrasi Lintas-Modul

```mermaid
flowchart LR
    SQ["SalesQuotation (planned)"] -->|Konversi| SO["SalesOrder (planned)"]
    SO -->|"Cek credit_limit + ApprovalFlow"| SOC["SO Confirmed"]
    SOC -->|"Baris Fisik (Stockable)"| RES["stock_reservations (planned)<br/>di atas stock_movements.warehouse_id"]
    RES --> DO["DeliveryOrder / Surat Jalan (planned)<br/>StockMovement(sales) + Jurnal HPP/COGS"]
    DO -->|"Penagihan dari DO"| INV["CustomerInvoice (Eksisting + FK Nullable)<br/>+ Track 1A tax_document_lines (planned)"]
    SOC -->|"Baris Jasa/Non-Stok (tanpa DO)"| MS["Milestone Billing / Tagih Langsung<br/>sales_order_billing_milestones (planned)"]
    MS --> INV
    INV -->|"Pelunasan + PPh 23/4(2)"| RCV["ArReceipt (Eksisting + Kredit Potong PPh)"]
    DO -->|"Retur Fisik"| SR["SalesReturn (planned)<br/>StockMovement(sales_return) + Reversal HPP"]
    SR --> CN["CreditNote (Eksisting + FK Nullable)<br/>+ Track 1A Nota Retur"]
    INV -.->|"Standalone v1.4.0 (FK Nullable)"| INV
```

### 3.2 Desain Tabel Inti Baru & Ekstensi Aditif `(planned)`

Seluruh tabel baru mematuhi kontrak skema di [module-priority-roadmap.md](./module-priority-roadmap.md) (§5) (`branch_id` non-null pada dokumen header/standalone + kolom cadangan `company_id` nullable default `1` berindeks ke `companies`) serta menggunakan nomor otomatis dari `document_sequences (planned)`:

1. **`document_sequences (planned)`:**
   - Kolom: `id`, `company_id` (`nullable()->default(1)`), `branch_id` (`nullable`, FK -> `branches`, null = urutan global), `document_type` (`string`, mis. `sales_quotation`, `sales_order`, `delivery_order`, `sales_return`, `customer_invoice`, `credit_note`, `ar_receipt`), `prefix` (`string`), `format_pattern` (`string`, default `{PREFIX}-{YYYY}-{SEQ}`), `period_key` (`string`, mis. `2026`, `2026-12`, atau `ALL`), `reset_policy` (`enum`: `yearly`, `monthly`, `never`), `padding` (`unsignedTinyInteger`, default `6`), `last_number` (`unsignedBigInteger`, default `0`), `is_active` (`boolean`, default `true`), `timestamps`.
   - Unique: `(company_id, branch_id, document_type, period_key)`.
   - Mekanisme konkurensi (`app/Actions/DocumentSequences/GenerateDocumentNumberAction.php (planned)`): menjalankan `firstOrCreate` aman-konkurensi + `lockForUpdate()` (`SELECT ... FOR UPDATE`) di dalam `DB::transaction` yang dibungkus `app/Support/Database/TransactionRetrier.php` sehingga bebas duplikasi nomor maupun *deadlock* pada `50–300` pengguna serentak dan Laravel Octane.
2. **`sales_quotations (planned)` & `sales_quotation_items (planned)`:**
   - Header: `id`, `quotation_number` (unique), `customer_id`, `branch_id`, `company_id`, `department_id` (nullable), `quotation_date`, `valid_until`, `currency` (`'IDR'`), `subtotal`, `discount_amount`, `tax_amount`, `grand_total`, `status` (`draft`, `pending_approval`, `approved`, `sent`, `accepted`, `rejected`, `expired`, `converted`, `cancelled`), `payment_terms`, `notes`, `created_by`, `timestamps`.
   - Item: `id`, `sales_quotation_id`, `product_id` (nullable untuk baris jasa deskriptif), `item_type` (`stockable`, `service`, `non_stock`), `unit_id` (nullable), `account_id` (nullable, default akun pendapatan), `description`, `quantity`, `unit_price`, `price_source`, `discount_percent`, `tax_group_id` (nullable FK ke `tax_groups (planned)` Track 1A), `tax_rule_id` (nullable FK ke `tax_rules (planned)`), `tax_percent`, `is_tax_inclusive`, `tax_amount`, `line_total`, `sort_order`.
3. **`sales_orders (planned)`, `sales_order_items (planned)`, & `sales_order_billing_milestones (planned)`:**
   - Header: `id`, `order_number` (unique), `sales_quotation_id` (nullable FK -> `sales_quotations`), `customer_id`, `branch_id`, `company_id`, `default_warehouse_id` (nullable FK -> `warehouses` — wajib terisi jika ada item `stockable`, boleh null bila 100% jasa), `department_id` (nullable), `order_date`, `expected_delivery_date` (nullable), `billing_mode` (`standard`, `milestone`), `currency` (`'IDR'`), `subtotal`, `discount_amount`, `tax_amount`, `grand_total`, `billed_amount` (cache default `0`), `status` (`draft`, `pending_approval`, `confirmed`, `partially_delivered`, `delivered`, `partially_billed`, `completed`, `cancelled`), `credit_override_approved` (`boolean`, default `false`), `payment_terms`, `notes`, `created_by`, `confirmed_by`, `confirmed_at`, `timestamps`.
   - Item: `id`, `sales_order_id`, `sales_quotation_item_id` (nullable), `product_id` (nullable), `warehouse_id` (nullable FK -> `warehouses`, memungkinkan pemenuhan dari gudang cabang lain), `item_type` (`stockable`, `service`, `non_stock`), `unit_id` (nullable), `account_id` (nullable), `description`, `quantity`, `delivered_quantity` (default `0`), `returned_quantity` (default `0`), `billed_quantity` (default `0`), `unit_price`, `price_source`, `discount_percent`, `tax_group_id` (nullable FK ke `tax_groups (planned)`), `tax_rule_id` (nullable FK ke `tax_rules (planned)`), `tax_percent`, `is_tax_inclusive`, `tax_amount`, `line_total`.
   - Milestones (`sales_order_billing_milestones (planned)`): `id`, `sales_order_id`, `branch_id`, `company_id`, `sequence` (`int`), `name` (mis. `Uang Muka 30%`, `Termin Progres 50%`, `Serah Terima 20%`), `percentage` (`decimal(5,2)`), `amount` (`decimal(15,2)`), `due_condition` (nullable string), `customer_invoice_id` (nullable FK -> `customer_invoices`), `status` (`pending`, `invoiced`, `cancelled`), `timestamps`.
4. **`stock_reservations (planned)` (Pengganti `product_stocks.quantity_reserved` di atas `stock_movements`):**
   - Kolom: `id`, `company_id`, `branch_id`, `warehouse_id` (FK -> `warehouses`), `product_id` (FK -> `products`), `sales_order_id` (FK -> `sales_orders`), `sales_order_item_id` (FK -> `sales_order_items`), `reserved_qty` (`decimal(15,2)`), `fulfilled_qty` (`decimal(15,2)`, default `0`), `released_qty` (`decimal(15,2)`, default `0`), `status` (`active`, `partially_fulfilled`, `fulfilled`, `released`, `expired`), `expires_at` (`nullable timestamp`), `created_by`, `timestamps`.
   - Indeks: `(warehouse_id, product_id, status)` dan `(sales_order_id, status)`.
   - Rumus **Available-to-Promise (ATP)** per `(product_id, warehouse_id)`:
     $$\text{ATP} = \text{Saldo Terakhir } \texttt{stock\_movements.balance\_after} - \sum_{\text{status} \in \{\text{active}, \text{partially\_fulfilled}\}} (\texttt{reserved\_qty} - \texttt{fulfilled\_qty} - \texttt{released\_qty})$$
   - Pencatatan reservasi hanya berlaku untuk baris `item_type = 'stockable'` (`products.type` selain `service`) dan dieksekusi dengan penguncian baris gudang/produk agar bebas *overselling* saat dua pesanan masuk serentak.
5. **`delivery_orders (planned)` & `delivery_order_items (planned)`:**
   - Header: `id`, `delivery_number` (unique), `sales_order_id` (FK -> `sales_orders`), `customer_id`, `branch_id` (cabang penerbit/penjualan dari SO), `warehouse_id` (FK -> `warehouses`, gudang pengirim fisik yang memiliki `warehouse.branch_id`), `company_id`, `fiscal_year_id`, `delivery_date`, `shipping_address`, `driver_name` (nullable), `vehicle_number` (nullable), `tracking_number` (nullable), `status` (`draft`, `dispatched`, `delivered`, `cancelled`), `journal_entry_id` (nullable FK -> `journal_entries` untuk jurnal HPP/COGS), `notes`, `created_by`, `dispatched_by`, `dispatched_at`, `timestamps`.
   - Item: `id`, `delivery_order_id`, `sales_order_item_id` (FK -> `sales_order_items`), `product_id` (FK -> `products`), `unit_id` (nullable), `quantity_ordered`, `quantity_delivered`, `unit_cost` (`decimal(15,2)` — diisi dari `StockMovement.unit_cost` / moving average saat dispatch), `cogs_amount` (`decimal(15,2)` = `quantity_delivered * unit_cost`), `notes`.
6. **`sales_returns (planned)` & `sales_return_items (planned)`:**
   - Header: `id`, `return_number` (unique), `sales_order_id` (nullable FK -> `sales_orders`), `delivery_order_id` (nullable FK -> `delivery_orders`), `customer_invoice_id` (nullable FK -> `customer_invoices`), `customer_id`, `branch_id`, `warehouse_id` (FK -> `warehouses` penerima barang retur), `company_id`, `fiscal_year_id`, `return_date`, `reason` (`damaged`, `wrong_item`, `excess`, `quality`, `other`), `subtotal`, `tax_amount`, `grand_total`, `status` (`draft`, `pending_approval`, `confirmed`, `cancelled`), `credit_note_id` (nullable FK -> `credit_notes`), `journal_entry_id` (nullable FK -> `journal_entries` untuk pembalikan HPP), `notes`, `created_by`, `confirmed_by`, `confirmed_at`, `timestamps`.
   - Item: `id`, `sales_return_id`, `delivery_order_item_id` (nullable), `sales_order_item_id` (nullable), `product_id`, `unit_id` (nullable), `quantity`, `unit_price`, `unit_cost` (snapshot HPP asal saat pengiriman), `tax_percent`, `line_total`, `restock_condition` (`good`, `damaged`).
7. **Ekstensi Aditif Nullable pada Tabel AR Eksisting (`v1.4.0` Compatible):**
   - `customers`: tambah `credit_limit` (`decimal(15,2)->default(0)`), `payment_terms_days` (`integer->default(30)`), `credit_hold` (`boolean->default(false)`).
   - `customer_invoices`: tambah `sales_order_id` (nullable FK), `delivery_order_id` (nullable FK), `sales_order_milestone_id` (nullable FK).
   - `customer_invoice_items`: tambah `sales_order_item_id` (nullable FK), `delivery_order_item_id` (nullable FK).
   - `credit_notes`: tambah `sales_return_id` (nullable FK).
   - `ar_receipt_allocations` & `customer_invoices`: tambah dukungan alokasi kredit pemotongan pajak (`withholding_amount` default `0` dan `withholding_tax_slip_id (planned)` pada `ar_receipt_allocations`, serta `withholding_tax_amount` default `0` pada `customer_invoices`, terhubung ke `withholding_tax_slips (planned)`), selaras dengan `T1A-PR5`.

### 3.3 Mekanisme Alur Barang Fisik (PSAK & Akuntansi Persediaan)

1. **`SalesQuotation` → `SalesOrder`:** Konversi salinan item dan harga terkunci; sistem memeriksa eksposur kredit pelanggan:
   $$\text{Eksposur Kredit} = \sum \texttt{customer\_invoices.amount\_due} + \sum \texttt{sales\_orders terbuka (belum tertagih)}$$
   Bila `credit_limit > 0` dan `Eksposur Kredit + grand_total > credit_limit` (atau `customers.credit_hold = true`), konfirmasi SO diblokir kecuali pengguna berizin `sales_order.override_credit` memicu `ApprovalFlow` override batas kredit.
2. **Konfirmasi `SalesOrder`:** untuk tiap baris `stockable`, dibuat catatan `stock_reservations (planned)` per `warehouse_id` setelah memvalidasi `ATP >= quantity`.
3. **Dispatch `DeliveryOrder` (Surat Jalan):**
   - Memanggil layanan perluasan `app/Services/StockPostingService.php` (`postDeliveryOrder` / `reverseDeliveryOrder`) yang memeriksa `AssertPeriodOpenForPostingAction` dan `assertNoNegativeStock`, lalu menulis `StockMovement` bertipe **`sales`** (`quantity_out = quantity_delivered`, dinilai berdasarkan `average_cost_after` bergerak per `warehouse_id`), serta memperbarui `stock_reservations.fulfilled_qty`.
   - Memanggil `PostDeliveryOrderCogsJournalAction (planned)` untuk mencatat jurnal HPP/COGS sesuai PSAK 14/72 (resolusi akun lewat `app/Actions/AccountingPosting/ResolveControlAccountAction.php` dan `Setting` dengan `group = 'accounting'` untuk akun COGS `51000` & Persediaan `11300`; `app/Models/AccountMapping.php` / `account_mappings` **hanya** dipakai sebagai *fallback* migrasi lintas `CoaVersion` di dalam `ResolveControlAccountAction`):
     - **Debit:** Akun Beban Pokok Penjualan / COGS (`51000` dari `Setting` `group = 'accounting'` / `ResolveControlAccountAction`, dengan `branch_id` milik `SalesOrder`);
     - **Kredit:** Akun Persediaan (`11300` dari `Setting` `group = 'accounting'` / `ResolveControlAccountAction`, dengan `branch_id` milik `Warehouse` pada `DeliveryOrder`).
   - Jika `DeliveryOrder` dibatalkan sebelum ditagih, `StockPostingService` membalik stok sesuai aturan pembalikan eksisting (`TRIGGER_CANCEL`), melepaskan/mengembalikan status reservasi sesuai keputusan operator, dan membuat jurnal pembalik HPP. Karena `database/migrations/2026_11_23_100100_add_reversal_movement_types_to_stock_movements_table.php` saat ini baru memiliki 15 nilai `movement_type` (belum memuat `'sales_reversal'` dan `'sales_return_reversal'`), `T1B-PR7` menyertakan migrasi aditif `database/migrations/xxxx_add_sales_reversal_types_to_stock_movements_table.php (planned)` (`ALTER TABLE stock_movements MODIFY movement_type ENUM(...)`) agar `StockPostingService::reverseDocument()` berjalan di MariaDB tanpa galat *ENUM truncation*.
4. **Penagihan `CustomerInvoice`:** menerbitkan faktur dari satu/banyak `DeliveryOrder` atau langsung dari `SalesOrder` (`billed_quantity` diperbarui agar tidak terjadi penagihan ganda). `PostCustomerInvoiceJournalAction` mengakui **Dr Piutang Usaha `11200`**, **Cr Pendapatan**, dan — setelah integrasi Track 1A — memisahkan **Cr PPN Keluaran** dari `tax_document_lines (planned)` untuk faktur terkait Tax Engine.
5. **Pelunasan `ArReceipt` & Retur `SalesReturn`:**
   - `ArReceipt` mengalokasikan pembayaran pelanggan ke `CustomerInvoice` seperti pola `v1.4.0` (`PostArReceiptJournalAction`).
   - `SalesReturn` yang dikonfirmasi menulis `StockMovement` bertipe **`sales_return`** (`quantity_in = quantity`, memakai biaya unit historis pengiriman asal), membalik jurnal HPP (**Dr Persediaan `11300` / Cr COGS**), dan secara atomik membuat `CreditNote` berstatus `draft`/`confirmed` (dengan `sales_return_id` dan `customer_invoice_id` terhubung ke `PostCreditNoteJournalAction`) plus memicu pembuatan **Nota Retur** di Track 1A Tax Engine.

### 3.4 Mekanisme Alur Jasa / Operasional Non-Stok (Tanpa Wajib `DeliveryOrder`)

1. **Penandaan Item Non-Stok:** baris yang merujuk produk dengan `products.type = 'service'` atau input baris dengan `item_type IN ('service', 'non_stock')` **tidak** mewajibkan `warehouse_id`, **tidak** membuat `stock_reservations`, dan **tidak** membuat `StockMovement` maupun jurnal COGS persediaan.
2. **Penagihan Langsung maupun Bertahap (*Milestone Billing*):**
   - Pada `billing_mode = 'standard'`, baris jasa pada `SalesOrder` berstatus `confirmed` langsung tersedia di aksi **"Buat Customer Invoice"** tanpa harus membuat `DeliveryOrder`.
   - Pada `billing_mode = 'milestone'`, pengguna mendefinisikan jadwal termin di `sales_order_billing_milestones (planned)` (validasi total `SUM(percentage) = 100%` atau `SUM(amount) = grand_total`). Tiap termin yang jatuh tempo menghasilkan satu `CustomerInvoice` dengan proporsi baris atau baris termin khusus, menjaga `sales_orders.billed_amount <= grand_total`.
3. **Kredit Pemotongan PPh 23 / PPh 4(2) pada `ArReceipt`:**
   - Perusahaan jasa Indonesia kerap menerima pembayaran neto setelah dipotong PPh 23 atau PPh 4(2) sesuai tarif efektif pada `tax_rules (planned)` oleh pelanggan korporat.
   - Selaras dengan Track 1A Tax Engine (`withholding_tax_slips (planned)`), pelunasan via `ArReceipt` mendukung pengakuan **Kas/Bank masuk (neto)** + **Kredit Potong PPh (Uang Muka PPh 23 / PPh 4(2) Dibayar Dimuka)** untuk melunasi `100%` saldo Piutang Usaha (`11200`) pada `CustomerInvoice`.

### 3.5 Jaminan Kompatibilitas Mundur `v1.4.0` (Standalone Invoice & Credit Note)

- Pembuatan manual `CustomerInvoice` (`POST /api/customer-invoices`) dan `CreditNote` (`POST /api/credit-notes`) **tetap didukung penuh secara standalone** dengan `sales_order_id = null`, `delivery_order_id = null`, `sales_order_milestone_id = null`, dan `sales_return_id = null`.
- `PostCustomerInvoiceJournalAction`, `PostArReceiptJournalAction`, dan `PostCreditNoteJournalAction` mempertahankan jalur kompatibilitas `line_total` untuk dokumen `v1.4.0` eksisting atau faktur standalone tanpa `tax_document_lines (planned)` (mode ganda *dual-mode* sesuai [module-priority-roadmap.md](./module-priority-roadmap.md) §3.1).

---

## 4. Integrasi Mesin Platform Eksisting, Kontrak Skema, Izin, Menu & UI

### 4.1 Pemakaian Ulang `Pipeline` & `ApprovalFlow`

O2C tidak membuat tabel status atau alur persetujuan terpisah; seluruh siklus hidup memakai mesin yang sudah ada pada [10_pipeline_design.md](../database/10_pipeline_design.md) dan [11_approval_design.md](../database/11_approval_design.md):

| Entitas O2C `(planned)` | Kode `Pipeline` (`app/Models/Pipeline.php`) | State Utama | Integrasi `ApprovalFlow` (`app/Models/ApprovalFlow.php`) |
|---|---|---|---|
| `SalesQuotation` | `sales_quotation_lifecycle` | `draft` → `pending_approval` → `approved` → `sent` → `accepted` / `rejected` / `expired` → `converted` | Opsional via kondisi `conditions` (mis. diskon baris `> 10%` memicu `TriggerApprovalAction`). |
| `SalesOrder` | `sales_order_lifecycle` | `draft` → `pending_approval` → `confirmed` → `partially_delivered` → `delivered` → `partially_billed` → `completed` / `cancelled` | Wajib terpicu bila: (1) nilai `grand_total` melewati ambang, (2) diskon melebihi batas peran, atau (3) `credit_limit` pelanggan terlampaui (`credit_override`). |
| `DeliveryOrder` | `delivery_order_lifecycle` | `draft` → `dispatched` → `delivered` / `cancelled` | Guard `EvaluateGuardAction` memastikan `stock_movements` periode terbuka dan stok mencukupi sebelum `dispatched`. |
| `SalesReturn` | `sales_return_lifecycle` | `draft` → `pending_approval` → `confirmed` / `cancelled` | Memicu persetujuan supervisor gudang/penjualan sebelum stok masuk kembali dan `CreditNote` terbit. |

Seluruh transisi menjaga sinkronisasi kolom `status` pada tabel dokumen melalui `app/Actions/EntityStates/SyncPipelineStateToStatusAction.php` sehingga kueri indeks, filter, dan ekspor tetap cepat.

### 4.2 Kontrak Skema (`module-priority-roadmap.md` §5) & Pengiriman Lintas Cabang (`1999-IBC`)

1. **Kontrak `branch_id` + `company_id` ([module-priority-roadmap.md](./module-priority-roadmap.md) §5):**
   - Ketujuh (7) tabel header/standalone baru pada Track 1B (`document_sequences`, `sales_quotations`, `sales_orders`, `sales_order_billing_milestones`, `stock_reservations`, `delivery_orders`, `sales_returns`) **wajib** memuat kolom `branch_id` dan kolom cadangan `company_id` (`nullable()->default(1)` berindeks ke `companies`).
   - Keempat (4) tabel anak `*_items` (`sales_quotation_items`, `sales_order_items`, `delivery_order_items`, `sales_return_items`) mewarisi cakupan `branch_id`/`company_id` melalui FK header induknya (mengikuti konvensi tabel `*_items` `v1.4.0` eksisting seperti `customer_invoice_items` dan `purchase_order_items`).
   - Stub `App\Models\Company` (`app/Models/Company.php`) **tetap dibekukan** tanpa CRUD UI maupun pengalih entitas hingga Fase 4.
2. **Skenario Pengiriman Lintas Cabang (`SO Cabang A` dipenuhi `Gudang Cabang B`):**
   - Misalnya `SalesOrder` dibuat oleh **Cabang A** (`sales_orders.branch_id = A`), namun persediaan diambil dari gudang di **Cabang B** (`delivery_orders.warehouse_id → warehouses.branch_id = B`):
     - `StockMovement` tipe `sales` mencatat penurunan stok pada `warehouse_id` di Cabang B.
     - Jurnal HPP/COGS (`PostDeliveryOrderCogsJournalAction (planned)`) mencatat **Debit Beban Pokok Penjualan (`branch_id = A`)** dan **Kredit Persediaan `11300` (`branch_id = B`)** melalui `CreateJournalEntryAction`.
     - Karena satu entri jurnal menyentuh dua `branch_id` yang belum seimbang per cabang, `app/Services/InterBranchClearingService.php` (`1999-IBC`, [user-guide-inter-branch-clearing.md](../user-guide-inter-branch-clearing.md)) secara **otomatis dan transparan** menyisipkan baris penyeimbang **`1999-IBC`**: Cabang A mencatat `Due To 1999-IBC` dan Cabang B mencatat `Due From 1999-IBC`. Hasilnya: Laba Rugi Cabang A mencatat pendapatan dan HPP penjualan secara akurat (*matching principle*), Neraca Cabang B berkurang persediaannya secara seimbang, dan saldo `1999-IBC` konsolidasi perusahaan tetap nol.

### 4.3 Daftar Route API `(planned)` & Izin (`PermissionSeeder`)

Seluruh berkas rute baru ditempatkan di `routes/api/` dan didaftarkan di dalam grup `auth:sanctum` pada `routes/api.php`, mengikuti pola `routes/api/customer-invoices.php`:

| Berkas Route API `(planned)` | Prefix Endpoint | Grup Izin (`database/seeders/PermissionSeeder.php`) |
|---|---|---|
| `routes/api/document-sequences.php (planned)` | `document-sequences` (`GET`, `POST`, `PUT`, `DELETE`, `POST /preview`) | `document_sequence` (`document_sequence.create`, `document_sequence.edit`, `document_sequence.delete`) |
| `routes/api/product-prices.php (planned)` | `product-prices` (`GET`, `POST`, `PUT`, `DELETE`, `GET /resolve`) | `product_price` (`product_price.create`, `product_price.edit`, `product_price.delete`) |
| `routes/api/sales-quotations.php (planned)` | `sales-quotations` (CRUD, `export`, `transition`, `convert-to-order`) | `sales_quotation` (`sales_quotation.create`, `sales_quotation.edit`, `sales_quotation.delete`, `sales_quotation.approve`, `sales_quotation.convert`) |
| `routes/api/sales-orders.php (planned)` | `sales-orders` (CRUD, `export`, `transition`, `milestones`, `create-delivery`, `create-invoice`) | `sales_order` (`sales_order.create`, `sales_order.edit`, `sales_order.delete`, `sales_order.approve`, `sales_order.override_credit`) |
| `routes/api/delivery-orders.php (planned)` | `delivery-orders` (CRUD, `export`, `dispatch`, `deliver`, `cancel`) | `delivery_order` (`delivery_order.create`, `delivery_order.edit`, `delivery_order.delete`, `delivery_order.dispatch`) |
| `routes/api/sales-returns.php (planned)` | `sales-returns` (CRUD, `export`, `confirm`, `create-credit-note`) | `sales_return` (`sales_return.create`, `sales_return.edit`, `sales_return.delete`, `sales_return.confirm`) |

> **Penjagaan Konvensi Izin:** semua nama izin mematuhi pola `<resource>` dan `<resource>.<action>` yang diverifikasi otomatis oleh `npm run check:permission-prefixes`.

### 4.4 Entri `MenuSeeder`, Ikon Lucide (`icon-map.ts`), UI `shadcn-ui`, Lokalisasi, & AI Assistant

1. **Struktur `database/seeders/MenuSeeder.php` & Ikon Valid (`resources/js/lib/icon-map.ts`):**
   Mengacu Core Rule 8 (`AGENTS.md`), setiap entri menu wajib memakai nama ikon Lucide yang terdaftar (baik import maupun entry `iconMap`) di `resources/js/lib/icon-map.ts` dan lolos `npm run check:menu-icons` (`0 missing`). Seluruh ikon di bawah ini **sudah terverifikasi ada** di `resources/js/lib/icon-map.ts`:

   | Parent Menu | Child Menu | URL SPA `(planned)` | Nama Ikon Lucide (Ada di `resources/js/lib/icon-map.ts`) |
   |---|---|---|---|
   | **Sales** *(parent baru)* | — | `#` | `ShoppingCart` |
   | Sales | **Sales Quotations** | `sales-quotations` | `ClipboardPenLine` |
   | Sales | **Sales Orders** | `sales-orders` | `ClipboardList` |
   | Sales | **Delivery Orders** | `delivery-orders` | `PackageCheck` |
   | Sales | **Sales Returns** | `sales-returns` | `RotateCcw` |
   | Master Data *(eksisting)* | **Product Prices** | `product-prices` | `Tags` |
   | Master Data / Settings *(eksisting)* | **Document Sequences** | `document-sequences` | `Settings2` |

2. **Kepatuhan UI `shadcn-ui` & Kebersihan Frontend:**
   - Seluruh halaman baru (`resources/js/pages/sales-quotations/* (planned)`, `sales-orders/* (planned)`, `delivery-orders/* (planned)`, `sales-returns/* (planned)`, `product-prices/* (planned)`, `document-sequences/* (planned)`) dan komponen domain (`resources/js/components/sales/* (planned)`, `resources/js/components/product-prices/* (planned)`) **wajib** memakai primitives yang tersedia di `resources/js/components/ui/` (`Button`, `Input`, `Select`, `Dialog`, `AlertDialog`, `Tabs`, `Table`, `Badge`, `Card`, `Calendar`, `Popover`, `Switch`, `Textarea`, `Checkbox`, `DropdownMenu`, `Form`).
   - Dilarang memakai `<input>` / warna hex mentah atau library UI tambahan (`check:raw-colors`, `check:formatters`).
3. **Paritas Lokalisasi (`lang/id.json` & `lang/en.json`):**
   - Seluruh label menu, status pipeline, pesan validasi batas kredit/stok/milestone, serta label filter wajib memiliki pasangan kunci simetris di `lang/id.json` dan `lang/en.json`, diverifikasi via `npm run check:backend-lang-keys` dan `npm run check:filter-labels`.
4. **Kesiapan Panduan & Tool Asisten AI F1/F2:**
   - **Panduan Pengguna (`KnowledgeSearch`):** penambahan panduan `docs/user-guide-product-prices.md (planned)`, `docs/user-guide-sales-quotations.md (planned)`, `docs/user-guide-sales-orders.md (planned)`, `docs/user-guide-delivery-orders.md (planned)`, dan `docs/user-guide-sales-returns.md (planned)` otomatis terindeks oleh `app/Services/Assistant/Knowledge/KnowledgeSearch.php` untuk `SearchUserGuideTool`.
   - **Kontrak Tool F1 & F2 (`app/Services/Assistant/Tools/` & `app/Providers/AssistantServiceProvider.php`):**
     - Setiap entitas O2C menyediakan `ReadOnly` query DTO berpaginasi yang menghormati `BranchScopeResolver` (`app/Support/Access/BranchScopeResolver.php`) serta redaksi nama orang oleh `PersonPseudonymizer` (`app/Services/Assistant/PersonPseudonymizer.php`) untuk tool F1 (mis. `SalesOrderStatusTool (planned)` di Fase 2).
     - Payload API create/update Quotation & SO dirancang terstruktur agar siap menjadi target **F2 Draft Actions** (prefill form SPA dengan konfirmasi manusia eksplisit dan **zero auto-write DB**, sesuai [platform-differentiation-strategy.md](./platform-differentiation-strategy.md) §1.4).

---

## 5. Backlog Kartu PR Atomik (`T1B-PR1` s.d. `T1B-PR8`)

Seluruh eksekusi Track 1B dipecah menjadi **8 PR atomik** yang masing-masing dibatasi ketat **`<=300 LOC / <=12 files`** sesuai standar repositori pada `AGENTS.md`. Ketergantungan lintas-track ke Track 1A (`T1A-PR*` pada [phase-1a-tax-coretax-blueprint.md](./phase-1a-tax-coretax-blueprint.md)) ditandai eksplisit pada `blocked_by` agar kalkulasi pajak baris SO/Invoice, Nota Retur, serta alokasi kredit potong PPh `ArReceipt` berjalan sinkron tanpa duplikasi skema.

| ID Kartu PR | Judul & Lingkup Atomik | `blocked_by` | Estimasi Ukuran (`<=300 LOC / <=12 files`) | Path Terkait (`(planned)` / Eksisting) |
|---|---|---|---|---|
| **`T1B-PR1`** | **Fondasi `document_sequences` (Schema, Model, Generator Atomik, & API/Izin Admin)** | — *(PR Pembuka)* | `~260 LOC` / `9 files` (`<=12 files`) | `database/migrations/xxxx_create_document_sequences_table.php (planned)`, `app/Models/DocumentSequence.php (planned)`, `app/Actions/DocumentSequences/GenerateDocumentNumberAction.php (planned)`, `app/Http/Controllers/DocumentSequenceController.php (planned)`, `app/Http/Requests/DocumentSequences/* (planned)`, `routes/api/document-sequences.php (planned)`, `routes/api.php`, `database/seeders/PermissionSeeder.php`, `tests/Feature/DocumentSequences/DocumentSequenceConcurrencyTest.php (planned)` |
| **`T1B-PR2`** | **Aktivasi `ProductPrice` V2 Backend (Ekstensi Kolom, `ResolveProductPriceAction`, API & Test)** | — *(Paralel dengan `T1B-PR1`)* | `~270 LOC` / `10 files` (`<=12 files`) | `database/migrations/xxxx_extend_product_prices_v2_columns.php (planned)`, `app/Models/ProductPrice.php`, `app/Actions/ProductPrices/ResolveProductPriceAction.php (planned)`, `app/Http/Controllers/ProductPriceController.php (planned)`, `app/Http/Requests/ProductPrices/* (planned)`, `app/Http/Resources/ProductPriceResource.php (planned)`, `routes/api/product-prices.php (planned)`, `routes/api.php`, `database/seeders/PermissionSeeder.php`, `tests/Feature/ProductPrices/ProductPriceResolutionTest.php (planned)` |
| **`T1B-PR3`** | **UI `ProductPrice` V2 & Manajemen `DocumentSequence` (`shadcn-ui`, Menu, Ikon, & i18n)** | `T1B-PR1`, `T1B-PR2` | `~280 LOC` / `9 files` (`<=12 files`) | `resources/js/pages/product-prices/index.tsx (planned)`, `resources/js/components/product-prices/ProductPriceFormDialog.tsx (planned)`, `resources/js/pages/document-sequences/index.tsx (planned)`, `resources/js/components/document-sequences/DocumentSequenceDialog.tsx (planned)`, `resources/js/lib/icon-map.ts`, `database/seeders/MenuSeeder.php`, `lang/id.json`, `lang/en.json`, `tests/e2e/product-prices/product-price.spec.ts (planned)` |
| **`T1B-PR4`** | **`SalesQuotation` Lengkap (Skema, Pipeline/Approval, Konversi Harga, & UI Form/List)** | `T1B-PR1`, `T1B-PR2`, `T1A-PR2` *(API master `tax_groups` & `tax_rules` serta `TaxRuleLookupService`)* | `~295 LOC` / `12 files` (`<=12 files`) | `database/migrations/xxxx_create_sales_quotations_tables.php (planned)`, `app/Models/SalesQuotation.php (planned)`, `app/Models/SalesQuotationItem.php (planned)`, `app/Http/Controllers/SalesQuotationController.php (planned)`, `app/Actions/SalesQuotations/StoreSalesQuotationAction.php (planned)`, `routes/api/sales-quotations.php (planned)`, `routes/api.php`, `database/seeders/PermissionSeeder.php`, `database/seeders/MenuSeeder.php`, `resources/js/pages/sales-quotations/index.tsx (planned)`, `resources/js/components/sales/SalesQuotationFormDialog.tsx (planned)`, `tests/Feature/SalesQuotations/SalesQuotationTest.php (planned)` |
| **`T1B-PR5`** | **`SalesOrder` Inti + `credit_limit` Pelanggan + `stock_reservations` di atas `stock_movements`** | `T1B-PR1`, `T1B-PR4`, `T1A-PR3` *(kalkulator pajak baris & `tax_document_lines`)* | `~280 LOC` / `10 files` (`<=12 files`) | `database/migrations/xxxx_add_credit_limit_to_customers.php (planned)`, `database/migrations/xxxx_create_sales_orders_and_reservations_tables.php (planned)` *(termasuk tabel `sales_order_billing_milestones`)*, `app/Models/Customer.php`, `app/Models/SalesOrder.php (planned)`, `app/Models/SalesOrderItem.php (planned)`, `app/Models/StockReservation.php (planned)`, `app/Actions/SalesOrders/ConfirmSalesOrderAction.php (planned)`, `app/Actions/SalesOrders/CheckCustomerCreditLimitAction.php (planned)`, `app/Services/StockReservationService.php (planned)`, `tests/Feature/SalesOrders/SalesOrderReservationAndCreditTest.php (planned)` |
| **`T1B-PR6`** | **`SalesOrder` API & UI + Jalur Jasa Non-Stok, *Milestone Billing*, & Tautan FK Nullable AR** | `T1B-PR5` | `~295 LOC` / `12 files` (`<=12 files`) | `database/migrations/xxxx_add_o2c_links_to_ar_tables.php (planned)` *(menambah kolom nullable terindeks `sales_order_id`, `delivery_order_id`, `sales_order_milestone_id`, `sales_order_item_id`, `delivery_order_item_id`, `sales_return_id` pada tabel AR, dengan FK `sales_order_id`/`sales_order_milestone_id` aktif langsung)*, `app/Models/CustomerInvoice.php`, `app/Models/SalesOrderBillingMilestone.php (planned)`, `app/Actions/SalesOrders/BillSalesOrderMilestoneAction.php (planned)`, `app/Http/Controllers/SalesOrderController.php (planned)`, `routes/api/sales-orders.php (planned)`, `routes/api.php`, `database/seeders/PermissionSeeder.php`, `database/seeders/MenuSeeder.php`, `resources/js/pages/sales-orders/index.tsx (planned)`, `lang/id.json`, `lang/en.json` |
| **`T1B-PR7`** | **`DeliveryOrder` (Surat Jalan), `StockMovement(sales)`, ENUM Reversal, HPP/COGS, & Kliring `1999-IBC`** | `T1B-PR5` | `~295 LOC` / `12 files` (`<=12 files`) | `database/migrations/xxxx_create_delivery_orders_tables.php (planned)`, `database/migrations/xxxx_add_sales_reversal_types_to_stock_movements_table.php (planned)`, `app/Models/DeliveryOrder.php (planned)`, `app/Models/DeliveryOrderItem.php (planned)`, `app/Services/StockPostingService.php`, `app/Actions/AccountingPosting/PostDeliveryOrderCogsJournalAction.php (planned)`, `app/Http/Controllers/DeliveryOrderController.php (planned)`, `routes/api/delivery-orders.php (planned)`, `routes/api.php`, `resources/js/pages/delivery-orders/index.tsx (planned)`, `database/seeders/PermissionSeeder.php`, `tests/Feature/DeliveryOrders/DeliveryOrderCogsAndInterBranchTest.php (planned)` |
| **`T1B-PR8`** | **`SalesReturn` (`sales_return` + `CreditNote`), Penagihan O2C, Integrasi Track 1A & PPh `ArReceipt`** | `T1B-PR6`, `T1B-PR7`, `T1A-PR4`, `T1A-PR5` *(Faktur Pajak, Nota Retur, & alokasi kredit potong PPh)* | `~295 LOC` / `12 files` (`<=12 files`) | `database/migrations/xxxx_create_sales_returns_tables.php (planned)`, `app/Models/SalesReturn.php (planned)`, `app/Models/SalesReturnItem.php (planned)`, `app/Models/CreditNote.php`, `app/Models/ArReceipt.php`, `app/Actions/SalesReturns/ConfirmSalesReturnAction.php (planned)`, `app/Actions/SalesOrders/GenerateInvoiceFromSalesOrderAction.php (planned)`, `app/Http/Controllers/SalesReturnController.php (planned)`, `routes/api/sales-returns.php (planned)`, `routes/api.php`, `resources/js/pages/sales-returns/index.tsx (planned)`, `tests/Feature/SalesReturns/SalesReturnAndO2cInvoiceTest.php (planned)` |

### 5.1 Daftar `Must-NOT-Have` (Batasan Keras Track 1B)

1. **DILARANG mengaktifkan modul Fase 4 di Track 1B:** `BillOfMaterial`, `ProductionOrder`, `SubscriptionPlan`, `CustomerSubscription`, maupun UI/pengalih multi-entitas untuk `Company` (`app/Models/Company.php`) **tetap pasif** hingga Fase 4.
2. **DILARANG merujuk atau menciptakan kembali `product_stocks`:** seluruh perhitungan stok tersedia dan pergerakan keluar/masuk wajib lewat `stock_movements.warehouse_id` (`app/Services/StockPostingService.php`) dan `stock_reservations (planned)`.
3. **DILARANG mematahkan pembuatan standalone `CustomerInvoice` & `CreditNote`:** semua kolom relasi ke `SalesOrder`, `DeliveryOrder`, `SalesOrderBillingMilestone`, dan `SalesReturn` wajib `nullable`.
4. **DILARANG mewajibkan `DeliveryOrder` pada item `service` / non-stok:** transaksi jasa dan *milestone billing* harus dapat langsung menghasilkan `CustomerInvoice`.
5. **DILARANG melakukan *hardcode* brand/domain/identitas perusahaan** (Core Rule 0) atau *auto-write* DB oleh Asisten AI F2.
6. **DILARANG melebihi batas ukuran PR atomik:** setiap PR pada tabel di atas harus tetap `<=300 LOC / <=12 files`.

### 5.2 Template *Definition of Done* (DoD) Wajib per PR (`AGENTS.md`)

Setiap kartu `T1B-PR1` s.d. `T1B-PR8` baru dinyatakan siap *review* / *merge* setelah seluruh pos berikut lulus tanpa pengecualian:

- [ ] **Kepatuhan Skema & Rule 0:** ketujuh tabel header/standalone baru memuat `branch_id` + `company_id` (`nullable()->default(1)`) dan empat tabel anak `*_items` mewarisi cakupan lewat FK header induknya, nol hardcode brand, dan zero perubahan destruktif pada skema `v1.4.0`.
- [ ] **Pengujian Backend (Pest Serial):** `./vendor/bin/sail test --group {slug}` (menjamin isolasi `RefreshDatabase` / seeder spesifik, menguji happy path, concurrency/idempotency, backward compatibility standalone invoice, serta kliring `1999-IBC`).
- [ ] **Kualitas Kode PHP:** `timeout 900 ./vendor/bin/sail bin duster fix $(git diff --name-only origin/main...HEAD -- '*.php')` dan `./vendor/bin/sail bin phpstan analyze` (`exit 0`).
- [ ] **Kualitas Kode Frontend & Integritas Aset:** `npm run types && npm run lint:check && npm run format:check`.
- [ ] **Audit Otomatis Repo (`AGENTS.md`):** `npm run check:menu-icons` (`0 missing`), `npm run check:permission-prefixes`, `npm run check:backend-lang-keys`, `npm run check:raw-colors`, `npm run check:formatters`, dan `npm run check:filter-labels`.
- [ ] **Verifikasi Build & E2E Ramping:** `rm -f public/hot && npm run build` serta eksekusi spec Playwright modul terkait (plus bukti visual PNG terverifikasi jika menyentuh UI) dan kelengkapan template **MR Handoff** pada PR.
