<?php

use App\Exports\BranchExport;
use App\Models\Branch;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('branches');

const BRCO_PERMISSIONS = ['branch', 'branch.create', 'branch.edit', 'branch.delete'];

/**
 * @param  array<string, string>  $headers
 */
function brcoListedIds(string $query = '', array $headers = []): Collection
{
    return collect(getJson('/api/branches?per_page=100' . $query, $headers)->assertOk()->json('data'))->pluck('id')->sort()->values();
}

/**
 * @param  array<string, mixed>  $filters
 * @param  array<string, string>  $headers
 */
function brcoExportedIds(array $filters = [], array $headers = []): Collection
{
    Excel::fake();
    $filename = postJson('/api/branches/export', $filters, $headers)->assertOk()->json('filename');
    $ids = collect();
    Excel::assertStored('exports/' . $filename, 'public', function (BranchExport $export) use (&$ids): bool {
        $ids = $export->query()->pluck('id')->sort()->values();

        return true;
    });

    return $ids;
}

beforeEach(function () {
    Branch::query()->delete();
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id, 'name' => 'Cabang Bandung']);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id, 'name' => 'Cabang Surabaya']);
});

test('daftar, pencarian, dan ekspor hanya memuat cabang perusahaan aktif', function () {
    Sanctum::actingAs(createCompanyUser($this->companyA, BRCO_PERMISSIONS));

    expect(brcoListedIds()->all())->toBe([$this->branchA->id])
        ->and(brcoListedIds('&search=Surabaya'))->toBeEmpty()
        ->and(brcoListedIds("&id={$this->branchB->id}"))->toBeEmpty()
        ->and(brcoListedIds('&all_companies=1')->all())->toBe([$this->branchA->id])
        ->and(brcoExportedIds()->all())->toBe([$this->branchA->id])
        ->and(brcoExportedIds(['search' => 'Surabaya']))->toBeEmpty();
});

test('pemegang view_all_companies melihat perusahaan yang dipilih, atau semuanya bila diminta', function () {
    $headers = ['X-Company-Id' => (string) $this->companyB->id];
    Sanctum::actingAs(createCompanyUser($this->companyA, [...BRCO_PERMISSIONS, 'view_all_companies']));

    expect(brcoListedIds()->all())->toBe([$this->branchA->id])
        ->and(brcoListedIds(headers: $headers)->all())->toBe([$this->branchB->id])
        ->and(brcoExportedIds(headers: $headers)->all())->toBe([$this->branchB->id])
        ->and(brcoListedIds('&all_companies=1')->all())->toBe([$this->branchA->id, $this->branchB->id]);
});

test('cabang perusahaan lain tidak bisa dibuka, diubah, atau dihapus', function () {
    $before = $this->branchB->fresh()->getAttributes();
    $path = "/api/branches/{$this->branchB->ulid}";
    Sanctum::actingAs(createCompanyUser($this->companyA, BRCO_PERMISSIONS));

    foreach ([getJson($path), putJson($path, ['name' => 'Diubah']), putJson($path, ['name' => '']), deleteJson($path)] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect($this->branchB->fresh()?->getAttributes())->toBe($before);
    putJson("/api/branches/{$this->branchA->ulid}", ['name' => 'Cabang Cimahi'])->assertOk();
});
