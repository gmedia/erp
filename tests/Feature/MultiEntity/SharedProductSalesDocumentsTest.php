<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/*
 * Penawaran dan pesanan penjualan memakai aturan kepemilikan produk yang sama (#2007): produk bersama (tanpa perusahaan
 * dan cabang) boleh dipakai semua perusahaan, produk milik perusahaan lain ditolak 403.
 */
uses(RefreshDatabase::class)->group('multi-entity');

/**
 * Produk tanpa perusahaan; write-hook model selalu mengisi `company_id`, jadi dikosongkan langsung di tabel.
 */
function spsProductWithoutCompany(?Branch $branch = null): Product
{
    $product = Product::factory()->create(['branch_id' => $branch?->id]);
    DB::table('products')->where('id', $product->id)->update(['company_id' => null]);

    return $product->refresh();
}

/**
 * @return array<string, mixed>
 */
function spsLines(Product $product): array
{
    return ['items' => [[
        'item_type' => 'stockable',
        'product_id' => $product->id,
        'quantity' => 2,
        'unit_price' => 150000,
    ]]];
}

/**
 * @return array<string, mixed>
 */
function spsPayload(string $path, Branch $branch, Product $product): array
{
    return [
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
        'branch_id' => $branch->id,
        ($path === 'sales-orders' ? 'order_date' : 'quotation_date') => '2026-06-01',
        ...spsLines($product),
    ];
}

function spsActAs(Company $company): void
{
    Sanctum::actingAs(createCompanyUser($company, [
        'sales_quotation', 'sales_quotation.create', 'sales_quotation.edit', 'sales_quotation.approve', 'sales_quotation.convert',
        'sales_order', 'sales_order.create', 'sales_order.edit',
    ]));
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
});

dataset('sales documents', [
    'penawaran' => ['sales-quotations', SalesQuotation::class],
    'pesanan' => ['sales-orders', SalesOrder::class],
]);

test('produk bersama bisa dipakai semua perusahaan saat membuat dan mengubah dokumen', function (string $path) {
    $shared = spsProductWithoutCompany();

    foreach ([[$this->companyA, $this->branchA], [$this->companyB, $this->branchB]] as [$company, $branch]) {
        $own = Product::factory()->create(['branch_id' => $branch->id]);
        spsActAs($company);

        postJson("/api/{$path}", spsPayload($path, $branch, $shared))
            ->assertCreated()
            ->assertJsonPath('data.company.id', $company->id)
            ->assertJsonPath('data.items.0.product_id', $shared->id);

        // Dokumen awalnya tanpa produk bersama, jadi yang diuji bukan pengecualian untuk baris yang sudah tersimpan.
        $ulid = postJson("/api/{$path}", spsPayload($path, $branch, $own))->assertCreated()->json('data.ulid');
        putJson("/api/{$path}/{$ulid}", spsLines($shared))
            ->assertOk()
            ->assertJsonPath('data.items.0.product_id', $shared->id);
    }
})->with('sales documents');

test('produk milik perusahaan lain tetap ditolak dan dokumennya tidak berubah', function (string $path, string $model) {
    $own = Product::factory()->create(['branch_id' => $this->branchB->id]);
    $foreign = Product::factory()->create(['company_id' => $this->companyA->id, 'branch_id' => null]);
    spsActAs($this->companyB);
    $ulid = postJson("/api/{$path}", spsPayload($path, $this->branchB, $own))->assertCreated()->json('data.ulid');

    postJson("/api/{$path}", spsPayload($path, $this->branchB, $foreign))
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    putJson("/api/{$path}/{$ulid}", spsLines($foreign))
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    expect($model::query()->sole()->items()->pluck('product_id')->all())->toBe([$own->id]);
})->with('sales documents');

test('produk tanpa perusahaan yang terikat cabang hanya dipakai perusahaan cabang itu', function (string $path) {
    $product = spsProductWithoutCompany($this->branchB);

    spsActAs($this->companyB);
    postJson("/api/{$path}", spsPayload($path, $this->branchB, $product))->assertCreated();

    spsActAs($this->companyA);
    postJson("/api/{$path}", spsPayload($path, $this->branchA, $product))
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
})->with('sales documents');

test('pesanan hasil konversi penawaran dengan produk bersama tetap bisa diubah perusahaan kedua', function () {
    $shared = spsProductWithoutCompany();
    $otherShared = spsProductWithoutCompany();
    $foreign = Product::factory()->create(['company_id' => $this->companyA->id, 'branch_id' => null]);
    spsActAs($this->companyB);

    $quotation = postJson('/api/sales-quotations', spsPayload('sales-quotations', $this->branchB, $shared))->assertCreated()->json('data.ulid');
    postJson("/api/sales-quotations/{$quotation}/approve")->assertOk();
    $order = postJson("/api/sales-quotations/{$quotation}/convert-to-order")
        ->assertCreated()
        ->assertJsonPath('data.company.id', $this->companyB->id)
        ->assertJsonPath('data.items.0.product_id', $shared->id)
        ->json('data.ulid');

    foreach ([$shared, $otherShared] as $product) {
        putJson("/api/sales-orders/{$order}", spsLines($product))
            ->assertOk()
            ->assertJsonPath('data.items.0.product_id', $product->id);
    }

    putJson("/api/sales-orders/{$order}", spsLines($foreign))
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});
