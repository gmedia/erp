<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosPayment;
use App\Models\PosShift;
use App\Models\PosStockVariance;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('pos');

/**
 * @return array{company: Company, branch: Branch, warehouse: Warehouse, account: Account, user: User, terminal: PosTerminal, shift: PosShift}
 */
function posOrderWorld(): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $account = Account::factory()->create(['coa_version_id' => CoaVersion::factory()->create()->id]);
    $user = User::factory()->create();

    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => 'KSR-01',
        'name' => 'Kasir Depan',
        'cash_drawer_account_id' => $account->id,
    ]);

    $shift = PosShift::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'pos_terminal_id' => $terminal->id,
        'shift_number' => 'SFT-2026-' . str()->random(6),
        'cashier_user_id' => $user->id,
        'opened_at' => now(),
        'client_idempotency_key' => (string) str()->ulid(),
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'account' => $account,
        'user' => $user,
        'terminal' => $terminal,
        'shift' => $shift,
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 */
function makePosOrder(array $world, array $overrides = []): PosOrder
{
    return PosOrder::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'warehouse_id' => $world['warehouse']->id,
        'pos_terminal_id' => $world['terminal']->id,
        'pos_shift_id' => $world['shift']->id,
        'order_number' => 'POS-2026-' . str()->random(6),
        'client_idempotency_key' => (string) str()->ulid(),
        'cashier_user_id' => $world['user']->id,
        'transacted_at' => now(),
        'effective_posting_date' => now()->toDateString(),
        'tax_period_year' => 2026,
        'tax_period_month' => 12,
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function makePosOrderItem(PosOrder $order, array $overrides = []): PosOrderItem
{
    $unit = Unit::factory()->create();

    return PosOrderItem::query()->create([
        'pos_order_id' => $order->id,
        'product_id' => Product::factory()->create(['unit_id' => $unit->id])->id,
        'unit_id' => $unit->id,
        'quantity' => '2',
        'unit_price' => '15000',
        'line_total' => '30000',
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 */
function makePosPayment(array $world, PosOrder $order, array $overrides = []): PosPayment
{
    return PosPayment::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'pos_order_id' => $order->id,
        'payment_method' => PosPayment::METHOD_CASH,
        'amount' => '30000',
        'net_amount' => '30000',
        'target_account_id' => $world['account']->id,
        'paid_at' => now(),
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 */
function makePosStockVariance(array $world, PosOrder $order, PosOrderItem $item, array $overrides = []): PosStockVariance
{
    return PosStockVariance::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'warehouse_id' => $world['warehouse']->id,
        'pos_order_id' => $order->id,
        'pos_order_item_id' => $item->id,
        'product_id' => $item->product_id,
        'shortage_quantity' => '1',
        'provisional_unit_cost' => '9000',
        'provisional_cogs_amount' => '9000',
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 */
function makePosPaymentIntent(array $world, array $overrides = []): PaymentIntent
{
    $config = PaymentGatewayConfig::query()->create([
        'company_id' => $world['company']->id,
        'driver' => 'gateway_a',
        'display_label' => 'Pembayaran Otomatis QRIS',
        'credentials_encrypted' => ['api_key' => 'kredensial-pos'],
        'webhook_secret_encrypted' => 'rahasia-webhook-pos',
        'supported_channels' => ['qris' => ['QRIS']],
        'clearing_account_id' => $world['account']->id,
        'settlement_bank_account_id' => $world['account']->id,
        'fee_expense_account_id' => $world['account']->id,
    ]);

    return PaymentIntent::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'payment_gateway_config_id' => $config->id,
        'customer_id' => Customer::factory()->create()->id,
        'merchant_reference' => 'PI-' . strtoupper((string) str()->ulid()),
        'idempotency_key' => (string) str()->ulid(),
        'channel_category' => 'qris',
        'channel_code' => 'QRIS',
        'requested_amount' => '30000.00',
        'status' => PaymentIntent::STATUS_CREATED,
        'expires_at' => now()->addDay(),
        ...$overrides,
    ]);
}

describe('ULID publik, default, dan cast', function () {
    test('pesanan, pembayaran, dan varians stok memakai ulid 26 karakter huruf kecil sebagai route key', function () {
        $world = posOrderWorld();
        $order = makePosOrder($world);
        $item = makePosOrderItem($order);
        $payment = makePosPayment($world, $order);
        $variance = makePosStockVariance($world, $order, $item);

        foreach ([$order, $payment, $variance] as $model) {
            expect($model->getRouteKeyName())->toBe('ulid')
                ->and($model->ulid)->toMatch('/^[0-9a-z]{26}$/')
                ->and($model->getRouteKey())->toBe($model->ulid)
                ->and(DB::table($model->getTable())->where('id', $model->id)->value('ulid'))->toBe($model->ulid);
        }

        expect(Schema::hasColumn('pos_order_items', 'ulid'))->toBeFalse();

        $order = $order->fresh();

        expect($order->status)->toBe(PosOrder::STATUS_COMPLETED)
            ->and($order->tax_treatment)->toBe(PosOrder::TAX_TREATMENT_DIGUNGGUNG)
            ->and($order->tax_status)->toBe(PosOrder::TAX_STATUS_READY)
            ->and($order->stock_reconciliation_status)->toBe(PosOrder::STOCK_ALLOCATED)
            ->and($order->currency)->toBe('IDR')
            ->and($order->grand_total)->toBe('0.00')
            ->and($order->cogs_total)->toBe('0.00')
            ->and($payment->fresh()->proof_status)->toBe(PosPayment::PROOF_NOT_REQUIRED)
            ->and($payment->fresh()->mdr_fee_amount)->toBe('0.00')
            ->and($variance->fresh()->status)->toBe(PosStockVariance::STATUS_PENDING_REVIEW)
            ->and($variance->fresh()->tracking_mode)->toBe('none')
            ->and($variance->fresh()->provisional_cogs_amount)->toBe('9000.00');
    });

    test('dpp_multiplier_snapshot mempertahankan presisi 8 desimal tanpa pembulatan float', function () {
        $world = posOrderWorld();
        $item = makePosOrderItem(makePosOrder($world), [
            'dpp_multiplier_snapshot' => '0.91666667',
            'scanned_serial_numbers' => ['SN-001', 'SN-002'],
        ]);

        $fresh = $item->fresh();

        expect($fresh->dpp_multiplier_snapshot)->toBe('0.91666667')
            ->and(DB::table('pos_order_items')->where('id', $item->id)->value('dpp_multiplier_snapshot'))->toBe('0.91666667')
            ->and($fresh->quantity)->toBe('2.00')
            ->and($fresh->allocated_quantity)->toBe('0.00')
            ->and($fresh->shortage_quantity)->toBe('0.00')
            ->and($fresh->unit_price)->toBe('15000.00')
            ->and($fresh->line_total)->toBe('30000.00')
            ->and($fresh->unit_cost_snapshot)->toBe('0.00')
            ->and($fresh->scanned_serial_numbers)->toBe(['SN-001', 'SN-002'])
            ->and($fresh->lot_reconciliation_status)->toBe(PosOrderItem::LOT_NOT_APPLICABLE);
    });
});

describe('Constraint unik komposit pesanan', function () {
    test('order_number dan client_idempotency_key unik per perusahaan namun boleh sama antar perusahaan', function () {
        $world = posOrderWorld();
        $order = makePosOrder($world, ['order_number' => 'POS-1', 'client_idempotency_key' => 'idem-1']);

        expect(fn () => makePosOrder($world, ['order_number' => 'POS-1']))->toThrow(QueryException::class)
            ->and(fn () => makePosOrder($world, ['client_idempotency_key' => 'idem-1']))->toThrow(QueryException::class);

        $other = posOrderWorld();
        $otherOrder = makePosOrder($other, ['order_number' => $order->order_number, 'client_idempotency_key' => $order->client_idempotency_key]);

        expect($otherOrder->exists)->toBeTrue();
    });

    test('menghapus pesanan yang dirujuk pembayaran ditolak FK RESTRICT', function () {
        $world = posOrderWorld();
        $order = makePosOrder($world);
        makePosPayment($world, $order);

        expect(fn () => $order->delete())->toThrow(QueryException::class)
            ->and(PosOrder::query()->whereKey($order->id)->exists())->toBeTrue();
    });
});

describe('Relasi', function () {
    test('pesanan memuat item, pembayaran, varians stok, dan intent pembayaran', function () {
        $world = posOrderWorld();
        $customer = Customer::factory()->create();
        $order = makePosOrder($world, ['customer_id' => $customer->id]);
        $item = makePosOrderItem($order);
        $payment = makePosPayment($world, $order);
        $variance = makePosStockVariance($world, $order, $item);

        $intent = makePosPaymentIntent($world, ['customer_id' => $customer->id, 'pos_order_id' => $order->id]);
        $payment->update(['payment_intent_id' => $intent->id]);

        $order = $order->fresh();

        expect($order->items)->toHaveCount(1)
            ->and($order->items->first()->is($item))->toBeTrue()
            ->and($order->payments)->toHaveCount(1)
            ->and($order->stockVariances)->toHaveCount(1)
            ->and($order->paymentIntents)->toHaveCount(1)
            ->and($order->company->is($world['company']))->toBeTrue()
            ->and($order->branch->is($world['branch']))->toBeTrue()
            ->and($order->warehouse->is($world['warehouse']))->toBeTrue()
            ->and($order->posTerminal->is($world['terminal']))->toBeTrue()
            ->and($order->posShift->is($world['shift']))->toBeTrue()
            ->and($order->cashier->is($world['user']))->toBeTrue()
            ->and($order->customer->is($customer))->toBeTrue()
            ->and($intent->fresh()->posOrder->is($order))->toBeTrue()
            ->and($payment->fresh()->paymentIntent->is($intent))->toBeTrue()
            ->and($payment->fresh()->posOrder->is($order))->toBeTrue()
            ->and($payment->fresh()->targetAccount->is($world['account']))->toBeTrue()
            ->and($item->fresh()->posOrder->is($order))->toBeTrue()
            ->and($item->fresh()->stockVariances)->toHaveCount(1)
            ->and($variance->fresh()->posOrderItem->is($item))->toBeTrue()
            ->and($variance->fresh()->product->is($item->product))->toBeTrue();
    });

    test('menghapus pesanan tanpa rujukan pembayaran, varians, atau intent meng-cascade item', function () {
        $world = posOrderWorld();
        $order = makePosOrder($world);
        $item = makePosOrderItem($order);

        $order->delete();

        expect(PosOrder::query()->whereKey($order->id)->exists())->toBeFalse()
            ->and(PosOrderItem::query()->whereKey($item->id)->exists())->toBeFalse();
    });

    test('menghapus pesanan yang masih dirujuk intent pembayaran ditolak FK RESTRICT', function () {
        $world = posOrderWorld();
        $order = makePosOrder($world);
        $item = makePosOrderItem($order);
        $intent = makePosPaymentIntent($world, ['pos_order_id' => $order->id]);

        expect(fn () => $order->delete())->toThrow(QueryException::class)
            ->and(PosOrder::query()->whereKey($order->id)->exists())->toBeTrue()
            ->and(PosOrderItem::query()->whereKey($item->id)->exists())->toBeTrue()
            ->and($intent->fresh()->pos_order_id)->toBe($order->id);
    });

    test('menghapus jurnal atau aturan pajak yang dirujuk pesanan dan baris POS ditolak FK RESTRICT', function () {
        $world = posOrderWorld();
        $journal = JournalEntry::factory()->create();
        $taxRule = TaxRule::factory()->create();
        $order = makePosOrder($world, ['sales_journal_entry_id' => $journal->id]);
        makePosOrderItem($order, ['tax_rule_id' => $taxRule->id]);

        expect(fn () => $journal->delete())->toThrow(QueryException::class)
            ->and(fn () => $taxRule->delete())->toThrow(QueryException::class)
            ->and(JournalEntry::query()->whereKey($journal->id)->exists())->toBeTrue()
            ->and(TaxRule::query()->whereKey($taxRule->id)->exists())->toBeTrue()
            ->and($order->fresh()->sales_journal_entry_id)->toBe($journal->id);
    });
});

describe('Migrasi 000402', function () {
    test('siklus down lalu up bersih dan menambah kolom pos_order_id pada payment_intents', function () {
        $migration = require database_path('migrations/2026_12_31_000402_create_pos_orders_and_variances_tables.php');
        $tables = ['pos_orders', 'pos_order_items', 'pos_payments', 'pos_stock_variances'];

        // Tabel refund (000403) merujuk pos_orders/pos_order_items, jadi harus dibongkar lebih dulu.
        $refunds = require database_path('migrations/2026_12_31_000403_create_pos_refunds_tables.php');
        Schema::withoutForeignKeyConstraints(fn () => $refunds->down());

        // Aman saat 000403 (pos_refunds/pos_refund_items) sudah ada di main: drop tabel induk tanpa cek FK.
        Schema::withoutForeignKeyConstraints(fn () => $migration->down());

        expect(Schema::hasColumn('payment_intents', 'pos_order_id'))->toBeFalse();
        foreach ($tables as $table) {
            expect(Schema::hasTable($table))->toBeFalse();
        }

        $migration->up();
        $refunds->up();

        expect(Schema::hasColumn('payment_intents', 'pos_order_id'))->toBeTrue();
        foreach ($tables as $table) {
            expect(Schema::hasTable($table))->toBeTrue();
        }

        $world = posOrderWorld();

        expect(makePosOrder($world)->exists)->toBeTrue();
    });
});
