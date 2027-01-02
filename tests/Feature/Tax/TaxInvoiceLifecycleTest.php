<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\WithholdingTaxSlip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\assertDatabaseHas;

uses(RefreshDatabase::class)->group('tax-invoices');

/**
 * User dengan izin faktur pajak, terikat ke satu cabang (atau tanpa cabang bila $branch null).
 *
 * @param  list<string>  $permissions
 */
function taxInvoiceUser(?Branch $branch, array $permissions = []): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
    ]);

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Izin lengkap untuk seluruh siklus Faktur Pajak.
 *
 * @return list<string>
 */
function taxInvoiceFullPermissions(): array
{
    return ['tax_report', 'tax_report.create', 'tax_report.edit', 'tax_report.delete'];
}

/**
 * Satu tahun fiskal 2026 per test. firstOrCreate mencegah dua FY yang saling overlap,
 * sehingga resolusi FiscalYear dari tax_date selalu deterministik.
 */
function taxInvoiceFiscalYear(string $year = '2026'): FiscalYear
{
    return FiscalYear::query()->firstOrCreate(
        ['start_date' => $year . '-01-01', 'end_date' => $year . '-12-31'],
        ['name' => 'FY-' . $year, 'status' => 'open'],
    );
}

/**
 * Faktur keluaran lengkap dengan sumber CustomerInvoice pada cabang tertentu.
 */
function taxInvoiceOutput(Branch $branch, array $overrides = []): TaxInvoice
{
    $customer = Customer::factory()->create([
        'branch_id' => $branch->id,
        'npwp_16' => '0123456789012345',
        'nik' => null,
        'nitku_22' => null,
        'tax_address' => 'Jl. Sudirman No. 10, Jakarta',
    ]);
    $invoice = CustomerInvoice::factory()->create([
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => taxInvoiceFiscalYear()->id,
    ]);

    return TaxInvoice::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'source_type' => CustomerInvoice::class,
        'source_id' => $invoice->id,
        'tax_invoice_number' => '010-26.' . fake()->unique()->numerify('########'),
        'tax_date' => '2026-03-15',
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'dpp_idr' => '10000000.00',
        'ppn_idr' => '1100000.00',
        'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
    ], $overrides));
}

/**
 * Payload create valid untuk Faktur Pajak keluaran dari CustomerInvoice.
 *
 * @return array<string, mixed>
 */
function taxInvoiceCreatePayload(CustomerInvoice $invoice, array $overrides = []): array
{
    return array_merge([
        'source_type' => CustomerInvoice::class,
        'source_id' => $invoice->id,
        'tax_invoice_number' => '010-26.' . fake()->unique()->numerify('########'),
        'tax_date' => '2026-03-15',
        'tax_exchange_rate' => '15750.000000',
        'dpp_idr' => '10000000.00',
        'ppn_idr' => '1100000.00',
    ], $overrides);
}

/**
 * Pasang PeriodClosing berstatus closed untuk bulan dan tahun uji.
 */
function taxInvoiceCloseMonth(FiscalYear $fiscalYear, string $type = 'monthly', int $month = 3, string $status = 'closed'): void
{
    PeriodClosing::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'period_month' => $type === 'monthly' ? $month : null,
        'period_year' => 2026,
        'closing_type' => $type,
        'status' => $status,
    ]);
}

describe('Faktur Pajak keluaran & masukan', function () {
    it('membuat Faktur Pajak keluaran dari CustomerInvoice dengan ULID dan id di JSON', function () {
        $branch = Branch::factory()->create();
        taxInvoiceFiscalYear();
        $customer = Customer::factory()->create(['branch_id' => $branch->id, 'npwp_16' => '0123456789012345']);
        $invoice = CustomerInvoice::factory()->create([
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => taxInvoiceFiscalYear('2026')->id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $response = $this->postJson('/api/tax-invoices', taxInvoiceCreatePayload($invoice));

        $response->assertCreated()
            ->assertJsonPath('data.direction', 'output')
            ->assertJsonPath('data.document_kind', 'faktur_pajak')
            ->assertJsonPath('data.replacement_sequence', 0)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.counterparty_npwp_16', '0123456789012345')
            ->assertJsonStructure(['data' => ['id', 'ulid']]);

        $ulid = $response->json('data.ulid');
        expect($ulid)->toHaveLength(26);
        expect($response->json('data.id'))->toBeInt();
    });

    it('membuat Faktur Pajak masukan dari SupplierBill dengan arah input', function () {
        $branch = Branch::factory()->create();
        $supplier = Supplier::factory()->create(['branch_id' => $branch->id, 'npwp_16' => '0987654321098765']);
        $bill = SupplierBill::factory()->create([
            'supplier_id' => $supplier->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => taxInvoiceFiscalYear('2026')->id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $response = $this->postJson('/api/tax-invoices', [
            'source_type' => SupplierBill::class,
            'source_id' => $bill->id,
            'tax_invoice_number' => '010-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-15',
            'tax_exchange_rate' => '15750.000000',
            'dpp_idr' => '5000000.00',
            'ppn_idr' => '550000.00',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.direction', 'input')
            ->assertJsonPath('data.counterparty_npwp_16', '0987654321098765');
    });

    it('menyimpan Kurs Pajak KMK terpisah dan mengonversi nilai dengan bcmath', function () {
        $branch = Branch::factory()->create();
        taxInvoiceFiscalYear();
        $invoice = CustomerInvoice::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
            'fiscal_year_id' => taxInvoiceFiscalYear('2026')->id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $response = $this->postJson('/api/tax-invoices', taxInvoiceCreatePayload($invoice, [
            'tax_exchange_rate' => '15750.000000',
            'dpp_idr' => null,
            'ppn_idr' => null,
        ]));

        $response->assertCreated()->assertJsonPath('data.tax_exchange_rate', '15750.000000');

        assertDatabaseHas('tax_invoices', [
            'id' => $response->json('data.id'),
            'tax_exchange_rate' => '15750.000000',
        ]);
    });

    it('menolak NPWP yang tidak 16 digit dengan 422', function () {
        $branch = Branch::factory()->create();
        taxInvoiceFiscalYear();
        $invoice = CustomerInvoice::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
            'fiscal_year_id' => taxInvoiceFiscalYear('2026')->id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->postJson('/api/tax-invoices', taxInvoiceCreatePayload($invoice, [
            'counterparty_npwp_16' => '12345',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['counterparty_npwp_16']);
    });
});

describe('Faktur Pengganti & Nota Retur', function () {
    it('membentuk rantai Faktur Pengganti 0 -> 1 -> 2 dan mengunci asal menjadi replaced', function () {
        $branch = Branch::factory()->create();
        taxInvoiceFiscalYear();
        $original = taxInvoiceOutput($branch, ['status' => TaxInvoice::STATUS_READY_TO_EXPORT]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $first = $this->postJson("/api/tax-invoices/{$original->ulid}/replace", [
            'tax_invoice_number' => '011-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-20',
            'dpp_idr' => '9000000.00',
            'ppn_idr' => '990000.00',
        ])->assertCreated()
            ->assertJsonPath('data.document_kind', 'faktur_pengganti')
            ->assertJsonPath('data.replacement_sequence', 1)
            ->assertJsonPath('data.replaced_tax_invoice_id', $original->id);

        $firstId = TaxInvoice::query()->where('ulid', $first->json('data.ulid'))->value('id');
        $second = TaxInvoice::query()->findOrFail($firstId);

        $this->postJson("/api/tax-invoices/{$second->ulid}/replace", [
            'tax_invoice_number' => '012-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-22',
            'dpp_idr' => '8000000.00',
            'ppn_idr' => '880000.00',
        ])->assertCreated()->assertJsonPath('data.replacement_sequence', 2);

        expect($original->fresh()->status)->toBe('replaced');
        expect(TaxInvoice::query()->whereKey($original->id)->exists())->toBeTrue();
    });

    it('menolak Faktur Pengganti ulang pada faktur yang sudah replaced dengan 422', function () {
        $branch = Branch::factory()->create();
        taxInvoiceFiscalYear();
        $original = taxInvoiceOutput($branch, ['status' => TaxInvoice::STATUS_REPLACED]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->postJson("/api/tax-invoices/{$original->ulid}/replace", [
            'tax_invoice_number' => '011-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-20',
            'dpp_idr' => '9000000.00',
            'ppn_idr' => '990000.00',
        ])->assertUnprocessable()->assertJsonValidationErrors(['tax_invoice']);
    });

    it('menautkan Nota Retur ke CreditNote dan Faktur asal', function () {
        $branch = Branch::factory()->create();
        taxInvoiceFiscalYear();
        $original = taxInvoiceOutput($branch);
        $creditNote = CreditNote::factory()->create([
            'branch_id' => $branch->id,
            'fiscal_year_id' => taxInvoiceFiscalYear('2026')->id,
            'customer_id' => $original->source->customer_id,
            'customer_invoice_id' => $original->source_id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->postJson("/api/tax-invoices/{$original->ulid}/nota-retur", [
            'credit_note_id' => $creditNote->id,
            'tax_invoice_number' => '020-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-25',
            'dpp_idr' => '2000000.00',
            'ppn_idr' => '220000.00',
        ])->assertCreated()
            ->assertJsonPath('data.document_kind', 'nota_retur')
            ->assertJsonPath('data.source_type', CreditNote::class)
            ->assertJsonPath('data.source_id', $creditNote->id)
            ->assertJsonPath('data.replaced_tax_invoice_id', $original->id);
    });

    it('menolak Nota Retur yang melebihi DPP kumulatif faktur asal dengan 422', function () {
        $branch = Branch::factory()->create();
        taxInvoiceFiscalYear();
        $original = taxInvoiceOutput($branch, ['dpp_idr' => '10000000.00', 'ppn_idr' => '1100000.00']);
        $creditNote = CreditNote::factory()->create([
            'branch_id' => $branch->id,
            'fiscal_year_id' => taxInvoiceFiscalYear('2026')->id,
            'customer_id' => $original->source->customer_id,
            'customer_invoice_id' => $original->source_id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->postJson("/api/tax-invoices/{$original->ulid}/nota-retur", [
            'credit_note_id' => $creditNote->id,
            'tax_invoice_number' => '020-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-25',
            'dpp_idr' => '10000001.00',
            'ppn_idr' => '0.00',
        ])->assertUnprocessable()->assertJsonValidationErrors(['dpp_idr']);
    });
});

describe('Penguncian periode PeriodClosing', function () {
    it('menolak create pada tanggal di periode monthly yang closed dengan 422', function () {
        $branch = Branch::factory()->create();
        $fiscalYear = taxInvoiceFiscalYear('2026');
        taxInvoiceCloseMonth($fiscalYear, 'monthly', 3, 'closed');
        $invoice = CustomerInvoice::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
            'fiscal_year_id' => $fiscalYear->id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->postJson('/api/tax-invoices', taxInvoiceCreatePayload($invoice, ['tax_date' => '2026-03-15']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['entry_date']);
    });

    it('menolak create pada periode annual yang closed dengan 422', function () {
        $branch = Branch::factory()->create();
        $fiscalYear = taxInvoiceFiscalYear('2026');
        taxInvoiceCloseMonth($fiscalYear, 'annual', 0, 'closed');
        $invoice = CustomerInvoice::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
            'fiscal_year_id' => $fiscalYear->id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->postJson('/api/tax-invoices', taxInvoiceCreatePayload($invoice, ['tax_date' => '2026-07-10']))
            ->assertUnprocessable();
    });

    it('mengizinkan create pada periode yang reopened', function () {
        $branch = Branch::factory()->create();
        $fiscalYear = taxInvoiceFiscalYear('2026');
        taxInvoiceCloseMonth($fiscalYear, 'monthly', 3, 'reopened');
        $invoice = CustomerInvoice::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
            'fiscal_year_id' => $fiscalYear->id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->postJson('/api/tax-invoices', taxInvoiceCreatePayload($invoice, ['tax_date' => '2026-03-15']))
            ->assertCreated();
    });

    it('menolak replace, nota retur, dan cancel pada periode yang closed dengan 422', function () {
        $branch = Branch::factory()->create();
        $fiscalYear = taxInvoiceFiscalYear('2026');
        $original = taxInvoiceOutput($branch);
        $creditNote = CreditNote::factory()->create([
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'customer_id' => $original->source->customer_id,
        ]);
        taxInvoiceCloseMonth($fiscalYear, 'monthly', 3, 'closed');
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->postJson("/api/tax-invoices/{$original->ulid}/replace", [
            'tax_invoice_number' => '011-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-20',
            'dpp_idr' => '9000000.00',
            'ppn_idr' => '990000.00',
        ])->assertUnprocessable();

        $this->postJson("/api/tax-invoices/{$original->ulid}/nota-retur", [
            'credit_note_id' => $creditNote->id,
            'tax_invoice_number' => '020-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-25',
            'dpp_idr' => '100000.00',
            'ppn_idr' => '11000.00',
        ])->assertUnprocessable();

        $this->postJson("/api/tax-invoices/{$original->ulid}/cancel")->assertUnprocessable();
    });
});

describe('Pembatalan & proteksi retensi UU KUP', function () {
    it('menolak hapus Faktur Pajak yang bukan draft dengan 422', function () {
        $branch = Branch::factory()->create();
        $original = taxInvoiceOutput($branch, ['status' => TaxInvoice::STATUS_READY_TO_EXPORT]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->deleteJson("/api/tax-invoices/{$original->ulid}")->assertUnprocessable();
        expect(TaxInvoice::query()->whereKey($original->id)->exists())->toBeTrue();
    });

    it('mengizinkan hapus Faktur Pajak draft', function () {
        $branch = Branch::factory()->create();
        $original = taxInvoiceOutput($branch, ['status' => TaxInvoice::STATUS_DRAFT]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->deleteJson("/api/tax-invoices/{$original->ulid}")->assertNoContent();
    });

    it('menolak cancel pada status reported dan replaced dengan 422', function (string $status) {
        $branch = Branch::factory()->create();
        $original = taxInvoiceOutput($branch, ['status' => $status]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->postJson("/api/tax-invoices/{$original->ulid}/cancel")->assertUnprocessable();
    })->with(['reported', 'replaced']);

    it('mengizinkan cancel Faktur Pajak yang masih ready_to_export', function () {
        $branch = Branch::factory()->create();
        $original = taxInvoiceOutput($branch, ['status' => TaxInvoice::STATUS_READY_TO_EXPORT]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->postJson("/api/tax-invoices/{$original->ulid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
    });
});

describe('Keamanan multi-cabang', function () {
    it('menyembunyikan Faktur Pajak cabang lain dari daftar dan detail', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $foreign = taxInvoiceOutput($branchB);
        Sanctum::actingAs(taxInvoiceUser($branchA, ['tax_report']), ['*']);

        $this->getJson("/api/tax-invoices/{$foreign->ulid}")->assertNotFound();

        $list = $this->getJson('/api/tax-invoices')->assertOk();
        expect(collect($list->json('data'))->pluck('ulid'))->not->toContain($foreign->ulid);
    });

    it('mengembalikan 404 bukan 422 untuk payload tidak valid dari cabang lain', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $foreign = taxInvoiceOutput($branchB, ['status' => TaxInvoice::STATUS_DRAFT]);
        Sanctum::actingAs(taxInvoiceUser($branchA, taxInvoiceFullPermissions()), ['*']);

        $this->putJson("/api/tax-invoices/{$foreign->ulid}", ['counterparty_npwp_16' => '123'])
            ->assertNotFound();
    });

    it('menolak replace, nota retur, cancel, dan delete Faktur Pajak cabang lain dengan 404', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $foreign = taxInvoiceOutput($branchB);
        $creditNote = CreditNote::factory()->create([
            'branch_id' => $branchA->id,
            'fiscal_year_id' => taxInvoiceFiscalYear('2026')->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $branchA->id])->id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branchA, taxInvoiceFullPermissions()), ['*']);

        $this->postJson("/api/tax-invoices/{$foreign->ulid}/replace", [
            'tax_invoice_number' => '011-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-20',
            'dpp_idr' => '9000000.00',
            'ppn_idr' => '990000.00',
        ])->assertNotFound();

        $this->postJson("/api/tax-invoices/{$foreign->ulid}/nota-retur", [
            'credit_note_id' => $creditNote->id,
            'tax_invoice_number' => '020-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-25',
            'dpp_idr' => '100000.00',
            'ppn_idr' => '11000.00',
        ])->assertNotFound();

        $this->postJson("/api/tax-invoices/{$foreign->ulid}/cancel")->assertNotFound();
        $this->deleteJson("/api/tax-invoices/{$foreign->ulid}")->assertNotFound();

        expect($foreign->fresh()->status)->toBe(TaxInvoice::STATUS_READY_TO_EXPORT);
    });
});

describe('Review PR #975: keunikan nomor, batas nota retur, kunci periode, zero oracle', function () {
    it('mengizinkan Faktur Pengganti ke-2 memakai nomor seri yang sama dengan urutan berbeda', function () {
        $branch = Branch::factory()->create();
        taxInvoiceFiscalYear('2026');
        $original = taxInvoiceOutput($branch, ['tax_invoice_number' => '010-26.00000001']);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $first = $this->postJson("/api/tax-invoices/{$original->ulid}/replace", [
            'tax_invoice_number' => '011-26.00000002',
            'tax_date' => '2026-03-20',
            'dpp_idr' => '9000000.00',
            'ppn_idr' => '990000.00',
        ])->assertCreated();

        $replacement = TaxInvoice::query()->whereKey($first->json('data.id'))->firstOrFail();
        expect($replacement->replacement_sequence)->toBe(1);

        $this->postJson("/api/tax-invoices/{$replacement->ulid}/replace", [
            'tax_invoice_number' => '011-26.00000002',
            'tax_date' => '2026-03-22',
            'dpp_idr' => '8000000.00',
            'ppn_idr' => '880000.00',
        ])->assertCreated()->assertJsonPath('data.replacement_sequence', 2);
    });

    it('menolak nomor faktur ganda pada sequence yang sama dengan 422 bukan 500', function () {
        $branch = Branch::factory()->create();
        taxInvoiceFiscalYear('2026');
        $existing = taxInvoiceOutput($branch, ['tax_invoice_number' => '010-26.00000010']);
        $draft = taxInvoiceOutput($branch, ['tax_invoice_number' => '010-26.00000011', 'status' => TaxInvoice::STATUS_DRAFT]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->putJson("/api/tax-invoices/{$draft->ulid}", ['tax_invoice_number' => $existing->tax_invoice_number])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tax_invoice_number']);
    });

    it('menolak null pada kolom NOT NULL saat partial PUT dengan 422 bukan 500', function () {
        $branch = Branch::factory()->create();
        taxInvoiceFiscalYear('2026');
        $draft = taxInvoiceOutput($branch, ['status' => TaxInvoice::STATUS_DRAFT]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->putJson("/api/tax-invoices/{$draft->ulid}", ['dpp_idr' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['dpp_idr']);

        $this->putJson("/api/tax-invoices/{$draft->ulid}", ['tax_invoice_number' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tax_invoice_number']);
    });

    it('menolak nilai di atas batas decimal dengan 422 bukan 500', function () {
        $branch = Branch::factory()->create();
        taxInvoiceFiscalYear('2026');
        $draft = taxInvoiceOutput($branch, ['status' => TaxInvoice::STATUS_DRAFT]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->putJson("/api/tax-invoices/{$draft->ulid}", ['dpp_idr' => '99999999999999999999.99'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['dpp_idr']);
    });

    it('menghitung DPP & PPN dari baris VAT dan PPnBM dari baris ppnbm, mengecualikan PPh withholding', function () {
        $branch = Branch::factory()->create();
        taxInvoiceFiscalYear('2026');
        $customer = Customer::factory()->create(['branch_id' => $branch->id]);
        $invoice = CustomerInvoice::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'fiscal_year_id' => taxInvoiceFiscalYear('2026')->id,
            'currency' => 'USD',
        ]);
        $taxRule = TaxRule::factory()->create();
        $account = Account::factory()->create();
        $lineBase = [
            'branch_id' => $branch->id,
            'company_id' => 1,
            'tax_rule_id' => $taxRule->id,
            'account_id' => $account->id,
            'base_amount' => '1000.00',
            'dpp_multiplier_snapshot' => '1.00000000',
            'rate_percent_snapshot' => '11.0000',
            'transaction_currency' => 'USD',
            'tax_exchange_rate' => '15750.000000',
            'dpp_idr' => '15750000.00',
            'tax_amount_idr' => '1732500.00',
        ];
        $invoice->taxDocumentLines()->createMany([
            [...$lineBase, 'tax_type' => 'ppn_output', 'is_withholding' => false, 'dpp_amount' => '1000.00', 'tax_amount' => '110.00'],
            [...$lineBase, 'tax_type' => 'ppnbm', 'is_withholding' => false, 'dpp_amount' => '1000.00', 'tax_amount' => '0.01'],
            [...$lineBase, 'tax_type' => 'pph_23', 'is_withholding' => true, 'dpp_amount' => '1000.00', 'tax_amount' => '20.00'],
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        // Kurs Pajak KMK pecahan: 15750.5. Baris withholding (pph_23 = 20.00) TIDAK ikut dihitung.
        // dpp   = 1000.00 * 15750.5        = 15750500.00
        // ppn   = 110.00  * 15750.5        = 1732555.00
        // ppnbm = 0.01    * 15750.5        = 157.505 -> half-up 157.51
        $response = $this->postJson('/api/tax-invoices', [
            'source_type' => CustomerInvoice::class,
            'source_id' => $invoice->id,
            'tax_invoice_number' => '010-26.00000020',
            'tax_date' => '2026-03-15',
            'tax_exchange_rate' => '15750.500000',
        ])->assertCreated();

        $stored = TaxInvoice::query()->whereKey($response->json('data.id'))->firstOrFail();

        expect($stored->currency)->toBe('USD');
        expect((string) $stored->tax_exchange_rate)->toBe('15750.500000');
        expect((string) $stored->dpp_idr)->toBe('15750500.00');
        expect((string) $stored->ppn_idr)->toBe('1732555.00');
        expect((string) $stored->ppnbm_idr)->toBe('157.51');
    });

    it('menolak Nota Retur untuk faktur masukan dan faktur draft dengan 422', function () {
        $branch = Branch::factory()->create();
        $fiscalYear = taxInvoiceFiscalYear('2026');
        $draftOutput = taxInvoiceOutput($branch, ['status' => TaxInvoice::STATUS_DRAFT]);
        $readyInput = TaxInvoice::factory()->input()->ready()->create([
            'branch_id' => $branch->id,
            'tax_date' => '2026-03-15',
            'tax_period_month' => 3,
            'tax_period_year' => 2026,
        ]);
        $creditNote = CreditNote::factory()->create([
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $payload = [
            'credit_note_id' => $creditNote->id,
            'tax_invoice_number' => '020-26.00000030',
            'tax_date' => '2026-03-25',
            'dpp_idr' => '100000.00',
            'ppn_idr' => '11000.00',
        ];

        // Faktur masukan yang sudah ready_to_export: ditolak karena arah bukan keluaran.
        $this->postJson("/api/tax-invoices/{$readyInput->ulid}/nota-retur", $payload)->assertUnprocessable();
        // Faktur keluaran berstatus draft: ditolak karena belum diterbitkan.
        $this->postJson("/api/tax-invoices/{$draftOutput->ulid}/nota-retur", $payload)->assertUnprocessable();
    });

    it('UpdateTaxInvoiceAction menolak Nota Retur dengan dpp_idr nol dan melewati batas kumulatif ppnbm', function () {
        $branch = Branch::factory()->create();
        $fiscalYear = taxInvoiceFiscalYear('2026');
        $original = taxInvoiceOutput($branch, ['ppnbm_idr' => '100.00']);
        $creditNote = CreditNote::factory()->create([
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'customer_id' => $original->source->customer_id,
        ]);
        $nota = TaxInvoice::factory()->create([
            'branch_id' => $branch->id,
            'tax_date' => '2026-03-15',
            'tax_period_month' => 3,
            'tax_period_year' => 2026,
            'direction' => TaxInvoice::DIRECTION_OUTPUT,
            'document_kind' => TaxInvoice::KIND_NOTA_RETUR,
            'source_type' => CreditNote::class,
            'source_id' => $creditNote->id,
            'replaced_tax_invoice_id' => $original->id,
            'replacement_sequence' => 0,
            'dpp_idr' => '1000.00',
            'ppn_idr' => '110.00',
            'ppnbm_idr' => '60.00',
            'status' => TaxInvoice::STATUS_DRAFT,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        // dpp_idr = 0 wajib ditolak untuk Nota Retur.
        $this->putJson("/api/tax-invoices/{$nota->ulid}", ['dpp_idr' => '0.00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['dpp_idr']);

        // Kumulatif PPnBM: 60 (nota ini) + 60 (nota lain) = 120 > 100 asal -> ditolak.
        TaxInvoice::factory()->create([
            'branch_id' => $branch->id,
            'tax_date' => '2026-03-15',
            'tax_period_month' => 3,
            'tax_period_year' => 2026,
            'direction' => TaxInvoice::DIRECTION_OUTPUT,
            'document_kind' => TaxInvoice::KIND_NOTA_RETUR,
            'source_type' => CreditNote::class,
            'source_id' => $creditNote->id,
            'replaced_tax_invoice_id' => $original->id,
            'replacement_sequence' => 0,
            'dpp_idr' => '1000.00',
            'ppn_idr' => '110.00',
            'ppnbm_idr' => '60.00',
            'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
        ]);

        $this->putJson("/api/tax-invoices/{$nota->ulid}", ['ppnbm_idr' => '60.00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['dpp_idr']);
    });

    it('menolak credit_note_id yang tidak ada dan milik cabang lain dengan 404 yang sama', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        taxInvoiceFiscalYear('2026');
        $original = taxInvoiceOutput($branchA);
        $foreignCreditNote = CreditNote::factory()->create([
            'branch_id' => $branchB->id,
            'fiscal_year_id' => taxInvoiceFiscalYear('2026')->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $branchB->id])->id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branchA, taxInvoiceFullPermissions()), ['*']);

        $payload = [
            'tax_invoice_number' => '020-26.00000040',
            'tax_date' => '2026-03-25',
            'dpp_idr' => '100000.00',
            'ppn_idr' => '11000.00',
        ];

        $foreign = $this->postJson("/api/tax-invoices/{$original->ulid}/nota-retur", [...$payload, 'credit_note_id' => $foreignCreditNote->id]);
        $missing = $this->postJson("/api/tax-invoices/{$original->ulid}/nota-retur", [...$payload, 'credit_note_id' => 999999999]);

        $foreign->assertNotFound();
        $missing->assertNotFound();
        expect($foreign->json('message'))->toBe($missing->json('message'));
    });

    it('menolak hapus Faktur Pajak yang sudah punya Faktur Pengganti dengan 422', function () {
        $branch = Branch::factory()->create();
        taxInvoiceFiscalYear('2026');
        $original = taxInvoiceOutput($branch, ['status' => TaxInvoice::STATUS_DRAFT]);
        TaxInvoice::factory()->create([
            'branch_id' => $branch->id,
            'tax_date' => '2026-03-15',
            'tax_period_month' => 3,
            'tax_period_year' => 2026,
            'source_type' => $original->source_type,
            'source_id' => $original->source_id,
            'replaced_tax_invoice_id' => $original->id,
            'document_kind' => TaxInvoice::KIND_FAKTUR_PENGGANTI,
            'replacement_sequence' => 1,
            'status' => TaxInvoice::STATUS_DRAFT,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->deleteJson("/api/tax-invoices/{$original->ulid}")->assertUnprocessable();
        expect(TaxInvoice::query()->whereKey($original->id)->exists())->toBeTrue();
    });

    it('menolak hapus Faktur Pajak draft pada periode yang sudah ditutup dengan 422', function () {
        $branch = Branch::factory()->create();
        $fiscalYear = taxInvoiceFiscalYear('2026');
        taxInvoiceCloseMonth($fiscalYear, 'monthly', 3, 'closed');
        $draft = taxInvoiceOutput($branch, ['status' => TaxInvoice::STATUS_DRAFT]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->deleteJson("/api/tax-invoices/{$draft->ulid}")->assertUnprocessable();
        expect(TaxInvoice::query()->whereKey($draft->id)->exists())->toBeTrue();
    });

    it('menolak create bila tax_period_month/year menunjuk bulan tertutup meski tax_date terbuka', function () {
        $branch = Branch::factory()->create();
        $fiscalYear = taxInvoiceFiscalYear('2026');
        taxInvoiceCloseMonth($fiscalYear, 'monthly', 4, 'closed');
        $invoice = CustomerInvoice::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
            'fiscal_year_id' => $fiscalYear->id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->postJson('/api/tax-invoices', taxInvoiceCreatePayload($invoice, [
            'tax_date' => '2026-03-15',
            'tax_period_month' => 4,
            'tax_period_year' => 2026,
        ]))->assertUnprocessable();
    });

    it('mewajibkan tax_period_month dan tax_period_year dikirim bersama', function () {
        $branch = Branch::factory()->create();
        $fiscalYear = taxInvoiceFiscalYear('2026');
        $invoice = CustomerInvoice::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
            'fiscal_year_id' => $fiscalYear->id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->postJson('/api/tax-invoices', taxInvoiceCreatePayload($invoice, ['tax_period_month' => 3]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tax_period_year']);
    });

    it('menjawab 404 untuk source_id cabang lain meski nomor faktur bertabrakan di cabang itu', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $fiscalYear = taxInvoiceFiscalYear('2026');
        $foreignInvoice = CustomerInvoice::factory()->create([
            'branch_id' => $branchB->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $branchB->id])->id,
            'fiscal_year_id' => $fiscalYear->id,
        ]);
        taxInvoiceOutput($branchB, ['tax_invoice_number' => '010-26.00000077']);
        Sanctum::actingAs(taxInvoiceUser($branchA, taxInvoiceFullPermissions()), ['*']);

        $this->postJson('/api/tax-invoices', taxInvoiceCreatePayload($foreignInvoice, [
            'tax_invoice_number' => '010-26.00000077',
        ]))->assertNotFound();
    });

    it('menolak update, ready, cancel, dan destroy bila masa pajak April tertutup meski tax_date Maret terbuka', function () {
        $branch = Branch::factory()->create();
        $fiscalYear = taxInvoiceFiscalYear('2026');
        taxInvoiceCloseMonth($fiscalYear, 'monthly', 4, 'closed');
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $draft = taxInvoiceOutput($branch, [
            'status' => TaxInvoice::STATUS_DRAFT,
            'tax_date' => '2026-03-15',
            'tax_period_month' => 4,
            'tax_period_year' => 2026,
        ]);
        $readyDraft = taxInvoiceOutput($branch, [
            'status' => TaxInvoice::STATUS_DRAFT,
            'tax_date' => '2026-03-15',
            'tax_period_month' => 4,
            'tax_period_year' => 2026,
        ]);
        $readyToCancel = taxInvoiceOutput($branch, [
            'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
            'tax_date' => '2026-03-15',
            'tax_period_month' => 4,
            'tax_period_year' => 2026,
        ]);

        $this->putJson("/api/tax-invoices/{$draft->ulid}", ['dpp_idr' => '5000000.00'])->assertUnprocessable();
        $this->postJson("/api/tax-invoices/{$readyDraft->ulid}/ready")->assertUnprocessable();
        $this->postJson("/api/tax-invoices/{$readyToCancel->ulid}/cancel")->assertUnprocessable();
        $this->deleteJson("/api/tax-invoices/{$draft->ulid}")->assertUnprocessable();

        expect(TaxInvoice::query()->whereKey($draft->id)->exists())->toBeTrue();
        expect($readyDraft->fresh()->status)->toBe(TaxInvoice::STATUS_DRAFT);
        expect($readyToCancel->fresh()->status)->toBe(TaxInvoice::STATUS_READY_TO_EXPORT);
    });

    it('menolak create pada FiscalYear yang berstatus closed meski belum ada PeriodClosing', function () {
        $branch = Branch::factory()->create();
        $fiscalYear = FiscalYear::query()->create([
            'name' => 'FY-2026-closed',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'closed',
        ]);
        $invoice = CustomerInvoice::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
            'fiscal_year_id' => $fiscalYear->id,
        ]);
        Sanctum::actingAs(taxInvoiceUser($branch, taxInvoiceFullPermissions()), ['*']);

        $this->postJson('/api/tax-invoices', taxInvoiceCreatePayload($invoice, ['tax_date' => '2026-03-15']))
            ->assertUnprocessable();
    });
});

describe('Skema WithholdingTaxSlip', function () {
    it('membuat model Bukti Potong dengan ULID otomatis dan relasi dasar', function () {
        $branch = Branch::factory()->create();
        $rule = TaxRule::factory()->create();
        $account = Account::factory()->create();

        $slip = WithholdingTaxSlip::query()->create([
            'branch_id' => $branch->id,
            'company_id' => 1,
            'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
            'slip_number' => 'BP-26-0000001',
            'slip_date' => '2026-03-31',
            'tax_period_month' => 3,
            'tax_period_year' => 2026,
            'tax_rule_id' => $rule->id,
            'account_id' => $account->id,
            'counterparty_name' => 'PT Nusantara Mitra Sejati',
            'counterparty_npwp_16' => '0123456789012345',
            'dpp_amount' => '10000000.00',
            'rate_percent_snapshot' => '2.0000',
            'withholding_amount' => '200000.00',
            'currency' => 'IDR',
            'tax_exchange_rate' => '1.000000',
            'withholding_amount_idr' => '200000.00',
            'status' => WithholdingTaxSlip::STATUS_DRAFT,
        ]);

        expect($slip->ulid)->toHaveLength(26);
        expect($slip->branch->id)->toBe($branch->id);
        expect($slip->taxRule->id)->toBe($rule->id);
        expect($slip->account->id)->toBe($account->id);
    });
});
