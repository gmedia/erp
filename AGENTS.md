# AGENT WORKFLOW

> Rules the agent MUST follow without exception. Violation = invalid session.

## Core Rules

0. **PRODUK ON-PREMISE / MULTI-PERUSAHAAN — JANGAN hardcode brand.** ERP ini dipasang di banyak perusahaan. Jangan menulis `'gmedia'`, domain, tenant, logo, atau nama korporat lain di kode/UI/migrasi/seeder/test/docs generik. Pakai `Setting::get('company_name')`, `Setting::get('company_logo_path')`, `config('app.name')`, atau `.env`. Contoh pakai placeholder netral (`example.com`, `perusahaan.contoh`). Detail lengkap: section **On-Premise / Multi-Perusahaan** di bawah. Pengecualian: identifier infra repo (`gmedia/erp`, `gmedia_erp`, remote git, URL issue) — itu bukan branding produk.
1. **NEVER wait for CI/CD.** Push and move on.
2. **One task = one branch** (`feat/*` or `fix/*`) = **one MR/PR.**
3. **Every MR must have a handoff** (what was done, files changed, next steps).
4. **Session start: process open MRs first** — merge if green, fix if red.
5. **Config-bound concurrency.** Concurrency is bounded by host config (`opencode.json` + `omo.jsonc`: `background_task.defaultConcurrency`, `modelConcurrency`). The old OpenCode-kill hard limit is retired; parallel tools/subagents/background tasks are allowed within those limits, including background monitors for CI/merge waits so chat stays responsive; subagents are allowed for orchestrator and rented-server workers; never run two Pest processes simultaneously on the same host (narrow exception: isolated `scripts/ci/fleet-attest.sh` slots with `testing_${slot}`, `LARAVEL_STORAGE_PATH`, `BACKUP_LOCAL_ROOT`, `TMPDIR`, `REDIS_PREFIX`, `--do-not-cache-result`, and MariaDB `tmpfs` `2048m`). Detail: **Tool & Process Concurrency** below.
6. **Seeder data harus realistis (WAJIB).** Data demo tidak boleh menampilkan penanda seperti `sample`, `dummy`, `test`, `contoh`, atau `lorem` di field yang dilihat pengguna (kode, nama, tujuan, catatan, plat, SIM). Pakai format produksi (mis. `VL-2026-0001`, `B 1234 XYZ`, `Budi Santoso`). Seeder wajib idempoten, mencakup semua stage workflow, konsisten dengan source of truth (approval/pipeline), dan membersihkan data demo lama bila format kode berubah. Detail: `database/AGENTS.md` → **Seeder Data Rules (MANDATORY)**.
7. **Semua komponen UI wajib memakai shadcn-ui (WAJIB).** Gunakan primitives yang sudah ada di `resources/js/components/ui/*` (Button, Input, Select, Dialog, Tabs, DropdownMenu, Calendar, dll.) sebelum membuat elemen HTML mentah. Untuk kebutuhan khusus, buat wrapper di `components/common`/`components/vehicle-loans` yang tetap memakai primitives shadcn; jangan menambah UI library baru tanpa persetujuan. Contoh: date-time picker memakai `Input`, upload memakai `Button` + `Input`, bukan `<input type=file>` polos.
8. **Ikon sidebar/modul wajib terdaftar di icon-map (WAJIB).** Setiap menu di `database/seeders/MenuSeeder.php` dan drop-in `database/seeders/menus/*.php` — termasuk semua child menu — wajib memakai nama ikon Lucide yang valid dan **wajib** ditambahkan ke **dua tempat** di `resources/js/lib/icon-map.ts`: import dari `lucide-react` dan entry di `iconMap`. Jangan mengandalkan fallback `CircleHelp`; fallback hanya jaring pengaman agar sidebar tidak kosong. Saat menambah/mengubah menu, jalankan `npm run check:menu-icons` dan pastikan lolos (`Sidebar icon audit passed`); audit ikon adalah bagian dari Definition of Done, bukan task terpisah. Contoh benar: `CarFront`, `ClipboardPlus`, `ChartNoAxesCombined`, `ShieldCheck` untuk family Vehicle Loans.
9. **Unggah berkas wajib chunk upload lewat backend (WAJIB, #813/#812).** Setiap fitur baru yang menerima berkas memakai `useChunkedUpload` + `ChunkedFileInput` (klien → `POST /api/uploads` → `PUT /api/uploads/{id}/chunks/{n}` → `POST /api/uploads/{id}/complete` → token), lalu form submit hanya mengirim `upload_id`. Backend memvalidasi token dengan `UploadTokenRule` dan memindahkan berkas lewat `PromoteChunkedUploadAction` di dalam transaksi bisnis. **DILARANG** `file`/`mimes:`/`max:` multipart langsung di FormRequest baru, **DILARANG** presigned URL atau unggah langsung ke object storage dari klien. Purpose wajib didaftarkan di `config/uploads.php` (ekstensi, MIME, ukuran maks, folder). Detail: `docs/development-patterns.md` → **Unggah berkas**.
10. **Kunci URL publik wajib ULID (WAJIB, #817/#819).** Entitas baru yang punya route API atau halaman detail wajib memiliki kolom publik `ulid` (char 26, unique, diisi otomatis) dan memakainya sebagai route key; PK `bigint` tetap untuk FK dan relasi. Pakai trait `App\Models\Concerns\HasPublicUlid` (sudah mencakup `HasUlids`, `uniqueIds(): ['ulid']`, dan `getRouteKeyName(): 'ulid'`); jangan menduplikasi ketiganya di model. Contoh: `app/Models/Asset.php`. URL API dan SPA memakai `ulid`; **DILARANG** `${item.id}` di path URL atau tautan (navigate, href, `targetUrl` notifikasi, deep link). JSON tetap memuat `id` + `ulid`; FK di payload dan AsyncSelect tetap id numerik. ULID **bukan** kontrol akses: `show/update/destroy` tetap diotorisasi permission dan cabang. Detail: `docs/development-patterns.md` → **Kunci URL publik (ULID)**.

## Tool & Process Concurrency (config-bound)

> Concurrency is bounded by host config (`opencode.json` + `omo.jsonc`: `background_task.defaultConcurrency`, `modelConcurrency`), not by a fixed per-turn tool cap. This section is guidance, not a hard cap.

- Parallelize independent reads/searches/tool calls/subagents when useful; keep fan-out purposeful (no duplicate work or redundant swarms).
- `run_in_background=true` is allowed for long waits (CI, mergers, monitoring) so the main chat stays responsive.
- Subagents are allowed on orchestrator AND rented-server workers (research, safe refactor, background monitoring).
- Related edits sequential; independent edits may be parallel if non-overlapping.
- Never run two Pest processes simultaneously on the same host (shared `testing` DB). Narrow exception: `scripts/ci/fleet-attest.sh` parallel slots (`DB_DATABASE=testing_${slot}`, `LARAVEL_STORAGE_PATH`, `BACKUP_LOCAL_ROOT`, `TMPDIR`, `REDIS_PREFIX`, `--do-not-cache-result`) on a MariaDB `tmpfs` of `2048m` (smaller tmpfs auto-caps `FLEET_PEST_CONCURRENCY` to `1`).
- After an interrupt, resume from the claimed issue checkpoint (`gh issue view N --comments`, marker `<!-- checkpoint -->`; fallback: `gh api repos/gmedia/erp/issues/N/comments --jq '.[] | .body'`) + `git status`.
- **Non-demo rented dev/CI workers: MariaDB `tmpfs` (WAJIB, #1877).** Every **non-demo** rented dev/CI worker MUST mount MariaDB `/var/lib/mysql` on `tmpfs` (`rw,size=1536m`) with the relaxed InnoDB flags from `docker/ci/compose.tmpfs.yml` (`--innodb-doublewrite=0`, `--innodb-flush-log-at-trx-commit=0`, `--sync-binlog=0`, `--innodb-buffer-pool-size=384M`), applied via a local `docker-compose.override.yml` listed in `.git/info/exclude` so `git status` stays clean and it is never committed. **Live-demo, paused-demo (when demo data must be preserved), and production servers MUST NEVER enable `tmpfs`** — container recreation wipes database data. For parallel fleet attestation (`FLEET_PEST_CONCURRENCY`, default `3`), size the tmpfs at `2048m` (`< 1900 MB` auto-caps concurrency to `1`).

History: earlier unbounded fan-out killed OpenCode mid-T5; it is now mitigated at config level (`opencode.json` / `omo.jsonc`), so this section is guidance, not a hard cap.

### E2E: Playwright di host, Laravel tetap di Docker

> Aturan ini mengoreksi asumsi lama "semua command E2E wajib `sail ...`". **Benar hanya untuk PHP/Artisan. Playwright cukup dijalankan di host.**

- `playwright.config.ts` dan `tests/e2e/global-setup.ts` sudah mendukung runner terpisah. `PLAYWRIGHT_USE_SAIL=1` memaksa **npm dan artisan** lewat Sail — jangan diset kalau ingin Playwright di host.
- **Laravel/MariaDB/MinIO/Valkey tetap wajib di Sail**: `./vendor/bin/sail up -d --wait` + `migrate:fresh --seed` + MinIO bucket.
- **Playwright di host**: `npx playwright test ...` (atau `PLAYWRIGHT_WORKERS=N npx playwright test ...`). Host butuh Node 20 + npm; `node_modules/` dan `vendor/` tidak di-track, jadi jalankan `npm ci` (dan `composer install` untuk `vendor/bin/sail`) dulu.
- **Full suite lokal/server**: pakai **`bash scripts/e2e-full.sh`** (di luar CI). Script mengotomasi alur yang benar sekaligus — stop Vite dev + hapus `public/hot` + `npm run build`, `config:cache` (biar web server baca `DISABLE_RATE_LIMITING`; tanpa ini **429 massal**), watchdog yang cache-ulang `config.php` bila hilang, daftar direktori **sama dengan CI**, `--retries=1` 1 worker, lalu `config:clear` via `trap` (sukses/gagal/Ctrl-C) supaya Pest tetap memakai `.env.testing`. Argumen diteruskan ke Playwright:
  - `bash scripts/e2e-full.sh` → seluruh direktori E2E (CI list)
  - `bash scripts/e2e-full.sh tests/e2e/branches` → hanya modul tertentu
  - `bash scripts/e2e-full.sh --shard=1/4 --reporter=line` → shard seperti CI
  - Build aset **dilewati** bila sumbernya sama dengan build terakhir (`E2E_FULL_FORCE_BUILD=1` memaksa).
  - **Hemat waktu:** buktikan dulu lewat Pest/`types`/lint. Setelah putaran pertama, ulang yang gagal saja (`bash scripts/e2e-full.sh tests/e2e/<modul> --last-failed`), lalu folder penuh **sekali** di akhir langkah. Maksimal dua putaran perbaikan per langkah; bila masih merah, berhenti dan laporkan penyebabnya.
  - Exit code = exit Playwright; `bootstrap/cache/config.php` dijamin tidak tersisa.
- Supaya `global-setup` tetap menjalankan Artisan **di dalam container**, set `PLAYWRIGHT_PHP_BINARY` ke wrapper:
  `#!/usr/bin/env bash; exec ./vendor/bin/sail php "$@"` (simpan di `scripts/sail-php`, chmod +x). Tanpa ini, `tryLocalPhpBinary()` akan memakai `php` host dan gagal terkoneksi ke DB.
- `PLAYWRIGHT_BASE_URL` tetap `http://localhost:82` (port publish Sail), bukan `localhost:80` di dalam container.
- **Jangan** menjalankan `./vendor/bin/sail npx playwright test ...` untuk mengukur performa E2E: itu menambah overlay container dan bukan konfigurasi yang dipakai CI (CI menjalankan `npx playwright test` langsung di runner).
- `DISABLE_RATE_LIMITING=true` **harus aktif di proses web server di dalam container**, bukan hanya di Artisan CLI. Tanpa ini, E2E gagal dengan `429 Too Many Requests` (limiter `throttle:api` 60/menit). Cara aman tanpa mengubah `.env`: compose override yang menambah environment variable ke service `laravel.test`, lalu `config:cache` sekali supaya request HTTP ikut membaca nilai tersebut.
- `APP_ADMIN` yang dipakai `global-setup.ts` harus sama dengan admin hasil seed di container (CI pakai `admin@example.com`; host bisa berbeda). Jangan mengubah `.env` — set `APP_ADMIN` di environment proses Playwright.
- Pre-flight wajib sebelum push: CI **menemukan direktori E2E secara otomatis** — lihat step `Run Playwright E2E` di `.github/workflows/tests.yml` (perintah `find tests/e2e … | grep -vxF -f .github/ci/e2e-excluded.txt`) dan daftar pengecualian di `.github/ci/e2e-excluded.txt`. Jangan menulis angka direktori/test tetap di dokumen.
  - Hitung sendiri bila perlu: `find tests/e2e -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort | grep -vxF -f .github/ci/e2e-excluded.txt | wc -l` (direktori) dan `npx playwright test --list <dir…>` (jumlah test).
  - `npx playwright test --list` tanpa argumen menghitung semua spec termasuk yang dikecualikan — bukan angka yang dipakai CI.
- CI memecah E2E menjadi **7 shard time-balanced** (`scripts/ci/e2e-select.sh` + `tests/.e2e/shards.json`, LPT; matrix job; #1573) dan Pest menjadi **10 shard** (`tests/.pest/shards.json`). Jumlahnya diatur di `.github/ci/shards.config.json`; mode selektif memakai 1–4 shard E2E, sedangkan nightly dan Octane memakai 6 yang ditulis langsung di workflow. Saat menambah/menghapus test/direktori E2E, pastikan tiap shard tetap terisi (tidak perlu memperbarui angka tetap di dokumen).
- CI memakai **1 worker Playwright per shard**. `PLAYWRIGHT_WORKERS>1` adalah **jalan buntu**: flaky di bawah beban, dan menaikkan `PHP_CLI_SERVER_WORKERS` ke 8 **tetap gagal** (E2E hang >50m, `waitForResponse` timeout massal — lihat #219). Jangan ulangi eksperimen ini; konfigurasi stabil 7 shard time-balanced × 1 worker.
- **`sail test --parallel` ditolak** di repo ini. Tanpa `RefreshDatabase` di base `tests/TestCase.php`, worker paralel bertabrakan di DB `testing` (`Table 'testing.*' doesn't exist`). Menambahkan `RefreshDatabase` global pun tidak menolong: uji lokal → 41 failed / 2129 passed, **483s (lebih lambat dari serial ~314s)** karena state eksternal (cache/storage) dibagi antar worker. Pertahankan Pest serial untuk `sail test` (lihat #162/#183); paralelisme hanya lewat slot terisolasi `scripts/ci/fleet-attest.sh`.
- **Pest satu proses & ber-timeout**: jangan menjalankan dua proses Pest bersamaan (DB `testing` saling mengunci) — **kecuali** slot terisolasi `scripts/ci/fleet-attest.sh` (`DB_DATABASE=testing_${slot}`, `LARAVEL_STORAGE_PATH`, `BACKUP_LOCAL_ROOT`, `TMPDIR`, `REDIS_PREFIX`, `--do-not-cache-result`, MariaDB `tmpfs` `2048m`) — cek `pgrep -af 'artisan test|vendor/bin/pest'` dulu; bungkus dengan `timeout` dan alihkan log ke `/tmp/opencode/`. Test yang butuh data seed memanggil seeder spesifik di test (`$this->seed(CoaSeeder::class)`). Untuk test baca-saja yang butuh seluruh data demo, gunakan trait `Tests\Concerns\RefreshDatabaseSeededOnce`: trait men-seed `DatabaseSeeder` sekali per berkas test (bukan per test; properti static trait tidak dibagi antar class) lalu membungkus tiap test dengan transaksi rollback.
- **E2E lokal ramping**: jalankan hanya spec yang diubah/ditambah (+ maksimal satu spec modul yang langsung terdampak), sekali; `--last-failed` sekali bila perlu. Folder modul penuh dan suite besar diserahkan ke CI.

- **E2E Octane mingguan** (`.github/workflows/e2e-octane.yml`, Minggu 19:00 UTC + manual, 6 shard): menjalankan E2E dengan dua node `octane:swoole` stateless di belakang LB Nginx round-robin (`SAIL_FILES=docker-compose.yml:docker/compose/docker-compose.octane-ha.yml`) berbagi MariaDB/Valkey/MinIO, tidak menahan merge; `tests.yml` tidak diubah.

### Verifikasi & Lingkup Sebelum Push

- **Bukti visual wajib cocok dengan klaim.** Sebelum menulis klaim visual: `npm run build` ulang dan pastikan `public/hot` tidak ada; set locale dengan `page.addInitScript(() => localStorage.setItem("app_locale","id"))` **sebelum** `goto`; buka setiap PNG bukti dengan `look_at_ide` (Read tidak membaca gambar) dan tulis satu kalimat apa yang terlihat; angka DOM harus mengukur kontainer + teks, bukan hanya `<td>` — bila angka DOM dan gambar bertentangan, gambar menang. Sertakan tabel "klaim → bukti (nama berkas PNG + kalimat yang terlihat)" di laporan/PR.
- **Duster hanya berkas PHP yang diubah**: `timeout 900 ./vendor/bin/sail bin duster fix $(git diff --name-only origin/main...HEAD -- '*.php')`; jangan jalankan pada seluruh repo (pernah macet >15 menit dan menulis ulang ±100 berkas).
- **Lingkup kecil**: satu langkah ≈ ≤300 baris / ≤12 berkas. Bila membesar, selesaikan potongan yang koheren, commit + push, lalu tulis sisa butir sebagai daftar — jangan berhenti tanpa commit.
- **PR & CI**: `gh pr edit`/`gh pr ready` bisa gagal karena Projects classic → pakai GraphQL `markPullRequestReadyForReview` atau REST. Bila head remote adalah commit autofix `github-actions[bot]`, merge lalu push satu commit sendiri (jangan menunggu CI). PR konflik = CI tidak berjalan.

## Workflow

```
1. rtk git checkout -b feat/issue-N-<slug>   # from latest main; pre-push guard rejects other names
2. Incremental commits                # feat:, fix:, refactor:, test:
3. rtk git push && gh pr create       # with handoff description
4. Move to next task immediately      # DO NOT wait for CI
```

> Use `rtk` wrapper for all git operations. `rtk` ensures the correct environment and SSH keys are configured. Never use raw `git` directly — always `rtk git <command>`.

### `rtk` tidak tersedia? Pasang otomatis

Agent **wajib** memastikan `rtk` tersedia sebelum menjalankan operasi git apa pun. Deteksi dengan `command -v rtk`. Jika tidak ditemukan:

1. Pasang dari installer resmi (binary terverifikasi SHA-256):
   ```bash
   curl -fsSL https://raw.githubusercontent.com/rtk-ai/rtk/refs/heads/master/install.sh | sh
   ```
2. Installer menaruh binary di `~/.local/bin/rtk`. Pastikan PATH termuat:
   ```bash
   export PATH="$HOME/.local/bin:$PATH"
   ```
   Tambahkan `export PATH="$HOME/.local/bin:$PATH"` ke `~/.bashrc` jika belum ada, agar sesi berikutnya otomatis punya `rtk`.
3. Verifikasi: `rtk --version` (bukan `command not found`) dan `rtk git status` harus menampilkan branch.
4. Jangan pernah fallback ke raw `git` hanya karena `rtk` belum ada — pasang dulu. Gunakan raw `git` hanya jika installer gagal, dan laporkan ke user sebagai blocker.

> Catatan: ini adalah `rtk-ai/rtk` (Rust token killer), bukan paket `rtk` dari crates.io.

## Session Start Checklist

```bash
gh pr list --state open --assignee @me    # Find your pending MRs
gh issue list --assignee @me --repo gmedia/erp  # Active claimed work (task.md deprecated); cari label status:claimed
git config core.hooksPath .githooks             # Pasang pre-push guard (sekali per server/clone)
gh pr checks <id>                          # Check CI status
# CI green → squash merge → delete branch → pull main
gh pr merge <id> --squash --delete-branch && rtk git pull --ff-only
# CI red   → checkout branch → fix → push
gh pr view <id> --json headRefName         # Get branch name
```

### Saat diminta "setup local development"

Agent wajib melakukan langkah ini **sebelum/menyertakan** `bash project_setup.sh`:

1. `git config core.hooksPath .githooks` — pasang pre-push guard. `project_setup.sh` juga melakukan ini secara non-fatal, tapi agent tetap harus memverifikasi hasilnya: `git config --get core.hooksPath` harus mengembalikan `.githooks`.
2. `gh auth status` — pastikan akun tim (mis. `oppytut`), bukan akun sesaat.
3. `git config user.name` / `git config user.email` — harus terisi; kalau kosong, set dari identitas commit terakhir repo (`git log -1 --format='%an <%ae>'`).
3b. **`.env` untuk local development (keputusan pemilik 2026-11-27).** Agent **boleh** membaca/mengedit `.env` di mesin development lokal / server dev untuk nilai dev (port, kredensial layanan Sail bawaan seperti MinIO/MariaDB/Valkey, flag dev seperti `DISABLE_RATE_LIMITING`). Batasan wajib:
   - **Backup dulu** sebelum mengubah: `cp -p .env /tmp/opencode/env.bak-$(date +%Y%m%d%H%M%S)` (di luar repo; `.env` sudah di-gitignore).
   - Ubah **seminimal mungkin**: `sed` per kunci (`sed -i -E "s|^KEY=.*|KEY=value|"`), jangan menulis ulang seluruh berkas.
   - **Jangan mencetak isi `.env`** ke log, sesi, PR, atau issue. Cek dengan `grep -c` atau panjang nilai saja (mis. `awk '{print length($0)}'`).
   - Jaga `HOST_IP=127.0.0.1`. Setelah mengubah: `./vendor/bin/sail up -d --wait` lalu `./vendor/bin/sail artisan config:clear`.
   - **Tetap dilarang:** `.env` produksi/staging/server pelanggan (`.env.production` tetap di-deny), menulis rahasia nyata (API key pihak ketiga, OAuth secret, token Sentry) ke repo/PR/issue, dan commit `.env`.
   - `.env.testing` tetap tracked dan tidak berisi password DB (aturan 3b2 tetap).
   - Script `bash scripts/setup-env.sh` tetap jalur pembuatan `.env` awal: tidak menimpa `.env` yang sudah ada, memaksa `HOST_IP=127.0.0.1`, memindah port forward yang bentrok, `chmod 600`, dan mengisi `AWS_SECRET_ACCESS_KEY` dev bila kosong. `APP_KEY` diisi via `./vendor/bin/sail artisan key:generate`.
   - Gejala **unggah logo 422 / object storage gagal / cek Kesehatan `object_storage` merah** → periksa `AWS_SECRET_ACCESS_KEY` kosong dan bucket `local` belum dibuat. Perbaikan satu baris untuk server yang sudah ada: `bash scripts/minio-bucket.sh` (idempoten: set alias + `mc mb -p` + anonymous download).
3b2. **Pest & password DB:** `.env.testing` (tracked) tidak memuat password DB; `docker-compose.yml` meneruskan `DB_PASSWORD` dari `.env` ke env container `laravel.test` (env proses menang atas dotenv). Gejala `Access denied … (using password: NO)` saat `sail test` = container belum di-recreate: `./vendor/bin/sail up -d --wait`.
3c. **Host ber-IP publik:** `HOST_IP` wajib `127.0.0.1` — port yang dipublish Docker **melewati UFW**, jadi `HOST_IP` kosong = MariaDB/Valkey/MinIO/app terbuka ke internet. Setelah `sail up`, verifikasi: `docker ps --format '{{.Ports}}'` hanya berisi `127.0.0.1:`.
3d. `project_setup.sh` menjalankan `sail down -v` + `migrate:fresh --seed` (menghapus volume/data) dan `sail npm run dev` di foreground — di host yang sudah punya data, jalankan langkahnya satu per satu dan Vite di background.
4. **Akses dari laptop = SSH tunnel** (lihat **Akses dari laptop (SSH tunnel)** di bawah); jangan pernah bind ke `0.0.0.0` di host ber-IP-publik.
5. **Image app tidak perlu di-build lokal.** `project_setup.sh` mem-pull `ghcr.io/gmedia/erp/ci-sail:8.4` (public, Dockerfile sama `docker/8.4`, dibangun CI) lalu men-tag-nya `sail-8.4/app`; UID container menyesuaikan saat runtime (`start-container` → `usermod`). Build lokal (>25 menit) hanya bila `SAIL_BUILD=1` atau pull gagal. Script juga menjalankan `sail up -d --wait` (bukan `sleep`) dan `key:generate` bila `APP_KEY` kosong.

### Akses dari laptop (SSH tunnel)

Saat user minta akses ERP di host remote/server dari laptop, agent **wajib** memeriksa kondisi aktual host sebelum memberi perintah, dan tidak boleh menebak dari default:

1. **Port yang dipublish:** `docker ps --format '{{.Names}} {{.Ports}}'`. Ambil port app (`APP_PORT`, default `82`) dan port Vite (`VITE_PORT`, default `5173`; `scripts/setup-env.sh` bisa memindahkannya kalau bentrok, mis. `5175`). Semua harus `127.0.0.1:`.
2. **Mode aset:** `test -f public/hot && cat public/hot`.
   - **Tidak ada `public/hot`** berarti mode build (`public/build`). Cukup tunnel port app.
   - **Ada `public/hot`** berarti Vite dev aktif dan browser memuat aset dari URL di file itu. Port Vite **wajib** ikut di-tunnel dengan **nomor port lokal yang sama**. Kalau tidak, halaman blank.
   - Isi `public/hot` harus `http://localhost:<VITE_PORT>`. Kalau `http://0.0.0.0:...` (hasil `npm run dev -- --host`), browser menolak. Hentikan, lalu jalankan `./vendor/bin/sail npm run dev:tunnel` (`vite.tunnel.config.ts`: listen di container, origin/HMR `localhost:<VITE_PORT>`).
3. **Perintah untuk laptop** (port app lokal boleh diganti, port Vite tidak; MinIO `9000` opsional untuk foto/dokumen):
   ```bash
   ssh -N -L 8082:127.0.0.1:<APP_PORT> -L <VITE_PORT>:127.0.0.1:<VITE_PORT> -L 9000:127.0.0.1:9000 <user>@<host>
   # buka http://localhost:8082 ; tanpa Vite dev: hapus -L <VITE_PORT>...
   ```
4. **Verifikasi sebelum menjawab:** `curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:<VITE_PORT>/@vite/client` → `200` (bila Vite dev aktif), dan HTML app (`curl -s http://127.0.0.1:<APP_PORT>/`) merujuk `http://localhost:<VITE_PORT>/…` atau `/build/…`.
5. **Hentikan Vite dev sebelum E2E/screenshot** (`./vendor/bin/sail exec laravel.test pkill -f vite`, `public/hot` ikut terhapus) supaya aset sama dengan CI (build).
6. Jangan menulis alamat/IP server sewaan atau privat ke repo, PR, atau issue. Pakai placeholder `<user>@<host>`.

Guard menolak push dari branch tanpa pola `<type>/issue-N-slug`, issue belum `status:claimed`, atau bukan di-assign ke akun `gh`. Ini pelengkap koordinasi di https://github.com/gmedia/erp/issues.

## Commit Prefixes

| Prefix | When |
|--------|------|
| `feat:` | New feature or behavior |
| `fix:` | Bug fix |
| `refactor:` | Code restructure, no behavior change |
| `test:` | Test additions or fixes |
| `docs:` | Documentation only |
| `chore:` | Build, CI, dependencies |

## MR Handoff Template

```
## What was done
- [brief bullet list of changes]

## Files changed
- `path/to/file` — [what and why]

## Verification
- [ ] sail test --group {slug}
- [ ] sail bin duster fix
- [ ] npm run types
- [ ] CI passing (gh pr checks)

## Next steps
- [optional follow-up]
```

## Anti-Patterns

- ❌ Working directly on `main`
- ❌ Polling CI or waiting for pipelines
- ❌ Multiple unrelated changes in one MR
- ❌ Empty MR descriptions
- ❌ Force-push or rebase shared branches
- ❌ Using raw `git` directly — always use `rtk git`
- ❌ Unbounded fan-out beyond host config limits — see **Tool & Process Concurrency**

## Agent Tooling (OpenCode & Claude CLI — tanpa MCP)

Tool agent yang didukung: **OpenCode** dan **Claude CLI**. Keduanya membaca file yang sama:

| Apa | Lokasi | Dipakai oleh |
|-----|--------|--------------|
| Aturan | `AGENTS.md` (root + `app/`, `app/Actions/`, `app/Http/`, `app/Services/Assistant/`, `database/`, `routes/`, `tests/`, `tests/e2e/`, `resources/js/`, `resources/js/components/`, `scripts/`, `.github/`) | OpenCode & Claude (native) |
| Skills | `.claude/skills/<name>/SKILL.md` (+ `resources/`, `scripts/`) | Claude (native), OpenCode via `opencode.json` (`skills.paths`) |
| Commands | `.claude/commands/<name>.md` → `/<name>` | Claude (native), OpenCode via `opencode.json` |
| Subagent | `.claude/agents/<name>.md` | Claude (native), OpenCode via `opencode.json` |
| Config OpenCode | `opencode.json` (gitignored) — generate: `bash scripts/sync-opencode.sh` | OpenCode |

- Ubah aturan/skill/command **hanya** di lokasi di atas, lalu jalankan `bash scripts/sync-opencode.sh` bila menambah/menghapus command atau agent.
- **MCP server tidak dipakai.** Gunakan padanan CLI:

| Kebutuhan | Command |
|-----------|---------|
| Schema DB | `./vendor/bin/sail artisan db:show` (ringkas) → `./vendor/bin/sail artisan db:table {table}` |
| Daftar route | `./vendor/bin/sail artisan route:list --path=api/{slug}` |
| Uji query/logic | `./vendor/bin/sail artisan tinker --execute='...'` |
| Log aplikasi | `tail -n 50 storage/logs/laravel.log` |
| Docs Laravel/package | Source versi terpasang di `vendor/` / `node_modules/`, lalu docs resmi versi terkait |
| Blast radius / pemakai symbol | `rg -n '{Symbol}' app routes resources/js tests database config` (cek juga string route, query key, nama file) |
| Validasi refactor | `./vendor/bin/sail bin phpstan analyze`, `npm run types`, `./vendor/bin/sail test --group {slug}` |
| Komponen UI Shadcn | `resources/js/components/ui/`; tambah baru: `npx shadcn@latest add {name}` |
| Quality gate | SonarCloud Web API via `curl` (lihat **Quality Gate**) |

- **Token efficiency:** mulai dari data ringkas (`db:show`, `rg -l`, `head`), baru baca detail yang relevan; potong output panjang dengan `head`/`tail -n`/`jq`.
- **Security:** jangan hardcode API key/token/secret di file repo; pakai `.env` / environment variable.

## Quality Gate

- Data quality gate diambil dari **SonarCloud Web API** (publik, tanpa token) via `curl`, atau dari check SonarCloud di PR (`gh pr checks <id>`).
- **Alur standar** (`S=https://sonarcloud.io/api`, `K=gmedia_erp`; tambahkan `&pullRequest=<id>` untuk analisis PR):
  1. Status quality gate: `curl -s "$S/qualitygates/project_status?projectKey=$K" | jq '.projectStatus.status'`
  2. Jika failed → metrik inti: `curl -s "$S/measures/component?component=$K&metricKeys=duplicated_lines,duplicated_blocks,duplicated_lines_density,ncloc,coverage,bugs,vulnerabilities,code_smells" | jq -c '.component.measures'`
  3. Tentukan prioritas berdasarkan metrik yang paling kritis.
  4. Duplikasi: `curl -s "$S/measures/component_tree?component=$K&metricKeys=duplicated_lines&qualifiers=FIL&s=metric&metricSort=duplicated_lines&asc=false&ps=20"` → detail per file: `curl -s "$S/duplications/show?key=$K:<path>"`.
  5. Coverage: `curl -s "$S/measures/component_tree?component=$K&metricKeys=coverage&qualifiers=FIL&s=metric&metricSort=coverage&asc=true&ps=20"` → tambah test.
  6. Issues: `curl -s "$S/issues/search?componentKeys=$K&impactSeverities=HIGH,BLOCKER&resolved=false&ps=50"` → fix critical issues.
- **JANGAN** berspekulasi tentang status quality gate tanpa data dari SonarCloud API / check PR.

### Sonar Refactor Protocol (Duplication)

Untuk refactor berbasis SonarCloud dengan target menurunkan duplikasi dan menjaga konsistensi style antar modul (command `/refactor-sonar`):

1. **Baseline WAJIB** — quality gate + `duplicated_lines`, `duplicated_blocks`, `duplicated_lines_density`, `ncloc`, `coverage`. Mulai dari ringkasan; detail file/cluster hanya untuk prioritas tertinggi.
2. **Eksekusi semi-besar terkontrol** — 4–8 file per wave dengan pola yang sama; utamakan extraction shared concern/trait/helper untuk pola berulang lintas modul setara.
3. **Guard konsistensi antar modul** — terapkan pola yang sama ke sibling module setara pada wave yang sama; pertahankan API contract (route, payload, response keys, query params). Untuk rename/move/split/merge atau extraction lintas file, petakan semua pemakai via `rg` sebelum patch pertama. Jika dipicu API package/framework, cek source versi terpasang di `vendor/`/`node_modules/`.
4. **Verifikasi & tracking** — test terfokus modul terdampak via Sail; update `docs/refactor-sonar-progress.md` tiap wave (baseline/delta, ringkasan, evidence test, snapshot Sonar).
5. **Anomali metrik** — jika `coverage`/metrik lain anomali (mis. `0.0`) namun test lokal lulus, catat sebagai anomali pipeline di progress doc dan verifikasi ulang pada snapshot berikutnya.

## Session Handoff & Continuity (Lintas Server)

- User menjalankan banyak server (tmux + OpenCode/Claude CLI) pada workspace yang sama. Continuity dijaga via **GitHub Issues** `gmedia/erp` (label `status:*`, komentar `<!-- claim -->` / `<!-- checkpoint -->`), bukan `task.md`.
- Mulai sesi: ikuti **Session Start Checklist**; jika belum ada klaim, jalankan `/claim-issue`; baca `<!-- checkpoint -->` terakhir di `gh issue view N --comments`; verifikasi baseline `rtk git rev-parse HEAD` + `rtk git status --short`.
- Sebelum menutup sesi (atau setelah wave signifikan), jalankan `/checkpoint-progress` dan tulis komentar issue berisi: `Last updated`, `Current milestone`, `What changed in this session`, `Validated commands and outcomes`, `Open risks/blockers`, `Recommended next step`, plus hash commit terbaru.
- Command handoff: `/claim-issue`, `/continue-progress`, `/checkpoint-progress`, `/finish-claimed-issue`.
- Simpan ringkasan terstruktur, bukan log mentah panjang. Bahasa checkpoint: English ringkas atau Bahasa Indonesia.
- Peran dokumen: GitHub Issues = status aktif; `task.md`, `task.changelog.md`, `task.handoff-archive.md` = arsip (deprecated).

## On-Premise / Multi-Perusahaan — DILARANG hardcode brand

ERP ini dipasang di banyak perusahaan berbeda (on premise). Kode, UI, dan dokumentasi produk harus netral terhadap organisasi mana pun.

1. **Jangan hardcode nama brand, nama perusahaan, domain, tenant, logo, atau warna korporat** di kode, view/UI, migrasi, seeder, factory, config, test, atau dokumen generik.
   - ❌ `'gmedia'`, `'gmedia.co.id'`, `'Gmedia ERP'`, email `@gmedia.*`, tenant ID tertentu, aset logo bermerek.
   - ✅ Ambil dari data: `Setting::get('company_name')`, `Setting::get('company_logo_path')` (pola di `AuthController::resolveSharedSettings()`), `config('app.name')`, atau `.env`.
   - ✅ Contoh di dokumen/test pakai placeholder netral: `example.com`, `perusahaan.contoh`, `tenant-contoh`.
2. **Default di `.env.example`, seeder, dan config harus generik** (`APP_NAME=ERP`, placeholder domain).
3. **Sebelum commit**, periksa file yang diubah untuk string brand yang tidak disengaja; ganti dengan `Setting`/config/env.
4. **Perilaku produk tidak boleh bergantung pada identitas organisasi tertentu** — pakai flag/konfigurasi (mis. allowlist domain dari `settings`).

**Pengecualian** (bukan branding produk): identifier infrastruktur repo — org GitHub `gmedia/erp`, project key SonarCloud `gmedia_erp`, remote git, URL issue tracker, nama CI image, path filesistem bersejarah — dan file arsip/jurnal lama. Tag runner di `.gitlab-ci.yml` termasuk identifier infrastruktur dan sengaja tidak diubah.

---

# PROJECT KNOWLEDGE BASE

**Generated:** 2026-12-22 (counts refreshed for baseline `v3.10.1`, 2027-01-02)
**Commit:** `main @ ac47f6404` (counts: see `docs/database/IMPLEMENTATION_STATUS.md`)
**Branch:** main

## OVERVIEW

ERP system — Laravel 12 JSON API backend + React 19 full SPA frontend. Manages finance, assets, inventory, purchasing, approvals, and pipelines across 60+ modules.

## STRUCTURE

```
erp/
├── app/                # Backend: Actions, Domain, DTOs, Exports, Http, Models, Services
├── resources/js/       # Frontend SPA: React + TypeScript + Shadcn UI + TanStack Query
├── routes/api/         # 162 modular route files (auto-loaded by sorted glob in routes/api.php; public/special files explicitly required)
├── database/           # Migrations (398), Factories (183), Seeders (140)
├── tests/              # Pest (Feature/Unit) + Playwright E2E (CI auto-discovers dirs; see .github/ci/e2e-excluded.txt)
├── docs/               # Design docs, module registry, 97 user guides
├── .claude/            # Agent skills, commands, subagents (OpenCode + Claude CLI)
├── .github/            # CI workflows, issue templates
├── .gitlab/            # GitLab CI deploy include (.gitlab-ci.yml)
├── scripts/            # CI selection/attestation, on-prem install/upgrade, E2E runners, guard checks
├── docker/             # 8.4/ dev+CI image, dist/ release image, compose/ on-prem + Octane HA, ci/ tmpfs
├── android/            # Capacitor shell; regenerated for every company build
├── lang/               # Root {en,id}.json + per-module {en,id}/<module>.json
└── task.md             # Deprecated handoff (active status: gmedia/erp/issues)
```

## WHERE TO LOOK

| Task | Location | Notes |
|------|----------|-------|
| Add new module (backend) | `app/Actions/{Module}/`, `app/Http/Controllers/`, `routes/api/` | Follow `docs/development-patterns.md` |
| Add new module (frontend) | `resources/js/pages/{slug}/`, `resources/js/components/{slug}/` | Use `createEntityCrudPage` pattern; ikuti `docs/ui-design-rules.md` |
| Register route (frontend) | `resources/js/route-modules/modules/{slug}.tsx` | Drop-in, auto-discovered; existing routes stay in `resources/js/app-routes.tsx` |
| Register route (backend) | `routes/api/{module-slug}.php` | Auto-loaded by sorted glob in `routes/api.php` (only public/special files need explicit require) |
| Add export | `app/Exports/` | Declarative `columns()` pattern |
| Add report | `app/Actions/Reports/`, `resources/js/pages/reports/` | `ReportDataTablePage` shell |
| Shared UI components | `resources/js/components/common/`, `resources/js/components/ui/` | Shadcn + custom |
| Shared backend traits | `app/Actions/Concerns/`, `app/Exports/Concerns/`, `app/Http/Controllers/Concerns/` | `InteractsWithIndexRequest`, `InteractsWithExportFilters`, `LoadsResourceRelations` |
| Entity configs | `resources/js/utils/entity-configs/{slug}.ts` | Simple vs Complex config (builders in `shared.ts`); no registry file |
| Form schemas | `resources/js/utils/schemas.ts` (or per-module) | Zod validation |
| Type definitions | `resources/js/types/` | Shared & per-module TypeScript types |
| Hooks | `resources/js/hooks/` | `useEntityForm`, `useCrudQuery`, `useCrudMutations`, … |
| User guide content | `docs/user-guide-*.md` | 97 guides served via `/api/user-guide` |
| User guide page | `resources/js/pages/user-guide/index.tsx` | Renders markdown from API |
| Module metadata | `docs/module-registry.md` | Full E2E + Pest registry |
| Dev patterns | `docs/development-patterns.md` | Canonical implementation guide |
| UI design rules | `docs/ui-design-rules.md` | Aturan pembuatan + review/koreksi UI konsisten antar modul |
| Migrations/factories/seeders | `database/` | 398 / 183 / 140 — see `database/AGENTS.md` |
| Add menu / permission | `database/seeders/menus/{slug}.php`, `database/seeders/permissions/{slug}.php` | Drop-ins; a permission also needs a migration |
| Company / branch scoping | `app/Http/Controllers/Concerns/`, `app/Support/Company/CompanyQueryScope.php` | Explicit, no global scopes — see `app/Http/AGENTS.md` |
| API error codes | `app/Exceptions/ApiErrorException.php`, `docs/api-error-codes.md` | Every literal code must be documented and translated (guard test) |
| CI, release, on-prem scripts | `scripts/` | See `scripts/AGENTS.md` |
| Backend route files | `routes/api/` | 162 files — see `routes/AGENTS.md` |
| CI pipelines | `.github/workflows/`, `.gitlab/ci/` | Pest + Playwright + deploy |
| Mobile build & APK | `docs/mobile-multi-company-build.md` | Build per perusahaan, distribusi APK privat |
| Session handoff | `gmedia/erp/issues` | Active claim + checkpoint (`task.md` deprecated) |
| Skills/templates | `.claude/skills/` | Scaffolding for new features |
| Agent commands | `.claude/commands/` | `/claim-issue`, `/create-feature`, `/refactor-sonar`, … |
| Subagents | `.claude/agents/` | `refactor-safe` |

## CODE MAP

Refs = production files importing the symbol, tests excluded (measured with rg; no LSP server installed). High counts = central abstractions — change these carefully.

| Symbol | Type | Location | Refs | Role |
|--------|------|----------|------|------|
| `useTranslation` | hook | `resources/js/contexts/i18n-context.tsx` | 625 | All UI text |
| `ApiErrorException` | exception | `app/Exceptions/ApiErrorException.php` | 341 | Stable `error_code` + translated message |
| `@/lib/axios` | HTTP client | `resources/js/lib/axios.ts` | 254 | Adds token, `X-Company-Id`, `X-Locale` |
| `HasPublicUlid` | model trait | `app/Models/Concerns/HasPublicUlid.php` | 215 | ULID route key |
| `AuthorizedFormRequest` | request base | `app/Http/Requests/AuthorizedFormRequest.php` | 199 | Default FormRequest parent |
| `usePermissions` | hook | `resources/js/hooks/usePermissions.ts` | 172 | UI permission checks |
| `ResolvesCompanyScope` | controller trait | `app/Http/Controllers/Concerns/ResolvesCompanyScope.php` | 135 | Active company + cross-company guard |
| `CompanyQueryScope` | query helper | `app/Support/Company/CompanyQueryScope.php` | 116 | Company filter on queries |
| `TransactionRetrier` | DB helper | `app/Support/Database/TransactionRetrier.php` | 101 | Transaction with bounded retry |
| `ResolvesBranchScope` | trait | `app/Http/Controllers/Concerns/ResolvesBranchScope.php` | 101 | Branch visibility policy |
| `EntityForm` | React component | `resources/js/components/common/EntityForm.tsx` | 101 | Form shell, paired with `useEntityForm` |
| `CreateJournalEntryAction` | action | `app/Actions/JournalEntries/CreateJournalEntryAction.php` | 60 | Creates journals with account and period checks |
| `createEntityCrudPage` | factory fn | `resources/js/components/common/EntityCrudPage.tsx` | 50 | Builds CRUD pages |
| `BaseFilterService` | trait | `app/Domain/Concerns/BaseFilterService.php` | 49 | Search, sort, filter helpers |
| `StockPostingService` | service | `app/Services/StockPostingService.php` | 32 | Stock ledger postings |
| `ReportDataTablePage` | React component | `resources/js/components/common/ReportDataTablePage.tsx` | 26 | Report page shell |

## CONVENTIONS

- **NO Inertia.js** — pure API + SPA. Never import `@inertiajs/react`.
- **Sanctum Bearer Token** — stateless auth, not session/cookies.
- **`routes/web.php`** — catch-all SPA only. NEVER add routes here.
- **Sail required** — all runtime commands via `./vendor/bin/sail <cmd>`.
- **`docker exec` wajib `-u sail`** - setiap `docker exec` (mis. `sg docker -c "docker exec -u sail -w /var/www/html <container> ..."`) harus memakai `-u sail` agar `storage/` dan `.phpunit.cache/` tetap milik pengguna `sail`, bukan `root:root`.
- **Terjemahan per modul (Issue #1364)** — key baru milik modul ditaruh di `lang/{en,id}/<module>.json` (flat dotted, mis. `pos.terminal_name`), **bukan** di root `lang/{en,id}.json`. Root hanya untuk key generik, sentence key, dan grup bersarang. Setiap key wajib ada di en dan id; satu key tidak boleh ada di dua berkas. APK yang terpasang mengambil terjemahan dari server, jadi jangan menghapus kunci yang sudah pernah dirilis (dijaga `ModularTranslationFilesTest`). Akses lewat `__()`; tes yang butuh seluruh peta pakai `translationsAll($locale)` (`tests/Support/Translations.php`), bukan `json_decode` root.
- **Import hygiene** — always `use` at top, never FQCN with `\` in body.
- **Duster fix** — run it on the PHP files you changed, never on the whole repo (see **Verifikasi & Lingkup Sebelum Push**).
- **Module naming** — kebab-case for routes/slugs, PascalCase for classes.
- **Form prop** — always `entity` (never module-specific name).
- **Test groups** — `->group('{module-slug}')` kebab-case, single group only.
- **react-helmet-async** — aliased to local shim (`resources/js/lib/`), never re-add upstream dep.
- **Routing** — backend: new file `routes/api/{module-slug}.php` (auto-loaded by sorted glob in `routes/api.php`; only public/special files require explicit `require`); frontend: drop-in `resources/js/route-modules/modules/{slug}.tsx` exporting `routes` with `lazy()` pages (see its `README.md`).
- **Tenant scoping** — company and branch limits are never automatic: no Eloquent global scope adds them. New controllers use `ResolvesCompanyScope`, queries go through `CompanyQueryScope`; branch rules live in `app/Http/AGENTS.md`.
- **UI consistency** — read `docs/ui-design-rules.md` before creating/reviewing UI (page shell, toolbar, table, status colors, form, modal).
- **Theme colors** — no raw Tailwind palette classes (`text-red-500`, `bg-emerald-100`) in `resources/js`; use tokens (`text-success`, `bg-warning-soft`, `text-destructive-foreground`). `npm run check:raw-colors` runs in CI; exceptions only via its allowlist.
- **Empty wrapper body** — multiline with comment, e.g. `class ExportBranchRequest extends SimpleCrudExportRequest { // Intentionally empty. Behavior is inherited from the base class. }` (duster would otherwise collapse it to one line).

## ANTI-PATTERNS (THIS PROJECT)

- ❌ `Inertia::render()`, `@inertiajs/react` imports
- ❌ `actingAs($user)` in tests → use `Sanctum::actingAs($user)`
- ❌ `assertInertia()` → use `assertJson()`, `assertJsonStructure()`
- ❌ Routes in `routes/web.php`
- ❌ FQCN with leading `\` in PHP body code
- ❌ Empty class bodies without intent comment
- ❌ Redundant `'created_at' => 'datetime'` casts in models
- ❌ Running PHP/Artisan commands without `sail` prefix

## ARCHITECTURE PATTERNS

| Pattern | Backend | Frontend |
|---------|---------|----------|
| Simple CRUD | `SimpleCrud*` base classes | `createSimpleEntityConfig()` |
| Complex CRUD | Custom Request/Resource/Export | `createComplexEntityConfig()` + sibling files |
| Reports | `AbstractReportIndexExport` + Action | `ReportDataTablePage` |
| Transactions | `StoresItemsInTransaction` trait | `ItemFormDialog` + nested form |
| Exports | `columns()` declarative + `InteractsWithExportFilters` | Export button in toolbar |
| Pipelines | `Pipeline` + `PipelineState` + `PipelineTransition` + `PipelineEntityState` | `components/pipeline/EntityStateActions` |
| Approvals | `ApprovalFlow` + `ApprovalFlowStep` + `ApprovalRequest` | `pages/my-approvals/` + `components/approvals/` |

## NEW MODULE CHECKLIST

One drop-in file per concern; avoid editing the large shared files. The last column is what fails when a step is missed.

| Step | Path | Caught by |
|------|------|-----------|
| API routes | `routes/api/{slug}.php`; non-GET routes need `permission:` | `NonGetRoutePermissionScanTest` |
| Permission | `database/seeders/permissions/{slug}.php` **and** a migration `add_{slug}_permissions` | `RoutePermissionCatalogTest` (checks after `migrate` alone) |
| Menu + icon | `database/seeders/menus/{slug}.php`, `resources/js/lib/icon-map.ts`, menu label in both locales | `check:menu-icons`, `MenuTranslationsParityTest` |
| Page route | `resources/js/route-modules/modules/{slug}.tsx` | — |
| Translations | `lang/{en,id}/<module>.json` | `ModularTranslationFilesTest` |
| User guide | `docs/user-guide-{slug}.md` + entry in `resources/js/lib/page-help-map.ts` | `UserGuideControllerTest`; small PRs skip it, so run `sail test --group user-guide` |
| Tests | `tests/Feature/{Module}/`, `tests/e2e/{slug}/` (CI finds new E2E directories itself) | — |
| Registry | `docs/module-registry.md` | manual |

## COMMANDS

```bash
# Development
composer dev                          # Server + queue + pail + vite (concurrent)
sail npm run dev                      # Vite only

# Testing
sail test --group {module-slug}       # Pest by module
sail test                             # All Pest tests
npm run test:e2e                      # All Playwright E2E
npx playwright test tests/e2e/{slug}/ # E2E by module

# Quality
sail bin phpstan analyze              # Static analysis
sail bin duster fix <changed files>   # Code style (TLint + Pint + CS Fixer)
sail npm run lint                     # ESLint
sail npm run lint:check               # ESLint, no writes
sail npm run format                   # Prettier
sail npm run format:check             # Prettier, no writes
npm run types                         # TypeScript check

# Guards (CI runs all of these except preflight)
npm run check:menu-icons              # also: raw-colors, formatters, backend-lang-keys, filter-labels, data-migration-wording
bash scripts/check-date-schemas.sh    # blocks z.date() in form schemas
bash scripts/ci/preflight.sh          # read-only pre-push bundle; run it by hand
npm run test:frontend-unit            # node --test over tests/frontend-unit/*.test.mjs

# Utilities
sail artisan ide-helper:generate      # Facade autocomplete
sail artisan ide-helper:models -RW    # Model PHPDoc
```

## NOTES

- **Large codebase** — lihat `docs/database/IMPLEMENTATION_STATUS.md` untuk baseline `v3.10.1` (`main @ 3a9756217`).
- **291 models** (+ `13` trait di `app/Models/Concerns/`), **398 migrations**, **183 factories**, **140 seeders**, **208 menu entries** (`MenuSeeder.php` + drop-in `database/seeders/menus/*.php`, termasuk child), **640 permissions**, **26 AI tools**, **1.301 berkas test Pest** (`10` shard), **E2E specs** (cakupan direktori aktif ditemukan otomatis oleh CI; pengecualian di `.github/ci/e2e-excluded.txt`; `7` shard time-balanced — jumlah direktori/spec tidak ditulis tetap di dokumen ini), **231 React pages**, **97 user guides**.
- **Merge gate** — the only required check is `Test suite via Sail`; what feeds it: `.github/AGENTS.md`.
- **Playwright wipes data** — every web run, even a single spec, executes `migrate:fresh` + seed on the app database (`tests/e2e/global-setup.ts`). Never run it against a live demo or production.
- **Migration filenames run ahead of the calendar** — rename what `make:migration` generates so it sorts last; see `database/AGENTS.md`.
- **Mobile** — `scripts/build-company-mobile.sh` builds committed `HEAD` and regenerates `android/`, so uncommitted changes and hand edits there may not ship. New public assets must be listed in `scripts/copy-mobile-public.mjs`.
- **Client state** — TanStack Query plus the contexts in `resources/js/contexts/`; no Zustand or other store.
- **Octane** (Swoole) in production — no static per-request state. **Scramble** documents `external/v1` only. **Sentry** and **SonarCloud** are integrated.
