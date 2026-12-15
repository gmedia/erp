# resources/js/ — Frontend SPA Knowledge Base

## OVERVIEW

React 19 + TypeScript full SPA with Shadcn UI, TanStack Query, react-router-dom, Zod validation. NO Inertia.js.

## STRUCTURE

```
resources/js/
├── app-routes.tsx           # All routes (lazy-loaded), THE routing source of truth
├── pages/{module-slug}/     # 63 dirs / 98 files (index.tsx per module)
├── components/
│   ├── common/              # 42 shared components (EntityCrudPage, ReportDataTablePage, ItemFormDialog)
│   ├── ui/                  # 34 Shadcn UI primitives
│   ├── pipeline/            # Runtime state: EntityStateActions, EntityStateTimeline
│   ├── pipelines/           # Pipeline CRUD: Columns, Filters, Form, StateManager, TransitionManager
│   └── {module-slug}/       # 57 component dirs total — module-specific sibling files
├── hooks/                   # 30 hooks (useEntityForm, useCrudQuery, useCrudMutations, usePipelineState)
├── types/                   # 46 TypeScript type definition files
├── utils/                   # entity-configs/ (per-entity + shared.ts), schemas, helpers
├── contexts/                # React contexts (auth, i18n)
├── layouts/                 # App/Auth/Settings/Admin layouts
├── lib/                     # Utility wrappers (react-helmet-async shim, utils.ts)
└── constants/               # App constants
```

## WHERE TO LOOK

| Task              | Location                                                                                                                                  |
| ----------------- | ----------------------------------------------------------------------------------------------------------------------------------------- |
| Add page route    | `app-routes.tsx` — lazy `<Route>`                                                                                                         |
| Simple CRUD page  | `pages/{slug}/index.tsx` — 6 lines with `createEntityCrudPage`                                                                            |
| Complex CRUD page | `pages/{slug}/index.tsx` + `components/{slug}/` (4 sibling files)                                                                         |
| Report page       | `pages/reports/{slug}/index.tsx` — `ReportDataTablePage`                                                                                  |
| Entity config     | `utils/entity-configs/{slug}.ts` — `createSimpleEntityConfig` or `createComplexEntityConfig` (helper di `utils/entity-configs/shared.ts`) |
| Form schema       | `utils/schemas.ts` or inline — Zod                                                                                                        |
| Shared hooks      | `hooks/useEntityForm.ts`, `hooks/useCrudQuery.ts`, `hooks/useCrudMutations.ts`                                                            |
| UI primitives     | `components/ui/` — Shadcn (button, dialog, table, etc.)                                                                                   |
| Common components | `components/common/` — EntityForm, ViewField, ViewModalShell, DataTable                                                                   |
| Item dialog       | `components/common/ItemFormDialog.tsx` — nested transaction line items                                                                    |
| Pipeline runtime  | `components/pipeline/EntityStateActions.tsx` + `EntityStateTimeline.tsx`                                                                  |
| Pipeline CRUD     | `components/pipelines/` — Columns, Filters, Form, StateManager, TransitionManager                                                         |
| Type defs         | `types/{module}.ts`                                                                                                                       |

## CONVENTIONS

- **Page factory** — simple CRUD = `createEntityCrudPage(config)` (6 lines). Complex = same factory + sibling files. 43 page files use it; auth/reports/dashboards are custom.
- **Sibling file pattern** — `{Module}Columns.tsx`, `{Module}Filters.tsx`, `{Module}Form.tsx`, `{Module}ViewModal.tsx`.
- **`pipeline/` vs `pipelines/`** — `pipeline/` = runtime state actions/timeline; `pipelines/` = pipeline CRUD UI.
- **Form prop naming** — always `entity` (never `product`, `customer`, etc.).
- **Date fields** — form schemas use `z.string()` with `yyyy-MM-dd`; default values go through `toDateInputValue()` in `utils/date-format.ts`. Never use `z.date()` or send raw `Date` objects to the API.
- **i18n (WAJIB)** — all UI text goes through `useTranslation` with keys in `lang/en.json` + `lang/id.json` (keep key parity). Default English text must not change (locked by `tests/Feature/Locale/Issue552EnglishLockTest.php`). Zod validation messages use `validation.<form>.<rule>` keys translated by `FormMessage`; seeder data stays in Indonesian.
- **`useEntityForm` hook** — eliminates form setup boilerplate. Takes `schema`, `getDefaults`, `entity`.
- **ViewModal** — always `memo()` wrapped, uses `ViewModalShell` + `ViewField`.
- **Data fetching** — TanStack Query via `useCrudQuery`/`useCrudMutations`. No raw axios in components.
- **Auth** — `auth-context.tsx` + Sanctum Bearer Token in localStorage.
- **Meta tags** — import from `react-helmet-async` (aliased to local shim, NOT upstream package).
- **Sidebar icons** — every `MenuSeeder` icon (parent + children) must be imported and registered in `lib/icon-map.ts`; run `npm run check:menu-icons` after menu changes.
- **Lazy loading** — all page routes use `React.lazy()` in `app-routes.tsx`.
- **Tailwind 4** — utility-first, `tailwind-merge` for class composition.

## ANTI-PATTERNS

- ❌ Importing from `@inertiajs/react`
- ❌ Using `usePage()`, `Head`, `Link` from Inertia
- ❌ Direct axios calls in components (use hooks)
- ❌ Module-specific form prop names (always `entity`)
- ❌ Adding `react-helmet-async` to package.json dependencies
- ❌ Adding a menu icon name without importing and registering it in `lib/icon-map.ts`
- ❌ Non-lazy route imports in app-routes.tsx
- ❌ Membangun URL SPA/tautan dari `item.id` (`navigate`, `href`, `targetUrl`); pakai `item.ulid` (lihat root #10 dan `docs/development-patterns.md` → **Kunci URL publik (ULID)**)
