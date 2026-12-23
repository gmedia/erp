<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\DocumentSequence;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\OvertimeRateConfig;
use App\Models\OvertimeRequest;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesQuotation;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('document-sequences');

/*
 * Nomor dokumen lintas perusahaan (#1943): kolom nomor kelima dokumen ini unik di semua perusahaan, sedangkan
 * counter `document_sequences` dihitung per perusahaan. Dokumen dibuat lewat endpoint API sebenarnya.
 */

const MCDN_DATE = '2026-06-10';

const MCDN_PERMISSIONS = [
    'document_sequence', 'document_sequence.create', 'document_sequence.edit',
    'sales_quotation', 'sales_quotation.create',
    'sales_order', 'sales_order.create',
    'delivery_order', 'delivery_order.create',
    'sales_return', 'sales_return.create',
    'hr_overtime', 'hr_overtime.create',
];

/** Jenis dokumen, kolom nomor yang unik, dan awalan bawaannya. */
const MCDN_DOCUMENTS = [
    'penawaran penjualan' => ['sales_quotation', 'quotation_number', 'SQ'],
    'pesanan penjualan' => ['sales_order', 'order_number', 'SO'],
    'surat jalan' => ['delivery_order', 'delivery_number', 'DO'],
    'retur penjualan' => ['sales_return', 'return_number', 'SR'],
    'pengajuan lembur' => ['overtime_request', 'request_number', 'HR-OT'],
];

/**
 * Satu perusahaan lengkap dengan user yang tidak dibatasi cabang.
 *
 * @return array{company: Company, branch: Branch, warehouse: Warehouse, customer: Customer, employee: Employee, user: User}
 */
function mcdnTenant(Company $company): array
{
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $employee = Employee::factory()->create();
    Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => $company->id, 'branch_id' => $branch->id]);

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => Warehouse::factory()->create(['branch_id' => $branch->id]),
        'customer' => Customer::factory()->create(['branch_id' => $branch->id]),
        'employee' => $employee,
        'user' => createCompanyUser($company, MCDN_PERMISSIONS),
    ];
}

/** SO terkonfirmasi dengan satu baris stok, sebagai sumber surat jalan. */
function mcdnConfirmedOrderItem(array $tenant): SalesOrderItem
{
    $order = SalesOrder::factory()->create([
        'company_id' => $tenant['company']->id,
        'branch_id' => $tenant['branch']->id,
        'customer_id' => $tenant['customer']->id,
        'status' => SalesOrder::STATUS_CONFIRMED,
    ]);

    return SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => Product::factory()->create(['type' => 'finished_good'])->id,
        'warehouse_id' => $tenant['warehouse']->id,
        'quantity' => '10.00',
        'delivered_quantity' => '10.00',
    ]);
}

/** Surat jalan terkirim dengan satu baris, sebagai sumber retur. */
function mcdnDispatchedDeliveryItem(array $tenant): DeliveryOrderItem
{
    $orderItem = mcdnConfirmedOrderItem($tenant);

    $delivery = DeliveryOrder::query()->create([
        'delivery_number' => 'SJ-' . uniqid(),
        'sales_order_id' => $orderItem->sales_order_id,
        'customer_id' => $tenant['customer']->id,
        'branch_id' => $tenant['branch']->id,
        'warehouse_id' => $tenant['warehouse']->id,
        'company_id' => $tenant['company']->id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'delivery_date' => MCDN_DATE,
        'status' => DeliveryOrder::STATUS_DISPATCHED,
    ]);

    return DeliveryOrderItem::query()->create([
        'delivery_order_id' => $delivery->id,
        'sales_order_item_id' => $orderItem->id,
        'product_id' => $orderItem->product_id,
        'quantity_ordered' => '10.00',
        'quantity_delivered' => '10.00',
        'unit_cost' => '50000.00',
        'cogs_amount' => '0.00',
    ]);
}

/** Membuat satu dokumen lewat endpoint API-nya sebagai user perusahaan $tenant. */
function mcdnPost(string $documentType, array $tenant): TestResponse
{
    $salesHeader = [
        'customer_id' => $tenant['customer']->id,
        'branch_id' => $tenant['branch']->id,
        'items' => [['item_type' => 'service', 'description' => 'Jasa instalasi', 'quantity' => 1, 'unit_price' => 100000]],
    ];

    [$path, $payload] = match ($documentType) {
        'sales_quotation' => ['sales-quotations', [...$salesHeader, 'quotation_date' => MCDN_DATE]],
        'sales_order' => ['sales-orders', [...$salesHeader, 'order_date' => MCDN_DATE]],
        'delivery_order' => ['delivery-orders', (function () use ($tenant): array {
            $item = mcdnConfirmedOrderItem($tenant);

            return [
                'sales_order_id' => $item->sales_order_id,
                'warehouse_id' => $tenant['warehouse']->id,
                'delivery_date' => MCDN_DATE,
                'items' => [['sales_order_item_id' => $item->id, 'quantity_delivered' => '1.00']],
            ];
        })()],
        'sales_return' => ['sales-returns', (function () use ($tenant): array {
            $item = mcdnDispatchedDeliveryItem($tenant);

            return [
                'delivery_order_id' => $item->delivery_order_id,
                'return_date' => MCDN_DATE,
                'reason' => 'damaged',
                'items' => [['delivery_order_item_id' => $item->id, 'quantity' => '1.00']],
            ];
        })()],
        'overtime_request' => ['overtime-requests', [
            'employee_id' => $tenant['employee']->id,
            'branch_id' => $tenant['branch']->id,
            'overtime_date' => MCDN_DATE,
            'start_time' => '17:00',
            'end_time' => '19:00',
            'day_type' => 'workday',
            'reason' => 'Penyelesaian laporan bulanan',
        ]],
    };

    Sanctum::actingAs($tenant['user']);

    return postJson("/api/{$path}", $payload);
}

/**
 * Nomor yang terbit bila dokumen dibuat bergantian oleh perusahaan-perusahaan pada $order.
 *
 * @param  list<array<string, mixed>>  $order
 * @return list<string>
 */
function mcdnNumbers(string $documentType, string $column, array $order): array
{
    return array_map(
        static fn (array $tenant): string => mcdnPost($documentType, $tenant)->assertCreated()->json("data.{$column}"),
        $order,
    );
}

/** Definisi nomor dibuat lewat API layar Nomor Dokumen sebagai user perusahaan $tenant. */
function mcdnDefine(string $documentType, array $tenant, array $definition = []): string
{
    Sanctum::actingAs($tenant['user']);

    return postJson('/api/document-sequences', [
        'document_type' => $documentType,
        'prefix' => 'NSJ',
        'reset_policy' => 'yearly',
        ...$definition,
    ])->assertCreated()->json('data.ulid');
}

beforeEach(function () {
    FiscalYear::factory()->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);
    OvertimeRateConfig::factory()->create(['hour_tier_from' => 1, 'hour_tier_to' => null]);

    $this->first = mcdnTenant(Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail());
    $this->second = mcdnTenant(Company::factory()->create());
});

test('dua perusahaan membuat dokumen di tahun yang sama tanpa nomor bentrok', function (string $documentType, string $column, string $prefix) {
    // Melanjutkan dari nomor tertinggi di semua perusahaan, jadi urutan di tiap perusahaan bisa melompat.
    expect(mcdnNumbers($documentType, $column, [$this->first, $this->first, $this->second, $this->first]))->toBe([
        "{$prefix}-2026-000001",
        "{$prefix}-2026-000002",
        "{$prefix}-2026-000003",
        "{$prefix}-2026-000004",
    ]);
})->with(MCDN_DOCUMENTS);

test('dua perusahaan dengan awalan khusus yang sama tetap bisa membuat dokumen', function (string $documentType, string $column) {
    mcdnDefine($documentType, $this->first);
    mcdnDefine($documentType, $this->second);

    expect(mcdnNumbers($documentType, $column, [$this->first, $this->first, $this->second, $this->first]))
        ->toBe(['NSJ-2026-000001', 'NSJ-2026-000002', 'NSJ-2026-000003', 'NSJ-2026-000004']);
})->with(MCDN_DOCUMENTS);

test('mengganti awalan menjadi sama di tengah tahun tidak menerbitkan nomor ganda', function () {
    $definitions = [
        [$this->first, mcdnDefine('sales_order', $this->first, ['prefix' => 'PJA'])],
        [$this->second, mcdnDefine('sales_order', $this->second, ['prefix' => 'PJB'])],
    ];
    expect(mcdnNumbers('sales_order', 'order_number', [$this->first, $this->second]))->toBe(['PJA-2026-000001', 'PJB-2026-000001']);

    foreach ($definitions as [$tenant, $ulid]) {
        Sanctum::actingAs($tenant['user']);
        putJson("/api/document-sequences/{$ulid}", ['prefix' => 'NSJ'])->assertOk();
    }

    expect(mcdnNumbers('sales_order', 'order_number', [$this->first, $this->second, $this->first]))
        ->toBe(['NSJ-2026-000002', 'NSJ-2026-000003', 'NSJ-2026-000004']);
});

test('format, reset, dan definisi cabang yang mencetak nomor sama tidak bentrok', function (array $definition, bool $perBranch, array $expected) {
    foreach ([$this->first, $this->second] as $tenant) {
        mcdnDefine('sales_quotation', $tenant, [...$definition, 'branch_id' => $perBranch ? $tenant['branch']->id : null]);
    }

    expect(mcdnNumbers('sales_quotation', 'quotation_number', [$this->first, $this->second, $this->first]))->toBe($expected);
})->with([
    'format khusus' => [['format_pattern' => '{PREFIX}/{YYYY}/{SEQ}'], false, ['NSJ/2026/000001', 'NSJ/2026/000002', 'NSJ/2026/000003']],
    'urutan di depan' => [['format_pattern' => '{SEQ}/{PREFIX}/{YYYY}'], false, ['000001/NSJ/2026', '000002/NSJ/2026', '000003/NSJ/2026']],
    'reset bulanan' => [['format_pattern' => '{PREFIX}/{YYYY}/{MM}/{SEQ}', 'reset_policy' => 'monthly'], false, ['NSJ/2026/06/000001', 'NSJ/2026/06/000002', 'NSJ/2026/06/000003']],
    'tanpa reset' => [['format_pattern' => '{PREFIX}-{SEQ}', 'reset_policy' => 'never'], false, ['NSJ-000001', 'NSJ-000002', 'NSJ-000003']],
    'definisi cabang' => [[], true, ['NSJ-2026-000001', 'NSJ-2026-000002', 'NSJ-2026-000003']],
]);

test('hanya nomor dengan format yang sama yang dilanjutkan', function (string $existing, array $definition, string $expected) {
    SalesQuotation::factory()->create(['quotation_number' => $existing]);
    mcdnDefine('sales_quotation', $this->second, $definition);

    expect(mcdnNumbers('sales_quotation', 'quotation_number', [$this->second]))->toBe([$expected]);
})->with([
    'tahun tidak dibaca sebagai nomor urut' => ['NSJ-2026-000007', ['format_pattern' => '{PREFIX}-{SEQ}', 'reset_policy' => 'never'], 'NSJ-000001'],
    'nomor manual yang melebihi batas integer diabaikan' => ['NSJ-2026-99999999999999999999', [], 'NSJ-2026-000001'],
    'awalan beda huruf besar kecil dianggap sama oleh indeks unik' => ['nsj-2026-000007', [], 'NSJ-2026-000008'],
]);

test('nomor lembur tidak hangus bila pengajuan gagal disimpan', function () {
    mcdnPost('overtime_request', $this->first)->assertCreated();

    OvertimeRequest::creating(fn () => throw new RuntimeException('gagal simpan'));
    mcdnPost('overtime_request', $this->first)->assertServerError();

    expect(DocumentSequence::query()->where('document_type', 'overtime_request')->where('period_key', '2026')->value('last_number'))->toBe(1);
});
