<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/*
 * Pagar "zero-rework" (#1128): pemeriksaan statis/filesystem yang cepat supaya
 * pola penyebab putaran perbaikan review gagal lokal, bukan di CI/review.
 * Tanpa database dan tanpa seed.
 */
uses()->group('architecture');

const ZERO_REWORK_MIGRATION_FLOOR = '2026_12_30_000090';

const ZERO_REWORK_PROTECTED_FK_COLUMNS = [
    'branch_id',
    'company_id',
    'project_id',
    'project_task_id',
    'journal_entry_id',
];

/**
 * Controller yang memakai ResolvesBranchScope (atau ResolvesWmsScope) tetapi belum
 * punya cakupan perusahaan, per kondisi origin/main saat guard ini ditambahkan.
 * Daftar ini hanya boleh MENYUSUT: controller baru wajib memakai
 * CompanyScopeResolver / ResolvesCompanyScope / ScopesProjectChildren.
 * Path relatif terhadap app/Http/Controllers.
 */
const ZERO_REWORK_LEGACY_BRANCH_ONLY_CONTROLLERS = [
    'AgingDashboardController.php',
    'ApPaymentController.php',
    'ApprovalMonitoringController.php',
    'ArReceiptController.php',
    'AssetController.php',
    'AssetDashboardController.php',
    'Crm/CrmActivityController.php',
    'Crm/CrmLeadController.php',
    'Crm/CrmOpportunityController.php',
    'Currency/FxRevaluationController.php',
    'DashboardController.php',
    'DeliveryOrderController.php',
    'DocumentSequenceController.php',
    'ExchangeRateController.php',
    'FinancialDashboardController.php',
    'Hr/AttendanceRecordController.php',
    'Hr/EmployeeLeaveBalanceController.php',
    'Hr/LeaveRequestController.php',
    'Hr/OvertimeRequestController.php',
    'Hr/PayrollRunController.php',
    'Hr/PublicHolidayController.php',
    'HrProfileController.php',
    'JournalEntryController.php',
    'LandedCostController.php',
    'Manufacturing/BillOfMaterialController.php',
    'Manufacturing/ProductionOrderController.php',
    'PipelineDashboardController.php',
    'ProductPriceController.php',
    'PurchaseOrderController.php',
    'SalesOrderController.php',
    'SalesQuotationController.php',
    'SalesReturnController.php',
    'StockMonitorController.php',
    'Subscriptions/CustomerSubscriptionController.php',
    'Subscriptions/SubscriptionBillingRunController.php',
    'Subscriptions/SubscriptionPlanController.php',
    'Tax/CoretaxExportController.php',
    'Tax/TaxInvoiceController.php',
    'Tax/TaxReconciliationReportController.php',
    'Tax/WithholdingTaxSlipController.php',
    'Treasury/CashAdvanceController.php',
    'Treasury/ExpenseClaimController.php',
    'Treasury/PettyCashFundController.php',
    'Treasury/PettyCashTransactionController.php',
    'VehicleLoanController.php',
    'Wms/ProductLotController.php',
    'Wms/ProductSerialController.php',
    'Wms/WmsBarcodeLookupController.php',
];

/**
 * Temukan baris `->nullOnDelete()` atau `->onDelete('set null')` pada FK terlindungi di sumber migrasi.
 * Pengecualian: komentar `// @allow-null-on-delete: <alasan>` (dengan alasan tidak kosong) pada
 * pernyataan yang sama atau tepat sebelum pernyataan tersebut.
 *
 * @return list<string> deskripsi pelanggaran (nomor baris + kolom)
 */
function zeroReworkFindNullOnDeleteViolations(string $source): array
{
    $lines = explode("\n", $source);
    $violations = [];

    foreach ($lines as $index => $line) {
        if (! str_contains($line, 'nullOnDelete(') && preg_match('/->\s*onDelete\(\s*[\'"]set null[\'"]\s*\)/i', $line) !== 1) {
            continue;
        }
        if (preg_match('#^\s*(//|\*|/\*)#', $line)) {
            continue;
        }

        // Mundur ke awal pernyataan (baris sebelumnya yang berakhir `;`, `{`, atau `}`).
        $start = $index;
        while ($start > 0) {
            $previous = rtrim($lines[$start - 1]);
            if ($previous === '' || preg_match('#(;|\{|\})\s*(//.*)?$#', $previous)) {
                break;
            }
            $start--;
        }

        $statement = implode("\n", array_slice($lines, $start, $index - $start + 1));
        $leadingComment = $start > 0 ? $lines[$start - 1] : '';

        $allowPattern = '/@allow-null-on-delete:\h*\S/';
        if (preg_match($allowPattern, $statement) === 1 || preg_match($allowPattern, $leadingComment) === 1) {
            continue;
        }

        foreach (ZERO_REWORK_PROTECTED_FK_COLUMNS as $column) {
            if (preg_match("/(foreignId|foreign|unsignedBigInteger|foreignUlid)\(\s*['\"]{$column}['\"]/", $statement)) {
                $violations[] = 'line ' . ($index + 1) . ": {$column}";
            }
        }
    }

    return $violations;
}

/**
 * @return list<string> path relatif (terhadap app/Http/Controllers) controller ber-ResolvesBranchScope tanpa cakupan perusahaan
 */
function zeroReworkBranchOnlyControllers(): array
{
    $base = app_path('Http/Controllers');
    $found = [];

    foreach (File::allFiles($base) as $file) {
        if (! str_ends_with($file->getFilename(), 'Controller.php')) {
            continue;
        }
        $source = File::get($file->getPathname());

        $usesBranchScope = preg_match('/^[ \t]+use\s+[^;{]*\b(ResolvesBranchScope|ResolvesWmsScope)\b[^;]*;/m', $source) === 1;
        $hasCompanyScope = preg_match('/\b(CompanyScopeResolver|ResolvesCompanyScope|ScopesProjectChildren)\b/', $source) === 1;

        if ($usesBranchScope && ! $hasCompanyScope) {
            $found[] = str_replace('\\', '/', $file->getRelativePathname());
        }
    }

    sort($found);

    return $found;
}

/**
 * @return array<string, bool> kunci terjemahan datar pada locale
 */
function zeroReworkLocaleKeys(string $locale): array
{
    $decoded = json_decode(File::get(lang_path("{$locale}.json")), true, 512, JSON_THROW_ON_ERROR);

    return array_fill_keys(array_keys($decoded), true);
}

test('migrations from the floor onward never use nullOnDelete on financial or tenant foreign keys', function () {
    $violations = [];
    $migrations = File::files(database_path('migrations'));

    // Sanity: direktori terbaca. Jumlah berkas >= floor boleh 0 (guard menjaga migrasi masa depan).
    expect(count($migrations))->toBeGreaterThan(100);

    foreach ($migrations as $file) {
        if (strcmp($file->getFilename(), ZERO_REWORK_MIGRATION_FLOOR) < 0) {
            continue;
        }
        foreach (zeroReworkFindNullOnDeleteViolations(File::get($file->getPathname())) as $violation) {
            $violations[] = "{$file->getFilename()} {$violation}";
        }
    }

    expect($violations)->toBe([], "FK finansial/tenant memakai nullOnDelete() (pakai restrictOnDelete() + 422 in-use, atau tambahkan '// @allow-null-on-delete: <alasan>'):\n" . implode("\n", $violations));
});

test('nullOnDelete detector flags protected columns and honors the explicit allow comment', function () {
    $flagged = <<<'PHP'
$table->foreignId('branch_id')
    ->nullable()
    ->constrained()
    ->nullOnDelete();
PHP;
    $allowedSameStatement = <<<'PHP'
$table->foreignId('journal_entry_id')
    ->nullable()
    ->constrained()
    ->nullOnDelete(); // @allow-null-on-delete: referensi opsional historis
PHP;
    $allowedLeadingComment = <<<'PHP'
// @allow-null-on-delete: referensi opsional historis
$table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
PHP;
    $unprotected = "\$table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();";
    $flaggedOnDelete = "\$table->foreignId('company_id')->nullable()->constrained()->onDelete('set null');";
    $emptyReason = "// @allow-null-on-delete:\n\$table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();";

    expect(zeroReworkFindNullOnDeleteViolations($flagged))->toHaveCount(1)
        ->and(zeroReworkFindNullOnDeleteViolations($flaggedOnDelete))->toHaveCount(1)
        ->and(zeroReworkFindNullOnDeleteViolations($emptyReason))->toHaveCount(1)
        ->and(zeroReworkFindNullOnDeleteViolations($allowedSameStatement))->toBe([])
        ->and(zeroReworkFindNullOnDeleteViolations($allowedLeadingComment))->toBe([])
        ->and(zeroReworkFindNullOnDeleteViolations($unprotected))->toBe([]);
});

test('every literal ApiErrorException::translated code in app is documented and translated in en and id', function () {
    $docs = File::get(base_path('docs/api-error-codes.md'));
    preg_match_all('/^\| `([a-z0-9_]+\.[a-z0-9_.]+)` \|/m', $docs, $docMatches);
    $documented = array_flip($docMatches[1]);

    $en = zeroReworkLocaleKeys('en');
    $id = zeroReworkLocaleKeys('id');

    $pattern = "/ApiErrorException::translated\(\s*[^,]+,\s*'([a-z0-9_]+\.[a-z0-9_.]+)'\s*,\s*'([^']+)'/";
    $problems = [];
    $codes = [];

    foreach (File::allFiles(app_path()) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $source = File::get($file->getPathname());
        if (! str_contains($source, 'ApiErrorException::translated(')) {
            continue;
        }

        preg_match_all($pattern, $source, $matches, PREG_SET_ORDER);
        foreach ($matches as [, $code, $translationKey]) {
            $codes[$code] = true;
            $path = 'app/' . str_replace('\\', '/', $file->getRelativePathname());

            if (! isset($documented[$code])) {
                $problems[] = "{$path}: '{$code}' belum ada di docs/api-error-codes.md";
            }
            if (! isset($en[$translationKey])) {
                $problems[] = "{$path}: kunci '{$translationKey}' belum ada di lang/en.json";
            }
            if (! isset($id[$translationKey])) {
                $problems[] = "{$path}: kunci '{$translationKey}' belum ada di lang/id.json";
            }
        }
    }

    expect(count($codes))->toBeGreaterThan(100);
    expect(array_values(array_unique($problems)))->toBe([]);
});

test('controllers using ResolvesBranchScope also resolve the company scope unless explicitly legacy', function () {
    $branchOnly = zeroReworkBranchOnlyControllers();
    $legacy = ZERO_REWORK_LEGACY_BRANCH_ONLY_CONTROLLERS;

    $newOffenders = array_values(array_diff($branchOnly, $legacy));
    expect($newOffenders)->toBe([], 'Controller baru memakai ResolvesBranchScope tanpa CompanyScopeResolver/ResolvesCompanyScope/ScopesProjectChildren: ' . implode(', ', $newOffenders));

    // Allowlist boleh menyusut tanpa mematahkan CI saat controller lama di-upgrade; pastikan entri unik dan berkas ada.
    expect(array_unique($legacy))->toHaveCount(count($legacy));

    foreach ($legacy as $entry) {
        expect(File::exists(app_path('Http/Controllers/' . $entry)))->toBeTrue("Entri LEGACY_BRANCH_ONLY_CONTROLLERS tidak ditemukan di disk: {$entry}");
    }
});

test('local duplication checker passes clean files and fails on duplicated blocks', function () {
    $node = (new ExecutableFinder)->find('node');
    if ($node === null) {
        $this->markTestSkipped('node is not available in this environment.');
    }

    $directory = storage_path('framework/testing/duplication-' . bin2hex(random_bytes(4)));

    $duplicated = collect(range(1, 12))
        ->map(fn (int $i) => "    const value{$i} = computeSomething(argument{$i}, options.flag{$i});")
        ->implode("\n");
    $unique = collect(range(1, 12))
        ->map(fn (int $i) => "    const other{$i} = somethingElse(parameter{$i}, config.key{$i});")
        ->implode("\n");

    $clean = "{$directory}/clean.ts";
    $dupA = "{$directory}/dupA.ts";
    $dupB = "{$directory}/dupB.ts";

    try {
        File::ensureDirectoryExists($directory);
        File::put($clean, "export function clean() {\n{$unique}\n}\n");
        File::put($dupA, "export function a() {\n{$duplicated}\n}\n");
        File::put($dupB, "export function b() {\n{$duplicated}\n}\n");

        $run = function (array $files) use ($node): Process {
            $process = new Process([$node, 'scripts/check-duplication.mjs', '--files', ...$files], base_path());
            $process->setTimeout(30)->run();

            return $process;
        };

        $passing = $run([$clean]);
        expect($passing->getExitCode())->toBe(0, $passing->getErrorOutput() . $passing->getOutput());

        $failing = $run([$dupA, $dupB]);
        expect($failing->getExitCode())->toBe(1)
            ->and($failing->getErrorOutput())->toContain('dupA.ts:2-13 <-> ')->toContain('dupB.ts:2-13');
    } finally {
        File::deleteDirectory($directory);
    }
});
