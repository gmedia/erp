<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\OvertimeRequest;
use App\Models\PurchaseOrder;
use App\Models\SalesQuotation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('performance');

const INDEX_QUERY_BUDGET = 15;

const INDEX_MIN_ROWS = 12;

/**
 * Jalankan GET dan kembalikan SQL (tanpa binding) seluruh query selama request.
 * Respons wajib memuat minimal INDEX_MIN_ROWS baris agar respons kosong tidak lolos palsu.
 *
 * @param  TestResponse|null  $response  diisi respons terakhir untuk assertion tambahan
 * @return list<string>
 */
function indexQueriesFor(string $url, &$response = null): array
{
    try {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $response = test()->getJson($url)->assertOk();
        $sql = array_map(fn (array $q): string => $q['query'], DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
    }

    expect(count($response->json('data')))->toBeGreaterThanOrEqual(INDEX_MIN_ROWS);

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
    $approver = User::factory()->create();
    PurchaseOrder::factory()->count(12)->create(['status' => 'confirmed', 'approved_by' => $approver->id]);
    indexQueryUser(['purchase_order']);

    assertNoNPlusOne(indexQueriesFor('/api/purchase-orders?per_page=15'));
});

test('journal entry index has no N+1 queries', function () {
    $branches = Branch::factory()->count(12)->create();
    foreach ($branches as $branch) {
        $entry = JournalEntry::factory()->create(['branch_id' => $branch->id]);
        JournalEntryLine::factory()->withDepartment()->count(2)->create(['journal_entry_id' => $entry->id]);
    }
    indexQueryUser(['journal_entry']);

    assertNoNPlusOne(indexQueriesFor('/api/journal-entries?per_page=15'));
});

test('employee index has no N+1 queries', function () {
    Employee::factory()->count(12)->create()->each(function (Employee $employee): void {
        Employment::factory()->create(['employee_id' => $employee->id, 'is_current' => false, 'hire_date' => '2019-01-15']);
        Employment::factory()->create(['employee_id' => $employee->id, 'is_current' => true, 'hire_date' => '2022-05-01']);
    });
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

test('employee tenure uses the created_at fallback without extra queries when the aggregate is null', function () {
    $employee = Employee::factory()->create();

    $loaded = Employee::query()->withMin('employments', 'hire_date')->findOrFail($employee->id);

    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $tenure = $loaded->tenure;
        $queryCount = count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
    }

    expect($loaded->getAttributes())->toHaveKey('employments_min_hire_date')
        ->and($loaded->getAttributes()['employments_min_hire_date'])->toBeNull()
        ->and($queryCount)->toBe(0)
        ->and($tenure?->toDateString())->toBe($employee->created_at->toDateString());
});

test('overtime request index has no N+1 queries and hides the internal aggregate column', function () {
    OvertimeRequest::factory()->count(12)->create();
    indexQueryUser(['hr_overtime']);

    assertNoNPlusOne(indexQueriesFor('/api/overtime-requests?per_page=15', $response));

    foreach ($response->json('data') as $row) {
        expect($row)->toHaveKey('employee')
            ->and($row['employee'])->toBeArray()->not->toHaveKey('employments_min_hire_date');
    }
});

test('sales quotation index has no N+1 queries', function () {
    SalesQuotation::factory()->count(12)->create();
    indexQueryUser(['sales_quotation']);

    assertNoNPlusOne(indexQueriesFor('/api/sales-quotations?per_page=15'));
});
