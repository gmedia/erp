<?php

use App\Models\Customer;
use App\Models\CustomerSubscription;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionPlan;
use App\Services\Subscriptions\SubscriptionMrrCalculator;
use Database\Seeders\BranchSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\CustomerCategorySeeder;
use Database\Seeders\ProductCategorySeeder;
use Database\Seeders\SubscriptionDemoSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('subscriptions');

afterAll(fn () => RefreshDatabaseState::$migrated = false);

/** Master minimal yang dibutuhkan seeder; tiap test menyiapkan sendiri (mandiri). */
function seedSubscriptionDemoPrerequisites(): void
{
    seed([BranchSeeder::class, UnitSeeder::class, ProductCategorySeeder::class, CurrencySeeder::class, CustomerCategorySeeder::class]);
}

/** @return list<string> */
function visibleDemoStrings(): array
{
    $strings = [];

    foreach (SubscriptionPlan::query()->get(['code', 'name']) as $plan) {
        array_push($strings, (string) $plan->code, (string) $plan->name);
    }

    foreach (CustomerSubscription::query()->with('customer:id,name,email')->get() as $subscription) {
        array_push($strings, (string) $subscription->subscription_number, (string) $subscription->notes, (string) $subscription->customer->name, (string) $subscription->customer->email);
    }

    foreach (SubscriptionBillingRecord::query()->get(['error_message']) as $record) {
        $strings[] = (string) $record->error_message;
    }

    return $strings;
}

it('mengisi paket, langganan di semua tahap siklus hidup, dan catatan penagihan', function () {
    seedSubscriptionDemoPrerequisites();
    seed(SubscriptionDemoSeeder::class);

    expect(SubscriptionPlan::query()->where('code', 'PLN-PRO-01')->exists())->toBeTrue()
        ->and(CustomerSubscription::query()->where('subscription_number', 'SUB-2026-0001')->exists())->toBeTrue()
        ->and(CustomerSubscription::query()->pluck('status')->unique()->sort()->values()->all())
        ->toBe(['active', 'cancelled', 'draft', 'expired', 'past_due', 'paused', 'trial']);

    $recordStatuses = SubscriptionBillingRecord::query()->pluck('status')->unique()->sort()->values()->all();

    expect($recordStatuses)->toBe(['cancelled', 'overdue', 'paid', 'pending'])
        ->and(SubscriptionBillingRecord::query()->where('status', 'pending')->whereNull('customer_invoice_id')->whereNotNull('error_message')->count())->toBe(1);
});

it('idempoten: seed ulang tidak menggandakan baris', function () {
    seedSubscriptionDemoPrerequisites();
    seed(SubscriptionDemoSeeder::class);

    $tables = ['subscription_plans', 'customer_subscriptions', 'subscription_billing_records', 'customers', 'products'];
    $before = collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();

    seed(SubscriptionDemoSeeder::class);

    $after = collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();

    expect($after)->toBe($before)->and($before['customer_subscriptions'])->toBe(10);
});

it('tanpa penanda demo atau brand pada data yang terlihat pengguna', function () {
    seedSubscriptionDemoPrerequisites();
    seed(SubscriptionDemoSeeder::class);

    foreach (visibleDemoStrings() as $value) {
        expect(strtolower($value))->not->toContain('dummy')
            ->and(strtolower($value))->not->toContain('sample')
            ->and(strtolower($value))->not->toContain('lorem')
            ->and(strtolower($value))->not->toContain('test')
            ->and(strtolower($value))->not->toContain('contoh')
            ->and(strtolower($value))->not->toContain('gmedia');
    }
});

it('tidak membuat faktur atau jurnal dan menghasilkan MRR bulat yang konsisten', function () {
    seedSubscriptionDemoPrerequisites();
    seed(SubscriptionDemoSeeder::class);

    expect(DB::table('customer_invoices')->count())->toBe(0)
        ->and(DB::table('journal_entries')->count())->toBe(0);

    $summary = app(SubscriptionMrrCalculator::class)->summarize(now()->toDateString());

    // active: 3 x 2.500.000 + 750.000 + 30.000.000/12 ; past_due: 2 x 6.750.000/3
    expect($summary['recurring'][0]['mrr'])->toBe('15250000.00')
        ->and($summary['recurring'][0]['arr'])->toBe('183000000.00')
        ->and($summary['revenue_subscribers'])->toBe(4)
        ->and($summary['counts']['trial'])->toBe(2);
});

it('memakai ulang pelanggan aktif yang sudah ada tanpa membengkakkan daftar pelanggan', function () {
    seedSubscriptionDemoPrerequisites();
    $existing = Customer::factory()->count(3)->create(['status' => 'active']);
    $before = Customer::query()->count();

    seed(SubscriptionDemoSeeder::class);

    expect(Customer::query()->count())->toBe($before)
        ->and(CustomerSubscription::query()->count())->toBe(10)
        ->and(CustomerSubscription::query()->pluck('customer_id')->unique()->diff($existing->pluck('id'))->isEmpty())->toBeTrue();
});
