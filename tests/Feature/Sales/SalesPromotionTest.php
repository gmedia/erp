<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SalesPromotion;
use App\Models\SalesPromotionCoupon;
use App\Models\SalesPromotionRedemption;
use App\Models\SalesPromotionTarget;
use App\Models\User;
use App\Services\Sales\SalesPromotionCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('sales-promotions');

const SP_PERMISSIONS = [
    'sales_promotion',
    'sales_promotion.create',
    'sales_promotion.edit',
    'sales_promotion.delete',
    'sales_promotion.redeem',
];

beforeEach(function (): void {
    Carbon::setTestNow('2027-01-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function spCompany(): Company
{
    return Company::factory()->create(['is_default' => false]);
}

function spBranch(Company $company): Branch
{
    return Branch::factory()->create(['company_id' => $company->id]);
}

/**
 * @param  list<string>  $permissions
 */
function spCompanyUser(Company $company, array $permissions = SP_PERMISSIONS): User
{
    return createCompanyUser($company, $permissions);
}

/**
 * @param  list<string>  $permissions
 */
function spBranchUser(Branch $branch, array $permissions = SP_PERMISSIONS): User
{
    return CreatesBranchScopedUser::make($branch->id, $permissions);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function spPromo(Company $company, array $overrides = []): SalesPromotion
{
    return SalesPromotion::query()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => null,
        'code' => 'PROMO-' . strtoupper(Str::random(6)),
        'name' => 'Promo Akhir Pekan',
        'description' => null,
        'discount_type' => SalesPromotion::DISCOUNT_TYPE_PERCENT,
        'discount_value' => '10.0000',
        'max_discount_amount' => null,
        'min_subtotal' => '0.0000',
        'applies_to' => SalesPromotion::APPLIES_TO_ALL,
        'starts_at' => null,
        'ends_at' => null,
        'max_total_uses' => null,
        'max_uses_per_customer' => null,
        'used_count' => 0,
        'is_stackable' => false,
        'priority' => 0,
        'is_active' => true,
        'requires_coupon' => false,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function spCoupon(SalesPromotion $promotion, array $overrides = []): SalesPromotionCoupon
{
    return SalesPromotionCoupon::query()->create(array_merge([
        'company_id' => $promotion->company_id,
        'sales_promotion_id' => $promotion->id,
        'code' => 'KUPON-' . strtoupper(Str::random(6)),
        'max_uses' => null,
        'used_count' => 0,
        'expires_at' => null,
        'is_active' => true,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function spPayload(array $overrides = []): array
{
    return array_merge([
        'code' => 'PROMO-' . strtoupper(Str::random(6)),
        'name' => 'Promo Musim Baru',
        'description' => 'Diskon untuk pembelian musim baru.',
        'discount_type' => SalesPromotion::DISCOUNT_TYPE_PERCENT,
        'discount_value' => '15',
        'max_discount_amount' => '50000',
        'min_subtotal' => '100000',
        'applies_to' => SalesPromotion::APPLIES_TO_ALL,
        'starts_at' => '2027-01-01',
        'ends_at' => '2027-01-31',
        'max_total_uses' => 100,
        'max_uses_per_customer' => 2,
        'is_stackable' => false,
        'priority' => 5,
        'is_active' => true,
        'requires_coupon' => false,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function spProduct(Company $company, ?Branch $branch = null, array $overrides = []): Product
{
    return Product::factory()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'product_category_id' => ProductCategory::factory()->create()->id,
        'status' => 'active',
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function spCustomer(Company $company, ?Branch $branch = null, array $overrides = []): Customer
{
    return Customer::factory()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
    ], $overrides));
}

test('CRUD promo, target, dan kupon memakai ULID serta filter daftar', function () {
    $company = spCompany();
    $branch = spBranch($company);
    $user = spCompanyUser($company);
    Sanctum::actingAs($user, ['*']);

    $category = ProductCategory::factory()->create(['name' => 'Perlengkapan Rumah']);
    $product = spProduct($company, $branch, [
        'product_category_id' => $category->id,
        'name' => 'Lampu Meja Belajar',
    ]);

    $payload = spPayload([
        'code' => 'PROMO-2027-0001',
        'applies_to' => SalesPromotion::APPLIES_TO_CATEGORY,
        'targets' => [
            ['target_type' => SalesPromotionTarget::TYPE_CATEGORY, 'target_id' => $category->id],
        ],
    ]);

    $created = postJson('/api/sales-promotions', $payload)
        ->assertCreated()
        ->assertJsonPath('data.code', 'PROMO-2027-0001')
        ->assertJsonPath('data.discount_value', '15.0000')
        ->assertJsonPath('data.applies_to', 'category')
        ->assertJsonPath('data.targets.0.target_type', 'category')
        ->assertJsonPath('data.targets.0.target_id', $category->id)
        ->assertJsonPath('data.targets.0.target_name', 'Perlengkapan Rumah');

    $ulid = $created->json('data.ulid');

    expect($ulid)->toBeString()->toHaveLength(26)
        ->and($created->json('data.starts_at'))->toContain('2027-01-01')
        ->and($created->json('data.ends_at'))->toContain('2027-01-31');

    getJson('/api/sales-promotions?search=PROMO-2027-0001')
        ->assertOk()
        ->assertJsonPath('data.0.ulid', $ulid);
    getJson('/api/sales-promotions?is_active=1&discount_type=percent&applies_to=category')
        ->assertOk()
        ->assertJsonPath('data.0.ulid', $ulid);
    getJson('/api/sales-promotions?active_on=2027-01-15')
        ->assertOk()
        ->assertJsonPath('data.0.ulid', $ulid);
    getJson('/api/sales-promotions?active_on=2027-02-01')
        ->assertOk()
        ->assertJsonCount(0, 'data');
    getJson('/api/sales-promotions?is_active=0')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    getJson("/api/sales-promotions/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $ulid)
        ->assertJsonPath('data.id', $created->json('data.id'));

    getJson('/api/sales-promotions/' . Str::ulid())->assertNotFound();
    getJson('/api/sales-promotions/' . $created->json('data.id'))->assertNotFound();

    putJson("/api/sales-promotions/{$ulid}", [
        'name' => 'Promo Musim Baru Diperbarui',
        'discount_type' => 'fixed',
        'discount_value' => '25000',
        'applies_to' => 'product',
        'targets' => [
            ['target_type' => SalesPromotionTarget::TYPE_PRODUCT, 'target_id' => $product->id],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Promo Musim Baru Diperbarui')
        ->assertJsonPath('data.discount_type', 'fixed')
        ->assertJsonPath('data.discount_value', '25000.0000')
        ->assertJsonPath('data.targets.0.target_type', 'product')
        ->assertJsonPath('data.targets.0.target_id', $product->id)
        ->assertJsonPath('data.targets.0.target_name', 'Lampu Meja Belajar');

    expect(SalesPromotionTarget::query()->where('sales_promotion_id', $created->json('data.id'))->count())->toBe(1);

    $coupon = postJson("/api/sales-promotions/{$ulid}/coupons", [
        'code' => 'HEMAT15',
        'max_uses' => 10,
        'expires_at' => '2027-01-20',
    ])
        ->assertCreated()
        ->assertJsonPath('data.code', 'HEMAT15')
        ->assertJsonPath('data.max_uses', 10)
        ->assertJsonPath('data.used_count', 0)
        ->assertJsonPath('data.is_active', true);

    $couponUlid = $coupon->json('data.ulid');
    expect($couponUlid)->toBeString()->toHaveLength(26);

    getJson("/api/sales-promotions/{$ulid}/coupons")
        ->assertOk()
        ->assertJsonPath('data.0.ulid', $couponUlid);

    postJson("/api/sales-promotions/{$ulid}/coupons", ['code' => 'HEMAT15'])
        ->assertUnprocessable();

    patchJson("/api/sales-promotions/{$ulid}/coupons/{$couponUlid}", [
        'is_active' => false,
        'max_uses' => 5,
    ])
        ->assertOk()
        ->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.max_uses', 5);

    getJson("/api/sales-promotions/{$ulid}/redemptions")
        ->assertOk()
        ->assertJsonCount(0, 'data');

    deleteJson("/api/sales-promotions/{$ulid}")->assertNoContent();

    expect(SalesPromotion::withTrashed()->findOrFail($created->json('data.id'))->trashed())->toBeTrue();
    getJson("/api/sales-promotions/{$ulid}")->assertNotFound();
    getJson('/api/sales-promotions')->assertOk()->assertJsonCount(0, 'data');
});

test('kode promo dan kode kupon ganda per perusahaan ditolak validasi', function () {
    $company = spCompany();
    $user = spCompanyUser($company);
    Sanctum::actingAs($user, ['*']);

    $promotion = spPromo($company, ['code' => 'PROMO-GANDA']);

    postJson('/api/sales-promotions', spPayload(['code' => 'PROMO-GANDA']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['code']);

    spCoupon($promotion, ['code' => 'KUPON-GANDA']);

    postJson("/api/sales-promotions/{$promotion->ulid}/coupons", ['code' => 'KUPON-GANDA'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['code']);
});

test('kalkulator BCMath menghitung persen, fixed, batas maksimal, dan pembulatan presisi', function () {
    $company = spCompany();
    $calculator = app(SalesPromotionCalculator::class);

    $percent = spPromo($company, ['discount_type' => 'percent', 'discount_value' => '10.0000']);

    $result = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect($result['subtotal'])->toBe('100000.0000')
        ->and($result['total_discount'])->toBe('10000.0000')
        ->and($result['final_total'])->toBe('90000.0000')
        ->and($result['applied_promotions'][0]['promotion_id'])->toBe($percent->id)
        ->and($result['applied_promotions'][0]['discount_amount'])->toBe('10000.0000');

    $percent->update(['max_discount_amount' => '5000.0000']);

    $capped = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect($capped['total_discount'])->toBe('5000.0000')
        ->and($capped['final_total'])->toBe('95000.0000');

    $percent->update([
        'discount_value' => '7.5000',
        'max_discount_amount' => null,
    ]);

    $precise = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '33333.33',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect($precise['total_discount'])->toBe('2499.9998')
        ->and($precise['final_total'])->toBe('30833.3302');

    $percent->update([
        'discount_type' => 'fixed',
        'discount_value' => '150000.0000',
    ]);

    $fixedCapped = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect($fixedCapped['total_discount'])->toBe('100000.0000')
        ->and($fixedCapped['final_total'])->toBe('0.0000');
});

test('kalkulator menerapkan min_subtotal dan applies_to all, category, product', function () {
    $company = spCompany();
    $branch = spBranch($company);
    $calculator = app(SalesPromotionCalculator::class);

    $categoryA = ProductCategory::factory()->create(['name' => 'Kategori A']);
    $categoryB = ProductCategory::factory()->create(['name' => 'Kategori B']);
    $productA = spProduct($company, $branch, ['product_category_id' => $categoryA->id]);
    $productB = spProduct($company, $branch, ['product_category_id' => $categoryB->id]);

    $promo = spPromo($company, [
        'discount_type' => 'percent',
        'discount_value' => '10.0000',
        'min_subtotal' => '50000.0000',
    ]);

    $belowMinimum = $calculator->evaluate([
        'company_id' => $company->id,
        'items' => [
            ['product_id' => $productA->id, 'quantity' => '1', 'unit_price' => '40000'],
        ],
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect($belowMinimum['total_discount'])->toBe('0.0000')
        ->and($belowMinimum['rejected'][0]['reason'])->toBe('min_subtotal_not_met');

    $promo->update([
        'applies_to' => 'category',
        'min_subtotal' => '0.0000',
    ]);
    SalesPromotionTarget::query()->create([
        'sales_promotion_id' => $promo->id,
        'target_type' => 'category',
        'target_id' => $categoryA->id,
    ]);

    $categoryResult = $calculator->evaluate([
        'company_id' => $company->id,
        'items' => [
            ['product_id' => $productA->id, 'quantity' => '1', 'unit_price' => '60000'],
            ['product_id' => $productB->id, 'quantity' => '1', 'unit_price' => '40000'],
        ],
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect($categoryResult['total_discount'])->toBe('6000.0000')
        ->and($categoryResult['final_total'])->toBe('94000.0000')
        ->and($categoryResult['applied_promotions'][0]['eligible_subtotal'])->toBe('60000.0000');

    $noEligible = $calculator->evaluate([
        'company_id' => $company->id,
        'items' => [
            ['product_id' => $productB->id, 'quantity' => '1', 'unit_price' => '40000'],
        ],
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect($noEligible['total_discount'])->toBe('0.0000')
        ->and($noEligible['rejected'][0]['reason'])->toBe('no_eligible_items');

    $promo->update(['applies_to' => 'product']);
    SalesPromotionTarget::query()->where('sales_promotion_id', $promo->id)->delete();
    SalesPromotionTarget::query()->create([
        'sales_promotion_id' => $promo->id,
        'target_type' => 'product',
        'target_id' => $productB->id,
    ]);

    $productResult = $calculator->evaluate([
        'company_id' => $company->id,
        'items' => [
            ['product_id' => $productA->id, 'quantity' => '1', 'unit_price' => '30000'],
            ['product_id' => $productB->id, 'quantity' => '2', 'unit_price' => '35000'],
        ],
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect($productResult['total_discount'])->toBe('7000.0000')
        ->and($productResult['final_total'])->toBe('93000.0000')
        ->and($productResult['applied_promotions'][0]['eligible_subtotal'])->toBe('70000.0000');
});

test('kalkulator memvalidasi kupon: wajib, tidak aktif, kedaluwarsa, dan batas pemakaian', function () {
    $company = spCompany();
    $calculator = app(SalesPromotionCalculator::class);
    $promotion = spPromo($company, [
        'discount_type' => 'percent',
        'discount_value' => '10.0000',
        'requires_coupon' => true,
    ]);
    $coupon = spCoupon($promotion, ['code' => 'KUPON-HEMAT', 'max_uses' => 1]);

    $withoutCoupon = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);
    expect($withoutCoupon['rejected'][0]['reason'])->toBe('coupon_required');

    $invalidCoupon = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'coupon_code' => 'TIDAK-ADA',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);
    expect($invalidCoupon['rejected'][0]['reason'])->toBe('coupon_invalid');

    $valid = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'coupon_code' => 'kupon-hemat',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);
    expect($valid['total_discount'])->toBe('10000.0000')
        ->and($valid['applied_promotions'][0]['coupon_code'])->toBe('KUPON-HEMAT');

    $coupon->update(['is_active' => false]);
    expect($calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'coupon_code' => 'KUPON-HEMAT',
        'evaluated_at' => '2027-01-15 10:00:00',
    ])['rejected'][0]['reason'])->toBe('coupon_inactive');

    $coupon->update(['is_active' => true, 'expires_at' => '2027-01-14 23:59:59']);
    expect($calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'coupon_code' => 'KUPON-HEMAT',
        'evaluated_at' => '2027-01-15 10:00:00',
    ])['rejected'][0]['reason'])->toBe('coupon_expired');

    $coupon->update(['expires_at' => null, 'used_count' => 1]);
    expect($calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'coupon_code' => 'KUPON-HEMAT',
        'evaluated_at' => '2027-01-15 10:00:00',
    ])['rejected'][0]['reason'])->toBe('coupon_usage_limit_reached');
});

test('penumpukan memilih non-stackable terbaik atau kombinasi stackable dengan total tertinggi', function () {
    $company = spCompany();
    $calculator = app(SalesPromotionCalculator::class);

    $lowPriority = spPromo($company, [
        'code' => 'PROMO-PRIORITAS-RENDAH',
        'discount_type' => 'fixed',
        'discount_value' => '9000.0000',
        'is_stackable' => false,
        'priority' => 1,
    ]);
    $highPriority = spPromo($company, [
        'code' => 'PROMO-PRIORITAS-TINGGI',
        'discount_type' => 'fixed',
        'discount_value' => '3000.0000',
        'is_stackable' => false,
        'priority' => 10,
    ]);
    $samePriorityLower = spPromo($company, [
        'code' => 'PROMO-NILAI-KECIL',
        'discount_type' => 'fixed',
        'discount_value' => '4000.0000',
        'is_stackable' => false,
        'priority' => 5,
    ]);
    $samePriorityHigher = spPromo($company, [
        'code' => 'PROMO-NILAI-BESAR',
        'discount_type' => 'fixed',
        'discount_value' => '8000.0000',
        'is_stackable' => false,
        'priority' => 5,
    ]);

    $result = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect($result['applied_promotions'])->toHaveCount(1)
        ->and($result['applied_promotions'][0]['promotion_id'])->toBe($highPriority->id)
        ->and($result['total_discount'])->toBe('3000.0000');

    $reasons = collect($result['rejected'])->pluck('reason', 'promotion_id');
    expect($reasons[$lowPriority->id])->toBe('not_selected')
        ->and($reasons[$samePriorityLower->id])->toBe('not_selected')
        ->and($reasons[$samePriorityHigher->id])->toBe('not_selected');

    $highPriority->update(['is_active' => false]);

    $priorityTie = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect($priorityTie['applied_promotions'][0]['promotion_id'])->toBe($samePriorityHigher->id)
        ->and($priorityTie['total_discount'])->toBe('8000.0000');

    $samePriorityLower->update(['is_active' => false]);
    $samePriorityHigher->update(['is_active' => false]);
    $lowPriority->update(['is_active' => false]);

    $stackOne = spPromo($company, [
        'code' => 'PROMO-STACK-PERSEN',
        'discount_type' => 'percent',
        'discount_value' => '10.0000',
        'is_stackable' => true,
        'priority' => 5,
    ]);
    $stackTwo = spPromo($company, [
        'code' => 'PROMO-STACK-FIXED',
        'discount_type' => 'fixed',
        'discount_value' => '5000.0000',
        'is_stackable' => true,
        'priority' => 1,
    ]);

    $stacked = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect(array_column($stacked['applied_promotions'], 'promotion_id'))->toBe([$stackOne->id, $stackTwo->id])
        ->and($stacked['total_discount'])->toBe('15000.0000')
        ->and($stacked['final_total'])->toBe('85000.0000');

    $singleBetter = spPromo($company, [
        'code' => 'PROMO-TUNGGAL-BESAR',
        'discount_type' => 'fixed',
        'discount_value' => '20000.0000',
        'is_stackable' => false,
        'priority' => 20,
    ]);

    $singleWins = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect(array_column($singleWins['applied_promotions'], 'promotion_id'))->toBe([$singleBetter->id])
        ->and($singleWins['total_discount'])->toBe('20000.0000');

    $singleBetter->update(['is_active' => false]);
    $stackOne->update(['discount_value' => '5.0000']);

    $tie = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect($tie['total_discount'])->toBe('10000.0000')
        ->and($tie['applied_promotions'])->toHaveCount(2);

    $singleTie = spPromo($company, [
        'code' => 'PROMO-TUNGGAL-SERI',
        'discount_type' => 'fixed',
        'discount_value' => '10000.0000',
        'is_stackable' => false,
        'priority' => 30,
    ]);

    $tieResult = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '100000',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect(array_column($tieResult['applied_promotions'], 'promotion_id'))->toBe([$singleTie->id])
        ->and($tieResult['total_discount'])->toBe('10000.0000');
});

test('penumpukan stackable membatasi diskon pada sisa subtotal', function () {
    $company = spCompany();
    $calculator = app(SalesPromotionCalculator::class);

    $first = spPromo($company, [
        'code' => 'STACK-1',
        'discount_type' => 'fixed',
        'discount_value' => '8000.0000',
        'is_stackable' => true,
        'priority' => 10,
    ]);
    $second = spPromo($company, [
        'code' => 'STACK-2',
        'discount_type' => 'fixed',
        'discount_value' => '5000.0000',
        'is_stackable' => true,
        'priority' => 5,
    ]);

    $result = $calculator->evaluate([
        'company_id' => $company->id,
        'subtotal' => '10000',
        'evaluated_at' => '2027-01-15 10:00:00',
    ]);

    expect(array_column($result['applied_promotions'], 'promotion_id'))->toBe([$first->id, $second->id])
        ->and($result['applied_promotions'][1]['discount_amount'])->toBe('2000.0000')
        ->and($result['total_discount'])->toBe('10000.0000')
        ->and($result['final_total'])->toBe('0.0000');
});

test('redemption atomik memperbarui used_count dan mencatat riwayat', function () {
    $company = spCompany();
    $branch = spBranch($company);
    $user = spCompanyUser($company);
    $customer = spCustomer($company, $branch);
    Sanctum::actingAs($user, ['*']);

    $promotion = spPromo($company, [
        'code' => 'PROMO-REDEEM',
        'discount_type' => 'percent',
        'discount_value' => '10.0000',
        'requires_coupon' => true,
        'max_total_uses' => 5,
        'max_uses_per_customer' => 2,
    ]);
    $coupon = spCoupon($promotion, ['code' => 'KUPON-REDEEM', 'max_uses' => 3]);

    $response = postJson("/api/sales-promotions/{$promotion->ulid}/redeem", [
        'coupon_code' => 'KUPON-REDEEM',
        'customer_id' => $customer->id,
        'subtotal' => '100000',
        'reference_type' => 'sales_order',
        'reference_code' => 'SO-2027-0001',
        'reference_id' => 987,
    ])
        ->assertCreated()
        ->assertJsonPath('data.discount_amount', '10000.0000')
        ->assertJsonPath('data.customer_id', $customer->id)
        ->assertJsonPath('data.reference_type', 'sales_order')
        ->assertJsonPath('data.reference_code', 'SO-2027-0001')
        ->assertJsonPath('data.reference_id', 987)
        ->assertJsonPath('data.coupon.code', 'KUPON-REDEEM')
        ->assertJsonPath('data.customer.name', $customer->name);

    $redemptionId = $response->json('data.id');

    expect($promotion->refresh()->used_count)->toBe(1)
        ->and($coupon->refresh()->used_count)->toBe(1)
        ->and(SalesPromotionRedemption::query()->findOrFail($redemptionId)->redeemed_by)->toBe($user->id);

    getJson("/api/sales-promotions/{$promotion->ulid}/redemptions")
        ->assertOk()
        ->assertJsonPath('data.0.id', $redemptionId)
        ->assertJsonPath('data.0.coupon.code', 'KUPON-REDEEM')
        ->assertJsonPath('data.0.redeemer.id', $user->id)
        ->assertJsonPath('meta.total', 1);
});

test('redemption menolak batas total, batas pelanggan, kupon, dan status promo tanpa menaikkan used_count', function () {
    $company = spCompany();
    $branch = spBranch($company);
    $user = spCompanyUser($company);
    $customerA = spCustomer($company, $branch);
    $customerB = spCustomer($company, $branch);
    Sanctum::actingAs($user, ['*']);

    $promotion = spPromo($company, [
        'code' => 'PROMO-BATAS',
        'discount_type' => 'fixed',
        'discount_value' => '5000.0000',
        'max_total_uses' => 1,
        'max_uses_per_customer' => 1,
        'requires_coupon' => true,
    ]);
    $coupon = spCoupon($promotion, ['code' => 'KUPON-BATAS', 'max_uses' => 1]);

    postJson("/api/sales-promotions/{$promotion->ulid}/redeem", [
        'coupon_code' => 'KUPON-BATAS',
        'customer_id' => $customerA->id,
        'subtotal' => '100000',
    ])->assertCreated();

    postJson("/api/sales-promotions/{$promotion->ulid}/redeem", [
        'coupon_code' => 'KUPON-BATAS',
        'customer_id' => $customerB->id,
        'subtotal' => '100000',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'sales_promotion.usage_limit_reached');

    expect($promotion->refresh()->used_count)->toBe(1)
        ->and($coupon->refresh()->used_count)->toBe(1)
        ->and(SalesPromotionRedemption::query()->count())->toBe(1);

    $customerLimited = spPromo($company, [
        'code' => 'PROMO-PELANGGAN',
        'discount_type' => 'fixed',
        'discount_value' => '5000.0000',
        'max_uses_per_customer' => 1,
    ]);

    postJson("/api/sales-promotions/{$customerLimited->ulid}/redeem", [
        'customer_id' => $customerA->id,
        'subtotal' => '100000',
    ])->assertCreated();

    postJson("/api/sales-promotions/{$customerLimited->ulid}/redeem", [
        'customer_id' => $customerA->id,
        'subtotal' => '100000',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'sales_promotion.customer_limit_reached');

    postJson("/api/sales-promotions/{$customerLimited->ulid}/redeem", [
        'subtotal' => '100000',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'sales_promotion.customer_required');

    $couponLimited = spPromo($company, [
        'code' => 'PROMO-KUPON-BATAS',
        'discount_type' => 'fixed',
        'discount_value' => '5000.0000',
        'requires_coupon' => true,
    ]);
    $limitedCoupon = spCoupon($couponLimited, ['code' => 'KUPON-SEKALI', 'max_uses' => 1]);

    postJson("/api/sales-promotions/{$couponLimited->ulid}/redeem", [
        'coupon_code' => 'KUPON-SEKALI',
        'subtotal' => '100000',
    ])->assertCreated();

    postJson("/api/sales-promotions/{$couponLimited->ulid}/redeem", [
        'coupon_code' => 'KUPON-SEKALI',
        'subtotal' => '100000',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'sales_promotion.coupon_usage_limit_reached');

    expect($limitedCoupon->refresh()->used_count)->toBe(1);

    postJson("/api/sales-promotions/{$couponLimited->ulid}/redeem", [
        'subtotal' => '100000',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'sales_promotion.coupon_required');

    postJson("/api/sales-promotions/{$couponLimited->ulid}/redeem", [
        'coupon_code' => 'KUPON-SALAH',
        'subtotal' => '100000',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'sales_promotion.coupon_invalid');

    $inactive = spPromo($company, ['code' => 'PROMO-NONAKTIF', 'is_active' => false]);
    postJson("/api/sales-promotions/{$inactive->ulid}/redeem", ['subtotal' => '100000'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'sales_promotion.inactive');

    $upcoming = spPromo($company, [
        'code' => 'PROMO-AKAN-DATANG',
        'starts_at' => '2027-02-01 00:00:00',
    ]);
    postJson("/api/sales-promotions/{$upcoming->ulid}/redeem", ['subtotal' => '100000'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'sales_promotion.not_started');

    $expired = spPromo($company, [
        'code' => 'PROMO-KEDALUWARSA',
        'ends_at' => '2027-01-10 23:59:59',
    ]);
    postJson("/api/sales-promotions/{$expired->ulid}/redeem", ['subtotal' => '100000'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'sales_promotion.expired');

    $minimum = spPromo($company, [
        'code' => 'PROMO-MINIMUM',
        'min_subtotal' => '500000.0000',
    ]);
    postJson("/api/sales-promotions/{$minimum->ulid}/redeem", ['subtotal' => '100000'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'sales_promotion.min_subtotal_not_met');
});

test('endpoint evaluate mensimulasikan diskon dan menolak kupon tidak valid', function () {
    $company = spCompany();
    $user = spCompanyUser($company);
    Sanctum::actingAs($user, ['*']);

    $promotion = spPromo($company, [
        'code' => 'PROMO-EVALUASI',
        'discount_type' => 'percent',
        'discount_value' => '10.0000',
        'requires_coupon' => true,
    ]);
    spCoupon($promotion, ['code' => 'KUPON-EVALUASI']);

    postJson('/api/sales-promotions/evaluate', [
        'subtotal' => '100000',
        'coupon_code' => 'KUPON-EVALUASI',
    ])
        ->assertOk()
        ->assertJsonPath('data.total_discount', '10000.0000')
        ->assertJsonPath('data.final_total', '90000.0000')
        ->assertJsonPath('data.applied_promotions.0.promotion_code', 'PROMO-EVALUASI');

    postJson('/api/sales-promotions/evaluate', [
        'subtotal' => '100000',
        'coupon_code' => 'KUPON-SALAH',
    ])
        ->assertOk()
        ->assertJsonPath('data.total_discount', '0.0000')
        ->assertJsonPath('data.rejected.0.reason', 'coupon_invalid');
});

test('isolasi perusahaan dan cabang serta anti-oracle 403 sebelum validasi', function () {
    $companyA = spCompany();
    $branchA1 = spBranch($companyA);
    $branchA2 = spBranch($companyA);
    $companyB = spCompany();
    $branchB = spBranch($companyB);

    $userA = spCompanyUser($companyA);
    $userA1 = spBranchUser($branchA1);
    $userB = spCompanyUser($companyB);

    $promoA1 = spPromo($companyA, ['branch_id' => $branchA1->id, 'code' => 'PROMO-A1']);
    $promoA2 = spPromo($companyA, ['branch_id' => $branchA2->id, 'code' => 'PROMO-A2']);
    $promoAAll = spPromo($companyA, ['branch_id' => null, 'code' => 'PROMO-A-ALL']);
    $promoB = spPromo($companyB, ['branch_id' => $branchB->id, 'code' => 'PROMO-B']);

    $foreignCustomer = spCustomer($companyB, $branchB);
    $foreignProduct = spProduct($companyB, $branchB);
    $foreignOnlyCategory = ProductCategory::factory()->create(['name' => 'Kategori Khusus B']);
    $foreignProduct->update(['product_category_id' => $foreignOnlyCategory->id]);
    $foreignCategoryId = $foreignOnlyCategory->id;

    Sanctum::actingAs($userA1, ['*']);

    $list = getJson('/api/sales-promotions')->assertOk();
    expect(array_column($list->json('data'), 'code'))
        ->toEqualCanonicalizing(['PROMO-A1', 'PROMO-A-ALL']);

    getJson("/api/sales-promotions/{$promoA2->ulid}")->assertNotFound();
    putJson("/api/sales-promotions/{$promoA2->ulid}", ['name' => 'Diubah'])->assertNotFound();
    deleteJson("/api/sales-promotions/{$promoA2->ulid}")->assertNotFound();
    getJson("/api/sales-promotions/{$promoA2->ulid}/coupons")->assertNotFound();
    getJson("/api/sales-promotions/{$promoA2->ulid}/redemptions")->assertNotFound();

    getJson("/api/sales-promotions/{$promoAAll->ulid}")->assertOk();

    $forcedBranch = postJson('/api/sales-promotions', spPayload([
        'code' => 'PROMO-CABANG-A1',
        'branch_id' => $branchA2->id,
    ]))
        ->assertCreated()
        ->assertJsonPath('data.branch_id', $branchA1->id);

    postJson('/api/sales-promotions', [
        'branch_id' => $branchB->id,
    ])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    putJson("/api/sales-promotions/{$forcedBranch->json('data.ulid')}", [
        'branch_id' => $branchB->id,
    ])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/sales-promotions/evaluate', [
        'customer_id' => $foreignCustomer->id,
    ])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/sales-promotions/evaluate', [
        'items' => [
            ['product_id' => $foreignProduct->id],
        ],
    ])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/sales-promotions/evaluate', [
        'items' => [
            ['product_category_id' => $foreignCategoryId],
        ],
    ])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/sales-promotions', spPayload([
        'code' => 'PROMO-TARGET-ASING',
        'applies_to' => 'product',
        'targets' => [
            ['target_type' => 'product', 'target_id' => $foreignProduct->id],
        ],
    ]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/sales-promotions', spPayload([
        'code' => 'PROMO-KATEGORI-ASING',
        'applies_to' => 'category',
        'targets' => [
            ['target_type' => 'category', 'target_id' => $foreignCategoryId],
        ],
    ]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson("/api/sales-promotions/{$promoA1->ulid}/redeem", [
        'customer_id' => $foreignCustomer->id,
        'subtotal' => '100000',
    ])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson("/api/sales-promotions/{$promoA1->ulid}/redeem", [
        'items' => [
            ['product_id' => $foreignProduct->id],
        ],
    ])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    Sanctum::actingAs($userA, ['*']);

    getJson("/api/sales-promotions/{$promoB->ulid}")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    getJson("/api/sales-promotions/{$promoB->ulid}/coupons")->assertForbidden();
    getJson("/api/sales-promotions/{$promoB->ulid}/redemptions")->assertForbidden();

    $listA = getJson('/api/sales-promotions')->assertOk();
    expect(array_column($listA->json('data'), 'code'))
        ->not->toContain('PROMO-B');

    Sanctum::actingAs($userB, ['*']);

    $listB = getJson('/api/sales-promotions')->assertOk();
    expect(array_column($listB->json('data'), 'code'))->toBe(['PROMO-B']);
    getJson("/api/sales-promotions/{$promoA1->ulid}")->assertForbidden();
});

test('pengguna tanpa izin dan tanpa izin aksi ditolak 403', function () {
    $company = spCompany();
    $promotion = spPromo($company, ['code' => 'PROMO-IZIN']);
    $coupon = spCoupon($promotion, ['code' => 'KUPON-IZIN']);

    Sanctum::actingAs(spCompanyUser($company, []), ['*']);

    getJson('/api/sales-promotions')->assertForbidden();
    postJson('/api/sales-promotions', spPayload())->assertForbidden();

    Sanctum::actingAs(spCompanyUser($company, ['sales_promotion']), ['*']);

    getJson('/api/sales-promotions')->assertOk();
    getJson("/api/sales-promotions/{$promotion->ulid}")->assertOk();
    getJson("/api/sales-promotions/{$promotion->ulid}/coupons")->assertOk();
    postJson('/api/sales-promotions', spPayload())->assertForbidden();
    postJson('/api/sales-promotions/evaluate', ['subtotal' => '100000'])->assertForbidden();
    putJson("/api/sales-promotions/{$promotion->ulid}", ['name' => 'Dilarang'])->assertForbidden();
    deleteJson("/api/sales-promotions/{$promotion->ulid}")->assertForbidden();
    postJson("/api/sales-promotions/{$promotion->ulid}/coupons", ['code' => 'KUPON-BARU'])->assertForbidden();
    patchJson("/api/sales-promotions/{$promotion->ulid}/coupons/{$coupon->ulid}", ['is_active' => false])->assertForbidden();
    postJson("/api/sales-promotions/{$promotion->ulid}/redeem", ['subtotal' => '100000'])->assertForbidden();
});

test('validasi input promo menolak persen di atas 100, jendela terbalik, dan target tidak sesuai', function () {
    $company = spCompany();
    $user = spCompanyUser($company);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/sales-promotions', spPayload([
        'discount_type' => 'percent',
        'discount_value' => '150',
    ]))->assertUnprocessable()->assertJsonValidationErrors(['discount_value']);

    postJson('/api/sales-promotions', spPayload([
        'starts_at' => '2027-01-20',
        'ends_at' => '2027-01-10',
    ]))->assertUnprocessable()->assertJsonValidationErrors(['ends_at']);

    postJson('/api/sales-promotions', spPayload([
        'applies_to' => 'category',
        'targets' => [],
    ]))->assertUnprocessable()->assertJsonValidationErrors(['targets']);
});

test('promosi global menolak riwayat redemption untuk pengguna terbatas cabang', function () {
    $company = spCompany();
    $branchA1 = spBranch($company);
    $branchA2 = spBranch($company);
    $branchUser = spBranchUser($branchA1);
    $allBranchUser = CreatesBranchScopedUser::make($branchA1->id, SP_PERMISSIONS, ['view_all_branches']);
    $customerA1 = spCustomer($company, $branchA1);
    $customerA2 = spCustomer($company, $branchA2);

    $globalPromo = spPromo($company, ['branch_id' => null, 'code' => 'PROMO-GLOBAL']);
    $branchPromo = spPromo($company, ['branch_id' => $branchA1->id, 'code' => 'PROMO-CABANG-A1']);

    Sanctum::actingAs(spCompanyUser($company), ['*']);
    postJson("/api/sales-promotions/{$globalPromo->ulid}/redeem", [
        'customer_id' => $customerA2->id,
        'subtotal' => '100000',
    ])->assertCreated();
    postJson("/api/sales-promotions/{$branchPromo->ulid}/redeem", [
        'customer_id' => $customerA1->id,
        'subtotal' => '100000',
    ])->assertCreated();

    Sanctum::actingAs($branchUser, ['*']);
    getJson("/api/sales-promotions/{$globalPromo->ulid}/redemptions")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    getJson("/api/sales-promotions/{$branchPromo->ulid}/redemptions")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    Sanctum::actingAs($allBranchUser, ['*']);
    getJson("/api/sales-promotions/{$globalPromo->ulid}/redemptions")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.customer.name', $customerA2->name);
});

test('promosi menolak rujukan pelanggan dan produk cabang lain untuk pengguna terbatas cabang', function () {
    $company = spCompany();
    $branchA1 = spBranch($company);
    $branchA2 = spBranch($company);
    $branchUser = spBranchUser($branchA1);
    $promo = spPromo($company, ['branch_id' => $branchA1->id, 'code' => 'PROMO-BRANCH-A1']);

    $customerA1 = spCustomer($company, $branchA1);
    $customerA2 = spCustomer($company, $branchA2);
    $productA1 = spProduct($company, $branchA1);
    $productA2 = spProduct($company, $branchA2);
    $globalProduct = spProduct($company, null);

    Sanctum::actingAs($branchUser, ['*']);

    postJson('/api/sales-promotions/evaluate', [
        'customer_id' => $customerA2->id,
        'subtotal' => '100000',
    ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/sales-promotions/evaluate', [
        'items' => [['product_id' => $productA2->id, 'subtotal' => '100000']],
    ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson("/api/sales-promotions/{$promo->ulid}/redeem", [
        'customer_id' => $customerA2->id,
        'subtotal' => '100000',
    ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson("/api/sales-promotions/{$promo->ulid}/redeem", [
        'items' => [['product_id' => $productA2->id, 'subtotal' => '100000']],
    ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/sales-promotions', spPayload([
        'code' => 'PROMO-TARGET-BRANCH-LAIN',
        'applies_to' => 'product',
        'targets' => [['target_type' => 'product', 'target_id' => $productA2->id]],
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/sales-promotions/evaluate', [
        'customer_id' => $customerA1->id,
        'items' => [['product_id' => $globalProduct->id, 'subtotal' => '100000']],
    ])->assertOk();

    postJson('/api/sales-promotions', spPayload([
        'code' => 'PROMO-TARGET-BRANCH-SENDIRI',
        'applies_to' => 'product',
        'targets' => [['target_type' => 'product', 'target_id' => $productA1->id]],
    ]))->assertCreated();
});

test('evaluate memuat hitungan redemption per pelanggan dengan jumlah query terbatas', function () {
    $company = spCompany();
    $branch = spBranch($company);
    $customer = spCustomer($company, $branch);
    $calculator = app(SalesPromotionCalculator::class);

    $promotions = collect(range(1, 5))->map(fn (int $number): SalesPromotion => spPromo($company, [
        'code' => 'PROMO-BATAS-' . $number,
        'discount_type' => 'fixed',
        'discount_value' => '5000.0000',
        'max_uses_per_customer' => 1,
        'priority' => 10 - $number,
    ]));

    SalesPromotionRedemption::query()->create([
        'company_id' => $company->id,
        'sales_promotion_id' => $promotions[0]->id,
        'customer_id' => $customer->id,
        'reference_type' => 'manual',
        'discount_amount' => '5000.0000',
        'redeemed_at' => '2027-01-10 10:00:00',
    ]);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $result = $calculator->evaluate([
            'company_id' => $company->id,
            'customer_id' => $customer->id,
            'subtotal' => '100000',
            'evaluated_at' => '2027-01-15 10:00:00',
        ]);
        $queryCount = count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
    }

    $reasons = collect($result['rejected'])->pluck('reason', 'promotion_id');

    expect($reasons[$promotions[0]->id])->toBe('max_uses_per_customer_reached')
        ->and($result['applied_promotions'][0]['promotion_id'])->toBe($promotions[1]->id)
        ->and($queryCount)->toBeLessThanOrEqual(4);
});

test('validasi banyak produk dan kategori memakai jumlah query terbatas', function () {
    $company = spCompany();
    $branch = spBranch($company);
    Sanctum::actingAs(spBranchUser($branch), ['*']);

    $categories = ProductCategory::factory()->count(3)->create();
    $products = collect();

    foreach ($categories as $category) {
        $products->push(spProduct($company, $branch, ['product_category_id' => $category->id]));
        $products->push(spProduct($company, $branch, ['product_category_id' => $category->id]));
    }

    $productQueries = static function (callable $callback): int {
        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            $callback();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        return collect($queries)
            ->filter(fn (array $query): bool => str_contains($query['query'], 'products')
                || str_contains($query['query'], 'product_categories'))
            ->count();
    };

    $targetPayload = spPayload([
        'code' => 'PROMO-BANYAK-TARGET',
        'applies_to' => SalesPromotion::APPLIES_TO_ALL,
        'targets' => [
            ...$products->map(fn (Product $product): array => [
                'target_type' => SalesPromotionTarget::TYPE_PRODUCT,
                'target_id' => $product->id,
            ])->all(),
            ...$categories->map(fn (ProductCategory $category): array => [
                'target_type' => SalesPromotionTarget::TYPE_CATEGORY,
                'target_id' => $category->id,
            ])->all(),
        ],
    ]);

    expect($productQueries(fn () => postJson('/api/sales-promotions', $targetPayload)->assertCreated()))
        ->toBeLessThanOrEqual(10);

    $itemPayload = [
        'items' => $products->map(fn (Product $product): array => [
            'product_id' => $product->id,
            'product_category_id' => $product->product_category_id,
            'quantity' => '1',
            'unit_price' => '10000',
        ])->all(),
    ];

    expect($productQueries(fn () => postJson('/api/sales-promotions/evaluate', $itemPayload)->assertOk()))
        ->toBeLessThanOrEqual(10);
});
