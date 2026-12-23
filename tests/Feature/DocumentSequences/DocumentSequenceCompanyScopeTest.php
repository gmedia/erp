<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\DocumentSequence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('document-sequences');

const DSCO_PERMISSIONS = ['document_sequence', 'document_sequence.create', 'document_sequence.edit', 'document_sequence.delete'];

function dscoDefinition(Company $company, string $prefix): DocumentSequence
{
    return DocumentSequence::query()->create([
        'company_id' => $company->id,
        'document_type' => 'purchase_quote',
        'prefix' => $prefix,
        'format_pattern' => '{PREFIX}-{YYYY}-{SEQ}',
        'period_key' => DocumentSequence::PERIOD_ALL,
        'reset_policy' => 'yearly',
        'padding' => 4,
        'last_number' => 0,
        'is_active' => true,
    ]);
}

beforeEach(function () {
    DocumentSequence::query()->delete();
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->sequenceA = dscoDefinition($this->companyA, 'PQA');
    $this->sequenceB = dscoDefinition($this->companyB, 'PQB');
});

test('daftar dan pratinjau memakai nomor dokumen perusahaan aktif', function () {
    $listed = fn (array $headers = []): array => collect(getJson('/api/document-sequences', $headers)->assertOk()->json('data'))->pluck('id')->all();
    $preview = fn (array $payload = [], array $headers = []) => postJson(
        '/api/document-sequences/preview',
        ['document_type' => 'purchase_quote', 'date' => '2026-03-01', ...$payload],
        $headers,
    );

    Sanctum::actingAs(createCompanyUser($this->companyB, DSCO_PERMISSIONS));
    expect($listed())->toBe([$this->sequenceB->id]);
    $preview()->assertOk()->assertJsonPath('number', 'PQB-2026-0001');
    $preview(['branch_id' => Branch::factory()->create(['company_id' => $this->companyA->id])->id])->assertForbidden();

    $headers = ['X-Company-Id' => (string) $this->companyB->id];
    Sanctum::actingAs(createCompanyUser($this->companyA, [...DSCO_PERMISSIONS, 'view_all_companies']));
    expect($listed())->toBe([$this->sequenceA->id])
        ->and($listed($headers))->toBe([$this->sequenceB->id]);
    $preview(headers: $headers)->assertOk()->assertJsonPath('number', 'PQB-2026-0001');
});

test('nomor dokumen perusahaan lain tidak bisa dibuka, diubah, atau dihapus', function () {
    $before = $this->sequenceB->fresh()->getAttributes();
    $path = "/api/document-sequences/{$this->sequenceB->ulid}";
    Sanctum::actingAs(createCompanyUser($this->companyA, DSCO_PERMISSIONS));

    foreach ([getJson($path), putJson($path, ['prefix' => 'X']), putJson($path, ['padding' => 99]), deleteJson($path)] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect($this->sequenceB->fresh()?->getAttributes())->toBe($before);
    putJson("/api/document-sequences/{$this->sequenceA->ulid}", ['prefix' => 'PQ'])->assertOk();
});

test('definisi baru disimpan di perusahaan aktif dan hanya bentrok dengan definisi perusahaan itu', function () {
    $payload = ['document_type' => 'purchase_quote', 'prefix' => 'PQ', 'reset_policy' => 'yearly'];
    $this->sequenceB->delete();
    Sanctum::actingAs(createCompanyUser($this->companyB, DSCO_PERMISSIONS));

    postJson('/api/document-sequences', $payload)->assertCreated()->assertJsonPath('data.company_id', $this->companyB->id);
    postJson('/api/document-sequences', $payload)->assertUnprocessable()->assertJsonValidationErrors('document_type');
    postJson('/api/document-sequences', [...$payload, 'company_id' => $this->companyA->id])->assertForbidden();

    expect($this->sequenceA->fresh()->prefix)->toBe('PQA');
});
