# Instalasi Produksi On-Premise (Docker Compose)

Panduan ringkas menjalankan ERP on-premise dengan stack Docker Compose standalone (non-Swarm) yang sudah dikeraskan. Stack terdiri dari dua node Octane Swoole stateless (`app-1`, `app-2`), nginx round-robin, worker `queue`, `scheduler` singleton, `assistant-queue` opsional, MariaDB 11.4, Valkey dengan `--requirepass`, dan MinIO yang dipin ke rilis tetap.

Berkas terkait:

- [docker/compose/docker-compose.prod.yml](../../docker/compose/docker-compose.prod.yml)
- [docker/compose/nginx-prod.conf](../../docker/compose/nginx-prod.conf)
- [.env.production.example](../../.env.production.example)
- [scripts/ops/install-onprem.sh](../../scripts/ops/install-onprem.sh)
- [scripts/ops/backup-restore-drill.sh](../../scripts/ops/backup-restore-drill.sh)
- [Runbook Disaster Recovery](./disaster-recovery-runbook.md)

## 1. Prasyarat

- Docker Engine dan Docker Compose v2 (mendukung `env_file.required` dan `up --wait`).
- `.env.production` di root repo, disimpan di vault/secret manager dan tidak pernah di-commit.
- Port host yang akan dipakai nginx (default `127.0.0.1:8080`) serta kapasitas disk untuk volume `mariadb_data`, `valkey_data`, dan `minio_data`.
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

Untuk instalasi baru yang juga membutuhkan data referensi (hak akses, menu, dan COA), jalankan sekali:

```bash
bash scripts/ops/install-onprem.sh --init-reference
```

Installer bersifat idempoten dan melakukan:

1. Validasi `.env.production` (keberadaan file, `APP_ENV=production`, `APP_DEBUG=false`, rahasia tidak kosong/placeholder, bucket valid).
2. Pull dan nyalakan data tier (`mariadb`, `valkey`, `minio`) hingga sehat, lalu memastikan bucket privat MinIO tanpa akses anonim (memakai `AWS_PRIVATE_BUCKET`, fallback ke `AWS_BUCKET`; dan bucket publik bila dikonfigurasi).
3. Pull image aplikasi dan membuat `APP_KEY` bila masih kosong (nilai tidak dicetak).
4. Menjalankan `php artisan migrate --force` sekali. Installer tidak pernah memakai seed demo; dengan `--init-reference` hanya `PermissionSeeder`, `MenuSeeder`, dan `CoaSeeder` yang dijalankan.
5. Menyalakan seluruh service, lalu menjalankan bootstrap kesiapan operasional hari pertama: memicu `health:queue-check-heartbeat` dan menunggu worker `queue` memprosesnya (maks 30 detik), mengisi `health:schedule-check-heartbeat` lewat service `scheduler`, dan menjalankan `backup:run --only-db --no-interaction` (dump database terenkripsi ke bucket privat).
6. Menjalankan `php artisan erp:doctor --strict` (12/12 OK) bila command tersedia, lalu memeriksa endpoint `/up` melalui nginx.

### Bootstrap Hari Pertama (Manual)

Installer sudah menjalankan langkah berikut secara otomatis. Untuk verifikasi ulang atau instalasi manual:

```bash
docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml exec -T app-1 php artisan health:queue-check-heartbeat
docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml exec -T scheduler php artisan health:schedule-check-heartbeat
docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml exec -T scheduler php artisan backup:run --only-db --no-interaction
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

Alternatif: terminasi TLS langsung di container nginx dengan me-mount sertifikat dan menambahkan blok `listen 443 ssl` pada `nginx-prod.conf`, lalu mem-publish port `443` hanya ke `${HOST_IP:-127.0.0.1}:${HTTPS_PORT:-8443}:443`. Jangan pernah mem-publish port MariaDB, Valkey, MinIO, atau Octane.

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
- `DRILL_DB` wajib cocok `^[a-zA-Z0-9_]+$`, tidak boleh nama schema sistem, dan wajib berbeda dari `DB_DATABASE`.
- Mode default memakai container `mariadb` lewat Compose. Untuk CI (mis. GitHub Actions `services: mariadb`), gunakan mode TCP langsung: `MYSQL_HOST=127.0.0.1 MYSQL_USER=root ... bash scripts/ops/backup-restore-drill.sh --host 127.0.0.1 --port 3306 --database <db> --drill-db erp_restore_drill`.

Simpan hasil drill dan checksum arsip di tiket operasi sesuai [Runbook Disaster Recovery](./disaster-recovery-runbook.md).

## 6. Upgrade Tanpa Downtime

1. Jalankan backup dan drill terlebih dahulu; pastikan lulus.
2. Perbarui tag image di `APP_IMAGE` pada `.env.production` (atau environment shell).
3. Pull image baru:

   ```bash
   docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml pull app-1 app-2 queue scheduler
   ```

4. Jalankan migrasi sekali dari container sekali pakai (tanpa seed):

   ```bash
   docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml run --rm --no-deps --entrypoint php app-1 artisan migrate --force
   ```

5. Recreate node aplikasi satu per satu; nginx tetap melayani lewat node lain selama satu node sehat:

   ```bash
   docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml up -d --no-deps --wait app-1
   docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml up -d --no-deps --wait app-2
   docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml up -d --no-deps --wait queue scheduler
   ```

   Bila profil `assistant` aktif, sertakan `assistant-queue` pada langkah terakhir. Jika konfigurasi nginx berubah, muat ulang dengan `docker compose ... exec -T nginx nginx -s reload`.

6. Verifikasi `/up`, `/nginx-health`, dan `php artisan erp:doctor --strict` (bila tersedia), lalu pantau kesehatan sistem minimal 24 jam. `scheduler` harus selalu satu replika agar tugas terjadwal tidak berjalan ganda.
