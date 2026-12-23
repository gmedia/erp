# app/Http/: Controllers, Requests, Resources, Tenant Scoping

## OVERVIEW

HTTP layer: controllers, FormRequests and API resources, plus the explicit company and branch checks every tenant record needs.

## WHERE TO LOOK

| Task | Location | Notes |
|------|----------|-------|
| Copy a scoped controller | `Controllers/Performance/AppraisalCycleController.php` | Company and branch, in-use guard, uniqueness per company. A longer list query belongs in an Action |
| Copy a simple CRUD controller | `Controllers/UnitController.php` | Shared master data, so no scoping calls |
| Copy a posted document with items | `Controllers/ArReceiptController.php` | Uses every document trait under CONVENTIONS |
| Scope and document traits | `Controllers/Concerns/` | Projects, QC, manufacturing and WMS have their own: `Scopes*.php`, `Controllers/Wms/Concerns/ResolvesWmsScope.php` |
| Who may see which company or branch | `app/Domain/Company/CompanyScopeResolver.php`, `app/Support/Access/BranchScopeResolver.php` | The traits only wrap these |
| Request bases, shared rules | `Requests/*.php`, `Requests/Concerns/` | Per module: `Requests/{Module}/` |
| Resource helpers | `Resources/Concerns/` | Audit stamp, party, custom fields |
| Permissions, route middleware | `routes/AGENTS.md` | |
| Actions, filters, exports | `app/AGENTS.md` | |

## SCOPING

A record with a branch needs both checks. Only the first two rows work by themselves; every other call is yours to make, in `index` and `export` too.

| Situation | Call | Out of scope |
|-----------|------|--------------|
| **Company: `ResolvesCompanyScope`** | | |
| Route-bound record with a `company_id` column | None. The trait's middleware checks it before the FormRequest | 403 `company.scope_forbidden`, or 404 if `hidesForeignCompanyRecords()` returns true |
| Write with a top-level `company_id`, `branch_id`, `from_branch_id`, `warehouse_id`, `from_warehouse_id` or `to_warehouse_id` | None, same middleware | 403, also with that override |
| Any other id in the payload: `customer_id`, `product_id`, everything in `items.*` | Check in `authorize()`, as `StoreSalesOrderRequest::assertPayloadReferencesInActiveCompany()` does | 403 |
| List or report query; no base class adds this | `CompanyQueryScope::apply($query, $this->activeCompanyId($request))`, on a join `applyColumn()` | Rows left out |
| Export | `['company_id' => $this->activeCompanyId($request)]` as last argument of the export action | Rows left out |
| Store | `stampActiveCompany($request, $validated)` | Always the active company |
| Record the middleware can't see | `abortUnlessCompanyInScope($request, $companyId)`; a null id passes | 403 |
| Branch of a source document | `abortUnlessBranchInActiveCompany($request, $branchId)` | 404 |
| `warehouse_id` on a GET | `abortUnlessWarehouseInCompanyScope($request, $warehouseId)` | 403 |
| **Branch: `ResolvesBranchScope`** | | |
| Index | `resolveBranchFromRequest($request)`, or `applyBranchScopeToQuery($request)` if the Action reads the query itself | Own branch forced; branch of another company 403 |
| Export | On the export action: `ScopesTransactionExportByBranch`, or `ForcesBranchOnExport` and call `executeForBranch()` | Same |
| Report request | `ForcesBranchScopeOnReportRequest` | Same |
| Store | `enforceBranchOnStore($validated)` | Same |
| Update | `stripBranchIfScoped($validated)` | `branch_id` dropped |
| Single record | `abortUnlessBranchInScope($record->branch_id)` | 404 |
| **`EnforcesBranchRecordScope`**, added to `ResolvesBranchScope` | Second argument is always `$this->resolveBranchScope(null)` | |
| Payload moves a record to another branch | `ensureTargetBranchAllowed()` | 403 |
| Purchase order: its branch comes from the warehouse | `ensurePurchaseOrderInAllowedBranch()`; for the payload `ensureWarehouseInAllowedBranch()` | 404; payload 403 |
| **Other** | | |
| HR record with only an `employee_id` | `EnforcesEmployeeScope`: `applyEmployeeTenantScope()` on lists, `abortUnlessEmployeeInTenantScope()` on records | 404 |
| Nested route `{parent}/{child}` | Compare the child's parent id, as `LeaseContractController::postSchedule()` does | 404 |

- **Who gets which branch**: `view_all_branches` gets the requested one, else `null`. An employee with a branch always gets that branch, whatever the request says. Users without a branch are treated like `view_all_branches`. Past employment but none current: 403 `permission.denied`.
- **`null` branch**: no branch limit, never "no access". It doesn't keep a query inside the company either, so `CompanyQueryScope` is still needed.
- **`null` company**: `CompanyQueryScope` adds no limit for a null id. Rows whose `company_id` is null count as the default company.
- **`abortUnlessBranchInScope()` or `ensureRecordInAllowedBranch()`**: both answer 404. Prefer the first, it also checks that the branch belongs to the active company.
- **Guard switched off**: a controller's own `getMiddleware()` silently replaces the trait's. Alias and merge it, as `ResolvesReconciliationScope` does. Controllers that return `[]` there check everything themselves.
- **Guard test**: `tests/Feature/Architecture/ZeroReworkGuardsTest.php` fails a controller that uses `ResolvesBranchScope` without a company scope. Its legacy list may only shrink; never add to it.

## CONVENTIONS

- **`destroy()`**: `return $this->destroyModel($model);`. Foreign keys restrict by default, so look for dependents first and throw 422 (`performance.cycle_in_use`), otherwise the user gets a 500.
- **Transactions**: the exception to `destroyModel()`. Soft-cancel by status (`VehicleLoanController`), or use `DeletesOnlyDraftDocuments::destroyDraftDocument()`, which answers 422 unless the status is draft. Posted documents are cancelled in `update()` with `CancelsPostedDocuments::cancelPostedDocument()`: journal reversed and status changed in one transaction.
- **`show()`**: `LoadsResourceRelations`. List relations in `resourceRelations()`, return `new XResource($this->loadResourceRelations($model))`, reuse it in `store()` and `update()`.
- **Header with items**: `StoresItemsInTransaction`, `storeWithSyncedItems()` and `updateWithSyncedItems()`. Despite its name, `$afterCommit` runs INSIDE the transaction, so a failed journal posting rolls the document back. A database conflict reruns the whole closure, up to three attempts. Notifications, mail and files go in `DB::afterCommit()`.
- **Request bases**: `AuthorizedFormRequest` by default; `authorize()` returns true because permissions sit on the route. `BaseListingRequest` for index, `Reports/AbstractReportRequest` for reports, `ImportSpreadsheetUploadRequest` for imports (an `upload_id` token, never a file).
- **Name-only modules**: `SimpleCrudStoreRequest` and `SimpleCrudUpdateRequest` (parent `SimpleCrudNameRequest`), `SimpleCrudIndexRequest` and `SimpleCrudExportRequest` (parent `SimpleCrudListingRequest`), `SimpleCrudResource`, `SimpleCrudCollection`. Store and Update derive the model from the class name: `StoreUnitRequest` means `Unit`. Their unique rule on `name` spans all companies, so a company-scoped module writes its own.
- **ULID route key** (root Core Rule 10): `SimpleCrudResource` returns `id`, `name` and timestamps, not `ulid`. Add it in the subclass and point the Collection's `$collects` there, as `Units/UnitResource.php` and `UnitCollection.php` do. Numeric ids still work in URLs while `ulid.numeric_route_fallback` is on, the default. New models with no old clients return false from `allowsNumericRouteFallback()`, like `LeaseContract`.
- **Errors**: `throw ApiErrorException::translated($status, 'module.reason', 'translation.key', $replace)` answers `{message, error_code}`. The guard test above also wants the code documented and translated.
- **409**: `bootstrap/app.php` turns a retryable database conflict (`TransactionRetrier::isRetryable()`) into 409 with a `message` but no `error_code`.

## ANTI-PATTERNS

- `'integer', 'exists:customers,id'` as the only check on a reference id. `integer` accepts `true` as 1, `exists` accepts another company's row. Use `StrictPositiveInt::rule()` plus a company check.
- A raw route string in a query on a numeric id (`find($param)`). MariaDB reads a ULID starting with `01` as a number and matches the wrong row: `EntityApprovalHistoryController.php:56`.
- `Hash::check()` on a password that may be null, as with social login accounts. Test for a non-empty string first: `Pos/V1/PosPkceAuthController.php:268`.
