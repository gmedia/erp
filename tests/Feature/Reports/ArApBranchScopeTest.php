<?php

use App\Exports\ApAgingReportExport;
use App\Exports\ApOutstandingReportExport;
use App\Exports\ArAgingReportExport;
use App\Exports\ArOutstandingReportExport;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\Permission;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
 * Isolasi cabang laporan AR/AP outstanding & aging beserta export-nya
 * (Issue #874, keputusan S2). Setiap test membangun datanya sendiri
 * (cabang A & B) dan tidak bergantung pada test lain maupun urutan eksekusi.
 */

uses(RefreshDatabase::class)->group('ar-ap-branch-scope');

/**
 * Konfigurasi per laporan: path endpoint, field nomor pada payload data,
 * class export, dan kolom nomor pada baris export.
 *
 * @return array<string, array{permission: string, path: string, dataField: string, exportClass: class-string, rowField: string}>
 */
function arApScopeReports(): array
{
    return [
        'ar-outstanding' => [
            'permission' => 'ar_outstanding_report',
            'path' => '/api/reports/ar-outstanding',
            'dataField' => 'customer_invoice.invoice_number',
            'exportClass' => ArOutstandingReportExport::class,
            'rowField' => 'invoice_number',
        ],
        'ar-aging' => [
            'permission' => 'ar_aging_report',
            'path' => '/api/reports/ar-aging',
            'dataField' => 'customer_invoice.invoice_number',
            'exportClass' => ArAgingReportExport::class,
            'rowField' => 'invoice_number',
        ],
        'ap-outstanding' => [
            'permission' => 'ap_outstanding_report',
            'path' => '/api/reports/ap-outstanding',
            'dataField' => 'bill.number',
            'exportClass' => ApOutstandingReportExport::class,
            'rowField' => 'bill_number',
        ],
        'ap-aging' => [
            'permission' => 'ap_aging_report',
            'path' => '/api/reports/ap-aging',
            'dataField' => 'bill.number',
            'exportClass' => ApAgingReportExport::class,
            'rowField' => 'bill_number',
        ],
    ];
}

/**
 * User yang terikat pada satu cabang. $permissions boleh berisi view_all_branches.
 *
 * @param  array<int, string>  $permissions
 */
function arApScopeUserInBranch(Branch $branch, array $permissions = []): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'department_id' => null,
        'position_id' => null,
    ]);

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-', '_'], ' ', $name))]
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Seed dokumen AR (faktur) atau AP (tagihan), satu per cabang.
 *
 * @return array{a: string, b: string} nomor dokumen cabang A dan B
 */
function arApScopeSeed(string $report, Branch $branchA, Branch $branchB): array
{
    $fiscalYear = FiscalYear::factory()->create();
    $isAr = str_starts_with($report, 'ar-');
    $numbers = $isAr
        ? ['a' => 'INV-SCOPE-A-874', 'b' => 'INV-SCOPE-B-874']
        : ['a' => 'BILL-SCOPE-A-874', 'b' => 'BILL-SCOPE-B-874'];

    $partner = $isAr
        ? Customer::factory()->create(['branch_id' => $branchA->id])
        : Supplier::factory()->create(['branch_id' => $branchA->id]);

    foreach ([['a', $branchA], ['b', $branchB]] as [$key, $branch]) {
        if ($isAr) {
            CustomerInvoice::factory()->create([
                'invoice_number' => $numbers[$key],
                'customer_id' => $partner->id,
                'branch_id' => $branch->id,
                'fiscal_year_id' => $fiscalYear->id,
                'invoice_date' => Carbon::parse('2026-01-10'),
                'due_date' => Carbon::parse('2026-02-10'),
                'status' => 'sent',
                'grand_total' => 100000,
                'amount_received' => 0,
                'amount_due' => 100000,
            ]);

            continue;
        }

        SupplierBill::factory()->create([
            'bill_number' => $numbers[$key],
            'supplier_id' => $partner->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'bill_date' => Carbon::parse('2026-01-10'),
            'due_date' => Carbon::parse('2026-02-10'),
            'status' => 'confirmed',
            'grand_total' => 100000,
            'amount_paid' => 0,
            'amount_due' => 100000,
        ]);
    }

    return $numbers;
}

/**
 * Nomor dokumen yang tampil pada payload data laporan, terurut.
 *
 * @param  array<string, mixed>  $json
 * @return array<int, string>
 */
function arApScopeDataNumbers(string $report, array $json): array
{
    $field = arApScopeReports()[$report]['dataField'];

    return collect($json['data'] ?? [])
        ->map(fn (array $row) => data_get($row, $field))
        ->sort()
        ->values()
        ->all();
}

/**
 * Nomor dokumen yang tertulis pada export. Path file diambil dari respons
 * export, lalu instance export yang di-store dibaca lewat collection().
 *
 * @return array<int, string>
 */
function arApScopeExportedNumbers(TestResponse $response, string $report): array
{
    $config = arApScopeReports()[$report];
    $numbers = [];

    Excel::assertStored(
        'exports/' . $response->json('filename'),
        'public',
        function (object $export) use (&$numbers, $config): bool {
            $numbers = collect($export->collection())
                ->pluck($config['rowField'])
                ->sort()
                ->values()
                ->all();

            return true;
        }
    );

    return $numbers;
}

dataset('ar-ap-reports', array_keys(arApScopeReports()));

// ---------------------------------------------------------------------------
// Pengguna TANPA view_all_branches: dipaksa ke cabangnya sendiri
// ---------------------------------------------------------------------------

test('user without view_all_branches only sees own branch data', function (string $report) {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $numbers = arApScopeSeed($report, $branchA, $branchB);

    Sanctum::actingAs(arApScopeUserInBranch($branchA, [arApScopeReports()[$report]['permission']]), ['*']);

    $json = getJson(arApScopeReports()[$report]['path'])->assertOk()->json();

    expect(arApScopeDataNumbers($report, $json))->toBe([$numbers['a']]);
})->with('ar-ap-reports');

test('user without view_all_branches cannot escape scope with another branch_id', function (string $report) {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $numbers = arApScopeSeed($report, $branchA, $branchB);

    Sanctum::actingAs(arApScopeUserInBranch($branchA, [arApScopeReports()[$report]['permission']]), ['*']);

    $json = getJson(arApScopeReports()[$report]['path'] . '?branch_id=' . $branchB->id)
        ->assertOk()
        ->json();

    expect(arApScopeDataNumbers($report, $json))->toBe([$numbers['a']]);
})->with('ar-ap-reports');

test('user without view_all_branches export only contains own branch data', function (string $report) {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $numbers = arApScopeSeed($report, $branchA, $branchB);

    Excel::fake();
    Storage::fake('public');

    Sanctum::actingAs(arApScopeUserInBranch($branchA, [arApScopeReports()[$report]['permission']]), ['*']);

    $response = postJson(arApScopeReports()[$report]['path'] . '/export?branch_id=' . $branchB->id)
        ->assertOk();

    expect(arApScopeExportedNumbers($response, $report))->toBe([$numbers['a']]);
})->with('ar-ap-reports');

// ---------------------------------------------------------------------------
// Pengguna DENGAN view_all_branches: lintas cabang sesuai pilihan filter
// ---------------------------------------------------------------------------

test('user with view_all_branches sees all branches when branch_id is omitted', function (string $report) {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $numbers = arApScopeSeed($report, $branchA, $branchB);

    Sanctum::actingAs(arApScopeUserInBranch($branchA, [arApScopeReports()[$report]['permission'], 'view_all_branches']), ['*']);

    $json = getJson(arApScopeReports()[$report]['path'])->assertOk()->json();

    expect(arApScopeDataNumbers($report, $json))
        ->toBe(collect([$numbers['a'], $numbers['b']])->sort()->values()->all());
})->with('ar-ap-reports');

test('user with view_all_branches sees only the requested branch when branch_id is set', function (string $report) {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $numbers = arApScopeSeed($report, $branchA, $branchB);

    Sanctum::actingAs(arApScopeUserInBranch($branchA, [arApScopeReports()[$report]['permission'], 'view_all_branches']), ['*']);

    $json = getJson(arApScopeReports()[$report]['path'] . '?branch_id=' . $branchB->id)
        ->assertOk()
        ->json();

    expect(arApScopeDataNumbers($report, $json))->toBe([$numbers['b']]);
})->with('ar-ap-reports');

test('user with view_all_branches export honors requested branch_id', function (string $report) {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $numbers = arApScopeSeed($report, $branchA, $branchB);

    Excel::fake();
    Storage::fake('public');

    Sanctum::actingAs(arApScopeUserInBranch($branchA, [arApScopeReports()[$report]['permission'], 'view_all_branches']), ['*']);

    $response = postJson(arApScopeReports()[$report]['path'] . '/export?branch_id=' . $branchB->id)
        ->assertOk();

    expect(arApScopeExportedNumbers($response, $report))->toBe([$numbers['b']]);
})->with('ar-ap-reports');
