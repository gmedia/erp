# resources/js/components/: UI Components Knowledge Base

## OVERVIEW

Which shared component to reuse and how a module folder is laid out. Look and feel: `docs/ui-design-rules.md`. Routing, data fetching, i18n, dates, formatters: `resources/js/AGENTS.md`.

## STRUCTURE

```
resources/js/components/
├── common/                 # shared components, table below
├── ui/                     # 37 files: shadcn primitives in project style
├── pipeline/               # state actions, timeline and detail tabs of one record
├── pipelines/              # CRUD UI for the pipelines themselves
├── units/                  # CRUD, search only: Columns, Form, ViewModal
├── products/               # CRUD with filters: adds Filters
├── customer-invoices/      # transaction with items: adds ItemFormDialog, RowActions
├── reports/goods-receipt/  # report list: Columns, Filters, without module prefix
├── reports/financial/      # financial statements: page shell, sections, Excel and PDF buttons
└── *.tsx                   # app shell: sidebar, header, route guards, two-factor
```

Copy the layout of `units/`, `products/`, `customer-invoices/` or `reports/goods-receipt/`; a report's page lives in `pages/reports/{slug}/`. Name-only entities (department, position, customer-category, supplier-category) have no folder: `createSimpleEntityConfig` supplies columns, search, form and view modal.

## SHARED COMPONENTS

Files are in `common/` unless a path is given (paths start at `resources/js/`), with the file name in brackets when it differs from the export. Default exports: `EntityForm`, `SelectField`, `AsyncSelectField`, `DashboardPageShell`, `ImportDialog`.

| Need                              | Component                                                      | Note                                                                                               |
| --------------------------------- | -------------------------------------------------------------- | -------------------------------------------------------------------------------------------------- |
| Page: CRUD list                   | `createEntityCrudPage` (`EntityCrudPage`)                      | Renders `CrudPage`: `useCrudPage` hook, `DataTable`, form, view modal, delete dialog               |
| Page: CRUD in a tab               | `CrudTabPanel`                                                 | `useCrudPage` without page layout or export; record URLs use `ulid`                                |
| Page: list, own state             | `DataTablePage`                                                | Header and `DataTable`; `children` render above the table                                          |
| Page: own table                   | `StandaloneTablePage`                                          | Layout and header only; same file has loading and empty rows                                       |
| Page: report list                 | `ReportDataTablePage`                                          | Loads its own data; supports required filters, default filters, totals row                         |
| Page: financial statement         | `FinancialReportPageShell` in `components/reports/financial/`  | Fiscal year, comparison, branch and department selects; the page loads the data                    |
| Page: settings                    | `SettingsShell`, `SettingsSection`, `SettingsRow` (`settings`) | `SettingsSaveButton` submits by form id                                                            |
| Page: header, notice              | `PageHeader`, `PageBanner`                                     | Page shells render `PageHeader` themselves (not settings, not tabs); `PageBanner` goes below it    |
| Table: list                       | `DataTable` (`DataTableCore`)                                  | Toolbar, filters, export, server pagination, phone cards                                           |
| Table: columns                    | `create*Column` in `utils/columns.tsx`                         | Reports: `createReport*Column` (`ReportColumns`)                                                   |
| Table: filters                    | `create*FilterField` (`filters`)                               | Ready-made for branch, warehouse, product, status, date range and more                             |
| Table: row menu                   | `GenericActions` (`ActionsDropdown`)                           | View, Edit, Delete, `extraItems`; `createActionsColumn` renders it                                 |
| Table: status actions             | `StatusRowActions`                                             | `GenericActions` plus a confirm dialog for each status action                                      |
| Table: items in a form            | `EntityFormItem*` (`EntityFormItemTable`)                      | Section header, row buttons, empty row. Priced lines: `TransactionLineItemsTable`                  |
| Table: items in a view modal      | `ViewModalItemsTable`                                          | First column becomes the card title on phones                                                      |
| Form: dialog                      | `EntityForm`                                                   | Takes `form` from `useEntityForm`; submit text is guessed from `title` unless `submitLabel` is set |
| Form: text, number, fixed options | `InputField`, `TextareaField`, `SelectField`                   | `InputField` accepts `prefix` and `suffix`; `SelectField` always returns a string                  |
| Form: options from the API        | `AsyncSelectField`                                             | Returns a string; pass `initialLabel` on edit to save a request. Outside a form: `AsyncSelect`     |
| Form: date, on/off                | `DatePickerField`, `SwitchField`                               | Filter bars use `FilterDatePicker`                                                                 |
| Form: label                       | `TranslatedText`, `LabelText`                                  | Show `fallback` when the key has no translation                                                    |
| Dialog: view record               | `ViewModalShell`, `ViewField`                                  | `ViewField` prints `-` for empty values, and for the number `0`                                    |
| Dialog: line item                 | `ItemFormDialogShell` (`ItemFormDialog`)                       | Same file has product, unit, account and notes fields; pair with `useEntityFormItemDialog`         |
| Dialog: confirm                   | `DeleteConfirmationDialog`, `StatusActionDialog`               | CRUD pages, `CrudTabPanel` and `StatusRowActions` already include them                             |
| Dialog: Excel import              | `ImportDialog`                                                 | Chunked upload, CSV or server `template`, row errors; set `permission`                             |
| Status: badge                     | `StatusBadgeLabel`                                             | New status: add it to the `switch` and to `STATUS_TRANSLATION_KEYS` in `lib/status-badge.ts`       |
| Upload: file, photo               | `ChunkedFileInput`                                             | Wraps `useChunkedUpload`; submit `uploadId` as `upload_id`, pass the result back as `value`        |
| Upload: attachment of a document  | `DocumentAttachmentSection`                                    | View modal section with attach, replace, download and remove; register the resource in `RESOURCES` |
| Dashboard: page                   | `DashboardPageShell`                                           | Header, refresh button, error banner; loading state is up to the page                              |
| Dashboard: figure                 | `KpiCard`                                                      | Needs `icon`, `iconColor` and a ready `formattedValue`                                             |

## CONVENTIONS

- **Sibling files**: `{Module}Columns.tsx`, `{Module}Filters.tsx`, `{Module}Form.tsx`, `{Module}ViewModal.tsx`, joined in `utils/entity-configs/{entity}.ts`.
- **`pipeline/` vs `pipelines/`**: `pipeline/` = runtime state actions and timeline, placed in a module's view modal or profile page. `pipelines/` = pipeline CRUD UI.
- **ViewModal**: always `memo()` wrapped, uses `ViewModalShell` + `ViewField`. Five break this rule: `accounts/`, `assets/`, `budgets/`, `journal-entries/`, `period-closings/`. Don't copy them.
- **`*Field` components** read the form from context, so they need `EntityForm`, `ItemFormDialogShell` or `<Form>` around them. Their `hint` is a `help.{term}` key, same on `KpiCard`; on `ChunkedFileInput` it's plain text.
- **Export**: `DataTable` hides the Export button unless you pass `exportEndpoint`. It posts its filter keys unchanged. Keys that the export FormRequest doesn't validate are dropped silently, and the file then has more rows than the screen. Filter keys in the entity config must equal the keys that request accepts.
- **Phone cards**: a column with `mobile: 'title'` turns the table into cards. Their menu has View, Edit, Delete and `getExtraActionItems`, not `{Module}RowActions`. Pass an action to both if phones need it.
- **Filter labels**: `*Filters.tsx` needs `{ key, fallback }` for labels and placeholders. `npm run check:filter-labels` fails CI on plain English.
- **Widest use** (importing files): `TranslatedText` 205, `filters` 132, `InputField` 119, `EntityForm` 101, `AsyncSelectField` 95. A change there reaches most modules.

## ANTI-PATTERNS

- Building on `common/PhotoInput.tsx`, `common/FilterField.tsx` or `common/customer-branch-filters.ts`: nothing imports them. `common/FileUploadInput.tsx` is used only by `PhotoInput`, so skip it too.
- Re-adding an existing `ui/` primitive with the shadcn CLI: an overwrite loses the project styling. Edit the file and keep its code format, Prettier skips this folder.
- Raw `<button>` or `<table>`: 11 and 9 files in `resources/js` still have one. Legacy, not a pattern to copy.
- Raw Tailwind palette classes: `npm run check:raw-colors` fails CI. Only `layouts/auth/auth-split-layout.tsx` is exempt.
- Changing a `data-testid` without updating the E2E specs that use it.
