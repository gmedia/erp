# ERP

[![Quality Gate Status](https://sonarcloud.io/api/project_badges/measure?project=gmedia_erp&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=gmedia_erp)
[![Security Rating](https://sonarcloud.io/api/project_badges/measure?project=gmedia_erp&metric=security_rating)](https://sonarcloud.io/summary/new_code?id=gmedia_erp)
[![Technical Debt](https://sonarcloud.io/api/project_badges/measure?project=gmedia_erp&metric=sqale_index)](https://sonarcloud.io/summary/new_code?id=gmedia_erp)
[![Maintainability Rating](https://sonarcloud.io/api/project_badges/measure?project=gmedia_erp&metric=sqale_rating)](https://sonarcloud.io/summary/new_code?id=gmedia_erp)
[![Vulnerabilities](https://sonarcloud.io/api/project_badges/measure?project=gmedia_erp&metric=vulnerabilities)](https://sonarcloud.io/summary/new_code?id=gmedia_erp)

Sistem Enterprise Resource Planning (ERP) untuk perusahaan multi-entitas dan multi-cabang yang dirancang siap dijalankan on-premise. Aplikasi ini menyatukan proses keuangan, operasional, penjualan, pembelian, persediaan, manufaktur, SDM, dan pelaporan dalam satu basis data terpusat.

## Modul Utama

- **Master Data & Multi-Entitas** — produk, kategori, satuan, pelanggan, pemasok, karyawan, gudang, cabang, dan perusahaan; dukungan konsolidasi antar-entitas.
- **Akuntansi & Keuangan** — bagan akun berversi, jurnal umum/posting/berulang, tahun fiskal dan penutupan periode, multi-currency, rekonsiliasi bank, anggaran, AP/AR, treasury, laporan keuangan, serta Business Health Check (BHC).
- **Multi-Book & Sewa** — parallel multi-book (statutory/IFRS/tax), bridge antar-buku, eliminasi laba persediaan antar-perusahaan, dan akuntansi sewa (PSAK 116/IFRS 16).
- **Pajak Indonesia & Coretax** — mesin pajak data-driven, faktur pajak, bukti potong PPh, dan ekspor Coretax yang dibandingkan dengan contoh resmi DJP.
- **Penjualan & CRM** — order-to-cash, penomoran dokumen, penawaran/pesanan/faktur/retur, CRM omnichannel, Field Sales dengan GPS check-in, POS ritel, dan konektor marketplace.
- **Pembelian & Persediaan** — permintaan/pesanan pembelian, penerimaan dan retur pemasok, mutasi/penyesuaian/transfer/opname, lot/serial, FIFO/FEFO, landed cost, bin/rack, wave picking, dan RF WMS offline.
- **Manufaktur** — BOM berversi, perencanaan MRP, work center dan routing, finite CRP, QC, subkontrak, process co/by-product, PLM engineering change orders, dan MES shop-floor.
- **Proyek & Langganan** — tugas, timesheet, penagihan proyek, pengakuan pendapatan, serta langganan dan penagihan berulang.
- **SDM & Penggajian** — absensi, cuti, lembur, penggajian (PPh 21 TER, BPJS), rekrutmen/talent, absensi biometrik, dan portal karyawan (ESS).
- **Aset, Kendaraan & Alur Kerja** — aset tetap, kendaraan, persetujuan berjenjang, pipeline, notifikasi, dan log audit.
- **Portal Eksternal & Pembayaran** — portal pelanggan/pemasok, payment gateway/QRIS, bank H2H, SNAP BI, dan e-Meterai.
- **Integrasi & Otomasi** — webhook, API key terlingkup dengan OpenAPI, visual BPA rules, custom fields, pivot BI, migrasi data cutover, OCR dokumen on-premise, dan Asisten AI.
- **Observabilitas & Audit** — kesehatan sistem, Go-Live Readiness, audit ITGC, telemetry OpenTelemetry opsional, dan aplikasi mobile Android (Capacitor).

Status implementasi per modul dirujuk di [docs/database/IMPLEMENTATION_STATUS.md](docs/database/IMPLEMENTATION_STATUS.md), sedangkan riwayat rilis lengkap tersedia di [CHANGELOG.md](CHANGELOG.md).

## Teknologi

| Lapisan | Komponen |
|---------|----------|
| **Backend** | PHP 8.4 (Sail `docker/8.4`), Laravel 12 (`^12.77`), Laravel Sanctum, Fortify, Octane, Scramble, Laravel Socialite, Maatwebsite Excel, DomPDF |
| **Database, Cache & Storage** | MariaDB 11.4, Valkey, MinIO (kompatibel S3 via `league/flysystem-aws-s3-v3`) |
| **Frontend** | React 19, TypeScript 5.7, Vite 7, Tailwind CSS 4, komponen Shadcn UI (Radix UI), TanStack Query/Table, React Hook Form + Zod, React Router, Lucide Icons |
| **Mobile** | Capacitor 8 (Android), push notification, kamera, secure storage |
| **Pengujian & Kualitas** | Pest 4, Playwright, Larastan/PHPStan, Duster/Pint, ESLint 9, Prettier 3, FakerPHP, Mockery, Laravel IDE Helper, SonarCloud |
| **Integrasi & Observabilitas** | Sentry, Spatie Activity Log/Backup/Health, OpenTelemetry (opsional), Google Auth |

## Pengembangan Lokal

1. **Siapkan izin berkas** — Linux/macOS:
   ```bash
   sudo bash permission_setup.sh
   ```
   Windows 11 (Git Bash, atau PowerShell bila Git Bash terpasang):
   ```bash
   bash ./permission_setup.sh
   ```
2. **Pasang pre-push guard** (sekali per clone):
   ```bash
   git config core.hooksPath .githooks
   ```
   Guard menolak push dari branch tanpa pola `issue-N-slug`, issue yang belum berstatus `status:claimed`, atau yang tidak di-assign ke akun `gh` Anda; `project_setup.sh` juga memasangnya secara non-fatal.
3. **Periksa identitas kerja** sebelum mengklaim issue:
   ```bash
   gh auth status
   git config user.name
   git config user.email
   ```
   Pastikan akun `gh` adalah akun tim yang memiliki akses ke [daftar issue](https://github.com/gmedia/erp/issues); identitas git dipakai oleh pre-push guard.
4. **Jalankan setup proyek**:
   ```bash
   bash project_setup.sh
   ```
   Di Windows 11 gunakan `bash ./project_setup.sh`.
5. **Perbaiki bucket object storage** bila unggah logo gagal (`422`), object storage gagal, atau cek Kesehatan `object_storage` merah:
   ```bash
   bash scripts/minio-bucket.sh
   ```
6. **Buka aplikasi** di [http://localhost:82](http://localhost:82).

## Perintah Pengujian & Kualitas

```bash
# Pest — serial, satu group per modul
sail test --group <slug>

# E2E Playwright — jalankan dari host, Laravel tetap di Sail
bash scripts/e2e-full.sh tests/e2e/<modul>

# Analisis statis & tipe
sail bin phpstan analyze
npm run types

# Gaya kode PHP (menulis ulang berkas PHP yang berubah di branch)
timeout 900 ./vendor/bin/sail bin duster fix $(git diff --name-only origin/main...HEAD -- '*.php')

# Lint & format frontend (tanpa menulis ulang)
npm run lint:check
npm run format:check

# Audit ikon sidebar/menu
npm run check:menu-icons

# Opsional: autocompletion facade & PHPDoc model
sail artisan ide-helper:generate
sail artisan ide-helper:models -RW
```

> Duster hanya dijalankan pada berkas PHP yang berubah pada branch — jangan menjalankan `duster fix` untuk seluruh repositori.

## Dokumentasi & Riwayat Rilis

| Dokumen | Isi |
|---------|-----|
| [CHANGELOG.md](CHANGELOG.md) | Riwayat rilis dan catatan perubahan lengkap |
| [docs/upgrade/v3.10.3-to-v3.11.0.md](docs/upgrade/v3.10.3-to-v3.11.0.md) | Panduan upgrade terbaru (`v3.11.0`) |
| [docs/database/IMPLEMENTATION_STATUS.md](docs/database/IMPLEMENTATION_STATUS.md) | Status implementasi dan baseline per modul |
| [docs/operations/on-premise-production-install.md](docs/operations/on-premise-production-install.md) | Panduan instalasi produksi on-premise |
| [docs/operations/pilot-go-live-checklist.md](docs/operations/pilot-go-live-checklist.md) | Checklist pilot go-live |
| [docs/development-patterns.md](docs/development-patterns.md) | Pola pengembangan kanonis |
| [docs/ui-design-rules.md](docs/ui-design-rules.md) | Aturan desain dan konsistensi UI |
| [docs/api-error-codes.md](docs/api-error-codes.md) | Kode error dan format respons API |
| [docs/README.md](docs/README.md) | Indeks dokumentasi |
| [AGENTS.md](AGENTS.md) | Aturan kerja agent dan kontribusi |
