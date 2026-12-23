<?php

use App\Actions\ApPayments\ExportApPaymentsAction;
use App\Actions\ApprovalDelegations\ExportApprovalDelegationsAction;
use App\Actions\ArReceipts\ExportArReceiptsAction;
use App\Actions\CreditNotes\ExportCreditNotesAction;
use App\Actions\CustomerInvoices\ExportCustomerInvoicesAction;
use App\Actions\GoodsReceipts\ExportGoodsReceiptsAction;
use App\Actions\PeriodClosings\ExportPeriodClosingsAction;
use App\Actions\PurchaseOrders\ExportPurchaseOrdersAction;
use App\Actions\PurchaseRequests\ExportPurchaseRequestsAction;
use App\Actions\RecurringJournals\ExportRecurringJournalsAction;
use App\Actions\SupplierBills\ExportSupplierBillsAction;
use App\Actions\SupplierReturns\ExportSupplierReturnsAction;
use App\Http\Requests\ApPayments\ExportApPaymentRequest;
use App\Http\Requests\ApPayments\IndexApPaymentRequest;
use App\Http\Requests\ApprovalDelegations\ExportApprovalDelegationRequest;
use App\Http\Requests\ApprovalDelegations\IndexApprovalDelegationRequest;
use App\Http\Requests\ArReceipts\ExportArReceiptRequest;
use App\Http\Requests\ArReceipts\IndexArReceiptRequest;
use App\Http\Requests\CreditNotes\ExportCreditNoteRequest;
use App\Http\Requests\CreditNotes\IndexCreditNoteRequest;
use App\Http\Requests\CustomerInvoices\ExportCustomerInvoiceRequest;
use App\Http\Requests\CustomerInvoices\IndexCustomerInvoiceRequest;
use App\Http\Requests\GoodsReceipts\ExportGoodsReceiptRequest;
use App\Http\Requests\GoodsReceipts\IndexGoodsReceiptRequest;
use App\Http\Requests\PeriodClosings\ExportPeriodClosingRequest;
use App\Http\Requests\PeriodClosings\IndexPeriodClosingRequest;
use App\Http\Requests\PurchaseOrders\ExportPurchaseOrderRequest;
use App\Http\Requests\PurchaseOrders\IndexPurchaseOrderRequest;
use App\Http\Requests\PurchaseRequests\ExportPurchaseRequestRequest;
use App\Http\Requests\PurchaseRequests\IndexPurchaseRequestRequest;
use App\Http\Requests\RecurringJournals\ExportRecurringJournalRequest;
use App\Http\Requests\RecurringJournals\IndexRecurringJournalRequest;
use App\Http\Requests\SupplierBills\ExportSupplierBillRequest;
use App\Http\Requests\SupplierBills\IndexSupplierBillRequest;
use App\Http\Requests\SupplierReturns\ExportSupplierReturnRequest;
use App\Http\Requests\SupplierReturns\IndexSupplierReturnRequest;
use App\Models\Account;
use App\Models\ApPayment;
use App\Models\ApprovalDelegation;
use App\Models\ArReceipt;
use App\Models\Branch;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\PeriodClosing;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\RecurringJournal;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierReturn;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('exports');

beforeEach(function () {
    Storage::fake('public');
});

/**
 * Modul yang isi dan urutan ekspornya harus sama dengan daftar di layar, per slug URL.
 *
 * @return array<string, array{model: class-string, permissions: list<string>, index: class-string, export: class-string, action: class-string}>
 */
function tefpModules(): array
{
    return [
        'customer-invoices' => [
            'model' => CustomerInvoice::class,
            'permissions' => ['customer_invoice'],
            'index' => IndexCustomerInvoiceRequest::class,
            'export' => ExportCustomerInvoiceRequest::class,
            'action' => ExportCustomerInvoicesAction::class,
        ],
        'credit-notes' => [
            'model' => CreditNote::class,
            'permissions' => ['credit_note'],
            'index' => IndexCreditNoteRequest::class,
            'export' => ExportCreditNoteRequest::class,
            'action' => ExportCreditNotesAction::class,
        ],
        'supplier-bills' => [
            'model' => SupplierBill::class,
            'permissions' => ['supplier_bill'],
            'index' => IndexSupplierBillRequest::class,
            'export' => ExportSupplierBillRequest::class,
            'action' => ExportSupplierBillsAction::class,
        ],
        'ap-payments' => [
            'model' => ApPayment::class,
            'permissions' => ['ap_payment'],
            'index' => IndexApPaymentRequest::class,
            'export' => ExportApPaymentRequest::class,
            'action' => ExportApPaymentsAction::class,
        ],
        'ar-receipts' => [
            'model' => ArReceipt::class,
            'permissions' => ['ar_receipt'],
            'index' => IndexArReceiptRequest::class,
            'export' => ExportArReceiptRequest::class,
            'action' => ExportArReceiptsAction::class,
        ],
        'purchase-requests' => [
            'model' => PurchaseRequest::class,
            'permissions' => ['purchase_request'],
            'index' => IndexPurchaseRequestRequest::class,
            'export' => ExportPurchaseRequestRequest::class,
            'action' => ExportPurchaseRequestsAction::class,
        ],
        'purchase-orders' => [
            'model' => PurchaseOrder::class,
            'permissions' => ['purchase_order'],
            'index' => IndexPurchaseOrderRequest::class,
            'export' => ExportPurchaseOrderRequest::class,
            'action' => ExportPurchaseOrdersAction::class,
        ],
        'goods-receipts' => [
            'model' => GoodsReceipt::class,
            'permissions' => ['goods_receipt'],
            'index' => IndexGoodsReceiptRequest::class,
            'export' => ExportGoodsReceiptRequest::class,
            'action' => ExportGoodsReceiptsAction::class,
        ],
        'supplier-returns' => [
            'model' => SupplierReturn::class,
            'permissions' => ['supplier_return'],
            'index' => IndexSupplierReturnRequest::class,
            'export' => ExportSupplierReturnRequest::class,
            'action' => ExportSupplierReturnsAction::class,
        ],
        'approval-delegations' => [
            'model' => ApprovalDelegation::class,
            // Tanpa manage_all hanya delegasi milik sendiri yang terlihat.
            'permissions' => ['approval_delegation', 'approval_delegation.manage_all'],
            'index' => IndexApprovalDelegationRequest::class,
            'export' => ExportApprovalDelegationRequest::class,
            'action' => ExportApprovalDelegationsAction::class,
        ],
        'period-closings' => [
            'model' => PeriodClosing::class,
            'permissions' => ['period_closing'],
            'index' => IndexPeriodClosingRequest::class,
            'export' => ExportPeriodClosingRequest::class,
            'action' => ExportPeriodClosingsAction::class,
        ],
        'recurring-journals' => [
            'model' => RecurringJournal::class,
            'permissions' => ['recurring_journal'],
            'index' => IndexRecurringJournalRequest::class,
            'export' => ExportRecurringJournalRequest::class,
            'action' => ExportRecurringJournalsAction::class,
        ],
    ];
}

/**
 * Baris cocok tepat di batas tanggal, baris lain satu hari di luarnya.
 *
 * @return list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: string}>
 */
function tefpDateRange(string $column, ?string $keyPrefix = null): array
{
    $keyPrefix ??= $column;

    return [
        [$keyPrefix . '_from', [$column => '2026-03-05'], [$column => '2026-03-04'], '2026-03-05'],
        [$keyPrefix . '_to', [$column => '2026-03-05'], [$column => '2026-03-06'], '2026-03-05'],
    ];
}

/**
 * Baris cocok tepat di batas nominal, baris lain satu sen di luarnya.
 *
 * @param  array<string, mixed>  $shared  atribut yang sama di kedua baris
 * @return list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: string}>
 */
function tefpAmountRange(string $column, array $shared = []): array
{
    return [
        [$column . '_min', [...$shared, $column => 500], [...$shared, $column => 499.99], '500'],
        [$column . '_max', [...$shared, $column => 500], [...$shared, $column => 500.01], '500'],
    ];
}

/**
 * Pencarian tepat `0`, yang dianggap kosong oleh empty(). Kolom pencarian lain dibuat tanpa angka 0.
 *
 * @param  string  $column  kolom teks yang membedakan kedua baris
 * @param  string|null  $numberColumn  kolom nomor dokumen, bila ikut dicari
 * @param  array<string, mixed>  $shared  atribut yang sama di kedua baris
 * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: string}
 */
function tefpSearchZero(string $column, ?string $numberColumn = null, array $shared = []): array
{
    $row = fn (string $text, string $number): array => [
        ...$shared,
        $column => $text,
        ...($numberColumn === null ? [] : [$numberColumn => $number]),
    ];

    return ['search', $row('Revisi 0', 'DOK-A'), $row('Revisi akhir', 'DOK-B'), '0'];
}

/**
 * Per modul: [key, atribut cocok, atribut tidak cocok, nilai filter]. Key ditulis persis seperti
 * `initialFilters` halaman, ditambah filter lain yang diterima request daftar.
 * Filter relasi cukup [key, model]; dua induknya dibuat di dalam test.
 *
 * @return array<string, list<array<int, mixed>>>
 */
function tefpFilterCases(): array
{
    $currency = ['currency', ['currency' => 'USD'], ['currency' => 'IDR'], 'USD'];

    return [
        'customer-invoices' => [
            ['search', ['notes' => 'Termin kedua proyek'], ['notes' => 'Pelunasan akhir'], 'Termin'],
            tefpSearchZero('notes', 'invoice_number', ['payment_terms' => null]),
            ['customer_id', Customer::class],
            ['branch_id', Branch::class],
            ['fiscal_year_id', FiscalYear::class],
            ['status', ['status' => 'sent'], ['status' => 'overdue'], 'sent'],
            $currency,
            ...tefpDateRange('invoice_date'),
            ...tefpDateRange('due_date'),
            ...tefpAmountRange('grand_total'),
            ...tefpAmountRange('amount_due', ['status' => 'sent']),
            ['amount_due_max', ['status' => 'sent', 'amount_due' => 0], ['status' => 'sent', 'amount_due' => 900], '0'],
        ],
        'credit-notes' => [
            ['search', ['notes' => 'Barang cacat produksi'], ['notes' => 'Potongan harga'], 'cacat'],
            tefpSearchZero('notes', 'credit_note_number'),
            ['customer_id', Customer::class],
            ['customer_invoice_id', CustomerInvoice::class],
            ['branch_id', Branch::class],
            ['fiscal_year_id', FiscalYear::class],
            ['reason', ['reason' => 'return'], ['reason' => 'discount'], 'return'],
            ['status', ['status' => 'confirmed'], ['status' => 'draft'], 'confirmed'],
            ...tefpDateRange('credit_note_date'),
            ...tefpAmountRange('grand_total'),
        ],
        'supplier-bills' => [
            ['search', ['notes' => 'Sewa gudang utama'], ['notes' => 'Tagihan listrik'], 'gudang'],
            tefpSearchZero('notes', 'bill_number', ['supplier_invoice_number' => null, 'payment_terms' => null]),
            ['supplier_id', Supplier::class],
            ['branch_id', Branch::class],
            ['fiscal_year_id', FiscalYear::class],
            ['status', ['status' => 'confirmed'], ['status' => 'draft'], 'confirmed'],
            $currency,
            ...tefpDateRange('bill_date'),
            ...tefpDateRange('due_date'),
            ...tefpAmountRange('grand_total'),
            ...tefpAmountRange('amount_due', ['status' => 'confirmed']),
            ['amount_due_max', ['status' => 'confirmed', 'amount_due' => 0], ['status' => 'confirmed', 'amount_due' => 900], '0'],
        ],
        'ap-payments' => [
            ['search', ['notes' => 'Sewa gudang utama'], ['notes' => 'Tagihan listrik'], 'gudang'],
            tefpSearchZero('notes', 'payment_number', ['reference' => null]),
            ['supplier_id', Supplier::class],
            ['branch_id', Branch::class],
            ['fiscal_year_id', FiscalYear::class],
            ['bank_account_id', Account::class],
            ['status', ['status' => 'confirmed'], ['status' => 'draft'], 'confirmed'],
            ['payment_method', ['payment_method' => 'giro'], ['payment_method' => 'cash'], 'giro'],
            $currency,
            ...tefpDateRange('payment_date'),
            ...tefpAmountRange('total_amount'),
        ],
        'ar-receipts' => [
            ['search', ['notes' => 'Termin kedua proyek'], ['notes' => 'Pelunasan akhir'], 'Termin'],
            tefpSearchZero('notes', 'receipt_number', ['reference' => null]),
            ['customer_id', Customer::class],
            ['branch_id', Branch::class],
            ['fiscal_year_id', FiscalYear::class],
            ['bank_account_id', Account::class],
            ['status', ['status' => 'confirmed'], ['status' => 'draft'], 'confirmed'],
            ['payment_method', ['payment_method' => 'giro'], ['payment_method' => 'cash'], 'giro'],
            $currency,
            ...tefpDateRange('receipt_date'),
            ...tefpAmountRange('total_amount'),
        ],
        'purchase-requests' => [
            ['search', ['notes' => 'Kabel jaringan kantor'], ['notes' => 'Kertas cetak'], 'jaringan'],
            tefpSearchZero('notes', 'pr_number', ['rejection_reason' => null]),
            ['branch_id', Branch::class],
            ['department_id', Department::class],
            ['requested_by', Employee::class],
            ['priority', ['priority' => 'urgent'], ['priority' => 'low'], 'urgent'],
            ['status', ['status' => 'approved'], ['status' => 'draft'], 'approved'],
            ...tefpDateRange('request_date'),
            ...tefpDateRange('required_date'),
            ...tefpAmountRange('estimated_amount'),
        ],
        'purchase-orders' => [
            ['search', ['notes' => 'Bongkar di dermaga barat'], ['notes' => 'Antar ke kantor'], 'dermaga'],
            tefpSearchZero('notes', 'po_number', ['payment_terms' => null, 'shipping_address' => null]),
            ['supplier_id', Supplier::class],
            ['warehouse_id', Warehouse::class],
            ['status', ['status' => 'confirmed'], ['status' => 'draft'], 'confirmed'],
            ['status', ['status' => 'closed'], ['status' => 'draft'], ['confirmed', 'closed']],
            $currency,
            ...tefpDateRange('order_date'),
            ...tefpDateRange('expected_delivery_date'),
            ...tefpAmountRange('grand_total'),
        ],
        'goods-receipts' => [
            ['search', ['notes' => 'Palet terakhir'], ['notes' => 'Kardus pertama'], 'Palet'],
            tefpSearchZero('notes', 'gr_number', ['supplier_delivery_note' => null]),
            ['purchase_order_id', PurchaseOrder::class],
            ['warehouse_id', Warehouse::class],
            ['status', ['status' => 'confirmed'], ['status' => 'draft'], 'confirmed'],
            ['received_by', Employee::class],
            ...tefpDateRange('receipt_date'),
        ],
        'supplier-returns' => [
            ['search', ['notes' => 'Segel rusak'], ['notes' => 'Salah ukuran'], 'Segel'],
            tefpSearchZero('notes', 'return_number'),
            ['purchase_order_id', PurchaseOrder::class],
            ['goods_receipt_id', GoodsReceipt::class],
            ['supplier_id', Supplier::class],
            ['warehouse_id', Warehouse::class],
            ['reason', ['reason' => 'damaged'], ['reason' => 'wrong_item'], 'damaged'],
            ['status', ['status' => 'confirmed'], ['status' => 'draft'], 'confirmed'],
            ...tefpDateRange('return_date'),
        ],
        'approval-delegations' => [
            ['search', ['reason' => 'Cuti tahunan'], ['reason' => 'Dinas luar kota'], 'Cuti'],
            tefpSearchZero('reason'),
            ['delegator_user_id', User::class],
            ['delegate_user_id', User::class],
            ['is_active', ['is_active' => true], ['is_active' => false], 'true'],
            ['is_active', ['is_active' => false], ['is_active' => true], 'false'],
            ...tefpDateRange('start_date'),
        ],
        'period-closings' => [
            ['search', ['notes' => 'Penutupan setelah audit'], ['notes' => 'Penutupan rutin'], 'audit'],
            tefpSearchZero('notes'),
            ['status', ['status' => 'closed'], ['status' => 'draft'], 'closed'],
            ['closing_type', ['closing_type' => 'annual'], ['closing_type' => 'monthly'], 'annual'],
            ['fiscal_year_id', FiscalYear::class],
            ['period_month', ['period_month' => 3], ['period_month' => 4], '3'],
            ['period_year', ['period_year' => 2026], ['period_year' => 2025], '2026'],
        ],
        'recurring-journals' => [
            ['search', ['description' => 'Sewa kantor pusat'], ['description' => 'Penyusutan aset'], 'Sewa'],
            tefpSearchZero('description', shared: ['name' => 'Jurnal sewa']),
            ['frequency', ['frequency' => 'monthly'], ['frequency' => 'annual'], 'monthly'],
            ['is_active', ['is_active' => true], ['is_active' => false], '1'],
            ['is_active', ['is_active' => false], ['is_active' => true], '0'],
            ['fiscal_year_id', FiscalYear::class],
            ...tefpDateRange('next_run_date', 'next_run'),
        ],
    ];
}

/**
 * @return array<string, array{0: string, 1: string, 2: array<string, mixed>|class-string, 3: array<string, mixed>|null, 4: string|list<string>|null}>
 */
function tefpFilterDataset(): array
{
    $dataset = [];

    foreach (tefpFilterCases() as $slug => $cases) {
        foreach ($cases as $case) {
            [$key, $match, $other, $value] = [...$case, null, null];
            $label = "{$slug} {$key}";

            if (isset($dataset[$label])) {
                $label .= '=' . implode(',', (array) $value);
            }

            $dataset[$label] = [$slug, $key, $match, $other, $value];
        }
    }

    return $dataset;
}

/**
 * Key filter pada rules request, tanpa paginasi, urutan, dan aturan elemen array (`status.*`).
 *
 * @param  class-string  $requestClass
 * @return list<string>
 */
function tefpFilterKeys(string $requestClass): array
{
    return array_values(array_filter(
        array_keys((new $requestClass)->rules()),
        fn (string $key): bool => ! str_contains($key, '.')
            && ! in_array($key, ['page', 'per_page', 'sort_by', 'sort_direction'], true),
    ));
}

/**
 * Membaca kolom ID dari berkas xlsx yang benar-benar tersimpan, menurut urutan baris di berkas.
 *
 * @return list<int>
 */
function tefpFileIds(string $filename): array
{
    $rows = IOFactory::load(Storage::disk('public')->path('exports/' . $filename))->getActiveSheet()->toArray();

    expect(array_shift($rows)[0])->toBe('ID');

    return array_map(fn (array $row): int => (int) $row[0], $rows);
}

/**
 * @param  array<string, mixed>  $filters
 * @return list<int> id menurut urutan di berkas ekspor
 */
function tefpExportedIds(string $slug, array $filters = []): array
{
    return tefpFileIds(postJson("/api/{$slug}/export", $filters)->assertOk()->json('filename'));
}

/**
 * @param  array<string, mixed>  $filters
 * @return list<int> id menurut urutan di daftar
 */
function tefpListedIds(string $slug, array $filters = []): array
{
    return getJson("/api/{$slug}?" . http_build_query($filters))->assertOk()->json('data.*.id');
}

/**
 * Urutan yang diterima request daftar, dibaca dari aturan `in:` milik `sort_by`.
 *
 * @return list<string>
 */
function tefpAcceptedSorts(string $slug): array
{
    $rules = (new (tefpModules()[$slug]['index']))->rules()['sort_by'];

    return explode(',', Str::after(Arr::first($rules, fn (string $rule): bool => str_starts_with($rule, 'in:')), 'in:'));
}

/**
 * Nilai satu kolom urutan untuk tiga baris, tidak urut menurut id. `created_at` sengaja berpola lain, supaya
 * ekspor yang diam-diam kembali ke urutan bawaan tidak kebetulan sama dengan daftar.
 *
 * @param  array{name: string, type_name: string, type: string}  $column
 * @return array{0: mixed, 1: mixed, 2: mixed}
 */
function tefpSortValues(string $slug, array $column): array
{
    $parent = Arr::first(tefpFilterCases()[$slug], fn (array $case): bool => $case[0] === $column['name'] && is_string($case[1]));

    if ($parent !== null) {
        [$first, $second, $third] = $parent[1]::factory()->count(3)->create()->modelKeys();

        return [$third, $first, $second];
    }

    if ($column['name'] === 'created_at') {
        return ['2026-03-15 08:00:00', '2026-03-10 08:00:00', '2026-03-20 08:00:00'];
    }

    if ($column['type_name'] === 'enum') {
        preg_match_all("/'([^']+)'/", $column['type'], $matches);
        $options = $matches[1];

        return isset($options[2])
            ? [$options[2], $options[0], $options[1]]
            : [$options[1], $options[1], $options[0]];
    }

    return match ($column['type_name']) {
        'date' => ['2026-03-20', '2026-03-10', '2026-03-15'],
        'timestamp', 'datetime' => ['2026-03-20 08:00:00', '2026-03-10 08:00:00', '2026-03-15 08:00:00'],
        'decimal' => ['900', '100', '400'],
        'tinyint' => [1, 1, 0],
        'int', 'smallint', 'year' => [2026, 2024, 2025],
        'varchar', 'char' => ['C', 'A', 'B'],
    };
}

/**
 * Nilai ditulis langsung ke tabel karena sebagian model menghitung ulang nominalnya saat disimpan.
 */
function tefpCreateSortableRows(string $slug): void
{
    $model = tefpModules()[$slug]['model'];
    $table = (new $model)->getTable();
    $ids = $model::factory()->count(3)->create()->modelKeys();
    $sorts = tefpAcceptedSorts($slug);

    foreach (Schema::getColumns($table) as $column) {
        // Urutan `supplier` memakai kolom `supplier_id`, dan kolom itu selalu ikut diterima.
        if ($column['name'] === 'id' || ! in_array($column['name'], $sorts, true)) {
            continue;
        }

        foreach (array_combine($ids, tefpSortValues($slug, $column)) as $id => $value) {
            DB::table($table)->where('id', $id)->update([$column['name'] => $value]);
        }
    }
}

/**
 * Permintaan yang hasil ekspornya berbeda dari daftar, beserta kedua hasilnya.
 *
 * @param  list<array<string, string>>  $queries
 * @return array<string, string>
 */
function tefpMismatches(string $slug, array $queries): array
{
    $mismatches = [];

    foreach ($queries as $query) {
        $response = postJson("/api/{$slug}/export", $query);
        $exported = $response->isOk() ? tefpFileIds($response->json('filename')) : 'HTTP ' . $response->status();
        $listed = tefpListedIds($slug, $query);

        if ($exported !== $listed) {
            $mismatches[implode(' ', $query) ?: 'tanpa urutan'] = json_encode(['daftar' => $listed, 'ekspor' => $exported]);
        }
    }

    return $mismatches;
}

test('ekspor disaring', function (
    string $slug,
    string $key,
    array|string $match,
    ?array $other,
    array|string|null $value,
) {
    if (is_string($match)) {
        [$wanted, $unwanted] = $match::factory()->count(2)->create()->all();
        [$match, $other, $value] = [[$key => $wanted->id], [$key => $unwanted->id], (string) $wanted->id];
    }

    ['model' => $model, 'permissions' => $permissions] = tefpModules()[$slug];
    $matching = $model::factory()->create($match);
    $excluded = $model::factory()->create($other);

    Sanctum::actingAs(createTestUserWithPermissions($permissions), ['*']);

    // Kontrol: tanpa filter kedua baris ikut, jadi baris yang hilang memang hasil filter.
    expect(tefpExportedIds($slug))->toEqualCanonicalizing([$matching->id, $excluded->id])
        ->and(tefpExportedIds($slug, [$key => $value]))->toBe([$matching->id])
        ->and(tefpListedIds($slug, [$key => $value]))->toBe([$matching->id]);
})->with(tefpFilterDataset());

test('urutan ekspor sama dengan daftar', function (string $slug) {
    tefpCreateSortableRows($slug);
    Sanctum::actingAs(createTestUserWithPermissions(tefpModules()[$slug]['permissions']), ['*']);

    $queries = [[]];

    foreach (tefpAcceptedSorts($slug) as $sort) {
        $queries[] = ['sort_by' => $sort, 'sort_direction' => 'asc'];
        $queries[] = ['sort_by' => $sort, 'sort_direction' => 'desc'];
    }

    expect(tefpListedIds($slug))->toHaveCount(3)
        ->and(tefpMismatches($slug, $queries))->toBe([]);
})->with(array_keys(tefpModules()));

test('baris bernilai sama tetap berurutan seperti daftar', function (string $slug) {
    ['model' => $model, 'permissions' => $permissions] = tefpModules()[$slug];
    $ids = $model::factory()->count(3)->create()->modelKeys();
    $model::query()->toBase()->update(['created_at' => '2026-03-10 08:00:00']);

    Sanctum::actingAs(createTestUserWithPermissions($permissions), ['*']);

    expect(tefpListedIds($slug, ['sort_by' => 'created_at', 'sort_direction' => 'desc']))->toBe(array_reverse($ids))
        ->and(tefpMismatches($slug, [
            ['sort_by' => 'created_at', 'sort_direction' => 'asc'],
            ['sort_by' => 'created_at', 'sort_direction' => 'desc'],
        ]))->toBe([]);
})->with(array_keys(tefpModules()));

test('filter daftar dipakai ekspor', function (string $slug) {
    ['index' => $index, 'export' => $export, 'action' => $actionClass] = tefpModules()[$slug];
    $keys = tefpFilterKeys($index);

    expect(array_values(array_diff($keys, tefpFilterKeys($export))))->toBe([], 'Tidak ada di rules request ekspor');

    Sanctum::actingAs(createTestUserWithPermissions(['view_all_branches']), ['*']);

    // Id cabang nyata karena ekspor AP/AR memvalidasi cabang; is_active memakai 0 karena empty() membuangnya.
    $branchId = (string) Branch::factory()->create()->id;
    $input = collect($keys)->mapWithKeys(fn (string $key): array => [$key => $key === 'is_active' ? '0' : $branchId])->all();

    $action = app($actionClass);
    $kept = (fn (): array => $this->buildFilters($input))->call($action);

    expect(array_values(array_diff($keys, array_keys($kept))))->toBe([], 'Dibuang oleh filterDefaults() action');

    $sql = fn (array $filters): string => (fn (): string => $this->makeExport($filters)->query()->toSql())->call($action);
    $unused = array_filter($keys, fn (string $key): bool => $sql(Arr::except($kept, $key)) === $sql($kept));

    expect(array_values($unused))->toBe([], 'Tidak mengubah query Export class')
        ->and(array_values(array_diff($keys, array_column(tefpFilterCases()[$slug], 0))))
        ->toBe([], 'Belum punya baris di tefpFilterCases()');
})->with(array_keys(tefpModules()));

test('cabang dipaksa untuk pengguna satu cabang', function (string $slug) {
    ['model' => $model, 'permissions' => $permissions] = tefpModules()[$slug];
    [$own, $foreign] = Branch::factory()->count(2)->create()->all();
    $ownRow = $model::factory()->create(['branch_id' => $own->id]);
    $model::factory()->create(['branch_id' => $foreign->id]);

    Sanctum::actingAs(CreatesBranchScopedUser::make($own->id, $permissions), ['*']);

    expect(tefpExportedIds($slug))->toBe([$ownRow->id])
        ->and(tefpExportedIds($slug, ['branch_id' => (string) $foreign->id]))->toBe([$ownRow->id]);
})->with(['ap-payments', 'ar-receipts']);

test('cabang pilihan pengguna view_all_branches', function (string $slug) {
    ['model' => $model, 'permissions' => $permissions] = tefpModules()[$slug];
    [$own, $chosen] = Branch::factory()->count(2)->create()->all();
    $ownRow = $model::factory()->create(['branch_id' => $own->id]);
    $chosenRow = $model::factory()->create(['branch_id' => $chosen->id]);

    Sanctum::actingAs(CreatesBranchScopedUser::make($own->id, $permissions, ['view_all_branches']), ['*']);

    expect(tefpExportedIds($slug))->toEqualCanonicalizing([$ownRow->id, $chosenRow->id])
        ->and(tefpExportedIds($slug, ['branch_id' => (string) $chosen->id]))->toBe([$chosenRow->id]);
})->with(['ap-payments', 'ar-receipts']);
