# app/Actions/: Business Logic

## OVERVIEW

One class per operation. Journals, stock movements, approvals and document numbers each have one shared entry point: call it, don't write those tables yourself.

## WHERE TO LOOK

| Task | File to copy (under `app/Actions/`) |
|------|-------------------------------------|
| Name-only list and export | `Branches/IndexBranchesAction.php`, `Branches/ExportBranchesAction.php` |
| Document list | `CustomerInvoices/IndexCustomerInvoicesAction.php` |
| Line items and totals | `CustomerInvoices/SyncCustomerInvoiceItemsAction.php`; opens no transaction, so the caller must |
| Create a numbered document | `Wms/CreateLandedCostAction.php` |
| Post a document's journal | `AccountingPosting/PostCustomerInvoiceJournalAction.php` |
| Status, stock and journal together | `Wms/PostLandedCostAction.php`; to undo, `Wms/CancelLandedCostAction.php` |
| Submit for approval | `ExpenseClaims/SubmitExpenseClaimAction.php` |
| Several verbs, approval flow optional | `Hr/OvertimeRequestWorkflowAction.php` |
| Move a pipeline stage | `Crm/TransitionCrmOpportunityStageAction.php` |
| Filtered export | `StockAdjustments/ExportStockAdjustmentsAction.php`, but extend `ConfiguredTransactionExportAction` |
| Financial statement export | `Reports/ExportTrialBalanceReportAction.php` |
| List report export, xlsx or csv | `Reports/ExportApAgingReportAction.php` |

## SHARED BASES

In `Concerns/`. Users = files outside that folder. Some modules also have their own, such as `AccountingPosting/Concerns/` and `Reports/Concerns/`.

| Base | Users | What it does |
|------|-------|--------------|
| `InteractsWithIndexRequest` | 28 | Search, filter, sort, paginate. No company filter: call `scopeToCompany()` yourself. `handleSearchOrPrimaryIndexRequest()` ignores its primary filters during a search |
| `ExecutesConfiguredMappedIndexRequest` | 9 | Same, configured by an entry in `TransactionMappedIndexConfigurations`. Applies `companyId` for you |
| `SimpleCrudIndexAction`, `SimpleCrudExportAction` | 11, 10 | Name search and sorting. Takes `execute($request)` only; PHP drops an extra company argument without an error |
| `ConfiguredTransactionExportAction` | 13 | Passes on only the filters listed in `filterDefaults()`. ULID in the filename |
| `ConfiguredTimestampExportAction` | 12 | Same, without the ULID: two exports in the same second overwrite each other |
| `ConfiguredXlsxExportAction` | 7 | Passes on every validated filter. No ULID unless `includeUlidInFilename()` returns true |
| `ConfiguredWriterExportAction` | 22 | Passes on every validated filter, writes xlsx or csv. Reports and audit trails reach it through a subclass |
| `ExportsReportToExcel` | 8 | Different signature: `execute(array $filters)`. Caller merges in `company_id` |
| `RecreatesItems` | 9 | Deletes all lines and inserts new ones, so line ids change |
| `UpsertsItemsWithCleanup` | 3 | One line per `$itemKey`, ids survive. An empty list deletes every line |
| `RoundsLineAmounts`, `CalculatesTransactionLineTotals` | 6, 5 | Round each line, then sum. Header, lines and journal must all do it this way or they drift by 0.01. Float based: keep it to modules that already use it |
| `SnapshotsDocumentFx` | 6 | Stores rate and base amounts on the document. Call `currencyChangesWithoutRate()` before `update()` |

## CONVENTIONS

General rules: root and `app/AGENTS.md`. Scoping, `StoresItemsInTransaction` and the error format: `app/Http/AGENTS.md`. The invoice examples above still do float math; new code follows **Money** in `app/AGENTS.md`, as `Wms/CreateLandedCostAction.php` does.

- **Shape**: `{Verb}{Entity}Action` with `execute()`. Workflow classes name their verbs (`submit`, `approve`, `cancel`); `Save*Action` has `create()` and `update()`. Four `Performance/` actions use `handle()`, don't copy that.
- **Signatures**: index `execute(FormRequest $request, ?int $companyId = null): LengthAwarePaginator`, export `execute(FormRequest $request, array $scopeFilters = []): JsonResponse`. `$scopeFilters` comes from the server and overrides request input. Pass `companyId:` by name, because purchase orders and assets put branch arguments first.
- **Transaction**: `App\Support\Database\TransactionRetrier::run()` makes three attempts in total on a deadlock, lock timeout or duplicate document number, then answers 409. Only the outermost transaction retries, so a `DB::transaction` around it switches retries off.
- **Lock first**: inside the callback, re-read the document with `lockForUpdate()` and check the status on that copy. A model loaded outside keeps the rolled-back values, so a retry can skip its writes.
- **Side effects**: notifications, files and events inside the callback go through `DB::afterCommit`, or a retry repeats them.
- **Document number**: `DocumentSequences/GenerateDefaultDocumentNumberAction`, inside the creating transaction. Pass `existingModel:` and `numberColumn:`, otherwise the yearly counter can reissue a used number. The unique index must be named `*_number_unique`; the retrier treats any other duplicate as a data error.
- **Journal, create**: only `JournalEntries/CreateJournalEntryAction`. Document postings send `'status' => 'posted'`; the default `draft` skips the balance and active-account checks. Closed periods are refused either way. `$isPeriodClosingEntry`, `$allowGroupAccounts` and `$allowClosedProjects` belong to closing and reversal code, never set them from request data.
- **Journal, accounts**: give `AccountingPosting/ResolveControlAccountAction` an account code or setting key plus the entry date. Never hard-code an account id.
- **Journal, post**: same transaction as the status change. `Post*JournalAction` returns the existing journal on a second call and null for a status that must not post, so set the status first. Some don't, so read the action before you call it: credit note and cost-of-goods ones skip the status check, while landed cost, production and subcontract ones post twice unless you lock the document and check it.
- **Journal, undo**: posted entries can't be edited or deleted. `AccountingPosting/ReverseDocumentJournalAction` mirrors the original lines, dated today unless you pass a date. It isn't idempotent: lock the document and check its status first.
- **Stock, post**: only `App\Services\StockPostingService` writes `stock_movements` (one exception, `Pos/ReconcilePosStockVarianceAction`). It guards the closed period, rebuilds balances and upserts by reference and line, so a replay is safe; only `postWmsOfflineMovement()` leaves the rebuild to you. No `post*()` method opens a transaction. Those for receipts, supplier returns, adjustments and transfers return silently when the status isn't set yet.
- **Stock, negative**: for adjustments, supplier returns and transfers the caller checks, with `assertNoNegativeStock()` before posting and `assertNoNegativeStockFrom()` after.
- **Stock, undo**: `reverseDocument()`, or the typed method where one exists (`reverseTransfer()`, `reverseDeliveryOrder()`, `reverseLandedCost()`). To change a posted document, `editDocument()`.
- **Approval, submit**: `Approvals/TriggerApprovalAction` returns null when no flow matches or the flow has no steps. Throw, as expense claims do, or offer a direct approve that refuses while a request is active, as overtime does. Approvers are notified before the commit, so run every check that can fail first.
- **Approval, new model**: add it to `App\Domain\Branch\BranchResolverRegistry` (else its requests have no branch), `App\Support\DocumentNumberResolver` and the map in `EntityApprovalHistoryController`. A `Mirror{Entity}ApprovalStatus` listener, listed in `EventServiceProvider::APPROVAL_OUTCOME_LISTENERS`, copies the outcome back; without it the document stays pending.
- **Approval, separation of duties**: without `App\Contracts\EnforcesApprovalSoD`, creators can approve their own document if they are the step's approver. With it, add the same rule to `ApprovalRequestStep::scopePendingInboxForUser()`, or the inbox lists steps the user can't approve.
- **Approval, cancel**: call `Approvals/CancelApprovalRequestsForEntityAction` in the same transaction, or the request stays open.
- **Pipeline**: `EntityStates/ExecuteTransitionAction` checks state and permission before its transaction, takes no row lock and reads the user from `auth()`. Lock the entity, then load its state. Transition actions `create_record`, `send_notification` and `dispatch_job` are stubs that report success.
- **Export, filter names**: must match in four places: UI filter state, export FormRequest rules, `filterDefaults()` where the base has it, the map in the Export class. A missing name is dropped silently and the file has too many rows. Without a `filterDefaults()` override, all filters are dropped. An export that mirrors a list drops two of those: its request extends `Index*Request`, and its Export class calls `applyListFilters()` or `applyTransactionListFilters()` with the list's own filter service. `TransactionExportFilterParityTest` compares rows and order of list and export; add new exports there.
- **Export, branch**: `ScopesTransactionExportByBranch` and `ForcesBranchOnExport` both set `branch_id`. The first needs it in `filterDefaults()`. The second works only through `executeForBranch()`; plain `execute()` forces nothing.

## ANTI-PATTERNS

- `JournalEntry::create()` or `StockMovement::create()`, or deleting either to undo a posting.
- Copying `VehicleLoans/SubmitVehicleLoanAction.php`: no row lock, hard-coded English errors.
- Hard-coded text in an exception. Use `ApiErrorException::translated()` or `__()`, even where older actions don't.
