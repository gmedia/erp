<?php

use App\Models\CoretaxExportBatch;
use App\Models\TaxGroup;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\WithholdingTaxSlip;
use Database\Seeders\CoretaxExportTemplateSeeder;
use Database\Seeders\TaxCoretaxDemoSeeder;
use Database\Seeders\TaxRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshDatabaseSeededOnce;

uses(RefreshDatabaseSeededOnce::class)->group('tax-coretax-demo');

// Seed dibagi antar test di berkas ini; reset agar berkas berikutnya memigrasi ulang.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

/**
 * @return list<string>
 */
function taxDemoStatuses(string $table): array
{
    return DB::table($table)->distinct()->orderBy('status')->pluck('status')->all();
}

/**
 * @return array<string, int>
 */
function taxDemoRowCounts(): array
{
    $counts = [];

    foreach (['tax_groups', 'tax_rules', 'tax_invoices', 'withholding_tax_slips', 'coretax_export_batches', 'coretax_export_templates', 'accounts', 'journal_entries', 'stock_movements', 'customer_invoices', 'supplier_bills'] as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

it('mengisi grup dan aturan pajak lewat DatabaseSeeder', function () {
    expect(TaxGroup::query()->pluck('code')->sort()->values()->all())
        ->toBe(['JASA-PPH23-PAYABLE', 'JASA-PPH23-PREPAID', 'PPN-STD'])
        ->and(TaxRule::query()->pluck('code')->sort()->values()->all())
        ->toBe(['PPH23-JASA-PAYABLE', 'PPH23-JASA-PREPAID', 'PPN-STD-IN', 'PPN-STD-OUT']);
});

it('mengisi Faktur Pajak di semua enam tahap beserta Faktur Pengganti yang tertaut', function () {
    expect(taxDemoStatuses('tax_invoices'))
        ->toBe(['cancelled', 'draft', 'exported', 'ready_to_export', 'replaced', 'reported']);

    $replaced = TaxInvoice::query()->where('status', TaxInvoice::STATUS_REPLACED)->firstOrFail();
    $replacement = TaxInvoice::query()->where('replaced_tax_invoice_id', $replaced->id)->firstOrFail();

    expect($replacement->document_kind)->toBe(TaxInvoice::KIND_FAKTUR_PENGGANTI)
        ->and($replacement->replacement_sequence)->toBe(1)
        ->and($replacement->tax_invoice_number)->not->toBe($replaced->tax_invoice_number)
        ->and(TaxInvoice::query()->where('direction', TaxInvoice::DIRECTION_INPUT)->exists())->toBeTrue()
        ->and(TaxInvoice::query()->where('direction', TaxInvoice::DIRECTION_OUTPUT)->exists())->toBeTrue();
});

it('mengisi Bukti Potong PPh di lima tahap dan batch ekspor Coretax di empat tahap', function () {
    expect(taxDemoStatuses('withholding_tax_slips'))->toBe(['allocated', 'draft', 'exported', 'issued', 'void'])
        ->and(taxDemoStatuses('coretax_export_batches'))->toBe(['completed', 'failed', 'processing', 'queued']);
});

it('menjaga angka pajak konsisten dengan dokumen sumber dan berkas batch selesai ada', function () {
    foreach (TaxInvoice::query()->with('source')->get() as $invoice) {
        $source = $invoice->source;

        expect($invoice->ppn_idr)->toBe(number_format((float) $source->tax_amount, 2, '.', ''))
            ->and($invoice->counterparty_npwp_16)->toMatch('/^\d{16}$/')
            ->and($invoice->tax_invoice_number)->toMatch('/^01[01]\.\d{3}-\d{2}\.\d{8}$/');
    }

    foreach (WithholdingTaxSlip::query()->with('taxRule')->get() as $slip) {
        expect($slip->rate_percent_snapshot)->toBe(number_format((float) $slip->taxRule->rate_percent, 4, '.', ''))
            ->and(bccomp((string) $slip->withholding_amount_idr, '0', 2))->toBe(1);
    }

    $completed = CoretaxExportBatch::query()->where('status', CoretaxExportBatch::STATUS_COMPLETED)->get();

    expect($completed)->toHaveCount(3);

    foreach ($completed as $batch) {
        expect($batch->storage_path)->not->toBeNull()
            ->and(strlen((string) $batch->checksum_sha256))->toBe(64)
            ->and(Storage::disk($batch->storage_disk)->exists($batch->storage_path))->toBeTrue();
    }
});

it('idempoten: menjalankan TaxRuleSeeder dan TaxCoretaxDemoSeeder dua kali tidak menambah baris', function () {
    $before = taxDemoRowCounts();

    foreach ([1, 2] as $run) {
        $this->seed(TaxRuleSeeder::class);
        $this->seed(CoretaxExportTemplateSeeder::class);
        $this->seed(TaxCoretaxDemoSeeder::class);
    }

    expect(taxDemoRowCounts())->toBe($before)
        ->and($before['tax_invoices'])->toBe(9)
        ->and($before['withholding_tax_slips'])->toBe(5)
        ->and($before['coretax_export_batches'])->toBe(6);
});

it('tidak menyentuh jurnal, stok, dan dokumen AR/AP demo', function () {
    $before = DB::table('journal_entries')->count() . '|' . DB::table('stock_movements')->count()
        . '|' . DB::table('customer_invoices')->sum('amount_due') . '|' . DB::table('supplier_bills')->sum('amount_due');

    $this->seed(TaxCoretaxDemoSeeder::class);

    $after = DB::table('journal_entries')->count() . '|' . DB::table('stock_movements')->count()
        . '|' . DB::table('customer_invoices')->sum('amount_due') . '|' . DB::table('supplier_bills')->sum('amount_due');

    expect($after)->toBe($before);
});

it('tidak memuat kata terlarang atau merek di field yang terlihat pengguna', function () {
    $strings = [];

    foreach (TaxInvoice::query()->get() as $invoice) {
        array_push($strings, $invoice->tax_invoice_number, $invoice->counterparty_name, (string) $invoice->counterparty_address);
    }

    foreach (WithholdingTaxSlip::query()->get() as $slip) {
        array_push($strings, $slip->slip_number, $slip->counterparty_name);
    }

    foreach (CoretaxExportBatch::query()->get() as $batch) {
        array_push($strings, $batch->batch_number, (string) $batch->error_message, (string) $batch->storage_path);
    }

    foreach (TaxGroup::query()->get() as $group) {
        array_push($strings, $group->code, $group->name, (string) $group->description);
    }

    foreach (TaxRule::query()->get() as $rule) {
        array_push($strings, $rule->code, $rule->name);
    }

    expect($strings)->not->toBeEmpty();

    foreach ($strings as $value) {
        expect(strtolower($value))->not->toMatch('/dummy|sample|lorem|contoh|test|gmedia/');
    }
});
