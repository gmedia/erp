<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\DocumentStamp;
use App\Models\EmeteraiConfig;
use App\Models\FiscalYear;
use App\Models\User;
use App\Services\Emeterai\EmeteraiStampingService;
use App\Support\ExportStorage;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;
use Tests\Traits\WebhookTestSupport;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('security-1747');

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00'));
    Storage::fake(ExportStorage::privateDiskName());
    $this->seed(CoaSeeder::class);
    WebhookTestSupport::fakeDns(['emeterai.example.test' => ['93.184.216.34']]);
    Http::preventStrayRequests();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function eblhPdf(): string
{
    return "%PDF-1.7\n% source\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
}

/**
 * @return array{company: Company, branch: Branch, customer: Customer, fiscalYear: FiscalYear}
 */
function eblhWorld(?Company $company = null): array
{
    $company ??= Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);
    $fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();

    return [
        'company' => $company,
        'branch' => $branch,
        'customer' => $customer,
        'fiscalYear' => $fiscalYear,
    ];
}

function eblhConfig(array $world): EmeteraiConfig
{
    return EmeteraiConfig::query()->create([
        'company_id' => $world['company']->id,
        'driver' => EmeteraiConfig::DRIVER_GENERIC_HTTPS,
        'endpoint_url' => 'https://emeterai.example.test/v1/stamp',
        'client_id' => 'erp-client',
        'api_key_encrypted' => 'secret-emeterai-key',
        'threshold_amount_idr' => '5000000.0000',
        'stamp_duty_amount_idr' => '10000.0000',
        'auto_post_journal' => false,
        'prepaid_account_id' => null,
        'expense_account_id' => null,
        'is_active' => true,
    ]);
}

function eblhUser(Branch $branch): User
{
    return CreatesBranchScopedUser::make($branch->id, ['emeterai'], ['emeterai.stamp']);
}

function eblhInvoice(array $world): CustomerInvoice
{
    return CustomerInvoice::factory()->sent()->create([
        'invoice_number' => 'INV-1747-' . strtoupper(uniqid()),
        'customer_id' => $world['customer']->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['fiscalYear']->id,
        'invoice_date' => '2026-06-10',
        'due_date' => '2026-06-30',
        'status' => 'sent',
        'currency' => 'IDR',
        'exchange_rate' => 1,
        'subtotal' => 1000000,
        'tax_amount' => 0,
        'discount_amount' => 0,
        'grand_total' => 1000000,
        'amount_received' => 0,
        'credit_note_amount' => 0,
        'withholding_tax_amount' => 0,
        'amount_due' => 1000000,
    ]);
}

function eblhFakeGateway(): void
{
    Http::fake([
        'emeterai.example.test/*' => fn () => Http::response([
            'status' => 'stamped',
            'serial_number' => 'EMTR-' . Str::ulid(),
            'provider_reference' => 'PERURI-' . Str::ulid(),
            'response_code' => '00',
            'stamped_pdf_base64' => base64_encode(eblhPdf()),
        ], 200),
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function eblhStamp(User $user, CustomerInvoice $invoice, array $overrides = []): TestResponse
{
    $upload = completedChunkedUpload($user, EmeteraiStampingService::PURPOSE, 'source.pdf', 'application/pdf', eblhPdf());

    return postJson('/api/emeterai/stamps', array_merge([
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoice->id,
        'upload_id' => $upload->id,
    ], $overrides));
}

test('SEC-10 idempotency key lookup rejects branch mismatch without leaking stamp existence', function () {
    $worldA = eblhWorld();
    $branchA2 = Branch::factory()->create(['company_id' => $worldA['company']->id]);
    $worldB = eblhWorld(Company::factory()->create(['is_default' => false]));
    eblhConfig($worldA);
    eblhConfig($worldB);
    eblhFakeGateway();

    $userA1 = eblhUser($worldA['branch']);
    Sanctum::actingAs($userA1, ['*']);
    $invoiceA1 = eblhInvoice($worldA);
    $ulid = eblhStamp($userA1, $invoiceA1, ['idempotency_key' => 'idem-branch-1'])
        ->assertCreated()
        ->json('data.ulid');

    $userA2 = eblhUser($branchA2);
    Sanctum::actingAs($userA2, ['*']);
    eblhStamp($userA2, $invoiceA1, ['idempotency_key' => 'idem-branch-1'])->assertNotFound();

    $userB = eblhUser($worldB['branch']);
    Sanctum::actingAs($userB, ['*']);
    eblhStamp($userB, eblhInvoice($worldB), ['idempotency_key' => 'idem-branch-1'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'emeterai.idempotency_conflict');

    expect(DocumentStamp::query()->count())->toBe(1)
        ->and(DocumentStamp::query()->where('ulid', $ulid)->exists())->toBeTrue();
    Http::assertSentCount(1);
});

test('SEC-10 locks stampable document row before duplicate check and refuses second draft stamp', function () {
    $world = eblhWorld();
    eblhConfig($world);
    eblhFakeGateway();
    $user = eblhUser($world['branch']);
    Sanctum::actingAs($user, ['*']);

    $invoice = eblhInvoice($world);
    DB::flushQueryLog();
    DB::enableQueryLog();
    eblhStamp($user, $invoice)->assertCreated();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $locked = collect($queries)->contains(function (array $entry): bool {
        $sql = strtolower((string) ($entry['query'] ?? ''));

        return str_contains($sql, 'customer_invoices') && str_contains($sql, 'for update');
    });

    expect($locked)->toBeTrue();

    $otherInvoice = eblhInvoice($world);
    DocumentStamp::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'stampable_type' => CustomerInvoice::class,
        'stampable_id' => $otherInvoice->id,
        'document_number' => $otherInvoice->invoice_number,
        'document_date' => '2026-06-10',
        'nominal_amount_idr' => '1000000.0000',
        'stamp_duty_amount_idr' => '10000.0000',
        'is_mandatory_by_threshold' => false,
        'status' => DocumentStamp::STATUS_DRAFT,
        'accounting_status' => DocumentStamp::ACCOUNTING_NOT_APPLICABLE,
        'idempotency_key' => 'draft-winner-key',
        'source_pdf_disk' => ExportStorage::privateDiskName(),
        'source_pdf_path' => 'emeterai/sources/winner.pdf',
        'source_pdf_sha256' => hash('sha256', 'winner'),
    ]);

    $upload = completedChunkedUpload($user, EmeteraiStampingService::PURPOSE, 'source.pdf', 'application/pdf', eblhPdf());
    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $otherInvoice->id,
        'upload_id' => $upload->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.document_ineligible');

    expect($upload->fresh()->used_at)->toBeNull();
    Http::assertSentCount(1);
});
