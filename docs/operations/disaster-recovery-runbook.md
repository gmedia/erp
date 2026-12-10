# Runbook Disaster Recovery (DR)

Prosedur baku pemulihan instalasi ERP on-premise multi-perusahaan setelah kehilangan host, database, atau object storage. Jalankan drill minimal setiap 6 bulan dan simpan berita acara di tiket operasi.

- Prasyarat: akses vault rahasia (`.env` dan `APP_KEY`), arsip backup terakhir, dan host bersih dengan Docker.
- Referensi: [config/backup.php](../../config/backup.php), [config/filesystems.php](../../config/filesystems.php), [routes/console.php](../../routes/console.php), [scripts/minio-bucket.sh](../../scripts/minio-bucket.sh), [docs/operations/minio-bucket-isolation.md](./minio-bucket-isolation.md).

## 1. Sasaran Pemulihan (RPO & RTO)

| Tier | Komponen | RPO | RTO | Sumber cadangan |
|---|---|---|---|---|
| 1 | Database keuangan: jurnal, buku besar, pajak/Coretax, transaksi | ≤ 24 jam | ≤ 4 jam | `backup:run` harian + dump manual sebelum perubahan besar |
| 2 | Objek privat: lampiran, ekspor, bukti bayar, berkas Coretax | ≤ 24 jam | ≤ 8 jam | replikasi bucket privat (`mc mirror`/versioning) |
| 3 | Aset branding publik: logo, favicon | ≤ 24 jam | ≤ 8 jam | replikasi bucket publik; dapat dibuat ulang |
| 4 | Cache/antrean/riwayat kesehatan | tidak kritis | ≤ 2 jam | Valkey tidak dipulihkan; job diulang dari sumber |

Komponen yang wajib dicadangkan bersama:

1. **`APP_KEY` dan `.env`** — simpan di vault rahasia di luar repo. `APP_KEY` harus sama persis; menggantinya membuat data terenkripsi (mis. `two_factor_secret`) tidak dapat dibaca.
2. **Database MariaDB** — dump konsisten dengan `--single-transaction --routines --triggers`.
3. **Bucket privat** — lampiran, ekspor, backup, berkas Coretax.
4. **Bucket publik** — aset branding (`public_assets`).
5. **Konfigurasi pendukung** — `BACKUP_ARCHIVE_PASSWORD`, kredensial object storage, dan kredensial mail/queue di `.env`.

`backup:run` hanya mendump database (`source.files.include` kosong di [config/backup.php](../../config/backup.php)); berkas object storage **tidak** ikut di dalam arsip ZIP. Retensi default 7 hari (semua), 16 harian, 8 mingguan, 4 bulanan, 2 tahunan, maksimum 5000 MB; nilai dapat diubah admin lewat Pengaturan (lihat [app/Backup/BackupRetentionSettings.php](../../app/Backup/BackupRetentionSettings.php)).

## 2. Pencadangan Terjadwal & Verifikasi Arsip

### 2.1 Jadwal otomatis

Scheduler ([routes/console.php](../../routes/console.php)) menjalankan `php artisan backup:run` pukul 01:30, `php artisan backup:clean` pukul 02:30, dan `php artisan system-health:run` tiap 5 menit. Backup dianggap gagal bila arsip terakhir lebih tua dari 26 jam atau berukuran 0 byte (lihat [app/Health/Checks/BackupFreshnessHealthCheck.php](../../app/Health/Checks/BackupFreshnessHealthCheck.php)).

### 2.2 Backup manual

Jalankan sebelum upgrade besar, migrasi berisiko, atau drill:

```bash
# di host produksi (di dalam container app)
php artisan backup:run

# di lingkungan Sail
./vendor/bin/sail artisan backup:run
```

Tujuan arsip adalah disk `backups`: bila `FILESYSTEM_DISK=s3`, disk ini memakai bucket privat yang sama dengan disk `s3` (`visibility=private`); selain itu arsip tersimpan lokal di `storage/app/backups` atau `BACKUP_LOCAL_ROOT`. Enkripsi ZIP memakai `BACKUP_ARCHIVE_PASSWORD` (AES-256); **wajib disetel** di produksi. Status dan daftar arsip dapat diperiksa dengan `php artisan backup:list` dan `php artisan backup:monitor`, atau `GET /api/system-health/backups` (izin `system_health`).

**Verifikasi checksum SHA-256.** Lakukan pada setiap arsip yang akan disimpan di luar sistem; simpan nilainya di tiket/berita acara dan vault:

```bash
sha256sum arsip.zip | tee arsip.zip.sha256
sha256sum -c arsip.zip.sha256

# Arsip produksi terenkripsi AES-256 (BACKUP_ARCHIVE_PASSWORD): wajib 7z.
7z t -p"$BACKUP_ARCHIVE_PASSWORD" arsip.zip
7z x -p"$BACKUP_ARCHIVE_PASSWORD" arsip.zip 'db-dumps/*.sql.gz' -so | gzip -t

# Arsip drill lokal tanpa enkripsi: Info-ZIP unzip cukup.
unzip -l arsip.zip
unzip -p arsip.zip 'db-dumps/*.sql.gz' | gzip -t
```

Arsip dengan checksum berbeda **tidak boleh** dipakai untuk pemulihan.

## 3. Pemulihan ke Host Bersih (Clean-Host Restore Drill)

Urutan berikut **wajib** diikuti. [docker-compose.dist.yml](../../docker-compose.dist.yml) memakai `env_file: .env.production`, jadi file environment harus ada sebelum layanan apa pun dinyalakan; jangan menukar langkah database dengan inisialisasi bucket.

1. **Pulihkan `.env.production` dan `APP_KEY` lebih dulu.** Siapkan host bersih dengan Docker dan salin repo pada versi yang sama, lalu salin `.env.production` dari vault (pada drill Sail: `.env`) dan `APP_KEY` **persis** dari sumber; `APP_KEY` yang berbeda membuat data terenkripsi dan cookie gagal dibuka. Jangan commit file ini; contoh kunci ada di [.env.example](../../.env.example). Verifikasi endpoint DB/ValKey/S3 di file tersebut menunjuk layanan yang akan dipulihkan.

2. **Nyalakan hanya data tier.** Pastikan MariaDB, Valkey, dan MinIO/S3 hidup dan dapat dijangkau dari host pemulihan; **jangan** menyalakan `app`, `queue`, `assistant-queue`, atau `scheduler` sebelum data dipulihkan. Pada drill berbasis Sail:

   ```bash
   ./vendor/bin/sail up -d mariadb valkey minio
   ```

   Pada produksi, [docker-compose.dist.yml](../../docker-compose.dist.yml) memakai MariaDB/Valkey eksternal (definisi layanan dikomentari), sehingga data tier disediakan sesuai topologi pelanggan dan cukup dipastikan endpoint di `.env.production` hidup.

3. **Inisialisasi bucket privat dan publik.** Di produksi, jalankan `mc` langsung terhadap endpoint S3/MinIO:

   ```bash
   mc alias set erp "$S3_ENDPOINT" "$AWS_ACCESS_KEY_ID" "$AWS_SECRET_ACCESS_KEY"
   mc mb -p erp/<bucket-privat>
   mc mb -p erp/<bucket-publik>
   mc anonymous set none erp/<bucket-privat>
   mc anonymous set download erp/<bucket-publik>
   ```

   Untuk drill berbasis Sail, gunakan skrip idempoten `bash scripts/minio-bucket.sh` yang membuat kedua bucket dan menerapkan locking yang sama. Verifikasi:

   ```bash
   mc anonymous get erp/<bucket-privat>   # harus "none"
   mc anonymous get erp/<bucket-publik>   # harus "download"
   ```

4. **Restore database MariaDB.** Arsip produksi terenkripsi AES-256 (`BACKUP_ARCHIVE_PASSWORD`) wajib diekstrak dengan `7z`; Info-ZIP `unzip` tidak dapat membuka arsip terenkripsi:

   ```bash
   7z t -p"$BACKUP_ARCHIVE_PASSWORD" arsip.zip
   7z x -p"$BACKUP_ARCHIVE_PASSWORD" arsip.zip 'db-dumps/*.sql.gz'
   gunzip -c db-dumps/*.sql.gz | mariadb -h <host> -u <user> -p <database>

   # dump manual dengan flag konsisten
   mariadb-dump --single-transaction --routines --triggers \
     --default-character-set=utf8mb4 -h <host> -u <user> -p <database> | gzip > dump.sql.gz
   gunzip -c dump.sql.gz | mariadb -h <host> -u <user> -p <database>
   ```

   Arsip drill lokal tanpa enkripsi boleh diekstrak dengan `unzip arsip.zip 'db-dumps/*.sql.gz'`.

5. **Sinkronkan objek.** Salin bucket privat dan publik dari cadangan:

   ```bash
   mc mirror --overwrite /backup/<bucket-privat> erp/<bucket-privat>
   mc mirror --overwrite /backup/<bucket-publik> erp/<bucket-publik>
   ```

6. **Jalankan migrasi yang tertunda.**

   ```bash
   php artisan migrate --force
   ```

7. **Bersihkan cache konfigurasi/rute/view.**

   ```bash
   php artisan optimize:clear
   ```

8. **Nyalakan aplikasi, worker, dan scheduler singleton.** Setelah data, objek, migrasi, dan cache siap:

   ```bash
   docker compose -f docker-compose.dist.yml up -d app queue assistant-queue scheduler
   ```

   `scheduler` wajib tepat satu replika (`deploy.replicas: 1`) agar tugas terjadwal tidak berjalan ganda. Bila dijalankan manual di dalam container, perintahnya:

   ```bash
   php artisan queue:work --queue=default --sleep=3 --tries=3 --max-time=3600
   php artisan queue:work assistant --queue=assistant --sleep=3 --tries=1 --timeout=120 --max-time=3600
   php artisan schedule:work
   ```

## 4. Verifikasi Integritas Pasca-Pemulihan (Sign-Off Gate)

Host baru **belum boleh** menerima trafik sampai seluruh pemeriksaan di bawah lulus.

### 4.1 Kesehatan sistem

```bash
php artisan system-health:run
```

Komponen `database`, `redis` (Valkey), dan `object_storage` harus berstatus `ok`. Komponen lain (`backup`, `migrations`, `queue`, `scheduler`) diperiksa dan dicatat. Status juga dapat dibaca lewat `GET /api/system-health` dan dipicu lewat `POST /api/system-health/run` (izin `system_health`); implementasinya ada di [app/Http/Controllers/SystemHealthController.php](../../app/Http/Controllers/SystemHealthController.php) dan [app/Health/Checks/ObjectStorageCheck.php](../../app/Health/Checks/ObjectStorageCheck.php).

### 4.2 Invarian buku besar (trial balance)

Jalankan pada database hasil pemulihan:

```sql
SELECT COALESCE(SUM(jel.debit), 0)  AS total_debit,
       COALESCE(SUM(jel.credit), 0) AS total_credit
FROM journal_entry_lines jel
INNER JOIN journal_entries je ON je.id = jel.journal_entry_id
WHERE je.status = 'posted';
```

Lulus bila `bccomp(total_debit, total_credit, 2) === 0`. Selisih berarti restore parsial/korup; jangan aktifkan host.

### 4.3 Sampel dokumen privat dan autentikasi

1. Unduh satu lampiran privat melalui aplikasi (URL bertanda tangan). Pastikan akses anonim tanpa tanda tangan ditolak (403).
2. Login dengan akun uji. Pada kanal yang menegakkan 2FA (POS/SSO), verifikasi kode 2FA. Catatan: `/api/login` standar tidak memeriksa `two_factor_secret` (lihat [config/fortify.php](../../config/fortify.php)).
3. Buka satu halaman laporan keuangan dan satu dokumen pajak untuk memastikan data dan berkas terbaca.

### 4.4 Berita Acara DR drill

Simpan sebagai lampiran tiket dengan kolom minimal:

| Kolom | Keterangan |
|---|---|
| Tanggal/mulai-selesai | waktu drill dan durasi aktual |
| Peserta | operator, reviewer, pemilik data |
| Arsip & checksum | nama arsip + SHA-256 |
| RPO aktual | selisih waktu data terakhir vs insiden |
| RTO aktual | waktu sampai host siap menerima trafik |
| Hasil & keputusan | health, ledger, sampel dokumen, login; lulus/rollback + tanda tangan |

Semua gate lulus → arahkan trafik ke host baru dan pantau `system-health` minimal 24 jam. Ada gate gagal → pertahankan host lama dan ulangi pemulihan dari arsip terverifikasi.
