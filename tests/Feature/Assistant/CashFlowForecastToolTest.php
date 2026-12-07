<?php

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\CashFlowForecastAdjustment;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use App\Services\Assistant\Tools\CashFlowForecastTool;
use App\Services\Assistant\Tools\ContextualToolSelector;
use App\Services\Assistant\Tools\ReportLinkCatalog;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-01')->setTime(9, 0));
});

afterEach(function () {
    Carbon::setTestNow();
});

function cfftRegistry(): ToolRegistry
{
    $registry = new ToolRegistry;
    $registry->register(app(CashFlowForecastTool::class));

    return $registry;
}

/**
 * @param  list<string>  $permissions
 */
function cfftUser(array $permissions, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branch->id,
            'is_current' => true,
            'employment_status' => 'active',
        ]);
    }

    $ids = array_map(
        fn (string $name): int => Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace('_', ' ', $name))],
        )->id,
        $permissions,
    );

    $employee->permissions()->sync($ids);

    return $user->refresh();
}

function cfftAdjustment(Branch $branch, string $direction, string $amount, string $description, string $scenario = 'base'): void
{
    CashFlowForecastAdjustment::query()->create([
        'branch_id' => $branch->id,
        'scenario' => $scenario,
        'direction' => $direction,
        'category' => 'other',
        'expected_date' => '2026-06-05',
        'currency' => 'IDR',
        'amount' => $amount,
        'description' => $description,
        'is_active' => true,
    ]);
}

test('cash_flow_forecast: mengembalikan agregat saldo, arus masuk/keluar, dan ringkasan bucket', function () {
    $branch = Branch::factory()->create();
    cfftAdjustment($branch, 'inflow', '5000000.00', 'Penerimaan lain-lain terjadwal');
    cfftAdjustment($branch, 'outflow', '2000000.00', 'Angsuran pinjaman terjadwal');

    $user = cfftUser(['cash_flow_forecast_report'], $branch);
    $result = cfftRegistry()->invoke('cash_flow_forecast', $user, ['horizon_days' => 30]);

    expect($result->data['horizon_days'])->toBe(30)
        ->and($result->data['scenario'])->toBe('base')
        ->and($result->data['branch_id'])->toBe($branch->id)
        ->and($result->data['total_inflows'])->toBe('5000000.00')
        ->and($result->data['total_outflows'])->toBe('2000000.00')
        ->and(bcsub($result->data['closing_balance'], $result->data['opening_balance'], 2))->toBe('3000000.00')
        ->and($result->data['buckets'])->toHaveCount(5)
        ->and($result->data['bucket_count'])->toBe(5)
        ->and($result->data['report_url'])->toBe('/reports/cash-flow-forecast')
        ->and($result->rowCount)->toBe(5);
});

test('cash_flow_forecast: ringkasan bucket dibatasi enam dan shortfall dihitung', function () {
    $branch = Branch::factory()->create();
    cfftAdjustment($branch, 'outflow', '9000000.00', 'Pelunasan pinjaman jangka pendek');

    $result = cfftRegistry()->invoke('cash_flow_forecast', cfftUser(['cash_flow_forecast_report'], $branch), ['horizon_days' => 180]);

    expect($result->data['bucket_count'])->toBeGreaterThan(6)
        ->and($result->data['buckets'])->toHaveCount(6)
        ->and($result->data['shortfall_bucket_count'])->toBeGreaterThan(0)
        ->and($result->data['buckets'][0]['is_shortfall'])->toBeTrue();
});

test('cash_flow_forecast: skenario pesimis menggeser dan mengecilkan penerimaan piutang', function () {
    $branch = Branch::factory()->create();
    CustomerInvoice::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create()->id,
        'status' => 'sent',
        'currency' => 'IDR',
        'due_date' => '2026-06-10',
        'amount_due' => '10000000.00',
    ]);

    $user = cfftUser(['cash_flow_forecast_report'], $branch);

    $base = cfftRegistry()->invoke('cash_flow_forecast', $user, ['horizon_days' => 60, 'scenario' => 'base'])->data;
    $pessimistic = cfftRegistry()->invoke('cash_flow_forecast', $user, ['horizon_days' => 60, 'scenario' => 'pessimistic'])->data;

    expect($base['total_inflows'])->toBe('10000000.00')
        ->and($pessimistic['total_inflows'])->toBe('9000000.00');
});

test('cash_flow_forecast: hasil nol PII dan tanpa daftar transaksi individual', function () {
    $branch = Branch::factory()->create();
    $customer = Customer::factory()->create(['name' => 'Pelanggan Rahasia Satu', 'email' => 'rahasia.pelanggan@perusahaan.contoh']);
    $supplier = Supplier::factory()->create(['name' => 'Pemasok Rahasia Dua']);

    CustomerInvoice::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'invoice_number' => 'INV-PII-0001',
        'status' => 'sent',
        'currency' => 'IDR',
        'due_date' => '2026-06-08',
        'amount_due' => '4000000.00',
    ]);
    SupplierBill::factory()->create([
        'branch_id' => $branch->id,
        'supplier_id' => $supplier->id,
        'bill_number' => 'BILL-PII-0001',
        'status' => 'confirmed',
        'currency' => 'IDR',
        'due_date' => '2026-06-09',
        'amount_due' => '1500000.00',
    ]);
    cfftAdjustment($branch, 'outflow', '777000.00', 'Gaji Budi Santoso bonus tahunan');

    $result = cfftRegistry()->invoke('cash_flow_forecast', cfftUser(['cash_flow_forecast_report'], $branch), ['horizon_days' => 30]);
    $json = (string) json_encode($result->data, JSON_UNESCAPED_UNICODE);

    expect($result->data['total_inflows'])->toBe('4000000.00')
        ->and($json)->not->toContain('Pelanggan Rahasia Satu')
        ->and($json)->not->toContain('Pemasok Rahasia Dua')
        ->and($json)->not->toContain('rahasia.pelanggan@perusahaan.contoh')
        ->and($json)->not->toContain('INV-PII-0001')
        ->and($json)->not->toContain('BILL-PII-0001')
        ->and($json)->not->toContain('Budi Santoso')
        ->and($result->data)->not->toHaveKeys(['drilldown_items', 'unscheduled_items', 'shortfall_alerts'])
        ->and(array_keys($result->data['buckets'][0]))->toBe([
            'label', 'period_start', 'period_end', 'inflows', 'outflows', 'closing_balance', 'is_shortfall', 'by_source',
        ]);
});

test('cash_flow_forecast: isolasi cabang strict, cabang lain ditolak 403 dan data cabang lain tidak bocor', function () {
    $a = Branch::factory()->create();
    $b = Branch::factory()->create();
    cfftAdjustment($a, 'inflow', '1111100.00', 'Penerimaan cabang A');
    cfftAdjustment($b, 'inflow', '2222200.00', 'Penerimaan cabang B');

    $user = cfftUser(['cash_flow_forecast_report'], $a);
    $data = cfftRegistry()->invoke('cash_flow_forecast', $user, ['horizon_days' => 30])->data;

    expect($data['total_inflows'])->toBe('1111100.00')
        ->and((string) json_encode($data))->not->toContain('2222200.00');

    try {
        cfftRegistry()->invoke('cash_flow_forecast', $user, ['branch_id' => $b->id]);
        test()->fail('Diharapkan 403 untuk cabang lain.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(403)
            ->and($exception->errorCode)->toBe('assistant.branch_forbidden');
    }
});

test('cash_flow_forecast: view_all_branches menggabungkan seluruh cabang', function () {
    $a = Branch::factory()->create();
    $b = Branch::factory()->create();
    cfftAdjustment($a, 'inflow', '1000000.00', 'Penerimaan cabang A');
    cfftAdjustment($b, 'inflow', '2000000.00', 'Penerimaan cabang B');

    $user = cfftUser(['cash_flow_forecast_report', 'view_all_branches']);
    $data = cfftRegistry()->invoke('cash_flow_forecast', $user, ['horizon_days' => 30])->data;
    $onlyB = cfftRegistry()->invoke('cash_flow_forecast', $user, ['horizon_days' => 30, 'branch_id' => $b->id])->data;

    expect($data['branch_id'])->toBeNull()
        ->and($data['total_inflows'])->toBe('3000000.00')
        ->and($onlyB['total_inflows'])->toBe('2000000.00');
});

test('cash_flow_forecast: tanpa izin atau tanpa cabang aktif ditolak', function () {
    $branch = Branch::factory()->create();

    expect(fn () => cfftRegistry()->invoke('cash_flow_forecast', cfftUser([], $branch), []))
        ->toThrow(ApiErrorException::class);

    // Employee tanpa Employment aktif dan tanpa view_all_branches -> 403 (bukan data seluruh perusahaan).
    expect(fn () => cfftRegistry()->invoke('cash_flow_forecast', cfftUser(['cash_flow_forecast_report']), []))
        ->toThrow(ApiErrorException::class);

    expect(cfftRegistry()->toolsForUser(cfftUser([], $branch)))->toBe([]);
});

test('cash_flow_forecast: parameter tidak valid ditolak', function (array $args) {
    $branch = Branch::factory()->create();

    expect(fn () => cfftRegistry()->invoke('cash_flow_forecast', cfftUser(['cash_flow_forecast_report'], $branch), $args))
        ->toThrow(ValidationException::class);
})->with([
    'horizon di luar pilihan' => [['horizon_days' => 45]],
    'horizon bukan integer' => [['horizon_days' => '90']],
    'skenario tidak dikenal' => [['scenario' => 'extreme']],
    'argumen tak dikenal' => [['employee_id' => 1]],
    'branch_id nol' => [['branch_id' => 0]],
    'branch_id negatif' => [['branch_id' => -3]],
    'branch_id boolean true' => [['branch_id' => true]],
    'branch_id boolean false' => [['branch_id' => false]],
    'branch_id array' => [['branch_id' => [1]]],
    'horizon boolean true' => [['horizon_days' => true]],
    'horizon array' => [['horizon_days' => [30]]],
    'skenario boolean' => [['scenario' => true]],
    'skenario array' => [['scenario' => ['base']]],
]);

test('cash_flow_forecast: invoke langsung memvalidasi horizon dan skenario tanpa registry', function () {
    $branch = Branch::factory()->create();
    $tool = app(CashFlowForecastTool::class);
    $user = cfftUser(['cash_flow_forecast_report'], $branch);

    expect(fn () => $tool->invoke($user, ['horizon_days' => 7]))->toThrow(ValidationException::class)
        ->and(fn () => $tool->invoke($user, ['scenario' => 'x']))->toThrow(ValidationException::class);
});

test('cash_flow_forecast: invoke langsung menolak boolean dan array (bukan dikonversi ke 1)', function (array $args) {
    $branch = Branch::factory()->create();
    $tool = app(CashFlowForecastTool::class);
    $user = cfftUser(['cash_flow_forecast_report'], $branch);

    expect(fn () => $tool->invoke($user, $args))->toThrow(ValidationException::class);
})->with([
    'branch_id true' => [['branch_id' => true]],
    'branch_id false' => [['branch_id' => false]],
    'branch_id array' => [['branch_id' => [1]]],
    'horizon_days true' => [['horizon_days' => true]],
    'horizon_days array' => [['horizon_days' => [30]]],
    'scenario true' => [['scenario' => true]],
    'scenario array' => [['scenario' => ['base']]],
]);

test('cash_flow_forecast: skema ketat dan metadata tool', function () {
    $tool = app(CashFlowForecastTool::class);
    $schema = $tool->inputSchema();

    expect($tool->name())->toBe('cash_flow_forecast')
        ->and($tool->scopeMode())->toBe('branch')
        ->and($tool->permissionsAny())->toBe(['cash_flow_forecast_report'])
        ->and($schema['additionalProperties'])->toBeFalse()
        ->and(array_keys($schema['properties']))->toBe(['horizon_days', 'scenario', 'branch_id'])
        ->and($schema['properties']['horizon_days']['enum'])->toBe([30, 60, 90, 180])
        ->and($schema['properties']['scenario']['enum'])->toBe(['base', 'optimistic', 'pessimistic']);
});

test('cash_flow_forecast: terdaftar di registri produksi, selector, dan katalog tautan laporan', function () {
    expect(app(ToolRegistry::class)->get('cash_flow_forecast'))->toBeInstanceOf(CashFlowForecastTool::class);

    $definitions = [
        ['type' => 'function', 'function' => ['name' => 'cash_flow_forecast', 'description' => 'x', 'parameters' => ['type' => 'object']]],
        ['type' => 'function', 'function' => ['name' => 'stock_on_hand', 'description' => 'x', 'parameters' => ['type' => 'object']]],
    ];
    $byKeyword = array_column(array_column((new ContextualToolSelector)->select($definitions, 'Bagaimana proyeksi kas 90 hari?'), 'function'), 'name');
    $byPage = array_column(array_column((new ContextualToolSelector)->select($definitions, 'halo', '/reports/cash-flow-forecast'), 'function'), 'name');

    expect($byKeyword[0])->toBe('cash_flow_forecast')
        ->and($byPage[0])->toBe('cash_flow_forecast');

    $user = cfftUser(['cash_flow_forecast_report']);

    expect(app(ReportLinkCatalog::class)->buildLink($user, 'cash-flow-forecast', ['scenario' => 'pessimistic', 'horizon_days' => 60, 'employee_id' => 9]))
        ->toBe('/reports/cash-flow-forecast?scenario=pessimistic&horizon_days=60')
        ->and(app(ReportLinkCatalog::class)->buildLink(cfftUser([]), 'cash-flow-forecast'))->toBeNull();
});
