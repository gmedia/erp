# Strategi Diferensiasi Platform On-Premise: Asisten AI, Mobile Barcode/Offline, & Ekspansi Fase 4

> **Status:** Strategi Teknis & Produk (Fase 2–4)  
> **Baseline Audit Kode:** `HEAD a57cc6bcab45367d9e1e8b89d2a34a784d007630` (`v1.4.0`, `74` berkas rute API, `107` entri menu, `62` panduan pengguna, `109` model, `157` migrasi)  
> **Rujukan Induk:** [module-priority-roadmap.md](./module-priority-roadmap.md) | [erp-competitive-analysis.md](./erp-competitive-analysis.md) | [phase-1-rollout-and-operations.md](./phase-1-rollout-and-operations.md) | [ai-assistant-design.md](../ai-assistant-design.md) | [mobile-multi-company-build.md](../mobile-multi-company-build.md) | [capacitor-mobile-implementation-plan.md](../capacitor-mobile-implementation-plan.md)  
> **Konteks Historis yang Digantikan:** [IMPLEMENTATION_STATUS.md](../database/IMPLEMENTATION_STATUS.md)

---

## Ringkasan Eksekutif

Sementara Fase 1 pada [module-priority-roadmap.md](./module-priority-roadmap.md) menutup celah komersial dan kepatuhan regulasi Indonesia yang bersifat *table-stakes* (Tax Engine + Coretax DJP, `document_sequences`, `ProductPrice` V2, dan Order-to-Cash lengkap untuk barang maupun jasa), keunggulan kompetitif jangka panjang ERP ini bertumpu pada **tiga pilar diferensiasi on-premise**:

1. **Pilar 1 — Evolusi Asisten AI On-Premise:** memadukan kecerdasan operasional tersemat di atas RBAC/scope ERP dengan opsi 100% lokal (BYO / *self-hosted LLM*), efisiensi token, streaming stateless yang aman untuk Laravel Octane, draf aksi *human-in-the-loop* (*zero auto-write DB*), dan kepatuhan **UU PDP (UU No. 27 Tahun 2022)**.
2. **Pilar 2 — Capacitor Mobile Barcode & Offline Operations:** memperluas aplikasi Android-first Capacitor v8 untuk operasi gudang dan aset lapangan melalui pemindai ganda (**kamera perangkat + scanner HID wedge**), antrean sinkronisasi *offline* berbasis **idempotency key** dengan resolusi konflik *server-authoritative*, dan model build APK multi-perusahaan netral brand.
3. **Pilar 3 — Ekspansi Platform Fase 4 (Multi-Company Consolidation & On-Premise Webhook/API Hub):** menaikkan kapasitas dari satu perusahaan multi-cabang (`1999-IBC`) menuju konsolidasi grup multi-entitas dan integrasi ekosistem eksternal via *Webhook & Scoped API Key Hub* tanpa ketergantungan iPaaS/SaaS berbayar.

---

## Pilar 1 — Evolusi Asisten AI On-Premise (Fase 2)

Rancangan arsitektur fondasi F0–F1 beserta keputusan pemilik (`O1–O7`, `S1–S4`) didefinisikan secara penuh di [ai-assistant-design.md](../ai-assistant-design.md) dan tidak diduplikasi di dokumen ini. Bagian ini memfokuskan peta jalan evolusi Fase 2 di atas implementasi `v1.4.0` yang sudah berjalan.

### 1.1 Baseline Aktual (`v1.4.0` pada `HEAD a57cc6bc`)

Pada posisi `v1.4.0`, fondasi **F0 + F1 Asisten AI** telah terimplementasi dan aktif dengan artefak terverifikasi berikut:

- **55 berkas layanan** di bawah `app/Services/Assistant/` yang mencakup orkestrasi (`app/Services/Assistant/AssistantOrchestrator.php`), buffer event (`app/Services/Assistant/AssistantTurnStreamBuffer.php`), proteksi giliran & kuota (`app/Services/Assistant/Guard/AssistantTurnLock.php`, `app/Services/Assistant/Guard/AssistantUsageTracker.php`), pencarian panduan (`app/Services/Assistant/Knowledge/KnowledgeSearch.php`), klien LLM & proteksi URL (`app/Services/Assistant/Llm/OpenAiCompatibleClient.php`, `app/Services/Assistant/Llm/FakeLlmClient.php`, `app/Services/Assistant/Llm/AssistantUrlGuard.php`), pseudonimisasi PII (`app/Services/Assistant/PersonPseudonymizer.php`), penguji koneksi (`app/Services/Assistant/AssistantConnectionTester.php`), serta rangkaian evaluasi *golden set* (`app/Services/Assistant/Evaluation/GoldenSetEvaluator.php`).
- **11 tool F1 read-only** terdaftar di `app/Providers/AssistantServiceProvider.php` (`F1_TOOLS`): `ReportLinkTool`, `SearchUserGuideTool`, `MyPendingApprovalsTool`, `MyVehicleLoansTool`, `StockOnHandTool`, `ArAgingSummaryTool`, `ApAgingSummaryTool`, `AssetLookupTool`, `PurchaseOrderStatusTool`, `CustomerOutstandingTool`, dan `SupplierOutstandingTool`, seluruhnya tunduk pada kontrak izin RBAC dan `BranchScopeResolver` (`app/Support/Access/BranchScopeResolver.php`).
- **`KnowledgeSearch` atas 62 panduan pengguna** (`docs/user-guide-*.md`) dengan indeks lokal berbasis token overlap, kamus sinonim, dan boost heading.
- **Proteksi outbound & mode tanpa LLM:** `AssistantUrlGuard` menegakkan keputusan `O5` (`ASSISTANT_ALLOW_CLOUD=false` secara default di `config/assistant.php`), sedangkan mode `guide_only` (`O2`) menyajikan panel pencarian panduan lokal bila penyedia LLM tidak aktif.
- **Diagnostik Admin Settings:** panel `resources/js/components/admin-settings/AssistantConnectionTestPanel.tsx` dan endpoint `POST /api/admin-settings/test-assistant` serta `POST /api/admin-settings/test-assistant-chat` (`routes/api/admin-settings.php`, `app/Http/Controllers/Admin/AdminSettingController.php`) menyediakan tombol **Tes Koneksi** dan **Uji Coba Chat** terpisah bagi admin.
- **Worker resmi terisolasi (`O1`):** layanan `assistant-queue` di `docker-compose.dist.yml` (`profiles: ["assistant"]`, menjalankan `php artisan queue:work assistant --queue=assistant --sleep=3 --tries=1 --timeout=120 --max-time=3600`) berjalan terpisah dari antrean ERP `default` dan bernilai 0 kontainer saat profil nonaktif.

### 1.2 Optimasi Token & Latensi (Fase 2 Awal)

> **Catatan Kejujuran Pengukuran Baseline:** Angka baseline **`10k–12k tokens_in` per giliran** merupakan **baseline observasi live DEMO** pada model aktual saat menjalankan percakapan operasional/pencarian panduan — angka ini **bukan** kutipan dari [ai-assistant-design.md](../ai-assistant-design.md).

Pada implementasi `v1.4.0`, tingginya konsumsi `tokens_in` bersumber dari kombinasi: (a) riwayat percakapan hingga `HISTORY_LIMIT = 12` pesan dengan batas karakter `truncateContext` default `16000` (`assistant_max_context_units` di `AssistantOrchestrator.php`), (b) injeksi definisi JSON Schema seluruh tool yang diizinkan user pada setiap panggilan `chat()`, serta (c) hasil `search_user_guide` (`SearchUserGuideTool::DEFAULT_LIMIT = 5`, hingga `MAX_LIMIT = 10`, dengan `KnowledgeHit::SNIPPET_MAX_LENGTH = 200`).

**Target Optimasi Fase 2 Awal:** memangkas pemakaian menjadi **`<=3k–4k tokens_in` per giliran standar** melalui empat tuas teknis:

| Tuas Optimasi | Kondisi Baseline (`v1.4.0`) | Target Fase 2 Awal | Mekanisme Implementasi |
|---|---|---|---|
| **Pemadatan payload `search_user_guide`** | `DEFAULT_LIMIT = 5` potongan (maks. `10`), masing-masing membawa `title`, `section`, `snippet` (≤200 kar.), dan `url` | `DEFAULT_LIMIT = 3` (maks. `5`) dengan deduplikasi heading & ringkasan padat | Memperketat `SearchUserGuideTool` dan peringkat `KnowledgeSearch` sehingga hanya bagian dengan skor relevansi tertinggi yang dikirim ke LLM. |
| **Pembatasan jumlah potongan & seleksi tool** | Semua definisi tool yang diizinkan (`<=11` tool F1 + bertambah di F2) dikirim di tiap giliran | Seleksi tool kontekstual (`<=5–6` tool relevan per giliran) & batas hasil baris kompak | Memanfaatkan `page_context` + pengelompokan intent ringan untuk memangkas skema JSON tool yang tidak relevan, dan menurunkan langkah default bila cukup 1 pemanggilan tool. |
| **Anggaran prompt sistem & riwayat** | Instruksi dwibahasa penuh + `HISTORY_LIMIT = 12` (hingga `16000` karakter per pesan) | Anggaran prompt sistem ketat (`<=350` token) + jendela riwayat adaptif (`6` pesan terakhir dengan batas karakter ringkas) | Menyatukan instruksi duplikat ID/EN menjadi satu blok ringkas dan merangkum/memotong giliran lama di atas ambang anggaran sebelum dikirim ke `LlmClient`. |
| **Kendali kuota & biaya BYO / self-hosted LLM** | Pelacakan harian di `assistant_usage_daily` & pengaturan unit konteks/keluaran | Soft warning di `80%` anggaran + hard cap per pengguna & instalasi + metrik biaya per 1 juta token | Mengoptimalkan `AssistantUsageTracker`, `assistant_max_context_units`, `assistant_max_output_units`, dan `assistant_daily_budget_units` untuk menekan biaya API BYO LLM maupun antrean GPU *self-hosted*. |

### 1.3 F0d Opt-in SSE Token Streaming (Fase 2)

Implementasi `AssistantTurnController::stream()` (`app/Http/Controllers/Assistant/AssistantTurnController.php`) saat ini mengembalikan `JsonResponse` polling yang membaca delta event dari `AssistantTurnStreamBuffer`. Untuk menghadirkan pengalaman respons instan pada Fase 2, **F0d Opt-in SSE Token Streaming** diaktifkan dengan syarat mutlak **stateless dan kompatibel penuh dengan Laravel Octane**:

- **Topologi Produksi (`octane:swoole` 2×2):** sesuai `docker-compose.dist.yml` dan `docker/dist/http/Dockerfile`, kontainer aplikasi menjalankan `php artisan octane:swoole --workers=2 --max-requests=500` dengan `deploy.replicas: 2` (total **4 worker Swoole independen**). Karena itu, server **dilarang keras** menyimpan state koneksi, token delta, atau status giliran hanya di memori proses worker lokal.
- **Buffer Terpusat via `AssistantTurnStreamBuffer` / Valkey:** `assistant-queue` tetap menulis setiap delta token/status berurutan (`seq`) ke `AssistantTurnStreamBuffer` di store terpusat `config('assistant.lock_store')` (Valkey/Redis pada produksi). Worker HTTP mana pun yang menerima permintaan SSE dapat membaca `since($messageUlid, $afterSeq)` secara identik dan *stateless*.
- **Batas Hold `<=3 detik` & Header Streaming:** selaras dengan kontrak [ai-assistant-design.md](../ai-assistant-design.md), mode SSE opt-in menahan koneksi maksimal **`<=3 detik`** per siklus request sebelum menutup bersih agar worker Swoole tidak habis tersandera dan tidak memicu `max_execution_time=30` SIGKILL. Respons menyertakan `X-Accel-Buffering: no` dan `Cache-Control: no-cache`, serta menggunakan endpoint `GET /api/assistant/messages/{message}/stream?after={seq}` pada limiter `assistant-stream` (`120/menit/user`, `withoutMiddleware('throttle:api')` di `routes/api/assistant.php`).
- **Fallback Polling Otomatis:** klien berbasis `fetch` + `ReadableStream` otomatis menyambung ulang menggunakan parameter `after={seq}` setelah batas hold `<=3 detik` atau saat jaringan terputus. Jika SSE gagal dibuka (misalnya proxy lama memblokir *chunked transfer*) atau opsi SSE dinonaktifkan, klien langsung jatuh kembali (*fallback*) secara transparan ke mode polling JSON dengan backoff bertahap (`1 dtk` → `2 dtk` → `3 dtk`) tanpa kehilangan atau menduplikasi token.

### 1.4 F2 Draft Actions — *Human-in-the-Loop* (Fase 2)

Pada Fase 2, Asisten AI melampaui tanya-jawab baca-saja menuju **F2 Draft Actions** untuk mempercepat entri dokumen operasional tanpa mengorbankan integritas akuntansi maupun otorisasi:

- **Cakupan Dokumen F2:**
  1. **Vehicle Loans** (permintaan peminjaman kendaraan dari teks percakapan seperti tujuan, tanggal/jam, pengemudi/cabang).
  2. **Purchase Request** (pengajuan permintaan pembelian barang/jasa beserta kuantitas, estimasi kebutuhan, dan cabang).
  3. **Sales Quotation** (draf penawaran penjualan setelah modul O2C Track 1B aktif, memetakan pelanggan, item/jasa, dan termin).
  4. **Sales Order** (draf pesanan penjualan yang siap divalidasi batas kredit dan ketersediaan stoknya oleh UI O2C).
- **Mekanisme Kerja & Aturan Keras (*Zero Auto-Write DB*):**
  - Tool F2 hanya mengembalikan objek **draf terstruktur** (skema JSON tervalidasi + tautan SPA prefill ke layar form terkait).
  - **Zero auto-write DB:** LLM dan worker `assistant-queue` **tidak pernah** menulis baris baru ke tabel bisnis, tidak pernah memicu `ApprovalFlow`, tidak pernah menyetujui dokumen, dan tidak pernah memposting jurnal akuntansi secara otomatis.
  - Seluruh penyimpanan transaksi tetap menunggu konfirmasi eksplisit manusia (pengguna meninjau nilai prefill di komponen form shadcn-ui lalu menekan tombol **Simpan / Kirim**), sehingga seluruh aturan `FormRequest`, RBAC, `BranchScopeResolver`, dan jejak audit `AuditLogController` berjalan persis seperti entri manual.

### 1.5 Kepatuhan UU PDP (UU No. 27/2022) untuk Asisten AI

Setiap aliran data menuju LLM mematuhi prinsip minimalisasi data dan kedaulatan pemrosesan sesuai **UU No. 27 Tahun 2022 (UU PDP)**:

| Lapisan Kontrol | Mekanisme Teknis di ERP | Efek Kepatuhan UU PDP |
|---|---|---|
| **Klasifikasi & Pengecualian PII** | Allowlist kolom per DTO tool (sesuai [ai-assistant-design.md](../ai-assistant-design.md) §6.3); modul sensitif (gaji/payroll, NIK/KTP, NPWP pribadi, rekening bank, telepon/email pribadi, log keamanan/audit) **dikecualikan** dari tool AI. | Data pribadi spesifik/keuangan pribadi tidak pernah diekspos ke konteks LLM. |
| **Pseudonimisasi Keluar (`PersonPseudonymizer`)** | `app/Services/Assistant/PersonPseudonymizer.php` menukar nama orang (`partner_name`, `customer_name`, `supplier_name`, `requester_name`, `driver_name`, `employee_name`, dan nama pengguna aktif) di memori menjadi token `P1`, `P2`, dst. (urutan nama terpanjang lebih dulu) sebelum payload dikirim ke LLM (termasuk endpoint HTTPS cloud bila `ASSISTANT_ALLOW_CLOUD=true`), lalu memulihkan token di server setelah respons selesai. Peta token↔nama **tidak pernah** ditulis ke DB, cache, atau log. | Mencegah pengiriman identitas subjek data pribadi secara mentah ke pemroses eksternal. |
| **Opsi 100% Kedaulatan Data Lokal** | `AssistantUrlGuard` (`app/Services/Assistant/Llm/AssistantUrlGuard.php`) menegakkan `ASSISTANT_ALLOW_CLOUD=false` secara default: hanya menerima loopback (`127.0.0.1`, `::1`, `localhost`), alamat privat RFC1918 / ULA / link-local, atau hostname internal Docker tanpa titik (`llm`, `ollama`), dan memblokir seluruh endpoint publik. Pengaktifan cloud mensyaratkan `ASSISTANT_ALLOW_CLOUD=true` + skema HTTPS + persetujuan admin yang dicatat di `SecurityLog`. | Menjamin organisasi dengan kebijakan residensi data ketat dapat menjalankan Asisten AI 100% di infrastruktur lokal tanpa transfer data lintas batas/publik. |
| **Redaksi Audit & Retensi** | `assistant_tool_calls.arguments` mereduksi string bebas menjadi `{len, sha256_8}`; isi hasil tool tidak disimpan di DB; jadwal `assistant:prune` membersihkan `content` setelah masa retensi 90 hari. | Memenuhi prinsip pembatasan penyimpanan (*storage limitation*) dan akuntabilitas akses. |

---

## Pilar 2 — Capacitor Mobile Barcode & Offline Operations (Fase 2–3)

Pilar ini memperluas fondasi Android-first Capacitor v8 pada [capacitor-mobile-implementation-plan.md](../capacitor-mobile-implementation-plan.md) dan skema build netral multi-perusahaan pada [mobile-multi-company-build.md](../mobile-multi-company-build.md) untuk melayani staf gudang dan operator aset lapangan yang kerap bekerja di area bersinyal lemah.

### 2.1 Dukungan Ganda Pemindaian Barcode (Kamera Perangkat + Scanner HID Wedge)

Agar aplikasi mobile dapat dipakai baik dengan ponsel Android standar maupun perangkat *rugged handheld* gudang, modul pemindaian dirancang dengan **antarmuka abstraksi tunggal** yang menerima dua sumber input secara paralel:

1. **Kamera Perangkat (Native Capacitor + Fallback Web):**
   - Menggunakan plugin kamera/pemindai barcode native di atas shell Capacitor Android (`@capacitor/camera` / modul pemindai kode batang native) untuk membaca barcode 1D (Code128/EAN) maupun QR Code di lokasi tanpa perangkat keras tambahan.
   - Berbagi kontrak pemetaan kode yang konsisten dengan deep link QR eksisting (`{appId}://assets/{ulid}`, `{appId}://vehicle-loans/...` pada [mobile-multi-company-build.md](../mobile-multi-company-build.md)).
2. **Scanner HID Wedge (Perangkat Rugged / USB / Bluetooth):**
   - Mendukung pemindai hardware yang beroperasi sebagai *keyboard wedge* (mengirim rangkaian karakter cepat berakhiran `Enter` atau `Tab`) melalui listener input terkelola yang tidak memicu kemunculan *soft keyboard* layar berulang.
   - Membedakan input scanner HID dari ketikan manual berdasarkan kecepatan antar-karakter (*inter-keystroke interval*) dan terminator suffix, dengan dukungan pemindaian beruntun (*continuous scan mode*) untuk mempercepat penghitungan barang.

**Cakupan Alur Operasional (4 Modul Inti):**

| Alur Operasional | Model/Entitas Target | Aksi Pemindaian Mobile |
|---|---|---|
| **Penerimaan Barang** | `GoodsReceipt` (`app/Models/GoodsReceipt.php`, eksisting `v1.4.0`) | Pindai referensi PO + SKU/barcode item/lot untuk mencatat kuantitas diterima dan selisih fisik di dok penerima. |
| **Pengiriman Barang** | `DeliveryOrder` (Surat Jalan, dibangun pada **Fase 1 Track 1B**) | Pindai item keluar saat *picking* dan pemuatan (*loading*) untuk memverifikasi kesesuaian barang dengan Surat Jalan sebelum serah terima. |
| **Stocktake Gudang** | `InventoryStocktake` (`app/Models/InventoryStocktake.php`, eksisting `v1.4.0`) | Pindai rak/gudang dan item untuk *blind count* beruntun (*continuous scan*) per `warehouse_id`. |
| **Aset & Stocktake Aset** | `Asset` & `AssetStocktake` (`app/Models/Asset.php` — sudah memiliki atribut `barcode` & `serial_number` — serta `app/Models/AssetStocktake.php`) | Pindai label barcode/QR aset untuk verifikasi keberadaan fisik, kondisi, dan lokasi aset saat *opname* lapangan. |

### 2.2 Antrean Sinkronisasi Offline & Resolusi Konflik Sisi Server

Gudang bawah tanah, area dok, dan lokasi proyek lapangan sering mengalami putus koneksi (*intermittent connectivity*). Oleh karena itu, operasi pemindaian mobile memakai arsitektur **Offline-First Queue dengan Server-Authoritative Conflict Resolution**:

- **Antrean Lokal Terenkripsi & Idempotency Key:**
  - Setiap operasi yang dibuat saat luring disimpan ke antrean persisten lokal terenkripsi (memanfaatkan penyimpanan aman perangkat selaras Fase 5 pada [capacitor-mobile-implementation-plan.md](../capacitor-mobile-implementation-plan.md)) dan dilengkapi **`idempotency_key` unik (UUID/ULID per operasi)**, `client_timestamp`, `branch_id`, `warehouse_id`, serta payload mutasi yang ringkas.
  - Tabel/layanan penerima di backend Laravel menyimpan log `idempotency_key` dalam transaksi DB yang sama dengan mutasi bisnis sehingga pengiriman ulang otomatis akibat timeout jaringan selalu bersifat *idempotent* (tidak pernah menggandakan baris `StockMovement` maupun penerimaan/pengiriman).
- **Resolusi Konflik Sisi Server (*Server-Authoritative, Tanpa Silent Overwrite*):**
  - Server tetap menjadi satu-satunya otoritas atas **saldo stok (`stock_movements.warehouse_id` / `balance_after`)** dan **status penguncian periode (`PeriodClosing`, `app/Models/PeriodClosing.php`)**.
  - Aturan penolakan eksplisit saat sinkronisasi:
    1. **Stok tidak mencukupi:** bila transaksi keluar (`DeliveryOrder` / adjustment keluar) yang dikirim dari antrean luring membuat `balance_after` di gudang menjadi negatif (mis. stok sudah terpakai transaksi lain saat perangkat offline), server **wajib menolak** mutasi tersebut (`409 Conflict` / `422` dengan kode `inventory.insufficient_stock` serta rincian saldo aktual server).
    2. **Periode akuntansi terkunci:** bila tanggal transaksi pada operasi luring jatuh pada periode yang sudah ditutup oleh `PeriodClosing`, server **wajib menolak** (`409 Conflict` / `422` dengan kode `accounting.period_locked`) dan **dilarang** memaksakan posting maupun menggeser tanggal transaksi secara diam-diam.
    3. **Status dokumen berubah:** bila dokumen induk (`PurchaseOrder`, `SalesOrder`, `InventoryStocktake`) telah dibatalkan atau ditutup sebelum sinkronisasi tiba, server menolak item antrean secara eksplisit.
  - Item antrean yang ditolak ditandai status `conflict` di UI mobile beserta alasan terstruktur dari server agar operator atau supervisor dapat meninjau, membatalkan, atau membuat dokumen penyesuaian baru secara sadar — **zero silent overwrite**.
- **Kepatuhan UU PDP di Perangkat Mobile:** antrean luring hanya menyimpan referensi ID/SKU/kuantitas dan token terenkripsi via `@aparajita/capacitor-secure-storage` (bukan salinan lengkap direktori PII pelanggan/karyawan), serta otomatis dibersihkan saat logout atau pencabutan token (`RevokeDeviceTokenAction`).

### 2.3 Mempertahankan Model Build APK Multi-Perusahaan Netral Brand

Seluruh ekspansi barcode dan antrean *offline* tetap mematuhi penuh arsitektur build netral di [mobile-multi-company-build.md](../mobile-multi-company-build.md) dan Core Rule 0:

- Repositori hanya menyimpan template netral (`com.example.erp` di `capacitor.config.ts` dan `android/`), tanpa menyertakan nama perusahaan, domain tenant, `google-services.json`, maupun keystore dalam kode sumber.
- Skrip `scripts/build-company-mobile.sh` menurunkan `applicationId` unik per klien dengan pola **`<MOBILE_APP_ID_PREFIX>.app_<company_slug>`**, memastikan konsistensi `CAPACITOR_APP_ID` dan `FRONTEND_URL` untuk QR deep link dan `assetlinks.json`, serta menjaga kenaikan monotonik `MOBILE_VERSION_CODE` melalui `release.json` untuk distribusi privat maupun MDM/Play.

---

## Pilar 3 — Ekspansi Platform Fase 4 (Multi-Company Consolidation & On-Premise Webhook/API Hub)

Setelah Fase 1–3 memantapkan siklus komersial, pajak/Coretax, WMS, FX, dan HRM di atas arsitektur satu entitas, Fase 4 membuka skala grup perusahaan dan interoperabilitas sistem eksternal secara mandiri di infrastruktur klien.

### 3.1 Jalur Evolusi ke Multi-Company Consolidation

- **Baseline Aktual (`v1.4.0`):**
  - Sistem saat ini berjalan sebagai **1 perusahaan multi-cabang** yang menyeimbangkan transaksi lintas cabang secara otomatis memakai akun kliring **`1999-IBC`** ([user-guide-inter-branch-clearing.md](../user-guide-inter-branch-clearing.md)).
  - Model `App\Models\Company` (`app/Models/Company.php`, tabel `companies` dengan kolom `id`, `name`, `created_at`, `updated_at`) saat ini memiliki **0 import langsung** pada controller, rute API, maupun UI pengguna akhir (hanya dirujuk internal oleh `Branch`, `Employment`, `VehicleLoan`, dan `EmployeeImport`) dan dibekukan sebagai stub hingga Fase 3 berakhir ([module-priority-roadmap.md](./module-priority-roadmap.md) §5.1–5.2).
- **Kompatibilitas dengan Cadangan `company_id` Fase 1–3:**
  - Sesuai kontrak skema pada [module-priority-roadmap.md](./module-priority-roadmap.md) §5.2, seluruh tabel master/transaksi baru yang dibangun selama Fase 1–3 sudah membawa kolom `branch_id` dan **kolom cadangan `company_id`** (`nullable()->default(1)` dengan indeks/FK ke `companies`). Dengan demikian, transisi Fase 4 bersifat aditif penuh tanpa migrasi ulang yang destruktif.
- **Tahapan Aktivasi Multi-Company Consolidation (Fase 4):**
  1. **Pengayaan Entitas `Company` & `company_id` Scoping:** melengkapi tabel `companies` (NPWP grup/entitas, mata uang pelaporan dasar, COA/periode fiskal) dan memperluas `BranchScopeResolver` dengan resolusi **`company_id` wajib** pada seluruh query modul inti (`JournalEntry`, `StockMovement`, dokumen P2P/O2C/EAM/HRM). Data satu perusahaan terisolasi ketat dari perusahaan lain kecuali pengguna memiliki izin konsolidasi grup.
  2. **Pemisahan Kliring Intra-Perusahaan vs Antar-Perusahaan:** mekanisme **`1999-IBC`** dipertahankan khusus untuk transaksi lintas cabang *di dalam satu `company_id`* (intra-entitas), sementara transaksi dagang atau pembebanan biaya *lintas `company_id`* dibukukan ke akun **Piutang/Utang Antar-Perusahaan (*Due From / Due To Intercompany*)** yang terpetakan per pasangan entitas.
  3. **Mesin Eliminasi & Konsolidasi Laporan Keuangan Grup:** menambahkan aturan eliminasi akun resiprokal (*intercompany revenue/COGS*, *intercompany AR/AP*, serta laba belum terealisasi persediaan bila relevan), translasi laporan lintas mata uang di atas fondasi **Multi-Currency FX (H3-Wave2)** Fase 2, dan penerbitan Neraca, Laba Rugi, serta Arus Kas Konsolidasi Grup yang dapat ditelusuri (*drill-down*) ke jurnal entitas anak.

### 3.2 On-Premise Webhook & Scoped API Key Hub

Untuk mengintegrasikan ERP dengan sistem satelit klien (portal B2B, perangkat lunak logistik/kurir, aplikasi kasir/e-commerce eksternal, atau *data warehouse* internal) **tanpa ketergantungan iPaaS atau layanan SaaS middleware berbayar**, Fase 4 menghadirkan **Webhook & Scoped API Key Hub** berbasis Laravel internal:

- **Dispatcher Webhook Event-Driven (`queue:work`):**
  - Peristiwa bisnis terpilih (`approval.completed`, `sales_order.confirmed`, `delivery_order.dispatched`, `customer_invoice.posted`, `ar_receipt.posted`, `goods_receipt.posted`, dll.) memicu *outbound webhook job* ke antrean Laravel asinkron (`queue:work` — terpisah dari siklus request HTTP Octane sehingga tidak memperlambat pengguna).
  - Validasi URL tujuan menerapkan proteksi SSRF serupa `AssistantUrlGuard` (dengan opsi konfigurasi eksplisit untuk mengizinkan endpoint HTTPS eksternal maupun layanan internal jaringan privat yang terdaftar oleh admin).
  - **Keamanan & Keandalan Pengiriman:**
    - Penandatanganan payload menggunakan **HMAC-SHA256** (header tanda tangan + stempel waktu untuk mitigasi *replay attack*) dengan *signing secret* terenkripsi per langganan.
    - Kebijakan **retry bertahap (*exponential backoff*)** dan penyimpanan kegagalan persisten ke **dead-letter log** lengkap dengan kode status HTTP, latensi, dan tombol *replay* manual oleh administrator.
    - **Kepatuhan UU PDP:** setiap topik webhook memakai *field allowlist* eksplisit (menolak *wildcard* PII seperti NIK, gaji, atau kredensial) dan memfilter cabang/perusahaan sesuai `company_id`/`branch_id` langganan.
- **Scoped API Key Management:**
  - Menyediakan manajemen API Key non-interaktif bagi integrasi *machine-to-machine* dengan **cakupan izin granular** (*read/write* per modul), **isolasi `company_id` / `branch_id`**, batas kedaluwarsa & rotasi tanpa downtime, rate limiter terpisah dari `throttle:api` pengguna manusia, serta pencatatan seluruh pemanggilan ke `AuditLogController` / `SecurityLog`.

---

## Ringkasan Matriks Eksekusi & Keterkaitan PR Atomik (`<=300 LOC / <=12 files`)

Tabel berikut merangkum urutan implementasi ketiga pilar di atas dalam koridor eksekusi repositori (band ukuran mengikuti [module-priority-roadmap.md](./module-priority-roadmap.md)):

| Pilar | Target Fase | Prasyarat Roadmap | Estimasi Band PR Atomik | Metrik Keberhasilan Kunci |
|---|---|---|---|---|
| **Pilar 1A: Optimasi Token & Kuota Asisten AI** | Fase 2 Awal | F0+F1 (`v1.4.0` eksisting) | **Band S** (`2` PR atomik) | Turun dari baseline observasi live DEMO `10k–12k tokens_in`/giliran → **`<=3k–4k tokens_in`/giliran standar**; golden set F1 tetap `(c)=0`, akurasi tool `>=90%`. |
| **Pilar 1B: F0d Opt-in SSE & F2 Draft Actions** | Fase 2 | O2C Track 1B (untuk draf SQ/SO), CRM (opsional) | **Band M** (`4` PR atomik) | SSE hold `<=3 detik` lulus uji beban `octane:swoole` 2×2 tanpa kehilangan event; fallback polling otomatis; **zero auto-write DB** pada seluruh F2 Draft Actions. |
| **Pilar 2: Mobile Barcode (Kamera + HID) & Antrean Offline** | Fase 2–3 | Capacitor shell v8 + `DeliveryOrder` (Fase 1B) / `InventoryStocktake` | **Band L** (`7–8` PR atomik) | Dukungan ganda kamera + HID wedge pada 4 modul; `0` duplikasi mutasi stok pada uji *retry* jaringan lewat `idempotency_key`; penolakan eksplisit `409/422` pada stok kurang & `PeriodClosing`. |
| **Pilar 3A: Multi-Company Consolidation** | Fase 4 | Cadangan `company_id` Fase 1–3 + FX H3-Wave2 + Tax Engine | **Band XL** (`9–10` PR atomik) | Isolasi query `company_id` lolos tes lintas entitas; kliring `1999-IBC` intra-entitas tetap seimbang nol; eliminasi & laporan konsolidasi grup akurat. |
| **Pilar 3B: On-Premise Webhook & Scoped API Key Hub** | Fase 4 | O2C Fase 1B + Multi-Entity Scoping | **Band S** (`3` PR atomik) | Pengiriman asinkron via `queue:work` + HMAC-SHA256 + dead-letter replay; *Scoped API Key* teraudit di `SecurityLog` dengan *allowlist* bebas *wildcard* PII. |
