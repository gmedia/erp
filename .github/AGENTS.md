# .github/ — CI & GitHub Knowledge Base

## OVERVIEW

GitHub-only configuration: CI/CD workflows and issue templates. Agent rules, skills, commands, and subagents live elsewhere — see root `AGENTS.md` (rules) and `.claude/` (skills/commands/agents shared by OpenCode and Claude CLI).

## STRUCTURE

```
.github/
├── ISSUE_TEMPLATE/
│   └── claim.md             # Template issue kerja (claim → branch → PR)
├── ci/
│   ├── e2e-excluded.txt     # Direktori E2E yang dikecualikan dari CI
│   └── e2e-quarantine.txt   # Karantina per-spec (dijaga check-e2e-quarantine.sh)
├── workflows/
│   ├── ci-image.yml         # Docker CI image build
│   ├── e2e-android.yml      # E2E Android
│   ├── e2e-octane.yml       # E2E Octane mingguan (2 node, LB Nginx)
│   ├── issue-lifecycle.yml  # Label status:* otomatis saat PR dibuka/merge
│   ├── nightly.yml          # Nightly full suite (harian 18:00 UTC)
│   ├── release.yml          # Release workflow
│   └── tests.yml            # Test pipeline (Pest 10 shard + Pest & Sonar merge, Playwright E2E 7 shard)
└── AGENTS.md
```

## WHERE TO LOOK

| Task | Location |
|------|----------|
| CI pipeline / E2E shard list | `workflows/tests.yml` |
| Issue status automation | `workflows/issue-lifecycle.yml` |
| Agent rules | root `AGENTS.md` |
| Skills / commands / subagents | `.claude/skills/`, `.claude/commands/`, `.claude/agents/` |

## CONVENTIONS

- Jangan menaruh konfigurasi agent (instructions, prompts, skills) di `.github/` lagi.
- Saat menambah/menghapus direktori E2E, update daftar di step `Run Playwright E2E` (`tests.yml`) dan angka di root `AGENTS.md`.
- Pest dipecah menjadi 10 job matrix (`pest`, `--shard=k/10`, `mode=full`); partisi seimbang memakai timing per kelas di `tests/.pest/shards.json` (Pest `--update-shards`, LPT). Tiap shard menyimpan `coverage-shard-k.cov`; job `Pest & Sonar via Sail` (`pest-sonar`) menggabungkannya lewat `scripts/ci/merge-pest-coverage.php` menjadi `coverage.xml` lalu menjalankan Sonar sekali. Nama check agregat `Pest & Sonar via Sail` dipertahankan untuk branch protection dan `ci`.
- Skrip merge tidak selalu ada di checkout head branch PR (PR yang dibuat sebelum skrip masuk `main`, mis. #823). Step `Merge Pest coverage shards` lalu mengambil `scripts/ci/merge-pest-coverage.php` dari `origin/<base_ref>` (default `main`) dan gagal dengan pesan jelas bila tidak bisa diambil. Checkout tetap head branch (tidak memakai `refs/pull/<n>/merge`) agar analisis Sonar tetap pada commit yang sama dengan branch.
- Mode `affected` tetap dijalankan oleh shard 1 saja (tanpa sharding), karena `--shard` dengan partisi kosong akan menjalankan seluruh suite.
- Tiering gate (issue #827): output `changes` berisi `tier` (`docs|module|core`) dan `e2e_mode` (`none|selective|full`). E2E memakai `scripts/ci/e2e-select.sh`; karantina per-spec di `ci/e2e-quarantine.txt` (dijaga `scripts/ci/check-e2e-quarantine.sh`, dijalankan non-blocking). Detail: `docs/ci/tiered-gates.md`.
- Guard karantina (#844): job `E2E quarantine guard` pada `pull_request` membaca `ci/e2e-quarantine.txt` dari **merge base** (`git merge-base origin/<base_ref> <head_sha>` lalu `git show <base>:…`), bukan dari branch, agar branch lama tidak mewarisi berkas usang. Push/schedule memakai berkas commit itu sendiri. Logika hanya di `scripts/ci/check-e2e-quarantine.sh`; checkout guard memakai `fetch-depth: 0`. Spec yang hilang di HEAD = `::notice::`; issue tertutup tetap gagal.
- Cache PHPStan (#1365): step `Cache Pint and PHPStan results` memakai `actions/cache` dengan kunci dari `composer.lock`, `phpstan.neon`, `pint.json`. Jangan memindah `tmpDir` PHPStan dari default tanpa mengubah step save/restore di `quality`. CPD Sonar: `sonar.cpd.exclusions` harus sama di `.sonarcloud.properties` dan argumen `-D` job `pest-sonar`; jangan mempersempitnya sehingga `app/Models/**` ikut terhitung.
