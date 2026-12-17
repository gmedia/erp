<?php

use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\DocumentStamp;
use App\Models\DocumentStampJournal;
use App\Models\EmeteraiConfig;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\TaxDocumentLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Emeterai\PdfStampSanitizer;
use App\Support\ExportStorage;
use Database\Seeders\CoaSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;
use Tests\Traits\WebhookTestSupport;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('emeterai');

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

function emeteraiValidPdf(string $marker = 'source'): string
{
    return "%PDF-1.7\n% {$marker}\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
}

/**
 * @return array{company: Company, branch: Branch, customer: Customer, supplier: Supplier, warehouse: Warehouse, fiscalYear: FiscalYear, coa: CoaVersion, prepaid: Account, expense: Account}
 */
function emeteraiWorld(?Company $company = null): array
{
    $company ??= Company::factory()->create([
        'name' => 'PT Meterai Nusantara',
        'is_default' => true,
    ]);
    $branch = Branch::factory()->create([
        'company_id' => $company->id,
        'name' => 'Cabang Jakarta',
    ]);
    $customer = Customer::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Pelanggan Meterai',
    ]);
    $supplier = Supplier::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Pemasok Meterai',
    ]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();
    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $account = static fn (string $code): Account => Account::query()
        ->where('coa_version_id', $coa->id)
        ->where('code', $code)
        ->firstOrFail();

    return [
        'company' => $company,
        'branch' => $branch,
        'customer' => $customer,
        'supplier' => $supplier,
        'warehouse' => $warehouse,
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'prepaid' => $account('11500'),
        'expense' => $account('52210'),
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function emeteraiConfigRecord(array $world, array $overrides = []): EmeteraiConfig
{
    return EmeteraiConfig::query()->create(array_merge([
        'company_id' => $world['company']->id,
        'driver' => EmeteraiConfig::DRIVER_GENERIC_HTTPS,
        'endpoint_url' => 'https://emeterai.example.test/v1/stamp',
        'client_id' => 'erp-client',
        'api_key_encrypted' => 'secret-emeterai-key-123',
        'threshold_amount_idr' => '5000000.0000',
        'stamp_duty_amount_idr' => '10000.0000',
        'auto_post_journal' => false,
        'prepaid_account_id' => $world['prepaid']->id,
        'expense_account_id' => $world['expense']->id,
        'is_active' => true,
    ], $overrides));
}

/**
 * @param  list<string>  $extraPermissions
 */
function emeteraiUser(Branch $branch, array $extraPermissions = []): User
{
    return CreatesBranchScopedUser::make(
        $branch->id,
        ['emeterai'],
        ['emeterai.manage', 'emeterai.stamp', 'emeterai.void', ...$extraPermissions],
    );
}

/**
 * @param  array<string, mixed>  $overrides
 */
function emeteraiInvoice(Branch $branch, Customer $customer, array $overrides = []): CustomerInvoice
{
    $fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();

    return CustomerInvoice::factory()->sent()->create(array_merge([
        'invoice_number' => 'INV-EM-' . strtoupper(uniqid()),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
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
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function emeteraiPurchaseOrder(array $world, array $overrides = []): PurchaseOrder
{
    return PurchaseOrder::factory()->create(array_merge([
        'po_number' => 'PO-EM-' . strtoupper(uniqid()),
        'supplier_id' => $world['supplier']->id,
        'warehouse_id' => $world['warehouse']->id,
        'company_id' => $world['company']->id,
        'order_date' => '2026-06-10',
        'currency' => 'IDR',
        'exchange_rate' => 1,
        'subtotal' => 1000000,
        'tax_amount' => 0,
        'discount_amount' => 0,
        'grand_total' => 1000000,
        'status' => 'confirmed',
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function emeteraiSalesOrder(array $world, array $overrides = []): SalesOrder
{
    return SalesOrder::factory()->create(array_merge([
        'order_number' => 'SO-EM-' . strtoupper(uniqid()),
        'customer_id' => $world['customer']->id,
        'branch_id' => $world['branch']->id,
        'company_id' => $world['company']->id,
        'order_date' => '2026-06-10',
        'currency' => 'IDR',
        'exchange_rate' => 1,
        'subtotal' => 1000000,
        'grand_total' => 1000000,
        'status' => SalesOrder::STATUS_CONFIRMED,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function emeteraiReceipt(array $world, array $overrides = []): ArReceipt
{
    return ArReceipt::factory()->confirmed()->create(array_merge([
        'receipt_number' => 'AR-EM-' . strtoupper(uniqid()),
        'customer_id' => $world['customer']->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['fiscalYear']->id,
        'receipt_date' => '2026-06-10',
        'payment_method' => 'bank_transfer',
        'bank_account_id' => $world['prepaid']->id,
        'currency' => 'IDR',
        'exchange_rate' => 1,
        'total_amount' => 1000000,
        'total_allocated' => 0,
        'total_unallocated' => 1000000,
        'status' => 'confirmed',
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function emeteraiFakeGateway(array $overrides = [], int $status = 200): void
{
    Http::fake([
        'emeterai.example.test/*' => function () use ($overrides, $status) {
            return Http::response(array_merge([
                'status' => 'stamped',
                'serial_number' => 'EMTR-' . Str::ulid(),
                'provider_reference' => 'PERURI-REF-' . Str::ulid(),
                'response_code' => '00',
                'stamped_pdf_base64' => base64_encode(emeteraiValidPdf('stamped')),
            ], $overrides), $status);
        },
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function emeteraiStampRequest(User $user, string $type, int $documentId, array $overrides = []): TestResponse
{
    $upload = completedChunkedUpload($user, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf());

    return postJson('/api/emeterai/stamps', array_merge([
        'stampable_type' => $type,
        'stampable_id' => $documentId,
        'upload_id' => $upload->id,
    ], $overrides));
}

test('registers emeterai source upload purpose privately and seeds permission catalog', function () {
    expect(config('uploads.purposes.emeterai_source_pdf'))->toBe([
        'folder' => 'emeterai/sources',
        'disk' => 'export_private',
        'extensions' => ['pdf'],
        'mimes' => ['application/pdf'],
        'max_kb' => 10240,
    ]);

    $parent = Permission::query()->where('name', 'emeterai')->firstOrFail();

    expect($parent->display_name)->toBe('e-Meterai Management');

    foreach (['emeterai.manage', 'emeterai.stamp', 'emeterai.void'] as $childName) {
        $child = Permission::query()->where('name', $childName)->firstOrFail();
        expect($child->parent_id)->toBe($parent->id)
            ->and($child->display_name)->not->toBeEmpty();
    }

    $this->seed(PermissionSeeder::class);

    expect(Permission::query()
        ->whereIn('name', ['emeterai', 'emeterai.manage', 'emeterai.stamp', 'emeterai.void'])
        ->count())->toBe(4);
});

test('pdf sanitizer enforces pdf structure and rejects dangerous tokens including hex escapes', function () {
    $sanitizer = new PdfStampSanitizer;
    $valid = emeteraiValidPdf();

    $sanitizer->assertSafeSourcePdf($valid);
    $sanitizer->assertSafeStampedPdf($valid);
    expect($sanitizer->decodeAndAssertSafeStampedPdf(base64_encode($valid)))->toBe($valid);

    $unsafePayloads = [
        '',
        'plain text %%EOF',
        "%PDF-1.7\nmissing eof marker\n",
        "%PDF-1.7\n/Encrypt 1 0 R\n%%EOF\n",
        "%PDF-1.7\n/JavaScript alert(1)\n%%EOF\n",
        "%PDF-1.7\n/#4A#53 alert(1)\n%%EOF\n",
        "%PDF-1.7\n/OpenAction 1 0 R\n%%EOF\n",
        "%PDF-1.7\n" . str_repeat('x', PdfStampSanitizer::MAX_SOURCE_BYTES) . "%%EOF\n",
    ];

    foreach ($unsafePayloads as $payload) {
        expect(fn () => $sanitizer->assertSafeSourcePdf($payload))
            ->toThrow(ApiErrorException::class);
    }

    try {
        $sanitizer->assertSafeSourcePdf($unsafePayloads[3]);
        $this->fail('Expected ApiErrorException for /Encrypt payload.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(422)
            ->and($exception->errorCode)->toBe('emeterai.unsafe_pdf_content');
    }

    expect(fn () => $sanitizer->decodeAndAssertSafeStampedPdf('***'))
        ->toThrow(ApiErrorException::class)
        ->and(fn () => $sanitizer->assertSafeStampedPdf('%PDF-2.0' . str_repeat('y', PdfStampSanitizer::MAX_STAMPED_BYTES) . '%%EOF'))
        ->toThrow(ApiErrorException::class);
});

test('oversized returned stamped payload is rejected before decoding', function () {
    $sanitizer = new PdfStampSanitizer;
    $oversized = str_repeat('A', PdfStampSanitizer::MAX_STAMPED_BASE64_LENGTH + 1);

    expect(fn () => $sanitizer->decodeAndAssertSafeStampedPdf($oversized))
        ->toThrow(ApiErrorException::class, __('emeterai.unsafe_pdf_content'));
});

test('uu 10 2020 threshold uses strict greater than and converts foreign currency via exchange rate', function () {
    $world = emeteraiWorld();
    emeteraiConfigRecord($world);
    emeteraiFakeGateway();
    $user = emeteraiUser($world['branch']);
    Sanctum::actingAs($user, ['*']);

    $exact = emeteraiInvoice($world['branch'], $world['customer'], [
        'grand_total' => '5000000.00',
        'subtotal' => '5000000.00',
        'amount_due' => '5000000.00',
    ]);
    emeteraiStampRequest($user, 'customer_invoice', $exact->id)
        ->assertCreated()
        ->assertJsonPath('data.nominal_amount_idr', '5000000.0000')
        ->assertJsonPath('data.is_mandatory_by_threshold', false);

    $above = emeteraiInvoice($world['branch'], $world['customer'], [
        'grand_total' => '5000000.01',
        'subtotal' => '5000000.01',
        'amount_due' => '5000000.01',
    ]);
    emeteraiStampRequest($user, 'customer_invoice', $above->id)
        ->assertCreated()
        ->assertJsonPath('data.nominal_amount_idr', '5000000.0100')
        ->assertJsonPath('data.is_mandatory_by_threshold', true);

    $usdExact = emeteraiInvoice($world['branch'], $world['customer'], [
        'currency' => 'USD',
        'exchange_rate' => '16000',
        'grand_total' => '312.50',
        'subtotal' => '312.50',
        'amount_due' => '312.50',
    ]);
    emeteraiStampRequest($user, 'App\\Models\\CustomerInvoice', $usdExact->id)
        ->assertCreated()
        ->assertJsonPath('data.nominal_amount_idr', '5000000.0000')
        ->assertJsonPath('data.is_mandatory_by_threshold', false);

    $usdAbove = emeteraiInvoice($world['branch'], $world['customer'], [
        'currency' => 'USD',
        'exchange_rate' => '16000',
        'grand_total' => '312.51',
        'subtotal' => '312.51',
        'amount_due' => '312.51',
    ]);
    emeteraiStampRequest($user, 'customer_invoice', $usdAbove->id)
        ->assertCreated()
        ->assertJsonPath('data.nominal_amount_idr', '5000160.0000')
        ->assertJsonPath('data.is_mandatory_by_threshold', true);
});

test('voluntary stamping below threshold works across invoice, purchase order, sales order, and ar receipt', function () {
    $world = emeteraiWorld();
    emeteraiConfigRecord($world);
    emeteraiFakeGateway();
    $user = emeteraiUser($world['branch']);
    Sanctum::actingAs($user, ['*']);

    $invoice = emeteraiInvoice($world['branch'], $world['customer']);
    $purchaseOrder = emeteraiPurchaseOrder($world);
    $salesOrder = emeteraiSalesOrder($world);
    $receipt = emeteraiReceipt($world, ['receipt_number' => null]);

    $cases = [
        ['customer_invoice', $invoice, $invoice->invoice_number, CustomerInvoice::class],
        ['purchase_order', $purchaseOrder, $purchaseOrder->po_number, PurchaseOrder::class],
        ['sales_order', $salesOrder, $salesOrder->order_number, SalesOrder::class],
        ['ar_receipt', $receipt, 'DOC-' . $receipt->id, ArReceipt::class],
    ];
    $privateDisk = Storage::disk(ExportStorage::privateDiskName());

    foreach ($cases as [$type, $document, $expectedNumber, $expectedClass]) {
        $response = emeteraiStampRequest($user, $type, $document->id)
            ->assertCreated()
            ->assertJsonPath('data.status', DocumentStamp::STATUS_STAMPED)
            ->assertJsonPath('data.accounting_status', DocumentStamp::ACCOUNTING_NOT_APPLICABLE)
            ->assertJsonPath('data.is_mandatory_by_threshold', false)
            ->assertJsonPath('data.document_number', $expectedNumber)
            ->assertJsonPath('data.document_date', '2026-06-10')
            ->assertJsonPath('data.branch_id', $world['branch']->id)
            ->assertJsonPath('data.stamp_duty_amount_idr', '10000.0000');

        $stamp = DocumentStamp::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

        expect($stamp->ulid)->toHaveLength(26)
            ->and($stamp->stampable_type)->toBe($expectedClass)
            ->and($stamp->stampable_id)->toBe($document->id)
            ->and($stamp->source_pdf_disk)->toBe(ExportStorage::privateDiskName())
            ->and($stamp->source_pdf_path)->toStartWith('emeterai/sources/')
            ->and($privateDisk->exists($stamp->source_pdf_path))->toBeTrue()
            ->and($stamp->stamped_pdf_path)->toBe('emeterai/stamped/' . $world['company']->id . '/' . $stamp->ulid . '.pdf')
            ->and($privateDisk->exists($stamp->stamped_pdf_path))->toBeTrue()
            ->and($stamp->stamped_pdf_sha256)->toBe(hash('sha256', emeteraiValidPdf('stamped')))
            ->and($stamp->serial_number)->toStartWith('EMTR-');
    }

    Http::assertSentCount(4);
    Http::assertSent(fn (ClientRequest $request): bool => $request->hasHeader('X-Client-Id', 'erp-client')
        && $request->hasHeader('Authorization', 'Bearer secret-emeterai-key-123')
        && $request->hasHeader('Idempotency-Key')
        && ($request->data()['document']['type'] ?? null) === 'customer_invoice');
});

test('eligible documents endpoint lists unstamped documents with threshold flag and filters', function () {
    $world = emeteraiWorld();
    emeteraiConfigRecord($world);
    emeteraiFakeGateway();
    $user = emeteraiUser($world['branch']);
    Sanctum::actingAs($user, ['*']);

    $invoice = emeteraiInvoice($world['branch'], $world['customer'], [
        'grand_total' => '5000000.01',
        'subtotal' => '5000000.01',
        'amount_due' => '5000000.01',
    ]);
    $purchaseOrder = emeteraiPurchaseOrder($world, [
        'grand_total' => '1000000.00',
        'subtotal' => '1000000.00',
    ]);
    $salesOrder = emeteraiSalesOrder($world, [
        'grand_total' => '6000000.00',
        'subtotal' => '6000000.00',
    ]);
    $receipt = emeteraiReceipt($world, [
        'total_amount' => '2000000.00',
        'total_unallocated' => '2000000.00',
    ]);

    $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id, 'name' => 'Cabang Bandung']);
    emeteraiInvoice($otherBranch, $world['customer']);

    $items = collect(getJson('/api/emeterai/eligible-documents')->assertOk()->json('data'))
        ->keyBy(fn (array $item): string => $item['stampable_type'] . ':' . $item['stampable_id']);

    $key = static fn (string $class, int $id): string => $class . ':' . $id;

    expect($items)->toHaveCount(4)
        ->and($items[$key(CustomerInvoice::class, $invoice->id)]['is_mandatory_by_threshold'])->toBeTrue()
        ->and($items[$key(CustomerInvoice::class, $invoice->id)]['nominal_amount_idr'])->toBe('5000000.0100')
        ->and($items[$key(PurchaseOrder::class, $purchaseOrder->id)]['is_mandatory_by_threshold'])->toBeFalse()
        ->and($items[$key(PurchaseOrder::class, $purchaseOrder->id)]['document_type'])->toBe('purchase_order')
        ->and($items[$key(SalesOrder::class, $salesOrder->id)]['is_mandatory_by_threshold'])->toBeTrue()
        ->and($items[$key(ArReceipt::class, $receipt->id)]['is_mandatory_by_threshold'])->toBeFalse();

    $filtered = getJson('/api/emeterai/eligible-documents?type=customer_invoice')
        ->assertOk()
        ->json('data');
    expect($filtered)->toHaveCount(1)
        ->and($filtered[0]['stampable_id'])->toBe($invoice->id);

    getJson('/api/emeterai/eligible-documents?type=unknown')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'emeterai.document_ineligible');

    emeteraiStampRequest($user, 'customer_invoice', $invoice->id)->assertCreated();

    $afterStamp = collect(getJson('/api/emeterai/eligible-documents')->assertOk()->json('data'))
        ->keyBy(fn (array $item): string => $item['stampable_type'] . ':' . $item['stampable_id']);
    expect($afterStamp)->toHaveCount(3)
        ->and($afterStamp->all())->not->toHaveKey($key(CustomerInvoice::class, $invoice->id));
});

test('auto post journal false creates no gl entries', function () {
    $world = emeteraiWorld();
    emeteraiConfigRecord($world, [
        'auto_post_journal' => false,
        'prepaid_account_id' => null,
        'expense_account_id' => null,
    ]);
    emeteraiFakeGateway();
    $user = emeteraiUser($world['branch']);
    Sanctum::actingAs($user, ['*']);

    $invoice = emeteraiInvoice($world['branch'], $world['customer']);

    emeteraiStampRequest($user, 'customer_invoice', $invoice->id)
        ->assertCreated()
        ->assertJsonPath('data.status', 'stamped')
        ->assertJsonPath('data.accounting_status', 'not_applicable')
        ->assertJsonPath('data.journals', []);

    expect(JournalEntry::query()->where('source_type', DocumentStamp::class)->count())->toBe(0)
        ->and(DocumentStampJournal::query()->count())->toBe(0)
        ->and(TaxDocumentLine::query()->count())->toBe(0);
});

test('auto post journal true posts statutory journal and void reverses it', function () {
    $world = emeteraiWorld();
    emeteraiConfigRecord($world, ['auto_post_journal' => true]);
    emeteraiFakeGateway();
    $user = emeteraiUser($world['branch']);
    Sanctum::actingAs($user, ['*']);

    $invoice = emeteraiInvoice($world['branch'], $world['customer']);

    $response = emeteraiStampRequest($user, 'customer_invoice', $invoice->id)
        ->assertCreated()
        ->assertJsonPath('data.status', 'stamped')
        ->assertJsonPath('data.accounting_status', 'posted')
        ->assertJsonPath('data.journals.0.stage', 'stamped')
        ->assertJsonPath('data.journals.0.book_code', 'STATUTORY');

    $stamp = DocumentStamp::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
    $link = DocumentStampJournal::query()->where('document_stamp_id', $stamp->id)->firstOrFail();

    expect($link->stage)->toBe('stamped')
        ->and($link->book_code)->toBe('STATUTORY')
        ->and($link->company_id)->toBe($world['company']->id);

    $journal = JournalEntry::query()->with('lines')->findOrFail($link->journal_entry_id);
    $linesByAccount = $journal->lines->keyBy('account_id');

    expect($journal->status)->toBe('posted')
        ->and($journal->journal_type)->toBe('system')
        ->and($journal->branch_id)->toBe($world['branch']->id)
        ->and($journal->company_id)->toBe($world['company']->id)
        ->and($journal->source_type)->toBe(DocumentStamp::class)
        ->and($journal->source_id)->toBe($stamp->id)
        ->and($journal->entry_date->toDateString())->toBe('2026-06-10')
        ->and($journal->isBalanced())->toBeTrue()
        ->and((string) $linesByAccount[$world['expense']->id]->debit)->toBe('10000.00')
        ->and((string) $linesByAccount[$world['expense']->id]->credit)->toBe('0.00')
        ->and((string) $linesByAccount[$world['prepaid']->id]->debit)->toBe('0.00')
        ->and((string) $linesByAccount[$world['prepaid']->id]->credit)->toBe('10000.00')
        ->and($journal->lines->every(fn ($line): bool => (int) $line->branch_id === $world['branch']->id))->toBeTrue()
        ->and(TaxDocumentLine::query()->count())->toBe(0);

    postJson("/api/emeterai/stamps/{$stamp->ulid}/void", [])
        ->assertStatus(422);

    $voided = postJson("/api/emeterai/stamps/{$stamp->ulid}/void", [
        'void_reason' => 'Dokumen salah nominal',
    ])->assertOk()
        ->assertJsonPath('data.status', 'voided')
        ->assertJsonPath('data.accounting_status', 'reversed')
        ->assertJsonPath('data.void_reason', 'Dokumen salah nominal')
        ->assertJsonCount(2, 'data.journals');

    expect($voided->json('data.voided_at'))->not->toBeNull();

    $reversalLink = DocumentStampJournal::query()
        ->where('document_stamp_id', $stamp->id)
        ->where('stage', 'void_reversal')
        ->firstOrFail();

    expect($reversalLink->book_code)->toBe('STATUTORY')
        ->and($reversalLink->journal_entry_id)->not->toBe($link->journal_entry_id);

    $reversal = JournalEntry::query()->with('lines')->findOrFail($reversalLink->journal_entry_id);
    $reversalLines = $reversal->lines->keyBy('account_id');

    expect($reversal->status)->toBe('posted')
        ->and($reversal->source_type)->toBe(DocumentStamp::class)
        ->and($reversal->source_id)->toBe($stamp->id)
        ->and((string) $reversalLines[$world['expense']->id]->debit)->toBe('0.00')
        ->and((string) $reversalLines[$world['expense']->id]->credit)->toBe('10000.00')
        ->and((string) $reversalLines[$world['prepaid']->id]->debit)->toBe('10000.00')
        ->and((string) $reversalLines[$world['prepaid']->id]->credit)->toBe('0.00');

    postJson("/api/emeterai/stamps/{$stamp->ulid}/void", [
        'void_reason' => 'Batal kedua',
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.invalid_status');
});

test('pre flight closed period and invalid accounts reject before outbound call', function () {
    $world = emeteraiWorld();
    $config = emeteraiConfigRecord($world, ['auto_post_journal' => true]);
    $user = emeteraiUser($world['branch']);
    Sanctum::actingAs($user, ['*']);
    $invoice = emeteraiInvoice($world['branch'], $world['customer']);

    $closing = PeriodClosing::query()->create([
        'company_id' => $world['company']->id,
        'fiscal_year_id' => $world['fiscalYear']->id,
        'period_month' => 6,
        'period_year' => 2026,
        'closing_type' => 'monthly',
        'status' => 'closed',
        'retained_earnings_account_id' => $world['prepaid']->id,
        'net_income' => 0,
        'closed_by' => $user->id,
        'closed_at' => now(),
        'created_by' => $user->id,
    ]);

    $upload = completedChunkedUpload($user, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf());
    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoice->id,
        'upload_id' => $upload->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.period_closed');

    Http::assertNothingSent();
    expect(DocumentStamp::query()->count())->toBe(0)
        ->and($upload->fresh()->used_at)->toBeNull();

    $closing->delete();

    $config->update(['prepaid_account_id' => null]);
    $uploadMissingAccount = completedChunkedUpload($user, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf());
    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoice->id,
        'upload_id' => $uploadMissingAccount->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.account_not_configured');

    $parentAccount = Account::query()
        ->where('coa_version_id', $world['coa']->id)
        ->where('code', '10000')
        ->firstOrFail();
    $config->update(['prepaid_account_id' => $parentAccount->id]);
    $uploadGroupAccount = completedChunkedUpload($user, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf());
    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoice->id,
        'upload_id' => $uploadGroupAccount->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.account_not_configured');

    $config->update(['prepaid_account_id' => $world['prepaid']->id]);
    $world['fiscalYear']->update(['status' => 'closed']);
    $uploadClosedFy = completedChunkedUpload($user, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf());
    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoice->id,
        'upload_id' => $uploadClosedFy->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.period_closed');

    Http::assertNothingSent();
    expect(DocumentStamp::query()->count())->toBe(0);
});

test('concurrent period close after serial number persists pending period review', function () {
    $world = emeteraiWorld();
    emeteraiConfigRecord($world, ['auto_post_journal' => true]);
    $user = emeteraiUser($world['branch']);
    Sanctum::actingAs($user, ['*']);
    $invoice = emeteraiInvoice($world['branch'], $world['customer']);

    Http::fake([
        'emeterai.example.test/*' => function () use ($world, $user) {
            PeriodClosing::query()->create([
                'company_id' => $world['company']->id,
                'fiscal_year_id' => $world['fiscalYear']->id,
                'period_month' => 6,
                'period_year' => 2026,
                'closing_type' => 'monthly',
                'status' => 'closed',
                'retained_earnings_account_id' => $world['prepaid']->id,
                'net_income' => 0,
                'closed_by' => $user->id,
                'closed_at' => now(),
                'created_by' => $user->id,
            ]);

            return Http::response([
                'status' => 'stamped',
                'serial_number' => 'EMTR-RACE-0001',
                'provider_reference' => 'PERURI-RACE-1',
                'response_code' => '00',
                'stamped_pdf_base64' => base64_encode(emeteraiValidPdf('stamped')),
            ], 200);
        },
    ]);

    emeteraiStampRequest($user, 'customer_invoice', $invoice->id)
        ->assertCreated()
        ->assertJsonPath('data.status', 'stamped')
        ->assertJsonPath('data.accounting_status', 'pending_period_review')
        ->assertJsonPath('data.serial_number', 'EMTR-RACE-0001')
        ->assertJsonPath('data.journals', []);

    $stamp = DocumentStamp::query()->where('serial_number', 'EMTR-RACE-0001')->firstOrFail();

    expect($stamp->status)->toBe('stamped')
        ->and($stamp->stamped_pdf_path)->not->toBeNull()
        ->and(DocumentStampJournal::query()->count())->toBe(0)
        ->and(JournalEntry::query()->where('source_type', DocumentStamp::class)->count())->toBe(0);

    Http::assertSentCount(1);
});

test('connector disabled and missing endpoint fail closed without consuming upload token', function () {
    $world = emeteraiWorld();
    $user = emeteraiUser($world['branch']);
    Sanctum::actingAs($user, ['*']);
    $invoice = emeteraiInvoice($world['branch'], $world['customer']);

    $upload = completedChunkedUpload($user, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf());
    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoice->id,
        'upload_id' => $upload->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.connector_disabled');

    expect($upload->fresh()->used_at)->toBeNull();

    $config = emeteraiConfigRecord($world, ['is_active' => false]);
    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoice->id,
        'upload_id' => $upload->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.connector_disabled');

    $config->update(['driver' => EmeteraiConfig::DRIVER_DISABLED, 'is_active' => true]);
    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoice->id,
        'upload_id' => $upload->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.connector_disabled');

    $config->update([
        'driver' => EmeteraiConfig::DRIVER_GENERIC_HTTPS,
        'is_active' => true,
        'endpoint_url' => null,
    ]);
    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoice->id,
        'upload_id' => $upload->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.endpoint_missing');

    putJson('/api/emeterai/config', [
        'driver' => EmeteraiConfig::DRIVER_GENERIC_HTTPS,
        'is_active' => true,
        'endpoint_url' => null,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.endpoint_missing');

    putJson('/api/emeterai/config', [
        'driver' => 'unsupported',
    ])->assertStatus(422)->assertJsonValidationErrors('driver');

    Http::assertNothingSent();
    expect(DocumentStamp::query()->count())->toBe(0);
});

test('ssrf private ip is rejected on config update and before sending, and secrets stay redacted', function () {
    $world = emeteraiWorld();
    $user = emeteraiUser($world['branch']);
    Sanctum::actingAs($user, ['*']);

    putJson('/api/emeterai/config', [
        'driver' => EmeteraiConfig::DRIVER_GENERIC_HTTPS,
        'endpoint_url' => 'http://169.254.169.254/latest/meta-data',
        'is_active' => true,
    ])->assertStatus(422)->assertJsonPath('error_code', 'webhook.url_scheme_not_allowed');

    putJson('/api/emeterai/config', [
        'driver' => EmeteraiConfig::DRIVER_GENERIC_HTTPS,
        'endpoint_url' => 'https://10.0.0.5/v1/stamp',
        'is_active' => true,
    ])->assertStatus(422)->assertJsonPath('error_code', 'webhook.url_ip_not_allowed');

    expect(EmeteraiConfig::query()->count())->toBe(0);

    $updated = putJson('/api/emeterai/config', [
        'driver' => EmeteraiConfig::DRIVER_GENERIC_HTTPS,
        'endpoint_url' => 'https://emeterai.example.test/v1/stamp',
        'client_id' => 'erp-client',
        'api_key' => 'super-secret-emeterai-key',
        'threshold_amount_idr' => '5000000',
        'stamp_duty_amount_idr' => '10000',
        'auto_post_journal' => false,
        'is_active' => true,
    ])->assertOk()
        ->assertJsonPath('data.driver', 'generic_https')
        ->assertJsonPath('data.endpoint_url', 'https://emeterai.example.test/v1/stamp')
        ->assertJsonPath('data.client_id', 'erp-client')
        ->assertJsonPath('data.has_api_key', true)
        ->assertJsonPath('data.threshold_amount_idr', '5000000.0000')
        ->assertJsonPath('data.stamp_duty_amount_idr', '10000.0000')
        ->assertJsonPath('data.is_active', true);

    expect($updated->json('data'))->not->toHaveKey('api_key_encrypted')
        ->and($updated->getContent())->not->toContain('super-secret-emeterai-key');

    getJson('/api/emeterai/config')
        ->assertOk()
        ->assertJsonPath('data.has_api_key', true)
        ->assertJsonMissingPath('data.api_key_encrypted');

    $rawKey = DB::table('emeterai_configs')->where('company_id', $world['company']->id)->value('api_key_encrypted');
    $model = EmeteraiConfig::query()->where('company_id', $world['company']->id)->firstOrFail();

    expect($rawKey)->not->toBe('super-secret-emeterai-key')
        ->and($rawKey)->not->toContain('super-secret-emeterai-key')
        ->and($model->api_key_encrypted)->toBe('super-secret-emeterai-key')
        ->and($model->toArray())->not->toHaveKey('api_key_encrypted');

    $model->update(['endpoint_url' => 'https://10.0.0.5/v1/stamp']);
    putJson('/api/emeterai/config', ['is_active' => true])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'webhook.url_ip_not_allowed');

    $invoice = emeteraiInvoice($world['branch'], $world['customer']);
    $upload = completedChunkedUpload($user, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf());
    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoice->id,
        'upload_id' => $upload->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'webhook.url_ip_not_allowed');

    Http::assertNothingSent();
    expect(DocumentStamp::query()->count())->toBe(0)
        ->and($upload->fresh()->used_at)->toBeNull();
});

test('gateway failures fail closed, persist failed audit rows, and missing stamped pdf returns 404', function () {
    $world = emeteraiWorld();
    emeteraiConfigRecord($world);
    $user = emeteraiUser($world['branch']);
    Sanctum::actingAs($user, ['*']);
    $invoice = emeteraiInvoice($world['branch'], $world['customer']);

    $step = 0;
    Http::fake([
        'emeterai.example.test/*' => function () use (&$step) {
            $step++;

            return match ($step) {
                1 => Http::response(['message' => 'gateway down'], 500),
                2 => Http::response(['status' => 'failed', 'serial_number' => ''], 200),
                3 => Http::response([
                    'status' => 'stamped',
                    'serial_number' => 'EMTR-UNSAFE-0001',
                    'stamped_pdf_base64' => base64_encode("%PDF-1.7\n/Encrypt 1 0 R\n%%EOF\n"),
                ], 200),
                default => throw new ConnectionException('connection timed out'),
            };
        },
    ]);

    emeteraiStampRequest($user, 'customer_invoice', $invoice->id)
        ->assertStatus(502)
        ->assertJsonPath('error_code', 'emeterai.gateway_error');

    $failed = DocumentStamp::query()->where('status', 'failed')->firstOrFail();
    expect($failed->response_code)->toBe('500')
        ->and($failed->error_message)->toContain('gateway down')
        ->and($failed->stamped_pdf_path)->toBeNull();

    emeteraiStampRequest($user, 'customer_invoice', $invoice->id)
        ->assertStatus(502)
        ->assertJsonPath('error_code', 'emeterai.gateway_error');

    emeteraiStampRequest($user, 'customer_invoice', $invoice->id)
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'emeterai.unsafe_pdf_content');

    emeteraiStampRequest($user, 'customer_invoice', $invoice->id)
        ->assertStatus(502)
        ->assertJsonPath('error_code', 'emeterai.gateway_error');

    $failedStamps = DocumentStamp::query()->where('status', 'failed')->orderBy('id')->get();
    expect($failedStamps)->toHaveCount(4)
        ->and($failedStamps[2]->stamped_pdf_path)->toBeNull()
        ->and($failedStamps[3]->response_code)->toBe('transport_error')
        ->and($failedStamps[3]->error_message)->toContain('connection timed out');

    getJson("/api/emeterai/stamps/{$failedStamps[0]->ulid}/pdf")
        ->assertNotFound()
        ->assertJsonPath('error_code', 'emeterai.stamped_pdf_missing');
});

test('company and branch isolation, ulid binding, pdf download headers, and index filters', function () {
    $worldA = emeteraiWorld();
    $worldB = emeteraiWorld(Company::factory()->create([
        'name' => 'PT Mitra Meterai',
        'is_default' => false,
    ]));
    emeteraiConfigRecord($worldA);
    emeteraiConfigRecord($worldB, ['endpoint_url' => 'https://emeterai.example.test/v1/stamp-b']);
    emeteraiFakeGateway();

    $userA = emeteraiUser($worldA['branch']);
    $userB = emeteraiUser($worldB['branch']);
    Sanctum::actingAs($userA, ['*']);

    $invoiceA = emeteraiInvoice($worldA['branch'], $worldA['customer']);
    $ulidA = emeteraiStampRequest($userA, 'customer_invoice', $invoiceA->id)
        ->assertCreated()
        ->json('data.ulid');
    $stampA = DocumentStamp::query()->where('ulid', $ulidA)->firstOrFail();

    getJson("/api/emeterai/stamps/{$ulidA}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $ulidA);

    getJson("/api/emeterai/stamps/{$stampA->id}")->assertNotFound();
    getJson('/api/emeterai/stamps/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();

    $download = get("/api/emeterai/stamps/{$ulidA}/pdf")
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Type', 'application/pdf');

    expect($download->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($download->headers->get('Content-Disposition'))->toContain('-stamped.pdf')
        ->and($download->streamedContent())->toBe(emeteraiValidPdf('stamped'));

    expect(getJson('/api/emeterai/stamps?status=stamped')->assertOk()->json('data'))->toHaveCount(1)
        ->and(getJson('/api/emeterai/stamps?stampable_type=CustomerInvoice')->assertOk()->json('data'))->toHaveCount(1)
        ->and(getJson('/api/emeterai/stamps?status=voided')->assertOk()->json('data'))->toHaveCount(0);

    Storage::disk($stampA->stamped_pdf_disk)->delete($stampA->stamped_pdf_path);
    getJson("/api/emeterai/stamps/{$ulidA}/pdf")
        ->assertNotFound()
        ->assertJsonPath('error_code', 'emeterai.stamped_pdf_missing');

    Sanctum::actingAs($userB, ['*']);
    getJson('/api/emeterai/config')
        ->assertOk()
        ->assertJsonPath('data.company_id', $worldB['company']->id)
        ->assertJsonPath('data.endpoint_url', 'https://emeterai.example.test/v1/stamp-b');
    getJson('/api/emeterai/stamps')->assertOk()->assertJsonCount(0, 'data');
    getJson("/api/emeterai/stamps/{$ulidA}")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson("/api/emeterai/stamps/{$ulidA}/void", ['void_reason' => 'Lintas perusahaan'])
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    getJson("/api/emeterai/stamps/{$ulidA}/pdf")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $uploadB = completedChunkedUpload($userB, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf());
    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoiceA->id,
        'upload_id' => $uploadB->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.document_ineligible');

    Http::assertSentCount(1);

    $branchA2 = Branch::factory()->create(['company_id' => $worldA['company']->id, 'name' => 'Cabang Bandung']);
    $userA2 = emeteraiUser($branchA2);
    Sanctum::actingAs($userA2, ['*']);

    getJson('/api/emeterai/stamps')->assertOk()->assertJsonCount(0, 'data');
    getJson("/api/emeterai/stamps/{$ulidA}")->assertNotFound();
    postJson("/api/emeterai/stamps/{$ulidA}/void", ['void_reason' => 'Cabang lain'])->assertNotFound();
    getJson("/api/emeterai/stamps/{$ulidA}/pdf")->assertNotFound();

    $uploadA2 = completedChunkedUpload($userA2, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf());
    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoiceA->id,
        'upload_id' => $uploadA2->id,
    ])->assertNotFound();

    $admin = CreatesBranchScopedUser::make($worldA['branch']->id, ['emeterai'], ['emeterai.stamp', 'view_all_branches']);
    Sanctum::actingAs($admin, ['*']);
    $uploadAdmin = completedChunkedUpload($admin, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf());
    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoiceA->id,
        'upload_id' => $uploadAdmin->id,
        'branch_id' => $branchA2->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.document_ineligible');

    Http::assertSentCount(1);
});

test('permission middleware enforces read, manage, stamp, and void scopes', function () {
    $world = emeteraiWorld();
    emeteraiConfigRecord($world);
    emeteraiFakeGateway();

    $noPermission = createTestUserWithPermissions([]);
    Sanctum::actingAs($noPermission, ['*']);
    getJson('/api/emeterai/config')->assertStatus(403)->assertJsonPath('error_code', 'permission.denied');

    $readOnly = CreatesBranchScopedUser::make($world['branch']->id, ['emeterai']);
    Sanctum::actingAs($readOnly, ['*']);
    getJson('/api/emeterai/config')->assertOk();
    getJson('/api/emeterai/stamps')->assertOk();
    putJson('/api/emeterai/config', ['is_active' => false])->assertStatus(403)->assertJsonPath('error_code', 'permission.denied');

    $manageOnly = CreatesBranchScopedUser::make($world['branch']->id, ['emeterai', 'emeterai.manage']);
    Sanctum::actingAs($manageOnly, ['*']);
    putJson('/api/emeterai/config', ['threshold_amount_idr' => '6000000'])
        ->assertOk()
        ->assertJsonPath('data.threshold_amount_idr', '6000000.0000');

    $stampOnly = CreatesBranchScopedUser::make($world['branch']->id, ['emeterai', 'emeterai.stamp']);
    Sanctum::actingAs($stampOnly, ['*']);
    $invoice = emeteraiInvoice($world['branch'], $world['customer']);
    $ulid = emeteraiStampRequest($stampOnly, 'customer_invoice', $invoice->id)
        ->assertCreated()
        ->json('data.ulid');

    $voidOnly = CreatesBranchScopedUser::make($world['branch']->id, ['emeterai', 'emeterai.void']);
    Sanctum::actingAs($voidOnly, ['*']);
    postJson("/api/emeterai/stamps/{$ulid}/void", ['void_reason' => 'Pembatalan izin void'])
        ->assertOk()
        ->assertJsonPath('data.status', 'voided');
});

test('void without posted journal keeps accounting status not applicable', function () {
    $world = emeteraiWorld();
    emeteraiConfigRecord($world, ['auto_post_journal' => false]);
    emeteraiFakeGateway();
    $user = emeteraiUser($world['branch']);
    Sanctum::actingAs($user, ['*']);
    $invoice = emeteraiInvoice($world['branch'], $world['customer']);

    $ulid = emeteraiStampRequest($user, 'customer_invoice', $invoice->id)
        ->assertCreated()
        ->json('data.ulid');

    postJson("/api/emeterai/stamps/{$ulid}/void", ['void_reason' => 'Tidak jadi dipakai'])
        ->assertOk()
        ->assertJsonPath('data.status', 'voided')
        ->assertJsonPath('data.accounting_status', 'not_applicable')
        ->assertJsonPath('data.journals', []);

    expect(DocumentStampJournal::query()->count())->toBe(0);
});

test('idempotency key returns existing stamp and rejects cross-company conflicts', function () {
    $world = emeteraiWorld();
    emeteraiConfigRecord($world);
    emeteraiFakeGateway();
    $user = emeteraiUser($world['branch']);
    Sanctum::actingAs($user, ['*']);
    $invoice = emeteraiInvoice($world['branch'], $world['customer']);

    $firstUpload = completedChunkedUpload($user, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf());
    $first = postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoice->id,
        'upload_id' => $firstUpload->id,
        'idempotency_key' => 'idem-key-001',
    ])->assertCreated();

    $secondUpload = completedChunkedUpload($user, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf());
    $second = postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoice->id,
        'upload_id' => $secondUpload->id,
        'idempotency_key' => 'idem-key-001',
    ])->assertCreated();

    expect($second->json('data.ulid'))->toBe($first->json('data.ulid'))
        ->and(DocumentStamp::query()->count())->toBe(1)
        ->and($secondUpload->fresh()->used_at)->toBeNull();

    $worldB = emeteraiWorld(Company::factory()->create([
        'name' => 'PT Lintas Meterai',
        'is_default' => false,
    ]));
    emeteraiConfigRecord($worldB);
    $userB = emeteraiUser($worldB['branch']);
    Sanctum::actingAs($userB, ['*']);
    $invoiceB = emeteraiInvoice($worldB['branch'], $worldB['customer']);
    $uploadB = completedChunkedUpload($userB, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf());

    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => $invoiceB->id,
        'upload_id' => $uploadB->id,
        'idempotency_key' => 'idem-key-001',
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.idempotency_conflict');

    Http::assertSentCount(1);

    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'unknown_type',
        'stampable_id' => $invoiceB->id,
        'upload_id' => completedChunkedUpload($userB, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf())->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.document_ineligible');

    postJson('/api/emeterai/stamps', [
        'stampable_type' => 'customer_invoice',
        'stampable_id' => 999999,
        'upload_id' => completedChunkedUpload($userB, 'emeterai_source_pdf', 'source.pdf', 'application/pdf', emeteraiValidPdf())->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'emeterai.document_ineligible');
});
