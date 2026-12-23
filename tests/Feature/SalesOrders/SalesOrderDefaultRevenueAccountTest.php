<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('sales-orders');

/*
 * Baris tanpa akun pendapatan dulu lolos konfirmasi dan pengiriman, lalu baru ditolak saat difakturkan (#1949).
 */

/**
 * SO draft dengan satu baris jasa per akun yang diberikan (null = tanpa akun).
 *
 * @param  list<int|null>  $accountIds
 */
function revenueDraftOrder(array $accountIds, string $billingMode = SalesOrder::BILLING_MODE_STANDARD): SalesOrder
{
    $branch = Branch::factory()->create();
    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
        'billing_mode' => $billingMode,
        'status' => SalesOrder::STATUS_DRAFT,
    ]);

    foreach ($accountIds as $index => $accountId) {
        SalesOrderItem::factory()->service()->create([
            'sales_order_id' => $order->id,
            'account_id' => $accountId,
            'sort_order' => $index,
        ]);
    }

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['sales_order'], ['sales_order.approve']), ['*']);

    return $order;
}

function revenueDefaultAccount(): Account
{
    return Account::factory()->create([
        'coa_version_id' => CoaVersion::factory()->create(['status' => 'active'])->id,
        'code' => '41000',
        'type' => 'revenue',
    ]);
}

/** @return list<int|null> */
function revenueLineAccounts(SalesOrder $order): array
{
    return $order->items()->orderBy('sort_order')->pluck('account_id')->all();
}

test('konfirmasi mengisi akun pendapatan bawaan hanya pada baris yang belum punya akun', function () {
    $default = revenueDefaultAccount();
    $chosen = Account::factory()->create(['type' => 'revenue']);
    $order = revenueDraftOrder([null, $chosen->id]);

    postJson("/api/sales-orders/{$order->ulid}/confirm")->assertOk();

    expect(revenueLineAccounts($order))->toBe([$default->id, $chosen->id]);
});

test('konfirmasi ditolak dengan pesan jelas bila akun bawaan tidak tersedia, tanpa menahan stok', function () {
    CoaVersion::factory()->create(['status' => 'active']);
    $order = revenueDraftOrder([]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $order->branch_id]);
    $product = Product::factory()->create(['type' => 'finished_good']);
    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'quantity_in' => 100,
        'quantity_out' => 0,
        'balance_after' => 100,
        'moved_at' => now()->subDay(),
    ]);
    SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'quantity' => 1,
    ]);

    postJson("/api/sales-orders/{$order->ulid}/confirm", [], ['X-Locale' => 'id'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.items.0', 'Isi akun pendapatan di setiap baris sebelum mengonfirmasi. Akun bawaan 41000 tidak ada di bagan akun aktif.');

    expect($order->refresh()->status)->toBe(SalesOrder::STATUS_DRAFT)
        ->and(StockReservation::query()->count())->toBe(0);
});

test('akun bawaan yang punya akun turunan tidak dipakai karena tidak bisa menerima jurnal', function () {
    $group = revenueDefaultAccount();
    Account::factory()->create(['coa_version_id' => $group->coa_version_id, 'parent_id' => $group->id, 'type' => 'revenue']);
    $order = revenueDraftOrder([null]);

    postJson("/api/sales-orders/{$order->ulid}/confirm")->assertUnprocessable()->assertJsonValidationErrors('items');

    expect(revenueLineAccounts($order))->toBe([null]);
});

test('pesanan milestone tetap memakai akun yang dipilih di salah satu baris', function () {
    $default = revenueDefaultAccount();
    $chosen = Account::factory()->create(['type' => 'revenue']);
    $order = revenueDraftOrder([null, $chosen->id], SalesOrder::BILLING_MODE_MILESTONE);

    postJson("/api/sales-orders/{$order->ulid}/confirm")->assertOk();

    // Termin ditagih ke akun baris pertama yang terisi; mengisi baris pertama akan mengganti pilihan pengguna.
    expect(revenueLineAccounts($order))->toBe([null, $chosen->id]);

    $withoutAccount = revenueDraftOrder([null], SalesOrder::BILLING_MODE_MILESTONE);
    postJson("/api/sales-orders/{$withoutAccount->ulid}/confirm")->assertOk();

    expect(revenueLineAccounts($withoutAccount))->toBe([$default->id]);
});
