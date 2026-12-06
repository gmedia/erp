<?php

use App\Actions\Tax\CreateTaxInvoiceAction;
use App\Actions\Tax\WithholdingTaxSlipAction;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\PurchaseOrders\StorePurchaseOrderRequest;
use App\Models\ApPayment;
use App\Models\ApPaymentAllocation;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\Asset;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\Permission;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\SalesReturn;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WithholdingTaxSlip;
use App\Services\Currency\DocumentFxCalculator;
use Database\Seeders\CurrencySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('fx');

/**
 * Daftar kolom FX aditif (T2A-PR3, #1008) per tabel.
 *
 * @return array<string, list<string>>
 */
function fxAdditiveColumns(): array
{
    $header = ['exchange_rate', 'base_subtotal', 'base_tax_amount', 'base_grand_total'];

    return [
        'purchase_orders' => $header,
        'supplier_bills' => $header,
        'customer_invoices' => $header,
        'credit_notes' => $header,
        'sales_quotations' => $header,
        'sales_orders' => $header,
        'sales_returns' => $header,
        'ap_payments' => ['exchange_rate', 'base_amount'],
        'ar_receipts' => ['exchange_rate', 'base_amount'],
        'assets' => ['exchange_rate', 'base_purchase_cost'],
        'goods_receipts' => ['currency', 'exchange_rate', 'base_total_cost'],
        'ar_receipt_allocations' => ['settled_base_amount', 'realized_fx_gain_loss'],
        'ap_payment_allocations' => ['settled_base_amount', 'realized_fx_gain_loss'],
    ];
}

/**
 * Mengaktifkan mata uang master (mis. USD) untuk satu tes. Dipanggil per tes, tanpa state bersama.
 */
function fxActivateCurrency(string $code): void
{
    seed(CurrencySeeder::class);
    Currency::query()->where('code', $code)->update(['is_active' => true]);
}

/**
 * Kurs mandiri untuk satu tes. Setiap tes memanggil helper ini sendiri.
 *
 * @param  array<string, mixed>  $overrides
 */
function fxRate(array $overrides = []): ExchangeRate
{
    return ExchangeRate::factory()->create($overrides);
}

/**
 * Kalkulator FX dari container (stateless).
 */
function fxCalculator(): DocumentFxCalculator
{
    return app(DocumentFxCalculator::class);
}

/**
 * Pengguna dengan izin faktur pajak, terikat ke cabang uji (pola TaxInvoiceLifecycleTest).
 */
function fxTaxUser(Branch $branch): User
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
    foreach (['tax_report', 'tax_report.create', 'tax_report.edit', 'tax_report.delete'] as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Pengguna dengan izin membuat purchase order (purchase_order.create), terikat ke cabang uji.
 */
function fxPurchaseOrderUser(Branch $branch): User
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
    foreach (['purchase_order', 'purchase_order.create'] as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Tahun fiskal 2026 terbuka untuk tanggal dokumen uji.
 */
function fxFiscalYear(): FiscalYear
{
    return FiscalYear::query()->firstOrCreate(
        ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'],
        ['name' => 'FY-2026', 'status' => 'open'],
    );
}

/**
 * CustomerInvoice mandiri pada cabang uji dengan mata uang tertentu.
 */
function fxCustomerInvoice(Branch $branch, string $currency = 'IDR'): CustomerInvoice
{
    $customer = Customer::factory()->create([
        'branch_id' => $branch->id,
        'npwp_16' => '0123456789012345',
        'nik' => null,
        'nitku_22' => null,
        'tax_address' => 'Jl. Melati No. 1',
    ]);

    return CustomerInvoice::factory()->create([
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => fxFiscalYear()->id,
        'currency' => $currency,
    ]);
}

/**
 * Payload Withholding Tax Slip mandiri (rule PPh 23) untuk satu cabang.
 *
 * @return array<string, mixed>
 */
function fxWithholdingPayload(TaxRule $rule, array $overrides = []): array
{
    return array_merge([
        'direction' => WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD,
        'slip_number' => 'BP-' . fake()->unique()->numerify('########'),
        'slip_date' => '2026-03-15',
        'tax_rule_id' => $rule->id,
        'dpp_amount' => '1000000.00',
        'counterparty_name' => 'Pihak Ketiga Uji',
        'currency' => 'USD',
    ], $overrides);
}

/**
 * Aturan PPh withholding yang valid dengan akun sendiri.
 */
function fxWithholdingRule(): TaxRule
{
    fxFiscalYear();

    return TaxRule::factory()->withholding()->create(['rate_percent' => '2.0000']);
}

describe('Kolom FX aditif pada 13 tabel', function () {
    it('membuat seluruh kolom baru pada ke-13 tabel transaksi dan alokasi', function () {
        foreach (fxAdditiveColumns() as $table => $columns) {
            foreach ($columns as $column) {
                expect(Schema::hasColumn($table, $column))
                    ->toBeTrue("Kolom {$table}.{$column} belum ada.");
            }
        }
    });

    it('menjadikan default exchange_rate = 1 agar data IDR lama tidak berubah', function () {
        $po = PurchaseOrder::factory()->create();

        expect((string) $po->fresh()->exchange_rate)->toBe('1.000000');
    });

    it('menghapus tepat kolom yang ditambahkan saat down() lalu memulihkan up()', function () {
        $migration = require database_path('migrations/2026_12_20_000004_add_fx_columns_to_transactional_tables.php');

        expect($migration)->toBeInstanceOf(Migration::class);

        try {
            $migration->down();

            foreach (fxAdditiveColumns() as $table => $columns) {
                foreach ($columns as $column) {
                    expect(Schema::hasColumn($table, $column))
                        ->toBeFalse("Kolom {$table}.{$column} seharusnya terhapus oleh down().");
                }
            }
        } finally {
            $migration->up();
        }

        foreach (fxAdditiveColumns() as $table => $columns) {
            foreach ($columns as $column) {
                expect(Schema::hasColumn($table, $column))
                    ->toBeTrue("Kolom {$table}.{$column} tidak kembali setelah up().");
            }
        }
    });
});

describe('Fillable & cast FX pada 13 model', function () {
    it('mengisi kolom FX lewat mass assignment dan menjaga cast desimal yang benar', function (string $model, array $fillable, array $castExpectations) {
        $instance = new $model;

        foreach ($fillable as $column) {
            expect($instance->isFillable($column))->toBeTrue("{$model}::\${$column} belum fillable.");
        }

        foreach ($castExpectations as $column => $cast) {
            expect($instance->getCasts()[$column] ?? null)->toBe($cast, "{$model}::{$column} cast tidak sesuai.");
        }
    })->with([
        'PurchaseOrder' => [PurchaseOrder::class, ['exchange_rate', 'base_subtotal', 'base_tax_amount', 'base_grand_total'], ['exchange_rate' => 'decimal:6', 'base_subtotal' => 'decimal:2', 'base_tax_amount' => 'decimal:2', 'base_grand_total' => 'decimal:2']],
        'SupplierBill' => [SupplierBill::class, ['exchange_rate', 'base_subtotal', 'base_tax_amount', 'base_grand_total'], ['exchange_rate' => 'decimal:6', 'base_subtotal' => 'decimal:2', 'base_tax_amount' => 'decimal:2', 'base_grand_total' => 'decimal:2']],
        'CustomerInvoice' => [CustomerInvoice::class, ['exchange_rate', 'base_subtotal', 'base_tax_amount', 'base_grand_total'], ['exchange_rate' => 'decimal:6', 'base_subtotal' => 'decimal:2', 'base_tax_amount' => 'decimal:2', 'base_grand_total' => 'decimal:2']],
        'CreditNote' => [CreditNote::class, ['exchange_rate', 'base_subtotal', 'base_tax_amount', 'base_grand_total'], ['exchange_rate' => 'decimal:6', 'base_subtotal' => 'decimal:2', 'base_tax_amount' => 'decimal:2', 'base_grand_total' => 'decimal:2']],
        'SalesQuotation' => [SalesQuotation::class, ['exchange_rate', 'base_subtotal', 'base_tax_amount', 'base_grand_total'], ['exchange_rate' => 'decimal:6', 'base_subtotal' => 'decimal:2', 'base_tax_amount' => 'decimal:2', 'base_grand_total' => 'decimal:2']],
        'SalesOrder' => [SalesOrder::class, ['exchange_rate', 'base_subtotal', 'base_tax_amount', 'base_grand_total'], ['exchange_rate' => 'decimal:6', 'base_subtotal' => 'decimal:2', 'base_tax_amount' => 'decimal:2', 'base_grand_total' => 'decimal:2']],
        'SalesReturn' => [SalesReturn::class, ['exchange_rate', 'base_subtotal', 'base_tax_amount', 'base_grand_total'], ['exchange_rate' => 'decimal:6', 'base_subtotal' => 'decimal:2', 'base_tax_amount' => 'decimal:2', 'base_grand_total' => 'decimal:2']],
        'ApPayment' => [ApPayment::class, ['exchange_rate', 'base_amount'], ['exchange_rate' => 'decimal:6', 'base_amount' => 'decimal:2']],
        'ArReceipt' => [ArReceipt::class, ['exchange_rate', 'base_amount'], ['exchange_rate' => 'decimal:6', 'base_amount' => 'decimal:2']],
        'Asset' => [Asset::class, ['exchange_rate', 'base_purchase_cost'], ['exchange_rate' => 'decimal:6', 'base_purchase_cost' => 'decimal:2']],
        'GoodsReceipt' => [GoodsReceipt::class, ['exchange_rate', 'base_total_cost'], ['exchange_rate' => 'decimal:6', 'base_total_cost' => 'decimal:2']],
        'ArReceiptAllocation' => [ArReceiptAllocation::class, ['settled_base_amount', 'realized_fx_gain_loss'], ['settled_base_amount' => 'decimal:2', 'realized_fx_gain_loss' => 'decimal:2']],
        'ApPaymentAllocation' => [ApPaymentAllocation::class, ['settled_base_amount', 'realized_fx_gain_loss'], ['settled_base_amount' => 'decimal:2', 'realized_fx_gain_loss' => 'decimal:2']],
    ]);
});

describe('HasSupportedCurrencyRules dinamis', function () {
    it('menolak USD pada purchase order selama USD belum aktif', function () {
        seed(CurrencySeeder::class);
        $branch = Branch::factory()->create();
        $supplier = Supplier::factory()->create(['branch_id' => $branch->id]);
        Sanctum::actingAs(fxPurchaseOrderUser($branch), ['*']);

        $response = $this->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'warehouse_id' => Warehouse::factory()->create(['branch_id' => $branch->id])->id,
            'order_date' => '2026-03-15',
            'currency' => 'USD',
        ]);

        $response->assertUnprocessable()->assertJsonValidationErrors(['currency']);
    });

    it('menerima aturan currency USD setelah USD diaktifkan tanpa cache stale', function () {
        fxActivateCurrency('USD');

        $validator = validator(
            ['currency' => 'USD'],
            ['currency' => (new StorePurchaseOrderRequest)->rules()['currency']],
        );

        expect($validator->passes())->toBeTrue();
    });

    it('tetap menolak mata uang asing yang ada di master tetapi belum aktif', function () {
        seed(CurrencySeeder::class);

        $validator = validator(
            ['currency' => 'EUR'],
            ['currency' => (new StorePurchaseOrderRequest)->rules()['currency']],
        );

        expect($validator->fails())->toBeTrue();
    });
});

describe('DocumentFxCalculator', function () {
    it('mengembalikan 1.000000 untuk IDR tanpa kurs eksplisit', function () {
        expect(fxCalculator()->resolveCommercialRate('IDR', '2026-06-01'))->toBe('1.000000');
    });

    it('menerima kurs eksplisit IDR yang sama dengan 1', function () {
        expect(fxCalculator()->resolveCommercialRate('IDR', '2026-06-01', null, null, '1'))->toBe('1.000000');
    });

    it('menolak kurs eksplisit IDR yang bukan 1 dengan fx.rate_invalid', function () {
        try {
            fxCalculator()->resolveCommercialRate('IDR', '2026-06-01', null, null, '1500');
            $this->fail('Diharapkan ApiErrorException.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('fx.rate_invalid');
        }
    });

    it('mengambil kurs commercial_psak10 untuk USD dan mengabaikan kurs tax_kmk', function () {
        fxRate([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_TAX_KMK,
            'rate' => '16000.000000',
            'effective_from' => '2026-01-01',
        ]);
        fxRate([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
            'rate' => '15500.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(fxCalculator()->resolveCommercialRate('usd', '2026-06-01'))->toBe('15500.000000');
    });

    it('menerima kurs eksplisit valid dan memformatnya 6 desimal', function () {
        expect(fxCalculator()->resolveCommercialRate('USD', '2026-06-01', null, null, '15600.5'))
            ->toBe('15600.500000');
    });

    it('menolak kurs eksplisit nol, negatif, huruf, dan notasi ilmiah dengan fx.rate_invalid', function (string $rate) {
        try {
            fxCalculator()->resolveCommercialRate('USD', '2026-06-01', null, null, $rate);
            $this->fail('Diharapkan ApiErrorException untuk kurs ' . $rate);
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('fx.rate_invalid');
        }
    })->with(['0', '-1', 'abc', '1e4']);

    it('gagal 422 fx.rate_not_found bila kurs commercial_psak10 belum ada', function () {
        try {
            fxCalculator()->resolveCommercialRate('USD', '2026-06-01');
            $this->fail('Diharapkan ApiErrorException.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('fx.rate_not_found');
        }
    });

    it('membulatkan half-up ke 2 desimal untuk nilai positif dan negatif', function () {
        $calculator = fxCalculator();

        expect($calculator->toBaseAmount('10.005', '1.000000'))->toBe('10.01')
            ->and($calculator->toBaseAmount('-10.005', '1.000000'))->toBe('-10.01')
            ->and($calculator->toBaseAmount('10.004', '1.000000'))->toBe('10.00');
    });

    it('mengalikan dengan kurs tanpa float dan menghasilkan string plain', function () {
        expect(fxCalculator()->toBaseAmount('100.00', '15750.000000'))->toBe('1575000.00');
    });

    it('menormalkan float kecil berbentuk notasi ilmiah tanpa ValueError', function () {
        expect(fxCalculator()->toBaseAmount(0.00001, '1.000000'))->toBe('0.00');
    });

    it('menghitung seluruh total dasar IDR dengan kurs dan pembulatan yang sama', function () {
        $totals = fxCalculator()->computeTotals('USD', '15750.000000', '100.00', '10.50', '110.50');

        expect($totals)->toBe([
            'exchange_rate' => '15750.000000',
            'base_subtotal' => '1575000.00',
            'base_tax_amount' => '165375.00',
            'base_grand_total' => '1740375.00',
        ]);
    });

    it('mengembalikan kurs 1 untuk computeTotals bermata uang IDR', function () {
        $totals = fxCalculator()->computeTotals('IDR', '1', '100.00', '10.00', '110.00');

        expect($totals['exchange_rate'])->toBe('1.000000')
            ->and($totals['base_grand_total'])->toBe('110.00');
    });
});

describe('KMK Tax Hook: Faktur Pajak', function () {
    it('IDR tanpa tax_exchange_rate tetap menghasilkan 1.000000', function () {
        $branch = Branch::factory()->create();
        $invoice = fxCustomerInvoice($branch, 'IDR');
        Sanctum::actingAs(fxTaxUser($branch), ['*']);

        $response = $this->postJson('/api/tax-invoices', [
            'source_type' => CustomerInvoice::class,
            'source_id' => $invoice->id,
            'tax_invoice_number' => '010-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-15',
            'dpp_idr' => '10000000.00',
            'ppn_idr' => '1100000.00',
        ]);

        $response->assertCreated();
        expect((string) TaxInvoice::query()->findOrFail($response->json('data.id'))->tax_exchange_rate)
            ->toBe('1.000000');
    });

    it('USD tanpa tax_exchange_rate mengambil kurs tax_kmk pada tanggal dan cabang dokumen', function () {
        fxActivateCurrency('USD');
        $branch = Branch::factory()->create();
        $invoice = fxCustomerInvoice($branch, 'USD');
        fxRate([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_TAX_KMK,
            'rate' => '15900.000000',
            'effective_from' => '2026-01-01',
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id,
        ]);

        $action = app(CreateTaxInvoiceAction::class);
        $taxInvoice = $action->execute([
            'source_type' => CustomerInvoice::class,
            'source_id' => $invoice->id,
            'tax_invoice_number' => '010-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-15',
            'dpp_idr' => '10000000.00',
            'ppn_idr' => '1100000.00',
        ]);

        expect((string) $taxInvoice->tax_exchange_rate)->toBe('15900.000000');
    });

    it('USD memakai kurs tax_kmk walau companies.id = 1 tidak ada', function () {
        fxActivateCurrency('USD');
        Company::query()->where('id', 1)->delete();
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $invoice = fxCustomerInvoice($branch, 'USD');
        fxRate([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_TAX_KMK,
            'rate' => '15950.000000',
            'effective_from' => '2026-01-01',
            'company_id' => $company->id,
        ]);

        $taxInvoice = app(CreateTaxInvoiceAction::class)->execute([
            'source_type' => CustomerInvoice::class,
            'source_id' => $invoice->id,
            'tax_invoice_number' => '010-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-15',
            'dpp_idr' => '10000000.00',
            'ppn_idr' => '1100000.00',
        ]);

        expect((string) $taxInvoice->tax_exchange_rate)->toBe('15950.000000');
    });

    it('gagal tertutup 422 fx.rate_not_found bila hanya kurs commercial_psak10 yang ada', function () {
        fxActivateCurrency('USD');
        $branch = Branch::factory()->create();
        $invoice = fxCustomerInvoice($branch, 'USD');
        fxRate([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
            'rate' => '15500.000000',
            'effective_from' => '2026-01-01',
        ]);

        try {
            app(CreateTaxInvoiceAction::class)->execute([
                'source_type' => CustomerInvoice::class,
                'source_id' => $invoice->id,
                'tax_invoice_number' => '010-26.' . fake()->unique()->numerify('########'),
                'tax_date' => '2026-03-15',
                'dpp_idr' => '10000000.00',
                'ppn_idr' => '1100000.00',
            ]);
            $this->fail('Diharapkan ApiErrorException.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('fx.rate_not_found');
        }
    });

    it('memakai tax_exchange_rate eksplisit dan tidak menimpanya', function () {
        fxActivateCurrency('USD');
        $branch = Branch::factory()->create();
        $invoice = fxCustomerInvoice($branch, 'USD');
        fxRate([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_TAX_KMK,
            'rate' => '15900.000000',
            'effective_from' => '2026-01-01',
        ]);

        $taxInvoice = app(CreateTaxInvoiceAction::class)->execute([
            'source_type' => CustomerInvoice::class,
            'source_id' => $invoice->id,
            'tax_invoice_number' => '010-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-15',
            'tax_exchange_rate' => '16100.000000',
            'dpp_idr' => '10000000.00',
            'ppn_idr' => '1100000.00',
        ]);

        expect((string) $taxInvoice->tax_exchange_rate)->toBe('16100.000000');
    });
});

describe('KMK Tax Hook: Bukti Potong PPh', function () {
    it('IDR tanpa tax_exchange_rate tetap menghasilkan 1.000000 pada slip', function () {
        $branch = Branch::factory()->create();
        $rule = fxWithholdingRule();

        $slip = app(WithholdingTaxSlipAction::class)->create(
            fxWithholdingPayload($rule, ['currency' => 'IDR']),
            $branch->id,
            null,
        );

        expect((string) $slip->tax_exchange_rate)->toBe('1.000000');
    });

    it('USD tanpa tax_exchange_rate mengambil kurs tax_kmk pada tanggal slip', function () {
        fxActivateCurrency('USD');
        $branch = Branch::factory()->create();
        $rule = fxWithholdingRule();
        fxRate([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_TAX_KMK,
            'rate' => '15850.000000',
            'effective_from' => '2026-01-01',
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id,
        ]);

        $slip = app(WithholdingTaxSlipAction::class)->create(
            fxWithholdingPayload($rule, ['currency' => 'USD']),
            $branch->id,
            null,
        );

        expect((string) $slip->tax_exchange_rate)->toBe('15850.000000')
            ->and((string) $slip->withholding_amount_idr)
            ->toBe(bcmul((string) $slip->withholding_amount, '15850.000000', 2));
    });

    it('gagal tertutup 422 fx.rate_not_found pada slip bila tidak ada kurs tax_kmk', function () {
        fxActivateCurrency('USD');
        $branch = Branch::factory()->create();
        $rule = fxWithholdingRule();
        fxRate([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
            'rate' => '15500.000000',
            'effective_from' => '2026-01-01',
        ]);

        try {
            app(WithholdingTaxSlipAction::class)->create(
                fxWithholdingPayload($rule, ['currency' => 'USD']),
                $branch->id,
                null,
            );
            $this->fail('Diharapkan ApiErrorException.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('fx.rate_not_found');
        }
    });

    it('memakai tax_exchange_rate eksplisit pada slip dan tidak menimpanya', function () {
        fxActivateCurrency('USD');
        $branch = Branch::factory()->create();
        $rule = fxWithholdingRule();

        $slip = app(WithholdingTaxSlipAction::class)->create(
            fxWithholdingPayload($rule, ['currency' => 'USD', 'tax_exchange_rate' => '16200.000000']),
            $branch->id,
            null,
        );

        expect((string) $slip->tax_exchange_rate)->toBe('16200.000000');
    });

    it('update IDR -> USD tanpa tax_exchange_rate otomatis me-resolve kurs tax_kmk', function () {
        fxActivateCurrency('USD');
        $branch = Branch::factory()->create();
        $rule = fxWithholdingRule();
        $slip = app(WithholdingTaxSlipAction::class)->create(
            fxWithholdingPayload($rule, ['currency' => 'IDR']),
            $branch->id,
            null,
        );
        fxRate([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_TAX_KMK,
            'rate' => '15860.000000',
            'effective_from' => '2026-01-01',
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id,
        ]);

        $updated = app(WithholdingTaxSlipAction::class)->update($slip, ['currency' => 'USD']);

        expect((string) $updated->tax_exchange_rate)->toBe('15860.000000')
            ->and($updated->currency)->toBe('USD');
    });

    it('update USD -> IDR tanpa tax_exchange_rate mereset kurs ke 1.000000', function () {
        fxActivateCurrency('USD');
        $branch = Branch::factory()->create();
        $rule = fxWithholdingRule();
        fxRate([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_TAX_KMK,
            'rate' => '15870.000000',
            'effective_from' => '2026-01-01',
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id,
        ]);
        $slip = app(WithholdingTaxSlipAction::class)->create(
            fxWithholdingPayload($rule, ['currency' => 'USD']),
            $branch->id,
            null,
        );

        $updated = app(WithholdingTaxSlipAction::class)->update($slip, ['currency' => 'IDR']);

        expect((string) $updated->tax_exchange_rate)->toBe('1.000000')
            ->and($updated->currency)->toBe('IDR');
    });

    it('menolak tax_exchange_rate eksplisit notasi ilmiah 1e4 pada update slip dengan 422', function () {
        fxActivateCurrency('USD');
        $branch = Branch::factory()->create();
        $rule = fxWithholdingRule();
        $slip = app(WithholdingTaxSlipAction::class)->create(
            fxWithholdingPayload($rule, ['currency' => 'USD', 'tax_exchange_rate' => '16200.000000']),
            $branch->id,
            null,
        );

        try {
            app(WithholdingTaxSlipAction::class)->update($slip, ['tax_exchange_rate' => '1e4']);
            $this->fail('Diharapkan ApiErrorException untuk kurs 1e4.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('fx.rate_invalid');
        }
    });

    it('menormalkan currency kosong atau spasi menjadi IDR pada slip', function () {
        $branch = Branch::factory()->create();
        $rule = fxWithholdingRule();

        $slip = app(WithholdingTaxSlipAction::class)->create(
            fxWithholdingPayload($rule, ['currency' => '   ']),
            $branch->id,
            null,
        );

        expect($slip->currency)->toBe('IDR')
            ->and((string) $slip->tax_exchange_rate)->toBe('1.000000');
    });
});

describe('Endpoint HTTP FX mandiri', function () {
    it('POST /api/tax-invoices sumber USD tanpa tax_exchange_rate/dpp_idr/ppn_idr memakai kurs tax_kmk', function () {
        fxActivateCurrency('USD');
        $branch = Branch::factory()->create();
        $invoice = fxCustomerInvoice($branch, 'USD');
        fxRate([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_TAX_KMK,
            'rate' => '15880.000000',
            'effective_from' => '2026-01-01',
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id,
        ]);
        Sanctum::actingAs(fxTaxUser($branch), ['*']);

        $response = $this->postJson('/api/tax-invoices', [
            'source_type' => CustomerInvoice::class,
            'source_id' => $invoice->id,
            'tax_invoice_number' => '010-26.' . fake()->unique()->numerify('########'),
            'tax_date' => '2026-03-15',
        ]);

        $response->assertCreated();
        expect((string) TaxInvoice::query()->findOrFail($response->json('data.id'))->tax_exchange_rate)
            ->toBe('15880.000000');
    });

    it('POST /api/withholding-tax-slips USD aktif tanpa tax_exchange_rate memakai kurs tax_kmk', function () {
        fxActivateCurrency('USD');
        $branch = Branch::factory()->create();
        $rule = fxWithholdingRule();
        fxRate([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_TAX_KMK,
            'rate' => '15890.000000',
            'effective_from' => '2026-01-01',
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id,
        ]);
        Sanctum::actingAs(fxTaxUser($branch), ['*']);

        $response = $this->postJson('/api/withholding-tax-slips', fxWithholdingPayload($rule, ['currency' => 'USD']));

        $response->assertCreated();
        expect((string) WithholdingTaxSlip::query()->findOrFail($response->json('data.id'))->tax_exchange_rate)
            ->toBe('15890.000000');
    });
});
