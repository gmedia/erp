<?php

use App\Models\Company;
use App\Models\DeliveryOrder;
use App\Models\ProductPrice;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use App\Models\SalesOrderItem;
use App\Models\SalesQuotation;
use App\Models\SalesReturn;
use App\Models\StockReservation;
use Database\Seeders\SalesO2cDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshDatabaseSeededOnce;

uses(RefreshDatabaseSeededOnce::class)->group('sales-o2c-demo-seeder');

afterAll(fn () => RefreshDatabaseState::$migrated = false);

/** @return list<string> */
function sortedStatuses(string $modelClass): array
{
    return $modelClass::query()->distinct()->orderBy('status')->pluck('status')->all();
}

/** Penjumlahan desimal murni BCMath (tanpa float). */
function sumDecimal(iterable $values): string
{
    $total = '0.00';

    foreach ($values as $value) {
        $total = bcadd($total, (string) $value, 2);
    }

    return $total;
}

/** @return array<string, int> */
function o2cRowCounts(): array
{
    $counts = [];

    foreach (['product_prices', 'sales_quotations', 'sales_quotation_items', 'sales_orders', 'sales_order_items', 'sales_order_billing_milestones', 'delivery_orders', 'delivery_order_items', 'sales_returns', 'sales_return_items', 'stock_reservations', 'customer_invoices', 'document_sequences'] as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

it('mengisi seluruh tahap penawaran, pesanan, milestone, surat jalan, retur, dan reservasi', function () {
    expect(sortedStatuses(SalesQuotation::class))
        ->toBe(['accepted', 'approved', 'cancelled', 'converted', 'draft', 'expired', 'pending_approval', 'rejected', 'sent'])
        ->and(sortedStatuses(SalesOrder::class))
        ->toBe(['cancelled', 'completed', 'confirmed', 'delivered', 'draft', 'partially_billed', 'partially_delivered', 'pending_approval'])
        ->and(sortedStatuses(SalesOrderBillingMilestone::class))->toBe(['cancelled', 'invoiced', 'pending'])
        ->and(sortedStatuses(DeliveryOrder::class))->toBe(['cancelled', 'delivered', 'dispatched', 'draft'])
        ->and(sortedStatuses(SalesReturn::class))->toBe(['cancelled', 'confirmed', 'draft'])
        ->and(sortedStatuses(StockReservation::class))->toBe(['active', 'expired', 'fulfilled', 'partially_fulfilled', 'released']);
});

it('mengisi daftar harga aktif per kategori pelanggan dan riwayat yang sudah berakhir', function () {
    expect(ProductPrice::query()->where('is_active', true)->distinct()->count('customer_category_id'))->toBeGreaterThanOrEqual(5)
        ->and(ProductPrice::query()->where('is_active', true)->where('min_qty', '>', 1)->exists())->toBeTrue()
        ->and(ProductPrice::query()->where('is_active', false)->whereNotNull('effective_until')->exists())->toBeTrue();
});

it('menjaga total dokumen konsisten dengan baris dan milestone', function () {
    foreach (SalesOrder::query()->with('items')->get() as $order) {
        expect(sumDecimal($order->items->pluck('line_total')))->toBe(bcadd((string) $order->grand_total, '0', 2), $order->order_number);
    }

    foreach (SalesQuotation::query()->with('items')->get() as $quotation) {
        expect(sumDecimal($quotation->items->pluck('line_total')))->toBe(bcadd((string) $quotation->grand_total, '0', 2), $quotation->quotation_number);
    }

    foreach (SalesOrder::query()->where('billing_mode', 'milestone')->with('billingMilestones')->get() as $order) {
        expect(sumDecimal($order->billingMilestones->pluck('amount')))->toBe(bcadd((string) $order->grand_total, '0', 2), $order->order_number);
    }

    $reservations = StockReservation::query()->get();
    expect($reservations->every(fn ($row) => bccomp((string) $row->fulfilled_qty, (string) $row->reserved_qty, 2) <= 0))->toBeTrue();
});

it('memakai satu perusahaan dan akun pendapatan pada seluruh baris pesanan', function () {
    expect(Company::query()->count())->toBe(1)
        ->and(SalesOrderItem::query()->count())->toBeGreaterThan(0)
        ->and(SalesOrderItem::query()->whereNull('account_id')->count())->toBe(0);
});

it('mengisi ulid publik yang valid pada seluruh model O2C', function () {
    foreach ([SalesQuotation::class, SalesOrder::class, SalesOrderBillingMilestone::class, DeliveryOrder::class, SalesReturn::class, StockReservation::class] as $modelClass) {
        expect($modelClass::query()->count())->toBeGreaterThan(0);

        foreach ($modelClass::query()->pluck('ulid') as $ulid) {
            expect($ulid)->toBeString()->toHaveLength(26)->and(Str::isUlid($ulid))->toBeTrue();
        }
    }
});

it('tidak menambah pergerakan stok maupun jurnal', function () {
    $movementsBefore = DB::table('stock_movements')->count();
    $journalsBefore = DB::table('journal_entries')->count();

    $this->seed(SalesO2cDemoSeeder::class);

    expect(DB::table('stock_movements')->count())->toBe($movementsBefore)
        ->and(DB::table('journal_entries')->count())->toBe($journalsBefore)
        ->and(DeliveryOrder::query()->whereNotNull('journal_entry_id')->exists())->toBeFalse()
        ->and(SalesReturn::query()->whereNotNull('cogs_journal_entry_id')->exists())->toBeFalse();
});

it('idempoten saat dijalankan ulang', function () {
    $before = o2cRowCounts();

    $this->seed(SalesO2cDemoSeeder::class);
    $this->seed(SalesO2cDemoSeeder::class);

    expect(o2cRowCounts())->toBe($before);
});

it('tidak menampilkan kata terlarang pada kolom yang terlihat pengguna', function () {
    $columns = [
        'sales_quotations' => ['quotation_number', 'payment_terms', 'notes'],
        'sales_orders' => ['order_number', 'payment_terms', 'notes'],
        'sales_order_billing_milestones' => ['name', 'due_condition'],
        'delivery_orders' => ['delivery_number', 'shipping_address', 'driver_name', 'vehicle_number', 'tracking_number', 'notes'],
        'sales_returns' => ['return_number', 'reason', 'notes'],
        'sales_quotation_items' => ['description'],
        'sales_order_items' => ['description'],
    ];
    $forbidden = ['sample', 'dummy', 'test', 'contoh', 'lorem', 'gmedia'];

    foreach ($columns as $table => $fields) {
        foreach ($fields as $field) {
            foreach (DB::table($table)->whereNotNull($field)->pluck($field) as $value) {
                foreach ($forbidden as $word) {
                    expect(mb_strtolower((string) $value))->not->toContain($word, "{$table}.{$field}: {$value}");
                }
            }
        }
    }
});
