# Blueprint High Availability Multi-Node On-Premise (Octane Swoole & Scheduler Singleton)

> **Status:** Blueprint operasional kanonis Track `5D` — `T5D-PR1` (Issue #1281), melengkapi [phase-1-rollout-and-operations.md](../roadmap/phase-1-rollout-and-operations.md) §2.3 dan [deployment.md](../deployment.md).
> **Baseline kode:** `origin/main` pasca-`v1.8.0`. Nama variabel, route, dan perintah di dokumen ini merujuk konfigurasi nyata: [config/octane.php](../../config/octane.php), [config/database.php](../../config/database.php), [config/cache.php](../../config/cache.php), [config/queue.php](../../config/queue.php), [config/session.php](../../config/session.php), [config/filesystems.php](../../config/filesystems.php), [config/uploads.php](../../config/uploads.php), [routes/console.php](../../routes/console.php), dan [docker-compose.dist.yml](../../docker-compose.dist.yml).
> **Cakupan:** dokumentasi dan prosedur operasional. Perubahan kode untuk replika baca (`T5D-PR2`) dan uji multi-node (`T5D-PR4`) berada di PR terpisah.

Dokumen ini adalah rujukan IT Ops (`U5`) untuk menjalankan ERP on-premise pada **lebih dari satu node aplikasi** tanpa state lokal, tanpa tugas terjadwal ganda, dan tanpa kehilangan berkas unggahan. Prinsipnya: **semua state keluar dari kontainer** — session, cache, antrean, kunci, dan berkas pindah ke layanan bersama (Valkey, MariaDB, MinIO/S3).

## 1. Arsitektur Referensi Multi-Node On-Premise

### 1.1 Diagram topologi

```mermaid
flowchart LR
    Client["Browser / APK"] --> LB["Reverse Proxy / Load Balancer<br/>TLS termination + probe /up"]
    LB --> App1["App Node 1<br/>octane:start --server=swoole"]
    LB --> App2["App Node 2..N<br/>octane:start --server=swoole"]
    App1 --> Valkey["Valkey<br/>session, cache, lock, rate limit, queue"]
    App2 --> Valkey
    App1 --> DB["MariaDB 11.x<br/>Galera / Primary + Replica"]
    App2 --> DB
    App1 --> MinIO["MinIO / S3 dual bucket<br/>privat: dokumen + CoreTax + backup<br/>publik: branding"]
    App2 --> MinIO
    Scheduler["Scheduler tepat 1<br/>schedule:work"] --> DB
    Scheduler --> Valkey
    Worker["Queue Worker N<br/>queue:work"] --> Valkey
    Worker --> DB
    Worker --> MinIO
```

### 1.2 Reverse proxy / load balancer

- **TLS termination di LB.** Koneksi klien ke LB memakai HTTPS; LB ke node aplikasi memakai HTTP pada jaringan privat. Setel `OCTANE_HTTPS=true` (dibaca [config/octane.php](../../config/octane.php)) agar URL absolut yang dihasilkan aplikasi tetap `https://`.
- **`TRUSTED_PROXIES`.** Setel `TRUSTED_PROXIES=<IP/CIDR LB>` di environment (contoh `10.10.0.10,10.10.0.0/24`), jangan `*` pada jaringan publik. Nilai dibaca [config/app.php](../../config/app.php) menjadi `app.trusted_proxies` dan diaktifkan otomatis oleh `TrustProxies::at(...)` di [AppServiceProvider](../../app/Providers/AppServiceProvider.php) (wiring `T5D-PR4`). **Jangan** memanggil `env('TRUSTED_PROXIES')` atau `explode(',', ...)` langsung di `bootstrap/app.php`: `env()` mengembalikan `null` setelah `config:cache`, pola itu memecah nilai `'*'`, dan menduplikasi kepemilikan wiring. Tanpa wiring ini, rate limit per IP, URL HTTPS, dan log akses membaca IP proxy — bukan IP klien.
- **Probe kesehatan.** Gunakan `GET /up` (route health Laravel yang didaftarkan `withRouting(health: '/up')` di [bootstrap/app.php](../../bootstrap/app.php)); endpoint ini publik dan mengembalikan `200` tanpa autentikasi. **Jangan** memakai path sembarang sebagai probe: [routes/web.php](../../routes/web.php) adalah catch-all SPA yang mengembalikan HTML `200` untuk path non-`api` apa pun (mis. `/ping`), sehingga tidak membuktikan PHP/DB sehat. Readiness operasional memakai `GET /api/system-health` (butuh token dan izin `system_health`) atau `php artisan system-health:run`.
- **SSE.** Stream Asisten AI (`GET /api/assistant/messages/{message}/stream`) mengirim `text/event-stream` dengan header `X-Accel-Buffering: no`; hold maksimum 3 detik (`ASSISTANT_SSE_MAX_HOLD_SECONDS` di [config/assistant.php](../../config/assistant.php), di-clamp 1–3 detik oleh `AssistantSseStreamResponder`). Matikan buffering proxy untuk `/api/assistant/*`, setel idle timeout di atas 3 detik, dan biarkan klien melakukan reconnect. Tidak ada WebSocket; sticky session tidak diperlukan karena autentikasi memakai bearer token dengan state bersama di Valkey.
- **Batas unggah.** Chunk upload memakai `POST /api/uploads`, `PUT /api/uploads/{upload}/chunks/{index}`, lalu `POST /api/uploads/{upload}/complete` ([routes/api/uploads.php](../../routes/api/uploads.php)). Ukuran chunk 1 MiB (`uploads.chunk_size`), jadi batas body LB harus sedikit di atas 1 MiB; ukuran akhir per purpose divalidasi backend. Dengan `UPLOADS_CHUNKS_DISK=s3`, chunk dapat mendarat di node mana pun.

### 1.3 Node aplikasi stateless (N >= 2)

- Jalankan minimal dua node dengan perintah yang sama seperti [docker-compose.dist.yml](../../docker-compose.dist.yml) dan [phase-1-rollout-and-operations.md](../roadmap/phase-1-rollout-and-operations.md):

  ```bash
  php artisan octane:swoole --host=0.0.0.0 --port=80 --workers=2 --max-requests=500
  ```

  Bentuk generik yang setara: `php artisan octane:start --server=swoole --host=0.0.0.0 --port=80 --workers=2 --max-requests=500`. `OCTANE_SERVER=swoole` tetap disarankan agar `octane:reload` dan `octane:status` default ke Swoole (default [config/octane.php](../../config/octane.php) adalah `roadrunner`). `--max-requests=500` mendaur ulang worker; `max_execution_time` 30 detik membatasi request HTTP, sehingga pekerjaan berat (ekspor, batch CoreTax, LLM) wajib masuk antrean.
- **Nol state lokal.** Session ke Valkey; cache, lock, dan rate limit ke Valkey; antrean ke Valkey; lampiran, dokumen, ekspor CoreTax, dan backup ke bucket privat S3/MinIO; aset branding ke bucket publik; aset hasil build (`public/build`) ikut di image dan `public/hot` tidak boleh ada di produksi.
- **`octane:reload` bersifat per node.** Perintah ini hanya mengirim sinyal ke proses Swoole di host/kontainer tempat ia dijalankan. Untuk mengganti kode di semua node, gunakan rolling update Swarm (`order: start-first`, `parallelism: 1`, `delay: 10s` pada [docker-compose.dist.yml](../../docker-compose.dist.yml)); `octane:reload` dipakai setelah mengubah config/route cache pada node yang sama.

### 1.4 Topologi singleton scheduler & queue worker

- **Scheduler tepat satu.** Baseline [docker-compose.dist.yml](../../docker-compose.dist.yml) menetapkan layanan `scheduler` dengan `replicas: 1` dan perintah `php artisan schedule:work`. Pertahankan angka itu; jangan menjalankan `schedule:run` lewat cron di semua node aplikasi. Alternatif cron hanya boleh satu baris di satu node leader:

  ```cron
  * * * * * cd /srv/erp && php artisan schedule:run >> /dev/null 2>&1
  ```

- **Jika scheduler harus lebih dari satu replika**, setiap tugas di [routes/console.php](../../routes/console.php) wajib memakai `onOneServer()` agar dilindungi atomic lock Valkey (`CACHE_STORE=redis`). Baseline hanya memakai `withoutOverlapping()` pada beberapa tugas dan **belum** memakai `onOneServer()`, sehingga opsi aman saat ini adalah **tepat satu scheduler**.
- **Queue worker terpisah dari web.** Jalankan `php artisan queue:work --queue=default --sleep=3 --tries=3 --max-time=3600` pada satu atau lebih replika `queue`; semuanya mengambil job dari antrean Valkey yang sama sehingga tidak ada duplikasi. `queue:restart` menyiarkan sinyal lewat cache bersama — semua worker di semua node berhenti setelah job berjalan dan mengambil kode baru.
- **Batas waktu konsisten.** `retry_after` koneksi `redis` adalah 90 detik ([config/queue.php](../../config/queue.php)); `--timeout` worker harus lebih kecil dari nilai itu. Antrean `assistant` memakai `retry_after=180` dan worker `--timeout=120` agar panggilan LLM tidak dijalankan dua kali.
- **Heartbeat.** Scheduler menjalankan `health:schedule-check-heartbeat` tiap menit dan `health:queue-check-heartbeat` tiap lima menit; keduanya menjadi bahan cek **Scheduler** dan **Queue** di `/api/system-health`. Job queue wajib idempoten dan selalu membawa scope `company_id`/`branch_id`.

### 1.5 Data tier

| Komponen | Topologi HA | Catatan akurasi baseline |
|---|---|---|
| **MariaDB 11.x** | Galera Cluster (satu VIP/host untuk aplikasi) **atau** Primary + Read Replica | [config/database.php](../../config/database.php) baseline hanya punya satu `host` per koneksi; pemisahan baca/tulis adalah pekerjaan `T5D-PR2`. Galera tidak mengubah konfigurasi aplikasi karena tetap satu endpoint. |
| **Valkey** | Minimal satu instance persisten (AOF/RDB) dengan replika; akses privat | Dipakai untuk session (`SESSION_DRIVER=redis`), cache dan lock (`CACHE_STORE=redis`), queue (`QUEUE_CONNECTION=redis`), rate limit `throttle:api`, buffer SSE, dan lock `onOneServer()`. |
| **MinIO / S3** | Dua kelas bucket | Privat: disk `s3` + `backups` + `EXPORT_DISK=s3` (`AWS_PRIVATE_BUCKET`, fallback `AWS_BUCKET`), `visibility=private`, tanpa anonymous read. Publik: `public_assets` (`AWS_PUBLIC_BUCKET`) hanya untuk logo/favicon. Locking `mc anonymous set none` dilakukan [scripts/minio-bucket.sh](../../scripts/minio-bucket.sh); runbook lengkap di [minio-bucket-isolation.md](./minio-bucket-isolation.md). |
| **Backup** | `php artisan backup:run` harian 01:30 dan `php artisan backup:clean` 02:30 dari scheduler ([routes/console.php](../../routes/console.php)); `config/backup.php` hanya mencadangkan database karena daftar `backup.source.files.include` kosong, sedangkan backup manual pra-deploy memakai `php artisan backup:run --only-db` | Arsip ditulis ke disk `backups`; berkas object storage **tidak** ikut tercadang, sehingga snapshot/mirror bucket tetap wajib ([user-guide-backup.md](../user-guide-backup.md)). |

## 2. Matriks Variabel Lingkungan Wajib Multi-Node

Semua layanan (`app`, `queue`, `scheduler`, `assistant-queue`) wajib memakai `.env.production` yang identik. `APP_KEY` **wajib sama persis** di semua node; jika berbeda, cookie terenkripsi, URL bertanda tangan, dan payload terenkripsi gagal didekripsi di node lain.

| Variabel | Nilai wajib HA | Sumber konfigurasi | Alasan |
|---|---|---|---|
| `APP_KEY` | Sama di semua node | `config/app.php` | Enkripsi dan signing lintas node |
| `APP_ENV` / `APP_DEBUG` | `production` / `false` | `config/app.php` | Cek `ProductionConfigCheck` |
| `APP_URL` | `https://erp.perusahaan.contoh` | `config/app.php` | URL absolut di belakang TLS |
| `OCTANE_SERVER` | `swoole` | `config/octane.php` | Default baseline `roadrunner` |
| `OCTANE_HTTPS` | `true` bila TLS di LB | `config/octane.php` | Paksa skema HTTPS |
| `SESSION_DRIVER` | `redis` | `config/session.php` | Session dibagi semua node |
| `CACHE_STORE` | `redis` | `config/cache.php` | Cache, lock, rate limit bersama |
| `QUEUE_CONNECTION` | `redis` | `config/queue.php` | Antrean dibagi semua worker |
| `ASSISTANT_QUEUE_DRIVER` | `redis` bila Asisten aktif | `config/queue.php` | Antrean `assistant` ikut Valkey |
| `REDIS_CLIENT` / `REDIS_HOST` / `REDIS_PORT` | `phpredis` / host Valkey / `6379` | `config/database.php` | Koneksi Valkey |
| `REDIS_DB` / `REDIS_CACHE_DB` | `0` / `1` | `config/database.php` | Pemisahan queue/session dan cache |
| `DB_CONNECTION` / `DB_HOST` / `DB_PORT` | `mariadb` / endpoint Galera atau primary / `3306` | `config/database.php` | Data tier |
| `FILESYSTEM_DISK` | `s3` | `config/filesystems.php` | Disk privat default |
| `UPLOADS_DISK` | `s3` | `config/uploads.php` | Lampiran dan dokumen |
| `UPLOADS_CHUNKS_DISK` | `s3` | `config/uploads.php` | Chunk tidak terikat node |
| `EXPORT_DISK` | `s3` | `config/filesystems.php` | Ekspor Excel dan CoreTax |
| `AWS_BUCKET` atau `AWS_PRIVATE_BUCKET` | Bucket privat | `config/filesystems.php` | Fallback kompatibel |
| `AWS_PUBLIC_BUCKET` / `AWS_PUBLIC_URL` | Bucket publik branding | `config/filesystems.php` | Logo dan favicon |
| `AWS_ENDPOINT` / `AWS_USE_PATH_STYLE_ENDPOINT` | Endpoint MinIO / `true` | `config/filesystems.php` | Kompatibilitas MinIO |
| `TRUSTED_PROXIES` | IP/CIDR LB | `config/app.php` → `app.trusted_proxies`, diaktifkan `AppServiceProvider` | IP dan skema klien benar |

> Dengan `ASSISTANT_QUEUE_DRIVER=redis`, biarkan `DB_QUEUE_CONNECTION` **tidak disetel**: `connections.assistant.connection` bernilai `null` sehingga memakai koneksi default (`QUEUE_CONNECTION=redis`). Mengisi `DB_QUEUE_CONNECTION` akan mengarahkan antrean `assistant` ke koneksi tersebut, bukan Valkey.

> `BRANDING_DISK` opsional; bila kosong, aset branding otomatis memakai `public_assets` ketika `UPLOADS_DISK=s3` ([config/filesystems.php](../../config/filesystems.php)). `BACKUP_ARCHIVE_PASSWORD` opsional untuk arsip terenkripsi ([config/backup.php](../../config/backup.php)).

## 3. Prosedur Rolling Deploy & Zero-Downtime Reload

### 3.1 Disiplin migrasi aditif

- Migrasi rilis harus **aditif**: kolom baru `nullable` atau ber-default aman, tabel baru, indeks baru. Jangan menggabungkan `DROP`/rename destruktif dengan rilis yang sama; pakai pola *expand, migrate, contract* lintas rilis.
- Jalankan migrasi **sekali** dari job deploy, bukan dari setiap node. [docker/dist/scripts/deploy.sh](../../docker/dist/scripts/deploy.sh) menjalankan `php artisan migrate --force` sekali sebelum `docker stack deploy`; layanan lain memakai `RUN_MIGRATIONS=false`.
- Sebelum migrasi: `php artisan backup:run --only-db`, lalu snapshot MariaDB dan mirror bucket MinIO (backup aplikasi tidak mencakup object storage).

### 3.2 Distribusi aset

- Build aset di CI/image (`npm run build`) sehingga `public/build` sudah ada di image. Pastikan `public/hot` tidak ada di produksi; jika ada, browser akan menunjuk Vite dev dan halaman gagal dimuat.
- Tidak ada volume bersama untuk aset statis; setiap node menyajikan aset dari image yang sama. `php artisan storage:link` hanya relevan bila memakai disk `public` lokal, bukan bucket S3.

### 3.3 Urutan deploy

1. Pull image baru dan jalankan migrasi aditif sekali (`php artisan migrate --force`).
2. Rolling update `app` dengan `start-first`, `parallelism: 1`, `delay: 10s` (sudah menjadi default [docker-compose.dist.yml](../../docker-compose.dist.yml)). Tunggu probe `/up` hijau pada node baru sebelum node lama dihentikan.
3. Setelah config/route berubah dan image sudah berjalan, jalankan `php artisan octane:reload --server=swoole` di dalam setiap kontainer `app` (atau andalkan rolling update untuk mengganti proses).
4. Jalankan `php artisan queue:restart` **sekali**; sinyal cache bersama akan diikuti semua worker di semua node setelah job berjalan selesai.
5. Restart layanan `scheduler` (tetap `replicas: 1`) agar `schedule:work` memuat kode baru.
6. Verifikasi pasca-deploy (bagian 4). Jika gagal, kembalikan image sebelumnya; skema aditif boleh tetap, dan **jangan** `migrate:rollback` bila sudah ada transaksi baru — perbaiki ke depan.

## 4. Checklist Verifikasi Kesiapan Produksi HA

- [ ] Minimal dua node `app` berjalan `octane:swoole --host=0.0.0.0 --port=80 --workers=2 --max-requests=500` (bentuk generik `octane:start --server=swoole`); `OCTANE_SERVER=swoole` dan `OCTANE_HTTPS=true` terpasang.
- [ ] `APP_KEY` identik di semua node; `APP_ENV=production` dan `APP_DEBUG=false`.
- [ ] `SESSION_DRIVER=redis`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`; tidak ada `file`/`array`/`database` untuk state yang harus dibagi.
- [ ] `FILESYSTEM_DISK=s3`, `UPLOADS_DISK=s3`, `UPLOADS_CHUNKS_DISK=s3`, `EXPORT_DISK=s3`; bucket privat menolak anonymous read; bucket publik hanya berisi branding.
- [ ] `TRUSTED_PROXIES` diisi IP/CIDR LB; `app.trusted_proxies` terisi dan `TrustProxies::at(...)` aktif di `AppServiceProvider`.
- [ ] Probe LB memakai `GET /up`; monitoring readiness memakai `GET /api/system-health` atau `php artisan system-health:run`.
- [ ] Layanan `scheduler` tepat satu replika; tidak ada cron `schedule:run` di node lain; `php artisan schedule:list` menampilkan tugas yang diharapkan.
- [ ] Worker `queue` minimal satu dan berbagi antrean Valkey; `php artisan queue:monitor default --max=1000` terpantau; `queue:restart` berhasil disiarkan.
- [ ] Migrasi aditif: `php artisan migrate:status` semua `Ran`; tidak ada migrasi destruktif pada rilis yang sama.
- [ ] `/api/system-health` hijau untuk Database, Redis, Queue, Scheduler, Object Storage, Pending Migrations, dan Backup terakhir.
- [ ] Backup `php artisan backup:run --only-db` sukses, arsip lebih dari 0 byte di bucket privat, dan prosedur pulihkan diuji di lingkungan bersih.
- [ ] Uji failover: matikan satu node `app` dan LB mengalihkan trafik; matikan satu worker dan job tetap diproses node lain; scheduler tidak pernah berjalan ganda.
- [ ] Uji unggah chunk dari dua node berbeda berhasil (chunk di bucket bersama), dan unduhan ekspor tetap valid dari node mana pun.

> **See also:** [disaster-recovery-runbook.md](../ops/disaster-recovery-runbook.md) (#1375) — sasaran RPO/RTO, skenario kegagalan, prasyarat, dan catatan drill pemulihan.
