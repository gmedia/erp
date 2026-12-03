# tests/ — Testing Knowledge Base

## OVERVIEW

Three testing layers: Pest (Feature + Unit) for backend, Playwright for E2E browser tests. All use `->group('{module-slug}')` kebab-case.

## STRUCTURE

```
tests/
├── Feature/{ModuleName}/    # Controller tests, export tests, action tests
├── Unit/
│   ├── Models/              # Model relationship/cast/scope tests
│   ├── Actions/             # Action unit tests
│   ├── Domain/              # FilterService tests
│   ├── Requests/            # FormRequest validation tests
│   └── Resources/           # Resource transformation tests
├── e2e/{module-slug}/       # 104 dirs / 194 Playwright specs + helpers
├── Traits/                  # 10 shared test traits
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
- **Factories** — 96 factories
- **Coverage map** — 158 unique Pest groups; 80 Feature dirs, 13 Unit dirs
- **Pest serial & ber-timeout** — never run two Pest processes at once (DB `testing` locks); wrap with `timeout`. Tests needing seed call the specific seeder (`$this->seed(CoaSeeder::class)`). Read-only tests that need the full demo dataset use `Tests\Concerns\RefreshDatabaseSeededOnce`, which seeds `DatabaseSeeder` once per process (not per test) and wraps each test in a rollback.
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
| Shared test helpers | `Traits/` — 10 reusable traits |
| E2E config | `playwright.config.ts` (root) |
| Pest config | `Pest.php`, `phpunit.xml` |

## ANTI-PATTERNS

- ❌ `actingAs($user)` without Sanctum
- ❌ `assertInertia()` assertions
- ❌ Multiple group tags per test
- ❌ snake_case in group names (use kebab-case)
- ❌ E2E tests without `waitForResponse('/api/...')`
