<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\Company;
use App\Models\FiscalYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\json;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('budgets');

const BCS_PERMISSIONS = ['budget', 'budget.create', 'budget.edit', 'budget.delete', 'budget_variance_report'];

beforeEach(function () {
    Storage::fake('public');

    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->fiscalYear = FiscalYear::factory()->create(['status' => 'open']);
    // Nama dan tahun fiskal yang sama boleh dipakai dua perusahaan.
    $this->budgetA = bcsBudget($this->companyA);
    $this->budgetB = bcsBudget($this->companyB);

    Sanctum::actingAs(createCompanyUser($this->companyA, BCS_PERMISSIONS), ['*']);
});

function bcsBudget(Company $company, string $status = 'draft'): Budget
{
    $budget = Budget::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => test()->fiscalYear->id,
        'name' => 'Anggaran Operasional 2026',
        'status' => $status,
    ]);
    BudgetLine::factory()->create(['budget_id' => $budget->id]);

    return $budget;
}

/**
 * @return array<string, mixed>
 */
function bcsPayload(string $name): array
{
    return [
        'fiscal_year_id' => test()->fiscalYear->id,
        'name' => $name,
        'budget_type' => 'operational',
        'lines' => [[
            'account_id' => Account::factory()->create()->id,
            'period_start' => '2026-01-01',
            'period_end' => '2026-01-31',
            'allocated_amount' => 50000000,
        ]],
    ];
}

/**
 * Kolom ID pada berkas ekspor daftar anggaran.
 *
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $headers
 * @return array<int, int>
 */
function bcsExportedIds(array $payload = [], array $headers = []): array
{
    $filename = postJson('/api/budgets/export', $payload, $headers)->assertOk()->json('filename');
    $rows = Excel::toArray(null, 'exports/' . $filename, 'public')[0];
    $column = array_search('ID', array_shift($rows), true);

    return collect($rows)->pluck($column)->map(fn (mixed $id): int => (int) $id)->all();
}

function bcsAssertForbidden(TestResponse $response): void
{
    $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
}

test('list only has budgets of the active company', function () {
    expect(getJson('/api/budgets')->assertOk()->json('data.*.id'))->toBe([$this->budgetA->id])
        ->and(getJson('/api/budgets?search=Operasional')->assertOk()->json('data.*.id'))->toBe([$this->budgetA->id]);
});

test('export only has budgets of the active company', function () {
    expect(bcsExportedIds())->toBe([$this->budgetA->id])
        ->and(bcsExportedIds(['search' => 'Operasional']))->toBe([$this->budgetA->id]);

    bcsAssertForbidden(postJson('/api/budgets/export', ['company_id' => $this->companyB->id]));
});

test('view_all_companies with X-Company-Id works on the other company', function () {
    Sanctum::actingAs(createCompanyUser($this->companyA, [...BCS_PERMISSIONS, 'view_all_companies']), ['*']);
    $headers = ['X-Company-Id' => (string) $this->companyB->id];

    expect(getJson('/api/budgets', $headers)->assertOk()->json('data.*.id'))->toBe([$this->budgetB->id])
        ->and(bcsExportedIds(headers: $headers))->toBe([$this->budgetB->id]);

    getJson("/api/budgets/{$this->budgetB->ulid}", $headers)->assertOk();
    bcsAssertForbidden(getJson("/api/budgets/{$this->budgetA->ulid}", $headers));

    $ulid = postJson('/api/budgets', bcsPayload('Anggaran Pemasaran 2026'), $headers)->assertCreated()->json('data.ulid');
    expect(Budget::query()->where('ulid', $ulid)->value('company_id'))->toBe($this->companyB->id);
});

test('store always uses the active company', function () {
    $ulid = postJson('/api/budgets', bcsPayload('Anggaran Pemasaran 2026'))->assertCreated()->json('data.ulid');
    expect(Budget::query()->where('ulid', $ulid)->value('company_id'))->toBe($this->companyA->id);

    Sanctum::actingAs(createCompanyUser($this->companyB, BCS_PERMISSIONS), ['*']);
    $ulid = postJson('/api/budgets', bcsPayload('Anggaran Pemasaran 2026'))->assertCreated()->json('data.ulid');
    expect(Budget::query()->where('ulid', $ulid)->value('company_id'))->toBe($this->companyB->id);
});

test('store and update refuse the company_id of another company', function () {
    $payload = [...bcsPayload('Anggaran Pemasaran 2026'), 'company_id' => $this->companyB->id];

    bcsAssertForbidden(postJson('/api/budgets', $payload));
    bcsAssertForbidden(putJson("/api/budgets/{$this->budgetA->ulid}", $payload));

    expect(Budget::query()->count())->toBe(2)
        ->and($this->budgetA->refresh()->company_id)->toBe($this->companyA->id)
        ->and($this->budgetA->name)->toBe('Anggaran Operasional 2026');
});

test('own budgets can be opened, changed, approved, locked, and deleted', function () {
    $path = "/api/budgets/{$this->budgetA->ulid}";

    getJson($path)->assertOk()->assertJsonPath('data.id', $this->budgetA->id);
    putJson($path, bcsPayload('Anggaran Operasional Revisi 2026'))->assertOk();
    expect($this->budgetA->refresh()->company_id)->toBe($this->companyA->id)
        ->and($this->budgetA->name)->toBe('Anggaran Operasional Revisi 2026');

    postJson("{$path}/approve")->assertOk();
    postJson("{$path}/lock")->assertOk();
    expect($this->budgetA->refresh()->status)->toBe('locked');

    $draft = bcsBudget($this->companyA);
    deleteJson("/api/budgets/{$draft->ulid}")->assertNoContent();
    expect(Budget::query()->whereKey($draft->id)->exists())->toBeFalse();
});

test('budgets of another company are refused before anything else is checked', function (string $method, string $suffix, string $status) {
    $budget = bcsBudget($this->companyB, $status);

    // Payload kosong: jawabannya tetap 403, bukan 422 dari validasi atau pemeriksaan status.
    foreach ([$budget->ulid, $budget->id] as $key) {
        bcsAssertForbidden(json($method, "/api/budgets/{$key}{$suffix}"));
    }

    expect($budget->refresh()->status)->toBe($status)
        ->and($budget->lines()->count())->toBe(1);
})->with([
    'show' => ['GET', '', 'draft'],
    'update' => ['PUT', '', 'draft'],
    'destroy draft' => ['DELETE', '', 'draft'],
    'destroy approved' => ['DELETE', '', 'approved'],
    'approve draft' => ['POST', '/approve', 'draft'],
    'approve locked' => ['POST', '/approve', 'locked'],
    'lock approved' => ['POST', '/lock', 'approved'],
    'lock draft' => ['POST', '/lock', 'draft'],
]);

test('variance report and its export refuse a budget of another company', function () {
    $report = '/api/reports/budget-variance';

    getJson("{$report}?budget_id={$this->budgetA->id}")->assertOk()->assertJsonPath('meta.budget_id', $this->budgetA->id);
    postJson("{$report}/export", ['budget_id' => $this->budgetA->id])->assertOk();

    bcsAssertForbidden(getJson("{$report}?budget_id={$this->budgetB->id}"));
    bcsAssertForbidden(postJson("{$report}/export", ['budget_id' => $this->budgetB->id]));

    Sanctum::actingAs(createCompanyUser($this->companyA, [...BCS_PERMISSIONS, 'view_all_companies']), ['*']);
    $headers = ['X-Company-Id' => (string) $this->companyB->id];

    getJson("{$report}?budget_id={$this->budgetB->id}", $headers)->assertOk();
    postJson("{$report}/export", ['budget_id' => $this->budgetB->id], $headers)->assertOk();
    bcsAssertForbidden(getJson("{$report}?budget_id={$this->budgetA->id}", $headers));
    bcsAssertForbidden(postJson("{$report}/export", ['budget_id' => $this->budgetA->id], $headers));
});

test('a user tied to one branch still sees every budget of the company', function () {
    $user = createCompanyUser($this->companyA, BCS_PERMISSIONS);
    $user->employee->employments()->update([
        'branch_id' => Branch::factory()->create(['company_id' => $this->companyA->id])->id,
    ]);
    Sanctum::actingAs($user, ['*']);

    expect(getJson('/api/budgets')->assertOk()->json('data.*.id'))->toBe([$this->budgetA->id]);
});
