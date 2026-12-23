<?php

use App\Actions\Pos\Concerns\CalculatesPosOrderLines;
use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosRefund;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxCsvExporter;
use App\Services\Tax\CoretaxXmlExporter;
use App\Services\Tax\CoretaxXmlSchemaValidator;
use App\Support\ExportStorage;
use Database\Seeders\CoretaxExportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class)->group('coretax-exports');

beforeEach(function (): void {
    Storage::fake(ExportStorage::privateDiskName());
    $this->seed(CoretaxExportTemplateSeeder::class);
});

/**
 * Berkas contoh resmi DJP dari halaman Template XML pajak.go.id, disimpan tanpa perubahan.
 */
function digunggungSample(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/Coretax/digunggung/SPT PPN DIgunggung.xml'));
}

/**
 * Contoh resmi menyamarkan NPWP dengan huruf x. Hanya nilai itu yang diganti, strukturnya tetap.
 */
function digunggungSampleWithTin(): string
{
    return str_replace('xxxxxxxxxxxxxxxx', '0123456789012345', digunggungSample());
}

/**
 * Jalur setiap elemen sesuai urutan dokumen. Sengaja tidak memakai pembanding milik kode produksi.
 *
 * @return list<string>
 */
function digunggungOutline(string|DOMElement $xml, string $parent = ''): array
{
    if (is_string($xml)) {
        $dom = new DOMDocument;
        $dom->loadXML($xml, LIBXML_NONET);
        $xml = $dom->documentElement;
    }

    $path = $parent . '/' . $xml->nodeName;
    $outline = [$path];

    foreach ($xml->childNodes as $child) {
        if ($child instanceof DOMElement) {
            array_push($outline, ...digunggungOutline($child, $path));
        }
    }

    return $outline;
}

function digunggungTemplate(): CoretaxExportTemplate
{
    return CoretaxExportTemplate::query()->where('code', 'CTX-VAT-DIGUNGGUNG-XML-2026')->firstOrFail();
}

/**
 * Toko ritel minimal: cabang, terminal kasir, dan shift yang terbuka.
 *
 * @param  array<string, mixed>  $branch
 */
function digunggungShop(array $branch = []): PosShift
{
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999', ...$branch]);
    $owner = [
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'warehouse_id' => Warehouse::factory()->create(['branch_id' => $branch->id])->id,
    ];
    $terminal = PosTerminal::query()->create([
        ...$owner,
        'code' => 'KSR-' . $branch->id,
        'name' => 'Kasir Depan',
        'cash_drawer_account_id' => Account::factory()->create()->id,
        'default_walkin_customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
        'rounding_step' => 0,
        'is_active' => true,
    ]);

    return PosShift::query()->create([
        ...$owner,
        'pos_terminal_id' => $terminal->id,
        'shift_number' => 'SFT-' . $branch->id,
        'cashier_user_id' => User::factory()->create()->id,
        'opened_at' => '2026-02-01 08:00:00',
        'status' => PosShift::STATUS_OPEN,
        'client_idempotency_key' => 'shift-' . $branch->id,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function digunggungRule(array $overrides = []): TaxRule
{
    return TaxRule::factory()->consultantApproved()->create([
        'tax_type' => 'ppn_output',
        'rate_percent' => '12.0000',
        'dpp_multiplier' => '0.91666667',
        'is_inclusive' => false,
        ...$overrides,
    ]);
}

/**
 * Pesanan kasir kepada konsumen akhir. DPP dan PPN setiap baris dihitung dengan rumus POS yang sebenarnya.
 *
 * @param  list<array{amount: string, type?: string, rule?: TaxRule|null}>  $lines  `amount` = harga setelah diskon
 * @param  array<string, mixed>  $overrides
 */
function digunggungSale(PosShift $shop, ?TaxRule $rule, array $lines, string $date = '2026-03-15', array $overrides = []): PosOrder
{
    static $sequence = 0;
    $sequence++;

    $calculator = new class
    {
        use CalculatesPosOrderLines;

        /** @return array{0: string, 1: string, 2: string} */
        public function amounts(string $base, ?TaxRule $rule): array
        {
            return $this->lineTaxAmounts($base, $rule);
        }
    };
    $soldAt = Carbon::parse($date . ' 10:00:00');
    $order = PosOrder::query()->create([
        ...$shop->only(['company_id', 'branch_id', 'warehouse_id', 'pos_terminal_id', 'cashier_user_id']),
        'pos_shift_id' => $shop->id,
        'order_number' => sprintf('POS-2026-%06d', $sequence),
        'client_idempotency_key' => 'digunggung-' . $sequence,
        'tax_treatment' => PosOrder::TAX_TREATMENT_DIGUNGGUNG,
        'transacted_at' => $soldAt,
        'effective_posting_date' => $soldAt->toDateString(),
        'tax_period_year' => $soldAt->year,
        'tax_period_month' => $soldAt->month,
        'status' => PosOrder::STATUS_COMPLETED,
        ...$overrides,
    ]);

    foreach ($lines as $line) {
        $lineRule = array_key_exists('rule', $line) ? $line['rule'] : $rule;
        [$dpp, $tax, $total] = $calculator->amounts($line['amount'], $lineRule);
        $product = Product::factory()->create(['type' => $line['type'] ?? 'finished_good']);

        $order->items()->create([
            'product_id' => $product->id,
            'unit_id' => $product->unit_id,
            'quantity' => '1.00',
            'unit_price' => $line['amount'],
            'tax_rule_id' => $lineRule?->id,
            'dpp_multiplier_snapshot' => $lineRule?->dpp_multiplier,
            'dpp_amount' => $dpp,
            'tax_amount' => $tax,
            'line_total' => $total,
            'lot_reconciliation_status' => PosOrderItem::LOT_NOT_APPLICABLE,
        ]);
    }

    return $order->load('items');
}

/**
 * Retur sebagian (`$ratio`) dari satu baris pesanan, atau dari seluruh pesanan tanpa rincian barang.
 */
function digunggungRefund(PosOrder $order, ?PosOrderItem $item, string $ratio = '1', string $date = '2026-03-20'): PosRefund
{
    static $sequence = 0;
    $sequence++;

    $slice = fn (string $column): string => bcmul($item !== null ? (string) $item->{$column} : (string) $order->items->sum($column), $ratio, 2);
    $refundedAt = Carbon::parse($date . ' 15:00:00');
    $amounts = ['dpp_amount' => $slice('dpp_amount'), 'tax_amount' => $slice('tax_amount')];
    $refund = PosRefund::query()->create([
        ...$order->only(['company_id', 'branch_id', 'warehouse_id', 'pos_shift_id']),
        ...$amounts,
        'pos_order_id' => $order->id,
        'refund_number' => sprintf('RFD-2026-%06d', $sequence),
        'client_idempotency_key' => 'digunggung-refund-' . $sequence,
        'refund_mode' => PosRefund::MODE_PRODUCT_RETURN,
        'refunded_at' => $refundedAt,
        'effective_posting_date' => $refundedAt->toDateString(),
        'tax_period_year' => $refundedAt->year,
        'tax_period_month' => $refundedAt->month,
        'grand_total' => $slice('line_total'),
        'created_by' => $order->cashier_user_id,
        'approved_by_user_id' => User::factory()->create()->id,
        'reason' => 'Barang rusak dikembalikan pelanggan',
    ]);

    if ($item !== null) {
        $refund->items()->create([
            ...$amounts,
            'pos_order_item_id' => $item->id,
            'product_id' => $item->product_id,
            'quantity' => $ratio,
            'line_total' => $slice('line_total'),
        ]);
    }

    return $refund;
}

/**
 * Menjalankan job ekspor produksi seperti worker, termasuk failed() bila gagal.
 */
function digunggungExport(PosShift $shop, bool $simulation = false): CoretaxExportBatch
{
    $template = digunggungTemplate();
    $template->forceFill(['consultant_approved_at' => now(), 'consultant_license_ref' => 'KIP-004512'])->save();

    $batch = CoretaxExportBatch::factory()->create([
        'company_id' => $shop->company_id,
        'branch_id' => $shop->branch_id,
        'export_type' => $template->export_type,
        'coretax_export_template_id' => $template->id,
        'schema_version' => $template->schema_version,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => $simulation,
    ]);
    $job = new GenerateCoretaxExportBatchJob($batch->id);

    try {
        $job->handle(app(CoretaxBatchDatasetResolver::class), app(CoretaxXmlExporter::class), app(CoretaxCsvExporter::class));
    } catch (Throwable $exception) {
        $job->failed($exception);
    }

    return $batch->refresh();
}

function digunggungXml(CoretaxExportBatch $batch): string
{
    expect($batch->error_message)->toBeNull()
        ->and($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED);

    return (string) Storage::disk($batch->storage_disk)->get($batch->storage_path);
}

/**
 * Isi setiap baris `RetailInvoice`, sesuai urutan di berkas.
 *
 * @return list<array<string, string>>
 */
function digunggungRows(CoretaxExportBatch $batch): array
{
    $rows = [];

    foreach (simplexml_load_string(digunggungXml($batch))->ListOfRetailInvoice->RetailInvoice as $invoice) {
        $rows[] = array_map(strval(...), iterator_to_array($invoice->children()));
    }

    return $rows;
}

/**
 * Hanya kolom nominal dan jenis barang/jasa setiap baris.
 *
 * @return list<list<string>> [A/B, harga jual, DPP nilai lain, PPN]
 */
function digunggungAmounts(CoretaxExportBatch $batch): array
{
    return array_map(
        fn (array $row): array => [$row['GoodServiceOpt'], $row['TaxBaseSellingPrice'], $row['OtherTaxBaseSellingPrice'], $row['VAT']],
        digunggungRows($batch),
    );
}

/**
 * @return array{valid: bool, applicable: bool, schema: string|null, errors: list<array{line: int, code: int, message: string}>}
 */
function digunggungValidate(string $xml): array
{
    return app(CoretaxXmlSchemaValidator::class)->validate($xml, CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML, null);
}

/**
 * Ekspor gagal dengan pesan yang jelas, tanpa berkas, dan pesanannya bisa diekspor lagi.
 *
 * @param  array<string, mixed>  $replace
 */
function digunggungExpectFailure(CoretaxExportBatch $batch, string $message, array $replace = []): void
{
    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($batch->error_message)->toBe(__($message, $replace))
        ->and($batch->error_message)->not->toStartWith('coretax_export.')
        ->and($batch->storage_path)->toBeNull()
        ->and(PosOrder::query()->whereNotNull('coretax_export_batch_id')->count())->toBe(0)
        ->and(PosRefund::query()->whereNotNull('coretax_export_batch_id')->count())->toBe(0)
        ->and(PosOrder::query()->where('tax_status', PosOrder::TAX_STATUS_EXPORTED)->count())->toBe(0);
}

// ---------------------------------------------------------------------------
// Struktur: pembanding ketat dengan contoh resmi DJP
// ---------------------------------------------------------------------------

test('XML Digunggung sama persis dengan contoh resmi DJP: nama, urutan, tingkatan, dan akar', function (): void {
    $shop = digunggungShop();
    $order = digunggungSale($shop, digunggungRule(), [['amount' => '150000.00']]);

    $batch = digunggungExport($shop);
    $xml = digunggungXml($batch);
    $outline = digunggungOutline($xml);
    $root = '<RetailInvoiceBulk xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="schema.xsd">';

    expect($outline)->toBe(digunggungOutline(digunggungSample()))
        ->and($outline)->toHaveCount(18)
        ->and(end($outline))->toBe('/RetailInvoiceBulk/ListOfRetailInvoice/RetailInvoice/Info')
        ->and($xml)->toContain($root . '<TIN>0999999999999999</TIN><TaxPeriodMonth>3</TaxPeriodMonth><TaxPeriodYear>2026</TaxPeriodYear>')
        ->and($xml)->toContain('<Info/>')
        ->and(digunggungSample())->toContain($root)
        ->and(digunggungValidate($xml)['valid'])->toBeTrue()
        ->and($batch->record_count)->toBe(1)
        ->and($batch->total_tax_idr)->toBe('16500.00')
        ->and($order->refresh()->tax_status)->toBe(PosOrder::TAX_STATUS_EXPORTED)
        ->and($order->coretax_export_batch_id)->toBe($batch->id);
});

test('acuan runtime Digunggung identik byte demi byte dengan contoh resmi DJP, dan tidak ada lagi XSD buatan sendiri', function (): void {
    expect(file_get_contents(resource_path('schemas/coretax/digunggung.xml')))->toBe(digunggungSample())
        ->and(glob(resource_path('schemas/coretax/*.xsd')))->toBe([]);
});

test('templat yang elemennya diganti nama, ditukar urutannya, atau dihapus menggagalkan ekspor', function (Closure $change, string $message): void {
    $shop = digunggungShop();
    $order = digunggungSale($shop, digunggungRule(), [['amount' => '150000.00']]);
    $template = digunggungTemplate();
    $config = $template->mapping_config;
    $fields = &$config['document']['ListOfRetailInvoice']['fields']['RetailInvoice']['fields'];
    $fields = $change($fields);
    $template->forceFill(['mapping_config' => $config])->save();

    $batch = digunggungExport($shop);

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($batch->error_message)->toContain($message)
        ->and($order->refresh()->coretax_export_batch_id)->toBeNull();
})->with([
    'diganti nama' => [
        fn (array $fields): array => ['KodeTransaksi' => $fields['TrxCode'], ...array_slice($fields, 1)],
        "expected 'TrxCode' at position 1, found 'KodeTransaksi'",
    ],
    'ditukar urutannya' => [
        fn (array $fields): array => ['BuyerName' => $fields['BuyerName'], ...$fields],
        "expected 'TrxCode' at position 1, found 'BuyerName'",
    ],
    'dihapus' => [
        fn (array $fields): array => array_diff_key($fields, ['Info' => true]),
        "expected 'Info' at position 12, found nothing",
    ],
]);

// ---------------------------------------------------------------------------
// Isi: total sebulan per aturan pajak
// ---------------------------------------------------------------------------

test('penjualan sebulan menjadi satu baris total dengan rentang nomor pesanan dan tanggal penjualan terakhir', function (): void {
    $shop = digunggungShop();
    $rule = digunggungRule();
    $first = digunggungSale($shop, $rule, [['amount' => '150000.00'], ['amount' => '90000.00']], '2026-03-02');
    $latest = digunggungSale($shop, $rule, [['amount' => '60000.00']], '2026-03-28');
    $last = digunggungSale($shop, $rule, [['amount' => '300000.00']], '2026-03-11');

    // Di luar berkas: masa lain, cabang lain, pesanan batal, dan pesanan yang belum dibayar.
    digunggungSale($shop, $rule, [['amount' => '1000000.00']], '2026-04-01');
    digunggungSale(digunggungShop(['company_id' => $shop->company_id]), $rule, [['amount' => '1000000.00']]);
    digunggungSale($shop, $rule, [['amount' => '1000000.00']], overrides: ['status' => PosOrder::STATUS_VOIDED]);
    digunggungSale($shop, $rule, [['amount' => '1000000.00']], overrides: ['status' => PosOrder::STATUS_OPEN_BILL]);

    expect(digunggungRows(digunggungExport($shop)))->toBe([[
        'TrxCode' => 'Normal',
        'BuyerName' => '-',
        'BuyerIdOpt' => 'NIK',
        'BuyerIdNumber' => '0000000000000000',
        'GoodServiceOpt' => 'A',
        'SerialNo' => "{$first->order_number} - {$last->order_number}",
        'TransactionDate' => $latest->transacted_at->toDateString(),
        'TaxBaseSellingPrice' => '600000',
        'OtherTaxBaseSellingPrice' => '550000',
        'VAT' => '66000',
        'STLG' => '0',
        'Info' => '',
    ]]);
});

test('harga jual dan DPP nilai lain benar untuk harga inklusif maupun eksklusif PPN', function (array $rule, string $amount, array $expected): void {
    $shop = digunggungShop();
    $order = digunggungSale($shop, digunggungRule($rule), [['amount' => $amount]]);

    $batch = digunggungExport($shop);

    expect(digunggungAmounts($batch))->toBe([['A', ...$expected]])
        ->and(digunggungRows($batch)[0]['SerialNo'])->toBe($order->order_number);
})->with([
    'eksklusif 12% x 11/12' => [[], '240000.00', ['240000', '220000', '26400']],
    // Pada aturan inklusif `dpp_amount` belum dikalikan pengali, jadi tidak boleh ditulis sebagai DPP nilai lain.
    'inklusif 12% x 11/12' => [['is_inclusive' => true], '266400.00', ['240000', '220000', '26400']],
    'inklusif 11%' => [['rate_percent' => '11', 'dpp_multiplier' => '1', 'is_inclusive' => true], '266400.00', ['240000', '220000', '26400']],
    'eksklusif 11%' => [['rate_percent' => '11', 'dpp_multiplier' => '1'], '240000.00', ['240000', '220000', '26400']],
    'tarif penuh 12%' => [['dpp_multiplier' => '1'], '240000.00', ['240000', '240000', '28800']],
    'pengali selain 11/12' => [['dpp_multiplier' => '0.1'], '240000.00', ['240000', '24000', '2880']],
    'omzet miliaran tidak meleset karena pengali delapan desimal' => [[], '1200000000.00', ['1200000000', '1100000000', '132000000']],
    'nominal dibulatkan ke rupiah utuh' => [['dpp_multiplier' => '1'], '10000.50', ['10001', '10001', '1200']],
]);

test('barang, jasa, dan setiap aturan pajak ditulis di baris terpisah', function (): void {
    $shop = digunggungShop();
    $rule = digunggungRule();
    $fullRate = digunggungRule(['dpp_multiplier' => '1']);
    $first = digunggungSale($shop, $rule, [['amount' => '120000.00'], ['amount' => '60000.00', 'type' => 'service']], '2026-03-03');
    $second = digunggungSale($shop, $rule, [['amount' => '240000.00'], ['amount' => '50000.00', 'rule' => $fullRate]], '2026-03-09');

    $batch = digunggungExport($shop);
    $rows = digunggungRows($batch);

    expect(digunggungAmounts($batch))->toBe([
        ['A', '360000', '330000', '39600'],
        ['B', '60000', '55000', '6600'],
        ['A', '50000', '50000', '6000'],
    ])
        ->and(array_column($rows, 'SerialNo'))->toBe(["{$first->order_number} - {$second->order_number}", $first->order_number, $second->order_number])
        ->and(array_column($rows, 'TransactionDate'))->toBe(['2026-03-09', '2026-03-03', '2026-03-09'])
        ->and($batch->total_tax_idr)->toBe('52200.00');
});

test('transaksi yang terlambat masuk hanya menulis penjualan yang belum pernah diekspor', function (): void {
    $shop = digunggungShop();
    $rule = digunggungRule();
    digunggungSale($shop, $rule, [['amount' => '120000.00']]);
    digunggungExport($shop);
    $late = digunggungSale($shop, $rule, [['amount' => '60000.00']]);

    $batch = digunggungExport($shop);

    expect(digunggungAmounts($batch))->toBe([['A', '60000', '55000', '6600']])
        ->and(digunggungRows($batch)[0]['SerialNo'])->toBe($late->order_number);
});

// ---------------------------------------------------------------------------
// Retur mengurangi masa pajak retur
// ---------------------------------------------------------------------------

test('retur mengurangi baris barang atau jasa yang diretur', function (): void {
    $shop = digunggungShop();
    $order = digunggungSale($shop, digunggungRule(), [['amount' => '240000.00'], ['amount' => '120000.00', 'type' => 'service']]);
    digunggungRefund($order, $order->items[1], '0.25');

    expect(digunggungAmounts(digunggungExport($shop)))->toBe([
        ['A', '240000', '220000', '26400'],
        ['B', '90000', '82500', '9900'],
    ]);
});

test('baris yang habis diretur tidak ditulis', function (): void {
    $shop = digunggungShop();
    $order = digunggungSale($shop, digunggungRule(), [['amount' => '240000.00'], ['amount' => '120000.00', 'type' => 'service']]);
    digunggungRefund($order, $order->items[1]);

    expect(digunggungAmounts(digunggungExport($shop)))->toBe([['A', '240000', '220000', '26400']]);
});

test('retur barang masa lalu yang melebihi penjualan barang mengurangi jasa pada aturan yang sama', function (): void {
    $shop = digunggungShop();
    $rule = digunggungRule();
    $february = digunggungSale($shop, $rule, [['amount' => '600000.00']], '2026-02-10');
    digunggungSale($shop, $rule, [['amount' => '240000.00'], ['amount' => '120000.00', 'type' => 'service']]);
    $refund = digunggungRefund($february, $february->items[0], '0.5');

    $batch = digunggungExport($shop);

    // Penjualan bersih 360.000 - 300.000, sama dengan netto per aturan pajak di laporan rekonsiliasi.
    expect(digunggungAmounts($batch))->toBe([['B', '60000', '55000', '6600']])
        ->and($batch->total_dpp_idr)->toBe('55000.00')
        ->and($batch->total_tax_idr)->toBe('6600.00')
        ->and($refund->refresh()->coretax_export_batch_id)->toBe($batch->id)
        ->and($february->refresh()->coretax_export_batch_id)->toBeNull();
});

test('retur tanpa rincian barang dibagi menurut isi pesanan asalnya', function (): void {
    $shop = digunggungShop();
    $order = digunggungSale($shop, digunggungRule(), [['amount' => '240000.00'], ['amount' => '120000.00', 'type' => 'service']]);
    digunggungRefund($order, null, '0.1');

    expect(digunggungAmounts(digunggungExport($shop)))->toBe([
        ['A', '216000', '198000', '23760'],
        ['B', '108000', '99000', '11880'],
    ]);
});

test('ekspor gagal bila semua penjualan habis dikurangi retur', function (): void {
    $shop = digunggungShop();
    $rule = digunggungRule();
    $february = digunggungSale($shop, $rule, [['amount' => '600000.00']], '2026-02-10');
    digunggungSale($shop, $rule, [['amount' => '240000.00']]);
    digunggungRefund($february, $february->items[0]);

    digunggungExpectFailure(digunggungExport($shop), 'coretax_export.digunggung_nothing_to_report');
});

// ---------------------------------------------------------------------------
// Data yang tidak boleh ditebak
// ---------------------------------------------------------------------------

test('cabang tanpa NPWP menggagalkan ekspor dan melepas klaim pesanan', function (): void {
    $shop = digunggungShop(['npwp_16' => null, 'name' => 'Cabang Melawai']);
    digunggungSale($shop, digunggungRule(), [['amount' => '150000.00']]);

    digunggungExpectFailure(digunggungExport($shop), 'coretax_export.digunggung_branch_npwp_missing', ['branch' => 'Cabang Melawai']);
});

test('aturan pajak yang bukan TrxCode Normal menggagalkan ekspor dan disebutkan kodenya', function (array $rule): void {
    $shop = digunggungShop();
    digunggungSale($shop, digunggungRule(), [['amount' => '150000.00']]);
    digunggungSale($shop, digunggungRule(['code' => 'PPN-KHUSUS', ...$rule]), [['amount' => '150000.00']]);

    digunggungExpectFailure(digunggungExport($shop), 'coretax_export.digunggung_tax_rule_unsupported', ['codes' => 'PPN-KHUSUS', 'count' => 1]);
})->with([
    'tarif 0%' => [['rate_percent' => '0']],
    'PPnBM' => [['tax_type' => 'ppnbm', 'rate_percent' => '20']],
]);

test('penjualan tanpa aturan pajak ditolak juga pada simulasi', function (): void {
    $shop = digunggungShop();
    digunggungSale($shop, null, [['amount' => '150000.00']]);

    // Simulasi melewati gerbang U6, sehingga pemeriksaan data menjadi satu-satunya penahan.
    digunggungExpectFailure(digunggungExport($shop, simulation: true), 'coretax_export.digunggung_tax_rule_missing');
});

test('simulasi tanpa penjualan menghasilkan daftar kosong yang sah', function (): void {
    expect(digunggungOutline(digunggungXml(digunggungExport(digunggungShop(), simulation: true))))->toBe([
        '/RetailInvoiceBulk',
        '/RetailInvoiceBulk/TIN',
        '/RetailInvoiceBulk/TaxPeriodMonth',
        '/RetailInvoiceBulk/TaxPeriodYear',
        '/RetailInvoiceBulk/ListOfRetailInvoice',
    ]);
});

// ---------------------------------------------------------------------------
// Validator struktur: acuan = contoh resmi DJP
// ---------------------------------------------------------------------------

test('validator menerima contoh resmi DJP dan menolak penyimpangan nama, urutan, tingkatan, dan format', function (string $pattern, string $replacement, string $message): void {
    $sample = digunggungSampleWithTin();
    $tampered = (string) preg_replace($pattern, $replacement, $sample, 1);
    $result = digunggungValidate($tampered);

    expect(digunggungValidate($sample))->toBe(['valid' => true, 'applicable' => true, 'schema' => 'digunggung.xml', 'errors' => []])
        ->and($tampered)->not->toBe($sample)
        ->and($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['message'])->toContain($message);
})->with([
    'nama elemen berubah' => ['#<BuyerIdOpt>(.*?)</BuyerIdOpt>#', '<BuyerIDOpt>$1</BuyerIDOpt>', "RetailInvoice[1]: expected 'BuyerIdOpt' at position 3, found 'BuyerIDOpt'"],
    'urutan harga jual dan DPP nilai lain tertukar' => ['#(<TaxBaseSellingPrice>.*?</TaxBaseSellingPrice>)\s*(<OtherTaxBaseSellingPrice>.*?</OtherTaxBaseSellingPrice>)#', '$2$1', "expected 'TaxBaseSellingPrice' at position 8, found 'OtherTaxBaseSellingPrice'"],
    'elemen Info hilang' => ['#<Info/>#', '', "expected 'Info' at position 12, found nothing"],
    'elemen tambahan' => ['#<Info/>#', '<Info/><Note/>', "expected no more elements at position 13, found 'Note'"],
    'masa pajak setelah tahun' => ['#(<TaxPeriodMonth>7</TaxPeriodMonth>)\s*(<TaxPeriodYear>2023</TaxPeriodYear>)#', '$2$1', "RetailInvoiceBulk: expected 'TaxPeriodMonth' at position 2, found 'TaxPeriodYear'"],
    'RetailInvoice tanpa ListOfRetailInvoice' => ['#<ListOfRetailInvoice>(.*)</ListOfRetailInvoice>#s', '$1', "expected 'ListOfRetailInvoice' at position 4, found 'RetailInvoice'"],
    'akar format lama' => ['#RetailInvoiceBulk(.*)RetailInvoiceBulk#s', 'DaftarFakturPajakDigunggung$1DaftarFakturPajakDigunggung', "Root element must be 'RetailInvoiceBulk'"],
    'kode transaksi Faktur PK' => ['#<TrxCode>Normal<#', '<TrxCode>04<', "RetailInvoice[1]/TrxCode: value '[REDACTED]'"],
    'nama pembeli kosong' => ['#<BuyerName>Lian</BuyerName>#', '<BuyerName/>', "RetailInvoice[1]/BuyerName: value '[REDACTED]'"],
    'jenis identitas tidak dikenal' => ['#<BuyerIdOpt>NPWP<#', '<BuyerIdOpt>Paspor<', "RetailInvoice[1]/BuyerIdOpt: value '[REDACTED]'"],
    'identitas 15 digit' => ['#<BuyerIdNumber>0#', '<BuyerIdNumber>', "RetailInvoice[1]/BuyerIdNumber: value '[REDACTED]'"],
    'jenis barang tidak dikenal' => ['#<GoodServiceOpt>A<#', '<GoodServiceOpt>C<', "RetailInvoice[1]/GoodServiceOpt: value '[REDACTED]'"],
    'nomor transaksi kosong' => ['#<SerialNo>0101010101</SerialNo>#', '<SerialNo/>', "RetailInvoice[1]/SerialNo: value '[REDACTED]'"],
    'tanggal bukan ISO' => ['#2023-03-20#', '20-03-2023', "RetailInvoice[1]/TransactionDate: value '[REDACTED]'"],
    'harga jual negatif' => ['#<TaxBaseSellingPrice>#', '<TaxBaseSellingPrice>-', "RetailInvoice[1]/TaxBaseSellingPrice: value '[REDACTED]'"],
    'DPP nilai lain kosong' => ['#<OtherTaxBaseSellingPrice>2000000</OtherTaxBaseSellingPrice>#', '<OtherTaxBaseSellingPrice/>', "RetailInvoice[1]/OtherTaxBaseSellingPrice: value '[REDACTED]'"],
]);

test('TrxCode Normal milik Digunggung tidak ikut diterima di Faktur PK', function (): void {
    $sample = (string) file_get_contents(base_path('tests/Fixtures/Coretax/faktur_pk_v1_4/Sample Faktur PK Template v.1.4.xml'));
    $tampered = (string) preg_replace('#<TrxCode>\d{2}<#', '<TrxCode>Normal<', $sample, 1);
    $result = app(CoretaxXmlSchemaValidator::class)->validate($tampered, CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML);

    expect($tampered)->not->toBe($sample)
        ->and(array_column($result['errors'], 'message'))->toBe(["TaxInvoiceBulk/ListOfTaxInvoice/TaxInvoice[1]/TrxCode: value '[REDACTED]' does not match the DJP template format."]);
});

test('muatan DOCTYPE dan ENTITY pada berkas Digunggung ditolak sebelum parsing', function (): void {
    $payload = str_replace(
        ['<RetailInvoiceBulk ', 'Lian'],
        ['<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><RetailInvoiceBulk ', '&xxe;'],
        digunggungSampleWithTin(),
    );
    $result = digunggungValidate($payload);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['message'])->toBe('XML contains a disallowed construct.');
});

// ---------------------------------------------------------------------------
// Migrasi templat tersimpan
// ---------------------------------------------------------------------------

test('migrasi memperbarui templat lama, mereset U6 tanpa menghapus catatan, dan dapat di-rollback', function (): void {
    $migration = require database_path('migrations/2027_05_26_000100_backfill_coretax_digunggung_templates_to_djp_retail_invoice.php');
    $template = digunggungTemplate();
    $official = $template->only(['schema_version', 'xml_namespace', 'mapping_config']);
    $approval = [
        'consultant_approved_at' => '2026-12-01 09:00:00',
        'consultant_approved_by_name' => 'Rina Wulandari',
        'consultant_license_ref' => 'KIP-004512',
        'u6_verification_notes' => 'Diperiksa terhadap SPT Masa November 2026.',
    ];

    // down() memulihkan bentuk lama sehingga up() diuji terhadap templat lama yang sebenarnya.
    $migration->down();
    $legacy = $template->refresh();

    expect($legacy->mapping_config['root_element'])->toBe('DaftarFakturPajakDigunggung')
        ->and($legacy->mapping_config['fields']['DppNetto'])->toBe('net_dpp')
        ->and($legacy->xml_namespace)->toBe('urn:djp:coretax:faktur-digunggung:2026')
        ->and($legacy->schema_version)->toBe('2026.1');

    $legacy->forceFill($approval)->save();
    $custom = CoretaxExportTemplate::factory()
        ->forType(CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML)
        ->consultantApproved()
        ->create();
    $untouched = CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray();

    $migration->up();
    $migration->up();
    $template->refresh();

    expect($template->only(['schema_version', 'xml_namespace', 'mapping_config']))->toBe($official)
        ->and($template->isConsultantApproved())->toBeFalse()
        ->and($template->consultant_approved_by_name)->toBeNull()
        ->and($template->consultant_license_ref)->toBeNull()
        ->and($template->u6_verification_notes)->toBe(
            "Diperiksa terhadap SPT Masa November 2026.\n"
            . 'Persetujuan U6 sebelumnya oleh Rina Wulandari (KIP-004512) pada 2026-12-01 berlaku untuk struktur templat versi 2026.1.',
        )
        ->and($custom->refresh()->isConsultantApproved())->toBeTrue()
        ->and(CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray())->toBe($untouched);

    // Persetujuan struktur resmi juga tidak boleh terbawa ke struktur lama saat rollback.
    $template->forceFill([...$approval, 'u6_verification_notes' => $template->u6_verification_notes])->save();
    $migration->down();
    $template->refresh();

    expect($template->mapping_config['root_element'])->toBe('DaftarFakturPajakDigunggung')
        ->and($template->isConsultantApproved())->toBeFalse()
        ->and($template->u6_verification_notes)->toContain('versi 2026.1.')
        ->and($template->u6_verification_notes)->toContain('versi 2026.2.')
        ->and(CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray())->toBe($untouched);
});
