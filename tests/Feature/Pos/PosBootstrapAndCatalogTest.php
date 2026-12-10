<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Employment;
use App\Models\MobileAppRelease;
use App\Models\PaymentGatewayConfig;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductPrice;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('pos');

/**
 * @param  list<string>  $permissions
 */
function posCatalogUser(Branch $branch, array $permissions = ['pos.operate', 'view_all_branches']): User
{
    $user = createTestUserWithPermissions($permissions);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    return $user->fresh();
}

/**
 * @return array{company: Company, branch: Branch, warehouse: Warehouse, terminal: PosTerminal, user: User, account: Account}
 */
function posCatalogWorld(array $terminalOverrides = []): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $account = Account::factory()->create(['coa_version_id' => CoaVersion::factory()->create()->id]);
    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => 'KSR-01',
        'name' => 'Kasir Depan',
        'cash_drawer_account_id' => $account->id,
        ...$terminalOverrides,
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'terminal' => $terminal,
        'user' => posCatalogUser($branch),
        'account' => $account,
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @return array<string, string>
 */
function posCatalogHeaders(array $world): array
{
    $token = $world['user']->createToken('pos-terminal:' . $world['terminal']->code, ['pos:operate']);
    $token->accessToken->forceFill(['pos_terminal_id' => $world['terminal']->id])->save();

    return ['Authorization' => 'Bearer ' . $token->plainTextToken];
}

/**
 * @param  array<string, mixed>  $world
 */
function posCatalogProduct(array $world, array $overrides = []): Product
{
    return Product::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'status' => 'active',
        'selling_price' => 10000,
        ...$overrides,
    ]);
}

describe('bootstrap publik', function () {
    test('mengembalikan branding dinamis dari Setting tanpa autentikasi', function () {
        Setting::query()->updateOrCreate(
            ['key' => 'company_name'],
            ['group' => 'general', 'value' => 'PT Nusantara Sejahtera', 'type' => 'string'],
        );

        $response = getJson('/api/pos/v1/bootstrap')->assertOk();

        expect($response->json('company_name'))->toBe('PT Nusantara Sejahtera')
            ->and($response->json('api_version'))->toBe('v1')
            ->and($response->json('pkce_required'))->toBeTrue()
            ->and($response->json('theme_preset'))->toBeString()
            ->and($response->json('company_logo_url'))->toBeNull();
    });

    test('payload bootstrap hanya berisi kontrak branding dinamis', function () {
        $payload = getJson('/api/pos/v1/bootstrap')->assertOk()->json();

        expect(array_keys($payload))->toBe([
            'company_name',
            'company_logo_url',
            'theme_preset',
            'api_version',
            'pkce_required',
        ]);
    });
});

describe('profil terminal', function () {
    test('mengunci konteks perusahaan, cabang, dan gudang dari token terminal', function () {
        $world = posCatalogWorld();
        $other = posCatalogWorld();
        $headers = posCatalogHeaders($world);

        $response = getJson('/api/pos/v1/profile?company_id=' . $other['company']->id
            . '&branch_id=' . $other['branch']->id
            . '&warehouse_id=' . $other['warehouse']->id, $headers)->assertOk();

        expect($response->json('data.company.id'))->toBe($world['company']->id)
            ->and($response->json('data.branch.id'))->toBe($world['branch']->id)
            ->and($response->json('data.warehouse.id'))->toBe($world['warehouse']->id)
            ->and($response->json('data.terminal.ulid'))->toBe($world['terminal']->ulid)
            ->and($response->json('data.cashier.email'))->toBe($world['user']->email)
            ->and($response->json('data.active_shift'))->toBeNull();
    });

    test('menyertakan ringkasan shift aktif terminal', function () {
        $world = posCatalogWorld();
        $headers = posCatalogHeaders($world);

        $shift = PosShift::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'warehouse_id' => $world['warehouse']->id,
            'pos_terminal_id' => $world['terminal']->id,
            'shift_number' => 'SHIFT-001',
            'cashier_user_id' => $world['user']->id,
            'opened_at' => now(),
            'opening_cash_amount' => '500000.00',
            'expected_cash_amount' => '500000.00',
            'cash_variance_amount' => '0.00',
            'status' => PosShift::STATUS_OPEN,
            'client_idempotency_key' => 'shift-key-001',
        ]);

        $response = getJson('/api/pos/v1/profile', $headers)->assertOk();

        expect($response->json('data.active_shift.ulid'))->toBe($shift->ulid)
            ->and($response->json('data.active_shift.status'))->toBe('open')
            ->and($response->json('data.active_shift.opening_cash_amount'))->toBe('500000.00');
    });

    test('logo perusahaan muncul konsisten pada bootstrap, profil, dan komponen struk', function () {
        $world = posCatalogWorld();
        $world['company']->forceFill(['logo_path' => 'branding/logo-perusahaan.png'])->save();
        Setting::query()->updateOrCreate(
            ['key' => 'company_logo_path'],
            ['group' => 'general', 'value' => 'branding/logo-perusahaan.png', 'type' => 'string'],
        );
        $headers = posCatalogHeaders($world);

        expect(getJson('/api/pos/v1/bootstrap')->assertOk()->json('company_logo_url'))->toBeString()->not->toBeEmpty();
        expect(getJson('/api/pos/v1/profile', $headers)->assertOk()->json('data.company.logo_url'))->toBeString()->not->toBeEmpty();
        expect(getJson('/api/pos/v1/settings/receipt-components', $headers)->assertOk()->json('data.company_logo'))->toBeTrue();
    });

    test('menolak token non-POS dengan 403', function () {
        $world = posCatalogWorld();
        $token = $world['user']->createToken('mobile_app');

        getJson('/api/pos/v1/profile', ['Authorization' => 'Bearer ' . $token->plainTextToken])
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.token_scope_restricted');

        getJson('/api/pos/v1/cashiers', ['Authorization' => 'Bearer ' . $token->plainTextToken])
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.token_scope_restricted');
    });

    test('daftar kasir hanya operator pos.operate bercabang sama dengan field aman', function () {
        $world = posCatalogWorld();
        $headers = posCatalogHeaders($world);
        $sameBranch = posCatalogUser($world['branch']);

        $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
        $otherBranchUser = posCatalogUser($otherBranch, ['pos.operate']);

        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignUser = posCatalogUser($foreignBranch, ['pos.operate']);

        $noPermission = posCatalogUser($world['branch'], ['view_all_branches']);

        $response = getJson('/api/pos/v1/cashiers', $headers)->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();

        expect($ids)->toContain($world['user']->id)
            ->and($ids)->toContain($sameBranch->id)
            ->and($ids)->not->toContain($otherBranchUser->id)
            ->and($ids)->not->toContain($foreignUser->id)
            ->and($ids)->not->toContain($noPermission->id);

        $first = $response->json('data.0');
        expect(array_keys($first))->toBe(['id', 'name', 'email']);
    });

    test('perusahaan default tidak membocorkan pegawai terminasi, tanpa cabang, atau lintas perusahaan', function () {
        $world = posCatalogWorld();
        $world['company']->forceFill(['is_default' => true])->save();
        $headers = posCatalogHeaders($world);

        $terminatedNotCurrent = createTestUserWithPermissions(['pos.operate']);
        Employment::factory()->create([
            'employee_id' => $terminatedNotCurrent->employee->id,
            'branch_id' => $world['branch']->id,
            'company_id' => $world['company']->id,
            'is_current' => false,
            'termination_date' => now()->subMonth()->toDateString(),
            'employment_status' => 'regular',
        ]);

        $terminatedCurrent = createTestUserWithPermissions(['pos.operate']);
        Employment::factory()->create([
            'employee_id' => $terminatedCurrent->employee->id,
            'branch_id' => $world['branch']->id,
            'company_id' => $world['company']->id,
            'is_current' => true,
            'termination_date' => now()->subDay()->toDateString(),
            'employment_status' => 'regular',
        ]);

        $noBranch = createTestUserWithPermissions(['pos.operate']);
        Employment::factory()->create([
            'employee_id' => $noBranch->employee->id,
            'branch_id' => null,
            'company_id' => $world['company']->id,
            'is_current' => true,
            'employment_status' => 'regular',
        ]);

        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignTerminated = posCatalogUser($foreignBranch, ['pos.operate', 'view_all_branches']);
        Employment::query()->where('employee_id', $foreignTerminated->employee->id)->update([
            'termination_date' => now()->subDay()->toDateString(),
        ]);

        $regularActive = createTestUserWithPermissions(['pos.operate']);
        Employment::factory()->create([
            'employee_id' => $regularActive->employee->id,
            'branch_id' => $world['branch']->id,
            'company_id' => $world['company']->id,
            'is_current' => true,
            'employment_status' => 'regular',
        ]);

        $ids = collect(getJson('/api/pos/v1/cashiers', $headers)->assertOk()->json('data'))->pluck('id')->all();

        expect($ids)->toContain($regularActive->id)
            ->and($ids)->not->toContain($terminatedNotCurrent->id)
            ->and($ids)->not->toContain($terminatedCurrent->id)
            ->and($ids)->not->toContain($noBranch->id)
            ->and($ids)->not->toContain($foreignTerminated->id);
    });
});

describe('pengikatan perangkat', function () {
    test('mengikat hash pertama, idempoten pada pengulangan, dan menolak hash berbeda', function () {
        $world = posCatalogWorld();
        $headers = posCatalogHeaders($world);
        $hash = str_repeat('a', 32);

        postJson('/api/pos/v1/device-info', ['device_identity_hash' => $hash, 'app_version' => '1.0.0'], $headers)
            ->assertOk()->assertJsonPath('data.device_bound', true);
        expect($world['terminal']->fresh()->device_identity_hash)->toBe($hash);

        postJson('/api/pos/v1/device-info', ['device_identity_hash' => $hash], $headers)->assertOk();

        postJson('/api/pos/v1/device-info', ['device_identity_hash' => str_repeat('b', 32)], $headers)
            ->assertStatus(409)->assertJsonPath('error_code', 'pos.device_already_bound');
    });

    test('menolak hash yang sudah dipakai terminal lain pada perusahaan yang sama', function () {
        $world = posCatalogWorld();
        $hash = str_repeat('c', 32);
        $sibling = PosTerminal::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'warehouse_id' => $world['warehouse']->id,
            'code' => 'KSR-02',
            'name' => 'Kasir Belakang',
            'cash_drawer_account_id' => $world['account']->id,
            'device_identity_hash' => $hash,
        ]);

        postJson('/api/pos/v1/device-info', ['device_identity_hash' => $hash], posCatalogHeaders($world))
            ->assertStatus(409)->assertJsonPath('error_code', 'pos.device_already_bound');

        expect($world['terminal']->fresh()->device_identity_hash)->toBeNull()
            ->and($sibling->fresh()->device_identity_hash)->toBe($hash);
    });

    test('memvalidasi panjang hash perangkat', function () {
        $world = posCatalogWorld();

        postJson('/api/pos/v1/device-info', ['device_identity_hash' => 'short'], posCatalogHeaders($world))
            ->assertStatus(422);
    });

    test('isolasi hash perangkat lintas perusahaan dan menolak input array', function () {
        $world = posCatalogWorld();
        $hash = str_repeat('e', 32);

        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignWarehouse = Warehouse::factory()->create(['branch_id' => $foreignBranch->id]);
        $foreignAccount = Account::factory()->create(['coa_version_id' => CoaVersion::factory()->create()->id]);
        $foreignTerminal = PosTerminal::query()->create([
            'company_id' => $foreignCompany->id,
            'branch_id' => $foreignBranch->id,
            'warehouse_id' => $foreignWarehouse->id,
            'code' => 'KSR-03',
            'name' => 'Kasir Perusahaan Lain',
            'cash_drawer_account_id' => $foreignAccount->id,
            'device_identity_hash' => $hash,
        ]);

        postJson('/api/pos/v1/device-info', ['device_identity_hash' => $hash], posCatalogHeaders($world))
            ->assertOk()->assertJsonPath('data.device_bound', true);

        expect($world['terminal']->fresh()->device_identity_hash)->toBe($hash)
            ->and($foreignTerminal->fresh()->device_identity_hash)->toBe($hash);

        postJson('/api/pos/v1/device-info', ['device_identity_hash' => [$hash]], posCatalogHeaders($world))
            ->assertStatus(422);
    });
});

describe('katalog produk', function () {
    test('hanya produk perusahaan terminal, stok gudang terminal, harga V2, dan tarif PPN efektif', function () {
        $world = posCatalogWorld();
        $headers = posCatalogHeaders($world);
        $category = ProductCategory::factory()->create(['name' => 'Minuman']);
        $unit = Unit::factory()->create(['name' => 'Pcs']);
        $product = posCatalogProduct($world, [
            'code' => 'PRD-POS-001',
            'name' => 'Kopi Susu',
            'product_category_id' => $category->id,
            'unit_id' => $unit->id,
            'tracking_mode' => 'lot',
            'selling_price' => 12000,
        ]);

        ProductPrice::query()->create([
            'product_id' => $product->id,
            'branch_id' => $world['branch']->id,
            'company_id' => $world['company']->id,
            'price' => 15000.50,
            'currency' => 'IDR',
            'min_qty' => 1,
            'is_tax_inclusive' => false,
            'priority' => 0,
            'is_active' => true,
            'effective_from' => now()->subDay()->toDateString(),
        ]);

        StockMovement::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $world['warehouse']->id,
            'quantity_in' => 40,
            'quantity_out' => 5,
            'balance_after' => 35,
            'moved_at' => now()->subHour(),
        ]);

        $foreignBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
        $foreignWarehouse = Warehouse::factory()->create(['branch_id' => $foreignBranch->id]);
        StockMovement::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $foreignWarehouse->id,
            'quantity_in' => 999,
            'quantity_out' => 0,
            'balance_after' => 999,
            'moved_at' => now()->subHour(),
        ]);

        $foreignCompany = Company::factory()->create();
        $foreignBranch2 = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignProduct = Product::factory()->create([
            'company_id' => $foreignCompany->id,
            'branch_id' => $foreignBranch2->id,
            'name' => 'Produk Perusahaan Lain',
            'status' => 'active',
        ]);

        $taxGroup = TaxGroup::factory()->create(['company_id' => $world['company']->id, 'tax_category' => 'vat']);
        $taxRule = TaxRule::factory()->create([
            'company_id' => $world['company']->id,
            'tax_group_id' => $taxGroup->id,
            'tax_type' => 'ppn_output',
            'rate_percent' => 11,
            'dpp_multiplier' => 1,
            'is_withholding' => false,
            'is_active' => true,
            'effective_from' => now()->subDay()->toDateString(),
        ]);

        $response = getJson('/api/pos/v1/products', $headers)->assertOk();
        $rows = collect($response->json('data'));
        $row = $rows->firstWhere('id', $product->id);

        expect($rows->pluck('id'))->not->toContain($foreignProduct->id)
            ->and($row)->not->toBeNull()
            ->and($row['code'])->toBe('PRD-POS-001')
            ->and($row['tracking_mode'])->toBe('lot')
            ->and($row['unit']['name'])->toBe('Pcs')
            ->and($row['category']['name'])->toBe('Minuman')
            ->and($row['unit_price'])->toBe('15000.50')
            ->and($row['available_quantity'])->toBe('35.00')
            ->and($row['tax']['tax_rule_id'])->toBe($taxRule->id)
            ->and($row['tax']['rate'])->toBe('11.0000')
            ->and($row['tax']['dpp_multiplier'])->toBe('1.00000000');
    });

    test('fallback ke harga jual dasar saat tanpa ProductPrice dan memfilter pencarian serta kategori', function () {
        $world = posCatalogWorld();
        $headers = posCatalogHeaders($world);
        $category = ProductCategory::factory()->create(['name' => 'Makanan']);
        $product = posCatalogProduct($world, [
            'name' => 'Nasi Goreng Spesial',
            'product_category_id' => $category->id,
            'selling_price' => 25000,
        ]);
        posCatalogProduct($world, ['name' => 'Teh Botol']);

        $search = getJson('/api/pos/v1/products?search=Goreng', $headers)->assertOk();
        expect($search->json('data'))->toHaveCount(1)
            ->and($search->json('data.0.id'))->toBe($product->id)
            ->and($search->json('data.0.unit_price'))->toBe('25000.00')
            ->and($search->json('data.0.available_quantity'))->toBe('0.00');

        $filtered = getJson('/api/pos/v1/products?category_id=' . $category->id, $headers)->assertOk();
        expect($filtered->json('data'))->toHaveCount(1);

        getJson('/api/pos/v1/products?per_page=500', $headers)->assertStatus(422);
    });

    test('pencarian kosong tidak memotong katalog dan produk cabang/perusahaan lain tidak bocor', function () {
        $world = posCatalogWorld();
        $headers = posCatalogHeaders($world);

        $own = posCatalogProduct($world, ['name' => 'Produk Cabang Terminal']);

        $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
        $otherBranchProduct = Product::factory()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $otherBranch->id,
            'name' => 'Produk Cabang Lain',
            'status' => 'active',
        ]);

        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignProduct = Product::factory()->create([
            'company_id' => $foreignCompany->id,
            'branch_id' => $foreignBranch->id,
            'name' => 'Produk Perusahaan Lain',
            'status' => 'active',
        ]);

        $all = collect(getJson('/api/pos/v1/products?search=', $headers)->assertOk()->json('data'))->pluck('id')->all();
        expect($all)->toContain($own->id)
            ->and($all)->not->toContain($otherBranchProduct->id)
            ->and($all)->not->toContain($foreignProduct->id);

        $global = posCatalogProduct($world, ['branch_id' => null, 'name' => 'Produk Global']);
        $withGlobal = collect(getJson('/api/pos/v1/products', $headers)->assertOk()->json('data'))->pluck('id')->all();
        expect($withGlobal)->toContain($global->id);
    });

    test('harga cabang diprioritaskan di atas harga global dan harga perusahaan lain diabaikan', function () {
        $world = posCatalogWorld();
        $headers = posCatalogHeaders($world);
        $product = posCatalogProduct($world, ['selling_price' => 25000]);

        ProductPrice::query()->create([
            'product_id' => $product->id,
            'branch_id' => null,
            'company_id' => $world['company']->id,
            'price' => 20000,
            'currency' => 'IDR',
            'min_qty' => 1,
            'is_tax_inclusive' => false,
            'priority' => 10,
            'is_active' => true,
            'effective_from' => now()->subDay()->toDateString(),
        ]);

        $branchPrice = ProductPrice::query()->create([
            'product_id' => $product->id,
            'branch_id' => $world['branch']->id,
            'company_id' => $world['company']->id,
            'price' => 15000,
            'currency' => 'IDR',
            'min_qty' => 1,
            'is_tax_inclusive' => false,
            'priority' => 0,
            'is_active' => true,
            'effective_from' => now()->subDay()->toDateString(),
        ]);

        $foreignCompany = Company::factory()->create();
        ProductPrice::query()->create([
            'product_id' => $product->id,
            'branch_id' => null,
            'company_id' => $foreignCompany->id,
            'price' => 1000,
            'currency' => 'IDR',
            'min_qty' => 1,
            'is_tax_inclusive' => false,
            'priority' => 99,
            'is_active' => true,
            'effective_from' => now()->subDay()->toDateString(),
        ]);

        $priceOf = fn (): string => (string) collect(getJson('/api/pos/v1/products', $headers)->assertOk()->json('data'))
            ->firstWhere('id', $product->id)['unit_price'];

        expect($priceOf())->toBe('15000.00');

        $branchPrice->forceFill(['is_active' => false])->save();
        expect($priceOf())->toBe('20000.00');
    });

    test('kategori hanya dari produk aktif perusahaan terminal', function () {
        $world = posCatalogWorld();
        $headers = posCatalogHeaders($world);
        $own = ProductCategory::factory()->create(['name' => 'Kategori Sendiri']);
        $other = ProductCategory::factory()->create(['name' => 'Kategori Perusahaan Lain']);
        posCatalogProduct($world, ['product_category_id' => $own->id]);

        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        Product::factory()->create([
            'company_id' => $foreignCompany->id,
            'branch_id' => $foreignBranch->id,
            'product_category_id' => $other->id,
            'status' => 'active',
        ]);

        $response = getJson('/api/pos/v1/product-categories', $headers)->assertOk();
        $names = collect($response->json('data'))->pluck('name')->all();

        expect($names)->toContain('Kategori Sendiri')
            ->and($names)->not->toContain('Kategori Perusahaan Lain');
    });

    test('charges-and-taxes dan applicable-charges membaca PPN keluaran serta pembulatan terminal', function () {
        $world = posCatalogWorld(['rounding_step' => 100]);
        $headers = posCatalogHeaders($world);
        $taxGroup = TaxGroup::factory()->create(['company_id' => $world['company']->id, 'tax_category' => 'vat']);
        $taxRule = TaxRule::factory()->create([
            'company_id' => $world['company']->id,
            'tax_group_id' => $taxGroup->id,
            'tax_type' => 'ppn_output',
            'rate_percent' => 12,
            'dpp_multiplier' => 11,
            'is_withholding' => false,
            'is_active' => true,
            'effective_from' => now()->subDay()->toDateString(),
        ]);

        $charges = getJson('/api/pos/v1/charges-and-taxes', $headers)->assertOk();
        expect($charges->json('data.rounding_step'))->toBe(100)
            ->and($charges->json('data.taxes.0.tax_rule_id'))->toBe($taxRule->id)
            ->and($charges->json('data.taxes.0.rate'))->toBe('12.0000');

        $applicable = getJson('/api/pos/v1/orders/applicable-charges', $headers)->assertOk();
        expect($applicable->json('data.taxes.0.tax_rule_id'))->toBe($taxRule->id)
            ->and($applicable->json('data.charges'))->toBe([]);
    });

    test('metode bayar mengikuti status gateway QRIS dinamis terminal', function () {
        $world = posCatalogWorld(['require_payment_proof' => true]);
        $headers = posCatalogHeaders($world);

        $withoutGateway = collect(getJson('/api/pos/v1/payment-methods', $headers)->assertOk()->json('data'));
        expect($withoutGateway->pluck('code')->all())->not->toContain('qris_dynamic');

        $gateway = PaymentGatewayConfig::query()->create([
            'company_id' => $world['company']->id,
            'driver' => 'qris',
            'display_label' => 'QRIS',
            'is_active' => true,
            'is_sandbox' => true,
            'credentials_encrypted' => ['merchant_id' => 'M-1'],
            'webhook_secret_encrypted' => 'secret',
            'supported_channels' => ['qris'],
            'clearing_account_id' => $world['account']->id,
            'settlement_bank_account_id' => $world['account']->id,
            'fee_expense_account_id' => $world['account']->id,
        ]);
        $world['terminal']->forceFill(['payment_gateway_config_id' => $gateway->id])->save();

        $withGateway = collect(getJson('/api/pos/v1/payment-methods', $headers)->assertOk()->json('data'));
        expect($withGateway->pluck('code')->all())->toContain('qris_dynamic');

        $cash = $withGateway->firstWhere('code', 'cash');
        $static = $withGateway->firstWhere('code', 'qris_static');
        expect($cash['require_payment_proof'])->toBeFalse()
            ->and($static['require_payment_proof'])->toBeTrue();

        $gateway->forceFill(['is_active' => false])->save();
        $disabled = collect(getJson('/api/pos/v1/payment-methods', $headers)->assertOk()->json('data'));
        expect($disabled->pluck('code')->all())->not->toContain('qris_dynamic');

        $foreignCompany = Company::factory()->create();
        $foreignGateway = PaymentGatewayConfig::query()->create([
            'company_id' => $foreignCompany->id,
            'driver' => 'qris',
            'display_label' => 'QRIS Perusahaan Lain',
            'is_active' => true,
            'is_sandbox' => true,
            'credentials_encrypted' => ['merchant_id' => 'M-2'],
            'webhook_secret_encrypted' => 'secret-2',
            'supported_channels' => ['qris'],
            'clearing_account_id' => $world['account']->id,
            'settlement_bank_account_id' => $world['account']->id,
            'fee_expense_account_id' => $world['account']->id,
        ]);
        $world['terminal']->forceFill(['payment_gateway_config_id' => $foreignGateway->id])->save();

        $crossCompany = collect(getJson('/api/pos/v1/payment-methods', $headers)->assertOk()->json('data'));
        expect($crossCompany->pluck('code')->all())->not->toContain('qris_dynamic');
    });
});

describe('versi aplikasi dan pengaturan baca-saja', function () {
    test('app-version mengembalikan null tanpa rilis dan rilis terbaru bila ada', function () {
        $world = posCatalogWorld();
        $headers = posCatalogHeaders($world);

        expect(getJson('/api/pos/v1/app-version?platform=android', $headers)->assertOk()->json('data'))->toBeNull();

        MobileAppRelease::query()->create([
            'version_name' => '1.2.0',
            'version_code' => 12,
            'min_supported_version_code' => 10,
            'file_path' => 'releases/pos-1.2.0.apk',
            'file_size' => 1024,
            'sha256' => str_repeat('d', 64),
            'is_active' => true,
        ]);

        $latest = getJson('/api/pos/v1/app-version', $headers)->assertOk();
        expect($latest->json('data.version_name'))->toBe('1.2.0')
            ->and($latest->json('data.min_supported_version_code'))->toBe(10);
    });

    test('endpoint settings hanya membaca dan menolak mutasi kasir', function () {
        $world = posCatalogWorld([
            'require_payment_proof' => true,
            'receipt_header' => 'Kepala Struk',
            'receipt_footer' => 'Terima kasih',
            'rounding_step' => 50,
        ]);
        $headers = posCatalogHeaders($world);

        expect(getJson('/api/pos/v1/settings/payment-proof', $headers)->assertOk()->json('data.require_payment_proof'))->toBeTrue();
        expect(getJson('/api/pos/v1/settings/receipt', $headers)->assertOk()->json('data'))
            ->toMatchArray(['receipt_header' => 'Kepala Struk', 'receipt_footer' => 'Terima kasih', 'rounding_step' => 50]);
        expect(getJson('/api/pos/v1/settings/receipt-components', $headers)->assertOk()->json('data'))
            ->toMatchArray(['header' => true, 'footer' => true, 'payment_proof_notice' => true]);

        $this->putJson('/api/pos/v1/settings/receipt', ['receipt_header' => 'Ubah'], $headers)->assertStatus(405);
        $this->putJson('/api/pos/v1/settings/payment-proof', ['require_payment_proof' => false], $headers)->assertStatus(405);
    });
});
