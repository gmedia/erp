# Blueprint & Panduan Operasi HA Enterprise (T5D-PR1, #1372)

> **Status:** Runbook operasional IT Ops (`U5`) untuk topologi multi-node.
> **Cakupan:** dokumentasi saja (docs-only). Tidak ada perubahan kode produksi.
> **Sumber kanonis:** [high-availability-blueprint.md](../operations/high-availability-blueprint.md) memuat matriks variabel lingkungan lengkap dan rujukan kode. Dokumen ini adalah panduan operasi yang merujuk ke sana, bukan salinan.
> **Terkait:** [phase-1-rollout-and-operations.md](../roadmap/phase-1-rollout-and-operations.md) §2.3, [disaster-recovery-runbook.md](../operations/disaster-recovery-runbook.md), [minio-bucket-isolation.md](../operations/minio-bucket-isolation.md), [deployment.md](../deployment.md), [v1.9-v2.0-roadmap.md](../roadmap/v1.9-v2.0-roadmap.md) §3.4.

Placeholder yang dipakai: `<host>`, `<lb-ip>`, `<db-primary>`, `<db-replica>`, `<valkey-host>`, `<minio-host>`, `<app-node-N>`, `<worker-node>`, `<user>`. Jangan menulis IP, hostname, atau nilai rahasia sebenarnya ke repo, PR, atau issue.

---

## 1. Topologi Target

```mermaid
flowchart LR
    Client["Browser / APK"] -->|HTTPS 443| LB["L7 Load Balancer<br/>TLS termination, probe /up"]
    LB -->|HTTP 80, jaringan privat| A1["app-node-1<br/>octane:swoole, workers=2"]
    LB -->|HTTP 80, jaringan privat| A2["app-node-2..N<br/>octane:swoole, workers=2"]
    A1 --> V[("Valkey<br/>session, cache, lock, queue")]
    A2 --> V
    W["worker-node / app-node designated<br/>queue:work default + assistant"] --> V
    S["scheduler<br/>schedule:work, TEPAT 1"] --> V
    A1 --> D[("MariaDB<br/>Galera atau primary + replica")]
    A2 --> D
    W --> D
    S --> D
    A1 --> M[("MinIO / S3<br/>bucket privat + publik")]
    A2 --> M
    W --> M
```

| Peran | Jumlah | Sumber konfigurasi di repo | Catatan |
|---|---|---|---|
| App (Octane Swoole) | N ≥ 2 | `docker-compose.dist.yml` `app`: `replicas: 2`, `octane:swoole --workers=2 --max-requests=500` | Stateless. Semua state di Valkey, MariaDB, dan MinIO. |
| Scheduler | **tepat 1** | `docker-compose.dist.yml` `scheduler`: `replicas: 1`, `schedule:work` | Tidak ada `onOneServer()` di `routes/console.php` (0 pemakaian), jadi tidak aman dijalankan ganda. |
| Queue worker | ≥ 1 | `queue`: `replicas: 1`, `queue:work --queue=default` | Boleh lebih dari satu; semuanya mengambil dari antrean Valkey yang sama. |
| Assistant worker | 1 (opsional) | `assistant-queue`: `queue:work assistant --timeout=120` | Profil `assistant`. Dinonaktifkan bila Asisten AI tidak dipakai. |
| MariaDB | Galera atau primary + replica | `config/database.php` (satu `host` per koneksi) | Replika baca belum dipakai aplikasi; itu pekerjaan `T5D-PR2`. |
| Valkey | 1 persisten (AOF/RDB), replika opsional | `config/database.php` `redis` | Session, cache, lock, rate limit, queue, buffer SSE. |
| MinIO / S3 | 2 kelas bucket | `config/filesystems.php` | Privat: `AWS_PRIVATE_BUCKET`. Publik: `AWS_PUBLIC_BUCKET` (branding saja). |

### 1.1 Kenapa sticky session tidak diperlukan (dengan syarat)

- Autentikasi memakai bearer token Sanctum. Token disimpan di tabel `personal_access_tokens` (database), jadi node mana pun bisa memverifikasinya. Tidak ada cookie sesi yang harus kembali ke node yang sama.
- Session Laravel hanya bersifat bersama bila `SESSION_DRIVER=redis`. Default `.env.example` adalah `database`, dan default `config/session.php` adalah `database`. Tanpa override ini, session tetap di database, yang juga bersama, tetapi tidak memakai Valkey.
- **Sticky session wajib** hanya bila ada state yang tidak bisa dibagi. Untuk baseline ini tidak ada. Aktifkan sticky di LB hanya bila ada modul yang terbukti menyimpan state di memori worker.
- Stream SSE Asisten AI (`/api/assistant/messages/{message}/stream`) hold maksimal 3 detik. Klien boleh reconnect ke node lain; buffer ada di Valkey (`AssistantTurnStreamBuffer`).

---

## 2. Matriks Komponen

### 2.1 Sizing node (titik awal; ukur dengan beban nyata)

| Node | Minimum | Rekomendasi | Catatan |
|---|---|---|---|
| App Octane (per node) | 2 vCPU, 4 GB RAM, 20 GB disk | 4 vCPU, 8 GB RAM, 40 GB disk | 2 worker Swoole per node sesuai compose. Disk untuk image dan log, bukan untuk unggahan. |
| Queue worker | 2 vCPU, 4 GB RAM | 4 vCPU, 8 GB RAM | Naikkan jumlah replika sebelum memperbesar node, bila antrean menumpuk. |
| Scheduler | 1 vCPU, 2 GB RAM | 2 vCPU, 2 GB RAM | Satu proses, ringan. |
| MariaDB | 4 vCPU, 8 GB RAM, SSD | 8 vCPU, 16 GB+ RAM, SSD NVMe | Target skala: 10–50 cabang, 5k–50k SKU, 50–300 pengguna serentak ([phase-1 §2.4](../roadmap/phase-1-rollout-and-operations.md)). |
| Valkey | 2 vCPU, 2 GB RAM | 2 vCPU, 4 GB RAM | Memori harus cukup untuk cache, session, dan queue. Pantau `used_memory`. |
| MinIO | 4 vCPU, 8 GB RAM, disk sesuai kebutuhan | Disk RAID/erasure coding | Ukuran disk mengikuti lampiran, ekspor CoreTax, dan retensi backup. |

> Angka di atas adalah rekomendasi operasional, bukan hasil benchmark repo. Validasi dengan uji beban sebelum produksi.

### 2.2 Port jaringan

| Dari | Ke | Port | Keterangan |
|---|---|---|---|
| Klien | LB | 443/TCP | HTTPS publik. |
| LB | app-node | 80/TCP | Jaringan privat. `docker-compose.dist.yml` mem-publish port app. Pastikan hanya LB yang bisa mencapainya. |
| app / worker / scheduler | MariaDB | 3306/TCP | Privat. |
| app / worker / scheduler | Valkey | 6379/TCP | Privat, tanpa akses publik. |
| app / worker | MinIO / S3 | 9000/TCP (atau 443) | Privat. Sesuaikan dengan `AWS_ENDPOINT`. |
| Admin laptop | host | SSH tunnel | Lihat §6.3. Jangan buka port admin langsung. |

Aturan wajib: `HOST_IP=127.0.0.1` untuk layanan Sail lokal (lihat AGENTS.md). Di host ber-IP publik, port Docker melewati UFW. Verifikasi dengan `docker ps --format '{{.Ports}}'`; hanya port yang diperlukan boleh dibind ke antarmuka yang benar.

### 2.3 TLS termination

- TLS berakhir di LB. LB ke app memakai HTTP di jaringan privat.
- Set `OCTANE_HTTPS=true` agar URL absolut tetap `https://`. Default `config/octane.php` adalah `false`.
- Set `APP_URL=https://<host>` (placeholder netral).
- Sertifikat LB dikelola oleh tim infrastruktur klien. Dokumen ini tidak menentukan CA atau penyedia sertifikat.

### 2.4 Health check & timeout

| Probe | Endpoint | Autentikasi | Gunakan untuk |
|---|---|---|---|
| Liveness LB | `GET /up` | Tidak | Probe LB per node. Didaftarkan lewat `withRouting(health: '/up')` di `bootstrap/app.php`. |
| Readiness operasional | `GET /api/system-health` | Ya (`permission:system_health`) | Dashboard dan monitoring. Cek Database, Redis, Queue, Scheduler, Object Storage, Pending Migrations, Backup. |
| Readiness CLI | `php artisan system-health:run` | Tidak (di dalam kontainer) | Pemeriksaan manual. |

> **Catatan:** `/api/health` **tidak ada** di repo. `routes/web.php` adalah catch-all SPA yang mengembalikan `200` HTML untuk path non-`api`, sehingga probe ke path sembarang tidak membuktikan PHP atau DB sehat.

Timeout yang harus konsisten:

| Parameter | Nilai | Sumber |
|---|---|---|
| Request HTTP app (`max_execution_time`) | 30 dtk | `config/octane.php` |
| Idle/read timeout LB | > 30 dtk untuk API; > 3 dtk untuk `/api/assistant/*` SSE | Konfigurasi LB klien. SSE hold maks 3 dtk (`ASSISTANT_SSE_MAX_HOLD_SECONDS`). |
| Batas body LB untuk chunk upload | > 1 MiB | `config/uploads.php` `chunk_size` = 1 MiB. |
| `retry_after` antrean `redis` | 90 dtk | `config/queue.php` (`REDIS_QUEUE_RETRY_AFTER`). `--timeout` worker harus lebih kecil. |
| `retry_after` antrean `assistant` | 180 dtk | `config/queue.php`. Worker `--timeout=120`. |

---

## 3. Skenario Kegagalan & Perilaku yang Diharapkan

| Kegagalan | Dampak | Perilaku yang diharapkan | Tindakan operator |
|---|---|---|---|
| **Kehilangan satu node app** | Request ke node itu gagal sampai LB mencabutnya. | Probe `/up` gagal, LB mengeluarkan node. Request yang sudah berjalan di node itu hilang; klien harus retry. Sesi tidak hilang (Valkey). | Pulihkan node. Jika N ≥ 2, layanan tetap tersedia. |
| **Failover primary MariaDB** | Tulisan gagal sementara. | Galera: quorum menjaga konsistensi; aplikasi reconnect ke VIP. Primary + replica: failover manual atau otomatis sesuai orkestrator klien. Transaksi yang belum commit di-rollback. | Verifikasi `/api/system-health` Database hijau. Periksa jurnal yang tertunda. |
| **Lag replika** | Belum ada pemakaian replika baca di aplikasi (menunggu `T5D-PR2`). | Tidak berdampak pada perilaku saat ini. Semua baca dan tulis ke primary. | Pantau lag hanya setelah `T5D-PR2`. |
| **Kehilangan Valkey** | Session, cache, lock, rate limit, dan antrean hilang. | Pengguna dipaksa login ulang bila session di Valkey. Job yang belum diambil hilang; job idempoten bisa dijalankan ulang. Cache rebuild otomatis. | Pulihkan Valkey (AOF/RDB). Periksa `failed_jobs` dan jalankan ulang job penting. |
| **Kehilangan MinIO / S3** | Unduhan, unggah, dan chunk upload gagal. Ekspor CoreTax tidak bisa diunduh. | Permintaan berkas gagal dengan error; `/api/system-health` Object Storage merah. | Pulihkan dari mirror bucket (lihat [minio-bucket-isolation.md](../operations/minio-bucket-isolation.md)). Backup aplikasi tidak mencakup berkas. |
| **Split-brain scheduler** | Tugas terjadwal (backup 01:30, prune, heartbeat) berjalan ganda. | Dicegah dengan topologi tepat satu scheduler. Tidak ada perlindungan `onOneServer()` di repo. | Jangan jalankan `schedule:run` cron di node lain. Pastikan `docker ps` hanya satu kontainer `scheduler`. |
| **Worker berhenti di tengah job** | Job kembali ke antrean setelah `retry_after`. | Job dijalankan ulang oleh worker lain. Job wajib idempoten. | Pantau `queue:monitor`. |
| **Node app di-deploy ulang** | Request in-flight bisa putus. | Rolling update `start-first`: node baru sehat dulu, node lama baru dihentikan. | Ikuti §5. |

### 3.1 In-flight request & retry

- Request HTTP yang sudah berjalan saat node mati **tidak** dilanjutkan oleh node lain. Klien (SPA/APK) harus menangani error jaringan dan mengulang request idempoten (GET) atau memakai kunci idempoten (POST yang relevan).
- Pekerjaan berat (ekspor, batch CoreTax, LLM) tidak berjalan dalam request HTTP; masuk antrean sehingga retry tidak menduplikasi efek samping.
- Backoff yang disarankan untuk klien (bukan kontrak yang dijamin repo): eksponensial dengan batas atas, misalnya 1 dtk → 2 dtk → 4 dtk, maks 5 kali. Jangan retry tanpa batas.

---

## 4. Konfigurasi

### 4.1 Variabel lingkungan wajib (nama saja; nilai ada di `.env.production` yang dikelola operator)

Daftar lengkap dan alasan tiap variabel ada di [high-availability-blueprint.md §2](../operations/high-availability-blueprint.md). Ringkasan:

- **Identik di semua layanan** (`app`, `queue`, `scheduler`, `assistant-queue`): `APP_KEY`, `APP_ENV`, `APP_DEBUG`, `APP_URL`, `OCTANE_SERVER`, `OCTANE_HTTPS`, `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION`, `REDIS_*`, `DB_*`, `FILESYSTEM_DISK`, `UPLOADS_*`, `EXPORT_DISK`, `AWS_*`, `TRUSTED_PROXIES`.
- **Harus di-override dari default `.env.example`** (default repo adalah `database`):
  - `SESSION_DRIVER=redis`
  - `CACHE_STORE=redis`
  - `QUEUE_CONNECTION=redis`
  - `OCTANE_SERVER=swoole`
  - `FILESYSTEM_DISK=s3`
- **Wajib sama persis:** `APP_KEY` di semua node. Jika berbeda, cookie terenkripsi dan URL bertanda tangan gagal di node lain.
- **Kelas bucket:** `AWS_PRIVATE_BUCKET` (fallback `AWS_BUCKET`) untuk lampiran, ekspor, backup. `AWS_PUBLIC_BUCKET` hanya untuk branding. Bucket privat tidak boleh punya anonymous read.

### 4.2 Trusted proxies

- Set `TRUSTED_PROXIES=<IP/CIDR LB>` (placeholder: `<lb-ip>`). Jangan pakai `*` di jaringan publik.
- Nilai dibaca `config/app.php` → `app.trusted_proxies`, lalu `AppServiceProvider::configureTrustedProxies()` memanggil `TrustProxies::at(...)`.
- Tanpa ini, IP klien, skema HTTPS, dan rate limit per IP membaca IP LB.
- **Jangan** membaca `env('TRUSTED_PROXIES')` langsung di `bootstrap/app.php`: setelah `config:cache` nilainya `null`.

### 4.3 Driver session, cache, queue

| Kebutuhan | Setting | Catatan |
|---|---|---|
| Session bersama | `SESSION_DRIVER=redis` | Session di Valkey. |
| Cache, lock, rate limit | `CACHE_STORE=redis` | Lock `onOneServer` juga memerlukan ini bila suatu saat dipakai. |
| Antrean | `QUEUE_CONNECTION=redis` | Semua worker berbagi antrean. |
| Antrean asisten | `ASSISTANT_QUEUE_DRIVER=redis` bila Asisten aktif | **Jangan** isi `DB_QUEUE_CONNECTION` (akan mengarahkan `assistant` ke koneksi database). |

### 4.4 Worker Octane & PHP

- Compose baseline: `--workers=2 --max-requests=500` per node. `--max-requests` mendaur ulang worker untuk mencegah kebocoran memori.
- Jumlah worker per node sebaiknya ≤ jumlah vCPU node. Naikkan dengan menambah node, bukan hanya worker.
- `--task-workers=1` dipakai di topologi E2E (`docker-compose.octane-ha.yml`).
- **OPcache/JIT:** repo ini **tidak** menyertakan konfigurasi OPcache atau JIT yang terverifikasi (tidak ada `opcache.*` di `docker/`). Jangan mengasumsikan nilai tertentu; atur sendiri di image klien dan ukur. Untuk Octane, OPcache aktif di CLI biasanya diperlukan agar cepat, tetapi itu harus diverifikasi di lingkungan operator.

### 4.5 Logging & observabilitas

- Log aplikasi: `LOG_CHANNEL` (default `stack`, `LOG_STACK` default `single`). Di multi-node, `single` menulis ke berkas lokal per node; agregasikan ke tempat terpusat (mis. Loki/ELK) bila diperlukan.
- Error monitoring: Sentry (`Sentry\Laravel\Integration` di `bootstrap/app.php`).
- Audit bisnis: `AuditLogController` dan tabel activity log, bukan berkas log.
- Log Octane: `octane:status` pada tiap node.

### 4.6 Metrik & alert yang perlu dipantau

| Metrik | Sumber | Ambang yang disarankan (titik awal) |
|---|---|---|
| Probe `/up` per node | LB | Gagal 3 kali berturut-turut → cabut node. |
| Status `/api/system-health` | Endpoint / CLI | Komponen merah → alert. |
| Panjang antrean `default` | `php artisan queue:monitor default --max=1000` | Menumpuk terus > 10 menit. |
| Job gagal | `failed_jobs` | Pertambahan dalam satu jam. |
| Heartbeat scheduler | `health:schedule-check-heartbeat` (tiap menit) | Tidak ada heartbeat > 5 menit. |
| Heartbeat queue | `health:queue-check-heartbeat` (tiap 5 menit) | Tidak ada heartbeat > 15 menit. |
| Latensi & 5xx LB | LB | 5xx > 1% selama 5 menit. |
| Replika lag | DB | Setelah `T5D-PR2` saja. |
| Memori Valkey | `INFO memory` | > 80% `maxmemory`. |
| Ruang disk MinIO/DB | OS | > 80%. |
| Backup terakhir | `/api/system-health` Backup | Lebih dari 26 jam sejak arsip terakhir. |

> Ambang di kolom "titik awal" adalah saran operasional, bukan kebijakan yang ditetapkan repo. Sesuaikan dengan SLA klien. Interval heartbeat (scheduler tiap menit, queue tiap 5 menit) dan cek `/api/system-health` berasal dari `routes/console.php`.

---

## 5. Deployment & Upgrade

### 5.1 Prinsip migrasi (backward-compatible dulu)

1. **Expand:** tambahkan tabel, kolom `nullable` atau ber-default aman, dan indeks. Rilis ini tetap kompatibel dengan versi lama yang masih berjalan.
2. **Migrate:** jalankan `php artisan migrate --force` **sekali** dari job deploy (`docker/dist/scripts/deploy.sh`). Layanan lain memakai `RUN_MIGRATIONS=false`.
3. **Deploy kode.**
4. **Contract:** hapus kolom/tabel lama hanya di rilis berikutnya, setelah tidak ada versi yang memakainya.
5. Jangan menggabungkan `DROP`/rename destruktif dengan deploy yang sama. Jangan `migrate:rollback` bila ada transaksi baru (lihat §5.3).

### 5.2 Langkah rolling deploy

Ikuti urutan ini. Setiap langkah punya verifikasi.

| # | Langkah | Perintah / cara | Verifikasi |
|---|---|---|---|
| 0 | Pra-cek | Tidak ada `PeriodClosing` berjalan (`upgrade-period-lock.md`); tidak ada batch CoreTax berjalan. | Tidak ada job berat aktif. |
| 1 | Backup DB | `php artisan backup:run --only-db` | Arsip > 0 byte di bucket privat. |
| 2 | Snapshot | Snapshot volume MariaDB dan `mc mirror` bucket MinIO ke lokasi cadangan terpisah. | Snapshot tercatat; ukuran wajar. |
| 3 | Catat tag | Catat `${APP_IMAGE}` yang berjalan (tag atau digest). | Ada untuk rollback. |
| 4 | Migrasi | `php artisan migrate --force` (sekali) | `php artisan migrate:status` semua `Ran`. |
| 5 | Pull image baru | `docker pull ${APP_IMAGE}` | Image tersedia di semua node. |
| 6 | Rolling app | `docker stack deploy` dengan `order: start-first`, `parallelism: 1`, `delay: 10s` | Node baru lolos `/up` sebelum node lama berhenti. |
| 7 | Reload Octane | `php artisan octane:reload --server=swoole` di tiap kontainer app bila config/route cache berubah | Per node; tidak ada sinkron lintas node. |
| 8 | Restart antrean | `php artisan queue:restart` **sekali** | Sinyal lewat cache bersama. Worker berhenti setelah job berjalan. |
| 9 | Restart scheduler | Restart layanan `scheduler` (tetap satu replika) | `php artisan schedule:list` menampilkan tugas. |
| 10 | Verifikasi | Lihat §6 | `/api/system-health` hijau. |

### 5.3 Rollback

- **Gagal sebelum ada transaksi baru:** hentikan `app`, `queue`, `scheduler`, `assistant-queue`. Pulihkan dump DB pra-upgrade (lihat [user-guide-backup.md](../user-guide-backup.md)). Pulihkan snapshot MinIO bila ada perubahan berkas. Deploy ulang tag sebelumnya.
- **Gagal setelah ada transaksi baru (zero data loss):** **jangan** `migrate:rollback`. Kembalikan image aplikasi ke tag sebelumnya. Skema aditif tetap utuh. Perbaiki ke depan.
- Setelah rollback kode, bersihkan cache: `php artisan config:clear && php artisan cache:clear`. Ini mengosongkan cache Valkey yang dipakai bersama; lakukan saat beban rendah.
- Rollback tidak membatalkan jurnal pembalik penutupan periode atau entri GL yang sudah sah (lihat `upgrade-period-lock.md`).

### 5.4 Cache warmup

- Setelah deploy, panggil `GET /up` dan satu request `GET /api/system-health` (dengan token operator) untuk memanaskan jalur Octane. Ini langkah operator, bukan otomatisasi repo.
- Pastikan konfigurasi cache (`config:cache`) dibuat dari nilai `.env.production` yang sama di setiap node. Config yang berbeda antar node menyebabkan perilaku tidak konsisten. Repo tidak memverifikasi ini otomatis.
- Cache Valkey (`Setting`, `tax_rules` bila ada) terisi lazy saat request pertama. Tidak diperlukan pemanasan manual, tetapi jika ada lonjakan 5xx setelah deploy, periksa error cache sebelum rollback.

---

## 6. Checklist Verifikasi HA

Setiap uji memakai lingkungan staging atau jendela pemeliharaan. Jangan uji di produksi tanpa persetujuan.

### 6.1 Kill satu node app

| Langkah | Perintah | Hasil yang diharapkan |
|---|---|---|
| Hentikan satu node | `docker stop <app-node-1>` | Probe LB `/up` gagal untuk node itu. |
| Uji request | `curl -sI https://<host>/up` berulang | Tetap `200` dari node lain. |
| Uji session | Login, hentikan node yang melayani, lanjutkan request | Session tetap valid (Valkey). Token bearer tetap diterima. |
| Pulihkan | `docker start <app-node-1>` | Probe `/up` kembali; LB memasukkan node lagi. |

### 6.2 Failover database

| Langkah | Hasil yang diharapkan |
|---|---|
| Matikan primary (sesuai orkestrator klien) | Tulisan gagal sementara, lalu aplikasi reconnect. |
| Cek `/api/system-health` Database | Hijau setelah failover selesai. |
| Cek transaksi | Tidak ada jurnal setengah jadi; transaksi yang gagal bisa diulang. |

### 6.3 Drain antrean

| Langkah | Perintah | Hasil yang diharapkan |
|---|---|---|
| Lihat antrean | `php artisan queue:monitor default --max=1000` | Angka sebelum uji. |
| Matikan satu worker | `docker stop <worker>` | Job tetap diproses worker lain setelah `retry_after`. |
| Drain | Tunggu sampai `queue:monitor` kembali ke ~0. | Tidak ada job hilang; `failed_jobs` tidak bertambah. |
| Scheduler | `docker ps` | Tetap satu kontainer `scheduler`. |

### 6.4 Uji unggah lintas node

- Unggah chunk lewat node A dan selesaikan lewat node B. Hasil: berhasil (chunk di `UPLOADS_CHUNKS_DISK=s3`).
- Unduh ekspor dari node mana pun. Hasil: berkas sama.

### 6.5 Hubungan dengan matriks E2E mingguan

- Workflow `.github/workflows/e2e-octane.yml` menjalankan Playwright E2E dengan **dua** node `octane:swoole` di belakang LB Nginx (`docker/compose/docker-compose.octane-ha.yml`), berbagi MariaDB, Valkey, dan MinIO. Jadwal: Minggu 19:00 UTC dan manual (`workflow_dispatch`). Dibagi 6 shard.
- Topologi (nama layanan compose, tanpa IP): `laravel.test` dan `laravel.test-2` (keduanya `octane:swoole --workers=2`, healthcheck proses Octane), `octane-lb` (`nginx:1.27-alpine`, upstream round-robin, satu-satunya layanan yang mem-publish port aplikasi), serta `mariadb`, `valkey`, `minio` dari `docker-compose.yml`. Konfigurasi LB: `docker/compose/octane-lb.conf`.
- Alur workflow: build aset, `migrate:fresh --seed` dan `config:cache` sekali, restart kedua node, lalu probe `/nginx-health` dan bukti round-robin lewat header `X-Octane-Upstream` (minimal dua upstream unik dalam 10 request). Gagal → artefak log (nginx, kedua node, log Laravel, `octane:status`).
- Setiap shard memakai `--reporter=line --retries=1` dan 1 worker (`PLAYWRIGHT_WORKERS` tidak diset), dengan `PLAYWRIGHT_BASE_URL` menunjuk LB.
- Workflow ini **tidak** menjadi syarat merge (`tests.yml` tidak diubah) dan tidak ada di required checks.
- Yang dibuktikan: aplikasi berjalan dengan dua node stateless di belakang LB dengan state bersama. Yang **tidak** dibuktikan: kegagalan node, failover DB, atau drain antrean. Itu di luar cakupan workflow (lihat §7).
- Setelah perubahan konfigurasi HA, jalankan `e2e-octane` manual (`workflow_dispatch`) dan periksa hasil shard. Jangan menunggu CI untuk merge; ikuti aturan AGENTS.md.

---

## 7. Gap & TODO

### 7.1 Belum diotomatisasi

| Item | Status | Pemilik |
|---|---|---|
| Uji E2E multi-node: LB round-robin + state bersama (dua node) | **Sudah** lewat `e2e-octane.yml` (§6.5, `T5D-PR4`, #1373). | Track 5D |
| Uji E2E multi-node yang mematikan node, failover DB, dan drain antrean | **Belum.** Di luar cakupan `T5D-PR4`. | Track 5D |
| Replika baca & pemisahan koneksi baca/tulis | **Belum.** `T5D-PR2`. `config/database.php` masih satu `host`. | Track 5D |
| Pemisahan bucket publik/privat di konfigurasi default | Sebagian. Disk `public_assets` dan `AWS_PUBLIC_BUCKET` sudah ada; migrasi aset lama `T5D-PR3`. | Track 5D |
| `onOneServer()` untuk scheduler multi-replika | **Belum.** Topologi aman hanya tepat satu scheduler. | Engineering |
| Konfigurasi OPcache/JIT terverifikasi | **Belum** ada di repo. | IT Ops |
| Pemetaan kontrol ISO 27001 dan kebijakan retensi | `T5D-PR5`. Lihat [iso-27001-control-mapping.md](../operations/iso-27001-control-mapping.md). | Track 5D |
| Runbook DR teruji | `T5D-PR6`. Lihat [disaster-recovery-runbook.md](../operations/disaster-recovery-runbook.md). | Track 5D |
| Agregasi log terpusat | Di luar repo. | IT Ops klien |

### 7.2 Non-goal (di luar lingkup)

- **Sertifikasi ISO/IEC 27001 atau audit eksternal.** Dokumen ini hanya menargetkan kesiapan teknis. Sertifikasi berada di luar lingkup repo.
- Penyedia cloud, orkestrator (Kubernetes, Swarm), atau tooling klien tertentu. Dokumen ini netral.
- Benchmark kapasitas dan angka SLA. Sizing di §2.1 adalah titik awal, bukan jaminan.
- Multi-tenant SaaS dan replikasi lintas wilayah.

---

## 8. Kepatuhan Aturan Repo

- Tidak ada brand, domain, IP, atau hostname nyata dalam dokumen ini. Gunakan placeholder.
- Tidak ada kode produksi yang diubah.
- `docker-compose.yml` dan `docker/compose/docker-compose.octane-ha.yml` dirujuk sebagai referensi; tidak diubah.
