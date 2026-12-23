<?php

use App\Actions\Concerns\TransactionMappedIndexConfigurations;
use App\Http\Requests\ApPayments\IndexApPaymentRequest;
use App\Http\Requests\ArReceipts\IndexArReceiptRequest;
use App\Http\Requests\CreditNotes\IndexCreditNoteRequest;
use App\Http\Requests\CustomerInvoices\IndexCustomerInvoiceRequest;
use App\Http\Requests\GoodsReceipts\IndexGoodsReceiptRequest;
use App\Http\Requests\PurchaseOrders\IndexPurchaseOrderRequest;
use App\Http\Requests\PurchaseRequests\IndexPurchaseRequestRequest;
use App\Http\Requests\SupplierBills\IndexSupplierBillRequest;
use App\Http\Requests\SupplierReturns\IndexSupplierReturnRequest;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

/*
 * Setiap filter dan urutan yang diterima Index*Request harus benar-benar dipakai daftarnya (#1933).
 * Kasus uji diturunkan dari rules() request, jadi filter atau urutan baru otomatis ikut teruji.
 */
uses(RefreshDatabase::class)->group('architecture');

/** Key konfigurasi, sama dengan nama tabel => request daftar. Slug URL dan nama izin mengikuti key. */
const TLFS_MODULES = [
    'customer_invoices' => IndexCustomerInvoiceRequest::class,
    'ar_receipts' => IndexArReceiptRequest::class,
    'credit_notes' => IndexCreditNoteRequest::class,
    'ap_payments' => IndexApPaymentRequest::class,
    'goods_receipts' => IndexGoodsReceiptRequest::class,
    'purchase_orders' => IndexPurchaseOrderRequest::class,
    'purchase_requests' => IndexPurchaseRequestRequest::class,
    'supplier_bills' => IndexSupplierBillRequest::class,
    'supplier_returns' => IndexSupplierReturnRequest::class,
];

/** Urutan yang namanya bukan nama kolom. */
const TLFS_SORT_ALIASES = [
    'customer' => 'customer_id',
    'supplier' => 'supplier_id',
    'branch' => 'branch_id',
    'warehouse' => 'warehouse_id',
    'department' => 'department_id',
    'requester' => 'requested_by',
    'purchase_order' => 'purchase_order_id',
    'goods_receipt' => 'goods_receipt_id',
];

/** Kolom FK => model induknya. */
const TLFS_PARENTS = [
    'customer_id' => Customer::class,
    'supplier_id' => Supplier::class,
    'branch_id' => Branch::class,
    'warehouse_id' => Warehouse::class,
    'department_id' => Department::class,
    'fiscal_year_id' => FiscalYear::class,
    'bank_account_id' => Account::class,
    'customer_invoice_id' => CustomerInvoice::class,
    'purchase_order_id' => PurchaseOrder::class,
    'goods_receipt_id' => GoodsReceipt::class,
    'received_by' => Employee::class,
    'requested_by' => Employee::class,
];

/**
 * @return list<string>
 */
function tlfsFilterKeys(string $module): array
{
    $inputs = array_keys((new (TLFS_MODULES[$module]))->rules());

    return array_values(array_filter(
        array_diff($inputs, ['search', 'sort_by', 'sort_direction', 'page', 'per_page']),
        fn (string $input): bool => ! str_contains($input, '.'),
    ));
}

/**
 * Nilai aturan `in:` sebuah input, termasuk input array (`status.*`). Kosong bila tidak dibatasi.
 *
 * @return list<string>
 */
function tlfsAllowedValues(string $module, string $input): array
{
    $rules = (new (TLFS_MODULES[$module]))->rules();
    $in = collect($rules[$input . '.*'] ?? $rules[$input] ?? [])
        ->first(fn (mixed $rule): bool => is_string($rule) && str_starts_with($rule, 'in:'));

    return $in === null ? [] : explode(',', Str::after($in, 'in:'));
}

function tlfsFilterColumn(string $key): string
{
    return preg_replace('/_(from|to|min|max)$/', '', $key);
}

function tlfsSortColumn(string $sort): string
{
    return TLFS_SORT_ALIASES[$sort] ?? $sort;
}

/**
 * Nilai satu kolom untuk tiga baris uji: semuanya berbeda dan tidak urut menurut id. Nominal terkecil 0
 * supaya batas angka nol ikut teruji; jatuh di baris draft, yang amount_due-nya memang dipaksa 0 oleh model.
 *
 * @return array{0: mixed, 1: mixed, 2: mixed}
 */
function tlfsColumnValues(string $module, string $column, string $type): array
{
    if (isset(TLFS_PARENTS[$column])) {
        [$first, $second, $third] = TLFS_PARENTS[$column]::factory()->count(3)->create()->modelKeys();

        return [$third, $first, $second];
    }

    $allowed = tlfsAllowedValues($module, $column);

    if ($allowed !== []) {
        return [$allowed[1], $allowed[0], $allowed[2]];
    }

    return match ($type) {
        'date' => ['2026-03-20', '2026-03-10', '2026-03-15'],
        'timestamp' => ['2026-03-20 08:00:00', '2026-03-10 08:00:00', '2026-03-15 08:00:00'],
        'decimal' => ['900', '0', '400'],
        default => $column === 'currency' ? ['SGD', 'IDR', 'USD'] : ["{$column} C", "{$column} A", "{$column} B"],
    };
}

/**
 * Tiga baris yang nilainya berbeda di setiap kolom yang bisa dicari, disaring, atau diurutkan.
 *
 * @return Collection<int, array<string, mixed>> atribut per id baris
 */
function tlfsCreateRows(string $module): Collection
{
    ['model_class' => $model, 'search_fields' => $searchFields] = TransactionMappedIndexConfigurations::for($module);
    $types = array_column(Schema::getColumns($module), 'type_name', 'name');

    $values = collect([
        ...$searchFields,
        ...array_map(tlfsFilterColumn(...), tlfsFilterKeys($module)),
        ...array_map(tlfsSortColumn(...), tlfsAllowedValues($module, 'sort_by')),
    ])
        ->unique()
        ->reject(fn (string $column): bool => $column === 'id')
        ->mapWithKeys(fn (string $column): array => [$column => tlfsColumnValues($module, $column, $types[$column])]);

    return collect([0, 1, 2])->mapWithKeys(function (int $row) use ($model, $values): array {
        $attributes = $values->map(fn (array $columnValues): mixed => $columnValues[$row])->all();

        return [$model::factory()->create($attributes)->id => $attributes];
    });
}

function tlfsActingAsViewer(string $module): void
{
    Sanctum::actingAs(createTestUserWithPermissions([Str::singular($module)]), ['*']);
}

/**
 * @param  array<string, mixed>  $query
 * @return list<int> id menurut urutan di respons
 */
function tlfsListedIds(string $module, array $query): array
{
    return getJson('/api/' . str_replace('_', '-', $module) . '?' . http_build_query($query))
        ->assertOk()
        ->json('data.*.id');
}

test('konfigurasi daftar memuat persis filter dan urutan yang diterima request', function () {
    $configurations = (new ReflectionClassConstant(TransactionMappedIndexConfigurations::class, 'CONFIGURATIONS'))->getValue();

    // Modul baru di konfigurasi harus ikut diuji di sini.
    expect(array_keys($configurations))->toEqualCanonicalizing(array_keys(TLFS_MODULES));

    $mismatches = collect($configurations)->map(function (array $configuration, string $module): array {
        $filterKeys = tlfsFilterKeys($module);
        $sortColumns = array_map(tlfsSortColumn(...), tlfsAllowedValues($module, 'sort_by'));

        return array_filter([
            'filter diabaikan' => array_values(array_diff($filterKeys, $configuration['filter_keys'])),
            'filter tidak diterima request' => array_values(array_diff($configuration['filter_keys'], $filterKeys)),
            'urutan diabaikan' => array_values(array_diff($sortColumns, $configuration['allowed_sorts'])),
            'urutan tidak diterima request' => array_values(array_diff($configuration['allowed_sorts'], $sortColumns)),
        ]);
    });

    expect($mismatches->filter()->all())->toBe([]);
});

test('setiap pencarian dan filter daftar menyisakan satu baris yang cocok', function (string $module) {
    $rows = tlfsCreateRows($module);
    tlfsActingAsViewer($module);

    // Kontrol: tanpa filter ketiga baris tampil, jadi baris yang hilang memang hasil filter.
    expect(tlfsListedIds($module, []))->toEqualCanonicalizing($rows->keys()->all());

    $ignored = [];

    foreach (TransactionMappedIndexConfigurations::for($module)['search_fields'] as $column) {
        if (tlfsListedIds($module, ['search' => $rows->first()[$column]]) !== [$rows->keys()->first()]) {
            $ignored[] = "search {$column}";
        }
    }

    foreach (tlfsFilterKeys($module) as $key) {
        $column = tlfsFilterColumn($key);
        $sorted = $rows->sortBy($column);
        // Batas atas memakai nilai terkecil dan batas bawah nilai terbesar, jadi hanya satu baris yang lolos.
        $target = Str::endsWith($key, ['_to', '_max']) ? $sorted->take(1) : $sorted->take(-1);

        if (tlfsListedIds($module, [$key => $target->first()[$column]]) !== $target->keys()->all()) {
            $ignored[] = $key;
        }
    }

    expect($ignored)->toBe([]);
})->with(array_keys(TLFS_MODULES));

test('setiap urutan daftar dipakai ke dua arah', function (string $module) {
    tlfsCreateRows($module);
    tlfsActingAsViewer($module);

    $model = TransactionMappedIndexConfigurations::for($module)['model_class'];
    $ignored = [];

    foreach (tlfsAllowedValues($module, 'sort_by') as $sort) {
        foreach (['asc', 'desc'] as $direction) {
            $expected = $model::query()->orderBy(tlfsSortColumn($sort), $direction)->pluck('id')->all();

            if (tlfsListedIds($module, ['sort_by' => $sort, 'sort_direction' => $direction]) !== $expected) {
                $ignored[] = "{$sort} {$direction}";
            }
        }
    }

    expect($ignored)->toBe([]);
})->with(array_keys(TLFS_MODULES));

test('amount_due_max=0 hanya menampilkan dokumen lunas', function (string $module, string $model) {
    $paid = $model::factory()->paid()->create();
    $outstanding = $model::factory()->create(['status' => 'partially_paid', 'amount_due' => '0.01']);
    tlfsActingAsViewer($module);

    expect(tlfsListedIds($module, ['amount_due_max' => '0']))->toBe([$paid->id])
        ->and(tlfsListedIds($module, ['amount_due_max' => '']))->toEqualCanonicalizing([$paid->id, $outstanding->id]);
})->with([
    'customer-invoices' => ['customer_invoices', CustomerInvoice::class],
    'supplier-bills' => ['supplier_bills', SupplierBill::class],
]);

test('pencarian supplier-bills menemukan nomor faktur pemasok dan termin', function (string $column, string $value, string $keyword) {
    $bill = SupplierBill::factory()->create([$column => $value]);
    SupplierBill::factory()->create(['supplier_invoice_number' => null, 'payment_terms' => null]);
    tlfsActingAsViewer('supplier_bills');

    expect(tlfsListedIds('supplier_bills', ['search' => $keyword]))->toBe([$bill->id]);
})->with([
    'supplier_invoice_number' => ['supplier_invoice_number', 'FKT/2026/0417', '2026/0417'],
    'payment_terms' => ['payment_terms', 'Net 45', 'net 45'],
]);
