<?php

use App\Actions\Tax\TransitionTaxInvoiceAction;
use App\Actions\Tax\WithholdingTaxSlipAction;
use App\Models\Company;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\CustomerInvoice;
use App\Models\PosOrder;
use App\Models\SupplierBill;
use App\Models\TaxGroup;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\WithholdingTaxSlip;
use App\Services\Tax\CoretaxXmlSchemaValidator;
use Database\Seeders\CoaSeeder;
use Database\Seeders\CoretaxExportTemplateSeeder;
use Database\Seeders\TaxCoretaxDemoSeeder;
use Database\Seeders\TaxRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
    $coretaxInvoices = TaxInvoice::query()
        ->with('source')
        ->whereIn('source_type', [CustomerInvoice::class, SupplierBill::class])
        ->get();

    expect($coretaxInvoices)->toHaveCount(9);

    foreach ($coretaxInvoices as $invoice) {
        $source = $invoice->source;

        expect(bccomp((string) $invoice->ppn_idr, (string) $source->tax_amount, 2))->toBe(0)
            ->and($invoice->counterparty_npwp_16)->toMatch('/^\d{16}$/')
            ->and($invoice->tax_invoice_number)->toMatch('/^01[01]\.\d{3}-\d{2}\.\d{8}$/');
    }

    // Faktur B2B POS memakai penomoran dokumen POS (`{PREFIX}-{YYYY}-{SEQ}`), bukan serial Coretax
    // manual milik TaxCoretaxDemoSeeder, sehingga divalidasi terpisah agar tetap konsisten.
    $posInvoice = TaxInvoice::query()->where('source_type', PosOrder::class)->sole();

    expect($posInvoice->document_kind)->toBe(TaxInvoice::KIND_FAKTUR_PAJAK)
        ->and($posInvoice->direction)->toBe(TaxInvoice::DIRECTION_OUTPUT)
        ->and($posInvoice->tax_invoice_number)->toMatch('/^010-\d{4}-\d{6}$/')
        ->and($posInvoice->counterparty_npwp_16)->toMatch('/^\d{16}$/');

    foreach (WithholdingTaxSlip::query()->with('taxRule')->get() as $slip) {
        expect(bccomp((string) $slip->rate_percent_snapshot, (string) $slip->taxRule->rate_percent, 4))->toBe(0)
            ->and(bccomp((string) $slip->withholding_amount_idr, '0', 2))->toBe(1);
    }

    $completed = CoretaxExportBatch::query()->where('status', CoretaxExportBatch::STATUS_COMPLETED)->get();

    expect($completed)->toHaveCount(3);

    foreach ($completed as $batch) {
        expect($batch->storage_path)->not->toBeNull()
            ->and(strlen((string) $batch->checksum_sha256))->toBe(64)
            ->and(Storage::disk($batch->storage_disk)->exists($batch->storage_path))->toBeTrue();

        // Berkas demo harus sama strukturnya dengan contoh resmi DJP, termasuk kode objek pajak BPPU.
        $xml = (string) Storage::disk($batch->storage_disk)->get($batch->storage_path);

        expect(app(CoretaxXmlSchemaValidator::class)->validate($xml, $batch->export_type))
            ->toMatchArray(['valid' => true, 'applicable' => true, 'errors' => []]);
    }
});

it('idempoten: menjalankan TaxRuleSeeder dan TaxCoretaxDemoSeeder dua kali tidak menambah baris', function () {
    $before = taxDemoRowCounts();

    foreach ([1, 2] as $run) {
        $this->seed(CoaSeeder::class);
        $this->seed(TaxRuleSeeder::class);
        $this->seed(CoretaxExportTemplateSeeder::class);
        $this->seed(TaxCoretaxDemoSeeder::class);
    }

    expect(taxDemoRowCounts())->toBe($before)
        ->and($before['tax_invoices'])->toBe(10)
        ->and($before['withholding_tax_slips'])->toBe(5)
        ->and($before['coretax_export_batches'])->toBe(6);
});

it('hanya memakai satu perusahaan dan memberi ULID 26 karakter pada seluruh model pajak yang di-seed', function () {
    expect(Company::query()->count())->toBe(1);

    foreach ([TaxGroup::class, TaxRule::class, TaxInvoice::class, WithholdingTaxSlip::class, CoretaxExportBatch::class, CoretaxExportTemplate::class] as $model) {
        $ulids = $model::query()->pluck('ulid');

        expect($ulids)->not->toBeEmpty();

        foreach ($ulids as $ulid) {
            expect(strlen((string) $ulid))->toBe(26)
                ->and(Str::isUlid((string) $ulid))->toBeTrue();
        }
    }
});

it('menautkan penerimaan AR pada bukti potong berstatus allocated', function () {
    $slip = WithholdingTaxSlip::query()->where('status', WithholdingTaxSlip::STATUS_ALLOCATED)->firstOrFail();

    expect($slip->ar_receipt_id)->not->toBeNull();
});

it('menjalankan aksi nyata pada data demo tanpa 422 (tahun fiskal terbuka)', function () {
    $transition = app(TransitionTaxInvoiceAction::class);
    $slips = app(WithholdingTaxSlipAction::class);

    $draftInvoice = TaxInvoice::query()->where('status', TaxInvoice::STATUS_DRAFT)->orderBy('id')->firstOrFail();
    $replacement = TaxInvoice::query()->where('replacement_sequence', 1)->where('status', TaxInvoice::STATUS_READY_TO_EXPORT)->firstOrFail();
    $draftSlip = WithholdingTaxSlip::query()->where('status', WithholdingTaxSlip::STATUS_DRAFT)->firstOrFail();
    $issuedSlip = WithholdingTaxSlip::query()->where('status', WithholdingTaxSlip::STATUS_ISSUED)->firstOrFail();

    expect($transition->markReady($draftInvoice)->status)->toBe(TaxInvoice::STATUS_READY_TO_EXPORT)
        ->and($transition->cancel($replacement)->status)->toBe(TaxInvoice::STATUS_CANCELLED)
        ->and($slips->issue($draftSlip)->status)->toBe(WithholdingTaxSlip::STATUS_ISSUED)
        ->and($slips->void($issuedSlip)->status)->toBe(WithholdingTaxSlip::STATUS_VOID);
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
