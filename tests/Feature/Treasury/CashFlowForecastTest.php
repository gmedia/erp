<?php

use App\Exports\CashFlowForecastExport;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CashFlowForecastAdjustment;
use App\Models\CoaVersion;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Permission;
use App\Models\PurchaseOrder;
use App\Models\RecurringJournal;
use App\Models\RecurringJournalLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Treasury\CashFlowForecastService;
use App\Support\ExportStorage;
use Database\Seeders\CashFlowForecastAdjustmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Excel as ExcelFormat;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('treasury');

const CFF_AS_OF = '2026-06-01';

/** Izin lengkap: baca + buat/ubah/hapus penyesuaian + ekspor. */
const CFF_FULL = [
    'cash_flow_forecast_report',
    'cash_flow_forecast_report.create',
    'cash_flow_forecast_report.edit',
    'cash_flow_forecast_report.delete',
    'cash_flow_forecast_report.export',
];

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse(CFF_AS_OF)->setTime(9, 0));

    // Pengguna lintas-cabang (tanpa pembatasan) untuk endpoint laporan; tes isolasi login ulang sendiri.
    Sanctum::actingAs(cffUser(null), ['*']);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Pengguna dengan izin forecast. $branchId null = tanpa pembatasan cabang.
 *
 * @param  list<string>  $permissions
 */
function cffUser(?int $branchId, array $permissions = CFF_FULL): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branchId !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branchId,
            'department_id' => null,
            'position_id' => null,
        ]);
    }

    $ids = [];

    // Strict branch scope: pengguna tanpa cabang hanya boleh melihat lintas cabang bila punya `view_all_branches`.
    if ($branchId === null) {
        $permissions = [...$permissions, 'view_all_branches'];
    }

    foreach ($permissions as $name) {
        $ids[] = Permission::query()->firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-', '_'], ' ', $name))],
        )->id;
    }

    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Akun kas (is_cash_flow) atau non-kas milik COA mandiri.
 */
function cffAccount(bool $isCashFlow): Account
{
    return Account::factory()->create([
        'coa_version_id' => CoaVersion::factory()->create()->id,
        'code' => 'CFF-' . uniqid(),
        'type' => $isCashFlow ? 'asset' : 'expense',
        'normal_balance' => 'debit',
        'is_cash_flow' => $isCashFlow,
    ]);
}

function cffFiscalYear(): FiscalYear
{
    return FiscalYear::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
}

/**
 * Jurnal posted dengan satu baris debit/kredit pada akun kas.
 */
function cffPostedLine(Account $account, string $date, string $debit, string $credit, ?int $branchId = null, ?string $reference = null): void
{
    $entry = JournalEntry::factory()->create([
        'fiscal_year_id' => cffFiscalYear()->id,
        'entry_date' => $date,
        'status' => 'posted',
        'reference' => $reference,
        'branch_id' => $branchId,
    ]);

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $entry->id,
        'account_id' => $account->id,
        'branch_id' => $branchId,
        'debit' => $debit,
        'credit' => $credit,
    ]);
}

function cffInvoice(int $branchId, string $dueDate, string $amountDue, string $currency = 'IDR', string $rate = '1.000000', string $status = 'sent'): CustomerInvoice
{
    return CustomerInvoice::factory()->create([
        'branch_id' => $branchId,
        'customer_id' => Customer::factory()->create()->id,
        'fiscal_year_id' => cffFiscalYear()->id,
        'invoice_date' => '2026-05-15',
        'due_date' => $dueDate,
        'currency' => $currency,
        'exchange_rate' => $rate,
        'grand_total' => $amountDue,
        'amount_received' => '0.00',
        'amount_due' => $amountDue,
        'status' => $status,
    ]);
}

function cffBill(int $branchId, string $dueDate, string $amountDue, ?int $purchaseOrderId = null, ?string $grandTotal = null): SupplierBill
{
    return SupplierBill::factory()->create([
        'branch_id' => $branchId,
        'supplier_id' => Supplier::factory()->create()->id,
        'fiscal_year_id' => cffFiscalYear()->id,
        'bill_date' => '2026-05-20',
        'due_date' => $dueDate,
        'currency' => 'IDR',
        'grand_total' => $grandTotal ?? $amountDue,
        'amount_paid' => '0.00',
        'amount_due' => $amountDue,
        'status' => 'confirmed',
        'purchase_order_id' => $purchaseOrderId,
    ]);
}

/**
 * Pabrik penyesuaian manual (mengurangi duplikasi blok create di banyak test).
 *
 * @param  array<string, mixed>  $overrides
 */
function cffAdjustment(?int $branchId, array $overrides = []): CashFlowForecastAdjustment
{
    return CashFlowForecastAdjustment::query()->create(array_merge([
        'branch_id' => $branchId,
        'scenario' => 'base',
        'direction' => 'outflow',
        'category' => 'other',
        'expected_date' => '2026-06-15',
        'currency' => 'IDR',
        'amount' => '100000.00',
        'description' => 'Biaya operasional',
        'is_active' => true,
    ], $overrides));
}

/**
 * Payload store penyesuaian yang valid.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function cffPayload(array $overrides = []): array
{
    return array_merge([
        'scenario' => 'base',
        'direction' => 'outflow',
        'category' => 'capex',
        'expected_date' => '2026-06-20',
        'amount' => '1000.00',
        'description' => 'Pembelian kendaraan operasional',
    ], $overrides);
}

/**
 * Total satu kolom (inflows/outflows) seluruh bucket.
 */
function cffTotal(array $data, string $column): string
{
    return collect($data['buckets'])->reduce(
        fn (string $carry, array $bucket): string => bcadd($carry, $bucket[$column], 2),
        '0.00',
    );
}

/**
 * Nilai tunggal BCMath dibandingkan sebagai string (tanpa float).
 */
function cffBucket(array $response, int $index): array
{
    return $response['data']['buckets'][$index];
}

// ---------------------------------------------------------------------------
// Saldo kas & saldo awal
// ---------------------------------------------------------------------------

it('getCashBalanceAsOf menjumlahkan mutasi posted kas hingga tanggal as_of (BCMath)', function () {
    $kas = cffAccount(true);
    $service = app(CashFlowForecastService::class);

    cffPostedLine($kas, '2026-02-10', '1000000.00', '0.00');
    cffPostedLine($kas, '2026-05-31', '0.00', '250000.50');
    cffPostedLine($kas, '2026-06-02', '999999.00', '0.00'); // setelah as_of: diabaikan

    expect($service->getCashBalanceAsOf(CFF_AS_OF))->toBe('749999.50');
});

it('getCashBalanceAsOf mengecualikan jurnal saldo awal OPENING-FY lintas tahun buku', function () {
    $kas = cffAccount(true);
    $service = app(CashFlowForecastService::class);

    cffPostedLine($kas, '2026-01-01', '5000000.00', '0.00', null, 'OPENING-FY-2026');
    cffPostedLine($kas, '2026-03-01', '100000.00', '0.00');

    expect($service->getCashBalanceAsOf(CFF_AS_OF))->toBe('100000.00');
});

it('getCashBalanceAsOf mengabaikan jurnal draft dan akun non-kas', function () {
    $kas = cffAccount(true);
    $nonKas = cffAccount(false);
    $service = app(CashFlowForecastService::class);

    $draft = JournalEntry::factory()->create([
        'fiscal_year_id' => cffFiscalYear()->id,
        'entry_date' => '2026-03-01',
        'status' => 'draft',
    ]);
    JournalEntryLine::factory()->create([
        'journal_entry_id' => $draft->id,
        'account_id' => $kas->id,
        'debit' => '700000.00',
        'credit' => '0.00',
    ]);
    cffPostedLine($nonKas, '2026-03-01', '400000.00', '0.00');

    expect($service->getCashBalanceAsOf(CFF_AS_OF))->toBe('0.00');
});

it('getCashBalanceAsOf memfilter baris per cabang bila branch_id diberikan', function () {
    $kas = cffAccount(true);
    $cabangA = Branch::factory()->create();
    $cabangB = Branch::factory()->create();
    $service = app(CashFlowForecastService::class);

    cffPostedLine($kas, '2026-03-01', '300000.00', '0.00', $cabangA->id);
    cffPostedLine($kas, '2026-03-01', '700000.00', '0.00', $cabangB->id);

    expect($service->getCashBalanceAsOf(CFF_AS_OF, $cabangA->id))->toBe('300000.00')
        ->and($service->getCashBalanceAsOf(CFF_AS_OF))->toBe('1000000.00');
});

// ---------------------------------------------------------------------------
// Bucket mingguan & bulanan, horizon
// ---------------------------------------------------------------------------

it('membuat bucket mingguan sesuai horizon 30/60/90/180 hari', function (int $horizon, int $expectedBuckets) {
    $response = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . "&horizon_days={$horizon}&granularity=weekly");
    $response->assertOk();

    expect($response->json('data.buckets'))->toHaveCount($expectedBuckets)
        ->and($response->json('data.buckets.0.period_start'))->toBe(CFF_AS_OF)
        ->and(cffBucket($response->json(), $expectedBuckets - 1)['period_end'])->toBe(Carbon::parse(CFF_AS_OF)->addDays($horizon)->toDateString());
})->with([
    'horizon 30' => [30, 5],
    'horizon 60' => [60, 9],
    'horizon 90' => [90, 13],
    'horizon 180' => [180, 26],
]);

it('membuat bucket bulanan dan menolak horizon di luar daftar', function () {
    $monthly = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=90&granularity=monthly');
    $monthly->assertOk();

    expect($monthly->json('data.granularity'))->toBe('monthly')
        ->and($monthly->json('data.buckets.0.label'))->toBe('M1')
        ->and($monthly->json('data.buckets.0.period_end'))->toBe('2026-06-30');

    getJson('/api/reports/cash-flow-forecast?horizon_days=45')->assertStatus(422);
    getJson('/api/reports/cash-flow-forecast?granularity=daily')->assertStatus(422);
    getJson('/api/reports/cash-flow-forecast?scenario=extreme')->assertStatus(422);
});

// ---------------------------------------------------------------------------
// Sumber arus kas: de-duplikasi, milestone, recurring, FX
// ---------------------------------------------------------------------------

it('de-duplikasi: sisa SO dikurangi tagihan terbit dan milestone tanpa tanggal masuk unscheduled', function () {
    $branch = Branch::factory()->create();
    $customer = Customer::factory()->create();
    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'status' => SalesOrder::STATUS_PARTIALLY_BILLED,
        'billing_mode' => SalesOrder::BILLING_MODE_STANDARD,
        'expected_delivery_date' => '2026-06-20',
        'grand_total' => '1000000.00',
        'billed_amount' => '400000.00',
    ]);

    $response = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id);
    $response->assertOk();

    $soRows = collect($response->json('data.drilldown_items'))->where('source', CashFlowForecastService::SOURCE_SALES_ORDER);
    expect($soRows)->toHaveCount(1)
        ->and($soRows->first()['amount_idr'])->toBe('600000.00');

    // Milestone pending tanpa invoice dan tanpa tanggal: wajib ke unscheduled, bukan bucket.
    $milestoneOrder = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'status' => SalesOrder::STATUS_CONFIRMED,
        'billing_mode' => SalesOrder::BILLING_MODE_MILESTONE,
        'expected_delivery_date' => null,
        'grand_total' => '500000.00',
        'billed_amount' => '0.00',
    ]);
    SalesOrderBillingMilestone::factory()->create([
        'sales_order_id' => $milestoneOrder->id,
        'branch_id' => $branch->id,
        'sequence' => 1,
        'amount' => '250000.00',
        'status' => SalesOrderBillingMilestone::STATUS_PENDING,
        'customer_invoice_id' => null,
    ]);

    $withMilestone = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id);
    $withMilestone->assertOk();

    expect(collect($withMilestone->json('data.unscheduled_items'))->where('source', CashFlowForecastService::SOURCE_SALES_MILESTONE))
        ->toHaveCount(1)
        ->and(collect($withMilestone->json('data.unscheduled_items'))->first()['amount_idr'])->toBe('250000.00');
});

it('de-duplikasi PO vs SupplierBill: sisa PO = grand_total dikurangi tagihan yang sudah dibuat', function () {
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $po = PurchaseOrder::factory()->create([
        'warehouse_id' => $warehouse->id,
        'supplier_id' => Supplier::factory()->create()->id,
        'status' => 'confirmed',
        'order_date' => '2026-05-25',
        'expected_delivery_date' => '2026-06-10',
        'currency' => 'IDR',
        'grand_total' => '2000000.00',
    ]);

    cffBill($branch->id, '2026-06-15', '1500000.00', $po->id, '1500000.00');

    $response = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id);
    $response->assertOk();

    $poRows = collect($response->json('data.drilldown_items'))->where('source', CashFlowForecastService::SOURCE_PURCHASE_ORDER);
    expect($poRows)->toHaveCount(1)
        ->and($poRows->first()['amount_idr'])->toBe('500000.00');
});

it('jurnal berulang: hanya baris akun kas; depresiasi non-kas diabaikan dan template cabang difilter', function () {
    $branch = Branch::factory()->create();
    $kas = cffAccount(true);
    $depresiasi = cffAccount(false);
    $fy = cffFiscalYear();

    $template = RecurringJournal::factory()->create([
        'fiscal_year_id' => $fy->id,
        'name' => 'Sewa Gedung Kantor Pusat',
        'frequency' => 'monthly',
        'next_run_date' => '2026-06-05',
        'end_date' => null,
        'is_active' => true,
    ]);

    RecurringJournalLine::factory()->create([
        'recurring_journal_id' => $template->id,
        'account_id' => $kas->id,
        'branch_id' => $branch->id,
        'debit' => '0.00',
        'credit' => '3000000.00',
    ]);
    RecurringJournalLine::factory()->create([
        'recurring_journal_id' => $template->id,
        'account_id' => $depresiasi->id,
        'branch_id' => $branch->id,
        'debit' => '0.00',
        'credit' => '900000.00',
    ]);

    $response = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id);
    $response->assertOk();

    $rj = collect($response->json('data.drilldown_items'))->where('source', CashFlowForecastService::SOURCE_RECURRING_JOURNAL);

    // Hanya satu kejadian (5 Juni) dalam 30 hari dan hanya baris kas 3.000.000; depresiasi tidak masuk.
    expect($rj)->toHaveCount(1)
        ->and($rj->first()['amount_idr'])->toBe('3000000.00')
        ->and($rj->first()['direction'])->toBe('outflow');
});

it('konversi USD ke IDR memakai kurs komersial PSAK 10 terbaru <= as_of (BCMath, tanpa float)', function () {
    $branch = Branch::factory()->create();

    // Kurs global milik perusahaan cabang (resolver mengisolasi per perusahaan).
    ExchangeRate::factory()->create([
        'from_currency' => 'USD',
        'to_currency' => 'IDR',
        'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
        'rate' => '15800.000000',
        'effective_from' => '2026-05-01',
        'effective_to' => null,
        'branch_id' => null,
        'company_id' => $branch->company_id,
    ]);

    cffInvoice($branch->id, '2026-06-10', '100.00', 'USD', '15000.000000');

    $response = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id);
    $response->assertOk();

    $row = collect($response->json('data.drilldown_items'))->first();

    expect($row['amount_idr'])->toBe('1580000.00')
        ->and($row['rate'])->toBe('15800.000000')
        ->and($row['rate_source'])->toBe('market_psak10');
});

it('konversi valas memakai exchange_rate dokumen bila kurs pasar belum ada', function () {
    $branch = Branch::factory()->create();
    cffInvoice($branch->id, '2026-06-10', '100.00', 'USD', '15000.000000');

    $response = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id);
    $response->assertOk();

    $row = collect($response->json('data.drilldown_items'))->first();

    expect($row['amount_idr'])->toBe('1500000.00')
        ->and($row['rate_source'])->toBe('document');
});

// ---------------------------------------------------------------------------
// Skenario & shortfall
// ---------------------------------------------------------------------------

it('membandingkan tiga skenario dengan koefisien terdokumentasi dan menunda AR pada pessimistic', function () {
    $branch = Branch::factory()->create();
    cffInvoice($branch->id, '2026-06-10', '1000000.00');
    cffBill($branch->id, '2026-06-12', '400000.00');

    $base = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id . '&scenario=base')->json('data');
    $optimistic = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id . '&scenario=optimistic')->json('data');
    $pessimistic = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id . '&scenario=pessimistic')->json('data');

    $inflow = fn (array $data): string => cffTotal($data, 'inflows');
    $outflow = fn (array $data): string => cffTotal($data, 'outflows');

    expect($inflow($base))->toBe('1000000.00')
        ->and($inflow($optimistic))->toBe('1050000.00')
        ->and($inflow($pessimistic))->toBe('900000.00')
        ->and($outflow($base))->toBe('400000.00')
        ->and($outflow($optimistic))->toBe('380000.00')
        ->and($outflow($pessimistic))->toBe('420000.00')
        ->and($base['scenario_assumptions']['pessimistic']['inflow_delay_days'])->toBe(14);
});

it('pessimistic menunda penerimaan AR 14 hari sehingga bisa keluar dari horizon', function () {
    $branch = Branch::factory()->create();
    // Jatuh tempo 20 hari setelah as_of: masih di horizon 30 hari (base), tapi ditunda 14 hari ke hari ke-34.
    cffInvoice($branch->id, '2026-06-21', '1000000.00');

    $base = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id . '&scenario=base')->json('data');
    $pessimistic = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id . '&scenario=pessimistic')->json('data');

    $bucketsWithInflow = fn (array $data): int => collect($data['buckets'])
        ->filter(fn (array $bucket): bool => bccomp($bucket['inflows'], '0.00', 2) > 0)
        ->count();

    expect($bucketsWithInflow($base))->toBe(1)
        ->and($bucketsWithInflow($pessimistic))->toBe(0);
});

it('mendeteksi shortfall_alerts saat closing_balance di bawah min_cash_threshold', function () {
    $branch = Branch::factory()->create();
    $kas = cffAccount(true);

    cffPostedLine($kas, '2026-05-30', '500000.00', '0.00', $branch->id);
    cffBill($branch->id, '2026-06-05', '2000000.00');

    $response = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id . '&min_cash_threshold=100000.00');
    $response->assertOk();

    expect($response->json('data.opening_cash_balance'))->toBe('500000.00')
        ->and($response->json('data.shortfall_alerts'))->not->toBeEmpty()
        ->and($response->json('data.shortfall_alerts.0.closing_balance'))->toBe('-1500000.00')
        ->and($response->json('data.shortfall_alerts.0.shortfall_amount'))->toBe('1600000.00')
        ->and(collect($response->json('data.buckets'))->contains(fn ($b) => $b['is_shortfall'] === true))->toBeTrue();
});

it('tidak ada shortfall bila saldo tetap di atas threshold', function () {
    $branch = Branch::factory()->create();
    $kas = cffAccount(true);
    cffPostedLine($kas, '2026-05-30', '9000000.00', '0.00', $branch->id);

    $response = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id . '&min_cash_threshold=100000.00');
    $response->assertOk();

    expect($response->json('data.shortfall_alerts'))->toBe([]);
});

it('menolak min_cash_threshold ber-notasi ilmiah atau negatif', function () {
    getJson('/api/reports/cash-flow-forecast?min_cash_threshold=1e5')->assertStatus(422);
    getJson('/api/reports/cash-flow-forecast?min_cash_threshold=-5')->assertStatus(422);
});

it('mengizinkan ekspor proyeksi dan menulis berkas lewat disk standar', function () {
    Storage::fake(ExportStorage::diskName());

    Sanctum::actingAs(cffUser(null, CFF_FULL), ['*']);

    $response = postJson('/api/reports/cash-flow-forecast/export', [
        'as_of_date' => CFF_AS_OF,
        'horizon_days' => 30,
        'granularity' => 'weekly',
        'scenario' => 'base',
    ]);

    $response->assertOk()
        ->assertJsonStructure(['url', 'filename']);

    expect($response->json('filename'))->toStartWith('cash_flow_forecast_');
    Storage::disk(ExportStorage::diskName())->assertExists('exports/' . $response->json('filename'));
});

// ---------------------------------------------------------------------------
// Penyesuaian manual (CRUD) & isolasi cabang
// ---------------------------------------------------------------------------

it('CRUD penuh penyesuaian: store, show, update partial, lalu destroy', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(cffUser($branch->id), ['*']);

    $created = postJson('/api/cash-flow-forecast-adjustments', [
        'branch_id' => $branch->id,
        'scenario' => 'base',
        'direction' => 'outflow',
        'category' => 'capex',
        'expected_date' => '2026-06-20',
        'amount' => '4500000.50',
        'description' => 'Pengadaan server kantor cabang',
    ]);

    $created->assertCreated()
        ->assertJsonPath('data.amount', '4500000.50')
        ->assertJsonPath('data.currency', 'IDR');

    $ulid = $created->json('data.ulid');
    expect($ulid)->toHaveLength(26);

    getJson("/api/cash-flow-forecast-adjustments/{$ulid}")->assertOk()->assertJsonPath('data.ulid', $ulid);

    // PUT partial: hanya deskripsi & is_active; nominal dan tanggal dipertahankan.
    putJson("/api/cash-flow-forecast-adjustments/{$ulid}", [
        'description' => 'Pengadaan server dan UPS kantor cabang',
        'is_active' => false,
    ])->assertOk()
        ->assertJsonPath('data.description', 'Pengadaan server dan UPS kantor cabang')
        ->assertJsonPath('data.amount', '4500000.50')
        ->assertJsonPath('data.expected_date', '2026-06-20')
        ->assertJsonPath('data.is_active', false);

    $index = getJson('/api/cash-flow-forecast-adjustments');
    $index->assertOk();
    expect(collect($index->json('data'))->pluck('ulid'))->toContain($ulid);

    deleteJson("/api/cash-flow-forecast-adjustments/{$ulid}")->assertNoContent();
    expect(CashFlowForecastAdjustment::query()->where('ulid', $ulid)->exists())->toBeFalse();
});

it('menolak id numerik sebagai route key penyesuaian saat fallback numerik dimatikan', function () {
    config(['ulid.numeric_route_fallback' => false]);

    $branch = Branch::factory()->create();
    Sanctum::actingAs(cffUser(null), ['*']);

    $adjustment = cffAdjustment($branch->id, ['direction' => 'inflow', 'description' => 'Penerimaan lain-lain']);

    getJson("/api/cash-flow-forecast-adjustments/{$adjustment->id}")->assertNotFound();
    getJson('/api/cash-flow-forecast-adjustments/01HZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
    getJson("/api/cash-flow-forecast-adjustments/{$adjustment->ulid}")->assertOk();
});

it('isolasi cabang: pengguna cabang A tidak bisa melihat atau mengubah penyesuaian cabang B (404)', function () {
    $cabangA = Branch::factory()->create();
    $cabangB = Branch::factory()->create();
    $adjustmentB = cffAdjustment($cabangB->id, ['description' => 'Biaya cabang B']);

    Sanctum::actingAs(cffUser($cabangA->id), ['*']);

    getJson("/api/cash-flow-forecast-adjustments/{$adjustmentB->ulid}")->assertNotFound();
    putJson("/api/cash-flow-forecast-adjustments/{$adjustmentB->ulid}", ['description' => 'Diubah'])->assertNotFound();
    deleteJson("/api/cash-flow-forecast-adjustments/{$adjustmentB->ulid}")->assertNotFound();

    expect($adjustmentB->fresh()->description)->toBe('Biaya cabang B');
});

it('isolasi cabang: pengguna cabang tidak boleh mengubah atau menghapus penyesuaian global (403)', function () {
    $cabangA = Branch::factory()->create();
    $global = cffAdjustment(null, [
        'category' => 'dividend',
        'amount' => '2500000.00',
        'description' => 'Pembagian dividen tahunan',
    ]);

    Sanctum::actingAs(cffUser($cabangA->id), ['*']);

    getJson("/api/cash-flow-forecast-adjustments/{$global->ulid}")->assertOk();
    putJson("/api/cash-flow-forecast-adjustments/{$global->ulid}", ['description' => 'Diubah'])->assertForbidden();
    deleteJson("/api/cash-flow-forecast-adjustments/{$global->ulid}")->assertForbidden();
});

it('isolasi cabang: pengguna cabang tidak bisa membuat penyesuaian global maupun cabang lain (403 sebelum validasi)', function () {
    $cabangA = Branch::factory()->create();
    $cabangB = Branch::factory()->create();
    Sanctum::actingAs(cffUser($cabangA->id), ['*']);

    $payload = cffPayload(['category' => 'other', 'amount' => '100.00', 'description' => 'Biaya operasional']);

    // Tanpa branch_id (akan menjadi global): 403, bukan 422, agar tidak ada oracle.
    postJson('/api/cash-flow-forecast-adjustments', $payload)->assertForbidden();
    postJson('/api/cash-flow-forecast-adjustments', [...$payload, 'branch_id' => $cabangB->id])->assertForbidden();
    // Payload cacat tetap ditolak 403 karena cabang dicek lebih dulu.
    postJson('/api/cash-flow-forecast-adjustments', [...$payload, 'branch_id' => $cabangB->id, 'amount' => '1e5'])->assertForbidden();
});

it('pengguna tanpa pembatasan cabang dapat membuat penyesuaian global', function () {
    Sanctum::actingAs(cffUser(null), ['*']);

    postJson('/api/cash-flow-forecast-adjustments', [
        'scenario' => 'optimistic',
        'direction' => 'inflow',
        'category' => 'financing',
        'expected_date' => '2026-06-20',
        'amount' => '7500000.00',
        'description' => 'Pencairan fasilitas kredit modal kerja',
    ])->assertCreated()
        ->assertJsonPath('data.branch_id', null)
        ->assertJsonPath('data.scenario', 'optimistic');
});

it('validasi 422: non-scalar, notasi ilmiah, desimal berlebih, tanggal cacat, dan enum tidak valid', function (array $overrides, string $field) {
    Sanctum::actingAs(cffUser(null), ['*']);

    postJson('/api/cash-flow-forecast-adjustments', cffPayload($overrides))
        ->assertStatus(422)
        ->assertJsonValidationErrors([$field]);
})->with([
    'amount array (non-scalar)' => [['amount' => ['1000']], 'amount'],
    'amount notasi ilmiah 1e5' => [['amount' => '1e5'], 'amount'],
    'amount overflow 3 desimal' => [['amount' => '10.555'], 'amount'],
    'amount nol' => [['amount' => '0.00'], 'amount'],
    'tanggal cacat 2026-02-30' => [['expected_date' => '2026-02-30'], 'expected_date'],
    'tanggal format salah' => [['expected_date' => '20/06/2026'], 'expected_date'],
    'direction tidak valid' => [['direction' => 'transfer'], 'direction'],
    'scenario tidak valid' => [['scenario' => 'extreme'], 'scenario'],
    'category tidak valid' => [['category' => 'gaji'], 'category'],
]);

it('menolak branch_id non-scalar di endpoint laporan dengan error_code cabang', function () {
    Sanctum::actingAs(cffUser(null), ['*']);

    getJson('/api/reports/cash-flow-forecast?branch_id[]=1')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'cash_flow_forecast.branch_id_invalid');
});

it('index penyesuaian: pengguna cabang melihat cabangnya dan penyesuaian global saja', function () {
    $cabangA = Branch::factory()->create();
    $cabangB = Branch::factory()->create();

    $make = fn (?int $branchId, string $desc) => cffAdjustment($branchId, ['amount' => '1000.00', 'description' => $desc]);

    $own = $make($cabangA->id, 'Milik cabang A');
    $global = $make(null, 'Global');
    $other = $make($cabangB->id, 'Milik cabang B');

    Sanctum::actingAs(cffUser($cabangA->id), ['*']);

    $ulids = collect(getJson('/api/cash-flow-forecast-adjustments')->assertOk()->json('data'))->pluck('ulid');

    expect($ulids)->toContain($own->ulid, $global->ulid)
        ->and($ulids)->not->toContain($other->ulid);
});

it('menolak akses tanpa permission cash_flow_forecast_report (403)', function () {
    Sanctum::actingAs(cffUser(null, ['cash_flow_report']), ['*']);

    getJson('/api/reports/cash-flow-forecast')->assertForbidden();
    getJson('/api/cash-flow-forecast-adjustments')->assertForbidden();
});

it('getCashBalanceAsOf tidak memakai float: saldo kecil tetap tepat sampai sen', function () {
    $kas = cffAccount(true);
    cffPostedLine($kas, '2026-03-01', '0.10', '0.00');
    cffPostedLine($kas, '2026-03-02', '0.20', '0.00');

    expect(app(CashFlowForecastService::class)->getCashBalanceAsOf(CFF_AS_OF))->toBe('0.30');
});

it('seeder penyesuaian idempoten: dua kali jalan tidak menambah baris', function () {
    Branch::factory()->create();

    $this->seed(CashFlowForecastAdjustmentSeeder::class);
    $first = CashFlowForecastAdjustment::query()->count();

    $this->seed(CashFlowForecastAdjustmentSeeder::class);

    expect(CashFlowForecastAdjustment::query()->count())->toBe($first)->toBeGreaterThan(0);
});

// ---------------------------------------------------------------------------
// Audit senior: validasi, RBAC granular, CSV, FX, skenario, overdue, recurring
// ---------------------------------------------------------------------------

it('menolak branch_id yang tidak ada di tabel cabang (422) dan bool/array non-scalar tanpa HTTP 500', function (mixed $branchId) {
    postJson('/api/cash-flow-forecast-adjustments', cffPayload(['branch_id' => $branchId]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['branch_id']);
})->with([
    'cabang tidak ada' => [999999],
    'bool true' => [true],
    'array' => [[1]],
    'string desimal' => ['1.5'],
    'nol' => [0],
]);

it('index penyesuaian: scenario array/per_page array ditolak 422 (bukan 500) dan filter scenario bekerja', function () {
    $branch = Branch::factory()->create();
    $base = cffAdjustment($branch->id, ['scenario' => 'base', 'description' => 'Skenario dasar']);
    $pessimistic = cffAdjustment($branch->id, ['scenario' => 'pessimistic', 'description' => 'Skenario pesimis']);

    getJson('/api/cash-flow-forecast-adjustments?scenario[]=base')->assertStatus(422)->assertJsonValidationErrors(['scenario']);
    getJson('/api/cash-flow-forecast-adjustments?scenario=extreme')->assertStatus(422);
    getJson('/api/cash-flow-forecast-adjustments?per_page[]=5')->assertStatus(422)->assertJsonValidationErrors(['per_page']);
    getJson('/api/cash-flow-forecast-adjustments?per_page=101')->assertStatus(422);

    $ulids = collect(getJson('/api/cash-flow-forecast-adjustments?scenario=pessimistic&per_page=5')->assertOk()->json('data'))->pluck('ulid');

    expect($ulids)->toContain($pessimistic->ulid)->and($ulids)->not->toContain($base->ulid);
});

it('index penyesuaian: pencarian deskripsi (LIKE di-escape) dan validasi search', function () {
    $branch = Branch::factory()->create();
    $match = cffAdjustment($branch->id, ['description' => 'Angsuran PPh bulanan']);
    $other = cffAdjustment($branch->id, ['description' => 'Pembelian server']);
    $wildcard = cffAdjustment($branch->id, ['description' => 'Diskon 100% khusus']);

    $found = collect(getJson('/api/cash-flow-forecast-adjustments?search=PPh')->assertOk()->json('data'))->pluck('ulid');
    expect($found)->toContain($match->ulid)->and($found)->not->toContain($other->ulid);

    // Wildcard literal `%` tidak boleh mencocokkan semua baris.
    $literal = collect(getJson('/api/cash-flow-forecast-adjustments?search=' . rawurlencode('100%'))->assertOk()->json('data'))->pluck('ulid');
    expect($literal->all())->toBe([$wildcard->ulid]);

    getJson('/api/cash-flow-forecast-adjustments?search[]=x')->assertStatus(422)->assertJsonValidationErrors(['search']);
    getJson('/api/cash-flow-forecast-adjustments?search=' . str_repeat('a', 101))->assertStatus(422);
});

it('UpdateCashFlowForecastAdjustmentRequest: PUT kosong tidak mengubah apa pun dan nilai cacat ditolak 422', function () {
    $branch = Branch::factory()->create();
    $adjustment = cffAdjustment($branch->id, ['amount' => '250000.00']);
    $url = "/api/cash-flow-forecast-adjustments/{$adjustment->ulid}";

    putJson($url, [])->assertOk()->assertJsonPath('data.amount', '250000.00');

    putJson($url, ['amount' => ['1']])->assertStatus(422)->assertJsonValidationErrors(['amount']);
    putJson($url, ['amount' => '1e5'])->assertStatus(422);
    putJson($url, ['branch_id' => 999999])->assertStatus(422)->assertJsonValidationErrors(['branch_id']);
    putJson($url, ['scenario' => ['base']])->assertStatus(422)->assertJsonValidationErrors(['scenario']);
    putJson($url, ['expected_date' => '2026-13-01'])->assertStatus(422);
    putJson($url, ['currency' => 'idr'])->assertStatus(422);
    putJson($url, ['is_active' => 'maybe'])->assertStatus(422);

    putJson($url, ['currency' => 'USD', 'direction' => 'inflow', 'category' => 'financing'])
        ->assertOk()
        ->assertJsonPath('data.currency', 'USD')
        ->assertJsonPath('data.direction', 'inflow');

    expect($adjustment->fresh()->amount)->toBe('250000.00');
});

it('RBAC granular: izin baca saja tidak boleh membuat/mengubah/menghapus/mengekspor (403)', function () {
    $branch = Branch::factory()->create();
    $adjustment = cffAdjustment($branch->id);

    Sanctum::actingAs(cffUser(null, ['cash_flow_forecast_report']), ['*']);

    getJson('/api/reports/cash-flow-forecast')->assertOk();
    getJson('/api/cash-flow-forecast-adjustments')->assertOk();
    getJson("/api/cash-flow-forecast-adjustments/{$adjustment->ulid}")->assertOk();

    postJson('/api/cash-flow-forecast-adjustments', cffPayload())->assertForbidden();
    putJson("/api/cash-flow-forecast-adjustments/{$adjustment->ulid}", ['description' => 'Diubah'])->assertForbidden();
    deleteJson("/api/cash-flow-forecast-adjustments/{$adjustment->ulid}")->assertForbidden();
    postJson('/api/reports/cash-flow-forecast/export', ['as_of_date' => CFF_AS_OF])->assertForbidden();

    expect($adjustment->fresh()->description)->toBe('Biaya operasional');
});

it('RBAC granular: setiap izin aksi hanya membuka aksinya sendiri', function (string $permission, string $method) {
    Storage::fake(ExportStorage::diskName());
    $adjustment = cffAdjustment(Branch::factory()->create()->id);
    Sanctum::actingAs(cffUser(null, ['cash_flow_forecast_report', $permission]), ['*']);

    $calls = [
        'create' => fn () => postJson('/api/cash-flow-forecast-adjustments', cffPayload()),
        'edit' => fn () => putJson("/api/cash-flow-forecast-adjustments/{$adjustment->ulid}", ['description' => 'Diubah']),
        'delete' => fn () => deleteJson("/api/cash-flow-forecast-adjustments/{$adjustment->ulid}"),
        'export' => fn () => postJson('/api/reports/cash-flow-forecast/export', ['as_of_date' => CFF_AS_OF, 'horizon_days' => 30]),
    ];

    foreach ($calls as $name => $call) {
        $response = $call();

        if ($name === $method) {
            expect($response->status())->toBeIn([200, 201, 204]);
        } else {
            expect($response->status())->toBe(403);
        }
    }
})->with([
    'create' => ['cash_flow_forecast_report.create', 'create'],
    'edit' => ['cash_flow_forecast_report.edit', 'edit'],
    'delete' => ['cash_flow_forecast_report.delete', 'delete'],
    'export' => ['cash_flow_forecast_report.export', 'export'],
]);

it('ekspor CSV: ekstensi .csv, header benar, dan format di luar xlsx/csv ditolak 422', function () {
    Storage::fake(ExportStorage::diskName());

    $response = postJson('/api/reports/cash-flow-forecast/export', [
        'as_of_date' => CFF_AS_OF,
        'horizon_days' => 30,
        'format' => 'csv',
    ]);

    $response->assertOk();
    expect($response->json('filename'))->toEndWith('.csv');

    $content = Storage::disk(ExportStorage::diskName())->get('exports/' . $response->json('filename'));
    expect($content)->toContain('Periode')->and($content)->toContain('Saldo Akhir');

    $xlsx = postJson('/api/reports/cash-flow-forecast/export', ['as_of_date' => CFF_AS_OF, 'horizon_days' => 30, 'format' => 'xlsx']);
    expect($xlsx->json('filename'))->toEndWith('.xlsx');

    postJson('/api/reports/cash-flow-forecast/export', ['format' => 'pdf'])->assertStatus(422);
    postJson('/api/reports/cash-flow-forecast/export', ['format' => ['csv']])->assertStatus(422);
});

it('ekspor CSV menetralkan awalan formula (=SUM) lewat ExportStorage dan cabang shortfall menulis Ya', function () {
    Storage::fake(ExportStorage::diskName());

    $forecast = [
        'buckets' => [
            [
                'label' => '=SUM(A1)',
                'period_start' => '2026-06-01',
                'period_end' => '2026-06-07',
                'opening_balance' => '0.00',
                'inflows' => '0.00',
                'outflows' => '500.00',
                'net_cash_flow' => '-500.00',
                'closing_balance' => '-500.00',
                'is_shortfall' => true,
            ],
            [
                'label' => 'W2',
                'period_start' => '2026-06-08',
                'period_end' => '2026-06-14',
                'opening_balance' => '-500.00',
                'inflows' => '1000.00',
                'outflows' => '0.00',
                'net_cash_flow' => '1000.00',
                'closing_balance' => '500.00',
                'is_shortfall' => false,
            ],
        ],
    ];

    $export = new CashFlowForecastExport($forecast);
    expect($export->collection()->pluck(8)->all())->toBe(['Ya', 'Tidak'])
        ->and($export->headings())->toHaveCount(9)
        ->and($export->columnFormats())->not->toBeEmpty();

    ExportStorage::store($export, 'exports/formula.csv', ExcelFormat::CSV);

    $csv = Storage::disk(ExportStorage::diskName())->get('exports/formula.csv');

    expect($csv)->toContain("'=SUM(A1)")->and($csv)->not->toContain('"=SUM(A1)"');
});

it('strict scope: pengguna cabang A meminta branch_id cabang B ditolak 403 dan tanpa employment aktif tidak melihat seluruh perusahaan', function () {
    $cabangA = Branch::factory()->create();
    $cabangB = Branch::factory()->create();

    Sanctum::actingAs(cffUser($cabangA->id), ['*']);
    getJson("/api/reports/cash-flow-forecast?branch_id={$cabangB->id}")->assertForbidden();
    postJson('/api/reports/cash-flow-forecast/export', ['branch_id' => $cabangB->id])->assertForbidden();
    getJson("/api/reports/cash-flow-forecast?branch_id={$cabangA->id}")->assertOk()->assertJsonPath('data.branch_id', $cabangA->id);
    getJson('/api/reports/cash-flow-forecast')->assertOk()->assertJsonPath('data.branch_id', $cabangA->id);

    // Tanpa employment aktif dan tanpa view_all_branches: ditolak, bukan data seluruh perusahaan.
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    $employee->permissions()->sync([
        Permission::query()->firstOrCreate(['name' => 'cash_flow_forecast_report'], ['display_name' => 'Cash Flow Forecast Report'])->id,
    ]);
    Sanctum::actingAs($user, ['*']);

    getJson('/api/reports/cash-flow-forecast')->assertForbidden();
});

it('milestone SO draft/pending_approval/cancelled tidak diproyeksikan sebagai kas masuk; SO terkonfirmasi tetap masuk', function () {
    $branch = Branch::factory()->create();
    $customer = Customer::factory()->create();

    $make = function (string $status, int $sequence, string $amount) use ($branch, $customer): void {
        $order = SalesOrder::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'status' => $status,
            'billing_mode' => SalesOrder::BILLING_MODE_MILESTONE,
            'expected_delivery_date' => '2026-06-15',
            'grand_total' => $amount,
            'billed_amount' => '0.00',
        ]);
        SalesOrderBillingMilestone::factory()->create([
            'sales_order_id' => $order->id,
            'branch_id' => $branch->id,
            'sequence' => $sequence,
            'amount' => $amount,
            'status' => SalesOrderBillingMilestone::STATUS_PENDING,
            'customer_invoice_id' => null,
        ]);
    };

    $make(SalesOrder::STATUS_DRAFT, 1, '111000.00');
    $make(SalesOrder::STATUS_PENDING_APPROVAL, 1, '222000.00');
    $make(SalesOrder::STATUS_CANCELLED, 1, '333000.00');
    $make(SalesOrder::STATUS_CONFIRMED, 1, '444000.00');

    $rows = collect(getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id)
        ->assertOk()->json('data.drilldown_items'))
        ->where('source', CashFlowForecastService::SOURCE_SALES_MILESTONE);

    expect($rows)->toHaveCount(1)->and($rows->first()['amount_idr'])->toBe('444000.00');
});

it('kurs <= 0 ditolak: kurs pasar nol jatuh ke kurs dokumen; keduanya tidak valid -> unavailable (1.000000)', function () {
    $branch = Branch::factory()->create();

    ExchangeRate::factory()->create([
        'from_currency' => 'USD',
        'to_currency' => 'IDR',
        'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
        'rate' => '0.000000',
        'effective_from' => '2026-05-01',
        'effective_to' => null,
        'branch_id' => null,
        'company_id' => $branch->company_id,
    ]);

    cffInvoice($branch->id, '2026-06-10', '100.00', 'USD', '15000.000000');

    $row = collect(getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id)
        ->assertOk()->json('data.drilldown_items'))->first();

    expect($row['rate_source'])->toBe('document')->and($row['amount_idr'])->toBe('1500000.00');

    $service = app(CashFlowForecastService::class);
    $asOf = Carbon::parse(CFF_AS_OF);

    $unavailable = $service->convertToIdr('100.00', 'EUR', '0', $asOf, $branch->id);
    $nullRate = $service->convertToIdr('100.00', 'EUR', null, $asOf, $branch->id);
    $idr = $service->convertToIdr('100.00', 'idr', null, $asOf, $branch->id);

    expect($unavailable['rate_source'])->toBe('unavailable')->and($unavailable['rate'])->toBe('1.000000')
        ->and($nullRate['rate_source'])->toBe('unavailable')
        ->and($idr['rate_source'])->toBe('base')->and($idr['amount_idr'])->toBe('100.00');
});

it('piutang dan utang lewat jatuh tempo masuk bucket pertama (tidak hilang dari proyeksi)', function () {
    $branch = Branch::factory()->create();
    cffInvoice($branch->id, '2026-05-10', '700000.00');
    cffBill($branch->id, '2026-05-20', '300000.00');

    $data = getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id)
        ->assertOk()->json('data');

    expect(cffBucket(['data' => $data], 0)['inflows'])->toBe('700000.00')
        ->and(cffBucket(['data' => $data], 0)['outflows'])->toBe('300000.00')
        ->and(cffBucket(['data' => $data], 0)['by_source'][CashFlowForecastService::SOURCE_CUSTOMER_INVOICE])->toBe('700000.00');
});

it('koefisien skenario hanya untuk pipeline AR/AP; penyesuaian manual dan jurnal berulang tidak terdistorsi', function () {
    $branch = Branch::factory()->create();
    $kas = cffAccount(true);

    cffInvoice($branch->id, '2026-06-10', '1000000.00');
    cffAdjustment($branch->id, [
        'scenario' => 'pessimistic',
        'direction' => 'inflow',
        'category' => 'financing',
        'expected_date' => '2026-06-10',
        'amount' => '500000.00',
        'description' => 'Pencairan kredit pesimis',
    ]);
    cffAdjustment($branch->id, [
        'scenario' => 'pessimistic',
        'direction' => 'outflow',
        'expected_date' => '2026-06-11',
        'amount' => '200000.00',
        'description' => 'Biaya pesimis',
    ]);

    $template = RecurringJournal::factory()->create([
        'fiscal_year_id' => cffFiscalYear()->id,
        'name' => 'Sewa Gudang',
        'frequency' => 'monthly',
        'next_run_date' => '2026-06-05',
        'end_date' => null,
        'is_active' => true,
    ]);
    RecurringJournalLine::factory()->create([
        'recurring_journal_id' => $template->id,
        'account_id' => $kas->id,
        'branch_id' => $branch->id,
        'debit' => '0.00',
        'credit' => '1000000.00',
    ]);

    $rows = collect(getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id . '&scenario=pessimistic')
        ->assertOk()->json('data.drilldown_items'));

    $adjIn = $rows->where('source', CashFlowForecastService::SOURCE_ADJUSTMENT)->where('direction', 'inflow')->first();
    $adjOut = $rows->where('source', CashFlowForecastService::SOURCE_ADJUSTMENT)->where('direction', 'outflow')->first();
    $rj = $rows->where('source', CashFlowForecastService::SOURCE_RECURRING_JOURNAL)->first();
    $ar = $rows->where('source', CashFlowForecastService::SOURCE_CUSTOMER_INVOICE)->first();

    expect($adjIn['amount_idr'])->toBe('500000.00')->and($adjIn['date'])->toBe('2026-06-10')
        ->and($adjOut['amount_idr'])->toBe('200000.00')
        ->and($rj['amount_idr'])->toBe('1000000.00')->and($rj['date'])->toBe('2026-06-05')
        ->and($ar['amount_idr'])->toBe('900000.00')->and($ar['date'])->toBe('2026-06-24');
});

it('adjustmentItems lewat forecast(): hanya skenario terpilih, aktif, dalam horizon, dan cabang terpilih atau global', function () {
    $cabangA = Branch::factory()->create();
    $cabangB = Branch::factory()->create();

    cffAdjustment($cabangA->id, ['direction' => 'inflow', 'amount' => '1000.00', 'description' => 'Masuk cabang A']);
    cffAdjustment(null, ['direction' => 'inflow', 'amount' => '2000.00', 'description' => 'Masuk global']);
    cffAdjustment($cabangB->id, ['direction' => 'inflow', 'amount' => '4000.00', 'description' => 'Masuk cabang B']);
    cffAdjustment($cabangA->id, ['direction' => 'inflow', 'amount' => '8000.00', 'description' => 'Nonaktif', 'is_active' => false]);
    cffAdjustment($cabangA->id, ['direction' => 'inflow', 'amount' => '16000.00', 'description' => 'Skenario lain', 'scenario' => 'optimistic']);
    cffAdjustment($cabangA->id, ['direction' => 'inflow', 'amount' => '32000.00', 'description' => 'Di luar horizon', 'expected_date' => '2026-12-31']);
    cffAdjustment($cabangA->id, ['direction' => 'outflow', 'amount' => '64000.00', 'description' => 'Keluar cabang A']);

    $service = app(CashFlowForecastService::class);

    $scoped = $service->forecast(['as_of_date' => CFF_AS_OF, 'horizon_days' => 30, 'branch_id' => $cabangA->id, 'scenario' => 'base']);
    $all = $service->forecast(['as_of_date' => CFF_AS_OF, 'horizon_days' => 30, 'scenario' => 'base']);

    expect(cffTotal($scoped, 'inflows'))->toBe('3000.00')
        ->and(cffTotal($scoped, 'outflows'))->toBe('64000.00')
        ->and(cffTotal($all, 'inflows'))->toBe('7000.00');
});

it('occurrencesBetween: frekuensi daily/weekly/quarterly/annual, end_date, dan awal jauh sebelum as_of', function (string $frequency, string $nextRun, ?string $endDate, int $horizon, int $expected) {
    $kas = cffAccount(true);

    $template = RecurringJournal::factory()->create([
        'fiscal_year_id' => cffFiscalYear()->id,
        'name' => 'Pembayaran Berkala ' . $frequency,
        'frequency' => $frequency,
        'next_run_date' => $nextRun,
        'end_date' => $endDate,
        'is_active' => true,
    ]);
    RecurringJournalLine::factory()->create([
        'recurring_journal_id' => $template->id,
        'account_id' => $kas->id,
        'branch_id' => null,
        'debit' => '0.00',
        'credit' => '1000.00',
    ]);

    $rows = collect(getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . "&horizon_days={$horizon}")
        ->assertOk()->json('data.drilldown_items'))
        ->where('source', CashFlowForecastService::SOURCE_RECURRING_JOURNAL);

    expect($rows)->toHaveCount($expected);
})->with([
    'daily 30 hari (1 Jun s.d. 1 Jul)' => ['daily', '2026-06-01', null, 30, 31],
    'daily mulai jauh sebelum as_of' => ['daily', '2025-01-01', null, 30, 31],
    'weekly 30 hari' => ['weekly', '2026-06-01', null, 30, 5],
    'quarterly 180 hari' => ['quarterly', '2026-06-05', null, 180, 2],
    'annual 180 hari' => ['annual', '2026-06-05', null, 180, 1],
    'monthly dibatasi end_date' => ['monthly', '2026-06-05', '2026-07-10', 90, 2],
    'template belum mulai setelah horizon' => ['monthly', '2027-01-05', null, 30, 0],
]);

it('jurnal berulang tanpa cabang pada baris tidak ikut proyeksi cabang tertentu', function () {
    $branch = Branch::factory()->create();
    $kas = cffAccount(true);

    $template = RecurringJournal::factory()->create([
        'fiscal_year_id' => cffFiscalYear()->id,
        'name' => 'Biaya Pusat',
        'frequency' => 'monthly',
        'next_run_date' => '2026-06-05',
        'is_active' => true,
    ]);
    RecurringJournalLine::factory()->create([
        'recurring_journal_id' => $template->id,
        'account_id' => $kas->id,
        'branch_id' => null,
        'debit' => '5000.00',
        'credit' => '0.00',
    ]);

    $scoped = collect(getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30&branch_id=' . $branch->id)
        ->assertOk()->json('data.drilldown_items'))->where('source', CashFlowForecastService::SOURCE_RECURRING_JOURNAL);
    $global = collect(getJson('/api/reports/cash-flow-forecast?as_of_date=' . CFF_AS_OF . '&horizon_days=30')
        ->assertOk()->json('data.drilldown_items'))->where('source', CashFlowForecastService::SOURCE_RECURRING_JOURNAL);

    expect($scoped)->toHaveCount(0)->and($global)->toHaveCount(1)->and($global->first()['direction'])->toBe('inflow');
});

it('forecast() melempar InvalidArgumentException untuk parameter di luar daftar dan PO tanpa tagihan memakai gudang cabang', function () {
    $service = app(CashFlowForecastService::class);

    expect(fn () => $service->forecast(['horizon_days' => 45]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $service->forecast(['granularity' => 'daily']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $service->forecast(['scenario' => 'extreme']))->toThrow(InvalidArgumentException::class);

    $branch = Branch::factory()->create();
    $po = PurchaseOrder::factory()->create([
        'warehouse_id' => Warehouse::factory()->create(['branch_id' => $branch->id])->id,
        'supplier_id' => Supplier::factory()->create()->id,
        'status' => 'confirmed',
        'order_date' => '2026-05-25',
        'expected_delivery_date' => '2026-06-10',
        'currency' => 'IDR',
        'grand_total' => '900000.00',
    ]);

    $rows = collect($service->forecast(['as_of_date' => CFF_AS_OF, 'horizon_days' => 30, 'branch_id' => $branch->id])['drilldown_items'])
        ->where('source', CashFlowForecastService::SOURCE_PURCHASE_ORDER);

    expect($po->id)->toBeInt()->and($rows)->toHaveCount(1)->and($rows->first()['amount_idr'])->toBe('900000.00');
});

it('seeder penyesuaian stabil lintas hari kalender: jalan di hari berbeda tidak menggandakan baris', function () {
    Branch::factory()->create();

    $this->seed(CashFlowForecastAdjustmentSeeder::class);
    $first = CashFlowForecastAdjustment::query()->count();

    Carbon::setTestNow(Carbon::parse(CFF_AS_OF)->addDays(3)->setTime(9, 0));
    $this->seed(CashFlowForecastAdjustmentSeeder::class);

    expect(CashFlowForecastAdjustment::query()->count())->toBe($first);
});
