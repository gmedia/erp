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
$opts = getopt('', ['files:', 'name-status:', 'git-ref:', 'base-ref:', 'self-test', 'repo:']);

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
    // Isolated Octane/DR/performance paths do not affect CI runtime tests.
    // They remain in INFRA_PATTERNS so attest_tier stays 'infra'.
    '#^docker/compose/docker-compose\.octane-ha\.yml$#',
    '#^docker/compose/octane-lb\.conf$#',
    '#^\.github/workflows/e2e-octane\.yml$#',
    '#^\.github/workflows/dr-backup-restore\.yml$#',
    '#^tests/performance/#',
    '#^LICENSE#',
    '#^CHANGELOG#',
    '#\.(png|jpg|jpeg|svg|gif|webp|ico)$#',
];

// Isolated ops/prod deployment artifacts narrow to the operations Pest group
// instead of FULL_BOTH, but remain in INFRA_PATTERNS (attest_tier stays 'infra').
const OPS_PATTERNS = [
    '#^docker/compose/docker-compose\.prod\.yml$#',
    '#^docker/compose/nginx-prod\.conf$#',
    '#^\.env\.production\.example$#',
    '#^scripts/ops/#',
    '#^docker-compose\.dist\.yml$#',
];

const FULL_BOTH = [
    '#^(bootstrap/|config/|app/Providers/|app/Models/|app/Http/Middleware/)#',
    '#^composer\.(json|lock)$#',
    '#^package(-lock)?\.json$#',
    '#^\.github/workflows/(?!e2e-octane\.yml$|dr-backup-restore\.yml$)#',
    '#^scripts/(?!ops/)#',
    '#^\.sonarcloud\.properties$#',
    '#^phpstan#',
    '#^pint#',
    '#^duster#',
    '#^tsconfig#',
    '#^\.?eslint#',
    '#^vite\.(?:.*\.)?config#',
    '#^capacitor\.config#',
    '#^docker/(?!compose/(?:docker-compose\.prod\.yml|nginx-prod\.conf|docker-compose\.octane-ha\.yml|octane-lb\.conf)$)#',
    '#^docker-compose(?!\.dist\.ya?ml$).*\.ya?ml$#',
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
    // Report route/controller fan out across many report E2E dirs; full E2E is safer.
    '#^routes/api/reports\.php$#',
    '#^app/Http/Controllers/ReportController\.php$#',
    // lib/ holds the shared registries too; those are handled by the post-pass (SHARED_FRONTEND_REGISTRY).
    // hooks/<module>/ subfolders map through MODULE_PATTERNS; top-level hooks stay full.
    '#^resources/js/(?:components/(?:common|ui)/|hooks/(?![a-z0-9-]+/)|layouts/|contexts/|types/)#',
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
const MANDATORY_GROUPS = ['architecture', 'locale', 'permissions', 'route-permission-scan'];

// Cross-cutting guard groups excluded from module-group overlap checks.
const GLOBAL_GUARD_GROUPS = [
    'architecture',
    'locale',
    'permissions',
    'route-permission-scan',
    'migrations',
    'demo-integrity',
    'sample-data-seeders',
    'sales-o2c-demo-seeder',
    'ulid',
    'uploads',
    'security',
    'exports',
    'export-number-format',
];

// Infrastructure changes always require full validation; never attestable.
const INFRA_PATTERNS = [
    '#^\.github/#',
    '#^scripts/#',
    '#^docker/#',
    // Android native project config is mobile-build input, never attestable.
    '#^android/#',
    '#^docker-compose.*\.ya?ml$#',
    '#^Dockerfile$#',
    '#^bootstrap/#',
    '#^\.env#',
    '#^\.git(attributes|modules|ignore)$#',
    '#/\.gitignore$#',
    '#^composer\.(json|lock)$#',
    '#^package(-lock)?\.json$#',
    '#^\.sonarcloud\.properties$#',
    '#^phpstan#',
    '#^phpunit\.xml$#',
    '#^pint#',
    '#^duster#',
    '#^postcss#',
    '#^components\.json$#',
    '#^tsconfig#',
    '#^\.?eslint#',
    '#^vite\.(?:.*\.)?config#',
    '#^capacitor\.config#',
    '#^playwright\.config\.ts$#',
    '#^tests/(TestCase|Pest)\.php$#',
    '#^tests/(Support|Concerns)/#',
    '#^tests/\.(pest|e2e)/#',
    '#^tests/e2e/(global-setup|helpers|shared-test-factories)\.ts$#',
    // Performance suites are isolated but must never be attestable.
    '#^tests/performance/#',
];

const ANDROID_NATIVE_NEEDED_PATTERN = '#^(android/|ios/|capacitor\.config|package(-lock)?\.json$|vite\.(?:.*\.)?config|scripts/copy-mobile-public\.mjs$|\.github/workflows/(?!e2e-octane\.yml$|dr-backup-restore\.yml$)|scripts/ci/)#';

const E2E_SMOKE_SPECS = [
    'tests/e2e/misc/login-dashboard.spec.ts',
    'tests/e2e/misc/i18n-shell-id.spec.ts',
];

const MODULAR_DEMO_SEEDER = '#^database/seeders/demo/(?:[0-9]{2}-)?([a-z0-9-]+)\.php$#';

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

// Explicit per-file exceptions to the hooks/types FULL_E2E default-deny.
// Every entry is verified via rg: all consumer imports stay inside the mapped domain.
const VERIFIED_FRONTEND_FILE_MAP = [
    'resources/js/hooks/useValidateCoretaxBatch.ts' => [
        'pest_groups' => ['coretax-exports', 'tax'],
        'e2e_dirs' => ['coretax-exports'],
    ],
    'resources/js/hooks/useCoretaxBatchDownload.ts' => [
        'pest_groups' => ['coretax-exports', 'tax'],
        'e2e_dirs' => ['coretax-exports'],
    ],
    'resources/js/hooks/useApproveCoretaxTemplateU6.ts' => [
        'pest_groups' => ['coretax-exports', 'tax'],
        'e2e_dirs' => ['coretax-exports'],
    ],
    'resources/js/hooks/useCoretaxExportTemplates.ts' => [
        'pest_groups' => ['coretax-exports', 'tax'],
        'e2e_dirs' => ['coretax-exports'],
    ],
    // types/tax.ts is imported only by tax/coretax pages, components, and hooks.
    'resources/js/types/tax.ts' => [
        'pest_groups' => ['tax', 'coretax-exports'],
        'e2e_dirs' => ['coretax-exports', 'tax-invoices', 'tax-master'],
    ],
    // Data-migration hook/types are consumed only by data-migration UI and tests.
    'resources/js/hooks/useDataMigration.ts' => [
        'pest_groups' => ['data-migration'],
        'e2e_dirs' => ['data-migration'],
    ],
    'resources/js/types/data-migration.ts' => [
        'pest_groups' => ['data-migration'],
        'e2e_dirs' => ['data-migration'],
    ],
];

// Markdown docs read directly by Pest tests must map before IGNORE_PATTERNS drops docs/ and *.md.
// Doc-only diffs keep e2e_mode=none.
const VERIFIED_DOC_FILE_MAP = [
    'docs/user-guide-data-migration.md' => [
        'pest_groups' => ['data-migration'],
        'e2e_dirs' => [],
    ],
    'docs/operations/high-availability-blueprint.md' => [
        'pest_groups' => ['operations'],
        'e2e_dirs' => [],
    ],
    'docs/operations/disaster-recovery-runbook.md' => [
        'pest_groups' => ['operations'],
        'e2e_dirs' => [],
    ],
];

// Native config with no Pest/E2E coverage; still triggers mobile/native build jobs.
const NATIVE_CONFIG_ONLY_PATHS = [
    'android/app/build.gradle' => true,
];

// Paths that can change the web/mobile bundle or its build/infra inputs.
// Pure backend (PHP/Pest) diffs do not need the Android build job.
const MOBILE_NEEDED_PATTERN = '#^(resources/|public/|android/|ios/|lang/|package(-lock)?\.json$|vite\.config\.|capacitor\.config\.|tsconfig|components\.json$|eslint|postcss|\.github/workflows/(?!e2e-octane\.yml$|dr-backup-restore\.yml$)|docker(?!(?:-compose\.dist\.ya?ml|/compose/(?:docker-compose\.(?:prod|octane-ha)\.yml|nginx-prod\.conf|octane-lb\.conf))$)|Dockerfile|scripts/ci/)#';

const MODULE_PATTERNS = [
    '#^app/Actions/([A-Za-z0-9]+)/#',
    '#^app/Domain/([A-Za-z0-9]+)/#',
    '#^app/Services/([A-Za-z0-9]+)/#',
    // Subfolder controllers map by folder name; Api/* keeps basename mapping.
    '#^app/Http/Controllers/(?!Api/|Concerns/)([A-Za-z0-9]+)/[A-Za-z0-9/]+Controller\.php$#',
    '#^app/Http/Controllers/(?:[A-Za-z]+/)?([A-Za-z0-9]+)Controller\.php$#',
    '#^app/Http/Requests/([A-Za-z0-9]+)/#',
    '#^app/Http/Resources/([A-Za-z0-9]+)/#',
    '#^app/Http/Resources/([A-Za-z0-9]+?)(Resource|Collection)?\.php$#',
    '#^app/Exports/([A-Za-z0-9]+)/#',
    '#^app/Exports/([A-Za-z0-9]+?)(Export|Collection|IndexExport)?\.php$#',
    '#^routes/api/([a-z0-9-]+)\.php$#',
    MODULAR_PERMISSION_SEEDER,
    MODULAR_MENU_SEEDER,
    MODULAR_DEMO_SEEDER,
    MODULAR_ROUTE_MODULE,
    '#^resources/js/pages/([a-z0-9-]+)/#',
    '#^resources/js/components/([a-z0-9-]+)/#',
    '#^resources/js/hooks/([a-z0-9-]+)/#',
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
        // dashboard <-> dashboards; recruitment-ui (lang/en/recruitment-ui.json) -> recruitment (same module).
        'dashboard' => ['dashboards'],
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
        'sales' => [
            'sales-orders', 'projects', 'subscriptions', 'customer-invoices',
            'sales-quotations', 'sales-returns',
        ],
        // Treasury service/resources span cash flow forecast, petty cash, advances/claims.
        'treasury' => ['cash-flow-forecast', 'petty-cash', 'treasury-advances-claims'],
        // WMS services (lot/bin allocation, pick waves) are also used by stock flows and POS/manufacturing.
        'wms' => [
            'wms', 'manufacturing', 'goods-receipts', 'delivery-orders', 'pos',
            'stock-movements', 'stock-transfers', 'stock-adjustments',
            'sales-returns', 'supplier-returns',
            'lot-serial', 'landed-costs', 'reorder-points',
            'inventory-stocktakes', 'stock-monitor',
        ],
        // WMS barcode/label controllers and route file belong to the shared WMS module.
        'wms-barcode' => ['wms'],
        'wms-barcode-lookup' => ['wms'],
        'wms-label' => ['wms'],
        // Manufacturing UI subfolders and process-manufacturing outputs lang file belong to Manufacturing.
        'boms' => ['manufacturing'],
        'production-orders' => ['manufacturing'],
        'manufacturing-outputs' => ['manufacturing'],
        // Drop-in demo seeders whose slug differs from their module group.
        'psak73-leases' => ['leases'],
        'mes-and-eco' => ['mes', 'plm-eco'],
        'process-mfg-outputs' => ['manufacturing'],
        // Lease contract controller belongs to the Leases module.
        'lease-contract' => ['leases'],
        // GL scale (50M-row GL) route/controller/service and fixtures use the general-ledger group.
        'accounting' => ['general-ledger', 'general-ledger-report'],
        'gl-scale' => ['general-ledger', 'general-ledger-report'],
        'gl-scale-cursor' => ['general-ledger'],
        'scale' => ['general-ledger'],
        // Scoped API keys live under the Webhooks API Pest group and the admin E2E dir.
        'api-key' => ['webhooks-api', 'admin'],
        'api-keys' => ['webhooks-api', 'admin'],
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

/**
 * @param  list<string>  $args
 * @return array{code:int,out:string,err:string}
 */
function affectedGitRun(string $root, array $args): array
{
    $command = array_merge(['git', '-C', $root], $args);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes);
    if (! is_resource($process)) {
        return ['code' => -1, 'out' => '', 'err' => 'proc_open failed'];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) ?: '';
    $err = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);

    return ['code' => $code, 'out' => $out, 'err' => $err];
}

function affectedGitShowFile(string $root, string $ref, string $path): ?string
{
    if ($ref === '' || $path === '') {
        return null;
    }
    $result = affectedGitRun($root, ['show', $ref . ':' . $path]);

    return $result['code'] === 0 ? $result['out'] : null;
}

function affectedReadFileAt(string $root, string $path, string $gitRef = ''): ?string
{
    if ($gitRef !== '') {
        return affectedGitShowFile($root, $gitRef, $path);
    }
    $full = $root . '/' . $path;

    return is_file($full) ? (file_get_contents($full) ?: null) : null;
}

/**
 * @return list<string>|null
 */
function affectedGitLsTree(string $root, string $ref, string $dir): ?array
{
    $result = affectedGitRun($root, ['ls-tree', '-r', '--name-only', $ref, '--', $dir]);
    if ($result['code'] !== 0) {
        return null;
    }
    $paths = [];
    foreach (preg_split('/\R/', $result['out']) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '') {
            $paths[] = $line;
        }
    }

    return $paths;
}

/**
 * @param  list<string>  $pathspecs
 * @return list<string>|null
 */
function affectedGitGrep(string $root, string $ref, string $pattern, array $pathspecs): ?array
{
    $args = array_merge(['grep', '-h', '-E', $pattern, $ref, '--'], $pathspecs);
    $result = affectedGitRun($root, $args);
    if ($result['code'] === 1) {
        return [];
    }
    if ($result['code'] !== 0) {
        return null;
    }
    $lines = [];
    foreach (preg_split('/\R/', $result['out']) ?: [] as $line) {
        if ($line !== '') {
            $lines[] = $line;
        }
    }

    return $lines;
}

/**
 * @return array<string, bool>
 */
function affectedBaselineMigrationBasenames(string $root, string $baseRef): array
{
    static $cache = [];
    $key = $root . "\0" . $baseRef;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $names = [];
    if ($baseRef !== '') {
        $paths = affectedGitLsTree($root, $baseRef, 'database/migrations');
        if ($paths === null) {
            return $cache[$key] = [];
        }
        foreach ($paths as $path) {
            if (str_ends_with($path, '.php')) {
                $names[basename($path, '.php')] = true;
            }
        }
    } else {
        foreach (glob($root . '/database/migrations/*.php') ?: [] as $file) {
            $names[basename($file, '.php')] = true;
        }
    }

    return $cache[$key] = $names;
}

/**
 * @return array<string, bool>
 */
function affectedBaselineMigrationTables(string $root, string $baseRef): array
{
    static $cache = [];
    $key = $root . "\0" . $baseRef;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $tables = [];
    $contents = [];
    if ($baseRef !== '') {
        $paths = affectedGitLsTree($root, $baseRef, 'database/migrations');
        if ($paths === null) {
            return $cache[$key] = [];
        }
        foreach ($paths as $path) {
            if (! str_ends_with($path, '.php')) {
                continue;
            }
            $content = affectedGitShowFile($root, $baseRef, $path);
            if ($content !== null) {
                $contents[] = $content;
            }
        }
    } else {
        foreach (glob($root . '/database/migrations/*.php') ?: [] as $file) {
            $contents[] = (string) file_get_contents($file);
        }
    }
    foreach ($contents as $content) {
        if (preg_match_all('#Schema::create\s*\(\s*[\'"]([A-Za-z0-9_]+)[\'"]#', $content, $m)) {
            foreach ($m[1] as $table) {
                $tables[$table] = true;
            }
        }
    }

    return $cache[$key] = $tables;
}

/**
 * @return array<string, bool>
 */
function affectedBaselinePermissionNames(string $root, string $baseRef): array
{
    static $cache = [];
    $key = $root . "\0" . $baseRef;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $names = [];
    $contents = [];
    if ($baseRef !== '') {
        $paths = affectedGitLsTree($root, $baseRef, 'database/seeders');
        if ($paths === null) {
            return $cache[$key] = [];
        }
        foreach ($paths as $path) {
            if ($path === 'database/seeders/PermissionSeeder.php' || preg_match('#^database/seeders/permissions/[^/]+\.php$#', $path) === 1) {
                $content = affectedGitShowFile($root, $baseRef, $path);
                if ($content !== null) {
                    $contents[] = $content;
                }
            }
        }
    } else {
        $files = array_merge(
            is_file($root . '/database/seeders/PermissionSeeder.php') ? [$root . '/database/seeders/PermissionSeeder.php'] : [],
            glob($root . '/database/seeders/permissions/*.php') ?: [],
        );
        foreach ($files as $file) {
            $contents[] = (string) file_get_contents($file);
        }
    }
    foreach ($contents as $content) {
        if (preg_match_all('/[\'"]name[\'"]\s*=>\s*[\'"]([^\'"]+)[\'"]/', $content, $m)) {
            foreach ($m[1] as $name) {
                $names[$name] = true;
            }
        }
    }

    return $cache[$key] = $names;
}

/**
 * @return array<string, bool>
 */
function affectedBaselineCommandSignatures(string $root, string $baseRef): array
{
    static $cache = [];
    $key = $root . "\0" . $baseRef;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $signatures = [];
    $contents = [];
    if ($baseRef !== '') {
        $paths = affectedGitLsTree($root, $baseRef, 'app/Console/Commands');
        if ($paths === null) {
            return $cache[$key] = [];
        }
        foreach ($paths as $path) {
            if (! str_ends_with($path, '.php')) {
                continue;
            }
            $content = affectedGitShowFile($root, $baseRef, $path);
            if ($content !== null) {
                $contents[] = $content;
            }
        }
    } else {
        foreach (glob($root . '/app/Console/Commands/*.php') ?: [] as $file) {
            $contents[] = (string) file_get_contents($file);
        }
    }
    foreach ($contents as $content) {
        if (preg_match_all('/\$signature\s*=\s*[\'"]([^\'"]+)[\'"]/', $content, $m)) {
            foreach ($m[1] as $signature) {
                $parts = preg_split('/\s+/', trim($signature)) ?: [];
                if (($parts[0] ?? '') !== '') {
                    $signatures[$parts[0]] = true;
                }
            }
        }
    }

    return $cache[$key] = $signatures;
}

/**
 * @return list<array{id:?int,text:string}>
 */
function affectedTokens(string $code): array
{
    $tokens = [];
    foreach (token_get_all($code) as $token) {
        if (is_array($token)) {
            if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $tokens[] = ['id' => $token[0], 'text' => $token[1]];
        } else {
            $tokens[] = ['id' => null, 'text' => $token];
        }
    }

    return $tokens;
}

/**
 * @param  list<array{id:?int,text:string}>  $tokens
 * @return array{imports:list<string>,valid:bool,skip:array<int,bool>}
 */
function affectedParseUseImports(array $tokens): array
{
    $imports = [];
    $skip = [];
    $valid = true;
    $depth = 0;
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if ($token['text'] === '{') {
            $depth++;

            continue;
        }
        if ($token['text'] === '}') {
            $depth = max(0, $depth - 1);

            continue;
        }
        if ($token['id'] !== T_USE || $depth !== 0) {
            continue;
        }
        $start = $i;
        $current = '';
        $afterAs = false;
        $j = $i + 1;
        for (; $j < $count; $j++) {
            $inner = $tokens[$j];
            $skip[$j] = true;
            if ($inner['text'] === ';') {
                break;
            }
            if ($inner['id'] === T_FUNCTION || $inner['id'] === T_CONST) {
                $valid = false;

                continue;
            }
            if ($inner['id'] === T_AS) {
                $afterAs = true;

                continue;
            }
            if ($afterAs) {
                if ($inner['id'] === T_STRING) {
                    $afterAs = false;
                }

                continue;
            }
            if ($inner['text'] === ',') {
                if ($current !== '') {
                    $imports[] = ltrim($current, '\\');
                    $current = '';
                }

                continue;
            }
            if ($inner['text'] === '{' || $inner['text'] === '}') {
                $valid = false;

                continue;
            }
            if (in_array($inner['id'], [T_STRING, T_NS_SEPARATOR, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) || $inner['text'] === '\\') {
                $current .= $inner['text'];
            } else {
                $valid = false;
            }
        }
        if ($current !== '') {
            $imports[] = ltrim($current, '\\');
        }
        $skip[$start] = true;
        if ($j < $count) {
            $skip[$j] = true;
            $i = $j;
        }
    }

    return ['imports' => array_values(array_unique($imports)), 'valid' => $valid, 'skip' => $skip];
}

/**
 * @param  list<array{id:?int,text:string}>  $tokens
 * @return list<array{name:string,params:list<array{id:?int,text:string}>,body:?list<array{id:?int,text:string}>,body_non_empty:bool,promoted:bool}>
 */
function affectedFindMethods(array $tokens): array
{
    $methods = [];
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if ($tokens[$i]['id'] !== T_FUNCTION) {
            continue;
        }
        $j = $i + 1;
        if ($j < $count && $tokens[$j]['text'] === '&') {
            $j++;
        }
        if ($j >= $count || $tokens[$j]['id'] !== T_STRING) {
            continue;
        }
        $name = $tokens[$j]['text'];
        $j++;
        if ($j >= $count || $tokens[$j]['text'] !== '(') {
            continue;
        }
        $paramStart = $j + 1;
        $parenDepth = 1;
        $j++;
        for (; $j < $count && $parenDepth > 0; $j++) {
            if ($tokens[$j]['text'] === '(') {
                $parenDepth++;
            } elseif ($tokens[$j]['text'] === ')') {
                $parenDepth--;
            }
        }
        $paramEnd = $j - 1;
        $params = array_slice($tokens, $paramStart, max(0, $paramEnd - $paramStart));
        $body = null;
        $bodyNonEmpty = false;
        for (; $j < $count; $j++) {
            if ($tokens[$j]['text'] === ';') {
                break;
            }
            if ($tokens[$j]['text'] === '{') {
                $braceDepth = 1;
                $bodyStart = $j + 1;
                $j++;
                for (; $j < $count && $braceDepth > 0; $j++) {
                    if ($tokens[$j]['text'] === '{') {
                        $braceDepth++;
                    } elseif ($tokens[$j]['text'] === '}') {
                        $braceDepth--;
                    }
                }
                $body = array_slice($tokens, $bodyStart, max(0, ($j - 1) - $bodyStart));
                foreach ($body as $bodyToken) {
                    if ($bodyToken['text'] !== ';') {
                        $bodyNonEmpty = true;

                        break;
                    }
                }

                break;
            }
        }
        $promoted = false;
        $nested = 0;
        foreach ($params as $paramToken) {
            if (in_array($paramToken['text'], ['(', '[', '{'], true)) {
                $nested++;

                continue;
            }
            if (in_array($paramToken['text'], [')', ']', '}'], true)) {
                $nested = max(0, $nested - 1);

                continue;
            }
            if ($nested === 0 && in_array($paramToken['id'], [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY], true)) {
                $promoted = true;
            }
        }
        $methods[] = [
            'name' => $name,
            'params' => $params,
            'body' => $body,
            'body_non_empty' => $bodyNonEmpty,
            'promoted' => $promoted,
        ];
        $i = $j - 1;
    }

    return $methods;
}

/**
 * @param  list<array{id:?int,text:string}>  $paramTokens
 * @return list<string|null>
 */
function affectedParamTypes(array $paramTokens): array
{
    $segments = [];
    $current = [];
    $depth = 0;
    foreach ($paramTokens as $token) {
        if (in_array($token['text'], ['(', '[', '{'], true)) {
            $depth++;
        } elseif (in_array($token['text'], [')', ']', '}'], true)) {
            $depth = max(0, $depth - 1);
        }
        if ($token['text'] === ',' && $depth === 0) {
            $segments[] = $current;
            $current = [];

            continue;
        }
        $current[] = $token;
    }
    if ($current !== []) {
        $segments[] = $current;
    }
    $types = [];
    foreach ($segments as $segment) {
        $varIndex = null;
        foreach ($segment as $idx => $token) {
            if ($token['id'] === T_VARIABLE) {
                $varIndex = $idx;

                break;
            }
        }
        if ($varIndex === null) {
            $types[] = null;

            continue;
        }
        $type = '';
        $invalid = false;
        for ($k = 0; $k < $varIndex; $k++) {
            $token = $segment[$k];
            if ($token['text'] === '?') {
                continue;
            }
            if ($token['text'] === '|' || $token['text'] === '&') {
                $invalid = true;

                break;
            }
            if (in_array($token['id'], [T_STRING, T_NS_SEPARATOR, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) || $token['text'] === '\\') {
                $type .= $token['text'];
            }
        }
        $types[] = ($invalid || $type === '') ? null : $type;
    }

    return $types;
}

/**
 * @param  list<string>  $imports
 */
function affectedResolveClassName(string $type, array $imports): ?string
{
    $type = ltrim($type, '?');
    if ($type === '' || str_contains($type, '|') || str_contains($type, '&')) {
        return null;
    }
    if (str_starts_with($type, '\\')) {
        return ltrim($type, '\\');
    }
    if (str_starts_with($type, 'App\\')) {
        return $type;
    }
    if (! str_contains($type, '\\')) {
        foreach ($imports as $import) {
            $parts = explode('\\', $import);
            if (end($parts) === $type) {
                return $import;
            }
        }

        return null;
    }

    return null;
}

function affectedDecodeStringLiteral(string $literal): ?string
{
    $length = strlen($literal);
    if ($length < 2) {
        return null;
    }
    $quote = $literal[0];
    if (($quote !== '\'' && $quote !== '"') || $literal[$length - 1] !== $quote) {
        return null;
    }
    $body = substr($literal, 1, -1);
    if ($quote === '"' && (str_contains($body, '$') || str_contains($body, '{'))) {
        return null;
    }
    $result = '';
    $len = strlen($body);
    for ($i = 0; $i < $len; $i++) {
        if ($body[$i] === '\\' && $i + 1 < $len) {
            $next = $body[$i + 1];
            if ($quote === '\'' && ($next === '\\' || $next === '\'')) {
                $result .= $next;
                $i++;

                continue;
            }
            if ($quote === '"') {
                $decoded = stripcslashes('\\' . $next);
                $result .= $decoded;
                $i++;

                continue;
            }
        }
        $result .= $body[$i];
    }

    return $result;
}

/**
 * @param  list<array{id:?int,text:string}>  $tokens
 * @return array<string, list<array{id:?int,text:string}>>|null
 */
function affectedParseArrayEntries(array $tokens): ?array
{
    $entries = [];
    $count = count($tokens);
    $segment = [];
    $depth = 0;
    $segments = [];
    foreach ($tokens as $token) {
        if (in_array($token['text'], ['(', '[', '{'], true)) {
            $depth++;
        } elseif (in_array($token['text'], [')', ']', '}'], true)) {
            $depth = max(0, $depth - 1);
        }
        if ($token['text'] === ',' && $depth === 0) {
            $segments[] = $segment;
            $segment = [];

            continue;
        }
        $segment[] = $token;
    }
    if ($segment !== []) {
        $segments[] = $segment;
    }
    foreach ($segments as $seg) {
        if ($seg === []) {
            continue;
        }
        $arrow = null;
        $localDepth = 0;
        foreach ($seg as $idx => $token) {
            if (in_array($token['text'], ['(', '[', '{'], true)) {
                $localDepth++;
            } elseif (in_array($token['text'], [')', ']', '}'], true)) {
                $localDepth = max(0, $localDepth - 1);
            } elseif ($token['id'] === T_DOUBLE_ARROW && $localDepth === 0) {
                $arrow = $idx;

                break;
            }
        }
        if ($arrow === null || $arrow === 0) {
            return null;
        }
        $keyTokens = array_slice($seg, 0, $arrow);
        if (count($keyTokens) !== 1 || $keyTokens[0]['id'] !== T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }
        $key = affectedDecodeStringLiteral($keyTokens[0]['text']);
        if ($key === null) {
            return null;
        }
        $entries[$key] = array_slice($seg, $arrow + 1);
    }

    return $entries;
}

/**
 * @param  list<array{id:?int,text:string}>  $tokens
 * @return array<string, list<array{id:?int,text:string}>>|null
 */
function affectedExtractReturnArrayEntries(array $tokens): ?array
{
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if ($tokens[$i]['id'] !== T_RETURN) {
            continue;
        }
        $j = $i + 1;
        if ($j >= $count || $tokens[$j]['text'] !== '[') {
            return null;
        }
        $depth = 1;
        $start = $j + 1;
        $j++;
        for (; $j < $count && $depth > 0; $j++) {
            if ($tokens[$j]['text'] === '[') {
                $depth++;
            } elseif ($tokens[$j]['text'] === ']') {
                $depth--;
            }
        }
        if ($depth !== 0) {
            return null;
        }
        $inner = array_slice($tokens, $start, max(0, ($j - 1) - $start));

        return affectedParseArrayEntries($inner);
    }

    return null;
}

function affectedTokenSignature(array $tokens): string
{
    return implode("\x1f", array_map(static fn (array $t): string => $t['text'], $tokens));
}

/**
 * @return array<string, list<array{id:?int,text:string}>>|null
 */
function affectedParseNestedArrayValue(array $valueTokens): ?array
{
    if ($valueTokens === [] || $valueTokens[0]['text'] !== '[') {
        return null;
    }
    $last = count($valueTokens) - 1;
    if ($last < 1 || $valueTokens[$last]['text'] !== ']') {
        return null;
    }
    $inner = array_slice($valueTokens, 1, $last - 1);

    return affectedParseArrayEntries($inner);
}

function affectedIsAdditiveConfigUploads(string $baseCode, string $newCode): bool
{
    $baseTokens = affectedTokens($baseCode);
    $newTokens = affectedTokens($newCode);
    $baseEntries = affectedExtractReturnArrayEntries($baseTokens);
    $newEntries = affectedExtractReturnArrayEntries($newTokens);
    if ($baseEntries === null || $newEntries === null) {
        return false;
    }
    $baseKeys = array_keys($baseEntries);
    $newKeys = array_keys($newEntries);
    sort($baseKeys);
    sort($newKeys);
    if ($baseKeys !== $newKeys) {
        return false;
    }
    foreach ($baseEntries as $key => $baseValueTokens) {
        if ($key === 'purposes') {
            $basePurposes = affectedParseNestedArrayValue($baseValueTokens);
            $newPurposes = affectedParseNestedArrayValue($newEntries[$key] ?? []);
            if ($basePurposes === null || $newPurposes === null) {
                return false;
            }
            foreach ($basePurposes as $purposeKey => $purposeValueTokens) {
                if (! array_key_exists($purposeKey, $newPurposes)) {
                    return false;
                }
                if (affectedTokenSignature($purposeValueTokens) !== affectedTokenSignature($newPurposes[$purposeKey])) {
                    return false;
                }
            }

            continue;
        }
        if (affectedTokenSignature($baseValueTokens) !== affectedTokenSignature($newEntries[$key])) {
            return false;
        }
    }

    return true;
}

function affectedIsAdditiveLineSubsequence(string $baseCode, string $newCode): bool
{
    $normalize = static function (string $code): array {
        $lines = [];
        foreach (preg_split('/\R/', $code) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || preg_match('#^(?://|\#|/\*|\*|\*/)#', $trimmed)) {
                continue;
            }
            $lines[] = $trimmed;
        }

        return $lines;
    };
    $baseLines = $normalize($baseCode);
    $newLines = $normalize($newCode);
    $newIndex = 0;
    foreach ($baseLines as $baseLine) {
        $found = false;
        while ($newIndex < count($newLines)) {
            if ($newLines[$newIndex] === $baseLine) {
                $found = true;
                $newIndex++;

                break;
            }
            $newIndex++;
        }
        if (! $found) {
            return false;
        }
    }

    return true;
}

/**
 * @param  array<mixed>  $base
 * @param  array<mixed>  $new
 */
function affectedIsAdditiveJson(array $base, array $new): bool
{
    foreach ($base as $key => $value) {
        if (! array_key_exists($key, $new)) {
            return false;
        }
        if (is_array($value)) {
            if (! is_array($new[$key]) || ! affectedIsAdditiveJson($value, $new[$key])) {
                return false;
            }
        } elseif ($new[$key] !== $value) {
            return false;
        }
    }

    return true;
}

function affectedHasForbiddenPhpTokens(array $tokens, array $skip, bool $rejectAppModels = true): bool
{
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (isset($skip[$i])) {
            continue;
        }
        $token = $tokens[$i];
        if ($token['id'] === T_EVAL || $token['text'] === '`') {
            return true;
        }
        if (in_array($token['id'], [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
            return true;
        }
        if ($token['text'] === 'Artisan') {
            return true;
        }
        if ($rejectAppModels && in_array($token['id'], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && str_contains($token['text'], 'App\\')) {
            return true;
        }
        if (in_array($token['text'], ['DB', 'Artisan'], true) && ($tokens[$i + 1]['text'] ?? '') === '::') {
            return true;
        }
    }

    return false;
}

/**
 * @param  list<array{id:?int,text:string}>  $tokens
 * @param  array<int, bool>  $skip
 * @return array{ok:bool,reason:string,tables:list<string>}
 */
function affectedValidateNewTableMigration(array $tokens, array $skip, array $baselineTables): array
{
    $methods = affectedFindMethods($tokens);
    $up = null;
    $down = null;
    foreach ($methods as $method) {
        if ($method['name'] === 'up') {
            $up = $method;
        } elseif ($method['name'] === 'down') {
            $down = $method;
        }
    }
    if ($up === null || $down === null || $up['body'] === null || $down['body'] === null) {
        return ['ok' => false, 'reason' => 'missing_up_down', 'tables' => []];
    }
    $inspect = static function (array $body, string $mode, array $created) use ($baselineTables): array {
        $tables = [];
        $count = count($body);
        $hasCall = false;
        for ($i = 0; $i < $count; $i++) {
            $token = $body[$i];
            if ($token['id'] === T_NEW || $token['id'] === T_USE) {
                return ['ok' => false, 'reason' => 'forbidden_statement', 'tables' => []];
            }
            if ($token['id'] === T_VARIABLE && $token['text'] === '$this') {
                return ['ok' => false, 'reason' => 'forbidden_this', 'tables' => []];
            }
            $isName = in_array($token['id'], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true);
            if ($isName && ($body[$i + 1]['text'] ?? '') === '::') {
                $left = $token['text'];
                $method = $body[$i + 2]['text'] ?? '';
                if ($left !== 'Schema') {
                    return ['ok' => false, 'reason' => 'forbidden_static_call', 'tables' => []];
                }
                $allowed = $mode === 'up' ? ['create'] : ['dropIfExists', 'drop'];
                if (! in_array($method, $allowed, true)) {
                    return ['ok' => false, 'reason' => 'forbidden_schema_method', 'tables' => []];
                }
                if (($body[$i + 3]['text'] ?? '') !== '(') {
                    return ['ok' => false, 'reason' => 'invalid_call', 'tables' => []];
                }
                $arg = $body[$i + 4] ?? null;
                if ($arg === null || $arg['id'] !== T_CONSTANT_ENCAPSED_STRING) {
                    return ['ok' => false, 'reason' => 'non_literal_table', 'tables' => []];
                }
                $table = affectedDecodeStringLiteral($arg['text']);
                if ($table === null || preg_match('/\A[a-z0-9_]+\z/', $table) !== 1) {
                    return ['ok' => false, 'reason' => 'invalid_table_name', 'tables' => []];
                }
                $after = $body[$i + 5]['text'] ?? '';
                if ($mode === 'up') {
                    if ($after !== ',') {
                        return ['ok' => false, 'reason' => 'missing_callback', 'tables' => []];
                    }
                    if (isset($baselineTables[$table])) {
                        return ['ok' => false, 'reason' => 'existing_table', 'tables' => []];
                    }
                    if (isset($tables[$table])) {
                        return ['ok' => false, 'reason' => 'duplicate_table', 'tables' => []];
                    }
                    $tables[$table] = true;
                } else {
                    if ($after !== ')') {
                        return ['ok' => false, 'reason' => 'invalid_drop_call', 'tables' => []];
                    }
                    if (! isset($created[$table])) {
                        return ['ok' => false, 'reason' => 'drop_unknown_table', 'tables' => []];
                    }
                    $tables[$table] = true;
                }
                $hasCall = true;
                $i += 4;

                continue;
            }
            if ($isName && ($body[$i + 1]['text'] ?? '') === '(') {
                $prev = $body[$i - 1]['text'] ?? '';
                if (! in_array($prev, ['->', '?->', '::'], true)) {
                    return ['ok' => false, 'reason' => 'forbidden_function_call', 'tables' => []];
                }
            }
        }
        if (! $hasCall) {
            return ['ok' => false, 'reason' => 'no_schema_call', 'tables' => []];
        }

        return ['ok' => true, 'reason' => 'ok', 'tables' => array_keys($tables)];
    };
    $upResult = $inspect($up['body'], 'up', []);
    if (! $upResult['ok']) {
        return ['ok' => false, 'reason' => $upResult['reason'], 'tables' => []];
    }
    $created = array_fill_keys($upResult['tables'], true);
    $downResult = $inspect($down['body'], 'down', $created);
    if (! $downResult['ok']) {
        return ['ok' => false, 'reason' => $downResult['reason'], 'tables' => []];
    }

    return ['ok' => true, 'reason' => 'ok', 'tables' => $upResult['tables']];
}

/**
 * @param  list<array{id:?int,text:string}>  $tokens
 * @param  array<int, bool>  $skip
 * @return array{ok:bool,reason:string}
 */
function affectedValidatePermissionMigration(array $tokens, array $skip, array $baselinePermissions, bool $hasPermissionSeederChange): array
{
    if (! $hasPermissionSeederChange) {
        return ['ok' => false, 'reason' => 'missing_permission_seeder_change'];
    }
    $methods = affectedFindMethods($tokens);
    $up = null;
    $down = null;
    foreach ($methods as $method) {
        if ($method['name'] === 'up') {
            $up = $method;
        } elseif ($method['name'] === 'down') {
            $down = $method;
        }
    }
    if ($up === null || $down === null || $up['body'] === null || $down['body'] === null) {
        return ['ok' => false, 'reason' => 'missing_up_down'];
    }
    $allowedInstanceMethods = ['query', 'updateOrCreate', 'firstOrCreate', 'where', 'whereIn', 'delete'];
    $allowedFunctions = ['array_keys', 'array_values', 'array_merge', 'in_array', 'count', 'sprintf', 'max', 'min', 'is_array', 'str_contains'];
    $count = count($tokens);
    $depth = 0;
    for ($i = 0; $i < $count; $i++) {
        if (isset($skip[$i])) {
            continue;
        }
        $token = $tokens[$i];
        if ($token['text'] === '{') {
            $depth++;
        } elseif ($token['text'] === '}') {
            $depth = max(0, $depth - 1);
        }
        if ($token['id'] === T_NEW) {
            $nextId = $tokens[$i + 1]['id'] ?? null;
            if (! ($depth === 0 && $nextId === T_CLASS)) {
                return ['ok' => false, 'reason' => 'forbidden_new'];
            }
        }
        if ($token['id'] === T_USE) {
            return ['ok' => false, 'reason' => 'forbidden_use'];
        }
        if ($token['id'] === T_VARIABLE && $token['text'] === '$this') {
            return ['ok' => false, 'reason' => 'forbidden_this'];
        }
        if (($token['text'] === 'DB' || $token['text'] === 'Schema') && ($tokens[$i + 1]['text'] ?? '') === '::') {
            return ['ok' => false, 'reason' => 'forbidden_static_call'];
        }
        $isName = in_array($token['id'], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true);
        if ($isName && ($tokens[$i + 1]['text'] ?? '') === '::') {
            $left = $token['text'];
            $method = $tokens[$i + 2]['text'] ?? '';
            if ($left === 'self' || $left === 'static') {
                if (($tokens[$i + 3]['text'] ?? '') === '(') {
                    return ['ok' => false, 'reason' => 'forbidden_self_call'];
                }

                continue;
            }
            if ($left !== 'Permission') {
                return ['ok' => false, 'reason' => 'forbidden_static_call'];
            }
            if (! in_array($method, $allowedInstanceMethods, true)) {
                return ['ok' => false, 'reason' => 'forbidden_permission_method'];
            }

            continue;
        }
        if (($token['text'] === '->' || $token['text'] === '?->') && in_array($tokens[$i + 1]['id'] ?? null, [T_STRING], true) && ($tokens[$i + 2]['text'] ?? '') === '(') {
            $method = $tokens[$i + 1]['text'];
            if (! in_array($method, $allowedInstanceMethods, true)) {
                return ['ok' => false, 'reason' => 'forbidden_permission_method'];
            }

            continue;
        }
        if ($isName && ($tokens[$i + 1]['text'] ?? '') === '(') {
            $prev = $tokens[$i - 1]['text'] ?? '';
            $prevId = $tokens[$i - 1]['id'] ?? null;
            if (! in_array($prev, ['->', '?->', '::'], true) && ! in_array($prevId, [T_FUNCTION, T_FN], true)) {
                if (! in_array($token['text'], $allowedFunctions, true)) {
                    return ['ok' => false, 'reason' => 'forbidden_function_call'];
                }
            }
        }
    }
    $reserved = [
        'name' => true, 'display_name' => true, 'parent_id' => true, 'parent' => true,
        'children' => true, 'child' => true, 'id' => true, 'created_at' => true,
        'updated_at' => true, 'query' => true, 'updateorcreate' => true,
        'firstorcreate' => true, 'where' => true, 'wherein' => true, 'delete' => true,
        'permissions' => true, 'migration' => true, 'self' => true, 'parent' => true,
        'array' => true, 'bool' => true, 'int' => true, 'void' => true,
        'string' => true, 'true' => true, 'false' => true, 'null' => true,
    ];
    $candidates = [];
    foreach ($tokens as $i => $token) {
        if (isset($skip[$i]) || $token['id'] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }
        $value = affectedDecodeStringLiteral($token['text']);
        if ($value === null) {
            continue;
        }
        if (preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)*\z/', $value) !== 1 || strlen($value) < 4) {
            continue;
        }
        if (isset($reserved[strtolower($value)])) {
            continue;
        }
        $candidates[$value] = true;
    }
    if ($candidates === []) {
        return ['ok' => false, 'reason' => 'no_permission_names'];
    }
    foreach (array_keys($candidates) as $name) {
        if (isset($baselinePermissions[$name])) {
            return ['ok' => false, 'reason' => 'existing_permission'];
        }
    }

    return ['ok' => true, 'reason' => 'ok'];
}

function affectedValidateModelFile(array $tokens, array $baselineTables): array
{
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if ($token['text'] === 'ObservedBy' || str_contains($token['text'], 'ObservedBy')) {
            return ['ok' => false, 'reason' => 'observed_by'];
        }
        if ($token['id'] === T_VARIABLE && $token['text'] === '$table' && ($tokens[$i + 1]['text'] ?? '') === '=') {
            $valueToken = $tokens[$i + 2] ?? null;
            if ($valueToken === null || $valueToken['id'] !== T_CONSTANT_ENCAPSED_STRING) {
                return ['ok' => false, 'reason' => 'non_literal_table'];
            }
            $table = affectedDecodeStringLiteral($valueToken['text']);
            if ($table === null) {
                return ['ok' => false, 'reason' => 'invalid_table'];
            }
            if (isset($baselineTables[$table])) {
                return ['ok' => false, 'reason' => 'existing_table'];
            }
        }
    }

    return ['ok' => true, 'reason' => 'ok'];
}

/**
 * @param  array<string, bool>  $addedFiles
 * @return array{ok:bool,reason:string,events:list<string>}
 */
function affectedValidateListenerFile(array $tokens, array $addedFiles): array
{
    $imports = affectedParseUseImports($tokens);
    $methods = affectedFindMethods($tokens);
    $handlers = [];
    foreach ($methods as $method) {
        if ($method['name'] === 'subscribe') {
            return ['ok' => false, 'reason' => 'subscribe_method', 'events' => []];
        }
        if ($method['name'] === '__invoke' || str_starts_with($method['name'], 'handle')) {
            $handlers[] = $method;
        }
    }
    if ($handlers === []) {
        return ['ok' => false, 'reason' => 'missing_handler', 'events' => []];
    }
    $events = [];
    foreach ($handlers as $handler) {
        $types = affectedParamTypes($handler['params']);
        if ($types === []) {
            return ['ok' => false, 'reason' => 'missing_event_param', 'events' => []];
        }
        foreach ($types as $type) {
            if ($type === null) {
                return ['ok' => false, 'reason' => 'untyped_param', 'events' => []];
            }
            $resolved = affectedResolveClassName($type, $imports['imports']);
            if ($resolved === null || ! str_starts_with($resolved, 'App\\Events\\')) {
                return ['ok' => false, 'reason' => 'not_event_class', 'events' => []];
            }
            $relative = substr($resolved, strlen('App\\Events\\'));
            $eventPath = 'app/Events/' . str_replace('\\', '/', $relative) . '.php';
            if (preg_match('#\Aapp/Events/[A-Za-z0-9/]+\.php\z#', $eventPath) !== 1 || ! isset($addedFiles[$eventPath])) {
                return ['ok' => false, 'reason' => 'event_not_added', 'events' => []];
            }
            $events[] = $eventPath;
        }
    }

    return ['ok' => true, 'reason' => 'ok', 'events' => array_values(array_unique($events))];
}

/**
 * @param  list<array{id:?int,text:string}>  $tokens
 * @return array{ok:bool,reason:string}
 */
function affectedValidateConsoleCommand(array $tokens, array $baselineSignatures): array
{
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if ($tokens[$i]['id'] !== T_VARIABLE || $tokens[$i]['text'] !== '$signature') {
            continue;
        }
        if (($tokens[$i + 1]['text'] ?? '') !== '=') {
            return ['ok' => false, 'reason' => 'invalid_signature_assignment'];
        }
        $literal = $tokens[$i + 2] ?? null;
        if ($literal === null || $literal['id'] !== T_CONSTANT_ENCAPSED_STRING) {
            return ['ok' => false, 'reason' => 'non_literal_signature'];
        }
        $signature = affectedDecodeStringLiteral($literal['text']);
        if ($signature === null || trim($signature) === '') {
            return ['ok' => false, 'reason' => 'invalid_signature'];
        }
        $parts = preg_split('/\s+/', trim($signature)) ?: [];
        $command = $parts[0] ?? '';
        if ($command === '' || isset($baselineSignatures[$command])) {
            return ['ok' => false, 'reason' => 'signature_collision'];
        }

        return ['ok' => true, 'reason' => 'ok'];
    }

    return ['ok' => false, 'reason' => 'missing_signature'];
}

/**
 * @param  list<string>  $changedFiles
 * @param  array<string, string>  $statuses
 * @return list<string>
 */
function affectedSmokeSpecsForFiles(array $changedFiles, array $statuses, string $root): array
{
    $wanted = [];
    foreach ($changedFiles as $rawPath) {
        $path = preg_replace('#^\./#', '', trim($rawPath)) ?? '';
        if ($path === '') {
            continue;
        }
        $status = $statuses[$path] ?? 'M';
        if ($status === 'D') {
            continue;
        }
        $isUi = preg_match('#^resources/js/(?:pages|components|route-modules|utils/entity-configs)/#', $path) === 1;
        $isMenu = preg_match('#^(?:database/seeders/menus/[a-z0-9-]+\.php|database/seeders/MenuSeeder\.php|resources/js/lib/icon-map\.ts|resources/js/app-routes\.tsx)$#', $path) === 1;
        $isSeeder = preg_match('#^database/seeders/(?:Demo[A-Za-z0-9]+Seeder\.php|demo/[a-z0-9-]+\.php|DatabaseSeeder\.php|permissions/[a-z0-9-]+\.php)$#', $path) === 1;
        if ($isUi || $isMenu || $isSeeder) {
            $wanted['tests/e2e/misc/login-dashboard.spec.ts'] = true;
            $wanted['tests/e2e/misc/i18n-shell-id.spec.ts'] = true;
        }
        if (preg_match('#^lang/(en|id)\.json$#', $path) === 1) {
            $wanted['tests/e2e/misc/i18n-shell-id.spec.ts'] = true;
        }
    }
    $quarantined = affectedE2eQuarantined($root);
    $specs = [];
    foreach (E2E_SMOKE_SPECS as $spec) {
        if (isset($wanted[$spec]) && ! isset($quarantined[$spec])) {
            $specs[] = $spec;
        }
    }

    return $specs;
}

/**
 * @return array<string, bool>
 */
function affectedE2eQuarantined(string $root): array
{
    $file = $root . '/.github/ci/e2e-quarantine.txt';
    $result = [];
    if (is_file($file)) {
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = preg_replace('/#.*$/', '', $line) ?? '';
            $line = trim($line);
            if ($line !== '') {
                $result[$line] = true;
            }
        }
    }

    return $result;
}

/**
 * @param  list<string>  $files
 * @param  array<string, string>  $statuses
 * @param  list<string>  $fullTriggerFiles
 * @return array{ok:bool,groups:list<string>,smoke_specs:list<string>,reason:string}
 */
function affectedCoreAdditive(
    string $root,
    array $files,
    array $statuses,
    array $fullTriggerFiles,
    array $pestGroups,
    bool $nameStatusProvided,
    string $gitRef,
    string $baseRef,
    bool $moduleScoped,
): array {
    if (! $nameStatusProvided) {
        return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'name_status_required'];
    }
    $moduleGroups = array_values(array_diff($pestGroups, GLOBAL_GUARD_GROUPS));
    if ($moduleGroups === []) {
        return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'no_module_group'];
    }
    $normalized = [];
    foreach ($files as $file) {
        $path = preg_replace('#^\./#', '', trim($file)) ?? '';
        if ($path !== '') {
            $normalized[] = $path;
        }
    }
    $addedFiles = [];
    foreach ($normalized as $path) {
        if (($statuses[$path] ?? 'M') === 'A') {
            $addedFiles[$path] = true;
        }
    }
    $hasPermissionSeederChange = false;
    foreach ($normalized as $path) {
        $status = $statuses[$path] ?? 'M';
        if (preg_match('#^database/seeders/permissions/[a-z0-9-]+\.php$#', $path) === 1 && in_array($status, ['A', 'M'], true)) {
            $hasPermissionSeederChange = true;
        }
    }
    $baselineMigrations = affectedBaselineMigrationBasenames($root, $baseRef);
    $maxMigration = $baselineMigrations === [] ? '' : max(array_keys($baselineMigrations));
    $baselineTables = affectedBaselineMigrationTables($root, $baseRef);
    $baselinePermissions = affectedBaselinePermissionNames($root, $baseRef);
    $baselineSignatures = affectedBaselineCommandSignatures($root, $baseRef);

    $addedGroups = [];
    $addedSmoke = [];
    $smokeFromFiles = affectedSmokeSpecsForFiles($normalized, $statuses, $root);
    foreach ($smokeFromFiles as $spec) {
        $addedSmoke[$spec] = true;
    }
    foreach ($fullTriggerFiles as $path) {
        $status = $statuses[$path] ?? 'M';
        $content = affectedReadFileAt($root, $path, $gitRef);
        if ($content === null) {
            return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'unreadable_file'];
        }
        $tokens = affectedTokens($content);
        $imports = affectedParseUseImports($tokens);

        if (preg_match('#^database/migrations/[0-9_]+_[a-z0-9_]+\.php$#', $path) === 1) {
            if ($status !== 'A') {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'migration_not_added'];
            }
            $basename = basename($path, '.php');
            if ($basename <= '2026_12_30_000090' || ($maxMigration !== '' && $basename <= $maxMigration)) {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'migration_too_old'];
            }
            if (! $imports['valid'] || affectedHasForbiddenPhpTokens($tokens, $imports['skip'])) {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'migration_forbidden_tokens'];
            }
            $allowedNewTableImports = [
                'Illuminate\\Database\\Migrations\\Migration',
                'Illuminate\\Database\\Schema\\Blueprint',
                'Illuminate\\Support\\Facades\\Schema',
            ];
            $allowedPermissionImports = [
                'Illuminate\\Database\\Migrations\\Migration',
                'App\\Models\\Permission',
            ];
            $isNewTable = array_diff($imports['imports'], $allowedNewTableImports) === [];
            $isPermission = array_diff($imports['imports'], $allowedPermissionImports) === [];
            if ($isNewTable) {
                $result = affectedValidateNewTableMigration($tokens, $imports['skip'], $baselineTables);
            } elseif ($isPermission) {
                $result = affectedValidatePermissionMigration($tokens, $imports['skip'], $baselinePermissions, $hasPermissionSeederChange);
            } else {
                $result = ['ok' => false, 'reason' => 'forbidden_imports'];
            }
            if (! $result['ok']) {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'migration:' . $result['reason']];
            }
            $addedGroups['migrations'] = true;
            $addedGroups['ulid'] = true;
            $addedGroups['demo-integrity'] = true;

            continue;
        }

        if (preg_match('#^app/Models/[A-Za-z0-9/]+\.php$#', $path) === 1) {
            if ($status !== 'A') {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'model_not_added'];
            }
            $result = affectedValidateModelFile($tokens, $baselineTables);
            if (! $result['ok']) {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'model:' . $result['reason']];
            }
            $addedGroups['ulid'] = true;

            continue;
        }

        if (preg_match('#^app/Listeners/[A-Za-z0-9/]+\.php$#', $path) === 1) {
            if ($status !== 'A') {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'listener_not_added'];
            }
            $result = affectedValidateListenerFile($tokens, $addedFiles);
            if (! $result['ok']) {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'listener:' . $result['reason']];
            }

            continue;
        }

        if (preg_match('#^app/Policies/[A-Za-z0-9/]+Policy\.php$#', $path) === 1) {
            if ($status !== 'A') {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'policy_not_added'];
            }
            $base = preg_replace('#^app/Policies/#', '', $path) ?? '';
            $base = substr($base, 0, -strlen('Policy.php'));
            $candidates = ['app/Models/' . $base . '.php', 'app/Models/' . basename($base) . '.php'];
            $found = false;
            foreach ($candidates as $candidate) {
                if (isset($addedFiles[$candidate])) {
                    $found = true;

                    break;
                }
            }
            if (! $found) {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'policy_model_not_added'];
            }

            continue;
        }

        if (preg_match('#^database/factories/[A-Za-z0-9/]+Factory\.php$#', $path) === 1) {
            if ($status !== 'A') {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'factory_not_added'];
            }
            $base = preg_replace('#^database/factories/#', '', $path) ?? '';
            $base = substr($base, 0, -strlen('Factory.php'));
            $candidates = ['app/Models/' . $base . '.php', 'app/Models/' . basename($base) . '.php'];
            $found = false;
            foreach ($candidates as $candidate) {
                if (isset($addedFiles[$candidate])) {
                    $found = true;

                    break;
                }
            }
            if (! $found) {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'factory_model_not_added'];
            }

            continue;
        }

        if (preg_match('#^app/(Events|Jobs|Notifications|Console/Commands|Exports|Imports)/[A-Za-z0-9/]+\.php$#', $path, $cm) === 1) {
            if ($status !== 'A') {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'class_not_added'];
            }
            if ($cm[1] === 'Console/Commands') {
                $result = affectedValidateConsoleCommand($tokens, $baselineSignatures);
                if (! $result['ok']) {
                    return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'command:' . $result['reason']];
                }
            }
            if ($cm[1] === 'Exports') {
                $addedGroups['exports'] = true;
                $addedGroups['export-number-format'] = true;
            }

            continue;
        }

        if (preg_match('#^database/seeders/demo/[a-z0-9-]+\.php$#', $path) === 1) {
            if (! in_array($status, ['A', 'M'], true)) {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'demo_seeder_not_allowed'];
            }
            $addedGroups['demo-integrity'] = true;
            $addedGroups['sample-data-seeders'] = true;
            $addedGroups['sales-o2c-demo-seeder'] = true;
            $addedSmoke['tests/e2e/misc/login-dashboard.spec.ts'] = true;
            $addedSmoke['tests/e2e/misc/i18n-shell-id.spec.ts'] = true;

            continue;
        }

        if (preg_match('#^database/seeders/Demo[A-Za-z0-9]+Seeder\.php$#', $path) === 1) {
            if ($status !== 'A') {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'demo_seeder_not_added'];
            }
            $addedGroups['demo-integrity'] = true;
            $addedGroups['sample-data-seeders'] = true;
            $addedSmoke['tests/e2e/misc/login-dashboard.spec.ts'] = true;
            $addedSmoke['tests/e2e/misc/i18n-shell-id.spec.ts'] = true;

            continue;
        }

        if ($path === 'config/uploads.php') {
            if ($status !== 'M' || $baseRef === '' || $gitRef === '') {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'uploads_requires_base'];
            }
            $baseContent = affectedReadFileAt($root, $path, $baseRef);
            if ($baseContent === null || ! affectedIsAdditiveConfigUploads($baseContent, $content)) {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'uploads_not_additive'];
            }
            $addedGroups['uploads'] = true;
            $addedGroups['security'] = true;
            $addedGroups['architecture'] = true;

            continue;
        }

        if ($path === 'routes/console.php') {
            if ($status !== 'M' || $baseRef === '' || $gitRef === '') {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'console_requires_base'];
            }
            $baseContent = affectedReadFileAt($root, $path, $baseRef);
            if ($baseContent === null || ! affectedIsAdditiveLineSubsequence($baseContent, $content)) {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'console_not_additive'];
            }
            $addedGroups['architecture'] = true;

            continue;
        }

        if ($path === 'database/seeders/DatabaseSeeder.php') {
            if ($status !== 'M' || $baseRef === '' || $gitRef === '') {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'seeder_requires_base'];
            }
            $baseContent = affectedReadFileAt($root, $path, $baseRef);
            if ($baseContent === null || ! affectedIsAdditiveLineSubsequence($baseContent, $content)) {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'seeder_not_additive'];
            }
            $addedGroups['demo-integrity'] = true;
            $addedGroups['sample-data-seeders'] = true;
            $addedSmoke['tests/e2e/misc/login-dashboard.spec.ts'] = true;
            $addedSmoke['tests/e2e/misc/i18n-shell-id.spec.ts'] = true;

            continue;
        }

        if (preg_match('#^lang/(en|id)\.json$#', $path) === 1) {
            if ($status !== 'M' || $baseRef === '' || $gitRef === '') {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'lang_requires_base'];
            }
            if (! hasFrontendModuleChange($normalized) && ! $moduleScoped) {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'lang_without_module'];
            }
            $baseContent = affectedReadFileAt($root, $path, $baseRef);
            $baseJson = $baseContent === null ? null : json_decode($baseContent, true);
            $newJson = json_decode($content, true);
            if (! is_array($baseJson) || ! is_array($newJson) || ! affectedIsAdditiveJson($baseJson, $newJson)) {
                return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'lang_not_additive'];
            }
            $addedGroups['locale'] = true;
            $addedSmoke['tests/e2e/misc/i18n-shell-id.spec.ts'] = true;

            continue;
        }

        return ['ok' => false, 'groups' => [], 'smoke_specs' => [], 'reason' => 'unwhitelisted_full_trigger'];
    }
    $groups = array_keys($addedGroups);
    sort($groups);
    $quarantined = affectedE2eQuarantined($root);
    $smoke = [];
    foreach (E2E_SMOKE_SPECS as $spec) {
        if (isset($addedSmoke[$spec]) && ! isset($quarantined[$spec])) {
            $smoke[] = $spec;
        }
    }

    return ['ok' => true, 'groups' => $groups, 'smoke_specs' => $smoke, 'reason' => 'ok'];
}

function fileGroups(string $root, string $path, string $gitRef = ''): array
{
    $content = affectedReadFileAt($root, $path, $gitRef);
    if ($content === null || ! preg_match_all("/->group\('([^']+)'\)/", $content, $m)) {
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
 * @param  array<string, string>  $statuses
 * @param  array{name_status_provided?:bool,git_ref?:string,base_ref?:string}  $context
 * @return array{full_pest:bool,full_e2e:bool,tier:string,attest_tier:string,e2e_mode:string,attest_e2e_mode:string,mobile_needed:bool,android_native_needed:bool,pest_groups:array,e2e_dirs:array,e2e_smoke_specs:array,ignored:array,reasons:array}
 */
function mapFiles(string $root, array $files, array $groups, array $e2eDirs, array $statuses = [], array $context = []): array
{
    $nameStatusProvided = (bool) ($context['name_status_provided'] ?? false);
    $gitRef = (string) ($context['git_ref'] ?? '');
    $baseRef = (string) ($context['base_ref'] ?? '');
    $fullPest = false;
    $fullE2e = false;
    $pest = [];
    $e2e = [];
    $ignored = [];
    $reasons = [];
    $considered = 0;
    $consideredPaths = [];
    $mobileBuildTouched = false;
    $nativeConfigOnly = false;
    $aggregatorFiles = [];
    $seederFiles = [];
    $fullTriggerFiles = [];
    // True when a module-specific source (module route/page/lang/test/Action) resolved a scope.
    $moduleScoped = false;

    foreach ($files as $path) {
        // Strip only a leading "./" prefix; ltrim($path, './') also removed
        // leading dots, hiding paths like ".github/workflows/*" and ".env.example".
        $path = preg_replace('#^\./#', '', trim($path)) ?? '';
        if ($path === '') {
            continue;
        }

        if (isset(NATIVE_CONFIG_ONLY_PATHS[$path])) {
            $nativeConfigOnly = true;
            $reasons[] = "native_config_only: {$path}";

            continue;
        }

        $verifiedMap = VERIFIED_FRONTEND_FILE_MAP[$path] ?? VERIFIED_DOC_FILE_MAP[$path] ?? null;
        if ($verifiedMap === null && matchesAny($path, IGNORE_PATTERNS)) {
            $ignored[] = $path;

            continue;
        }

        // Excluded E2E dirs are intentionally not run in CI.
        if (preg_match('#^tests/e2e/([^/]+)/#', $path, $ex) && in_array($ex[1], e2eExcluded($root), true)) {
            $ignored[] = $path;
            $reasons[] = "excluded_e2e: {$path}";

            continue;
        }

        $status = $statuses[$path] ?? 'M';

        // Deleted test file: cannot derive its group safely.
        if (preg_match('#^tests/(Feature|Unit)/#', $path) && ($status === 'D' || (! isset($statuses[$path]) && ! is_file($root . '/' . $path)))) {
            $fullPest = true;
            $fullTriggerFiles[$path] = true;
            $reasons[] = "deleted_test: {$path}";

            continue;
        }

        // Any non-ignored path counts as a code change; guard suites run for it (MANDATORY_GROUPS).
        $considered++;
        $consideredPaths[] = $path;
        if (preg_match(MOBILE_NEEDED_PATTERN, $path)) {
            $mobileBuildTouched = true;
        }

        $both = matchesAny($path, FULL_BOTH);
        $isFullPest = $both || matchesAny($path, FULL_PEST);
        $isFullE2e = $both || ($verifiedMap === null && matchesAny($path, FULL_E2E));
        if ($isFullPest) {
            $fullPest = true;
            $fullTriggerFiles[$path] = true;
            $reasons[] = "full_pest: {$path}";
        }
        if ($isFullE2e) {
            $fullE2e = true;
            $fullTriggerFiles[$path] = true;
            $reasons[] = "full_e2e: {$path}";
        }

        $resolved = $isFullPest || $isFullE2e;

        if (! $resolved && $verifiedMap !== null) {
            foreach ($verifiedMap['pest_groups'] as $group) {
                $pest[$group] = true;
            }
            foreach ($verifiedMap['e2e_dirs'] as $dir) {
                $e2e[$dir] = true;
            }
            $moduleScoped = true;
            $reasons[] = "verified_frontend_map: {$path}";
            $resolved = true;
        } elseif (! $resolved && preg_match(LANG_ROOT_PATTERN, $path)) {
            // Root lang files carry generic/sentence keys used by every module.
            $fullE2e = true;
            $fullTriggerFiles[$path] = true;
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
                $fullTriggerFiles[$path] = true;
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
            foreach (fileGroups($root, $path, $gitRef) as $group) {
                if (in_array($group, $groups, true)) {
                    $pest[$group] = true;
                    $moduleScoped = true;
                } else {
                    $fullPest = true;
                    $fullTriggerFiles[$path] = true;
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

        if (! $resolved && matchesAny($path, OPS_PATTERNS)) {
            if (in_array('operations', $groups, true)) {
                $pest['operations'] = true;
                $moduleScoped = true;
                $resolved = true;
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
            $fullTriggerFiles[$path] = true;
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
                $fullTriggerFiles[$agg] = true;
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

    $tier = tierOf(
        $fullPest,
        $fullE2e,
        $pestGroups,
        $e2eDirsSelected,
        $mobileBuildTouched,
        $moduleScoped,
        $nativeConfigOnly,
    );
    $mobileNeeded = $tier !== 'docs' && ($considered === 0 || $mobileBuildTouched || $nativeConfigOnly);

    $infra = false;
    foreach ($files as $rawPath) {
        $normalized = preg_replace('#^\./#', '', trim((string) $rawPath)) ?? '';
        if ($normalized !== '' && matchesAny($normalized, INFRA_PATTERNS)) {
            $infra = true;

            break;
        }
    }

    $androidNativeNeeded = $nativeConfigOnly;
    foreach ($consideredPaths as $consideredPath) {
        if (preg_match(ANDROID_NATIVE_NEEDED_PATTERN, $consideredPath) === 1) {
            $androidNativeNeeded = true;

            break;
        }
    }
    if ($considered === 0 && $tier !== 'docs') {
        $androidNativeNeeded = true;
    }

    $attestTier = 'none';
    $attestE2eMode = 'none';
    $e2eSmokeSpecs = [];
    if ($infra) {
        $attestTier = 'infra';
        $attestE2eMode = $fullE2e ? 'full' : 'none';
    } elseif ($tier === 'docs') {
        $attestTier = 'none';
        $attestE2eMode = 'none';
    } elseif ($tier === 'module') {
        $attestTier = 'module';
        $attestE2eMode = $e2eDirsSelected !== [] ? 'selective' : 'none';
    } elseif ($tier === 'core') {
        $additive = affectedCoreAdditive(
            $root,
            $files,
            $statuses,
            array_keys($fullTriggerFiles),
            $pestGroups,
            $nameStatusProvided,
            $gitRef,
            $baseRef,
            $moduleScoped,
        );
        if ($additive['ok']) {
            $attestTier = 'core_additive';
            $pestGroups = array_values(array_unique(array_merge($pestGroups, $additive['groups'])));
            sort($pestGroups);
            $e2eSmokeSpecs = $additive['smoke_specs'];
            $attestE2eMode = ($e2eDirsSelected !== [] || $e2eSmokeSpecs !== []) ? 'selective' : 'none';
        } else {
            $attestTier = 'core_full';
            $attestE2eMode = $fullE2e ? 'full' : 'none';
        }
    }

    return [
        'full_pest' => $fullPest,
        'full_e2e' => $fullE2e,
        'tier' => $tier,
        'attest_tier' => $attestTier,
        'e2e_mode' => e2eModeOf($tier, $e2eDirsSelected),
        'attest_e2e_mode' => $attestE2eMode,
        'mobile_needed' => $mobileNeeded,
        'android_native_needed' => $androidNativeNeeded,
        'pest_groups' => $pestGroups,
        'e2e_dirs' => $e2eDirsSelected,
        'e2e_smoke_specs' => $e2eSmokeSpecs,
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
function tierOf(
    bool $fullPest,
    bool $fullE2e,
    array $pestGroups,
    array $e2eDirs,
    bool $mobileBuildTouched = false,
    bool $moduleScoped = false,
    bool $nativeConfigOnly = false,
): string {
    if ($fullPest || $fullE2e) {
        return 'core';
    }
    if ($pestGroups === [] && $e2eDirs === [] && ! $nativeConfigOnly) {
        return 'docs';
    }
    if ($e2eDirs === []) {
        // Native-only config (no Pest/E2E coverage) stays on the module fast path.
        if ($nativeConfigOnly && $pestGroups === []) {
            return 'module';
        }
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

function removeDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $file) {
        $path = $file->getPathname();
        if ($file->isDir() && ! $file->isLink()) {
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

/**
 * @param  array<string, ?string>  $files
 */
function affectedSelfTestWriteFiles(string $root, array $files): void
{
    foreach ($files as $path => $content) {
        $full = $root . '/' . $path;
        if ($content === null) {
            @unlink($full);

            continue;
        }
        $parent = dirname($full);
        if (! is_dir($parent)) {
            mkdir($parent, 0700, true);
        }
        if (file_put_contents($full, $content) === false) {
            throw new RuntimeException('cannot write ' . $full);
        }
    }
}

function affectedSelfTestCommit(string $root, array $files, string $message = 'change'): string
{
    affectedSelfTestWriteFiles($root, $files);
    $run = static function (array $args) use ($root): string {
        $result = affectedGitRun($root, $args);
        if ($result['code'] !== 0) {
            throw new RuntimeException('git ' . implode(' ', $args) . ': ' . trim($result['err']));
        }

        return trim($result['out']);
    };
    $run(['add', '-A']);
    $run(['commit', '-q', '--allow-empty', '-m', $message]);

    return $run(['rev-parse', 'HEAD']);
}

/**
 * @param  array<string, ?string>  $prFiles
 * @return array{root:string,base:string,head:string}
 */
function affectedSelfTestRepo(string $dir, array $prFiles): array
{
    if (! mkdir($dir, 0700, true) && ! is_dir($dir)) {
        throw new RuntimeException('cannot create repo dir ' . $dir);
    }
    $run = static function (array $args) use ($dir): string {
        $result = affectedGitRun($dir, $args);
        if ($result['code'] !== 0) {
            throw new RuntimeException('git ' . implode(' ', $args) . ': ' . trim($result['err']));
        }

        return trim($result['out']);
    };
    $run(['init', '-q', '-b', 'main']);
    $run(['config', 'user.name', 'Affected Self Test']);
    $run(['config', 'user.email', 'affected-selftest@example.com']);
    $baseMigration = <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('existing_widgets', function (Blueprint $table): void {
            $table->id();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('existing_widgets');
    }
};
PHP;
    $baseFiles = [
        'database/migrations/2027_04_10_000600_create_existing_widgets_table.php' => $baseMigration,
        'database/seeders/PermissionSeeder.php' => "<?php\n\$permissions = [\n    ['name' => 'existing_perm', 'display_name' => 'Existing', 'child' => [\n        ['name' => 'existing_perm.child', 'display_name' => 'Child', 'child' => []],\n    ]],\n];\n",
        'database/seeders/permissions/three-way-match.php' => "<?php\nreturn [['name' => 'existing_perm', 'display_name' => 'Existing', 'child' => []]];\n",
        'config/uploads.php' => "<?php\nreturn [\n    'disk' => env('UPLOADS_DISK', 'local'),\n    'purposes' => [\n        'test' => ['folder' => 'test-uploads', 'max_kb' => 1024],\n        'vehicle_loan_selfie' => ['folder' => 'vehicle-loans', 'max_kb' => 2048],\n    ],\n];\n",
        'routes/console.php' => "<?php\nArtisan::command('existing:run', function () {\n    return 0;\n});\n",
        'database/seeders/DatabaseSeeder.php' => "<?php\n\$this->call([\n    CoaSeeder::class,\n]);\n",
        'lang/en.json' => "{\n    \"existing.key\": \"Existing\",\n    \"another.key\": \"Another\"\n}\n",
        'app/Models/ExistingModel.php' => "<?php\nnamespace App\\Models;\nuse Illuminate\\Database\\Eloquent\\Model;\nclass ExistingModel extends Model {}\n",
        'app/Console/Commands/ExistingCommand.php' => "<?php\nnamespace App\\Console\\Commands;\nclass ExistingCommand\n{\n    protected \$signature = 'existing:run';\n}\n",
        '.github/ci/e2e-excluded.txt' => "visual-audit\n",
        '.github/ci/e2e-quarantine.txt' => '',
        'tests/Feature/SelfTest/GroupsTest.php' => implode("\n", array_map(
            static fn (string $group): string => "it('{$group}', fn () => expect(true)->toBeTrue())->group('{$group}');",
            ['architecture', 'locale', 'permissions', 'route-permission-scan', 'accounts', 'migrations', 'ulid', 'demo-integrity', 'sample-data-seeders', 'uploads', 'security', 'exports', 'export-number-format', 'business-health-check'],
        )) . "\n",
        'tests/e2e/accounts/account.spec.ts' => "test('account', async () => {});\n",
        'tests/e2e/misc/login-dashboard.spec.ts' => "test('login', async () => {});\n",
        'tests/e2e/misc/i18n-shell-id.spec.ts' => "test('i18n', async () => {});\n",
    ];
    affectedSelfTestWriteFiles($dir, $baseFiles);
    $run(['add', '-A']);
    $run(['commit', '-q', '-m', 'base']);
    $base = $run(['rev-parse', 'HEAD']);
    affectedSelfTestWriteFiles($dir, $prFiles);
    $head = affectedSelfTestCommit($dir, [], 'pr');
    $head = $run(['rev-parse', 'HEAD']);

    return ['root' => $dir, 'base' => $base, 'head' => $head];
}

function runSelfTest(string $root): int
{
    $groups = scanGroups($root);
    $dirs = scanE2EDirs($root);
    $failures = 0;

    // A renamed guard group would otherwise be dropped silently by the in_array filter.
    foreach (array_unique(array_merge(MANDATORY_GROUPS, GLOBAL_GUARD_GROUPS)) as $guard) {
        if (! in_array($guard, $groups, true)) {
            $failures++;
            fwrite(STDERR, "FAIL guard group '{$guard}' not found in tests/ ->group() tags\n");
        }
    }
    foreach (E2E_SMOKE_SPECS as $spec) {
        if (! is_file($root . '/' . $spec)) {
            $failures++;
            fwrite(STDERR, "FAIL smoke spec '{$spec}' missing on disk\n");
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
        // Subfolder controllers map by folder; Api/* keeps basename mapping.
        ['app/Http/Controllers/DataMigration/MigrationBatchController.php', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'attest_tier' => 'module',
            'e2e_mode' => 'selective',
            'pest_has' => 'data-migration',
            'e2e_has' => 'data-migration',
        ]],
        ['app/Http/Controllers/DataMigration/CutoverCommitController.php', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'e2e_mode' => 'selective',
            'pest_has' => 'data-migration',
            'e2e_has' => 'data-migration',
        ]],
        ['app/Http/Controllers/Api/AuthController.php', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'e2e_mode' => 'none',
            'pest_has' => 'auth',
            'e2e_dirs_empty' => true,
        ]],
        // Report route/controller escalate to full E2E while keeping reports Pest group.
        ['routes/api/reports.php', [
            'full_pest' => false,
            'full_e2e' => true,
            'tier' => 'core',
            'attest_tier' => 'core_full',
            'e2e_mode' => 'full',
            'pest_has' => 'reports',
        ]],
        ['app/Http/Controllers/ReportController.php', [
            'full_pest' => false,
            'full_e2e' => true,
            'tier' => 'core',
            'attest_tier' => 'core_full',
            'e2e_mode' => 'full',
            'pest_has' => 'reports',
        ]],
        // Backend DashboardController triggers dashboards E2E via bidirectional alias.
        ['app/Http/Controllers/DashboardController.php', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'e2e_mode' => 'selective',
            'pest_has' => 'dashboard',
            'e2e_has' => 'dashboards',
        ]],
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
        // Verified leaf files under hooks/types map narrowly; unmapped globals stay core_full.
        ['resources/js/hooks/useValidateCoretaxBatch.ts', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'coretax-exports', 'e2e_has' => 'coretax-exports', 'mobile_needed' => true]],
        ['resources/js/hooks/useCoretaxBatchDownload.ts', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'pest_has' => 'tax']],
        ['resources/js/hooks/useApproveCoretaxTemplateU6.ts', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'pest_has' => 'tax']],
        ['resources/js/hooks/useCoretaxExportTemplates.ts', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'pest_has' => 'tax']],
        ['resources/js/types/tax.ts', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has_all' => ['tax', 'coretax-exports'], 'e2e_has_all' => ['coretax-exports', 'tax-invoices', 'tax-master']]],
        // Data-migration hook/types map narrowly to data-migration.
        ['resources/js/hooks/useDataMigration.ts', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'attest_tier' => 'module',
            'e2e_mode' => 'selective',
            'pest_has' => 'data-migration',
            'e2e_has' => 'data-migration',
            'mobile_needed' => true,
        ]],
        ['resources/js/types/data-migration.ts', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'attest_tier' => 'module',
            'e2e_mode' => 'selective',
            'pest_has' => 'data-migration',
            'e2e_has' => 'data-migration',
            'mobile_needed' => true,
        ]],
        ['resources/js/hooks/useCrudPage.ts', ['full_pest' => false, 'full_e2e' => true, 'tier' => 'core', 'attest_tier' => 'core_full']],
        ['resources/js/types/user.ts', ['full_pest' => false, 'full_e2e' => true, 'tier' => 'core', 'attest_tier' => 'core_full']],
        // Dedicated module-scoped hook subfolders map like components/<module>/.
        ['resources/js/hooks/users/useEmployeeUser.ts', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'pest_has' => 'users', 'e2e_has' => 'users', 'mobile_needed' => true]],
        ['resources/js/hooks/asset-stocktakes/useStocktakeItems.ts', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'pest_has' => 'asset-stocktakes', 'e2e_has' => 'asset-stocktakes']],
        // Drop-in modular route files map to their module; the loader stays full E2E.
        ['resources/js/route-modules/modules/wms.tsx', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'e2e_mode' => 'selective', 'e2e_has' => 'wms', 'mobile_needed' => true]],
        ['resources/js/route-modules/module-routes.tsx', ['full_e2e' => true, 'tier' => 'core']],
        // Unknown drop-in module slug still defaults to full (deny).
        ['resources/js/route-modules/modules/billing.tsx', ['full_pest' => true, 'full_e2e' => true]],
        ['tests/e2e/misc/i18n-shell-id.spec.ts', ['full_pest' => false, 'full_e2e' => false, 'e2e_has' => 'misc']],
        ['resources/js/pages/dashboards/index.tsx', ['pest_has' => 'dashboard', 'e2e_has' => 'dashboards']],
        // Sales alias includes quotations and returns.
        ['app/Actions/Sales/CreateSalesOrder.php', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'e2e_mode' => 'selective',
            'pest_has_all' => ['sales-quotations', 'sales-returns'],
            'e2e_has_all' => ['sales-quotations', 'sales-returns'],
        ]],
        // WMS alias includes lot/serial, landed cost, reorder point, stocktake, stock monitor.
        ['app/Services/Wms/PlanWarehousePickTasksService.php', [
            'e2e_has_all' => [
                'lot-serial', 'landed-costs', 'reorder-points',
                'inventory-stocktakes', 'stock-monitor',
            ],
            'pest_has_all' => ['inventory-stocktakes', 'stock-monitor'],
        ]],
        // android/app/build.gradle is native-only: no Pest/E2E, but mobile/native build runs.
        ['android/app/build.gradle', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'attest_tier' => 'infra',
            'attest_e2e_mode' => 'none',
            'e2e_mode' => 'none',
            'mobile_needed' => true,
            'android_native_needed' => true,
            'pest_groups_exact' => [],
            'e2e_dirs_empty' => true,
        ]],
        ['tests/e2e/social-login/x.spec.ts', ['full_e2e' => false]],
        ['app/Console/Commands/Foo.php', ['full_pest' => true, 'full_e2e' => true]],
        // Tier summary (issue #827): docs / module / core.
        ['docs/ci/x.md', ['tier' => 'docs', 'e2e_mode' => 'none', 'mobile_needed' => false]],
        // Pest-checked markdown docs map to their Pest groups before ignore; E2E stays none.
        ['docs/user-guide-data-migration.md', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'e2e_mode' => 'none',
            'mobile_needed' => false,
            'pest_has' => 'data-migration',
            'e2e_dirs_empty' => true,
        ]],
        ['docs/operations/high-availability-blueprint.md', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'e2e_mode' => 'none',
            'mobile_needed' => false,
            'pest_has' => 'operations',
            'e2e_dirs_empty' => true,
        ]],
        ['docs/operations/disaster-recovery-runbook.md', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'e2e_mode' => 'none',
            'mobile_needed' => false,
            'pest_has' => 'operations',
            'e2e_dirs_empty' => true,
        ]],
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
        // v3.0.0 modules map to their Pest group and E2E dir.
        ['app/Http/Controllers/AccountingBooks/AccountingBookController.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'accounting-books', 'e2e_has' => 'accounting-books']],
        ['app/Services/IcInventoryEliminations/IcInventoryProfitEliminator.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'none', 'pest_has' => 'ic-inventory-eliminations', 'e2e_dirs_empty' => true]],
        ['app/Http/Controllers/Leases/LeaseContractController.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'leases', 'e2e_has' => 'leases']],
        ['resources/js/pages/leases/index.tsx', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'leases', 'e2e_has' => 'leases', 'mobile_needed' => true]],
        ['app/Http/Controllers/FiniteCrp/FiniteCrpController.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'finite-crp', 'e2e_has' => 'finite-crp']],
        ['app/Http/Controllers/PlmEco/PlmEcoController.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'plm-eco', 'e2e_has' => 'plm-eco']],
        ['app/Http/Controllers/Mes/MesController.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'mes', 'e2e_has' => 'mes']],
        ['app/Http/Controllers/ItgcAudit/ItgcAuditController.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'itgc-audit', 'e2e_has' => 'itgc-audit']],
        ['app/Http/Controllers/TelemetryStatus/TelemetryStatusController.php', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'none', 'pest_has' => 'telemetry-status', 'e2e_dirs_empty' => true]],
        // Telemetry exporter config stays core_full (not additive).
        ['config/opentelemetry.php', ['full_pest' => true, 'full_e2e' => true, 'tier' => 'core', 'attest_tier' => 'core_full']],
        // Scale / gl-scale maps to general-ledger + general-ledger-report E2E.
        ['routes/api/gl-scale.php', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'attest_tier' => 'module',
            'e2e_mode' => 'selective',
            'pest_has' => 'general-ledger',
            'e2e_has' => 'general-ledger-report',
        ]],
        ['app/Http/Controllers/Accounting/GlScaleCursorController.php', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'attest_tier' => 'module',
            'e2e_mode' => 'selective',
            'pest_has' => 'general-ledger',
            'e2e_has' => 'general-ledger-report',
        ]],
        ['app/Services/Accounting/GlPeriodicBalanceRollupService.php', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'attest_tier' => 'module',
            'e2e_mode' => 'selective',
            'pest_has' => 'general-ledger',
            'e2e_has' => 'general-ledger-report',
        ]],
        ['tests/Feature/Scale/GlPeriodicRollupAndKeysetCursorTest.php', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'attest_tier' => 'module',
            'e2e_mode' => 'none',
            'pest_has' => 'general-ledger',
            'e2e_dirs_empty' => true,
        ]],
        ['tests/Fixtures/Scale/sample.json', [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'attest_tier' => 'module',
            'e2e_mode' => 'none',
            'pest_has' => 'general-ledger',
            'e2e_dirs_empty' => true,
        ]],
        // Manufacturing subfolders, outputs lang file, and drop-in demo seeders map to manufacturing.
        ['lang/en/manufacturing-outputs.json', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'manufacturing', 'e2e_has' => 'manufacturing']],
        ['lang/id/manufacturing-outputs.json', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'manufacturing', 'e2e_has' => 'manufacturing']],
        ['resources/js/components/manufacturing/manufacturing-ui.tsx', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'manufacturing', 'e2e_has' => 'manufacturing']],
        ['resources/js/components/boms/BomExplodeDialog.tsx', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'manufacturing', 'e2e_has' => 'manufacturing']],
        ['resources/js/components/production-orders/ProductionOrderDetailDialog.tsx', ['full_pest' => false, 'full_e2e' => false, 'tier' => 'module', 'attest_tier' => 'module', 'e2e_mode' => 'selective', 'pest_has' => 'manufacturing', 'e2e_has' => 'manufacturing']],
        ['database/seeders/demo/process-mfg-outputs.php', ['full_pest' => true, 'full_e2e' => true, 'pest_has' => 'manufacturing', 'e2e_has' => 'manufacturing']],
        ['database/seeders/demo/psak73-leases.php', ['full_pest' => true, 'full_e2e' => true, 'pest_has' => 'leases', 'e2e_has' => 'leases']],
        ['database/seeders/demo/mes-and-eco.php', ['full_pest' => true, 'full_e2e' => true, 'pest_has' => 'mes', 'e2e_has' => 'plm-eco']],
    ];

    // Isolated ops/prod deployment artifacts narrow to operations but stay infra.
    $opsPaths = [
        'docker/compose/docker-compose.prod.yml',
        'docker/compose/nginx-prod.conf',
        '.env.production.example',
        'scripts/ops/backup-restore-drill.sh',
        'docker-compose.dist.yml',
    ];
    foreach ($opsPaths as $opsPath) {
        $cases[] = [$opsPath, [
            'tier' => 'module',
            'attest_tier' => 'infra',
            'attest_e2e_mode' => 'none',
            'full_pest' => false,
            'full_e2e' => false,
            'e2e_mode' => 'none',
            'mobile_needed' => false,
            'android_native_needed' => false,
            'pest_groups_exact' => ['architecture', 'locale', 'operations', 'permissions', 'route-permission-scan'],
            'e2e_dirs_empty' => true,
        ]];
    }

    // Isolated Octane/DR/performance paths are ignored but remain infra.
    $isolatedInfraPaths = [
        'docker/compose/docker-compose.octane-ha.yml',
        'docker/compose/octane-lb.conf',
        '.github/workflows/e2e-octane.yml',
        '.github/workflows/dr-backup-restore.yml',
        'tests/performance/gl-scale-benchmark.php',
    ];
    foreach ($isolatedInfraPaths as $isolatedPath) {
        $cases[] = [$isolatedPath, [
            'tier' => 'docs',
            'attest_tier' => 'infra',
            'attest_e2e_mode' => 'none',
            'full_pest' => false,
            'full_e2e' => false,
            'e2e_mode' => 'none',
            'mobile_needed' => false,
            'android_native_needed' => false,
            'pest_groups_exact' => [],
            'e2e_dirs_empty' => true,
            'ignored_has' => $isolatedPath,
        ]];
    }

    // CI/runtime infrastructure must still trigger FULL_BOTH and stay infra.
    $fullBothInfraPaths = [
        'docker/8.4/Dockerfile',
        'docker/dist/http/Dockerfile',
        'docker/ci/compose.tmpfs.yml',
        'docker-compose.yml',
        'scripts/ci/affected-tests.php',
        '.github/workflows/tests.yml',
        '.github/workflows/release.yml',
        '.github/workflows/e2e-android.yml',
    ];
    foreach ($fullBothInfraPaths as $fullBothPath) {
        $cases[] = [$fullBothPath, [
            'tier' => 'core',
            'attest_tier' => 'infra',
            'full_pest' => true,
            'full_e2e' => true,
            'e2e_mode' => 'full',
            'mobile_needed' => true,
        ]];
    }

    // Scoped API key paths resolve via slug aliases to Webhooks API + admin E2E.
    $aliasPaths = [
        'app/Http/Controllers/ApiKeyController.php',
        'app/Services/ApiKeys/ApiKeyService.php',
        'routes/api/api-keys.php',
        'resources/js/components/api-keys/ApiKeyForm.tsx',
        'resources/js/pages/api-keys/index.tsx',
    ];
    foreach ($aliasPaths as $aliasPath) {
        $cases[] = [$aliasPath, [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'attest_tier' => 'module',
            'e2e_mode' => 'selective',
            'pest_has' => 'webhooks-api',
            'e2e_has' => 'admin',
        ]];
    }

    // Operations module paths map cleanly to the operations Pest group.
    $operationsPaths = [
        'app/Services/Operations/DeploymentService.php',
        'tests/Feature/Operations/HighAvailabilityBlueprintTest.php',
    ];
    foreach ($operationsPaths as $operationsPath) {
        $cases[] = [$operationsPath, [
            'full_pest' => false,
            'full_e2e' => false,
            'tier' => 'module',
            'attest_tier' => 'module',
            'e2e_mode' => 'none',
            'mobile_needed' => false,
            'pest_groups_exact' => ['architecture', 'locale', 'operations', 'permissions', 'route-permission-scan'],
            'e2e_dirs_empty' => true,
        ]];
    }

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

    $tmpRoot = sys_get_temp_dir() . '/erp-affected-selftest-' . getmypid() . '-' . bin2hex(random_bytes(4));
    $repo = affectedSelfTestRepo($tmpRoot . '/repo', []);
    $repoRoot = $repo['root'];
    $baseSha = $repo['base'];
    $moduleAction = 'app/Actions/Accounts/SelfTestAction.php';
    $baseUploads = "<?php\nreturn [\n    'disk' => env('UPLOADS_DISK', 'local'),\n    'purposes' => [\n        'test' => ['folder' => 'test-uploads', 'max_kb' => 1024],\n        'vehicle_loan_selfie' => ['folder' => 'vehicle-loans', 'max_kb' => 2048],\n    ],\n];\n";
    $baseConsole = "<?php\nArtisan::command('existing:run', function () {\n    return 0;\n});\n";
    $baseSeeder = "<?php\n\$this->call([\n    CoaSeeder::class,\n]);\n";
    $baseLang = "{\n    \"existing.key\": \"Existing\",\n    \"another.key\": \"Another\"\n}\n";

    $newTableMigration = <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('self_test_widgets', function (Blueprint $table): void {
            $table->id();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('self_test_widgets');
    }
};
PHP;
    $permissionMigration = <<<'PHP'
<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Permission::query()->updateOrCreate(
            ['name' => 'self_test_perm'],
            ['display_name' => 'Self Test Permission', 'parent_id' => null],
        );
    }

    public function down(): void
    {
        Permission::query()->where('name', 'self_test_perm')->delete();
    }
};
PHP;
    $validHead = affectedSelfTestCommit($repoRoot, [
        $moduleAction => "<?php\nnamespace App\\Actions\\Accounts;\nclass SelfTestAction {}\n",
        'database/migrations/2027_05_01_000001_create_self_test_widgets_table.php' => $newTableMigration,
        'database/migrations/2027_05_01_000002_add_self_test_permission.php' => $permissionMigration,
        'database/seeders/permissions/accounts.php' => "<?php\nreturn [['name' => 'self_test_perm', 'display_name' => 'Self Test Permission', 'child' => []]];\n",
        'app/Models/SelfTestWidget.php' => "<?php\nnamespace App\\Models;\nuse Illuminate\\Database\\Eloquent\\Model;\nclass SelfTestWidget extends Model {}\n",
        'app/Events/SelfTestEvent.php' => "<?php\nnamespace App\\Events;\nclass SelfTestEvent {}\n",
        'app/Listeners/SelfTestListener.php' => "<?php\nnamespace App\\Listeners;\nuse App\\Events\\SelfTestEvent;\nclass SelfTestListener\n{\n    public function handle(SelfTestEvent \$event): void {}\n}\n",
        'app/Models/SelfTestPolicyModel.php' => "<?php\nnamespace App\\Models;\nclass SelfTestPolicyModel {}\n",
        'app/Policies/SelfTestPolicyModelPolicy.php' => "<?php\nnamespace App\\Policies;\nclass SelfTestPolicyModelPolicy {}\n",
        'app/Models/SelfTestFactoryModel.php' => "<?php\nnamespace App\\Models;\nclass SelfTestFactoryModel {}\n",
        'database/factories/SelfTestFactoryModelFactory.php' => "<?php\nnamespace Database\\Factories;\nclass SelfTestFactoryModelFactory {}\n",
        'app/Console/Commands/SelfTestUniqueCommand.php' => "<?php\nnamespace App\\Console\\Commands;\nclass SelfTestUniqueCommand\n{\n    protected \$signature = 'self-test:unique';\n}\n",
        'app/Console/Commands/RunScaleBenchmarkCommand.php' => "<?php\nnamespace App\\Console\\Commands;\nclass RunScaleBenchmarkCommand\n{\n    protected \$signature = 'erp:scale-benchmark';\n}\n",
        'tests/Feature/Scale/GlScaleBenchmarkCommandTest.php' => "<?php\nuses(RefreshDatabase::class)->group('general-ledger');\n",
        'tests/Feature/AccountingBooks/DemoAccountingBooksSeederTest.php' => "<?php\nuses(RefreshDatabase::class)->group('accounting-books');\n",
        'database/seeders/demo/accounting-books.php' => "<?php\nreturn new class extends \\Illuminate\\Database\\Seeder {};\n",
        'app/Exports/SelfTestExport.php' => "<?php\nnamespace App\\Exports;\nclass SelfTestExport {}\n",
        'database/seeders/DemoSelfTestSeeder.php' => "<?php\nnamespace Database\\Seeders;\nclass DemoSelfTestSeeder {}\n",
        'database/seeders/CoaSeeder.php' => "<?php\nnamespace Database\\Seeders;\nclass CoaSeeder {}\n",
    ], 'valid additive files');
    $uploadsAdditiveHead = affectedSelfTestCommit($repoRoot, [
        'config/uploads.php' => str_replace("'purposes' => [\n", "'purposes' => [\n        'self_test_upload' => ['folder' => 'self-test', 'max_kb' => 100],\n", $baseUploads),
    ], 'uploads additive');
    $consoleAdditiveHead = affectedSelfTestCommit($repoRoot, [
        'routes/console.php' => $baseConsole . "Artisan::command('self-test:run', function () {\n    return 0;\n});\n",
    ], 'console additive');
    $seederAdditiveHead = affectedSelfTestCommit($repoRoot, [
        'database/seeders/DatabaseSeeder.php' => str_replace("    CoaSeeder::class,\n", "    CoaSeeder::class,\n    DemoSelfTestSeeder::class,\n", $baseSeeder),
    ], 'seeder additive');
    $langAdditiveHead = affectedSelfTestCommit($repoRoot, [
        'lang/en.json' => "{\n    \"existing.key\": \"Existing\",\n    \"another.key\": \"Another\",\n    \"self.test.key\": \"Self test\"\n}\n",
    ], 'lang additive');
    $forbiddenSchemaTableHead = affectedSelfTestCommit($repoRoot, [
        'database/migrations/2027_05_01_000003_forbidden_schema_table.php' => "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;\nreturn new class extends Migration {\n    public function up(): void { Schema::table('existing_widgets', function (Blueprint \$table): void {}); }\n    public function down(): void {}\n};\n",
    ], 'forbidden schema table');
    $forbiddenDbHead = affectedSelfTestCommit($repoRoot, [
        'database/migrations/2027_05_01_000004_forbidden_db.php' => "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Support\\Facades\\DB;\nreturn new class extends Migration {\n    public function up(): void { DB::table('existing_widgets')->delete(); }\n    public function down(): void {}\n};\n",
    ], 'forbidden db');
    $tooOldMigrationHead = affectedSelfTestCommit($repoRoot, [
        'database/migrations/2026_12_30_000080_create_too_old_table.php' => $newTableMigration,
    ], 'old migration');
    $existingTableHead = affectedSelfTestCommit($repoRoot, [
        'database/migrations/2027_05_01_000005_create_existing_table.php' => str_replace('self_test_widgets', 'existing_widgets', $newTableMigration),
    ], 'existing table');
    $existingPermissionHead = affectedSelfTestCommit($repoRoot, [
        'database/migrations/2027_05_01_000006_add_existing_permission.php' => str_replace('self_test_perm', 'existing_perm', $permissionMigration),
    ], 'existing permission');
    $observedModelHead = affectedSelfTestCommit($repoRoot, [
        'app/Models/SelfTestObservedModel.php' => "<?php\nnamespace App\\Models;\nuse Illuminate\\Database\\Eloquent\\Attributes\\ObservedBy;\n#[ObservedBy(SelfTestObserver::class)]\nclass SelfTestObservedModel {}\n",
    ], 'observed model');
    $existingTableModelHead = affectedSelfTestCommit($repoRoot, [
        'app/Models/SelfTestTableModel.php' => "<?php\nnamespace App\\Models;\nclass SelfTestTableModel\n{\n    protected \$table = 'existing_widgets';\n}\n",
    ], 'existing table model');
    $subscribeListenerHead = affectedSelfTestCommit($repoRoot, [
        'app/Listeners/SelfTestSubscribeListener.php' => "<?php\nnamespace App\\Listeners;\nclass SelfTestSubscribeListener\n{\n    public function subscribe(): void {}\n}\n",
    ], 'subscribe listener');
    $missingEventListenerHead = affectedSelfTestCommit($repoRoot, [
        'app/Listeners/SelfTestMissingEventListener.php' => "<?php\nnamespace App\\Listeners;\nuse App\\Events\\SelfTestEvent;\nclass SelfTestMissingEventListener\n{\n    public function handle(SelfTestEvent \$event): void {}\n}\n",
    ], 'missing event listener');
    $orphanPolicyHead = affectedSelfTestCommit($repoRoot, [
        'app/Policies/OrphanPolicy.php' => "<?php\nnamespace App\\Policies;\nclass OrphanPolicy {}\n",
    ], 'orphan policy');
    $collisionCommandHead = affectedSelfTestCommit($repoRoot, [
        'app/Console/Commands/SelfTestCollisionCommand.php' => "<?php\nnamespace App\\Console\\Commands;\nclass SelfTestCollisionCommand\n{\n    protected \$signature = 'existing:run';\n}\n",
    ], 'collision command');
    $coreSupportHead = affectedSelfTestCommit($repoRoot, [
        'app/Support/CoreThing.php' => "<?php\nnamespace App\\Support;\nclass CoreThing {}\n",
        'app/Providers/CoreProvider.php' => "<?php\nnamespace App\\Providers;\nclass CoreProvider {}\n",
    ], 'core support');
    $uploadsModifiedHead = affectedSelfTestCommit($repoRoot, [
        'config/uploads.php' => str_replace("'max_kb' => 1024", "'max_kb' => 9999", $baseUploads),
    ], 'uploads modified');
    $consoleModifiedHead = affectedSelfTestCommit($repoRoot, [
        'routes/console.php' => str_replace('existing:run', 'existing:changed', $baseConsole),
    ], 'console modified');
    $seederModifiedHead = affectedSelfTestCommit($repoRoot, [
        'database/seeders/DatabaseSeeder.php' => str_replace('CoaSeeder::class', 'OtherSeeder::class', $baseSeeder),
    ], 'seeder modified');
    $langModifiedHead = affectedSelfTestCommit($repoRoot, [
        'lang/en.json' => str_replace('"Existing"', '"Changed"', $baseLang),
    ], 'lang modified');

    $repoResult = static function (array $files, array $statuses, string $gitRef, array $context = []) use ($repoRoot, $groups, $dirs, $baseSha): array {
        $context += ['name_status_provided' => true, 'git_ref' => $gitRef, 'base_ref' => $baseSha];

        return mapFiles($repoRoot, $files, $groups, $dirs, $statuses, $context);
    };
    $addRepoCase = static function (string $label, array $files, array $statuses, string $gitRef, array $expect, array $context = []) use (&$cases, $repoResult): void {
        $cases[] = [$label, $expect, $repoResult($files, $statuses, $gitRef, $context)];
    };

    $addRepoCase('attest infra workflow', ['.github/workflows/tests.yml'], ['.github/workflows/tests.yml' => 'M'], $validHead, ['attest_tier' => 'infra', 'full_pest' => true, 'full_e2e' => true]);
    $addRepoCase('attest infra scripts', ['scripts/ci/foo.sh'], ['scripts/ci/foo.sh' => 'M'], $validHead, ['attest_tier' => 'infra']);
    $addRepoCase('attest infra compose', ['docker-compose.yml'], ['docker-compose.yml' => 'M'], $validHead, ['attest_tier' => 'infra']);
    $addRepoCase('attest infra testcase', ['tests/TestCase.php'], ['tests/TestCase.php' => 'M'], $validHead, ['attest_tier' => 'infra']);
    $addRepoCase('attest module backend', [$moduleAction], [$moduleAction => 'M'], $validHead, ['tier' => 'module', 'attest_tier' => 'module', 'attest_e2e_mode' => 'selective', 'android_native_needed' => false]);
    $addRepoCase(
        'android native manifest needs native',
        ['android/app/src/main/AndroidManifest.xml'],
        ['android/app/src/main/AndroidManifest.xml' => 'M'],
        $validHead,
        [
            'android_native_needed' => true,
            'attest_tier' => 'infra',
            'full_pest' => true,
            'full_e2e' => true,
            'tier' => 'core',
        ],
    );
    $addRepoCase('package json infra and native', ['package.json'], ['package.json' => 'M'], $validHead, ['attest_tier' => 'infra', 'android_native_needed' => true]);
    $addRepoCase('core additive new table migration', [$moduleAction, 'database/migrations/2027_05_01_000001_create_self_test_widgets_table.php'], [$moduleAction => 'A', 'database/migrations/2027_05_01_000001_create_self_test_widgets_table.php' => 'A'], $validHead, ['tier' => 'core', 'attest_tier' => 'core_additive', 'attest_e2e_mode' => 'selective', 'pest_has' => 'migrations', 'pest_has_all' => ['migrations', 'ulid', 'demo-integrity']]);
    $addRepoCase('core additive requires explicit name-status', [$moduleAction, 'database/migrations/2027_05_01_000001_create_self_test_widgets_table.php'], [$moduleAction => 'A', 'database/migrations/2027_05_01_000001_create_self_test_widgets_table.php' => 'A'], $validHead, ['attest_tier' => 'core_full'], ['name_status_provided' => false]);
    $addRepoCase('migration schema table rejected', [$moduleAction, 'database/migrations/2027_05_01_000003_forbidden_schema_table.php'], [$moduleAction => 'A', 'database/migrations/2027_05_01_000003_forbidden_schema_table.php' => 'A'], $forbiddenSchemaTableHead, ['attest_tier' => 'core_full']);
    $addRepoCase('migration db facade rejected', [$moduleAction, 'database/migrations/2027_05_01_000004_forbidden_db.php'], [$moduleAction => 'A', 'database/migrations/2027_05_01_000004_forbidden_db.php' => 'A'], $forbiddenDbHead, ['attest_tier' => 'core_full']);
    $addRepoCase('migration filename too old rejected', [$moduleAction, 'database/migrations/2026_12_30_000080_create_too_old_table.php'], [$moduleAction => 'A', 'database/migrations/2026_12_30_000080_create_too_old_table.php' => 'A'], $tooOldMigrationHead, ['attest_tier' => 'core_full']);
    $addRepoCase('migration existing table rejected', [$moduleAction, 'database/migrations/2027_05_01_000005_create_existing_table.php'], [$moduleAction => 'A', 'database/migrations/2027_05_01_000005_create_existing_table.php' => 'A'], $existingTableHead, ['attest_tier' => 'core_full']);
    $addRepoCase('core additive permission migration', [$moduleAction, 'database/migrations/2027_05_01_000002_add_self_test_permission.php', 'database/seeders/permissions/accounts.php'], [$moduleAction => 'A', 'database/migrations/2027_05_01_000002_add_self_test_permission.php' => 'A', 'database/seeders/permissions/accounts.php' => 'A'], $validHead, ['attest_tier' => 'core_additive', 'pest_has_all' => ['migrations', 'ulid', 'demo-integrity']]);
    $addRepoCase('permission migration existing name rejected', [$moduleAction, 'database/migrations/2027_05_01_000006_add_existing_permission.php', 'database/seeders/permissions/accounts.php'], [$moduleAction => 'A', 'database/migrations/2027_05_01_000006_add_existing_permission.php' => 'A', 'database/seeders/permissions/accounts.php' => 'M'], $existingPermissionHead, ['attest_tier' => 'core_full']);
    $addRepoCase('permission migration without seeder rejected', [$moduleAction, 'database/migrations/2027_05_01_000002_add_self_test_permission.php'], [$moduleAction => 'A', 'database/migrations/2027_05_01_000002_add_self_test_permission.php' => 'A'], $validHead, ['attest_tier' => 'core_full']);
    $addRepoCase('core additive new model', [$moduleAction, 'app/Models/SelfTestWidget.php'], [$moduleAction => 'A', 'app/Models/SelfTestWidget.php' => 'A'], $validHead, ['attest_tier' => 'core_additive', 'pest_has' => 'ulid']);
    $addRepoCase('model observedby rejected', [$moduleAction, 'app/Models/SelfTestObservedModel.php'], [$moduleAction => 'A', 'app/Models/SelfTestObservedModel.php' => 'A'], $observedModelHead, ['attest_tier' => 'core_full']);
    $addRepoCase('model existing table rejected', [$moduleAction, 'app/Models/SelfTestTableModel.php'], [$moduleAction => 'A', 'app/Models/SelfTestTableModel.php' => 'A'], $existingTableModelHead, ['attest_tier' => 'core_full']);
    $addRepoCase('core additive listener and event', [$moduleAction, 'app/Events/SelfTestEvent.php', 'app/Listeners/SelfTestListener.php'], [$moduleAction => 'A', 'app/Events/SelfTestEvent.php' => 'A', 'app/Listeners/SelfTestListener.php' => 'A'], $validHead, ['attest_tier' => 'core_additive']);
    $addRepoCase('listener subscribe rejected', [$moduleAction, 'app/Listeners/SelfTestSubscribeListener.php'], [$moduleAction => 'A', 'app/Listeners/SelfTestSubscribeListener.php' => 'A'], $subscribeListenerHead, ['attest_tier' => 'core_full']);
    $addRepoCase('listener event not added rejected', [$moduleAction, 'app/Listeners/SelfTestMissingEventListener.php'], [$moduleAction => 'A', 'app/Listeners/SelfTestMissingEventListener.php' => 'A'], $missingEventListenerHead, ['attest_tier' => 'core_full']);
    $addRepoCase('core additive policy with model', [$moduleAction, 'app/Models/SelfTestPolicyModel.php', 'app/Policies/SelfTestPolicyModelPolicy.php'], [$moduleAction => 'A', 'app/Models/SelfTestPolicyModel.php' => 'A', 'app/Policies/SelfTestPolicyModelPolicy.php' => 'A'], $validHead, ['attest_tier' => 'core_additive']);
    $addRepoCase('policy without model rejected', [$moduleAction, 'app/Policies/OrphanPolicy.php'], [$moduleAction => 'A', 'app/Policies/OrphanPolicy.php' => 'A'], $orphanPolicyHead, ['attest_tier' => 'core_full']);
    $addRepoCase('core additive factory with model', [$moduleAction, 'app/Models/SelfTestFactoryModel.php', 'database/factories/SelfTestFactoryModelFactory.php'], [$moduleAction => 'A', 'app/Models/SelfTestFactoryModel.php' => 'A', 'database/factories/SelfTestFactoryModelFactory.php' => 'A'], $validHead, ['attest_tier' => 'core_additive']);
    $addRepoCase('core additive console command', [$moduleAction, 'app/Console/Commands/SelfTestUniqueCommand.php'], [$moduleAction => 'A', 'app/Console/Commands/SelfTestUniqueCommand.php' => 'A'], $validHead, ['attest_tier' => 'core_additive']);
    $addRepoCase('core additive scale benchmark command', ['app/Console/Commands/RunScaleBenchmarkCommand.php', 'tests/Feature/Scale/GlScaleBenchmarkCommandTest.php'], ['app/Console/Commands/RunScaleBenchmarkCommand.php' => 'A', 'tests/Feature/Scale/GlScaleBenchmarkCommandTest.php' => 'A'], $validHead, ['tier' => 'core', 'attest_tier' => 'core_additive', 'attest_e2e_mode' => 'none', 'pest_has' => 'general-ledger', 'e2e_dirs_empty' => true]);
    $addRepoCase('console signature collision rejected', [$moduleAction, 'app/Console/Commands/SelfTestCollisionCommand.php'], [$moduleAction => 'A', 'app/Console/Commands/SelfTestCollisionCommand.php' => 'A'], $collisionCommandHead, ['attest_tier' => 'core_full']);
    $addRepoCase('core additive export adds export groups', [$moduleAction, 'app/Exports/SelfTestExport.php'], [$moduleAction => 'A', 'app/Exports/SelfTestExport.php' => 'A'], $validHead, ['attest_tier' => 'core_additive', 'pest_has_all' => ['exports', 'export-number-format']]);
    $addRepoCase('core additive demo seeder', [$moduleAction, 'database/seeders/DemoSelfTestSeeder.php'], [$moduleAction => 'A', 'database/seeders/DemoSelfTestSeeder.php' => 'A'], $validHead, ['attest_tier' => 'core_additive', 'pest_has_all' => ['demo-integrity', 'sample-data-seeders'], 'smoke_has_all' => E2E_SMOKE_SPECS]);
    $addRepoCase('existing demo seeder modified rejected', [$moduleAction, 'database/seeders/DemoSelfTestSeeder.php'], [$moduleAction => 'A', 'database/seeders/DemoSelfTestSeeder.php' => 'M'], $validHead, ['attest_tier' => 'core_full']);
    $dropInDemoSeeder = 'database/seeders/demo/accounting-books.php';
    $dropInDemoSeederTest = 'tests/Feature/AccountingBooks/DemoAccountingBooksSeederTest.php';
    $dropInDemoExpect = [
        'tier' => 'core',
        'attest_tier' => 'core_additive',
        'attest_e2e_mode' => 'selective',
        'pest_has_all' => ['accounting-books', 'demo-integrity', 'sample-data-seeders', 'sales-o2c-demo-seeder'],
        'e2e_has' => 'accounting-books',
        'smoke_has_all' => E2E_SMOKE_SPECS,
    ];
    $addRepoCase('core additive drop-in demo seeder added', [$dropInDemoSeeder, $dropInDemoSeederTest], [$dropInDemoSeeder => 'A', $dropInDemoSeederTest => 'A'], $validHead, $dropInDemoExpect);
    $addRepoCase('core additive drop-in demo seeder modified', [$dropInDemoSeeder, $dropInDemoSeederTest], [$dropInDemoSeeder => 'M', $dropInDemoSeederTest => 'M'], $validHead, $dropInDemoExpect);
    $addRepoCase('drop-in demo seeder requires explicit name-status', [$dropInDemoSeeder, $dropInDemoSeederTest], [$dropInDemoSeeder => 'M', $dropInDemoSeederTest => 'M'], $validHead, ['attest_tier' => 'core_full'], ['name_status_provided' => false]);
    $addRepoCase('core non-demo seeder modified rejected', [$moduleAction, 'database/seeders/CoaSeeder.php'], [$moduleAction => 'A', 'database/seeders/CoaSeeder.php' => 'M'], $validHead, ['attest_tier' => 'core_full']);
    $addRepoCase('uploads additive accepted', [$moduleAction, 'config/uploads.php'], [$moduleAction => 'A', 'config/uploads.php' => 'M'], $uploadsAdditiveHead, ['attest_tier' => 'core_additive', 'pest_has_all' => ['uploads', 'security', 'architecture']]);
    $addRepoCase('uploads modified rejected', [$moduleAction, 'config/uploads.php'], [$moduleAction => 'A', 'config/uploads.php' => 'M'], $uploadsModifiedHead, ['attest_tier' => 'core_full']);
    $addRepoCase('uploads without base ref rejected', [$moduleAction, 'config/uploads.php'], [$moduleAction => 'A', 'config/uploads.php' => 'M'], $uploadsAdditiveHead, ['attest_tier' => 'core_full'], ['base_ref' => '']);
    $addRepoCase('console additive accepted', [$moduleAction, 'routes/console.php'], [$moduleAction => 'A', 'routes/console.php' => 'M'], $consoleAdditiveHead, ['attest_tier' => 'core_additive', 'pest_has' => 'architecture']);
    $addRepoCase('console modified rejected', [$moduleAction, 'routes/console.php'], [$moduleAction => 'A', 'routes/console.php' => 'M'], $consoleModifiedHead, ['attest_tier' => 'core_full']);
    $addRepoCase('database seeder additive accepted', [$moduleAction, 'database/seeders/DatabaseSeeder.php'], [$moduleAction => 'A', 'database/seeders/DatabaseSeeder.php' => 'M'], $seederAdditiveHead, ['attest_tier' => 'core_additive', 'pest_has_all' => ['demo-integrity', 'sample-data-seeders'], 'smoke_has_all' => E2E_SMOKE_SPECS]);
    $addRepoCase('database seeder modified rejected', [$moduleAction, 'database/seeders/DatabaseSeeder.php'], [$moduleAction => 'A', 'database/seeders/DatabaseSeeder.php' => 'M'], $seederModifiedHead, ['attest_tier' => 'core_full']);
    $addRepoCase('root lang additive accepted', [$moduleAction, 'lang/en.json'], [$moduleAction => 'A', 'lang/en.json' => 'M'], $langAdditiveHead, ['attest_tier' => 'core_additive', 'pest_has' => 'locale', 'smoke_has' => 'tests/e2e/misc/i18n-shell-id.spec.ts']);
    $addRepoCase('root lang modified rejected', [$moduleAction, 'lang/en.json'], [$moduleAction => 'A', 'lang/en.json' => 'M'], $langModifiedHead, ['attest_tier' => 'core_full']);
    $addRepoCase('core full support file', [$moduleAction, 'app/Support/CoreThing.php'], [$moduleAction => 'A', 'app/Support/CoreThing.php' => 'M'], $coreSupportHead, ['tier' => 'core', 'attest_tier' => 'core_full', 'attest_e2e_mode' => 'full', 'full_pest' => true, 'full_e2e' => true]);
    $addRepoCase('core full provider rejected', [$moduleAction, 'app/Providers/CoreProvider.php'], [$moduleAction => 'A', 'app/Providers/CoreProvider.php' => 'A'], $coreSupportHead, ['attest_tier' => 'core_full']);
    file_put_contents($repoRoot . '/.github/ci/e2e-quarantine.txt', "tests/e2e/misc/login-dashboard.spec.ts\n");
    $addRepoCase('smoke specs quarantine active', [$moduleAction, 'database/seeders/DemoSelfTestSeeder.php'], [$moduleAction => 'A', 'database/seeders/DemoSelfTestSeeder.php' => 'A'], $validHead, ['attest_tier' => 'core_additive', 'smoke_has' => 'tests/e2e/misc/i18n-shell-id.spec.ts', 'smoke_not_has' => 'tests/e2e/misc/login-dashboard.spec.ts']);
    file_put_contents($repoRoot . '/.github/ci/e2e-quarantine.txt', '');

    $cliDir = $tmpRoot . '/cli';
    mkdir($cliDir, 0700, true);
    file_put_contents($cliDir . '/files.txt', $moduleAction . "\n" . 'database/migrations/2027_05_01_000001_create_self_test_widgets_table.php' . "\n");
    file_put_contents($cliDir . '/status.txt', "A\t{$moduleAction}\nA\tdatabase/migrations/2027_05_01_000001_create_self_test_widgets_table.php\n");
    $cliRun = static function (array $args): array {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($args, $descriptors, $pipes);
        if (! is_resource($process)) {
            return ['code' => -1, 'out' => '', 'err' => 'proc_open failed'];
        }
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) ?: '';
        $err = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return ['code' => $code, 'out' => $out, 'err' => $err];
    };
    $cliJson = $cliRun(['php', $root . '/scripts/ci/affected-tests.php', '--files', $cliDir . '/files.txt', '--name-status', $cliDir . '/status.txt', '--git-ref', $validHead, '--base-ref', $baseSha, '--repo', $repoRoot]);
    $decoded = json_decode($cliJson['out'], true);
    $cases[] = ['cli --name-status --git-ref --base-ref', ['attest_tier' => 'core_additive', 'pest_has' => 'migrations'], is_array($decoded) ? $decoded : ['attest_tier' => 'parse_failed', 'pest_groups' => []]];
    file_put_contents($cliDir . '/module.txt', $moduleAction . "\n");
    $cliBackward = $cliRun(['php', $root . '/scripts/ci/affected-tests.php', '--files', $cliDir . '/module.txt', '--repo', $repoRoot]);
    $decodedBackward = json_decode($cliBackward['out'], true);
    $cases[] = ['cli --files backward compatible', ['attest_tier' => 'module'], is_array($decodedBackward) ? $decodedBackward : ['attest_tier' => 'parse_failed']];
    file_put_contents($cliDir . '/rename.txt', "R100\told.php\tnew.php\n");
    $cliRename = $cliRun(['php', $root . '/scripts/ci/affected-tests.php', '--name-status', $cliDir . '/rename.txt', '--repo', $repoRoot]);
    if ($cliRename['code'] === 0) {
        $failures++;
        fwrite(STDERR, "FAIL rename name-status should be rejected\n");
    }
    removeDir($tmpRoot);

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
                $key === 'pest_has_all' => array_diff($value, $result['pest_groups']) === [],
                $key === 'e2e_has' => in_array($value, $result['e2e_dirs'], true),
                $key === 'smoke_has' => in_array($value, $result['e2e_smoke_specs'], true),
                $key === 'smoke_has_all' => array_diff($value, $result['e2e_smoke_specs']) === [],
                $key === 'smoke_not_has' => ! in_array($value, $result['e2e_smoke_specs'], true),
                $key === 'ignored_has' => in_array($value, $result['ignored'], true),
                $key === 'pest_groups_empty' => ($result['pest_groups'] === []) === $value,
                $key === 'pest_groups_exact' => $result['pest_groups'] === $value,
                $key === 'e2e_has_all' => array_diff($value, $result['e2e_dirs']) === [],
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

$files = [];
$statuses = [];
$nameStatusProvided = false;
if (isset($opts['name-status'])) {
    $statusRaw = @file_get_contents($opts['name-status']);
    if ($statusRaw === false) {
        fwrite(STDERR, "cannot read --name-status file\n");
        exit(2);
    }
    foreach (preg_split('/\R/', (string) $statusRaw) ?: [] as $line) {
        $line = rtrim($line, "\r\n");
        if (trim($line) === '') {
            continue;
        }
        $parts = explode("\t", $line);
        if (count($parts) < 2) {
            fwrite(STDERR, "invalid --name-status line: {$line}\n");
            exit(2);
        }
        $status = trim($parts[0]);
        $path = preg_replace('#^\./#', '', trim($parts[1])) ?? '';
        if ($status === '' || $path === '') {
            fwrite(STDERR, "invalid --name-status line: {$line}\n");
            exit(2);
        }
        if (str_starts_with($status, 'R') || str_starts_with($status, 'C')) {
            fwrite(STDERR, "rename/copy statuses are not supported; use --no-renames ({$line})\n");
            exit(2);
        }
        $statuses[$path] = $status;
        $files[] = $path;
    }
    $nameStatusProvided = $statuses !== [];
}

if (isset($opts['files'])) {
    $raw = @file_get_contents($opts['files']);
    if ($raw === false) {
        fwrite(STDERR, "cannot read --files file\n");
        exit(2);
    }
    $fileList = [];
    foreach (preg_split('/\R/', (string) $raw) ?: [] as $line) {
        $path = preg_replace('#^\./#', '', trim($line)) ?? '';
        if ($path !== '') {
            $fileList[] = $path;
        }
    }
    if (! $nameStatusProvided) {
        $files = $fileList;
    } elseif ($fileList !== []) {
        $files = $fileList;
    }
} elseif (! $nameStatusProvided) {
    $raw = stream_get_contents(STDIN);
    foreach (preg_split('/\R/', (string) $raw) ?: [] as $line) {
        $path = preg_replace('#^\./#', '', trim($line)) ?? '';
        if ($path !== '') {
            $files[] = $path;
        }
    }
}

$files = array_values(array_filter($files));
if ($files === []) {
    // Empty diff: run nothing (docs/no-op), not FULL.
    echo json_encode([
        'full_pest' => false,
        'full_e2e' => false,
        'tier' => 'docs',
        'attest_tier' => 'none',
        'e2e_mode' => 'none',
        'attest_e2e_mode' => 'none',
        'mobile_needed' => false,
        'android_native_needed' => false,
        'pest_groups' => [],
        'e2e_dirs' => [],
        'e2e_smoke_specs' => [],
        'ignored' => [],
        'reasons' => ['no_changes'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

$result = mapFiles($root, $files, $groups, $e2eDirs, $statuses, [
    'name_status_provided' => $nameStatusProvided,
    'git_ref' => (string) ($opts['git-ref'] ?? ''),
    'base_ref' => (string) ($opts['base-ref'] ?? ''),
]);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
exit(0);
