<?php

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\DeliveryOrder;
use App\Models\SalesOrder;
use Database\Seeders\CustomerCategorySeeder;
use Database\Seeders\DemoWmsBinWaveSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class)->group('customer-categories');

describe('Data demo kategori pelanggan realistis (#2162)', function () {
    test('factory kategori membuat nama unik tanpa potongan lorem', function () {
        $names = CustomerCategory::factory()->count(25)->create()->pluck('name');

        expect($names->unique())->toHaveCount(25);

        foreach ($names as $name) {
            expect($name)->toMatch('/^Kategori \d{5,6}$/')
                ->not->toMatch('/\b(ut|aut|et|sed|qui|quia|sit|eos|amet|lorem|ipsum|dolor|sample|dummy|test|contoh)\b/i');
        }
    });

    test('factory pelanggan memakai ulang kategori yang sudah di-seed', function () {
        $this->seed(CustomerCategorySeeder::class);
        $categoryIds = CustomerCategory::query()->orderBy('id')->pluck('id')->all();

        $customer = Customer::factory()->create();

        expect(CustomerCategory::query()->orderBy('id')->pluck('id')->all())->toBe($categoryIds)
            ->and($customer->category_id)->toBeIn($categoryIds)
            ->and($customer->email)->toStartWith('pelanggan-')->toEndWith('@example.com');
    });

    test('factory pelanggan membuat satu kategori saja bila tabel kategori kosong', function () {
        $customers = Customer::factory()->count(3)->create();

        expect(CustomerCategory::query()->count())->toBe(1)
            ->and($customers->pluck('category_id')->unique()->all())->toBe([CustomerCategory::query()->value('id')]);
    });

    test('seeder WMS memberi pelanggan cadangan kategori resmi tanpa menambah kategori', function () {
        $this->seed(CustomerCategorySeeder::class);
        $officialNames = CustomerCategory::query()->orderBy('id')->pluck('name')->all();

        (new DemoWmsBinWaveSeeder)->run();
        (new DemoWmsBinWaveSeeder)->run();

        $customer = Customer::query()->where('email', 'pelanggan.gudang@example.com')->sole();

        expect(CustomerCategory::query()->orderBy('id')->pluck('name')->all())->toBe($officialNames)
            ->and($customer->category->name)->toBe('Reseller')
            ->and($customer->notes)->toBeNull();
    });

    test('seeder WMS memakai ulang pelanggan yang pindah cabang saat tahun berganti', function () {
        $this->travelTo(Carbon::parse('2026-06-15 09:00:00'));
        (new DemoWmsBinWaveSeeder)->run();

        $customer = Customer::query()->where('email', 'pelanggan.gudang@example.com')->sole();
        $demoBranchId = $customer->branch_id;
        $customer->update([
            'name' => 'Toko Sinar Jaya Abadi',
            'branch_id' => Branch::factory()->create(['company_id' => $customer->company_id])->id,
            'status' => 'inactive',
        ]);

        // Nomor wave dan surat jalan memuat tahun, jadi tahun baru melewati jalur pembuatan pesanan lagi.
        $this->travelTo(Carbon::parse('2027-06-15 09:00:00'));
        (new DemoWmsBinWaveSeeder)->run();

        $customer = Customer::query()->where('email', 'pelanggan.gudang@example.com')->sole();

        expect($customer->branch_id)->toBe($demoBranchId)
            ->and($customer->status)->toBe('active')
            ->and($customer->name)->toBe('Toko Sinar Jaya Abadi')
            ->and(SalesOrder::query()->orderBy('id')->pluck('customer_id')->all())->toBe([$customer->id, $customer->id])
            ->and(DeliveryOrder::query()->with('fiscalYear')->orderBy('id')->get()->pluck('fiscalYear.name')->all())
            ->toBe(['2026', '2027']);
    });
});
