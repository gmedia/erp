<?php

use App\Http\Middleware\EnsureExternalPortalContext;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employment;
use App\Models\PortalAccount;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('portal');

/**
 * @return array{company: Company, branch: Branch, party: Customer|Supplier, account: PortalAccount}
 */
function portalWorld(string $type = PortalAccount::TYPE_CUSTOMER): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    $party = $type === PortalAccount::TYPE_CUSTOMER
        ? Customer::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id])
        : Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

    $account = PortalAccount::query()->create([
        'company_id' => $company->id,
        'portal_type' => $type,
        'customer_id' => $type === PortalAccount::TYPE_CUSTOMER ? $party->id : null,
        'supplier_id' => $type === PortalAccount::TYPE_SUPPLIER ? $party->id : null,
        'name' => 'Budi Santoso',
        'email' => 'portal-' . uniqid() . '@example.com',
        'password' => 'password',
        'is_active' => true,
    ]);

    return ['company' => $company, 'branch' => $branch, 'party' => $party, 'account' => $account];
}

function enablePortal(Company $company): void
{
    $company->update(['portal_enabled' => true]);
}

function disablePortal(Company $company): void
{
    $company->update(['portal_enabled' => false]);
}

/**
 * @return array<string, string>
 */
function portalBearer(string $token): array
{
    return ['Authorization' => 'Bearer ' . $token];
}

/**
 * @param  array{company: Company, account: PortalAccount}  $world
 */
function portalLogin(array $world, string $password = 'password'): string
{
    return postJson('/api/portal/v1/auth/login', [
        'company_code' => $world['company']->code,
        'email' => $world['account']->email,
        'password' => $password,
    ])->assertOk()->json('access_token');
}

/**
 * Admin back-office internal ber-izin portal di perusahaan tertentu.
 *
 * @param  list<string>  $permissions
 */
function portalAdmin(Company $company, array $permissions = [
    'portal_accounts',
    'portal_accounts.create',
    'portal_accounts.edit',
    'portal_accounts.delete',
]): User
{
    $user = createTestUserWithPermissions($permissions);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $company->id,
        'branch_id' => null,
        'department_id' => null,
        'position_id' => null,
    ]);

    return $user->fresh();
}

describe('login portal & gerbang portal_enabled', function () {
    test('portal nonaktif secara bawaan menolak login', function () {
        $world = portalWorld();

        postJson('/api/portal/v1/auth/login', [
            'company_code' => $world['company']->code,
            'email' => $world['account']->email,
            'password' => 'password',
        ])->assertStatus(403)->assertJsonPath('error_code', 'portal.disabled');
    });

    test('login aktif menerbitkan token terbatas dan mencatat last_login', function () {
        $world = portalWorld();
        enablePortal($world['company']);

        $response = postJson('/api/portal/v1/auth/login', [
            'company_code' => $world['company']->code,
            'email' => $world['account']->email,
            'password' => 'password',
        ])->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('abilities', ['portal:customer'])
            ->assertJsonPath('account.id', $world['account']->id)
            ->assertJsonPath('account.ulid', $world['account']->ulid);

        $token = PersonalAccessToken::findToken($response->json('access_token'));

        expect($token)->not->toBeNull()
            ->and($token->abilities)->toBe(['portal:customer'])
            ->and((int) $token->getAttribute('portal_account_id'))->toBe($world['account']->id);

        $world['account']->refresh();

        expect($world['account']->last_login_at)->not->toBeNull()
            ->and($world['account']->last_login_ip)->not->toBeNull();
    });

    test('kredensial salah, perusahaan tak dikenal, dan akun nonaktif ditolak', function () {
        $world = portalWorld();
        enablePortal($world['company']);

        postJson('/api/portal/v1/auth/login', [
            'company_code' => $world['company']->code,
            'email' => $world['account']->email,
            'password' => 'salah',
        ])->assertStatus(401)->assertJsonPath('error_code', 'portal.invalid_credentials');

        postJson('/api/portal/v1/auth/login', [
            'company_code' => 'PERUSAHAAN-TIDAK-ADA',
            'email' => $world['account']->email,
            'password' => 'password',
        ])->assertStatus(401)->assertJsonPath('error_code', 'portal.invalid_credentials');

        $world['account']->update(['is_active' => false]);

        postJson('/api/portal/v1/auth/login', [
            'company_code' => $world['company']->code,
            'email' => $world['account']->email,
            'password' => 'password',
        ])->assertStatus(403)->assertJsonPath('error_code', 'portal.account_inactive');
    });

    test('menonaktifkan portal memblokir token yang sudah aktif', function () {
        $world = portalWorld();
        enablePortal($world['company']);
        $token = portalLogin($world);

        getJson('/api/portal/v1/auth/me', portalBearer($token))->assertOk();

        disablePortal($world['company']);

        getJson('/api/portal/v1/auth/me', portalBearer($token))
            ->assertStatus(403)->assertJsonPath('error_code', 'portal.disabled');

        expect(PersonalAccessToken::findToken($token))->not->toBeNull();
    });

    test('mengaktifkan portal satu perusahaan tidak membuka perusahaan lain', function () {
        $companyA = portalWorld();
        $companyB = portalWorld();
        enablePortal($companyA['company']);

        $tokenA = portalLogin($companyA);

        postJson('/api/portal/v1/auth/login', [
            'company_code' => $companyB['company']->code,
            'email' => $companyB['account']->email,
            'password' => 'password',
        ])->assertStatus(403)->assertJsonPath('error_code', 'portal.disabled');

        $tokenB = $companyB['account']->createToken('portal:customer', ['portal:customer']);
        $tokenB->accessToken->forceFill(['portal_account_id' => $companyB['account']->id])->save();

        $this->app['auth']->forgetGuards();
        getJson('/api/portal/v1/auth/me', portalBearer($tokenB->plainTextToken))
            ->assertStatus(403)->assertJsonPath('error_code', 'portal.disabled');

        $this->app['auth']->forgetGuards();
        getJson('/api/portal/v1/auth/me', portalBearer($tokenA))->assertOk();
    });

    test('menonaktifkan perusahaan langsung memblokir token portal aktif', function () {
        $world = portalWorld();
        enablePortal($world['company']);
        $token = portalLogin($world);

        getJson('/api/portal/v1/auth/me', portalBearer($token))->assertOk();

        $world['company']->update(['is_active' => false]);

        $this->app['auth']->forgetGuards();

        getJson('/api/portal/v1/auth/me', portalBearer($token))
            ->assertStatus(403)->assertJsonPath('error_code', 'portal.disabled');
    });

    test('logout mencabut token portal saat ini', function () {
        $world = portalWorld();
        enablePortal($world['company']);
        $token = portalLogin($world);

        postJson('/api/portal/v1/auth/logout', [], portalBearer($token))->assertNoContent();

        expect(PersonalAccessToken::findToken($token))->toBeNull();
    });
});

describe('isolasi guard & token', function () {
    test('token portal ditolak 403 di API internal dan POS', function () {
        $world = portalWorld();
        enablePortal($world['company']);
        $token = portalLogin($world);
        $headers = portalBearer($token);

        foreach (['/api/me', '/api/users', '/api/journal-entries', '/api/portal-accounts'] as $path) {
            getJson($path, $headers)
                ->assertStatus(403)
                ->assertJsonPath('error_code', 'portal.token_scope_restricted');
        }

        getJson('/api/pos/v1/profile', $headers)
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.token_scope_restricted');
    });

    test('sesi staf internal dan PAT wildcard ditolak di endpoint portal', function () {
        $world = portalWorld();
        enablePortal($world['company']);
        $staff = portalAdmin($world['company']);

        Sanctum::actingAs($staff, ['*']);

        getJson('/api/portal/v1/auth/me')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'portal.external_account_required');

        $this->app['auth']->forgetGuards();

        $pat = $staff->createToken('internal', ['*']);

        getJson('/api/portal/v1/auth/me', portalBearer($pat->plainTextToken))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'portal.external_account_required');
    });

    test('token portal wajib ber-ability eksplisit, bukan wildcard atau tipe lain', function () {
        $world = portalWorld();
        enablePortal($world['company']);

        $wildcard = $world['account']->createToken('wildcard', ['*']);
        $wildcard->accessToken->forceFill(['portal_account_id' => $world['account']->id])->save();

        getJson('/api/portal/v1/auth/me', portalBearer($wildcard->plainTextToken))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'portal.type_mismatch');

        $this->app['auth']->forgetGuards();

        $mismatch = $world['account']->createToken('mismatch', ['portal:supplier']);
        $mismatch->accessToken->forceFill(['portal_account_id' => $world['account']->id])->save();

        getJson('/api/portal/v1/auth/me', portalBearer($mismatch->plainTextToken))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'portal.type_mismatch');
    });

    test('middleware :customer/:supplier menolak token tipe lain', function () {
        $customerWorld = portalWorld(PortalAccount::TYPE_CUSTOMER);
        $supplierWorld = portalWorld(PortalAccount::TYPE_SUPPLIER);
        enablePortal($customerWorld['company']);
        enablePortal($supplierWorld['company']);

        Route::middleware(['auth:sanctum', EnsureExternalPortalContext::class . ':customer'])
            ->get('/api/portal/v1/__probe-customer', fn () => response()->json(['ok' => true]));
        Route::middleware(['auth:sanctum', EnsureExternalPortalContext::class . ':supplier'])
            ->get('/api/portal/v1/__probe-supplier', fn () => response()->json(['ok' => true]));
        app('router')->getRoutes()->refreshNameLookups();
        app('router')->getRoutes()->refreshActionLookups();

        $customerToken = portalLogin($customerWorld);
        $supplierToken = portalLogin($supplierWorld);

        $this->app['auth']->forgetGuards();
        getJson('/api/portal/v1/__probe-customer', portalBearer($customerToken))->assertOk();

        $this->app['auth']->forgetGuards();
        getJson('/api/portal/v1/__probe-supplier', portalBearer($customerToken))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'portal.type_mismatch');

        $this->app['auth']->forgetGuards();
        getJson('/api/portal/v1/__probe-supplier', portalBearer($supplierToken))->assertOk();

        $this->app['auth']->forgetGuards();
        getJson('/api/portal/v1/__probe-customer', portalBearer($supplierToken))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'portal.type_mismatch');
    });

    test('akun portal dengan pihak lintas perusahaan ditolak saat dipakai', function () {
        $world = portalWorld();
        $other = portalWorld();
        enablePortal($world['company']);
        $token = portalLogin($world);

        Customer::query()->whereKey($world['party']->id)->update(['company_id' => $other['company']->id]);

        getJson('/api/portal/v1/auth/me', portalBearer($token))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'portal.type_mismatch');
    });

    test('invariant model menolak pihak kosong atau lintas perusahaan', function () {
        $world = portalWorld();
        $other = portalWorld();

        expect(fn () => PortalAccount::query()->create([
            'company_id' => $world['company']->id,
            'portal_type' => PortalAccount::TYPE_CUSTOMER,
            'customer_id' => null,
            'supplier_id' => null,
            'name' => 'Tanpa Pihak',
            'email' => 'tanpa-pihak-' . uniqid() . '@example.com',
            'password' => 'password',
        ]))->toThrow(InvalidArgumentException::class);

        expect(fn () => PortalAccount::query()->create([
            'company_id' => $world['company']->id,
            'portal_type' => PortalAccount::TYPE_CUSTOMER,
            'customer_id' => $other['party']->id,
            'supplier_id' => null,
            'name' => 'Pihak Asing',
            'email' => 'pihak-asing-' . uniqid() . '@example.com',
            'password' => 'password',
        ]))->toThrow(InvalidArgumentException::class);
    });
});

describe('siklus hidup akun portal', function () {
    test('akun nonaktif memblokir token yang masih ada', function () {
        $world = portalWorld();
        enablePortal($world['company']);
        $token = portalLogin($world);

        $world['account']->update(['is_active' => false]);

        getJson('/api/portal/v1/auth/me', portalBearer($token))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'portal.account_inactive');

        $world['account']->update(['is_active' => true]);
        $this->app['auth']->forgetGuards();

        getJson('/api/portal/v1/auth/me', portalBearer($token))->assertOk();
    });

    test('admin menonaktifkan akun mencabut seluruh token seketika', function () {
        $world = portalWorld();
        enablePortal($world['company']);
        $token = portalLogin($world);
        $second = portalLogin($world);

        $admin = portalAdmin($world['company']);
        Sanctum::actingAs($admin, ['*']);

        putJson('/api/portal-accounts/' . $world['account']->ulid, ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        expect(PersonalAccessToken::findToken($token))->toBeNull()
            ->and(PersonalAccessToken::findToken($second))->toBeNull();

        $this->app['auth']->forgetGuards();

        getJson('/api/portal/v1/auth/me', portalBearer($token))->assertStatus(401);
    });

    test('reset password oleh admin mencabut token lama', function () {
        $world = portalWorld();
        enablePortal($world['company']);
        $token = portalLogin($world);

        $admin = portalAdmin($world['company']);
        Sanctum::actingAs($admin, ['*']);

        putJson('/api/portal-accounts/' . $world['account']->ulid, ['password' => 'password-baru-123'])
            ->assertOk();

        expect(PersonalAccessToken::findToken($token))->toBeNull();

        $this->app['auth']->forgetGuards();

        postJson('/api/portal/v1/auth/login', [
            'company_code' => $world['company']->code,
            'email' => $world['account']->email,
            'password' => 'password-baru-123',
        ])->assertOk();
    });

    test('menghapus akun portal mencabut seluruh token tersimpan', function () {
        $world = portalWorld();
        enablePortal($world['company']);
        portalLogin($world);
        portalLogin($world);

        expect(PersonalAccessToken::query()->where('portal_account_id', $world['account']->id)->count())->toBe(2);

        $admin = portalAdmin($world['company']);
        Sanctum::actingAs($admin, ['*']);

        deleteJson('/api/portal-accounts/' . $world['account']->ulid)->assertNoContent();

        expect(PersonalAccessToken::query()->where('portal_account_id', $world['account']->id)->count())->toBe(0)
            ->and(PortalAccount::query()->whereKey($world['account']->id)->exists())->toBeFalse();
    });
});

describe('admin back-office & anti-IDOR lintas perusahaan', function () {
    test('admin membuat akun portal customer dan supplier milik perusahaannya', function () {
        $world = portalWorld();
        $admin = portalAdmin($world['company']);
        Sanctum::actingAs($admin, ['*']);

        $customer = Customer::factory()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
        ]);

        postJson('/api/portal-accounts', [
            'portal_type' => PortalAccount::TYPE_CUSTOMER,
            'customer_id' => $customer->id,
            'name' => 'Siti Aminah',
            'email' => 'siti-' . uniqid() . '@example.com',
            'password' => 'password123',
            'is_active' => true,
        ])->assertCreated()
            ->assertJsonPath('data.portal_type', PortalAccount::TYPE_CUSTOMER)
            ->assertJsonPath('data.customer_id', $customer->id)
            ->assertJsonPath('data.ulid', fn ($ulid): bool => is_string($ulid) && strlen($ulid) === 26);

        $supplier = Supplier::factory()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
        ]);

        postJson('/api/portal-accounts', [
            'portal_type' => PortalAccount::TYPE_SUPPLIER,
            'supplier_id' => $supplier->id,
            'name' => 'Agus Wijaya',
            'email' => 'agus-' . uniqid() . '@example.com',
            'password' => 'password123',
            'is_active' => true,
        ])->assertCreated()
            ->assertJsonPath('data.portal_type', PortalAccount::TYPE_SUPPLIER)
            ->assertJsonPath('data.supplier_id', $supplier->id);
    });

    test('provisioning lintas perusahaan dan pihak ganda ditolak 422', function () {
        $world = portalWorld();
        $other = portalWorld();
        $otherSupplier = Supplier::factory()->create(['company_id' => $other['company']->id]);

        $admin = portalAdmin($world['company']);
        Sanctum::actingAs($admin, ['*']);

        $customer = Customer::factory()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
        ]);

        postJson('/api/portal-accounts', [
            'portal_type' => PortalAccount::TYPE_CUSTOMER,
            'customer_id' => $other['party']->id,
            'name' => 'Pihak Asing',
            'email' => 'asing-' . uniqid() . '@example.com',
            'password' => 'password123',
        ])->assertStatus(422)->assertJsonValidationErrors('customer_id');

        postJson('/api/portal-accounts', [
            'portal_type' => PortalAccount::TYPE_SUPPLIER,
            'supplier_id' => $otherSupplier->id,
            'name' => 'Pihak Asing',
            'email' => 'asing-' . uniqid() . '@example.com',
            'password' => 'password123',
        ])->assertStatus(422)->assertJsonValidationErrors('supplier_id');

        $supplier = Supplier::factory()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
        ]);

        postJson('/api/portal-accounts', [
            'portal_type' => PortalAccount::TYPE_CUSTOMER,
            'customer_id' => $customer->id,
            'supplier_id' => $supplier->id,
            'name' => 'Dua Pihak',
            'email' => 'dua-pihak-' . uniqid() . '@example.com',
            'password' => 'password123',
        ])->assertStatus(422)->assertJsonValidationErrors('supplier_id');
    });

    test('daftar akun hanya menampilkan perusahaan aktif', function () {
        $world = portalWorld();
        $other = portalWorld();

        $admin = portalAdmin($world['company']);
        Sanctum::actingAs($admin, ['*']);

        getJson('/api/portal-accounts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $world['account']->ulid)
            ->assertJsonPath('data.0.id', $world['account']->id)
            ->assertJsonPath('meta.company.id', $world['company']->id)
            ->assertJsonPath('meta.company.portal_enabled', false);

        expect($other['account']->company_id)->not->toBe($world['account']->company_id);
    });

    test('meta daftar akun menandai gerbang portal perusahaan aktif', function () {
        $world = portalWorld();
        enablePortal($world['company']);

        $admin = portalAdmin($world['company']);
        Sanctum::actingAs($admin, ['*']);

        getJson('/api/portal-accounts')
            ->assertOk()
            ->assertJsonPath('meta.company.id', $world['company']->id)
            ->assertJsonPath('meta.company.name', $world['company']->name)
            ->assertJsonPath('meta.company.portal_enabled', true);
    });

    test('admin lintas perusahaan tidak dapat show, update, atau destroy via ULID', function () {
        $world = portalWorld();
        $other = portalWorld();

        $admin = portalAdmin($world['company']);
        Sanctum::actingAs($admin, ['*']);

        $ulid = $other['account']->ulid;

        getJson('/api/portal-accounts/' . $ulid)->assertNotFound();
        putJson('/api/portal-accounts/' . $ulid, ['name' => 'Diubah Pihak Lain'])->assertNotFound();
        deleteJson('/api/portal-accounts/' . $ulid)->assertNotFound();

        expect(PortalAccount::query()->whereKey($other['account']->id)->exists())->toBeTrue();
    });

    test('admin menghapus akun portal milik perusahaannya', function () {
        $world = portalWorld();
        $admin = portalAdmin($world['company']);
        Sanctum::actingAs($admin, ['*']);

        deleteJson('/api/portal-accounts/' . $world['account']->ulid)->assertNoContent();

        expect(PortalAccount::query()->whereKey($world['account']->id)->exists())->toBeFalse();
    });
});

describe('penjaga hapus pihak yang masih dipakai portal', function () {
    test('menolak hapus perusahaan yang masih punya akun portal dengan 422', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $other->id]);
        $customer = Customer::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
        ]);

        PortalAccount::query()->create([
            'company_id' => $company->id,
            'portal_type' => PortalAccount::TYPE_CUSTOMER,
            'customer_id' => $customer->id,
            'name' => 'Budi Santoso',
            'email' => 'portal-company-' . uniqid() . '@example.com',
            'password' => 'password',
            'is_active' => true,
        ]);

        Sanctum::actingAs(createTestUserWithPermissions([
            'company', 'company.create', 'company.edit', 'company.delete', 'view_all_companies',
        ]));

        deleteJson('/api/companies/' . $company->ulid)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'company.has_portal_accounts');

        expect(Company::query()->whereKey($company->id)->exists())->toBeTrue();
    });

    test('menolak hapus pelanggan yang masih punya akun portal dengan 422', function () {
        $world = portalWorld();

        Sanctum::actingAs(portalAdmin($world['company'], [
            'customer', 'customer.create', 'customer.edit', 'customer.delete',
        ]));

        deleteJson('/api/customers/' . $world['party']->ulid)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'customer.has_portal_accounts');

        expect(Customer::query()->whereKey($world['party']->id)->exists())->toBeTrue();
    });

    test('menolak hapus pemasok yang masih punya akun portal dengan 422', function () {
        $world = portalWorld(PortalAccount::TYPE_SUPPLIER);

        Sanctum::actingAs(portalAdmin($world['company'], [
            'supplier', 'supplier.create', 'supplier.edit', 'supplier.delete',
        ]));

        deleteJson('/api/suppliers/' . $world['party']->ulid)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'supplier.has_portal_accounts');

        expect(Supplier::query()->whereKey($world['party']->id)->exists())->toBeTrue();
    });
});
