<?php

use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Department;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('branch-isolation');

// Enam daftar yang cabangnya berasal dari kolom `branch_id` (#1941).
dataset('dokumen', [
    'faktur pelanggan' => ['customer-invoices', 'customer_invoice', CustomerInvoice::class],
    'nota kredit' => ['credit-notes', 'credit_note', CreditNote::class],
    'tagihan pemasok' => ['supplier-bills', 'supplier_bill', SupplierBill::class],
    'permintaan pembelian' => ['purchase-requests', 'purchase_request', PurchaseRequest::class],
    'jurnal' => ['journal-entries', 'journal_entry', JournalEntry::class],
    'rekonsiliasi bank' => ['bank-reconciliations', 'bank_reconciliation', BankReconciliation::class],
]);

// Hanya dua tabel ini yang mengizinkan `branch_id` kosong.
dataset('dokumen tanpa cabang', [
    'jurnal' => ['journal-entries', 'journal_entry', JournalEntry::class],
    'rekonsiliasi bank' => ['bank-reconciliations', 'bank_reconciliation', BankReconciliation::class],
]);

dataset('pengguna semua cabang', ['view_all_branches', 'tanpa cabang']);

beforeEach(function () {
    $this->company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->branchA = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->fiscalYear = FiscalYear::factory()->create([
        'name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open',
    ]);
    $this->coaVersion = CoaVersion::factory()->create(['fiscal_year_id' => $this->fiscalYear->id, 'status' => 'active']);
});

/**
 * @return list<string>
 */
function dlbsPermissions(string $module): array
{
    return [$module, "{$module}.create", "{$module}.edit", "{$module}.delete"];
}

/**
 * Pemegang view_all_branches sengaja tetap bekerja di cabang A, seperti staf pusat pada data nyata.
 */
function dlbsActingAsAllBranches(string $kind, string $module): void
{
    Sanctum::actingAs($kind === 'view_all_branches'
        ? CreatesBranchScopedUser::make(test()->branchA->id, dlbsPermissions($module), ['view_all_branches'])
        : createCompanyUser(test()->company, dlbsPermissions($module)));
}

function dlbsActingAsBranch(Branch $branch, string $module): User
{
    $user = CreatesBranchScopedUser::make($branch->id, dlbsPermissions($module));
    Sanctum::actingAs($user);

    return $user;
}

/**
 * @param  class-string<Model>  $model
 */
function dlbsDocument(string $model, ?Branch $branch, array $attributes = []): Model
{
    return $model::factory()->create([
        'branch_id' => $branch?->id,
        ...($model === PurchaseRequest::class ? [] : ['fiscal_year_id' => test()->fiscalYear->id]),
        'status' => $model === BankReconciliation::class ? 'in_progress' : 'draft',
        ...($model === JournalEntry::class ? ['entry_date' => '2026-03-05'] : []),
        ...$attributes,
    ]);
}

function dlbsAccountId(): int
{
    return Account::factory()->create(['coa_version_id' => test()->coaVersion->id, 'is_active' => true])->id;
}

/**
 * @return list<array<string, mixed>>
 */
function dlbsJournalLines(): array
{
    return [
        ['account_id' => dlbsAccountId(), 'debit' => 1500000, 'credit' => 0],
        ['account_id' => dlbsAccountId(), 'debit' => 0, 'credit' => 1500000],
    ];
}

/**
 * @return array<string, mixed>
 */
function dlbsPayload(string $path, Branch $branch): array
{
    $fiscalYearId = test()->fiscalYear->id;
    $item = fn (): array => [
        'account_id' => dlbsAccountId(),
        'description' => 'Jasa pengiriman',
        'quantity' => 1,
        'unit_price' => 250000,
    ];

    return ['branch_id' => $branch->id, ...match ($path) {
        'customer-invoices' => [
            'customer_id' => Customer::factory()->create()->id, 'fiscal_year_id' => $fiscalYearId,
            'invoice_date' => '2026-03-05', 'due_date' => '2026-04-05', 'currency' => 'IDR', 'status' => 'draft',
            'items' => [$item()],
        ],
        'credit-notes' => [
            'customer_id' => Customer::factory()->create()->id, 'fiscal_year_id' => $fiscalYearId,
            'credit_note_date' => '2026-03-05', 'reason' => 'return', 'status' => 'draft', 'items' => [$item()],
        ],
        'supplier-bills' => [
            'supplier_id' => Supplier::factory()->create()->id, 'fiscal_year_id' => $fiscalYearId,
            'bill_date' => '2026-03-05', 'due_date' => '2026-04-05', 'currency' => 'IDR', 'status' => 'draft',
            'items' => [$item()],
        ],
        'purchase-requests' => [
            'department_id' => Department::factory()->create()->id, 'request_date' => '2026-03-05',
            'required_date' => '2026-03-20', 'priority' => 'normal', 'status' => 'draft',
            'items' => [[
                'product_id' => Product::factory()->create()->id, 'unit_id' => Unit::factory()->create()->id,
                'quantity' => 2, 'estimated_unit_price' => 125000,
            ]],
        ],
        'journal-entries' => [
            'entry_date' => '2026-03-05', 'description' => 'Penyesuaian sewa kantor', 'lines' => dlbsJournalLines(),
        ],
        'bank-reconciliations' => [
            'account_id' => dlbsAccountId(), 'fiscal_year_id' => $fiscalYearId,
            'reconciliation_date' => '2026-03-31', 'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'statement_balance' => 1000000, 'book_balance' => 1000000,
        ],
    }];
}

/**
 * @return list<int>
 */
function dlbsListedIds(string $path, string $query = ''): array
{
    return collect(getJson("/api/{$path}?per_page=100{$query}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
}

/**
 * @return list<int>
 */
function dlbsExportedIds(string $path, array $filters = []): array
{
    Excel::fake();
    $filename = postJson("/api/{$path}/export", $filters)->assertOk()->json('filename');
    $ids = [];
    Excel::assertStored("exports/{$filename}", 'public', function (object $export) use (&$ids): bool {
        $ids = $export->query()->pluck('id')->sort()->values()->all();

        return true;
    });

    return $ids;
}

describe('Pengguna satu cabang', function () {
    test('daftar dan ekspor hanya memuat cabangnya, walau meminta cabang lain', function (string $path, string $module, string $model) {
        $own = dlbsDocument($model, $this->branchA);
        dlbsDocument($model, $this->branchB);
        dlbsActingAsBranch($this->branchA, $module);

        expect(dlbsListedIds($path))->toBe([$own->id])
            ->and(dlbsListedIds($path, "&branch_id={$this->branchB->id}"))->toBe([$own->id])
            ->and(dlbsExportedIds($path))->toBe([$own->id])
            ->and(dlbsExportedIds($path, ['branch_id' => $this->branchB->id]))->toBe([$own->id]);
    })->with('dokumen');

    test('dokumen cabang lain dijawab 404 saat dibuka, diubah, dan dihapus', function (string $path, string $module, string $model) {
        $other = dlbsDocument($model, $this->branchB);
        $before = $other->fresh()->getAttributes();
        dlbsActingAsBranch($this->branchA, $module);
        $url = "/api/{$path}/{$other->getRouteKey()}";

        getJson($url)->assertNotFound();
        putJson($url, dlbsPayload($path, $this->branchA))->assertNotFound();
        deleteJson($url)->assertNotFound();

        expect($other->fresh()?->getAttributes())->toBe($before);
    })->with('dokumen');

    test('dokumen cabangnya bisa dibuka, diubah tanpa pindah cabang, dan dihapus', function (string $path, string $module, string $model) {
        $own = dlbsDocument($model, $this->branchA);
        dlbsActingAsBranch($this->branchA, $module);
        $url = "/api/{$path}/{$own->getRouteKey()}";

        getJson($url)->assertOk()->assertJsonPath('data.id', $own->id);
        putJson($url, dlbsPayload($path, $this->branchB))->assertOk();
        expect($own->fresh()->branch_id)->toBe($this->branchA->id);

        deleteJson($url)->assertNoContent();
        expect($model::query()->whereKey($own->id)->exists())->toBeFalse();
    })->with('dokumen');

    test('dokumen baru selalu masuk ke cabangnya dan langsung bisa dibuka', function (string $path, string $module, string $model) {
        dlbsActingAsBranch($this->branchA, $module);

        $ulid = postJson("/api/{$path}", dlbsPayload($path, $this->branchB))->assertCreated()->json('data.ulid');

        expect($model::query()->where('ulid', $ulid)->firstOrFail()->branch_id)->toBe($this->branchA->id);
        getJson("/api/{$path}/{$ulid}")->assertOk();
    })->with('dokumen');

    test('dokumen tanpa cabang tidak terlihat', function (string $path, string $module, string $model) {
        $companyWide = dlbsDocument($model, null);
        dlbsActingAsBranch($this->branchA, $module);

        expect(dlbsListedIds($path))->toBe([])
            ->and(dlbsExportedIds($path))->toBe([]);
        getJson("/api/{$path}/{$companyWide->getRouteKey()}")->assertNotFound();
        deleteJson("/api/{$path}/{$companyWide->getRouteKey()}")->assertNotFound();
        expect($companyWide->fresh())->not->toBeNull();
    })->with('dokumen tanpa cabang');
});

describe('Pemegang view_all_branches dan pengguna tanpa cabang', function () {
    test('daftar dan ekspor memuat semua cabang dan bisa disaring per cabang', function (string $path, string $module, string $model, string $kind) {
        $a = dlbsDocument($model, $this->branchA);
        $b = dlbsDocument($model, $this->branchB);
        dlbsActingAsAllBranches($kind, $module);

        expect(dlbsListedIds($path))->toBe([$a->id, $b->id])
            ->and(dlbsListedIds($path, "&branch_id={$this->branchB->id}"))->toBe([$b->id])
            ->and(dlbsExportedIds($path))->toBe([$a->id, $b->id])
            ->and(dlbsExportedIds($path, ['branch_id' => $this->branchB->id]))->toBe([$b->id]);
    })->with('dokumen')->with('pengguna semua cabang');

    test('dokumen cabang lain bisa dibuka, diubah, dan dihapus', function (string $path, string $module, string $model, string $kind) {
        $other = dlbsDocument($model, $this->branchB);
        dlbsActingAsAllBranches($kind, $module);
        $url = "/api/{$path}/{$other->getRouteKey()}";

        getJson($url)->assertOk()->assertJsonPath('data.id', $other->id);
        putJson($url, dlbsPayload($path, $this->branchB))->assertOk();
        expect($other->fresh()->branch_id)->toBe($this->branchB->id);
        deleteJson($url)->assertNoContent();
    })->with('dokumen')->with('pengguna semua cabang');

    test('dokumen baru memakai cabang yang dipilih', function (string $path, string $module, string $model, string $kind) {
        dlbsActingAsAllBranches($kind, $module);

        $ulid = postJson("/api/{$path}", dlbsPayload($path, $this->branchB))->assertCreated()->json('data.ulid');

        // Form rekonsiliasi bank tidak punya pilihan cabang, jadi rekonsiliasi pusat berlaku untuk seluruh perusahaan.
        $expected = $model === BankReconciliation::class ? null : $this->branchB->id;
        expect($model::query()->where('ulid', $ulid)->firstOrFail()->branch_id)->toBe($expected);
    })->with('dokumen')->with('pengguna semua cabang');

    test('dokumen tanpa cabang tetap terlihat', function (string $path, string $module, string $model, string $kind) {
        $companyWide = dlbsDocument($model, null);
        dlbsActingAsAllBranches($kind, $module);

        expect(dlbsListedIds($path))->toBe([$companyWide->id])
            ->and(dlbsExportedIds($path))->toBe([$companyWide->id]);
        getJson("/api/{$path}/{$companyWide->getRouteKey()}")->assertOk();
    })->with('dokumen tanpa cabang')->with('pengguna semua cabang');
});

describe('Aksi lain yang menerima id dokumen', function () {
    test('nota kredit cabang lain tidak bisa diterapkan', function () {
        $invoice = dlbsDocument(CustomerInvoice::class, $this->branchB, ['status' => 'sent', 'credit_note_amount' => 0]);
        $note = dlbsDocument(CreditNote::class, $this->branchB, [
            'status' => 'confirmed', 'customer_id' => $invoice->customer_id, 'customer_invoice_id' => $invoice->id,
        ]);
        $ownNote = dlbsDocument(CreditNote::class, $this->branchA, ['status' => 'draft']);
        dlbsActingAsBranch($this->branchA, 'credit_note');

        postJson("/api/credit-notes/{$note->ulid}/apply")->assertNotFound();
        expect($note->fresh()->status)->toBe('confirmed')
            ->and((float) $invoice->fresh()->credit_note_amount)->toBe(0.0);

        // Nota cabangnya sendiri melewati pemeriksaan cabang dan ditolak aturan status biasa.
        postJson("/api/credit-notes/{$ownNote->ulid}/apply")
            ->assertUnprocessable()->assertJsonPath('message', 'Only confirmed credit notes can be applied.');

        foreach (['view_all_branches', 'tanpa cabang'] as $kind) {
            dlbsActingAsAllBranches($kind, 'credit_note');
            postJson("/api/credit-notes/{$ownNote->ulid}/apply")->assertUnprocessable();
        }
    });

    test('jurnal cabang lain tidak masuk daftar posting dan tidak ikut diposting', function () {
        $journals = collect([$this->branchA, $this->branchB, null])->map(function (?Branch $branch): JournalEntry {
            $journal = dlbsDocument(JournalEntry::class, $branch);
            foreach (dlbsJournalLines() as $line) {
                JournalEntryLine::query()->create([...$line, 'journal_entry_id' => $journal->id]);
            }

            return $journal;
        });
        [$own, $other, $companyWide] = $journals->all();
        dlbsActingAsBranch($this->branchA, 'posting_journal');

        expect(dlbsListedIds('posting-journals'))->toBe([$own->id])
            ->and(dlbsListedIds('posting-journals', "&branch_id={$this->branchB->id}"))->toBe([$own->id]);
        postJson('/api/posting-journals/post', ['ids' => $journals->pluck('id')->all()])
            ->assertOk()->assertJsonPath('success_count', 1)->assertJsonPath('failures', []);
        expect($own->fresh()->status)->toBe('posted')
            ->and($other->fresh()->status)->toBe('draft')
            ->and($companyWide->fresh()->status)->toBe('draft');

        dlbsActingAsAllBranches('view_all_branches', 'posting_journal');
        expect(dlbsListedIds('posting-journals'))->toBe([$other->id, $companyWide->id]);
        postJson('/api/posting-journals/post', ['ids' => [$other->id, $companyWide->id]])
            ->assertOk()->assertJsonPath('success_count', 2);
    });

    test('semua aksi rekonsiliasi cabang lain dijawab 404 sebelum validasi', function (string $method, string $suffix) {
        $reconciliation = dlbsDocument(BankReconciliation::class, $this->branchB);
        $item = BankReconciliationItem::factory()->create(['bank_reconciliation_id' => $reconciliation->id]);
        $before = [$reconciliation->fresh()->getAttributes(), $item->fresh()->getAttributes()];
        dlbsActingAsBranch($this->branchA, 'bank_reconciliation');

        $suffix = str_replace('{item}', (string) $item->id, $suffix);
        $this->json($method, "/api/bank-reconciliations/{$reconciliation->ulid}/{$suffix}")->assertNotFound();

        expect([$reconciliation->fresh()->getAttributes(), $item->fresh()?->getAttributes()])->toBe($before);
    })->with([
        ['GET', 'unmatched-journal-lines'],
        ['GET', 'statement-lines'],
        ['POST', 'import-statement'],
        ['POST', 'statement-imports'],
        ['POST', 'complete'],
        ['POST', 'auto-match'],
        ['POST', 'items'],
        ['DELETE', 'items/{item}'],
        ['PUT', 'items/{item}/assign-account'],
        ['POST', 'items/{item}/match'],
        ['POST', 'items/{item}/unmatch'],
        ['POST', 'items/{item}/match-gateway-batch'],
    ]);

    test('aksi rekonsiliasi cabangnya sendiri tetap berjalan', function () {
        $reconciliation = dlbsDocument(BankReconciliation::class, $this->branchA);
        $item = BankReconciliationItem::factory()->create(['bank_reconciliation_id' => $reconciliation->id]);
        dlbsActingAsBranch($this->branchA, 'bank_reconciliation');
        $url = "/api/bank-reconciliations/{$reconciliation->ulid}";

        getJson("{$url}/unmatched-journal-lines")->assertOk();
        getJson("{$url}/statement-lines")->assertOk();
        postJson("{$url}/items/{$item->id}/match-gateway-batch")->assertUnprocessable();
        deleteJson("{$url}/items/{$item->id}")->assertNoContent();
    });

    test('pencocokan tiga arah tagihan cabang lain dijawab 404', function () {
        $bill = dlbsDocument(SupplierBill::class, $this->branchB);
        Sanctum::actingAs(CreatesBranchScopedUser::make($this->branchA->id, [
            'supplier_bill', 'supplier_bill.edit', 'three_way_match', 'three_way_match.approve', 'supplier_bill.approve_match_variance',
        ]));

        foreach ([getJson("/api/supplier-bills/{$bill->ulid}/match-exceptions"), postJson("/api/supplier-bills/{$bill->ulid}/approve-match-variance", ['override_reason' => 'Harga sudah disepakati pemasok'])] as $response) {
            $response->assertNotFound();
        }
    });
});
