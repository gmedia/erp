# tests/: Pest Suite

## OVERVIEW

Pest tests for the Laravel backend. `Unit` boots the full app too, and most of its files use the database.
Browser specs: `tests/e2e/AGENTS.md`. Commands plus auth, assertion and group naming rules: root `AGENTS.md`.

## STRUCTURE

```
tests/
├── Feature/{Module}/     # endpoints, exports, commands, seeders, guard tests
├── Unit/{Layer}/         # Actions, Domain, Models, Requests, Resources, Services, ...
├── Concerns/             # RefreshDatabaseSeededOnce
├── Traits/               # CreatesTestUserWithPermissions, SimpleCrud*TestTrait for name-only modules (no test uses those now);
│                         # CreatesBranchScopedUser and WebhookTestSupport are static classes, not traits
├── Support/              # fixture functions, fakes (FakeMarketplaceAdapter, RecordingPushSender), translationsAll()
├── Fixtures/             # data files; wms/gs1-128-corpus.json also feeds frontend-unit/
├── Pest.php              # binds Tests\TestCase to Feature and Unit, global helpers, loads Support/ (not PayrollRunFixtures)
├── assistant-golden/     # YAML cases for `artisan assistant:eval`
├── frontend-unit/        # *.test.mjs, node --test via `npm run test:frontend-unit`, also in CI
├── performance/k6/       # load scripts, started by `scripts/ops/run-octane-soak.sh`
├── .pest/, .e2e/         # CI shard timings
└── e2e/, e2e-android/    # Playwright; Android: `docs/mobile-e2e.md`
```

## WHERE TO LOOK

| Task | Location |
|------|----------|
| CRUD endpoint to copy | `Feature/Assets/AssetControllerTest.php` (Sanctum, `->ulid` URLs) |
| Branch scope to copy | `Feature/BranchIsolation/AssetBranchScopeTest.php`, minus its second group name and its own `assetScopeUser()` |
| Company scope | `Feature/MultiEntity/ControllerCompanyScopeIsolationTest.php` |
| Excel export | `Feature/GoodsReceipts/GoodsReceiptExportTest.php` |
| Import with an upload token | `Feature/Assets/AssetImportTest.php` |
| File names | `Feature/{Module}/{Entity}ControllerTest.php`, `{Entity}ExportTest.php`, `{Entity}ImportTest.php`; `Unit/Models/{Entity}Test.php`, `Unit/Actions/{Module}/`, `Unit/Requests/{Module}/` |
| COA and fiscal year for journals | `createAccountingControlFixture()` in `Support/AccountingFixtures.php` |
| Suite config, test env | Repo root: `phpunit.xml`, `.env.testing` |
| Pest shard timings | `.pest/shards.json`, keyed by test class. Refresh with Pest's `--update-shards`; unlisted classes still run |
| E2E shard timings | `.e2e/shards.json`. Refresh with `php scripts/ci/refresh-e2e-shards.php --run=<CI run id>`; always pass `--run`, the default is an old run. Unlisted specs get the median weight and still run |

## GUARD TESTS

| Test in `Feature/` | What makes it fail |
|--------------------|--------------------|
| `Architecture/ZeroReworkGuardsTest` | Migration named `2026_12_30_000090` or later that nulls a protected key on delete (keys and opt-out: `database/AGENTS.md`). Literal `ApiErrorException::translated()` code in `app/` missing from `docs/api-error-codes.md`, or its translation key missing in en or id. Controller with `ResolvesBranchScope` or `ResolvesWmsScope` but no company scope. Legacy list entry whose file is gone. `scripts/check-duplication.mjs` no longer flagging copied blocks |
| `Architecture/ModularHotFilesTest` | Loaders for drop-in menus, permissions, demo seeders and `lang/` files stop merging by filename, or stop throwing on duplicate names and malformed files. Duplicate or malformed entry in the real permission seeders |
| `Architecture/TransactionListFilterSortTest` | Filter or sort in one of the nine `Index*Request` classes behind `TransactionMappedIndexConfigurations` that the list ignores, or a configured key the request doesn't accept. New configuration without an entry in `TLFS_MODULES` |
| `Permissions/NonGetRoutePermissionScanTest` | Non-GET `api/` route without `permission:`, `permission-any:`, POS terminal or portal context middleware, and not exempted in the test with a reason. Exemption for a route that's gone |
| `Permissions/RoutePermissionCatalogTest` | `permission:` name in `routes/` with no row after `migrate` alone (seeder entry, no migration), an empty `display_name`, or a parent other than its first dotted segment. Skips `permission-any:` names |
| `Locale/ModularTranslationFilesTest` | Top-level key in one locale only, or in two files of the same locale. Module file key without a dot, or holding an object |
| `Locale/MenuTranslationsParityTest` | Menu whose en `menu.{name}` is missing or differs from `display_name`. Menu key with no menu, or in one locale only. Pinned id labels (stocktake variance, `ap_*`) reworded |
| `Locale/ApiErrorCodeTest` | Undocumented literal code in `app/Http/Controllers` or `app/Http/Middleware`. Changed status, `error_code` or message on the budget, account, journal entry and user guide endpoints it calls |
| `UserGuide/UserGuideControllerTest` | Menu URL that reaches no guide, by `page-help-map.ts` or by its first segment. Map entry with a missing guide or heading, or an exact key that isn't a route. Broken link between guides. Reworded guide text it quotes, mostly in `financial-reports` |
| `Ulid/All52LegacyModelsPublicUlidAuditTest` | For any module, a `resources/js` line with `navigate`, `href`, `to=`, `path` or `url` followed by `/${x.id}` (a bare `axios.get()` URL slips through), or `identifierKey: 'id'`. Listed model without `HasPublicUlid`, or its `ulid` column not `char(26)`, unique and not null. Route binding that ignores `ulid.numeric_route_fallback` |
| `Database/MigrationRollbackSafetyTest` | Migration file that doesn't return an object with `up()` and `down()`. Newest create-table migration that can't run `down()` twice, then `up()` |
| `Assistant/AssistantToolPermissionMatrixTest` | Tool registry out of step with `matrixFixtures()`, the scope map or the fixed tool count. Tool usable without its permission, leaking another branch or owner, or throwing when `Auth::user()` is empty, as in the queue worker |
| `Assistant/AssistantSpaRouteParityTest` | SPA path renamed or removed while `ReportLinkCatalog`, a guide link or a URL in `app/Services/Assistant/Tools/` still uses it. Golden case slug unknown to `ReportLinkCatalog` |

CI runs `architecture`, `locale`, `permissions` and `route-permission-scan` on every code change. A PR limited to a page, drop-in route, menu or guide skips `user-guide`, `ulid` and `assistant`: run those groups locally, or the failure first shows on `main`.

## CONVENTIONS

- **File header**: `uses(RefreshDatabase::class)->group('assets');`. Each file sets both itself, `Pest.php` adds neither. Tests without a database: `uses()->group('locale');`.
- **Group syntax**: `scripts/ci/affected-tests.php` reads only `->group('one-name')`. With two names in one call, or no group, a changed test file counts as unmapped and CI runs full Pest plus full E2E.
- **Users**: `createTestUserWithPermissions(array $permissionNames = []): User`, global in `Pest.php`, creates no employment, so branch limits don't apply to that user. Branch tests need `CreatesBranchScopedUser::make(?int $branchId, array $basePermissions, array $extraPermissions = []): User`.
- **Upload tokens**: `Storage::fake('local')`, then `completedChunkedUpload(User $owner, string $purpose, string $originalName = 'foto.jpg', string $mimeType = 'image/jpeg', string $bytes = 'image-bytes'): ChunkedUpload`, also global. Send its `id` as `upload_id`.
- **LLM**: in `testing` the container always returns `FakeLlmClient`. Queue replies with `pushResponse()`, `pushToolCall()` or `pushFailure()`. Only tests of the real client build `OpenAiCompatibleClient`, with `Http::fake()`.
- **ULID** (root Core Rule 10; `docs/development-patterns.md`, **Kunci URL publik (ULID)**): route tests for a new entity use `->ulid` in the path and assert 404 for `->id` and for a random ulid. Numeric ids still resolve by default (`config/ulid.php`), so the `->id` check needs `allowsNumericRouteFallback()` returning false on the model, or `config(['ulid.numeric_route_fallback' => false])` in the test. Example: `Feature/AnomalyGuard/ProactiveFinancialAnomalyGuardTest.php`.
- **Full demo data**: `RefreshDatabaseSeededOnce` runs a full migrate and seed once per test file that uses it, not once per process. Keep it for read-only tests that need the whole dataset. Add `afterAll(fn () => RefreshDatabaseState::$migrated = false);`, or the next file starts with the demo rows. Example: `Feature/Integrity/DemoAssetDepreciationFromRunTest.php`.
- **Schema changes in a test**: DDL commits the test transaction in MariaDB. Add the same `afterAll`, as `Feature/MultiEntity/IntercompanyMigrationTest.php` does.
- **Pest serial, with `timeout`**: full rule in root `AGENTS.md`, bullet **Pest satu proses & ber-timeout**.

## ANTI-PATTERNS

- Auth copied from an older file. Many still call plain `actingAs()`, `Feature/Departments/DepartmentControllerTest.php` and `Feature/Branches/BranchControllerTest.php` among them.
- Headers with more than one group, as in `Feature/Accounting/GlAndBookIntegrityHardeningTest.php` or the chained `->group()` calls in `Feature/Exports/`.
- Adding a controller to `ZERO_REWORK_LEGACY_BRANCH_ONLY_CONTROLLERS` to pass the guard. That list only shrinks.
