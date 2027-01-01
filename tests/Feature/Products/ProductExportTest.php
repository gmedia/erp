<?php

use App\Exports\ProductExport;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariantGroup;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('products');

describe('ProductExport', function () {

    test('query applies search filter across code, name and description fields', function () {
        Product::factory()->create(['code' => 'ABC-123', 'name' => 'Widget', 'description' => 'A small widget']);
        Product::factory()->create(['code' => 'XYZ-789', 'name' => 'Gadget', 'description' => 'A large gadget']);

        $export = new ProductExport(['search' => 'widg']);
        $results = $export->query()->get();

        expect($results)->toHaveCount(1)
            ->and($results->first()->name)->toBe('Widget');

        $export = new ProductExport(['search' => '789']);
        $results = $export->query()->get();

        expect($results)->toHaveCount(1)
            ->and($results->first()->code)->toBe('XYZ-789');
    });

    test('query applies category filter', function () {
        $cat1 = ProductCategory::factory()->create();
        $cat2 = ProductCategory::factory()->create();

        Product::factory()->create(['product_category_id' => $cat1->id]);
        Product::factory()->create(['product_category_id' => $cat2->id]);

        $export = new ProductExport(['product_category_id' => $cat1->id]);
        $results = $export->query()->get();

        expect($results)->toHaveCount(1)
            ->and($results->first()->product_category_id)->toBe($cat1->id);
    });

    test('query applies unit filter', function () {
        $unit1 = Unit::factory()->create();
        $unit2 = Unit::factory()->create();

        Product::factory()->create(['unit_id' => $unit1->id]);
        Product::factory()->create(['unit_id' => $unit2->id]);

        $export = new ProductExport(['unit_id' => $unit1->id]);
        $results = $export->query()->get();

        expect($results)->toHaveCount(1)
            ->and($results->first()->unit_id)->toBe($unit1->id);
    });

    test('query applies branch filter', function () {
        $branch1 = Branch::factory()->create();
        $branch2 = Branch::factory()->create();

        Product::factory()->create(['branch_id' => $branch1->id]);
        Product::factory()->create(['branch_id' => $branch2->id]);

        $export = new ProductExport(['branch_id' => $branch1->id]);
        $results = $export->query()->get();

        expect($results)->toHaveCount(1)
            ->and($results->first()->branch_id)->toBe($branch1->id);
    });

    test('query applies type filter', function () {
        Product::factory()->create(['type' => 'finished_good']);
        Product::factory()->create(['type' => 'raw_material']);

        $export = new ProductExport(['type' => 'finished_good']);
        $results = $export->query()->get();

        expect($results)->toHaveCount(1)
            ->and($results->first()->type)->toBe('finished_good');
    });

    test('query applies status filter', function () {
        Product::factory()->create(['status' => 'active']);
        Product::factory()->create(['status' => 'inactive']);

        $export = new ProductExport(['status' => 'active']);
        $results = $export->query()->get();

        expect($results)->toHaveCount(1)
            ->and($results->first()->status)->toBe('active');
    });

    test('map transforms product data correctly', function () {
        $category = ProductCategory::factory()->create(['name' => 'Electronics']);
        $unit = Unit::factory()->create(['name' => 'Pcs']);

        $product = Product::factory()->create([
            'code' => 'P-001',
            'name' => 'Smartphone',
            'type' => 'finished_good',
            'product_category_id' => $category->id,
            'unit_id' => $unit->id,
            'cost' => 500.00,
            'selling_price' => 750.00,
            'status' => 'active',
            'created_at' => '2023-01-01 10:00:00',
        ]);

        $export = new ProductExport([]);
        $mapped = $export->map($product);

        expect($mapped)->toBe([
            $product->id,
            'P-001',
            'Smartphone',
            'finished_good',
            'Electronics',
            'Pcs',
            500.0,
            750.0,
            'active',
            '2023-01-01T10:00:00+00:00',
            null,
            null,
            null,
        ]);
    });

    test('map exports variant group, code prefix, and readable attributes for variants', function () {
        $category = ProductCategory::factory()->create(['name' => 'Apparel']);
        $unit = Unit::factory()->create(['name' => 'Pcs']);
        $company = Company::factory()->create();

        $group = ProductVariantGroup::query()->create([
            'company_id' => $company->id,
            'name' => 'Kaos Polos',
            'code_prefix' => 'KAOS',
            'options' => [
                ['name' => 'Ukuran', 'values' => ['S', 'M']],
                ['name' => 'Warna', 'values' => ['Hitam', 'Putih']],
            ],
        ]);

        $variant = Product::factory()->create([
            'company_id' => $company->id,
            'code' => 'KAOS-M-PUT',
            'name' => 'Kaos Polos - M / Putih',
            'type' => 'purchased_good',
            'product_category_id' => $category->id,
            'unit_id' => $unit->id,
            'cost' => 35000,
            'selling_price' => 60000,
            'status' => 'active',
            'created_at' => '2026-01-10 08:00:00',
        ]);
        $variant->forceFill([
            'variant_group_id' => $group->id,
            'variant_values' => ['M', 'Putih'],
            'variant_key' => 'dummy-key',
        ])->save();

        $specialGroup = ProductVariantGroup::query()->create([
            'company_id' => $company->id,
            'name' => 'Sepatu: Lari',
            'code_prefix' => 'SPT',
            'options' => [
                ['name' => 'Size:EU', 'values' => ['42 | Wide']],
            ],
        ]);
        $specialVariant = Product::factory()->create([
            'company_id' => $company->id,
            'code' => 'SPT-42',
            'name' => 'Sepatu: Lari - 42',
            'product_category_id' => $category->id,
            'unit_id' => $unit->id,
        ]);
        $specialVariant->forceFill([
            'variant_group_id' => $specialGroup->id,
            'variant_values' => ['42 | Wide'],
            'variant_key' => 'dummy-key-2',
        ])->save();

        $export = new ProductExport(['company_id' => $company->id]);
        $rows = $export->query()->get()->keyBy('code');

        expect($export->map($rows['KAOS-M-PUT']))->toBe([
            $variant->id,
            'KAOS-M-PUT',
            'Kaos Polos - M / Putih',
            'purchased_good',
            'Apparel',
            'Pcs',
            35000.0,
            60000.0,
            'active',
            '2026-01-10T08:00:00+00:00',
            'Kaos Polos',
            'KAOS',
            'Ukuran: M | Warna: Putih',
        ])->and($export->map($rows['SPT-42'])[12])->toBe('{"Size:EU":"42 | Wide"}');
    });

    test('headings returns correct array', function () {
        $export = new ProductExport([]);
        expect($export->headings())->toBe([
            'ID',
            'Code',
            'Name',
            'Type',
            'Category',
            'Unit',
            'Cost',
            'Selling Price',
            'Status',
            'Created At',
            'Variant Group',
            'Variant Group Code',
            'Variant Attributes',
        ]);
    });
});
