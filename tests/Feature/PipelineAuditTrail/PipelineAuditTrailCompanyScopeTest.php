<?php

use App\Models\Asset;
use App\Models\Company;
use App\Models\Pipeline;
use App\Models\PipelineEntityState;
use App\Models\PipelineState;
use App\Models\PipelineStateLog;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('pipeline-audit-trail');

/**
 * Komentar menjadi penanda baris pada daftar dan ekspor.
 */
function patcsLog(string $comment, Model $document, ?User $performer): PipelineStateLog
{
    $reference = ['entity_type' => $document->getMorphClass(), 'entity_id' => $document->getKey()];
    // Bukan status awal: PR dan PO baru otomatis masuk pipeline aktif yang punya status awal, lengkap dengan lognya.
    $state = PipelineState::factory()->create(['pipeline_id' => Pipeline::factory()->create()->id, 'type' => 'intermediate']);
    $entityState = PipelineEntityState::factory()->create([
        ...$reference,
        'pipeline_id' => $state->pipeline_id,
        'current_state_id' => $state->id,
    ]);

    return PipelineStateLog::query()->create([
        ...$reference,
        'pipeline_entity_state_id' => $entityState->id,
        'to_state_id' => $state->id,
        'performed_by' => $performer?->id,
        'comment' => $comment,
    ]);
}

/**
 * @param  array<string, string>  $headers
 * @return array<int, string>
 */
function patcsListed(string $query = '', array $headers = []): array
{
    return collect(getJson('/api/pipeline-audit-trail?per_page=100' . $query, $headers)->assertOk()->json('data'))
        ->pluck('comment')->sort()->values()->all();
}

/**
 * Kolom komentar pada berkas ekspor.
 *
 * @param  array<string, mixed>  $filters
 * @param  array<string, string>  $headers
 * @return array<int, string>
 */
function patcsExported(array $filters = [], array $headers = []): array
{
    $filename = postJson('/api/pipeline-audit-trail/export', $filters, $headers)->assertOk()->json('filename');

    return collect(Excel::toArray(null, 'exports/' . $filename, 'public')[0])
        ->skip(1)->pluck(8)->sort()->values()->all();
}

beforeEach(function () {
    Storage::fake('public');

    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->userA = createCompanyUser($this->companyA, ['pipeline_audit_trail']);
    $this->userB = createCompanyUser($this->companyB, ['pipeline_audit_trail']);
});

test('setiap tipe dokumen pipeline mengikuti perusahaan dokumennya walau dipindahkan orang dari perusahaan lain', function () {
    $types = array_values(config('pipelines.entity_types'));

    foreach ($types as $type) {
        patcsLog(class_basename($type) . ' Jakarta', $type::factory()->create(['company_id' => $this->companyA->id]), $this->userB);
        patcsLog(class_basename($type) . ' Surabaya', $type::factory()->create(['company_id' => $this->companyB->id]), $this->userA);
    }

    $jakarta = collect($types)->map(fn (string $type): string => class_basename($type) . ' Jakarta')->sort()->values()->all();
    $surabaya = collect($types)->map(fn (string $type): string => class_basename($type) . ' Surabaya')->sort()->values()->all();

    Sanctum::actingAs($this->userA);
    expect(patcsListed())->toBe($jakarta)
        ->and(patcsListed('&sort_by=performed_by'))->toBe($jakarta)
        ->and(patcsListed('&search=Asset'))->toBe(['Asset Jakarta'])
        ->and(patcsListed('&search=' . urlencode($this->userB->name)))->toBe($jakarta)
        ->and(patcsListed('&search=Surabaya'))->toBe([])
        ->and(patcsExported())->toBe($jakarta)
        ->and(patcsExported(['search' => 'Asset']))->toBe(['Asset Jakarta']);

    Sanctum::actingAs($this->userB);
    expect(patcsListed())->toBe($surabaya)
        ->and(patcsExported())->toBe($surabaya);
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    patcsLog('Aset Jakarta', Asset::factory()->create(['company_id' => $this->companyA->id]), $this->userB);
    patcsLog('Aset Surabaya', Asset::factory()->create(['company_id' => $this->companyB->id]), $this->userA);
    $companyB = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs(createCompanyUser($this->companyA, ['pipeline_audit_trail', 'view_all_companies']));
    expect(patcsListed())->toBe(['Aset Jakarta'])
        ->and(patcsListed(headers: $companyB))->toBe(['Aset Surabaya'])
        ->and(patcsExported(headers: $companyB))->toBe(['Aset Surabaya']);

    Sanctum::actingAs($this->userA);
    getJson('/api/pipeline-audit-trail', $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson('/api/pipeline-audit-trail/export', [], $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('dokumen yang sudah tidak ada mengikuti pelakunya, tanpa pelaku milik perusahaan default', function () {
    $deletedB = PurchaseRequest::factory()->create(['company_id' => $this->companyB->id]);
    $deletedB->delete();

    patcsLog('Dokumen hilang oleh Jakarta', $deletedB, $this->userA);
    patcsLog('Dokumen hilang oleh Surabaya', $deletedB, $this->userB);
    patcsLog('Dokumen hilang oleh sistem', $deletedB, null);
    patcsLog('Dokumen Surabaya oleh sistem', PurchaseRequest::factory()->create(['company_id' => $this->companyB->id]), null);

    Sanctum::actingAs($this->userA);
    expect(patcsListed())->toBe(['Dokumen hilang oleh Jakarta', 'Dokumen hilang oleh sistem'])
        ->and(patcsExported())->toBe(['Dokumen hilang oleh Jakarta', 'Dokumen hilang oleh sistem']);

    Sanctum::actingAs($this->userB);
    expect(patcsListed())->toBe(['Dokumen Surabaya oleh sistem', 'Dokumen hilang oleh Surabaya']);
});

test('riwayat aset terhapus tetap milik perusahaan asetnya', function () {
    $trashedB = Asset::factory()->create(['company_id' => $this->companyB->id]);
    $trashedB->delete();
    patcsLog('Aset terhapus Surabaya', $trashedB, $this->userA);

    Sanctum::actingAs($this->userA);
    expect(patcsListed())->toBe([]);

    Sanctum::actingAs($this->userB);
    expect(patcsListed())->toBe(['Aset terhapus Surabaya']);
});
