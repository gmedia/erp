# Kesiapan ISO/IEC 27001:2022 dan Kebijakan Retensi (T5D-PR5, #1374)

> Dokumen ini adalah **pemetaan kesiapan**, bukan sertifikasi. Sertifikasi ISO/IEC 27001
> berada di luar lingkup repositori: ISMS, Statement of Applicability (SoA), penilaian
> risiko, audit internal, dan audit badan sertifikasi adalah tanggung jawab organisasi
> yang memasang ERP ini.

Dokumen pendamping:

- [`docs/operations/iso-27001-control-mapping.md`](../operations/iso-27001-control-mapping.md): matriks kontrol Annex A terperinci dan pagar retensi fiskal (#1284). Dokumen ini tidak mengulangnya; dokumen ini menambahkan status, retensi lintas kelas data, checklist operator, dan gap register.
- [`docs/operations/disaster-recovery-runbook.md`](../operations/disaster-recovery-runbook.md) dan [`docs/operations/high-availability-blueprint.md`](../operations/high-availability-blueprint.md).

Status yang dipakai: `implemented` (ada mekanisme + bukti), `partial` (ada tetapi belum lengkap),
`operator-policy` (keputusan/tindakan organisasi), `gap` (belum ada).

## 1. Pemetaan kontrol Annex A

### 1.1 A.5 Kontrol organisasi

| Tema | Kapabilitas di repo | Bukti | Status |
|---|---|---|---|
| Kebijakan & peran (A.5.15 akses) | RBAC permission + middleware `permission` | `app/Http/Middleware/CheckPermission.php`; `database/seeders/PermissionSeeder.php`; `tests/Feature/Permissions/NonGetRoutePermissionScanTest.php` | implemented |
| Pemisahan tugas (A.5.3) | `EnforcesApprovalSoD`; self-approval ditolak; jurnal terposting tidak dihapus | `app/Contracts/EnforcesApprovalSoD.php`; `app/Actions/Approvals/ApproveApprovalRequestAction.php`; `tests/Feature/Security/PipelineDelegationSodAssistantSecurityTest.php` | implemented |
| Pemisahan tugas POS | Supervisor berbeda untuk selisih kas dan logout antrean | `app/Actions/Pos/ClosePosShiftAction.php`; `tests/Feature/Pos/PosShiftAndZReportJournalTest.php` | implemented |
| Penetapan peran berlebih (A.5.18 hak akses) | Tinjauan periodik hak akses | Tidak ada laporan tinjauan otomatis | operator-policy |
| Manajemen insiden (A.5.24-A.5.26) | Log keamanan + deteksi lonjakan login gagal; runbook DR | `app/Actions/SecurityLogs/DetectFailedLoginBurstAction.php`; `tests/Feature/SecurityLogs/SecurityLogRetentionAndAlertTest.php`; `docs/operations/disaster-recovery-runbook.md` | partial (tidak ada alur tiket/eskalasi formal dalam repo) |
| Kontinuitas bisnis (A.5.29-A.5.30) | Blueprint HA multi-node; prosedur backup | `docs/operations/high-availability-blueprint.md`; `tests/Feature/Operations/HighAvailabilityBlueprintTest.php`; `tests/Feature/Operations/DisasterRecoveryReadinessTest.php` | partial (uji pemulihan berkala di lingkungan operator) |
| Pemasok & cloud (A.5.19-A.5.23) | Konfigurasi object storage, pihak ketiga (payment gateway, Sentry) | `config/filesystems.php`; `config/sentry.php`; `docs/deployment.md` | operator-policy |
| Kepatuhan hukum (A.5.31) | Retensi fiskal UU KUP 10 tahun; PII UU PDP | `docs/operations/iso-27001-control-mapping.md` §3.2, §2.5 | partial (dasar hukum PII belum ditetapkan di repo) |

### 1.2 A.6 Kontrol SDM

| Tema | Kapabilitas di repo | Bukti | Status |
|---|---|---|---|
| Kesadaran & pelatihan (A.6.3) | Panduan pengguna | `docs/user-guide-*.md` | operator-policy |
| Pemutusan/perubahan kerja (A.6.5-A.6.6) | Nonaktifkan user & hak akses | Dikelola via modul user; tidak ada checklist offboarding otomatis | operator-policy |
| Kerahasiaan (A.6.6) | Masking PII | `app/Support/Privacy/PiiMasker.php`; `config/privacy.php` | implemented |

### 1.3 A.7 Kontrol fisik

Di luar lingkup repositori. Keamanan ruang server, CCTV, akses fisik, dan pembuangan media adalah
tanggung jawab operator. **Status: operator-policy.**

### 1.4 A.8 Kontrol teknologi

| Tema | Kapabilitas di repo | Bukti | Status |
|---|---|---|---|
| Identitas & autentikasi (A.8.5) | Sanctum token; TOTP pada login password, sosial, dan POS | `app/Services/TwoFactor/LoginTwoFactorChallenge.php`; `app/Http/Controllers/Api/SocialAuthController.php`; `tests/Feature/Auth/LoginTwoFactorTest.php`; `tests/Feature/SocialAuth/SocialTwoFactorTest.php` | partial (2FA opsional per pengguna; belum bisa diwajibkan) |
| Hak istimewa (A.8.2) | Izin `view_all_companies`/`view_all_branches`; fail-closed scope perusahaan | `app/Domain/Company/CompanyScopeResolver.php`; `app/Support/Access/BranchScopeResolver.php`; `tests/Feature/Permissions/` | implemented |
| Pembatasan akses informasi (A.8.3) | Scope query perusahaan/cabang terpusat | `app/Support/Company/CompanyQueryScope.php` | implemented |
| Token terminal (A.8.5) | Token POS dibatasi | `app/Http/Middleware/RejectRestrictedTokenOnGeneralApi.php`; `tests/Feature/Pos/PosPkceAuthAndTokenScopeRestrictionTest.php` | implemented |
| Pencatatan peristiwa (A.8.15) | `activity_log` (perubahan, rahasia disaring); `security_logs` | `app/Models/Concerns/LogsFinancialActivity.php`; `app/Models/SecurityLog.php`; `tests/Feature/AuditLog/AuditLogRecordingTest.php`; `tests/Feature/SecurityLogs/SecurityLogRecordingTest.php` | implemented |
| Pemantauan (A.8.16) | Sentry (error); deteksi login gagal; health check | `config/sentry.php` (DSN dari env); `app/Actions/SecurityLogs/DetectFailedLoginBurstAction.php`; `app/Http/Controllers/SystemHealthController.php` | partial (tidak ada SIEM/alert eksternal dalam repo) |
| Sinkronisasi waktu (A.8.17) | NTP | Di luar repo | operator-policy |
| Hak istimewa utility (A.8.18) | Command operator dibatasi via server | Di luar repo | operator-policy |
| Manajemen perubahan (A.8.32) | CI gate: Pest, PHPStan, lint, E2E terbatas; approval dokumen | `.github/workflows/tests.yml`; `docs/operations/` | implemented (CI); partial (tinjauan MR wajib belum tercatat formal) |
| Pemisahan lingkungan (A.8.31) | `.env.testing` terpisah; E2E di Sail | `AGENTS.md`; `.env.testing` | partial |
| Backup (A.8.13) | `backup:run` terjadwal; retensi backup terkonfigurasi | `routes/console.php` (`backup:run`); `config/backup.php`; `app/Backup/BackupRetentionSettings.php`; `docs/user-guide-backup.md` | implemented (kode); operator-policy (tujuan & uji restore) |
| Redundansi (A.8.14) | Blueprint multi-node | `docs/operations/high-availability-blueprint.md` | partial (blueprint, bukan topologi terpasang) |
| Kriptografi (A.8.24) | `Setting` dienkripsi `Crypt`; PII HR terenkripsi; blind index HMAC; hash password bcrypt (`BCRYPT_ROUNDS` di `.env.example`); TLS di reverse proxy | `app/Models/Setting.php`; `app/Models/EmployeeHrProfile.php`; `config/privacy.php`; `.env.example` (kunci saja) | implemented (enkripsi data); operator-policy (TLS & kunci) |
| Isolasi penyimpanan (A.8.22/A.5.33) | Disk privat dan publik dipisah; upload chunk dengan token | `config/filesystems.php`; `config/uploads.php`; `app/Actions/Uploads/PromoteChunkedUploadAction.php` | implemented |
| Pengembangan aman (A.8.25-A.8.28) | Validasi input via FormRequest; anti-pola terdokumentasi; test keamanan | `AGENTS.md`; `tests/Feature/Security/` | implemented |

## 2. Retensi data

Kode default vs kebijakan operator dibedakan secara eksplisit.

| Kelas data | Contoh | Default kode | Lokasi konfigurasi | Tindakan operator |
|---|---|---|---|---|
| Audit log (`activity_log`) | Perubahan data | **365 hari** (kode default) | `PruneAuditLogAction::DEFAULT_RETENTION_DAYS`; setting `audit_log_retention_days` | Tetapkan nilai resmi; arsipkan sebelum prune |
| Security log (`security_logs`) | Login, perubahan akses | **365 hari** (kode default) | `PruneSecurityLogsAction::DEFAULT_RETENTION_DAYS`; setting `security_log_retention_days` (`database/seeders/AuthenticationSettingSeeder.php`) | Tetapkan nilai resmi; tinjau sebelum prune |
| Dokumen & lampiran | Upload, PDF, Excel ekspor | Tidak ada pruning otomatis | `config/filesystems.php` (disk privat); `config/uploads.php` | **Operator policy**: tetapkan masa simpan per jenis dokumen |
| Backup | Snapshot DB & file | Harian 7 hari, harian 16 hari, mingguan 8 minggu (kode default) | `config/backup.php` `cleanup.default_strategy`; `app/Backup/BackupRetentionSettings.php` | **Operator policy**: sesuaikan dengan RPO/RTO dan kebijakan organisasi |
| Dokumen fiskal/pajak | Jurnal, faktur pajak, Coretax, POS terposting | **10 tahun** (UU KUP Pasal 28 ayat 11); tidak ada pruning | Tanpa pruning (lihat `docs/operations/iso-27001-control-mapping.md` §3.2) | **Operator policy**: pastikan backup & media arsip mencakup 10 tahun |
| Token/sesi/antrean | Token API, sesi PKCE, webhook | 24 jam–365 hari (kode default) | `routes/console.php` | Opsional: sesuaikan |
| Data pribadi HR | NIK, NPWP, rekening | Tidak ada pruning (alur otorisasi) | `app/Models/EmployeeHrProfile.php` | **Operator policy**: dasar pemrosesan & retensi sesuai UU PDP |

Catatan: angka "kode default" di atas berasal dari konstanta dan konfigurasi di repo; nilai
pada instalasi nyata dapat berbeda karena setting database dan `.env` operator.

## 3. Checklist kebijakan operator

Keputusan yang wajib ditetapkan dan didokumentasikan oleh organisasi pemasang:

- [ ] **Kebijakan password:** panjang minimum dan kompleksitas. Kode saat ini hanya `min:8` pada reset password (`app/Http/Controllers/Api/AuthController.php`).
- [ ] **Penegakan 2FA:** tentukan apakah 2FA wajib. Pengguna mengaktifkannya sendiri di `/settings/two-factor`; sistem belum bisa mewajibkannya. Bila wajib, tetapkan prosedur dan pantau kejadian 2FA di log keamanan.
- [ ] **Tujuan backup:** tetapkan disk/bucket tujuan (`config/backup.php` `destination`) dan lokasi di luar server aplikasi.
- [ ] **Uji restore:** jadwalkan uji pemulihan backup berkala dan catat hasilnya.
- [ ] **Log shipping:** tentukan apakah `activity_log`/`security_logs` dikirim ke penyimpanan terpusat atau SIEM.
- [ ] **Override retensi:** tetapkan `audit_log_retention_days` dan `security_log_retention_days` sesuai kebijakan; arsipkan sebelum prune (`audit-logs:prune`, `security-logs:prune`).
- [ ] **Retensi dokumen:** tetapkan masa simpan lampiran dan dokumen ekspor.
- [ ] **Kadensi tinjauan akses:** tinjau `view_all_companies`/`view_all_branches` dan hak istimewa pengguna minimal setiap kuartal.
- [ ] **Offboarding:** nonaktifkan akun dan cabut token Sanctum saat pegawai keluar.
- [ ] **DSN Sentry:** isi `SENTRY_LARAVEL_DSN` di lingkungan operator dengan nilai milik organisasi (jangan commit).
- [ ] **TLS & reverse proxy:** pastikan HTTPS dan `HOST_IP` terikat ke loopback atau jaringan privat.
- [ ] **Hak DB fiskal:** cabut `DELETE`/`TRUNCATE` dari akun aplikasi untuk tabel fiskal (lihat §3.2 pada dokumen kontrol).
- [ ] **Dasar hukum PII (UU PDP):** tetapkan dasar pemrosesan, retensi, dan prosedur hak subjek data sebelum fitur HR sensitif aktif.

## 4. Gap register (prioritas)

| No | Prioritas | Gap | Dampak | Tindak lanjut yang disarankan (tanpa perubahan kode di PR ini) |
|---|---|---|---|---|
| G1 | Tinggi | 2FA tidak bisa diwajibkan (A.8.5); login password menegakkannya hanya bila pengguna mengaktifkannya (#2076) | Autentikasi satu faktor pada akun berhak tinggi yang belum mengaktifkan 2FA | Issue baru: opsi wajib 2FA per peran/perusahaan. |
| G2 | Tinggi | Tidak ada kebijakan password selain `min:8` pada reset (A.5.17/A.8.5) | Password lemah diterima | Issue baru: aturan kompleksitas + cek password bocor di FormRequest auth. |
| G3 | Tinggi | Tes `tests/Feature/Privacy/` yang dirujuk `iso-27001-control-mapping.md` §2.5 dan §4 **tidak ada** (direktori tidak ditemukan) | Klaim privasi di dokumen belum berbukti | Issue baru: tambah tes privasi (PiiMasker, blind index) atau perbaiki rujukan. |
| G4 | Sedang | Tidak ada tinjauan hak akses berkala tercatat (A.5.18) | Hak berlebih tidak terdeteksi | Issue baru: laporan access review + pengingat periodik. |
| G5 | Sedang | Tidak ada pruning/retensi kebijakan untuk dokumen & lampiran (A.5.33/A.8.10) | Penyimpanan dan kepatuhan tidak jelas | Issue baru: setting masa simpan per purpose di `config/uploads.php`. |
| G6 | Sedang | Tidak ada integrasi SIEM/log shipping bawaan (A.8.15/A.8.16) | Deteksi insiden bergantung operator | Issue baru: ekspor berkala `security_logs` ke sink eksternal. |
| G7 | Sedang | Uji restore backup belum terotomasi (A.8.13) | Pemulihan belum terbukti | Issue baru: tes restore terjadwal di lingkungan staging. |
| G8 | Rendah | Alur insiden formal (tiket, eskalasi, pelaporan) belum ada di repo (A.5.24-A.5.26) | Respons insiden tidak terdokumentasi | Lengkapi runbook; hubungkan ke proses ISMS organisasi. |
| G9 | Rendah | Checklist offboarding otomatis belum ada (A.6.5) | Akun tertinggal setelah keluar | Issue baru: aksi massal nonaktifkan user + cabut token. |

## 5. Lampiran bukti

Perintah verifikasi yang dijalankan pada basis `origin/main` (`1120a6308`), dilakukan di worktree
terpisah. Hasil ringkas tercantum di bawah.

| Perintah | Hasil ringkas |
|---|---|
| `rg -ln "AuditLog\|SecurityLog\|two_factor\|retention\|backup:run" app config docs` | Ditemukan di `app/Actions/AuditLog/*`, `app/Actions/SecurityLogs/*`, `app/Models/SecurityLog.php`, `config/backup.php`, `routes/console.php` (`backup:run`). |
| `test -f` untuk setiap file yang dirujuk (`LogsFinancialActivity`, `CheckPermission`, `EnforcesApprovalSoD`, `DetectFailedLoginBurstAction`, `SocialLoginPolicy`, `RejectRestrictedTokenOnGeneralApi`, `PiiMasker`, `config/privacy.php`, `config/sentry.php`, `config/fortify.php`, `DeletesOnlyDraftDocuments`) | Semua ada. `config/hashing.php` **tidak ada** (Laravel default). |
| `ls tests/Feature/Privacy` | **Tidak ada.** |
| `ls tests/Feature/Operations tests/Feature/SecurityLogs tests/Feature/AuditLog` | Ada: `FiscalAndOperationalRetentionBoundaryTest.php`, `HighAvailabilityBlueprintTest.php`, `DisasterRecoveryReadinessTest.php`, `SecurityLogRetentionAndAlertTest.php`, `SecurityLogRecordingTest.php`, `AuditLogRecordingTest.php`. |
| `rg -n "DEFAULT_RETENTION_DAYS" app/Actions` | `365` untuk audit dan security log. |
| `rg -n "keep_all_backups_for_days\|keep_daily\|keep_weekly" config/backup.php` | `7`, `16`, `8` (minggu). |
| `rg -n "min:8" app/Http/Controllers/Api/AuthController.php` | Hanya untuk reset password. |
| `rg -n "backup:run" routes/console.php` | Terjadwal. |

Pengujian: tes `tests/Feature/Operations/FiscalAndOperationalRetentionBoundaryTest.php` memeriksa
dokumen kontrol ISO existing; dokumen ini tidak dijalankan di CI tambahan (docs-only).

## 6. Ringkasan jumlah status

Dihitung dari baris tabel §1.1, §1.2, §1.4 (status pertama tiap baris; baris bertanda
ganda dihitung pada status pertamanya). A.7 berupa paragraf, bukan baris tabel.

- implemented: 13 baris
- partial: 7 baris
- operator-policy: 7 baris (ditambah A.7 sebagai satu paragraf operator-policy)
- gap: 0 baris (gap dikelola di §4 sebagai 9 butir)
