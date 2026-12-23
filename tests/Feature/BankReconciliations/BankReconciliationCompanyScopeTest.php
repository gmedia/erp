<?php

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Exports\BankReconciliationExport;
use App\Models\BankReconciliation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('bank-reconciliations');

/**
 * @param  array<string, string>  $headers
 */
function brcsListedIds(string $query = '', array $headers = []): Collection
{
    return collect(getJson('/api/bank-reconciliations?per_page=100' . $query, $headers)->assertOk()->json('data'))->pluck('id');
}

/**
 * Baris yang masuk ke berkas ekspor untuk filter yang dikirim halaman.
 *
 * @param  array<string, mixed>  $filters
 */
function brcsExportedIds(array $filters = []): Collection
{
    Excel::fake();
    $filename = postJson('/api/bank-reconciliations/export', $filters)->assertOk()->json('filename');
    $ids = collect();
    Excel::assertStored('exports/' . $filename, 'public', function (BankReconciliationExport $export) use (&$ids): bool {
        $ids = $export->query()->pluck('id')->sort()->values();

        return true;
    });

    return $ids;
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->creatorA = createCompanyUser($this->companyA);
    $this->creatorB = createCompanyUser($this->companyB);
    $this->recordA = BankReconciliation::factory()->create([
        'created_by' => $this->creatorA->id,
        'notes' => 'Rekening operasional Jakarta',
        'status' => 'draft',
        'reconciliation_date' => '2026-01-31',
    ]);
    $this->recordB = BankReconciliation::factory()->create([
        'created_by' => $this->creatorB->id,
        'notes' => 'Rekening operasional Surabaya',
        'status' => 'draft',
        'reconciliation_date' => '2026-01-31',
    ]);
});

test('query daftar menentukan perusahaan sama persis dengan halaman detail', function () {
    $branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
    $branchWithoutCompany = Branch::factory()->create();
    Branch::query()->whereKey($branchWithoutCompany->id)->update(['company_id' => null]);

    foreach ([
        ['branch_id' => $branchB->id, 'created_by' => $this->creatorA->id],
        ['branch_id' => $branchA->id, 'created_by' => $this->creatorB->id],
        ['branch_id' => $branchWithoutCompany->id, 'created_by' => $this->creatorB->id],
        ['branch_id' => null, 'created_by' => User::factory()->create()->id],
        ['branch_id' => null, 'created_by' => createTestUserWithPermissions()->id],
        ['branch_id' => null, 'created_by' => null],
    ] as $attributes) {
        BankReconciliation::factory()->create($attributes);
    }

    $resolver = app(ReconciliationCompanyResolver::class);
    $records = BankReconciliation::query()->orderBy('id')->get();

    foreach ([$this->companyA, $this->companyB] as $company) {
        $expected = $records->filter(fn (BankReconciliation $record): bool => $resolver->resolve($record) === $company->id);
        $query = BankReconciliation::query()->orderBy('id');
        $resolver->limitQuery($query, $company->id);

        expect($expected->count())->toBeGreaterThan(1)
            ->and($query->pluck('id')->all())->toBe($expected->pluck('id')->values()->all());
    }
});

test('daftar, pencarian, dan ekspor hanya memuat perusahaan aktif', function () {
    Sanctum::actingAs(createCompanyUser($this->companyA, ['bank_reconciliation']));

    expect(brcsListedIds()->all())->toBe([$this->recordA->id])
        ->and(brcsListedIds('&search=Surabaya'))->toBeEmpty()
        ->and(brcsExportedIds()->all())->toBe([$this->recordA->id])
        ->and(brcsExportedIds(['search' => 'Surabaya']))->toBeEmpty();

    getJson('/api/bank-reconciliations', ['X-Company-Id' => (string) $this->companyB->id])
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    Sanctum::actingAs(createCompanyUser($this->companyA, ['bank_reconciliation', 'view_all_companies']));

    expect(brcsListedIds(headers: ['X-Company-Id' => (string) $this->companyB->id])->all())->toBe([$this->recordB->id]);
});

test('ekspor memakai filter yang sama dengan halaman', function (string $filter) {
    $other = BankReconciliation::factory()->create([
        'created_by' => $this->creatorA->id,
        'notes' => 'Kas kecil Bandung',
        'status' => 'completed',
        'reconciliation_date' => '2026-03-31',
    ]);
    $filters = match ($filter) {
        'search' => ['search' => 'Jakarta'],
        'status' => ['status' => 'draft'],
        'account_id' => ['account_id' => $this->recordA->account_id],
        'fiscal_year_id' => ['fiscal_year_id' => $this->recordA->fiscal_year_id],
        'date' => ['date_from' => '2026-01-01', 'date_to' => '2026-02-28'],
    };
    Sanctum::actingAs(createCompanyUser($this->companyA, ['bank_reconciliation']));

    expect(brcsExportedIds()->all())->toBe([$this->recordA->id, $other->id])
        ->and(brcsExportedIds($filters)->all())->toBe([$this->recordA->id]);
})->with(['search', 'status', 'account_id', 'fiscal_year_id', 'date']);
