# tests/ — Testing Knowledge Base

## OVERVIEW

Three testing layers: Pest (Feature + Unit) for backend, Playwright for E2E browser tests. All use `->group('{module-slug}')` kebab-case.

## STRUCTURE

```
tests/
├── Feature/{ModuleName}/    # 120 dirs — controller tests, export tests, action tests
├── Unit/                    # 16 dirs (Models/ 51 files, Actions/, Domain/, Requests/, Resources/, ...)
├── e2e/{module-slug}/       # 150 dirs (149 discovered by CI; `visual-audit` excluded) / 310 `*.spec.ts` files + helpers
├── Traits/                  # 12 shared test traits
└── Pest.php                 # Pest config (base TestCase, RefreshDatabase)
```

## CONVENTIONS

- **Auth in Feature tests** — `Sanctum::actingAs($user)` (NEVER `actingAs`)
- **Assertions** — `assertJson()`, `assertJsonStructure()`, `assertOk()` (NEVER `assertInertia`)
- **Group naming** — `->group('{module-slug}')` single kebab-case tag only
- **E2E auth** — Bearer token injected to localStorage
- **E2E structure** — `helpers.ts` (factories/utils) + `{module}.spec.ts`
- **E2E standard** — 9-10 test cases per module (Search, Filters, Add, View, Edit, Export, Checkbox, Sorting, Delete, Import)
- **E2E data mandiri (WAJIB, #845)** — spec menyiapkan datanya sendiri lewat API/factory (mis. `pickLeafAccounts`, `postJournalForReport` di `tests/e2e/fixtures/accounting.ts`). DILARANG mengambil data acuan (akun, nominal, id) dari respons endpoint yang sedang diuji. Spec harus lulus setelah `migrate:fresh --seed`, dan tidak boleh bergantung pada urutan atau data test lain.
- **Factories** — 168 factories (`database/factories/`)
- **Coverage map** — 124 unique Pest groups; 120 Feature dirs, 16 Unit dirs; 1.057 test files (`*Test.php`, Feature + Unit)
- **Pest serial & ber-timeout** — never run two Pest processes at once (DB `testing` locks), **except** isolated `scripts/ci/fleet-attest.sh` slots (`DB_DATABASE=testing_${slot}`, `LARAVEL_STORAGE_PATH`, `BACKUP_LOCAL_ROOT`, `TMPDIR`, `REDIS_PREFIX`, `--do-not-cache-result`; MariaDB `tmpfs` `2048m`, smaller auto-caps concurrency to `1`); wrap with `timeout`. Tests needing seed call the specific seeder (`$this->seed(CoaSeeder::class)`). Read-only tests that need the full demo dataset use `Tests\Concerns\RefreshDatabaseSeededOnce`, which seeds `DatabaseSeeder` once per process (not per test) and wraps each test in a rollback.
- **E2E lokal ramping** — only specs you changed/added (+ max one affected spec), once + `--last-failed`; full folders/suite run in CI.
- **Run by module** — `sail test --group {slug}` or `npx playwright test <changed-spec>`
- **URL ULID di tes** — tes route entitas baru memakai `->ulid` di path, dan menguji bahwa `->id` serta ulid acak mengembalikan 404 (root #10 dan `docs/development-patterns.md` → **Kunci URL publik (ULID)**). Assert URL E2E memakai pola 26 karakter.

## WHERE TO LOOK

| Task | Location |
|------|----------|
| Add feature test | `Feature/{ModuleName}/{Module}ControllerTest.php` |
| Add export test | `Feature/{ModuleName}/{Module}ExportTest.php` |
| Add model unit test | `Unit/Models/{Module}Test.php` |
| Add E2E test | `e2e/{module-slug}/{module}.spec.ts` |
| Shared test helpers | `Traits/` — 12 reusable traits |
| E2E config | `playwright.config.ts` (root) |
| Pest config | `Pest.php`, `phpunit.xml` |

## ANTI-PATTERNS

- ❌ `actingAs($user)` without Sanctum
- ❌ `assertInertia()` assertions
- ❌ Multiple group tags per test
- ❌ snake_case in group names (use kebab-case)
- ❌ E2E tests without `waitForResponse('/api/...')`
