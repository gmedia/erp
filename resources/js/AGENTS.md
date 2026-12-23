# resources/js/: Frontend SPA Knowledge Base

## OVERVIEW

React 19 + TypeScript full SPA with Shadcn UI, TanStack Query, react-router-dom, Zod validation.

Already in the root `AGENTS.md`, not repeated here: Inertia ban, `entity` form prop, `react-helmet-async` shim, shadcn primitives, menu icons, chunked uploads, ULID URLs, theme colors, UI design rules, no client store.

## STRUCTURE

```
resources/js/
├── app.tsx                  # Entry point, providers
├── app-routes.tsx           # Existing routes; also renders the drop-in ones
├── route-modules/modules/   # New routes, one {slug}.tsx per module
├── pages/{module-slug}/     # index.tsx per page
├── components/              # Shared, Shadcn and per-module UI
├── hooks/                   # CRUD, forms, permissions, uploads, offline
├── types/                   # TypeScript types per entity
├── utils/                   # entity-configs/, Zod schemas, formatters, date and column helpers
├── contexts/                # auth, i18n, portal-auth
├── layouts/                 # app, auth, settings, admin-settings, portal
├── lib/                     # HTTP clients, token and company storage, icon and help maps, offline/
└── constants/               # Model type options, export endpoints
```

## WHERE TO LOOK

| Task                       | Location                                                                                |
| -------------------------- | --------------------------------------------------------------------------------------- |
| Add page route             | `route-modules/modules/{slug}.tsx`, rules in `README.md` there                          |
| CRUD page                  | `pages/{slug}/index.tsx` with `createEntityCrudPage`, UI in `components/{slug}/`        |
| Report page                | `pages/reports/{slug}/index.tsx` with `ReportDataTablePage`                             |
| Entity config              | `utils/entity-configs/{entity}.ts`, singular (`department.ts`); builders in `shared.ts` |
| Form schema                | `utils/schemas.ts`, `utils/*-schemas.ts`, or next to the form                           |
| CRUD and form hooks        | `hooks/useCrudQuery.ts`, `hooks/useCrudMutations.ts`, `hooks/useEntityForm.ts`          |
| Permission check           | `hooks/usePermissions.ts`                                                               |
| HTTP client                | `lib/axios.ts` (staff), `lib/portal-axios.ts` and `lib/portal-api.ts` (portal)          |
| Token, active company      | `lib/token-storage.ts`, `lib/active-company.ts`                                         |
| Money, number, date format | `utils/formatters.ts`                                                                   |
| Page help link             | `lib/page-help-map.ts`                                                                  |
| Offline queue              | `lib/offline/`, queued operations in `operations.ts`                                    |
| Type definitions           | `types/{entity}.ts`                                                                     |
| Frontend unit tests        | `tests/frontend-unit/` (repo root), `npm run test:frontend-unit`                        |

## CONVENTIONS

- **Components**: see `components/AGENTS.md` for file naming, view modals, shared and pipeline components.
- **Routes**: a drop-in file exports `routes: ModuleRouteDefinition[]` with `lazy()` pages. Auto-discovered, wrapped in `ProtectedRoute` unless `protected: false`. Existing routes stay in `app-routes.tsx`; never repeat one of its paths, no check catches it.
- **CRUD pages**: built with `createEntityCrudPage(config)`, about 50 pages. Auth, reports, dashboards and other screens are custom.
- **Entity configs**: `createSimpleEntityConfig` for name-only entities, `createComplexEntityConfig` for the rest. No registry, the page imports its config directly. Always set `permissionPrefix` (unset: no UI gating) and `identifierKey: 'ulid'` (unset: numeric `id`). `npm run check:permission-prefixes` compares the prefix with the route middleware; run it by hand, CI doesn't.
- **Data fetching**: TanStack Query through `useCrudQuery` and `useCrudMutations`. Only one `QueryClient`, created in `app.tsx` with default options.
- **HTTP clients**: staff client adds the token, `X-Company-Id` and `X-Locale`. Portal clients use a separate token and send no company header.
- **Token**: always go through `lib/token-storage.ts`. It uses `localStorage` on the web, Capacitor Secure Storage in the native app.
- **Permissions**: `usePermissions().can('x.create')` is an exact match on the employee's permission names.
- **i18n**: all UI text goes through `useTranslation`. Module keys live in `lang/{en,id}/<module>.json` (see root). Default English text must not change; `tests/Feature/Locale/Issue552EnglishLockTest.php` locks part of it. Zod messages are `validation.<form>.<rule>` keys, translated by `FormMessage`. Seeder data stays in Indonesian.
- **Formatting**: `utils/formatters.ts` is the single entry point for money, numbers and dates (`docs/development-patterns.md`). `npm run check:formatters` only scans `*Columns.tsx`.
- **Date fields**: `z.string()` with `yyyy-MM-dd`, defaults through `toDateInputValue()` in `utils/date-format.ts`.
- **`useEntityForm`**: takes `schema`, `getDefaults`, `entity`. Resets the form when `entity` changes.
- **Promises**: `@typescript-eslint/no-floating-promises` is an ESLint error. `await` the promise or prefix it with `void`.
- **Page help**: without an entry in `lib/page-help-map.ts`, the first path segment is used as the guide slug. `tests/Feature/UserGuide/UserGuideControllerTest.php` fails when a menu URL resolves to a missing guide.
- **Offline**: IndexedDB queue for stocktakes, goods receipts and field sales. Their API routes use the `idempotent` middleware; a new queued operation needs it too. WMS RF scans keep a separate `localStorage` outbox in `components/wms/rf-outbox.ts`.
- **Class names**: Tailwind 4 utilities, composed with `cn()` from `lib/utils.ts`.

## ANTI-PATTERNS

- ❌ New routes in `app-routes.tsx`, or page imports there without `lazy()`
- ❌ Direct axios calls in components, use hooks. About 100 `.tsx` files in `components/` still do it: legacy, not a pattern to copy
- ❌ Requests through the bare `axios` package: no token, company or locale header. Import it only for `isAxiosError` and types
- ❌ Staff client in portal code, or portal clients in staff pages
- ❌ `z.date()` in schemas (`scripts/check-date-schemas.sh` blocks it in CI), raw `Date` objects in API payloads
- ❌ `formatRupiah`: deprecated, use `formatCurrency` from `utils/formatters.ts`
- ❌ `formatCurrency` from `lib/utils.ts` in new code: its second argument is a digit count, not an options object
