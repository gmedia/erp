<?php

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Models\TaxGroup;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/*
 * Nama, kode, dan email data master cukup unik di dalam satu perusahaan (#1947). Baris tanpa perusahaan dihitung milik
 * perusahaan default, kecuali produk: produk tanpa perusahaan dipakai bersama semua perusahaan.
 */
uses(RefreshDatabase::class)->group('company-scope');

/**
 * @return array{path: string, model: class-string<Model>, permission: string, payload: array<string, mixed>}
 */
function mucModule(string $module, Company $company): array
{
    $branchId = fn (): int => (int) Branch::factory()->create(['company_id' => $company->id])->id;

    return match ($module) {
        'branches' => ['path' => 'branches', 'model' => Branch::class, 'permission' => 'branch', 'payload' => []],
        'products' => ['path' => 'products', 'model' => Product::class, 'permission' => 'product', 'payload' => [
            'name' => 'Meja Kerja Kayu Jati',
            'type' => 'finished_good',
            'product_category_id' => ProductCategory::factory()->create()->id,
            'unit_id' => Unit::factory()->create()->id,
            'cost' => 750000,
            'selling_price' => 1250000,
            'billing_model' => 'one_time',
            'status' => 'active',
        ]],
        'assets' => ['path' => 'assets', 'model' => Asset::class, 'permission' => 'asset', 'payload' => [
            'asset_code' => fake()->unique()->bothify('FA-######'),
            'name' => 'Laptop Operasional',
            'asset_category_id' => AssetCategory::factory()->create()->id,
            'branch_id' => $branchId(),
            'purchase_date' => '2026-01-15',
            'purchase_cost' => 15000000,
            'currency' => 'IDR',
            'status' => 'active',
            'depreciation_method' => 'straight_line',
        ]],
        'customers' => ['path' => 'customers', 'model' => Customer::class, 'permission' => 'customer', 'payload' => [
            'name' => 'PT Cahaya Nusantara',
            'address' => 'Jl. Merdeka No. 10',
            'branch_id' => $branchId(),
            'category_id' => CustomerCategory::factory()->create()->id,
            'status' => 'active',
        ]],
        'suppliers' => ['path' => 'suppliers', 'model' => Supplier::class, 'permission' => 'supplier', 'payload' => [
            'name' => 'CV Sumber Makmur',
            'branch_id' => $branchId(),
            'category_id' => SupplierCategory::factory()->create()->id,
            'status' => 'active',
        ]],
        'tax-groups' => ['path' => 'tax-groups', 'model' => TaxGroup::class, 'permission' => 'tax_master', 'payload' => [
            'name' => 'PPN Standar',
            'tax_category' => 'vat',
            'is_active' => true,
        ]],
    };
}

function mucActAs(Company $company, string $permission): void
{
    Sanctum::actingAs(createCompanyUser($company, [$permission, "{$permission}.create", "{$permission}.edit"]));
}

/**
 * Baris lama tanpa perusahaan; write-hook model selalu mengisi `company_id`, jadi dikosongkan langsung di tabel.
 */
function mucWithoutCompany(Model $record): Model
{
    DB::table($record->getTable())->where('id', $record->getKey())->update(['company_id' => null]);

    return $record->refresh();
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
});

dataset('master uniques', [
    'nama cabang' => ['branches', 'name', 'Cabang Jakarta', 'Cabang Bogor'],
    'kode produk' => ['products', 'code', 'FG-0001', 'FG-0002'],
    'kode aset' => ['assets', 'asset_code', 'FA-000001', 'FA-000002'],
    'barcode aset' => ['assets', 'barcode', '8991234567890', '8991234567891'],
    'email pelanggan' => ['customers', 'email', 'pembelian@perusahaan.contoh', 'keuangan@perusahaan.contoh'],
    'email pemasok' => ['suppliers', 'email', 'penjualan@perusahaan.contoh', 'gudang@perusahaan.contoh'],
    'kode grup pajak' => ['tax-groups', 'code', 'PPN-STD', 'PPN-JASA'],
]);

test('nilai yang sama diterima di perusahaan lain dan tetap ditolak di perusahaan yang sama', function (
    string $module,
    string $column,
    string $value,
    string $otherValue,
) {
    ['path' => $path, 'model' => $model, 'permission' => $permission, 'payload' => $payloadA] = mucModule($module, $this->companyA);
    $payloadB = mucModule($module, $this->companyB)['payload'];

    mucActAs($this->companyA, $permission);
    postJson("/api/{$path}", [...$payloadA, $column => $value])->assertCreated();
    postJson("/api/{$path}", [...$payloadA, 'asset_code' => 'FA-000009', $column => $value])
        ->assertUnprocessable()->assertJsonValidationErrors($column);

    mucActAs($this->companyB, $permission);
    postJson("/api/{$path}", [...$payloadB, $column => $value])->assertCreated();
    postJson("/api/{$path}", [...$payloadB, 'asset_code' => 'FA-000009', $column => $value])
        ->assertUnprocessable()->assertJsonValidationErrors($column);

    // Ubah: nilai sendiri boleh dikirim ulang, nilai milik baris lain di perusahaan yang sama ditolak.
    postJson("/api/{$path}", [...$payloadB, 'asset_code' => 'FA-000010', $column => $otherValue])->assertCreated();
    $other = $model::query()->where('company_id', $this->companyB->id)->where($column, $otherValue)->sole();
    putJson("/api/{$path}/{$other->ulid}", [$column => $otherValue])->assertOk();
    putJson("/api/{$path}/{$other->ulid}", [$column => $value])->assertUnprocessable()->assertJsonValidationErrors($column);

    expect($model::query()->where($column, $value)->orderBy('company_id')->pluck('company_id')->all())
        ->toBe([$this->companyA->id, $this->companyB->id]);
})->with('master uniques');

test('baris tanpa perusahaan dihitung milik perusahaan default', function (string $module, string $column, string $value) {
    ['path' => $path, 'model' => $model, 'permission' => $permission, 'payload' => $payloadA] = mucModule($module, $this->companyA);
    $legacy = mucWithoutCompany($model::factory()->create([$column => $value]));

    mucActAs($this->companyA, $permission);
    postJson("/api/{$path}", [...$payloadA, $column => $value])->assertUnprocessable()->assertJsonValidationErrors($column);
    putJson("/api/{$path}/{$legacy->ulid}", [$column => $value])->assertOk();

    mucActAs($this->companyB, $permission);
    postJson("/api/{$path}", [...mucModule($module, $this->companyB)['payload'], $column => $value])->assertCreated();
})->with([
    'nama cabang' => ['branches', 'name', 'Cabang Jakarta'],
    'kode aset' => ['assets', 'asset_code', 'FA-000001'],
    'barcode aset' => ['assets', 'barcode', '8991234567890'],
    'email pelanggan' => ['customers', 'email', 'pembelian@perusahaan.contoh'],
    'email pemasok' => ['suppliers', 'email', 'penjualan@perusahaan.contoh'],
    'kode grup pajak' => ['tax-groups', 'code', 'PPN-STD'],
]);

test('kode produk bersama tidak boleh sama dengan produk perusahaan mana pun', function () {
    $shared = mucWithoutCompany(Product::factory()->create(['code' => 'RM-0001', 'branch_id' => null]));
    Product::factory()->create(['code' => 'FG-0002', 'company_id' => $this->companyB->id, 'branch_id' => null]);
    $payload = mucModule('products', $this->companyB)['payload'];

    foreach ([$this->companyA, $this->companyB] as $company) {
        mucActAs($company, 'product');
        postJson('/api/products', [...$payload, 'code' => 'RM-0001'])->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    $ownB = Product::query()->where('code', 'FG-0002')->sole();
    putJson("/api/products/{$ownB->ulid}", ['code' => 'RM-0001'])->assertUnprocessable()->assertJsonValidationErrors('code');

    // Produk bersama diubah lewat perusahaan default, tetapi kodenya dibandingkan dengan produk semua perusahaan.
    mucActAs($this->companyA, 'product');
    putJson("/api/products/{$shared->ulid}", ['code' => 'FG-0002'])->assertUnprocessable()->assertJsonValidationErrors('code');
    putJson("/api/products/{$shared->ulid}", ['code' => 'RM-0001'])->assertOk();
    postJson('/api/products', [...$payload, 'code' => 'FG-0002'])->assertCreated();
});

test('perusahaan yang masih punya data master tidak bisa dihapus', function (string $model) {
    // Tanpa penjagaan ini FK SET NULL menjadikan produknya produk bersama walau kodenya sudah dipakai perusahaan lain.
    $record = $model::factory()->create(['company_id' => $this->companyB->id]);
    Sanctum::actingAs(createCompanyUser($this->companyA, ['company', 'company.delete', 'view_all_companies']));

    deleteJson("/api/companies/{$this->companyB->ulid}")
        ->assertUnprocessable()->assertJsonPath('error_code', 'company.has_master_data');
    expect($record->fresh()->company_id)->toBe($this->companyB->id);

    $record->forceDelete();
    deleteJson("/api/companies/{$this->companyB->ulid}")->assertNoContent();
})->with([Product::class, Asset::class, Customer::class, Supplier::class, TaxGroup::class]);
