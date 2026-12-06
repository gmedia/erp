<?php

use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\LandedCost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('wms');

/**
 * Filter daftar landed cost (goods_receipt_id, status, allocation_method, rentang tanggal).
 * Setiap tes membuat datanya sendiri; tidak bergantung pada tes lain.
 */
function lcFilterUser(Branch $branch): User
{
    return CreatesBranchScopedUser::make($branch->id, ['landed_cost']);
}

test('index menyaring landed cost berdasarkan goods_receipt_id', function () {
    $branch = Branch::factory()->create();
    $user = lcFilterUser($branch);
    Sanctum::actingAs($user);

    $receipt = GoodsReceipt::factory()->create();
    $target = LandedCost::factory()->create(['branch_id' => $branch->id, 'goods_receipt_id' => $receipt->id]);
    LandedCost::factory()->create(['branch_id' => $branch->id]);

    $response = getJson('/api/landed-costs?goods_receipt_id=' . $receipt->id);

    $response->assertOk();
    expect(collect($response->json('data'))->pluck('ulid')->all())->toBe([$target->ulid]);
});

test('index menyaring landed cost berdasarkan status dan metode alokasi', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(lcFilterUser($branch));

    $posted = LandedCost::factory()->posted()->create([
        'branch_id' => $branch->id,
        'allocation_method' => LandedCost::METHOD_QUANTITY,
    ]);
    LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'allocation_method' => LandedCost::METHOD_QUANTITY,
    ]);
    LandedCost::factory()->posted()->create([
        'branch_id' => $branch->id,
        'allocation_method' => LandedCost::METHOD_VALUE,
    ]);

    $response = getJson('/api/landed-costs?status=posted&allocation_method=quantity');

    $response->assertOk();
    expect(collect($response->json('data'))->pluck('ulid')->all())->toBe([$posted->ulid]);
});

test('index menyaring rentang tanggal cost_date dan mengabaikan tanggal tidak valid', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(lcFilterUser($branch));

    $inRange = LandedCost::factory()->create(['branch_id' => $branch->id, 'cost_date' => '2026-03-15']);
    LandedCost::factory()->create(['branch_id' => $branch->id, 'cost_date' => '2026-06-01']);

    $ranged = getJson('/api/landed-costs?start_date=2026-03-01&end_date=2026-03-31');
    $ranged->assertOk();
    expect(collect($ranged->json('data'))->pluck('ulid')->all())->toBe([$inRange->ulid]);

    $invalid = getJson('/api/landed-costs?start_date=bukan-tanggal');
    $invalid->assertOk();
    expect($invalid->json('data'))->toHaveCount(2);
});
