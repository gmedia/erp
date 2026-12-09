# Blueprint Arsitektur & Rencana Eksekusi: Pemanenan Kapabilitas (*Capability Harvesting*) ke ERP On-Premise (`v1.9.0`–`v2.0.0`)

> **Status:** Disetujui & Terkunci Pemilik (`2026-12-10`, Issue [#1192](https://github.com/gmedia/erp/issues/1192) — seluruh 6 Decision Gate telah ditetapkan pada §8.2)  
> **Baseline Empiris ERP:** `v1.8.0` — `main @` [`6c6c7993`](https://github.com/gmedia/erp/commit/6c6c79934fc885b2bb80cfbd19915ef1611aa33d) (metode hitung & skor kompetitif: [erp-competitive-analysis.md](./erp-competitive-analysis.md) §1.1 & §4.1)  
> **Keterkaitan Peta Jalan:** Akselerator terarah untuk **Track `5B`** (*Payment Gateway VA/QRIS*), diferensiasi eksekutif **`v1.9.0`** (*Business Health Check*), evaluasi jujur **Track `5C-2`** (*Mobile Offline/iOS*), dan akselerator **Track `6C`** (*POS Ritel Offline-First*) pada [v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md)  
> **Dokumen Terkait:** [erp-competitive-analysis.md](./erp-competitive-analysis.md) | [v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md) | [module-priority-roadmap.md](./module-priority-roadmap.md) | [phase-1a-tax-coretax-blueprint.md](./phase-1a-tax-coretax-blueprint.md) | [phase-1-rollout-and-operations.md](./phase-1-rollout-and-operations.md) | [capacitor-mobile-implementation-plan.md](../capacitor-mobile-implementation-plan.md) | [mobile-multi-company-build.md](../mobile-multi-company-build.md)

Dokumen ini menetapkan rancangan teknis lengkap (*decision-complete blueprint*) untuk memperkaya ERP on-premise ini menggunakan aset kapabilitas yang telah teruji di portofolio internal pemilik, tanpa menciptakan ketergantungan lintas-sistem dan tanpa melanggar prinsip penjaga `AGENTS.md`. Seluruh kompleksitas dinyatakan dalam **band ukuran PR atomik** (`<=300 LOC / <=12 files` per PR). Penilaian kapabilitas vendor pembanding ditandai `[inferred]`, sedangkan dampak skor masa depan ditandai `[projected]`.

---

## 1. Ringkasan Eksekutif & Tesis Arsitektur

### 1.1 Konteks Produk & Keputusan Pemilik yang Mengikat

Pemilik memimpin dua lini produk dengan segmen pasar yang berbeda secara struktural:

1. **ERP On-Premise Multi-Perusahaan (`/home/ubuntu/erp`, baseline `v1.8.0`):** dirancang untuk perusahaan menengah hingga menengah-atas (*mid-market*) di Indonesia (distribusi, ritel multi-cabang, manufaktur, proyek/jasa) yang menuntut kedaulatan data *self-hosted*, **nol biaya per-seat**, akuntansi multi-mata uang (kurs komersial vs kurs pajak KMK), konsolidasi multi-entitas, WMS *lot/serial/FEFO*, HRM/Payroll PPh 21 TER & BPJS, serta kepatuhan penuh CoreTax DJP.
2. **Platform SaaS UMKM Referensi (`/home/ubuntu/bench/dokfin`, *read-only reference*):** dirancang untuk pelaku UMKM yang cukup dilayani oleh mini-ERP SaaS bawaannya.

Tiga keputusan produk dan arsitektur pemilik yang **mengikat seluruh rancangan ini**:

- **Nol pemaksaan migrasi pengguna UMKM:** Pengguna aplikasi UMKM referensi tetap berjalan mandiri 100% di platformnya sendiri; tidak ada jembatan migrasi paksa, *dual-write*, maupun penyatuan basis data pengguna ke ERP.
- **Tolak *runtime coupling* antar-backend:** Pelanggan on-premise ERP **dilarang keras** dibebani kewajiban memasang atau memelihara komponen infrastruktur milik aplikasi referensi (PostgreSQL, PgBouncer, NATS JetStream, Meilisearch, Go API v2, Python worker terpisah, atau Laravel 13). ERP tetap **100% *single-stack on-premise***: `Laravel 12 / PHP 8.4 + Octane (Swoole) + MariaDB + Valkey + MinIO + React/TypeScript shadcn-ui`.
- **Tesis *"Capability Harvesting & White-Label Client Fork"*:** Nilai tambah diperoleh dengan (a) **memanen pola domain bernilai tinggi** (*payment gateway orchestration*, *24-indicator Business Health Check*) lalu menulisnya ulang secara bersih (*clean-room native implementation*) di atas mesin akuntansi BCMath, `HasPublicUlid`, chunked upload, dan RBAC multi-perusahaan ERP; serta (b) **memanfaatkan kembali klien kasir multi-platform** melalui **fork repositori mandiri khusus klien *white-label* ERP POS (Opsi B — Keputusan Pemilik `2026-12-10`)** + *Anti-Corruption Layer (ACL)* yang berbicara langsung ke kontrak REST native ERP (`/api/pos/v1`) dengan siklus rilis yang 100% terisolasi dari produk UMKM.

### 1.2 Pagar Kepatuhan `AGENTS.md` (Tanpa Pengecualian)

| Pagar | Penegakan dalam Rancangan Ini |
|---|---|
| **Rule 0 (Zero Brand Hardcoding)** | Seluruh tabel, model, action, route, konfigurasi, komponen UI, PDF, dan seeder di ERP, serta **seluruh repositori fork klien *white-label* ERP POS**, **bebas 100% dari penamaan merek/domain korporat maupun hardcode penyedia pihak ketiga di inti**. Identitas perusahaan selalu dibaca dari `Company` / `Setting::get('company_name')`, `Setting::get('company_logo_path')`, `config('app.name')`, `/api/app-config` (`/home/ubuntu/erp/app/Http/Controllers/Api/AuthController.php`), atau `GET /api/pos/v1/bootstrap`. Penyebutan path `/home/ubuntu/bench/dokfin/...` hanya muncul pada bagian provenans & audit sumber agar dapat diverifikasi langsung pada disk. |
| **Rule 6 (Seeder Realistis)** | Seluruh seeder baru wajib idempoten, mencakup seluruh tahap workflow, memakai format produksi realistis tanpa kata penanda uji/contoh. |
| **Rule 7 (`shadcn-ui` Wajib)** | Seluruh halaman React baru dibangun di atas primitif `/home/ubuntu/erp/resources/js/components/ui/*`. |
| **Rule 8 (`icon-map.ts` Wajib)** | Setiap entri baru di `/home/ubuntu/erp/database/seeders/MenuSeeder.php` didaftarkan pada import dan `iconMap` di `/home/ubuntu/erp/resources/js/lib/icon-map.ts`, diverifikasi `npm run check:menu-icons` (`0 missing`). |
| **Rule 9 (Chunked Upload)** | Bukti bayar POS dan berkas pendukung baru wajib melalui `useChunkedUpload` (`/home/ubuntu/erp/resources/js/hooks/useChunkedUpload.ts`) + `ChunkedFileInput` (`/home/ubuntu/erp/resources/js/components/common/ChunkedFileInput.tsx`) → `UploadTokenRule` (`/home/ubuntu/erp/app/Support/Uploads/UploadTokenRule.php`) → `PromoteChunkedUploadAction` (`/home/ubuntu/erp/app/Actions/Uploads/PromoteChunkedUploadAction.php`) dengan purpose terdaftar di `/home/ubuntu/erp/config/uploads.php`. |
| **Rule 10 (`HasPublicUlid`)** | Setiap entitas baru ber-route API memiliki kolom `ulid` (`char(26)`, unique) dan memakai `/home/ubuntu/erp/app/Models/Concerns/HasPublicUlid.php`; otorisasi tetap memeriksa izin + `CompanyScopeResolver` + `BranchScopeResolver`. |
| **Aturan Akun Leaf COA, Resolusi Lintas `CoaVersion` & BCMath** | Seluruh kalkulasi uang/pajak/rasio memakai BCMath (`/home/ubuntu/erp/app/Support/Accounting/BcMath.php`) tanpa cast `(float)`. Akun COA baru wajib dipasang di bawah **akun grup** (`11000`, `21000`, `40000`, `50000`) — **tidak pernah** di bawah akun daun aktif (`11110`, `11200`, `41000`, `51000`, `52000`) — menggunakan `CoaSeeder::ensureAccountsWithSettings()` (`/home/ubuntu/erp/database/seeders/CoaSeeder.php`) agar tidak pernah menimpa kustomisasi akun GL eksisting saat upgrade on-premise. Seluruh Action posting jurnal baru wajib me-resolve setiap FK akun konfigurasi/terminal maupun akun `Setting` terhadap `$effectivePostingDate` melalui `/home/ubuntu/erp/app/Actions/AccountingPosting/ResolveControlAccountAction.php` (`resolveLeafCounterpart()` / `resolveEntryDateSettingAccount()`) agar terhindar dari penolakan lintas tahun fiskal `422 line_account_outside_coa` pada `/home/ubuntu/erp/app/Actions/Concerns/AssertsJournalLineAccounts.php`. |

---

## 2. Inventaris Empiris Aset Sumber vs Keputusan Arsitektur ("Panen vs Tinggal")

Setiap berkas sumber di bawah telah diverifikasi keberadaannya secara empiris di `/home/ubuntu/bench/dokfin` (status *100% read-only*) dan dipetakan terhadap arsitektur target di `/home/ubuntu/erp`.

### 2.1 Matriks Keputusan "Panen vs Tinggal"

| # | Aset Sumber Terverifikasi (Path Disk) | Cakupan & Skala Nyata | Keputusan | Strategi Adopsi ke ERP (`/home/ubuntu/erp`) |
|---|---|---|---|---|
| 1 | `/home/ubuntu/bench/dokfin/backend/app/Facades/Xendit/Xendit.php` (`388` LOC) & `/home/ubuntu/bench/dokfin/backend/app/Http/Middleware/VerifyXenditCallback.php` (`32` LOC) | Pembuatan *Payment Request* (`REUSABLE_PAYMENT_CODE` VA/ritel, `PAY` QRIS/e-wallet), pembatalan, polling status, webhook callback | **PANEN POLA PROTOKOL (Tulis Ulang Native + Hardening)** | Diadopsi sebagai driver opsional di balik kontrak `PaymentGatewayDriver` `[BARU]`. Membuang pola `afterResponse()` yang rawan *race condition*, mengganti `!==` statis dengan `hash_equals()` per-`company_id`, serta menambahkan `DB::transaction` + `lockForUpdate()`, jurnal kliring & MDR BCMath. |
| 2 | `/home/ubuntu/bench/dokfin/backend/app/Facades/Duitku/Duitku.php` (`435` LOC), `/home/ubuntu/bench/dokfin/backend/app/Facades/Duitku/PaymentMethod/PaymentMethod.php` (`544` LOC), `/home/ubuntu/bench/dokfin/backend/app/Http/Middleware/VerifyDuitkuCallback.php` (`54` LOC) | Inquiry pembayaran VA/QRIS/e-wallet, katalog kode channel (`BC`, `M2`, `I1`, `BR`, `SP`, `NQ`, dll.), cek `/transactionStatus`, webhook callback | **PANEN KATALOG & PROTOKOL (Tulis Ulang Native + Hardening)** | Diadopsi sebagai driver opsional kedua. Memperbaiki inkonsistensi algoritma signature (antara HMAC-SHA256 vs MD5), mengganti operator longgar `!=` dengan `hash_equals()`, dan **membuang total** `scrapingRetailOutletPayment()` berbasis `DomCrawler` (celah SSRF & rapuh terhadap perubahan DOM). |
| 3 | `/home/ubuntu/bench/dokfin/backend/app/Http/Controllers/BusinessHealthCheck/BusinessHealthCheck.php` (`880` LOC), `AGENTS.md`, `Validation/ValidationBhcDataset.php` (`124` LOC), `Analyzers/OverallScore.php` (`36` LOC), `Analyzers/RD01..RD06`, `Scorers/SD01..SD06`, `Indicators/IND01..IND06`, & `/home/ubuntu/bench/dokfin/backend/app/Models/BusinessHealthCheck.php` (`67` LOC) | `6` dimensi kesehatan bisnis (`D1` Likuiditas, `D2` Profitabilitas, `D3` Efisiensi, `D4` Solvabilitas, `D5` SDM, `D6` Kepatuhan), `24` indikator (`KES-01..04`, `PRO-01..05`, `EFI-01..05`, `SOL-01..04`, `SDM-01..03`, `PAT-01..03`), struktur output eksekutif | **PANEN TAKSONOMI 6 DIMENSI & 24 INDIKATOR (Tulis Ulang Native Two-Stage)** | Dipetakan langsung ke sumber kebenaran buku besar ERP (`JournalEntryLine`, Aging AR/AP, `StockMovement`/`ProductLot`, `Budget`, `PayrollRun`, `TaxInvoice`/`BankReconciliation`) dengan **Stage 1 BCMath deterministik (`0–100`)** + **Stage 2 narasi AI on-premise opsional** di atas `/home/ubuntu/erp/app/Services/Assistant/` tanpa NATS/Python eksternal dan tanpa pembatasan kuota token SaaS. |
| 4 | `/home/ubuntu/bench/dokfin/dokpos-mobile-app/AGENTS.md`, `/home/ubuntu/bench/dokfin/dokpos-mobile-app/pubspec.yaml`, `/home/ubuntu/bench/dokfin/dokpos-mobile-app/app/pubspec.yaml` (`142` LOC), `app/lib/features/AGENTS.md`, `app/lib/shared/core/configs/pos_api_path.dart` (`129` LOC, `67` konstanta / `50` path `/api/*` unik), `app/lib/shared/core/database/app_db.dart`, `docs/browser-login-backend-contract.md` (`227` LOC) | Klien Flutter `3.38.5` (`1.329` berkas Dart, `~114k` LOC tulisan tangan, `12` fitur, Drift SQLite v9 `20` tabel, WebSocket layar kedua `shelf_web_socket`, PKCE login, Android/iOS/macOS/Windows) | **FORK REPOSITORI MANDIRI KLIEN WHITE-LABEL ERP POS (OPSI B) + ACL + NATIVE ERP POS API** | Di-fork ke **repositori terpisah khusus klien *white-label* ERP POS** (Opsi B — Keputusan Pemilik `2026-12-10`) dengan siklus rilis terisolasi 100%, penghapusan fisik permanen seluruh endpoint UMKM Kelompok (C) & jejak merek lama, *Anti-Corruption Layer (ACL)* menuju `/api/pos/v1/*`, serta perbaikan 3 utang teknis lokal (§5.2). Backend POS ditulis 100% native di ERP agar menyatu dengan `AllocateStockLotsService`, `PeriodClosing`, dan CoreTax Digunggung/PKP. |
| 5 | `/home/ubuntu/bench/dokfin/shared/AGENTS.md` (`plugins/bluetooth_printer`, `plugins/device_identity`, `core`, `commons`, `components`) | `2` plugin native lintas-platform (ESC/POS Bluetooth Classic CoD `1664` + BLE iOS/macOS; SHA-256 device ID Kotlin+Swift) & `72` widget UI Flutter | **PANEN SELEKTIF KE REPO FORK KLIEN POS** | `bluetooth_printer` dan `device_identity` ikut disalin bersih (bebas merek lama) ke repositori fork klien Flutter ERP POS. Paket UI `components` **ditolak** untuk menggantikan aplikasi pendamping umum ERP yang sudah stabil di React + Capacitor v8 (`159` halaman `.tsx`). |
| 6 | `/home/ubuntu/bench/dokfin/dokfin-mobile-app/inhouse-codepush/AGENTS.md`, `server/lib/src/dependencies.dart`, `tooling/codepush-lib.sh`, `tooling/inject-updater.sh`, `../app/lib/shared/core/updater/inhouse_updater.dart` | Server Dart Frog OTA + *binary patch* `libapp.so` via `--aot-shared-library-name` di Android | **TINGGAL / TOLAK** | Hanya bekerja untuk ELF Android privat, **melanggar Apple App Store Guideline 2.5.2 & gagal `codesign` Mach-O di iOS**, serta rapuh di repo sumber (`branch_builder.dart` hilang, cek `ENGINE_SNAPSHOT` dikomentari, fallback domain eksternal hardcoded). Distribusi APK on-premise ERP tetap memakai `/home/ubuntu/erp/app/Models/MobileAppRelease.php`. |

### 2.2 Daftar Tegas Komponen & Utang Teknis Sumber yang DITOLAK Masuk ke ERP

Untuk menjaga kemurnian arsitektur *single-stack on-premise* ERP `v1.8.0`, komponen berikut **ditolak secara permanen**:

1. **Infrastruktur Multi-Service & Broker Eksternal (`PostgreSQL`, `PgBouncer`, `NATS JetStream`, `Go API v2`, `Python Advisor Service`, `Meilisearch`):** Sebagaimana tercatat pada `/home/ubuntu/bench/dokfin/backend/AGENTS.md`, backend sumber membutuhkan PostgreSQL dengan `PDO::ATTR_EMULATE_PREPARES`, stream NATS (`bhc.jobs`, `bhc.results`, `bhc.dlq`), Go service di `/api/v2/*`, dan worker Python terpisah. Memasukkan salah satu komponen ini akan menghancurkan kemudahan instalasi on-premise ERP yang cukup bertumpu pada MariaDB + Valkey + MinIO + Laravel Octane Swoole.
2. **Pola Arsitektur `187` Singleton `app/Facades/*` (`/home/ubuntu/bench/dokfin/backend/config/facades.php` & `/home/ubuntu/bench/dokfin/backend/app/Facades/HelperServiceProvider.php`):** Menyimpan singleton domain di container di bawah Laravel Octane (Swoole) berisiko tinggi membocorkan *mutable state* antar-request/antar-tenant. ERP tetap memakai pola `Action` *stateless* (`app/Actions/**`), `Service` terinjeksi bersih (`app/Services/**`), dan `FormRequest` + `JsonResource`.
3. **Trait POS Legacy Tanpa `strict_types` & Serialisasi Objek Eloquent di Cache:** Pola `PosBusinessProfile`, `PosProductCache`, dan serialisasi koleksi Eloquent mentah ke Redis (`cache.serializable_classes => true` di `/home/ubuntu/bench/dokfin/backend/AGENTS.md` baris 128) ditolak karena rawan *deserialization gadget* dan error `__PHP_Incomplete_Class` saat rolling upgrade Octane.
4. **Modul Akuntansi, Persediaan, Pajak, dan Gaji UMKM Sumber (`Transaction/`, `Inventory/`, `Tax/`, `SalaryReport/`, `Lite/`):** Kapabilitas ERP `v1.8.0` pada domain-domain tersebut sudah jauh lebih matang secara enterprise (COA multi-versi, `1999-IBC`, FX kurs KMK, `ProductLot`/`ProductSerial` FEFO, `LandedCost`, PPh 21 TER, BPJS, CoreTax U6).

---

## 3. Inisiatif 1 (Prioritas #1 — Akselerasi Track `5B` `v1.9.0`): Native Payment Gateway Adapter (VA, QRIS & Payment Link)

Inisiatif ini mempercepat pengiriman **Track `5B`** pada [v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md) §3.2 untuk menutup celah `G1` ([erp-competitive-analysis.md](./erp-competitive-analysis.md) §5.2). Secara tata kelola backlog, rangkaian **`T5B-PG-PR1..7`** pada dokumen ini **menggantikan dan memperinci slot Payment Gateway `T5B-PR6..7`** di [v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md) §3.2 tanpa mengubah batas arsitektur Track `5B`. Seluruh fitur pembayaran online bersifat **opsional, dinonaktifkan secara bawaan (`is_active = false`), dan dikonfigurasi per `company_id`**.

### 3.1 Kontrak Abstraksi Inti (`PaymentGatewayDriver` & `PaymentGatewayManager`) — Kepatuhan Penuh Rule 0

Inti ERP (`CustomerInvoice`, `ArReceipt`, `CustomerSubscription`, controller pembayaran, portal pelanggan, maupun POS) **dilarang menyebut nama penyedia payment gateway mana pun**. Inti hanya berinteraksi dengan kontrak generik berikut:

- `app/Contracts/PaymentGateway/PaymentGatewayDriver.php` `[BARU]`
- `app/Services/PaymentGateway/PaymentGatewayManager.php` `[BARU]`
- `app/DTOs/PaymentGateway/{CreatePaymentIntentInput,GatewayIntentResult,GatewayStatusInquiryResult,VerifiedWebhookPayload}.php` `[BARU]`
- `config/payment-gateways.php` `[BARU]` — peta registri *driver key* ke kelas adapter opsional di `App\Services\PaymentGateway\Drivers\*`.

```php
<?php

declare(strict_types=1);

namespace App\Contracts\PaymentGateway;

use App\DTOs\PaymentGateway\CreatePaymentIntentInput;
use App\DTOs\PaymentGateway\GatewayIntentResult;
use App\DTOs\PaymentGateway\GatewayStatusInquiryResult;
use App\DTOs\PaymentGateway\VerifiedWebhookPayload;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use Illuminate\Http\Request;

interface PaymentGatewayDriver
{
    public function driverKey(): string;

    /**
     * Membuat instruksi tagihan (VA, QRIS string, atau URL redirect pembayaran)
     * menggunakan kredensial terenkripsi milik satu perusahaan.
     */
    public function createIntent(
        PaymentGatewayConfig $config,
        CreatePaymentIntentInput $input,
    ): GatewayIntentResult;

    /**
     * Membatalkan instruksi pembayaran aktif pada sisi penyedia bila didukung protokol.
     */
    public function cancelIntent(
        PaymentGatewayConfig $config,
        PaymentIntent $intent,
    ): void;

    /**
     * Inkuiri status server-to-server untuk rekonsiliasi aktif atau verifikasi silang callback.
     */
    public function inquireStatus(
        PaymentGatewayConfig $config,
        PaymentIntent $intent,
    ): GatewayStatusInquiryResult;

    /**
     * Memverifikasi tanda tangan/token kriptografis webhook secara constant-time (hash_equals)
     * dan menormalisasi payload ke DTO kanonis ERP. Melempar WebhookSignatureException bila gagal.
     */
    public function verifyAndParseWebhook(
        PaymentGatewayConfig $config,
        Request $request,
    ): VerifiedWebhookPayload;
}
```

**Dua Adapter Konkret Tahap Awal (Terisolasi Penuh di `app/Services/PaymentGateway/Drivers/`):**
1. `app/Services/PaymentGateway/Drivers/XenditPaymentGatewayDriver.php` `[BARU]`: mengimplementasikan protokol Payment Requests API (`virtual_account` → `REUSABLE_PAYMENT_CODE`, `qris` / `ewallet` → `PAY`). Nama tampilan VA (`display_name`) **wajib** diambil dinamis dari `$company->name ?: Setting::get('company_name', config('app.name'))` (menghapus hardcode string merek pada baris 49 berkas referensi `/home/ubuntu/bench/dokfin/backend/app/Facades/Xendit/Xendit.php`).
2. `app/Services/PaymentGateway/Drivers/DuitkuPaymentGatewayDriver.php` `[BARU]`: mengimplementasikan protokol Merchant Inquiry & Transaction Status v2 beserta pemetaan kode channel standar (`BC`, `M2`, `I1`, `B1`, `BT`, `BR`, `BV`, `SP`, `NQ`, dll.) yang dipanen bersih ke katalog data-driven tanpa menyalin metode scraping HTML `DomCrawler`.

### 3.2 Perbaikan 7 Celah Keamanan & Keandalan dari Implementasi Sumber

| # | Celah Terverifikasi pada Berkas Referensi (`/home/ubuntu/bench/dokfin/backend/...`) | Perbaikan Arsitektural pada ERP (`/home/ubuntu/erp`) |
|---|---|---|
| 1 | Perbandingan token/signature non-*constant-time*: `!==` di `VerifyXenditCallback.php:24` dan operator longgar `!=` (rentan *PHP type juggling* & *timing attack*) di `VerifyDuitkuCallback.php:41` | Wajib `hash_equals($expected, $actual)` pada string bertipe ketat (`declare(strict_types=1)`), ditambah validasi kecocokan `merchantCode` milik `PaymentGatewayConfig` perusahaan tersebut. |
| 2 | Inkonsistensi tanda tangan di `Duitku.php`: `hash_hmac('sha256', ...)` pada `payload()` (baris 82) vs `md5(...)` pada `cancelPaymentRequest()` (baris 143) & `getPaymentRequest()` (baris 218) | Satu spesifikasi versi protokol yang konsisten dan teruji kontrak unit test per endpoint penyedia, termasuk verifikasi silang server-to-server (`inquireStatus()`) sebelum pengakuan lunas bila payload callback tidak memuat rincian lengkap. |
| 3 | *Race condition* pembuatan transaksi via job async `Generate*PaymentRequest::dispatch()->afterResponse()` (`Xendit.php:154`, `Duitku.php:122`) — webhook cepat menabrak baris null | Baris `payment_intents` disimpan **sinkron** ke MariaDB (`status = 'created'`) **sebelum** panggilan HTTP keluar, lalu diperbarui ke `'awaiting_payment'` dalam siklus yang sama. |
| 4 | Ketiadaan `DB::transaction()` dan `lockForUpdate()` saat polling `getPaymentRequest()` berpacu dengan `webhook()`/`callback()` — memicu pembayaran ganda & *null pointer* pada `$idempotencty->delete()` (`Xendit.php:384`) | Seluruh mutasi status melalui satu pintu `SettlePaymentIntentAction` di dalam `DB::transaction()` dengan urutan kunci deterministik: `PaymentIntent::lockForUpdate()` → `CustomerInvoice::lockForUpdate()`, ditambah constraint unik DB pada `payment_webhook_events`. |
| 5 | Pengakuan lunas prematur saat status masih `'accepting_payments'` (`Xendit.php:200`) dan tidak membandingkan nominal bayar terhadap saldo tagihan | Hanya status terminal lunas penyedia (`SUCCEEDED` / `00`) yang memicu pelunasan, dan nominal pokok `principal_paid = bcsub(paid_gross_amount, customer_surcharge_amount, 2)` wajib diuji dengan `bccomp()` terhadap `CustomerInvoice::$amount_due` (menangani *partial*, *overpayment*, dan *customer surcharge* secara terpisah). |
| 6 | *HTML web scraping* URL eksternal via `Symfony\Component\DomCrawler\Crawler` (`Duitku.php:340`) | **Dihapus total.** Hanya membaca field JSON terstruktur (`vaNumber`, `qrString`, `paymentCode`, `paymentUrl`); tidak ada pengambilan HTML pihak ketiga yang membuka vektor SSRF. |
| 7 | Kredensial global tunggal `config('xendit.*')` / `config('duitku.*')` | Kredensial disimpan terenkripsi (`encrypted:array` AES-256-CBC Laravel `APP_KEY`) per `company_id` pada tabel `payment_gateway_configs`, dengan URL webhook unik ber-ULID per konfigurasi. |

### 3.3 Skema Basis Data Baru (`payment_gateway_configs`, `payment_intents`, `payment_webhook_events`)

Ketiga tabel baru memakai `HasPublicUlid` (`/home/ubuntu/erp/app/Models/Concerns/HasPublicUlid.php`) karena ketiganya memiliki route API pengelolaan/audit. Relasi ke dokumen tagihan memakai **FK eksplisit nullable (`customer_invoice_id`, `customer_subscription_id`)** alih-alih kolom polimorfik longgar agar integritas referensial MariaDB (`ON DELETE RESTRICT`) terjaga penuh.

#### A. Tabel `payment_gateway_configs` `[BARU]`
| Kolom | Tipe MariaDB | Constraint & Keterangan |
|---|---|---|
| `id` | `BIGINT UNSIGNED` | PK, Auto Increment |
| `ulid` | `CHAR(26)` | ` NOT NULL`, `UNIQUE` (`HasPublicUlid` — dipakai pada path URL admin & path URL penerima webhook) |
| `company_id` | `BIGINT UNSIGNED` | `NOT NULL`, FK → `companies.id` (`RESTRICT`) |
| `driver` | `VARCHAR(40)` | `NOT NULL` (kunci adapter pada `config/payment-gateways.php`) |
| `display_label` | `VARCHAR(100)` | `NOT NULL` (label netral di UI portal/kasir, mis. `"Pembayaran Otomatis VA & QRIS"`) |
| `is_active` | `TINYINT(1)` | `NOT NULL DEFAULT 0` (nonaktif secara bawaan) |
| `is_sandbox` | `TINYINT(1)` | `NOT NULL DEFAULT 1` |
| `credentials_encrypted` | `TEXT` | `NOT NULL` (cast `encrypted:array`; tidak pernah diekspos di `JsonResource`) |
| `webhook_secret_encrypted` | `TEXT` | `NOT NULL` (cast `encrypted`; token/secret verifikasi callback) |
| `supported_channels` | `JSON` | `NOT NULL` (daftar kode VA/QRIS aktif beserta konfigurasi biaya per kanal) |
| `fee_bearing_mode` | `VARCHAR(20)` | `NOT NULL DEFAULT 'merchant'` (`'merchant'` = potong pencairan ke beban MDR; `'customer'` = biaya layanan ditambahkan terpisah secara transparan bila diizinkan kontrak) |
| `clearing_account_id` | `BIGINT UNSIGNED` | `NOT NULL`, FK → `accounts.id` (default ke akun daun `11130 Payment Gateway Clearing`) |
| `settlement_bank_account_id` | `BIGINT UNSIGNED` | `NOT NULL`, FK → `accounts.id` (akun bank pencairan batch, mis. `11110` atau sub-akun bank daun) |
| `fee_expense_account_id` | `BIGINT UNSIGNED` | `NOT NULL`, FK → `accounts.id` (default ke akun daun `52210 Payment Gateway & Merchant Fee Expense`) |
| `created_at` / `updated_at` | `TIMESTAMP` | Index unik: `UNIQUE (company_id, driver)` |

#### B. Tabel `payment_intents` `[BARU]`
| Kolom | Tipe MariaDB | Constraint & Keterangan |
|---|---|---|
| `id` | `BIGINT UNSIGNED` | PK, Auto Increment |
| `ulid` | `CHAR(26)` | `NOT NULL`, `UNIQUE` (`HasPublicUlid`) |
| `company_id` | `BIGINT UNSIGNED` | `NOT NULL`, FK → `companies.id` |
| `branch_id` | `BIGINT UNSIGNED` | `NOT NULL`, FK → `branches.id` |
| `payment_gateway_config_id` | `BIGINT UNSIGNED` | `NOT NULL`, FK → `payment_gateway_configs.id` |
| `customer_id` | `BIGINT UNSIGNED` | `NOT NULL`, FK → `customers.id` |
| `customer_invoice_id` | `BIGINT UNSIGNED NULL` | FK → `customer_invoices.id` (`RESTRICT`) — dokumen piutang utama yang dilunasi |
| `customer_subscription_id` | `BIGINT UNSIGNED NULL` | FK → `customer_subscriptions.id` (`RESTRICT`) — tautan opsional bila berasal dari tagihan berulang langganan |
| `pos_order_id` | `BIGINT UNSIGNED NULL` | Ditambahkan aditif pada Track `6C` (`T6C-POS-PR2`) untuk pembayaran QRIS dinamis di kasir |
| `merchant_reference` | `VARCHAR(64)` | `NOT NULL`, `UNIQUE` (format `PI-{ULID}`, dikirim sebagai `reference_id` / `merchantOrderId` keluar) |
| `provider_intent_id` | `VARCHAR(128) NULL` | Index (`(payment_gateway_config_id, provider_intent_id)`) |
| `idempotency_key` | `VARCHAR(64)` | `NOT NULL`, `UNIQUE (company_id, idempotency_key)` |
| `channel_category` | `VARCHAR(32)` | `NOT NULL` (`virtual_account`, `qris`, `payment_link`, `ewallet`) |
| `channel_code` | `VARCHAR(32)` | `NOT NULL` |
| `currency` | `CHAR(3)` | `NOT NULL` (wajib sama dengan `CustomerInvoice::$currency`; untuk kanal domestik VA/QRIS/e-wallet dikunci wajib `'IDR'`) |
| `exchange_rate` | `DECIMAL(18,6)` | `NOT NULL DEFAULT 1.000000` (kurs komersial PSAK 10 dokumen; disiapkan untuk kanal kartu valas masa depan dengan konversi base IDR via `DocumentFxCalculator::toBaseAmount()`) |
| `requested_amount` | `DECIMAL(18,2)` | `NOT NULL` (`amount_due` saat `fee_bearing_mode = 'merchant'`; `bcadd(amount_due, customer_surcharge_amount, 2)` saat `'customer'`) |
| `customer_surcharge_amount` | `DECIMAL(18,2)` | `NOT NULL DEFAULT 0.00` (biaya layanan transparan yang ditanggung pelanggan saat `fee_bearing_mode = 'customer'`; `0.00` saat `'merchant'`) |
| `paid_gross_amount` | `DECIMAL(18,2)` | `NOT NULL DEFAULT 0.00` |
| `gateway_fee_amount` | `DECIMAL(18,2)` | `NOT NULL DEFAULT 0.00` |
| `net_settled_amount` | `DECIMAL(18,2)` | `NOT NULL DEFAULT 0.00` |
| `presentation_payload` | `JSON NULL` | Nomor VA, raw QRIS payload string (dirender SVG lokal di klien, tanpa memanggil API QR pihak ketiga!), atau URL pembayaran |
| `status` | `VARCHAR(32)` | `NOT NULL` (`created`, `awaiting_payment`, `succeeded`, `partially_paid`, `overpaid_settled`, `late_period_review`, `expired`, `cancelled`, `failed`) |
| `ar_receipt_id` | `BIGINT UNSIGNED NULL` | FK → `ar_receipts.id` (`RESTRICT`) |
| `fee_journal_entry_id` | `BIGINT UNSIGNED NULL` | FK → `journal_entries.id` (`RESTRICT`) — jurnal beban MDR / *pass-through surcharge* Tahap 1 |
| `settled_bank_reconciliation_item_id` | `BIGINT UNSIGNED NULL` | FK → `bank_reconciliation_items.id` (`SET NULL`), index pencocokan batch pencairan bank Tahap 2 |
| `settlement_journal_entry_id` | `BIGINT UNSIGNED NULL` | FK → `journal_entries.id` (`RESTRICT`) — jurnal pencairan kliring `11130 → 11110` Tahap 2 |
| `settlement_batch_ref` | `VARCHAR(128) NULL` | Index `(company_id, settlement_batch_ref)` — diisi saat rekonsiliasi batch `T+1`/`T+2` (impor CSV settlement penyedia / pencocokan cutoff) |
| `expires_at` / `paid_at` / `cancelled_at` | `DATETIME` | `expires_at NOT NULL`; lainnya `NULL` |
| `created_by` | `BIGINT UNSIGNED NULL` | FK → `users.id` (`NULL` bila dibuat mandiri dari Portal Pelanggan) |
| `created_at` / `updated_at` | `TIMESTAMP` | Index komposit `(company_id, status, expires_at)` dan `(payment_gateway_config_id, status, paid_at)` |

#### C. Tabel `payment_webhook_events` `[BARU]`
| Kolom | Tipe MariaDB | Constraint & Keterangan |
|---|---|---|
| `id` | `BIGINT UNSIGNED` | PK, Auto Increment |
| `ulid` | `CHAR(26)` | `NOT NULL`, `UNIQUE` (`HasPublicUlid`) |
| `company_id` | `BIGINT UNSIGNED` | `NOT NULL`, FK → `companies.id` |
| `payment_gateway_config_id` | `BIGINT UNSIGNED` | `NOT NULL`, FK → `payment_gateway_configs.id` |
| `payment_intent_id` | `BIGINT UNSIGNED NULL` | FK → `payment_intents.id` |
| `driver` | `VARCHAR(40)` | `NOT NULL` |
| `provider_event_id` | `VARCHAR(191)` | `NOT NULL` (ID event penyedia, atau SHA-256 deterministik `driver:provider_intent_id:provider_tx_id:status:paid_gross_amount`) |
| `payload_sha256` | `CHAR(64)` | `NOT NULL` |
| `signature_verified` | `TINYINT(1)` | `NOT NULL DEFAULT 0` |
| `processing_status` | `VARCHAR(32)` | `NOT NULL` (`received`, `processed`, `ignored_duplicate`, `rejected_signature`, `quarantined_period_closed`, `failed_retryable`) |
| `headers_redacted` | `JSON` | `NOT NULL` (header autentikasi/token disamarkan sebelum disimpan) |
| `raw_payload` | `JSON` | `NOT NULL` |
| `error_message` | `TEXT NULL` | Pesan diagnostik internal (tidak pernah dipantulkan ke luar) |
| `received_at` / `processed_at` | `DATETIME` | `UNIQUE (payment_gateway_config_id, provider_event_id)` — benteng idempotensi tingkat DB |

- **Kebijakan Retensi & Pemangkasan Terjadwal (`payment_webhook_events`):** Selaras kebijakan retensi Track `5D` (`T5D-PR5`) dan pola pemangkasan harian di `/home/ubuntu/erp/routes/console.php` (`PruneSecurityLogsAction`, `PruneApiKeyUsageLogsCommand`), command terjadwal harian memangkas baris log operasional (`ignored_duplicate`, `rejected_signature`) yang melampaui `Setting::get('payment_webhook_retention_days', 365)` hari, sedangkan bukti event `processed` yang tertaut ke `payment_intent_id` ber-jurnal GL mengikuti retensi arsip dokumen keuangan `10` tahun UU KUP.

### 3.4 State Machine Pembayaran & Keamanan Webhook

```mermaid
stateDiagram-v2
    [*] --> created: Simpan sinkron ke DB
    created --> awaiting_payment: Respons 2xx Provider (VA / QRIS aktif)
    created --> failed: Gagal HTTP / Timeout Provider
    awaiting_payment --> succeeded: Webhook Terverifikasi (principal_paid == amount_due)
    awaiting_payment --> partially_paid: Webhook Terverifikasi (0 < principal_paid < amount_due)
    awaiting_payment --> overpaid_settled: Webhook Terverifikasi (principal_paid > amount_due atau faktur void)
    awaiting_payment --> late_period_review: Webhook Terverifikasi namun FY tertutup / COA FY baru belum terpetakan
    awaiting_payment --> expired: Lewat expires_at / Webhook EXPIRED
    awaiting_payment --> cancelled: Pembatalan Faktur / Permintaan Baru
    expired --> succeeded: Late Settlement Webhook (dana nyata masuk di provider!)
    cancelled --> overpaid_settled: Race Condition (dana terlanjur dibayar sebelum cancel efektif)
    late_period_review --> succeeded: Admin membuka FY / memetakan COA baru & menjalankan Replay Settlement
```

**Lapisan Keamanan Endpoint Webhook (`POST /api/webhooks/payment-gateways/{driver}/{configUlid}`):**
1. **Isolasi Konteks Tanpa Sesi:** Didaftarkan di `/home/ubuntu/erp/routes/api.php` dengan mengecualikan `ResolveCompanyContext` (serupa grup `external/v1` pada baris 31 `routes/api.php`). `company_id` diturunkan secara eksklusif dari baris `PaymentGatewayConfig` ber-`ulid = {configUlid}` dan `driver = {driver}` yang `is_active = true`.
2. **Verifikasi Kriptografis & Anti-Replay:**
   - Memverifikasi HMAC/callback token per perusahaan memakai `hash_equals()`. Kegagalan verifikasi dicatat ke `SecurityLog` dan `payment_webhook_events` (`rejected_signature`) lalu ditolak `401 Unauthorized` tanpa membocorkan alasan rinci.
   - Bila header penyedia menyertakan `webhook-timestamp` / `x-timestamp`, tolak payload yang melenceng `> 300 detik` dari jam server NTP. Untuk penyedia tanpa header timestamp, kunci deduplikasi Valkey (`pg_wh_lock:{config_id}:{provider_event_id}`, TTL `60 detik`) ditambah unique index `(payment_gateway_config_id, provider_event_id)` mencegah *replay* selamanya.
   - Opsional per perusahaan: *IP allowlist* CIDR pada `credentials_encrypted['allowed_cidrs']` bagi instalasi di balik reverse proxy tepercaya.
3. **Pembatasan Laju Terdedikasi:** Limiter `throttle:payment-webhooks` (`120` permintaan/menit per kombinasi `IP + configUlid`) agar badai retry penyedia tidak menghabiskan kuota `throttle:api` pengguna internal.

### 3.5 Aturan Akuntansi (BCMath Murni, Pagar Leaf COA, Resolusi Lintas `CoaVersion`) & Resolusi 5 Kasus Tepi

#### A. Penambahan Akun Leaf COA Idempoten via `CoaSeeder::ensureAccountsWithSettings()`
Mengikuti aturan keras `AssertsJournalLineAccounts` (`/home/ubuntu/erp/app/Actions/Concerns/AssertsJournalLineAccounts.php` baris 70–103) dan mekanisme `CoaSeeder::ensureAccountsWithSettings()` (`/home/ubuntu/erp/database/seeders/CoaSeeder.php` baris 460–474), **akun baru dilarang menjadi anak dari akun daun aktif (`11110`, `11200`, `41000`, `52000`)** dan wajib didaftarkan melalui `ensureAccountsWithSettings()` agar `firstOrCreateAccount()` hanya membuat akun yang belum ada serta hanya mengisi `Setting` apabila nilainya masih kosong (**tidak pernah menimpa kustomisasi pemetaan akun GL pelanggan saat upgrade on-premise**):

| Kode Baru | Nama Akun | Parent Grup (Wajib Grup!) | Tipe & `sub_type` | `level` | `normal_balance` | `is_cash_flow` | Key `Setting` Default |
|---|---|---|---|---:|---|---|---|
| `11130` | `Payment Gateway Clearing` | `'11000'` (*Current Assets*) | `asset` / `current_asset` | `3` | `debit` | `true` | `payment_gateway_clearing_account_id` |
| `52210` | `Payment Gateway & Merchant Fee Expense` | `'50000'` (*Expense*) — **bukan `52000`!** | `expense` / `null` | `2` | `debit` | `false` | `payment_gateway_fee_expense_account_id` |

#### B. Penguncian Mata Uang Kanal Domestik, Resolusi Akun Lintas `CoaVersion`, & Kliring Dua-Tahap (`11130`)

1. **Penguncian Mata Uang Kanal Domestik (`IDR`) & Kesiapan Kurs Valas (`exchange_rate`):**
   - Kanal pembayaran domestik Indonesia (`virtual_account`, `qris`, `ewallet`) di penyedia lokal hanya memproses Rupiah (`IDR`). `CreatePaymentIntentAction` `[BARU]` **wajib menolak** pembuatan tagihan kanal domestik atas `CustomerInvoice` yang memiliki `$invoice->currency !== 'IDR'` dengan `422 payment_gateway.currency_not_supported_by_channel`.
   - Untuk kesiapan kanal kartu kredit/payment link valas masa depan, `payment_intents.exchange_rate` menyimpan kurs komersial PSAK 10 pada tanggal pelunasan (`1.000000` untuk `IDR`). Setiap baris jurnal MDR maupun *pass-through surcharge* wajib dikonversi ke mata uang dasar IDR memakai `DocumentFxCalculator::toBaseAmount()` (`/home/ubuntu/erp/app/Services/Currency/DocumentFxCalculator.php` baris 125).

2. **Resolusi Wajib Akun Lintas Tahun Fiskal / `CoaVersion` (`ResolveControlAccountAction`):**
   - Di ERP, setiap baris `Account` terikat ke satu `coa_version_id` (`FiscalYear`), dan `AssertsJournalLineAccounts` menolak `account_id` dari tahun fiskal yang berbeda dengan tanggal jurnal (`422 line_account_outside_coa`). Selain itu, `PostArReceiptJournalAction` (`/home/ubuntu/erp/app/Actions/AccountingPosting/PostArReceiptJournalAction.php` baris 73) memakai `$arReceipt->bank_account_id` secara langsung tanpa me-resolve ulang versi COA.
   - Oleh karena itu, `SettlePaymentIntentAction` `[BARU]` dan `MatchGatewaySettlementBatchAction` `[BARU]` **wajib** me-resolve setiap FK akun konfigurasi (`clearing_account_id`, `settlement_bank_account_id`, `fee_expense_account_id`) terhadap `$effectivePostingDate` memakai `ResolveControlAccountAction::resolveLeafCounterpart($configuredAccount, $effectivePostingDate)` (`/home/ubuntu/erp/app/Actions/AccountingPosting/ResolveControlAccountAction.php` baris 159).
   - Bila pada pergantian tahun fiskal akun padanan daun aktif di `CoaVersion` tahun baru belum dipetakan (`resolveLeafCounterpart()` mengembalikan `null` atau tidak ada `CoaVersion` aktif), webhook `SettlePaymentIntentAction` **wajib *fail-closed* tanpa crash** ke status karantina `PaymentIntent::$status = 'late_period_review'` (`PaymentWebhookEvent::$processing_status = 'quarantined_period_closed'`, respons `HTTP 200 OK`), siap di-*replay* satu klik setelah Finance Admin melengkapi `AccountMapping` / COA tahun baru.

3. **Tahap 1 — Saat Webhook Pembayaran Terverifikasi (`SettlePaymentIntentAction` `[BARU]`):**
   - Payment gateway mencairkan dana secara **batch bersih (`T+1` / `T+2`, Gross dikurangi MDR)** untuk banyak faktur sekaligus, sehingga penerimaan `T+0` wajib melewati akun kliring daun `11130` agar rekonsiliasi rekening koran bank `11110` tetap akurat 1-lawan-1.
   - **Pemisahan Pokok Faktur vs `customer_surcharge_amount` (`fee_bearing_mode = 'customer'`):**
     - Pokok pembayaran tagihan dihitung dengan BCMath: `$principalPaidAmount = bcsub($paidGrossAmount, $intent->customer_surcharge_amount, 2)`.
     - `ArReceipt` (`/home/ubuntu/erp/app/Models/ArReceipt.php`) dibuat dengan `bank_account_id = $resolvedClearingAccount->id` (hasil `resolveLeafCounterpart()`), `currency = $invoice->currency`, dan **`total_amount = $principalPaidAmount`**, lalu dialokasikan lewat `SyncArReceiptAllocationsAction` (`/home/ubuntu/erp/app/Actions/ArReceipts/SyncArReceiptAllocationsAction.php`) dan diposting via `PostArReceiptJournalAction` (`/home/ubuntu/erp/app/Actions/AccountingPosting/PostArReceiptJournalAction.php`):
       - `Dr 11130 Payment Gateway Clearing` = `principal_paid_base_idr` (selisih kurs terealisasi valas ditangani otomatis oleh `PostArReceiptJournalAction::postForeign()`)
       - `Cr 11200 Accounts Receivable` = `principal_paid_base_idr`
       *(Pemisahan ini menjamin mode `fee_bearing_mode = 'customer'` **tidak pernah** memicu status `overpaid_settled` palsu maupun saldo kredit piutang `11200` palsu!)*
   - **Pencatatan *Pass-Through Surcharge* & Potongan Beban MDR (`fee_journal_entry_id`):**
     - Bila `bccomp($intent->customer_surcharge_amount, '0.00', 2) > 0` (`fee_bearing_mode = 'customer'`) atau `bccomp($gatewayFeeAmount, '0.00', 2) > 0` (potongan MDR penyedia, dengan invarians `net_settled_amount = bcsub($paidGrossAmount, $gatewayFeeAmount, 2)`), sistem memposting jurnal tertaut melalui `CreateJournalEntryAction` (`/home/ubuntu/erp/app/Actions/JournalEntries/CreateJournalEntryAction.php`, `source_type = PaymentIntent::class`, `source_id = $intent->id`, `branch_id = $invoice->branch_id`, nilai base IDR via `DocumentFxCalculator::toBaseAmount()`):
       - *(Bila ada `customer_surcharge_amount > 0`)* — *pass-through fee recovery*: `Dr 11130 Payment Gateway Clearing` / `Cr 52210 Payment Gateway & Merchant Fee Expense` = `surcharge_base_idr`.
       - *(Bila ada `gateway_fee_amount > 0`)* — beban MDR penyedia: `Dr 52210 Payment Gateway & Merchant Fee Expense` / `Cr 11130 Payment Gateway Clearing` = `gateway_fee_base_idr`.
     - Saldo bersih yang mengambang di akun kliring `11130` untuk intent tersebut kini tepat sama dengan `toBaseAmount(net_settled_amount, exchange_rate)`.

4. **Tahap 2 — Pencocokan Batch Settlement ke Rekening Koran Bank (`MatchGatewaySettlementBatchAction` `[BARU]`, Tanpa Membebani `PostBankReconciliationJournalAction`):**
   - Pemeriksaan pada kode eksisting membuktikan bahwa `AutoMatchBankReconciliationAction` (`/home/ubuntu/erp/app/Actions/BankReconciliations/AutoMatchBankReconciliationAction.php` baris 62–73) hanya membaca `JournalEntryLine` yang **sudah terposting** di akun bank (`11110`), sementara `PostBankReconciliationJournalAction` (`/home/ubuntu/erp/app/Actions/AccountingPosting/PostBankReconciliationJournalAction.php` baris 33–66) hanya memposting jurnal 2-kaki ber-`(float)` atas item `is_reconciled = false` saat rekonsiliasi diselesaikan. Selain itu, webhook `T+0` belum memiliki `settlement_batch_ref`.
   - Oleh sebab itu, kedua Action eksisting tersebut **tidak dibebani logika gateway**. Sebagai gantinya, dibangun `MatchGatewaySettlementBatchAction` `[BARU]` tersendiri yang dipanggil dari UI/endpoint pencocokan batch settlement pada baris mutasi kredit `BankReconciliationItem` (`/home/ubuntu/erp/app/Models/BankReconciliationItem.php`, `POST /api/bank-reconciliations/{bank_reconciliation}/items/{item}/match-gateway-batch` di `/home/ubuntu/erp/routes/api/bank-reconciliations.php`):
     - Menerima `BankReconciliationItem` (mutasi kredit bank `batch_payout_net`) beserta daftar eksplisit `payment_intents` berstatus lunas yang belum dicairkan (`settled_bank_reconciliation_item_id IS NULL`), baik hasil impor CSV laporan settlement penyedia maupun filter jendela cutoff `paid_at` per `payment_gateway_config_id`.
     - Me-resolve akun daun aktif `$resolvedBankAccount` (`11110`), `$resolvedClearingAccount` (`11130`), dan `$resolvedFeeAccount` (`52210`) pada tanggal mutasi bank memakai `ResolveControlAccountAction::resolveLeafCounterpart()`.
     - Memposting jurnal BCMath 2-atau-3 kaki secara atomik via `CreateJournalEntryAction` (`/home/ubuntu/erp/app/Actions/JournalEntries/CreateJournalEntryAction.php`):
       - `Dr 11110 Cash in Banks` = `batch_payout_net`
       - *(Opsional kaki ke-3 bila ada potongan MDR/biaya kliring batch `T+1` yang belum dipotong di Tahap 1)*: `Dr 52210 Payment Gateway & Merchant Fee Expense` = `bcsub(sum_unsettled_clearing, batch_payout_net, 2)`
       - `Cr 11130 Payment Gateway Clearing` = `sum_unsettled_clearing`
     - Menautkan `JournalEntryLine` sisi `11110` langsung ke `BankReconciliationItem::$journal_entry_line_id` dengan `is_reconciled = true` (sehingga item tersebut otomatis dilewati oleh `PostBankReconciliationJournalAction`), mengisi `settled_bank_reconciliation_item_id`, `settlement_journal_entry_id`, dan `settlement_batch_ref` pada seluruh `payment_intents` anggota batch, lalu memanggil `$bankReconciliation->recalculateBalances()`.
   - Hasil akhir: saldo kliring `11130` kembali `0.00` dan rekonsiliasi bank cocok 1-lawan-1 hingga sen terakhir.

#### C. Penanganan 5 Kasus Tepi (*Edge Cases*) Kritis

| Kasus Tepi | Perilaku Deterministik Sistem (BCMath + Transaksional) |
|---|---|
| **1. *Duplicate Webhook* / Balapan Polling vs Webhook** | Baris `PaymentIntent` dikunci dengan `lockForUpdate()`. Bila `ar_receipt_id !== null` atau `status` sudah terminal (`succeeded`, `overpaid_settled`), sistem menandai baris `payment_webhook_events` sebagai `ignored_duplicate` dan mengembalikan `HTTP 200 OK` tanpa membuat `ArReceipt` kedua. |
| **2. *Partial / Underpayment* (`0 < principal_paid < amount_due`)** | Terjadi pada *Open VA* (`principal_paid = bcsub(paid_gross_amount, customer_surcharge_amount, 2)`). Sistem **tidak** menolak dana yang sudah masuk dan **tidak** menandai faktur lunas palsu: `ArReceipt` dibuat sebesar `principal_paid`, dialokasikan seluruhnya ke `CustomerInvoice`, sehingga `CustomerInvoice::$status` menjadi `'partially_paid'` dan `amount_due` berkurang sebesar `bcsub(amount_due, principal_paid, 2)`. `PaymentIntent::$status` menjadi `'partially_paid'`; pelanggan dapat menerbitkan `PaymentIntent` baru untuk sisa `amount_due`. |
| **3. *Overpayment* (`principal_paid > amount_due`)** | `ArReceipt` dibuat dengan `total_amount = principal_paid`, `total_allocated = invoice.amount_due`, dan `total_unallocated = bcsub(principal_paid, invoice.amount_due, 2)`. Sesuai mekanisme eksisting `PostArReceiptJournalAction` (baris 71–84 & 160–169), seluruh pokok kas masuk didebit ke `11130` dan dikreditkan ke `11200` (menciptakan saldo kredit piutang tak teralokasi milik pelanggan yang siap dialokasikan ke faktur berikutnya lewat `SyncArReceiptAllocationsAction` atau direfund), sementara `customer_surcharge_amount` (bila ada) tetap dijurnal terpisah ke *pass-through fee recovery* `52210`. `CustomerInvoice` menjadi `'paid'`, `PaymentIntent` menjadi `'overpaid_settled'`, dan notifikasi dikirim ke tim AR. |
| **4. Pembayaran Masuk Setelah `PeriodClosing` Ditutup atau Sebelum COA Tahun Baru Terpetakan** | Contoh: pelanggan membayar `2026-03-31 23:59`, tetapi retry webhook tiba `2026-04-02` setelah periode Maret ditutup (`AssertPeriodOpenForPostingAction::isLocked()` pada `/home/ubuntu/erp/app/Actions/PeriodClosings/AssertPeriodOpenForPostingAction.php` bernilai `true`). Jika memakai tanggal `2026-03-31`, `CreateJournalEntryAction` akan melempar `422 period_closings.posting_locked` dan memicu badai retry webhook! Solusi: `ResolveEffectivePostingDateAction` `[BARU]` menggeser tanggal jurnal & `ArReceipt::$receipt_date` maju ke **hari pertama periode terbuka paling awal berikutnya** (mis. `2026-04-01`), sementara waktu bayar asli diabadikan di `PaymentIntent::$paid_at` dan `notes`. Jika **tidak ada tahun fiskal/periode terbuka** di masa depan **atau** `ResolveControlAccountAction::resolveLeafCounterpart()` belum menemukan padanan akun daun aktif pada `CoaVersion` tahun fiskal baru, webhook tetap disimpan terverifikasi (`HTTP 200`), `PaymentIntent` dikarantina ke `'late_period_review'` (`quarantined_period_closed`), dan Finance Admin diberi tombol *one-click replay* setelah membuka `FiscalYear` / melengkapi `AccountMapping`. |
| **5. Faktur Dibatalkan / Void Saat `PaymentIntent` Aktif** | Saat `CustomerInvoice` akan dibatalkan/void (atau `CreditNote` melunasi penuh tagihan), observer/action memanggil `CancelActivePaymentIntentsAction` `[BARU]` yang membatalkan instruksi aktif ke penyedia (`cancelIntent()`) dan mengubah status `PaymentIntent` ke `'cancelled'`. Bila terjadi *race condition* (pelanggan terlanjur mentransfer dana sebelum pembatalan efektif di bank), webhook `SUCCEEDED` yang datang atas faktur `'cancelled'`/`'void'` **tetap dibukukan sebagai `ArReceipt` tanpa alokasi (`total_allocated = 0.00`, `total_unallocated = principal_paid`)** dengan status `'overpaid_settled'` agar kas nyata di gateway tetap tercatat di GL tanpa menghidupkan kembali faktur yang sudah void. |

---

## 4. Inisiatif 2 (Prioritas #2 — Diferensiasi Eksekutif `v1.9.0`): Native On-Premise Business Health Check (BHC) & Laporan PDF Direksi

Inisiatif ini menghadirkan kapabilitas diagnostik kesehatan perusahaan setingkat konsultan manajemen langsung di dalam instalasi on-premise ERP (`v1.9.0`), memanen taksonomi **6 dimensi dan 24 indikator** dari `/home/ubuntu/bench/dokfin/backend/app/Http/Controllers/BusinessHealthCheck/` tetapi mengganti mesin asinkron NATS + Python + raw SQL PostgreSQL dengan **Two-Stage Native Engine** berbasis BCMath dan asisten AI on-premise ERP (`/home/ubuntu/erp/app/Services/Assistant/`).

### 4.1 Pemetaan 6 Dimensi & 24 Indikator, Single-Pass SQL BCMath (`BhcMetricContext`), & Otorisasi Cabang Ketat

1. **Otorisasi Ketat `CompanyScopeResolver` & `BranchScopeResolver` (Termasuk Guard `branch_id = null`):**
   - Seluruh endpoint BHC (`index`, `store`, `show`, `exportPdf`) dan `BusinessHealthSummaryTool` `[BARU]` **wajib** memanggil `CompanyScopeResolver` (`/home/ubuntu/erp/app/Domain/Company/CompanyScopeResolver.php`) serta `BranchScopeResolver::resolve($user, $requestedBranchId, strict: true, companyId: $companyId)` (`/home/ubuntu/erp/app/Support/Access/BranchScopeResolver.php` baris 39).
   - **Larangan Keras Kebocoran Konsolidasi (`branch_id === null`):** Pembuatan, pembacaan daftar/detail, maupun pengunduhan PDF atas laporan konsolidasi tingkat perusahaan (`branch_id === null`) **wajib ditolak `HTTP 403`** kecuali `$branchResolver->userCanViewAllBranches($user) === true` (baris 100 `BranchScopeResolver.php`). Manajer cabang tunggal hanya dapat menghasilkan dan membaca laporan BHC untuk `branch_id` cabangnya sendiri.

2. **Arsitektur `BhcMetricContext` `[BARU]` — Single-Pass Scoped SQL BCMath (Dilarang Memanggil `ReportAction` Ber-`(float)` Secara Langsung):**
   - Nama-nama `ReportAction` eksisting pada tabel di bawah (`GetTrialBalanceReportAction`, `EvaluateReportSectionsAction`, `IndexArAgingReportAction`, `IndexApAgingReportAction`, `IndexInventoryValuationReportAction`, `IndexInventoryStocktakeVarianceReportAction`, `IndexBookValueDepreciationReportAction`) dicantumkan **semata-mata sebagai referensi paritas rumus domain, BUKAN dipanggil langsung** oleh kalkulator BHC. Pemeriksaan kode membuktikan `GetTrialBalanceReportAction` (`/home/ubuntu/erp/app/Actions/Reports/GetTrialBalanceReportAction.php` baris 50–51) memakai `(float)` tanpa filter `branch_id`, sedangkan keluarga `Index*ReportAction` menerima `FormRequest` dan mengembalikan objek `Paginator` UI.
   - Sebagai gantinya, `BhcMetricContext` `[BARU]` mengeksekusi **1 *single-pass aggregated SQL query*** pada `journal_entry_lines` + `journal_entries` (`status = 'posted'`) yang difilter ketat berdasarkan `company_id` dan `branch_id` (membaca kolom `DECIMAL` sebagai string murni untuk aritmetika BCMath tanpa cast `(float)`), dilengkapi kueri agregat SQL BCMath ringan ber-scope identik pada sub-ledger (`customer_invoices`, `supplier_bills`, `stock_movements`/`product_lots`, `payroll_runs`, `tax_invoices`/`bank_reconciliations`). Untuk faktur/tagihan valas, seluruh agregasi membaca nilai dasar IDR (`base_grand_total`, `base_amount`, atau saldo posted `JournalEntryLine`).
   - **Perlakuan Akun Ekuitas pada Laporan Tingkat Cabang (`branch_id !== null`):** Karena akun Ekuitas (`3xxxx`) dicatat pada tingkat entitas perusahaan dan tidak dipisah per cabang operasional, pada laporan dengan `branch_id !== null` indikator `SOL-01` (*Debt to Equity Ratio*) **wajib ditandai `DATA_TIDAK_TERSEDIA`** (sehingga bobotnya diredistribusikan secara proporsional ke `SOL-02..04` dalam dimensi `D4`), **bukan** dijatuhkan menjadi status `KRITIS` palsu.

| Dimensi (Bobot Total) | Kode & Nama Indikator (Provenans `SD01..SD06`) | Bobot Dimensi | Sumber Kebenaran Aktual di `/home/ubuntu/erp` & Rumus BCMath | Ambang Sehat |
|---|---|---:|---|---|
| **D1. Likuiditas** (`20%`) | `KES-01` Rasio Kas Harian (*Cash Runway*) | `30%` | Saldo posted akun kas/bank (`Account::$is_cash_flow = true` pada `CoaVersion` aktif) ÷ rata-rata arus kas keluar operasional harian 90 hari terakhir | `>= 30 hari` (`>= 60` Sangat Sehat) |
| | `KES-02` *Current Ratio* (Rasio Lancar) | `25%` | Saldo `Account` `sub_type = 'current_asset'` ÷ `sub_type = 'current_liability'` (paritas rumus `EvaluateReportSectionsAction`; bila liabilitas `0.00` & aset `> 0` → `SANGAT_SEHAT`) | `>= 1.50x` |
| | `KES-03` Perputaran & Umur Piutang (*DSO & AR Overdue*) | `20%` | Paritas rumus `IndexArAgingReportAction` pada `CustomerInvoice` (`sent`, `partially_paid`, `overdue`): DSO `(Piutang Akhir ÷ Penjualan Periode) × Hari` & porsi lewat jatuh tempo `> 30 hari` | `DSO <= 30 hari` & overdue `< 15%` |
| | `KES-04` Arus Kas Operasional Bersih Periode | `25%` | Selisih bersih `(SUM debit - SUM credit)` pada akun `is_cash_flow = true` dari jurnal operasional periode berjalan vs periode pembanding | Positif & tumbuh |
| **D2. Profitabilitas** (`20%`) | `PRO-01` *Gross Profit Margin* (GPM) | `25%` | `(Pendapatan Bersih [4xxxx] − HPP [51xxx]) ÷ Pendapatan Bersih × 100` dari `JournalEntryLine` berstatus `posted` (paritas rumus `GetTrialBalanceReportAction`, dihitung via single-pass SQL BCMath `BhcMetricContext`) | `>= 25.00%` (disesuaikan profil industri) |
| | `PRO-02` *Net Profit Margin* (NPM) | `25%` | `Laba Bersih Periode ÷ Pendapatan Bersih × 100` | `>= 10.00%` |
| | `PRO-03` *Return on Assets* (ROA Disetahunkan) | `20%` | `(Laba Bersih Disetahunkan ÷ Rata-rata Total Aset [1xxxx]) × 100` | `>= 12.00%` |
| | `PRO-04` Tren Laba Bersih vs Periode Sebelumnya | `20%` | `((Laba Periode Ini − Laba Periode Lalu) ÷ |Laba Periode Lalu|) × 100` (mendukung `AccountMapping` lintas `CoaVersion` tahun fiskal) | `>= +5.00%` |
| | `PRO-05` Pencapaian `Budget` & Margin Titik Impas (BEP) | `10%` | Realisasi pendapatan/beban terhadap `Budget` aktif (`/home/ubuntu/erp/app/Models/Budget.php`); fallback ke rasio penutupan beban tetap oleh laba kotor bila perusahaan belum menyusun `Budget` | Realisasi `>= 95%` target / di atas BEP |
| **D3. Efisiensi Operasional** (`15%`) | `EFI-01` Perputaran Persediaan (*Inventory Turnover / DIO*) | `25%` | Paritas rumus `IndexInventoryValuationReportAction` pada `StockMovement`: `(Rata-rata Nilai Persediaan ÷ HPP Periode) × Hari Periode` | `DIO <= 45 hari` |
| | `EFI-02` Rasio HPP terhadap Penjualan | `25%` | `(HPP [51xxx] ÷ Pendapatan Penjualan) × 100` | `<= 75.00%` |
| | `EFI-03` Ketepatan Pengadaan & Varians Produksi | `20%` | Rasio pemenuhan `PurchaseOrder` → `GoodsReceipt` tepat jadwal + rasio akun varians produksi `51200` (bila ada `ProductionOrder`, jika tidak bobot hanya membaca ketepatan PO→GR) | `90% – 105%` |
| | `EFI-04` Risiko Stok *Slow-Moving* & Lot Kedaluwarsa | `15%` | Nilai stok tanpa outbound `StockMovement` `>= 90 hari` + nilai `ProductLot` (`qty_on_hand > 0`) dengan `expiry_date <= +30 hari` dibagi total nilai persediaan | `< 5.00%` dari total nilai stok |
| | `EFI-05` Akurasi Persediaan (*Stocktake & Adjustment Variance*) | `15%` | Nilai absolut selisih `InventoryStocktake` (paritas rumus `IndexInventoryStocktakeVarianceReportAction`) & `StockAdjustment` dibagi nilai persediaan rata-rata | `< 1.00%` |
| **D4. Solvabilitas & Modal** (`15%`) | `SOL-01` *Debt to Equity Ratio* (DER) | `30%` | `Total Liabilitas [2xxxx] ÷ Total Ekuitas [3xxxx + Laba Berjalan]` pada laporan tingkat perusahaan (`branch_id === null`; bila ekuitas `<= 0` berstatus `KRITIS`). Pada laporan cabang (`branch_id !== null`), bernilai `DATA_TIDAK_TERSEDIA` | `<= 1.00x` (`<= 0.50x` Sangat Sehat) |
| | `SOL-02` Struktur Utang Jangka Pendek & AP Aging | `25%` | Paritas rumus `IndexApAgingReportAction` pada `SupplierBill`: rasio liabilitas lancar terhadap total liabilitas & persentase AP lewat jatuh tempo | Overdue AP `< 10.00%` |
| | `SOL-03` Kesehatan & Rasio Nilai Buku Aset Tetap | `20%` | Paritas rumus `IndexBookValueDepreciationReportAction` pada `Asset`: `Nilai Buku Bersih ÷ Nilai Perolehan Bruto × 100` | `>= 40.00%` (aset produktif belum aus total) |
| | `SOL-04` Rasio Penutupan Kewajiban Operasional (*DSCR Proxy*) | `25%` | `(Laba Operasional + Beban Penyusutan [53000]) ÷ Kewajiban Jatuh Tempo Periode` | `>= 1.50x` |
| **D5. SDM & Produktivitas** (`15%`) | `SDM-01` Rasio Beban Gaji terhadap Omzet | `35%` | Total biaya tenaga kerja (`PayrollRun` posted / akun `52100..52130`) ÷ Pendapatan Bersih × 100 | `<= 25.00%` |
| | `SDM-02` Pendapatan per Karyawan Aktif | `35%` | `Pendapatan Bersih Periode ÷ Jumlah Employee Aktif` (`/home/ubuntu/erp/app/Models/Employee.php`) dibandingkan periode sebelumnya | Tren stabil / naik |
| | `SDM-03` Disiplin Kehadiran & Efisiensi Lembur | `30%` | Rasio kehadiran `AttendanceRecord` & proporsi biaya/jam `OvertimeRequest` terhadap gaji pokok pada `PayrollRun` | Kehadiran `>= 95%` & lembur `<= 15%` |
| **D6. Kepatuhan & Tata Kelola** (`15%`) | `PAT-01` Kepatuhan Pajak (CoreTax) & Ketepatan Kewajiban | `35%` | `TaxReconciliationReportAction` (`/home/ubuntu/erp/app/Actions/Reports/TaxReconciliationReportAction.php`, termasuk `vat_output_digunggung` saat POS aktif), `TaxInvoice` `draft` melewati masa pajak, `WithholdingTaxSlip` belum disetor, & rasio `SupplierBill` dibayar tepat waktu | `0` dokumen pajak tertunggak & bayar tepat waktu `>= 95%` |
| | `PAT-02` Integritas Buku Besar & Disiplin `PeriodClosing` | `40%` | Selisih `TrialBalance = 0.00`, jumlah `JournalEntry` berstatus `draft` pada bulan lampau `= 0`, dan bulan `M-1` sudah ditutup di `PeriodClosing` | Balance penuh & `M-1` closed |
| | `PAT-03` Cakupan Rekonsiliasi Kas & Bank | `25%` | Persentase akun bank aktif yang memiliki `BankReconciliation` berstatus `'completed'` dengan selisih `0.00` pada periode analisis | `100%` akun bank terekonsiliasi |

### 4.2 Arsitektur *Two-Stage Engine* (Deterministik BCMath + AI On-Premise Opsional Zero-PII)

```mermaid
flowchart LR
    REQ["POST /api/business-health-checks<br/>(company_id, branch_id?, period)"] --> S1["Stage 1: Deterministic Engine<br/>(BCMath, <500ms, 100% Offline-Ready)"]
    S1 --> NORM["Redistribusi Bobot Indikator N/A<br/>+ Skor 0-100 + Rule-Based Alerts"]
    NORM --> CHECK{"AI Enrichment Diminta<br/>& Assistant Aktif?"}
    CHECK -- Tidak --> SAVE["Simpan Snapshot business_health_checks<br/>(narrative_source = deterministic)"]
    CHECK -- Ya --> S2["Stage 2: On-Premise AI Enricher<br/>(LlmClient + AssistantUrlGuard, Zero PII)"]
    S2 -- Sukses <=15d --> SAVE_AI["Simpan Snapshot<br/>(narrative_source = ai_enriched)"]
    S2 -- Timeout / Error / Schema Invalid --> FALLBACK["Graceful Fallback ke Narasi Stage 1<br/>(narrative_source = deterministic_fallback)"]
```

1. **Stage 1 — 100% Deterministik (BCMath Murni, Sinkron, Tanpa Ketergantungan LLM):**
   - Menghitung nilai numerik tiap indikator (`SANGAT_SEHAT = 100.00`, `SEHAT = 80.00`, `PERLU_PERHATIAN = 55.00`, `WASPADA = 40.00`, `KRITIS = 20.00`).
   - **Penanganan Modul Tidak Terpakai (`DATA_TIDAK_TERSEDIA`) yang Adil:** Berbeda dari perusahaan manufaktur/ritel, perusahaan jasa murni mungkin tidak memiliki persediaan (`EFI-01`, `EFI-04`, `EFI-05` bernilai `DATA_TIDAK_TERSEDIA`). Mesin mendistribusikan ulang bobot secara proporsional ke indikator aktif dalam dimensi yang sama (atau mengecualikan dimensi dari pembagi rata-rata tertimbang bila `< 50%` indikator dimensi tersebut memiliki data) sambil mencatat `data_completeness_pct`, sehingga perusahaan jasa tidak dihukum skor palsu.
   - Menghasilkan `overall_score` (`0.00`–`100.00`), `health_grade` (`very_healthy` `>=80`, `healthy` `70–79.99`, `fair` `60–69.99`, `watch` `40–59.99`, `critical` `<40`), tren delta dibanding snapshot sebelumnya (`vs_previous_score`), serta `executive_summary` dan `priority_recommendations` berbasis aturan deterministik terlokalisasi (`id`/`en`).
   - **Tidak ada batasan kuota token bulanan** (membuang pembatasan `BusinessHealthCheckType` `2 Premium / 10 Reguler` dan teks upsell `"Upgrade ke Premium..."` pada berkas referensi).

2. **Stage 2 — Narasi Eksekutif AI On-Premise Opsional (Zero-PII & Anti-*Prompt Injection*):**
   - Memakai infrastruktur LLM yang sudah ada: `AssistantRuntimeConfig` (`/home/ubuntu/erp/app/Services/Assistant/AssistantRuntimeConfig.php`), `LlmClient` (`/home/ubuntu/erp/app/Services/Assistant/Llm/LlmClient.php`), dan penjaga SSRF `AssistantUrlGuard` (`/home/ubuntu/erp/app/Services/Assistant/Llm/AssistantUrlGuard.php`).
   - **Kontrak Privasi Zero-PII (UU PDP) & Anti-*Prompt Injection*:** Prompt ke `LlmClient` **hanya** mengirim vektor agregat numerik terstruktur (kode indikator tetap, rasio `%`/`x`/`hari` berformat BCMath, skor `0–100`, delta periode ISO, dan enum `industry_benchmark_profile`). Nama pelanggan, pemasok, pegawai, nomor faktur, nomor rekening, dan NPWP **tidak pernah dimuat** ke payload prompt, dan **field teks bebas masukan pengguna — khususnya `BusinessHealthCheck::$title` — dilarang keras disisipkan ke dalam prompt `LlmClient`** untuk menutup penuh celah *prompt injection*.
   - **Graceful Fallback:** Panggilan dibatasi timeout ketat (`15 detik`) dan divalidasi terhadap skema JSON output (`executive_summary`, `positive_highlights[]`, `warning_highlights[]`, `priority_recommendations[]`). Bila server LLM lokal/BYO sedang mati, lambat, atau mengembalikan JSON cacat, sistem otomatis mempertahankan narasi deterministik Stage 1 dengan penanda `narrative_source = 'deterministic_fallback'` tanpa menggagalkan pembuatan laporan.

### 4.3 Skema Tabel `business_health_checks`, Integrasi Tool Asisten AI, UI `shadcn-ui` & Ekspor PDF Direksi

#### A. Tabel `business_health_checks` `[BARU]`
| Kolom | Tipe MariaDB | Constraint & Keterangan |
|---|---|---|
| `id` | `BIGINT UNSIGNED` | PK, Auto Increment |
| `ulid` | `CHAR(26)` | `NOT NULL`, `UNIQUE` (`HasPublicUlid` — kunci route `/api/business-health-checks/{businessHealthCheck}`) |
| `company_id` | `BIGINT UNSIGNED` | `NOT NULL`, FK → `companies.id` (`RESTRICT`) |
| `branch_id` | `BIGINT UNSIGNED NULL` | FK → `branches.id` (`RESTRICT`); `NULL` = laporan konsolidasi tingkat perusahaan (hanya diizinkan bagi pengguna dengan cakupan seluruh cabang perusahaan!) |
| `fiscal_year_id` | `BIGINT UNSIGNED` | `NOT NULL`, FK → `fiscal_years.id` |
| `title` | `VARCHAR(150)` | `NOT NULL` (mis. `"Diagnosis Kesehatan Bisnis — Kuartal I 2026"`) |
| `period_start` / `period_end` | `DATE` | `NOT NULL` |
| `comparison_start` / `comparison_end` | `DATE NULL` | Periode pembanding otomatis (periode setara sebelumnya) |
| `overall_score` | `DECIMAL(5,2)` | `NOT NULL` (`0.00` – `100.00`) |
| `previous_overall_score` | `DECIMAL(5,2) NULL` | Skor snapshot sebanding sebelumnya |
| `health_grade` | `VARCHAR(32)` | `NOT NULL` (`very_healthy`, `healthy`, `fair`, `watch`, `critical`) |
| `data_completeness_pct` | `DECIMAL(5,2)` | `NOT NULL` |
| `narrative_source` | `VARCHAR(32)` | `NOT NULL` (`deterministic`, `ai_enriched`, `deterministic_fallback`) |
| `llm_model_used` | `VARCHAR(128) NULL` | Nama model LLM bila `ai_enriched` |
| `executive_summary` | `JSON` | `NOT NULL` (`narrative`, `positive_highlights[]`, `warning_highlights[]`) |
| `dimensions_payload` | `JSON` | `NOT NULL` (6 dimensi beserta skor `0–100`, bobot efektif, narasi, dan rincian 24 indikator) |
| `priority_recommendations` | `JSON` | `NOT NULL` (`priority_level`: `high\|medium\|low`, `dimension_key`, `indicator_code`, `title`, `action_detail`, `target_benchmark`) |
| `industry_benchmark_profile` | `VARCHAR(40)` | `NOT NULL DEFAULT 'general_trading'` (`general_trading`, `professional_services`, `manufacturing`, `retail`) — pengganti bersih `konteks_pasar` berbasis profil tolok ukur data-driven |
| `generated_by` | `BIGINT UNSIGNED` | `NOT NULL`, FK → `users.id` |
| `generated_at` | `DATETIME` | `NOT NULL` |
| `created_at` / `updated_at` | `TIMESTAMP` | Index `(company_id, branch_id, period_end)` |

#### B. Tool Baru Asisten AI di `/home/ubuntu/erp/app/Providers/AssistantServiceProvider.php`
- Menambahkan `App\Services\Assistant\Tools\BusinessHealthSummaryTool::class` `[BARU]` ke konstanta `AssistantServiceProvider::F1_TOOLS` (menaikkan jumlah tool aktif dari `24` menjadi `25`).
- Mewarisi `AbstractAssistantTool` (`/home/ubuntu/erp/app/Services/Assistant/Tools/AbstractAssistantTool.php`) dan memakai trait `ResolvesAssistantBranchScope` (`/home/ubuntu/erp/app/Services/Assistant/Tools/Concerns/ResolvesAssistantBranchScope.php`), memeriksa izin `business_health_check.view`, memanggil `BranchScopeResolver::resolve($user, $requestedBranchId, strict: true, companyId: $companyId)`, serta **menolak `403` permintaan `branch_id === null` apabila `$branchResolver->userCanViewAllBranches($user)` bernilai `false`** (mencegah kebocoran lintas-perusahaan dan lintas-cabang sebagaimana diuji pada `tests/Feature/Security/`).

#### C. UI Dashboard `shadcn-ui` & Ekspor PDF Direksi Berlogo Dinamis (Hardened SVG/WebP)
- **Frontend:** `resources/js/pages/reports/business-health-check/index.tsx` `[BARU]` dan `resources/js/pages/reports/business-health-check/show.tsx` `[BARU]` menggunakan komponen `Card`, `Badge`, `Progress`, `Tabs`, `Select`, `Table`, `Alert`, dan `Dialog` dari `/home/ubuntu/erp/resources/js/components/ui/*`. Menu baru di bawah grup Laporan memakai ikon Lucide `HeartPulse` yang didaftarkan pada `/home/ubuntu/erp/database/seeders/MenuSeeder.php` dan `/home/ubuntu/erp/resources/js/lib/icon-map.ts`.
- **Mesin PDF Direksi (`ExportBusinessHealthCheckPdfAction` `[BARU]`):**
  - Pemeriksaan empiris pada `/home/ubuntu/erp/composer.json` dan `/home/ubuntu/erp/app/Support/SimpleTablePdf.php` menunjukkan ERP `v1.8.0` saat ini hanya memiliki penulis PDF tabel teks datar Helvetica (`SimpleTablePdf`) dan belum memasang pustaka layout HTML/SVG-ke-PDF.
  - Untuk menghasilkan dokumen kelas rapat direksi (sampul ringkasan eksekutif, kartu skor 6 dimensi, lencana status warna, tabel 24 indikator, dan matriks rekomendasi prioritas) secara **100% self-hosted tanpa Chromium headless**, ditambahkan paket PHP murni `dompdf/dompdf` (`^3.1`, lisensi LGPL-2.1) dengan pengerasan keamanan dan kompatibilitas media wajib:
    - Mengunci opsi Dompdf: `isRemoteEnabled => false`, `isPhpEnabled => false`, dan `chroot => base_path('public')` (**menutup 100% celah SSRF, LFI lintas direktori, dan eksekusi skrip di dalam template PDF**).
    - Nama perusahaan dibaca dinamis dari `$company->name ?: Setting::get('company_name', config('app.name'))`.
    - Logo perusahaan dibaca sebagai *byte stream* lokal dari disk penyimpanan (`$company->logo_path ?: Setting::get('company_logo_path')`) lalu disematkan sebagai *inline `data:image/...;base64,...` URI* di memori PHP dengan tiga lapisan pengaman format (mengingat `/home/ubuntu/erp/config/uploads.php` baris 107–120 mengizinkan `.svg` yang kerap terdeteksi `text/plain` oleh `finfo` serta `.webp` pada `company_entity_logo`):
      1. Berkas `.svg` yang telah lulus sanitasi sistem unggah dipaksa memakai header MIME `image/svg+xml` (bukan `text/plain` dari `finfo`) agar parser Dompdf me-rendernya sebagai vektor.
      2. Berkas `.webp` dikonversi ke byte PNG di memori melalui ekstensi GD (`imagecreatefromwebp()` → `imagepng()`) sebelum di-encode `base64` agar tidak memicu kegagalan dekoder gambar Dompdf.
      3. Seluruh pembacaan dan konversi gambar dibungkus blok `try / catch (\Throwable)` yang jatuh mulus (*graceful fallback*) ke monogram inisial perusahaan sehingga ekspor PDF **tidak pernah gagal dengan HTTP `500`**. `SimpleTablePdf` tetap dipertahankan tanpa perubahan untuk laporan tabel datar eksisting.

---

## 5. Inisiatif 3 (Prioritas #3 — Akselerasi Track `6C` `v2.0.0`, Disetujui Pemilik `2026-12-10`): Native ERP POS Backend (`/api/pos/v1`) + Fork Repositori Mandiri Klien White-Label ERP POS

> [!IMPORTANT]
> **Disetujui & Terkunci Pemilik (`2026-12-10`, Issue [#1192](https://github.com/gmedia/erp/issues/1192) — seluruh 6 Decision Gate telah ditetapkan pada §8.2):** Sesuai [v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md) §4 & §6, pembukaan terbatas *Non-Goal* POS Ritel (`Track 6C`) telah disetujui pemilik khusus untuk **kasir ritel cabang internal perusahaan pengguna ERP on-premise** (`/api/pos/v1`, tetap menolak POS standalone/SaaS publik), dengan tata letak klien berupa **Fork Repositori Terpisah Khusus Klien White-Label ERP POS (Opsi B)**. Pembukaan PR implementasi `T6C-POS` kini hanya menunggu prasyarat teknis DAG pada §7.1 (`T5A` Gelombang 1–3, `T5B-PG`, dan `T5D-PR3`).

### 5.1 Audit & Klasifikasi Lengkap `50` Endpoint API Unik (`67` Konstanta) pada `pos_api_path.dart`

Pemeriksaan terprogram atas `/home/ubuntu/bench/dokfin/dokpos-mobile-app/app/lib/shared/core/configs/pos_api_path.dart` menemukan tepat **`67` konstanta `static const String`** yang memetakan ke **`52` path unik**, terdiri atas **`50` path endpoint `/api/*` unik** dan **`2` path halaman web browser** (`/auth/login`, `/register`). Seluruh `50` path `/api/*` (+ `2` path web) diklasifikasikan tanpa sisa ke dalam tiga kelompok berikut:

#### Kelompok (A) — Endpoint Inti MVP ERP POS (`32` Path `/api/*` Unik + `1` Rute Web Login PKCE)
Seluruhnya dibangun native di ERP di bawah prefix berversi `/api/pos/v1/*` dan dipetakan oleh `PosEndpointResolver` di lapisan ACL klien Flutter:

| # | Path Sumber di `pos_api_path.dart` (Konstanta Dart) | Kontrak Target Native ERP (`/api/pos/v1/...`) | Peran & Sumber Kebenaran di ERP |
|---:|---|---|---|
| 1 | `/api/pos/auth/session` (`authSession`) | `POST /api/pos/v1/auth/session` | Registrasi tantangan OAuth2 PKCE (`S256`, `state`) ke `pos_auth_sessions` |
| 2 | `/api/pos/auth/exchange` (`authExchange`) | `POST /api/pos/v1/auth/exchange` | Penukaran `code` + `code_verifier` → token Sanctum ber-scope `pos:operate` terikat `pos_terminal_id` |
| 3 | `/api/pos/logout` (`logout`, `logoutAccount`) | `POST /api/pos/v1/auth/logout` | Pencabutan token Sanctum terminal (wajib otorisasi supervisor bila masih ada antrean belum sinkron) |
| 4 | `/api/pos/logout-session` (`logoutUser`) | `POST /api/pos/v1/auth/logout-cashier` | Keluar sesi operator kasir pada tablet bersama tanpa menghapus pengikatan perangkat `PosTerminal` |
| 5 | `/api/pos/profile` (`getProfile`) | `GET /api/pos/v1/profile` | Konteks kasir, `Company`, `Branch`, `Warehouse`, `PosTerminal`, & branding dinamis (`Setting::get('company_name')`, logo) |
| 6 | `/api/pos/cashiers` (`getCashiers`) | `GET /api/pos/v1/cashiers` | Daftar pengguna cabang berizin `pos.operate` untuk pergantian shift di perangkat bersama |
| 7 | `/api/pos/device-info` (`postDeviceInformation`) | `POST /api/pos/v1/device-info` | Pengikatan `device_identity_hash` & versi aplikasi ke baris `pos_terminals` |
| 8 | `/api/pos/app-version` (`getAppVersion`) | `GET /api/pos/v1/app-version` | Pemeriksaan versi minimum/terbaru dari `/home/ubuntu/erp/app/Models/MobileAppRelease.php` |
| 9 | `/api/pos/cashier-cash-transactions` (`postCashierCash`, `getCashierCash`, `updateCashierCash`) | `GET\|POST\|PATCH /api/pos/v1/shifts` & `/api/pos/v1/cash-movements` | Pembukaan `PosShift`, mutasi kas laci (`cash_in`, `cash_drop`, `petty_expense`), dan penutupan shift (Z-Report) |
| 10 | `/api/pos/product` (`productList`) | `GET /api/pos/v1/products` | Katalog `Product` aktif cabang, barcode, satuan `Unit`, harga `ProductPrice` V2, stok tersedia di `warehouse_id` terminal, `tracking_mode` (`none`/`lot`/`serial`), & tarif `TaxRule` efektif |
| 11 | `/api/pos/categories/products/selected` (`getProductCategories`) | `GET /api/pos/v1/product-categories` | Daftar `ProductCategory` aktif pada perusahaan |
| 12 | `/api/pos/additional/active` (`getAdditionalCostsByType`) | `GET /api/pos/v1/charges-and-taxes` | Baca-saja: aturan pajak PPN efektif (`TaxRuleLookupService`) & aturan pembulatan kas `PosTerminal` |
| 13 | `/api/pos/transaction-additional` (`getTransactionAdditionalCosts`) | `GET /api/pos/v1/orders/applicable-charges` | Baca-saja: komponen pajak/biaya yang berlaku pada keranjang aktif |
| 14 | `/api/pos/payment-methods/selected` (`getSelectedPaymentMethods`) | `GET /api/pos/v1/payment-methods` | Metode bayar yang diaktifkan Finance Admin pada `PosTerminal` (Tunai, QRIS Dinamis via `PaymentGatewayManager`, QRIS Statis, EDC Kartu) |
| 15 | `/api/pos/setting/payment-proof` (`getPaymentProofSetting`, `updatePaymentProofSetting`) | `GET /api/pos/v1/settings/payment-proof` | Baca kebijakan wajib foto struk EDC/transfer statis dari `PosTerminal` (`PUT` ditolak `403` bagi kasir) |
| 16 | `/api/pos/transaction` (`postOpenBill`) | `POST /api/pos/v1/orders` | Simpan pesanan baru / *open bill* saat online (idempoten atas `client_idempotency_key`) |
| 17 | `/api/pos/transaction-sync` (`postSyncOrder`) | `POST /api/pos/v1/orders/sync` | Sinkronisasi batch transaksi lunas dari antrean offline Drift (*Sync-Never-Drops-Revenue* + *Deferred Proof Upload* `proof_status = 'pending_upload'`) |
| 18 | `/api/pos/transaction-pending-sync` (`syncOpenBill`) | `POST /api/pos/v1/orders/open-bills/sync` | Sinkronisasi batch *open bill* yang dibuat/diubah saat offline |
| 19 | `/api/pos/transaction/history/pending` (`getDetailOpenBill`) | `GET /api/pos/v1/orders/open-bills` | Daftar dan rincian *open bill* aktif pada cabang/terminal |
| 20 | `/api/pos/transaction-pending/update` (`updateOpenBill`) | `PATCH /api/pos/v1/orders/{posOrder}` | Pembaruan baris *open bill* (kunci route `ulid`) |
| 21 | `/api/pos/transaction/payment-confirmation` (`postPaymentConfirmation`) | `POST /api/pos/v1/orders/{posOrder}/payments` & `POST /api/pos/v1/payments/{posPayment}/proof` | Pelunasan pesanan (tunai/QRIS/split) serta endpoint susulan unggah bukti bayar offline (`UploadTokenRule('pos_payment_proof')` + `PromoteChunkedUploadAction`) |
| 22 | `/api/pos/transaction/status` (`getTransactionStatus`) | `GET /api/pos/v1/orders/{posOrder}/payment-status` | Status pelunasan `PaymentIntent` QRIS dinamis |
| 23 | `/api/pos/transaction/history` (`postTransaction`, `postDetailTransaction`) | `GET /api/pos/v1/orders` & `GET /api/pos/v1/orders/{posOrder}` | Daftar riwayat berfilter & detail pesanan ber-ULID pada cabang terminal |
| 24 | `/api/pos/invoice` (`getReciept`) | `GET /api/pos/v1/orders/{posOrder}/receipt` | Payload cetak struk ESC/POS (header dinamis perusahaan/cabang, rincian DPP/PPN, nomor struk / referensi `TaxInvoice` B2B) |
| 25 | `/api/pos/sales_report/v2` (`getSalesReport`) | `GET /api/pos/v1/shifts/{posShift}/summary` | Ringkasan penjualan per metode bayar, kas diharapkan, pajak, dan retur (X-Report / Z-Report) |
| 26 | `/api/pos/transaction/cancel/reason` (`getCancelTransactionReasons`) | `GET /api/pos/v1/reasons/cancel` | Master alasan pembatalan/void data-driven per perusahaan |
| 27 | `/api/pos/transaction/cancel` (`postCancelTransaction`) | `POST /api/pos/v1/orders/{posOrder}/cancel` | Pembatalan *open bill* atau void pesanan (void pesanan selesai wajib PIN/token SoD supervisor!) |
| 28 | `/api/pos/transaction/refund/reason` (`getRefundReasons`) | `GET /api/pos/v1/reasons/refund` | Master alasan retur/refund per perusahaan |
| 29 | `/api/pos/transaction/refund/cash` (`postTransactionRefundCash`, `getTransactionRefundCash`) | `GET\|POST /api/pos/v1/orders/{posOrder}/refunds` (`mode=cash`) | Pengembalian dana ke `pos_refunds` dengan otorisasi SoD supervisor (`approved_by_user_id !== created_by`) + jurnal balik penjualan/PPN |
| 30 | `/api/pos/transaction/refund/product` (`postTransactionRefundProduct`, `getTransactionRefundProduct`) | `GET\|POST /api/pos/v1/orders/{posOrder}/refunds` (`mode=product_return`) | Retur barang fisik ke `pos_refunds` & `pos_refund_items` kembali ke `warehouse_id` toko (`/home/ubuntu/erp/app/Services/StockPostingService.php` + `AllocateStockLotsService` `movement_type = 'pos_return'`) + SoD supervisor |
| 31 | `/api/pos/settings/invoice` (`getReceiptSetting`, `saveReceiptSetting`) | `GET /api/pos/v1/settings/receipt` | Baca pengaturan header/footer cetak struk `PosTerminal` (mutasi hanya oleh admin di ERP Web) |
| 32 | `/api/pos/settings/pos-invoice-component` (`getReceiptComponents`) | `GET /api/pos/v1/settings/receipt-components` | Konfigurasi visibilitas elemen struk per `PosTerminal` |
| *Web-1* | `/auth/login` (`webLogin`) | `GET /login?pos_auth_id={uuid}&state={state}` | Halaman login web ERP eksisting (Fortify + 2FA + SSO) dengan proteksi anti-auto-redirect pada sesi aktif tablet bersama + redirect tervalidasi ke `posclient://auth/callback` (mobile) atau `http://127.0.0.1:{ephemeral_port}/auth/callback` (desktop RFC 8252) |

#### Kelompok (B) — Endpoint Fase Lanjutan (`7` Path `/api/*` Unik)
Dijadwalkan pada fase pengayaan POS setelah MVP ritel beroperasi stabil (layar kedua pelanggan LAN WebSocket `customer_display`, metode ambil pesanan, dan peringatan stok rak):

| # | Path Sumber di `pos_api_path.dart` (Konstanta Dart) | Kontrak Target Lanjutan ERP (`/api/pos/v1/...`) | Catatan Fungsional |
|---:|---|---|---|
| 33 | `/api/pos/display-pin` (`getDisplayPin`, `postDisplayPin`, `updateDisplayPin`) | `GET\|POST\|PUT /api/pos/v1/customer-display/pin` | Penyimpanan hash PIN 6-digit per `PosTerminal` untuk pairing layar kedua pelanggan via WebSocket lokal |
| 34 | `/api/pos/display-pin/verify` (`verifyDisplayPin`) | `POST /api/pos/v1/customer-display/verify` | Verifikasi PIN saat tablet layar kedua terhubung ke IP lokal kasir |
| 35 | `/api/pos/product-notification` (`notifyAdmin`) | `POST /api/pos/v1/stock-alerts` | Peringatan cepat kasir ke supervisor gudang cabang saat stok fisik rak menipis (terintegrasi `WarehouseReorderPoint`) |
| 36 | `/api/pos/setting/pickup-methods/status` (`getPickupMethodsStatus`) | `GET /api/pos/v1/pickup-methods` | Daftar tipe layanan pesanan (*walk-in*, *pickup*, *branch delivery*) |
| 37 | `/api/pos/setting/pickup-methods/status/active` (`togglePickupMethodsActive`) | `PATCH /api/pos/v1/pickup-methods/active` | Dibatasi izin `pos.terminal.manage` (supervisor cabang) |
| 38 | `/api/pos/setting/pickup-methods/status/update` (`updatePickupMethodStatus`) | `PATCH /api/pos/v1/pickup-methods` | Dibatasi izin `pos.terminal.manage` |
| 39 | `/api/pos/notification` (`getNotificationList`, `updateNotificationStatus`) | `GET\|PATCH /api/pos/v1/notifications` | Umpan notifikasi terminal kasir (QRIS lunas, persetujuan void/selisih kas dari supervisor) |

#### Kelompok (C) — Endpoint Spesifik UMKM yang Dihapus Fisik Secara Permanen pada Repo Fork Klien White-Label ERP POS (`11` Path `/api/*` Unik + `1` Rute Web `/register`)
Di lingkungan ERP *mid-market*, kasir toko **tidak boleh** mengubah tarif PPN, memodifikasi master kategori, mengganti logo perusahaan, atau mendaftarkan akun sendiri. Berkat keputusan pemilik memilih **Opsi B (Fork Repositori Terpisah Khusus Klien White-Label ERP POS)**, ke-11 konstanta endpoint jaringan UMKM berikut beserta rute `/register` dan alur UI terkait **dihapus fisik secara permanen** dari basis kode repo fork (bukan sekadar disembunyikan di balik flag build flavor):

| # | Path Sumber di `pos_api_path.dart` (Konstanta Dart) | Keputusan pada Repo Fork Klien ERP POS (Opsi B) | Alasan Tata Kelola Enterprise & Rule 0 |
|---:|---|---|---|
| 40 | `/api/pos/check-status/profile` (`checkStatusProfile`) | **Dihapus fisik permanen** (kesiapan terminal dibaca langsung dari `GET /api/pos/v1/profile`) | Wizard kelengkapan profil UMKM tidak relevan; `Company`, `Branch`, `Warehouse`, dan COA sudah dikonfigurasi di ERP Web. |
| 41 | `/api/pos/categories/products/select/update` (`updateSelectedCategory`) | **Dihapus fisik permanen** (endpoint & layar pilih-kategori UMKM dihapus) | Pemilihan kategori produk dikelola terpusat pada master `Product` / `ProductCategory` di ERP Web. |
| 42 | `/api/pos/additional` (`getAdditionalCosts`, `post*`, `delete*`, `put*`) | **Dihapus fisik permanen (SoD Pajak)** | Kasir dilarang membuat/mengedit/menghapus komponen PPN atau biaya; tarif pajak wajib tunduk pada `TaxRule` bergerbang konsultan pajak U6. |
| 43 | `/api/dokfin-pos/additional` (`getAllAdditionalCosts`) | **Dihapus fisik permanen (Rule 0 & SoD Pajak)** | Mengandung nama brand hardcoded pada URL dan melewati tata kelola `TaxRule` ERP (pelanggaran Rule 0). |
| 44 | `/api/pos/additional/status` (`updateAdditionalCostsStatus`) | **Dihapus fisik permanen (SoD Pajak)** | Mencegah kasir mematikan pemungutan PPN secara sepihak di tablet toko. |
| 45 | `/api/pos/additional/handle-active` (`updateAllAditionalCostsStatus`) | **Dihapus fisik permanen (SoD Pajak)** | Idem dengan #44. |
| 46 | `/api/pos/payment-methods/templates` (`getPaymentMethods`) | **Dihapus fisik permanen** | Pemetaan metode bayar ke akun GL kliring/laci kas ditetapkan Finance Admin pada master `PosTerminal` di ERP Web. |
| 47 | `/api/pos/notification/enable-all` (`postActivateAllNotifications`) | **Dihapus fisik permanen** | Kebijakan notifikasi diatur terpusat oleh sistem izin ERP. |
| 48 | `/api/pos/notification/material-report` (`adminMaterialReport`) | **Dihapus fisik permanen** | Spesifik modul bahan mentah sederhana UMKM (`PosMaterial`); ERP memakai `BillOfMaterial`, `StockMovement`, dan `WarehouseReorderPoint`. |
| 49 | `/api/pos/settings/invoice/logo` (`uploadReceiptLogo`) | **Dihapus fisik permanen (Rule 0 & Rule 9)** | Dilarang mengunggah logo multipart dari tablet kasir; logo struk diwarisi otomatis dari `Company::$logo_path` / `Setting::get('company_logo_path')` yang diunggah admin lewat chunked upload ERP. |
| 50 | `/api/pos/setting/pos-introduction` (`updateIntroduction`) | **Dihapus fisik permanen** (flag pengenalan lokal cukup disimpan di `SharedPreferences` bila diperlukan) | Flag selesainya layar pengenalan onboarding UMKM tidak perlu memutasi server ERP. |
| *Web-2* | `/register` (`webRegister`) | **Dihapus fisik permanen** (rute & tombol Daftar dihapus dari repo fork) | ERP on-premise tidak mengizinkan *self-registration* publik; akun kasir dibuat melalui modul `User` & `Employee` ber-RBAC. |

*(Verifikasi kelengkapan: `32` Kelompok A + `7` Kelompok B + `11` Kelompok C = **`50` path `/api/*` unik**, ditambah `2` path web = **`52` path unik / `67` konstanta** pada `pos_api_path.dart`).*

### 5.2 Desain Fork Repositori Mandiri Klien *White-Label* ERP POS (Opsi B — Keputusan Pemilik) & *Anti-Corruption Layer (ACL)*

Pemilik menetapkan **Opsi B (`2026-12-10`, Issue [#1192](https://github.com/gmedia/erp/issues/1192)): Fork Repositori Terpisah Khusus Klien *White-Label* ERP POS** (menggantikan pendekatan *dual build flavor* di satu repositori bersama produk UMKM). Repositori sumber produk UMKM tetap tidak tersentuh, sementara klien on-premise ERP memperoleh repositori kasir mandiri yang bersih 100% dari jejak merek lama:

1. **Keuntungan Arsitektural Fork Repositori Mandiri (Opsi B) & Bootstrap Branding Dinamis (Rule 0):**
   - **Isolasi Siklus Rilis 100%:** Perubahan skema/fitur produk SaaS UMKM tidak pernah memengaruhi kontrak `/api/pos/v1` pelanggan ERP on-premise, dan sebaliknya pengayaan enterprise ERP (PKCE desktop RFC 8252, input B2B NPWP/NITKU, *deferred proof upload*) tidak membebani siklus regresi produk UMKM.
   - **Penghapusan Fisik Permanen Kode UMKM & Merek Lama:** Ke-11 endpoint spesifik UMKM pada Kelompok (C), rute `/register`, skema URL hardcoded `dokpos://` (pada `/home/ubuntu/bench/dokfin/dokpos-mobile-app/docs/browser-login-backend-contract.md` baris 38, manifes mobile, & Windows registry `main.cpp`), serta seluruh aset logo/teks merek lama **dihapus fisik secara permanen** di repo fork (bukan sekadar disembunyikan di balik flag build flavor), sehingga `rg -i 'dokfin|dokpos|gmedia'` pada seluruh repositori fork wajib bernilai `0` hasil.
   - **Entrypoint Tunggal Bersih, ACL, & Bootstrap Branding Dinamis:** Entrypoint utama repo fork (`lib/main.dart` dan `lib/main_desktop.dart`) didedikasikan penuh untuk ERP POS dengan parameter build `--dart-define`: `POS_API_BASE_URL=https://erp.perusahaan.contoh`, `POS_URL_SCHEME=posclient`, serta identitas paket/ikon per perusahaan selaras pola `/home/ubuntu/erp/docs/mobile-multi-company-build.md`. Klien tetap menggunakan lapisan *Anti-Corruption Layer (ACL)* (`PosEndpointResolver` & `PosOrderAclMapper`) untuk memetakan penyimpanan lokal Drift ke kontrak `/api/pos/v1`, serta memanggil `GET /api/pos/v1/bootstrap` (membungkus logika `AuthController::appConfig()` pada `/home/ubuntu/erp/app/Http/Controllers/Api/AuthController.php` baris 108–121) sebelum login untuk memuat `companyName`, `companyLogoUrl`, dan `themePreset` secara dinamis tanpa logo/URL korporat tertanam di bundel.

2. **Adaptasi Autentikasi PKCE (RFC 8252 Loopback & Proteksi Tablet Bersama) + Isolasi Keras Scope Token Sanctum (`RejectRestrictedTokenOnGeneralApi` & `EnsurePosTerminalContext`):**
   - Mempertahankan protokol OAuth 2.0 PKCE (`S256`) dari `/home/ubuntu/bench/dokfin/dokpos-mobile-app/docs/browser-login-backend-contract.md` (verifikasi `hash('sha256', $verifier, true)` base64url tanpa padding dengan `hash_equals()`, serta klaim satu-kali atomik `UPDATE pos_auth_sessions SET claimed_at = NOW() WHERE auth_id = ? AND claimed_at IS NULL`).
   - **Allowlist Ketat `redirect_uri` Mobile & Loopback Desktop (RFC 8252):** Kolom `pos_auth_sessions.redirect_uri` divalidasi ketat terhadap allowlist dua pola resmi: `posclient://auth/callback` (skema kustom Android/iOS) dan `http://127.0.0.1:{ephemeral_port}/auth/callback` sesuai standar **RFC 8252 §7.3** untuk klien desktop Windows/macOS (`POS-CLIENT-W2`), sehingga rilis desktop tidak bergantung pada registrasi custom URI scheme OS yang rentan dibajak proses lokal lain.
   - **Proteksi Sesi Browser Aktif pada Tablet Kasir Bersama:** Pada `GET /login?pos_auth_id={uuid}&state={state}`, sistem **melarang keras auto-redirect diam-diam** meskipun browser sistem pada tablet toko sedang menyimpan cookie sesi login aktif (mis. milik supervisor atau kasir shift pagi). Pengguna wajib melewati layar konfirmasi eksplisit dengan **re-verifikasi PIN/password** akun aktif tersebut, atau menekan tombol *"Masuk dengan Akun Kasir Lain"* yang mereset sesi web sebelum menerbitkan kode otorisasi terminal.
   - **Pembatasan Keras Scope Token Sanctum `pos:operate` (`RejectRestrictedTokenOnGeneralApi` `[BARU]`):**
     - Menambahkan migrasi aditif kolom nullable `pos_terminal_id BIGINT UNSIGNED NULL` (FK → `pos_terminals.id` `ON DELETE CASCADE`) pada tabel `personal_access_tokens` (`/home/ubuntu/erp/database/migrations/2026_03_06_044031_create_personal_access_tokens_table.php`). Saat `POST /api/pos/v1/auth/exchange` berhasil, server menerbitkan token Sanctum dengan abilities terbatas `['pos:operate']` dan mengisi `pos_terminal_id`.
     - Memasang middleware `App\Http\Middleware\RejectRestrictedTokenOnGeneralApi` `[BARU]` pada grup induk `Route::middleware('auth:sanctum')` di `/home/ubuntu/erp/routes/api.php` (baris 39): setiap token Sanctum yang memiliki `pos_terminal_id !== null` atau abilities terbatas `pos:operate` **wajib ditolak dengan `403 pos.token_scope_restricted`** pada seluruh endpoint `/api/*` umum (termasuk jurnal, HR/payroll, pengaturan, manajemen user), **kecuali**:
       1. Grup `/api/pos/v1/*`, dan
       2. Endpoint chunked upload `/api/uploads*` (`/home/ubuntu/erp/routes/api/uploads.php`), yang divalidasi ketat hanya mengizinkan `purpose === 'pos_payment_proof'` (baik pada inisialisasi `POST /api/uploads` maupun saat mengakses `{upload}` milik pengguna tersebut).
   - Middleware `EnsurePosTerminalContext` `[BARU]` pada seluruh route `/api/pos/v1/*` mengunci `company_id`, `branch_id`, dan `warehouse_id` langsung dari record `PosTerminal` di DB — parameter `branch_id`/`warehouse_id` kiriman klien selalu diabaikan untuk menutup celah IDOR lintas cabang/gudang.

3. **Protokol Sinkronisasi Bukti Bayar Offline 2-Fase (*Deferred Proof Upload*):**
   - Saat internet toko terputus, kasir tetap dapat memotret struk EDC/transfer statis dan menyimpannya secara lokal di perangkat bersama transaksi offline.
   - Ketika koneksi pulih, worker sinkronisasi mencoba mengunggah foto terlebih dahulu melalui chunked upload `/api/uploads` (`purpose = 'pos_payment_proof'`). Bila server mengembalikan `422` pada token unggah lama karena terjadi pergantian akun kasir antar-shift (`ChunkedUploadController::ownedUpload()` di `/home/ubuntu/erp/app/Http/Controllers/Api/ChunkedUploadController.php` baris 72–78 memeriksa kepemilikan `user_id`), worker otomatis me-reset sesi unggah lokal dan menginisialisasi unggahan baru di bawah token kasir aktif.
   - Bila unggahan foto gagal atau *timeout* akibat jaringan seluler toko tidak stabil, pengiriman transaksi **`POST /api/pos/v1/orders/sync` tetap diproses dan sukses `HTTP 200 OK`** dengan `pos_payments.proof_status = 'pending_upload'` (`proof_upload_path = null`), sehingga omzet dan jurnal kas tidak pernah tertahan oleh berkas gambar berukuran besar. Worker kemudian menyusulkan foto secara asinkron ke endpoint `POST /api/pos/v1/payments/{posPayment}/proof` (`UploadTokenRule('pos_payment_proof')` + `PromoteChunkedUploadAction`), yang mengubah `proof_status` menjadi `'uploaded'`.

4. **Perbaikan Wajib 3 Utang Teknis Klien Flutter di Repo Fork (`POS-CLIENT-W1`):**
   - **Utang #1 — String Status Bahasa Indonesia Hardcoded di `/home/ubuntu/bench/dokfin/dokpos-mobile-app/app/lib/features/transaction/data/datasources/local/helpers/transaction_database_helper.dart` (786 LOC):** Berkas tersebut menyimpan dan memfilter status transaksi memakai literal `'selesai'`, `'belum dibayar'`, `'dibatalkan'` pada 6 pasang kueri Drift yang terduplikasi. Di lapisan ACL (`PosOrderAclMapper`), kontrak `/api/pos/v1` ERP memakai enum bahasa Inggris kanonis (`completed`, `open_bill`, `cancelled`, `voided`, `refunded`); mapper menormalisasi status di satu titik batas penyimpanan dan ke-6 pasang kueri filter/hitung dikonsolidasikan ke satu predikat Drift terparameter.
   - **Utang #2 — `getPendingCount()` Tanpa Filter Pengguna & Terminal di `/home/ubuntu/bench/dokfin/dokpos-mobile-app/app/lib/features/order/data/datasources/helper/pending_transaction_database_helper.dart` (baris 88–93):** Saat ini `getPendingCount()` memanggil `select(pendingTransactionTable).get()` tanpa `where((t) => t.userId.equals(_userId))` (berbeda dari `getAllPendingTransactions()` di baris 74) dan memuat seluruh baris ke memori Dart. Pada repo fork klien ERP POS, migrasi skema Drift `v9 → v10` menambahkan kolom `terminalId` + `companyId`, dan `getPendingCount()` ditulis ulang memakai agregat SQL `countAll()` berfilter `userId` + `terminalId` agar lencana antrean sinkronisasi pada tablet kasir bersama akurat dan terisolasi.
   - **Utang #3 — Disiplin `KeyedLock` Eksternal pada `open_bill` (`transaction_database_helper.dart` & `/home/ubuntu/bench/dokfin/dokpos-mobile-app/app/lib/features/order/data/datasources/helper/open_bill_database_helper.dart`):** Saat ini helper mengandalkan pemanggil luar untuk memegang `KeyedLock` saat `updateOpenBill`/`upsertOpenBill`, berisiko korupsi baris item anak ketika worker sinkronisasi latar belakang berpacu dengan edit kasir di layar. Akuisisi `KeyedLock(billRefId)` dipindahkan ke **dalam** metode transaksi database helper sehingga invarians eksklusivitas dijamin secara struktural.

### 5.3 Skema `10` Tabel POS Native di ERP (+ Kolom Aditif Token & Intent)

Seluruh entitas POS ber-route API memakai `HasPublicUlid`, `company_id`, `branch_id`, dan `client_idempotency_key` unik per perusahaan (total **`10` tabel POS baru** ditambah kolom FK aditif nullable `personal_access_tokens.pos_terminal_id` dan `payment_intents.pos_order_id`):

| Tabel Baru `[BARU]` | `HasPublicUlid` | Kolom Kunci & Constraint Utama |
|---|---|---|
| `pos_auth_sessions` | Tidak (internal handshake) | `id`, `auth_id` (`UUID UNIQUE`), `code_challenge` (`VARCHAR(128)`), `code_challenge_method` (`'S256'`), `state` (`VARCHAR(128)`), `redirect_uri` (`VARCHAR(255) NOT NULL` — allowlist `posclient://auth/callback` & loopback `http://127.0.0.1:{port}/auth/callback` RFC 8252), `code_hash` (`CHAR(64) NULL UNIQUE`), `user_id` (`FK NULL`), `pos_terminal_id` (`FK NULL`), `code_expires_at`, `claimed_at`, `expires_at` *(tidak pernah menyimpan `code_verifier`; dipangkas otomatis via `Prunable` / jadwal harian `/home/ubuntu/erp/routes/console.php` untuk baris kedaluwarsa `> 24 jam`)* |
| `pos_terminals` | **Ya** (`ulid`) | `id`, `ulid`, `company_id`, `branch_id`, `warehouse_id` (`FK warehouses.id`), `default_bin_id` (`BIGINT UNSIGNED NULL` — kompatibilitas opsional lokasi rak lantai jual toko saat Track `5C-1` WMS Bin/Rack/Zone tersedia), `code` (`UNIQUE (company_id, code)`), `name`, `device_identity_hash` (`NULL`, `UNIQUE (company_id, device_identity_hash)`), `cash_drawer_account_id` (`FK accounts.id`, default `11140`), `default_walkin_customer_id` (`FK customers.id`), `payment_gateway_config_id` (`FK NULL`), `require_payment_proof` (`BOOL`), `rounding_step` (`INT DEFAULT 0`), `receipt_header`, `receipt_footer`, `is_active` |
| `pos_shifts` | **Ya** (`ulid`) | `id`, `ulid`, `company_id`, `branch_id`, `warehouse_id`, `pos_terminal_id`, `shift_number`, `cashier_user_id` (`FK users.id`), `closed_by_user_id` (`FK NULL`), `approved_variance_by_user_id` (`FK NULL`), `opened_at`, `closed_at`, `opening_cash_amount` (`DECIMAL(18,2)`), `expected_cash_amount` (`DECIMAL(18,2)`), `counted_cash_amount` (`DECIMAL(18,2) NULL`), `cash_variance_amount` (`DECIMAL(18,2) DEFAULT 0.00`), `status` (`open`, `closing_review`, `closed`), `closing_journal_entry_id` (`FK NULL`), `client_idempotency_key` (`UNIQUE (company_id, client_idempotency_key)`) |
| `pos_orders` | **Ya** (`ulid`) | `id`, `ulid`, `company_id`, `branch_id`, `warehouse_id`, `pos_terminal_id`, `pos_shift_id`, `order_number` (`document_sequences`), `client_ref_id`, `client_idempotency_key` (`UNIQUE (company_id, client_idempotency_key)`), `cashier_user_id`, `customer_id`, `tax_treatment` (`digunggung` \| `standard_tax_invoice`), `counterparty_name`, `counterparty_npwp_16`, `counterparty_nik`, `counterparty_nitku_22`, `counterparty_address` (`TEXT NULL`), `transacted_at` (`DATETIME` aktual kasir), `effective_posting_date` (`DATE` sadar-`PeriodClosing`), `tax_period_year` (`SMALLINT UNSIGNED NOT NULL` dari `transacted_at`), `tax_period_month` (`TINYINT UNSIGNED NOT NULL` dari `transacted_at`), `tax_status` (`VARCHAR(32) NOT NULL DEFAULT 'ready'`: `ready`, `pending_closed_period_review`, `exported`, `amendment_draft`), `currency` (`'IDR'`), `subtotal`, `discount_amount`, `dpp_amount`, `tax_amount`, `rounding_amount`, `grand_total`, `paid_total`, `change_amount`, `cogs_total`, `status` (`open_bill`, `completed`, `late_period_review`, `cancelled`, `voided`, `refunded`), `stock_reconciliation_status` (`allocated`, `shortage_pending`, `reconciled`), `tax_invoice_id` (`FK NULL tax_invoices.id`), `coretax_export_batch_id` (`FK NULL coretax_export_batches.id`), `sales_journal_entry_id` (`FK NULL`), `cogs_journal_entry_id` (`FK NULL`), `voided_by_user_id` (`FK NULL`), `void_reason` |
| `pos_order_items` | Tidak (anak `pos_orders`) | `id`, `pos_order_id` (`FK`), `product_id` (`FK`), `unit_id` (`FK`), `quantity` (`DECIMAL(15,2)`), `allocated_quantity` (`DECIMAL(15,2)`), `shortage_quantity` (`DECIMAL(15,2) DEFAULT 0.00`), `unit_price` (`DECIMAL(18,2)`), `discount_amount` (`DECIMAL(18,2)`), `tax_rule_id` (`FK NULL tax_rules.id`), `dpp_multiplier_snapshot` (`DECIMAL(12,8) NULL` — identik 100% dengan `/home/ubuntu/erp/app/Models/TaxDocumentLine.php` `decimal:8` untuk `11/12 = 0.91666667`), `dpp_amount` (`DECIMAL(18,2)`), `tax_amount` (`DECIMAL(18,2)`), `line_total` (`DECIMAL(18,2)`), `unit_cost_snapshot` (`DECIMAL(18,2)`), `scanned_serial_numbers` (`JSON NULL`), `lot_reconciliation_status` (`not_applicable`, `allocated`, `pending_lot_assignment`, `resolved`) |
| `pos_payments` | **Ya** (`ulid`) | `id`, `ulid`, `company_id`, `branch_id`, `pos_order_id` (`FK`), `payment_method` (`cash`, `qris_dynamic`, `qris_static`, `card_edc`, `bank_transfer`), `amount` (`DECIMAL(18,2)`), `mdr_fee_amount` (`DECIMAL(18,2) DEFAULT 0.00`), `net_amount` (`DECIMAL(18,2)`), `target_account_id` (`FK accounts.id`), `payment_intent_id` (`FK NULL payment_intents.id`), `external_reference`, `proof_status` (`VARCHAR(24) NOT NULL DEFAULT 'not_required'`: `not_required`, `pending_upload`, `uploaded`), `proof_upload_path` (`VARCHAR(255) NULL` via `PromoteChunkedUploadAction`), `paid_at` |
| `pos_cash_movements` | **Ya** (`ulid`) | `id`, `ulid`, `company_id`, `branch_id`, `pos_shift_id` (`FK`), `movement_type` (`opening_float`, `cash_in`, `cash_drop`, `petty_expense`, `closing_transfer`), `amount` (`DECIMAL(18,2)`), `counter_account_id` (`FK accounts.id`), `reason`, `created_by` (`FK`), `approved_by` (`FK NULL` SoD), `journal_entry_id` (`FK NULL`), `client_idempotency_key` (`UNIQUE (company_id, client_idempotency_key)`) |
| `pos_stock_variances` | **Ya** (`ulid`) | `id`, `ulid`, `company_id`, `branch_id`, `warehouse_id`, `pos_order_id` (`FK`), `pos_order_item_id` (`FK`), `product_id` (`FK`), `tracking_mode`, `shortage_quantity` (`DECIMAL(15,2)`), `provisional_unit_cost` (`DECIMAL(18,2)`), `provisional_cogs_amount` (`DECIMAL(18,2)`), `status` (`pending_review`, `resolved_via_receipt`, `resolved_via_transfer`, `resolved_via_inbound_adjustment`, `resolved_via_stocktake`), `resolution_journal_entry_id` (`FK NULL`), `resolved_by` (`FK NULL`), `resolved_at`, `notes` |
| `pos_refunds` | **Ya** (`ulid`) | `id`, `ulid`, `company_id`, `branch_id`, `warehouse_id`, `pos_order_id` (`FK pos_orders.id`), `pos_shift_id` (`FK pos_shifts.id`), `refund_number` (`document_sequences`), `client_idempotency_key` (`UNIQUE (company_id, client_idempotency_key)`), `refund_mode` (`cash` \| `product_return`), `refunded_at` (`DATETIME`), `effective_posting_date` (`DATE`), `tax_period_year` (`SMALLINT UNSIGNED`), `tax_period_month` (`TINYINT UNSIGNED`), `dpp_amount` (`DECIMAL(18,2)`), `tax_amount` (`DECIMAL(18,2)`), `grand_total` (`DECIMAL(18,2)`), `coretax_export_batch_id` (`FK NULL coretax_export_batches.id`), `nota_retur_tax_invoice_id` (`FK NULL tax_invoices.id`), `journal_entry_id` (`FK NULL journal_entries.id`), `created_by` (`FK users.id`), `approved_by_user_id` (`FK users.id` — SoD wajib `!== created_by`), `reason` (`VARCHAR(255)`) |
| `pos_refund_items` | Tidak (anak `pos_refunds`) | `id`, `pos_refund_id` (`FK pos_refunds.id`), `pos_order_item_id` (`FK pos_order_items.id`), `product_id` (`FK products.id`), `quantity` (`DECIMAL(15,2)`), `dpp_amount` (`DECIMAL(18,2)`), `tax_amount` (`DECIMAL(18,2)`), `line_total` (`DECIMAL(18,2)`), `returned_lot_allocations` (`JSON NULL`) |

### 5.4 Resolusi 3 Masalah Tersulit Offline POS di ERP Enterprise

#### Masalah 1: Konflik Stok Offline & Alokasi Lot/Serial/FEFO — Prinsip *"Sync-Never-Drops-Revenue"*

**Realitas Fisik Toko:** Saat internet toko putus, kasir telah menyerahkan barang fisik dari rak kepada pembeli dan menerima uang tunai/QRIS. Ketika koneksi pulih dan tablet memanggil `POST /api/pos/v1/orders/sync`, stok tercatat di `warehouse_id` toko bisa saja kurang (mis. kiriman `StockTransfer` / `GoodsReceipt` pagi itu belum di-input admin gudang toko) atau `AllocateStockLotsService::consumeAutoLots()` (`/home/ubuntu/erp/app/Services/Wms/AllocateStockLotsService.php` baris 684) melempar `422 wms.lot_insufficient` karena lot aktif di sistem habis atau kedaluwarsa. **Menolak sinkronisasi dengan HTTP 422 adalah cacat fatal**: transaksi penjualan nyata akan menggantung selamanya di SQLite tablet, kas laci tidak cocok dengan GL, dan PPN terlambat dilaporkan! Sebaliknya, memaksa `ProductLot::$qty_on_hand` menjadi negatif secara diam-diam akan merusak integritas ledger WMS.

**Mekanisme Resolusi Dua-Jalur (`SyncOfflinePosOrderAction` `[BARU]`):**

```mermaid
flowchart TD
    SYNC["POST /api/pos/v1/orders/sync<br/>(client_idempotency_key)"] --> IDEM{"Sudah Pernah<br/>Disinkronkan?"}
    IDEM -- Ya --> RET200["Kembalikan 200 OK + PosOrder Eksisting"]
    IDEM -- Tidak --> REV["1. SELALU Bukukan PosOrder (completed)<br/>+ Jurnal Penjualan, PPN & Kas/Kliring"]
    REV --> LOT["2. Alokasi Stok & Lot per Item<br/>(Lock ProductLot ASC / Cek Saldo Gudang)"]
    LOT --> ENOUGH{"Stok & Lot Aktif<br/>Mencukupi?"}
    ENOUGH -- "Ya (Penuh)" --> FULL["Tulis StockMovement + AllocateStockLotsService<br/>Dr 51000 COGS / Cr 11300 Inventory<br/>(stock_reconciliation_status = allocated)"]
    ENOUGH -- "Kurang / Lot Habis" --> PART["Alokasikan Sebatas Qty Tersedia (>=0) ke 11300<br/>+ Sisa shortage_qty Masuk pos_stock_variances<br/>Dr 51000 COGS Provisional / Cr 21160 Shortage Clearing<br/>(stock_reconciliation_status = shortage_pending, HTTP 200)"]
    PART --> SUP{"3. Mode Resolusi Supervisor<br/>Gudang Toko"}
    SUP -- "Replenishment Mode<br/>(GR / Transfer / Inbound Adj)" --> TRUEUP_A["ReconcilePosStockVarianceAction (a):<br/>StockMovement Keluar (moved_at = max(now, latest))<br/>Dr 21160 Clearing / Cr 11300 Inventory ± 51000 COGS"]
    SUP -- "Stocktake-Absorbed Mode<br/>(Opname Fisik Telah Menyesuaikan 11300)" --> TRUEUP_B["ReconcilePosStockVarianceAction (b):<br/>TANPA StockMovement Kedua (Cegah Double Deduction)<br/>Dr 21160 Clearing / Cr Akun Selisih Opname atau 51000"]
```

1. **Penjualan & Kas Tidak Pernah Ditolak:** Selama token terminal sah dan skema payload valid, `PosOrder` selalu diterima (`HTTP 200 OK`), uang masuk didebit ke laci kas/kliring, serta pendapatan dan PPN keluaran langsung diakui.
2. **Alokasi Parsial Aman Tanpa Lot Negatif:**
   - Sistem mengunci kandidat stok/lot dalam urutan `id ASC` (konsisten dengan `AllocateStockLotsService::consumeAutoLots()` pada `/home/ubuntu/erp/app/Services/Wms/AllocateStockLotsService.php` baris 660–663 untuk mencegah *deadlock*) dan mengalokasikan `allocated_qty = min(requested_qty, usable_qty)` melalui `/home/ubuntu/erp/app/Services/StockPostingService.php` + `/home/ubuntu/erp/app/Services/Wms/AllocateStockLotsService.php` (FEFO/FIFO otomatis untuk produk `lot`; pencocokan `scanned_serial_numbers` yang berstatus `in_stock` di `warehouse_id` toko untuk produk `serial`). Bagian yang teralokasi ini memposting jurnal normal `Dr 51000 Cost of Goods Sold / Cr 11300 Inventory`.
   - Untuk selisih kurang `shortage_qty = bcsub(requested_qty, allocated_qty, 2) > 0`: sistem **tidak** menyentuh `11300 Inventory` tanpa `StockMovement` (sehingga valuasi buku besar `11300` selalu 100% cocok dengan kartu stok `StockMovement`!), melainkan membuat baris antrean `pos_stock_variances` (`status = 'pending_review'`) dan memposting **HPP Sementara (*Provisional COGS*)** memakai biaya rata-rata bergerak terakhir produk terhadap akun liabilitas kliring daun baru **`21160 POS Inventory Shortage Clearing`** (induk `'21000'`, `level: 3`):
     - `Dr 51000 Cost of Goods Sold` = `bcmul(shortage_qty, last_moving_avg_cost, 2)`
     - `Cr 21160 POS Inventory Shortage Clearing` = `bcmul(shortage_qty, last_moving_avg_cost, 2)`
3. **Perlindungan *Moving-Average Cost* `StockPostingService::rebuildBalances()` & Dua Mode Resolusi `ReconcilePosStockVarianceAction` `[BARU]`:**
   - **Bahaya Kronologi `rebuildBalances()` yang Wajib Dijaga:** `StockPostingService::rebuildBalances()` (`/home/ubuntu/erp/app/Services/StockPostingService.php` baris 107–174) menghitung ulang rantai `balance_after` dan `unit_cost` rata-rata bergerak dalam urutan `(moved_at, id)`, sementara `postGoodsReceipt()` (baris 205) dan `postStockAdjustment()` (baris 285) mencatat `moved_at` pada `startOfDay()` (`00:00:00`). Jika pemotongan stok susulan atau dokumen masuk *backdated* menyisip di belakang pergerakan keluar POS historis, `rebuildBalances()` akan menulis ulang `StockMovement::$unit_cost` historis yang jurnal GL `11300`-nya sudah telanjur diposting! Oleh karena itu:
     1. Setiap `StockMovement` keluar susulan pada `ReconcilePosStockVarianceAction` **wajib** memakai penjaga kronologis `moved_at = max(now(), latest_moved_at_in_scope)` (pola identik `StockPostingService::postLandedCost()` baris 788–795) sehingga tidak pernah mengubah `unit_cost` movement historis.
     2. Apabila terdapat `GoodsReceipt` / penerimaan *backdated* (`00:00:00`) yang memicu `rebuildBalances()` mengubah `unit_cost` movement keluar POS pada tanggal berjalan yang sama, sistem menjaga konsistensi kronologis `moved_at` atau memposting jurnal *true-up* revaluasi HPP (`Dr/Cr 11300 Inventory` terhadap `Cr/Dr 51000 Cost of Goods Sold`) agar saldo buku besar `11300` selalu sama persis 100% dengan valuasi `StockMovement`.
   - **Dua Mode Resolusi Eksplisit pada `ReconcilePosStockVarianceAction` `[BARU]`:**
     - **(a) *Replenishment Mode* (`resolved_via_receipt` / `resolved_via_transfer` / `resolved_via_inbound_adjustment`):** Dipilih ketika stok fisik masuk belakangan karena keterlambatan input `GoodsReceipt`, `StockTransfer`, atau `StockAdjustment` masuk positif (termasuk override lot kedaluwarsa berizin `product_lot.override_expired` sesuai baris 48 & 725 `AllocateStockLotsService.php`). Action memotong `StockMovement` keluar sebesar `shortage_qty` (`moved_at = max(now(), latest_moved_at_in_scope)`) + `AllocateStockLotsService::allocateOutbound()` pada biaya aktual `actual_cogs_amount`, lalu menjurnal penutup kliring:
       - `Dr 21160 POS Inventory Shortage Clearing` = `provisional_cogs_amount`
       - `Cr 11300 Inventory` = `actual_cogs_amount`
       - `Dr` atau `Cr 51000 Cost of Goods Sold` = `bcsub(actual_cogs_amount, provisional_cogs_amount, 2)`.
     - **(b) *Stocktake-Absorbed Mode* (`resolved_via_stocktake`):** Dipilih ketika selisih fisik toko sudah lebih dulu diserap oleh opname fisik `InventoryStocktake` yang telah menyesuaikan saldo stok gudang dan akun `11300` ke jumlah aktual rak. Pada mode ini, action **dilarang keras memotong `StockMovement` kedua** (mencegah *double deduction* stok fisik!), melainkan hanya memposting jurnal reklasifikasi GL penutup kliring (`Dr 21160 POS Inventory Shortage Clearing / Cr akun selisih opname atau 51000 Cost of Goods Sold`).
4. **Dukungan Retur Produk Ber-Lot & Ber-Serial (`movement_type = 'pos_return'`):**
   - Pada `pos_refunds` bermode `'product_return'`, `/home/ubuntu/erp/app/Services/Wms/AllocateStockLotsService.php` (`sourceMovement()` baris 280 dan resolusi `DocumentLotAllocation`) diperluas untuk mendukung `movement_type = 'pos_return'`: lot/serial yang masuk kembali ke `warehouse_id` toko ditelusuri secara deterministik dari `StockMovementLot` penjualan `PosOrderItem` asal (atau `pos_refund_items.returned_lot_allocations` untuk nomor seri spesifik yang dikembalikan pembeli).

#### Masalah 2: Akuntansi POS, Resolusi Akun Lintas `CoaVersion`, Z-Report *Cash Over/Short*, SoD & `PeriodClosing`

**Penambahan Akun Leaf COA POS via `CoaSeeder::ensureAccountsWithSettings()` (`/home/ubuntu/erp/database/seeders/CoaSeeder.php` baris 460 — Di Bawah Grup Induk, Tanpa Menimpa Kustomisasi Eksisting):**

| Kode Baru | Nama Akun | Parent Grup | Tipe & `sub_type` | `level` | `normal_balance` | `is_cash_flow` | Key `Setting` Default |
|---|---|---|---|---:|---|---|---|
| `11140` | `Cash on Hand - POS Register` | `'11000'` (*Current Assets*) | `asset` / `current_asset` | `3` | `debit` | `true` | `pos_cash_register_default_account_id` |
| `21160` | `POS Inventory Shortage Clearing` | `'21000'` (*Current Liabilities*) | `liability` / `current_liability` | `3` | `credit` | `false` | `pos_inventory_shortage_clearing_account_id` |
| `41850` | `POS Cash Overage & Rounding Gain` | `'40000'` (*Revenue*) — **bukan `41000`!** | `revenue` / `null` | `2` | `credit` | `false` | `pos_cash_overage_account_id` |
| `52220` | `POS Cash Shortage & Rounding Loss` | `'50000'` (*Expense*) — **bukan `52000`!** | `expense` / `null` | `2` | `debit` | `false` | `pos_cash_shortage_account_id` |

- **Resolusi Wajib Akun Lintas Tahun Fiskal / `CoaVersion` (`ResolveControlAccountAction`):**
  - Seluruh Action posting jurnal POS (`PostPosOrderJournalAction`, `ClosePosShiftAction`, `RecordPosCashMovementAction`, `ReconcilePosStockVarianceAction`, `VoidPosOrderAction`, dan `RefundPosOrderAction`) **wajib** me-resolve setiap FK akun pada terminal/pembayaran/mutasi (`cash_drawer_account_id`, `target_account_id`, `counter_account_id`, `clearing_account_id`, `fee_expense_account_id`) serta akun `Setting` (`21160`, `41850`, `52220`) terhadap `$effectivePostingDate` menggunakan `/home/ubuntu/erp/app/Actions/AccountingPosting/ResolveControlAccountAction.php` (`resolveLeafCounterpart($configuredAccount, $effectivePostingDate)` / `resolveEntryDateSettingAccount()`), agar tidak pernah memicu `422 line_account_outside_coa` setelah rollover tahun fiskal.
  - Pada sinkronisasi offline asinkron (`SyncOfflinePosOrderAction`), apabila akun tahun fiskal baru belum dipetakan (`resolveLeafCounterpart()` mengembalikan `null`) atau seluruh tahun fiskal terkunci, pesanan tetap disimpan aman dengan `status = 'late_period_review'` (`HTTP 200 OK`, *fail-closed* tanpa kehilangan data kasir) untuk di-*replay* setelah Finance Admin melengkapi `AccountMapping` / COA aktif.
- **Jurnal Penjualan & MDR Kasir (`PostPosOrderJournalAction` `[BARU]`):**
  - `Dr 11140 Cash on Hand - POS Register` (kas tunai bersih `paid_cash - change_amount`) dan/atau `Dr 11130 Payment Gateway Clearing` (pembayaran QRIS/EDC bruto)
  - `Dr 41900 Sales Discount` (bila ada diskon promosi baris/nota)
  - `Cr 41000 Sales Revenue` (`dpp_amount` komersial)
  - `Cr 21300 VAT Output Payable` (`tax_amount` PPN Keluaran)
  - `Dr 52220` / `Cr 41850` (`rounding_amount` pembulatan pecahan tunai bila diaktifkan pada terminal)
  - Bila transaksi QRIS memuat potongan MDR: `Dr 52210 Payment Gateway & Merchant Fee Expense / Cr 11130 Payment Gateway Clearing`.
- **Tutup Shift Z-Report & Selisih Kas (`ClosePosShiftAction` `[BARU]`):**
  - Menghitung `expected_cash = opening_cash + cash_sales_net - cash_refunds + cash_in - cash_drops` dengan BCMath, lalu membandingkannya terhadap hitungan fisik laci `counted_cash_amount` (`variance = bcsub(counted_cash, expected_cash, 2)`).
  - Bila `variance < 0` (*Cash Short*): `Dr 52220 POS Cash Shortage & Rounding Loss / Cr 11140 Cash on Hand - POS Register`.
  - Bila `variance > 0` (*Cash Over*): `Dr 11140 Cash on Hand - POS Register / Cr 41850 POS Cash Overage & Rounding Gain`.
  - **Kontrol SoD Selisih Kas:** Bila `abs(variance)` melampaui ambang `Setting::get('pos_shift_variance_approval_threshold', '50000.00')`, shift masuk status `'closing_review'` dan penutupan final wajib disetujui oleh supervisor berizin `pos.shift.approve_variance` dengan aturan keras **`approved_variance_by_user_id !== cashier_user_id`**. Setoran fisik kas laci ke brankas cabang/bank (`pos_cash_movements` `closing_transfer`) menjurnal `Dr 11120/11110 / Cr 11140`.
- **Kontrol SoD Void & Refund (`pos_refunds`):** Kasir operator **dilarang** melakukan *void* atas pesanan `'completed'` atau memproses refund tunai/produk (`pos_refunds`) atas transaksinya sendiri tanpa otorisasi token/PIN supervisor (`pos.order.approve_void_refund`, `approved_by_user_id !== created_by`, dicatat ke `AuditLog` & `SecurityLog`).
- **Pemisahan Periode GL (`effective_posting_date`) vs Masa Pajak PPN (`transacted_at`) Saat Sync Melewati `PeriodClosing`:** Jika tablet toko offline pada malam akhir bulan (`transacted_at = 2026-03-31 21:40`) dan baru menyala kembali pada `2026-04-03` setelah periode GL Maret `2026-03` dikunci `PeriodClosing`, `SyncOfflinePosOrderAction` memakai `ResolveEffectivePostingDateAction`: jurnal GL dan `StockMovement::$moved_at` digeser ke `effective_posting_date = 2026-04-01` agar laporan keuangan Maret yang sudah ditutup tidak berubah, sedangkan `tax_period_year = 2026` dan `tax_period_month = 3` tetap diturunkan dari `transacted_at` sesuai saat penyerahan BKP (UU PPN Pasal 13 ayat 1a) dengan mekanisme rekonsiliasi pada Masalah 3 di bawah.

#### Masalah 3: Pajak Ritel Indonesia & CoreTax DJP (Faktur Pajak Digunggung, B2B `TaxInvoice`, Retur & Rekonsiliasi SPT Masa)

Di Indonesia, pengusaha ritel berstatus PKP menghadapi dua rezim faktur pajak dalam satu meja kasir yang sama (UU PPN Pasal 13 ayat 1a & 5a serta skema e-Faktur CoreTax DJP):

| Skenario Pembeli di Meja Kasir | Nilai `pos_orders.tax_treatment` | Perlakuan `TaxRule` / PMK 131/2024, Lintas Masa Pajak & Integrasi CoreTax ERP |
|---|---|---|
| **1. Konsumen Akhir Eceran** (tanpa NPWP-16 / tidak meminta Faktur Pajak lengkap) — *default ritel* | `'digunggung'` | 1. **Tidak** membuat jutaan baris individual di tabel `tax_invoices` agar DB & antarmuka Faktur Pajak B2B tidak lumpuh.<br/>2. Saat checkout/sync, setiap item memanggil `TaxRuleLookupService` (`/home/ubuntu/erp/app/Services/Tax/TaxRuleLookupService.php`) dan menulis baris `TaxDocumentLine` (`/home/ubuntu/erp/app/Models/TaxDocumentLine.php`, `taxable_type = PosOrder::class`) lengkap dengan **`dpp_amount` dan `dpp_multiplier_snapshot` berskala `DECIMAL(12,8)`** (identik `decimal:8` untuk `11/12 = 0.91666667` PMK 131/2024!).<br/>3. **Perluasan Gerbang U6 pada `CoretaxBatchDatasetResolver`:** `CoretaxBatchDatasetResolver::hasUnapprovedRule()` (`/home/ubuntu/erp/app/Services/Tax/CoretaxBatchDatasetResolver.php` baris 147–175) diperluas agar mengekstrak dan memverifikasi `TaxRule::whereNotNull('consultant_approved_at')` atas seluruh `tax_rule_id` pada DTO/baris agregasi `CoretaxDigunggungDataset` `[BARU]` (`TYPE_VAT_DIGUNGGUNG_XML` / `CSV`) tanpa gagal *fail-closed* karena baris agregasi bukan `Eloquent Model`, lalu menandai `coretax_export_batch_id` & `tax_status = 'exported'`.<br/>4. **Sync Lintas `PeriodClosing` & Retur Digunggung (`pos_refunds`):** Transaksi `'digunggung'` tetap masuk Masa Pajak `transacted_at` selama batch CoreTax masa tersebut belum difinalisasi (dengan *timing difference* GL vs SPT ditampilkan eksplisit di `TaxReconciliationReportAction`; bila SPT Masa asal sudah dilaporkan, `tax_status = 'amendment_draft'` masuk ke draf *Pembetulan SPT Masa Digunggung*). Retur `'digunggung'` pada masa pajak yang sama mengurangi agregasi masa tersebut; retur lintas masa pajak dikurangkan pada masa berjalan **hanya sebatas tidak membuat DPP kelompok agregasi `< 0.00`** (sisanya dialihkan ke pembetulan masa asal).<br/>5. **Paritas Rekonsiliasi SPT Masa & BHC `PAT-01`:** `TaxReconciliationReportAction` (`/home/ubuntu/erp/app/Actions/Reports/TaxReconciliationReportAction.php`) diperluas untuk menyertakan `vat_output_digunggung` (bruto, pengurang retur ritel, netto PPN, dan selisih waktu GL vs SPT) sehingga laporan SPT Masa dan indikator BHC `PAT-01` akurat 100%. |
| **2. Pembeli B2B / Korporat di Toko** (mencantumkan `NPWP 16` / `NIK 16` + `NITKU 22` & meminta Faktur Pajak standar) | `'standard_tax_invoice'` | 1. Memvalidasi format `NPWP 16` / `NIK` & `NITKU 22` sesuai aturan identitas pajak Track `1A`.<br/>2. **Perluasan `CreateTaxInvoiceAction::resolveSource()`:** `/home/ubuntu/erp/app/Actions/Tax/CreateTaxInvoiceAction.php` (baris 90–100) diperluas secara eksplisit untuk mendukung `PosOrder::class` sebagai sumber `TaxInvoice::DIRECTION_OUTPUT` dengan membaca snapshot identitas pembeli (`counterparty_name`, `counterparty_npwp_16`, `counterparty_nik`, `counterparty_nitku_22`, `counterparty_address`) pada `pos_orders`, lalu menautkan `pos_orders.tax_invoice_id`.<br/>3. **Perlindungan Sync Offline B2B Lintas `PeriodClosing` (Non-422):** Bila pesanan B2B terlambat sinkron melewati `PeriodClosing` (di mana `CreateTaxInvoiceAction::assertPeriodOpenFor()` akan menolak masa tertutup), `SyncOfflinePosOrderAction` **tidak gagal 422**: pesanan & jurnal GL tetap dibukukan penuh pada `effective_posting_date` dengan `tax_status = 'pending_closed_period_review'` (`tax_invoice_id = null`) untuk tindak lanjut penerbitan faktur pajak oleh Admin Pajak.<br/>4. Faktur B2B otomatis masuk ke batch `TYPE_VAT_OUTPUT_XML` standar dan **dikecualikan secara otomatis** dari agregasi `'digunggung'` (`WHERE tax_treatment = 'digunggung' AND tax_invoice_id IS NULL`), sehingga mustahil terjadi hitung ganda PPN Keluaran. Retur atas pesanan B2B menerbitkan `TaxInvoice::KIND_NOTA_RETUR` (`pos_refunds.nota_retur_tax_invoice_id`) sesuai rantai non-destruktif UU KUP. |

---

## 6. Inisiatif 4 (Evaluasi Jujur Track `5C-2`): Reusabilitas Flutter `shared` & `inhouse-codepush` vs Capacitor v8

Bagian ini menyajikan evaluasi arsitektur yang objektif tanpa bias sunk-cost mengenai batas penggunaan Flutter (`/home/ubuntu/bench/dokfin/dokpos-mobile-app` & `/home/ubuntu/bench/dokfin/shared`) versus tumpukan mobile ERP saat ini (`React + TypeScript + shadcn-ui + Capacitor v8` pada `/home/ubuntu/erp/capacitor.config.ts` dan `/home/ubuntu/erp/docs/capacitor-mobile-implementation-plan.md`).

### 6.1 Matriks Perbandingan Objektif: Kapan Flutter Menang vs Kapan Capacitor Menang

| Dimensi Evaluasi | POS Kasir Toko Dedicated (`Track 6C`) | Companion App ERP Umum (`Track 5C-2`: Approval, Vehicle Loan QR, Stocktake, Sales GPS, ESS, CRM) |
|---|---|---|
| **Kebutuhan Perangkat Keras & Desktop** | **Sangat Tinggi:** printer thermal Bluetooth Classic CoD `1664` & BLE ESC/POS (`shared/plugins/bluetooth_printer`), pemindai barcode kontinu cepat, server WebSocket LAN lokal (`shelf_web_socket`) untuk layar kedua pelanggan, serta target desktop **macOS & Windows** selain Android/iOS. | **Standar Mobile:** kamera (QR/foto bukti), GPS check-in, push notification FCM/APNs, dan penyimpanan antrean offline dokumen formulir. |
| **Aset Eksisting yang Sudah Jadi** | `dokpos-mobile-app` memiliki `1.329` berkas Dart (`~114k` LOC), Drift SQLite `20` tabel, printer thermal, dan layar kedua yang sudah bekerja lintas 4 OS. Membangun ulang ini di WebView React memakan `>=15` PR dan terkendala pembatasan soket/Bluetooth di WebView. | ERP `v1.8.0` telah memiliki **`159` halaman React TypeScript `shadcn-ui`** yang otomatis berjalan di Web & Capacitor Android (`/home/ubuntu/erp/docs/mobile-multi-company-build.md`). Menulis ulang pendamping ERP di Flutter berarti **memelihara 2 stack UI terpisah** untuk setiap fitur baru ERP! |
| **Kualitas Paket `shared/components` Sumber** | Memadai untuk UI kasir yang sudah memakainya. | Mengandung pengikatan ke GetX, `6` duplikasi date-picker, serta worker parser spesifik BCA di `shared/core` (`/home/ubuntu/bench/dokfin/shared/AGENTS.md` baris 36–38 & 85) — tidak sebanding untuk menggantikan desain `shadcn-ui` ERP yang jauh lebih konsisten. |
| **Putusan Arsitektur (Terkunci Pemilik `2026-12-10`)** | **GUNAKAN FLUTTER VIA FORK REPOSITORI MANDIRI WHITE-LABEL ERP POS (Opsi B)** | **PERTAHANKAN REACT + CAPACITOR v8 (Tambah Offline Outbox + Target iOS Native Capacitor)** |

### 6.2 Mengapa `inhouse-codepush` (`binary_patch`) DITOLAK untuk iOS dan Produksi Umum

Berdasarkan pemeriksaan langsung pada `/home/ubuntu/bench/dokfin/dokfin-mobile-app/inhouse-codepush/AGENTS.md`, `tooling/codepush-lib.sh`, `tooling/inject-updater.sh`, dan `server/lib/src/dependencies.dart`, mekanisme `inhouse-codepush` bekerja dengan mengekstrak atau menambal (*binary patch*) pustaka kompilasi AOT `libapp.so` ke direktori tulis aplikasi (`filesDir/inhouse_patches/libapp.so`), lalu memuatnya saat startup Android melalui flag engine `--aot-shared-library-name`.

Terdapat **tiga penghalang mutlak (hukum, teknis kernel OS, dan kematangan kode)** yang wajib dipahami sebelum mengambil keputusan distribusi:

1. **Blokir Hukum & Teknis Mutlak di iOS (Apple App Store Guideline 2.5.2 & Kernel `codesign`):**
   - **Hukum / Kebijakan App Store:** *Apple App Store Review Guideline 2.5.2* secara eksplisit melarang aplikasi mengunduh, memasang, atau mengeksekusi kode biner/patch yang mengubah fungsionalitas aplikasi di luar proses peninjauan App Store (pengecualian Apple hanya berlaku terbatas bagi JavaScript yang dieksekusi oleh `WKWebView` bawaan sistem tanpa mengubah tujuan aplikasi). Pelanggaran atas aturan ini berujung pada penolakan rilis hingga **pencabutan akun Apple Developer organisasi**.
   - **Teknis Kernel XNU iOS:** Berbeda dari ELF `libapp.so` di ruang pengguna Android, kode AOT Flutter di iOS dikemas sebagai Mach-O `App.framework` yang wajib ditandatangani kriptografis saat *build time*. Kernel iOS menegakkan kebijakan halaman memori *W^X & Code Signature Enforcement*: setiap upaya memuat biner Mach-O hasil patch dari direktori tulis perangkat akan langsung dimatikan kernel dengan sinyal `SIGKILL (EXC_BAD_ACCESS / Code Signature Invalid)`.
2. **Batasan Distribusi Android:** Bahkan pada Android, pengunduhan biner native `.so` eksekusi dari server sendiri melanggar kebijakan *Google Play Device and Network Abuse* apabila aplikasi didistribusikan lewat Google Play Store. Mekanisme tersebut **hanya sah dan dapat berjalan untuk distribusi APK Android privat on-premise** (sideload/MDM internal perusahaan) — yang mana ERP `v1.8.0` **sudah memiliki mekanisme distribusi rilis APK penuh yang jauh lebih aman dan terintegrasi** melalui model `/home/ubuntu/erp/app/Models/MobileAppRelease.php` + chunked upload `mobile_app_release_apk` (`/home/ubuntu/erp/config/uploads.php` baris 92–102).
3. **Kerapuhan Kode `inhouse-codepush` Saat Ini:** Di repo sumber, `server/lib/src/dependencies.dart` mengimpor `src/build/branch_builder.dart` yang tidak ada di disk (gagal build), `tooling/inject-updater.sh` menunjuk ke path `../flutter/inhouse_updater.dart` yang tidak eksis, pemeriksaan kecocokan `ENGINE_SNAPSHOT` di `tooling/codepush-lib.sh` (baris 127–130) dikomentari (berisiko *crash loop* bila versi engine Flutter bergeser), dan klien memuat URL fallback eksternal hardcoded yang melanggar Rule 0 ERP.

### 6.3 Keputusan Arsitektur Mobile Terkunci Pemilik (`2026-12-10`)

- **Untuk Track `5C-2` (Companion App ERP Umum di `v1.9.0`, Decision Gate #6 — Disetujui):** Melanjutkan 100% rencana [v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md) §3.3 di atas **Capacitor v8 + React `shadcn-ui`** (menambahkan antrean sinkronisasi offline terenkripsi lokal untuk stocktake/kunjungan sales serta direktori target `ios/` Capacitor) dan **menolak `inhouse-codepush` (`binary_patch`)**. Pembaruan APK Android privat tetap memakai `MobileAppRelease` eksisting; distribusi iOS memakai TestFlight / Apple Business Manager (Custom Apps per klien korporat) sesuai skema distribusi per perusahaan.
- **Untuk Track `6C` (Aplikasi Kasir POS di `v2.0.0`, Decision Gate #1 & #2 — Opsi B Disetujui):** Menggunakan **fork repositori terpisah khusus klien Flutter POS *white-label* ERP** + plugin `bluetooth_printer` & `device_identity` yang ikut dibersihkan permanen dari jejak merek lama, didistribusikan melalui `MobileAppRelease` (APK tablet Android toko), installer macOS/Windows standar, dan TestFlight/ABM untuk iPad toko — **tanpa `inhouse-codepush`**.

---

## 7. Peta Eksekusi PR Atomik (`<=300 LOC / <=12 files`), Skor Prioritas `K1..K5`, DAG Dependensi & Rencana Verifikasi

### 7.1 Skor Prioritas Berbobot `K1..K5` & Integrasi ke dalam DAG `v1.9-v2.0-roadmap.md` (0 Siklus)

Untuk menjaga keselarasan penuh dengan kerangka tata kelola rilis pada [v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md) §2 & §5, seluruh inisiatif dalam dokumen ini dinilai memakai rumus skor prioritas berbobot yang **100% identik**:

`Skor = 0.25*K1 + 0.25*K2 + 0.20*K3 + 0.15*K4 + 0.15*K5`

*(Kriteria skala `1–5`: `K1` Dampak Bisnis `25%`, `K2` Kepatuhan Legal/Regulasi/Keamanan `25%`, `K3` Ketergantungan Teknis/Fondasi Hilir `20%`, `K4` Leverage Mesin Eksisting `v1.8.0` `15%`, `K5` Efisiensi Kompleksitas Band PR Atomik `15%` di mana Band `L` = `7–8` PR bernilai `K5 = 2` dan Band `XL` = `>= 9` PR bernilai `K5 = 1`).*

| Inisiatif / Sub-Track | Target Rilis | K1 | K2 | K3 | K4 | K5 | **Skor** | Band PR Atomik | Keselarasan Slot & Urutan Eksekusi pada `v1.9-v2.0-roadmap.md` |
|---|---|---:|---:|---:|---:|---:|---:|---|---|
| **`T5B-PG`** Native Payment Gateway Adapter | `v1.9.0` | 5 | 3 | 3 | 4 | 1 `*` | **3.35** `*` | **L** (`7` PR sub-track di dalam **XL** Track `5B`) | `*` Skor induk Track `5B` (§2 roadmap). **`T5B-PG-PR1..7` secara eksplisit menggantikan dan memperinci slot `T5B-PR6..7`** pada [v1.9-v2.0-roadmap.md](./v1.9-v2.0-roadmap.md) §3.2; dieksekusi setelah `T5A` Gelombang 1–3 & gerbang produksi `T5D-PR3`. |
| **`BHC`** Native Business Health Check & PDF Direksi | `v1.9.0` | 4 | 2 | 2 | 5 | 2 | **2.95** | **L** (`7` PR) | Diferensiasi eksekutif baru `v1.9.0`. Dieksekusi **setelah `T5A` Gelombang 2 (`T5A-PR5..6`) dan `T5D-PR3` (isolasi bucket privat MinIO)**, tanpa menggeser prioritas `5A` (`3.40`), `5B` (`3.35`), maupun `5D` (`3.30`), dan berjalan paralel tanpa menghambat `5C` (`2.60`). |
| **`T6C-POS`** Native ERP POS Backend & Fork Klien White-Label | `v2.0.0` | 4 | 1 | 2 | 3 | 1 `*` | **2.25** `*` | **XL** (`14` PR ERP + `3` paket repo fork klien Flutter) | `*` Skor induk Track `6C` (§2 roadmap). **Decision Gate #1 & #2 (Opsi B — Fork Repositori Terpisah) telah disetujui pemilik (`2026-12-10`, Issue [#1192](https://github.com/gmedia/erp/issues/1192))**; eksekusi kini hanya menunggu prasyarat teknis DAG (`T5A-W1..3`, `T5B-PG`, `T5D-PR3`) dan kompatibel maju secara opsional dengan **`T5C1` (`5C-1` WMS Bin/Rack/Zone `v1.9.0`)** melalui `pos_terminals.default_bin_id`. |

> **Peluang Akselerasi DAG & Keterkaitan `T5C1`:** Karena klien Flutter POS di repositori fork sudah memiliki mesin antrean offline SQLite Drift sendiri, backend & klien POS pada Track `6C` **tidak lagi terblokir oleh penyelesaian antrean offline WebView Capacitor `5C-2`** (meski `5C-2` tetap wajib bagi aplikasi pendamping ERP umum & Field Sales GPS). Dengan telah disetujuinya **Decision Gate Pemilik pada `2026-12-10` (Issue [#1192](https://github.com/gmedia/erp/issues/1192))**, `T6C-POS` kini hanya menunggu prasyarat teknis DAG (`T5A` Gelombang 1–3, `T5B-PG` QRIS, dan `T5D-PR3` isolasi bucket privat MinIO), serta memiliki keterkaitan opsional bebas-siklus dengan **`T5C1` (WMS Bin/Rack/Zone `v1.9.0`)** agar terminal toko dapat memetakan rak lantai jual (`default_bin_id`) bila `5C-1` aktif.

```mermaid
flowchart TD
    T5A_W1["T5A-PR2..4: ULID Gelombang 1<br/>(Customer, Product, Warehouse, MobileAppRelease)"]
    T5A_W2["T5A-PR5..6: ULID Gelombang 2<br/>(Account, JournalEntry, PeriodClosing, BankReconciliation)"]
    T5A_W3["T5A-PR7..9: ULID Gelombang 3<br/>(CustomerInvoice, ArReceipt, CreditNote)"]
    T5D_BKT["T5D-PR3: Isolasi Bucket Publik vs Privat MinIO"]
    T5C1["T5C1-PR1..7: WMS Bin/Rack/Zone<br/>(v1.9.0 — Track 5C-1)"]

    PG1["T5B-PG-PR1..7: Native Payment Gateway Adapter<br/>(v1.9.0 — 7 PR Atomik, menggantikan T5B-PR6..7)"]
    BHC1["BHC-PR1..7: Business Health Check & PDF Direksi<br/>(v1.9.0 — 7 PR Atomik, Skor = 2.95)"]
    GATE{{"Decision Gate Pemilik (2026-12-10, #1192):<br/>DISETUJUI & TERKUNCI (POS Internal + Opsi B Fork)"}}
    POS1["T6C-POS-PR1..14: Native ERP POS Backend & Back-Office<br/>(v2.0.0 — 14 PR Atomik) + 3 Paket Repo Fork Klien Flutter"]

    T5A_W1 --> T5C1
    T5A_W1 --> PG1
    T5A_W2 --> PG1
    T5A_W3 --> PG1
    T5D_BKT -. gerbang produksi .-> PG1

    T5A_W2 --> BHC1
    T5D_BKT -. disk privat PDF .-> BHC1

    T5A_W1 --> POS1
    T5A_W2 --> POS1
    T5A_W3 --> POS1
    PG1 --> POS1
    T5D_BKT --> POS1
    T5C1 -. default_bin_id rak toko opsional .-> POS1
    GATE ==> POS1
```

### 7.2 Rincian Backlog PR Atomik (`28` PR Atomik di Repo ERP + `3` Paket Kerja Klien Flutter POS)

Seluruh PR di bawah telah dipecah ketat agar **setiap PR** realistis mematuhi batas `AGENTS.md` **`<=300 LOC / <=12 files`** (sudah termasuk berkas migrasi dan berkas pengujian Pest/Playwright).

#### Kelompok 1 — Native Payment Gateway Adapter (`T5B-PG-PR1` s.d. `PR7`, Band L `7` PR di `v1.9.0`, Menggantikan `T5B-PR6..7`)

| Kode PR | Berkas Target (`[BARU]` vs Eksisting, `<=12` Berkas) | Kriteria Penerimaan Terukur (*Acceptance Criteria*) |
|---|---|---|
| `T5B-PG-PR1` | **Eksisting:** `database/seeders/CoaSeeder.php` (`ensureAccountsWithSettings` untuk `11130` di bawah `11000` & `52210` di bawah `50000`)<br/>**`[BARU]`:** migrasi `create_payment_gateway_tables.php`, `app/Models/{PaymentGatewayConfig,PaymentIntent,PaymentWebhookEvent}.php`, `tests/Feature/PaymentGateway/PaymentGatewayModelsAndUlidTest.php` | 1. Ketiga model memakai `HasPublicUlid` dan lulus pola `tests/Feature/Ulid/PublicUlidColumnTest.php`.<br/>2. `payment_intents` memuat `exchange_rate`, `customer_surcharge_amount`, `settled_bank_reconciliation_item_id`, & `settlement_journal_entry_id`.<br/>3. `CoaSeeder::ensureAccountsWithSettings()` tidak menimpa `Setting` GL eksisting; `credentials_encrypted` tersembunyi dari serialisasi JSON. |
| `T5B-PG-PR2` | **`[BARU]`:** `config/payment-gateways.php`, `app/Contracts/PaymentGateway/PaymentGatewayDriver.php`, `app/Services/PaymentGateway/PaymentGatewayManager.php`, `app/DTOs/PaymentGateway/{CreatePaymentIntentInput,GatewayIntentResult,GatewayStatusInquiryResult,VerifiedWebhookPayload}.php`, `app/Actions/PaymentGateway/{CreatePaymentIntentAction,CancelActivePaymentIntentsAction}.php`, `tests/Unit/PaymentGateway/CreatePaymentIntentActionTest.php` | 1. Inti 100% bebas nama penyedia pihak ketiga (Rule 0).<br/>2. `CreatePaymentIntentAction` menyimpan baris `payment_intents` secara sinkron sebelum panggilan HTTP keluar dan **menolak `CustomerInvoice::$currency !== 'IDR'`** (`422 payment_gateway.currency_not_supported_by_channel`) untuk kanal domestik VA/QRIS/e-wallet.<br/>3. Menghitung `customer_surcharge_amount` secara terpisah saat `fee_bearing_mode = 'customer'`. |
| `T5B-PG-PR3` | **`[BARU]`:** `app/Services/PaymentGateway/Drivers/XenditPaymentGatewayDriver.php`, `tests/Unit/PaymentGateway/XenditDriverTest.php` | 1. Mengimplementasikan `REUSABLE_PAYMENT_CODE` (VA) dan `PAY` (QRIS/e-wallet) dengan `Http::fake()`.<br/>2. `display_name` VA diambil dinamis dari `$company->name ?: Setting::get('company_name')` (nol string brand hardcoded).<br/>3. Verifikasi callback token per perusahaan memakai `hash_equals()`. |
| `T5B-PG-PR4` | **`[BARU]`:** `app/Services/PaymentGateway/Drivers/{DuitkuPaymentGatewayDriver,DuitkuChannelCatalog}.php`, `tests/Unit/PaymentGateway/DuitkuDriverTest.php` | 1. Mengimplementasikan inquiry, cek status server-to-server, dan katalog channel data-driven tanpa `DomCrawler` (nol celah SSRF scraping HTML).<br/>2. Algoritma signature konsisten per spesifikasi endpoint dan diverifikasi dengan `hash_equals()`. |
| `T5B-PG-PR5` | **Eksisting:** `routes/api.php`, `app/Models/CustomerInvoice.php` (hook pembatalan intent aktif)<br/>**`[BARU]`:** `routes/api/payment-gateways.php`, `app/Actions/PaymentGateway/{ResolveEffectivePostingDateAction,SettlePaymentIntentAction}.php`, `app/Http/Controllers/PaymentGateway/{PaymentIntentController,PaymentGatewayWebhookController}.php`, `tests/Feature/PaymentGateway/PaymentWebhookSettlementTest.php` | 1. `SettlePaymentIntentAction` me-resolve seluruh akun via `ResolveControlAccountAction::resolveLeafCounterpart()` pada `$effectivePostingDate` dan *fail-closed* ke `'late_period_review'` bila FY/COA tahun baru belum siap.<br/>2. Pokok `ArReceipt` = `bcsub(paid_gross_amount, customer_surcharge_amount, 2)` (tanpa `overpaid_settled` palsu), surcharge dijurnal `Dr 11130 / Cr 52210`, MDR dikonversi via `DocumentFxCalculator::toBaseAmount()`.<br/>3. Webhook duplikat/balapan paralel tepat menghasilkan `1` `ArReceipt`. |
| `T5B-PG-PR6` | **Eksisting:** `routes/api/bank-reconciliations.php`, `app/Models/CustomerSubscription.php`, `routes/console.php`<br/>**`[BARU]`:** `app/Actions/PaymentGateway/{MatchGatewaySettlementBatchAction,PrunePaymentWebhookEventsAction}.php`, `tests/Feature/PaymentGateway/GatewayBankReconciliationTest.php` | 1. `MatchGatewaySettlementBatchAction` memposting jurnal BCMath 2/3 kaki (`Dr 11110` + opsional `Dr 52210` / `Cr 11130`) via `CreateJournalEntryAction` dan menautkan `JournalEntryLine` `11110` ke `BankReconciliationItem::$journal_entry_line_id` (`is_reconciled = true`) tanpa mengubah `PostBankReconciliationJournalAction`.<br/>2. Pelunasan faktur `CustomerSubscription` memperbarui siklus langganan; jadwal harian memangkas `payment_webhook_events` sesuai retensi Track `5D`. |
| `T5B-PG-PR7` | **Eksisting:** `database/seeders/MenuSeeder.php`, `resources/js/lib/icon-map.ts`<br/>**`[BARU]`:** `app/Http/Controllers/PaymentGateway/PaymentGatewayConfigController.php`, `resources/js/pages/settings/payment-gateways/index.tsx`, `resources/js/components/payments/PayInvoiceDialog.tsx`, `database/seeders/DemoPaymentGatewaySeeder.php`, `tests/e2e/payment-gateways/payment-gateway.spec.ts` | 1. Seluruh UI memakai primitif `shadcn-ui`; QRIS dirender SVG lokal tanpa API eksternal.<br/>2. `npm run check:menu-icons` = `0 missing`; seeder realistis tanpa kata penanda dummy.<br/>3. Playwright E2E konfigurasi sandbox → terbit VA/QRIS → webhook bertanda tangan → faktur `paid` hijau. |

#### Kelompok 2 — Native Business Health Check & Laporan PDF Direksi (`BHC-PR1` s.d. `PR7`, Band L `7` PR di `v1.9.0`)

| Kode PR | Berkas Target (`[BARU]` vs Eksisting, `<=12` Berkas) | Kriteria Penerimaan Terukur (*Acceptance Criteria*) |
|---|---|---|
| `BHC-PR1` | **`[BARU]`:** migrasi `create_business_health_checks_table.php`, `app/Models/BusinessHealthCheck.php` (`HasPublicUlid`), `app/Services/BusinessHealthCheck/BhcMetricContext.php`, `tests/Feature/BusinessHealthCheck/BhcMetricContextTest.php` | 1. `BusinessHealthCheck` memakai `HasPublicUlid`.<br/>2. `BhcMetricContext` mengeksekusi **1 single-pass SQL agregasi** pada `journal_entry_lines` + `journal_entries` (`posted`) berfilter ketat `company_id` & `branch_id`, membaca string `DECIMAL` murni untuk BCMath (tidak memanggil `GetTrialBalanceReportAction` ber-`(float)` maupun `Index*Action` ber-`Paginator`). |
| `BHC-PR2` | **`[BARU]`:** `app/Services/BusinessHealthCheck/{LiquidityDimensionCalculator,ProfitabilityDimensionCalculator,SolvencyDimensionCalculator}.php`, `tests/Unit/BusinessHealthCheck/FinancialDimensionsCalculatorTest.php` | 1. `13` indikator keuangan D1 (`KES-01..04`), D2 (`PRO-01..05`), dan D4 (`SOL-01..04`) dihitung dengan BCMath murni.<br/>2. Pada laporan tingkat cabang (`branch_id !== null`), `SOL-01` menghasilkan `DATA_TIDAK_TERSEDIA` (bukan `KRITIS` palsu); aman penuh terhadap pembagi nol. |
| `BHC-PR3` | **`[BARU]`:** `app/Services/BusinessHealthCheck/{EfficiencyDimensionCalculator,HrDimensionCalculator,ComplianceDimensionCalculator}.php`, `tests/Unit/BusinessHealthCheck/OperationalAndComplianceCalculatorTest.php` | 1. `11` indikator D3 (`EFI-01..05`), D5 (`SDM-01..03`), dan D6 (`PAT-01..03`) dihitung akurat dari agregasi BCMath ber-scope `company_id` + `branch_id` atas `StockMovement`/`ProductLot`, `PayrollRun`, `TaxReconciliationReportAction`, `PeriodClosing`, & `BankReconciliation`. |
| `BHC-PR4` | **`[BARU]`:** `app/Services/BusinessHealthCheck/{BhcDeterministicEngine,BhcBenchmarkRegistry}.php`, `lang/id/business_health_check.php`, `lang/en/business_health_check.php`, `tests/Feature/BusinessHealthCheck/BhcDeterministicEngineTest.php` | 1. Redistribusi bobot `DATA_TIDAK_TERSEDIA` adil bagi perusahaan jasa non-stok maupun laporan tingkat cabang.<br/>2. Menghasilkan narasi deterministik & rekomendasi prioritas terlokalisasi (`id`/`en`) dalam `< 500ms` pada data seed penuh. |
| `BHC-PR5` | **Eksisting:** `app/Providers/AssistantServiceProvider.php`<br/>**`[BARU]`:** `app/Services/BusinessHealthCheck/BhcAiNarrativeEnricher.php`, `app/Services/Assistant/Tools/BusinessHealthSummaryTool.php`, `tests/Feature/BusinessHealthCheck/BhcAiEnricherAndToolSecurityTest.php` | 1. Prompt ke `LlmClient` terbukti 0% PII dan **tidak pernah menyisipkan `BusinessHealthCheck::$title`** (anti-*prompt injection*).<br/>2. Timeout/error LLM otomatis jatuh mulus ke `narrative_source = 'deterministic_fallback'`.<br/>3. `BusinessHealthSummaryTool` memakai `BranchScopeResolver::resolve(..., strict: true)` dan menolak `403` untuk `branch_id === null` bila `userCanViewAllBranches()` bernilai `false`. |
| `BHC-PR6` | **Eksisting:** `composer.json`, `composer.lock`, `routes/api.php`<br/>**`[BARU]`:** `routes/api/business-health-checks.php`, `app/Http/Controllers/Reports/BusinessHealthCheckController.php`, `app/Actions/BusinessHealthCheck/{GenerateBusinessHealthCheckAction,ExportBusinessHealthCheckPdfAction}.php`, `resources/views/pdf/business-health-check.blade.php`, `tests/Feature/BusinessHealthCheck/BhcApiAndPdfExportTest.php` | 1. Seluruh endpoint menegakkan `BranchScopeResolver` strict + tolak `403` atas `branch_id === null` bagi user non-`view_all_branches`.<br/>2. `dompdf/dompdf` terkunci `isRemoteEnabled => false`, `isPhpEnabled => false`, & `chroot => base_path('public')`.<br/>3. Logo `.svg` dipaksa `image/svg+xml`, `.webp` dikonversi ke PNG via GD di memori, dan kegagalan baca gambar jatuh mulus via `try/catch` ke monogram inisial perusahaan tanpa pernah error `500`. |
| `BHC-PR7` | **Eksisting:** `database/seeders/MenuSeeder.php`, `resources/js/lib/icon-map.ts`<br/>**`[BARU]`:** `resources/js/pages/reports/business-health-check/{index,show}.tsx`, `database/seeders/DemoBusinessHealthCheckSeeder.php`, `docs/user-guide-business-health-check.md`, `tests/e2e/reports/business-health-check.spec.ts` | 1. UI kartu skor `0–100`, rincian 6 dimensi, rekomendasi prioritas, dan unduh PDF dibangun murni dengan `shadcn-ui`.<br/>2. Ikon `HeartPulse` terdaftar; `npm run check:menu-icons` = `0 missing`; Playwright E2E hijau. |

#### Kelompok 3 — Native ERP POS Backend & Fork Klien White-Label (`T6C-POS-PR1` s.d. `PR14`, Band XL `14` PR di `v2.0.0` + `3` Paket Repo Fork Klien Flutter)
*(Disetujui & Terkunci Pemilik pada `2026-12-10`, Issue [#1192](https://github.com/gmedia/erp/issues/1192) — Decision Gate #1, #2 Opsi B Fork Repositori Terpisah, & #4 telah ditetapkan pada §8.2; pembukaan PR `T6C-POS` kini hanya menunggu prasyarat teknis DAG `T5A-W1..3`, `T5B-PG`, dan `T5D-PR3`).*

| Kode PR / Paket | Berkas Target (`[BARU]` vs Eksisting, `<=12` Berkas) | Kriteria Penerimaan Terukur (*Acceptance Criteria*) |
|---|---|---|
| `T6C-POS-PR1` | **Eksisting:** `database/seeders/CoaSeeder.php` (`ensureAccountsWithSettings` untuk `11140`, `21160`, `41850`, `52220`), `routes/console.php`<br/>**`[BARU]`:** migrasi `create_pos_foundation_tables.php` (`pos_auth_sessions` ber-`redirect_uri`, `pos_terminals` ber-`default_bin_id` nullable, `pos_shifts`, `pos_cash_movements`), `app/Models/{PosAuthSession,PosTerminal,PosShift,PosCashMovement}.php`, `tests/Feature/Pos/PosFoundationModelsAndCoaTest.php` | 1. `PosTerminal`, `PosShift`, dan `PosCashMovement` memakai `HasPublicUlid`.<br/>2. Ke-4 akun COA baru berinduk ke grup (`11000`/`21000`/`40000`/`50000`) dengan `sub_type` tepat (`current_asset`/`current_liability`/`null`) tanpa menimpa `Setting` eksisting.<br/>3. `PosAuthSession` kedaluwarsa (`> 24 jam`) otomatis dipangkas via jadwal harian `Prunable`. |
| `T6C-POS-PR2` | **`[BARU]`:** migrasi `create_pos_orders_and_variances_tables.php` (`pos_orders` dgn `tax_period_year`, `tax_period_month`, `tax_status`; `pos_order_items` dgn `dpp_multiplier_snapshot DECIMAL(12,8)`; `pos_payments` dgn `proof_status`; `pos_stock_variances` + FK `pos_order_id` pada `payment_intents`), `app/Models/{PosOrder,PosOrderItem,PosPayment,PosStockVariance}.php`, `tests/Feature/Pos/PosOrderModelsAndUlidTest.php` | 1. `PosOrder`, `PosPayment`, dan `PosStockVariance` memakai `HasPublicUlid`.<br/>2. `dpp_multiplier_snapshot` bertipe `DECIMAL(12,8)` identik `TaxDocumentLine` (`decimal:8`).<br/>3. Unique index `(company_id, client_idempotency_key)` aktif di MariaDB. |
| `T6C-POS-PR3` | **Eksisting:** `config/uploads.php` (purpose `pos_payment_proof` pada disk `export`, maks `5120 KB`, `jpg/jpeg/png/pdf`)<br/>**`[BARU]`:** migrasi `create_pos_refunds_tables.php` (`pos_refunds` & `pos_refund_items` — menggenapkan `10` tabel POS), `app/Models/{PosRefund,PosRefundItem}.php`, `tests/Feature/Pos/PosRefundModelsAndUploadRuleTest.php` | 1. `PosRefund` memakai `HasPublicUlid` dan mewajibkan kolom SoD `approved_by_user_id`.<br/>2. Purpose `pos_payment_proof` tervalidasi ketat oleh `UploadTokenRule`. |
| `T6C-POS-PR4` | **Eksisting:** `routes/api.php`, `routes/web.php`<br/>**`[BARU]`:** migrasi `add_pos_terminal_id_to_personal_access_tokens_table.php`, `routes/api/pos-v1.php`, `app/Http/Middleware/{RejectRestrictedTokenOnGeneralApi,EnsurePosTerminalContext}.php`, `app/Http/Controllers/Pos/V1/PosPkceAuthController.php`, `tests/Feature/Pos/PosPkceAuthAndTokenScopeRestrictionTest.php` | 1. PKCE wajib `S256`, klaim satu-kali atomik, allowlist ketat `redirect_uri` (`posclient://auth/callback` & loopback `http://127.0.0.1:{port}/auth/callback` RFC 8252), dan **melarang auto-redirect diam-diam** pada sesi browser aktif tablet bersama.<br/>2. `RejectRestrictedTokenOnGeneralApi` menolak token `pos:operate` / `pos_terminal_id !== null` dengan `403 pos.token_scope_restricted` di seluruh `/api/*` umum kecuali `/api/pos/v1/*` dan `/api/uploads*` khusus `purpose === 'pos_payment_proof'`. |
| `T6C-POS-PR5` | **`[BARU]`:** `app/Http/Controllers/Pos/V1/{PosBootstrapController,PosCatalogController}.php`, `tests/Feature/Pos/PosBootstrapAndCatalogTest.php` *(+ perluasan `routes/api/pos-v1.php` `[BARU di PR4]`)* | 1. Endpoint bootstrap & profil mengembalikan branding dinamis perusahaan/cabang tanpa merek hardcoded.<br/>2. Katalog mengembalikan harga `ProductPrice` V2, stok `warehouse_id` terminal, mode tracking lot/serial, & tarif `TaxRule` efektif. |
| `T6C-POS-PR6` | **`[BARU]`:** `app/Actions/Pos/{OpenPosShiftAction,RecordPosCashMovementAction,ClosePosShiftAction}.php`, `app/Http/Controllers/Pos/V1/PosShiftController.php`, `tests/Feature/Pos/PosShiftAndZReportJournalTest.php` *(+ perluasan `routes/api/pos-v1.php` `[BARU di PR4]`)* | 1. `ClosePosShiftAction` & `RecordPosCashMovementAction` me-resolve seluruh akun laci/lawan/setting (`11140`/`41850`/`52220`) via `ResolveControlAccountAction::resolveLeafCounterpart()` pada `$effectivePostingDate`.<br/>2. Selisih kas Z-Report di atas ambang menahan shift di `'closing_review'` dengan SoD `approved_variance_by_user_id !== cashier_user_id`. |
| `T6C-POS-PR7` | **`[BARU]`:** `app/Actions/Pos/{CreatePosOrderAction,ConfirmPosPaymentAction,AttachPosPaymentProofAction,PostPosOrderJournalAction}.php`, `app/Http/Controllers/Pos/V1/{PosOrderController,PosPaymentController}.php`, `tests/Feature/Pos/PosOnlineOrderAndDeferredProofTest.php` *(+ perluasan `routes/api/pos-v1.php` `[BARU di PR4]`)* | 1. Mendukung checkout online, *open bill*, tunai, QRIS dinamis (`PaymentGatewayManager`), split payment, serta endpoint susulan `POST /api/pos/v1/payments/{posPayment}/proof` (`UploadTokenRule('pos_payment_proof')` + `PromoteChunkedUploadAction`).<br/>2. `PostPosOrderJournalAction` me-resolve seluruh akun via `ResolveControlAccountAction` lintas `CoaVersion`. |
| `T6C-POS-PR8` | **`[BARU]`:** `app/Actions/Pos/SyncOfflinePosOrderAction.php`, `app/Http/Controllers/Pos/V1/PosOrderSyncController.php`, `tests/Feature/Pos/PosOfflineSyncAndStockVarianceTest.php` *(+ perluasan `routes/api/pos-v1.php` `[BARU di PR4]`)* | 1. *Sync-Never-Drops-Revenue*: saat stok/lot kurang **atau** bukti bayar belum terunggah (`proof_status = 'pending_upload'`), sync **tetap sukses `HTTP 200`**.<br/>2. Stok tersedia dipotong via `/home/ubuntu/erp/app/Services/StockPostingService.php` + `AllocateStockLotsService`, sisa `shortage_qty` masuk `pos_stock_variances` + `Cr 21160`.<br/>3. Sync melewati `PeriodClosing` memisahkan `effective_posting_date` GL vs Masa Pajak `transacted_at` (dan menandai `'late_period_review'` bila COA tahun baru belum terpetakan). |
| `T6C-POS-PR9` | **Eksisting:** `app/Services/Wms/AllocateStockLotsService.php` (dukungan `movement_type = 'pos_return'`)<br/>**`[BARU]`:** `app/Actions/Pos/{VoidPosOrderAction,RefundPosOrderAction}.php`, `app/Http/Controllers/Pos/V1/PosRefundVoidController.php`, `tests/Feature/Pos/PosVoidRefundSodAndLotReturnTest.php` *(+ perluasan `routes/api/pos-v1.php` `[BARU di PR4]`)* | 1. Kasir ditolak (`403`) melakukan void/refund tanpa otorisasi SoD supervisor berbeda user (`approved_by_user_id !== created_by`).<br/>2. Refund `product_return` memulihkan stok lot/serial ke `warehouse_id` toko secara akurat melalui `StockPostingService` + `AllocateStockLotsService` (`pos_return`). |
| `T6C-POS-PR10` | **Eksisting:** `app/Actions/Tax/CreateTaxInvoiceAction.php`, `app/Models/CoretaxExportTemplate.php`, `app/Services/Tax/CoretaxBatchDatasetResolver.php`, `app/Actions/Reports/TaxReconciliationReportAction.php`<br/>**`[BARU]`:** `app/Services/Tax/CoretaxDigunggungDataset.php`, `app/Actions/Pos/IssuePosTaxDocumentAction.php`, `tests/Feature/Pos/PosDigunggungB2bAndTaxReconciliationTest.php` | 1. `CreateTaxInvoiceAction::resolveSource()` mendukung `PosOrder::class` B2B; pesanan B2B yang terlambat sync melewati `PeriodClosing` tidak gagal `422` (`tax_status = 'pending_closed_period_review'`).<br/>2. `CoretaxBatchDatasetResolver::hasUnapprovedRule()` memverifikasi U6 atas `tax_rule_id` DTO `CoretaxDigunggungDataset`; pengurangan retur lintas masa pajak dijaga `DPP >= 0.00`.<br/>3. `TaxReconciliationReportAction` memuat `vat_output_digunggung` & *timing difference* GL vs SPT. |
| `T6C-POS-PR11` | **Eksisting:** `routes/api.php`<br/>**`[BARU]`:** `routes/api/pos-backoffice.php`, `app/Actions/Pos/ReconcilePosStockVarianceAction.php`, `app/Http/Controllers/Pos/PosStockVarianceController.php`, `tests/Feature/Pos/ReconcilePosStockVarianceModesTest.php` | 1. *Replenishment Mode* memakai `moved_at = max(now(), latest_moved_at_in_scope)` agar `StockPostingService::rebuildBalances()` tidak menimpa `unit_cost` historis, serta menjaga saldo GL `11300` 100% cocok dengan `StockMovement`.<br/>2. *Stocktake-Absorbed Mode* (`resolved_via_stocktake`) mereklasifikasi GL `21160` **tanpa** memotong `StockMovement` kedua (nol *double deduction*). |
| `T6C-POS-PR12` | **Eksisting:** `database/seeders/MenuSeeder.php`, `resources/js/lib/icon-map.ts`<br/>**`[BARU]`:** `app/Http/Controllers/Pos/PosBackofficeController.php`, `resources/js/pages/pos/terminals/index.tsx`, `resources/js/pages/pos/shifts/index.tsx`, `tests/Feature/Pos/PosBackofficeTerminalsAndShiftsTest.php` *(+ perluasan `routes/api/pos-backoffice.php` `[BARU di PR11]`)* | 1. Halaman Back-Office `shadcn-ui` untuk pengelolaan master `PosTerminal` dan audit Z-Report `PosShift` (termasuk persetujuan selisih kas SoD).<br/>2. `npm run check:menu-icons` = `0 missing`. |
| `T6C-POS-PR13` | **`[BARU]`:** `resources/js/pages/pos/variances/index.tsx`, `resources/js/components/pos/ReconcileStockVarianceDialog.tsx`, `tests/e2e/pos/pos-stock-variances.spec.ts` | 1. Antarmuka `shadcn-ui` antrean `PosStockVariance` dengan pemilihan eksplisit *Replenishment Mode* vs *Stocktake-Absorbed Mode* serta pantauan status pajak/bukti bayar tertunda. |
| `T6C-POS-PR14` | **`[BARU]`:** `database/seeders/DemoPosRetailSeeder.php`, `docs/user-guide-pos-retail.md`, `tests/Feature/Security/PosCrossTenantAndTerminalIsolationTest.php`, `tests/e2e/pos/pos-backoffice.spec.ts` | 1. Seeder realistis mencakup terminal, shift, transaksi Digunggung & B2B, refund SoD, serta kedua mode rekonsiliasi varians.<br/>2. Uji keamanan isolasi lintas perusahaan/cabang/terminal & Playwright E2E hijau. |
| `POS-CLIENT-W1..W3` *(Fork Repositori Mandiri Klien Flutter ERP POS — Opsi B)* | **Di repositori fork terpisah khusus klien white-label ERP POS (isolasi siklus rilis 100% dari produk UMKM):** `W1` inisialisasi repo fork + **penghapusan fisik permanen** ke-11 endpoint UMKM Kelompok (C), rute `/register`, skema `dokpos://`, dan seluruh aset/string merek lama + perbaikan 3 utang teknis (normalisasi enum status di `PosOrderAclMapper`, filter `userId`+`terminalId` `getPendingCount()`, enkapsulasi `KeyedLock`); `W2` entrypoint tunggal white-label + ACL `PosEndpointResolver` ke `/api/pos/v1` + PKCE S256 (`posclient://auth/callback` mobile & loopback `http://127.0.0.1:{ephemeral_port}/auth/callback` RFC 8252 desktop) + bootstrap branding dinamis `GET /api/pos/v1/bootstrap`; `W3` input opsional NPWP/NIK/NITKU B2B, *deferred proof upload* 2-fase ke `/api/uploads` + `/api/pos/v1/payments/{posPayment}/proof` (dengan reset sesi unggah otomatis saat `422` ganti shift), & build APK untuk `MobileAppRelease`. | 1. `rg -i 'dokfin\|dokpos\|gmedia'` pada **seluruh repositori fork klien POS ERP** = `0` hasil.<br/>2. `flutter analyze` & `flutter test --test-randomize-ordering-seed random` hijau pada repositori fork klien white-label ERP POS. |

### 7.3 Protokol Verifikasi & Skenario Uji Keamanan Wajib per PR

Setiap PR di `/home/ubuntu/erp` wajib lulus gerbang otomatis berikut sebelum merge:

```bash
# 1. Uji unit & fitur Pest (serial satu proses, dengan timeout sesuai AGENTS.md)
timeout 600 ./vendor/bin/sail test tests/Feature/PaymentGateway tests/Unit/PaymentGateway
timeout 600 ./vendor/bin/sail test tests/Feature/BusinessHealthCheck tests/Unit/BusinessHealthCheck
timeout 600 ./vendor/bin/sail test tests/Feature/Pos tests/Feature/Security

# 2. Analisis statis PHPStan / Larastan, format Duster hanya pada berkas PHP yang diubah
./vendor/bin/sail bin phpstan analyze
timeout 900 ./vendor/bin/sail bin duster fix $(rtk git diff --name-only origin/main...HEAD -- '*.php')

# 3. Pemeriksaan tipe TypeScript, audit ikon sidebar, dan audit kepatuhan Rule 0 & ULID
npm run types
npm run check:menu-icons
rg -i 'gmedia|dokfin|dokpos' app config database resources routes tests

# 4. E2E Playwright di host (Laravel di Sail, aset ter-build, tanpa public/hot)
bash scripts/e2e-full.sh tests/e2e/payment-gateways
bash scripts/e2e-full.sh tests/e2e/reports/business-health-check.spec.ts
bash scripts/e2e-full.sh tests/e2e/pos
```

**Empat Kelompok Uji Keamanan Wajib (`tests/Feature/Security/`):**
1. **Anti-IDOR Lintas `company_id`, `branch_id`, `pos_terminal_id`, & Isolasi Token `pos:operate`:** Pengguna/token dari Perusahaan A atau Cabang 1 mencoba membaca/membayar `PaymentIntent`, membuat/membaca/mengunduh PDF `BusinessHealthCheck` (`branch_id = null` oleh user non-`view_all_branches` maupun cabang lain), atau mengirim sync `PosOrder` atas `PosTerminal` milik Perusahaan B / Cabang 2 → wajib ditolak `403` atau `404` meski `ulid` valid diketahui. Token Sanctum terminal (`pos_terminal_id !== null` / `pos:operate`) wajib ditolak `403 pos.token_scope_restricted` pada seluruh `/api/*` umum dan pada `/api/uploads*` selain `purpose === 'pos_payment_proof'`.
2. **Pemalsuan Signature & Replay Webhook:** Pengiriman payload webhook dengan signature salah, karakter hex berbeda panjang, tipe JSON array pada field signature (*type juggling*), `configUlid` milik perusahaan lain, atau `provider_event_id` duplikat → wajib ditolak `401` (atau diabaikan idempoten pada duplikat sah) tanpa mutasi GL.
3. **Race Condition Double-Payment & Double-Sync:** Simulasi eksekusi berurutan/bersamaan `inquireStatus()` + `webhook()` pada `PaymentIntent` yang sama, serta pengiriman batch `POST /api/pos/v1/orders/sync` dengan `client_idempotency_key` berulang → jumlah `ArReceipt`, `PosOrder`, `StockMovement`, dan `JournalEntry` tepat `1`.
4. **Penegakan Segregation of Duties (SoD), Anti-SSRF PDF, & Anti-*Prompt Injection*:** Kasir tidak dapat menyetujui void/refund (`pos_refunds`) atau selisih kas Z-Report miliknya sendiri (`403`); template PDF BHC dengan tag `<img src="http://169.254.169.254/...">` maupun logo `.svg`/`.webp`/rusak tidak pernah melakukan koneksi jaringan keluar (`isRemoteEnabled => false`, `isPhpEnabled => false`, `chroot => base_path('public')`) dan tidak pernah error `500`; prompt AI Stage 2 BHC terbukti 0% PII dan tidak memuat field teks bebas `BusinessHealthCheck::$title`.

---

## 8. Dampak Skor Kompetitif Terukur & Catatan Keputusan Pemilik (*Owner Decision Gate*)

### 8.1 Proyeksi Dampak Jujur terhadap Skor 8 Dimensi (`erp-competitive-analysis.md` §4.1)

Tabel di bawah memisahkan secara tegas **skor empiris `v1.8.0`** (terbukti kode & uji di `main @ 6c6c7993`) dari **proyeksi pasca-implementasi blueprint ini `[projected]`**, tanpa mengklaim kenaikan pada dimensi yang berada di luar lingkup ketiga inisiatif ini (seperti `D3` buku paralel IFRS atau `D8` HA multi-node yang merupakan domain Track `5D`):

| # | Dimensi Kompetitif (Skala 1–10) | Baseline Empiris **`v1.8.0`** | Pasca-Blueprint Ini **`[projected]`** | Delta | Pembanding `[inferred]`: NetSuite / SAP / D365 BC / Odoo / HashMicro | Dasar Kenaikan Terukur & Batas Kejujuran |
|---|---|---:|---:|---:|---|---|
| **D1** | Kepatuhan regulasi & pajak Indonesia | **8** | **9** `[projected]` | **+1** | `4 / 5 / 5 / 6 / 8` | Menutup celah pajak ritel PKP Pedagang Eceran lewat agregasi native **Faktur Pajak Digunggung** CoreTax + snapshot `dpp_multiplier_snapshot` PMK 131/2024 di kasir berdampingan dengan `TaxInvoice` B2B bergerbang U6. |
| **D2** | Kedalaman fungsional keuangan & operasional | **7** | **8** `[projected]` | **+1** | `9 / 10 / 8 / 8 / 7` | Otomasi penuh pelunasan piutang VA/QRIS → `ArReceipt` → kliring `11130` → `BankReconciliation` batch, ditambah operasi ritel POS multi-gudang terintegrasi FEFO lot & Z-Report. |
| **D3** | Multi-entitas, multi-currency & konsolidasi | **6** | **6** `[projected]` | `0` | `10 / 10 / 8 / 7 / 5` | Tidak berubah; buku besar paralel multi-GAAP/IFRS penuh berada di luar lingkup rilis ini. |
| **D4** | TCO & ekonomi lisensi (tinggi = lebih murah) | **9** | **9** `[projected]` | `0` | `3 / 2 / 4 / 6 / 6` | Mempertahankan keunggulan **nol biaya per-seat** bahkan untuk ratusan terminal kasir cabang dan pengguna eksekutif BHC (kontras tajam terhadap lisensi per-user/per-POS box kompetitor SaaS `[inferred]`). |
| **D5** | Kedaulatan data & fleksibilitas deployment | **9** | **9** `[projected]` | `0` | `2 / 3 / 4 / 8 / 6` | Tetap 100% *single-stack on-premise* tanpa memaksa klien memasang broker/DB tambahan; konektor payment gateway murni opsional. |
| **D6** | AI tersemat & otomasi | **7** | **8** `[projected]` | **+1** | `7 / 8 / 7 / 5 / 5` | Menambah diagnostik direksi 6 dimensi / 24 indikator (*Two-Stage BHC*) dengan AI on-premise zero-PII, `BusinessHealthSummaryTool`, dan PDF rapat direksi instan tanpa ketergantungan cloud vendor. |
| **D7** | Ekosistem, integrasi & ekstensibilitas | **4** | **6** `[projected]` `*` | **+2** | `9 / 9 / 9 / 9 / 5` | `*` Dihitung bersama pengiriman portal/H2H Track `5B`: menghadirkan ekosistem pembayaran domestik VA/QRIS multi-penyedia dan ekosistem klien kasir multi-OS (Android/iOS/macOS/Windows). *(Untuk menembus `7–8` masih membutuhkan Track `6A` Custom Fields/Pivot BI dan konektor marketplace).* |
| **D8** | Kematangan operasional, HA & sertifikasi | **5** | **5** `[projected]` `**` | `0` | `9 / 10 / 9 / 7 / 6` | `**` Kenaikan `D8` menjadi `7` `[projected]` adalah hasil dari **Track `5D`** (blueprint HA multi-node Octane, isolasi bucket MinIO, kesiapan ISO 27001), bukan diklaim dari blueprint fitur ini. |
| | **Total Skor (Maks. 80)** | **55** | **60** `[projected]` | **+5** | `53 / 57 / 54 / 56 / 48` | *(Potensi mencapai `62–64` `[projected]` pada penutupan penuh seluruh track `v1.9.0`–`v2.0.0`).* |

### 8.2 Owner Decision Gate — Catatan Keputusan Terkunci (`2026-12-10`, Issue [#1192](https://github.com/gmedia/erp/issues/1192))

Seluruh **6 Decision Gate** pra-implementasi telah diputuskan dan dikunci secara resmi oleh pemilik pada **`2026-12-10`** (Issue [#1192](https://github.com/gmedia/erp/issues/1192)) dengan rekam ketetapan yang mengikat seluruh PR berikut:

| Gate | Area Keputusan | Putusan Resmi Pemilik (`2026-12-10`, [#1192](https://github.com/gmedia/erp/issues/1192)) | Ketetapan Arsitektural & Teknis yang Mengikat |
|---|---|---|---|
| **#1** | Pembukaan Terbatas Non-Goal POS (`Track 6C`) | **Disetujui** | POS dibuka secara terbatas khusus untuk **kasir ritel cabang internal perusahaan pengguna ERP on-premise** melalui backend native `/api/pos/v1` (`T6C-POS-PR1..14`); penjualan atau penyediaan POS standalone/SaaS publik tetap ditolak. |
| **#2** | Tata Letak Repositori Klien Flutter POS | **Dipilih Opsi B — Fork Repositori Terpisah** | Klien Flutter POS dikelola dalam **repositori fork mandiri khusus klien *white-label* ERP POS** (bukan Opsi A *dual-flavor* di satu repo), menjamin isolasi siklus rilis 100% dari produk UMKM serta penghapusan fisik permanen ke-11 endpoint UMKM Kelompok (C), rute `/register`, skema `dokpos://`, dan seluruh aset/string merek lama (`rg -i 'dokfin\|dokpos\|gmedia'` = `0`). |
| **#3** | Driver Awal Payment Gateway (`Track 5B`) | **Disetujui** | **Xendit** dan **Duitku** ditetapkan sebagai 2 driver adapter opsional tahap pertama di balik `PaymentGatewayDriver` (`T5B-PG-PR1..7`, nonaktif secara bawaan `is_active = false`, bebas dari inti ERP), dengan kebijakan default pembebanan biaya MDR `fee_bearing_mode = 'merchant'` ke akun beban daun `52210`. |
| **#4** | Kebijakan Akuntansi Stok Offline POS | **Disetujui** | Mengunci prinsip ***Sync-Never-Drops-Revenue*** dengan akun liabilitas kliring daun `21160 POS Inventory Shortage Clearing` + antrean `pos_stock_variances` (tanpa menolak transaksi kasir offline dengan HTTP `422` dan tanpa `ProductLot` negatif), diselesaikan supervisor gudang melalui 2 mode eksplisit (*Replenishment Mode* vs *Stocktake-Absorbed Mode*). |
| **#5** | Pustaka Render PDF Direksi BHC | **Disetujui** | Menyetujui penambahan `dompdf/dompdf` (`^3.1`) di `/home/ubuntu/erp/composer.json` dengan opsi keamanan terkunci `isRemoteEnabled => false`, `isPhpEnabled => false`, dan `chroot => base_path('public')` (100% self-hosted tanpa Chromium headless eksternal). |
| **#6** | Strategi Mobile `Track 5C-2` | **Disetujui** | Mempertahankan **Capacitor v8 + React `shadcn-ui`** untuk aplikasi pendamping ERP umum (tidak menulis ulang UI ERP ke Flutter `shared/components`), **menolak `inhouse-codepush` (`binary_patch`)** demi kepatuhan Apple App Store Guideline 2.5.2 dan stabilitas produksi, serta mempertahankan distribusi APK Android privat via `MobileAppRelease`. |
