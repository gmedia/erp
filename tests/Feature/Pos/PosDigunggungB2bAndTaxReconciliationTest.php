<?php

use App\Actions\Pos\IssuePosTaxDocumentAction;
use App\Actions\Reports\TaxReconciliationReportAction;
use App\Actions\Tax\TransitionTaxInvoiceAction;
use App\Exceptions\ApiErrorException;
use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosRefund;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\TaxDocumentLine;
use App\Models\TaxGroup;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxCsvExporter;
use App\Services\Tax\CoretaxDigunggungDataset;
use App\Services\Tax\CoretaxXmlExporter;
use App\Support\ExportStorage;
use Database\Seeders\CoretaxExportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('pos');

/**
 * Dunia POS minimal untuk pajak: perusahaan, cabang, COA/akun PPN, aturan PPN, terminal, shift.
 *
 * @return array<string, mixed>
 */
function pos10World(array $options = []): array
{
    $company = Company::factory()->create(['name' => 'PT Contoh Ritel Nusantara']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Cabang Toko Utama']);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);

    $fiscalYear = FiscalYear::query()->firstOrCreate(
        ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'],
        ['name' => 'FY-2026', 'status' => 'open'],
    );
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    $vatAccount = Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => '21300-' . $company->id,
        'name' => 'PPN Keluaran',
        'type' => 'liability',
        'normal_balance' => 'credit',
        'level' => 3,
        'is_active' => true,
    ]);

    $taxGroup = TaxGroup::factory()->create([
        'company_id' => $company->id,
        'code' => 'PPN-POS10-' . $company->id,
        'tax_category' => 'vat',
        'is_active' => true,
    ]);

    $taxRule = TaxRule::factory()->create([
        'company_id' => $company->id,
        'tax_group_id' => $taxGroup->id,
        'code' => 'PPN-POS10-OUT-' . $company->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => '11.0000',
        'dpp_basis_type' => 'full_price',
        'dpp_multiplier' => $options['dpp_multiplier'] ?? '0.91666667',
        'is_inclusive' => false,
        'is_withholding' => false,
        'account_id' => $vatAccount->id,
        'effective_from' => '2025-01-01',
        'effective_to' => null,
        'is_active' => true,
        'consultant_approved_at' => ($options['u6_approved'] ?? true) ? now() : null,
    ]);

    $customer = Customer::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => 'Pelanggan Umum',
        'status' => 'active',
    ]);

    $unit = Unit::factory()->create();
    $product = Product::factory()->create([
        'branch_id' => $branch->id,
        'unit_id' => $unit->id,
        'name' => 'Kopi Susu Gula Aren',
        'selling_price' => '100000.00',
        'cost' => '50000.00',
        'tracking_mode' => Product::TRACKING_NONE,
        'status' => 'active',
    ]);

    $cashier = User::factory()->create();
    $supervisor = User::factory()->create();

    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => 'KSR10-' . $company->id,
        'name' => 'Kasir Depan',
        'cash_drawer_account_id' => $vatAccount->id,
        'default_walkin_customer_id' => $customer->id,
        'require_payment_proof' => false,
        'rounding_step' => 0,
        'is_active' => true,
    ]);

    $shift = PosShift::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'pos_terminal_id' => $terminal->id,
        'shift_number' => 'SFT-POS10-' . $company->id,
        'cashier_user_id' => $cashier->id,
        'opened_at' => '2026-03-01 08:00:00',
        'status' => PosShift::STATUS_OPEN,
        'client_idempotency_key' => 'shift-pos10-' . $company->id,
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'vatAccount' => $vatAccount,
        'taxGroup' => $taxGroup,
        'taxRule' => $taxRule,
        'customer' => $customer,
        'unit' => $unit,
        'product' => $product,
        'cashier' => $cashier,
        'supervisor' => $supervisor,
        'terminal' => $terminal,
        'shift' => $shift,
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 */
function pos10Order(array $world, array $overrides = []): PosOrder
{
    $transactedAt = Carbon::parse($overrides['transacted_at'] ?? '2026-03-15 10:00:00');
    $effectivePostingDate = $overrides['effective_posting_date'] ?? $transactedAt->toDateString();

    unset($overrides['transacted_at'], $overrides['effective_posting_date']);

    return PosOrder::query()->create(array_merge([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'warehouse_id' => $world['warehouse']->id,
        'pos_terminal_id' => $world['terminal']->id,
        'pos_shift_id' => $world['shift']->id,
        'order_number' => 'POS10-' . str()->ulid(),
        'client_idempotency_key' => 'pos10-' . str()->ulid(),
        'cashier_user_id' => $world['cashier']->id,
        'customer_id' => $world['customer']->id,
        'tax_treatment' => PosOrder::TAX_TREATMENT_DIGUNGGUNG,
        'transacted_at' => $transactedAt,
        'effective_posting_date' => $effectivePostingDate,
        'tax_period_year' => (int) $transactedAt->year,
        'tax_period_month' => (int) $transactedAt->month,
        'status' => PosOrder::STATUS_COMPLETED,
        'subtotal' => '100000.00',
        'dpp_amount' => '100000.00',
        'tax_amount' => '11000.00',
        'grand_total' => '111000.00',
        'paid_total' => '111000.00',
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $world
 */
function pos10Item(array $world, PosOrder $order, string $dpp = '100000.00', string $tax = '11000.00', string $multiplier = '0.91666667'): PosOrderItem
{
    return $order->items()->create([
        'product_id' => $world['product']->id,
        'unit_id' => $world['unit']->id,
        'quantity' => '1.00',
        'allocated_quantity' => '0.00',
        'shortage_quantity' => '0.00',
        'unit_price' => $dpp,
        'discount_amount' => '0.00',
        'tax_rule_id' => $world['taxRule']->id,
        'dpp_multiplier_snapshot' => $multiplier,
        'dpp_amount' => $dpp,
        'tax_amount' => $tax,
        'line_total' => bcadd($dpp, $tax, 2),
        'unit_cost_snapshot' => '0.00',
        'lot_reconciliation_status' => PosOrderItem::LOT_NOT_APPLICABLE,
    ]);
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 */
function pos10Refund(array $world, PosOrder $order, array $overrides = []): PosRefund
{
    $refundedAt = Carbon::parse($overrides['refunded_at'] ?? '2026-03-20 10:00:00');

    unset($overrides['refunded_at']);

    return PosRefund::query()->create(array_merge([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'warehouse_id' => $world['warehouse']->id,
        'pos_order_id' => $order->id,
        'pos_shift_id' => $world['shift']->id,
        'refund_number' => 'RF10-' . str()->ulid(),
        'client_idempotency_key' => 'rf10-' . str()->ulid(),
        'refund_mode' => PosRefund::MODE_PRODUCT_RETURN,
        'refunded_at' => $refundedAt,
        'effective_posting_date' => $refundedAt->toDateString(),
        'tax_period_year' => (int) $refundedAt->year,
        'tax_period_month' => (int) $refundedAt->month,
        'dpp_amount' => '20000.00',
        'tax_amount' => '2200.00',
        'grand_total' => '22200.00',
        'created_by' => $world['cashier']->id,
        'approved_by_user_id' => $world['supervisor']->id,
        'reason' => 'Barang rusak dikembalikan pelanggan',
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $world
 */
function pos10Batch(array $world, CoretaxExportTemplate $template, bool $simulation = false): CoretaxExportBatch
{
    return CoretaxExportBatch::factory()->create([
        'branch_id' => $world['branch']->id,
        'company_id' => $world['company']->id,
        'export_type' => $template->export_type,
        'coretax_export_template_id' => $template->id,
        'schema_version' => $template->schema_version,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => $simulation,
        'storage_disk' => ExportStorage::privateDiskName(),
    ]);
}

/**
 * @param  array<string, mixed>  $world
 */
function pos10DigunggungTemplate(array $world, bool $approved = true): CoretaxExportTemplate
{
    $template = CoretaxExportTemplate::factory()->create([
        'company_id' => $world['company']->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML,
        'xml_namespace' => null,
        'mapping_config' => [
            'root_element' => 'DaftarFakturPajakDigunggung',
            'item_element' => 'FakturPajakDigunggung',
            'header' => ['schema_version', 'tax_period_month', 'tax_period_year', 'branch_npwp', 'branch_nitku', 'is_simulation'],
            'fields' => [
                'KodeAturanPajak' => 'tax_rule_id',
                'DppBruto' => 'gross_dpp',
                'PpnBruto' => 'gross_vat',
                'DppNetto' => 'net_dpp',
                'PpnNetto' => 'net_vat',
            ],
        ],
        'is_active' => true,
    ]);

    $template->forceFill([
        'consultant_approved_at' => $approved ? now() : null,
        'consultant_approved_by_name' => $approved ? 'Konsultan Pajak Uji' : null,
        'consultant_license_ref' => $approved ? 'KONS-POS10' : null,
    ])->save();

    return $template->refresh();
}

/**
 * @param  array<string, mixed>  $world
 */
function pos10DigunggungCsvTemplate(array $world, bool $approved = true): CoretaxExportTemplate
{
    $template = CoretaxExportTemplate::factory()->create([
        'company_id' => $world['company']->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_CSV,
        'xml_namespace' => null,
        'mapping_config' => [
            'delimiter' => ',',
            'include_bom' => false,
            'columns' => [
                ['header' => 'Kode Aturan Pajak', 'field' => 'tax_rule_id'],
                ['header' => 'DPP Bruto', 'field' => 'gross_dpp'],
                ['header' => 'PPN Bruto', 'field' => 'gross_vat'],
                ['header' => 'DPP Netto', 'field' => 'net_dpp'],
                ['header' => 'PPN Netto', 'field' => 'net_vat'],
            ],
        ],
        'is_active' => true,
    ]);

    $template->forceFill([
        'consultant_approved_at' => $approved ? now() : null,
        'consultant_approved_by_name' => $approved ? 'Konsultan Pajak Uji' : null,
        'consultant_license_ref' => $approved ? 'KONS-POS10' : null,
    ])->save();

    return $template->refresh();
}

/**
 * Pengguna API dengan izin Coretax dan employment pada satu cabang.
 *
 * @param  list<string>  $permissions
 */
function pos10ApiUser(Branch $branch, array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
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
 * Aturan PPN tambahan dengan tarif sama untuk skenario multi-rule.
 *
 * @param  array<string, mixed>  $world
 */
function pos10Rule(array $world, string $suffix): TaxRule
{
    return TaxRule::factory()->create([
        'company_id' => $world['company']->id,
        'tax_group_id' => $world['taxGroup']->id,
        'code' => 'PPN-POS10-' . $suffix . '-' . $world['company']->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => '11.0000',
        'dpp_basis_type' => 'full_price',
        'dpp_multiplier' => '0.91666667',
        'is_inclusive' => false,
        'is_withholding' => false,
        'account_id' => $world['vatAccount']->id,
        'effective_from' => '2025-01-01',
        'effective_to' => null,
        'is_active' => true,
        'consultant_approved_at' => now(),
    ]);
}

/**
 * Item pesanan dengan aturan pajak eksplisit (termasuk null untuk menguji gerbang U6).
 *
 * @param  array<string, mixed>  $world
 */
function pos10ItemWithRule(array $world, PosOrder $order, ?TaxRule $rule, string $dpp, string $tax): PosOrderItem
{
    return $order->items()->create([
        'product_id' => $world['product']->id,
        'unit_id' => $world['unit']->id,
        'quantity' => '1.00',
        'allocated_quantity' => '0.00',
        'shortage_quantity' => '0.00',
        'unit_price' => $dpp,
        'discount_amount' => '0.00',
        'tax_rule_id' => $rule?->id,
        'dpp_multiplier_snapshot' => '0.91666667',
        'dpp_amount' => $dpp,
        'tax_amount' => $tax,
        'line_total' => bcadd($dpp, $tax, 2),
        'unit_cost_snapshot' => '0.00',
        'lot_reconciliation_status' => PosOrderItem::LOT_NOT_APPLICABLE,
    ]);
}

function pos10RunJob(CoretaxExportBatch $batch): void
{
    $job = new GenerateCoretaxExportBatchJob($batch->id);

    try {
        $job->handle(
            app(CoretaxBatchDatasetResolver::class),
            app(CoretaxXmlExporter::class),
            app(CoretaxCsvExporter::class),
        );
    } catch (Throwable $exception) {
        $job->failed($exception);
    }
}

beforeEach(function (): void {
    Storage::fake(ExportStorage::privateDiskName());
});

// ---------------------------------------------------------------------------
// IssuePosTaxDocumentAction
// ---------------------------------------------------------------------------

test('digunggung menulis rincian pajak per item dengan snapshot DPP 8 desimal tanpa faktur pajak', function (): void {
    $world = pos10World();
    $order = pos10Order($world);
    $item = pos10Item($world, $order, '100000.00', '9166.67', '0.91666667');

    $result = app(IssuePosTaxDocumentAction::class)->execute($order);

    expect($result->tax_invoice_id)->toBeNull()
        ->and($result->tax_status)->toBe(PosOrder::TAX_STATUS_READY)
        ->and(TaxInvoice::query()->count())->toBe(0);

    $lines = TaxDocumentLine::query()
        ->where('taxable_type', PosOrder::class)
        ->where('taxable_id', $order->id)
        ->get();

    expect($lines)->toHaveCount(1);

    $line = $lines->first();
    expect($line->taxable_item_type)->toBe(PosOrderItem::class)
        ->and($line->taxable_item_id)->toBe($item->id)
        ->and($line->tax_rule_id)->toBe($world['taxRule']->id)
        ->and((string) $line->dpp_multiplier_snapshot)->toBe('0.91666667')
        ->and((string) $line->dpp_amount)->toBe('100000.00')
        ->and((string) $line->tax_amount)->toBe('9166.67')
        ->and((string) $line->tax_amount_idr)->toBe('9166.67');

    // Idempoten: pemanggilan ulang tidak menggandakan rincian.
    app(IssuePosTaxDocumentAction::class)->execute($order->refresh());

    expect(TaxDocumentLine::query()
        ->where('taxable_type', PosOrder::class)
        ->where('taxable_id', $order->id)
        ->count())->toBe(1);
});

test('B2B standard_tax_invoice menerbitkan Faktur Pajak keluaran dan menautkan pos_orders.tax_invoice_id', function (): void {
    $world = pos10World();
    $order = pos10Order($world, [
        'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
        'counterparty_name' => 'PT Pembeli Korporat',
        'counterparty_npwp_16' => '0123456789012345',
        'counterparty_nik' => null,
        'counterparty_nitku_22' => '0123456789012345678901',
        'counterparty_address' => 'Jl. Pajak No. 9',
    ]);
    pos10Item($world, $order, '200000.00', '22000.00');

    $result = app(IssuePosTaxDocumentAction::class)->execute($order);

    expect($result->tax_invoice_id)->not->toBeNull()
        ->and($result->tax_status)->toBe(PosOrder::TAX_STATUS_READY);

    $invoice = TaxInvoice::query()->findOrFail($result->tax_invoice_id);

    expect($invoice->direction)->toBe(TaxInvoice::DIRECTION_OUTPUT)
        ->and($invoice->document_kind)->toBe(TaxInvoice::KIND_FAKTUR_PAJAK)
        ->and($invoice->source_type)->toBe(PosOrder::class)
        ->and($invoice->source_id)->toBe($order->id)
        ->and($invoice->company_id)->toBe($world['company']->id)
        ->and((string) $invoice->dpp_idr)->toBe('200000.00')
        ->and((string) $invoice->ppn_idr)->toBe('22000.00')
        ->and($invoice->counterparty_npwp_16)->toBe('0123456789012345')
        ->and($invoice->counterparty_nitku_22)->toBe('0123456789012345678901');

    // Idempoten: tidak menerbitkan faktur kedua.
    app(IssuePosTaxDocumentAction::class)->execute($order->refresh());

    expect(TaxInvoice::query()->count())->toBe(1);
});

test('faktur B2B diekspor ke format resmi DJP dengan harga sebelum PPN dan diskon nota', function (array $rule, array $item, array $expected): void {
    $world = pos10World();
    $world['taxRule']->update($rule);
    $world['branch']->update(['npwp_16' => '0999999999999999']);
    $order = pos10Order($world, [
        'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
        'counterparty_name' => 'PT Pembeli Korporat',
        'counterparty_npwp_16' => '0123456789012345',
        'counterparty_nitku_22' => '0123456789012345000000',
    ]);
    $order->items()->create([
        'product_id' => $world['product']->id,
        'unit_id' => $world['unit']->id,
        'quantity' => '2.00',
        'allocated_quantity' => '0.00',
        'shortage_quantity' => '0.00',
        'discount_amount' => '0.00',
        'tax_rule_id' => $world['taxRule']->id,
        'dpp_multiplier_snapshot' => $rule['dpp_multiplier'],
        'unit_cost_snapshot' => '0.00',
        'lot_reconciliation_status' => PosOrderItem::LOT_NOT_APPLICABLE,
        ...$item,
    ]);

    $issued = app(IssuePosTaxDocumentAction::class)->execute($order);
    app(TransitionTaxInvoiceAction::class)->markReady(TaxInvoice::query()->findOrFail($issued->tax_invoice_id));

    $this->seed(CoretaxExportTemplateSeeder::class);
    $template = CoretaxExportTemplate::query()->where('export_type', CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML)->firstOrFail();
    $template->forceFill(['consultant_approved_at' => now()])->save();
    $batch = pos10Batch($world, $template);
    pos10RunJob($batch);
    $batch->refresh();

    expect($batch->error_message)->toBeNull()
        ->and($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED);

    $invoice = simplexml_load_string((string) Storage::disk($batch->storage_disk)->get($batch->storage_path))->ListOfTaxInvoice->TaxInvoice;

    expect((string) $invoice->RefDesc)->toBe($order->order_number)
        ->and((string) $invoice->TrxCode)->toBe('04')
        ->and(array_slice((array) $invoice->ListOfGoodService->GoodService, 4, 7))->toBe($expected);
})->with([
    'eksklusif 12% x 11/12 dengan diskon nota' => [
        ['rate_percent' => '12.0000', 'dpp_multiplier' => '0.91666667', 'is_inclusive' => false],
        ['unit_price' => '150000.00', 'dpp_amount' => '220000.00', 'tax_amount' => '26400.00', 'line_total' => '266400.00'],
        ['Price' => '150000', 'Qty' => '2', 'TotalDiscount' => '60000', 'TaxBase' => '240000', 'OtherTaxBase' => '220000', 'VATRate' => '12', 'VAT' => '26400'],
    ],
    'harga jual inklusif PPN 11%' => [
        ['rate_percent' => '11.0000', 'dpp_multiplier' => '1.00000000', 'is_inclusive' => true],
        ['unit_price' => '111000.00', 'dpp_amount' => '200000.00', 'tax_amount' => '22000.00', 'line_total' => '222000.00'],
        ['Price' => '100000', 'Qty' => '2', 'TotalDiscount' => '0', 'TaxBase' => '200000', 'OtherTaxBase' => '183333.33', 'VATRate' => '12', 'VAT' => '22000'],
    ],
]);

test('B2B menolak identitas pajak yang tidak lengkap', function (): void {
    $world = pos10World();
    $order = pos10Order($world, [
        'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
        'counterparty_name' => 'PT Tanpa NITKU',
        'counterparty_npwp_16' => '0123456789012345',
        'counterparty_nitku_22' => null,
    ]);
    pos10Item($world, $order);

    expect(fn () => app(IssuePosTaxDocumentAction::class)->execute($order))
        ->toThrow(ValidationException::class);

    expect(TaxInvoice::query()->count())->toBe(0);
});

test('B2B yang sync melewati PeriodClosing tidak gagal 422 dan ditandai pending_closed_period_review', function (): void {
    $world = pos10World();
    $order = pos10Order($world, [
        'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
        'counterparty_name' => 'PT Pembeli Terlambat',
        'counterparty_npwp_16' => '0123456789012345',
        'counterparty_nitku_22' => '0123456789012345678901',
        'transacted_at' => '2026-03-31 21:40:00',
    ]);
    pos10Item($world, $order);

    PeriodClosing::factory()->closed()->create([
        'company_id' => $world['company']->id,
        'fiscal_year_id' => $world['fiscalYear']->id,
        'closing_type' => 'monthly',
        'period_year' => 2026,
        'period_month' => 3,
    ]);

    $result = app(IssuePosTaxDocumentAction::class)->execute($order);

    expect($result->tax_status)->toBe(PosOrder::TAX_STATUS_PENDING_CLOSED_PERIOD_REVIEW)
        ->and($result->tax_invoice_id)->toBeNull()
        ->and(TaxInvoice::query()->count())->toBe(0);

    // Tanpa deferral eksplisit, periode tertutup tetap ditolak.
    expect(fn () => app(IssuePosTaxDocumentAction::class)->execute($order->refresh(), false))
        ->toThrow(ValidationException::class);
});

test('PosRefund atas pesanan B2B menerbitkan nota retur dan menautkannya', function (): void {
    $world = pos10World();
    $order = pos10Order($world, [
        'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
        'counterparty_name' => 'PT Pembeli Korporat',
        'counterparty_npwp_16' => '0123456789012345',
        'counterparty_nitku_22' => '0123456789012345678901',
    ]);
    pos10Item($world, $order, '200000.00', '22000.00');

    $issued = app(IssuePosTaxDocumentAction::class)->execute($order);
    $refund = pos10Refund($world, $issued, ['dpp_amount' => '20000.00', 'tax_amount' => '2200.00']);

    $result = app(IssuePosTaxDocumentAction::class)->execute($refund);

    expect($result->nota_retur_tax_invoice_id)->not->toBeNull();

    $notaRetur = TaxInvoice::query()->findOrFail($result->nota_retur_tax_invoice_id);

    expect($notaRetur->document_kind)->toBe(TaxInvoice::KIND_NOTA_RETUR)
        ->and($notaRetur->direction)->toBe(TaxInvoice::DIRECTION_OUTPUT)
        ->and($notaRetur->source_type)->toBe(PosRefund::class)
        ->and($notaRetur->source_id)->toBe($refund->id)
        ->and($notaRetur->replaced_tax_invoice_id)->toBe($issued->tax_invoice_id)
        ->and((string) $notaRetur->dpp_idr)->toBe('20000.00')
        ->and((string) $notaRetur->ppn_idr)->toBe('2200.00');
});

// ---------------------------------------------------------------------------
// CoretaxDigunggungDataset + Gerbang U6 + ekspor
// ---------------------------------------------------------------------------

test('dataset digunggung mengecualikan pesanan B2B dan menolak ekspor bila TaxRule belum U6', function (): void {
    $world = pos10World(['u6_approved' => false]);
    $digunggung = pos10Order($world);
    pos10Item($world, $digunggung, '100000.00', '11000.00');

    $b2b = pos10Order($world, [
        'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
        'counterparty_name' => 'PT Pembeli Korporat',
        'counterparty_npwp_16' => '0123456789012345',
        'counterparty_nitku_22' => '0123456789012345678901',
    ]);
    pos10Item($world, $b2b, '200000.00', '22000.00');
    $invoice = TaxInvoice::factory()->create([
        'branch_id' => $world['branch']->id,
        'company_id' => $world['company']->id,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'document_kind' => TaxInvoice::KIND_FAKTUR_PAJAK,
        'source_type' => PosOrder::class,
        'source_id' => $b2b->id,
        'tax_period_year' => 2026,
        'tax_period_month' => 3,
        'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
    ]);
    $b2b->forceFill(['tax_invoice_id' => $invoice->id, 'tax_status' => PosOrder::TAX_STATUS_READY])->save();

    $dataset = app(CoretaxDigunggungDataset::class);
    $aggregate = $dataset->aggregate($world['company']->id, $world['branch']->id, 2026, 3);

    expect($aggregate['rows'])->toHaveCount(1)
        ->and($aggregate['rows'][0]['gross_dpp'])->toBe('100000.00')
        ->and($aggregate['rows'][0]['gross_vat'])->toBe('11000.00');

    $template = pos10DigunggungTemplate($world, approved: true);
    $batch = pos10Batch($world, $template);
    $resolver = app(CoretaxBatchDatasetResolver::class);

    // TaxRule belum `consultant_approved_at`: gerbang U6 menolak baris agregasi array.
    try {
        $resolver->assertGate($batch, $template, $resolver->resolve($batch));
        $this->fail('Gerbang U6 seharusnya menolak TaxRule yang belum disetujui.');
    } catch (ApiErrorException $exception) {
        expect($exception->errorCode)->toBe('coretax_export.tax_rule_u6_required');
    }

    $world['taxRule']->forceFill(['consultant_approved_at' => now()])->save();

    $resolver->assertGate($batch, $template, $resolver->resolve($batch));

    expect(true)->toBeTrue();
});

test('ekspor batch digunggung menandai coretax_export_batch_id dan tax_status exported', function (): void {
    $world = pos10World();
    $order = pos10Order($world);
    pos10Item($world, $order, '100000.00', '11000.00');

    $template = pos10DigunggungTemplate($world, approved: true);
    $batch = pos10Batch($world, $template);

    pos10RunJob($batch);
    $batch->refresh();
    $order->refresh();

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED)
        ->and($batch->record_count)->toBe(1)
        ->and((string) $batch->total_dpp_idr)->toBe('100000.00')
        ->and((string) $batch->total_tax_idr)->toBe('11000.00')
        ->and($order->coretax_export_batch_id)->toBe($batch->id)
        ->and($order->tax_status)->toBe(PosOrder::TAX_STATUS_EXPORTED);

    expect(Storage::disk((string) $batch->storage_disk)->exists((string) $batch->storage_path))->toBeTrue();
});

test('retur digunggung lintas masa pajak dibatasi agar DPP agregat tidak negatif dan sisanya masuk pembetulan', function (): void {
    $world = pos10World();

    $february = pos10Order($world, ['transacted_at' => '2026-02-10 10:00:00']);
    $februaryItem = pos10Item($world, $february, '100000.00', '11000.00');

    $march = pos10Order($world, ['transacted_at' => '2026-03-10 10:00:00']);
    pos10Item($world, $march, '50000.00', '5500.00');

    $refund = pos10Refund($world, $february, [
        'refunded_at' => '2026-03-20 10:00:00',
        'dpp_amount' => '80000.00',
        'tax_amount' => '8800.00',
        'grand_total' => '88800.00',
    ]);
    $refund->items()->create([
        'pos_order_item_id' => $februaryItem->id,
        'product_id' => $world['product']->id,
        'quantity' => '1.00',
        'dpp_amount' => '80000.00',
        'tax_amount' => '8800.00',
        'line_total' => '88800.00',
    ]);

    $aggregate = app(CoretaxDigunggungDataset::class)
        ->aggregate($world['company']->id, $world['branch']->id, 2026, 3);

    expect($aggregate['rows'])->toHaveCount(1);

    $row = $aggregate['rows'][0];
    expect($row['gross_dpp'])->toBe('50000.00')
        ->and($row['refund_dpp'])->toBe('50000.00')
        ->and($row['net_dpp'])->toBe('0.00')
        ->and($row['net_vat'])->toBe('0.00')
        ->and($row['carry_to_amendment_amount'])->toBe('30000.00');
});

// ---------------------------------------------------------------------------
// TaxReconciliationReportAction
// ---------------------------------------------------------------------------

test('laporan rekonsiliasi memuat PPN digunggung dan selisih waktu GL vs SPT tanpa double count B2B', function (): void {
    $world = pos10World();

    // Omzet digunggung Maret disetor pajaknya di SPT Maret, tetapi GL bergeser ke April.
    $digunggung = pos10Order($world, [
        'transacted_at' => '2026-03-31 21:40:00',
        'effective_posting_date' => '2026-04-01',
    ]);
    $digunggungItem = pos10Item($world, $digunggung, '100000.00', '11000.00');

    // Retur pada masa pajak yang sama mengurangi agregasi Maret.
    $refund = pos10Refund($world, $digunggung, [
        'refunded_at' => '2026-03-31 22:10:00',
        'dpp_amount' => '20000.00',
        'tax_amount' => '2200.00',
        'grand_total' => '22200.00',
    ]);
    $refund->items()->create([
        'pos_order_item_id' => $digunggungItem->id,
        'product_id' => $world['product']->id,
        'quantity' => '1.00',
        'dpp_amount' => '20000.00',
        'tax_amount' => '2200.00',
        'line_total' => '22200.00',
    ]);

    // Pesanan B2B menerbitkan Faktur Pajak individual; tidak boleh ikut agregasi digunggung.
    $b2b = pos10Order($world, [
        'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
        'counterparty_name' => 'PT Pembeli Korporat',
        'counterparty_npwp_16' => '0123456789012345',
        'counterparty_nitku_22' => '0123456789012345678901',
        'transacted_at' => '2026-03-15 10:00:00',
    ]);
    pos10Item($world, $b2b, '200000.00', '22000.00');
    app(IssuePosTaxDocumentAction::class)->execute($b2b);

    $march = app(TaxReconciliationReportAction::class)
        ->execute($world['branch']->id, 2026, 3, $world['company']->id);

    expect($march['vat_output_digunggung']['gross_dpp'])->toBe('100000.00')
        ->and($march['vat_output_digunggung']['gross_vat'])->toBe('11000.00')
        ->and($march['vat_output_digunggung']['refund_dpp'])->toBe('20000.00')
        ->and($march['vat_output_digunggung']['refund_vat'])->toBe('2200.00')
        ->and($march['vat_output_digunggung']['net_dpp'])->toBe('80000.00')
        ->and($march['vat_output_digunggung']['net_vat'])->toBe('8800.00')
        ->and($march['vat_output_digunggung']['gl_vs_spt_timing_difference_vat'])->toBe('11000.00')
        // PPN keluaran reguler hanya faktur B2B; digunggung tidak dihitung dua kali.
        ->and($march['vat_output']['ppn'])->toBe('22000.00')
        ->and($march['vat_output']['dpp'])->toBe('200000.00');

    $april = app(TaxReconciliationReportAction::class)
        ->execute($world['branch']->id, 2026, 4, $world['company']->id);

    expect($april['vat_output_digunggung']['gross_dpp'])->toBe('0.00')
        ->and($april['vat_output_digunggung']['gl_vs_spt_timing_difference_vat'])->toBe('-11000.00');
});

// ---------------------------------------------------------------------------
// Gate Review oracle: endpoint API, gerbang U6 null-rule, klaim atomik, dan paritas laporan
// ---------------------------------------------------------------------------

test('POST /api/coretax-exports menerima batch vat_digunggung_xml dan vat_digunggung_csv end-to-end', function (): void {
    $world = pos10World();
    $order = pos10Order($world);
    pos10Item($world, $order, '100000.00', '11000.00');

    Sanctum::actingAs(pos10ApiUser($world['branch'], ['coretax_export', 'coretax_export.create']), ['*']);

    $xmlTemplate = pos10DigunggungTemplate($world, approved: true);

    $xmlResponse = postJson('/api/coretax-exports', [
        'branch_id' => $world['branch']->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML,
        'coretax_export_template_id' => $xmlTemplate->ulid,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => false,
    ])->assertStatus(202);

    $xmlBatch = CoretaxExportBatch::query()->where('ulid', $xmlResponse->json('data.ulid'))->firstOrFail();

    expect($xmlBatch->export_type)->toBe(CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML);

    pos10RunJob($xmlBatch);
    $xmlBatch->refresh();
    $order->refresh();

    expect($xmlBatch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED)
        ->and($xmlBatch->record_count)->toBe(1)
        ->and((string) $xmlBatch->total_dpp_idr)->toBe('100000.00')
        ->and((string) $xmlBatch->total_tax_idr)->toBe('11000.00')
        ->and($order->coretax_export_batch_id)->toBe($xmlBatch->id)
        ->and($order->tax_status)->toBe(PosOrder::TAX_STATUS_EXPORTED);

    $xml = Storage::disk((string) $xmlBatch->storage_disk)->get((string) $xmlBatch->storage_path);

    expect($xml)->toContain('<FakturPajakDigunggung>')
        ->and($xml)->toContain('<PpnNetto>11000.00</PpnNetto>');

    // Gelombang kedua: CSV pada periode yang sama hanya memuat pesanan yang belum diklaim.
    $secondOrder = pos10Order($world);
    pos10Item($world, $secondOrder, '50000.00', '5500.00');

    $csvTemplate = pos10DigunggungCsvTemplate($world, approved: true);

    $csvResponse = postJson('/api/coretax-exports', [
        'branch_id' => $world['branch']->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_CSV,
        'coretax_export_template_id' => $csvTemplate->ulid,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => false,
    ])->assertStatus(202);

    $csvBatch = CoretaxExportBatch::query()->where('ulid', $csvResponse->json('data.ulid'))->firstOrFail();

    pos10RunJob($csvBatch);
    $csvBatch->refresh();

    $csv = Storage::disk((string) $csvBatch->storage_disk)->get((string) $csvBatch->storage_path);

    expect($csvBatch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED)
        ->and($csv)->toContain('Kode Aturan Pajak')
        ->and($csv)->toContain('50000.00,5500.00');
});

test('item digunggung dengan tax_rule_id null ditolak gerbang U6 dan pesanan tidak diklaim', function (): void {
    $world = pos10World();
    $order = pos10Order($world);
    pos10ItemWithRule($world, $order, null, '100000.00', '11000.00');

    $dataset = app(CoretaxDigunggungDataset::class);
    $aggregate = $dataset->aggregate($world['company']->id, $world['branch']->id, 2026, 3);

    expect($aggregate['rows'])->toHaveCount(1)
        ->and($aggregate['rows'][0]['tax_rule_id'])->toBe(0)
        ->and($aggregate['rows'][0]['tax_rule_approved'])->toBeFalse();

    $template = pos10DigunggungTemplate($world, approved: true);
    $batch = pos10Batch($world, $template);

    pos10RunJob($batch);
    $batch->refresh();
    $order->refresh();

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and((string) $batch->error_message)->toContain('has not been approved by the external tax consultant (U6)')
        ->and($order->coretax_export_batch_id)->toBeNull()
        ->and($order->tax_status)->not->toBe(PosOrder::TAX_STATUS_EXPORTED);
});

test('refund header-only multi TaxRule dialokasikan proporsional terhadap nilai retur awal', function (): void {
    $world = pos10World();
    $ruleB = pos10Rule($world, 'B');
    $ruleC = pos10Rule($world, 'C');

    $order = pos10Order($world);
    pos10ItemWithRule($world, $order, $world['taxRule'], '50000.00', '5500.00');
    pos10ItemWithRule($world, $order, $ruleB, '30000.00', '3300.00');
    pos10ItemWithRule($world, $order, $ruleC, '20000.00', '2200.00');

    // Tanpa rincian item: alokasi memakai bobot DPP item pesanan asal (50% / 30% / 20%).
    pos10Refund($world, $order, [
        'dpp_amount' => '30000.00',
        'tax_amount' => '3300.00',
        'grand_total' => '33300.00',
    ]);

    $rows = collect(app(CoretaxDigunggungDataset::class)
        ->aggregate($world['company']->id, $world['branch']->id, 2026, 3)['rows'])
        ->keyBy('tax_rule_id');

    expect($rows[$world['taxRule']->id]['refund_dpp'])->toBe('15000.00')
        ->and($rows[$world['taxRule']->id]['refund_vat'])->toBe('1650.00')
        ->and($rows[$ruleB->id]['refund_dpp'])->toBe('9000.00')
        ->and($rows[$ruleB->id]['refund_vat'])->toBe('990.00')
        ->and($rows[$ruleC->id]['refund_dpp'])->toBe('6000.00')
        ->and($rows[$ruleC->id]['refund_vat'])->toBe('660.00')
        ->and($rows[$ruleC->id]['net_dpp'])->toBe('14000.00');
});

test('refund 100 persen carry-over tidak diklaim, tidak menghasilkan baris ekspor, dan carry tampil di laporan', function (): void {
    $world = pos10World();

    $february = pos10Order($world, ['transacted_at' => '2026-02-10 10:00:00']);
    $februaryItem = pos10Item($world, $february, '100000.00', '11000.00');

    $refund = pos10Refund($world, $february, [
        'refunded_at' => '2026-03-20 10:00:00',
        'dpp_amount' => '40000.00',
        'tax_amount' => '4400.00',
        'grand_total' => '44400.00',
    ]);
    $refund->items()->create([
        'pos_order_item_id' => $februaryItem->id,
        'product_id' => $world['product']->id,
        'quantity' => '1.00',
        'dpp_amount' => '40000.00',
        'tax_amount' => '4400.00',
        'line_total' => '44400.00',
    ]);

    $dataset = app(CoretaxDigunggungDataset::class);
    $aggregate = $dataset->aggregate($world['company']->id, $world['branch']->id, 2026, 3);

    expect($aggregate['refund_ids'])->toBe([])
        ->and($aggregate['rows'])->toHaveCount(1)
        ->and($aggregate['rows'][0]['carry_to_amendment_amount'])->toBe('40000.00')
        ->and($aggregate['rows'][0]['net_dpp'])->toBe('0.00')
        ->and($aggregate['rows'][0]['net_vat'])->toBe('0.00');

    $template = pos10DigunggungTemplate($world, approved: true);
    $batch = pos10Batch($world, $template);

    expect($dataset->rows($batch))->toHaveCount(0);

    pos10RunJob($batch);
    $batch->refresh();
    $refund->refresh();

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($refund->coretax_export_batch_id)->toBeNull();

    $march = app(TaxReconciliationReportAction::class)->execute($world['branch']->id, 2026, 3, $world['company']->id);

    expect($march['vat_output_digunggung']['carry_to_amendment_amount'])->toBe('40000.00')
        ->and($march['vat_output_digunggung']['net_vat'])->toBe('0.00');
});

test('pembulatan PPN retur tidak membuat net_vat negatif dan refund tetap diklaim', function (): void {
    $world = pos10World();
    $order = pos10Order($world);
    $item = pos10Item($world, $order, '100000.00', '11000.00');

    $refund = pos10Refund($world, $order, [
        'dpp_amount' => '100000.00',
        'tax_amount' => '11000.01',
        'grand_total' => '111000.01',
    ]);
    $refund->items()->create([
        'pos_order_item_id' => $item->id,
        'product_id' => $world['product']->id,
        'quantity' => '1.00',
        'dpp_amount' => '100000.00',
        'tax_amount' => '11000.01',
        'line_total' => '111000.01',
    ]);

    $aggregate = app(CoretaxDigunggungDataset::class)
        ->aggregate($world['company']->id, $world['branch']->id, 2026, 3);

    expect($aggregate['rows'][0]['net_vat'])->toBe('0.00')
        ->and($aggregate['refund_ids'])->toBe([$refund->id]);
});

test('batch gagal setelah klaim melepas coretax_export_batch_id pesanan', function (): void {
    $world = pos10World();
    $order = pos10Order($world);
    pos10Item($world, $order, '100000.00', '11000.00');

    $template = pos10DigunggungTemplate($world, approved: true);
    $template->forceFill(['mapping_config' => []])->save();

    $batch = pos10Batch($world, $template);

    pos10RunJob($batch);
    $batch->refresh();
    $order->refresh();

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and((string) $batch->error_message)->toBe('Pembuatan berkas ekspor gagal. Hubungi administrator.')
        ->and($order->coretax_export_batch_id)->toBeNull()
        ->and($order->tax_status)->not->toBe(PosOrder::TAX_STATUS_EXPORTED);
});

test('pesanan digunggung terlambat setelah batch selesai berstatus amendment_draft', function (): void {
    $world = pos10World();
    $first = pos10Order($world);
    pos10Item($world, $first, '100000.00', '11000.00');

    $template = pos10DigunggungTemplate($world, approved: true);
    $batch = pos10Batch($world, $template);

    pos10RunJob($batch);
    expect($batch->refresh()->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED);

    $late = pos10Order($world);
    pos10Item($world, $late, '50000.00', '5500.00');

    $result = app(IssuePosTaxDocumentAction::class)->execute($late);

    expect($result->tax_status)->toBe(PosOrder::TAX_STATUS_AMENDMENT_DRAFT)
        ->and($result->coretax_export_batch_id)->toBeNull();
});

test('B2B menerima NIK 16 digit sebagai identitas pembeli', function (): void {
    $world = pos10World();
    $order = pos10Order($world, [
        'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
        'counterparty_name' => 'Budi Santoso',
        'counterparty_npwp_16' => null,
        'counterparty_nik' => '3201234567890123',
        'counterparty_nitku_22' => '3201234567890123000001',
    ]);
    pos10Item($world, $order, '200000.00', '22000.00');

    $result = app(IssuePosTaxDocumentAction::class)->execute($order);
    $invoice = TaxInvoice::query()->findOrFail($result->tax_invoice_id);

    expect($invoice->counterparty_nik)->toBe('3201234567890123')
        ->and($invoice->counterparty_npwp_16)->toBeNull()
        ->and($invoice->counterparty_name)->toBe('Budi Santoso');
});

test('nota retur B2B pada periode tutup ditunda tanpa 422 saat deferral diizinkan', function (): void {
    $world = pos10World();
    $order = pos10Order($world, [
        'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
        'counterparty_name' => 'PT Pembeli Korporat',
        'counterparty_npwp_16' => '0123456789012345',
        'counterparty_nitku_22' => '0123456789012345678901',
        'transacted_at' => '2026-03-10 10:00:00',
    ]);
    pos10Item($world, $order, '200000.00', '22000.00');

    $issued = app(IssuePosTaxDocumentAction::class)->execute($order);
    expect($issued->tax_invoice_id)->not->toBeNull();

    PeriodClosing::factory()->closed()->create([
        'company_id' => $world['company']->id,
        'fiscal_year_id' => $world['fiscalYear']->id,
        'closing_type' => 'monthly',
        'period_year' => 2026,
        'period_month' => 3,
    ]);

    $refund = pos10Refund($world, $issued, ['refunded_at' => '2026-03-20 10:00:00']);

    $deferred = app(IssuePosTaxDocumentAction::class)->execute($refund);

    expect($deferred->nota_retur_tax_invoice_id)->toBeNull()
        ->and(TaxInvoice::query()->where('document_kind', TaxInvoice::KIND_NOTA_RETUR)->count())->toBe(0);

    expect(fn () => app(IssuePosTaxDocumentAction::class)->execute($refund->refresh(), false))
        ->toThrow(ValidationException::class);
});

test('pesanan open bill dan batal ditolak sebelum dokumen pajak diterbitkan', function (): void {
    $world = pos10World();

    $openBill = pos10Order($world, ['status' => PosOrder::STATUS_OPEN_BILL]);
    pos10Item($world, $openBill);

    expect(fn () => app(IssuePosTaxDocumentAction::class)->execute($openBill))
        ->toThrow(ValidationException::class);

    expect(TaxInvoice::query()->count())->toBe(0)
        ->and(TaxDocumentLine::query()->where('taxable_type', PosOrder::class)->count())->toBe(0);

    $cancelled = pos10Order($world, ['status' => PosOrder::STATUS_CANCELLED]);
    pos10Item($world, $cancelled);

    expect(fn () => app(IssuePosTaxDocumentAction::class)->execute($cancelled))
        ->toThrow(ValidationException::class);
});

test('vat_summary memasukkan PPN digunggung dan timing difference memuat retur lintas periode', function (): void {
    $world = pos10World();

    $february = pos10Order($world, ['transacted_at' => '2026-02-10 10:00:00']);
    $februaryItem = pos10Item($world, $february, '100000.00', '11000.00');

    $march = pos10Order($world, ['transacted_at' => '2026-03-10 10:00:00']);
    pos10Item($world, $march, '100000.00', '11000.00');

    // Retur masa pajak Maret atas omzet Februari, tetapi GL bergeser ke April.
    $refund = pos10Refund($world, $february, [
        'refunded_at' => '2026-03-31 10:00:00',
        'dpp_amount' => '20000.00',
        'tax_amount' => '2200.00',
        'grand_total' => '22200.00',
    ]);
    $refund->forceFill(['effective_posting_date' => '2026-04-02'])->save();
    $refund->items()->create([
        'pos_order_item_id' => $februaryItem->id,
        'product_id' => $world['product']->id,
        'quantity' => '1.00',
        'dpp_amount' => '20000.00',
        'tax_amount' => '2200.00',
        'line_total' => '22200.00',
    ]);

    $report = app(TaxReconciliationReportAction::class)
        ->execute($world['branch']->id, 2026, 3, $world['company']->id);

    expect($report['vat_output_digunggung']['net_vat'])->toBe('8800.00')
        ->and($report['vat_output_digunggung']['spt_vat_posted_in_other_gl_period'])->toBe('-2200.00')
        ->and($report['vat_output_digunggung']['gl_vs_spt_timing_difference_vat'])->toBe('-2200.00')
        ->and($report['vat_summary']['net_ppn_payable_idr'])->toBe('8800.00')
        ->and($report['vat_summary']['position'])->toBe('kurang_bayar');

    $april = app(TaxReconciliationReportAction::class)
        ->execute($world['branch']->id, 2026, 4, $world['company']->id);

    expect($april['vat_output_digunggung']['gl_vat_from_other_spt_period'])->toBe('-2200.00')
        ->and($april['vat_output_digunggung']['gl_vs_spt_timing_difference_vat'])->toBe('2200.00');
});
