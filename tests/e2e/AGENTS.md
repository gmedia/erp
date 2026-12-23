# Playwright Specs (`tests/e2e/`)

## OVERVIEW

Browser specs for the SPA, one folder per module. How to run them: root `AGENTS.md`, section **E2E: Playwright di host, Laravel tetap di Docker**.
Every run, even a single spec, first resets the application database (`migrate:fresh` + seed, local data is lost) and signs in as the seeded admin (`APP_ADMIN`).

## STRUCTURE

```
tests/e2e/
├── {module-slug}/            # helpers.ts + {module}.spec.ts
├── business-flows/           # cross-module flows; helpers.ts holds the API client
├── fixtures/accounting.ts    # accounts and posted journals through the API
├── misc/                     # app-wide UI: i18n, mobile, theme; runs in the PR gate
├── visual-audit/             # screenshot harness, the only folder CI excludes
├── helpers.ts                # login, waits, selects, dates, delegate approval
├── shared-test-factories.ts  # generateModuleTests
├── global-setup.ts           # drops public/hot, rebuilds stale assets (PLAYWRIGHT_SKIP_BUILD=1 skips), resets DB, saves login
└── php-runner.ts             # resolves artisan for setup and fixtures
tests/e2e-android/            # separate suite, playwright.android.config.ts
```

## WHERE TO LOOK

| Task | Location |
|------|----------|
| CRUD module to copy | `asset-maintenances/asset-maintenance.spec.ts` + its `helpers.ts` (`generateModuleTests`) |
| API-created data to copy | `kontrabon-giro/kontrabon-giro.spec.ts` (`data.ts` = API setup, `helpers.ts` = UI steps) |
| Report checked against a posted journal | `business-flows/self-seeded-report.spec.ts` (API only, no UI step) |
| Import case | `employees/import-chunked.spec.ts` |
| Fixture built with tinker | `approval-self/support/fixture.ts` |
| What CI skips | `.github/ci/e2e-excluded.txt` (folders), `.github/ci/e2e-quarantine.txt` (specs; its note that `misc/` is skipped is outdated) |

## HELPERS

```ts
generateModuleTests(config: ModuleTestConfig) // shared-test-factories.ts
resolveArtisanRunner(): CommandRunner // php-runner.ts; pass command + baseArgs to execFileSync
// helpers.ts, ApiResponseMatcher = string | RegExp | ((url: string) => boolean)
login(page: Page, email = DEFAULT_E2E_EMAIL, password = DEFAULT_E2E_PASSWORD, options: LoginOptions = {}): Promise<void>
openModule(page: Page, route: string, apiPath: string): Promise<void> // login, goto, wait for GET apiPath
expectResponseOk(response: PlaywrightResponse): Promise<void> // failure shows method, URL, body
waitForApiAfterAction(page: Page, matcher: ApiResponseMatcher, action: () => Promise<unknown>, timeout = 10000): Promise<void>
reloadAndWaitForApi(page: Page, matcher: ApiResponseMatcher, timeout = 10000): Promise<void>
searchAndWaitForApi(page: Page, searchInput: ReturnType<Page['getByPlaceholder']>, value: string, matcher: ApiResponseMatcher, timeout = 10000): Promise<void>
selectAsyncOption(page: Page, combobox: Locator, value: string): Promise<void> // value becomes a RegExp, escape it
changeDateFieldValue(page: Page, dialog: Locator, label: string): Promise<string> // picks the 15th of the month before the one shown, returns yyyy-MM-dd
createEntity(page: Page, config: EntityConfig, overrides: Record<string, string> = {}): Promise<string> // simple form, through the UI
approveApprovableAsDelegate(page: Page, approvableId: number, comments = 'E2E approved', approvableType?: string): Promise<void> // API, page stays admin
approveViaScreenAsDelegate(page: Page, documentText: string, extraDialogText?: string, confirmResponseMatch = '/api/my-approvals/'): Promise<void> // UI, page ends as delegate
// fixtures/accounting.ts
pickLeafAccounts(page: Page, options: { type: AccountType; count?: number }): Promise<LeafAccount[]>
postJournalForReport(page: Page, options: PostJournalOptions): Promise<PostedJournal> // { lines, description, entryDate? }
// business-flows/helpers.ts
apiGet<T = unknown>(page: Page, path: string): Promise<T> // fails on status >= 400
sendJson(page: Page, method: 'POST' | 'PUT', path: string, body: unknown): Promise<{ status: number; json: Record<string, unknown> }> // does not fail on HTTP errors, assert status
```

## CONVENTIONS

- **Files**: `{module-slug}/helpers.ts` (create, search, edit) + `{module}.spec.ts`. CI finds folders by itself but ignores specs placed directly in `tests/e2e/`; `debug-table.spec.ts` there is a manual tool, active only with `PW_DEBUG_TABLE=1`.
- **Standard cases**: 9-10 per module: Search, Filters, Add, View, Edit, Export, Checkbox, Sorting, Delete, Import. `generateModuleTests` covers all but Import. Checkbox means header select-all plus row checkbox.
- **Factory limits**: `viewDialogTitle`, `exportApiPath`, `customEditAction` and `expectedText` are never read, so setting them checks nothing. Filters asserts the request, not the rows. Edit is skipped without `editEntity` and `editUpdates`; the first `editUpdates` value must be searchable and visible in the row.
- **E2E data mandiri (WAJIB, #845)**: spec menyiapkan datanya sendiri lewat API/factory (mis. `pickLeafAccounts`, `postJournalForReport` di `tests/e2e/fixtures/accounting.ts`). DILARANG mengambil data acuan (akun, nominal, id) dari respons endpoint yang sedang diuji. Spec harus lulus setelah `migrate:fresh --seed`, dan tidak boleh bergantung pada urutan atau data test lain.
- **Isolation**: `fullyParallel` is on. Every test must pass alone and use unique names (`Date.now()` plus random). Limits in `playwright.config.ts`: 60 s per test, 15 s per action.
- **Waits**: start `waitForResponse` before the click, match path and method, then call `expectResponseOk`. `waitForApiAfterAction` and `reloadAndWaitForApi` match the URL only.
- **ULID in URLs** (root rule 10): 26 characters, never a numeric id: `await expect(page).toHaveURL(/\/assets\/[0-9A-HJKMNP-TV-Z]{26}$/i)`. Keep the `i` flag, ULIDs are lowercase. Same pattern for `viewUrlPattern`; the `\w+` in `assets/asset.spec.ts` is too loose.
- **Login**: the admin token is preloaded in localStorage (`api_token`) and `login(page)` reuses it; `{ requireDashboard: false }` skips the dashboard. Logged-out spec: `test.use({ storageState: { cookies: [], origins: [] } })`. `PLAYWRIGHT_PRELOAD_AUTH=0` disables preloading for the whole run.
- **Second user for approvals**: models with `App\Contracts\EnforcesApprovalSoD` (petty cash, leave, payroll, production orders and more) refuse their own submitter with 403, so the admin can't do both. Let the other seeded user (`E2E_DELEGATE_EMAIL`) create or approve, as in `petty-cash/petty-cash.spec.ts`. The two delegate helpers instead delegate the admin's My Approvals step to that user, one step per call. They serve purchase orders, purchase requests and vehicle loans, which also accept self-approval (#858). Run `login(page)` first; give the API helper an `approvableType`, ids overlap between models.
- **Language**: UI defaults to English and shared helpers match English labels (`Add`, `Export`, `Approve`). Indonesian spec: set `app_locale` through `page.addInitScript` before the first `goto` and write its own locators.

## ANTI-PATTERNS

- UI spec without `waitForResponse('/api/...')`, direct or through a helper above.
- `waitForTimeout`, or `networkidle` as the only wait.
- `.catch(() => null)` on a response wait. A failed request then passes unseen.
- Fixed seed totals as expected values. Compare before and after instead.
- Calling `php` or `./vendor/bin/sail` from a spec. Go through `resolveArtisanRunner()`; older specs that skip it are not a model.
- Login email or password as literals. Import `DEFAULT_E2E_EMAIL`, `DEFAULT_E2E_PASSWORD` or `E2E_DELEGATE_EMAIL`.
