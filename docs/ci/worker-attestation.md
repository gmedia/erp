# Signed Worker Attestation (v2, issue #1668)

CI accepts signed worker attestations so a verified PR can skip duplicated GitHub
runner jobs. The verifier only trusts `scripts/ci/verify-attestation.php` and
`scripts/ci/affected-tests.php` extracted from the PR base SHA.

## Tiers

`scripts/ci/affected-tests.php` keeps the legacy fields (`full_pest`, `full_e2e`,
`tier`, `e2e_mode`, `mobile_needed`, `pest_groups`, `e2e_dirs`) and adds:

| Field | Values | Meaning |
|---|---|---|
| `attest_tier` | `none`, `module`, `core_additive`, `core_full`, `infra` | Attestation eligibility |
| `attest_e2e_mode` | `none`, `selective`, `full` | E2E scope used by worker/fleet/verifier |
| `android_native_needed` | `true`, `false` | Native Android rebuild required |
| `e2e_smoke_specs` | list of smoke specs | Shell/login smoke specs for `core_additive` |

`e2e_mode` stays conservative for the unattested GitHub Actions fallback (for
example `full` for a core-tier PR) while attestation producers and the verifier
use `attest_e2e_mode`.

- `none`: docs/ignored-only diff.
- `module`: narrow module diff (existing fast path).
- `core_additive`: core-tier diff whose full-triggering files are all on the
  token-verified additive whitelist (new-table or additive-permission migration,
  new model/listener/policy/factory/event/job/notification/command/export/import,
  demo seeder, additive `config/uploads.php`, `routes/console.php`,
  `DatabaseSeeder.php`, or root `lang/{en,id}.json`). Requires explicit
  `--name-status` and at least one non-guard module Pest group.
- `core_full`: full 10-shard Pest (+ 7-shard E2E when `full_e2e=true`) run by
  the fleet producer.
- `infra`: `.github/`, `scripts/`, Docker, bootstrap, env, dependency manifests,
  PHPUnit/Pest config and test infrastructure; never attestable.

## Verification

`scripts/ci/verify-attestation.php --verify` supports:

- `schema_version: 1` legacy module attestations (`erp-ci-attestation-v1\n`).
- `schema_version: 2` module/core_additive/core_full attestations
  (`erp-ci-attestation-v2\n`).

Checks include detached HMAC verification before JSON parsing, timestamp window,
merge-base/tree checks, symlink/submodule mode rejection (`git_mode_forbidden`),
`php -l` on changed PHP blobs, quality gates, tier sufficiency, and the main-drift
matrix:

| Tier | Max main drift commits |
|---|---|
| schema v1 module | 15 |
| schema v2 module/core_additive | 20 |
| schema v2 core_full | 5 |

On main drift (`M != B`) the verifier also requires a clean `git merge-tree`, zero
file overlap, disjoint non-guard module groups and E2E dirs, and these six
collision gates:

1. `seeder_drift_overlap`
2. `migration_table_collision`
3. `translation_key_collision`
4. `spa_route_collision`
5. `permission_or_menu_collision`
6. `api_route_collision`

`core_full` requires signed `shard_receipts` (`erp-ci-shard-receipt-v2\n`) for
Pest shards `1..10` (and E2E shards `1..7` when `full_e2e=true`), matching
repository/head/tree/merge-base, identical `shard_manifest_sha256` per kind,
passing tests on every shard, and the full E2E spec union from the base
`e2e-select.sh`.

## Coverage

- `--merge-clover --out FILE SHARD1.xml ...` merges Clover XML purely with
  `XMLReader` (`LIBXML_NONET`) and `XMLWriter`, rejects DOCTYPE/ENTITY/
  xml-stylesheet/xi:include and invalid paths, sums line counts, preserves method
  lines, and recomputes per-file and project metrics counting only `type="stmt"`.
- `--sanitize-coverage ... --base-sha SHA --head-sha SHA --require-changed-app-files`
  requires every executable changed `app/**/*.php` file to appear in coverage with
  `statements >= 1` and a non-stale max line number; newly added executable files
  outside `app/Models/**` need `coveredstatements >= 1`. Pure interfaces, enums
  without methods, and abstract/trait markers without concrete non-empty method
  bodies or promoted constructor properties are exempt.

## Producers

### Single worker (`module` / `core_additive`)

```bash
bash scripts/ci/worker-attest.sh [--dry-run] [--base-ref main] [--key-file PATH]
bash scripts/ci/worker-attest.sh --self-test
```

Uses `--no-renames`, emits schema v2, runs the 16 quality gates, optional
`mobile_sync` (followed by a clean-tree check), Pest affected groups with Clover
coverage, `migrate:fresh --seed --force` for `core_additive`, and selective E2E
for `e2e_dirs ∪ e2e_smoke_specs`. It pushes a signed note commit to
`refs/notes/ci-attest/<HEAD_SHA>`. `core_full` is refused with a pointer to the
fleet script.

### Fleet (`core_full`)

```bash
bash scripts/ci/fleet-attest.sh [--dry-run] [--local-only] [--base-ref main] [--key-file PATH]
bash scripts/ci/fleet-attest.sh --self-test
```

Workers are read from `${FLEET_ATTEST_WORKERS_FILE:-$HOME/.config/erp-ci/fleet-workers}`
(one SSH target per line, comments allowed). Use `--local-only` for a single
local host; `--dry-run` prints only worker indexes and shard assignments. Targets
such as `worker-1.example.internal` are examples; keep real hosts in the private
config file.

Each worker holds `flock -n /tmp/erp-worker-attest.lock` (one active Sail job per
host; Pest and E2E never run simultaneously on the same host), restores the
original branch/ref and clears config on `trap EXIT`, and verifies detached
`HEAD_SHA`/`TREE_SHA`. The fleet distributes 10 Pest shards and 7 E2E shards,
merges Clover shards, signs shard receipts and the v2 attestation, pushes the note
ref, and verifies `git ls-remote`.

### Live-demo host protection

Three layers prevent running attestation on a live-demo host:

1. Worker target validation (alias/hostname syntax and forbidden names).
2. Pre-SSH reject of `(^|[@.-])(bang-2|demo|prod)([.-]|$)`.
3. Remote first-line guard: hostname `bang-2`, `/etc/erp-live-demo`, or
   `ERP_ROLE=live-demo` exits `99` before any work starts.

## Self-tests

```bash
php scripts/ci/affected-tests.php --self-test
php scripts/ci/verify-attestation.php --self-test
bash scripts/ci/worker-attest.sh --self-test
bash scripts/ci/fleet-attest.sh --self-test
```

The `quality` job runs these blocking self-tests before the rest of CI.

## Fleet parallel Pest slots (issue #1920)

`scripts/ci/fleet-attest.sh` runs up to `FLEET_PEST_CONCURRENCY` (default `3`,
validated integer `1..3`, fail closed) Pest shards concurrently per worker with
isolated slots:

- `DB_DATABASE=testing_${slot}`
- `LARAVEL_STORAGE_PATH=/tmp/pest-s${slot}/storage`
- `BACKUP_LOCAL_ROOT=/tmp/pest-s${slot}/backups`
- `TMPDIR=/tmp/pest-s${slot}/tmp`
- `REDIS_PREFIX=erp_pest_s${slot}_`
- `--do-not-cache-result`
- `--coverage-clover=/tmp/pest-s${slot}/coverage-pest-shard-${shard}.xml`

Before running parallel slots, the worker checks MariaDB `/var/lib/mysql` size
inside `erp-mariadb-1`. A `2048m` `tmpfs` is required for parallel runs; if the
size is missing or below `1900` MB, the script warns and caps concurrency to
`1`. Track 3A measured `2.81×` speedup (`-64.4%` wall time; 3 parallel shards
`1311s` vs `3×` serial `3684s`) with `tmpfs 2048m`.

Other fleet hardening:

- `HAS_QUALITY=1` is assigned to `worker#2` when there are at least 2 workers
  (`worker#1` when only one) so quality gates overlap with the heavier
  shard-remainder worker.
- Remote worker launchers run under `setsid`; fail-fast kills the whole local
  process group and performs best-effort remote cleanup (`pkill -TERM -f` for
  Pest/`artisan test` inside `erp-laravel.test-1`, plus `/tmp/pest-s*`).
  `restore_worker` terminates active `PEST_PIDS`, cleans container slots, then
  restores the branch and clears config.
- `sg docker` fallback runs Docker/Sail commands via `printf '%q '` quoting when
  the SSH shell lacks the active `docker` group.
- Live-demo guards also reject `bang-6`, `$HOME/.erp-live-demo`, and
  `$HOME/.erp-live-demo.paused`.
