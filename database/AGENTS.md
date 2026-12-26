# database/: Schema, Factories & Seeders

## OVERVIEW

397 migrations, 183 factories for 291 models, 140 seeder PHP files. Migrations are append-only after merge. Seeders are idempotent. New module: start from NEW MODULE CHECKLIST in the root `AGENTS.md`.

## STRUCTURE

```
database/
├── migrations/       # 397 anonymous-class files, dated ahead of the calendar
├── factories/        # 183, named `{Model}Factory.php`
└── seeders/          # 96 at top level; most demo ones are `Demo*`, `*DemoSeeder` or `*SampleDataSeeder`
    ├── menus/        # 13 menu drop-ins
    ├── permissions/  # 20 permission drop-ins
    ├── demo/         # 7 demo drop-ins
    └── Concerns/     # 4 shared traits
```

## WHERE TO LOOK

| Task | Location |
|------|----------|
| Add table/column | `migrations/`; good example: `2027_05_15_000100_create_plm_eco_tables.php` |
| ULID on an existing table | `app/Support/Database/PublicUlidColumn.php` |
| Reference/base data | `seeders/{Module}Seeder.php`, then list it in `DatabaseSeeder` |
| Permission or menu | `seeders/permissions/{slug}.php`, `seeders/menus/{slug}.php` |
| New demo data | `seeders/demo/{slug}.php` |
| Demo dates and names | `app/Support/Demo/DemoCalendar.php`, `seeders/DemoMasterData.php` |
| Model casts/fillable | `app/Models/`, see `app/AGENTS.md` |

## CONVENTIONS

### Migrations

- **Filename**: `YYYY_MM_DD_HHMMSS_{create|add|backfill|drop}_*`, or another verb that names the operation. `make:migration` stamps today, while names here run months ahead, so a new file sorts before tables it may need. Rename it to sort after the newest: `ls database/migrations | tail -1`.
- **Class**: `return new class extends Migration`, typed `up(): void` and `down(): void`, typed closures (`function (Blueprint $table): void`). `MigrationRollbackSafetyTest` wants both methods. It also runs `down()` twice and then `up()` on the newest create migration, so `down()` must be safe to repeat.
- **Foreign keys**: `restrictOnDelete()` by default. Child rows owned by their parent: `cascadeOnDelete()`. Optional actor or reference links such as `created_by`: `nullOnDelete()`.
- **Protected keys**: `branch_id`, `company_id`, `project_id`, `project_task_id`, `journal_entry_id`. `ZeroReworkGuardsTest` rejects `nullOnDelete()` and `onDelete('set null')` on these in files named `2026_12_30_000090` or later. Opt out with `// @allow-null-on-delete: <reason>` on that statement or the line above; an empty reason still fails.
- **Indexes**: index what lists filter on. Company-scoped tables lead with `company_id` and use a short explicit name: `$table->index(['company_id', 'status', 'effective_date'], 'eco_company_status_eff_idx')`.
- **ULID**: new table, `$table->ulid('ulid')->unique()` (most files spell the same column `char('ulid', 26)`). Existing table, `PublicUlidColumn::add('things')` in `up()` and `::drop('things')` in `down()`: chunked backfill, safe to re-run. `DB::table()` inserts bypass the model, so set `PublicUlidColumn::generate()` yourself, as `UnitSeeder` does. When a table needs one: root Core Rule 10.

### Seeders & Factories

- **Permissions**: two files, same rows. `permissions/{slug}.php` returns a list of `name`, `display_name`, `child`. Migration `add_{slug}_permissions` repeats the `updateOrCreate` for existing installs; its `down()` deletes children before the parent. Copy `permissions/leases.php` and `2027_05_11_000150_add_leases_permissions.php`. `RoutePermissionCatalogTest` also wants every `x.y` used by a route under parent `x`.
- **Menus**: `menus/{slug}.php` returns a list of `name`, `display_name`, `permissions`, `icon`, `url`, `child`. Drop-ins land at top level; to nest under an existing menu, edit `MenuSeeder.php`. Unknown permission names are skipped without an error, so run `PermissionSeeder` first.
- **Loader**: `Concerns/LoadsModularDefinitions` merges both folders into the big seeders and throws on any repeated `name`, children included. To add a child to an existing permission, don't relist the parent: `updateOrCreate` the child inside the drop-in, as `permissions/three-way-match.php` does. Leaves still need `'child' => []`.
- **Demo drop-ins**: `demo/{slug}.php` returns an anonymous `Seeder` instance. Filenames that don't match `[a-z0-9][a-z0-9-]*.php` throw. Open `run()` with an early return when `app()->environment('production')`.
- **Demo order**: seeders listed in `DatabaseSeeder`, then drop-ins alphabetically, then `DemoPeriodClosingSeeder`. The closing locks all of last fiscal year (#571), so nothing after it may post journals into that year.
- **Demo values**: dates from `DemoCalendar` (current month plus the 12 before it), never fixed. Branch, warehouse, department, position and product names from `DemoMasterData` constants, never literals.
- **Other traits** in `Concerns/`: `SeedsApprovalRequests` writes an approval request and its steps for a demo document. `BuildsFxTreasuryDemoData` holds FX, treasury and landed cost helpers. `ReopensDemoPeriodClosings` reopens nothing despite its name; it only maps `run()` to `seedDemoData()`.
- **Production**: never a full `db:seed`. Current install and upgrade docs seed only `PermissionSeeder` and `MenuSeeder`; `upgrade-onprem.sh` only migrates. Rows that existing installs need go in a migration, and a new menu needs a `MenuSeeder` step in the upgrade guide. Keep `RUN_MIGRATIONS=false`: `true` makes the release image run `migrate --seed`, demo data included.
- **After an upgrade**: `upgrade-onprem.sh` does neither step below, so list the ones that apply in the upgrade guide.
  - New or changed built-in permission presets: `php artisan db:seed --class=PermissionPresetSeeder --force`, after `PermissionSeeder`. The migration only creates the tables (#2046).
  - New permissions: most migrations grant them to nobody, and an admin can only grant what they hold (#2053). List permissions without a holder: `php artisan tinker --execute='dump(App\Models\Permission::doesntHave("employees")->pluck("name")->all());'`. Then grant them explicitly to a trusted admin with `$employee->permissions()->syncWithoutDetaching($ids)`.
- **Factories**: `definition(): array` returns relations as `Model::factory()`, never hard-coded IDs. Add `@extends Factory<Model>`. Some older files set `'company_id' => 1` or lack the generic; don't copy those.

### Seeder Data Rules (MANDATORY)

- **Realistic data**: every user-visible value must look like real operational data. Never put the words `sample`, `dummy`, `test`, `contoh`, or `lorem` in loan/asset/person names, codes, purposes, notes, plate numbers, or license numbers.
- **No visible marker prefixes**: do not encode a demo marker in `code` (e.g. `VL-SAMPLE-...`) or in master records (`Sample Driver`, `B-SAMPLE-1`). Use production-like formats (e.g. `VL-2026-0001`, `B 1234 XYZ`, `Budi Santoso`).
- **Cover every stage**: sample seeders for workflow modules must create at least one row per status/state, including edge states (rejected, cancelled, overdue) when the module supports them.
- **Consistent source of truth**: when a module mirrors a workflow table, seed both sides consistently (e.g. `approval_requests` + `approval_request_steps` must match the mirrored `status`).
- **Idempotent + legacy cleanup**: use `firstOrCreate`/`updateOrCreate`; when renaming demo codes, purge the old demo rows inside the seeder so re-running does not leave duplicates.
- **No brand or tenant hardcode**: never hardcode company name, domain, logo, or email; resolve from `Setting`/`config`.
- **Verify**: run `migrate:fresh --seed` and the seeder a second time; counts must be identical, and spot-check each stage in the UI.

## ANTI-PATTERNS

- ❌ Editing a migration that already ran on a shared environment. Add a new one.
- ❌ Non-idempotent seeders (`create()` in loops).
- ❌ Running `migrate:fresh`, `migrate:reset` or `migrate:rollback` in production.

## COMMANDS

```bash
sail artisan make:migration create_things_table   # then rename, see Filename
sail artisan migrate:fresh --seed                 # wipes the database
sail test --group architecture                    # foreign key guard, drop-in loaders
sail test --group migrations                      # up()/down() guard
sail test --group route-permission-scan           # permissions exist after migrate alone
sail test --group sample-data-seeders             # demo data idempotent, ledgers balanced
```
