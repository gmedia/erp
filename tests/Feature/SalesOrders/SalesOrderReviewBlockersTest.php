<?php

use App\Actions\SalesOrders\CheckCustomerCreditLimitAction;
use App\Actions\SalesOrders\ConfirmSalesOrderAction;
use App\Actions\SalesOrders\GenerateSalesOrderNumberAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DocumentSequence;
use App\Models\Product;
use App\Models\SalesOrder;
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

/*
 * Tes regresi untuk blocker review PR #978. Setiap tes membuat datanya sendiri (mandiri).
 */

function blockerProduct(): Product
{
    return Product::factory()->create(['type' => 'finished_good']);
}

function blockerBalance(Product $product, Warehouse $warehouse, string $balance): void
{
    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $balance,
        'quantity_out' => 0,
        'balance_after' => $balance,
        'moved_at' => Carbon::now()->subDay(),
    ]);
}

/**
 * SO draft dengan satu baris stockable (qty, unit price, diskon %, pajak opsional).
 */
function blockerOrder(Branch $branch, Warehouse $warehouse, Product $product, array $line, array $orderOverrides = []): SalesOrder
{
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);

    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'default_warehouse_id' => $warehouse->id,
        'status' => SalesOrder::STATUS_DRAFT,
        ...$orderOverrides,
    ]);

    $lineTotal = bcmul((string) $line['quantity'], (string) $line['unit_price'], 2);

    SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'item_type' => SalesOrderItem::ITEM_TYPE_STOCKABLE,
        'account_id' => Account::factory()->state(['type' => 'revenue']),
        'quantity' => $line['quantity'],
        'unit_price' => $line['unit_price'],
        'discount_percent' => $line['discount_percent'] ?? '0.00',
        'line_total' => $lineTotal,
        'tax_group_id' => $line['tax_group_id'] ?? null,
        'tax_rule_id' => $line['tax_rule_id'] ?? null,
        'is_tax_inclusive' => $line['is_tax_inclusive'] ?? false,
        'tax_amount' => $line['tax_amount'] ?? '0.00',
        'sort_order' => 0,
    ]);

    $order->forceFill(['subtotal' => $lineTotal, 'grand_total' => $lineTotal])->save();

    return $order->refresh();
}

describe('Blocker #1: pajak penjualan', function () {
    test('grup PPN-STD dengan ppn_output dan ppn_input hanya menulis ppn_output', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = blockerProduct();
        blockerBalance($product, $warehouse, '100.00');

        $group = TaxGroup::factory()->create();
        $output = TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'rate_percent' => '11.00',
            'dpp_multiplier' => '1.00000000',
            'is_withholding' => false,
        ]);
        TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_input',
            'rate_percent' => '11.00',
            'dpp_multiplier' => '1.00000000',
            'is_withholding' => false,
        ]);

        $order = blockerOrder($branch, $warehouse, $product, [
            'quantity' => '2',
            'unit_price' => '100000',
            'tax_group_id' => $group->id,
        ]);

        app(ConfirmSalesOrderAction::class)->execute($order, null);

        $lines = $order->taxDocumentLines()->get();

        expect($lines)->toHaveCount(1)
            ->and($lines->first()->tax_type)->toBe('ppn_output')
            ->and($lines->first()->tax_rule_id)->toBe($output->id)
            ->and((string) $lines->first()->tax_amount)->toBe('22000.00');
    });

    test('dpp_multiplier 11/12 menghasilkan DPP dan PPN sesuai rumus data-driven', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = blockerProduct();
        blockerBalance($product, $warehouse, '100.00');

        $group = TaxGroup::factory()->create();
        TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'rate_percent' => '12.00',
            'dpp_multiplier' => '0.91666667',
            'is_inclusive' => false,
            'is_withholding' => false,
        ]);

        $order = blockerOrder($branch, $warehouse, $product, [
            'quantity' => '1',
            'unit_price' => '1200000',
            'tax_group_id' => $group->id,
        ]);

        app(ConfirmSalesOrderAction::class)->execute($order, null);

        $line = $order->taxDocumentLines()->first();

        // base 1.200.000 × 0.91666667 = 1.100.000,00 (DPP); PPN = DPP × 12% = 132.000,00
        expect((string) $line->base_amount)->toBe('1200000.00')
            ->and((string) $line->dpp_amount)->toBe('1100000.00')
            ->and((string) $line->tax_amount)->toBe('132000.00');
    });

    test('pajak inklusif dengan item.is_tax_inclusive tidak double-strip', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = blockerProduct();
        blockerBalance($product, $warehouse, '100.00');

        $group = TaxGroup::factory()->create();
        TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'rate_percent' => '11.00',
            'dpp_multiplier' => '1.00000000',
            'is_inclusive' => true,
            'is_withholding' => false,
        ]);

        // Harga 1.110.000 sudah termasuk PPN 11%: basis komersial = 1.110.000, DPP = 1.000.000, PPN = 110.000.
        $order = blockerOrder($branch, $warehouse, $product, [
            'quantity' => '1',
            'unit_price' => '1110000',
            'tax_group_id' => $group->id,
            'is_tax_inclusive' => true,
            'tax_amount' => '110000.00',
        ]);

        app(ConfirmSalesOrderAction::class)->execute($order, null);

        $line = $order->taxDocumentLines()->first();

        expect((string) $line->base_amount)->toBe('1000000.00')
            ->and((string) $line->tax_amount)->toBe('110000.00');
    });

    test('item inklusif dengan aturan eksklusif tetap memakai rumus inklusif', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = blockerProduct();
        blockerBalance($product, $warehouse, '100.00');

        $group = TaxGroup::factory()->create();
        $rule = TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'rate_percent' => '11.00',
            'dpp_multiplier' => '1.00000000',
            'is_inclusive' => false,
            'is_withholding' => false,
        ]);

        $order = blockerOrder($branch, $warehouse, $product, [
            'quantity' => '1',
            'unit_price' => '1110000',
            'tax_group_id' => $group->id,
            'is_tax_inclusive' => true,
            'tax_amount' => '110000.00',
        ]);

        app(ConfirmSalesOrderAction::class)->execute($order, null);

        $line = $order->taxDocumentLines()->first();

        expect($line->tax_rule_id)->toBe($rule->id)
            ->and((string) $line->base_amount)->toBe('1000000.00')
            ->and((string) $line->tax_amount)->toBe('110000.00');
    });

    test('aturan ppn_input saja tidak menghasilkan tax_document_lines', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = blockerProduct();
        blockerBalance($product, $warehouse, '100.00');

        $group = TaxGroup::factory()->create();
        TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_input',
            'is_withholding' => false,
        ]);

        $order = blockerOrder($branch, $warehouse, $product, [
            'quantity' => '1',
            'unit_price' => '100000',
            'tax_group_id' => $group->id,
        ]);

        app(ConfirmSalesOrderAction::class)->execute($order, null);

        expect($order->taxDocumentLines()->count())->toBe(0);
    });
});

describe('Blocker #2: reservasi current-read', function () {
    test('reserveForOrder dipanggil dua kali tidak menggandakan reservasi (idempoten)', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = blockerProduct();
        blockerBalance($product, $warehouse, '100.00');
        $order = blockerOrder($branch, $warehouse, $product, ['quantity' => '4', 'unit_price' => '1000']);

        $service = app(StockReservationService::class);
        $service->reserveForOrder($order, null);
        $service->reserveForOrder($order, null);

        expect(StockReservation::query()->where('sales_order_id', $order->id)->count())->toBe(1);
    });
});

describe('Blocker #3: fulfill menolak reservasi tidak aktif atau kedaluwarsa', function () {
    test('reservasi berstatus expired ditolak dengan 422', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = blockerProduct();
        $order = blockerOrder($branch, $warehouse, $product, ['quantity' => '5', 'unit_price' => '1000']);

        $reservation = StockReservation::factory()->create([
            'sales_order_id' => $order->id,
            'sales_order_item_id' => $order->items()->value('id'),
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'branch_id' => $branch->id,
            'reserved_qty' => '5.00',
            'status' => StockReservation::STATUS_EXPIRED,
            'expires_at' => null,
        ]);

        expect(fn () => app(StockReservationService::class)->fulfill($reservation, '1'))
            ->toThrow(ValidationException::class);
    });

    test('reservasi aktif dengan expires_at lampau ditolak dengan 422', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = blockerProduct();
        $order = blockerOrder($branch, $warehouse, $product, ['quantity' => '5', 'unit_price' => '1000']);

        $reservation = StockReservation::factory()->create([
            'sales_order_id' => $order->id,
            'sales_order_item_id' => $order->items()->value('id'),
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'branch_id' => $branch->id,
            'reserved_qty' => '5.00',
            'status' => StockReservation::STATUS_ACTIVE,
            'expires_at' => Carbon::now()->subMinute(),
        ]);

        expect(fn () => app(StockReservationService::class)->fulfill($reservation, '1'))
            ->toThrow(ValidationException::class);
    });
});

describe('Blocker #4: validasi item stockable', function () {
    test('item stockable tanpa product_id ditolak dengan 422', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = blockerProduct();
        blockerBalance($product, $warehouse, '100.00');
        $order = blockerOrder($branch, $warehouse, $product, ['quantity' => '2', 'unit_price' => '1000']);

        SalesOrderItem::query()->where('sales_order_id', $order->id)->update(['product_id' => null]);

        expect(fn () => app(StockReservationService::class)->reserveForOrder($order->refresh(), null))
            ->toThrow(ValidationException::class);
        expect(StockReservation::query()->count())->toBe(0);
    });

    test('item stockable dengan quantity nol ditolak dengan 422', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = blockerProduct();
        blockerBalance($product, $warehouse, '100.00');
        $order = blockerOrder($branch, $warehouse, $product, ['quantity' => '2', 'unit_price' => '1000']);

        SalesOrderItem::query()->where('sales_order_id', $order->id)->update(['quantity' => '0.00']);

        expect(fn () => app(StockReservationService::class)->reserveForOrder($order->refresh(), null))
            ->toThrow(ValidationException::class);
        expect(StockReservation::query()->count())->toBe(0);
    });
});

describe('Blocker #5: nomor SO & cabang', function () {
    test('nomor SO dibuat on-demand dengan format SO-YYYY-000001 saat belum ada definisi', function () {
        $branch = Branch::factory()->create();
        $number = app(GenerateSalesOrderNumberAction::class)->execute($branch->id, Carbon::parse('2026-06-01'));

        expect($number)->toBe('SO-2026-000001');
    });

    test('definisi cabang A tidak menghalangi fallback global untuk cabang B', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $companyId = Company::query()->value('id');

        DocumentSequence::query()->create([
            'company_id' => $companyId,
            'branch_id' => $branchA->id,
            'document_type' => 'sales_order',
            'prefix' => 'SOA',
            'format_pattern' => '{PREFIX}-{YYYY}-{SEQ}',
            'period_key' => DocumentSequence::PERIOD_ALL,
            'reset_policy' => 'yearly',
            'padding' => 6,
            'last_number' => 0,
            'is_active' => true,
        ]);

        $numberB = app(GenerateSalesOrderNumberAction::class)->execute($branchB->id, Carbon::parse('2026-06-01'), $companyId);

        expect($numberB)->toStartWith('SO-2026-');
    });
});

describe('Blocker #6: credit_limit null tidak melempar ValueError', function () {
    test('model Customer tanpa refresh dengan credit_limit null tidak melempar ValueError', function () {
        $customer = Customer::factory()->create();
        $customer->credit_limit = null;

        $result = app(CheckCustomerCreditLimitAction::class)->execute($customer, '1000');

        expect($result['credit_limit'])->toBe('0.00')
            ->and($result['exceeded'])->toBeFalse();
    });
});

describe('Polish: konfirmasi & pembatalan', function () {
    test('konfirmasi SO tanpa item ditolak dengan 422', function () {
        $branch = Branch::factory()->create();
        $customer = Customer::factory()->create(['branch_id' => $branch->id]);
        $order = SalesOrder::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'status' => SalesOrder::STATUS_DRAFT,
        ]);

        expect(fn () => app(ConfirmSalesOrderAction::class)->execute($order, null))
            ->toThrow(ValidationException::class);
    });

    test('SO berstatus pending_approval dapat dikonfirmasi', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = blockerProduct();
        blockerBalance($product, $warehouse, '100.00');
        $order = blockerOrder($branch, $warehouse, $product, ['quantity' => '2', 'unit_price' => '1000'], [
            'status' => SalesOrder::STATUS_PENDING_APPROVAL,
        ]);

        app(ConfirmSalesOrderAction::class)->execute($order, null);

        expect($order->refresh()->status)->toBe(SalesOrder::STATUS_CONFIRMED);
    });

    test('item tanpa warehouse_id memakai default_warehouse_id untuk reservasi', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = blockerProduct();
        blockerBalance($product, $warehouse, '100.00');
        $order = blockerOrder($branch, $warehouse, $product, ['quantity' => '3', 'unit_price' => '1000']);

        SalesOrderItem::query()->where('sales_order_id', $order->id)->update(['warehouse_id' => null]);

        app(StockReservationService::class)->reserveForOrder($order->refresh(), null);

        expect(StockReservation::query()->where('sales_order_id', $order->id)->value('warehouse_id'))->toBe($warehouse->id);
    });

    test('releaseForOrder pada reservasi partially_fulfilled mempertahankan fulfilled_qty dan melepas sisanya', function () {
        $branch = Branch::factory()->create();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $product = blockerProduct();
        blockerBalance($product, $warehouse, '100.00');
        $order = blockerOrder($branch, $warehouse, $product, ['quantity' => '10', 'unit_price' => '1000']);

        $reservation = StockReservation::factory()->create([
            'sales_order_id' => $order->id,
            'sales_order_item_id' => $order->items()->value('id'),
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'branch_id' => $branch->id,
            'reserved_qty' => '10.00',
            'fulfilled_qty' => '4.00',
            'released_qty' => '0.00',
            'status' => StockReservation::STATUS_PARTIALLY_FULFILLED,
        ]);

        app(StockReservationService::class)->releaseForOrder($order);

        $reservation->refresh();

        expect((string) $reservation->fulfilled_qty)->toBe('4.00')
            ->and((string) $reservation->released_qty)->toBe('6.00')
            ->and($reservation->status)->toBe(StockReservation::STATUS_RELEASED)
            ->and((string) $reservation->remainingQty())->toBe('0.00');
    });
});
