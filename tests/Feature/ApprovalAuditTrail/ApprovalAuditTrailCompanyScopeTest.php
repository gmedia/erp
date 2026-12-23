<?php

use App\Domain\Branch\BranchResolverRegistry;
use App\Models\Account;
use App\Models\ApprovalAuditLog;
use App\Models\ApprovalRequest;
use App\Models\Asset;
use App\Models\AssetDepreciationRun;
use App\Models\BankReconciliation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\IntercompanyTransaction;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Models\ProductionOrder;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('approval-audit-trail');

/**
 * User agent menjadi penanda baris pada daftar dan ekspor.
 */
function aatcsLog(string $label, Model $document, ?User $actor): ApprovalAuditLog
{
    $reference = ['approvable_type' => $document->getMorphClass(), 'approvable_id' => $document->getKey()];

    return ApprovalAuditLog::factory()->create([
        ...$reference,
        'approval_request_id' => ApprovalRequest::factory()->create($reference)->id,
        'actor_user_id' => $actor?->id,
        'user_agent' => $label,
    ]);
}

function aatcsIntercompany(Company $source, Company $target): IntercompanyTransaction
{
    $currency = Currency::query()->firstOrCreate(
        ['code' => 'IDR'],
        ['name' => 'Rupiah Indonesia', 'symbol' => 'Rp', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true],
    );

    return IntercompanyTransaction::query()->create([
        'transaction_number' => 'IC-2026-' . fake()->unique()->numerify('######'),
        'source_company_id' => $source->id,
        'target_company_id' => $target->id,
        'transaction_type' => IntercompanyTransaction::TYPE_SALE,
        'transaction_date' => '2026-06-15',
        'currency_id' => $currency->id,
        'amount' => '1500000.00',
    ]);
}

/**
 * @param  class-string<Model>  $type
 */
function aatcsDocument(string $type, Company $company): Model
{
    if ($type === IntercompanyTransaction::class) {
        return aatcsIntercompany($company, Company::factory()->create());
    }

    // Rekonsiliasi bank tidak punya company_id; perusahaannya mengikuti cabang.
    if ($type === BankReconciliation::class) {
        return $type::factory()->create(['branch_id' => Branch::factory()->create(['company_id' => $company->id])->id]);
    }

    return $type::factory()->create(['company_id' => $company->id, ...match ($type) {
        // Default factory keduanya merujuk data seed yang tidak ada di tes ini.
        PettyCashTransaction::class => [
            'petty_cash_fund_id' => PettyCashFund::factory()->create(['gl_account_id' => Account::factory()->create()->id])->id,
        ],
        ProductionOrder::class => ['branch_id' => null],
        default => [],
    }]);
}

/**
 * @param  array<string, string>  $headers
 * @return array<int, string>
 */
function aatcsListed(string $query = '', array $headers = []): array
{
    return collect(getJson('/api/approval-audit-trail?per_page=100' . $query, $headers)->assertOk()->json('data'))
        ->pluck('user_agent')->sort()->values()->all();
}

/**
 * Kolom user agent pada berkas ekspor.
 *
 * @param  array<string, mixed>  $filters
 * @param  array<string, string>  $headers
 * @return array<int, string>
 */
function aatcsExported(array $filters = [], array $headers = []): array
{
    $filename = postJson('/api/approval-audit-trail/export', $filters, $headers)->assertOk()->json('filename');

    return collect(Excel::toArray(null, 'exports/' . $filename, 'public')[0])
        ->skip(1)->pluck(8)->sort()->values()->all();
}

beforeEach(function () {
    Storage::fake('public');

    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->userA = createCompanyUser($this->companyA, ['approval_audit_trail', 'approval_audit_trail.export']);
    $this->userB = createCompanyUser($this->companyB, ['approval_audit_trail', 'approval_audit_trail.export']);
});

test('baris mengikuti perusahaan dokumen walau disetujui orang dari perusahaan lain', function () {
    aatcsLog('Aset Jakarta', Asset::factory()->create(['company_id' => $this->companyA->id]), $this->userB);
    aatcsLog('Aset Surabaya', Asset::factory()->create(['company_id' => $this->companyB->id]), $this->userA);

    Sanctum::actingAs($this->userA);
    expect(aatcsListed())->toBe(['Aset Jakarta'])
        ->and(aatcsListed('&sort_by=actor_user_id'))->toBe(['Aset Jakarta'])
        ->and(aatcsListed('&search=' . urlencode($this->userB->name)))->toBe(['Aset Jakarta'])
        ->and(aatcsListed('&search=' . urlencode($this->userA->name)))->toBe([])
        ->and(aatcsExported())->toBe(['Aset Jakarta'])
        ->and(aatcsExported(['approvable_type' => 'Asset']))->toBe(['Aset Jakarta']);

    Sanctum::actingAs($this->userB);
    expect(aatcsListed())->toBe(['Aset Surabaya'])
        ->and(aatcsExported())->toBe(['Aset Surabaya']);
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    aatcsLog('Aset Jakarta', Asset::factory()->create(['company_id' => $this->companyA->id]), $this->userB);
    aatcsLog('Aset Surabaya', Asset::factory()->create(['company_id' => $this->companyB->id]), $this->userA);
    $companyB = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs(createCompanyUser($this->companyA, ['approval_audit_trail', 'approval_audit_trail.export', 'view_all_companies']));
    expect(aatcsListed())->toBe(['Aset Jakarta'])
        ->and(aatcsListed(headers: $companyB))->toBe(['Aset Surabaya'])
        ->and(aatcsExported(headers: $companyB))->toBe(['Aset Surabaya']);

    Sanctum::actingAs($this->userA);
    getJson('/api/approval-audit-trail', $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson('/api/approval-audit-trail/export', [], $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('setiap tipe dokumen persetujuan mengikuti perusahaan dokumennya', function () {
    $registered = array_keys((new ReflectionClassConstant(BranchResolverRegistry::class, 'STRATEGIES'))->getValue());
    // Run penyusutan mencakup aset semua perusahaan, jadi satu-satunya tipe tanpa perusahaan.
    $types = array_diff($registered, [AssetDepreciationRun::class]);

    foreach ($types as $type) {
        aatcsLog(class_basename($type), aatcsDocument($type, $this->companyA), $this->userB);
        aatcsLog(class_basename($type) . ' perusahaan lain', aatcsDocument($type, $this->companyB), $this->userA);
    }

    Sanctum::actingAs($this->userA);
    $expected = collect($types)->map(fn (string $type): string => class_basename($type))->sort()->values()->all();
    expect(count($types))->toBeGreaterThan(20)
        ->and(aatcsListed())->toBe($expected);
});

test('dokumen yang sudah tidak ada dan tipe tanpa perusahaan mengikuti perusahaan pelakunya', function () {
    $deletedB = PurchaseRequest::factory()->create(['company_id' => $this->companyB->id]);
    $deletedB->delete();
    $run = AssetDepreciationRun::factory()->create();

    aatcsLog('Dokumen hilang oleh Jakarta', $deletedB, $this->userA);
    aatcsLog('Dokumen hilang oleh Surabaya', $deletedB, $this->userB);
    aatcsLog('Penyusutan oleh Jakarta', $run, $this->userA);
    aatcsLog('Penyusutan oleh Surabaya', $run, $this->userB);

    Sanctum::actingAs($this->userA);
    expect(aatcsListed())->toBe(['Dokumen hilang oleh Jakarta', 'Penyusutan oleh Jakarta'])
        ->and(aatcsExported())->toBe(['Dokumen hilang oleh Jakarta', 'Penyusutan oleh Jakarta']);

    Sanctum::actingAs($this->userB);
    expect(aatcsListed())->toBe(['Dokumen hilang oleh Surabaya', 'Penyusutan oleh Surabaya']);
});

test('baris tanpa pelaku mengikuti dokumennya, atau perusahaan default bila dokumennya tidak ada', function () {
    $deletedB = PurchaseRequest::factory()->create(['company_id' => $this->companyB->id]);
    $deletedB->delete();

    aatcsLog('Sistem, dokumen Surabaya', PurchaseRequest::factory()->create(['company_id' => $this->companyB->id]), null);
    aatcsLog('Sistem, dokumen hilang', $deletedB, null);

    Sanctum::actingAs($this->userA);
    expect(aatcsListed())->toBe(['Sistem, dokumen hilang']);

    Sanctum::actingAs($this->userB);
    expect(aatcsListed())->toBe(['Sistem, dokumen Surabaya']);
});

test('aset terhapus tetap milik perusahaannya dan dokumen lama tanpa company_id milik perusahaan default', function () {
    $trashedB = Asset::factory()->create(['company_id' => $this->companyB->id]);
    $trashedB->delete();
    $legacy = PurchaseRequest::factory()->create();
    PurchaseRequest::query()->whereKey($legacy->id)->update(['company_id' => null]);

    aatcsLog('Aset terhapus Surabaya', $trashedB, $this->userA);
    aatcsLog('Permintaan lama', $legacy, $this->userB);

    Sanctum::actingAs($this->userA);
    expect(aatcsListed())->toBe(['Permintaan lama']);

    Sanctum::actingAs($this->userB);
    expect(aatcsListed())->toBe(['Aset terhapus Surabaya']);
});

test('transaksi antar perusahaan terlihat dari kedua sisinya saja', function () {
    $companyC = Company::factory()->create();
    aatcsLog('Jakarta ke Surabaya', aatcsIntercompany($this->companyA, $this->companyB), $this->userA);
    aatcsLog('Surabaya ke Medan', aatcsIntercompany($this->companyB, $companyC), $this->userA);

    Sanctum::actingAs($this->userA);
    expect(aatcsListed())->toBe(['Jakarta ke Surabaya']);

    Sanctum::actingAs($this->userB);
    expect(aatcsListed())->toBe(['Jakarta ke Surabaya', 'Surabaya ke Medan']);
});
