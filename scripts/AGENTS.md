# scripts/: CI, E2E, On-Prem and Mobile Scripts

## OVERVIEW

What each script does, who runs it (by hand unless a caller is named) and which ones destroy data (`[WIPES]`, reasons under ANTI-PATTERNS).

## STRUCTURE

```
scripts/
├── *.sh, *.mjs, sail-php   # guards, E2E runners, dev setup, mobile build, OpenCode config
├── ci/                     # test selection, shards, attestation, coverage merge, image pull
├── ops/                    # on-prem install, pre-upgrade check, upgrade, backup drill, Octane load test
└── i18n/                   # split-lang-json.mjs, one-off language file splitter, already used [WIPES]
```

## WHERE TO LOOK

| Task | Script |
|------|--------|
| Set up a clone | `setup-env.sh` writes a missing `.env`, `minio-bucket.sh` makes the dev buckets. `../project_setup.sh` calls both [WIPES] |
| Web E2E | `e2e-full.sh` [WIPES], also called by both attest scripts. `npm run test:e2e*` goes through `e2e-with-lock.sh` [WIPES]. `sail-php` runs Playwright's artisan calls in the container |
| Android E2E | `e2e-android.sh`, no database reset. `e2e-android.yml` calls it through `ci/e2e-android-ci.sh` |
| Check a branch before pushing | `ci/preflight.sh`: covers committed changes only, fixes nothing. Not part of the pre-push hook, which checks just the branch name and the claimed issue |
| Which tests a diff triggers | `ci/affected-tests.php`: tier, Pest groups, E2E folders. Called by `tests.yml` and attestation |
| E2E specs per shard | `ci/e2e-select.sh`, called by `tests.yml`, `nightly.yml` and attestation. Rebalance with `ci/refresh-e2e-shards.php --run=<id>`; without `--run` it reads an old run |
| Attest a PR | `ci/worker-attest.sh` for `module` and `core_additive`, `ci/fleet-attest.sh` for `core_full`, both [WIPES] |
| Attestation rejected | `ci/verify-attestation.php`, called by `tests.yml`. Search it for the reason code in the CI log |
| CI runner setup | `ci/pull-sail-image.sh` and `ci-install-playwright.sh`, called by the workflows. After editing the first, run `ci/test-pull-sail-image.sh` |
| Coverage for Sonar | `ci/merge-pest-coverage.php`, called by job `pest-sonar` |
| New slash command or agent | `sync-opencode.sh`, overwrites `opencode.json` |
| Company APK or AAB | `build-company-mobile.sh`, builds committed `HEAD` in a temporary worktree. `copy-mobile-public.mjs` lists the public files to ship, called by `npm run build:mobile` |
| Install on a customer server | `ops/install-onprem.sh`, migrates without demo data. `--init-reference` seeds permissions, menus and the built-in permission presets |
| Check an on-prem stack before upgrading | `ops/pre-upgrade-check.sh` (read-only, no `[WIPES]`): checks `app-1`/`app-2` via `exec -T` and `docker inspect` — migrations count/guide mapping, confirmed 2FA emails, `user.reset_two_factor` holders, `customer_down_payment` permissions, `21320` COA slot/setting, SMTP readiness, `failed_jobs`, `erp:doctor` summary, no secrets. `--output` writes mode `600` (`--force-output` to overwrite). Exit `0` can still carry advisory `[WARN]` items; exit `1` only when checks cannot run; exit `2` for bad CLI args. `--dry-run` and `--self-test` run without Docker |
| Upgrade or roll back a customer server | `ops/upgrade-onprem.sh`, `--dry-run` first. `--with-assistant` also starts and updates `assistant-queue` (profile `assistant`) when it was not running before |
| Prove that a backup restores | `ops/backup-restore-drill.sh` [WIPES] the `--drill-db` database. Weekly in `dr-backup-restore.yml` |
| Load test the two-node Octane stack | `ops/run-octane-soak.sh` |

## GUARDS

| Check (`check-x` = `npm run check:x`) | What it blocks | Runs in (CI = `quality` job) |
|---------------------------------------|----------------|------------------------------|
| `check-date-schemas.sh` | `z.date()` in `resources/js` | CI + attestation |
| `check-menu-icons` | Seeded menu icon missing from `icon-map.ts` | CI + attestation |
| `check-raw-colors` | Raw Tailwind palette classes in `resources/js` | CI + attestation |
| `check-formatters` | Manual money or date formats in `*Columns.tsx` | CI + attestation |
| `check-backend-lang-keys` | `__('a.b')` in `app/` without a flat key in en and id | CI + attestation |
| `check-filter-labels` | Literal English labels in `*Filters.tsx` | CI + attestation |
| `check-data-migration-wording` | Placeholder words and brand names in the data-migration module | CI + attestation |
| `npm run lint:check`, `format:check` | ESLint errors and warnings, unformatted `resources/` | Attestation. CI runs `lint` and `format` instead, which rewrite files, and commits the result |
| `check-duplication` | Over 3% duplicated lines in changed TS, TSX and `app/` PHP | Attestation |
| `ci/check-e2e-quarantine.sh` | Quarantined spec without an open issue | CI job `quarantine_guard`, doesn't block the merge |
| `check-permission-prefixes` | `permissionPrefix` that no `routes/api` file uses | By hand |
| `ci/check-cpd.php` | Over 3% duplicated PHP in changed `app/` files | By hand, as a step of `ci/preflight.sh` |
| `npm run test:frontend-unit` | Failing tests in `tests/frontend-unit/` | CI + attestation |

## CONVENTIONS

E2E runner, `.env` and tmpfs rules: root `AGENTS.md`. Attestation details: `docs/ci/worker-attestation.md`.

- **Self-test**: run `--self-test` after editing `ci/affected-tests.php`, `verify-attestation.php`, `check-cpd.php`, `worker-attest.sh`, `fleet-attest.sh`, `e2e-select.sh` or `preflight.sh`. CI does it too, except for `check-cpd.php` and `preflight.sh`.
- **Cost of an edit**: anything outside `ops/` except Markdown triggers the full Pest and E2E suites. No PR that touches `scripts/` can be attested.
- **Mapper**: paths that `ci/affected-tests.php` doesn't know get the full suite, so map new folders there.
- **Base copy**: CI takes the mapper and the verifier from the PR's base commit. Changes to them don't affect the PR that makes them.
- **Attestation**: needs a clean tree, pushes a signed git note that CI verifies. `fleet-attest.sh` refuses live-demo hosts, but it knows a production host only by a `prod` part in its name in the workers file, and `--local-only` skips that check. `worker-attest.sh` doesn't check the host at all.
- **Shard totals**: set in `.github/ci/shards.config.json` for PR CI and attestation. Keep the fallback numbers in `tests.yml` equal. `nightly.yml` and `e2e-octane.yml` hard-code their own.
- **Globs**: quote a pattern that the tool should expand. Unquoted `resources/**/*.blade.php` in `package.json` and `worker-attest.sh` matches only `views/app.blade.php`, so `emails/` and `pdf/` go unchecked. `fleet-attest.sh` quotes it and covers all five templates.
- **Upgrade order**: encrypted backup, pull, migrate once, restart the app containers one by one, then the workers. `--rollback-to` swaps only the application image, the schema stays migrated.

## ANTI-PATTERNS

- Reading `ci/affected-tests.php` or `ci/verify-attestation.php` whole. They're thousands of lines long: search with `rg`.
- Web E2E where data matters, plain `npx playwright test` included. Every run starts with `migrate:fresh`, and nothing checks the host.
- `ci/worker-attest.sh` or `ci/fleet-attest.sh` where data matters. E2E and the `core_additive` tier reset the app database.
- `../project_setup.sh` on a clone in use: `sail down -v`, then `migrate:fresh --seed`.
- `ops/backup-restore-drill.sh --drill-db` with the name of a real database. The drill drops it first and again at the end.
- `i18n/split-lang-json.mjs` without `--check`: rebuilds language files from git `HEAD`, uncommitted edits are lost.
- `RUN_MIGRATIONS=true` in production: `docker/dist/scripts/start-container.sh` then runs `migrate --seed`, which loads demo data.
- Worker names, addresses or keys in a script, doc or log.
