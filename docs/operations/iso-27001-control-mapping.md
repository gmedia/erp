# Pemetaan Kontrol ISO/IEC 27001:2022 dan Pagar Retensi Fiskal

> Kesiapan audit, bukan sertifikat. Rujukan: Issue #1284; `docs/roadmap/v1.9-v2.0-roadmap.md` §3.4 dan §6.

## 1. Batas Lingkup

Dokumen ini memetakan mekanisme teknis ERP on-premise multi-perusahaan ke
ISO/IEC 27001:2022 Annex A dan menetapkan retensi ganda: telemetri operasional
bawaan `365` hari serta arsip fiskal UU KUP `10` tahun.

Sesuai `docs/roadmap/v1.9-v2.0-roadmap.md` §3.4 dan §6, **sertifikasi ISO/IEC
27001 formal adalah tanggung jawab ISMS organisasi yang memasang ERP ini**.
Repositori tidak menerbitkan sertifikat dan tidak menggantikan *Statement of
Applicability* (SoA), penilaian risiko, audit internal, atau audit badan
sertifikasi. Di luar lingkup: kebijakan organisasi, keamanan fisik/SDM,
pengelolaan pemasok, kontinuitas bisnis, dan runbook DR (`T5D-PR6`).

## 2. Matriks Kontrol Teknis ke ISO/IEC 27001:2022 Annex A

### 2.1 Akses dan Identitas

| Annex A | Tujuan kontrol | Mekanisme ERP | Bukti |
|---|---|---|---|
| `A.5.15` | Kendali akses berbasis peran | Izin RBAC di `database/seeders/PermissionSeeder.php`; penegakan `app/Http/Middleware/CheckPermission.php` (alias `permission` di `bootstrap/app.php`); `Employee::hasPermission()` di `app/Models/Employee.php`. | `tests/Feature/Permissions/NonGetRoutePermissionScanTest.php`; `docs/user-guide-permissions.md`. |
| `A.8.2` | Hak istimewa dibatasi | Izin `view_all_companies`/`view_all_branches`; resolusi perusahaan fail-closed di `app/Domain/Company/CompanyScopeResolver.php`; pembatasan cabang di `app/Support/Access/BranchScopeResolver.php`. | `tests/Feature/Permissions/`; `docs/user-guide-users.md`. |
| `A.8.3` | Pembatasan akses informasi | Query perusahaan dipusatkan di `app/Support/Company/CompanyQueryScope.php`; cabang user dipaksa ke cabang yang diizinkan; akses lintas perusahaan ditolak `403`. | `docs/development-patterns.md`. |
| `A.8.5` | Autentikasi aman | Sanctum (`config/sanctum.php`); TOTP `TwoFactorAuthenticatable` di `app/Models/User.php`, diverifikasi di login password (`app/Services/TwoFactor/LoginTwoFactorChallenge.php`), login sosial (`app/Http/Controllers/Api/SocialAuthController.php`), dan login POS (`app/Http/Controllers/Pos/V1/PosPkceAuthController.php`); PKCE S256 + `pos_terminal_id`; token terminal ditolak di API umum oleh `app/Http/Middleware/RejectRestrictedTokenOnGeneralApi.php`. | `tests/Feature/Auth/LoginTwoFactorTest.php`; `tests/Feature/SocialAuth/SocialTwoFactorTest.php`; `tests/Feature/Pos/PosPkceAuthAndTokenScopeRestrictionTest.php`. |

Catatan: 2FA diaktifkan sendiri oleh tiap pengguna di `/settings/two-factor` dan,
setelah aktif, wajib di semua jalur login. Belum ada pengaturan untuk mewajibkan
2FA per peran atau perusahaan; organisasi yang mewajibkannya perlu kontrol
kompensasi (§5).

### 2.2 Pemisahan Tugas (Segregation of Duties)

| Annex A | Tujuan kontrol | Mekanisme ERP | Bukti |
|---|---|---|---|
| `A.5.3` | Pemisahan tugas | `app/Contracts/EnforcesApprovalSoD.php`; self-approval ditolak di `app/Actions/Approvals/ResolveApprovalStepActorAction.php` dan `app/Actions/Approvals/ApproveApprovalRequestAction.php`; AP/AR/GL hanya dihapus saat draft (`app/Http/Controllers/Concerns/DeletesOnlyDraftDocuments.php`), pembatalan terposting via `app/Http/Controllers/Concerns/CancelsPostedDocuments.php`; jurnal terposting tidak dapat dihapus (`app/Http/Controllers/JournalEntryController.php`); izin `journal_entry.create` vs `posting_journal.edit` dipisah di `database/seeders/PermissionSeeder.php`. | `tests/Feature/Security/PipelineDelegationSodAssistantSecurityTest.php`; `docs/user-guide-approvals.md`. |
| `A.5.3` | Supervisor POS | Selisih kas Z-report di atas ambang menahan shift sampai supervisor berbeda user berizin `pos.shift.approve_variance` menyetujui (`app/Actions/Pos/ClosePosShiftAction.php`; endpoint `app/Http/Controllers/Pos/PosBackofficeController.php`); logout terminal dengan antrean belum sinkron wajib supervisor berbeda user (`app/Http/Controllers/Pos/V1/PosPkceAuthController.php`); atribusi supervisor/void di `app/Models/PosRefund.php` dan `app/Models/PosOrder.php`. | `tests/Feature/Pos/PosShiftAndZReportJournalTest.php`; `tests/Feature/Pos/PosBackofficeTerminalsAndShiftsTest.php`. |

### 2.3 Logging dan Pemantauan

| Annex A | Tujuan kontrol | Mekanisme ERP | Bukti |
|---|---|---|---|
| `A.8.15` | Pencatatan peristiwa | `activity_log` (`database/migrations/0001_01_01_000002_create_activity_log_table.php`) diisi `app/Models/Concerns/LogsFinancialActivity.php` (hanya perubahan, rahasia disaring); `app/Models/SecurityLog.php` + `app/Actions/SecurityLogs/RecordSecurityLogAction.php`; baca/ekspor via `app/Http/Controllers/AuditLogController.php`, `app/Http/Controllers/SecurityLogController.php`, `routes/api/audit-logs.php`, `routes/api/security-logs.php` (tanpa ubah/hapus). | `tests/Feature/AuditLog/AuditLogRecordingTest.php`; `tests/Feature/SecurityLogs/SecurityLogRetentionAndAlertTest.php`; `docs/user-guide-audit-logs.md`. |
| `A.8.16` | Pemantauan aktivitas | Deteksi lonjakan login gagal di `app/Actions/SecurityLogs/DetectFailedLoginBurstAction.php`; metadata IP/user agent di `app/Models/SecurityLog.php`; tampilan audit `app/Http/Resources/AuditLogs/AuditLogResource.php`. | `tests/Feature/SecurityLogs/SecurityLogRetentionAndAlertTest.php`; `docs/user-guide-security-logs.md`. |

### 2.4 Kriptografi dan Isolasi Penyimpanan

| Annex A | Tujuan kontrol | Mekanisme ERP | Bukti |
|---|---|---|---|
| `A.8.24` | Kriptografi | `Setting` dienkripsi/dekripsi `Crypt` di `app/Models/Setting.php`; PII HR (`nik_encrypted`, `npwp_16_encrypted`, rekening) di `app/Models/EmployeeHrProfile.php`; blind index HMAC via `config/privacy.php` + `app/Support/Privacy/PiiMasker.php`. | `tests/Feature/Privacy/`; `docs/user-guide-admin-settings.md`. |
| `A.5.33` | Isolasi penyimpanan | `config/filesystems.php`: disk privat `s3` (ekspor/backup/lampiran) dan `public_assets` (branding saja); chunk upload per purpose di `config/uploads.php`; pemindahan hanya setelah token valid via `app/Actions/Uploads/PromoteChunkedUploadAction.php`; model `app/Models/ChunkedUpload.php`. | `docs/user-guide-backup.md`; `docs/deployment.md`; `CHANGELOG.md`. |

### 2.5 Privasi dan Data Pribadi

| Annex A | Tujuan kontrol | Mekanisme ERP | Bukti |
|---|---|---|---|
| `A.5.34` / UU PDP No. 27/2022 | Perlindungan data pribadi | Masking + blind index `app/Support/Privacy/PiiMasker.php`; output HR dimasking `app/Http/Controllers/HrProfileController.php`; pseudonim AI `app/Services/Assistant/PersonPseudonymizer.php`; PII dikecualikan dari activity log (`app/Models/EmployeeHrProfile.php`, `app/Models/PayrollItem.php`); slip gaji `app/Services/Hr/PayslipPresenter.php`. | `tests/Feature/Privacy/`; `docs/user-guide-hrm-payroll.md`. |

Repositori **tidak menyimpan template biometrik** (sidik jari/wajah); fitur
biometrik HRM masih backlog `v2.0.0` (`docs/roadmap/v1.9-v2.0-roadmap.md`).
Operator wajib menetapkan dasar pemrosesan, retensi, dan hak subjek data UU PDP
sebelum mengaktifkannya.

## 3. Kebijakan Retensi Ganda

### 3.1 Telemetri operasional dan keamanan — bawaan `365` hari

- `activity_log` dipangkas `app/Actions/AuditLog/PruneAuditLogAction.php` (default `365` hari; setting `audit_log_retention_days`).
- `security_logs` dipangkas `app/Actions/SecurityLogs/PruneSecurityLogsAction.php` (default `365` hari; setting `security_log_retention_days`).
- Jadwal harian di `routes/console.php`; pruning operasional lain: `app/Console/Commands/PruneApiKeyUsageLogsCommand.php`, `app/Console/Commands/PruneStaleDeviceTokens.php`, `app/Console/Commands/PruneAssistantHistoryCommand.php`, `app/Actions/PaymentGateway/PrunePaymentWebhookEventsAction.php`, sesi PKCE `app/Models/PosAuthSession.php`.
- Operator **boleh mengarsipkan** log sebelum pruning (ekspor audit/keamanan tersedia) dan dapat memperpanjang retensi; default bukan batas maksimum.

### 3.2 Arsip fiskal UU KUP — `10` tahun, dikecualikan dari pruning

UU KUP Pasal 28 ayat (11) mewajibkan penyimpanan akuntansi `10` tahun. Tabel
berikut **tidak boleh** dipangkas/dihapus otomatis:

| Tabel | Model | Migrasi |
|---|---|---|
| `journal_entries` | `JournalEntry` | `database/migrations/2026_01_30_000000_create_coa_tables.php` |
| `journal_entry_lines` | `JournalEntryLine` | `database/migrations/2026_01_30_000000_create_coa_tables.php` |
| `customer_invoices` | `CustomerInvoice` | `database/migrations/2026_05_10_001000_create_customer_invoices_table.php` |
| `supplier_bills` | `SupplierBill` | `database/migrations/2026_05_10_000000_create_supplier_bills_table.php` |
| `ar_receipts` | `ArReceipt` | `database/migrations/2026_05_10_001200_create_ar_receipts_table.php` |
| `ap_payments` | `ApPayment` | `database/migrations/2026_05_10_000200_create_ap_payments_table.php` |
| `credit_notes` | `CreditNote` | `database/migrations/2026_05_10_001400_create_credit_notes_table.php` |
| `supplier_returns` | `SupplierReturn` | `database/migrations/2026_03_06_010000_create_supplier_returns_table.php` |
| `tax_invoices` | `TaxInvoice` | `database/migrations/2026_12_10_000006_create_tax_invoices_table.php` |
| `coretax_export_batches` | `CoretaxExportBatch` | `database/migrations/2026_12_10_000009_create_coretax_export_batches_and_templates_tables.php` |
| `pos_orders` | `PosOrder` | `database/migrations/2026_12_31_000402_create_pos_orders_and_variances_tables.php` |
| `pos_payments` | `PosPayment` | `database/migrations/2026_12_31_000402_create_pos_orders_and_variances_tables.php` |
| `pos_refunds` | `PosRefund` | `database/migrations/2026_12_31_000403_create_pos_refunds_tables.php` |
| `stock_movements` | `StockMovement` | `database/migrations/2026_03_03_000000_create_stock_movements_table.php` |
| `period_closings` | `PeriodClosing` | `database/migrations/2026_05_11_000600_create_period_closings_table.php` |

Pagar teknis:

1. Tidak ada model di atas yang memakai `Prunable`, `MassPrunable`, atau `SoftDeletes`, sehingga `model:prune` tidak menyentuhnya (bukti: `tests/Feature/Operations/FiscalAndOperationalRetentionBoundaryTest.php`).
2. Command pruning hanya menyasar log/token/sesi/antrean operasional; tidak ada query ke tabel fiskal.
3. Dokumen terposting tidak dapat dihapus via API (§2.2); AP/AR/GL memakai `app/Http/Controllers/Concerns/DeletesOnlyDraftDocuments.php`.
4. FK operasional memakai `restrictOnDelete()`, mis. `journal_entry_lines.account_id`, `pos_orders.tax_invoice_id`, `pos_orders.coretax_export_batch_id`, `pos_refunds.pos_order_id`, `pos_refunds.journal_entry_id`.
5. Agregat jurnal memakai `cascadeOnDelete` internal (`journal_entry_lines.journal_entry_id`, `journal_entries.fiscal_year_id`); penghapusan manual `fiscal_years`/`journal_entries` **dilarang** kebijakan dan harus dicabut dari hak DB produksi.

### 3.3 Matriks retensi

| Kelas data | Contoh | Retensi | Mekanisme | Hapus otomatis? |
|---|---|---|---|---|
| Telemetri audit | `activity_log` | `365` hari (dapat diubah) | `app/Actions/AuditLog/PruneAuditLogAction.php` | Ya, setelah arsip |
| Telemetri keamanan | `security_logs` | `365` hari (dapat diubah) | `app/Actions/SecurityLogs/PruneSecurityLogsAction.php` | Ya, setelah arsip |
| Token/sesi/antrean | token API, sesi PKCE, webhook | `24` jam–`365` hari | `routes/console.php` | Ya |
| Akuntansi/pajak | 15 tabel §3.2 | **`10` tahun (UU KUP)** | Tanpa pruning; backup operator | **Tidak** |
| PII HR | NIK, NPWP, rekening | Kebijakan operator + UU PDP | Enkripsi + masking | Tidak (alur otorisasi) |

## 4. Bukti Verifikasi dan Peran Operator

- `tests/Feature/Operations/FiscalAndOperationalRetentionBoundaryTest.php`: (a) tidak ada model fiskal *prunable*/soft-delete, (b) pruning log `> 365` hari tidak menghapus jurnal `9–10` tahun, (c) dokumen ini ada, path relatif valid, tanpa string merek terlarang.
- `tests/Feature/SecurityLogs/SecurityLogRetentionAndAlertTest.php` dan `tests/Feature/AuditLog/AuditLogRecordingTest.php`: retensi + perekaman log.

```bash
./vendor/bin/sail artisan test tests/Feature/Operations/FiscalAndOperationalRetentionBoundaryTest.php
./vendor/bin/sail artisan audit-logs:prune
./vendor/bin/sail artisan security-logs:prune
./vendor/bin/sail artisan schedule:list
```

Checklist operator:

1. Tetapkan `audit_log_retention_days`/`security_log_retention_days`; arsipkan log sebelum pruning.
2. Backup + media penyimpanan mencakup **minimal `10` tahun** untuk tabel fiskal.
3. Cabut `DELETE`/`TRUNCATE` tabel fiskal dari akun aplikasi/operasional; batasi ke perubahan tervalidasi.
4. Tinjau `view_all_companies`/`view_all_branches`; minta pengguna berhak tinggi mengaktifkan 2FA.
5. Tinjau `security_logs`, ekspor `activity_log`, dan simpan arsip di penyimpanan privat (`config/filesystems.php`).
6. Dokumentasikan SoA, risiko, audit internal, dan pelatihan dalam ISMS; dokumen ini hanya komponen teknis.

## 5. Kesenjangan dan Tanggung Jawab Operator

- Sertifikasi, SoA, audit internal, dan audit badan sertifikasi tidak berada di repositori ini (`docs/roadmap/v1.9-v2.0-roadmap.md` §6).
- 2FA bersifat opsional per pengguna dan tidak bisa diwajibkan lewat pengaturan; pantau kejadian `two_factor_enabled`/`two_factor_disabled`/`two_factor_reset` di log keamanan sebagai kontrol kompensasi.
- Penghapusan manual `fiscal_years`/`journal_entries` memicu cascade; larang dan cabut dari hak DB produksi.
- Retensi backup, pemantauan eksternal, NTP, dan keamanan fisik adalah tanggung jawab operator.
- Fitur biometrik HRM belum tersedia; jangan menyimpan template biometrik sebelum desain privasi disetujui.

## 6. Rujukan

- `docs/roadmap/v1.9-v2.0-roadmap.md` §3.4/§6; `CHANGELOG.md`; `docs/deployment.md`.
- `docs/user-guide-audit-logs.md`, `docs/user-guide-security-logs.md`, `docs/user-guide-backup.md`.
- ISO/IEC 27001:2022 Annex A; UU KUP Pasal 28 ayat (11); UU PDP No. 27/2022.

> **See also:** [disaster-recovery-runbook.md](../ops/disaster-recovery-runbook.md) (#1375) — runbook DR dan catatan drill restore yang terkait kontrol A.5.29–A.5.30 dan A.8.13.
