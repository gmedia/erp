# Evaluasi Affected Tests (shadow) — Langkah 1 (#711)

Tanggal evaluasi: 2026-11-30. Rentang data: 2026-11-16 s/d 2026-11-30 (14 hari).
Branch: `chore/issue-711-affected-tests-eval`. Tidak ada perubahan pada job pemblokir
`tests.yml`; hanya mapper `scripts/ci/affected-tests.php` dan dokumen ini.

## Tujuan

Mengukur seberapa baik job bayangan "Affected tests (shadow)" menangkap kegagalan test
nyata pada PR, lalu memperbaiki pola mapper yang terlewat. Langkah 2 **sudah aktif untuk
Pest saja** pada PR (lihat bagian "Langkah 2 aktif"); E2E tetap penuh 6 shard × 1 worker.

## Langkah 2 aktif — Pest terdampak di PR

Keputusan pemilik (2026-11-30): pada `pull_request`, Pest hanya menjalankan grup
terdampak dari mapper. E2E tetap penuh (6 shard × 1 worker). Pada `push` ke
`develop`/`main` dan `workflow_dispatch`, Pest tetap penuh.

Job `changes` menghitung `pest_mode`:

| Nilai | Kapan | Perilaku job `Pest & Sonar via Sail` |
|---|---|---|
| `full` | event bukan `pull_request`; step affected gagal/kosong; `full_pest=true`; atau PR berlabel `ci:full-pest` | `./vendor/bin/sail test --colors=always --coverage-clover=coverage.xml` (perilaku lama) |
| `affected` | `full_pest=false` dan `pest_groups` tidak kosong | `./vendor/bin/sail test --group=<g1> --group=<g2> …` |
| `none` | `full_pest=false` dan `pest_groups` kosong | Langkah test dilewati; job tetap sukses dan alasannya dicatat di step summary |

- Nama job `Pest & Sonar via Sail` **tidak berubah** karena dipakai sebagai status check wajib.
- Jika step `changes` gagal atau outputnya kosong, `pest_mode` default `full` sehingga
  suite penuh selalu menjadi fallback (tidak pernah silent skip).
- **Memaksa Pest penuh pada PR:** tambahkan label `ci:full-pest` ke PR (mis. perubahan
  komponen bersama yang tidak terpetakan, atau saat ragu). Label ini hanya memaksa Pest;
  E2E tetap mengikuti aturan penuh.
- Job bayangan `affected-pest-preview` dihapus karena sekarang redundan: job
  `Pest & Sonar via Sail` sudah menjalankan grup terdampak secara blocking.
- E2E, jumlah shard/worker, dan job lain tidak berubah.

### Risiko coverage Sonar

`sonar.coverage.exclusions` tidak diubah. Pada `pest_mode=affected`, `coverage.xml` hanya
mencakup grup yang dijalankan; pada `none`, `coverage.xml` tidak dibuat. Sonar tetap
dijalankan dengan coverage yang tersedia, sehingga **quality gate new-code coverage bisa
tampak lebih rendah dari sebenarnya**. Mitigasi:

1. `affected` hanya terjadi untuk perubahan yang terpetakan ke modul; test modul itu
   biasanya tetap meng-cover kode baru.
2. `none` hanya terjadi bila tidak ada grup Pest terdampak (umumnya perubahan frontend
   atau dokumentasi); sumber coverage Sonar hanya `app/`, jadi tidak ada kode PHP baru
   yang dinilai.
3. Bila pada PR nyata gate tetap salah gagal karena coverage parsial, keputusan yang
   dipilih: **Sonar hanya analisis tanpa gate coverage pada PR affected** — host menilai
   hasilnya sebelum opsi itu diterapkan.

### Verifikasi

- `php scripts/ci/affected-tests.php --self-test` (mapper tidak berubah).
- `actionlint .github/workflows/tests.yml` bila tersedia.
- PR yang mengubah workflow ini sendiri akan dipaksa `full` oleh mapper; mode `affected`
  diverifikasi host pada PR berikutnya yang menyentuh satu modul.

## Metode

1. Ambil seluruh run workflow `CI` dengan event `pull_request` pada 14 hari terakhir
   (`gh run list`, dua jendela waktu agar batas 1.000 run tidak memotong data).
2. Untuk setiap run `conclusion=failure`, ambil job yang gagal dan unduh log job test
   (`Pest & Sonar via Sail`, `Playwright E2E via Sail`).
3. Ekstrak test gagal dari log:
   - E2E: baris `N) tests/e2e/<dir>/<spec>.ts:<line>:<col> › ...`.
   - Pest: blok `FAILED` lalu baris `at tests/Feature|Unit/...php:<line>`.
   - Path yang hanya muncul di warning/PASS (mis. `use statement ... has no effect`)
     tidak dihitung; ini menghilangkan positif palsu pada versi pertama parser.
4. Hitung ulang affected untuk setiap PR memakai mapper saat ini dan daftar berkas PR
   (`gh api repos/.../pulls/<n>/files`), lalu bandingkan dengan test yang gagal.
5. Kegagalan infra (job berhenti sebelum test berjalan, mis. image Sail tidak ditemukan
   atau exit 127) dan kegagalan flaky (PR hanya mengubah dokumentasi) dicatat terpisah
   dan tidak dipakai sebagai denominator recall.

Batasan: daftar berkas PR diambil saat evaluasi, bukan snapshot tepat pada saat run.
Untuk PR yang sudah di-merge, daftar ini tetap merepresentasikan diff PR. Jumlah run
yang terkumpul 1.121; GitHub membatasi `gh run list` ke 1.000 per jendela, sehingga
data diambil dalam dua jendela.

## Ringkasan data

| Metrik | Nilai |
|---|---|
| Run PR terkumpul (14 hari) | 1.121 |
| Run `conclusion=failure` | 224 (20,0%) |
| Run gagal karena job test (Pest/E2E) | 129 |
| — gagal infra, tidak ada nama test | 3 |
| — flaky, PR hanya dokumentasi | 1 |
| Run dengan test nyata gagal | 125 |
| Item test gagal (spec E2E + berkas Pest) | 504 |
| — spec E2E | 409 |
| — berkas Pest | 95 |
| Run dengan kegagalan E2E saja / Pest saja / keduanya | 66 / 37 / 23 |

Kegagalan job non-test (Quality checks, Sonar, Android, agregat `Test suite via Sail`)
tidak termasuk denominator karena bukan kegagalan test yang bisa ditangkap mapper.

## Recall

Recall dihitung per item test gagal (spec E2E atau berkas Pest). Satu item dianggap
tertangkap bila `full_pest`/`full_e2e` aktif, direktori spec ada di `e2e_dirs`, atau
grup berkas Pest ada di `pest_groups`.

| Skenario | Tertangkap / total | Recall item | Run tanpa miss |
|---|---|---|---|
| Sebelum perbaikan | 497 / 504 | 98,61% | 122 / 129 (94,6%) |
| Sesudah perbaikan | 503 / 504 | 99,80% | 128 / 129 (99,2%) |
| Sesudah perbaikan, tanpa flaky | 503 / 503 | 100% | 128 / 128 (100%) |

Satu-satunya miss yang tersisa adalah run `45106470894` (PR #346, hanya mengubah
`docs/visual-audit/*.md`) yang gagal di
`tests/e2e/assets/high-value-asset-registration.spec.ts`. Tidak ada kode yang berubah,
jadi ini flaky dan bukan celah mapper.

### Koreksi path berawalan titik (#720, 2026-11-30)

Normalisasi lama `ltrim($path, './')` membuang **semua** titik dan garis miring di awal,
bukan hanya awalan `./`. Akibatnya `.github/workflows/tests.yml`, `.env.example`, dan
`.github/ci/e2e-excluded.txt` berubah menjadi path tanpa titik dan tidak pernah cocok
dengan pola `FULL_BOTH`/`FULL_E2E`; PR yang hanya menyentuh berkas itu dilaporkan
`no_changes` sehingga `pest_mode=none`. Ini yang terjadi pada PR #719.

Perbaikan (#720) hanya menghapus awalan `./`:

- `.github/workflows/*` dan `.env.example` → `full_pest` + `full_e2e`.
- `.github/ci/*` (termasuk `e2e-excluded.txt`) → `full_e2e` karena mengubah daftar
  direktori E2E yang dijalankan.
- `.claude/*` dan `.githooks/*` → `ignored` (tooling agen dan hook git, bukan kode aplikasi).

Dampak pada recall historis: perbaikan ini hanya **menambah** deteksi, tidak pernah
mengurangi, sehingga tidak ada item yang berubah dari tertangkap menjadi tidak tertangkap.
Seluruh PR penyumbang miss di tabel di atas (PR #465, #432, #575, #346) diperiksa ulang:
tidak ada yang mengubah berkas berawalan titik, jadi angka recall (503/504 = 99,80%;
503/503 = 100% tanpa flaky) **tidak berubah**. Yang berubah adalah PR baru yang hanya
menyentuh `.github/workflows/*` atau `.env.example`: sebelumnya `no_changes`, sekarang
`full`.

## Kegagalan yang terlewat dan sebabnya (sebelum perbaikan)

| Run | PR | Test gagal | Affected | Sebab |
|---|---|---|---|---|
| 45548841493 | #465 | `AgingDashboardControllerTest` | `full_e2e` saja | seeder hanya memicu E2E |
| 45462506148 | #432 | `AgingDashboardControllerTest` | `full_e2e` saja | idem |
| 45384745362 | #432 | `CustomerInvoiceControllerTest` | `full_e2e` saja | idem |
| 45973772386 | #575 | `VehicleLoanPageTranslationsParityTest` | `lang` diabaikan | `lang/*.json` tak dipetakan |
| 45970303360 | #575 | `VehicleLoanPageTranslationsParityTest` | idem | idem |
| 45964357383 | #575 | `VehicleLoanPageTranslationsParityTest` | idem | idem |
| 45106470894 | #346 | `assets/high-value-asset-registration.spec.ts` | `full_*` false | PR dokumentasi → flaky |

Catatan: `CreditNoteControllerTest` sempat terlihat sebagai miss pada versi pertama
parser, tetapi log menunjukkan kelas itu `PASS`; path-nya hanya muncul di warning.
Setelah parser dibatasi ke blok `FAILED`/`at tests/...`, positif palsu ini hilang.

## Perbaikan mapper

`scripts/ci/affected-tests.php`:

1. `database/seeders/**` dipindah dari `FULL_E2E` ke `FULL_BOTH`. Perubahan seeder
   memengaruhi test Pest yang membaca data demo, bukan hanya E2E.
2. `lang/*.json` sekarang memicu `full_e2e` dan grup Pest `locale` (bila grup itu ada).
   Perubahan terjemahan memengaruhi semua halaman E2E dan uji paritas terjemahan.
3. Self-test ditambah dari 15 menjadi 20 kasus: seeder, komponen bersama
   (`components/common`, `utils/columns.tsx`, `utils/mobile-card-meta.tsx`), `lang/id.json`,
   dan `tests/e2e/misc/**`.

`resources/js/components/common/**`, `resources/js/utils/columns.tsx`, dan
`resources/js/utils/mobile-card-meta.tsx` sudah tercakup `FULL_E2E` sebelum perubahan;
kasus self-test ditambahkan agar pola itu tidak regresi. `tests/e2e/misc/**` juga sudah
dipetakan ke direktori `misc`; kasus self-test mengunci perilaku tersebut.

## Perkiraan durasi CI PR

Durasi job diambil dari 39 run PR sukses (suite penuh) pada rentang yang sama, sehingga
tidak bias oleh run yang berhenti lebih awal.

> **Koreksi (perbaikan langkah 2, 2026-11-30):** job bayangan lama `Affected Pest (shadow)`
> memakai variabel bash `GROUPS` yang bentrok dengan variabel bawaan shell (daftar ID grup
> Unix). Akibatnya `mapfile` gagal dan daftar grup berisi ID numerik, sehingga angka durasi
> `Affected Pest (shadow)` di bawah (±1,6 menit) **tidak valid** dan tidak boleh dipakai
> untuk memperkirakan durasi Pest terdampak. Perkiraan durasi Pest terdampak harus diukur
> ulang setelah perbaikan langkah 2 (variabel `PEST_GROUP_LIST`, validasi nama grup, dan
> gagal bila 0 test) aktif di CI.

| Job | Median |
|---|---|
| `Pest & Sonar via Sail` (suite penuh) | 38,0 menit |
| `Playwright E2E via Sail` per shard (1–6) | 8,3–11,2 menit |
| `Quality checks via Sail` | 5,7 menit |
| `Android debug build` | 1,5 menit |
| `Affected Pest (shadow)` | 1,6 menit |
| Wall-clock run PR (paralel) | 38,5 menit |

Perkiraan bila hanya test terdampak dijalankan:

| Skenario | Wall-clock perkiraan | Penghematan |
|---|---|---|
| Sekarang (Pest penuh + E2E penuh) | ~38,5 menit | — |
| Pest terdampak + E2E penuh | ~12–13 menit | ~67% |
| Pest terdampak + E2E terdampak | ~8–9 menit | ~77% |

Bottleneck utama adalah Pest (sebelum perbaikan #820 ~38 menit; sekarang 6 shard seimbang
±5–6 menit), bukan E2E (shard paralel ~10 menit). Karena itu langkah 2 sebaiknya
mengaktifkan Pest terdampak lebih dulu; E2E terdampak menyusul setelah recall stabil.
Jumlah worker E2E tidak diubah (aturan #219).

## Rekomendasi langkah 2

1. Aktifkan pemilihan Pest terdampak lebih dulu. Risiko paling kecil, penghematan paling
   besar (suite penuh 38 menit). Angka durasi Pest terdampak harus diukur ulang setelah
   perbaikan langkah 2 aktif; angka lama ±1,6 menit tidak valid (lihat koreksi di atas).
2. Pertahankan `full_pest`/`full_e2e` untuk perubahan komponen bersama, seeder,
   `lang/*.json`, workflow, `package*.json`, `composer.*`, dan migration.
3. Jalankan E2E hanya untuk `e2e_dirs` terdampak, tetapi tetap 6 shard × 1 worker.
4. Pantau recall pada PR nyata; bila ada miss baru, tambahkan pola + kasus self-test
   sebelum memperluas cakupan.
5. Jangan mengubah job pemblokir sampai pemilik menyetujui hasil evaluasi ini.

## Koreksi argumen `--group` (#725)

Percobaan nyata pertama `pest_mode=affected` (PR #724) gagal dengan
`INFO  Test file "locale" not found.` karena bentuk `--group <g>` (spasi). Penyebabnya
bukan mapper: perintah `artisan test` (Collision) meneruskan sisa argumen apa adanya ke
binary Pest, dan parser CLI PHPUnit hanya mengenali opsi bentuk `--group=<nama>`. Pada
bentuk spasi, nilai `<nama>` jatuh sebagai argumen posisional dan diperlakukan sebagai
path berkas test.

Bentuk koma `--group=<g1>,<g2>` **juga tidak didukung**: PHPUnit menambahkan
`$option[1]` utuh ke daftar grup tanpa memecah koma, sehingga `g1,g2` dianggap satu nama
grup dan tidak ada test yang cocok (`No tests found.`). Bentuk yang benar adalah opsi
`--group=` diulang per grup:

```bash
./vendor/bin/sail test --group=locale --group=approval-flows
```

Kedua langkah Pest di `tests.yml` ("Run tests with coverage" dan "Run tests") sekarang
memakai `ARGS+=(--group="$g")`. Bukti lokal di Sail:

| Bentuk | Hasil |
|---|---|
| `--group locale --group approval-flows` | exit 2 — `Test file "approval-flows" not found.` |
| `--group=locale,approval-flows` | exit 1 — `No tests found.` |
| `--group=locale --group=approval-flows` | `Tests: 336 passed (9081 assertions)` |
| `--group=locale` (satu grup) | `Tests: 290 passed (8841 assertions)` |
| `--group=locale --group=approval-flows --group=pipeline-audit-trail` (tiga grup) | `Tests: 344 passed (9145 assertions)` |

## Verifikasi lokal

- `./vendor/bin/sail php scripts/ci/affected-tests.php --self-test` → `self-test: OK (26 cases)`.
- Rekomputasi affected untuk 86 PR historis memakai mapper baru; hasil recall di atas.
- Tidak menjalankan Pest/E2E penuh di lokal (sesuai batas sesi); suite penuh menunggu CI.
