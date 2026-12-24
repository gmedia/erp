# app/: Backend Layer Map

## OVERVIEW

One folder per layer, most of them split by module. This file maps the layers and covers Models, Domain, DTOs, Exports, Services and Support. More detail in the child files:

- `app/Actions/AGENTS.md`: action shape, transactions, posting, stock, approvals
- `app/Http/AGENTS.md`: controllers, requests, resources, scoping, errors, ULID binding
- `app/Services/Assistant/AGENTS.md`: AI assistant

## STRUCTURE

```
app/
├── Actions/{Module}/          # One class per business operation; shared bases in Concerns/
├── Domain/{Module}/           # {Entity}FilterService, company and branch resolvers; imports no Actions or Services
├── DTOs/{Module}/             # Update payloads, provider results, health check metrics
├── Models/                    # Flat; traits in Concerns/
├── Exports/                   # Excel, mostly flat; base classes in Concerns/
├── Imports/                   # Excel, fed by Actions/Uploads/ConsumeImportSpreadsheetAction
├── Http/                      # Controllers, Middleware, Requests, Resources
├── Services/{Area}/           # Engines shared by several Actions, clients for outside systems
├── Support/{Area}/            # CompanyQueryScope, TransactionRetrier, BcMath, ExportStorage, upload rules
├── Contracts/                 # Interfaces: payment, bank and PJAP drivers, push, NotifiableEvent, approval SoD
├── Jobs/                      # Queue: webhooks, OCR, assistant turns, Coretax export, billing
├── Events/ Listeners/ Observers/      # Approval outcome mirrors, webhook bridge, tax rule cache
├── Notifiables/ Notifications/ Mail/  # Event payloads, their generic mail, other mailables
├── Policies/                  # Rare; access control is mostly route middleware, see routes/AGENTS.md
├── Health/                    # Health checks and alerts, registered in SystemHealthServiceProvider
├── Exceptions/                # ApiErrorException and domain exceptions
├── Console/Commands/          # Backfills, pruning, erp:doctor, scheduled runs
├── Providers/                 # EventServiceProvider wires every listener (event discovery is off) and the webhook bridge
├── Casts/ Traits/             # SafeEncryptedString; HasPipeline, HandlesConditions
└── Assistant/ Backup/ Theme/  # Setting keys and defaults, one class each
```

## WHERE TO LOOK

| Task | Location |
|------|----------|
| Business operation | `Actions/{Module}/` |
| List search, filter, sort | `Domain/{Module}/{Entity}FilterService.php` |
| Excel export | `Exports/{Entity}Export.php` extending `Exports/Concerns/BaseExport.php` |
| Store or link a generated file | `Support/ExportStorage.php` |
| Company, branch or book filter | `Support/Company/CompanyQueryScope.php`, `Support/Access/BranchScopeResolver.php`, `Support/Accounting/BookQueryScope.php` |
| Upload token check | `Support/Uploads/UploadTokenRule.php`, root Core Rule 9 |
| Demo dates, `ulid` on an old table | `Support/Demo/DemoCalendar.php`, `Support/Database/PublicUlidColumn.php`; used by `database/`, not by app code |
| Tax rates, DPP factors | `Services/Tax/TaxRuleLookupService.php` |
| Financial statements | `Services/FinancialReportService.php` |
| Notify users | Event class in `Notifiables/`, key in `config/notifications.php`, send with `Services/NotificationService.php` |
| Outgoing webhook | `Services/Webhooks/DomainEventWebhookPublisher.php`, sent by `Jobs/DispatchWebhookDeliveryJob.php`. Health alerts: `Jobs/DispatchSystemHealthWebhookJob.php` |
| Outside system | `Services/{ApOcr,Assistant,Banking,Emeterai,Omnichannel,PaymentGateway,Pjap,Push,SocialAuth}/`. SSRF check for configurable URLs: `Services/Webhooks/WebhookUrlValidator.php` (public hosts), `Services/ApOcr/OnPremiseEndpointUrlGuard.php` (on-premise hosts) |
| Pipeline on a model | `Traits/HasPipeline.php`, engine in `Actions/EntityStates/` |

## CONVENTIONS

- **Logic goes in Actions**: the target for new code, not how all code looks today. Many older controllers still write models directly; don't copy them.
- **Model traits** (`Models/Concerns/`): `HasPublicUlid` (root Core Rule 10), `AssignsCompanyId`, `BuildsAttributeCasts` (`...$this->decimalCasts(['amount'])` inside `casts()`), `LogsFinancialActivity` (activity log of changed `$fillable` fields, minus secrets).
- **`company_id`**: on create, `AssignsCompanyId` fills a missing value from the branch, then the warehouse, then the default company. That last step is silent, so always set the active company yourself (in a controller, `stampActiveCompany()`). Many company-owned models don't use the trait.
- **Statuses**: `STATUS_*` string constants on the model, not PHP enums.
- **Global scopes**: only `SoftDeletes`, on `Asset`, `VehicleLoan` and `AssistantConversation`. Company and branch filters are always explicit (root **Tenant scoping**).
- **Mass updates**: `query()->update()` fires no model events, so `DomainWebhookBridgeObserver` never sees it. Publish by hand, as `BillProjectAction` does.
- **Filter services**: `use BaseFilterService`, a trait despite its name, and inject the service into the index Action. `applyExactFilters()` treats `0` as empty; flags need `applyBooleanFilter()`. Sort columns outside the allow-list are ignored without an error.
- **DTOs**: controllers build `Update*Data::fromArray($validated)`; there's no Store variant. Most `toArray()` methods drop nulls, so clearing a field needs a presence flag, like `department_provided` in `UpdateCustomerInvoiceData`. Other DTOs carry provider or query data, mostly built in Services.
- **CRUD exports**: extend `BaseExport` with `query()` and `columns()`, which returns `'Header' => fn (Model $row): mixed => ...`. Headings and row mapping follow from it. `SimpleCrudExport` fits name-only entities.
- **Report exports**: `AbstractReportIndexExport` and `AbstractActionCollectionExport` rerun the report Action and take `headings()` plus `map()`, not `columns()`.
- **Company filter in exports**: never automatic. `applyConfiguredFilters()` and `applyCompanyFilter()` act only when the controller passes `company_id`, as `ApPaymentController::export()` does. On `AbstractActionCollectionExport`, override `runAction()` to hand it to the Action, like `StockMonitorExport`.
- **Text cells**: an export without one of these bases needs `WritesTextCells` plus `WithCustomValueBinder`, or text starting with `=` becomes a formula. The sample in `docs/development-patterns.md` leaves both out.
- **Money**: decimal strings, native `bcadd()` and `bcmul()`, rounding with `BcMath::round()`. No `(float)` in new code. Older code still casts (`Actions/Concerns/RoundsLineAmounts.php`), so don't copy it.
- **New provider**: implement the interface in `Contracts/` or `Services/*/Contracts/`, then register the class in `config/payment-gateways.php`, `omnichannel.php`, `marketplace.php` (empty by default) or `bank-disbursements.php`.
- **Inbound webhooks fail closed**: `verifyWebhook()` returns false when the secret is missing, empty or doesn't match. Payment drivers throw `WebhookSignatureException` instead.

## ANTI-PATTERNS

- ❌ Business logic or inline list filters in a new controller.
- ❌ Calling `Excel::store()` directly. `ExportStorage::store()` picks the export disk and neutralizes CSV formulas.
- ❌ Hard-coded tax rates or DPP factors, `(float)` on money.
- ❌ A webhook check that returns true by default.
- ❌ Request, user or company data in static properties (Octane, root **NOTES**).
