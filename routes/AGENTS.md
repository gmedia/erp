# routes/ — API Route Registration

## OVERVIEW

One route file per module in `routes/api/*.php` (count with `ls routes/api | wc -l`). `routes/api.php` is the **loader**: a sorted glob requires each module file inside one protected group, `auth:sanctum` + `RejectRestrictedTokenOnGeneralApi`. New module file, no edit to `api.php`. Public and special files are the exception: listed in `$skip`, required by hand above that group.

## STRUCTURE

```
routes/
├── api.php            # Loader: public auth routes, explicit requires, payment gateway webhook, protected glob
├── api/{module}.php   # One kebab-case file per module, no subfolders (glob isn't recursive)
├── console.php        # Schedule + closure Artisan commands. No channels.php: broadcasting isn't used
└── web.php            # SPA catch-all — DO NOT ADD ROUTES
```

## WHERE TO LOOK

| Task | Location |
|------|----------|
| Add module routes | New file `routes/api/{module-slug}.php`. Rest of the module: root **NEW MODULE CHECKLIST** |
| Add a public route file | Four coordinated edits, see **Add a public route file** below |
| Public auth routes | `routes/api.php` (before the protected group) |
| Permission middleware | Module file wrapper + per-action route middleware |
| Middleware aliases, named rate limiters | `bootstrap/app.php`, `app/Providers/AppServiceProvider.php` |
| SPA fallback | `routes/web.php` (read-only) |

## CONVENTIONS

- **One file per module, loaded by the glob**: kebab-case filename matches the URL prefix (`routes/api/customer-categories.php` → `/api/customer-categories`). Copy that file, it's a clean example.
- **Permissions**: wrap the module in `Route::middleware('permission:{resource},true')->group(function () { ... });`, then put `permission:{resource}.create,true`, `.edit,true` or `.delete,true` on the matching verbs.
- **Always `,true`**: denial then returns JSON with `error_code` `permission.denied`. Without it the route does a bare `abort(403)` and sends no `error_code`. Older routes still miss it, mostly in `reports.php`.
- **Other aliases**: `permission-any:a,b` passes on any one name and takes no `,true`. `entity-state-permission` decides by `{entityType}`. `idempotent` replays a retried mutation when the client sends `Idempotency-Key` (goods receipts, field sales visits, stocktakes).
- **Permissions are enforced here**: `AuthorizedFormRequest::authorize()` returns true, so a route without `permission:` is open to every logged-in staff user. `NonGetRoutePermissionScanTest` skips GET routes; check those yourself.
- **Permission names**: need a migration, not only a seeder entry (root **NEW MODULE CHECKLIST**). `RoutePermissionCatalogTest` reads `permission:` only, so a typo in `permission-any:` slips through.
- **URL publik ULID** — entitas baru dengan route API memakai `{xxx}` ber-route key `ulid` (model memakai trait `HasPublicUlid`; bukan `{id}`); aturan root #10 dan `docs/development-patterns.md` → **Kunci URL publik (ULID)**.

### Auth per route family

| Family | Auth | Drops the defaults `throttle:api` / `ResolveCompanyContext` |
|--------|------|-------------------------------------------------------------|
| Glob-loaded modules | Staff Sanctum token, then `permission:` | neither (the `assistant.php` stream swaps its limiter) |
| `portal` | Public login, then `EnsureExternalPortalContext` | context only |
| `pos-v1` | PKCE handshake, then `EnsurePosTerminalContext` | context only |
| `external-v1` | `api.key:<scope>`, limiter built in | both |
| `biometric-ingest` | `biometric.device`, own named limiter | neither |
| Webhooks | No session. Adapter verifies the signature (SNAP BI: `SnapBiSignatureService`), own named limiter | both |

### Add a public route file

1. Create `routes/api/{slug}.php`. Staff routes inside it must add `auth:sanctum` + `RejectRestrictedTokenOnGeneralApi` themselves (see `portal.php`, `mobile-app.php`).
2. `routes/api.php`: `require` it above the protected group and add `'{slug}.php'` to `$skip`. Miss `$skip` and the glob loads it again behind Sanctum; on the same URI that copy wins, so public callers get 401.
3. `AppServiceProvider::bootRateLimiters()`: register its named limiter. For a webhook, copy the `snap-bi-webhooks` block in `api.php` (own limiter, `withoutMiddleware` for both defaults).
4. `tests/Feature/Permissions/NonGetRoutePermissionScanTest.php`: exempt each non-GET route that has no permission middleware, with a written reason. `permission-any:` and the portal/POS context middleware already pass. Stale entries fail too.

## ANTI-PATTERNS

- ❌ Adding routes to `routes/web.php`.
- ❌ Writing module routes inline in `routes/api.php` (it is a loader; use `routes/api/{module-slug}.php`).
- ❌ Public file-upload endpoints with multipart `file`/`mimes:` — uploads go through `/api/uploads` chunk flow (root rule #9).
- ❌ Hand-adding a `require` to `api.php` for a module file. The glob already loads it, so its routes register twice.
- ❌ Wrapping a glob-loaded file in `auth:sanctum` again. It's redundant; don't copy it from `credit-notes.php`, `customer-invoices.php` and similar older files.
- ❌ snake_case/camelCase route filenames.
- ❌ Prefixing `api/` inside module files — Laravel already applies it.
- ❌ Inline validation or business logic — use FormRequest + Action.
- ❌ Repeating the module-level `permission:` middleware on every route.

## COMMANDS

```bash
sail artisan route:list --path=api
sail artisan route:list --path=api/{module-slug}
sail test --group route-permission-scan   # permission scan + catalog tests
```
