<?php

use App\Models\Account;
use App\Models\ApPayment;
use App\Models\ApPaymentAllocation;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\Supplier;
use App\Models\SupplierBill;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/*
 * Faktur dan tagihan yang dirujuk payload penerimaan, pembayaran, dan nota kredit wajib milik cabang pengguna (#2020).
 */
uses(RefreshDatabase::class)->group('branch-isolation');

dataset('dokumen perujuk', [
    'penerimaan piutang' => ['ar-receipts'],
    'pembayaran utang' => ['ap-payments'],
    'nota kredit' => ['credit-notes'],
]);

dataset('pengguna lintas cabang', ['view_all_branches', 'tanpa cabang']);

beforeEach(function () {
    $this->company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->branchA = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->fiscalYear = FiscalYear::factory()->create([
        'name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open',
    ]);
    $coaVersion = CoaVersion::factory()->create(['fiscal_year_id' => $this->fiscalYear->id, 'status' => 'active']);
    $this->account = Account::factory()->create(['coa_version_id' => $coaVersion->id, 'is_active' => true]);
    $this->customer = Customer::factory()->create();
    $this->supplier = Supplier::factory()->create();
});

/**
 * @return list<string>
 */
function prbsPermissions(string $path): array
{
    $module = ['ar-receipts' => 'ar_receipt', 'ap-payments' => 'ap_payment', 'credit-notes' => 'credit_note'][$path];

    return [$module, "{$module}.create", "{$module}.edit"];
}

function prbsActingAsBranchA(string $path): void
{
    Sanctum::actingAs(CreatesBranchScopedUser::make(test()->branchA->id, prbsPermissions($path)));
}

/**
 * Pemegang view_all_branches sengaja tetap bekerja di cabang A, seperti staf pusat pada data nyata.
 */
function prbsActingAsAllBranches(string $path, string $kind): void
{
    Sanctum::actingAs($kind === 'view_all_branches'
        ? CreatesBranchScopedUser::make(test()->branchA->id, prbsPermissions($path), ['view_all_branches'])
        : createCompanyUser(test()->company, prbsPermissions($path)));
}

/**
 * Faktur atau tagihan yang dirujuk dokumen.
 */
function prbsSource(string $path, Branch $branch): Model
{
    $attributes = [
        'branch_id' => $branch->id,
        'fiscal_year_id' => test()->fiscalYear->id,
        'currency' => 'IDR',
        'grand_total' => 1000000,
        'amount_due' => 1000000,
    ];

    return $path === 'ap-payments'
        ? SupplierBill::factory()->confirmed()->create(['supplier_id' => test()->supplier->id, ...$attributes])
        : CustomerInvoice::factory()->sent()->create([
            'customer_id' => test()->customer->id, 'amount_received' => 0, ...$attributes,
        ]);
}

/**
 * Bagian payload yang memuat rujukan, satu baris alokasi per id.
 *
 * @return array<string, mixed>
 */
function prbsReference(string $path, int|string ...$ids): array
{
    if ($path === 'credit-notes') {
        return ['customer_invoice_id' => $ids[0]];
    }

    $key = $path === 'ap-payments' ? 'supplier_bill_id' : 'customer_invoice_id';

    return ['allocations' => array_map(fn (int|string $id): array => [$key => $id, 'allocated_amount' => 100000], $ids)];
}

/**
 * @return array<string, mixed>
 */
function prbsPayload(string $path, int|string $sourceId): array
{
    $payment = [
        'payment_method' => 'bank_transfer', 'bank_account_id' => test()->account->id,
        'currency' => 'IDR', 'total_amount' => 100000,
    ];

    return [
        'branch_id' => test()->branchA->id,
        'fiscal_year_id' => test()->fiscalYear->id,
        'status' => 'draft',
        ...prbsReference($path, $sourceId),
        ...match ($path) {
            'ar-receipts' => ['customer_id' => test()->customer->id, 'receipt_date' => '2026-03-05', ...$payment],
            'ap-payments' => ['supplier_id' => test()->supplier->id, 'payment_date' => '2026-03-05', ...$payment],
            'credit-notes' => [
                'customer_id' => test()->customer->id, 'credit_note_date' => '2026-03-05', 'reason' => 'discount',
                'items' => [[
                    'account_id' => test()->account->id, 'description' => 'Potongan harga', 'quantity' => 1, 'unit_price' => 100000,
                ]],
            ],
        },
    ];
}

/**
 * Dokumen draft cabang A yang sudah merujuk $source.
 */
function prbsDocument(string $path, Model $source): Model
{
    $attributes = [
        'branch_id' => test()->branchA->id, 'fiscal_year_id' => test()->fiscalYear->id,
        'status' => 'draft', 'confirmed_by' => null, 'confirmed_at' => null,
    ];
    $payment = ['currency' => 'IDR', 'total_amount' => 100000, 'bank_account_id' => test()->account->id];

    if ($path === 'credit-notes') {
        return CreditNote::factory()->create([
            ...$attributes, 'customer_id' => test()->customer->id, 'customer_invoice_id' => $source->id,
        ]);
    }

    if ($path === 'ap-payments') {
        $document = ApPayment::factory()->create([...$attributes, ...$payment, 'supplier_id' => test()->supplier->id]);
        ApPaymentAllocation::factory()->create([
            'ap_payment_id' => $document->id, 'supplier_bill_id' => $source->id, 'allocated_amount' => 100000,
        ]);

        return $document;
    }

    $document = ArReceipt::factory()->create([...$attributes, ...$payment, 'customer_id' => test()->customer->id]);
    ArReceiptAllocation::factory()->create([
        'ar_receipt_id' => $document->id, 'customer_invoice_id' => $source->id, 'allocated_amount' => 100000,
    ]);

    return $document;
}

/**
 * Id faktur atau tagihan yang tersimpan di dokumen.
 *
 * @return list<int>
 */
function prbsStoredReferences(Model $document): array
{
    return match (true) {
        $document instanceof ArReceipt => $document->allocations()->pluck('customer_invoice_id')->all(),
        $document instanceof ApPayment => $document->allocations()->pluck('supplier_bill_id')->all(),
        default => [$document->fresh()->customer_invoice_id],
    };
}

describe('Pengguna satu cabang', function () {
    test('dokumen baru dengan rujukan cabang lain dijawab 404 sebelum validasi', function (string $path) {
        $other = prbsSource($path, $this->branchB);
        prbsActingAsBranchA($path);

        postJson("/api/{$path}", prbsPayload($path, $other->id))->assertNotFound();

        // Payload belum lengkap pun tidak sampai ke validasi, dan bentuk id yang dibaca sama oleh database tidak lolos.
        foreach ([$other->id, "0{$other->id}", "{$other->id}abc"] as $id) {
            postJson("/api/{$path}", prbsReference($path, $id))->assertNotFound();
        }

        expect([ArReceipt::query()->count(), ApPayment::query()->count(), CreditNote::query()->count()])->toBe([0, 0, 0]);
    })->with('dokumen perujuk');

    test('satu baris cabang lain cukup untuk menolak seluruh alokasi', function (string $path) {
        $own = prbsSource($path, $this->branchA);
        $other = prbsSource($path, $this->branchB);
        prbsActingAsBranchA($path);

        postJson("/api/{$path}", [...prbsPayload($path, $own->id), ...prbsReference($path, $own->id, $other->id)])->assertNotFound();
    })->with(['ar-receipts', 'ap-payments']);

    test('dokumen cabangnya tidak bisa diubah ke rujukan cabang lain', function (string $path) {
        $own = prbsSource($path, $this->branchA);
        $other = prbsSource($path, $this->branchB);
        $document = prbsDocument($path, $own);
        $before = $document->fresh()->getAttributes();
        prbsActingAsBranchA($path);

        putJson("/api/{$path}/{$document->ulid}", ['notes' => 'Diubah', ...prbsReference($path, $other->id)])->assertNotFound();

        expect($document->fresh()->getAttributes())->toBe($before)
            ->and(prbsStoredReferences($document))->toBe([$own->id]);
    })->with('dokumen perujuk');

    test('rujukan cabangnya sendiri tetap bisa disimpan dan diubah', function (string $path) {
        $first = prbsSource($path, $this->branchA);
        $second = prbsSource($path, $this->branchA);
        prbsActingAsBranchA($path);

        postJson("/api/{$path}", prbsPayload($path, $first->id))->assertCreated();

        $document = prbsDocument($path, $first);
        putJson("/api/{$path}/{$document->ulid}", prbsReference($path, $second->id))->assertOk();
        expect(prbsStoredReferences($document))->toBe([$second->id]);
    })->with('dokumen perujuk');

    test('dokumen lama yang sudah merujuk cabang lain tetap bisa diubah', function (string $path) {
        $stored = prbsSource($path, $this->branchB);
        $another = prbsSource($path, $this->branchB);
        $document = prbsDocument($path, $stored);
        prbsActingAsBranchA($path);

        putJson("/api/{$path}/{$document->ulid}", ['notes' => 'Dikirim ulang dari form', ...prbsReference($path, $stored->id)])->assertOk();
        expect($document->fresh()->notes)->toBe('Dikirim ulang dari form')
            ->and(prbsStoredReferences($document))->toBe([$stored->id]);

        putJson("/api/{$path}/{$document->ulid}", prbsReference($path, $another->id))->assertNotFound();
        expect(prbsStoredReferences($document))->toBe([$stored->id]);
    })->with('dokumen perujuk');

    test('rujukan perusahaan lain tetap 403 dan id yang tidak ada tetap 422', function (string $path) {
        $foreign = prbsSource($path, Branch::factory()->create(['company_id' => Company::factory()->create()->id]));
        prbsActingAsBranchA($path);

        postJson("/api/{$path}", prbsPayload($path, $foreign->id))
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        postJson("/api/{$path}", prbsPayload($path, 999999))->assertUnprocessable();
    })->with('dokumen perujuk');
});

test('pemegang view_all_branches dan pengguna tanpa cabang boleh merujuk semua cabang', function (string $path, string $kind) {
    $own = prbsSource($path, $this->branchA);
    $other = prbsSource($path, $this->branchB);
    prbsActingAsAllBranches($path, $kind);

    postJson("/api/{$path}", prbsPayload($path, $other->id))->assertCreated();

    $document = prbsDocument($path, $own);
    putJson("/api/{$path}/{$document->ulid}", prbsReference($path, $other->id))->assertOk();
    expect(prbsStoredReferences($document))->toBe([$other->id]);
})->with('dokumen perujuk')->with('pengguna lintas cabang');
