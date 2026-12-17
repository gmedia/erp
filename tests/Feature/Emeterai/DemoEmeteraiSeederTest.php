<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\DocumentStamp;
use App\Models\EmeteraiConfig;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\ExportStorage;
use Database\Seeders\BranchSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\DemoEmeteraiSeeder;
use Database\Seeders\DemoMasterData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class)->group('emeterai');

beforeEach(function (): void {
    Storage::fake(ExportStorage::privateDiskName());
    $this->seed(BranchSeeder::class);
    $this->seed(CoaSeeder::class);
});

/**
 * @return array{company: Company, branch: Branch, invoiceMandatory: CustomerInvoice, invoiceVoluntary: CustomerInvoice, purchaseOrder: PurchaseOrder, salesOrder: SalesOrder}
 */
function demoEmeteraiFixtures(): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $branch = Branch::query()->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)->firstOrFail();
    $fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();

    User::factory()->create(['email' => config('app.admin')]);
    $customer = Customer::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'PT Pelanggan Meterai Nusantara',
    ]);
    $supplier = Supplier::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'PT Pemasok Dokumen Legal',
    ]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);

    $invoiceMandatory = CustomerInvoice::factory()->sent()->create([
        'invoice_number' => 'INV-EM-2026-0001',
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'invoice_date' => '2026-06-10',
        'due_date' => '2026-06-30',
        'status' => 'sent',
        'currency' => 'IDR',
        'exchange_rate' => 1,
        'subtotal' => 12500000,
        'tax_amount' => 0,
        'discount_amount' => 0,
        'grand_total' => 12500000,
        'amount_received' => 0,
        'credit_note_amount' => 0,
        'withholding_tax_amount' => 0,
        'amount_due' => 12500000,
    ]);
    $invoiceVoluntary = CustomerInvoice::factory()->sent()->create([
        'invoice_number' => 'INV-EM-2026-0002',
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'invoice_date' => '2026-06-12',
        'due_date' => '2026-07-02',
        'status' => 'sent',
        'currency' => 'IDR',
        'exchange_rate' => 1,
        'subtotal' => 2250000,
        'tax_amount' => 0,
        'discount_amount' => 0,
        'grand_total' => 2250000,
        'amount_received' => 0,
        'credit_note_amount' => 0,
        'withholding_tax_amount' => 0,
        'amount_due' => 2250000,
    ]);
    $purchaseOrder = PurchaseOrder::factory()->create([
        'po_number' => 'PO-EM-2026-0001',
        'supplier_id' => $supplier->id,
        'warehouse_id' => $warehouse->id,
        'company_id' => $company->id,
        'order_date' => '2026-06-11',
        'currency' => 'IDR',
        'exchange_rate' => 1,
        'subtotal' => 7004100,
        'tax_amount' => 0,
        'discount_amount' => 0,
        'grand_total' => 7004100,
        'status' => 'confirmed',
    ]);
    $salesOrder = SalesOrder::factory()->create([
        'order_number' => 'SO-EM-2026-0001',
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'order_date' => '2026-06-13',
        'currency' => 'IDR',
        'exchange_rate' => 1,
        'subtotal' => 6660000,
        'discount_amount' => 0,
        'tax_amount' => 0,
        'grand_total' => 6660000,
        'status' => SalesOrder::STATUS_CANCELLED,
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'invoiceMandatory' => $invoiceMandatory,
        'invoiceVoluntary' => $invoiceVoluntary,
        'purchaseOrder' => $purchaseOrder,
        'salesOrder' => $salesOrder,
    ];
}

it('seeds a disabled connector and all four stamp stages idempotently without new documents or journals', function () {
    $fixtures = demoEmeteraiFixtures();
    $before = [
        'invoices' => CustomerInvoice::query()->count(),
        'purchase_orders' => PurchaseOrder::query()->count(),
        'sales_orders' => SalesOrder::query()->count(),
        'journal_entries' => JournalEntry::query()->count(),
        'journal_lines' => DB::table('journal_entry_lines')->count(),
    ];

    $this->seed(DemoEmeteraiSeeder::class);
    $first = [
        'configs' => EmeteraiConfig::query()->count(),
        'stamps' => DocumentStamp::query()->count(),
        'documents' => [
            'invoices' => CustomerInvoice::query()->count(),
            'purchase_orders' => PurchaseOrder::query()->count(),
            'sales_orders' => SalesOrder::query()->count(),
            'journal_entries' => JournalEntry::query()->count(),
            'journal_lines' => DB::table('journal_entry_lines')->count(),
        ],
    ];

    $this->seed(DemoEmeteraiSeeder::class);
    $second = [
        'configs' => EmeteraiConfig::query()->count(),
        'stamps' => DocumentStamp::query()->count(),
        'documents' => [
            'invoices' => CustomerInvoice::query()->count(),
            'purchase_orders' => PurchaseOrder::query()->count(),
            'sales_orders' => SalesOrder::query()->count(),
            'journal_entries' => JournalEntry::query()->count(),
            'journal_lines' => DB::table('journal_entry_lines')->count(),
        ],
    ];

    expect($second)->toBe($first)
        ->and($first['configs'])->toBe(1)
        ->and($first['stamps'])->toBe(4)
        ->and($first['documents'])->toBe($before);

    $config = EmeteraiConfig::query()->where('company_id', $fixtures['company']->id)->firstOrFail();
    expect($config->driver)->toBe(EmeteraiConfig::DRIVER_DISABLED)
        ->and($config->is_active)->toBeFalse()
        ->and($config->auto_post_journal)->toBeFalse()
        ->and((string) $config->threshold_amount_idr)->toBe('5000000.0000')
        ->and((string) $config->stamp_duty_amount_idr)->toBe('10000.0000');

    $stamps = DocumentStamp::query()->get();
    expect($stamps->pluck('status')->sort()->values()->all())
        ->toBe(['draft', 'failed', 'stamped', 'voided'])
        ->and($stamps->pluck('stampable_type')->unique()->sort()->values()->all())
        ->toBe([CustomerInvoice::class, PurchaseOrder::class, SalesOrder::class]);

    $stamped = $stamps->firstWhere('status', DocumentStamp::STATUS_STAMPED);
    $voided = $stamps->firstWhere('status', DocumentStamp::STATUS_VOIDED);
    $draft = $stamps->firstWhere('status', DocumentStamp::STATUS_DRAFT);
    $failed = $stamps->firstWhere('status', DocumentStamp::STATUS_FAILED);

    expect($stamped)->not->toBeNull()
        ->and($stamped->serial_number)->toBe('SN-EMTR-2026-000184')
        ->and($stamped->is_mandatory_by_threshold)->toBeTrue()
        ->and($stamped->stamped_at)->not->toBeNull()
        ->and($stamped->stamped_pdf_path)->not->toBeNull()
        ->and($voided)->not->toBeNull()
        ->and($voided->serial_number)->toBe('SN-EMTR-2026-000157')
        ->and($voided->void_reason)->not->toBeNull()
        ->and($voided->voided_at)->not->toBeNull()
        ->and($draft)->not->toBeNull()
        ->and($draft->is_mandatory_by_threshold)->toBeFalse()
        ->and($draft->serial_number)->toBeNull()
        ->and($failed)->not->toBeNull()
        ->and($failed->error_message)->not->toBeNull()
        ->and($failed->serial_number)->toBeNull();

    $disk = Storage::disk(ExportStorage::privateDiskName());

    foreach ($stamps as $stamp) {
        expect($stamp->company_id)->toBe($fixtures['company']->id)
            ->and($stamp->branch_id)->toBe($fixtures['branch']->id)
            ->and($disk->exists($stamp->source_pdf_path))->toBeTrue();

        if (in_array($stamp->status, [DocumentStamp::STATUS_STAMPED, DocumentStamp::STATUS_VOIDED], true)) {
            expect($stamp->stamped_pdf_path)->not->toBeNull()
                ->and($disk->exists($stamp->stamped_pdf_path))->toBeTrue();
        }
    }

    expect(JournalEntry::query()->count())->toBe($before['journal_entries']);
});

it('keeps seeded stamps, UI strings, user guide, and seeder free of placeholder and brand markers', function () {
    demoEmeteraiFixtures();
    $this->seed(DemoEmeteraiSeeder::class);

    $visible = [
        DocumentStamp::query()
            ->get(['document_number', 'serial_number', 'provider_reference', 'error_message', 'void_reason'])
            ->toJson(),
    ];

    foreach (['en', 'id'] as $locale) {
        $keys = json_decode((string) file_get_contents(lang_path("{$locale}/emeterai.json")), true, 512, JSON_THROW_ON_ERROR);
        $visible[] = implode(' ', array_values(array_filter(
            $keys,
            fn (string $key): bool => str_starts_with($key, 'emeterai.ui.'),
            ARRAY_FILTER_USE_KEY,
        )));
    }

    $visible[] = File::get(base_path('docs/user-guide-emeterai.md'));
    $visible[] = File::get(database_path('seeders/DemoEmeteraiSeeder.php'));

    foreach ($visible as $text) {
        expect((string) $text)->not->toMatch('/\b(sample|dummy|lorem|contoh|test)\b/i')
            ->and((string) $text)->not->toMatch('/gmedia/i');
    }

    $sources = array_merge(
        glob(resource_path('js/components/emeterai/*')) ?: [],
        glob(resource_path('js/pages/emeterai/*')) ?: [],
        [
            resource_path('js/route-modules/modules/emeterai.tsx'),
            database_path('seeders/menus/emeterai.php'),
        ],
    );

    expect($sources)->not->toBeEmpty();

    foreach ($sources as $file) {
        expect(File::get($file))->not->toMatch('/gmedia/i');
    }
});
