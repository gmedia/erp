<?php

use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Asset;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('approval-monitoring');

/**
 * @param  array<string, mixed>  $attributes
 */
function apmcsRequest(Model $document, User $submitter, array $attributes = []): ApprovalRequest
{
    return ApprovalRequest::factory()->create([
        'approvable_type' => $document->getMorphClass(),
        'approvable_id' => $document->getKey(),
        'submitted_by' => $submitter->id,
        ...$attributes,
    ]);
}

/**
 * Permintaan yang menunggu dan sudah lewat batas waktu.
 *
 * @param  array<string, mixed>  $attributes
 */
function apmcsOverdue(Model $document, User $submitter, array $attributes = []): ApprovalRequest
{
    $request = apmcsRequest($document, $submitter, $attributes);
    ApprovalRequestStep::factory()->create(['approval_request_id' => $request->id, 'due_at' => now()->subDay()]);

    return $request;
}

/**
 * @param  array<string, string>  $headers
 * @return array{summary: array<string, int|float>, overdue: array<int, int>}
 */
function apmcsDashboard(string $query = '', array $headers = []): array
{
    $json = getJson('/api/approval-monitoring/data' . $query, $headers)->assertOk()->json();

    return [
        'summary' => $json['summary'],
        'overdue' => collect($json['overdue_approvals'])->pluck('request_id')->sort()->values()->all(),
    ];
}

/**
 * @return array{summary: array<string, int>, overdue: array<int, int>}
 */
function apmcsPendingOnly(ApprovalRequest ...$requests): array
{
    return [
        'summary' => [
            'total_pending' => count($requests),
            'approved_today' => 0,
            'rejected_today' => 0,
            'avg_processing_time_hours' => 0,
        ],
        'overdue' => collect($requests)->pluck('id')->sort()->values()->all(),
    ];
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->userA = createCompanyUser($this->companyA, ['approval_monitoring']);
    $this->userB = createCompanyUser($this->companyB, ['approval_monitoring']);
});

test('ringkasan dan daftar terlambat mengikuti perusahaan dokumen, bukan pengajunya', function () {
    $documentOf = fn (Company $company): Asset => Asset::factory()->create(['company_id' => $company->id]);
    $approved = fn (int $hours): array => ['status' => 'approved', 'submitted_at' => now()->subHours($hours), 'completed_at' => now()];

    $overdueA = apmcsOverdue($documentOf($this->companyA), $this->userB);
    apmcsRequest($documentOf($this->companyA), $this->userB, $approved(10));

    $overdueB = [
        apmcsOverdue($documentOf($this->companyB), $this->userA),
        apmcsOverdue($documentOf($this->companyB), $this->userA, ['status' => 'in_progress']),
    ];
    apmcsRequest($documentOf($this->companyB), $this->userA, $approved(40));
    apmcsRequest($documentOf($this->companyB), $this->userA, [...$approved(20), 'status' => 'rejected']);

    Sanctum::actingAs($this->userA);
    expect(apmcsDashboard())->toEqual([
        'summary' => ['total_pending' => 1, 'approved_today' => 1, 'rejected_today' => 0, 'avg_processing_time_hours' => 10],
        'overdue' => [$overdueA->id],
    ])->and(apmcsDashboard('?document_type=' . urlencode(Asset::class))['overdue'])->toBe([$overdueA->id]);

    Sanctum::actingAs($this->userB);
    expect(apmcsDashboard())->toEqual([
        'summary' => ['total_pending' => 2, 'approved_today' => 1, 'rejected_today' => 1, 'avg_processing_time_hours' => 30],
        'overdue' => collect($overdueB)->pluck('id')->sort()->values()->all(),
    ]);
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    $ofA = apmcsOverdue(Asset::factory()->create(['company_id' => $this->companyA->id]), $this->userA);
    $ofB = apmcsOverdue(Asset::factory()->create(['company_id' => $this->companyB->id]), $this->userB);
    $companyB = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs(createCompanyUser($this->companyA, ['approval_monitoring', 'view_all_companies']));
    expect(apmcsDashboard())->toEqual(apmcsPendingOnly($ofA))
        ->and(apmcsDashboard(headers: $companyB))->toEqual(apmcsPendingOnly($ofB));

    Sanctum::actingAs($this->userA);
    getJson('/api/approval-monitoring/data', $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('permintaan yang dokumennya sudah tidak ada mengikuti perusahaan pengajunya', function () {
    $deletedB = PurchaseRequest::factory()->create(['company_id' => $this->companyB->id]);
    $deletedB->delete();
    $ofA = apmcsOverdue($deletedB, $this->userA);
    $ofB = apmcsOverdue($deletedB, $this->userB);
    $withoutEmployment = apmcsOverdue($deletedB, User::factory()->create());

    Sanctum::actingAs($this->userA);
    expect(apmcsDashboard())->toEqual(apmcsPendingOnly($ofA, $withoutEmployment));

    Sanctum::actingAs($this->userB);
    expect(apmcsDashboard())->toEqual(apmcsPendingOnly($ofB));
});

test('batas cabang tetap berlaku di dalam perusahaan', function () {
    $branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $otherBranchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $own = apmcsOverdue(Asset::factory()->create(['branch_id' => $branchA->id]), $this->userA, ['branch_id' => $branchA->id]);
    apmcsOverdue(Asset::factory()->create(['branch_id' => $otherBranchA->id]), $this->userA, ['branch_id' => $otherBranchA->id]);

    Sanctum::actingAs(CreatesBranchScopedUser::make($branchA->id, ['approval_monitoring']));
    expect(apmcsDashboard())->toEqual(apmcsPendingOnly($own));
});
