# Instalasi Produksi On-Premise (Docker Compose)

Panduan ringkas menjalankan ERP on-premise dengan stack Docker Compose standalone (non-Swarm) yang sudah dikeraskan. Stack terdiri dari dua node Octane Swoole stateless (`app-1`, `app-2`), nginx round-robin, worker `queue`, `scheduler` singleton, `assistant-queue` opsional, MariaDB 11.4, Valkey dengan `--requirepass`, dan MinIO yang dipin ke rilis tetap.

Berkas terkait:

- [docker/compose/docker-compose.prod.yml](../../docker/compose/docker-compose.prod.yml)
- [docker/compose/nginx-prod.conf](../../docker/compose/nginx-prod.conf)
- [.env.production.example](../../.env.production.example)
- [scripts/ops/install-onprem.sh](../../scripts/ops/install-onprem.sh)
- [scripts/ops/upgrade-onprem.sh](../../scripts/ops/upgrade-onprem.sh)
- [scripts/ops/backup-restore-drill.sh](../../scripts/ops/backup-restore-drill.sh)
- [Upgrade Rolling dan Rollback On-Premise](./on-premise-upgrade-rollback.md)
- [Checklist Pilot Go-Live](./pilot-go-live-checklist.md)
- [Runbook Disaster Recovery](./disaster-recovery-runbook.md)

## 1. Prasyarat

- Docker Engine dan Docker Compose v2 (mendukung `env_file.required` dan `up --wait`).
- `.env.production` di root repo, disimpan di vault/secret manager dan tidak pernah di-commit.
- Port host yang akan dipakai nginx (default `127.0.0.1:8080`) serta kapasitas disk untuk volume `mariadb_data`, `valkey_data`, `minio_data`, dan `app_logs`.
- Aplikasi hanya boleh dijangkau lewat nginx. MariaDB, Valkey, MinIO, dan node Octane sengaja tidak mem-publish port ke host.

## 2. Siapkan `.env.production`

```bash
cp .env.production.example .env.production
chmod 600 .env.production
```

Isi minimal yang wajib disesuaikan:

- Ganti semua placeholder `CHANGE_ME_*` (password database, root database, Valkey, kredensial MinIO, enkripsi backup) dengan rahasia acak dari vault. Installer menolak placeholder, nilai lemah, dan `APP_DEBUG=true`.
- Setel `APP_URL` dan `FRONTEND_URL` ke domain publik perusahaan, mis. `https://erp.example.com`.
- Biarkan `APP_KEY=` kosong pada instalasi pertama; installer membuatnya sekali dan menyimpannya ke `.env.production`. Jangan pernah mengganti `APP_KEY` setelah data terenkripsi ada.
- Pertahankan `APP_ENV=production`, `APP_DEBUG=false`, `RUN_MIGRATIONS=false`, `QUEUE_CONNECTION=redis`, `SESSION_DRIVER=redis`, `CACHE_STORE=redis`, `FILESYSTEM_DISK=s3`, `EXPORT_DISK=s3`, dan `OTEL_ENABLED=false` sesuai contoh.
- `HOST_IP=127.0.0.1` mengikat nginx hanya ke loopback. Isi IP privat host hanya bila reverse proxy TLS berada di mesin lain; jangan pernah membuka port internal MariaDB/Valkey/MinIO.
- `TRUSTED_PROXIES=*` aman karena container aplikasi tidak mem-publish port; batasi ke IP/CIDR proxy bila jaringan Docker dibagi dengan beban lain.

> `docker/compose/docker-compose.prod.yml` meng-hardcode `RUN_MIGRATIONS: "false"` pada semua service aplikasi. Jangan mengubahnya: entrypoint image menjalankan seed demo bila nilai itu `true`.

## 3. Jalankan Installer

```bash
bash scripts/ops/install-onprem.sh
```

Untuk memakai berkas env di luar lokasi default (`<root>/.env.production`), tambahkan `--env-file <path>`:

```bash
bash scripts/ops/install-onprem.sh --env-file /path/to/.env.production
```

Installer menyediakan opsi `--init-reference` yang menyemai hanya `PermissionSeeder`, `MenuSeeder`, dan `PermissionPresetSeeder` (idempoten). `PermissionPresetSeeder` ikut dijalankan mulai rilis patch setelah `v3.7.0`; pada `v3.7.0`, jalankan sendiri sesuai [Checklist Pilot Go-Live](./pilot-go-live-checklist.md) §2. Opsi ini tidak menjalankan `CoaSeeder`: seeder tersebut mem-posting jurnal modal pembukaan fiktif (Rp 1 miliar) dan meng-hardcode tahun fiskal 2025/2026, sehingga tidak dipakai untuk instalasi pilot/produksi baru. Opsi `--init-reference` aman dipakai sebelum `php artisan erp:bootstrap-company`; alternatifnya, semai `PermissionSeeder`, `MenuSeeder`, lalu `PermissionPresetSeeder` secara terpisah, kemudian bootstrap perusahaan dengan `php artisan erp:bootstrap-company` (lihat [Bootstrap Perusahaan Pertama](#bootstrap-perusahaan-pertama-pilotproduksi-baru)).

Installer bersifat idempoten dan melakukan:

1. Validasi `.env.production` (keberadaan file, `APP_ENV=production`, `APP_DEBUG=false`, rahasia tidak kosong/placeholder, bucket valid).
2. Pull dan nyalakan data tier (`mariadb`, `valkey`, `minio`) hingga sehat, lalu memastikan bucket privat MinIO tanpa akses anonim (memakai `AWS_PRIVATE_BUCKET`, fallback ke `AWS_BUCKET`; dan bucket publik bila dikonfigurasi).
3. Pull image aplikasi dan membuat `APP_KEY` bila masih kosong (nilai tidak dicetak).
4. Menjalankan `php artisan migrate --force` sekali. Installer tidak pernah memakai seed demo; opsi `--init-reference` hanya menjalankan `PermissionSeeder`, `MenuSeeder`, dan `PermissionPresetSeeder` (tanpa `CoaSeeder`).
5. Menyalakan seluruh service, lalu menjalankan bootstrap kesiapan operasional hari pertama: memicu `health:queue-check-heartbeat` dan menunggu worker `queue` memprosesnya (maks 30 detik), mengisi `health:schedule-check-heartbeat` lewat service `scheduler`, menjalankan `backup:run --only-db --no-interaction` (dump database terenkripsi ke bucket privat), lalu menjalankan `system-health:run` agar hasil pemeriksaan kesehatan Spatie tersimpan langsung tersedia sehingga cek `operational_health` pada Go-Live Readiness mulai `ok` tanpa menunggu jadwal 5 menit.
6. Menjalankan `php artisan erp:doctor --strict` (12/12 OK) bila command tersedia, lalu memeriksa endpoint `/up` melalui nginx.

> Pada `APP_ENV=production`, `erp:doctor --strict` sengaja mewajibkan `APP_URL` memakai skema `https://`. Rehearsal lokal yang hanya berjalan lewat HTTP (tanpa terminasi TLS) akan melaporkan `11/12` sampai berada di belakang TLS atau `APP_URL` disetel HTTPS.

### Bootstrap Perusahaan Pertama (Pilot/Produksi Baru)

Setelah `PermissionSeeder` dan `MenuSeeder` dijalankan (mis. lewat `--init-reference`), buat perusahaan pertama dengan command zero-migration dan idempoten:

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

> Ganti nilai contoh dengan data perusahaan nyata. `--fiscal-year` mengikuti tahun berjalan (4 digit), password minimal 12 karakter dan tidak boleh ditulis di argumen CLI. Gunakan `--password-stdin` atau `--password-env=<VAR>` (tidak boleh keduanya), atau prompt TTY interaktif. Pada `APP_ENV=production` non-interaktif, `--force` wajib. Tidak ada opsi `--branch-code`; idempotensi cabang memakai `(company_id, name)`.

Opsi utama:

| Opsi                                        | Keterangan                                                                                                                       |
| ------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| `--name=`                                   | Nama legal perusahaan (wajib; menolak nama placeholder seperti `PT. Default Company`, `demo`, `sample`, `dummy`, `contoh`, dll.) |
| `--tax-id=`                                 | NPWP/nomor identitas pajak (wajib, maks. 50 karakter)                                                                            |
| `--currency=IDR`                            | Kode mata uang ISO 3 huruf kapital                                                                                               |
| `--branch-name="Kantor Pusat"`              | Nama cabang pusat                                                                                                                |
| `--warehouse-name="Gudang Utama"`           | Nama gudang utama                                                                                                                |
| `--warehouse-code=WH-MAIN`                  | Kode gudang utama                                                                                                                |
| `--industry=general`                        | Preset COA industri: `general`, `trading`, `services`, atau `manufacturing`                                                      |
| `--fiscal-year=<4-digit>`                   | Tahun fiskal (default tahun berjalan)                                                                                            |
| `--admin-email=`                            | Email administrator pertama (wajib; peringatan bila memakai email akun demo bawaan)                                              |
| `--admin-name=Administrator`                | Nama administrator pertama                                                                                                       |
| `--password-stdin` / `--password-env=<VAR>` | Sumber password administrator (min. 12 karakter; saling eksklusif)                                                               |
| `--skip-tax-rules`                          | Lewati pembuatan TaxGroup/TaxRule bawaan                                                                                         |
| `--json`                                    | Ringkasan JSON tanpa rahasia                                                                                                     |
| `--force`                                   | Konfirmasi bootstrap pada `production` non-interaktif                                                                            |

Command ini membuat/menyelaraskan: Currency, Company (`is_default=true`), setting `company_name` (fill-if-empty), Branch, Warehouse, `AccountingBook` statutory, FiscalYear open, CoaVersion aktif + preset akun industri (tanpa jurnal pembukaan), setting akun fill-if-empty (termasuk `39900` clearing dan akun pajak), TaxGroup/TaxRule company-scoped (kecuali `--skip-tax-rules`), User + Employee + Employment aktif (`is_current=true`), serta menyinkronkan seluruh permission ke admin pertama. Selama tabelnya masih kosong, command ini juga mengisi data acuan tanpa data demo: satuan, jenis cuti, tarif BPJS/PPh 21/lembur, komponen gaji, pipeline pembelian, dan alur persetujuan bawaan (rinciannya di [Checklist Pilot Go-Live](./pilot-go-live-checklist.md)). Bootstrap menolak jika sudah ada pengguna lain.

Ekspektasi 13 cek `GoLiveReadinessService` setelah bootstrap:

| Kode cek                  | Status    | Catatan                                                                                                                  |
| ------------------------- | --------- | ------------------------------------------------------------------------------------------------------------------------ |
| `company_profile`         | `failed`  | Hanya menunggu unggah logo perusahaan melalui UI Pengaturan (`/companies`); nama, NPWP, dan mata uang dasar sudah terisi |
| `branches_and_warehouses` | `ok`      | Minimal satu cabang dan satu gudang                                                                                      |
| `tax_rules`               | `ok`      | Aturan pajak aktif company-scoped (kecuali memakai `--skip-tax-rules`)                                                   |
| `cutover_migration`       | `warning` | Opsional; belum ada batch cutover yang di-commit                                                                         |
| `payroll_approval`        | `ok`      | Menjadi `warning` bila penyetujunya digaji di cabang yang sama dengan karyawan lain                                      |
| `fiscal_year`             | `ok`      | Tahun fiskal open mencakup tanggal hari ini                                                                              |
| `coa_structure`           | `ok`      | CoaVersion aktif memiliki akun daun postable                                                                             |
| `sales_revenue_account`   | `ok`      | Akun pendapatan bawaan `41000` tersedia dari preset COA                                                                  |
| `purchase_approval`       | `ok`      | Pipeline dan alur persetujuan permintaan serta pesanan pembelian aktif                                                   |
| `payroll_rates`           | `ok`      | Tarif BPJS dan PPh 21 berlaku hari ini                                                                                   |
| `reference_data`          | `ok`      | Satuan, jenis cuti, komponen gaji, dan tarif lembur terisi                                                               |
| `default_credentials`     | `ok`      | Tidak ada akun demo bawaan berpassword `password`                                                                        |
| `operational_health`      | `ok`      | Bila heartbeat antrean/scheduler dan backup awal sehat                                                                   |

Setelah bootstrap status keseluruhan `blocked` sampai logo diunggah. Setelah logo diunggah, `company_profile` menjadi `ok` dan status keseluruhan `attention` karena `cutover_migration` masih `warning`. Setelah cutover di-commit, seluruh 13 cek `ok` dan status keseluruhan `ready`.

### Template Cutover CSV/XLSX, Paket ZIP, dan Referensi

Wizard migrasi data (`/settings/data-migration`) menyediakan tombol **Unduh CSV** dan **Unduh XLSX** untuk templat tunggal, tombol **Unduh Paket ZIP (CSV)** dan **Unduh Paket ZIP (XLSX)** untuk paket delapan templat, switch **Sertakan baris ilustrasi** (default nonaktif), serta panel **Referensi Cabang & Gudang** pada langkah unggah (`PresetUploadStep`). Operator juga dapat mengunduh langsung melalui endpoint terautentikasi (izin `data_migration`):

```http
GET /api/data-migration/templates/{sourceSystem}/{entityType}?format=csv|xlsx&sample=0|1
GET /api/data-migration/templates/{sourceSystem}/bundle?format=csv|xlsx&sample=0|1
GET /api/data-migration/references
```

- `format=csv` (default) atau `format=xlsx`; `sample=1` menambahkan satu baris ilustrasi netral, `sample=0` (default) hanya header. Switch **Sertakan baris ilustrasi** di wizard berlaku untuk templat tunggal maupun paket ZIP.
- Sumber yang didukung: `accurate`, `jurnal`, `odoo`, dan `excel_standard`; jenis data mengikuti wizard.
- Templat tunggal mengembalikan CSV/XLSX dengan header `X-Content-Type-Options: nosniff` dan `Cache-Control: no-store`. Kolom identifier disimpan sebagai teks pada XLSX agar nol di depan tidak hilang.
- Paket ZIP mengembalikan `application/zip` dengan nama berkas `cutover-{sourceSystem}-bundle-{format}.zip`, berisi delapan templat berurutan `01-customers`, `02-suppliers`, `03-products`, `04-gl_opening_balances`, `05-open_ar_invoices`, `06-open_ap_bills`, `07-opening_inventory`, `08-fixed_assets`, dan `README.txt`. Impor `04-gl_opening_balances` sebelum `05`–`08`.
- `GET /api/data-migration/references` mengembalikan cabang dan gudang yang dapat diakses pada perusahaan aktif. `warehouse.code` dapat bernilai `null`; wizard menandainya dengan label **Kode belum diisi** (`Code not set`) dan menyediakan tombol salin untuk ULID/ID cabang serta kode gudang.
- `branch_code` pada baris ilustrasi sengaja dikosongkan; isi dengan id, nama, atau ULID cabang nyata dari endpoint referensi atau panel **Referensi Cabang & Gudang**.
- Contoh: `GET /api/data-migration/templates/accurate/customers?format=xlsx&sample=1` dan `GET /api/data-migration/templates/accurate/bundle?format=csv&sample=0`.

### Bootstrap Hari Pertama (Manual)

Installer sudah menjalankan langkah berikut secara otomatis. Untuk verifikasi ulang atau instalasi manual:

```bash
docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml exec -T app-1 php artisan health:queue-check-heartbeat
docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml exec -T scheduler php artisan health:schedule-check-heartbeat
docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml exec -T scheduler php artisan backup:run --only-db --no-interaction
docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml exec -T app-1 php artisan system-health:run
docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml exec -T app-1 php artisan erp:doctor --strict
```

Hasil yang diharapkan: `erp:doctor --strict` melaporkan `12 ok, 0 warning, 0 failed` (heartbeat antrean, heartbeat scheduler, dan backup terbaru sehat).

> Bootstrap membutuhkan klien MariaDB (`mariadb-dump`) di dalam image aplikasi; image produksi resmi sudah memasang paket `mariadb-client` di `docker/dist/base/Dockerfile`.

### Verifikasi Empiris Greenfield

Dry-run instalasi baru dari nol (volume kosong dan image produksi yang dibangun dari `docker/dist/base/Dockerfile` serta `docker/dist/http/Dockerfile`) memverifikasi:

- `scripts/ops/install-onprem.sh` selesai dengan kode keluar `0`; `php artisan erp:doctor --strict` melaporkan `12/12` OK (termasuk heartbeat antrean, heartbeat scheduler, dan backup database terenkripsi perdana).
- Endpoint `/up` dan `/login` melalui nginx mengembalikan HTTP `200`; tabel `users` berisi `0` baris (tanpa akun demo).
- Hanya nginx yang mem-publish port host, terikat ke loopback; MariaDB, Valkey, MinIO, dan node aplikasi tidak membuka port host.
- `scripts/ops/backup-restore-drill.sh --encrypt` dalam mode Compose lulus paritas jumlah tabel dan baris `migrations`.
- `backup-restore-drill.sh --user <nama>` meneruskan user tersebut ke klien `mariadb`/`mariadb-dump` di dalam container sehingga autentikasi tidak jatuh ke `root`.

## 4. Terminasi TLS

Opsi yang disarankan: terminasi TLS di reverse proxy host (mis. Caddy, nginx, atau Traefik) yang mendengarkan `443` dan meneruskan ke `http://127.0.0.1:8080`. Proxy harus mengirim `X-Forwarded-Proto: https` dan `X-Forwarded-For`; `nginx-prod.conf` meneruskan header tersebut ke Octane. Pastikan `APP_URL`/`FRONTEND_URL` memakai `https://`.

Alternatif: terminasi TLS langsung di container nginx dengan me-mount sertifikat dan menambahkan blok `listen 443 ssl` pada `nginx-prod.conf`, lalu mem-publish port `443` hanya ke `${HOST_IP:-127.0.0.1}:${HTTPS_PORT:-8443}:443`. `HTTPS_PORT` di `.env.production` disediakan untuk operator yang menambahkan terminasi TLS langsung tersebut; stack Compose default hanya mem-publish port HTTP `80` loopback-only di belakang reverse proxy TLS host. Jangan pernah mem-publish port MariaDB, Valkey, MinIO, atau Octane.

Verifikasi setelah TLS aktif:

```bash
curl -fsS http://127.0.0.1:8080/up
curl -fsS http://127.0.0.1:8080/nginx-health
docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml exec -T app-1 php artisan system-health:run
```

## 5. Jadwalkan Drill Backup/Restore Terenkripsi

Scheduler aplikasi menjalankan `backup:run` harian ke bucket privat. Sebagai pelengkap, jadwalkan drill non-destruktif untuk membuktikan arsip dapat dipulihkan. Script membuat dump baru, opsional mengenkripsi dengan AES-256-CBC + PBKDF2 600000 iterasi, mendekripsinya, me-restore ke database drill terisolasi (default `erp_restore_drill`), membandingkan jumlah tabel dan baris `migrations`, lalu menghapus database drill dan direktori temp lewat `trap`.

Contoh cron harian pukul 03:00 (rahasia diambil dari vault, bukan ditulis di crontab):

```cron
0 3 * * * cd /opt/erp && DRILL_ENC_PASS="$(cat /run/secrets/drill_enc_pass)" bash scripts/ops/backup-restore-drill.sh --encrypt >> /var/log/erp-drill.log 2>&1
```

Aturan keamanan script:

- Password database hanya diteruskan lewat environment `MYSQL_PWD` (mode TCP) atau environment container (mode Compose), tidak pernah lewat argumen CLI dan tidak pernah dicetak.
- `--user` (default `root`) wajib memiliki hak `CREATE`/`DROP` pada `DRILL_DB`; user aplikasi biasanya tidak memiliki `CREATE DATABASE` dan gagal dengan `ERROR 1044`. Gunakan user admin/root atau berikan hak tersebut secara eksplisit.
- `DRILL_DB` wajib cocok `^[a-zA-Z0-9_]+$`, tidak boleh nama schema sistem, dan wajib berbeda dari `DB_DATABASE`.
- Mode default memakai container `mariadb` lewat Compose. Untuk CI (mis. GitHub Actions `services: mariadb`), gunakan mode TCP langsung: `MYSQL_HOST=127.0.0.1 MYSQL_USER=root ... bash scripts/ops/backup-restore-drill.sh --host 127.0.0.1 --port 3306 --database <db> --drill-db erp_restore_drill`.

Simpan hasil drill dan checksum arsip di tiket operasi sesuai [Runbook Disaster Recovery](./disaster-recovery-runbook.md).

## 6. Upgrade Tanpa Downtime

Gunakan script rolling upgrade yang mengotomasi backup-first, migrasi, reload nginx, verifikasi, dan persist `APP_IMAGE`:

```bash
bash scripts/ops/upgrade-onprem.sh \
  --to registry.example.com/erp/app:vX.Y.Z \
  --env-file .env.production
```

Validasi rencana tanpa mengubah container, database, atau `.env.production` terlebih dahulu:

```bash
bash scripts/ops/upgrade-onprem.sh \
  --to registry.example.com/erp/app:vX.Y.Z \
  --env-file .env.production \
  --dry-run
```

Opsi utama:

- `--to <image-ref>`: image OCI target upgrade.
- `--rollback-to <image-ref>`: rollback layanan aplikasi ke image sebelumnya; tidak menjalankan migrasi database dan mencetak peringatan kompatibilitas skema.
- `--env-file <path>`: berkas env produksi (default `<root>/.env.production`).
- `--skip-backup`: melewati backup database pra-upgrade; **hanya** untuk lab atau upgrade legacy pra-`v3.1.1` setelah dump manual. Default backup wajib.
- `--dry-run`: validasi dan cetak rencana tersensor tanpa mutasi.
- `--allow-local`: lewati `docker compose pull` bila image target sudah ada lokal.

Mekanisme yang dijalankan script:

1. **Backup-first**: menjalankan `backup:run --only-db --no-interaction` dari `scheduler` (arsip terenkripsi ke bucket privat) sebelum pull/migrasi.
2. **Migrasi sekali** dari image target memakai `--entrypoint php`: `artisan migrate --force --no-interaction` (dilewati pada mode rollback).
3. **Rolling recreate `app-1` lalu `app-2`** satu per satu, verifikasi `/up` di dalam container, dan **dua kali `nginx -s reload`** (setelah masing-masing node sehat) agar upstream IP container baru terbaca.
4. **Worker**: recreate `queue` dan `scheduler` (tetap satu replika); `assistant-queue` ikut di-recreate dengan profil `assistant` bila sedang aktif.
5. **Heartbeat**: memicu `health:queue-check-heartbeat`, menunggu `queue_heartbeat` berstatus `ok` (maks. 30 detik), lalu mengisi `health:schedule-check-heartbeat`.
6. **Gate akhir**: `php artisan erp:doctor --strict` harus exit `0` (`12/12` OK).
7. **Persist atomik**: menulis `APP_IMAGE` image target ke `.env.production` lewat berkas sementara mode `600` dan `mv` atomik.

**Jangan menjalankan `php artisan optimize:clear` saat upgrade.** Entrypoint image sudah menjalankan `php artisan optimize` pada setiap boot; `optimize:clear` memanggil `cache:clear` yang menghapus cache, lock, dan heartbeat bersama di Redis/Valkey.

Bila upgrade gagal, trap script mencetak perintah rollback non-destruktif (`--rollback-to <PREV_IMAGE> --skip-backup`). Bila kegagalan terjadi setelah container di-recreate tetapi sebelum `APP_IMAGE` dipersist (mis. `erp:doctor --strict` gagal), script juga mencetak `SPLIT-BRAIN WARNING`: container yang berjalan mungkin sudah memakai image target sedangkan `APP_IMAGE` di `.env.production` masih menunjuk image sebelumnya. Migrasi skema database tidak di-rollback otomatis; bila skema tidak kompatibel, pulihkan arsip backup terenkripsi sesuai [Runbook Disaster Recovery](./disaster-recovery-runbook.md). Detail lengkap opsi, urutan, dan bukti dry-run ada di [Upgrade Rolling dan Rollback On-Premise](./on-premise-upgrade-rollback.md); daftar periksa pilot ada di [Checklist Pilot Go-Live](./pilot-go-live-checklist.md).
