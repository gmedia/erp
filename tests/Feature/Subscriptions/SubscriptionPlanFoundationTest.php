<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerSubscription;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\ReportConfiguration;
use App\Models\ReportSection;
use App\Models\Setting;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ReportConfigurationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('subscriptions');

/*
 * Fondasi langganan (T4A-PR1, #1075): izin, COA 41200/21310, skema V2 aditif, CRUD paket, preview harga.
 * Setiap test membangun datanya sendiri.
 */

function subscriptionPlanActor(array $extra = []): void
{
    $user = createTestUserWithPermissions(['subscription_plan', ...$extra]);
    Sanctum::actingAs($user);
}

function subscriptionPlanPayload(array $overrides = []): array
{
    return [
        'product_id' => Product::factory()->subscription()->create()->id,
        'name' => 'Paket Bulanan Standar',
        'code' => 'PLN-STD-M',
        'billing_interval' => 'monthly',
        'price' => '150000.00',
        'setup_fee' => '25000.00',
        'trial_days' => 7,
        ...$overrides,
    ];
}

function subscriptionBranchActor(Branch $branch): void
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'department_id' => null,
        'position_id' => null,
    ]);
    $employee->permissions()->sync([
        Permission::firstOrCreate(['name' => 'subscription_plan'], ['display_name' => 'Subscription Plan'])->id,
    ]);
    Sanctum::actingAs($user);
}

function subscriptionMigration(string $file): object
{
    return require database_path("migrations/{$file}");
}

// ---------------------------------------------------------------------------------------------
// CRUD via ULID + permission
// ---------------------------------------------------------------------------------------------

it('menjalankan CRUD lengkap paket langganan lewat ULID', function () {
    subscriptionPlanActor(['subscription_plan.create', 'subscription_plan.edit', 'subscription_plan.delete']);
    $payload = subscriptionPlanPayload();

    $created = postJson('/api/subscription-plans', $payload)->assertCreated()
        ->assertJsonPath('data.code', 'PLN-STD-M')
        ->assertJsonPath('data.price', '150000.00')
        ->assertJsonPath('data.billing_interval_count', 1)
        ->assertJsonPath('data.is_proratable', true)
        ->assertJsonPath('data.is_active', true);

    $ulid = $created->json('data.ulid');
    expect($ulid)->toHaveLength(26)
        ->and($created->json('data.company_id'))->toBe(Company::query()->orderBy('id')->value('id'));

    getJson("/api/subscription-plans/{$ulid}")->assertOk()->assertJsonPath('data.name', 'Paket Bulanan Standar');

    putJson("/api/subscription-plans/{$ulid}", ['name' => 'Paket Bulanan Plus', 'price' => '175000.50', 'is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.name', 'Paket Bulanan Plus')
        ->assertJsonPath('data.price', '175000.50')
        ->assertJsonPath('data.code', 'PLN-STD-M')
        ->assertJsonPath('data.is_active', false);

    deleteJson("/api/subscription-plans/{$ulid}")->assertNoContent();
    expect(SubscriptionPlan::query()->where('ulid', $ulid)->exists())->toBeFalse();
});

it('menolak akses tanpa izin dengan 403', function () {
    $plan = SubscriptionPlan::factory()->create();
    $ulid = $plan->ulid;

    Sanctum::actingAs(createTestUserWithPermissions([]));
    getJson('/api/subscription-plans')->assertForbidden();

    subscriptionPlanActor();
    getJson('/api/subscription-plans')->assertOk();
    postJson('/api/subscription-plans', subscriptionPlanPayload())->assertForbidden();
    putJson("/api/subscription-plans/{$ulid}", ['name' => 'X'])->assertForbidden();
    deleteJson("/api/subscription-plans/{$ulid}")->assertForbidden();
});

it('mengisi ulid otomatis dan memakainya sebagai route key', function () {
    $plan = SubscriptionPlan::factory()->create();

    expect($plan->ulid)->toHaveLength(26)
        ->and($plan->getRouteKeyName())->toBe('ulid')
        ->and(CustomerSubscription::factory()->create()->ulid)->toHaveLength(26)
        ->and(SubscriptionBillingRecord::factory()->create()->ulid)->toHaveLength(26);
});

it('mendaftar paket dengan paginasi, pencarian, dan filter', function () {
    subscriptionPlanActor();
    SubscriptionPlan::factory()->create(['name' => 'Alpha Bulanan', 'billing_interval' => 'monthly', 'is_active' => true]);
    SubscriptionPlan::factory()->create(['name' => 'Beta Tahunan', 'billing_interval' => 'annual', 'is_active' => false]);
    SubscriptionPlan::factory()->create(['name' => 'Gamma Tahunan', 'billing_interval' => 'annual', 'is_active' => true]);

    getJson('/api/subscription-plans?per_page=2')->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3);
    getJson('/api/subscription-plans?search=Alpha')->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/subscription-plans?billing_cycle=annual')->assertOk()->assertJsonCount(2, 'data');
    getJson('/api/subscription-plans?is_active=0')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Beta Tahunan');
    getJson('/api/subscription-plans?is_active=1&billing_cycle=annual')->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/subscription-plans?is_active=true&billing_cycle=annual')->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/subscription-plans?is_active=false')->assertOk();
    getJson('/api/subscription-plans?is_active=maybe')->assertUnprocessable();
    getJson('/api/subscription-plans?billing_cycle=hourly')->assertUnprocessable();
    getJson('/api/subscription-plans?search[]=x')->assertUnprocessable();
});

it('menolak penghapusan paket yang masih dipakai langganan pelanggan dengan 422', function () {
    subscriptionPlanActor(['subscription_plan.delete']);
    $plan = SubscriptionPlan::factory()->create();
    CustomerSubscription::factory()->create(['subscription_plan_id' => $plan->id]);

    deleteJson("/api/subscription-plans/{$plan->ulid}")
        ->assertUnprocessable()
        ->assertJsonPath('errors.subscription_plan.0', __('subscription_plan.in_use'));

    expect(SubscriptionPlan::query()->whereKey($plan->id)->exists())->toBeTrue();
});

it('memfilter is_active dengan literal true/false pada query string', function () {
    subscriptionPlanActor();
    SubscriptionPlan::factory()->create(['name' => 'Paket Aktif', 'is_active' => true]);
    SubscriptionPlan::factory()->create(['name' => 'Paket Nonaktif', 'is_active' => false]);

    getJson('/api/subscription-plans?is_active=true')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Paket Aktif');
    getJson('/api/subscription-plans?is_active=false')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Paket Nonaktif');
});

it('menghapus paket dalam transaksi dan mengubah race FK 1451 menjadi 422', function () {
    subscriptionPlanActor(['subscription_plan.delete']);
    $plan = SubscriptionPlan::factory()->create();
    $armed = true;

    // Simulasi race: langganan dibuat setelah cek in-use tetapi sebelum DELETE dieksekusi.
    SubscriptionPlan::deleting(function (SubscriptionPlan $deleting) use (&$armed): void {
        if ($armed) {
            $armed = false;
            CustomerSubscription::factory()->create(['subscription_plan_id' => $deleting->id]);
        }
    });

    try {
        deleteJson("/api/subscription-plans/{$plan->ulid}")
            ->assertUnprocessable()
            ->assertJsonPath('errors.subscription_plan.0', __('subscription_plan.in_use'));
    } finally {
        $armed = false;
    }

    expect(SubscriptionPlan::query()->whereKey($plan->id)->exists())->toBeTrue();
});

it('mengubah race kode duplikat saat store menjadi 422 bukan 500', function () {
    subscriptionPlanActor(['subscription_plan.create']);
    $armed = true;
    $companyId = Company::query()->orderBy('id')->value('id') ?? Company::factory()->create()->id;

    // Simulasi race: baris dengan kode sama masuk setelah validasi lolos, sebelum INSERT.
    SubscriptionPlan::creating(function (SubscriptionPlan $creating) use (&$armed, $companyId): void {
        if ($armed) {
            $armed = false;
            SubscriptionPlan::factory()->create(['code' => $creating->code, 'company_id' => $companyId]);
        }
    });

    try {
        postJson('/api/subscription-plans', subscriptionPlanPayload(['code' => 'PLN-RACE']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
    } finally {
        $armed = false;
    }

    expect(SubscriptionPlan::query()->where('code', 'PLN-RACE')->count())->toBe(1);
});

it('mengubah race kode duplikat saat update menjadi 422 bukan 500', function () {
    subscriptionPlanActor(['subscription_plan.edit']);
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $plan = SubscriptionPlan::factory()->create(['code' => 'PLN-OLD', 'company_id' => $company->id]);
    $armed = true;

    SubscriptionPlan::updating(function (SubscriptionPlan $updating) use (&$armed): void {
        if ($armed) {
            $armed = false;
            SubscriptionPlan::factory()->create(['code' => 'PLN-NEW', 'company_id' => $updating->company_id]);
        }
    });

    try {
        putJson("/api/subscription-plans/{$plan->ulid}", ['code' => 'PLN-NEW'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
    } finally {
        $armed = false;
    }

    expect($plan->refresh()->code)->toBe('PLN-OLD');
});

// ---------------------------------------------------------------------------------------------
// Validasi ketat
// ---------------------------------------------------------------------------------------------

it('menolak notasi ilmiah, overflow desimal, dan tipe array/bool dengan 422 bukan 500', function (string $field, mixed $value) {
    subscriptionPlanActor(['subscription_plan.create']);

    postJson('/api/subscription-plans', subscriptionPlanPayload([$field => $value]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'price ilmiah' => ['price', '1e4'],
    'price overflow bulat' => ['price', '12345678901234'],
    'price 3 desimal' => ['price', '10.123'],
    'price negatif' => ['price', '-1'],
    'price array' => ['price', ['1']],
    'setup_fee ilmiah' => ['setup_fee', '1E3'],
    'product array' => ['product_id', [1]],
    'product nested' => ['product_id', [[1]]],
    'product bool' => ['product_id', true],
    'name array' => ['name', ['x']],
    'code array' => ['code', ['PLN']],
    'code spasi' => ['code', 'PLN 1'],
    'interval tak dikenal' => ['billing_interval', 'hourly'],
    'interval array' => ['billing_interval', ['monthly']],
    'interval_count nol' => ['billing_interval_count', 0],
    'trial_days negatif' => ['trial_days', -1],
    'trial_days ilmiah' => ['trial_days', '1e2'],
    'currency array' => ['currency_id', [1]],
    'tax_group array' => ['tax_group_id', [[1]]],
    'revenue_account array' => ['revenue_account_id', [1]],
    'revenue_account bool' => ['revenue_account_id', true],
    'is_active array' => ['is_active', ['1']],
]);

it('menolak null eksplisit pada kolom NOT NULL saat PUT parsial', function (string $field) {
    subscriptionPlanActor(['subscription_plan.edit']);
    $plan = SubscriptionPlan::factory()->create();

    putJson("/api/subscription-plans/{$plan->ulid}", [$field => null])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with(['name', 'price', 'setup_fee', 'billing_interval', 'billing_interval_count', 'trial_days', 'is_active', 'is_proratable']);

it('menjaga kode unik per perusahaan dan mengizinkan PUT dengan kode miliknya sendiri', function () {
    subscriptionPlanActor(['subscription_plan.create', 'subscription_plan.edit']);
    $first = postJson('/api/subscription-plans', subscriptionPlanPayload(['code' => 'PLN-A']))->assertCreated();

    postJson('/api/subscription-plans', subscriptionPlanPayload(['code' => 'PLN-A']))
        ->assertUnprocessable()->assertJsonValidationErrors(['code']);

    putJson('/api/subscription-plans/' . $first->json('data.ulid'), ['code' => 'PLN-A', 'name' => 'Paket A Baru'])
        ->assertOk()->assertJsonPath('data.name', 'Paket A Baru');

    $second = postJson('/api/subscription-plans', subscriptionPlanPayload(['code' => 'PLN-B']))->assertCreated();
    putJson('/api/subscription-plans/' . $second->json('data.ulid'), ['code' => 'PLN-A'])
        ->assertUnprocessable()->assertJsonValidationErrors(['code']);
});

it('mengizinkan kode sama pada perusahaan berbeda (unique komposit company_id + code)', function () {
    $otherCompany = Company::factory()->create();
    $first = SubscriptionPlan::factory()->create(['code' => 'PLN-X']);
    $other = SubscriptionPlan::factory()->create(['code' => 'PLN-X', 'company_id' => $otherCompany->id]);

    expect($first->company_id)->not->toBe($other->company_id);

    expect(fn () => SubscriptionPlan::factory()->create(['code' => 'PLN-X', 'company_id' => $other->company_id]))
        ->toThrow(QueryException::class);
});

it('memvalidasi akun pendapatan paket harus postable dan bertipe pendapatan', function () {
    $this->seed(CoaSeeder::class);
    subscriptionPlanActor(['subscription_plan.create']);
    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $account = fn (string $code) => Account::query()->where('coa_version_id', $coa->id)->where('code', $code)->firstOrFail();

    postJson('/api/subscription-plans', subscriptionPlanPayload(['code' => 'REV-OK', 'revenue_account_id' => $account('41200')->id]))
        ->assertCreated()->assertJsonPath('data.revenue_account.code', '41200');

    postJson('/api/subscription-plans', subscriptionPlanPayload(['code' => 'REV-EXP', 'revenue_account_id' => $account('52000')->id]))
        ->assertUnprocessable()->assertJsonValidationErrors(['revenue_account_id']);

    postJson('/api/subscription-plans', subscriptionPlanPayload(['code' => 'REV-GRP', 'revenue_account_id' => $account('40000')->id]))
        ->assertUnprocessable()->assertJsonValidationErrors(['revenue_account_id']);
});

// ---------------------------------------------------------------------------------------------
// preview-price
// ---------------------------------------------------------------------------------------------

it('preview-price memakai ProductPrice V2 aktif sesuai kategori dan tier qty', function () {
    subscriptionPlanActor();
    $category = CustomerCategory::factory()->create();
    $customer = Customer::factory()->create(['category_id' => $category->id]);
    $product = Product::factory()->subscription()->create(['selling_price' => 999999]);
    $plan = SubscriptionPlan::factory()->create(['product_id' => $product->id, 'price' => '200000.00']);

    ProductPrice::factory()->create([
        'product_id' => $product->id, 'customer_category_id' => null, 'branch_id' => null, 'price' => '180000.00',
        'min_qty' => 1, 'is_active' => true, 'effective_from' => '2026-01-01', 'effective_until' => null,
    ]);
    ProductPrice::factory()->create([
        'product_id' => $product->id, 'customer_category_id' => $category->id, 'branch_id' => null, 'price' => '150000.10',
        'min_qty' => 1, 'is_active' => true, 'effective_from' => '2026-01-01', 'effective_until' => null,
    ]);
    ProductPrice::factory()->create([
        'product_id' => $product->id, 'customer_category_id' => $category->id, 'branch_id' => null, 'price' => '120000.05',
        'min_qty' => 10, 'is_active' => true, 'effective_from' => '2026-01-01', 'effective_until' => null,
    ]);

    getJson("/api/subscription-plans/{$plan->ulid}/preview-price?customer_id={$customer->id}&quantity=3&effective_date=2026-06-01")
        ->assertOk()
        ->assertJsonPath('data.price_source', 'price_list')
        ->assertJsonPath('data.unit_price', '150000.10')
        ->assertJsonPath('data.recurring_amount', '450000.30')
        ->assertJsonPath('data.quantity', '3.00');

    getJson("/api/subscription-plans/{$plan->ulid}/preview-price?customer_id={$customer->id}&quantity=10&effective_date=2026-06-01")
        ->assertOk()
        ->assertJsonPath('data.unit_price', '120000.05')
        ->assertJsonPath('data.recurring_amount', '1200000.50');

    getJson("/api/subscription-plans/{$plan->ulid}/preview-price?quantity=2&effective_date=2026-06-01")
        ->assertOk()
        ->assertJsonPath('data.unit_price', '180000.00')
        ->assertJsonPath('data.recurring_amount', '360000.00');
});

it('preview-price jatuh ke harga paket dengan BCMath bila tidak ada ProductPrice yang berlaku', function () {
    subscriptionPlanActor();
    $product = Product::factory()->subscription()->create(['selling_price' => 999999]);
    $plan = SubscriptionPlan::factory()->create(['product_id' => $product->id, 'price' => '9999999999999.99', 'setup_fee' => '10.50']);

    ProductPrice::factory()->create([
        'product_id' => $product->id, 'customer_category_id' => null, 'branch_id' => null, 'price' => '1.00',
        'min_qty' => 1, 'is_active' => true, 'effective_from' => '2027-01-01', 'effective_until' => null,
    ]);

    getJson("/api/subscription-plans/{$plan->ulid}/preview-price?quantity=1.50&effective_date=2026-06-01")
        ->assertOk()
        ->assertJsonPath('data.price_source', 'plan_price')
        ->assertJsonPath('data.product_price_id', null)
        ->assertJsonPath('data.unit_price', '9999999999999.99')
        ->assertJsonPath('data.recurring_amount', '14999999999999.99')
        ->assertJsonPath('data.setup_fee', '10.50');

    getJson("/api/subscription-plans/{$plan->ulid}/preview-price")
        ->assertOk()
        ->assertJsonPath('data.quantity', '1.00')
        ->assertJsonPath('data.effective_date', now()->toDateString());
});

it('preview-price menolak customer_id lintas cabang dengan 422 generik', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    subscriptionBranchActor($branchA);
    $plan = SubscriptionPlan::factory()->create();
    $foreign = Customer::factory()->create(['branch_id' => $branchB->id]);
    $own = Customer::factory()->create(['branch_id' => $branchA->id]);

    getJson("/api/subscription-plans/{$plan->ulid}/preview-price?customer_id={$foreign->id}")
        ->assertUnprocessable()->assertJsonValidationErrors(['customer_id']);
    getJson("/api/subscription-plans/{$plan->ulid}/preview-price?customer_id=99999999")
        ->assertUnprocessable()->assertJsonValidationErrors(['customer_id']);
    getJson("/api/subscription-plans/{$plan->ulid}/preview-price?customer_id={$own->id}")->assertOk();
});

it('preview-price memakai ProductPrice khusus cabang pengguna ber-scope tanpa customer_id', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    subscriptionBranchActor($branchA);
    $product = Product::factory()->subscription()->create(['selling_price' => 999999]);
    $plan = SubscriptionPlan::factory()->create(['product_id' => $product->id, 'price' => '200000.00']);

    foreach ([[null, '180000.00'], [$branchA->id, '120000.00'], [$branchB->id, '90000.00']] as [$branchId, $price]) {
        ProductPrice::factory()->create([
            'product_id' => $product->id, 'customer_category_id' => null, 'branch_id' => $branchId, 'price' => $price,
            'min_qty' => 1, 'is_active' => true, 'effective_from' => '2026-01-01', 'effective_until' => null,
        ]);
    }

    getJson("/api/subscription-plans/{$plan->ulid}/preview-price?effective_date=2026-06-01")
        ->assertOk()
        ->assertJsonPath('data.price_source', 'price_list')
        ->assertJsonPath('data.unit_price', '120000.00');
});

it('preview-price membulatkan half-up dan menghormati mata uang paket non-IDR', function () {
    subscriptionPlanActor();
    $product = Product::factory()->subscription()->create(['selling_price' => 999999]);
    $plan = SubscriptionPlan::factory()->create(['product_id' => $product->id, 'price' => '0.15', 'setup_fee' => '0.00']);

    // 3.33 x 0.15 = 0.4995 -> half-up 0.50 (pemotongan biasa menghasilkan 0.49).
    getJson("/api/subscription-plans/{$plan->ulid}/preview-price?quantity=3.33&effective_date=2026-06-01")
        ->assertOk()
        ->assertJsonPath('data.recurring_amount', '0.50')
        ->assertJsonPath('data.currency', 'IDR');

    $usd = Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    $usdPlan = SubscriptionPlan::factory()->create(['product_id' => $product->id, 'price' => '49.00', 'currency_id' => $usd->id]);
    ProductPrice::factory()->create([
        'product_id' => $product->id, 'customer_category_id' => null, 'branch_id' => null, 'price' => '1.00', 'currency' => 'IDR',
        'min_qty' => 1, 'is_active' => true, 'effective_from' => '2026-01-01', 'effective_until' => null,
    ]);

    getJson("/api/subscription-plans/{$usdPlan->ulid}/preview-price?effective_date=2026-06-01")
        ->assertOk()
        ->assertJsonPath('data.price_source', 'plan_price')
        ->assertJsonPath('data.unit_price', '49.00')
        ->assertJsonPath('data.currency', 'USD');
});

it('preview-price menolak input tidak valid dengan 422 bukan 500', function (string $query) {
    subscriptionPlanActor();
    $plan = SubscriptionPlan::factory()->create();

    getJson("/api/subscription-plans/{$plan->ulid}/preview-price?{$query}")
        ->assertUnprocessable();
})->with([
    'qty ilmiah' => ['quantity=1e4'],
    'qty array' => ['quantity[]=1'],
    'qty nested' => ['quantity[a][b]=1'],
    'qty nol' => ['quantity=0'],
    'qty negatif' => ['quantity=-1'],
    'qty 3 desimal' => ['quantity=1.234'],
    'qty teks' => ['quantity=abc'],
    'customer array' => ['customer_id[]=1'],
    'customer nested' => ['customer_id[a][]=1'],
    'customer tak ada' => ['customer_id=99999999'],
    'tanggal salah format' => ['effective_date=01-06-2026'],
    'tanggal array' => ['effective_date[]=2026-06-01'],
    'tanggal mustahil' => ['effective_date=2026-02-31'],
]);

// ---------------------------------------------------------------------------------------------
// Izin, COA, setting GL, laporan
// ---------------------------------------------------------------------------------------------

it('mendaftarkan 10 izin langganan lewat migrasi dan PermissionSeeder dengan hierarki yang benar', function () {
    $expected = [
        'subscription', 'subscription.create', 'subscription.edit', 'subscription.delete',
        'subscription.manage_lifecycle', 'subscription.run_billing',
        'subscription_plan', 'subscription_plan.create', 'subscription_plan.edit', 'subscription_plan.delete',
    ];

    expect(Permission::query()->whereIn('name', $expected)->count())->toBe(10);

    Permission::query()->where('name', 'subscription_plan.edit')->update(['display_name' => 'Rusak']);
    Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
    subscriptionMigration('2026_12_30_000020_add_subscription_permissions_and_settings.php')->up();

    expect(Permission::query()->whereIn('name', $expected)->count())->toBe(10)
        ->and(Permission::query()->where('name', 'subscription_plan.edit')->value('display_name'))->toBe('Ubah Paket Langganan');

    $parent = Permission::query()->where('name', 'subscription')->firstOrFail();
    expect($parent->parent_id)->toBeNull()
        ->and(Permission::query()->where('name', 'subscription.run_billing')->value('parent_id'))->toBe($parent->id);
});

it('membuat dua setting GL langganan kosong lewat migrasi tanpa menimpa nilai yang ada', function () {
    Setting::query()->whereIn('key', ['subscription_revenue_account_id', 'subscription_deferred_revenue_account_id'])->delete();
    $migration = subscriptionMigration('2026_12_30_000020_add_subscription_permissions_and_settings.php');
    $migration->up();

    foreach (['subscription_revenue_account_id', 'subscription_deferred_revenue_account_id'] as $key) {
        $row = Setting::query()->where('key', $key)->firstOrFail();
        expect($row->value)->toBeNull()->and($row->group)->toBe('accounting');
    }

    Setting::query()->where('key', 'subscription_revenue_account_id')->update(['value' => '77']);
    $migration->up();
    expect(Setting::query()->where('key', 'subscription_revenue_account_id')->value('value'))->toBe('77');
});

it('CoaSeeder membuat akun 41200 dan 21310 di bawah induk grup serta mengisi setting GL', function () {
    $this->seed(CoaSeeder::class);
    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $find = fn (string $code) => Account::query()->where('coa_version_id', $coa->id)->where('code', $code)->firstOrFail();

    $revenue = $find('41200');
    $deferred = $find('21310');

    expect($revenue->parent_id)->toBe($find('40000')->id)
        ->and($revenue->level)->toBe(2)
        ->and($revenue->type)->toBe('revenue')
        ->and($revenue->normal_balance)->toBe('credit')
        ->and($deferred->parent_id)->toBe($find('21000')->id)
        ->and($deferred->level)->toBe(3)
        ->and($deferred->type)->toBe('liability')
        ->and($deferred->sub_type)->toBe('current_liability')
        ->and($deferred->normal_balance)->toBe('credit')
        ->and(Account::query()->where('parent_id', $find('41000')->id)->count())->toBe(0)
        ->and(Account::query()->where('parent_id', $find('21100')->id)->count())->toBe(0)
        ->and(Setting::get('subscription_revenue_account_id'))->toBe((string) $revenue->id)
        ->and(Setting::get('subscription_deferred_revenue_account_id'))->toBe((string) $deferred->id);

    // Idempoten + tidak menimpa konfigurasi admin.
    Setting::set('subscription_revenue_account_id', (string) $find('41000')->id);
    $this->seed(CoaSeeder::class);

    expect(Account::query()->where('coa_version_id', $coa->id)->where('code', '41200')->count())->toBe(1)
        ->and(Setting::get('subscription_revenue_account_id'))->toBe((string) $find('41000')->id);
});

it('migrasi COA membackfill akun dan setting GL hanya bila kosong dari COA 2026 Enhanced', function () {
    $this->seed(CoaSeeder::class);
    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $coaId = fn (string $code) => Account::query()->where('coa_version_id', $coa->id)->where('code', $code)->value('id');

    // Simulasi instalasi lama: akun & setting belum ada.
    Account::query()->whereIn('code', ['41200', '21310'])->delete();
    Setting::query()->whereIn('key', ['subscription_revenue_account_id', 'subscription_deferred_revenue_account_id'])
        ->update(['value' => null]);
    Setting::set('subscription_deferred_revenue_account_id', (string) $coaId('21100'));

    $migration = subscriptionMigration('2026_12_30_000021_add_subscription_coa_and_report_sections.php');
    $migration->up();
    $migration->up();

    $revenue = Account::query()->where('coa_version_id', $coa->id)->where('code', '41200')->get();
    expect($revenue)->toHaveCount(1)
        ->and($revenue->first()->parent_id)->toBe($coaId('40000'))
        ->and(Setting::get('subscription_revenue_account_id'))->toBe((string) $revenue->first()->id)
        ->and(Setting::get('subscription_deferred_revenue_account_id'))->toBe((string) $coaId('21100'))
        ->and(Account::query()->where('coa_version_id', $coa->id)->where('code', '21310')->count())->toBe(1);
});

it('migrasi COA membackfill setting GL dari COA aktif terbaru bila COA 2026 Enhanced tidak ada', function () {
    $coa = CoaVersion::factory()->create(['name' => 'COA Perusahaan', 'status' => 'active']);
    Account::factory()->create(['coa_version_id' => $coa->id, 'code' => '40000', 'type' => 'revenue', 'normal_balance' => 'credit', 'level' => 1]);
    Account::factory()->create(['coa_version_id' => $coa->id, 'code' => '21000', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'level' => 2]);

    expect(CoaVersion::query()->where('name', 'COA 2026 Enhanced')->exists())->toBeFalse();

    $migration = subscriptionMigration('2026_12_30_000021_add_subscription_coa_and_report_sections.php');
    $migration->up();
    $migration->up();

    $find = fn (string $code) => Account::query()->where('coa_version_id', $coa->id)->where('code', $code)->firstOrFail();

    expect(Account::query()->where('coa_version_id', $coa->id)->where('code', '41200')->count())->toBe(1)
        ->and(Setting::get('subscription_revenue_account_id'))->toBe((string) $find('41200')->id)
        ->and(Setting::get('subscription_deferred_revenue_account_id'))->toBe((string) $find('21310')->id);
});

it('menjalankan round-trip down() lalu up() migrasi skema langganan tanpa Error 1553', function () {
    $migration = subscriptionMigration('2026_12_30_000022_upgrade_subscription_tables_for_phase4.php');

    try {
        $migration->down();

        expect(Schema::hasColumn('subscription_plans', 'ulid'))->toBeFalse()
            ->and(Schema::hasColumn('subscription_plans', 'company_id'))->toBeFalse()
            ->and(Schema::hasIndex('subscription_plans', 'subscription_plans_company_code_unique'))->toBeFalse()
            ->and(Schema::hasColumn('customer_subscriptions', 'ulid'))->toBeFalse()
            ->and(Schema::hasColumn('subscription_billing_records', 'ulid'))->toBeFalse();

        $migration->up();

        expect(Schema::hasColumn('subscription_plans', 'ulid'))->toBeTrue()
            ->and(Schema::hasIndex('subscription_plans', 'subscription_plans_company_code_unique'))->toBeTrue();
    } finally {
        // DDL MariaDB meng-commit implisit: pulihkan skema dan paksa migrasi ulang untuk test berikutnya.
        $migration->up();
        RefreshDatabaseState::$migrated = false;
    }
});

it('merge JSON account_codes operating_revenue idempoten tanpa menimpa kustomisasi pengguna', function () {
    $this->seed(ReportConfigurationSeeder::class);
    $configuration = ReportConfiguration::query()->where('code', 'income_statement')->firstOrFail();
    $section = ReportSection::query()->where('report_configuration_id', $configuration->id)->where('code', 'operating_revenue')->firstOrFail();

    expect($section->account_codes)->toContain('41200');

    // Kustomisasi pengguna: kode tambahan, tanpa 41200.
    $section->update(['account_codes' => ['41000', '41950']]);
    $migration = subscriptionMigration('2026_12_30_000021_add_subscription_coa_and_report_sections.php');
    $migration->up();
    $migration->up();

    $codes = $section->fresh()->account_codes;
    expect($codes)->toEqualCanonicalizing(['41000', '41200', '41950'])
        ->and(array_count_values($codes)['41200'])->toBe(1);

    // Section tanpa account_codes (memakai filter tipe) dibiarkan.
    $section->update(['account_codes' => null]);
    $migration->up();
    expect(DB::table('report_sections')->where('id', $section->id)->value('account_codes'))->toBeNull();
});

it('mengizinkan admin menyimpan dan membaca dua setting GL langganan', function () {
    $this->seed(CoaSeeder::class);
    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $account = fn (string $code) => Account::query()->where('coa_version_id', $coa->id)->where('code', $code)->firstOrFail();
    Setting::query()->whereIn('key', ['subscription_revenue_account_id', 'subscription_deferred_revenue_account_id'])->update(['value' => null]);

    Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']));

    putJson('/api/admin-settings', [
        'subscription_revenue_account_id' => $account('41200')->id,
        'subscription_deferred_revenue_account_id' => $account('21310')->id,
    ])->assertOk();

    getJson('/api/admin-settings')->assertOk()
        ->assertJsonPath('settings.accounting.subscription_revenue_account_id', (string) $account('41200')->id)
        ->assertJsonPath('settings.accounting.subscription_revenue_account_label', 'Subscription & Recurring Revenue')
        ->assertJsonPath('settings.accounting.subscription_deferred_revenue_account_id', (string) $account('21310')->id)
        ->assertJsonPath('settings.accounting.subscription_deferred_revenue_account_label', 'Deferred Subscription Revenue');

    putJson('/api/admin-settings', ['subscription_revenue_account_id' => null])->assertOk();
});

it('menolak akun induk, array, dan bool untuk setting GL langganan dengan 422', function (mixed $value) {
    $this->seed(CoaSeeder::class);
    Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']));

    putJson('/api/admin-settings', ['subscription_deferred_revenue_account_id' => $value])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['subscription_deferred_revenue_account_id']);
})->with([
    'array' => [[1]],
    'nested' => [[[1]]],
    'bool' => [true],
    'id tak ada' => [99999999],
]);

// ---------------------------------------------------------------------------------------------
// Skema V2 aditif
// ---------------------------------------------------------------------------------------------

it('mempertahankan kolom V2 eksisting dan menambah kolom Fase 4 secara aditif', function () {
    $v2 = [
        'subscription_plans' => ['product_id', 'name', 'billing_interval', 'price', 'setup_fee', 'trial_period_days', 'is_active'],
        'customer_subscriptions' => ['customer_id', 'subscription_plan_id', 'start_date', 'end_date', 'next_billing_date', 'status', 'notes'],
        'subscription_billing_records' => ['customer_subscription_id', 'billing_period_start', 'billing_period_end', 'amount', 'tax_amount', 'discount_amount', 'total', 'status', 'paid_at'],
    ];
    $added = [
        'subscription_plans' => ['ulid', 'company_id', 'code', 'currency_id', 'tax_group_id', 'revenue_account_id', 'billing_interval_count', 'trial_days', 'is_proratable'],
        'customer_subscriptions' => ['ulid', 'company_id', 'branch_id', 'subscription_number', 'currency_id', 'quantity', 'unit_price', 'paused_at', 'cancelled_at', 'auto_post_invoice', 'recognize_deferred_revenue'],
        'subscription_billing_records' => ['ulid', 'company_id', 'branch_id', 'customer_invoice_id', 'idempotency_key', 'period_start', 'period_end', 'prorated_amount', 'error_message', 'billed_at'],
    ];

    foreach ([...array_keys($v2)] as $table) {
        foreach ([...$v2[$table], ...$added[$table]] as $column) {
            expect(Schema::hasColumn($table, $column))->toBeTrue("{$table}.{$column} hilang");
        }
    }

    $type = fn (string $table, string $column) => collect(Schema::getColumns($table))->firstWhere('name', $column)['type'] ?? null;

    expect($type('customer_subscriptions', 'paused_at'))->toStartWith('datetime')
        ->and($type('customer_subscriptions', 'cancelled_at'))->toStartWith('datetime')
        ->and($type('subscription_billing_records', 'billed_at'))->toStartWith('datetime')
        ->and($type('subscription_plans', 'ulid'))->toBe('char(26)')
        ->and($type('customer_subscriptions', 'quantity'))->toBe('decimal(12,2)')
        ->and($type('customer_subscriptions', 'unit_price'))->toBe('decimal(18,2)')
        ->and($type('subscription_billing_records', 'prorated_amount'))->toBe('decimal(18,2)');
});

it('menerapkan default kolom baru dan menjaga unique serta FK', function () {
    $plan = SubscriptionPlan::factory()->create();
    $subscription = CustomerSubscription::factory()->create(['subscription_plan_id' => $plan->id])->refresh();

    expect($plan->refresh()->billing_interval_count)->toBe(1)
        ->and($plan->trial_days)->toBe(0)
        ->and($plan->is_proratable)->toBeTrue()
        ->and($plan->company_id)->toBeNull()
        ->and($subscription->quantity)->toBe('1.00')
        ->and($subscription->auto_post_invoice)->toBeFalse()
        ->and($subscription->recognize_deferred_revenue)->toBeFalse()
        ->and($subscription->subscription_number)->toBeNull();

    CustomerSubscription::factory()->create(['subscription_number' => 'SUB-2026-0001']);
    expect(fn () => CustomerSubscription::factory()->create(['subscription_number' => 'SUB-2026-0001']))
        ->toThrow(QueryException::class);

    SubscriptionBillingRecord::factory()->create(['idempotency_key' => 'sub-1:2026-06']);
    expect(fn () => SubscriptionBillingRecord::factory()->create(['idempotency_key' => 'sub-1:2026-06']))
        ->toThrow(QueryException::class);

    // Hapus paket yang dipakai tetap ditolak di level DB (FK restrict V2 dipertahankan).
    expect(fn () => DB::table('subscription_plans')->where('id', $plan->id)->delete())
        ->toThrow(QueryException::class);
});

it('migrasi skema backward-compatible: backfill ulid dan company_id untuk baris V2 eksisting', function () {
    $migration = subscriptionMigration('2026_12_30_000022_upgrade_subscription_tables_for_phase4.php');
    $plan = SubscriptionPlan::factory()->create();
    $subscription = CustomerSubscription::factory()->create(['subscription_plan_id' => $plan->id]);
    $record = SubscriptionBillingRecord::factory()->create(['customer_subscription_id' => $subscription->id]);

    // Simulasi baris V2 lama: tanpa ulid.
    foreach (['subscription_billing_records' => $record->id, 'customer_subscriptions' => $subscription->id, 'subscription_plans' => $plan->id] as $table => $id) {
        DB::table($table)->where('id', $id)->update(['ulid' => null]);
    }

    $migration->up();
    $migration->up();

    foreach (['subscription_billing_records' => $record->id, 'customer_subscriptions' => $subscription->id, 'subscription_plans' => $plan->id] as $table => $id) {
        $ulid = DB::table($table)->where('id', $id)->value('ulid');
        expect($ulid)->not->toBeNull()->and(strlen((string) $ulid))->toBe(26);
    }
});

it('membackfill ulid untuk seluruh baris termasuk lebih dari 1.000 baris (keyset pagination)', function () {
    $migration = subscriptionMigration('2026_12_30_000022_upgrade_subscription_tables_for_phase4.php');
    $template = SubscriptionPlan::factory()->create();
    $base = DB::table('subscription_plans')->where('id', $template->id)->first();
    $rows = [];

    for ($i = 0; $i < 1205; $i++) {
        $row = (array) $base;
        unset($row['id']);
        $row['ulid'] = null;
        $row['code'] = sprintf('BKF-%04d', $i);
        $rows[] = $row;
    }

    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('subscription_plans')->insert($chunk);
    }
    DB::table('subscription_plans')->update(['ulid' => null]);

    $migration->up();

    expect(DB::table('subscription_plans')->whereNull('ulid')->count())->toBe(0)
        ->and(DB::table('subscription_plans')->distinct()->count('ulid'))->toBe(1206);
});

it('memuat relasi dan scope model langganan Fase 4', function () {
    $plan = SubscriptionPlan::factory()->create(['is_active' => true, 'code' => 'PLN-REL']);
    $subscription = CustomerSubscription::factory()->active()->create(['subscription_plan_id' => $plan->id]);
    $record = SubscriptionBillingRecord::factory()->create(['customer_subscription_id' => $subscription->id, 'status' => 'pending']);

    expect($plan->product)->toBeInstanceOf(Product::class)
        ->and($plan->currency)->toBeNull()
        ->and($plan->taxGroup)->toBeNull()
        ->and($plan->revenueAccount)->toBeNull()
        ->and($plan->customerSubscriptions)->toHaveCount(1)
        ->and(SubscriptionPlan::query()->active()->whereKey($plan->id)->exists())->toBeTrue()
        ->and($subscription->customer)->toBeInstanceOf(Customer::class)
        ->and($subscription->subscriptionPlan->is($plan))->toBeTrue()
        ->and($subscription->billingRecords)->toHaveCount(1)
        ->and(CustomerSubscription::query()->active()->whereKey($subscription->id)->exists())->toBeTrue()
        ->and(CustomerSubscription::query()->trial()->whereKey($subscription->id)->exists())->toBeFalse()
        ->and(CustomerSubscription::query()->pastDue()->whereKey($subscription->id)->exists())->toBeFalse()
        ->and(CustomerSubscription::query()->cancelled()->whereKey($subscription->id)->exists())->toBeFalse()
        ->and($record->customerSubscription->is($subscription))->toBeTrue()
        ->and(SubscriptionBillingRecord::query()->pending()->whereKey($record->id)->exists())->toBeTrue()
        ->and(SubscriptionBillingRecord::query()->paid()->whereKey($record->id)->exists())->toBeFalse()
        ->and(SubscriptionBillingRecord::query()->overdue()->whereKey($record->id)->exists())->toBeFalse();
});
