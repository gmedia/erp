<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmActivity;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\PipelineEntityState;
use App\Models\PipelineStateLog;
use App\Models\SalesQuotation;
use App\Models\User;
use Database\Seeders\CrmPipelineSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('crm');

/**
 * User lintas-cabang penuh untuk peluang (tanpa batas cabang).
 */
/**
 * @param  array<int, string>  $extraPermissions
 */
function crmOpportunityFullUser(array $extraPermissions = []): User
{
    return createTestUserWithPermissions([
        'crm_opportunity', 'crm_opportunity.create', 'crm_opportunity.edit',
        'crm_opportunity.delete', 'crm_opportunity.convert',
        'sales_quotation', 'sales_quotation.create',
        'view_all_branches',
        ...$extraPermissions,
    ]);
}

/**
 * User yang terikat satu cabang dengan izin peluang & penawaran.
 */
function crmOpportunityBranchUser(int $branchId): User
{
    return CreatesBranchScopedUser::make($branchId, [
        'crm_opportunity', 'sales_quotation',
    ], [
        'crm_opportunity.create', 'crm_opportunity.edit', 'crm_opportunity.delete',
        'crm_opportunity.convert', 'sales_quotation.create',
    ]);
}

function crmOpportunityPayload(int $branchId, array $overrides = []): array
{
    return array_merge([
        'branch_id' => $branchId,
        'title' => 'Pengadaan Server Kantor Pusat',
        'expected_amount' => '15000000.00',
        'currency' => 'IDR',
    ], $overrides);
}

/**
 * POST dengan body JSON mentah (`$rawJson` sudah berbentuk string JSON lengkap).
 * Dipakai bila nilai float seperti `2.0` harus tetap float: `postJson` memakai json_encode biasa,
 * yang menulisnya sebagai integer `2` sehingga tes tidak benar-benar menguji float.
 */
function crmPostRawJson(string $uri, string $rawJson): TestResponse
{
    return test()->call('POST', $uri, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $rawJson);
}

function crmOpportunityCategory(): CustomerCategory
{
    return CustomerCategory::query()->first() ?? CustomerCategory::query()->create(['name' => 'Korporasi']);
}

/**
 * Peluang tahap awal yang deterministik (factory memilih tahap acak).
 *
 * @param  array<string, mixed>  $overrides
 */
function crmQualificationOpportunity(array $overrides = []): CrmOpportunity
{
    return CrmOpportunity::factory()->create(array_merge([
        'stage' => CrmOpportunity::STAGE_QUALIFICATION,
        'probability' => 10,
        'status' => CrmOpportunity::STATUS_OPEN,
        'closed_at' => null,
        'lost_reason' => null,
    ], $overrides));
}

function crmOpportunityCustomer(int $branchId): Customer
{
    return Customer::factory()->create([
        'branch_id' => $branchId,
        'category_id' => crmOpportunityCategory()->id,
    ]);
}

function crmOpportunityLine(): array
{
    return [[
        'item_type' => 'non_stock',
        'description' => 'Jasa instalasi jaringan',
        'quantity' => 1,
        'unit_price' => 1000000,
    ]];
}

describe('CRUD peluang CRM', function () {
    it('membuat peluang dengan nomor OPP-YYYY-000001 dan tahap awal qualification', function () {
        $branch = Branch::factory()->create();
        Sanctum::actingAs(crmOpportunityFullUser());

        postJson('/api/crm-opportunities', crmOpportunityPayload($branch->id))
            ->assertCreated()
            ->assertJsonPath('data.opportunity_number', 'OPP-' . date('Y') . '-000001')
            ->assertJsonPath('data.stage', CrmOpportunity::STAGE_QUALIFICATION)
            ->assertJsonPath('data.status', CrmOpportunity::STATUS_OPEN)
            ->assertJsonPath('data.probability', 10)
            ->assertJsonPath('data.branch.id', $branch->id)
            ->assertJsonStructure(['data' => ['id', 'ulid', 'available_stages', 'activities_count']]);
    });

    it('melewati nomor OPP yang sudah ada tanpa tabrakan', function () {
        $branch = Branch::factory()->create();
        $year = date('Y');
        CrmOpportunity::factory()->create([
            'branch_id' => $branch->id,
            'opportunity_number' => "OPP-{$year}-000001",
        ]);
        Sanctum::actingAs(crmOpportunityFullUser());

        postJson('/api/crm-opportunities', crmOpportunityPayload($branch->id))
            ->assertCreated()
            ->assertJsonPath('data.opportunity_number', "OPP-{$year}-000002");
    });

    it('membuat peluang walau companies.id = 1 tidak ada dan company_id mengikuti cabang', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        // Konteks perusahaan aktif = perusahaan cabang (#1181): view_all_companies + X-Company-Id.
        Sanctum::actingAs(crmOpportunityFullUser(['view_all_companies']));

        postJson('/api/crm-opportunities', crmOpportunityPayload($branch->id), ['X-Company-Id' => (string) $company->id])->assertCreated();

        expect(CrmOpportunity::query()->where('branch_id', $branch->id)->value('company_id'))->toBe($company->id);
    });

    it('mengakses peluang hanya lewat ULID, bukan id numerik', function () {
        $opportunity = CrmOpportunity::factory()->create();
        Sanctum::actingAs(crmOpportunityFullUser());

        getJson("/api/crm-opportunities/{$opportunity->ulid}")
            ->assertOk()
            ->assertJsonPath('data.ulid', $opportunity->ulid)
            ->assertJsonPath('data.id', $opportunity->id);

        config(['ulid.numeric_route_fallback' => false]);

        getJson("/api/crm-opportunities/{$opportunity->id}")->assertNotFound();
    });

    it('memperbarui field yang diizinkan dan mengabaikan opportunity_number, stage, status null/kosong dengan 422', function () {
        $opportunity = CrmOpportunity::factory()->create();
        $originalNumber = $opportunity->opportunity_number;
        Sanctum::actingAs(crmOpportunityFullUser());

        putJson("/api/crm-opportunities/{$opportunity->ulid}", ['title' => 'Judul Baru'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Judul Baru');

        putJson("/api/crm-opportunities/{$opportunity->ulid}", ['opportunity_number' => 'OPP-BARU-0001'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('opportunity_number');

        putJson("/api/crm-opportunities/{$opportunity->ulid}", ['stage' => CrmOpportunity::STAGE_WON])
            ->assertStatus(422)
            ->assertJsonValidationErrors('stage');

        putJson("/api/crm-opportunities/{$opportunity->ulid}", ['opportunity_number' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors('opportunity_number');

        putJson("/api/crm-opportunities/{$opportunity->ulid}", ['status' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        expect($opportunity->fresh()->opportunity_number)->toBe($originalNumber);
    });

    it('menolak null atau kosong pada kolom NOT NULL saat update dengan 422 (bukan 500)', function () {
        $opportunity = CrmOpportunity::factory()->create();
        Sanctum::actingAs(crmOpportunityFullUser());

        foreach (['title', 'probability', 'expected_amount', 'currency'] as $field) {
            putJson("/api/crm-opportunities/{$opportunity->ulid}", [$field => null])
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        putJson("/api/crm-opportunities/{$opportunity->ulid}", ['title' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('title');
    });

    it('menolak expected_amount dengan format di luar desimal polos', function () {
        $branch = Branch::factory()->create();
        Sanctum::actingAs(crmOpportunityFullUser());

        postJson('/api/crm-opportunities', crmOpportunityPayload($branch->id, ['expected_amount' => '1.234,50']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('expected_amount');
    });

    it('menolak update peluang yang sudah tertutup dengan crm.opportunity_closed', function () {
        $opportunity = CrmOpportunity::factory()->create([
            'status' => CrmOpportunity::STATUS_WON,
            'stage' => CrmOpportunity::STAGE_WON,
            'probability' => 100,
            'closed_at' => now(),
        ]);
        Sanctum::actingAs(crmOpportunityFullUser());

        putJson("/api/crm-opportunities/{$opportunity->ulid}", ['title' => 'Tidak boleh'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.opportunity_closed');
    });

    it('menghapus peluang terbuka beserta morph activities-nya', function () {
        $opportunity = CrmOpportunity::factory()->create(['stage' => CrmOpportunity::STAGE_QUALIFICATION, 'probability' => 10]);
        CrmActivity::factory()->forOpportunity($opportunity)->create();
        Sanctum::actingAs(crmOpportunityFullUser());

        deleteJson("/api/crm-opportunities/{$opportunity->ulid}")->assertNoContent();

        expect(CrmOpportunity::query()->whereKey($opportunity->id)->exists())->toBeFalse();
        expect(CrmActivity::query()->where('subject_type', CrmOpportunity::class)->where('subject_id', $opportunity->id)->exists())->toBeFalse();
    });

    it('menolak hapus peluang yang tertutup dengan crm.opportunity_cannot_delete', function () {
        $opportunity = CrmOpportunity::factory()->create([
            'status' => CrmOpportunity::STATUS_LOST,
            'stage' => CrmOpportunity::STAGE_LOST,
            'probability' => 0,
            'closed_at' => now(),
            'lost_reason' => 'Anggaran dibekukan',
        ]);
        Sanctum::actingAs(crmOpportunityFullUser());

        deleteJson("/api/crm-opportunities/{$opportunity->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.opportunity_cannot_delete');
    });

    it('menolak hapus peluang yang sudah tertaut ke penawaran dengan crm.opportunity_cannot_delete', function () {
        $opportunity = CrmOpportunity::factory()->create(['stage' => CrmOpportunity::STAGE_QUALIFICATION, 'probability' => 10]);
        $quotation = SalesQuotation::factory()->create([
            'branch_id' => $opportunity->branch_id,
            'company_id' => $opportunity->company_id,
            'crm_opportunity_id' => $opportunity->id,
        ]);
        $opportunity->forceFill(['sales_quotation_id' => $quotation->id])->save();
        Sanctum::actingAs(crmOpportunityFullUser());

        deleteJson("/api/crm-opportunities/{$opportunity->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.opportunity_cannot_delete');
    });
});

describe('isolasi cabang & anti-bypass', function () {
    it('mengembalikan 404 untuk peluang cabang lain dan menolak payload invalid sebelum validasi', function () {
        $own = Branch::factory()->create();
        $foreign = Branch::factory()->create();
        $opportunity = CrmOpportunity::factory()->create(['branch_id' => $foreign->id]);
        Sanctum::actingAs(crmOpportunityBranchUser($own->id));

        getJson("/api/crm-opportunities/{$opportunity->ulid}")->assertNotFound();
        putJson("/api/crm-opportunities/{$opportunity->ulid}", ['title' => null])->assertNotFound();
        deleteJson("/api/crm-opportunities/{$opportunity->ulid}")->assertNotFound();
        postJson("/api/crm-opportunities/{$opportunity->ulid}/transition", ['to_stage' => 'bogus'])->assertNotFound();
        postJson("/api/crm-opportunities/{$opportunity->ulid}/convert-to-quotation", [])->assertNotFound();
    });

    it('menolak 404 bila branch_id payload milik cabang lain walau payload invalid', function () {
        $own = Branch::factory()->create();
        $foreign = Branch::factory()->create();
        Sanctum::actingAs(crmOpportunityBranchUser($own->id));

        postJson('/api/crm-opportunities', ['branch_id' => $foreign->id, 'title' => null])
            ->assertNotFound();
    });

    it('menolak branch_id yang bukan integer positif murni dengan 422', function (mixed $value) {
        $own = Branch::factory()->create();
        Sanctum::actingAs(crmOpportunityFullUser());

        postJson('/api/crm-opportunities', crmOpportunityPayload($own->id, ['branch_id' => $value]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
    })->with([
        'boolean true' => [true],
        'boolean false' => [false],
        'float 2.0' => [2.0],
        'plus sign' => ['+2'],
        'zero' => [0],
        'negative' => [-1],
        'array' => [[1]],
        'non numeric' => ['abc'],
    ]);

    it('tidak membocorkan keberadaan pelanggan lintas cabang untuk pemanggil branch-scoped', function () {
        $own = Branch::factory()->create();
        $foreign = Branch::factory()->create();
        $foreignCustomer = crmOpportunityCustomer($foreign->id);
        $missingId = $foreignCustomer->id + 999;
        Sanctum::actingAs(crmOpportunityBranchUser($own->id));

        $foreignResponse = postJson('/api/crm-opportunities', crmOpportunityPayload($own->id, ['customer_id' => $foreignCustomer->id]));
        $missingResponse = postJson('/api/crm-opportunities', crmOpportunityPayload($own->id, ['customer_id' => $missingId]));

        $foreignResponse->assertStatus(422)->assertJsonPath('error_code', 'crm.customer_not_found');
        $missingResponse->assertStatus(422)->assertJsonPath('error_code', 'crm.customer_not_found');
        expect($foreignResponse->json('message'))->toBe($missingResponse->json('message'));
    });

    it('memberi crm.customer_branch_mismatch hanya untuk pemanggil unscoped', function () {
        $own = Branch::factory()->create();
        $foreign = Branch::factory()->create();
        $foreignCustomer = crmOpportunityCustomer($foreign->id);
        Sanctum::actingAs(crmOpportunityFullUser());

        postJson('/api/crm-opportunities', crmOpportunityPayload($own->id, ['customer_id' => $foreignCustomer->id]))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.customer_branch_mismatch');
    });

    it('tidak membocorkan keberadaan prospek lintas cabang untuk pemanggil branch-scoped', function () {
        $own = Branch::factory()->create();
        $foreign = Branch::factory()->create();
        $foreignLead = CrmLead::factory()->create(['branch_id' => $foreign->id]);
        $missingId = $foreignLead->id + 999;
        Sanctum::actingAs(crmOpportunityBranchUser($own->id));

        $foreignResponse = postJson('/api/crm-opportunities', crmOpportunityPayload($own->id, ['crm_lead_id' => $foreignLead->id]));
        $missingResponse = postJson('/api/crm-opportunities', crmOpportunityPayload($own->id, ['crm_lead_id' => $missingId]));

        $foreignResponse->assertStatus(422)->assertJsonPath('error_code', 'crm.lead_not_found');
        $missingResponse->assertStatus(422)->assertJsonPath('error_code', 'crm.lead_not_found');
        expect($foreignResponse->json('message'))->toBe($missingResponse->json('message'));
    });

    it('memberi crm.lead_branch_mismatch untuk prospek cabang lain hanya bagi pemanggil unscoped', function () {
        $own = Branch::factory()->create();
        $foreign = Branch::factory()->create();
        $foreignLead = CrmLead::factory()->create(['branch_id' => $foreign->id]);
        Sanctum::actingAs(crmOpportunityFullUser());

        postJson('/api/crm-opportunities', crmOpportunityPayload($own->id, ['crm_lead_id' => $foreignLead->id]))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.lead_branch_mismatch');
    });

    it('menolak branch_id anti-bypass (true, "+2", 2.0) dengan 422 dan tidak membuat peluang di cabang asing', function (string $rawBranchId) {
        $own = Branch::factory()->create();
        $foreign = Branch::factory()->create();
        Sanctum::actingAs(crmOpportunityBranchUser($own->id));

        // Cabang asing nyata: id-nya dikirim sebagai nilai manipulasi (true/"+2"/2.0), bukan integer.
        $rawJson = '{"title":"Peluang","branch_id":' . str_replace('FOREIGN', (string) $foreign->id, $rawBranchId) . '}';

        crmPostRawJson('/api/crm-opportunities', $rawJson)
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        expect(CrmOpportunity::query()->where('branch_id', $foreign->id)->exists())->toBeFalse();
    })->with([
        'boolean true' => ['true'],
        'plus sign' => ['"+FOREIGN"'],
        'float 2.0' => ['FOREIGN.0'],
    ]);

    it('tidak menghasilkan 500 saat parameter index berupa array', function () {
        $own = Branch::factory()->create();
        CrmOpportunity::factory()->create(['branch_id' => $own->id]);
        Sanctum::actingAs(crmOpportunityBranchUser($own->id));

        getJson('/api/crm-opportunities?search[]=x&branch_id[]=1&stage[]=won&status[]=open&sort[]=x')
            ->assertOk();

        getJson('/api/crm-opportunities/summary?branch_id[]=1')
            ->assertOk();
    });

    it('membatasi summary dan index pada cabang user branch-scoped', function () {
        $own = Branch::factory()->create();
        $foreign = Branch::factory()->create();
        CrmOpportunity::factory()->create(['branch_id' => $own->id, 'title' => 'Milik sendiri']);
        CrmOpportunity::factory()->create(['branch_id' => $foreign->id, 'title' => 'Milik cabang lain']);
        Sanctum::actingAs(crmOpportunityBranchUser($own->id));

        getJson('/api/crm-opportunities')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Milik sendiri');
    });
});

describe('ringkasan per tahap', function () {
    it('selalu menampilkan enam tahap berurutan walau kosong dan total benar', function () {
        $branch = Branch::factory()->create();
        CrmOpportunity::factory()->create([
            'branch_id' => $branch->id,
            'stage' => CrmOpportunity::STAGE_QUALIFICATION,
            'status' => CrmOpportunity::STATUS_OPEN,
            'probability' => 10,
            'expected_amount' => '1000.00',
        ]);
        CrmOpportunity::factory()->create([
            'branch_id' => $branch->id,
            'stage' => CrmOpportunity::STAGE_WON,
            'status' => CrmOpportunity::STATUS_WON,
            'probability' => 100,
            'expected_amount' => '500.00',
            'closed_at' => now(),
        ]);
        Sanctum::actingAs(crmOpportunityFullUser());

        $response = getJson("/api/crm-opportunities/summary?branch_id={$branch->id}")->assertOk();

        $stages = collect($response->json('data.stages'));
        expect($stages->pluck('stage')->all())->toBe(CrmOpportunity::STAGES);
        expect($stages->firstWhere('stage', CrmOpportunity::STAGE_NEGOTIATION)['count'])->toBe(0);
        expect($stages->firstWhere('stage', CrmOpportunity::STAGE_QUALIFICATION)['weighted_expected_amount'])->toBe('100.00');
        expect($response->json('data.totals.open_count'))->toBe(1);
        expect($response->json('data.totals.open_expected_amount'))->toBe('1000.00');
        expect($response->json('data.totals.won_count'))->toBe(1);
        expect($response->json('data.totals.won_amount'))->toBe('500.00');
        expect($response->json('data.totals.lost_count'))->toBe(0);
    });
});

describe('transisi tahap', function () {
    it('menjalankan jalur penuh qualification ke won dan memperbarui probability serta closed_at', function () {
        $this->seed(CrmPipelineSeeder::class);
        $branch = Branch::factory()->create();
        Sanctum::actingAs(crmOpportunityFullUser());

        $created = postJson('/api/crm-opportunities', crmOpportunityPayload($branch->id))->assertCreated();
        $opportunity = CrmOpportunity::query()->where('ulid', $created->json('data.ulid'))->firstOrFail();

        $steps = [
            [CrmOpportunity::STAGE_NEEDS_ANALYSIS, 25],
            [CrmOpportunity::STAGE_PROPOSAL, 50],
            [CrmOpportunity::STAGE_NEGOTIATION, 75],
            [CrmOpportunity::STAGE_WON, 100],
        ];

        foreach ($steps as [$stage, $probability]) {
            postJson("/api/crm-opportunities/{$opportunity->ulid}/transition", ['to_stage' => $stage])
                ->assertOk()
                ->assertJsonPath('data.stage', $stage)
                ->assertJsonPath('data.probability', $probability);
        }

        $fresh = $opportunity->fresh();
        expect($fresh->status)->toBe(CrmOpportunity::STATUS_WON);
        expect($fresh->closed_at)->not->toBeNull();
    });

    it('menyinkronkan pipeline_entity_states dan pipeline_state_logs bila pipeline sudah di-seed', function () {
        $this->seed(CrmPipelineSeeder::class);
        Sanctum::actingAs(crmOpportunityFullUser());

        $branch = Branch::factory()->create();
        $created = postJson('/api/crm-opportunities', crmOpportunityPayload($branch->id))->assertCreated();
        $ulid = $created->json('data.ulid');
        $opportunity = CrmOpportunity::query()->where('ulid', $ulid)->firstOrFail();

        expect(PipelineEntityState::query()->where('entity_type', CrmOpportunity::class)->where('entity_id', $opportunity->id)->exists())->toBeTrue();

        postJson("/api/crm-opportunities/{$ulid}/transition", ['to_stage' => CrmOpportunity::STAGE_NEEDS_ANALYSIS])->assertOk();

        $state = PipelineEntityState::query()->where('entity_type', CrmOpportunity::class)->where('entity_id', $opportunity->id)->with('currentState')->firstOrFail();
        expect($state->currentState->code)->toBe(CrmOpportunity::STAGE_NEEDS_ANALYSIS);
        expect(PipelineStateLog::query()->where('entity_type', CrmOpportunity::class)->where('entity_id', $opportunity->id)->count())->toBeGreaterThanOrEqual(2);
    });

    it('bekerja tanpa seeder pipeline dengan memperbarui kolom stage saja', function () {
        Sanctum::actingAs(crmOpportunityFullUser());
        $opportunity = crmQualificationOpportunity();

        postJson("/api/crm-opportunities/{$opportunity->ulid}/transition", ['to_stage' => CrmOpportunity::STAGE_NEEDS_ANALYSIS])
            ->assertOk()
            ->assertJsonPath('data.stage', CrmOpportunity::STAGE_NEEDS_ANALYSIS);
    });

    it('menolak lompatan tahap yang tidak sah dengan crm.opportunity_invalid_transition', function () {
        Sanctum::actingAs(crmOpportunityFullUser());
        $opportunity = crmQualificationOpportunity();

        postJson("/api/crm-opportunities/{$opportunity->ulid}/transition", ['to_stage' => CrmOpportunity::STAGE_PROPOSAL])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.opportunity_invalid_transition');

        expect($opportunity->fresh()->stage)->toBe(CrmOpportunity::STAGE_QUALIFICATION);
    });

    it('mewajibkan lost_reason saat menandai kalah', function () {
        Sanctum::actingAs(crmOpportunityFullUser());
        $opportunity = crmQualificationOpportunity();

        postJson("/api/crm-opportunities/{$opportunity->ulid}/transition", ['to_stage' => CrmOpportunity::STAGE_LOST])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.opportunity_lost_reason_required');

        postJson("/api/crm-opportunities/{$opportunity->ulid}/transition", [
            'to_stage' => CrmOpportunity::STAGE_LOST,
            'lost_reason' => 'Pelanggan memilih vendor lain',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', CrmOpportunity::STATUS_LOST)
            ->assertJsonPath('data.lost_reason', 'Pelanggan memilih vendor lain')
            ->assertJsonPath('data.probability', 0)
            ->assertJsonPath('data.available_stages', []);
    });

    it('menerima comment sebagai alasan kalah bila lost_reason tidak diisi', function () {
        Sanctum::actingAs(crmOpportunityFullUser());
        $opportunity = crmQualificationOpportunity();

        postJson("/api/crm-opportunities/{$opportunity->ulid}/transition", [
            'to_stage' => CrmOpportunity::STAGE_LOST,
            'comment' => 'Anggaran dibatalkan',
        ])
            ->assertOk()
            ->assertJsonPath('data.lost_reason', 'Anggaran dibatalkan');
    });

    it('menolak transisi dari peluang yang sudah tertutup dengan crm.opportunity_closed', function () {
        Sanctum::actingAs(crmOpportunityFullUser());
        $opportunity = CrmOpportunity::factory()->create([
            'stage' => CrmOpportunity::STAGE_LOST,
            'status' => CrmOpportunity::STATUS_LOST,
            'probability' => 0,
            'closed_at' => now(),
            'lost_reason' => 'Tidak jadi',
        ]);

        postJson("/api/crm-opportunities/{$opportunity->ulid}/transition", ['to_stage' => CrmOpportunity::STAGE_QUALIFICATION])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.opportunity_closed');
    });
});

describe('konversi 1-click ke penawaran', function () {
    it('membuat draft penawaran tertaut dan memajukan qualification ke proposal', function () {
        $this->seed(CrmPipelineSeeder::class);
        $branch = Branch::factory()->create();
        $customer = crmOpportunityCustomer($branch->id);
        Sanctum::actingAs(crmOpportunityFullUser());

        // Lewat API agar AssignPipelineAction membuat PipelineEntityState (factory tidak melakukannya).
        $created = postJson('/api/crm-opportunities', crmOpportunityPayload($branch->id, ['customer_id' => $customer->id]))
            ->assertCreated();
        $opportunity = CrmOpportunity::query()->where('ulid', $created->json('data.ulid'))->firstOrFail();

        $response = postJson("/api/crm-opportunities/{$opportunity->ulid}/convert-to-quotation", [
            'items' => crmOpportunityLine(),
        ])->assertCreated();

        $quotation = SalesQuotation::query()->findOrFail($response->json('data.sales_quotation.id'));
        expect($quotation->crm_opportunity_id)->toBe($opportunity->id);
        expect($quotation->status)->toBe(SalesQuotation::STATUS_DRAFT);

        $fresh = $opportunity->fresh();
        expect($fresh->sales_quotation_id)->toBe($quotation->id);
        expect($fresh->stage)->toBe(CrmOpportunity::STAGE_PROPOSAL);
        expect($fresh->probability)->toBe(50);

        $state = PipelineEntityState::query()->where('entity_type', CrmOpportunity::class)->where('entity_id', $opportunity->id)->with('currentState')->first();
        expect($state?->currentState?->code)->toBe(CrmOpportunity::STAGE_PROPOSAL);
    });

    it('memajukan needs_analysis ke proposal dan mempertahankan negotiation', function () {
        $branch = Branch::factory()->create();
        $customer = crmOpportunityCustomer($branch->id);
        $needs = CrmOpportunity::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'stage' => CrmOpportunity::STAGE_NEEDS_ANALYSIS,
        ]);
        $negotiation = CrmOpportunity::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'stage' => CrmOpportunity::STAGE_NEGOTIATION,
        ]);
        Sanctum::actingAs(crmOpportunityFullUser());

        postJson("/api/crm-opportunities/{$needs->ulid}/convert-to-quotation", ['items' => crmOpportunityLine()])
            ->assertCreated();
        expect($needs->fresh()->stage)->toBe(CrmOpportunity::STAGE_PROPOSAL);

        postJson("/api/crm-opportunities/{$negotiation->ulid}/convert-to-quotation", ['items' => crmOpportunityLine()])
            ->assertCreated();
        expect($negotiation->fresh()->stage)->toBe(CrmOpportunity::STAGE_NEGOTIATION);
    });

    it('menolak konversi ganda dengan crm.opportunity_already_quoted', function () {
        $branch = Branch::factory()->create();
        $customer = crmOpportunityCustomer($branch->id);
        $opportunity = crmQualificationOpportunity(['branch_id' => $branch->id, 'customer_id' => $customer->id]);
        Sanctum::actingAs(crmOpportunityFullUser());

        postJson("/api/crm-opportunities/{$opportunity->ulid}/convert-to-quotation", ['items' => crmOpportunityLine()])
            ->assertCreated();

        postJson("/api/crm-opportunities/{$opportunity->ulid}/convert-to-quotation", ['items' => crmOpportunityLine()])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.opportunity_already_quoted');
    });

    it('menolak konversi peluang tertutup dengan crm.opportunity_closed', function () {
        $branch = Branch::factory()->create();
        $customer = crmOpportunityCustomer($branch->id);
        $opportunity = CrmOpportunity::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'stage' => CrmOpportunity::STAGE_LOST,
            'status' => CrmOpportunity::STATUS_LOST,
            'probability' => 0,
            'closed_at' => now(),
            'lost_reason' => 'Tidak jadi',
        ]);
        Sanctum::actingAs(crmOpportunityFullUser());

        postJson("/api/crm-opportunities/{$opportunity->ulid}/convert-to-quotation", ['items' => crmOpportunityLine()])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.opportunity_closed');
    });

    it('menolak konversi tanpa pelanggan dengan crm.opportunity_customer_required', function () {
        $branch = Branch::factory()->create();
        $opportunity = crmQualificationOpportunity(['branch_id' => $branch->id, 'customer_id' => null]);
        Sanctum::actingAs(crmOpportunityFullUser());

        postJson("/api/crm-opportunities/{$opportunity->ulid}/convert-to-quotation", ['items' => crmOpportunityLine()])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.opportunity_customer_required');
    });

    it('menerima customer_id di payload bila peluang belum punya pelanggan lalu menyimpannya', function () {
        $branch = Branch::factory()->create();
        $customer = crmOpportunityCustomer($branch->id);
        $opportunity = crmQualificationOpportunity(['branch_id' => $branch->id, 'customer_id' => null]);
        Sanctum::actingAs(crmOpportunityFullUser());

        postJson("/api/crm-opportunities/{$opportunity->ulid}/convert-to-quotation", [
            'customer_id' => $customer->id,
            'items' => crmOpportunityLine(),
        ])->assertCreated();

        expect($opportunity->fresh()->customer_id)->toBe($customer->id);
    });

    it('menolak customer_id lintas cabang untuk pemanggil branch-scoped dengan crm.customer_not_found', function () {
        $own = Branch::factory()->create();
        $foreign = Branch::factory()->create();
        $foreignCustomer = crmOpportunityCustomer($foreign->id);
        $opportunity = CrmOpportunity::factory()->create(['branch_id' => $own->id, 'customer_id' => null]);
        Sanctum::actingAs(crmOpportunityBranchUser($own->id));

        postJson("/api/crm-opportunities/{$opportunity->ulid}/convert-to-quotation", [
            'customer_id' => $foreignCustomer->id,
            'items' => crmOpportunityLine(),
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'crm.customer_not_found');
    });

    it('menolak konversi tanpa izin sales_quotation.create dengan 403', function () {
        $branch = Branch::factory()->create();
        $customer = crmOpportunityCustomer($branch->id);
        $opportunity = crmQualificationOpportunity(['branch_id' => $branch->id, 'customer_id' => $customer->id]);
        Sanctum::actingAs(createTestUserWithPermissions([
            'crm_opportunity', 'crm_opportunity.convert', 'view_all_branches',
        ]));

        postJson("/api/crm-opportunities/{$opportunity->ulid}/convert-to-quotation", ['items' => crmOpportunityLine()])
            ->assertForbidden();

        expect($opportunity->fresh()->sales_quotation_id)->toBeNull();
    });
});

describe('isolasi cabang transisi & konversi', function () {
    it('menolak transisi bila pengguna tidak punya izin edit peluang dengan 403', function () {
        $opportunity = crmQualificationOpportunity();
        Sanctum::actingAs(createTestUserWithPermissions(['crm_opportunity', 'view_all_branches']));

        postJson("/api/crm-opportunities/{$opportunity->ulid}/transition", ['to_stage' => CrmOpportunity::STAGE_NEEDS_ANALYSIS])
            ->assertForbidden();
    });

    it('mengizinkan user dengan crm_opportunity.edit saja menjalankan transisi bila pipeline di-seed', function () {
        $this->seed(CrmPipelineSeeder::class);
        $branch = Branch::factory()->create();
        // Pembuatan peluang butuh izin create; yang diuji tetap hanya crm_opportunity.edit untuk transisi.
        Sanctum::actingAs(crmOpportunityFullUser());
        $created = postJson('/api/crm-opportunities', crmOpportunityPayload($branch->id))->assertCreated();
        $ulid = $created->json('data.ulid');
        $opportunity = CrmOpportunity::query()->where('ulid', $ulid)->firstOrFail();

        Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['crm_opportunity'], ['crm_opportunity.edit']));

        postJson("/api/crm-opportunities/{$ulid}/transition", ['to_stage' => CrmOpportunity::STAGE_NEEDS_ANALYSIS])
            ->assertOk()
            ->assertJsonPath('data.stage', CrmOpportunity::STAGE_NEEDS_ANALYSIS);

        $state = PipelineEntityState::query()
            ->where('entity_type', CrmOpportunity::class)
            ->where('entity_id', $opportunity->id)
            ->with('currentState')
            ->firstOrFail();

        expect($state->currentState->code)->toBe(CrmOpportunity::STAGE_NEEDS_ANALYSIS);
        expect(PipelineStateLog::query()->where('entity_type', CrmOpportunity::class)->where('entity_id', $opportunity->id)->exists())->toBeTrue();
    });
});

describe('auto-advance & otorisasi konversi', function () {
    it('memajukan needs_analysis ke proposal tanpa izin crm_opportunity.edit saat convert', function () {
        $this->seed(CrmPipelineSeeder::class);
        $branch = Branch::factory()->create();
        $customer = crmOpportunityCustomer($branch->id);

        // Pembuat peluang (izin penuh) hanya untuk membuat record via API.
        Sanctum::actingAs(crmOpportunityFullUser());
        $created = postJson('/api/crm-opportunities', crmOpportunityPayload($branch->id, ['customer_id' => $customer->id]))
            ->assertCreated();
        $ulid = $created->json('data.ulid');
        $opportunity = CrmOpportunity::query()->where('ulid', $ulid)->firstOrFail();
        postJson("/api/crm-opportunities/{$ulid}/transition", ['to_stage' => CrmOpportunity::STAGE_NEEDS_ANALYSIS])->assertOk();

        // Pemanggil hanya memiliki izin convert + pembuatan penawaran, tanpa edit peluang.
        $converter = CreatesBranchScopedUser::make($branch->id, ['crm_opportunity', 'sales_quotation'], [
            'crm_opportunity.convert', 'sales_quotation.create',
        ]);
        Sanctum::actingAs($converter);

        postJson("/api/crm-opportunities/{$ulid}/convert-to-quotation", ['items' => crmOpportunityLine()])
            ->assertCreated();

        expect($opportunity->fresh()->stage)->toBe(CrmOpportunity::STAGE_PROPOSAL);

        $state = PipelineEntityState::query()
            ->where('entity_type', CrmOpportunity::class)
            ->where('entity_id', $opportunity->id)
            ->with('currentState')
            ->firstOrFail();

        expect($state->currentState->code)->toBe(CrmOpportunity::STAGE_PROPOSAL);
        expect(PipelineStateLog::query()
            ->where('entity_type', CrmOpportunity::class)
            ->where('entity_id', $opportunity->id)
            ->where('to_state_id', $state->current_state_id)
            ->exists())->toBeTrue();
    });

    it('menolak valid_until sebelum quotation_date dengan 422', function () {
        $branch = Branch::factory()->create();
        $customer = crmOpportunityCustomer($branch->id);
        $opportunity = crmQualificationOpportunity(['branch_id' => $branch->id, 'customer_id' => $customer->id]);
        Sanctum::actingAs(crmOpportunityFullUser());

        postJson("/api/crm-opportunities/{$opportunity->ulid}/convert-to-quotation", [
            'items' => crmOpportunityLine(),
            'quotation_date' => '2026-12-10',
            'valid_until' => '2026-12-09',
        ])->assertStatus(422)->assertJsonValidationErrors('valid_until');

        expect($opportunity->fresh()->sales_quotation_id)->toBeNull();
    });

    it('menolak valid_until sebelum hari ini saat quotation_date tidak dikirim', function () {
        $branch = Branch::factory()->create();
        $customer = crmOpportunityCustomer($branch->id);
        $opportunity = crmQualificationOpportunity(['branch_id' => $branch->id, 'customer_id' => $customer->id]);
        Sanctum::actingAs(crmOpportunityFullUser());

        postJson("/api/crm-opportunities/{$opportunity->ulid}/convert-to-quotation", [
            'items' => crmOpportunityLine(),
            'valid_until' => now()->subDay()->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('valid_until');
    });

    it('mengisi valid_until = quotation_date + 14 hari bila tidak dikirim', function () {
        $branch = Branch::factory()->create();
        $customer = crmOpportunityCustomer($branch->id);
        $opportunity = crmQualificationOpportunity(['branch_id' => $branch->id, 'customer_id' => $customer->id]);
        Sanctum::actingAs(crmOpportunityFullUser());

        $response = postJson("/api/crm-opportunities/{$opportunity->ulid}/convert-to-quotation", [
            'items' => crmOpportunityLine(),
            'quotation_date' => '2030-03-01',
        ])->assertCreated();

        $quotation = SalesQuotation::query()->findOrFail($response->json('data.sales_quotation.id'));
        expect($quotation->quotation_date->toDateString())->toBe('2030-03-01');
        expect($quotation->valid_until->toDateString())->toBe('2030-03-15');
    });

    it('menolak customer_id bernilai bool, float, atau berprefiks + dengan 422', function (string $rawCustomerId) {
        $branch = Branch::factory()->create();
        $opportunity = crmQualificationOpportunity(['branch_id' => $branch->id, 'customer_id' => null]);
        Sanctum::actingAs(crmOpportunityFullUser());

        $rawJson = '{"customer_id":' . $rawCustomerId . ',"items":' . json_encode(crmOpportunityLine(), JSON_THROW_ON_ERROR) . '}';

        crmPostRawJson("/api/crm-opportunities/{$opportunity->ulid}/convert-to-quotation", $rawJson)
            ->assertStatus(422)
            ->assertJsonValidationErrors('customer_id');
    })->with([
        'boolean true' => ['true'],
        'float 2.0' => ['2.0'],
        'plus sign' => ['"+2"'],
    ]);
});

describe('alasan kalah pada riwayat pipeline', function () {
    it('mengisi pipeline_state_logs.comment dengan lost_reason bila comment kosong', function () {
        $this->seed(CrmPipelineSeeder::class);
        $branch = Branch::factory()->create();
        Sanctum::actingAs(crmOpportunityFullUser());

        $created = postJson('/api/crm-opportunities', crmOpportunityPayload($branch->id))->assertCreated();
        $ulid = $created->json('data.ulid');
        $opportunity = CrmOpportunity::query()->where('ulid', $ulid)->firstOrFail();

        postJson("/api/crm-opportunities/{$ulid}/transition", [
            'to_stage' => CrmOpportunity::STAGE_LOST,
            'lost_reason' => 'Pelanggan memilih vendor lain',
        ])->assertOk();

        $log = PipelineStateLog::query()
            ->where('entity_type', CrmOpportunity::class)
            ->where('entity_id', $opportunity->id)
            ->latest('id')
            ->firstOrFail();

        expect($log->comment)->toBe('Pelanggan memilih vendor lain');
    });
});
