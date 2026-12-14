# Panduan Rollout, Operasional On-Premise, & Tata Kelola Kepatuhan (Fase 1+)

> **Status:** Panduan Operasional & Implementasi Kanonis  
> **Baseline Audit Kode:** `HEAD a57cc6bcab45367d9e1e8b89d2a34a784d007630` (`v1.4.0`)  
> **Rujukan Induk:** [module-priority-roadmap.md](./module-priority-roadmap.md) | [platform-differentiation-strategy.md](./platform-differentiation-strategy.md) | [phase-1a-tax-coretax-blueprint.md](./phase-1a-tax-coretax-blueprint.md) | [phase-1b-o2c-pricing-blueprint.md](./phase-1b-o2c-pricing-blueprint.md)  
> **Dokumen Operasional Terkait:** [deployment.md](../deployment.md) | [high-availability-blueprint.md](../operations/high-availability-blueprint.md) | [user-guide-backup.md](../user-guide-backup.md) | [upgrade-period-lock.md](../upgrade-period-lock.md) | [upgrade-aging-as-of-journal-discount.md](../upgrade-aging-as-of-journal-discount.md) | [user-guide-inter-branch-clearing.md](../user-guide-inter-branch-clearing.md)

---

Dokumen ini menjadi buku pedoman resmi bagi tiga persona operasional pada instalasi ERP on-premise sejak rilis baseline `v1.4.0` menuju aktivasi penuh Fase 1 (Track 1A Tax Engine & Coretax + Track 1B O2C & Pricing) dan kesiapan Fase 2–3:

- **Konsultan Implementasi / Tenant Setup (`U4`)**: aktivasi klien baru netral merek, konfigurasi identitas pajak, akun GL, daftar harga, saldo awal, serta template ekspor Coretax.
- **IT Ops On-Premise (`U5`)**: standar upgrade aditif zero-downtime dari `v1.4.0`, backup pra-upgrade & rollback, arsitektur stateless **Laravel Octane**, tuning kapasitas skala target, tata kelola biaya LLM, dan pengerasan jaringan.
- **Konsultan Pajak / Auditor Eksternal Read-Only (`U6`)**: profil izin baca-saja, daftar periksa rekonsiliasi DJP/GL, verifikasi `PeriodClosing` & jejak audit `AuditLogController`, serta gerbang tanda tangan wajib sebelum pelaporan produksi.
- **Tata Kelola UU PDP & UU KUP**: klasifikasi PII lintas fase dan aturan pengecualian retensi wajib 10 tahun.

---

## 1. Panduan Konsultan Implementasi / Tenant Setup (`U4`)

### 1.1 Urutan Aktivasi Klien On-Premise Baru (100% Netral Merek)

Seluruh instalasi baru **wajib** 100% bebas *hardcode* merek, domain, atau logo korporat sesuai prinsip on-premise multi-perusahaan:

1. **Inisialisasi Environment & Layanan Dasar:**
   - Salin dan siapkan `.env` menggunakan `scripts/setup-env.sh` (menjaga `HOST_IP=127.0.0.1`, mengisi `AWS_SECRET_ACCESS_KEY` lokal jika belum terisi, serta mengatur port forward tanpa bentrok).
   - Atur `APP_NAME` pada `.env` secara generik atau sesuai nama instalasi klien, serta `APP_URL` menggunakan domain klien (contoh netral: `https://erp.perusahaan.contoh` atau `https://erp.example.com`).
   - Pastikan bucket object storage MinIO/S3 aktif (`scripts/minio-bucket.sh` untuk lingkungan lokal/Sail atau konfigurasi bucket produksi agar `FILESYSTEM_DISK=s3` berfungsi normal untuk lampiran, logo, ekspor Coretax, dan backup).
2. **Pengisian Identitas Perusahaan Data-Driven (`Setting`):**
   - Jangan pernah mengubah kode sumber untuk memasang nama atau logo klien. Seluruh UI, notifikasi (`app/Notifications/GenericAppNotification.php`), otentikasi (`app/Http/Controllers/Api/AuthController.php`), dan slug aplikasi mobile (`app/Http/Controllers/MobileAppController.php`) membaca:
     - `Setting::get('company_name')` (fallback `config('app.name')`, di-cache pada kunci `app.company_name` dan otomatis di-invalidate oleh `app/Models/Setting.php` saat disimpan).
     - `Setting::get('company_logo_path')` (diunggah lewat **Admin Settings** -> `app/Http/Controllers/Admin/AdminSettingController.php` ke object storage).
   - Jika klien memakai aplikasi Android Capacitor, bangun APK per klien melalui alur netral [mobile-multi-company-build.md](../mobile-multi-company-build.md) tanpa menyertakan nama merek atau kredensial ke repositori.
   - Siapkan akun administrator awal memakai domain placeholder netral saat uji coba/pelatihan (mis. `admin@perusahaan.contoh` atau `pajak@example.com`), lalu ganti dengan email operasional resmi klien sebelum serah terima produksi.
3. **Pembekuan Stub `App\Models\Company`:**
   - Pada Fase 1–3, sistem berjalan sebagai **1 perusahaan multi-cabang** dengan penyeimbang otomatis akun kliring **`1999-IBC`** ([user-guide-inter-branch-clearing.md](../user-guide-inter-branch-clearing.md)). Jangan membuat atau mengaktifkan antarmuka *tenant switcher* di atas stub `App\Models\Company` sebelum Fase 4.
4. **Struktur Cabang, Gudang, dan Tahun Fiskal:**
   - Buat seluruh `Branch` dan `Warehouse` operasional (`10–50` cabang/gudang pada profil target).
   - Tetapkan `FiscalYear` aktif dan tautkan ke `CoaVersion` aktif (`app/Models/CoaVersion.php`) sebelum transaksi maupun saldo awal dimasukkan.

### 1.2 Pengisian Master Identitas Pajak (NPWP 16-Digit / NIK / NITKU 22-Digit & Status PKP)

Untuk mendukung penerbitan Faktur Pajak, Bukti Potong, dan ekspor XML/CSV Coretax DJP pada Track 1A ([phase-1a-tax-coretax-blueprint.md](./phase-1a-tax-coretax-blueprint.md)):

| Entitas Master | Field Pajak Aditif `(planned)` | Aturan Pengisian Konsultan (`U4`) |
|---|---|---|
| **Cabang (`branches`)** | `npwp_16` (NPWP 16-digit), `nitku_22` (NITKU 22-digit TKU cabang), `is_pkp`, `tax_office_code` (kode KPP), `tax_address` | Isi `npwp_16` perusahaan dan **`nitku_22` spesifik per cabang/TKU** (plus `tax_office_code` & `tax_address`) agar transaksi penerbitan Faktur Pajak per cabang memakai identitas TKU yang valid di Coretax. |
| **Pelanggan (`customers`)** | `npwp_16` (NPWP 16-digit), `nik` (NIK 16-digit OP), `nitku_22` (NITKU 22-digit TKU pembeli), `is_pkp`, `pkp_number`, `pkp_registered_at`, `tax_address` | Wajib validasi format 16 digit untuk `npwp_16` / `nik` wajib pajak dalam negeri; isi `nitku_22` 22-digit untuk pelanggan berlokasi cabang (TKU pembeli) serta `pkp_number` dan `pkp_registered_at` bila `is_pkp = true`. |
| **Pemasok (`suppliers`)** | `npwp_16`, `nik`, `nitku_22`, `is_pkp`, `pkp_number`, `pkp_registered_at`, `tax_address` | Tentukan status PKP (`is_pkp`, `pkp_number`, `pkp_registered_at`) sebagai penentu PPN Masukan dapat dikreditkan vs tidak, lengkapi `npwp_16`/`nik`/`nitku_22`, serta tautkan aturan PPh (`tax_groups` `(planned)` / `tax_rules` `(planned)`) untuk konsistensi pemotongan PPh 23 / 4(2) / 22 di `SupplierBill` dan `ApPayment`. |

> **Catatan Kepatuhan Format:** Konsultan implementasi wajib memverifikasi kelengkapan identitas pajak pelanggan dan pemasok sebelum *cutover* agar tidak menghasilkan penolakan saat impor XML/CSV di portal Coretax DJP.

### 1.3 Konfigurasi Akun GL Pajak & O2C (`tax_rules.account_id`, `Setting`, & `ResolveControlAccountAction`)

Pemisahan tegas antara **konfigurasi akun operasional** dan **fallback migrasi COA** wajib dipahami oleh konsultan implementasi:

1. **Akun Pajak per Aturan Pajak (`tax_rules.account_id` `(planned)`):**
   - Setiap baris aturan pada `tax_rules` `(planned)` (PPN Keluaran, PPN Masukan, Utang/Piutang PPh 23, PPh 4(2), PPh 22, dengan rentang `effective_from` / `effective_to`) menunjuk langsung ke `account_id` pada `CoaVersion` aktif.
   - Jangan pernah menanam kode tarif pajak (mis. `11%`, `12%`, atau `DPP Nilai Lain 11/12`) maupun kode akun pajak secara keras di kode PHP.
2. **Akun Kontrol & Operasional di `Setting` (`group='accounting'`):**
   - Akun-akun sistem lintas modul disimpan di tabel `settings` dengan `group = 'accounting'` (pola seperti `asset_disposal_gain_account_id`, `asset_disposal_loss_account_id`, dan `inventory_in_transit_account_id` pada `database/seeders/CoaSeeder.php`), serta akun kliring antar-cabang `1999-IBC`.
   - Untuk O2C Track 1B (`SalesOrder`, `DeliveryOrder`, `CustomerInvoice`, `SalesReturn`, `CreditNote`), verifikasi seluruh akun pendapatan, HPP/COGS, persediaan, uang muka pelanggan, serta diskon penjualan (`41900` untuk AR `discount_given`, `51900` untuk AP `discount_taken` sesuai `../upgrade-aging-as-of-journal-discount.md`).
3. **Peran `ResolveControlAccountAction` dan `AccountMapping`:**
   - Mesin auto-posting (`app/Actions/AccountingPosting/ResolveControlAccountAction.php`) mencari `CoaVersion` aktif yang tertaut ke `FiscalYear` tanggal jurnal (atau satu-satunya `CoaVersion` aktif jika berlaku lintas tahun) untuk me-resolve akun kontrol (mis. AR `11200`, AP `21100`).
   - **Penegasan Arsitektur (`AccountMapping`):** `app/Models/AccountMapping.php` (`account_mappings`) **hanya digunakan sebagai fallback resolusi akun kontrol saat terjadi migrasi historis lintas `CoaVersion`** (bila kode akun kontrol terbaru belum ada di `CoaVersion` lama pada tanggal jurnal yang diperiksa, dan harus memiliki padanan tunggal agar tidak ambigu). **`AccountMapping` BUKAN mekanisme konfigurasi akun pajak atau akun O2C harian** — konfigurasi harian wajib memakai `tax_rules.account_id` `(planned)` dan `Setting` (`group='accounting'`).

### 1.4 Aktivasi `ProductPrice` V2, Impor Saldo Awal, & Template Ekspor Coretax

1. **Aktivasi Daftar Harga `ProductPrice` V2:**
   - Tabel `product_prices` dan model `app/Models/ProductPrice.php` (`product_id`, `customer_category_id`, `price`, `effective_from`, `effective_until`) sudah tersedia di `v1.4.0` sebagai stub dan diaktifkan penuh pada Track 1B ([phase-1b-o2c-pricing-blueprint.md](./phase-1b-o2c-pricing-blueprint.md)) dengan ekstensi aditif opsional (cabang, kuantitas minimum bertingkat, mata uang IDR pada Fase 1, serta penanda harga inklusif/eksklusif pajak).
   - Konsultan mengunggah matriks harga per kategori pelanggan dan periode berlaku sebelum menerbitkan `SalesQuotation` atau `SalesOrder`.
2. **Impor Saldo Awal AR, AP, dan Stok Berbasis `stock_movements.warehouse_id`:**
   - **Saldo Awal Stok:** tabel lama `product_stocks` telah dihapus (`database/migrations/2026_05_24_000929_drop_product_stocks_table.php`). Seluruh saldo awal kuantitas dan biaya rata-rata bergerak (*moving average cost*) wajib diimpor ke `stock_movements` (`app/Models/StockMovement.php`) per **`warehouse_id`** (`movement_type = adjustment_in`, mengisi `balance_after` dan `average_cost_after`) agar selaras dengan reservasi stok O2C dan jurnal persediaan GL.
   - **Saldo Awal AR/AP:** entri saldo awal faktur terbuka per pelanggan (`CustomerInvoice` standalone dengan tanggal sebelum *cutover*) dan pemasok (`SupplierBill`) wajib disinkronkan nilainya dengan saldo pembukaan akun kontrol AR (`11200`) / AP (`21100`) pada Trial Balance pembukaan, serta ditandai apakah transaksi pembukaan tersebut masih memiliki kewajiban faktur pajak atau sudah dilaporkan pada sistem lama.
3. **Pemilihan Template Ekspor Coretax Bertanggal Efektif:**
   - Pilih paket template XML/CSV Coretax (`coretax_export_templates` `(planned)`) yang sesuai dengan periode fiskal aktif dan skema DJP terkini (Faktur Pajak Keluaran, Retur, maupun Bukti Potong Unifikasi).
   - Pastikan **konsultan pajak (`U6`)** menandatangani daftar periksa validasi pada Bagian 3.3 sebelum template dan `tax_rules` ditandai siap produksi.

---

## 2. Panduan IT Ops On-Premise (`U5`)

### 2.1 Standar Upgrade Aditif Zero-Downtime dari `v1.4.0`

Mengikuti konvensi rilis teruji di [upgrade-period-lock.md](../upgrade-period-lock.md) dan [upgrade-aging-as-of-journal-discount.md](../upgrade-aging-as-of-journal-discount.md), seluruh peningkatan dari `v1.4.0` ke rilis Fase 1A/1B wajib **aditif penuh** (*zero destructive rewrite*):

1. **Prinsip Migrasi Skema Aman:**
   - Tabel baru (`tax_groups`, `tax_rules`, `tax_document_lines`, `tax_invoices`, `withholding_tax_slips`, `coretax_export_batches`, `coretax_export_templates`, `document_sequences`, `sales_quotations`, `sales_orders`, `stock_reservations`, `delivery_orders`, `sales_returns` `(planned)`) ditambahkan tanpa mengubah atau menghapus data historis.
   - Penambahan kolom pada tabel eksisting (`customers`, `suppliers`, `branches`, `customer_invoices`, `supplier_bills`, `ar_receipts`, `ap_payments`) hanya menggunakan kolom `nullable` atau bernilai bawaan aman tanpa `ALTER` pengunci tabel berat (*table lock*) yang berkepanjangan.
2. **Jaminan Kompatibilitas Mundur `v1.4.0`:**
   - **Sinkronisasi `tax_amount` & Standalone `CustomerInvoice`:** kolom `tax_amount` pada tabel transaksi AR/P2P tetap dipertahankan dan diisi otomatis dari kalkulasi baris pajak Track 1A. Pembuatan `CustomerInvoice` (`app/Models/CustomerInvoice.php`) dan `CreditNote` secara *standalone* tetap didukung penuh (`sales_order_id` dan `delivery_order_id` bersifat `nullable` `(planned)`).
   - **Dual-Mode Jurnal `tax_document_lines` `(planned)`:** action auto-posting (`PostCustomerInvoiceJournalAction`, `PostSupplierBillJournalAction`, `PostCreditNoteJournalAction`) memeriksa keberadaan `tax_document_lines` `(planned)`. Jika dokumen berasal dari masa `v1.4.0` (atau transaksi tanpa baris pajak terpisah), sistem tetap memposting `item->line_total` langsung ke akun item terhadap kontrol AR `11200` / AP `21100` tanpa mengubah angka buku besar masa lalu. Hanya dokumen baru yang memiliki `tax_document_lines` `(planned)` yang memecah baris nilai dasar komersial (`base_amount`, bukan `dpp_amount` saat `DPP Nilai Lain`) dan baris akun pajak (`tax_rules.account_id` `(planned)`).
   - **Penguncian Periode & Diskon Aging:** seluruh aturan [upgrade-period-lock.md](../upgrade-period-lock.md) (penolakan `422` untuk tanggal pada `PeriodClosing` berstatus `closed`) dan [upgrade-aging-as-of-journal-discount.md](../upgrade-aging-as-of-journal-discount.md) (diskon `41900`/`51900` hanya mengurangi sisa bila terjurnal) tetap berlaku tanpa regresi.

### 2.2 Prosedur Backup Wajib Pra-Upgrade & Rencana Rollback Aman

Sebelum menjalankan `docker/dist/scripts/deploy.sh` atau `php artisan migrate --force` untuk upgrade versi, IT Ops **wajib** menyelesaikan cadangan dua lapis berikut:

#### A. Backup Wajib Pra-Upgrade
1. **Pastikan Tidak Ada Proses Penutupan Periode Aktif:** pastikan tidak ada proses `PeriodClosing` (`ClosePeriodAction` / `ReopenPeriodAction`) atau batch ekspor Coretax yang sedang berjalan.
2. **Arsip Database Aplikasi (`backup:run`):**
   - Jalankan `php artisan backup:run --only-db` (di produksi melalui kontainer scheduler/app, atau `./vendor/bin/sail artisan backup:run` di uji lokal) sesuai [user-guide-backup.md](../user-guide-backup.md).
   - Verifikasi arsip terbaru (`db-dumps/mariadb-<koneksi>.sql.gz`) berhasil ditulis ke bucket object storage (`FILESYSTEM_DISK=s3`) dan berukuran `> 0` byte. Jika `BACKUP_ARCHIVE_PASSWORD` aktif, pastikan kata sandi arsip tercatat di pengelola kata sandi tim IT Ops.
3. **Snapshot Tambahan MariaDB & MinIO (Kritis):**
   - Sesuai [user-guide-backup.md](../user-guide-backup.md) §1 & §9, `backup:run` **tidak** mencadangkan berkas object storage (lampiran faktur, foto, hasil ekspor XML/CSV Coretax).
   - Oleh karena itu, IT Ops **wajib** mengambil snapshot volume/VM MariaDB **dan** snapshot/mirror bucket MinIO (mis. `mc mirror` ke bucket/lokasi cadangan terpisah) sebelum migrasi skema dijalankan.
4. **Catat Tag Image Sebelumnya:** catat digest/tag `${APP_IMAGE}` versi berjalan (mis. `v1.4.0`) agar rollback dapat menunjuk tag yang persis sama.

#### B. Rencana Rollback Aman Tanpa Kehilangan Data
1. **Kondisi Gagal Saat Migrasi / Smoke Test Pra-Cutover (Belum Ada Transaksi Baru):**
   - Hentikan sementara layanan `app`, `queue`, `scheduler`, dan `assistant-queue`.
   - Pulihkan dump MariaDB pra-upgrade ke database (mengikuti langkah pemulihan [user-guide-backup.md](../user-guide-backup.md) §8, diuji lebih dulu jika memungkinkan) dan kembalikan snapshot MinIO bila ada perubahan berkas.
   - Deploy ulang `${APP_IMAGE}` versi sebelumnya (`v1.4.0`), bersihkan cache Valkey (`php artisan config:clear && php artisan cache:clear`), lalu verifikasi `/system-health` hijau.
2. **Kondisi Rollback Aplikasi Setelah Ada Transaksi Berjalan (Zero Data Loss):**
   - Karena seluruh migrasi Fase 1 bersifat **aditif** (tidak menghapus kolom atau tabel `v1.4.0`), **jangan menjalankan `migrate:rollback` yang bersifat destruktif** jika transaksi produksi baru sudah tercatat setelah upgrade.
   - Kembalikan kontainer `app`, `queue`, dan `scheduler` ke image versi stabil sebelumnya bila diperlukan untuk mengembalikan perilaku kode, pertahankan skema database tetap utuh sehingga tidak ada baris `journal_entries`, `customer_invoices`, atau `stock_movements` yang hilang, lalu selesaikan koreksi *hotfix* ke depan.
   - Catatan khusus sesuai [upgrade-period-lock.md](../upgrade-period-lock.md): rollback kode tidak membatalkan jurnal pembalik penutupan periode maupun entri buku besar yang sudah terposting secara sah.

### 2.3 Persyaratan Stateless Laravel Octane (`octane:swoole` 2×2), Cache Valkey, & Antrean

Sesuai [deployment.md](../deployment.md) dan `docker-compose.dist.yml`, topologi produksi menjalankan **4 layanan terpisah** dengan image aplikasi yang sama:

| Layanan | Perintah Produksi | Replika | Aturan Stateless & Operasional |
|---|---|---|---|
| `app` | `php artisan octane:swoole --host=0.0.0.0 --port=80 --workers=2 --max-requests=500` | `2` (`deploy.replicas: 2`, total 4 worker Swoole) | Dilarang menyimpan state bisnis, file ekspor Coretax, atau *stream buffer* di memori worker PHP maupun disk lokal kontainer. |
| `queue` | `php artisan queue:work --queue=default --sleep=3 --tries=3 --max-time=3600` | `>= 1` | Menangani job asinkron ERP, heartbeat `/system-health`, serta pembuatan batch ekspor XML/CSV Coretax `(planned)` langsung ke MinIO (`FILESYSTEM_DISK=s3`). |
| `scheduler` | `php artisan schedule:work` | **Tepat `1`** | Menjaga tugas terjadwal (`backup:run` 01:30, `backup:clean` 02:30, heartbeat, `assistant:prune`) tidak dieksekusi ganda. |
| `assistant-queue` | `php artisan queue:work assistant --queue=assistant --sleep=3 --tries=1 --timeout=120 --max-time=3600` | `1` (profil `assistant`) | Terisolasi dari antrean `default`; `--tries=1` & `--timeout=120` mencegah eksekusi ulang panggilan LLM yang lambat. `0` kontainer bila profil nonaktif. |

**Kepatuhan Wajib untuk Fitur Baru Fase 1–2 pada Octane:**
- **Invalidasi Cache Valkey untuk `tax_rules` `(planned)`:** setiap perubahan/aktivasi `tax_rules` `(planned)` wajib meng-invalidate kunci cache Valkey terpusat (serupa mekanisme `cache()->forget(...)` pada `app/Models/Setting.php`), bukan cache *in-memory* per worker Swoole, agar keempat worker `app` dan worker `queue` langsung membaca aturan pajak terbaru secara konsisten.
- **Ekspor XML/CSV Coretax Asinkron ke MinIO:** generator Coretax dilarang merakit puluhan ribu baris faktur secara sinkron di dalam request HTTP Octane (berisiko *worker starvation* dan melewati `max_execution_time=30`). Request UI hanya mengantrekan job ke `queue:work --queue=default`, menulis berkas hasil ke object storage MinIO (`s3`), dan menyajikan tautan unduh bertanda tangan / privat ke pengguna.
- **Kesamaan Environment Storage & Antrean:** pastikan `QUEUE_CONNECTION` (mis. `redis` untuk Valkey atau `database`), `FILESYSTEM_DISK=s3`, dan variabel `AWS_*` identik di `.env.production` untuk seluruh layanan (`app`, `queue`, `scheduler`, dan `assistant-queue`).
- **Topologi multi-node:** arsitektur referensi lebih dari satu node, matriks variabel lingkungan wajib, prosedur rolling deploy, dan checklist kesiapan produksi dirinci di [high-availability-blueprint.md](../operations/high-availability-blueprint.md).
  - **See also:** [ha-blueprint.md](../ops/ha-blueprint.md) (#1372) — runbook operasi multi-node: skenario kegagalan, rolling deploy, dan checklist verifikasi HA.

### 2.4 Tuning Indeks & Paginasi untuk Profil Skala Target

Seluruh kueri, migrasi indeks, dan endpoint daftar wajib memenuhi batas kapasitas target pada [module-priority-roadmap.md](./module-priority-roadmap.md) §6.1:

| Parameter Skala Target | Batas Desain | Praktik Tuning Indeks, Paginasi, & Retensi untuk IT Ops / Engineering |
|---|---|---|
| **Cabang / Gudang** | `10–50` unit | Gunakan indeks komposit berawalan `(branch_id, ...)` pada dokumen O2C/pajak dan `(warehouse_id, product_id, moved_at)` pada `stock_movements`; pastikan `BranchScopeResolver` menyaring berdasarkan daftar `branch_id` terindeks. |
| **Katalog Produk (SKU)** | `5.000–50.000` (`5k–50k`) | Indeks `(product_id, customer_category_id, effective_from, effective_until)` pada `product_prices`; wajib paginasi server-side (hindari memuat seluruh katalog ke memori browser atau worker Octane). |
| **Pengguna Serentak** | `50–300` *concurrent users* | Gunakan Valkey untuk cache `tax_rules` `(planned)`, `Setting`, `AssistantTurnLock`, dan `AssistantTurnStreamBuffer`; kunci `document_sequences` `(planned)` memakai transaksi pendek berindeks unik `(company_id, branch_id, document_type, period_key)` guna menghindari *deadlock* MariaDB. |
| **Volume Dokumen Bulanan** | `<= 50.000` (`<=50k`) baris/bulan | Jalankan ekspor laporan besar (`AuditLogController::export`, laporan aging/GL, batch Coretax) melalui antrean atau streaming query bertahap (*chunking*), bukan `->get()` penuh di memori. |
| **Retensi Wajib UU KUP** | **10 tahun** | Atur `audit_log_retention_days` (`app/Actions/AuditLog/PruneAuditLogAction.php`) serta retensi backup tahunan (`Pengaturan Admin > Backup`, rentang `0–10` tahun di [user-guide-backup.md](../user-guide-backup.md)) dan indeks partisi/arsip berbasis tanggal transaksi (`entry_date`, `invoice_date`, `moved_at`) agar riwayat 10 tahun tetap memenuhi kewajiban hukum tanpa memperlambat kueri bulan berjalan. |

### 2.5 Tata Kelola Biaya LLM, Keamanan `ASSISTANT_ALLOW_CLOUD`, & Akses SSH Tunnel

#### A. Tata Kelola Biaya & Batas Token LLM (BYO / Self-Hosted)
Pada baseline observasi live `v1.4.0`, percakapan operasional Asisten AI mengonsumsi **`10k–12k tokens_in` per giliran** (dipicu oleh `HISTORY_LIMIT = 12`, batas konteks `16000` karakter di `app/Services/Assistant/AssistantOrchestrator.php`, injeksi seluruh skema tool F1, dan `SearchUserGuideTool::DEFAULT_LIMIT = 5`). Untuk menekan biaya API *Bring Your Own (BYO) LLM* maupun beban GPU *self-hosted* menuju target Fase 2 **`<=3k–4k tokens_in` per giliran**:
- Gunakan konfigurasi kuota melalui `app/Services/Assistant/Guard/AssistantUsageTracker.php` dan pengaturan Admin:
  - `assistant_max_context_units` (batasi jendela riwayat & panjang konteks masuk).
  - `assistant_max_output_units` (batasi panjang keluaran per giliran).
  - `assistant_daily_budget_units` (terapkan *soft warning* di `80%` anggaran harian dan *hard cap* per pengguna/instalasi di tabel `assistant_usage_daily`).
- Pantau ringkasan pemakaian harian melalui endpoint admin Asisten AI (`routes/api/assistant.php`) sebelum membuka mode SSE atau F2 Draft Actions pada Fase 2.

#### B. Kebijakan Keamanan `ASSISTANT_ALLOW_CLOUD` (`AssistantUrlGuard`)
- Nilai bawaan pada `config/assistant.php` adalah **`ASSISTANT_ALLOW_CLOUD=false`**, yang ditegakkan secara ketat oleh `app/Services/Assistant/Llm/AssistantUrlGuard.php`:
  - **Saat `false` (Default On-Premise Penuh):** hanya mengizinkan alamat loopback (`127.0.0.1`, `::1`, `localhost`), alamat jaringan privat (RFC 1918, ULA IPv6, link-local), atau hostname layanan internal Docker tanpa titik (mis. `llm`, `ollama`). Seluruh endpoint internet publik ditolak guna mencegah kebocoran data dan SSRF.
  - **Saat `true` (BYO Cloud LLM Opt-In):** hanya aktif jika admin mengizinkan secara eksplisit, wajib memakai skema **HTTPS**, dan peristiwa pengaktifannya dicatat ke **Security Log**, dengan `app/Services/Assistant/PersonPseudonymizer.php` tetap menyamarkan nama orang menjadi token `P1`, `P2`, dst. sebelum payload keluar dari server.

#### C. Akses Administrasi Aman via SSH Tunnel (Tanpa Ekspos Port Infrastruktur)
Sesuai aturan keamanan infrastruktur `AGENTS.md`:
- Pastikan `HOST_IP=127.0.0.1` pada `.env` (port yang dipublish Docker melewati aturan UFW jika `HOST_IP` dibiarkan kosong!).
- Verifikasi dengan `docker ps --format '{{.Ports}}'` bahwa port aplikasi, MariaDB, Valkey, dan MinIO **tidak pernah** terbuka ke `0.0.0.0` pada jaringan publik.
- Akses remote administrator dari laptop wajib menggunakan **SSH tunnel**:
  ```bash
  ssh -N -L 8082:127.0.0.1:<APP_PORT> -L 9000:127.0.0.1:9000 <user>@<host>
  ```
  *(Tambahkan `-L <VITE_PORT>:127.0.0.1:<VITE_PORT>` hanya pada lingkungan pengembangan yang menjalankan Vite dev dan memiliki berkas `public/hot`; hentikan Vite dev sebelum uji E2E atau produksi).*

---

## 3. Panduan Konsultan Pajak / Auditor Eksternal Read-Only (`U6`)

### 3.1 Profil Izin Read-Only Audit & Pelaporan

Peran `Auditor Eksternal / Konsultan Pajak (U6)` **dilarang keras** memiliki izin tulis (`.create`, `.edit`, `.delete`, `.approve`) maupun izin pembukaan/penutupan periode (`period_closing.create`, `period_closing.edit`). Susun peran read-only memakai izin aktual dari `database/seeders/PermissionSeeder.php` ditambah izin baca modul pajak Fase 1A `(planned)`:

| Kelompok Akses | Nama Izin (`PermissionSeeder.php` & Ekstensi Fase 1A) | Tujuan Pemeriksaan Auditor (`U6`) |
|---|---|---|
| **Laporan Keuangan & GL** | `general_ledger_report`, `trial_balance_report`, `balance_sheet_report`, `income_statement_report`, `cash_flow_report`, `comparative_report`, `financial_dashboard`, `period_closing` (tanpa `.create`/`.edit`) | Memeriksa saldo akun pajak (PPN Masukan, PPN Keluaran, Utang/Piutang PPh), buku besar, dan status tutup periode. |
| **Piutang & Utang (AR/AP)** | `customer_invoice`, `ar_receipt`, `credit_note`, `ar_aging_report`, `ar_outstanding_report`, `customer_statement_report`, `supplier_bill`, `ap_payment`, `ap_aging_report`, `ap_outstanding_report`, `ap_payment_history_report`, `aging_dashboard` | Menelusuri faktur penjualan, pelunasan, nota kredit, tagihan pemasok, serta diskon terjurnal (`41900`/`51900`). |
| **Master Mitra & Stok** | `customer`, `supplier`, `stock_movement`, `inventory_valuation_report`, `stock_movement_report` | Memvalidasi NPWP/NIK/NITKU/PKP mitra dagang serta rekonsiliasi HPP/retur barang terhadap Nota Retur pajak. |
| **Jejak Audit** | `audit_log` (dan `audit_log.export` bila auditor perlu mengunduh salinan pemeriksaan) | Memeriksa siapa mengubah konfigurasi pajak, membuka kembali periode, atau menerbitkan faktur pengganti. |
| **Modul Pajak & Coretax `(planned)`** | `tax_master` `(planned)`, `tax_report` `(planned)`, `coretax_export` `(planned)` *(izin baca-saja tanpa `.create`/`.edit`/`.delete`; otorisasi sign-off gerbang §3.3 menggunakan `tax_master.approve_u6` `(planned)`)* | Meninjau `tax_groups` / `tax_rules` `(planned)`, `tax_invoices` `(planned)` (Faktur Pajak, Faktur Pengganti, Nota Retur), `withholding_tax_slips` `(planned)` (Bukti Potong PPh), serta pratinjau ekspor XML/CSV `coretax_export_batches` `(planned)`. |

### 3.2 Checklist Rekonsiliasi Pajak, `PeriodClosing`, & Jejak Audit (`AuditLogController`)

Konsultan Pajak / Auditor (`U6`) menjalankan daftar periksa bulanan berikut sebelum pelaporan SPT Masa ke DJP:

1. **Rekonsiliasi Faktur Pajak, Faktur Pengganti, Nota Retur, & Ekspor Coretax `(planned)`:**
   - Cocokkan total DPP dan PPN pada seluruh `CustomerInvoice` terposting (yang berstatus objek PPN) terhadap daftar Faktur Pajak normal dan **Faktur Pengganti** pada periode masa pajak bersangkutan.
   - Pastikan setiap `SalesReturn` / `CreditNote` untuk PKP pembeli memiliki **Nota Retur** terkait sehingga pengurang PPN Keluaran di laporan SPT Masa sama persis dengan kredit akun PPN Keluaran di Buku Besar.
   - Uji validitas struktur XML/CSV hasil unduhan batch Coretax dari MinIO menggunakan validator skema resmi sebelum unggah ke portal DJP.
2. **Rekonsiliasi PPN Masukan vs PPN Keluaran:**
   - Bandingkan saldo mutasi akun GL PPN Masukan (dari `SupplierBill` yang ber-Faktur Pajak Masukan sah/dapat dikreditkan) dan PPN Keluaran (dari `CustomerInvoice`) pada `general_ledger_report` dengan selisih kurang/lebih bayar PPN pada rekapitulasi SPT Masa.
   - Verifikasi PPN Masukan yang tidak dapat dikreditkan (mis. pemasok non-PKP atau transaksi dikecualikan) tercatat sebagai komponen biaya/aset sesuai `tax_rules.account_id` `(planned)`, bukan masuk akun kredit pajak.
3. **Rekonsiliasi Bukti Potong PPh 23 / PPh 4(2) / PPh 22:**
   - Cocokkan daftar **Bukti Potong** penerbitan sendiri atas jasa/sewa pemasok (PPh 23 / PPh 4(2) pada `SupplierBill` & `ApPayment`) dengan saldo akun Utang PPh di Neraca.
   - Cocokkan Bukti Potong yang diterima dari pelanggan (kredit pajak PPh 23 / 4(2) / 22 pada pelunasan `ArReceipt`) dengan akun Piutang/Uang Muka PPh pada Buku Besar.
4. **Verifikasi Penguncian Periode (`PeriodClosing`):**
   - Periksa layar `period_closing` (`app/Models/PeriodClosing.php`) dan pastikan bulan masa pajak yang telah direkonsiliasi berstatus `closed` (`monthly` atau `annual`) sesuai mekanisme [upgrade-period-lock.md](../upgrade-period-lock.md).
   - Pastikan tidak ada perubahan jurnal atau pergerakan stok setelah status `closed`; jika ada pembukaan kembali (`reopened`), periksa alasan dan jurnal pembalik terkait sebelum laporan SPT direvisi.
5. **Pemeriksaan Jejak Aktivitas via `AuditLogController`:**
   - Sistem mencatat perubahan model keuangan dan konfigurasi kritis (`JournalEntry`, `CustomerInvoice`, `SupplierBill`, `ArReceipt`, `ApPayment`, `CreditNote`, `PeriodClosing`, `FiscalYear`, `Setting`, `User`) melalui trait `LogsFinancialActivity` ke `Spatie\Activitylog\Models\Activity` (`config/activitylog.php`).
   - Auditor mengakses jejak tersebut melalui endpoint `GET /api/audit-logs` (`app/Http/Controllers/AuditLogController.php::index` -> `App\Actions\AuditLog\IndexAuditLogAction`) dan `POST /api/audit-logs/export` (`AuditLogController::export` -> `App\Actions\AuditLog\ExportAuditLogAction`) pada `routes/api/audit-logs.php`.
   - IT Ops dan Auditor wajib memastikan `audit_log_retention_days` (`app/Actions/AuditLog/PruneAuditLogAction.php`) disetel atau diarsipkan agar bukti audit transaksi fiskal tidak terhapus sebelum masa retensi 10 tahun berakhir.

### 3.3 Gerbang Wajib Sign-Off Konsultan Pajak (`U6`) Sebelum Produksi DJP

Konfigurasi `tax_rules` `(planned)` dan paket template ekspor XML/CSV Coretax `(planned)` **tidak boleh langsung dipakai untuk pelaporan DJP produksi** hanya berdasarkan pengujian teknis IT. Aktivasi produksi wajib melewati gerbang tanda tangan (*sign-off gate*) berikut:

| Tahap Gerbang Sign-Off | Bukti Uji Wajib | Penanggung Jawab |
|---|---|---|
| **1. Verifikasi Tarif & DPP** | Simulasi minimal 1 transaksi per skenario klien (PPN umum, `DPP Nilai Lain`, bebas/tidak dipungut PPN, PPh 23 jasa, PPh 4(2) sewa/konstruksi, PPh 22) menghasilkan angka DPP, pajak, dan jurnal GL akurat. | Konsultan Implementasi (`U4`) + Finance Klien |
| **2. Verifikasi Akun & Master Mitra** | Seluruh `tax_rules.account_id` `(planned)` menunjuk akun `CoaVersion` aktif yang benar; sampel NPWP 16-digit / NIK / NITKU 22-digit cabang, pelanggan, dan pemasok bebas kesalahan format. | Konsultan Pajak (`U6`) |
| **3. Uji Impor Sandbox/Pratinjau Coretax** | Berkas XML/CSV hasil antrean `queue:work` diunduh dari MinIO dan diverifikasi struktur tag, pembulatan desimal, serta nomor seri faktur/retur tanpa penolakan skema. | Konsultan Pajak (`U6`) + IT Ops (`U5`) |
| **4. Berita Acara Sign-Off Produksi** | Persetujuan tertulis (tanda tangan basah/elektronik internal klien) dan pengesahan sistem (`tax_master.approve_u6` `(planned)`) oleh **Konsultan Pajak (`U6`)** yang mengisi `consultant_approved_at`, `consultant_approved_by_name`, dan `consultant_license_ref` sebelum batch ekspor produksi (`coretax_export_batches.is_simulation = false` `(planned)`) dapat diunduh. | Konsultan Pajak (`U6`) *(Mandatory Blocker)* |

---

## 4. Ringkasan Tata Kelola UU PDP (UU No. 27/2022) & Pengecualian Retensi UU KUP

### 4.1 Matriks Klasifikasi Data Pribadi (PII) Lintas Fase

Mengacu pada kerangka [module-priority-roadmap.md](./module-priority-roadmap.md) §6.3 dan [platform-differentiation-strategy.md](./platform-differentiation-strategy.md) §1.5 & §2.2:

| Fase | Kategori Subjek & Data Pribadi (PII) | Risiko Privasi | Kontrol Teknis & Organisasional Wajib |
|---|---|---|---|
| **Fase 1** *(Tax, O2C, Master)* | NPWP 16-digit (`npwp_16`), NIK/KTP (`nik`), NITKU 22-digit (`nitku_22`), nama & kontak PIC pelanggan/pemasok, alamat penagihan | Eksposur identitas pajak & kontak mitra dagang di luar tim berwenang | Kontrol akses berbasis izin granular (`customer`, `supplier`, `tax_master.*` `(planned)`, `tax_report.*` `(planned)`, `coretax_export.*` `(planned)`), pencatatan akses & perubahan melalui `AuditLogController` / `Spatie\Activitylog\Models\Activity`, serta pembatasan unduh backup (`system_health.backup_download` + Security Log). |
| **Fase 2** *(Asisten AI & Mobile)* | Nama orang (`partner_name`, `customer_name`, `supplier_name`, `requester_name`, `driver_name`, `employee_name`, nama user) dalam prompt/tool AI; token perangkat & log pemindaian offline | Kebocoran PII ke penyedia LLM cloud atau dari perangkat mobile lapangan yang hilang | Penyamaran otomatis di memori oleh `app/Services/Assistant/PersonPseudonymizer.php` (peta token↔nama tidak pernah disimpan ke DB/cache/log); opsi 100% lokal `ASSISTANT_ALLOW_CLOUD=false` lewat `AssistantUrlGuard`; pengecualian kolom sensitif (gaji, NIK, rekening, audit log) dari allowlist tool AI; redaksi argumen tool (`{len, sha256_8}`) & `assistant:prune` 90 hari; penyimpanan offline mobile terenkripsi via `@aparajita/capacitor-secure-storage` tanpa salinan direktori PII penuh. |
| **Fase 3** *(HRM & Payroll)* | NIK karyawan, NPWP pribadi, status PTKP, nomor rekening bank, komponen gaji/lembur, nomor & iuran BPJS, lampiran izin sakit/medis | Akses tidak sah antar-karyawan atau kebocoran data sensitif kompensasi & kesehatan | Masking kolom gaji, rekening, NIK, dan BPJS di UI maupun ekspor; pemisahan izin ketat antara tim HR Payroll dan manajer lini pada *Employee Self-Service* (ESS); penyimpanan lampiran medis pada bucket privat non-publik; pemisahan retensi dokumen non-fiskal vs bukti potong PPh 21. |
| **Fase 4** *(Multi-Company & Hub)* | Data lintas entitas grup (`company_id`) & payload integrasi Webhook/API eksternal | Pencampuran data antar badan hukum atau kebocoran PII lewat webhook | Isolasi scope kueri `company_id` ketat, daftar putih (*allowlist*) field per *Scoped API Key* (menolak *wildcard* PII), serta penandatanganan payload HMAC-SHA256. |

### 4.2 Aturan Eksplisit Pengecualian Dasar Hukum Retensi 10 Tahun UU KUP

Dalam hukum Indonesia, pemenuhan hak subjek data atas penghapusan atau pemusnahan data pribadi berdasarkan **UU No. 27 Tahun 2022 tentang Pelindungan Data Pribadi (UU PDP)** berjalan berdampingan dengan kewajiban pembukuan dan penyimpanan dokumen perpajakan **minimal 10 (sepuluh) tahun** berdasarkan **UU Ketentuan Umum dan Tata Cara Perpajakan (UU KUP)** (*kewajiban hukum pengendali data pribadi*). Oleh karena itu, seluruh instalasi ERP wajib menerapkan aturan operasional baku berikut:

1. **Larangan Penghapusan Destruktif pada Dokumen Pajak & Akuntansi Terposting:**
   - Permintaan penghapusan atau anonimisasi dari subjek data (pelanggan perorangan, kontak pemasok, atau mantan karyawan) **tidak boleh** menghapus baris maupun merusak integritas dokumen fiskal/akuntansi yang telah terposting selama periode retensi wajib **10 tahun sejak berakhirnya tahun pajak** sesuai UU KUP.
   - Cakupan dokumen yang dilindungi oleh pengecualian UU KUP meliputi: `JournalEntry` & baris jurnal, `CustomerInvoice`, `SupplierBill`, `ArReceipt`, `ApPayment`, `CreditNote`, Faktur Pajak, Faktur Pengganti, Nota Retur, Bukti Potong PPh 23/4(2)/22/21, arsip ekspor Coretax, `PeriodClosing`, serta catatan `Spatie\Activitylog\Models\Activity` yang terkait.
2. **Mekanisme Pemenuhan Permintaan UU PDP Selama Masa Retensi 10 Tahun:**
   - **Pembatasan Pemrosesan (*Restriction of Processing*):** nonaktifkan akun kontak/pelanggan/pemasok untuk transaksi komersial baru, hentikan pengiriman notifikasi pemasaran/operasional, dan cabut token akses portal/mobile (`RevokeDeviceTokenAction`).
   - **Minimalisasi Eksposur UI & AI:** kecualikan entitas berstatus terarsip/dibatasi dari daftar aktif operasional dan dari konteks Asisten AI, sementara dokumen historis hanya dapat diakses oleh peran berizin audit/keuangan (`U6` / tim pajak internal) dengan pencatatan di `AuditLogController`.
3. **Tindakan Setelah Masa Retensi 10 Tahun UU KUP Berakhir:**
   - Hanya setelah tahun pajak dokumen melewati batas 10 tahun (dan tidak terdapat sengketa, pemeriksaan pajak, atau proses hukum aktif), organisasi dapat menjalankan **pseudonimisasi non-destruktif** pada atribut kontak pribadi non-struktural atau pemusnahan arsip sesuai kebijakan retensi perusahaan tanpa merusak keseimbangan debit-kredit buku besar historis bila tahun buku tersebut masih dipertahankan.
