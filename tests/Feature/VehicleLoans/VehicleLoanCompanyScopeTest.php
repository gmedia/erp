<?php

use App\Exports\VehicleLoanExport;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Asset;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Company;
use App\Models\Employment;
use App\Models\User;
use App\Models\VehicleDriver;
use App\Models\VehicleLoan;
use App\Models\VehicleLoanActivityLog;
use App\Models\VehicleLoanPickup;
use App\Models\VehicleLoanReturn;
use App\Models\VehicleUnit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('vehicle-loans');

const VLCS_PERMISSIONS = [
    'vehicle_loan', 'vehicle_loan.request', 'vehicle_loan.pickup', 'vehicle_loan.return', 'vehicle_loan.security', 'vehicle_loan.report',
];

function vlcsLoan(?Company $company, User $requester, string $status = 'approved', ?Branch $branch = null): VehicleLoan
{
    return VehicleLoan::factory()->create([
        'company_id' => $company?->id,
        'branch_id' => $branch?->id,
        'requester_id' => $requester->id,
        'status' => $status,
    ]);
}

/**
 * Pengemudi dan kendaraan milik $company.
 *
 * @return array{driver_id: int, vehicle_unit_id: int}
 */
function vlcsAssignment(Company $company): array
{
    $driver = VehicleDriver::factory()->create();
    Employment::factory()->create(['employee_id' => $driver->employee_id, 'company_id' => $company->id]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $unit = VehicleUnit::factory()->create(['asset_id' => Asset::factory()->create(['branch_id' => $branch->id])->id]);

    return ['driver_id' => $driver->id, 'vehicle_unit_id' => $unit->id];
}

/**
 * Persetujuan $loan yang langkah berjalannya menunggu $approver, atau sudah selesai bila $status approved.
 */
function vlcsApproval(VehicleLoan $loan, User $approver, string $status = 'in_progress'): void
{
    $request = ApprovalRequest::factory()->create([
        'approvable_type' => VehicleLoan::class,
        'approvable_id' => $loan->id,
        'status' => $status,
    ]);
    ApprovalRequestStep::factory()->create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => ApprovalFlowStep::factory()->create(['approver_user_id' => $approver->id])->id,
        'status' => $status === 'approved' ? 'approved' : 'pending',
    ]);
}

/**
 * Peminjaman $company yang siap menerima satu langkah dari $user, beserta permintaannya.
 *
 * @return array{0: VehicleLoan, 1: string, 2: string, 3: array<string, mixed>}
 */
function vlcsReadyStep(string $step, Company $company, User $user): array
{
    $loan = vlcsLoan($company, $user, match ($step) {
        'review-assignment' => 'in_progress',
        'pickup' => 'approved',
        'handover', 'return' => 'pickup_done',
        default => 'draft',
    });
    $path = "/api/vehicle-loans/{$loan->ulid}";

    if (in_array($step, ['handover', 'return'], true)) {
        vlcsApproval($loan, $user, 'approved');
        $pickup = VehicleLoanPickup::factory()->create([
            'vehicle_loan_id' => $loan->id,
            'requester_id' => $user->id,
            'key_handover_at' => $step === 'return' ? now() : null,
        ]);
        $path = "/api/vehicle-loans/pickups/{$pickup->ulid}";
    } elseif ($step === 'review-assignment') {
        vlcsApproval($loan, $user);
    }

    [$method, $suffix, $payload] = match ($step) {
        'show' => ['GET', '', []],
        'update' => ['PUT', '', ['purpose' => 'Antar dokumen kontrak ke kantor notaris']],
        'destroy' => ['DELETE', '', []],
        'submit' => ['POST', '/submit', []],
        'review-assignment' => ['POST', '/review-assignment', ['review_notes' => 'Jadwal pengemudi sudah dicek']],
        'pickup' => ['POST', '/pickups', [
            'photo_mode' => 'with_driver',
            'selfie_upload_id' => completedChunkedUpload($user, 'vehicle_loan_selfie')->id,
        ]],
        'handover' => ['POST', '/handover', []],
        'return' => ['POST', '/returns', [
            'handover_upload_id' => completedChunkedUpload($user, 'vehicle_loan_handover_photo')->id,
            'condition_upload_id' => completedChunkedUpload($user, 'vehicle_loan_condition_photo')->id,
            'incident' => false,
        ]],
    };

    return [$loan, $method, $path . $suffix, $payload];
}

/**
 * Semua data yang bisa berubah oleh satu langkah peminjaman.
 *
 * @return array<string, mixed>
 */
function vlcsState(VehicleLoan $loan): array
{
    return [
        'loan' => $loan->fresh()?->getAttributes(),
        'pickup' => $loan->pickup()->first()?->getAttributes(),
        'returns' => VehicleLoanReturn::query()->where('vehicle_loan_id', $loan->id)->count(),
        'approvals' => $loan->approvalRequests()->count(),
        'logs' => VehicleLoanActivityLog::query()->where('vehicle_loan_id', $loan->id)->count(),
        'used_uploads' => ChunkedUpload::query()->whereNotNull('used_at')->count(),
    ];
}

/**
 * @param  array<string, string>  $headers
 */
function vlcsListedIds(string $path, array $headers = []): Collection
{
    return collect(getJson($path, $headers)->assertOk()->json('data'))->pluck('id');
}

/**
 * @param  array<string, mixed>  $filters
 */
function vlcsExportedIds(array $filters = []): Collection
{
    Excel::fake();
    $filename = postJson('/api/vehicle-loans/export', $filters)->assertOk()->json('filename');
    $ids = collect();
    Excel::assertStored('exports/' . $filename, 'public', function (VehicleLoanExport $export) use (&$ids): bool {
        $ids = $export->query()->pluck('id');

        return true;
    });

    return $ids;
}

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    config()->set('uploads.disk', 'local');
    config()->set('vehicle_loan.photo_disk', 'local');

    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->user = createCompanyUser($this->companyA, VLCS_PERMISSIONS);
});

dataset('daftar peminjaman', [
    'semua' => ['/api/vehicle-loans'],
    'filter milik sendiri' => ['/api/vehicle-loans?mine=1'],
    'peminjaman saya' => ['/api/vehicle-loans/my'],
    'antrean keamanan' => ['/api/vehicle-loans/security-queue'],
    'antrean pengambilan' => ['/api/vehicle-loans/pickup-queue'],
]);

test('daftar hanya memuat peminjaman perusahaan aktif, walau pemohonnya sama', function (string $path) {
    $loanA = vlcsLoan($this->companyA, $this->user);
    vlcsLoan($this->companyB, $this->user);
    Sanctum::actingAs($this->user);

    expect(vlcsListedIds($path)->all())->toBe([$loanA->id]);
})->with('daftar peminjaman');

test('pemegang view_all_companies melihat daftar perusahaan yang dipilih saja', function (string $path) {
    $user = createCompanyUser($this->companyA, [...VLCS_PERMISSIONS, 'view_all_companies']);
    $loanA = vlcsLoan($this->companyA, $user);
    $loanB = vlcsLoan($this->companyB, $user);
    Sanctum::actingAs($user);

    expect(vlcsListedIds($path)->all())->toBe([$loanA->id])
        ->and(vlcsListedIds($path, ['X-Company-Id' => (string) $this->companyB->id])->all())->toBe([$loanB->id]);
})->with('daftar peminjaman');

test('peminjaman tanpa perusahaan dianggap milik perusahaan default', function () {
    $legacy = vlcsLoan(null, $this->user);

    Sanctum::actingAs($this->user);
    expect(vlcsListedIds('/api/vehicle-loans')->all())->toBe([$legacy->id]);
    getJson("/api/vehicle-loans/{$legacy->ulid}")->assertOk();

    Sanctum::actingAs(createCompanyUser($this->companyB, [...VLCS_PERMISSIONS, 'view_all_branches']));
    expect(vlcsListedIds('/api/vehicle-loans'))->toBeEmpty();
    getJson("/api/vehicle-loans/{$legacy->ulid}")->assertForbidden();
});

test('ekspor hanya memuat perusahaan aktif dan tetap dibatasi cabang pengguna', function () {
    $ownBranch = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $otherBranch = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $inOwnBranch = vlcsLoan($this->companyA, $this->user, branch: $ownBranch);
    $inOtherBranch = vlcsLoan($this->companyA, $this->user, branch: $otherBranch);
    vlcsLoan($this->companyB, $this->user);
    vlcsLoan($this->companyB, $this->user, branch: $ownBranch);

    Sanctum::actingAs($this->user);
    expect(vlcsExportedIds()->all())->toBe([$inOtherBranch->id, $inOwnBranch->id])
        ->and(vlcsExportedIds(['requester_id' => $this->user->id, 'status' => 'approved'])->all())->toBe([$inOtherBranch->id, $inOwnBranch->id]);
    postJson('/api/vehicle-loans/export', ['company_id' => $this->companyB->id])
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    $branchUser = createTestUserWithPermissions(VLCS_PERMISSIONS);
    Employment::factory()->create(['employee_id' => $branchUser->employee->id, 'branch_id' => $ownBranch->id]);
    Sanctum::actingAs($branchUser);
    expect(vlcsExportedIds(['branch_id' => $otherBranch->id])->all())->toBe([$inOwnBranch->id]);
});

test('pilihan pengemudi dan kendaraan hanya dari perusahaan aktif', function () {
    $user = createCompanyUser($this->companyA, ['view_all_companies']);
    $byCompany = [$this->companyA->id => vlcsAssignment($this->companyA), $this->companyB->id => vlcsAssignment($this->companyB)];
    Sanctum::actingAs($user);

    foreach ($byCompany as $companyId => $assignment) {
        $options = getJson('/api/vehicle-loans/assignment-options', ['X-Company-Id' => (string) $companyId])->assertOk();

        expect(collect($options->json('drivers'))->pluck('id')->all())->toBe([$assignment['driver_id']])
            ->and(collect($options->json('units'))->pluck('id')->all())->toBe([$assignment['vehicle_unit_id']]);
    }
});

test('langkah pada peminjaman perusahaan lain ditolak sebelum validasi dan datanya tidak berubah', function (string $step) {
    $flow = ApprovalFlow::factory()->create(['approvable_type' => VehicleLoan::class]);
    ApprovalFlowStep::factory()->create(['approval_flow_id' => $flow->id, 'step_order' => 1]);
    config()->set('vehicle_loan.approval_flow_code', $flow->code);
    Sanctum::actingAs($this->user);

    [$loan, $method, $path, $payload] = vlcsReadyStep($step, $this->companyB, $this->user);
    $before = vlcsState($loan);

    foreach ([[], $payload] as $body) {
        $this->json($method, $path, $body)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect(vlcsState($loan))->toBe($before);

    // Pengguna dan langkah yang sama berhasil di perusahaannya sendiri, jadi yang menolak di atas adalah batas perusahaan.
    [, $method, $path, $payload] = vlcsReadyStep($step, $this->companyA, $this->user);
    $this->json($method, $path, $payload)->assertSuccessful();
})->with(['show', 'update', 'destroy', 'submit', 'review-assignment', 'pickup', 'handover', 'return']);

test('pemegang view_all_companies menjalankan langkah di perusahaan yang dipilih', function (string $step) {
    $user = createCompanyUser($this->companyA, [...VLCS_PERMISSIONS, 'view_all_companies']);
    [, $method, $path, $payload] = vlcsReadyStep($step, $this->companyB, $user);
    Sanctum::actingAs($user);

    $this->json($method, $path, $payload)->assertForbidden();
    $this->json($method, $path, $payload, ['X-Company-Id' => (string) $this->companyB->id])->assertSuccessful();
})->with(['show', 'update', 'review-assignment', 'handover']);

test('pengambilan dan pengembalian mengikuti perusahaan peminjamannya', function () {
    foreach ([$this->companyA, $this->companyB] as $company) {
        $loan = vlcsLoan($company, $this->user, 'returned');
        $pickup = VehicleLoanPickup::factory()->create(['vehicle_loan_id' => $loan->id]);
        $return = VehicleLoanReturn::factory()->create(['vehicle_loan_id' => $loan->id, 'pickup_id' => $pickup->id]);

        expect($pickup->owningCompanyId())->toBe($company->id)
            ->and($return->owningCompanyId())->toBe($company->id);
    }
});

test('pengemudi dan kendaraan perusahaan lain tidak bisa dipakai', function (string $key) {
    $foreign = [$key => vlcsAssignment($this->companyB)[$key]];
    $own = [$key => vlcsAssignment($this->companyA)[$key]];
    $schedule = ['start_at' => now()->addDays(2)->toIso8601String(), 'end_at' => now()->addDays(3)->toIso8601String(), 'purpose' => 'Kunjungan pelanggan ke Bekasi'];
    $draft = vlcsLoan($this->companyA, $this->user, 'draft');
    $inReview = vlcsLoan($this->companyA, $this->user, 'in_progress');
    vlcsApproval($inReview, $this->user);
    $before = [vlcsState($draft), vlcsState($inReview), VehicleLoan::query()->count()];
    Sanctum::actingAs($this->user);

    $requests = [
        ['POST', '/api/vehicle-loans', $schedule],
        ['PUT', "/api/vehicle-loans/{$draft->ulid}", []],
        ['POST', "/api/vehicle-loans/{$inReview->ulid}/review-assignment", []],
    ];

    foreach ($requests as [$method, $path, $payload]) {
        $this->json($method, $path, [...$payload, ...$foreign])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        // MariaDB membaca "05" dan "5.0" sebagai 5, jadi bentuk ini tidak boleh melewati pemeriksaan perusahaan.
        foreach (['0' . $foreign[$key], $foreign[$key] . '.0', [$foreign[$key]]] as $id) {
            $this->json($method, $path, [...$payload, $key => $id])->assertForbidden();
        }

        $this->json($method, $path, [...$payload, $key => 999999])->assertUnprocessable()->assertJsonValidationErrors($key);
    }

    expect([vlcsState($draft), vlcsState($inReview), VehicleLoan::query()->count()])->toBe($before);

    foreach ($requests as [$method, $path, $payload]) {
        $this->json($method, $path, [...$payload, ...$own])->assertSuccessful();
    }
})->with(['driver_id', 'vehicle_unit_id']);

test('peminjaman baru disimpan di perusahaan aktif tanpa membawa cabang perusahaan lain', function () {
    $branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $user = createTestUserWithPermissions([...VLCS_PERMISSIONS, 'view_all_companies']);
    Employment::factory()->create(['employee_id' => $user->employee->id, 'branch_id' => $branchA->id]);
    $payload = ['start_at' => now()->addDays(2)->toIso8601String(), 'end_at' => now()->addDays(3)->toIso8601String(), 'purpose' => 'Kunjungan pelanggan ke Bekasi'];
    Sanctum::actingAs($user);

    postJson('/api/vehicle-loans', $payload)->assertCreated()
        ->assertJsonPath('data.company_id', $this->companyA->id)
        ->assertJsonPath('data.branch_id', $branchA->id);
    postJson('/api/vehicle-loans', $payload, ['X-Company-Id' => (string) $this->companyB->id])->assertCreated()
        ->assertJsonPath('data.company_id', $this->companyB->id)
        ->assertJsonPath('data.branch_id', null);

    Sanctum::actingAs(createTestUserWithPermissions(VLCS_PERMISSIONS));
    postJson('/api/vehicle-loans', $payload)->assertCreated()->assertJsonPath('data.company_id', $this->companyA->id);
});

test('perusahaan pada payload tidak bisa menunjuk perusahaan lain', function () {
    $draft = vlcsLoan($this->companyA, $this->user, 'draft');
    Sanctum::actingAs($this->user);

    putJson("/api/vehicle-loans/{$draft->ulid}", ['company_id' => $this->companyB->id, 'purpose' => 'Antar dokumen kontrak'])
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    expect($draft->fresh()->company_id)->toBe($this->companyA->id);
});
