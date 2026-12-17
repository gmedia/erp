<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects

/**
 * Affected-tests mapper for CI (see .omo/plans/affected-tests-ci.md).
 *
 * Given changed files, prints JSON:
 *   { full_pest, full_e2e, tier, e2e_mode, mobile_needed, pest_groups[], e2e_dirs[], ignored[], reasons[] }
 *
 * Default is deny: anything under code roots that cannot be resolved forces FULL.
 *
 * Usage:
 *   php scripts/ci/affected-tests.php --files <file-with-paths>
 *   php scripts/ci/affected-tests.php --self-test
 *   (CI) git diff --name-only base...head | php scripts/ci/affected-tests.php
 */
$opts = getopt('', ['files:', 'self-test', 'repo:']);

$root = rtrim($opts['repo'] ?? getcwd(), '/');

// Fallback only when .github/ci/e2e-excluded.txt is missing. That file is the
// source of truth (CI reads it), so this list must mirror it: currently just visual-audit.
const E2E_EXCLUDED = ['visual-audit'];

const IGNORE_PATTERNS = [
    '#^(docs/|\.omo/)#',
    '#\.md$#',
    '#^public/#',
    '#^\.gitignore$#',
    '#^\.claude/#',
    '#^\.githooks/#',
    // Local node:test suites are not part of Pest/E2E and have no module group mapping.
    '#^tests/frontend-unit/#',
    '#^LICENSE#',
    '#^CHANGELOG#',
    '#\.(png|jpg|jpeg|svg|gif|webp|ico)$#',
];

const FULL_BOTH = [
    '#^(bootstrap/|config/|app/Providers/|app/Models/|app/Http/Middleware/)#',
    '#^composer\.(json|lock)$#',
    '#^package(-lock)?\.json$#',
    '#^\.github/workflows/#',
    '#^scripts/#',
    '#^\.sonarcloud\.properties$#',
    '#^phpstan#',
    '#^pint#',
    '#^duster#',
    '#^tsconfig#',
    '#^\.?eslint#',
    '#^vite\.(?:.*\.)?config#',
    '#^capacitor\.config#',
    '#^docker/#',
    '#^docker-compose.*\.ya?ml$#',
    '#^Dockerfile$#',
    '#^\.env\.example$#',
    '#^app/Actions/(Concerns|Reports|AccountingPosting|EntityStates|Approvals|ApprovalFlows|ApprovalDelegations|ApprovalMonitoring)/#',
    '#^app/(Http/Controllers|Http/Resources|Exports|Domain)/Concerns/#',
    '#^app/(Console|Imports|Support|Traits|Policies|Jobs|Events|Listeners|Notifications)/#',
    // Top-level DTO files and shared DTO concerns stay full; module DTO folders map below.
    '#^app/DTOs/[^/]+\.php$#',
    '#^app/DTOs/Concerns/#',
    // Top-level shared services and cross-cutting service folders stay full.
    // Domain service folders (app/Services/<Module>/) map through MODULE_PATTERNS.
    '#^app/Services/[^/]+\.php$#',
    '#^app/Services/(Assistant|Consolidation|Currency|MobileApp|Push|SocialAuth|Webhooks)/#',
    // Multi-module tax engine is used across sales, POS, HR, reports and security.
    '#^app/Services/Tax/#',
    '#^routes/(web|console)\.php$#',
    // Other seeders stay full. PermissionSeeder/MenuSeeder have dedicated, narrower rules below;
    // drop-in modular seeders (permissions/<slug>.php, menus/<slug>.php) map to their module.
    '#^database/seeders/(?!PermissionSeeder\.php$|MenuSeeder\.php$|(?:permissions|menus)/[a-z0-9-]+\.php$)#',
];

const FULL_PEST = [
    '#^tests/(TestCase|Pest)\.php$#',
    '#^phpunit\.xml$#',
    '#^database/factories/#',
    '#^database/migrations/#',
    // Global export tests scan every class under app/Exports, so export changes stay full Pest.
    '#^app/Exports/#',
];

const FULL_E2E = [
    '#^\.github/ci/#',
    '#^database/migrations/#',
    '#^tests/e2e/(helpers|shared-test-factories|global-setup)\.ts$#',
    '#^playwright\.config\.ts$#',
    // lib/ holds the shared registries too; those are handled by the post-pass (SHARED_FRONTEND_REGISTRY).
    '#^resources/js/(components/(common|ui)|hooks|layouts|contexts|types)/#',
    // entity-configs/<module>.ts maps to its module below; other utils stay full E2E.
    '#^resources/js/utils/(?!entity-configs/[a-z0-9-]+\.ts$)#',
    '#^resources/js/lib/(?!page-help-map\.ts$|icon-map\.ts$)#',
    '#^resources/js/(app|main)\.tsx$#',
    '#^resources/js/route-modules/(?!modules/[a-z0-9-]+\.tsx$)#',
];

// Root translation files (sentence keys / generic keys) affect every E2E locale.
const LANG_ROOT_PATTERN = '#^lang/(en|id)\.json$#';
// Per-module translation files: lang/{en,id}/<module>.json (issue #1364).
const LANG_MODULE_PATTERN = '#^lang/(en|id)/([A-Za-z0-9_-]+)\.json$#';

// Guard suites that must run on every code change in affected mode, even when
// the mapper resolves a narrow module. They are cheap and catch cross-cutting
// regressions (architecture rules, translation parity, permission seeding).
const MANDATORY_GROUPS = ['architecture', 'locale', 'permissions'];

// Shared database seeders: they touch cross-module data but do not force full runs.
const PERMISSION_SEEDER = '#^database/seeders/PermissionSeeder\.php$#';
const MENU_SEEDER = '#^database/seeders/MenuSeeder\.php$#';

// Drop-in modular seeders and route modules: map to the module named by the file.
const MODULAR_PERMISSION_SEEDER = '#^database/seeders/permissions/([a-z0-9-]+)\.php$#';
const MODULAR_MENU_SEEDER = '#^database/seeders/menus/([a-z0-9-]+)\.php$#';
const MODULAR_ROUTE_MODULE = '#^resources/js/route-modules/modules/([a-z0-9-]+)\.tsx$#';

// Route aggregator: forces full only when no module route file is changed in the same diff.
const ROUTES_AGGREGATOR = '#^routes/api\.php$#';
const ROUTES_MODULE = '#^routes/api/[a-z0-9-]+\.php$#';

// Shared frontend registries: forces full E2E only when no page/module file is changed in the same diff.
const SHARED_FRONTEND_REGISTRY = '#^resources/js/(app-routes\.tsx|lib/page-help-map\.ts|lib/icon-map\.ts)$#';
const FRONTEND_MODULE_PATH = '#^resources/js/(?:(?:pages|components)/[a-z0-9-]+/|route-modules/modules/[a-z0-9-]+\.tsx$)#';

// Paths that can change the web/mobile bundle or its build/infra inputs.
// Pure backend (PHP/Pest) diffs do not need the Android build job.
const MOBILE_NEEDED_PATTERN = '#^(resources/|public/|android/|ios/|lang/|package(-lock)?\.json$|vite\.config\.|capacitor\.config\.|tsconfig|components\.json$|eslint|postcss|\.github/workflows/|docker|Dockerfile|scripts/ci/)#';

const MODULE_PATTERNS = [
    '#^app/Actions/([A-Za-z0-9]+)/#',
    '#^app/Domain/([A-Za-z0-9]+)/#',
    '#^app/Services/([A-Za-z0-9]+)/#',
    '#^app/Http/Controllers/(?:[A-Za-z]+/)?([A-Za-z0-9]+)Controller\.php$#',
    '#^app/Http/Requests/([A-Za-z0-9]+)/#',
    '#^app/Http/Resources/([A-Za-z0-9]+)/#',
    '#^app/Http/Resources/([A-Za-z0-9]+?)(Resource|Collection)?\.php$#',
    '#^app/Exports/([A-Za-z0-9]+)/#',
    '#^app/Exports/([A-Za-z0-9]+?)(Export|Collection|IndexExport)?\.php$#',
    '#^routes/api/([a-z0-9-]+)\.php$#',
    MODULAR_PERMISSION_SEEDER,
    MODULAR_MENU_SEEDER,
    MODULAR_ROUTE_MODULE,
    '#^resources/js/pages/([a-z0-9-]+)/#',
    '#^resources/js/components/([a-z0-9-]+)/#',
    '#^resources/js/utils/entity-configs/([a-z0-9-]+)\.ts$#',
    '#^app/DTOs/(?!Concerns/)([A-Za-z0-9]+)/#',
    '#^tests/Feature/([A-Za-z0-9]+)/#',
    '#^tests/Fixtures/([A-Za-z0-9]+)/#',
    '#^tests/e2e/([a-z0-9-]+)/#',
];

function matchesAny(string $path, array $patterns): bool
{
    foreach ($patterns as $re) {
        if (preg_match($re, $path)) {
            return true;
        }
    }

    return false;
}

function kebab(string $value): string
{
    $value = preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $value) ?? $value;
    $value = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1-$2', $value) ?? $value;

    return strtolower(str_replace('_', '-', $value));
}

function slugAliases(string $slug): array
{
    // Aliases map a source slug to existing Pest groups and/or E2E dirs.
    // Keep entries conservative: only verified groups/E2E dirs belong here.
    $aliases = [
        // dashboards -> dashboard; recruitment-ui (lang/en/recruitment-ui.json) -> recruitment (same module).
        'dashboards' => ['dashboard'],
        'recruitment-ui' => ['recruitment'],
        // Banking touches bank reconciliation imports and AP disbursement hardening.
        'banking' => ['bank-reconciliations', 'portal-banking-hardening'],
        // Cash flow forecast resource/controller belongs to Treasury.
        'cash-flow-forecast' => ['treasury'],
        // HR service folder feeds payroll/attendance modules (Pest group `hr`, E2E `hr-*`/`hrm`).
        'hr' => ['hrm', 'hr-attendance', 'hr-ess', 'hr-leaves', 'hr-overtime', 'hr-payroll'],
        // Omnichannel lives under the CRM module.
        'omnichannel' => ['crm'],
        // Payment gateway is consumed by payment-gateways, portal, and POS flows.
        'payment-gateway' => ['payment-gateways', 'portal', 'pos'],
        // PJAP submission is part of Coretax export.
        'pjap' => ['coretax-export', 'coretax-exports', 'portal-banking-hardening'],
        // Customer invoice numbering is shared by sales orders, projects, subscriptions, invoices.
        'sales' => ['sales-orders', 'projects', 'subscriptions', 'customer-invoices'],
        // Treasury service/resources span cash flow forecast, petty cash, advances/claims.
        'treasury' => ['cash-flow-forecast', 'petty-cash', 'treasury-advances-claims'],
        // WMS services (lot/bin allocation, pick waves) are also used by stock flows and POS/manufacturing.
        'wms' => [
            'wms', 'manufacturing', 'goods-receipts', 'delivery-orders', 'pos',
            'stock-movements', 'stock-transfers', 'stock-adjustments', 'sales-returns', 'supplier-returns',
        ],
        // WMS barcode/label controllers and route file belong to the shared WMS module.
        'wms-barcode' => ['wms'],
        'wms-barcode-lookup' => ['wms'],
        'wms-label' => ['wms'],
    ];

    return $aliases[$slug] ?? [];
}

function scanGroups(string $root): array
{
    $groups = [];
    $dir = $root . '/tests';
    if (! is_dir($dir)) {
        return [];
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $content = file_get_contents($file->getPathname());
        if (preg_match_all("/->group\('([^']+)'\)/", (string) $content, $m)) {
            foreach ($m[1] as $group) {
                $groups[$group] = true;
            }
        }
    }

    return array_keys($groups);
}

function e2eExcluded(string $root): array
{
    static $cache = [];
    if (isset($cache[$root])) {
        return $cache[$root];
    }

    $file = $root . '/.github/ci/e2e-excluded.txt';
    if (is_file($file)) {
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $cache[$root] = array_values(array_filter(array_map('trim', $lines)));

        return $cache[$root];
    }

    return $cache[$root] = E2E_EXCLUDED;
}

function scanE2EDirs(string $root): array
{
    $excluded = e2eExcluded($root);
    $dirs = [];
    foreach (glob($root . '/tests/e2e/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $name = basename($dir);
        if (! in_array($name, $excluded, true)) {
            $dirs[$name] = true;
        }
    }

    return array_keys($dirs);
}

/**
 * True when the diff contains a module-scoped file (route module file or a page/component
 * under a module folder). Used to decide whether a shared registry is "narrow".
 */
function hasRouteModuleChange(array $files): bool
{
    foreach ($files as $path) {
        $path = preg_replace('#^\./#', '', trim($path)) ?? '';
        if (preg_match(ROUTES_MODULE, $path)) {
            return true;
        }
    }

    return false;
}

function hasFrontendModuleChange(array $files): bool
{
    foreach ($files as $path) {
        $path = preg_replace('#^\./#', '', trim($path)) ?? '';
        if (preg_match(FRONTEND_MODULE_PATH, $path)) {
            return true;
        }
    }

    return false;
}

function fileGroups(string $root, string $path): array
{
    $full = $root . '/' . $path;
    if (! is_file($full)) {
        return [];
    }
    $content = file_get_contents($full);
    if (! $content || ! preg_match_all("/->group\('([^']+)'\)/", $content, $m)) {
        return [];
    }

    return array_values(array_unique($m[1]));
}

function candidates(string $slug): array
{
    $variants = [];
    foreach (array_merge([$slug], slugAliases($slug)) as $base) {
        $variants[] = $base;
        if (str_ends_with($base, 'y')) {
            $variants[] = substr($base, 0, -1) . 'ies';
        }
        $variants[] = $base . 's';
        $variants[] = $base . 'es';
    }

    return array_values(array_unique(array_filter($variants)));
}

/**
 * @return array{full_pest:bool,full_e2e:bool,tier:string,e2e_mode:string,mobile_needed:bool,pest_groups:array,e2e_dirs:array,ignored:array,reasons:array}
 */
function mapFiles(string $root, array $files, array $groups, array $e2eDirs): array
{
    $fullPest = false;
    $fullE2e = false;
    $pest = [];
    $e2e = [];
    $ignored = [];
    $reasons = [];
    $considered = 0;
    $mobileBuildTouched = false;
    $aggregatorFiles = [];
    $seederFiles = [];
    // True when a module-specific source (module route/page/lang/test/Action) resolved a scope.
    $moduleScoped = false;

    foreach ($files as $path) {
        // Strip only a leading "./" prefix; ltrim($path, './') also removed
        // leading dots, hiding paths like ".github/workflows/*" and ".env.example".
        $path = preg_replace('#^\./#', '', trim($path)) ?? '';
        if ($path === '') {
            continue;
        }

        if (matchesAny($path, IGNORE_PATTERNS)) {
            $ignored[] = $path;

            continue;
        }

        // Excluded E2E dirs are intentionally not run in CI.
        if (preg_match('#^tests/e2e/([^/]+)/#', $path, $ex) && in_array($ex[1], e2eExcluded($root), true)) {
            $ignored[] = $path;
            $reasons[] = "excluded_e2e: {$path}";

            continue;
        }

        // Deleted test file: cannot derive its group safely.
        if (preg_match('#^tests/(Feature|Unit)/#', $path) && ! is_file($root . '/' . $path)) {
            $fullPest = true;
            $reasons[] = "deleted_test: {$path}";

            continue;
        }

        // Any non-ignored path counts as a code change; guard suites run for it (MANDATORY_GROUPS).
        $considered++;
        if (preg_match(MOBILE_NEEDED_PATTERN, $path)) {
            $mobileBuildTouched = true;
        }

        $both = matchesAny($path, FULL_BOTH);
        $isFullPest = $both || matchesAny($path, FULL_PEST);
        $isFullE2e = $both || matchesAny($path, FULL_E2E);
        if ($isFullPest) {
            $fullPest = true;
            $reasons[] = "full_pest: {$path}";
        }
        if ($isFullE2e) {
            $fullE2e = true;
            $reasons[] = "full_e2e: {$path}";
        }

        $resolved = $isFullPest || $isFullE2e;

        if (! $resolved && preg_match(LANG_ROOT_PATTERN, $path)) {
            // Root lang files carry generic/sentence keys used by every module.
            $fullE2e = true;
            $reasons[] = "full_e2e: {$path}";
            $resolved = true;
        } elseif (! $resolved && preg_match(LANG_MODULE_PATTERN, $path, $lm)) {
            // Module lang file: map to that module's group and E2E dir when they exist.
            $moduleSlug = kebab($lm[2]);
            $hit = false;
            foreach (candidates($moduleSlug) as $slug) {
                if (in_array($slug, $groups, true)) {
                    $pest[$slug] = true;
                    $hit = true;
                }
                if (in_array($slug, $e2eDirs, true)) {
                    $e2e[$slug] = true;
                    $hit = true;
                }
            }
            if (! $hit) {
                // Unknown module key set: stay conservative.
                $fullE2e = true;
                $reasons[] = "full_e2e: {$path} (no module match)";
            } else {
                $moduleScoped = true;
            }
            $resolved = true;
        } elseif (! $resolved && (preg_match(PERMISSION_SEEDER, $path) || preg_match(MENU_SEEDER, $path))) {
            // Shared seeders affect every module's access/navigation. Like the aggregators they
            // only narrow when a module file in the same diff maps a scope; alone they go full E2E.
            $pest['permissions'] = $pest['permissions'] ?? true;
            $seederFiles[] = $path;
            $resolved = true;
        } elseif (! $resolved && (preg_match(ROUTES_AGGREGATOR, $path) || preg_match(SHARED_FRONTEND_REGISTRY, $path))) {
            // Resolved by the post-pass below: forced full only when no sibling module file changed.
            $aggregatorFiles[] = $path;
            $resolved = true;
        }

        if (! $resolved && preg_match('#^tests/(Feature|Unit)/#', $path)) {
            // Changed test file: trust its own ->group() tags.
            foreach (fileGroups($root, $path) as $group) {
                if (in_array($group, $groups, true)) {
                    $pest[$group] = true;
                    $moduleScoped = true;
                } else {
                    $fullPest = true;
                    $reasons[] = "unknown_group: {$path} -> {$group}";
                }
                $resolved = true;
            }
        } else {
            foreach (MODULE_PATTERNS as $re) {
                if (! preg_match($re, $path, $m)) {
                    continue;
                }
                foreach (candidates(kebab($m[1])) as $slug) {
                    if (in_array($slug, $groups, true)) {
                        $pest[$slug] = true;
                        $resolved = true;
                        $moduleScoped = true;
                    }
                    if (in_array($slug, $e2eDirs, true)) {
                        $e2e[$slug] = true;
                        $resolved = true;
                        $moduleScoped = true;
                    }
                }
                break;
            }
        }

        if (preg_match(MODULAR_PERMISSION_SEEDER, $path)) {
            $pest['permissions'] = true;
        } elseif (preg_match(MODULAR_MENU_SEEDER, $path)) {
            $pest['locale'] = true;
        }

        if (! $resolved) {
            $fullPest = true;
            $fullE2e = true;
            $reasons[] = "unmapped: {$path}";
        }
    }

    // Post-pass: shared aggregators/registries (routes/api.php, app-routes.tsx, icon-map.ts, ...)
    // are only safe to treat as narrow when a module file in the same diff already maps a scope.
    // Alone, they keep the conservative full E2E (their effect is global).
    // Seeders (PermissionSeeder/MenuSeeder) affect every module's access/navigation: same rule as the aggregators.
    $shared = array_merge($aggregatorFiles, $seederFiles);
    if ($shared !== []) {
        // routes/api.php is only narrowed by a changed module route file (routes/api/<module>.php).
        // A page/component change does not prove the API-wide aggregator is safe.
        $routesAggregatorChanged = false;
        $frontendRegistryChanged = false;
        foreach ($aggregatorFiles as $agg) {
            if (preg_match(ROUTES_AGGREGATOR, $agg)) {
                $routesAggregatorChanged = true;
            } else {
                $frontendRegistryChanged = true;
            }
        }
        $routesNarrow = ! $routesAggregatorChanged || hasRouteModuleChange($files);
        $frontendNarrow = ! $frontendRegistryChanged || hasFrontendModuleChange($files);
        // Seeders are only narrowed by a module scope in the same diff (a module route, page, or test group).
        $seedersNarrow = $seederFiles === [] || $moduleScoped || hasRouteModuleChange($files) || hasFrontendModuleChange($files);
        if ($routesNarrow && $frontendNarrow && $seedersNarrow) {
            foreach ($shared as $agg) {
                $reasons[] = "shared_with_module: {$agg}";
            }
        } else {
            $fullE2e = true;
            // Route/seeder changes can break any Feature test too: keep full Pest when alone.
            $fullPest = true;
            foreach ($shared as $agg) {
                $reasons[] = "full_e2e: {$agg} (shared, no module file in diff)";
            }
        }
    }

    // Guard suites run for every code change, even when the mapper resolves a narrow module.
    if ($considered > 0) {
        foreach (MANDATORY_GROUPS as $guard) {
            if (in_array($guard, $groups, true)) {
                $pest[$guard] = true;
            }
        }
    }

    $pestGroups = array_keys($pest);
    $e2eDirsSelected = array_keys($e2e);
    sort($pestGroups);
    sort($e2eDirsSelected);

    $tier = tierOf($fullPest, $fullE2e, $pestGroups, $e2eDirsSelected, $mobileBuildTouched, $moduleScoped);
    $mobileNeeded = $tier !== 'docs' && ($considered === 0 || $mobileBuildTouched);

    return [
        'full_pest' => $fullPest,
        'full_e2e' => $fullE2e,
        'tier' => $tier,
        'e2e_mode' => e2eModeOf($tier, $e2eDirsSelected),
        'mobile_needed' => $mobileNeeded,
        'pest_groups' => $pestGroups,
        'e2e_dirs' => $e2eDirsSelected,
        'ignored' => $ignored,
        'reasons' => array_values(array_unique($reasons)),
    ];
}

/**
 * Summary tier for the gate (issue #827). Derived from the mapper result;
 * full_pest/full_e2e stay the source of truth.
 *  - core:   any full flag, or code changed but no E2E dir resolves (conservative: full E2E)
 *  - docs:   nothing resolves to a Pest group or E2E dir (docs, excluded dirs, non-code files)
 *  - module: only affected Pest groups and E2E dirs
 */
function tierOf(bool $fullPest, bool $fullE2e, array $pestGroups, array $e2eDirs, bool $mobileBuildTouched = false, bool $moduleScoped = false): string
{
    if ($fullPest || $fullE2e) {
        return 'core';
    }
    if ($pestGroups === [] && $e2eDirs === []) {
        return 'docs';
    }
    if ($e2eDirs === []) {
        // Pure backend module diffs stay on the fast path (e2e_mode=none).
        if (! $mobileBuildTouched && $moduleScoped && $pestGroups !== []) {
            return 'module';
        }

        return 'core';
    }

    return 'module';
}

/** E2E blocking mode per tier: none (docs/module without dirs), full (core), selective (module dirs). */
function e2eModeOf(string $tier, array $e2eDirs = []): string
{
    return match ($tier) {
        'docs' => 'none',
        'module' => $e2eDirs === [] ? 'none' : 'selective',
        default => 'full',
    };
}

function runSelfTest(string $root): int
{
    $groups = scanGroups($root);
    $dirs = scanE2EDirs($root);
    $failures = 0;

    // A renamed guard group would otherwise be dropped silently by the in_array filter.
    foreach (MANDATORY_GROUPS as $guard) {
        if (! in_array($guard, $groups, true)) {
            $failures++;
            fwrite(STDERR, "FAIL mandatory guard group '{$guard}' not found in tests/ ->group() tags\n");
        }
    }

    $cases = [
        ['docs/readme.md', ['full_pest' => false, 'full_e2e' => false, 'mobile_needed' => false]],
        ['.github/workflows/tests.yml', ['full_pest' => true, 'full_e2e' => true]],
        ['.env.example', ['full_pest' => true, 'full_e2e' => true]],
        ['./app/Models/Account.php', ['full_pest' => true, 'full_e2e' => true]],
        // CI E2E exclusion list changes which E2E dirs run, so it forces full E2E.
        ['.github/ci/e2e-excluded.txt', ['full_pest' => false, 'full_e2e' => true]],
        // Agent tooling and git hooks do not affect application tests.
        [
            '.claude/settings.json',
            ['full_pest' => false, 'full_e2e' => false, 'mobile_needed' => false, 'ignored_has' => '.claude/settings.json'],
        ],
        [
            '.githooks/pre-push',
            ['full_pest' => false, 'full_e2e' => false, 'ignored_has' => '.githooks/pre-push'],
        ],
        ['app/Actions/Accounts/CreateAccount.php', ['pest_has' => 'accounts', 'e2e_has' => 'accounts']],
        ['app/Http/Controllers/SupplierBillController.php', ['pest_has' => 'supplier-bills', 'e2e_has' => 'supplier-bills']],
        ['app/Actions/Reports/SalesReportAction.php', ['full_pest' => true, 'full_e2e' => true]],
        ['app/Actions/AccountingPosting/PostJournal.php', ['full_pest' => true, 'full_e2e' => true]],
        ['app/Actions/Concerns/InteractsWithExportableQuery.php', ['full_pest' => true, 'full_e2e' => true]],
        ['app/Http/Controllers/Concerns/StoresItemsInTransaction.php', ['full_pest' => true, 'full_e2e' => true]],
        ['app/Models/Account.php', ['full_pest' => true, 'full_e2e' => true]],
        ['app/Services/FormulaEvaluatorService.php', ['full_pest' => true, 'full_e2e' => true]],
        // Top-level shared and cross-cutting service folders stay full.
        ['app/Services/Currency/CurrencyGuard.php', ['full_pest' => true, 'full_e2e' => true, 'tier' => 'core', 'e2e_mode' => 'full']],
        ['app/Services/Webhooks/WebhookSigner.php', ['full_pest' => true, 'full_e2e' => true, 'tier' => 'core']],
        ['app/Services/Tax/TaxCalculatorService.php', ['full_pest' => true, 'full_e2e' => true, 'tier' => 'core']],
        // Unknown service folder escalates via default-deny to full/core.
        ['app/Services/UnknownCore/Foo.php', ['full_pest' => true, 'full_e2e' => true, 'tier' => 'core', 'e2e_mode' => 'full']],
        // Domain service folders map to their module's Pest group and E2E dir.
        ['app/Services/Wms/PlanWarehousePickTasksService.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'wms', 'e2e_has' => 'wms']],
        // WMS barcode/label controllers, route file, and shared fixture map to WMS.
        ['app/Http/Controllers/Wms/WmsBarcodeLookupController.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'pest_has' => 'wms', 'e2e_has' => 'wms']],
        ['app/Http/Controllers/Wms/WmsLabelController.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'pest_has' => 'wms', 'e2e_has' => 'wms']],
        ['routes/api/wms-barcode.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'pest_has' => 'wms', 'e2e_has' => 'wms']],
        ['tests/Fixtures/wms/gs1-128-corpus.json', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'pest_has' => 'wms', 'e2e_has' => 'wms']],
        // Local frontend unit tests are ignored (not executed by CI; no Pest/E2E group mapping).
        ['tests/frontend-unit/gs1-128.test.mjs', ['full_pest' => false, 'full_e2e' => false, 'ignored_has' => 'tests/frontend-unit/gs1-128.test.mjs']],
        ['app/Services/Manufacturing/BomExploderService.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'manufacturing', 'e2e_has' => 'manufacturing']],
        ['app/Services/Hr/Pph21TerCalculator.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'hr', 'e2e_has' => 'hr-payroll']],
        ['app/Services/Omnichannel/OmnichannelAdapterManager.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'crm', 'e2e_has' => 'crm']],
        ['app/Services/PaymentGateway/PaymentGatewayManager.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'payment-gateways', 'e2e_has' => 'payment-gateways']],
        // Nested Resources/Exports map by module folder; nested Exports keep FULL_PEST.
        ['app/Http/Resources/Accounts/AccountResource.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'accounts', 'e2e_has' => 'accounts']],
        ['app/Http/Resources/CashFlowForecast/CashFlowForecastResource.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'treasury', 'e2e_has' => 'cash-flow-forecast']],
        ['app/Http/Resources/Concerns/ExposesCustomFields.php', ['full_pest' => true, 'full_e2e' => true, 'tier' => 'core']],
        ['app/Exports/CustomFields/CustomFieldDefinitionExport.php', ['full_pest' => true, 'full_e2e' => false, 'tier' => 'core', 'e2e_mode' => 'full', 'pest_has' => 'custom-fields', 'e2e_has' => 'custom-fields']],
        ['database/migrations/2026_01_01_000000_x.php', ['full_pest' => true, 'full_e2e' => true]],
        ['database/seeders/DatabaseSeeder.php', ['full_pest' => true, 'full_e2e' => true]],
        ['database/seeders/CoaSeeder.php', ['full_pest' => true, 'full_e2e' => true, 'tier' => 'core']],
        ['resources/js/components/ui/button.tsx', ['full_pest' => false, 'full_e2e' => true]],
        ['resources/js/components/common/EntityCrudPage.tsx', ['full_pest' => false, 'full_e2e' => true]],
        ['resources/js/utils/columns.tsx', ['full_pest' => false, 'full_e2e' => true]],
        ['resources/js/utils/mobile-card-meta.tsx', ['full_pest' => false, 'full_e2e' => true]],
        ['lang/id.json', ['full_pest' => false, 'full_e2e' => true, 'pest_has' => 'locale']],
        ['lang/id/billing.json', ['full_pest' => false, 'full_e2e' => true, 'pest_has' => 'locale']],
        // Drop-in modular route files map to their module; the loader stays full E2E.
        ['resources/js/route-modules/modules/wms.tsx', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'selective', 'e2e_has' => 'wms', 'mobile_needed' => true]],
        ['resources/js/route-modules/module-routes.tsx', ['full_e2e' => true, 'tier' => 'core']],
        // Unknown drop-in module slug still defaults to full (deny).
        ['resources/js/route-modules/modules/billing.tsx', ['full_pest' => true, 'full_e2e' => true]],
        ['tests/e2e/misc/i18n-shell-id.spec.ts', ['full_pest' => false, 'full_e2e' => false, 'e2e_has' => 'misc']],
        ['resources/js/pages/dashboards/index.tsx', ['pest_has' => 'dashboard', 'e2e_has' => 'dashboards']],
        ['tests/e2e/social-login/x.spec.ts', ['full_e2e' => false]],
        ['app/Console/Commands/Foo.php', ['full_pest' => true, 'full_e2e' => true]],
        // Tier summary (issue #827): docs / module / core.
        ['docs/ci/x.md', ['tier' => 'docs', 'e2e_mode' => 'none', 'mobile_needed' => false]],
        ['app/Actions/Accounts/CreateAccount.php', ['tier' => 'module', 'e2e_mode' => 'selective']],
        ['app/Support/Foo.php', ['tier' => 'core', 'e2e_mode' => 'full']],
        // Code change that resolves to no E2E dir escalates to core (conservative).
        ['app/Models/Unknown.php', ['tier' => 'core', 'e2e_mode' => 'full']],
        // Root build/analysis configs and scripts are always full (no root-config bypass).
        ['.sonarcloud.properties', ['full_pest' => true, 'full_e2e' => true, 'tier' => 'core']],
        ['phpstan.neon', ['full_pest' => true, 'full_e2e' => true, 'tier' => 'core']],
        ['pint.json', ['full_pest' => true, 'full_e2e' => true]],
        ['duster.json', ['full_pest' => true, 'full_e2e' => true]],
        ['tsconfig.json', ['full_pest' => true, 'full_e2e' => true]],
        ['eslint.config.js', ['full_pest' => true, 'full_e2e' => true]],
        ['vite.config.ts', ['full_pest' => true, 'full_e2e' => true]],
        ['capacitor.config.ts', ['full_pest' => true, 'full_e2e' => true]],
        ['scripts/check-date-schemas.sh', ['full_pest' => true, 'full_e2e' => true]],
        // Any other non-ignored root file is default-deny too.
        ['Makefile', ['full_pest' => true, 'full_e2e' => true, 'tier' => 'core']],
        // DTO top-level files and concerns stay full; module folders map to their module.
        ['app/DTOs/TopLevelDto.php', ['full_pest' => true, 'full_e2e' => true, 'tier' => 'core']],
        ['app/DTOs/Concerns/HasFoo.php', ['full_pest' => true, 'full_e2e' => true, 'tier' => 'core']],
        ['app/DTOs/ApPayments/UpdateApPaymentData.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'ap-payments', 'e2e_has' => 'ap-payments']],
        ['app/DTOs/BusinessHealthCheck/BhcDto.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'none', 'pest_has' => 'business-health-check', 'e2e_dirs_empty' => true]],
        // entity-configs/<module>.ts maps to its module instead of the utils/ full E2E blanket.
        ['resources/js/utils/entity-configs/account-mapping.ts', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'account-mappings', 'e2e_has' => 'account-mappings', 'mobile_needed' => true]],
        ['resources/js/utils/entity-configs/unknown-module.ts', ['full_pest' => true, 'full_e2e' => true, 'tier' => 'core']],
        // Pure backend module diff without E2E dirs keeps the module fast path.
        ['app/Actions/BusinessHealthCheck/GenerateBusinessHealthCheckAction.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'none', 'pest_has' => 'business-health-check', 'e2e_dirs_empty' => true, 'mobile_needed' => false]],
        // Frontend module change without E2E dirs still escalates conservatively to core/full.
        ['resources/js/pages/business-health-check/index.tsx', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'core', 'e2e_mode' => 'full', 'e2e_dirs_empty' => true, 'mobile_needed' => true]],
    ];

    // Multi-file cases: [files[], expectations]. Exercises the post-pass and module lang mapping.
    $multi = [
        // Module lang file -> module group + E2E dir, no full flags.
        [['lang/en/pos.json'], ['full_e2e' => false, 'full_pest' => false, 'pest_has' => 'pos', 'e2e_has' => 'pos']],
        [['lang/id/pos.json'], ['full_e2e' => false, 'pest_has' => 'pos', 'e2e_has' => 'pos']],
        // Root lang stays conservative.
        [['lang/en.json'], ['full_e2e' => true, 'pest_has' => 'locale']],
        // Seeders alone are shared (not module-scoped): full E2E + full Pest (audit finding 1).
        [['database/seeders/PermissionSeeder.php'], ['full_e2e' => true, 'full_pest' => true, 'pest_has' => 'permissions']],
        [['database/seeders/MenuSeeder.php'], ['full_e2e' => true, 'full_pest' => true]],
        // Seeder + a module file in the same diff -> narrow.
        [['database/seeders/MenuSeeder.php', 'app/Actions/Accounts/CreateAccount.php'], ['full_e2e' => false, 'full_pest' => false, 'e2e_has' => 'accounts']],
        // routes/api.php + module route file -> module scope, not full.
        [['routes/api.php', 'routes/api/accounts.php'], ['full_e2e' => false, 'full_pest' => false, 'pest_has' => 'accounts', 'e2e_has' => 'accounts']],
        // routes/api.php alone -> conservative full.
        [['routes/api.php'], ['full_e2e' => true, 'full_pest' => true]],
        // routes/api.php + an unrelated page (no route module) -> API-wide edit stays full (audit finding 3).
        [['routes/api.php', 'resources/js/pages/accounts/index.tsx'], ['full_e2e' => true, 'full_pest' => true]],
        // routes/api.php + a route module of another module -> narrow.
        [['routes/api.php', 'routes/api/pos.php'], ['full_e2e' => false, 'full_pest' => false, 'pest_has' => 'pos']],
        // Unmapped blade view escalates to full (audit finding 4).
        [['resources/views/emails/unknown.blade.php'], ['full_e2e' => true, 'full_pest' => true]],
        // recruitment-ui lang maps to the recruitment module, not full (audit finding 6).
        [['lang/en/recruitment-ui.json'], ['full_e2e' => false, 'full_pest' => false, 'pest_has' => 'recruitment']],
        // Shared frontend registry + page file -> module, not full E2E.
        [['resources/js/app-routes.tsx', 'resources/js/pages/accounts/index.tsx'], ['full_e2e' => false, 'e2e_has' => 'accounts']],
        // Shared registry alone -> conservative full E2E.
        [['resources/js/lib/icon-map.ts'], ['full_e2e' => true]],
        [['resources/js/lib/page-help-map.ts'], ['full_e2e' => true]],
        // Guard groups present for any code change, even a narrow module one.
        [['app/Actions/Accounts/CreateAccount.php'], ['full_e2e' => false, 'pest_has' => 'architecture']],
        [['app/Actions/Accounts/CreateAccount.php'], ['pest_has' => 'locale']],
        [['app/Actions/Accounts/CreateAccount.php'], ['pest_has' => 'permissions']],
        // Docs-only change must not pull in guard groups.
        [['docs/ci/x.md'], ['pest_groups_empty' => true]],
        // Drop-in modular permission seeder maps to its module and adds the permissions guard group.
        [
            ['database/seeders/permissions/portal.php'],
            ['full_pest' => false, 'full_e2e' => false, 'pest_has' => 'portal', 'e2e_has' => 'portal', 'mobile_needed' => false],
        ],
        [
            ['database/seeders/permissions/portal.php', 'app/Services/Portal/PortalService.php'],
            ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'selective', 'mobile_needed' => false],
        ],
        // Drop-in modular menu + route module + page stay narrow and need the mobile build.
        [
            ['database/seeders/menus/wms.php', 'resources/js/route-modules/modules/wms.tsx', 'resources/js/pages/wms/index.tsx'],
            ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'wms', 'e2e_has' => 'wms', 'mobile_needed' => true],
        ],
        // Pure PHP backend diff does not need the mobile build.
        [
            ['app/Services/Portal/PortalService.php', 'tests/Feature/Portal/PortalTest.php'],
            ['mobile_needed' => false],
        ],
        [
            ['app/Services/Portal/PortalService.php', 'tests/Feature/Portal/CustomerPortalApiTest.php'],
            ['full_pest' => false, 'full_e2e' => false, 'mobile_needed' => false],
        ],
        // Frontend, Android, and package changes do need the mobile build.
        [
            ['app/Services/Portal/PortalService.php', 'resources/js/pages/portal/login.tsx'],
            ['mobile_needed' => true],
        ],
        [['android/app/src/main/AndroidManifest.xml'], ['mobile_needed' => true]],
        [['package.json'], ['mobile_needed' => true]],
    ];

    foreach ($multi as [$files, $expect]) {
        $result = mapFiles($root, $files, $groups, $dirs);
        $cases[] = [implode(',', $files), $expect, $result];
    }

    foreach ($cases as $case) {
        [$file, $expect] = $case;
        $result = $case[2] ?? mapFiles($root, [$file], $groups, $dirs);
        foreach ($expect as $key => $value) {
            $ok = match (true) {
                $key === 'pest_has' => in_array($value, $result['pest_groups'], true),
                $key === 'e2e_has' => in_array($value, $result['e2e_dirs'], true),
                $key === 'ignored_has' => in_array($value, $result['ignored'], true),
                $key === 'pest_groups_empty' => ($result['pest_groups'] === []) === $value,
                $key === 'e2e_dirs_empty' => ($result['e2e_dirs'] === []) === $value,
                default => $result[$key] === $value,
            };
            if (! $ok) {
                $failures++;
                fwrite(STDERR, "FAIL {$file} [{$key} expected " . json_encode($value) . '] got ' . json_encode($result) . "\n");
            }
        }
    }

    $total = count($cases);
    if ($failures === 0) {
        echo "self-test: OK ({$total} cases)\n";

        return 0;
    }
    echo "self-test: {$failures} failure(s) in {$total} cases\n";

    return 1;
}

if (isset($opts['self-test'])) {
    exit(runSelfTest($root));
}

$groups = scanGroups($root);
$e2eDirs = scanE2EDirs($root);

if (isset($opts['files'])) {
    $raw = file_get_contents($opts['files']);
} else {
    $raw = stream_get_contents(STDIN);
}

$files = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $raw) ?: [])));
if ($files === []) {
    // Empty diff: run nothing (docs/no-op), not FULL.
    echo json_encode(['full_pest' => false, 'full_e2e' => false, 'mobile_needed' => false, 'pest_groups' => [], 'e2e_dirs' => [], 'ignored' => [], 'reasons' => ['no_changes']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

$result = mapFiles($root, $files, $groups, $e2eDirs);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
exit(0);
