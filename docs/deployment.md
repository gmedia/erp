# Deployment Produksi (Docker Swarm)

Dokumen ini menjelaskan stack produksi `docker-compose.dist.yml` dan proses
yang wajib berjalan agar Kesehatan Sistem (`/system-health`) hijau (Refs #652).

## Layanan yang wajib berjalan

| Layanan | Perintah | Peran |
|---------|----------|-------|
| `app` | `php artisan octane:swoole ...` | Melayani permintaan HTTP (Octane). |
| `queue` | `php artisan queue:work ...` | Menjalankan job antrean, termasuk heartbeat Kesehatan Sistem. |
| `scheduler` | `php artisan schedule:work` | Tugas terjadwal: backup, cek kesehatan, heartbeat. |

Ketiga layanan memakai image aplikasi yang sama dan berbagi `.env.production`.
`app` dan `queue` boleh punya beberapa replika; `scheduler` harus **tepat satu**
replika agar tugas terjadwal tidak berjalan ganda.

## Gejala bila worker/scheduler tidak berjalan

- Cek **Queue** di `/system-health` gagal: tidak ada proses `queue:work` yang
  mengambil job, sehingga heartbeat antrean tidak pernah diperbarui.
- Cek **Scheduler** gagal: `schedule:work` (atau cron `schedule:run`) tidak
  berjalan, sehingga heartbeat penjadwal berhenti.

Menjalankan hanya `app` (Octane) tidak cukup untuk aplikasi produksi: antrean dan
tugas terjadwal akan menumpuk tanpa diproses.

## Langkah deploy / upgrade

1. Build dan publikasikan image aplikasi (`docker/dist/http/Dockerfile`).
2. Jalankan `docker/dist/scripts/deploy.sh` dengan `APP_IMAGE`, kredensial GHCR,
   dan `COMPOSE_FILE` yang menunjuk `docker-compose.dist.yml`. Script menjalankan
   migrasi lalu `docker stack deploy`, sehingga layanan `app`, `queue`, dan
   `scheduler` ikut dibuat/diperbarui.
3. Bila stack lama belum punya layanan `queue`, deploy ulang dengan compose versi
   terbaru. Swarm akan menambahkan layanan worker tanpa menghentikan `app`.
4. Pastikan `QUEUE_CONNECTION` di `.env.production` sesuai (mis. `database` atau
   `redis`). Worker dan `app` harus memakai koneksi yang sama.

## Verifikasi

1. Buka `/system-health` lalu klik **Periksa sekarang**.
2. Kartu **Queue** dan **Scheduler** harus berstatus hijau.
3. Untuk memeriksa proses di host:
   `docker service ls` menampilkan layanan `*_app`, `*_queue`, dan `*_scheduler`
   dengan replika yang diharapkan.
4. Untuk memeriksa log worker:
   `docker service logs <stack>_queue` dan `docker service logs <stack>_scheduler`.

## Stack pengembangan lokal (Sail)

Stack dev bawaan hanya menjalankan satu proses PHP (`laravel.test`), sehingga cek
**Queue**, **Scheduler**, dan **Backup terakhir** di `/system-health` biasanya merah.
Untuk menguji ketiganya di lokal, nyalakan worker antrean dan penjadwal yang
tersedia sebagai profil Compose `background`:

```bash
# dari root repo: menambah scheduler + queue di samping laravel.test
./vendor/bin/sail --profile background up -d

# mempercepat heartbeat antrean tanpa menunggu jadwal 5 menit
./vendor/bin/sail artisan health:queue-check-heartbeat

# memicu backup pertama agar cek "Backup terakhir" hijau
# (scheduler juga menjalankannya harian pukul 01:30)
./vendor/bin/sail artisan backup:run

# menghentikan worker tanpa mematikan aplikasi
./vendor/bin/sail --profile background stop scheduler queue assistant-queue

# atau menghentikan seluruh stack, termasuk worker
./vendor/bin/sail --profile background down
```

Profil ini **tidak aktif secara bawaan**: `sail up` biasa, CI, dan E2E tetap hanya
menjalankan `laravel.test` beserta MariaDB, Valkey, dan MinIO, tanpa beban worker
tambahan. Gunakan hanya saat perlu memeriksa halaman Kesehatan Sistem atau menguji
job/backup di lokal. Setelah worker berjalan, buka `/system-health` lalu klik
**Periksa sekarang**; **Queue** dan **Scheduler** menjadi hijau setelah heartbeat
pertama tercatat.

## Catatan

- `--max-time=3600` pada worker mendaur ulang proses tiap jam; `restart_policy:
  condition: any` membuat Swarm menyalakannya lagi.
- Cek **Container CPU & memory** bergantung pada batas cgroup. Bila container
  dijalankan tanpa batas (`memory.max = max`), angka batas memakai kapasitas host
  dan ditandai di meta.
