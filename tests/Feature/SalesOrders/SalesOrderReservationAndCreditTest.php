<?php

use App\Actions\SalesOrders\CheckCustomerCreditLimitAction;
use App\Actions\SalesOrders\ConfirmSalesOrderAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use App\Models\SalesOrderItem;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Warehouse;
use App\Services\StockReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('sales-orders');

/**
 * Setiap tes membuat datanya sendiri (mandiri). Produk diset stockable secara eksplisit
 * karena factory Product bisa menghasilkan `type = service` secara acak.
 */
function soStockableProduct(): Product
{
    return Product::factory()->create(['type' => 'finished_good']);
}

/**
 * Menulis saldo fisik lewat stock_movements (sumber kebenaran ATP), bukan product_stocks.
 */
function soSeedBalance(Product $product, Warehouse $warehouse, string $balance, ?Carbon $movedAt = null): StockMovement
{
    return StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $balance,
        'quantity_out' => 0,
        'balance_after' => $balance,
        'moved_at' => $movedAt ?? Carbon::now()->subDay(),
    ]);
}

function soCustomer(array $overrides = []): Customer
{
    return Customer::factory()->create($overrides);
}

/**
 * SO berstatus draft dengan satu baris stockable per entri `[qty, unitPrice]`.
 *
 * @param  list<array{0: string, 1: string}>  $lines
 */
function soDraftWithLines(Branch $branch, Customer $customer, Warehouse $warehouse, array $lines, ?Product $product = null): SalesOrder
{
    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'default_warehouse_id' => $warehouse->id,
        'status' => SalesOrder::STATUS_DRAFT,
    ]);

    $total = '0.00';

    foreach ($lines as $index => [$quantity, $unitPrice]) {
        $lineProduct = $product ?? soStockableProduct();
        $lineTotal = bcmul($quantity, $unitPrice, 2);
        $total = bcadd($total, $lineTotal, 2);

        SalesOrderItem::factory()->create([
            'sales_order_id' => $order->id,
            'product_id' => $lineProduct->id,
            'warehouse_id' => $warehouse->id,
            'item_type' => SalesOrderItem::ITEM_TYPE_STOCKABLE,
            'account_id' => Account::factory()->state(['type' => 'revenue']),
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'line_total' => $lineTotal,
            'sort_order' => $index,
        ]);
    }

    $order->forceFill(['subtotal' => $total, 'grand_total' => $total])->save();

    return $order->refresh();
}

describe('Kolom batas kredit pelanggan', function () {
    test('nilai default credit_limit 0, payment_terms_days 30, credit_hold false', function () {
        $customer = Customer::factory()->create();
        $customer->refresh();

        expect((string) $customer->credit_limit)->toBe('0.00')
            ->and($customer->payment_terms_days)->toBe(30)
            ->and($customer->credit_hold)->toBeFalse();
    });

    test('mass assignment menyimpan kolom kredit dengan tipe yang benar', function () {
        $customer = soCustomer([
            'credit_limit' => '5000000',
            'payment_terms_days' => 45,
            'credit_hold' => true,
        ]);
        $customer->refresh();

        expect((string) $customer->credit_limit)->toBe('5000000.00')
            ->and($customer->payment_terms_days)->toBe(45)
            ->and($customer->credit_hold)->toBeTrue();
    });
});

describe('ULID publik', function () {
    test('SalesOrder, milestone, dan reservasi membuat ULID 26 karakter dan memakai ulid sebagai route key', function () {
        $order = SalesOrder::factory()->create();
        $milestone = SalesOrderBillingMilestone::factory()->create(['sales_order_id' => $order->id]);
        $reservation = StockReservation::factory()->create(['sales_order_id' => $order->id]);

        foreach ([$order, $milestone, $reservation] as $model) {
            expect($model->ulid)->toHaveLength(26)
                ->and($model->getRouteKeyName())->toBe('ulid');
        }
    });
});

describe('ATP dari stock_movements', function () {
    test('ATP mengambil balance_after terakhir berdasarkan (moved_at, id)', function () {
        $warehouse = Warehouse::factory()->create();
        $product = soStockableProduct();

        soSeedBalance($product, $warehouse, '100.00', Carbon::parse('2026-01-01 08:00:00'));
        // Movement terbaru secara waktu, meski id-nya lebih kecil: harus yang dipakai.
        soSeedBalance($product, $warehouse, '40.00', Carbon::parse('2026-03-01 08:00:00'));

        expect(app(StockReservationService::class)->availableToPromise($product->id, $warehouse->id))->toBe('40.00');
    });

    test('ATP dikurangi reservasi aktif, dan reservasi kedaluwarsa tidak lagi menahan ATP', function () {
        $warehouse = Warehouse::factory()->create();
        $product = soStockableProduct();
        soSeedBalance($product, $warehouse, '50.00');

        $order = SalesOrder::factory()->create();
        $item = SalesOrderItem::factory()->create(['sales_order_id' => $order->id, 'product_id' => $product->id, 'warehouse_id' => $warehouse->id]);
        StockReservation::factory()->create([
            'sales_order_id' => $order->id,
            'sales_order_item_id' => $item->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'branch_id' => $order->branch_id,
            'reserved_qty' => '20.00',
            'status' => StockReservation::STATUS_ACTIVE,
        ]);

        $service = app(StockReservationService::class);

        expect($service->availableToPromise($product->id, $warehouse->id))->toBe('30.00');

        StockReservation::query()->update(['expires_at' => Carbon::now()->subMinute()]);

        expect($service->availableToPromise($product->id, $warehouse->id))->toBe('50.00');
    });
});

describe('Reservasi konfirmasi SO', function () {
    test('konfirmasi SO stockable membuat reservasi aktif per baris', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = soStockableProduct();
        soSeedBalance($product, $warehouse, '100.00');

        $order = soDraftWithLines($branch, soCustomer(['branch_id' => $branch->id]), $warehouse, [['10', '1000']], $product);

        app(ConfirmSalesOrderAction::class)->execute($order, null);

        $reservations = StockReservation::query()->where('sales_order_id', $order->id)->get();

        expect($reservations)->toHaveCount(1)
            ->and($reservations->first()->status)->toBe(StockReservation::STATUS_ACTIVE)
            ->and((string) $reservations->first()->reserved_qty)->toBe('10.00');
        expect($order->refresh()->status)->toBe(SalesOrder::STATUS_CONFIRMED);
    });

    test('stok tidak cukup menolak konfirmasi dengan 422 dan tidak menyisakan reservasi', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = soStockableProduct();
        soSeedBalance($product, $warehouse, '5.00');

        $order = soDraftWithLines($branch, soCustomer(['branch_id' => $branch->id]), $warehouse, [['10', '1000']], $product);

        expect(fn () => app(ConfirmSalesOrderAction::class)->execute($order, null))
            ->toThrow(ValidationException::class);

        expect(StockReservation::query()->where('sales_order_id', $order->id)->count())->toBe(0);
    });

    test('dua baris untuk produk & gudang sama dijumlahkan sebelum dibandingkan dengan ATP', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = soStockableProduct();
        soSeedBalance($product, $warehouse, '10.00');

        $order = soDraftWithLines($branch, soCustomer(['branch_id' => $branch->id]), $warehouse, [['6', '1000'], ['6', '1000']], $product);

        expect(fn () => app(ConfirmSalesOrderAction::class)->execute($order, null))
            ->toThrow(ValidationException::class);

        expect(StockReservation::query()->count())->toBe(0);
    });

    test('SO kedua melihat stok yang sudah direservasi SO pertama', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = soStockableProduct();
        soSeedBalance($product, $warehouse, '10.00');
        $customer = soCustomer(['branch_id' => $branch->id]);

        $first = soDraftWithLines($branch, $customer, $warehouse, [['7', '1000']], $product);
        $second = soDraftWithLines($branch, $customer, $warehouse, [['5', '1000']], $product);

        $confirm = app(ConfirmSalesOrderAction::class);
        $confirm->execute($first, null);

        expect(fn () => $confirm->execute($second, null))->toThrow(ValidationException::class);
    });

    test('item service dan non_stock dikonfirmasi tanpa gudang dan tanpa reservasi', function () {
        $branch = Branch::factory()->create();
        $customer = soCustomer(['branch_id' => $branch->id]);
        $order = SalesOrder::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'default_warehouse_id' => null,
            'grand_total' => '2000000.00',
            'status' => SalesOrder::STATUS_DRAFT,
        ]);

        $serviceProduct = Product::factory()->create(['type' => 'service']);

        SalesOrderItem::factory()->service()->create([
            'sales_order_id' => $order->id,
            'product_id' => $serviceProduct->id,
            'account_id' => Account::factory()->state(['type' => 'revenue']),
            'quantity' => '1',
            'unit_price' => '1500000.00',
            'line_total' => '1500000.00',
        ]);
        SalesOrderItem::factory()->service()->create([
            'sales_order_id' => $order->id,
            'product_id' => null,
            'item_type' => SalesOrderItem::ITEM_TYPE_NON_STOCK,
            'warehouse_id' => null,
            'account_id' => Account::factory()->state(['type' => 'revenue']),
            'quantity' => '1',
            'unit_price' => '500000.00',
            'line_total' => '500000.00',
        ]);

        app(ConfirmSalesOrderAction::class)->execute($order, null);

        expect($order->refresh()->status)->toBe(SalesOrder::STATUS_CONFIRMED)
            ->and(StockReservation::query()->count())->toBe(0);
    });

    test('konfirmasi dari status selain draft atau pending_approval ditolak', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = soStockableProduct();
        soSeedBalance($product, $warehouse, '100.00');
        $order = soDraftWithLines($branch, soCustomer(['branch_id' => $branch->id]), $warehouse, [['1', '1000']], $product);
        $order->forceFill(['status' => SalesOrder::STATUS_CONFIRMED])->save();

        expect(fn () => app(ConfirmSalesOrderAction::class)->execute($order, null))
            ->toThrow(ValidationException::class);
    });
});

describe('Pemenuhan, pelepasan, dan kedaluwarsa reservasi', function () {
    /**
     * Reservasi aktif 10 unit untuk SO yang sudah dikonfirmasi.
     */
    function soActiveReservation(): StockReservation
    {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = soStockableProduct();
        soSeedBalance($product, $warehouse, '100.00');
        $order = soDraftWithLines($branch, soCustomer(['branch_id' => $branch->id]), $warehouse, [['10', '1000']], $product);
        app(ConfirmSalesOrderAction::class)->execute($order, null);

        return StockReservation::query()->where('sales_order_id', $order->id)->firstOrFail();
    }

    test('fulfill sebagian menjadi partially_fulfilled lalu sisa menjadi fulfilled', function () {
        $reservation = soActiveReservation();
        $service = app(StockReservationService::class);

        $partial = $service->fulfill($reservation, '4');
        expect($partial->status)->toBe(StockReservation::STATUS_PARTIALLY_FULFILLED)
            ->and($partial->remainingQty())->toBe('6.00');

        $full = $service->fulfill($partial, '6');
        expect($full->status)->toBe(StockReservation::STATUS_FULFILLED)
            ->and($full->remainingQty())->toBe('0.00');
    });

    test('fulfill melebihi sisa ditolak dan kuantitas nol atau negatif juga ditolak', function () {
        $reservation = soActiveReservation();
        $service = app(StockReservationService::class);

        expect(fn () => $service->fulfill($reservation, '11'))->toThrow(ValidationException::class)
            ->and(fn () => $service->fulfill($reservation, '0'))->toThrow(ValidationException::class)
            ->and(fn () => $service->fulfill($reservation, '-1'))->toThrow(ValidationException::class);
    });

    test('pembatalan SO melepas reservasi dan mengembalikan ATP penuh', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = soStockableProduct();
        soSeedBalance($product, $warehouse, '100.00');
        $order = soDraftWithLines($branch, soCustomer(['branch_id' => $branch->id]), $warehouse, [['10', '1000']], $product);
        app(ConfirmSalesOrderAction::class)->execute($order, null);

        $service = app(StockReservationService::class);
        expect($service->availableToPromise($product->id, $warehouse->id))->toBe('90.00');

        app(ConfirmSalesOrderAction::class)->cancel($order->refresh());

        expect($service->availableToPromise($product->id, $warehouse->id))->toBe('100.00')
            ->and($order->refresh()->status)->toBe(SalesOrder::STATUS_CANCELLED)
            ->and(StockReservation::query()->where('sales_order_id', $order->id)->first()->status)
            ->toBe(StockReservation::STATUS_RELEASED);
    });

    test('pembatalan ditolak untuk SO yang sudah delivered', function () {
        $order = SalesOrder::factory()->create(['status' => SalesOrder::STATUS_DELIVERED]);

        expect(fn () => app(ConfirmSalesOrderAction::class)->cancel($order))->toThrow(ValidationException::class);
    });

    test('expireStale menandai reservasi kedaluwarsa dan membebaskan ATP', function () {
        $reservation = soActiveReservation();
        $reservation->forceFill(['expires_at' => Carbon::now()->subHour()])->save();

        $service = app(StockReservationService::class);

        expect($service->expireStale())->toBe(1)
            ->and($reservation->refresh()->status)->toBe(StockReservation::STATUS_EXPIRED)
            ->and($service->availableToPromise($reservation->product_id, $reservation->warehouse_id))->toBe('100.00');
    });
});

describe('Batas kredit pelanggan', function () {
    /**
     * Membuat faktur terbuka dengan sisa tagihan tertentu (sisa = amount_due).
     */
    function soOpenInvoice(Customer $customer, string $amountDue, string $status = 'sent'): void
    {
        CustomerInvoice::factory()->create([
            'customer_id' => $customer->id,
            'branch_id' => $customer->branch_id,
            'status' => $status,
            'amount_due' => $amountDue,
        ]);
    }

    test('eksposur menjumlahkan faktur terbuka dan sisa SO terkonfirmasi', function () {
        $branch = Branch::factory()->create();
        $customer = soCustomer(['branch_id' => $branch->id, 'credit_limit' => '1000000.00']);

        soOpenInvoice($customer, '300000.00', 'sent');
        soOpenInvoice($customer, '200000.00', 'overdue');
        soOpenInvoice($customer, '999999.00', 'draft');
        soOpenInvoice($customer, '888888.00', 'cancelled');
        soOpenInvoice($customer, '777777.00', 'void');

        SalesOrder::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'status' => SalesOrder::STATUS_CONFIRMED,
            'grand_total' => '500000.00',
            'billed_amount' => '100000.00',
        ]);

        $result = app(CheckCustomerCreditLimitAction::class)->execute($customer);

        // 300000 + 200000 (faktur terbuka) + (500000 - 100000) (SO) = 900000.
        expect($result['exposure'])->toBe('900000.00')
            ->and($result['exceeded'])->toBeFalse();
    });

    test('menolak 422 bila eksposur + pesanan baru melampaui batas kredit', function () {
        $branch = Branch::factory()->create();
        $customer = soCustomer(['branch_id' => $branch->id, 'credit_limit' => '1000000.00']);
        soOpenInvoice($customer, '800000.00');

        expect(fn () => app(CheckCustomerCreditLimitAction::class)->assertWithinLimit($customer, '300000.00'))
            ->toThrow(ValidationException::class);
    });

    test('credit_limit 0 berarti tanpa batas', function () {
        $branch = Branch::factory()->create();
        $customer = soCustomer(['branch_id' => $branch->id, 'credit_limit' => '0.00']);
        soOpenInvoice($customer, '999999999.00');

        app(CheckCustomerCreditLimitAction::class)->assertWithinLimit($customer, '50000000.00');

        expect(true)->toBeTrue();
    });

    test('credit_hold menolak meski dalam batas, dan override yang disetujui meloloskan', function () {
        $branch = Branch::factory()->create();
        $customer = soCustomer(['branch_id' => $branch->id, 'credit_limit' => '10000000.00', 'credit_hold' => true]);
        $action = app(CheckCustomerCreditLimitAction::class);

        expect(fn () => $action->assertWithinLimit($customer, '1000.00'))->toThrow(ValidationException::class);

        $action->assertWithinLimit($customer, '1000.00', overrideApproved: true);

        expect(true)->toBeTrue();
    });

    test('override batas kredit tersimpan di SO saat konfirmasi', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = soStockableProduct();
        soSeedBalance($product, $warehouse, '100.00');
        $customer = soCustomer(['branch_id' => $branch->id, 'credit_limit' => '100.00']);
        $order = soDraftWithLines($branch, $customer, $warehouse, [['1', '5000']], $product);

        app(ConfirmSalesOrderAction::class)->execute($order, null, overrideApproved: true);

        expect($order->refresh()->credit_override_approved)->toBeTrue()
            ->and($order->status)->toBe(SalesOrder::STATUS_CONFIRMED);
    });

    test('konfirmasi tidak memasukkan SO itu sendiri ke eksposur', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = soStockableProduct();
        soSeedBalance($product, $warehouse, '100.00');
        $customer = soCustomer(['branch_id' => $branch->id, 'credit_limit' => '5000.00']);
        $order = soDraftWithLines($branch, $customer, $warehouse, [['1', '5000']], $product);

        app(ConfirmSalesOrderAction::class)->execute($order, null);

        expect($order->refresh()->status)->toBe(SalesOrder::STATUS_CONFIRMED);
    });
});

describe('Pajak baris SO', function () {
    test('konfirmasi baris dengan tax_group menghasilkan tax_document_lines dari aturan data-driven', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = soStockableProduct();
        soSeedBalance($product, $warehouse, '100.00');

        $group = TaxGroup::factory()->create();
        $rule = TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'rate_percent' => '11.00',
            'dpp_multiplier' => '1.00000000',
            'is_inclusive' => false,
            'is_withholding' => false,
        ]);

        $order = soDraftWithLines($branch, soCustomer(['branch_id' => $branch->id]), $warehouse, [['2', '100000']], $product);
        $order->items()->update(['tax_group_id' => $group->id, 'tax_rule_id' => $rule->id]);

        app(ConfirmSalesOrderAction::class)->execute($order->refresh(), null);

        $lines = $order->taxDocumentLines()->get();

        expect($lines)->toHaveCount(1)
            ->and($lines->first()->tax_rule_id)->toBe($rule->id)
            ->and((string) $lines->first()->tax_amount)->toBe('22000.00');
    });
});
