# Upgrade Rolling dan Rollback On-Premise

Runbook operasional untuk melakukan upgrade rolling tanpa downtime dan rollback image aplikasi pada instalasi ERP on-premise berbasis Docker Compose (`docker/compose/docker-compose.prod.yml`). Script utama: [`scripts/ops/upgrade-onprem.sh`](../../scripts/ops/upgrade-onprem.sh).

> Script tidak pernah mencetak nilai `.env.production` atau rahasia apa pun. Jangan menyalin isi `.env.production` ke tiket, log, atau repositori.

Berkas terkait:

- [scripts/ops/upgrade-onprem.sh](../../scripts/ops/upgrade-onprem.sh)
- [scripts/ops/install-onprem.sh](../../scripts/ops/install-onprem.sh)
- [scripts/ops/backup-restore-drill.sh](../../scripts/ops/backup-restore-drill.sh)
- [docker/compose/docker-compose.prod.yml](../../docker/compose/docker-compose.prod.yml)
- [docker/compose/nginx-prod.conf](../../docker/compose/nginx-prod.conf)
- [docker/dist/scripts/start-container.sh](../../docker/dist/scripts/start-container.sh)
- [Instalasi Produksi On-Premise](./on-premise-production-install.md)
- [Runbook Disaster Recovery](./disaster-recovery-runbook.md)

## 1. Prasyarat

- Docker Engine dan Docker Compose v2.
- `.env.production` di root repo atau path lain yang diberikan lewat `--env-file`, dengan izin `600` dan disimpan di vault/secret manager. Contoh domain publik netral: `https://erp.example.com`.
- `.env.production` memenuhi validasi produksi:
  - `APP_ENV=production`;
  - `APP_DEBUG` tidak bernilai truthy (`false`, `0`, atau `off`);
  - `RUN_MIGRATIONS` tidak bernilai truthy (bila ada);
  - rahasia kritis (`DB_PASSWORD`, `DB_ROOT_PASSWORD`, `REDIS_PASSWORD`, `AWS_SECRET_ACCESS_KEY`) terisi, bukan placeholder `CHANGE_ME_*`, dan minimal 12 karakter;
  - `BACKUP_ARCHIVE_PASSWORD` terisi dan bukan placeholder selama backup tidak dilewati;
  - `APP_KEY` tidak boleh berisi placeholder `CHANGE_ME_*`.
- Image target berupa referensi OCI valid (`^[a-zA-Z0-9][a-zA-Z0-9._/:@-]{0,254}$`, tanpa spasi, kutip, `$`, backtick, `;`, `|`, `&`, dan tanpa `..`).
- Stack produksi sedang berjalan (`app-1`, `app-2`, `nginx`, `queue`, `scheduler`, dan data tier) atau setidaknya `APP_IMAGE` tersedia di `.env.production` untuk snapshot image sebelumnya.
- `erp:doctor` tersedia di image target (image rilis produksi `v3.1.0` ke atas). Script menjalankan `php artisan erp:doctor --strict` sebagai gate akhir.

## 2. Ringkasan Perintah

Sebelum `upgrade-onprem.sh --dry-run`, jalankan diagnostik pra-upgrade [`scripts/ops/pre-upgrade-check.sh`](../../scripts/ops/pre-upgrade-check.sh) untuk mengumpulkan checklist pra-upgrade dalam satu laporan (`--root <path>` opsional bila checkout berada di direktori lain, atau tambahkan `--force-output` bila berkas laporan lama memang boleh ditimpa).

Script diagnostik ini read-only (tidak mengubah database, container, maupun `.env.production`) dan tersanitasi dari rahasia (mail hanya dilaporkan sebagai nama transport), tetapi laporannya memuat alamat email login pengguna untuk kontak operator — tinjau sebelum membagikannya di luar perusahaan. Berkas `--output` ditulis dengan mode `600` dan tidak menimpa berkas yang sudah ada tanpa `--force-output`. Baris `[WARN]` tetap menghasilkan exit code `0` dan merupakan daftar periksa pra-upgrade (terutama akun ber-2FA terkonfirmasi yang mewajibkan TOTP mulai `v3.8.0`, pemegang `user.reset_two_factor`, serta kesiapan SMTP di Pengaturan aplikasi); selesaikan atau pahami butir tersebut dengan membaca panduan yang dirujuk sebelum menjalankan `--dry-run`.

Dry-run (validasi dan cetak rencana tersensor; tidak mengubah container, database, maupun `.env.production`):

```bash
bash scripts/ops/upgrade-onprem.sh \
  --to registry.example.com/erp/app:vX.Y.Z \
  --env-file .env.production \
  --dry-run
```

Upgrade rolling:

```bash
bash scripts/ops/upgrade-onprem.sh \
  --to registry.example.com/erp/app:vX.Y.Z \
  --env-file .env.production
```

Rollback image aplikasi:

```bash
bash scripts/ops/upgrade-onprem.sh \
  --rollback-to registry.example.com/erp/app:vPREV \
  --env-file .env.production \
  --skip-backup
```

Opsi yang tersedia:

| Opsi | Keterangan |
|---|---|
| `--to <image_ref>` | Image OCI target upgrade. Wajib kecuali memakai `--rollback-to`. |
| `--rollback-to <image_ref>` | Rollback layanan aplikasi ke image sebelumnya. Saling eksklusif dengan `--to`; migrasi database tidak dijalankan dan peringatan kompatibilitas skema dicetak. |
| `--env-file <path>` | Berkas env produksi (default `<root>/.env.production`). Path dinormalisasi menjadi absolut dan diekspor sebagai `ERP_ENV_FILE`. |
| `--skip-backup` | Melewati backup database pra-upgrade. Hanya opt-out eksplisit untuk lab/legacy pra-`v3.1.1`; default backup wajib. |
| `--allow-local` | Melewati `docker compose pull` bila image target sudah ada lokal (`docker image inspect`). |
| `--dry-run` | Menjalankan seluruh validasi dan mencetak rencana tersensor tanpa mutasi container, database, atau `.env.production`. |
| `-h`, `--help` | Menampilkan bantuan. |

## 3. Validasi Awal dan Snapshot Image Sebelumnya

1. Script memeriksa ketersediaan `docker`, `docker compose version`, compose file, dan berkas env.
2. Script memvalidasi isi `.env.production` tanpa mencetak nilainya, memvalidasi referensi image target, lalu menjalankan `docker compose config` untuk memastikan konfigurasi compose dapat di-resolve.
3. Script mengambil `PREV_IMAGE` dari container `app-1` yang sedang berjalan:

   ```bash
   docker inspect --format '{{.Config.Image}}' "$(docker compose ... ps -q app-1)"
   ```

   Bila `app-1` berhenti, script jatuh ke nilai `APP_IMAGE` di `.env.production`.
4. Script menyimpan `PREV_IMAGE` dan timestamp UTC ke berkas state mode `0600` di luar repo:

   ```text
   ${XDG_STATE_HOME:-$HOME/.local/state}/erp/last-upgrade-prev-image
   ```

   Berkas ini tidak ditulis saat `--dry-run`. Isinya tersanitasi (hanya referensi image dan waktu UTC) dan dapat dipakai operator untuk rollback manual.
5. Script mendeteksi apakah `assistant-queue` aktif melalui `docker compose ps --services --status running`. Bila aktif, service tersebut ikut di-recreate dengan `--profile assistant`. Opsi `--with-assistant` memaksa `assistant-queue` ikut dinyalakan dan diperbarui walau sebelumnya belum berjalan.
6. Bila `--skip-backup` dipakai, script mencetak peringatan eksplisit. Pada mode `--rollback-to` dengan `--skip-backup`, peringatan rollback tanpa backup juga dicetak.

## 4. Urutan Rolling Upgrade Tanpa Downtime

Script memasang `ERR` trap yang, bila terjadi kegagalan, mencetak perintah rollback non-destruktif:

```bash
bash scripts/ops/upgrade-onprem.sh --rollback-to "<PREV_IMAGE>" --env-file "<ENV_FILE>" --skip-backup
```

Trap juga mencetak peringatan bahwa migrasi skema database **tidak** di-rollback otomatis.

Setiap pemanggilan `docker compose` untuk image target memakai helper `compose_target()` yang mengekspor `APP_IMAGE="$TARGET_IMAGE"` di environment, sehingga tidak ada langkah yang keliru memakai tag lama dari `.env.production` sebelum langkah persist.

Urutan eksekusi:

1. **Backup database terenkripsi (wajib secara default).** Script menjalankan:

   ```bash
   docker compose --env-file "$ENV_FILE" -f docker/compose/docker-compose.prod.yml \
     exec -T scheduler php artisan backup:run --only-db --no-interaction
   ```

   Arsip dienkripsi dengan `BACKUP_ARCHIVE_PASSWORD` dan dikirim ke disk `backups` privat. Jangan memakai `--skip-backup` di produksi kecuali untuk lab atau image legacy pra-`v3.1.1` yang belum memiliki klien backup di dalam image.

2. **Pull image target.** Script menjalankan `compose_target pull app-1` (image yang sama dipakai semua service aplikasi). Dengan `--allow-local`, pull dilewati bila `docker image inspect "$TARGET_IMAGE"` berhasil.

3. **Migrasi database sekali (hanya mode upgrade).** Script menjalankan:

   ```bash
   docker compose --env-file "$ENV_FILE" -f docker/compose/docker-compose.prod.yml \
     run --rm --no-deps --entrypoint php app-1 artisan migrate --force --no-interaction
   ```

   Pada mode `--rollback-to`, langkah ini dilewati dan peringatan kompatibilitas skema dicetak.

4. **Rolling recreate `app-1` + reload nginx.** Script menjalankan `compose_target up -d --no-deps --wait --wait-timeout 180 app-1`, memverifikasi endpoint `/up` di dalam container (`curl -sf http://127.0.0.1/up`, dengan fallback probe PHP bila `curl` tidak tersedia), lalu menjalankan `compose exec -T nginx nginx -s reload`.

   Reload nginx **wajib** setelah setiap node di-recreate. `nginx-prod.conf` memakai upstream statis `server app-1:80` dan `server app-2:80`; tanpa reload, nginx dapat menyimpan IP container lama dan mengembalikan `502` saat node lain di-recreate.

5. **Rolling recreate `app-2` + reload nginx.** Langkah yang sama untuk `app-2`: `compose_target up -d --no-deps --wait --wait-timeout 180 app-2`, verifikasi `/up`, lalu `compose exec -T nginx nginx -s reload`.

6. **Recreate worker.** Script menjalankan `compose_target up -d --no-deps --wait --wait-timeout 120 queue scheduler`. Bila `assistant-queue` aktif (atau opsi `--with-assistant` diberikan), script menjalankan `compose_target --profile assistant up -d --no-deps --wait --wait-timeout 120 assistant-queue`. `scheduler` tetap satu replika agar tugas terjadwal tidak berjalan ganda.

   Untuk menjalankan Asisten AI mode `llm` di produksi, worker antrean `assistant` harus aktif. Bila profil `assistant` belum pernah dinyalakan, jalankan langsung `docker compose -f docker/compose/docker-compose.prod.yml --env-file .env.production --profile assistant up -d assistant-queue`, atau gunakan `scripts/ops/upgrade-onprem.sh --to <image_ref> --with-assistant` saat upgrade berikutnya agar worker ikut diperbarui dan tetap berjalan.

   Saat dihentikan, `scheduler` menunggu tugas terjadwal yang sedang berjalan sampai batas `stop_grace_period` (30 detik), lalu keluar dengan exit code `0`. Tanpa tugas aktif, container berhenti dalam hitungan detik. Tugas yang melewati batas itu tetap dihentikan paksa (`137`), jadi hindari upgrade pada jam backup dan penagihan langganan (`01:30` UTC, yaitu `08:30` WIB). Image `v3.7.0` dan sebelumnya belum memiliki penanganan ini: container `scheduler` dari image tersebut selalu menunggu 30 detik lalu keluar `137`, termasuk saat digantikan pada upgrade pertama ke image yang lebih baru.

7. **Refresh heartbeat tanpa flush cache.** Script memicu `compose exec -T app-1 php artisan health:queue-check-heartbeat`, lalu mem-poll `compose exec -T app-1 php artisan erp:doctor --json` maksimal 30 detik sampai pemeriksaan `queue_heartbeat` berstatus `ok`. Setelah itu script menjalankan `compose exec -T scheduler php artisan health:schedule-check-heartbeat`.

   **Jangan menjalankan `php artisan optimize:clear` saat upgrade.** Entrypoint image (`docker/dist/scripts/start-container.sh`) sudah menjalankan `php artisan optimize` pada setiap boot container. `optimize:clear` memanggil `cache:clear` yang menghapus cache, lock, dan heartbeat bersama di Redis/Valkey sehingga dapat mengganggu worker dan pemeriksaan kesehatan.

8. **Gate akhir `erp:doctor --strict`.** Script menjalankan:

   ```bash
   docker compose --env-file "$ENV_FILE" -f docker/compose/docker-compose.prod.yml \
     exec -T app-1 php artisan erp:doctor --strict
   ```

   Exit code harus `0` dengan ringkasan `12 ok, 0 warning, 0 failed, 12 total` (`12/12` OK).

9. **Persist `APP_IMAGE` secara atomik.** Script menulis `APP_IMAGE="$TARGET_IMAGE"` ke `$ENV_FILE` melalui berkas sementara di direktori yang sama, `chmod 600`, lalu `mv` atomik. Baris `APP_IMAGE=` yang sudah ada (termasuk baris komentar `# APP_IMAGE=`) diperbarui; bila belum ada, baris baru ditambahkan di akhir berkas. Setelah langkah ini, `docker compose up -d` berikutnya tetap memakai image target.

10. **Ringkasan tersensor.** Script mencetak `PREV_IMAGE -> TARGET_IMAGE`, status `erp:doctor --strict: OK`, dan perintah rollback non-destruktif.

### Log aplikasi lintas upgrade

`storage/logs` pada `app-1`, `app-2`, `queue`, `scheduler`, dan `assistant-queue` memakai volume bersama `app_logs`, sehingga log lama tetap tersedia setelah container di-recreate, baik saat upgrade maupun rollback.

- **Upgrade pertama dari compose tanpa `app_logs`:** log lama masih berada di dalam container dan hilang saat container diganti. Salin dahulu bila diperlukan, ulangi untuk setiap service:

  ```bash
  docker compose --env-file .env.production -f docker/compose/docker-compose.prod.yml \
    cp app-1:/var/www/html/storage/logs ./logs-app-1
  ```

- **Ukuran log:** bawaan `LOG_STACK=single` menulis ke satu `laravel.log` tanpa rotasi, dan berkas itu kini tidak lagi terhapus saat upgrade. Pantau ukurannya, atau setel `LOG_STACK=daily` di `.env.production` agar log dipisah per hari dan hanya disimpan 14 hari (ubah dengan `LOG_DAILY_DAYS`). Nilai baru berlaku setelah container di-recreate.
- **Isi bercampur:** kelima service menulis ke berkas yang sama dan baris log tidak memuat nama service.
- **Izin berkas:** semua service berjalan sebagai user yang sama. Jangan menambahkan `user:` berbeda pada salah satu service, karena penulisan ke `laravel.log` akan gagal dengan `Permission denied`.
- `docker compose down -v` ikut menghapus volume log.

## 5. Rollback

Rollback image aplikasi memakai flag `--rollback-to <image_ref>` (saling eksklusif dengan `--to`). Script menjalankan urutan rolling yang sama untuk seluruh service aplikasi (`app-1`, `app-2`, `queue`, `scheduler`, dan `assistant-queue` bila aktif), tetapi:

- **Tidak menjalankan migrasi database.** Script mencetak peringatan kompatibilitas skema dan merujuk ke `scripts/ops/backup-restore-drill.sh`.
- Tetap menjalankan backup pra-operasi kecuali `--skip-backup` diberikan; bila rollback dipanggil dari `ERR` trap, `--skip-backup` dipakai agar pemulihan cepat.
- Mempersist `APP_IMAGE` ke image hasil rollback secara atomik.
- Menjalankan `erp:doctor --strict` sebagai gate akhir.

Jika versi target rollback tidak kompatibel dengan skema database yang sudah dimigrasi (misalnya migrasi menghapus atau mengubah kolom yang masih dipakai), **jangan** menebak dengan `migrate:rollback`. Pulihkan arsip backup terenkripsi yang dibuat sebelum upgrade menggunakan prosedur [Runbook Disaster Recovery](./disaster-recovery-runbook.md), dan validasi arsip dengan drill non-destruktif:

```bash
DRILL_ENC_PASS="<rahasia-dari-vault>" bash scripts/ops/backup-restore-drill.sh --encrypt
```

Drill membuat dump baru, mengenkripsi/mendekripsi dengan AES-256-CBC + PBKDF2, me-restore ke database drill terisolasi, membandingkan paritas jumlah tabel dan baris `migrations`, lalu membersihkan database drill.

## 6. Verifikasi Pasca-Upgrade

- [ ] Backup pra-upgrade selesai dan arsip tersedia di bucket privat (atau backup dilewati secara eksplisit dengan alasan lab/legacy).
- [ ] `app-1` dan `app-2` berjalan dengan image target; nginx sudah di-reload dua kali (setelah masing-masing node).
- [ ] `queue`, `scheduler`, dan `assistant-queue` (bila aktif) berjalan dengan image target.
- [ ] `queue_heartbeat` dan `scheduler_heartbeat` berstatus `ok`.
- [ ] `php artisan erp:doctor --strict` exit `0` (`12/12` OK).
- [ ] Endpoint `/up` melalui nginx mengembalikan HTTP `200`:

  ```bash
  curl -fsS "http://${HOST_IP:-127.0.0.1}:${HTTP_PORT:-8080}/up"
  ```

- [ ] `APP_IMAGE` di `.env.production` sudah menunjuk image target.
- [ ] Pantau kesehatan sistem dan log minimal 24 jam; `scheduler` tetap satu replika.

## 7. Bukti Dry-Run Terisolasi

Bukti end-to-end dapat direproduksi secara lokal dengan stack terisolasi (project name dan port berbeda dari stack pengembangan) tanpa menyentuh data produksi:

1. Siapkan direktori sementara berisi salinan `docker/compose/`, `scripts/ops/`, dan `.env.production` dengan rahasia acak, `HOST_IP=127.0.0.1`, port HTTP terpisah, `APP_IMAGE` baseline, dan `COMPOSE_PROJECT_NAME` terisolasi.
2. Jalankan `bash scripts/ops/install-onprem.sh --env-file <path-env-sementara>` hingga `erp:doctor --strict` melaporkan `12/12` OK.
3. Buat tag lokal image target (mis. alias dari image rilis), lalu jalankan `--dry-run` dan pastikan exit code `0` tanpa perubahan container, database, atau `.env.production`.
4. Jalankan upgrade rolling dengan `--allow-local`; pastikan backup selesai, kedua reload nginx berhasil, `erp:doctor --strict` `12/12` OK, `/up` HTTP `200`, dan `APP_IMAGE` terpersist.
5. Jalankan rollback dengan `--rollback-to <image-baseline> --allow-local`; pastikan `erp:doctor --strict` kembali `12/12` OK dan `APP_IMAGE` kembali ke image baseline.
6. Bersihkan stack terisolasi dengan `docker compose ... down -v`, hapus direktori sementara, dan hapus tag alias lokal.
