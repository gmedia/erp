<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\JournalEntry;
use App\Models\OvertimeRequest;
use App\Models\PurchaseOrder;
use App\Models\SalesQuotation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('performance');

const INDEX_QUERY_BUDGET = 15;

/**
 * Jalankan GET dan kembalikan SQL (tanpa binding) seluruh query selama request.
 *
 * @return list<string>
 */
function indexQueriesFor(string $url): array
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    test()->getJson($url)->assertOk();
    $sql = array_map(fn (array $q): string => $q['query'], DB::getQueryLog());
    DB::disableQueryLog();

    return $sql;
}

/**
 * @param  list<string>  $sql
 */
function maxDuplicateShape(array $sql): int
{
    return $sql === [] ? 0 : max(array_count_values($sql));
}

/**
 * @param  list<string>  $sql
 */
function assertNoNPlusOne(array $sql): void
{
    expect(maxDuplicateShape($sql))->toBeLessThan(5, 'Duplicate SQL shape: ' . json_encode(array_slice(array_count_values($sql), 0, 20)))
        ->and(count($sql))->toBeLessThanOrEqual(INDEX_QUERY_BUDGET);
}

function indexQueryUser(array $permissions): void
{
    Sanctum::actingAs(createTestUserWithPermissions([...$permissions, 'view_all_branches']), ['*']);
}

test('purchase order index has no N+1 queries', function () {
    PurchaseOrder::factory()->count(12)->create(['status' => 'confirmed']);
    indexQueryUser(['purchase_order']);

    assertNoNPlusOne(indexQueriesFor('/api/purchase-orders?per_page=15'));
});

test('journal entry index has no N+1 queries', function () {
    $branches = Branch::factory()->count(12)->create();
    foreach ($branches as $branch) {
        JournalEntry::factory()->create(['branch_id' => $branch->id]);
    }
    indexQueryUser(['journal_entry']);

    assertNoNPlusOne(indexQueriesFor('/api/journal-entries?per_page=15'));
});

test('employee index has no N+1 queries', function () {
    Employee::factory()->count(12)->create()->each(
        fn (Employee $employee) => Employment::factory()->count(2)->create(['employee_id' => $employee->id]),
    );
    indexQueryUser(['employee']);

    assertNoNPlusOne(indexQueriesFor('/api/employees?per_page=15'));
});

test('employee tenure falls back to a single query when the aggregate is not loaded', function () {
    $employee = Employee::factory()->create();
    Employment::factory()->create(['employee_id' => $employee->id, 'hire_date' => '2020-03-01', 'is_current' => false]);
    Employment::factory()->create(['employee_id' => $employee->id, 'hire_date' => '2022-05-01']);

    expect(Employee::query()->findOrFail($employee->id)->tenure?->toDateString())->toBe('2020-03-01')
        ->and(Employee::query()->withMin('employments', 'hire_date')->findOrFail($employee->id)->tenure?->toDateString())->toBe('2020-03-01');
});

test('overtime request index has no N+1 queries', function () {
    OvertimeRequest::factory()->count(12)->create();
    indexQueryUser(['hr_overtime']);

    assertNoNPlusOne(indexQueriesFor('/api/overtime-requests?per_page=15'));
});

test('sales quotation index has no N+1 queries', function () {
    SalesQuotation::factory()->count(12)->create();
    indexQueryUser(['sales_quotation']);

    assertNoNPlusOne(indexQueriesFor('/api/sales-quotations?per_page=15'));
});
