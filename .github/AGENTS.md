# .github/: CI & GitHub Knowledge Base

## OVERVIEW

GitHub-only configuration: CI/CD workflows, the shard totals and E2E lists they read, Dependabot, and the issue template. Agent rules, skills, commands, and subagents live elsewhere: see root `AGENTS.md` (rules) and `.claude/` (skills/commands/agents shared by OpenCode and Claude CLI).

## STRUCTURE

```
.github/
├── ISSUE_TEMPLATE/
│   └── claim.md               # Template issue kerja (claim → branch → PR)
├── ci/
│   ├── e2e-excluded.txt       # Direktori E2E yang dikecualikan dari CI
│   ├── e2e-quarantine.txt     # Karantina per-spec (dijaga check-e2e-quarantine.sh)
│   └── shards.config.json     # Pest and E2E shard totals
├── workflows/
│   ├── ci-image.yml           # Docker CI image build
│   ├── dr-backup-restore.yml  # Weekly backup and restore drill
│   ├── e2e-android.yml        # E2E Android
│   ├── e2e-octane.yml         # E2E Octane mingguan (2 node, LB Nginx)
│   ├── issue-lifecycle.yml    # Label status:* otomatis saat PR dibuka/merge
│   ├── nightly.yml            # Nightly full suite (harian 18:00 UTC)
│   ├── release.yml            # Release workflow
│   └── tests.yml              # Test pipeline and merge gate
├── dependabot.yml             # Weekly Composer, npm and GitHub Actions updates
└── AGENTS.md
```

## WHERE TO LOOK

| Task | Location |
|------|----------|
| CI pipeline, final `ci` job | `workflows/tests.yml` |
| Shard totals | `ci/shards.config.json` |
| Which tests a diff runs (tiers) | `docs/ci/tiered-gates.md` |
| Worker attestation | `docs/ci/worker-attestation.md` |
| Scripts the workflows call | `scripts/AGENTS.md` |
| Issue status automation | `workflows/issue-lifecycle.yml` |
| Agent rules | root `AGENTS.md` |
| Skills / commands / subagents | `.claude/skills/`, `.claude/commands/`, `.claude/agents/` |

## MERGE GATE

The ruleset on `main` requires one check, `Test suite via Sail`. That's the job `ci` in `tests.yml`, so a job outside its `needs` list can't block a merge, even when it's red.

| Job | Blocks merge? |
|-----|---------------|
| `quality`, `pest`, `e2e`, `mobile_android` | Yes |
| `pest-sonar` (`Pest & Sonar via Sail`) | Yes, but only because `ci` needs it; the ruleset doesn't list it. A red SonarCloud quality gate doesn't block |
| `changes` | No. `ci` needs it but never reads its result, and if it fails the full suite runs |
| `quarantine_guard`, `quarantine`, `dependency-audit`, `mobile_emulator` | No |
| Any job in another workflow | No, not even those that run on PRs (`ci-image.yml`, `e2e-android.yml`, `issue-lifecycle.yml`) |

- Skips: `ci` counts a skipped job as a pass only if `changes` found nothing for it to run or the PR is attested.
- Attestation: a PR from this repository (except Dependabot's) with a valid signed note at `refs/notes/ci-attest/<head sha>` skips `quality`, `pest` and `e2e`, plus `mobile_android` when no native rebuild is needed. `pest-sonar` still runs and has to pass. The verifier comes from the base commit, and a PR that touches `.github/` never qualifies. Details: `docs/ci/worker-attestation.md`.
- Overrides: the repository variable `CI_DISABLE_ATTESTATION=1` and the PR label `ci:no-attest` turn attestation off. So does the label `ci:full-pest`, which also forces full Pest, and the repository variable `CI_FORCE_FULL=1`, which forces full Pest, E2E and Duster.
- Autofix: `quality` runs Duster, the Blade formatter, Prettier and ESLint in write mode and pushes any changes as a bot commit. `ci` then fails on purpose. The bot commit's own run doesn't start until someone with write access approves it; a commit you push yourself starts a normal run. What to do: root `AGENTS.md`.

## CONVENTIONS

- Jangan menaruh konfigurasi agent (instructions, prompts, skills) di `.github/` lagi.
- E2E directories: CI finds `tests/e2e/*` itself, so adding or removing one needs no edit here. `ci/e2e-excluded.txt` lists only `visual-audit`; `misc` does run in the gate.
- Pest dipecah menjadi 10 job matrix (`pest`, `--shard=k/10`, `mode=full`); partisi seimbang memakai timing per kelas di `tests/.pest/shards.json` (Pest `--update-shards`, LPT). Tiap shard menyimpan `coverage-shard-k.cov`; job `Pest & Sonar via Sail` (`pest-sonar`) menggabungkannya lewat `scripts/ci/merge-pest-coverage.php` menjadi `coverage.xml` lalu menjalankan Sonar sekali.
- Skrip merge tidak selalu ada di checkout head branch PR (PR yang dibuat sebelum skrip masuk `main`, mis. #823). Step `Merge Pest coverage shards` lalu mengambil `scripts/ci/merge-pest-coverage.php` dari `origin/<base_ref>` (default `main`) dan gagal dengan pesan jelas bila tidak bisa diambil. Checkout tetap head branch (tidak memakai `refs/pull/<n>/merge`) agar analisis Sonar tetap pada commit yang sama dengan branch.
- Mode `affected` tetap dijalankan oleh shard 1 saja (tanpa sharding), karena `--shard` dengan partisi kosong akan menjalankan seluruh suite.
- Shard totals: 10 Pest and 7 E2E, set in `ci/shards.config.json`. `tests.yml` repeats them as fallback values, so change both files. A selective E2E run uses 1 shard for up to 3 directories, otherwise at most 4. `nightly.yml` and `e2e-octane.yml` hard-code 6 and don't read the config.
- Tiering gate (issue #827): output `changes` berisi `tier` (`docs|module|core`) dan `e2e_mode` (`none|selective|full`). E2E memakai `scripts/ci/e2e-select.sh`; karantina per-spec di `ci/e2e-quarantine.txt` (dijaga `scripts/ci/check-e2e-quarantine.sh`, dijalankan non-blocking). Detail: `docs/ci/tiered-gates.md`.
- Guard karantina (#844): job `E2E quarantine guard` pada `pull_request` membaca `ci/e2e-quarantine.txt` dari **merge base** (`git merge-base origin/<base_ref> <head_sha>` lalu `git show <base>:…`), bukan dari branch, agar branch lama tidak mewarisi berkas usang. Push/schedule memakai berkas commit itu sendiri. Logika hanya di `scripts/ci/check-e2e-quarantine.sh`; checkout guard memakai `fetch-depth: 0`. Spec yang hilang di HEAD = `::notice::`; issue tertutup tetap gagal.
- Cache PHPStan (#1365): step `Cache Pint and PHPStan results` memakai `actions/cache` dengan kunci dari `composer.lock`, `phpstan.neon`, `pint.json`. Jangan memindah `tmpDir` PHPStan dari default tanpa mengubah step save/restore di `quality`. CPD Sonar: `sonar.cpd.exclusions` harus sama di `.sonarcloud.properties` dan argumen `-D` job `pest-sonar`; jangan mempersempitnya sehingga `app/Models/**` ikut terhitung.
- Releases: `release.yml` starts on any `v*` tag and doesn't check that CI passed. Tag only a commit with a green `Test suite via Sail`.
- CI image: a PR that changes `docker/8.4/` is built in `ci-image.yml` but not published, so its own test jobs still use the image already in the registry. Publishing happens after the merge.
