<?php

use App\Http\Controllers\AssetReportController;
use App\Models\Account;
use App\Models\ApPayment;
use App\Models\Asset;
use App\Models\AssetMaintenance;
use App\Models\Branch;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\SupplierBill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
 * Batas perusahaan aktif pada laporan keuangan & aset (daftar, ringkasan, ekspor), batas cabang pada lima laporan
 * yang baru mendapatkannya, dan realisasi budget variance. Ekspor dibaca dari berkas yang benar-benar ditulis.
 */

uses(RefreshDatabase::class)->group('finance-asset-report-scope');

beforeEach(function () {
    Storage::fake('public');

    // exportRegister() belum punya rute; rute khusus tes ini memakai middleware yang sama dengan rute laporan.
    Route::middleware(['api', 'auth:sanctum', 'permission:asset'])
        ->post('api/reports/assets/register/export', [AssetReportController::class, 'exportRegister']);
});

/**
 * `code` = field kode baris pada payload, `heading` = judul kolomnya pada ekspor, `total` = kunci
 * `summary.totals` (null = laporan tanpa ringkasan).
 *
 * @return array<string, array{permission: string, path: string, code: string, heading: string, total: string|null}>
 */
function farsReports(): array
{
    $invoice = ['code' => 'customer_invoice.invoice_number', 'heading' => 'Invoice Number'];
    $bill = ['code' => 'bill.number', 'heading' => 'Bill Number', 'total' => 'amount_due'];
    $asset = ['permission' => 'asset', 'code' => 'asset_code', 'heading' => 'Asset Code'];

    return [
        'ar-aging' => [...$invoice, 'permission' => 'ar_aging_report', 'path' => '/api/reports/ar-aging', 'total' => 'amount_due'],
        'ar-outstanding' => [...$invoice, 'permission' => 'ar_outstanding_report', 'path' => '/api/reports/ar-outstanding', 'total' => 'amount_due'],
        'customer-statement' => [...$invoice, 'permission' => 'customer_statement_report', 'path' => '/api/reports/customer-statement', 'total' => null],
        'ap-aging' => [...$bill, 'permission' => 'ap_aging_report', 'path' => '/api/reports/ap-aging'],
        'ap-outstanding' => [...$bill, 'permission' => 'ap_outstanding_report', 'path' => '/api/reports/ap-outstanding'],
        'ap-payment-history' => [
            'permission' => 'ap_payment_history_report',
            'path' => '/api/reports/ap-payment-history',
            'code' => 'payment.number',
            'heading' => 'Payment Number',
            'total' => 'total_amount',
        ],
        'book-value-depreciation' => [...$asset, 'path' => '/api/reports/book-value-depreciation', 'total' => null],
        'maintenance-cost' => [...$asset, 'path' => '/api/reports/maintenance-cost', 'total' => 'cost'],
        'asset-register' => [...$asset, 'path' => '/api/reports/assets/register', 'total' => 'purchase_cost'],
    ];
}

/**
 * @param  array<string, mixed>  $attributes
 */
function farsInvoice(Branch $branch, string $number, int $amount, array $attributes = []): CustomerInvoice
{
    return CustomerInvoice::factory()->create([
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'invoice_number' => $number,
        'invoice_date' => '2026-01-10',
        'due_date' => '2026-02-10',
        'status' => 'sent',
        'grand_total' => $amount,
        'amount_received' => 0,
        'amount_due' => $amount,
        ...$attributes,
    ]);
}

/**
 * Satu baris laporan milik cabang $branch beserta perusahaannya.
 */
function farsSeedRow(string $report, Branch $branch, string $code, int $amount): void
{
    $owner = ['company_id' => $branch->company_id, 'branch_id' => $branch->id];
    $asset = fn (int $cost): Asset => Asset::factory()->create([
        ...$owner, 'asset_code' => $code, 'status' => 'active', 'purchase_cost' => $cost,
    ]);

    match ($report) {
        'ar-aging', 'ar-outstanding', 'customer-statement' => farsInvoice($branch, $code, $amount),
        'ap-aging', 'ap-outstanding' => SupplierBill::factory()->confirmed()->create([
            ...$owner, 'bill_number' => $code, 'bill_date' => '2026-01-10', 'due_date' => '2026-02-10',
            'grand_total' => $amount, 'amount_due' => $amount,
        ]),
        'ap-payment-history' => ApPayment::factory()->confirmed()->create([
            ...$owner, 'payment_number' => $code, 'payment_date' => '2026-01-10', 'total_amount' => $amount,
        ]),
        'maintenance-cost' => AssetMaintenance::factory()->create([
            'asset_id' => $asset(1_000_000)->id, 'performed_at' => '2026-01-10', 'cost' => $amount,
        ]),
        'book-value-depreciation', 'asset-register' => $asset($amount),
    };
}

/**
 * Baris FARS-A (100000) di perusahaan default dan FARS-B (700000) di perusahaan kedua.
 *
 * @return array{0: Branch, 1: Branch}
 */
function farsSeedTwoCompanies(string $report): array
{
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    expect($branchB->company_id)->not->toBe($branchA->company_id);

    farsSeedRow($report, $branchA, 'FARS-A', 100000);
    farsSeedRow($report, $branchB, 'FARS-B', 700000);

    return [$branchA, $branchB];
}

/**
 * Baris FARS-A (100000) dan FARS-B (700000) di dua cabang perusahaan yang sama.
 *
 * @return array{0: Branch, 1: Branch}
 */
function farsSeedTwoBranches(string $report): array
{
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    expect($branchB->company_id)->toBe($branchA->company_id);

    farsSeedRow($report, $branchA, 'FARS-A', 100000);
    farsSeedRow($report, $branchB, 'FARS-B', 700000);

    return [$branchA, $branchB];
}

/**
 * Tanpa $branch: karyawan perusahaan default yang tidak terikat cabang.
 *
 * @param  array<int, string>  $extraPermissions
 */
function farsActingAs(string $permission, ?Branch $branch = null, array $extraPermissions = []): void
{
    Sanctum::actingAs(CreatesBranchScopedUser::make($branch?->id, [$permission], $extraPermissions), ['*']);
}

/**
 * @param  array<string, mixed>  $query
 * @param  array<string, string>  $headers
 * @return array{codes: array<int, string>, total: string|null}
 */
function farsList(string $report, array $query = [], array $headers = []): array
{
    $config = farsReports()[$report];
    $json = getJson($config['path'] . '?' . http_build_query($query), $headers)->assertOk()->json();

    return [
        'codes' => collect($json['data'])->pluck($config['code'])->sort()->values()->all(),
        'total' => $config['total'] === null ? null : data_get($json, 'summary.totals.' . $config['total']),
    ];
}

/**
 * Isi kolom $heading pada berkas ekspor.
 *
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $headers
 * @return array<int, mixed>
 */
function farsExportColumn(string $path, string $heading, array $payload = [], array $headers = []): array
{
    $filename = postJson($path . '/export', $payload, $headers)->assertOk()->json('filename');
    $rows = Excel::toArray(null, 'exports/' . $filename, 'public')[0];
    $column = array_search($heading, array_shift($rows), true);
    expect($column)->not->toBeFalse();

    return collect($rows)->pluck($column)->sort()->values()->all();
}

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $headers
 * @return array<int, mixed>
 */
function farsExport(string $report, array $payload = [], array $headers = []): array
{
    $config = farsReports()[$report];

    return farsExportColumn($config['path'], $config['heading'], $payload, $headers);
}

dataset('fars-reports', array_keys(farsReports()));
dataset('fars-summary-reports', array_keys(array_filter(farsReports(), fn (array $config): bool => $config['total'] !== null)));
dataset('fars-currency-guarded-reports', ['ar-aging', 'ar-outstanding', 'ap-aging', 'ap-outstanding']);
dataset('fars-branch-reports', ['customer-statement', 'ap-payment-history', 'book-value-depreciation', 'maintenance-cost', 'asset-register']);

// ---------------------------------------------------------------------------
// Batas perusahaan
// ---------------------------------------------------------------------------

test('list only has rows of the active company', function (string $report) {
    farsSeedTwoCompanies($report);
    farsActingAs(farsReports()[$report]['permission']);

    expect(farsList($report)['codes'])->toBe(['FARS-A']);
})->with('fars-reports');

test('summary totals only count the active company', function (string $report) {
    farsSeedTwoCompanies($report);
    farsActingAs(farsReports()[$report]['permission']);

    expect(farsList($report)['total'])->toBe('100000.00');
})->with('fars-summary-reports');

test('export only has rows of the active company', function (string $report) {
    farsSeedTwoCompanies($report);
    farsActingAs(farsReports()[$report]['permission']);

    expect(farsExport($report))->toBe(['FARS-A']);
})->with('fars-reports');

test('view_all_companies with X-Company-Id lists the other company', function (string $report) {
    [, $branchB] = farsSeedTwoCompanies($report);
    farsActingAs(farsReports()[$report]['permission'], extraPermissions: ['view_all_companies']);

    expect(farsList($report, headers: ['X-Company-Id' => (string) $branchB->company_id]))->toBe([
        'codes' => ['FARS-B'],
        'total' => farsReports()[$report]['total'] === null ? null : '700000.00',
    ]);
})->with('fars-reports');

test('view_all_companies with X-Company-Id exports the other company', function (string $report) {
    [, $branchB] = farsSeedTwoCompanies($report);
    farsActingAs(farsReports()[$report]['permission'], extraPermissions: ['view_all_companies']);

    expect(farsExport($report, headers: ['X-Company-Id' => (string) $branchB->company_id]))->toBe(['FARS-B']);
})->with('fars-reports');

test('foreign currency documents of another company do not block the report', function (string $report) {
    [, $branchB] = farsSeedTwoCompanies($report);
    $model = str_starts_with($report, 'ar-') ? CustomerInvoice::class : SupplierBill::class;
    $model::query()->where('company_id', $branchB->company_id)->update(['currency' => 'USD']);
    farsActingAs(farsReports()[$report]['permission']);

    expect(farsList($report)['codes'])->toBe(['FARS-A'])
        ->and(farsExport($report))->toBe(['FARS-A']);
})->with('fars-currency-guarded-reports');

// ---------------------------------------------------------------------------
// Batas cabang (lima laporan yang baru mendapatkannya)
// ---------------------------------------------------------------------------

test('user tied to one branch only lists that branch', function (string $report) {
    [$branchA, $branchB] = farsSeedTwoBranches($report);
    farsActingAs(farsReports()[$report]['permission'], $branchA);

    $own = ['codes' => ['FARS-A'], 'total' => farsReports()[$report]['total'] === null ? null : '100000.00'];

    expect(farsList($report))->toBe($own)
        ->and(farsList($report, ['branch_id' => $branchB->id]))->toBe($own);
})->with('fars-branch-reports');

test('user tied to one branch only exports that branch', function (string $report) {
    [$branchA, $branchB] = farsSeedTwoBranches($report);
    farsActingAs(farsReports()[$report]['permission'], $branchA);

    expect(farsExport($report))->toBe(['FARS-A'])
        ->and(farsExport($report, ['branch_id' => $branchB->id]))->toBe(['FARS-A']);
})->with('fars-branch-reports');

test('view_all_branches still sees every branch or only the requested one', function (string $report) {
    [$branchA, $branchB] = farsSeedTwoBranches($report);
    farsActingAs(farsReports()[$report]['permission'], $branchA, ['view_all_branches']);

    expect(farsList($report)['codes'])->toBe(['FARS-A', 'FARS-B'])
        ->and(farsList($report, ['branch_id' => $branchB->id])['codes'])->toBe(['FARS-B'])
        ->and(farsExport($report))->toBe(['FARS-A', 'FARS-B'])
        ->and(farsExport($report, ['branch_id' => $branchB->id]))->toBe(['FARS-B']);
})->with('fars-branch-reports');

// ---------------------------------------------------------------------------
// Subquery dan jalur khusus per laporan
// ---------------------------------------------------------------------------

test('customer statement opening balance ignores invoices of another company', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    $customer = ['customer_id' => Customer::factory()->create()->id];

    farsInvoice($branchA, 'FARS-AWAL-A', 100000, $customer);
    farsInvoice($branchB, 'FARS-AWAL-B', 700000, $customer);
    // Faktur lama tanpa company_id dihitung sebagai milik perusahaan default.
    $legacy = farsInvoice($branchA, 'FARS-AWAL-LAMA', 20000, $customer);
    CustomerInvoice::query()->whereKey($legacy->id)->update(['company_id' => null]);
    farsInvoice($branchA, 'FARS-A', 50000, [...$customer, 'invoice_date' => '2026-03-05']);
    farsInvoice($branchB, 'FARS-B', 3000, [...$customer, 'invoice_date' => '2026-03-05']);

    farsActingAs('customer_statement_report', extraPermissions: ['view_all_companies']);
    $period = ['start_date' => '2026-03-01', 'end_date' => '2026-03-31'];
    $path = '/api/reports/customer-statement';
    $companyB = ['X-Company-Id' => (string) $branchB->company_id];

    expect(getJson($path . '?' . http_build_query($period))->assertOk()->json('data.*.running_balance'))->toBe(['170000.00'])
        ->and(farsExportColumn($path, 'Running Balance', $period))->toEqual([170000])
        ->and(getJson($path . '?' . http_build_query($period), $companyB)->assertOk()->json('data.*.running_balance'))->toBe(['703000.00'])
        ->and(farsExportColumn($path, 'Running Balance', $period, $companyB))->toEqual([703000]);
});

test('customer statement opening balance follows the branch of the user', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $customer = ['customer_id' => Customer::factory()->create()->id];

    farsInvoice($branchA, 'FARS-AWAL-A', 100000, $customer);
    farsInvoice($branchB, 'FARS-AWAL-B', 700000, $customer);
    farsInvoice($branchA, 'FARS-A', 50000, [...$customer, 'invoice_date' => '2026-03-05']);

    farsActingAs('customer_statement_report', $branchA);
    $period = ['start_date' => '2026-03-01', 'end_date' => '2026-03-31'];
    $path = '/api/reports/customer-statement';

    expect(getJson($path . '?' . http_build_query($period))->assertOk()->json('data.*.running_balance'))->toBe(['150000.00'])
        ->and(farsExportColumn($path, 'Running Balance', $period))->toEqual([150000]);
});

test('maintenance cost keeps rows of deleted assets', function (bool $tiedToBranch) {
    [$branchA] = farsSeedTwoCompanies('maintenance-cost');
    Asset::query()->delete();
    farsActingAs('asset', $tiedToBranch ? $branchA : null);

    expect(farsList('maintenance-cost'))->toBe(['codes' => ['FARS-A'], 'total' => '100000.00'])
        ->and(farsExport('maintenance-cost'))->toBe(['FARS-A']);
})->with(['user without a branch' => false, 'user tied to one branch' => true]);

test('asset register total stays within the branch of the user when searching', function () {
    [$branchA] = farsSeedTwoBranches('asset-register');
    farsActingAs('asset', $branchA);

    expect(farsList('asset-register', ['search' => 'FARS']))->toBe(['codes' => ['FARS-A'], 'total' => '100000.00']);
});

test('asset register can be sorted by a related column for a user tied to one branch', function (string $sortBy) {
    [$branchA] = farsSeedTwoBranches('asset-register');
    farsActingAs('asset', $branchA);

    expect(farsList('asset-register', ['sort_by' => $sortBy])['codes'])->toBe(['FARS-A']);
})->with(['location', 'supplier']);

test('budget variance only counts actuals of the company that owns the budget', function () {
    $branchA = Branch::factory()->create();
    $otherBranchA = Branch::factory()->create();
    $companyB = Company::factory()->create();
    $fiscalYear = FiscalYear::factory()->create();
    $account = Account::factory()->create(['type' => 'expense']);
    $budget = function (int $companyId, int $allocated) use ($fiscalYear, $account): Budget {
        $budget = Budget::factory()->create(['company_id' => $companyId, 'fiscal_year_id' => $fiscalYear->id]);
        BudgetLine::factory()->create([
            'budget_id' => $budget->id, 'account_id' => $account->id, 'allocated_amount' => $allocated,
            'period_start' => '2026-01-01', 'period_end' => '2026-01-31',
        ]);

        return $budget;
    };
    $budgetA = $budget($branchA->company_id, 1000000);
    $budgetB = $budget($companyB->id, 2000000);

    foreach ([[$otherBranchA->company_id, $otherBranchA->id, 100000], [$companyB->id, null, 700000]] as [$companyId, $branchId, $amount]) {
        $entry = JournalEntry::factory()->create([
            'company_id' => $companyId, 'branch_id' => $branchId, 'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted', 'entry_date' => '2026-01-15',
        ]);
        JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'account_id' => $account->id, 'debit' => $amount]);
    }

    $path = '/api/reports/budget-variance';

    // Anggaran tidak punya cabang, jadi pengguna satu cabang tetap melihat realisasi seluruh perusahaannya.
    farsActingAs('budget_variance_report', $branchA);
    $own = getJson($path . '?budget_id=' . $budgetA->id)->assertOk();
    expect($own->json('data.*.allocated'))->toEqual([1000000])
        ->and($own->json('data.*.actual'))->toEqual([100000])
        ->and($own->json('summary.total_actual'))->toEqual(100000)
        ->and(farsExportColumn($path, 'Actual', ['budget_id' => $budgetA->id]))->toEqual([100000]);

    farsActingAs('budget_variance_report', extraPermissions: ['view_all_companies']);
    $headers = ['X-Company-Id' => (string) $companyB->id];
    $other = getJson($path . '?budget_id=' . $budgetB->id, $headers)->assertOk();
    expect($other->json('data.*.allocated'))->toEqual([2000000])
        ->and($other->json('data.*.actual'))->toEqual([700000])
        ->and($other->json('summary.total_actual'))->toEqual(700000)
        ->and(farsExportColumn($path, 'Actual', ['budget_id' => $budgetB->id], $headers))->toEqual([700000]);
});
