<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmLead;
use App\Models\Customer;
use App\Models\FieldSalesVisit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('field-sales');

/**
 * @return array{companyA: Company, companyB: Company, branchA1: Branch, branchA2: Branch, branchB1: Branch}
 */
function fsHardeningWorld(): array
{
    $companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['name' => 'PT Sinar Nusantara', 'is_default' => true]);
    $companyB = Company::factory()->create(['name' => 'PT Bumi Lestari', 'is_default' => false]);
    $branchA1 = Branch::factory()->create(['company_id' => $companyA->id, 'name' => 'Kantor Jakarta']);
    $branchA2 = Branch::factory()->create(['company_id' => $companyA->id, 'name' => 'Cabang Bandung']);
    $branchB1 = Branch::factory()->create(['company_id' => $companyB->id, 'name' => 'Kantor Surabaya']);

    return [
        'companyA' => $companyA,
        'companyB' => $companyB,
        'branchA1' => $branchA1,
        'branchA2' => $branchA2,
        'branchB1' => $branchB1,
    ];
}

/**
 * @param  array<int, string>  $extraPermissions
 */
function fsHardeningUser(Branch $branch, array $extraPermissions = []): User
{
    return CreatesBranchScopedUser::make($branch->id, ['field_sales_visit'], [
        'field_sales_visit.create',
        'field_sales_visit.edit',
        ...$extraPermissions,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function fsHardeningVisit(
    Company $company,
    Branch $branch,
    User $salesUser,
    array $overrides = [],
): FieldSalesVisit {
    return FieldSalesVisit::factory()->checkedIn()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'sales_user_id' => $salesUser->id,
        'customer_id' => null,
        'crm_lead_id' => null,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fsHardeningPayload(int $branchId, array $overrides = []): array
{
    return array_merge([
        'branch_id' => $branchId,
        'check_in_lat' => -6.2088,
        'check_in_lng' => 106.8456,
        'check_in_accuracy_m' => 8.5,
        'consent_given' => true,
        'purpose' => 'Kunjungan rutin pelanggan',
    ], $overrides);
}

describe('H-04 cakupan sales_user_id Field Sales', function () {
    it('menolak atribusi ke sales perusahaan atau cabang lain tanpa membuat kunjungan', function () {
        $world = fsHardeningWorld();
        $actor = fsHardeningUser($world['branchA1']);
        $otherBranchTarget = fsHardeningUser($world['branchA2']);
        $otherCompanyTarget = fsHardeningUser($world['branchB1']);
        $foreignActive = fsHardeningVisit($world['companyB'], $world['branchB1'], $otherCompanyTarget);

        Sanctum::actingAs($actor);

        postJson('/api/field-sales/visits', fsHardeningPayload($world['branchA1']->id, [
            'sales_user_id' => $otherCompanyTarget->id,
        ]))->assertStatus(422)
            ->assertJsonPath('error_code', 'field_sales.sales_user_required');

        postJson('/api/field-sales/visits', fsHardeningPayload($world['branchA1']->id, [
            'sales_user_id' => $otherBranchTarget->id,
        ]))->assertStatus(422)
            ->assertJsonPath('error_code', 'field_sales.sales_user_required');

        expect(FieldSalesVisit::query()->count())->toBe(1)
            ->and($foreignActive->fresh()->status)->toBe(FieldSalesVisit::STATUS_CHECKED_IN)
            ->and(FieldSalesVisit::query()->where('company_id', $world['companyA']->id)->count())->toBe(0);
    });

    it('mewajibkan izin kelola untuk menargetkan sales lain di cabang yang sama', function () {
        $world = fsHardeningWorld();
        $actor = fsHardeningUser($world['branchA1']);
        $colleague = fsHardeningUser($world['branchA1']);

        Sanctum::actingAs($actor);

        postJson('/api/field-sales/visits', fsHardeningPayload($world['branchA1']->id, [
            'sales_user_id' => $colleague->id,
        ]))->assertStatus(422)
            ->assertJsonPath('error_code', 'field_sales.sales_user_required');

        expect(FieldSalesVisit::query()->count())->toBe(0);

        $manager = fsHardeningUser($world['branchA1'], ['view_all_branches']);
        Sanctum::actingAs($manager);

        postJson('/api/field-sales/visits', fsHardeningPayload($world['branchA1']->id, [
            'sales_user_id' => $colleague->id,
        ]))->assertCreated()
            ->assertJsonPath('data.sales_user_id', $colleague->id)
            ->assertJsonPath('data.sales_user.name', $colleague->name);
    });

    it('membatasi cek kunjungan aktif pada perusahaan dan cabang kunjungan', function () {
        $world = fsHardeningWorld();
        $actor = fsHardeningUser($world['branchA1']);
        fsHardeningVisit($world['companyB'], $world['branchB1'], $actor);
        fsHardeningVisit($world['companyA'], $world['branchA2'], $actor);

        Sanctum::actingAs($actor);

        postJson('/api/field-sales/visits', fsHardeningPayload($world['branchA1']->id))
            ->assertCreated()
            ->assertJsonPath('data.branch_id', $world['branchA1']->id);

        postJson('/api/field-sales/visits', fsHardeningPayload($world['branchA1']->id))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'field_sales.visit_already_active');
    });

    it('tidak mengekspos nama sales user perusahaan lain pada daftar kunjungan', function () {
        $world = fsHardeningWorld();
        $actor = fsHardeningUser($world['branchA1']);
        $foreign = fsHardeningUser($world['branchB1']);
        $foreign->update(['name' => 'Rahasia Sales Asing']);
        fsHardeningVisit($world['companyA'], $world['branchA1'], $foreign);

        Sanctum::actingAs($actor);

        $response = getJson('/api/field-sales/visits')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sales_user', null);

        expect($response->getContent())->not->toContain('Rahasia Sales Asing');
    });
});

describe('M-02 otorisasi perubahan kunjungan Field Sales', function () {
    it('menolak pembatalan dan perubahan catatan oleh rekan cabang non-pemilik', function () {
        $world = fsHardeningWorld();
        $owner = fsHardeningUser($world['branchA1']);
        $colleague = fsHardeningUser($world['branchA1']);
        $visit = fsHardeningVisit($world['companyA'], $world['branchA1'], $owner, [
            'notes' => 'Catatan awal',
        ]);

        Sanctum::actingAs($colleague);

        patchJson("/api/field-sales/visits/{$visit->ulid}", ['notes' => 'Diubah rekan'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'field_sales.visit_not_owner');

        patchJson("/api/field-sales/visits/{$visit->ulid}", [
            'status' => FieldSalesVisit::STATUS_CANCELLED,
            'reason' => 'Dibatalkan rekan',
        ])->assertStatus(403)
            ->assertJsonPath('error_code', 'field_sales.visit_not_owner');

        $visit->refresh();

        expect($visit->notes)->toBe('Catatan awal')
            ->and($visit->status)->toBe(FieldSalesVisit::STATUS_CHECKED_IN);

        $manager = fsHardeningUser($world['branchA1'], ['view_all_branches']);
        Sanctum::actingAs($manager);

        patchJson("/api/field-sales/visits/{$visit->ulid}", ['notes' => 'Diubah manajer'])
            ->assertOk()
            ->assertJsonPath('data.notes', 'Diubah manajer');
    });
});

describe('L-04 query permission Field Sales tidak N+1', function () {
    it('menjaga jumlah query daftar tetap konstan seiring jumlah kunjungan', function () {
        $world = fsHardeningWorld();
        $actor = fsHardeningUser($world['branchA1']);
        fsHardeningVisit($world['companyA'], $world['branchA1'], $actor);

        Sanctum::actingAs($actor->fresh());
        DB::flushQueryLog();
        DB::enableQueryLog();
        getJson('/api/field-sales/visits?per_page=100')->assertOk()->assertJsonCount(1, 'data');
        $oneVisitQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        for ($index = 0; $index < 4; $index++) {
            fsHardeningVisit($world['companyA'], $world['branchA1'], $actor, [
                'status' => FieldSalesVisit::STATUS_COMPLETED,
                'check_out_at' => now(),
                'check_out_lat' => -6.21,
                'check_out_lng' => 106.82,
            ]);
        }

        Sanctum::actingAs($actor->fresh());
        DB::flushQueryLog();
        DB::enableQueryLog();
        getJson('/api/field-sales/visits?per_page=100')->assertOk()->assertJsonCount(5, 'data');
        $fiveVisitQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($fiveVisitQueries)->toBe($oneVisitQueries);
    });
});

describe('L-03 normalisasi company_id legacy null Field Sales', function () {
    it('memperlakukan pelanggan dan prospek company_id null sebagai perusahaan default', function () {
        $world = fsHardeningWorld();
        $actorB = fsHardeningUser($world['branchB1']);
        $legacyCustomerB = Customer::factory()->create(['branch_id' => $world['branchB1']->id]);
        $legacyCustomerB->forceFill(['company_id' => null])->save();
        $legacyLeadB = CrmLead::factory()->create([
            'branch_id' => $world['branchB1']->id,
            'company_id' => $world['companyB']->id,
        ]);
        $legacyLeadB->forceFill(['company_id' => null])->save();

        Sanctum::actingAs($actorB);

        postJson('/api/field-sales/visits', fsHardeningPayload($world['branchB1']->id, [
            'customer_id' => $legacyCustomerB->id,
        ]))->assertStatus(422)
            ->assertJsonPath('error_code', 'field_sales.customer_branch_mismatch');

        postJson('/api/field-sales/visits', fsHardeningPayload($world['branchB1']->id, [
            'crm_lead_id' => $legacyLeadB->id,
        ]))->assertStatus(422)
            ->assertJsonPath('error_code', 'field_sales.lead_branch_mismatch');

        $actorA = fsHardeningUser($world['branchA1']);
        $legacyCustomerA = Customer::factory()->create(['branch_id' => $world['branchA1']->id]);
        $legacyCustomerA->forceFill(['company_id' => null])->save();

        Sanctum::actingAs($actorA);

        postJson('/api/field-sales/visits', fsHardeningPayload($world['branchA1']->id, [
            'customer_id' => $legacyCustomerA->id,
        ]))->assertCreated()
            ->assertJsonPath('data.customer_id', $legacyCustomerA->id);

        expect(FieldSalesVisit::query()->count())->toBe(1);
    });
});
