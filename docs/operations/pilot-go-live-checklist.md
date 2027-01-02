# Checklist Pilot Go-Live On-Premise (`v3.11.0`)

Checklist operasional ringkas untuk instalasi pilot/produksi baru ERP on-premise. Berlaku untuk pilot go-live sejak rilis target `v3.11.0` (status tag mengikuti proses rilis; checklist ini tidak mengandaikan tag sudah tersedia). Jalankan berurutan dan simpan bukti (keluaran perintah, tangkapan layar, atau checksum) di tiket operasi.

> Jangan pernah menyalin isi `.env.production` atau rahasia apa pun ke tiket, log, atau repositori.

Berkas terkait:

- [Instalasi Produksi On-Premise](./on-premise-production-install.md)
- [Upgrade Rolling dan Rollback On-Premise](./on-premise-upgrade-rollback.md)
- [Panduan Upgrade v3.10.3 → v3.11.0](../upgrade/v3.10.3-to-v3.11.0.md)
- [Panduan Upgrade v3.10.2 → v3.10.3](../upgrade/v3.10.2-to-v3.10.3.md)
- [Panduan Upgrade v3.10.1 → v3.10.2](../upgrade/v3.10.1-to-v3.10.2.md)
- [Panduan Upgrade v3.10.0 → v3.10.1](../upgrade/v3.10.0-to-v3.10.1.md)
- [Panduan Upgrade v3.9.9 → v3.10.0](../upgrade/v3.9.9-to-v3.10.0.md)
- [Panduan Upgrade v3.9.8 → v3.9.9](../upgrade/v3.9.8-to-v3.9.9.md)
- [Panduan Upgrade v3.9.7 → v3.9.8](../upgrade/v3.9.7-to-v3.9.8.md)
- [Panduan Upgrade v3.9.6 → v3.9.7](../upgrade/v3.9.6-to-v3.9.7.md)
- [Panduan Upgrade v3.9.5 → v3.9.6](../upgrade/v3.9.5-to-v3.9.6.md)
- [Panduan Upgrade v3.9.4 → v3.9.5](../upgrade/v3.9.4-to-v3.9.5.md)
- [Panduan Upgrade v3.9.3 → v3.9.4](../upgrade/v3.9.3-to-v3.9.4.md)
- [Panduan Upgrade v3.9.2 → v3.9.3](../upgrade/v3.9.2-to-v3.9.3.md)
- [Panduan Upgrade v3.9.1 → v3.9.2](../upgrade/v3.9.1-to-v3.9.2.md)
- [Panduan Upgrade v3.9.0 → v3.9.1](../upgrade/v3.9-to-v3.9.1.md)
- [Panduan Upgrade v3.8.0 → v3.9.0](../upgrade/v3.8-to-v3.9.md)
- [Panduan Upgrade v3.7.1 → v3.8.0](../upgrade/v3.7-to-v3.8.md)
- [Panduan Upgrade v3.7.0 → v3.7.1](../upgrade/v3.7-to-v3.7.1.md)
- [Panduan Upgrade v3.6 → v3.7](../upgrade/v3.6-to-v3.7.md)
- [Panduan Upgrade v3.5 → v3.6](../upgrade/v3.5-to-v3.6.md)
- [Panduan Upgrade v3.4 → v3.5](../upgrade/v3.4-to-v3.5.md)
- [Panduan Upgrade v3.3 → v3.4](../upgrade/v3.3-to-v3.4.md)
- [Panduan Upgrade v3.2 → v3.3](../upgrade/v3.2-to-v3.3.md)
- [Runbook Disaster Recovery](./disaster-recovery-runbook.md)
- [Panduan Migrasi Data (Cutover Terpandu)](../user-guide-data-migration.md)
- [Panduan Kesehatan Sistem](../user-guide-system-health.md)

## 1. Pra-Instalasi & Rahasia

- [ ] Docker Engine dan Docker Compose v2 tersedia; kapasitas disk untuk `mariadb_data`, `valkey_data`, `minio_data`, dan `app_logs` memadai.
- [ ] `.env.production` dibuat dari `.env.production.example`, di-`chmod 600`, disimpan di vault/secret manager, dan tidak pernah di-commit.
- [ ] Semua placeholder `CHANGE_ME_*` diganti rahasia acak (database, root database, Valkey, MinIO, `BACKUP_ARCHIVE_PASSWORD`); installer menolak placeholder, nilai lemah, dan `APP_DEBUG=true`.
- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `RUN_MIGRATIONS=false`, `HOST_IP=127.0.0.1`, `QUEUE_CONNECTION=redis`, `SESSION_DRIVER=redis`, `CACHE_STORE=redis`, `FILESYSTEM_DISK=s3`, `EXPORT_DISK=s3`, dan `OTEL_ENABLED=false` sesuai contoh.
- [ ] `APP_URL` dan `FRONTEND_URL` memakai domain HTTPS perusahaan (mis. `https://erp.example.com`); `APP_KEY=` dibiarkan kosong untuk instalasi pertama agar installer membuatnya sekali. Pada `APP_ENV=production`, `erp:doctor --strict` sengaja mewajibkan `APP_URL` berskema `https://`, sehingga rehearsal lokal HTTP-only melaporkan `11/12` sampai berada di belakang terminasi TLS atau `APP_URL` disetel HTTPS.
- [ ] Rencana terminasi TLS/reverse proxy siap (`X-Forwarded-Proto: https`, `X-Forwarded-For`); hanya nginx yang mem-publish port host dan terikat ke loopback. `HTTPS_PORT` di `.env.production` disediakan untuk operator yang menambahkan terminasi TLS langsung di `nginx-prod.conf`; stack Compose default hanya mem-publish port HTTP `80` loopback-only di belakang reverse proxy TLS host.
- [ ] Rencana cutover disepakati: sumber data lama, penanggung jawab, jendela cutover, dan salinan data pembanding.

## 2. Instalasi Stack & `PermissionSeeder`/`MenuSeeder`/`PermissionPresetSeeder`

- [ ] Jalankan installer untuk pilot/produksi baru (opsional tambahkan `--init-reference` untuk menyemai `PermissionSeeder`, `MenuSeeder`, dan `PermissionPresetSeeder` sekaligus):

    ```bash
    bash scripts/ops/install-onprem.sh --env-file .env.production --init-reference
    ```

    Installer memvalidasi env, menyalakan data tier dan bucket privat, membuat `APP_KEY`, menjalankan `migrate --force` sekali, lalu bila `--init-reference` diberikan, menyemai hanya `PermissionSeeder`, `MenuSeeder`, dan `PermissionPresetSeeder` (tanpa `CoaSeeder`; `PermissionPresetSeeder` ikut mulai `v3.7.1`). Installer kemudian menyalakan stack, memicu heartbeat antrean/scheduler, menjalankan backup awal, dan menjalankan `system-health:run` agar hasil pemeriksaan kesehatan tersimpan langsung tersedia sehingga cek `operational_health` mulai `ok` tanpa menunggu jadwal 5 menit, lalu menjalankan `erp:doctor --strict` (`12/12` OK) serta cek `/up`.

- [ ] `--init-reference` aman dipakai sebelum `php artisan erp:bootstrap-company` karena tidak menjalankan `CoaSeeder`; `CoaSeeder` mem-posting jurnal modal pembukaan fiktif (Rp 1 miliar) dan meng-hardcode tahun fiskal 2025/2026 sehingga tidak dipakai untuk pilot/produksi baru.
- [ ] Alternatif tanpa `--init-reference`: semai hanya izin dan menu (idempoten) sebelum bootstrap perusahaan:

    ```bash
    docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml exec -T app-1 \
      php artisan db:seed --class=PermissionSeeder --force --no-interaction

    docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml exec -T app-1 \
      php artisan db:seed --class=MenuSeeder --force --no-interaction
    ```

- [ ] **Wajib bila tidak memakai `--init-reference`, atau bila memakai installer `v3.7.0`:** pasang enam paket izin bawaan setelah `PermissionSeeder`. Installer `v3.7.0` tidak menjalankannya; mulai `v3.7.1`, `--init-reference` menjalankannya otomatis. Tanpa paket bawaan, tab **Paket Izin** kosong. Aman dijalankan ulang:

    ```bash
    docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml exec -T app-1 \
      php artisan db:seed --class=PermissionPresetSeeder --force --no-interaction
    ```

- [ ] Verifikasi `/up`, `/nginx-health`, `php artisan erp:doctor --strict`, dan tidak ada port internal yang terbuka ke host.
- [ ] Pastikan image yang berjalan dan `APP_IMAGE` di `.env.production` sesuai rilis target.

## 3. Bootstrap Perusahaan (`erp:bootstrap-company`)

- [ ] Siapkan data perusahaan nyata: nama legal (bukan placeholder), NPWP/tax id, mata uang ISO, cabang pusat, gudang utama + kode, industri (`general|trading|services|manufacturing`), tahun fiskal 4 digit, email/nama admin, dan password admin minimal 12 karakter dari vault.
- [ ] Pastikan `PermissionSeeder` sudah berjalan dan belum ada pengguna lain. Jalankan bootstrap (zero-migration, idempoten, tanpa data demo/jurnal saldo awal palsu):

    ```bash
    docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml exec -T app-1 \
      php artisan erp:bootstrap-company \
      --name="PT Nusantara Sejahtera" \
      --tax-id="01.234.567.8-901.000" \
      --currency=IDR \
      --branch-name="Kantor Pusat" \
      --warehouse-name="Gudang Utama" \
      --warehouse-code=WH-MAIN \
      --industry=general \
      --fiscal-year=2026 \
      --admin-email="owner@example.com" \
      --admin-name="Administrator" \
      --password-stdin --json --force < /run/secrets/erp_admin_password
    ```

- [ ] Sesuaikan `--fiscal-year` dengan tahun berjalan. Password hanya lewat `--password-stdin` atau `--password-env=<VAR>` (saling eksklusif) atau prompt TTY interaktif; jangan menulis password di argumen CLI. Pada `APP_ENV=production` non-interaktif, `--force` wajib. Tidak ada opsi `--branch-code`; idempotensi cabang memakai `(company_id, name)`.
- [ ] Periksa ringkasan `--json` (tanpa rahasia): Currency, Company (`is_default=true`), setting `company_name` (fill-if-empty), Branch, Warehouse, `AccountingBook` statutory, FiscalYear open, CoaVersion aktif + preset akun industri tanpa jurnal pembukaan, setting akun fill-if-empty (termasuk `39900` clearing dan akun pajak), TaxGroup/TaxRule company-scoped (kecuali `--skip-tax-rules`), User + Employee + Employment aktif (`is_current=true`), dan seluruh permission tersinkron ke admin pertama.
- [ ] Bootstrap juga mengisi data acuan berikut selama tabelnya masih kosong. Menjalankan ulang tidak menimpa penyesuaian perusahaan:

    | Data acuan                              | Isi                                                                                                                          |
    | --------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------- |
    | Satuan dan jenis cuti                   | 20 satuan umum dan 5 jenis cuti                                                                                              |
    | Tarif penggajian                        | BPJS (termasuk batas upah Jaminan Pensiun Rp11.086.300 sejak 1 Maret 2026), PPh 21 (TER, Pasal 17, PTKP), dan pengali lembur |
    | Komponen gaji                           | 9 komponen standar, termasuk Gaji Pokok                                                                                      |
    | Pipeline permintaan & pesanan pembelian | `pr_lifecycle` dan `po_lifecycle`                                                                                            |
    | Alur persetujuan                        | Satu langkah oleh administrator pertama untuk permintaan pembelian, pesanan pembelian, dan penggajian                        |

- [ ] Verifikasi guard: nama placeholder (`PT. Default Company`, `demo`, `sample`, `dummy`, `contoh`, dll.) ditolak, instalasi yang sudah memiliki pengguna lain ditolak, dan email akun demo bawaan memunculkan peringatan.

## 4. Logo Perusahaan & Pengaturan Wajib

- [ ] Login sebagai admin pertama; pastikan tidak memakai akun demo bawaan atau password `password`.
- [ ] Unggah logo perusahaan melalui UI Pengaturan (`/companies`) agar cek `company_profile` berubah dari `failed` menjadi `ok`.
- [ ] Verifikasi profil perusahaan: nama legal, NPWP, mata uang dasar, cabang, gudang, tahun fiskal terbuka, CoaVersion aktif, dan aturan pajak company-scoped.
- [ ] Tinjau pengguna, role, dan permission; lengkapi pengaturan wajib lain (notifikasi, backup bucket, profil `assistant` bila dipakai).
- [ ] Beri izin karyawan lewat **Paket Izin** (`/permissions`), lalu tambahkan hak menyetujui atau menghapus satu per satu. Seseorang hanya bisa memberikan izin yang ia miliki sendiri, jadi pertahankan minimal satu administrator tepercaya yang memegang semua izin.
- [ ] Tunjuk administrator kedua yang juga memegang semua izin, termasuk `user.reset_two_factor`. Administrator pertama sudah memilikinya dari bootstrap, tetapi tidak ada yang bisa mereset 2FA akunnya sendiri di halaman **Pengguna**. Setelah itu, minta keduanya mengaktifkan 2FA di **Pengaturan > Autentikasi Dua Faktor** dan menyimpan kode pemulihannya.
- [ ] Isi SMTP di **Pengaturan** atau `MAIL_*` di `.env.production`, dan ganti alamat pengirim contoh. Tombol **Kirim Email** menolak `hello@example.com` dan, mulai `v3.7.1`, juga `no-reply@example.com` dari `.env.production.example`. `app-1` dan `app-2` harus bisa menjangkau server SMTP, karena dokumen dikirim langsung saat tombol ditekan. Mulai `v3.8.0`, worker `queue` memakai SMTP yang sama untuk email notifikasi; selama host atau pengirimnya belum benar, email itu dilewati dengan peringatan `notification_email.smtp_not_configured` di log. Mulai `v3.9.0`, email permintaan persetujuan baru dikirim hanya lewat jalur notifikasi ini (satu email per permintaan, mengikuti kanal dan preferensi notifikasi), sehingga SMTP di **Pengaturan** wajib terisi benar bila penyetuju mengandalkan email.
- [ ] Uji **Kirim Email** dan **Unduh PDF** pada satu penawaran dengan alamat penerima internal. Pastikan email diterima, dan logo, nama, serta NPWP di kop PDF benar.
- [ ] Bila bootstrap dijalankan dengan `--skip-tax-rules`, buat aturan pajak manual sebelum sign-off.
- [ ] Isi data yang berbeda di setiap perusahaan dan sengaja tidak dibuatkan bootstrap: departemen, jabatan, serta kategori pelanggan, pemasok, dan produk. Formulir karyawan, pelanggan, pemasok, dan produk membutuhkannya.
- [ ] Tinjau penyetuju di **Alur Persetujuan** (`/approval-flows`). Administrator pertama menjadi penyetuju semua alur bawaan.
- [ ] Tunjuk penyetuju penggajian yang ditempatkan di **cabang lain** dari karyawan yang digaji, dan yang tidak mengajukan penggajiannya. Pengaju dan semua penerima gaji di sebuah payroll run tidak boleh menyetujuinya, dan semua karyawan aktif di cabang itu ikut dihitung. Bila perusahaan hanya punya satu cabang, buat cabang tersendiri untuk penyetuju, mis. "Kantor Direksi".
- [ ] Isi gaji di formulir atau impor karyawan; nilainya otomatis menjadi komponen Gaji Pokok. Isi juga profil HR untuk **semua** karyawan aktif di cabang, termasuk administrator, karena perhitungan ditolak bila ada satu saja yang belum terisi.
- [ ] Siapkan pengguna kedua dengan izin `supplier_bill.approve_match_variance`. Tagihan yang jumlah atau harganya berbeda dari pesanan pembelian dan penerimaan barang menunggu persetujuan selisih, dan pembuat tagihan tidak bisa menyetujuinya sendiri. Untuk tagihan barang dari pesanan pembelian, pilih **Item PO** di setiap baris agar jumlah dan harganya dicocokkan.
- [ ] Baris pesanan penjualan yang tidak memilih akun memakai akun `41000` saat dikonfirmasi. Bila akun itu diganti atau dijadikan akun induk, akun pendapatan wajib dipilih di setiap baris.

## 5. Migrasi Cutover (Unduh CSV/XLSX & Paket ZIP, Referensi, Staging, Rekonsiliasi Dry-Run, Commit)

- [ ] Buka wizard `/settings/data-migration` (izin `data_migration`), pilih sistem sumber (`accurate`, `jurnal`, `odoo`, atau `excel_standard`) dan jenis data.
- [ ] Unduh template melalui tombol **Unduh CSV** atau **Unduh XLSX** untuk templat tunggal, atau tombol **Unduh Paket ZIP (CSV)** / **Unduh Paket ZIP (XLSX)** untuk paket delapan templat. Switch **Sertakan baris ilustrasi** (default nonaktif) menambahkan satu baris ilustrasi netral ke templat tunggal maupun paket ZIP. Tombol ZIP tersedia sebelum jenis data dipilih dan berada di luar blok `template-headers`. Endpoint terautentikasi:

    ```http
    GET /api/data-migration/templates/{sourceSystem}/{entityType}?format=csv|xlsx&sample=0|1
    GET /api/data-migration/templates/{sourceSystem}/bundle?format=csv|xlsx&sample=0|1
    GET /api/data-migration/references
    ```

    Respons templat tunggal memakai `X-Content-Type-Options: nosniff` dan `Cache-Control: no-store`. Kolom identifier disimpan sebagai teks pada XLSX untuk menjaga nol di depan; `sample=1` berisi satu baris ilustrasi netral, `sample=0` hanya header; `branch_code` pada baris ilustrasi sengaja kosong agar diisi sesuai id/nama/ULID cabang nyata. Paket ZIP (`application/zip`, `cutover-{sourceSystem}-bundle-{format}.zip`) berisi delapan templat berurutan `01-customers`, `02-suppliers`, `03-products`, `04-gl_opening_balances`, `05-open_ar_invoices`, `06-open_ap_bills`, `07-opening_inventory`, `08-fixed_assets`, ditambah `README.txt`; impor `04-gl_opening_balances` sebelum `05`–`08`.

- [ ] Buka panel **Referensi Cabang & Gudang** di langkah unggah untuk melihat cabang dan gudang yang dapat diakses pada perusahaan aktif (data dimuat lazy saat panel dibuka). Gunakan tombol salin untuk menyalin ULID/ID cabang ke `branch_code` dan kode gudang ke `warehouse_code`; gudang tanpa kode ditandai **Kode belum diisi**. `branch_code` wajib untuk entitas keuangan `04`–`08` dan opsional untuk master `01`–`03`.
- [ ] Isi data sesuai template, unggah, tinjau pemetaan kolom, lalu staging; perbaiki baris tidak valid dan staging ulang bila perlu.
- [ ] Jalankan **Dry-run** untuk batch keuangan (sertakan batch keuangan terkait); pastikan jurnal seimbang (Dr = Cr) di setiap cabang, akun `39900` = `0,00` di setiap cabang, tahun fiskal/periode terbuka, dan status **Siap di-commit**. Periksa rekonsiliasi subledger.
- [ ] Klik **Commit cutover** (izin `data_migration.commit`), tunggu status **Sudah di-commit**, lalu verifikasi jurnal saldo awal dan master hasil migrasi.
- [ ] Siapkan rencana rollback cutover dua tingkat (izin `data_migration.rollback`) sebelum periode ditutup.

## 6. Sign-Off `Go-Live Readiness` (Seluruh 13 Cek)

- [ ] Buka halaman Kesehatan Sistem / Go-Live Readiness (`/system-health`). Pahami status keseluruhan: `ready` bila semua cek `ok`, `attention` bila ada `warning` tanpa `failed`, dan `blocked` bila ada `failed`.

| Kode cek                  | Scope        | Ekspektasi setelah bootstrap          | Arti status                                                                                                                                                                                 |
| ------------------------- | ------------ | ------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `company_profile`         | company      | `failed` → `ok` setelah logo diunggah | `failed` bila nama placeholder/kosong, `tax_id` kosong, mata uang dasar kosong, atau logo belum ada                                                                                         |
| `branches_and_warehouses` | company      | `ok`                                  | `ok` bila minimal ada satu cabang dan satu gudang; selain itu `failed`                                                                                                                      |
| `tax_rules`               | company      | `ok`                                  | `ok` bila ada aturan pajak aktif company-scoped; `failed` bila kosong (mis. `--skip-tax-rules`)                                                                                             |
| `cutover_migration`       | company      | `warning`                             | `ok` bila ada batch cutover berstatus committed; `warning` bila belum dipakai atau batch belum committed (opsional)                                                                         |
| `payroll_approval`        | company      | `ok`                                  | `failed` bila belum ada alur persetujuan penggajian aktif; `warning` bila penyetujunya digaji di cabang yang sama dengan karyawan lain, sehingga penggajian cabang itu tidak bisa disetujui |
| `fiscal_year`             | installation | `ok`                                  | `ok` bila tahun fiskal `open` mencakup tanggal hari ini; `failed` bila tidak ada                                                                                                            |
| `coa_structure`           | installation | `ok`                                  | `ok` bila CoaVersion aktif memiliki akun daun postable; `failed` bila tidak ada                                                                                                             |
| `sales_revenue_account`   | installation | `ok`                                  | `ok` bila akun pendapatan bawaan `41000` ada di COA aktif dan bukan akun induk; `failed` bila tidak                                                                                         |
| `purchase_approval`       | installation | `ok`                                  | `ok` bila permintaan dan pesanan pembelian sama-sama punya pipeline dan alur persetujuan aktif; selain itu `failed`                                                                         |
| `payroll_rates`           | installation | `ok`                                  | `ok` bila tarif BPJS (JKN, JHT, JP, JKM, dan minimal satu tingkat JKK), PTKP, TER, dan Pasal 17 berlaku hari ini; selain itu `failed`                                                       |
| `reference_data`          | installation | `ok`                                  | `ok` bila satuan, jenis cuti, komponen gaji, dan tarif lembur sudah terisi; `failed` bila salah satunya kosong                                                                              |
| `default_credentials`     | installation | `ok`                                  | `warning` bila akun demo bawaan masih memakai password `password`; `ok` bila tidak                                                                                                          |
| `operational_health`      | installation | `ok`                                  | `ok` bila hasil tersimpan `backup`, `queue`, `scheduler`, dan `production_config` semuanya `ok`; `warning` bila belum pernah dicek/hilang/warning; `failed` bila ada `failed`/`crashed`     |

- [ ] Konfirmasi urutan transisi: setelah bootstrap → `blocked` (`company_profile` failed, `cutover_migration` warning, sisanya `ok`); setelah logo diunggah → `attention`; setelah cutover di-commit → `ready` (13/13 `ok`). `payroll_approval` berubah menjadi `warning` begitu karyawan lain ditempatkan di cabang penyetuju, dan kembali `ok` setelah penyetujunya ditunjuk dari cabang lain.
- [ ] Catat sign-off di tiket operasi: tanggal, penanggung jawab, status keseluruhan, skor (`x/13`), dan alasan bila ada `warning` yang diterima (mis. cutover tidak dipakai).
- [ ] Opsional, aktifkan webhook peringatan HTTPS eksternal lewat env `SYSTEM_HEALTH_ALERT_WEBHOOK_URL`, `SYSTEM_HEALTH_ALERT_WEBHOOK_SECRET`, dan `SYSTEM_HEALTH_ALERT_WEBHOOK_TIMEOUT_SECONDS` (default `10`, rentang `1–10`). URL wajib publik, berskema `HTTPS`, port `443`, tanpa kredensial; guard SSRF menolak loopback, RFC1918, link-local/metadata cloud, dan port lain. Webhook status komponen dikirim saat transisi status melalui antrean `default`; kegagalan backup terjadwal juga mengirim event `system_health.backup.failed` bila URL dan secret diisi (lihat [panduan upgrade v3.4 → v3.5](../upgrade/v3.4-to-v3.5.md)); kegagalannya tidak menghalangi notifikasi in-app/email. Cek backup memakai nama `backup`. Verifikasi tanda tangan HMAC-SHA256 `X-ERP-Signature` di penerima; contoh PHP ada di [panduan kesehatan sistem](../user-guide-system-health.md).
- [ ] Pasang monitor eksternal di luar server ERP (mis. Uptime Kuma) yang memeriksa `/up` secara berkala dan mengirim peringatan bila aplikasi tidak merespons; webhook kesehatan sistem tidak dapat mengirim peringatan bila aplikasi, antrean, scheduler, atau MariaDB mati.

## 7. Backup/Restore Drill & Kesiapan Rollback

- [ ] Pastikan backup harian berjalan dan arsip awal tersedia di bucket privat.
- [ ] Jalankan drill non-destruktif terenkripsi (AES-256-CBC + PBKDF2 600000 iterasi, restore ke database drill terisolasi, bandingkan jumlah tabel dan baris `migrations`):

    ```bash
    DRILL_ENC_PASS="$(cat /run/secrets/drill_enc_pass)" bash scripts/ops/backup-restore-drill.sh --encrypt
    ```

- [ ] Bila memakai `--user <nama>`, pastikan user tersebut memiliki hak `CREATE`/`DROP` pada `DRILL_DB` (default `root`); user aplikasi biasanya tidak memiliki `CREATE DATABASE` dan gagal dengan `ERROR 1044`.
- [ ] Simpan hasil drill dan checksum arsip di tiket operasi; lihat [Runbook Disaster Recovery](./disaster-recovery-runbook.md).
- [ ] Uji rencana upgrade tanpa mutasi (validasi `.env.production`, image target, dan rencana tersensor):

    ```bash
    bash scripts/ops/upgrade-onprem.sh \
      --to registry.example.com/erp/app:vX.Y.Z \
      --env-file .env.production \
      --dry-run
    ```

- [ ] Pastikan jalur rollback image siap (`--rollback-to <image-ref>`); migrasi skema database tidak di-rollback otomatis, dan bila skema tidak kompatibel pulihkan arsip backup terenkripsi.
- [ ] Catat image saat ini (`APP_IMAGE`) dan pahami state file `PREV_IMAGE` di `~/.local/state/erp/last-upgrade-prev-image` (mode `0600`). Jangan memakai `--skip-backup` di produksi; opsi itu hanya untuk lab/upgrade legacy pra-`v3.1.1` setelah dump manual.
- [ ] Verifikasi pemahaman mekanisme upgrade: backup-first, migrasi sekali via `--entrypoint php`, dua kali `nginx -s reload` setelah `app-1` dan `app-2` sehat, `assistant-queue` ikut bila aktif, `queue_heartbeat` + `erp:doctor --strict`, persist atomik `APP_IMAGE`, dan **jangan** menjalankan `optimize:clear` saat upgrade.
- [ ] Bila `upgrade-onprem.sh` gagal setelah container di-recreate, script melacak `CURRENT_STEP` dan membaca `APP_IMAGE` aktual dari `.env.production`: bila env belum cocok dengan image target, script mencetak `SPLIT-BRAIN WARNING` berisi langkah gagal, image target, `PREV_IMAGE`, dan nilai `APP_IMAGE` aktual; bila env sudah cocok dengan target, script mencetak `INFO:` (bukan `SPLIT-BRAIN WARNING`) agar operator tidak salah mengira terjadi split-brain. Jalankan perintah rollback eksplisit `--rollback-to "<PREV_IMAGE>" --skip-backup` yang dicetak script bila tersedia; bila kegagalan hanya konfigurasi non-image, perbaiki konfigurasi lalu jalankan ulang upgrade atau verifikasi/perbarui `APP_IMAGE` agar sesuai container yang berjalan.

## 8. Validasi Operasional Berkelanjutan

- [ ] Nightly full suite (`.github/workflows/nightly.yml`, harian 18:00 UTC): Pest penuh 6 shard dan Playwright E2E penuh 6 shard, plus spec karantina non-blocking. Aset dibangun dengan `VITE_E2E=1` agar seam `window.__erpOffline` tersedia; langkah E2E memakai `PLAYWRIGHT_SKIP_BUILD=1` dan mengunggah laporan dari `e2e/playwright-report/`.
- [ ] E2E Octane mingguan (`.github/workflows/e2e-octane.yml`, Minggu 19:00 UTC, 6 shard): dua node Octane stateless di belakang LB Nginx round-robin berbagi MariaDB/Valkey/MinIO, aset dibangun dengan `VITE_E2E=1`; bersifat non-blocking.
- [ ] Pantau `/system-health`, `/up`, `/nginx-health`, `php artisan erp:doctor --strict`, dan log minimal 24 jam pasca go-live; `scheduler` harus tetap satu replika.
- [ ] Tinjau kegagalan Nightly/Octane mingguan dan daftar karantina; buka tindak lanjut sebelum cakupan pilot diperluas.
