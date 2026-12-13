# Tiered CI gates (issue #827)

Gate PR memilih pekerjaan Pest dan E2E dari perubahan yang di-merge. `full_pest`
dan `full_e2e` dari `scripts/ci/affected-tests.php` tetap menjadi sumber kebenaran
untuk modul. `tier` hanya merangkum hasil mapper.

## Tier → job

| Tier | Kondisi (mapper) | Pest | E2E blocking | Job karantina |
|------|------------------|------|--------------|---------------|
| `docs` | tidak ada Pest group dan tidak ada direktori E2E yang terdampak | dilewati | dilewati (`e2e_mode=none`) | tetap berjalan (non-blocking) |
| `module` | hanya Pest group dan direktori E2E terdampak | group terdampak (`pest_mode=affected`) | hanya direktori terdampak (`selective`) | tetap berjalan (non-blocking) |
| `core` | `full_pest` atau `full_e2e`, atau kode berubah tanpa direktori E2E yang bisa dipetakan | penuh (`pest_mode=full`) | penuh (`full`) | tetap berjalan (non-blocking) |

Job karantina tidak bergantung pada tier: selalu memeriksa daftar karantina dan
hanya menjalankan entri yang masih ada di disk. Hasilnya tidak menahan merge.

Aturan eskalasi (konservatif):
- Mode selektif tanpa direktori E2E yang terpetakan → `core`.
- Mapper lama tanpa field `tier` → `core`.
- `full_e2e=true` selalu berarti E2E penuh.

Check agregat `Test suite via Sail` tetap dipertahankan untuk branch protection.

## Merge coverage (`pest-sonar`, issue #830)

Job `pest-sonar` (nama check `Pest & Sonar via Sail`) menggabungkan
`coverage-shard-*.cov` menjadi `coverage.xml` lewat `scripts/ci/merge-pest-coverage.php`.
Checkout memakai head branch PR. Skrip yang belum ada di head (PR dibuat sebelum
skrip masuk `main`) diambil dari `origin/<base_ref>` (default `main`); bila fetch
atau pengambilan gagal, step gagal dengan pesan `::error::`. Tidak ada `|| true`.

### Cache PHPStan & CPD Sonar (issue #1365)

- **Cache hasil PHPStan.** Step `Cache Pint and PHPStan results` (job `quality`) menyimpan
  direktori temp PHPStan (`/tmp/phpstan`, `/tmp/<hex>`) lewat `actions/cache`. Kunci memakai
  `hashFiles('composer.lock','phpstan.neon','pint.json')` dengan `restore-keys` prefix yang sama,
  sehingga cache hasil lama tetap dipakai saat dependensi/aturan berubah sebagian. Invalidasi per
  berkas mengikuti mekanisme result cache PHPStan itu sendiri (bukan diatur oleh kunci ini); perilaku
  ini diverifikasi lewat log CI, bukan dengan menjalankan PHPStan lokal.
  Konfigurasi tidak diubah ke `tmpDir` repo-local karena step save/restore sudah menyalin direktori
  default; memindah `tmpDir` akan membuat cache tidak pernah cocok.
- **Bukti cache hit.** Di log job `quality`, step `Cache Pint and PHPStan results` menampilkan
  `Cache restored from key: ...` pada run kedua untuk SHA dengan `composer.lock`/`phpstan.neon` yang sama.
  Step `Load lint caches into Sail` juga mencetak isi `lint-cache` (`ls -la`).
- **CPD Sonar (`sonar.cpd.exclusions`).** Copy-paste detection dikecualikan untuk `tests/**`,
  `database/seeders/**`, `database/factories/**`, `docs/**`, dan `app/Models/**` (hasil generate
  ide-helper). Duplikasi fixture dan data demo disengaja dan tidak mencerminkan duplikasi produksi.
  Nilai didefinisikan di `.sonarcloud.properties` dan diteruskan juga sebagai argumen `-D` di job
  `pest-sonar`; keduanya harus memuat daftar yang sama agar tidak saling menimpa.

## Karantina E2E per-spec

- Berkas: `.github/ci/e2e-quarantine.txt`, satu path spec relatif per baris,
  diikuti `# issue N` (issue terbuka yang melacak perbaikan).
- Gate (`e2e`) membuang spec karantina dari daftar yang dijalankan. Filter berupa
  daftar file eksplisit (`scripts/ci/e2e-select.sh`), tanpa `--grep`.
- Job `quarantine` (non-blocking, `continue-on-error: true`) menjalankan entri yang
  masih ada di disk.
- Job `quarantine_guard` gagal bila entri tidak punya `# issue N` atau issue tertutup
  (`scripts/ci/check-e2e-quarantine.sh`).
- Sumber aturan guard (#844): pada `pull_request`, berkas karantina dibaca dari
  **merge base** (`git merge-base origin/<base_ref> <head_sha>`, lalu `git show
  <base>:.github/ci/e2e-quarantine.txt`), bukan dari isi branch. Branch lama yang
  belum memuat perbaikan karantina tidak lagi gagal sendiri dan tidak memaksa merge
  `main` berulang. Pada `push`/`schedule`, berkas diambil dari commit itu sendiri.
- Path spec diperiksa keberadaannya di HEAD. Spec yang hilang di HEAD hanya
  `::notice::` (info), bukan kegagalan. Entri dengan issue tertutup tetap gagal.
- Checkout job guard memakai `fetch-depth: 0` agar merge base tersedia. Logika guard
  hanya ada di `scripts/ci/check-e2e-quarantine.sh`; workflow meneruskan
  `GITHUB_EVENT_NAME`, `QUARANTINE_BASE_REF`, dan `QUARANTINE_HEAD_SHA`.
- `.github/ci/e2e-excluded.txt` tetap mengecualikan direktori per direktori
  (mis. `visual-audit`). Tidak ada perubahan pada daftar itu.

Menambah entri: tambahkan path spec dan `# issue N` (issue terbuka).
Menghapus entri: setelah spec stabil atau dihapus dari repo.

## Verifikasi mapper

```bash
php scripts/ci/affected-tests.php --self-test
printf 'docs/x.md\n' | php scripts/ci/affected-tests.php        # tier=docs
printf 'app/Actions/Accounts/CreateAccount.php\n' | php scripts/ci/affected-tests.php   # tier=module
printf 'app/Support/Foo.php\n' | php scripts/ci/affected-tests.php                        # tier=core
bash scripts/ci/e2e-select.sh --mode full | wc -l
bash scripts/ci/e2e-select.sh --mode quarantine
```

## Direktori `misc`

`misc` TIDAK dikecualikan dari gate. `.github/ci/e2e-excluded.txt` hanya memuat
`visual-audit`, dan CI membacanya langsung, jadi 36 spec di `tests/e2e/misc/` ikut
berjalan seperti di `main`. Konstanta fallback di `affected-tests.php` sudah
disinkronkan ke berkas itu (hanya `visual-audit`). Karantina per-spec
(`misc/mobile-card-list.spec.ts`) tetap mengeluarkan satu spec tersebut dari gate
dan hanya dijalankan job karantina non-blocking.

## Nightly

`.github/workflows/nightly.yml` berjalan setiap hari 18:00 UTC (dan `workflow_dispatch`),
TIDAK memblokir PR:

- `pest`: Pest penuh, 6 shard (`sail test --shard=N/6`).
- `e2e`: Playwright penuh, 6 shard, daftar dari `e2e-select.sh --mode full`
  (direktori excluded dibuang, spec karantina dibuang).
- `quarantine`: spec karantina, `continue-on-error: true`.

`tests.yml` tidak diubah oleh nightly. Setup Sail di nightly menyalin langkah gate.

## Octane mingguan (multi-node)

`.github/workflows/e2e-octane.yml` berjalan setiap Minggu 19:00 UTC (dan `workflow_dispatch`),
TIDAK memblokir PR dan TIDAK masuk required checks. Memakai topologi HA
(`SAIL_FILES=docker-compose.yml:docker/compose/docker-compose.octane-ha.yml`): dua node
Octane di belakang LB Nginx round-robin, berbagi MariaDB/Valkey/MinIO. 6 shard Playwright,
1 worker per shard, `--retries=1`. Detail topologi dan batasannya: `docs/ops/ha-blueprint.md` §6.5.
