<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmActivity;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\PipelineEntityState;
use App\Models\User;
use Database\Seeders\CrmPipelineSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('crm');

/**
 * User lintas-cabang penuh untuk CRUD dasar (tanpa batas cabang).
 */
/**
 * @param  array<int, string>  $extraPermissions
 */
function crmFullAccessUser(array $extraPermissions = []): User
{
    return createTestUserWithPermissions([
        'crm_lead', 'crm_lead.create', 'crm_lead.edit', 'crm_lead.delete', 'crm_lead.convert',
        'crm_activity', 'crm_activity.create', 'crm_activity.edit', 'crm_activity.delete',
        ...$extraPermissions,
    ]);
}

/**
 * User yang terikat satu cabang dengan izin CRM lengkap.
 */
function crmBranchUser(int $branchId): User
{
    return CreatesBranchScopedUser::make($branchId, [
        'crm_lead', 'crm_activity',
    ], [
        'crm_lead.create', 'crm_lead.edit', 'crm_lead.delete', 'crm_lead.convert',
        'crm_activity.create', 'crm_activity.edit', 'crm_activity.delete',
    ]);
}

function crmLeadPayload(int $branchId, array $overrides = []): array
{
    return array_merge([
        'branch_id' => $branchId,
        'source' => CrmLead::SOURCE_REFERRAL,
        'company_name' => 'PT Sinar Mandiri Abadi',
        'contact_name' => 'Budi Santoso',
        'email' => 'budi.santoso@example.com',
        'phone' => '081234567890',
        'address' => 'Jl. Merdeka No. 10',
        'estimated_value' => 4500000,
        'currency' => 'IDR',
    ], $overrides);
}

function crmCategory(): CustomerCategory
{
    return CustomerCategory::query()->first() ?? CustomerCategory::query()->create(['name' => 'Umum']);
}

describe('CRUD prospek CRM', function () {
    it('membuat lead dengan nomor otomatis LEAD-YYYY-000001 pada cabang yang diberikan', function () {
        $branch = Branch::factory()->create();
        Sanctum::actingAs(crmFullAccessUser());

        postJson('/api/crm-leads', crmLeadPayload($branch->id))
            ->assertCreated()
            ->assertJsonPath('data.lead_number', 'LEAD-' . date('Y') . '-000001')
            ->assertJsonPath('data.status', CrmLead::STATUS_NEW)
            ->assertJsonPath('data.branch.id', $branch->id);
    });

    it('menomori lead berurutan tanpa celah pada cabang yang sama', function () {
        $branch = Branch::factory()->create();
        Sanctum::actingAs(crmFullAccessUser());

        postJson('/api/crm-leads', crmLeadPayload($branch->id, ['email' => 'a@example.com']))->assertCreated();
        postJson('/api/crm-leads', crmLeadPayload($branch->id, ['email' => 'b@example.com']))
            ->assertCreated()
            ->assertJsonPath('data.lead_number', 'LEAD-' . date('Y') . '-000002');
    });

    it('melewati lead_number yang sudah ada tanpa tabrakan (LEAD-YYYY-000002 setelah 000001 terisi)', function () {
        $branch = Branch::factory()->create();
        $year = date('Y');
        CrmLead::factory()->create(['branch_id' => $branch->id, 'lead_number' => "LEAD-{$year}-000001"]);
        Sanctum::actingAs(crmFullAccessUser());

        postJson('/api/crm-leads', crmLeadPayload($branch->id, ['email' => 'lanjut@example.com']))
            ->assertCreated()
            ->assertJsonPath('data.lead_number', "LEAD-{$year}-000002");
    });

    it('membuat lead walau companies.id = 1 tidak ada dan company_id mengikuti cabang', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        // Konteks perusahaan aktif = perusahaan cabang (#1181): view_all_companies + X-Company-Id.
        Sanctum::actingAs(crmFullAccessUser(['view_all_companies']));

        postJson('/api/crm-leads', crmLeadPayload($branch->id), ['X-Company-Id' => (string) $company->id])
            ->assertCreated();

        expect(CrmLead::query()->where('branch_id', $branch->id)->value('company_id'))->toBe($company->id);
    });

    it('menolak duplikat lead_number saat membuat dengan 422', function () {
        $branch = Branch::factory()->create();
        CrmLead::factory()->create(['branch_id' => $branch->id, 'lead_number' => 'LEAD-MANUAL-0001']);
        Sanctum::actingAs(crmFullAccessUser());

        postJson('/api/crm-leads', crmLeadPayload($branch->id, ['lead_number' => 'LEAD-MANUAL-0001']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('lead_number');
    });

    it('menolak lead_number pada update dengan 422', function () {
        $lead = CrmLead::factory()->create();
        Sanctum::actingAs(crmFullAccessUser());

        putJson("/api/crm-leads/{$lead->ulid}", ['lead_number' => 'LEAD-BARU-0001'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('lead_number');

        expect($lead->fresh()->lead_number)->toBe($lead->lead_number);
    });

    it('menolak lead_number null atau kosong pada update dengan 422 (bukan 500) dan nomor di DB tetap utuh', function () {
        $lead = CrmLead::factory()->create();
        $originalNumber = $lead->lead_number;
        Sanctum::actingAs(crmFullAccessUser());

        putJson("/api/crm-leads/{$lead->ulid}", ['lead_number' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors('lead_number');

        putJson("/api/crm-leads/{$lead->ulid}", ['lead_number' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('lead_number');

        expect($lead->fresh()->lead_number)->toBe($originalNumber);
    });

    it('menolak null pada kolom NOT NULL source, estimated_value, dan currency dengan 422 (bukan 500)', function () {
        $branch = Branch::factory()->create();
        Sanctum::actingAs(crmFullAccessUser());

        postJson('/api/crm-leads', crmLeadPayload($branch->id, ['source' => null]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('source');

        postJson('/api/crm-leads', crmLeadPayload($branch->id, ['estimated_value' => null]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('estimated_value');

        postJson('/api/crm-leads', crmLeadPayload($branch->id, ['currency' => null]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('currency');
    });

    it('mengizinkan progres status lead dari new ke qualified lewat update', function () {
        $lead = CrmLead::factory()->create(['status' => CrmLead::STATUS_NEW]);
        Sanctum::actingAs(crmFullAccessUser());

        putJson("/api/crm-leads/{$lead->ulid}", ['status' => CrmLead::STATUS_QUALIFIED])
            ->assertOk()
            ->assertJsonPath('data.status', CrmLead::STATUS_QUALIFIED);
    });

    it('menolak status converted lewat update dengan 422', function () {
        $lead = CrmLead::factory()->create(['status' => CrmLead::STATUS_QUALIFIED]);
        Sanctum::actingAs(crmFullAccessUser());

        putJson("/api/crm-leads/{$lead->ulid}", ['status' => CrmLead::STATUS_CONVERTED])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        expect($lead->fresh()->status)->toBe(CrmLead::STATUS_QUALIFIED);
    });

    it('mencari dan memfilter lead berdasarkan nama perusahaan, status, dan sumber', function () {
        $branch = Branch::factory()->create();
        CrmLead::factory()->create(['branch_id' => $branch->id, 'company_name' => 'PT Tirta Jaya Logistik', 'status' => CrmLead::STATUS_NEW, 'source' => CrmLead::SOURCE_WEBSITE]);
        CrmLead::factory()->create(['branch_id' => $branch->id, 'company_name' => 'CV Karya Nusantara', 'status' => CrmLead::STATUS_QUALIFIED, 'source' => CrmLead::SOURCE_REFERRAL]);
        Sanctum::actingAs(crmFullAccessUser());

        getJson('/api/crm-leads?search=Tirta&branch_id=' . $branch->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.company_name', 'PT Tirta Jaya Logistik');

        getJson('/api/crm-leads?status=qualified&branch_id=' . $branch->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.company_name', 'CV Karya Nusantara');

        getJson('/api/crm-leads?source=website&branch_id=' . $branch->id)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    });

    it('menerima array query branch_id[] dan search[] tanpa salah konversi', function () {
        $branch = Branch::factory()->create();
        CrmLead::factory()->create(['branch_id' => $branch->id, 'company_name' => 'PT Array Uji']);
        Sanctum::actingAs(crmFullAccessUser());

        getJson('/api/crm-leads?search[]=x&branch_id[]=' . $branch->id)
            ->assertOk();

        getJson('/api/crm-leads?branch_id[]=' . $branch->id . '&search=Array')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.company_name', 'PT Array Uji');
    });

    it('menampilkan, mengubah, dan menghapus lead lewat ulid', function () {
        $lead = CrmLead::factory()->create(['company_name' => 'PT Lama']);
        Sanctum::actingAs(crmFullAccessUser());

        getJson("/api/crm-leads/{$lead->ulid}")
            ->assertOk()
            ->assertJsonPath('data.ulid', $lead->ulid)
            ->assertJsonPath('data.company_name', 'PT Lama');

        putJson("/api/crm-leads/{$lead->ulid}", ['company_name' => 'PT Baru'])
            ->assertOk()
            ->assertJsonPath('data.company_name', 'PT Baru');

        deleteJson("/api/crm-leads/{$lead->ulid}")->assertNoContent();

        expect(CrmLead::query()->whereKey($lead->id)->exists())->toBeFalse();
    });

    it('menghapus lead beserta aktivitasnya agar tidak ada baris morph yatim', function () {
        $lead = CrmLead::factory()->create();
        $activity = CrmActivity::factory()->forLead($lead)->create();
        Sanctum::actingAs(crmFullAccessUser());

        deleteJson("/api/crm-leads/{$lead->ulid}")->assertNoContent();

        expect(CrmActivity::query()->whereKey($activity->id)->exists())->toBeFalse();
    });

    it('mengembalikan 404 untuk ulid yang tidak ada', function () {
        Sanctum::actingAs(crmFullAccessUser());

        getJson('/api/crm-leads/' . strtolower((string) Str::ulid()))->assertNotFound();
    });

    it('menolak edit dan hapus lead yang sudah dikonversi dengan 422 crm.lead_already_converted', function () {
        $lead = CrmLead::factory()->create([
            'status' => CrmLead::STATUS_CONVERTED,
            'converted_customer_id' => Customer::factory()->create()->id,
            'converted_at' => now(),
        ]);
        Sanctum::actingAs(crmFullAccessUser());

        putJson("/api/crm-leads/{$lead->ulid}", ['company_name' => 'PT Ubah'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.lead_already_converted');

        deleteJson("/api/crm-leads/{$lead->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.lead_already_converted');
    });

    it('menolak pemindahan cabang lead lewat update dan membiarkan data tidak berubah', function () {
        $lead = CrmLead::factory()->create();
        $otherBranch = Branch::factory()->create();
        Sanctum::actingAs(crmFullAccessUser());

        putJson("/api/crm-leads/{$lead->ulid}", ['branch_id' => $otherBranch->id])
            ->assertStatus(422);

        expect($lead->fresh()->branch_id)->toBe($lead->branch_id);
    });
});

describe('Konversi lead', function () {
    it('mengonversi lead menjadi pelanggan baru dan peluang baru dengan nomor OPP-YYYY-000001', function () {
        $branch = Branch::factory()->create();
        crmCategory();
        $lead = CrmLead::factory()->create([
            'branch_id' => $branch->id,
            'status' => CrmLead::STATUS_QUALIFIED,
            'company_name' => 'PT Benua Teknik Sejahtera',
            'email' => 'benua@example.com',
            'estimated_value' => 75000000,
        ]);
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", [])
            ->assertOk()
            ->assertJsonPath('data.status', CrmLead::STATUS_CONVERTED);

        $lead->refresh();
        $customer = Customer::query()->findOrFail($lead->converted_customer_id);
        $opportunity = CrmOpportunity::query()->findOrFail($lead->converted_opportunity_id);

        expect($customer->name)->toBe('PT Benua Teknik Sejahtera')
            ->and($customer->email)->toBe('benua@example.com')
            ->and($customer->branch_id)->toBe($branch->id)
            ->and($lead->converted_at)->not->toBeNull()
            ->and($opportunity->opportunity_number)->toBe('OPP-' . date('Y') . '-000001')
            ->and($opportunity->crm_lead_id)->toBe($lead->id)
            ->and($opportunity->customer_id)->toBe($customer->id)
            ->and($opportunity->branch_id)->toBe($branch->id)
            ->and($opportunity->stage)->toBe(CrmOpportunity::STAGE_QUALIFICATION)
            ->and($opportunity->probability)->toBe(20)
            ->and($opportunity->status)->toBe(CrmOpportunity::STATUS_OPEN)
            ->and((string) $opportunity->expected_amount)->toBe('75000000.00');
    });

    it('tidak menabrak OPP-YYYY-000001 yang sudah ada dan menghasilkan OPP-YYYY-000002', function () {
        $branch = Branch::factory()->create();
        crmCategory();
        $year = date('Y');
        $existingOpp = CrmOpportunity::factory()->create([
            'branch_id' => $branch->id,
            'opportunity_number' => "OPP-{$year}-000001",
        ]);
        $lead = CrmLead::factory()->create([
            'branch_id' => $branch->id,
            'status' => CrmLead::STATUS_QUALIFIED,
            'email' => 'tabrak@example.com',
        ]);
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", [])->assertOk();

        $created = CrmOpportunity::query()->findOrFail($lead->fresh()->converted_opportunity_id);

        expect($created->opportunity_number)->toBe("OPP-{$year}-000002")
            ->and($created->id)->not->toBe($existingOpp->id);
    });

    it('tetap sukses konversi tanpa PipelineEntityState bila pipeline CRM belum di-seed', function () {
        $branch = Branch::factory()->create();
        crmCategory();
        $lead = CrmLead::factory()->create([
            'branch_id' => $branch->id,
            'status' => CrmLead::STATUS_QUALIFIED,
            'email' => 'tanpa-pipeline@example.com',
        ]);
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", [])->assertOk();

        $opportunity = CrmOpportunity::query()->findOrFail($lead->fresh()->converted_opportunity_id);

        expect(PipelineEntityState::query()
            ->where('entity_type', $opportunity->getMorphClass())
            ->where('entity_id', $opportunity->id)
            ->exists())->toBeFalse();
    });

    it('membuat PipelineEntityState awal dengan branch_id cabang opportunity setelah CrmPipelineSeeder dijalankan', function () {
        $this->seed(CrmPipelineSeeder::class);

        $branch = Branch::factory()->create();
        crmCategory();
        $lead = CrmLead::factory()->create([
            'branch_id' => $branch->id,
            'status' => CrmLead::STATUS_QUALIFIED,
            'email' => 'pipeline-seeded@example.com',
        ]);
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", [])->assertOk();

        $opportunity = CrmOpportunity::query()->findOrFail($lead->fresh()->converted_opportunity_id);

        $state = PipelineEntityState::query()
            ->where('entity_type', $opportunity->getMorphClass())
            ->where('entity_id', $opportunity->id)
            ->first();

        expect($state)->not->toBeNull()
            ->and($state->branch_id)->toBe($opportunity->branch_id)
            ->and($state->branch_id)->toBe($branch->id);
    });

    it('mengonversi lead ke pelanggan yang sudah ada pada cabang yang sama', function () {
        $branch = Branch::factory()->create();
        $existing = Customer::factory()->create(['branch_id' => $branch->id]);
        $lead = CrmLead::factory()->create(['branch_id' => $branch->id, 'status' => CrmLead::STATUS_QUALIFIED]);
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", ['existing_customer_id' => $existing->id])
            ->assertOk();

        expect($lead->fresh()->converted_customer_id)->toBe($existing->id)
            ->and(Customer::query()->where('email', $lead->email)->count())->toBe(0);
    });

    it('menolak pelanggan yang sudah ada dari cabang lain dengan 422 crm.customer_branch_mismatch untuk user unscoped', function () {
        $branch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $existing = Customer::factory()->create(['branch_id' => $otherBranch->id]);
        $lead = CrmLead::factory()->create(['branch_id' => $branch->id, 'status' => CrmLead::STATUS_QUALIFIED]);
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", ['existing_customer_id' => $existing->id])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.customer_branch_mismatch');

        expect($lead->fresh()->status)->toBe(CrmLead::STATUS_QUALIFIED);
    });

    it('membalas respons seragam untuk existing_customer_id lintas cabang maupun tidak ada bagi user branch-scoped', function () {
        $ownBranch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $foreignCustomer = Customer::factory()->create(['branch_id' => $otherBranch->id]);
        $lead = CrmLead::factory()->create(['branch_id' => $ownBranch->id, 'status' => CrmLead::STATUS_QUALIFIED]);
        Sanctum::actingAs(crmBranchUser($ownBranch->id));

        $foreign = postJson("/api/crm-leads/{$lead->ulid}/convert", ['existing_customer_id' => $foreignCustomer->id]);
        $missing = postJson("/api/crm-leads/{$lead->ulid}/convert", ['existing_customer_id' => 999999]);

        $foreign->assertStatus(422)->assertJsonPath('error_code', 'crm.customer_not_found');
        $missing->assertStatus(422)->assertJsonPath('error_code', 'crm.customer_not_found');

        expect($foreign->json())->toBe($missing->json());
    });

    it('memotong nomor telepon 35 karakter menjadi 20 karakter saat membuat pelanggan', function () {
        $branch = Branch::factory()->create();
        crmCategory();
        $longPhone = str_repeat('1', 35);
        $lead = CrmLead::factory()->create([
            'branch_id' => $branch->id,
            'status' => CrmLead::STATUS_QUALIFIED,
            'email' => 'telepon-panjang@example.com',
            'phone' => $longPhone,
        ]);
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", [])->assertOk();

        $customer = Customer::query()->findOrFail($lead->fresh()->converted_customer_id);

        expect($customer->phone)->toBe(str_repeat('1', 20));
    });

    it('mengonversi tanpa peluang bila create_opportunity bernilai false', function () {
        $branch = Branch::factory()->create();
        crmCategory();
        $lead = CrmLead::factory()->create(['branch_id' => $branch->id, 'status' => CrmLead::STATUS_QUALIFIED, 'email' => 'tanpa-peluang@example.com']);
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", ['create_opportunity' => false])
            ->assertOk();

        $lead->refresh();
        expect($lead->converted_customer_id)->not->toBeNull()
            ->and($lead->converted_opportunity_id)->toBeNull()
            ->and(CrmOpportunity::query()->where('crm_lead_id', $lead->id)->exists())->toBeFalse();
    });

    it('menolak konversi ganda dengan 422 crm.lead_already_converted', function () {
        $branch = Branch::factory()->create();
        crmCategory();
        $lead = CrmLead::factory()->create(['branch_id' => $branch->id, 'status' => CrmLead::STATUS_QUALIFIED, 'email' => 'ganda@example.com']);
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", [])->assertOk();

        postJson("/api/crm-leads/{$lead->ulid}/convert", [])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.lead_already_converted');

        expect(CrmOpportunity::query()->where('crm_lead_id', $lead->id)->count())->toBe(1);
    });

    it('menolak prospek yang tidak lolos kualifikasi dengan 422 crm.lead_unqualified', function () {
        $lead = CrmLead::factory()->create(['status' => CrmLead::STATUS_DISQUALIFIED]);
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", [])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.lead_unqualified');

        expect($lead->fresh()->converted_customer_id)->toBeNull();
    });

    it('menolak konversi tanpa email bila pelanggan baru harus dibuat', function () {
        $lead = CrmLead::factory()->create(['status' => CrmLead::STATUS_QUALIFIED, 'email' => null]);
        crmCategory();
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", [])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.lead_email_required');
    });

    it('menolak konversi bila email sudah dipakai pelanggan lain dengan 422 crm.customer_email_taken', function () {
        $lead = CrmLead::factory()->create(['status' => CrmLead::STATUS_QUALIFIED, 'email' => 'dipakai@example.com']);
        Customer::factory()->create(['email' => 'dipakai@example.com']);
        crmCategory();
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", [])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.customer_email_taken');
    });

    it('membuat pelanggan baru bila email hanya dipakai pelanggan perusahaan lain', function () {
        $lead = CrmLead::factory()->create(['status' => CrmLead::STATUS_QUALIFIED, 'email' => 'dipakai@example.com']);
        $foreign = Customer::factory()->create(['email' => 'dipakai@example.com', 'company_id' => Company::factory()->create()->id]);
        crmCategory();
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", [])->assertSuccessful();

        $customer = Customer::query()->findOrFail($lead->fresh()->converted_customer_id);
        expect($customer->id)->not->toBe($foreign->id)
            ->and($customer->email)->toBe('dipakai@example.com')
            ->and($customer->company_id)->toBe($lead->branch->company_id);
    });

    it('menolak konversi tanpa kategori pelanggan dengan 422 crm.customer_category_missing', function () {
        $lead = CrmLead::factory()->create(['status' => CrmLead::STATUS_QUALIFIED, 'email' => 'tanpa-kategori@example.com']);
        CustomerCategory::query()->delete();
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-leads/{$lead->ulid}/convert", [])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.customer_category_missing');
    });
});

describe('CRUD aktivitas CRM', function () {
    it('membuat aktivitas pada lead dan mewarisi cabang dari lead, bukan dari payload', function () {
        $branch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $lead = CrmLead::factory()->create(['branch_id' => $branch->id]);
        Sanctum::actingAs(crmFullAccessUser());

        postJson('/api/crm-activities', [
            'subject_type' => 'lead',
            'subject_ulid' => $lead->ulid,
            'activity_type' => CrmActivity::TYPE_CALL,
            'title' => 'Telepon awal',
            'branch_id' => $otherBranch->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.subject.type', 'lead')
            ->assertJsonPath('data.subject.ulid', $lead->ulid)
            ->assertJsonPath('data.status', CrmActivity::STATUS_PLANNED);

        expect(CrmActivity::query()->where('subject_id', $lead->id)->value('branch_id'))->toBe($branch->id);
    });

    it('membuat aktivitas pada peluang lewat subject_id numerik', function () {
        $opportunity = CrmOpportunity::factory()->create();
        Sanctum::actingAs(crmFullAccessUser());

        postJson('/api/crm-activities', [
            'subject_type' => 'opportunity',
            'subject_id' => $opportunity->id,
            'activity_type' => CrmActivity::TYPE_MEETING,
            'title' => 'Rapat presentasi',
        ])
            ->assertCreated()
            ->assertJsonPath('data.subject.type', 'opportunity')
            ->assertJsonPath('data.subject.ulid', $opportunity->ulid);
    });

    it('menolak status null saat update aktivitas dengan 422', function () {
        $activity = CrmActivity::factory()->forLead(CrmLead::factory()->create())->create(['status' => CrmActivity::STATUS_PLANNED]);
        Sanctum::actingAs(crmFullAccessUser());

        putJson("/api/crm-activities/{$activity->ulid}", ['status' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    });

    it('menandai aktivitas selesai dan mengisi completed_at', function () {
        $activity = CrmActivity::factory()->forLead(CrmLead::factory()->create())->create(['status' => CrmActivity::STATUS_PLANNED]);
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-activities/{$activity->ulid}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', CrmActivity::STATUS_COMPLETED);

        expect($activity->fresh()->completed_at)->not->toBeNull();
    });

    it('tidak menimpa completed_at aktivitas yang sudah selesai (idempoten)', function () {
        $doneAt = now()->subDay()->startOfSecond();
        $activity = CrmActivity::factory()->forLead(CrmLead::factory()->create())->create([
            'status' => CrmActivity::STATUS_COMPLETED,
            'completed_at' => $doneAt,
        ]);
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-activities/{$activity->ulid}/complete")->assertOk();

        expect($activity->fresh()->completed_at->toDateTimeString())->toBe($doneAt->toDateTimeString());
    });

    it('menolak menyelesaikan aktivitas yang dibatalkan dengan 422 crm.activity_cancelled', function () {
        $activity = CrmActivity::factory()->forLead(CrmLead::factory()->create())->create([
            'status' => CrmActivity::STATUS_CANCELLED,
            'completed_at' => null,
        ]);
        Sanctum::actingAs(crmFullAccessUser());

        postJson("/api/crm-activities/{$activity->ulid}/complete")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.activity_cancelled');

        expect($activity->fresh()->completed_at)->toBeNull();
    });

    it('memfilter aktivitas berdasarkan tipe, status, dan assigned_to', function () {
        $lead = CrmLead::factory()->create();
        $assignee = createTestUserWithPermissions([]);
        CrmActivity::factory()->forLead($lead)->create(['activity_type' => CrmActivity::TYPE_CALL, 'status' => CrmActivity::STATUS_PLANNED, 'assigned_to' => $assignee->id]);
        CrmActivity::factory()->forLead($lead)->create(['activity_type' => CrmActivity::TYPE_MEETING, 'status' => CrmActivity::STATUS_COMPLETED, 'assigned_to' => null]);
        Sanctum::actingAs(crmFullAccessUser());

        getJson('/api/crm-activities?activity_type=call')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        getJson('/api/crm-activities?status=completed')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        getJson('/api/crm-activities?assigned_to=' . $assignee->id)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    });

    it('menampilkan, mengubah, dan menghapus aktivitas lewat ulid', function () {
        $activity = CrmActivity::factory()->forLead(CrmLead::factory()->create())->create(['title' => 'Lama']);
        Sanctum::actingAs(crmFullAccessUser());

        getJson("/api/crm-activities/{$activity->ulid}")
            ->assertOk()
            ->assertJsonPath('data.title', 'Lama');

        putJson("/api/crm-activities/{$activity->ulid}", ['title' => 'Baru'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Baru');

        deleteJson("/api/crm-activities/{$activity->ulid}")->assertNoContent();
    });
});

describe('Isolasi cabang CRM (404 seragam)', function () {
    it('menyembunyikan lead cabang lain dari index dan menolak akses detail dengan 404', function () {
        $ownBranch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $foreign = CrmLead::factory()->create(['branch_id' => $otherBranch->id]);
        Sanctum::actingAs(crmBranchUser($ownBranch->id));

        getJson('/api/crm-leads')
            ->assertOk()
            ->assertJsonMissing(['ulid' => $foreign->ulid]);

        getJson("/api/crm-leads/{$foreign->ulid}")->assertNotFound();
    });

    it('menolak edit, hapus, dan konversi lead cabang lain dengan 404 sebelum validasi', function () {
        $ownBranch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $foreign = CrmLead::factory()->create(['branch_id' => $otherBranch->id, 'status' => CrmLead::STATUS_QUALIFIED]);
        Sanctum::actingAs(crmBranchUser($ownBranch->id));

        // Payload sengaja tidak valid: 404 harus muncul lebih dulu, bukan 422 (tanpa oracle).
        putJson("/api/crm-leads/{$foreign->ulid}", ['company_name' => ''])->assertNotFound();
        deleteJson("/api/crm-leads/{$foreign->ulid}")->assertNotFound();
        postJson("/api/crm-leads/{$foreign->ulid}/convert", ['existing_customer_id' => 999999])->assertNotFound();
    });

    it('menolak membuat lead pada cabang lain dengan 404 sebelum validasi', function () {
        $ownBranch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        Sanctum::actingAs(crmBranchUser($ownBranch->id));

        postJson('/api/crm-leads', crmLeadPayload($otherBranch->id, ['company_name' => '']))
            ->assertNotFound();
    });

    it('membalas 422 untuk branch_id non-numerik atau berbentuk array, bukan 500 atau 404', function () {
        Sanctum::actingAs(crmFullAccessUser());

        postJson('/api/crm-leads', crmLeadPayload(1, ['branch_id' => 'abc']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        postJson('/api/crm-leads', crmLeadPayload(1, ['branch_id' => [1]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
    });

    it('membalas 404 untuk branch_id integer positif milik cabang lain sebelum validasi payload', function () {
        $ownBranch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        Sanctum::actingAs(crmBranchUser($ownBranch->id));

        postJson('/api/crm-leads', crmLeadPayload($otherBranch->id, ['company_name' => '']))
            ->assertNotFound();
    });

    it('membalas 422 bila branch_id numerik tidak dikirim sama sekali', function () {
        Sanctum::actingAs(crmFullAccessUser());

        $payload = crmLeadPayload(1);
        unset($payload['branch_id']);

        postJson('/api/crm-leads', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
    });

    it('menolak aktivitas pada subjek lintas cabang dengan 404 seragam', function () {
        $ownBranch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $foreignLead = CrmLead::factory()->create(['branch_id' => $otherBranch->id]);
        Sanctum::actingAs(crmBranchUser($ownBranch->id));

        postJson('/api/crm-activities', [
            'subject_type' => 'lead',
            'subject_ulid' => $foreignLead->ulid,
            'activity_type' => CrmActivity::TYPE_CALL,
            'title' => 'Tidak boleh',
        ])->assertNotFound();
    });

    it('menyembunyikan dan menolak aktivitas cabang lain dengan 404', function () {
        $ownBranch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $foreign = CrmActivity::factory()->forLead(CrmLead::factory()->create(['branch_id' => $otherBranch->id]))->create();
        Sanctum::actingAs(crmBranchUser($ownBranch->id));

        getJson("/api/crm-activities/{$foreign->ulid}")->assertNotFound();
        postJson("/api/crm-activities/{$foreign->ulid}/complete")->assertNotFound();
        deleteJson("/api/crm-activities/{$foreign->ulid}")->assertNotFound();
    });

    it('menolak subject_type di luar daftar dengan 404', function () {
        Sanctum::actingAs(crmFullAccessUser());

        postJson('/api/crm-activities', [
            'subject_type' => 'App\\Models\\User',
            'subject_id' => 1,
            'activity_type' => CrmActivity::TYPE_CALL,
            'title' => 'Tidak valid',
        ])->assertNotFound();
    });
});

describe('Izin CRM pada rute', function () {
    it('menolak akses tanpa izin crm_lead dengan 403', function () {
        Sanctum::actingAs(createTestUserWithPermissions([]));

        getJson('/api/crm-leads')->assertForbidden();
    });

    it('menolak konversi tanpa izin crm_lead.convert', function () {
        $lead = CrmLead::factory()->create(['status' => CrmLead::STATUS_QUALIFIED]);
        Sanctum::actingAs(createTestUserWithPermissions(['crm_lead']));

        postJson("/api/crm-leads/{$lead->ulid}/convert", [])->assertForbidden();
    });
});
