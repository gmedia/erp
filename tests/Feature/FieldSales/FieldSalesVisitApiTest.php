<?php

use App\Http\Resources\FieldSales\FieldSalesVisitResource;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmActivity;
use App\Models\CrmLead;
use App\Models\Customer;
use App\Models\FieldSalesVisit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('field-sales');

/**
 * @param  array<int, string>  $extraPermissions
 */
function fieldSalesApiFullUser(array $extraPermissions = []): User
{
    return createTestUserWithPermissions([
        'field_sales_visit',
        'field_sales_visit.create',
        'field_sales_visit.edit',
        'field_sales_visit.delete',
        'view_all_branches',
        ...$extraPermissions,
    ]);
}

/**
 * @param  array<int, string>  $basePermissions
 * @param  array<int, string>  $extraPermissions
 */
function fieldSalesApiBranchUser(
    int $branchId,
    array $basePermissions = ['field_sales_visit'],
    array $extraPermissions = ['field_sales_visit.create', 'field_sales_visit.edit', 'field_sales_visit.delete'],
): User {
    return CreatesBranchScopedUser::make($branchId, $basePermissions, $extraPermissions);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fieldSalesApiPayload(int $branchId, array $overrides = []): array
{
    return array_merge([
        'branch_id' => $branchId,
        'check_in_lat' => -6.2,
        'check_in_lng' => 106.8166667,
        'check_in_accuracy_m' => 12.5,
        'consent_given' => true,
        'purpose' => 'Kunjungan rutin pelanggan',
    ], $overrides);
}

/**
 * @return array{0: Company, 1: Branch}
 */
function fieldSalesApiCompanyWithBranch(): array
{
    $company = Company::query()
        ->orderByDesc('is_default')
        ->orderBy('id')
        ->first()
        ?? Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function fieldSalesApiVisit(int $companyId, int $branchId, int $salesUserId, array $overrides = []): FieldSalesVisit
{
    return FieldSalesVisit::factory()->checkedIn()->create(array_merge([
        'company_id' => $companyId,
        'branch_id' => $branchId,
        'sales_user_id' => $salesUserId,
        'customer_id' => null,
        'crm_lead_id' => null,
    ], $overrides));
}

describe('check-in kunjungan Field Sales', function () {
    it('mencatat check-in dengan consent, retensi default, dan jejak aktivitas', function () {
        [$company, $branch] = fieldSalesApiCompanyWithBranch();
        $customer = Customer::factory()->create(['branch_id' => $branch->id]);
        $lead = CrmLead::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id]);
        $user = fieldSalesApiFullUser();
        Sanctum::actingAs($user);

        $response = postJson('/api/field-sales/visits', fieldSalesApiPayload($branch->id, [
            'customer_id' => $customer->id,
            'crm_lead_id' => $lead->id,
            'check_in_at' => '2026-12-15 08:30:00',
        ]))->assertCreated()
            ->assertJsonPath('data.status', FieldSalesVisit::STATUS_CHECKED_IN)
            ->assertJsonPath('data.sales_user_id', $user->id)
            ->assertJsonPath('data.branch_id', $branch->id)
            ->assertJsonPath('data.company_id', $company->id)
            ->assertJsonPath('data.customer.id', $customer->id)
            ->assertJsonPath('data.crm_lead.id', $lead->id)
            ->assertJsonPath('data.check_in_lat', '-6.2000000')
            ->assertJsonPath('data.check_in_lng', '106.8166667')
            ->assertJsonPath('data.check_in_accuracy_m', '12.50')
            ->assertJsonPath('data.retention_until', '2028-12-15');

        $visit = FieldSalesVisit::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

        expect($visit->consent_given_at)->not->toBeNull()
            ->and($visit->consent_given_at->format('Y-m-d'))->toBe('2026-12-15');

        $activity = CrmActivity::query()
            ->where('subject_type', FieldSalesVisit::class)
            ->where('subject_id', $visit->id)
            ->first();

        expect($activity)->not->toBeNull()
            ->and($activity->status)->toBe(CrmActivity::STATUS_COMPLETED)
            ->and($activity->branch_id)->toBe($branch->id)
            ->and($activity->company_id)->toBe($company->id)
            ->and($activity->assigned_to)->toBe($user->id);
    });

    it('menolak koordinat/akurasi di luar rentang dan consent tidak diberikan', function () {
        [, $branch] = fieldSalesApiCompanyWithBranch();
        Sanctum::actingAs(fieldSalesApiFullUser());

        postJson('/api/field-sales/visits', fieldSalesApiPayload($branch->id, [
            'check_in_lat' => 91,
            'check_in_lng' => -181,
            'check_in_accuracy_m' => -1,
        ]))->assertStatus(422)->assertJsonValidationErrors(['check_in_lat', 'check_in_lng', 'check_in_accuracy_m']);

        postJson('/api/field-sales/visits', fieldSalesApiPayload($branch->id, [
            'consent_given' => false,
        ]))->assertStatus(422)->assertJsonValidationErrors('consent_given');

        $payload = fieldSalesApiPayload($branch->id);
        unset($payload['consent_given']);

        postJson('/api/field-sales/visits', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('consent_given');

        expect(FieldSalesVisit::query()->count())->toBe(0);
    });

    it('menolak check-in kedua saat sales masih memiliki kunjungan aktif', function () {
        [$company, $branch] = fieldSalesApiCompanyWithBranch();
        $user = fieldSalesApiBranchUser($branch->id);
        Sanctum::actingAs($user);

        postJson('/api/field-sales/visits', fieldSalesApiPayload($branch->id))->assertCreated();

        postJson('/api/field-sales/visits', fieldSalesApiPayload($branch->id))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'field_sales.visit_already_active');

        expect(FieldSalesVisit::query()->where('sales_user_id', $user->id)->count())->toBe(1);

        FieldSalesVisit::query()->where('sales_user_id', $user->id)->update([
            'status' => FieldSalesVisit::STATUS_COMPLETED,
        ]);

        postJson('/api/field-sales/visits', fieldSalesApiPayload($branch->id))->assertCreated();
    });

    it('menolak pelanggan dan prospek lintas cabang/perusahaan', function () {
        [$companyA, $branchA] = fieldSalesApiCompanyWithBranch();
        $companyB = Company::factory()->create(['is_default' => false]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
        $branchA2 = Branch::factory()->create(['company_id' => $companyA->id]);

        $customerB = Customer::factory()->create(['branch_id' => $branchB->id]);
        $leadB = CrmLead::factory()->create(['branch_id' => $branchB->id, 'company_id' => $companyB->id]);
        $customerOtherBranch = Customer::factory()->create(['branch_id' => $branchA2->id]);
        $customerWrongCompany = Customer::factory()->create(['branch_id' => $branchA->id]);
        $customerWrongCompany->forceFill(['company_id' => $companyB->id])->save();

        Sanctum::actingAs(fieldSalesApiFullUser());

        postJson('/api/field-sales/visits', fieldSalesApiPayload($branchA->id, [
            'customer_id' => $customerB->id,
        ]))->assertStatus(422)->assertJsonPath('error_code', 'field_sales.customer_branch_mismatch');

        postJson('/api/field-sales/visits', fieldSalesApiPayload($branchA->id, [
            'customer_id' => $customerOtherBranch->id,
        ]))->assertStatus(422)->assertJsonPath('error_code', 'field_sales.customer_branch_mismatch');

        postJson('/api/field-sales/visits', fieldSalesApiPayload($branchA->id, [
            'customer_id' => $customerWrongCompany->id,
        ]))->assertStatus(422)->assertJsonPath('error_code', 'field_sales.customer_branch_mismatch');

        postJson('/api/field-sales/visits', fieldSalesApiPayload($branchA->id, [
            'crm_lead_id' => $leadB->id,
        ]))->assertStatus(422)->assertJsonPath('error_code', 'field_sales.lead_branch_mismatch');

        postJson('/api/field-sales/visits', fieldSalesApiPayload($branchB->id))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        expect(FieldSalesVisit::query()->count())->toBe(0);
    });

    it('menurunkan branch_id dari employment user bila payload tidak mengirim branch_id', function () {
        [$company, $branch] = fieldSalesApiCompanyWithBranch();
        $user = fieldSalesApiBranchUser($branch->id);
        Sanctum::actingAs($user);

        $payload = fieldSalesApiPayload($branch->id);
        unset($payload['branch_id']);

        postJson('/api/field-sales/visits', $payload)
            ->assertCreated()
            ->assertJsonPath('data.branch_id', $branch->id)
            ->assertJsonPath('data.company_id', $company->id);
    });
});

describe('check-out, pembatalan, dan catatan kunjungan', function () {
    it('menutup kunjungan checked_in menjadi completed dengan koordinat dan aktivitas', function () {
        [$company, $branch] = fieldSalesApiCompanyWithBranch();
        $user = fieldSalesApiBranchUser($branch->id);
        $visit = fieldSalesApiVisit($company->id, $branch->id, $user->id);
        Sanctum::actingAs($user);

        patchJson("/api/field-sales/visits/{$visit->ulid}", [
            'status' => FieldSalesVisit::STATUS_COMPLETED,
            'check_out_lat' => -6.21,
            'check_out_lng' => 106.82,
            'check_out_at' => '2026-12-15 10:00:00',
            'notes' => 'Kunjungan selesai',
        ])->assertOk()
            ->assertJsonPath('data.status', FieldSalesVisit::STATUS_COMPLETED)
            ->assertJsonPath('data.check_out_lat', '-6.2100000')
            ->assertJsonPath('data.check_out_lng', '106.8200000')
            ->assertJsonPath('data.notes', 'Kunjungan selesai');

        $visit->refresh();

        expect($visit->check_out_at)->not->toBeNull()
            ->and($visit->check_out_at->format('Y-m-d'))->toBe('2026-12-15');

        expect(CrmActivity::query()
            ->where('subject_type', FieldSalesVisit::class)
            ->where('subject_id', $visit->id)
            ->where('title', 'Field sales visit check-out')
            ->exists())->toBeTrue();
    });

    it('menolak check-out oleh sales lain di cabang yang sama', function () {
        [$company, $branch] = fieldSalesApiCompanyWithBranch();
        $owner = fieldSalesApiBranchUser($branch->id);
        $other = fieldSalesApiBranchUser($branch->id);
        $visit = fieldSalesApiVisit($company->id, $branch->id, $owner->id);
        Sanctum::actingAs($other);

        patchJson("/api/field-sales/visits/{$visit->ulid}", [
            'status' => FieldSalesVisit::STATUS_COMPLETED,
            'check_out_lat' => -6.21,
            'check_out_lng' => 106.82,
        ])->assertStatus(403)->assertJsonPath('error_code', 'field_sales.visit_not_owner');
    });

    it('menolak check-out kunjungan yang tidak checked_in dan koordinat invalid', function () {
        [$company, $branch] = fieldSalesApiCompanyWithBranch();
        $user = fieldSalesApiBranchUser($branch->id);
        $completed = FieldSalesVisit::factory()->completed()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'sales_user_id' => $user->id,
        ]);
        $checkedIn = fieldSalesApiVisit($company->id, $branch->id, $user->id);
        Sanctum::actingAs($user);

        patchJson("/api/field-sales/visits/{$completed->ulid}", [
            'status' => FieldSalesVisit::STATUS_COMPLETED,
            'check_out_lat' => -6.21,
            'check_out_lng' => 106.82,
        ])->assertStatus(422)->assertJsonPath('error_code', 'field_sales.visit_not_checked_in');

        patchJson("/api/field-sales/visits/{$checkedIn->ulid}", [
            'status' => FieldSalesVisit::STATUS_COMPLETED,
            'check_out_lat' => 95,
            'check_out_lng' => -190,
        ])->assertStatus(422)->assertJsonValidationErrors(['check_out_lat', 'check_out_lng']);

        patchJson("/api/field-sales/visits/{$checkedIn->ulid}", [
            'status' => FieldSalesVisit::STATUS_COMPLETED,
        ])->assertStatus(422)->assertJsonValidationErrors(['check_out_lat', 'check_out_lng']);
    });

    it('membatalkan kunjungan checked_in dengan alasan dan mencatat aktivitas', function () {
        [$company, $branch] = fieldSalesApiCompanyWithBranch();
        $user = fieldSalesApiBranchUser($branch->id);
        $visit = fieldSalesApiVisit($company->id, $branch->id, $user->id);
        Sanctum::actingAs($user);

        patchJson("/api/field-sales/visits/{$visit->ulid}", [
            'status' => FieldSalesVisit::STATUS_CANCELLED,
            'reason' => 'Pelanggan menunda kunjungan',
        ])->assertOk()
            ->assertJsonPath('data.status', FieldSalesVisit::STATUS_CANCELLED)
            ->assertJsonPath('data.notes', 'Pelanggan menunda kunjungan')
            ->assertJsonPath('data.check_out_at', null);

        $activity = CrmActivity::query()
            ->where('subject_type', FieldSalesVisit::class)
            ->where('subject_id', $visit->id)
            ->where('status', CrmActivity::STATUS_CANCELLED)
            ->first();

        expect($activity)->not->toBeNull();
    });

    it('mewajibkan alasan/catatan pembatalan dan menolak pembatalan kunjungan selesai', function () {
        [$company, $branch] = fieldSalesApiCompanyWithBranch();
        $user = fieldSalesApiBranchUser($branch->id);
        $checkedIn = fieldSalesApiVisit($company->id, $branch->id, $user->id);
        $completed = FieldSalesVisit::factory()->completed()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'sales_user_id' => $user->id,
        ]);
        Sanctum::actingAs($user);

        patchJson("/api/field-sales/visits/{$checkedIn->ulid}", [
            'status' => FieldSalesVisit::STATUS_CANCELLED,
        ])->assertStatus(422)->assertJsonValidationErrors('reason');

        patchJson("/api/field-sales/visits/{$completed->ulid}", [
            'status' => FieldSalesVisit::STATUS_CANCELLED,
            'reason' => 'Terlambat',
        ])->assertStatus(422)->assertJsonPath('error_code', 'field_sales.visit_not_cancellable');
    });

    it('memperbarui catatan kunjungan tanpa mengubah status', function () {
        [$company, $branch] = fieldSalesApiCompanyWithBranch();
        $user = fieldSalesApiBranchUser($branch->id);
        $visit = fieldSalesApiVisit($company->id, $branch->id, $user->id);
        Sanctum::actingAs($user);

        patchJson("/api/field-sales/visits/{$visit->ulid}", [
            'notes' => 'Catatan tindak lanjut',
        ])->assertOk()
            ->assertJsonPath('data.notes', 'Catatan tindak lanjut')
            ->assertJsonPath('data.status', FieldSalesVisit::STATUS_CHECKED_IN);
    });
});

describe('daftar, detail, cakupan, dan izin kunjungan Field Sales', function () {
    it('memfilter daftar kunjungan berdasarkan sales, pelanggan, status, tanggal, dan cakupan', function () {
        [$companyA, $branchA] = fieldSalesApiCompanyWithBranch();
        $branchA2 = Branch::factory()->create(['company_id' => $companyA->id]);
        $companyB = Company::factory()->create(['is_default' => false]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

        $user = fieldSalesApiBranchUser($branchA->id);
        $otherSales = fieldSalesApiBranchUser($branchA->id);
        $customer = Customer::factory()->create(['branch_id' => $branchA->id]);

        $ownCheckedIn = fieldSalesApiVisit($companyA->id, $branchA->id, $user->id, [
            'customer_id' => $customer->id,
            'check_in_at' => '2026-12-10 08:00:00',
        ]);
        $ownCompleted = FieldSalesVisit::factory()->completed()->create([
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'sales_user_id' => $otherSales->id,
            'customer_id' => null,
            'check_in_at' => '2026-12-12 08:00:00',
        ]);
        fieldSalesApiVisit($companyA->id, $branchA2->id, $user->id, [
            'check_in_at' => '2026-12-11 08:00:00',
        ]);
        fieldSalesApiVisit($companyB->id, $branchB->id, $user->id, [
            'check_in_at' => '2026-12-13 08:00:00',
        ]);

        Sanctum::actingAs($user);

        getJson('/api/field-sales/visits')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2);

        getJson('/api/field-sales/visits?sales_user_id=' . $otherSales->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ownCompleted->ulid);

        getJson('/api/field-sales/visits?customer_id=' . $customer->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ownCheckedIn->ulid);

        getJson('/api/field-sales/visits?status=completed')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ownCompleted->ulid);

        getJson('/api/field-sales/visits?date_from=2026-12-11&date_to=2026-12-12')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ownCompleted->ulid);

        getJson('/api/field-sales/visits?start_date=2026-12-10&end_date=2026-12-10')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ownCheckedIn->ulid);

        getJson('/api/field-sales/visits?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 1);
    });

    it('menampilkan kunjungan lewat ulid dan menolak id numerik saat fallback dimatikan', function () {
        [$company, $branch] = fieldSalesApiCompanyWithBranch();
        $user = fieldSalesApiBranchUser($branch->id);
        $visit = fieldSalesApiVisit($company->id, $branch->id, $user->id, [
            'check_in_lat' => -6.2,
            'check_in_lng' => 106.8,
        ]);
        Sanctum::actingAs($user);

        getJson("/api/field-sales/visits/{$visit->ulid}")
            ->assertOk()
            ->assertJsonPath('data.ulid', $visit->ulid)
            ->assertJsonPath('data.check_in_lat', '-6.2000000')
            ->assertJsonPath('data.check_in_lng', '106.8000000');

        config(['ulid.numeric_route_fallback' => false]);

        getJson("/api/field-sales/visits/{$visit->id}")->assertNotFound();
        getJson('/api/field-sales/visits/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
    });

    it('mengembalikan 404 untuk cabang lain dan 403 untuk perusahaan lain', function () {
        [$companyA, $branchA] = fieldSalesApiCompanyWithBranch();
        $branchA2 = Branch::factory()->create(['company_id' => $companyA->id]);
        $companyB = Company::factory()->create(['is_default' => false]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

        $user = fieldSalesApiBranchUser($branchA->id);
        $sameCompanyOtherBranch = fieldSalesApiVisit($companyA->id, $branchA2->id, $user->id);
        $otherCompany = fieldSalesApiVisit($companyB->id, $branchB->id, $user->id);
        Sanctum::actingAs($user);

        getJson("/api/field-sales/visits/{$sameCompanyOtherBranch->ulid}")->assertNotFound();
        patchJson("/api/field-sales/visits/{$sameCompanyOtherBranch->ulid}", ['notes' => 'x'])->assertNotFound();
        postJson("/api/field-sales/visits/{$sameCompanyOtherBranch->ulid}/photos", [
            'upload_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
        ])->assertNotFound();

        getJson("/api/field-sales/visits/{$otherCompany->ulid}")
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        patchJson("/api/field-sales/visits/{$otherCompany->ulid}", ['notes' => 'x'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    it('menegakkan izin field_sales_visit dan turunannya', function () {
        [$company, $branch] = fieldSalesApiCompanyWithBranch();
        $owner = fieldSalesApiBranchUser($branch->id);
        $visit = fieldSalesApiVisit($company->id, $branch->id, $owner->id);

        $noPermission = createTestUserWithPermissions([]);
        Sanctum::actingAs($noPermission);

        getJson('/api/field-sales/visits')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');

        $parentOnly = fieldSalesApiBranchUser($branch->id, ['field_sales_visit'], []);
        Sanctum::actingAs($parentOnly);

        getJson('/api/field-sales/visits')->assertOk();

        postJson('/api/field-sales/visits', fieldSalesApiPayload($branch->id))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');

        $creatorOnly = fieldSalesApiBranchUser($branch->id, ['field_sales_visit'], ['field_sales_visit.create']);
        Sanctum::actingAs($creatorOnly);

        patchJson("/api/field-sales/visits/{$visit->ulid}", ['notes' => 'x'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');

        postJson("/api/field-sales/visits/{$visit->ulid}/photos", ['upload_id' => 'x'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');
    });

    it('hanya mengekspos koordinat pada resource untuk user berizin field_sales_visit', function () {
        [$company, $branch] = fieldSalesApiCompanyWithBranch();
        $owner = fieldSalesApiBranchUser($branch->id);
        $visit = fieldSalesApiVisit($company->id, $branch->id, $owner->id, [
            'check_in_lat' => -6.2,
            'check_in_lng' => 106.8,
        ]);
        $visit->load(FieldSalesVisit::RESOURCE_RELATIONS);

        $request = Request::create('/api/field-sales/visits/' . $visit->ulid, 'GET');

        $request->setUserResolver(fn (): User => createTestUserWithPermissions([]));
        $unauthorizedData = (new FieldSalesVisitResource($visit))->toArray($request);

        expect($unauthorizedData)->not->toHaveKeys([
            'check_in_lat', 'check_in_lng', 'check_out_lat', 'check_out_lng',
        ]);

        $request->setUserResolver(fn (): User => fieldSalesApiBranchUser($branch->id, ['field_sales_visit'], []));
        $authorizedData = (new FieldSalesVisitResource($visit))->toArray($request);

        expect($authorizedData)->toHaveKeys([
            'check_in_lat', 'check_in_lng', 'check_out_lat', 'check_out_lng',
        ]);
    });
});
