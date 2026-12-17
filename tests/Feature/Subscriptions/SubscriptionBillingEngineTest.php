<?php

use App\Actions\Subscriptions\GenerateSubscriptionInvoiceAction;
use App\Actions\Subscriptions\RecognizeDeferredSubscriptionRevenueAction;
use App\Actions\Subscriptions\RunSubscriptionBillingAction;
use App\Actions\Subscriptions\SyncOverdueSubscriptionInvoicesAction;
use App\Exceptions\ApiErrorException;
use App\Jobs\Subscriptions\RunSubscriptionBillingBatchJob;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\Department;
use App\Models\DocumentSequence;
use App\Models\Employment;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\PeriodClosing;
use App\Models\Setting;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionRevenueSchedule;
use App\Models\TaxDocumentLine;
use App\Models\TaxGroup;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\User;
use App\Services\Subscriptions\SubscriptionAccountResolver;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\artisan;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('subscriptions');

afterAll(fn () => RefreshDatabaseState::$migrated = false);

/*
 * Mesin penagihan langganan (T4A-PR2b, #1090). Setiap test membangun COA, tahun fiskal, pajak, dan langganannya sendiri.
 */

/**
 * @return array{company: Company, branch: Branch, fiscal_year: FiscalYear, coa: CoaVersion, ar: Account, revenue: Account, deferred: Account, ppn: Account, group: TaxGroup, rule: TaxRule}
 */
function billingWorld(string $year = '2028'): array
{
    // Perusahaan default: pengguna tanpa employment ber-resolusi ke sini (T4D-PR3b, #1121).
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $fiscalYear = FiscalYear::factory()->create(['name' => $year, 'start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31", 'status' => 'open']);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    $account = fn (string $code, string $type, string $normal) => Account::factory()->create([
        'coa_version_id' => $coa->id, 'code' => $code, 'name' => "Akun {$code}", 'type' => $type, 'normal_balance' => $normal, 'is_active' => true,
    ]);

    $ar = $account('11200', 'asset', 'debit');
    $revenue = $account('41200', 'revenue', 'credit');
    $deferred = $account('21310', 'liability', 'credit');
    $ppn = $account('21500', 'liability', 'credit');

    Setting::query()->updateOrCreate(['key' => 'subscription_revenue_account_id'], ['group' => 'accounting', 'value' => (string) $revenue->id, 'type' => 'string']);
    Setting::query()->updateOrCreate(['key' => 'subscription_deferred_revenue_account_id'], ['group' => 'accounting', 'value' => (string) $deferred->id, 'type' => 'string']);

    $group = TaxGroup::factory()->create(['company_id' => $company->id, 'tax_category' => 'vat']);
    $rule = TaxRule::factory()->create([
        'company_id' => $company->id, 'tax_group_id' => $group->id, 'tax_type' => 'ppn_output', 'rate_percent' => '11.0000',
        'dpp_multiplier' => '1.00000000', 'is_inclusive' => false, 'is_withholding' => false, 'account_id' => $ppn->id,
        'effective_from' => "{$year}-01-01", 'effective_to' => null,
    ]);

    return [
        'company' => $company, 'branch' => $branch, 'fiscal_year' => $fiscalYear, 'coa' => $coa, 'ar' => $ar,
        'revenue' => $revenue, 'deferred' => $deferred, 'ppn' => $ppn, 'group' => $group, 'rule' => $rule,
    ];
}

function billingPlan(array $world, array $overrides = []): SubscriptionPlan
{
    return SubscriptionPlan::factory()->create([
        'company_id' => $world['company']->id,
        'billing_interval' => 'monthly',
        'billing_interval_count' => 1,
        'is_proratable' => true,
        'is_active' => true,
        'price' => '1000000.00',
        'tax_group_id' => $world['group']->id,
        ...$overrides,
    ]);
}

function billingSubscription(array $world, SubscriptionPlan $plan, array $overrides = []): CustomerSubscription
{
    return CustomerSubscription::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $world['branch']->id])->id,
        'subscription_plan_id' => $plan->id,
        'subscription_number' => 'SUB-' . random_int(100000, 999999),
        'status' => 'active',
        'quantity' => '1.00',
        'unit_price' => (string) $plan->price,
        'start_date' => '2028-03-01',
        'end_date' => null,
        'next_billing_date' => '2028-03-01',
        'auto_post_invoice' => true,
        'recognize_deferred_revenue' => false,
        'notes' => null,
        ...$overrides,
    ]);
}

function billingActor(array $permissions = ['subscription', 'subscription.run_billing'], ?Branch $branch = null): User
{
    $user = createTestUserWithPermissions($permissions);

    if ($branch !== null) {
        Employment::factory()->create(['employee_id' => $user->employee->id, 'company_id' => $branch->company_id, 'branch_id' => $branch->id, 'is_current' => true]);
    }

    Sanctum::actingAs($user, ['*']);

    return $user;
}

function bill(CustomerSubscription $subscription): SubscriptionBillingRecord
{
    return app(GenerateSubscriptionInvoiceAction::class)->execute($subscription->fresh())->record;
}

function journalLines(int $journalEntryId): array
{
    return DB::table('journal_entry_lines')
        ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
        ->where('journal_entry_id', $journalEntryId)
        ->get(['accounts.code', 'journal_entry_lines.debit', 'journal_entry_lines.credit', 'journal_entry_lines.department_id'])
        ->map(fn ($row) => ['code' => $row->code, 'debit' => number_format((float) $row->debit, 2, '.', ''), 'credit' => number_format((float) $row->credit, 2, '.', ''), 'department_id' => $row->department_id])
        ->all();
}

// ---------------------------------------------------------------------------------------------
// Idempotensi + paritas pajak
// ---------------------------------------------------------------------------------------------

it('menerbitkan satu faktur per periode walau dijalankan dua kali (idempoten) dan memajukan siklus', function () {
    $world = billingWorld();
    $subscription = billingSubscription($world, billingPlan($world));

    $first = app(GenerateSubscriptionInvoiceAction::class)->execute($subscription->fresh());
    $stale = app(GenerateSubscriptionInvoiceAction::class)->execute($subscription);

    expect($first->created)->toBeTrue()
        ->and($stale->created)->toBeFalse()
        ->and($stale->record->id)->toBe($first->record->id)
        ->and(CustomerInvoice::query()->count())->toBe(1)
        ->and(SubscriptionBillingRecord::query()->count())->toBe(1)
        ->and($first->record->idempotency_key)->toBe("sub:{$subscription->id}:2028-03-01:2028-03-31:recurring")
        ->and($subscription->fresh()->next_billing_date->toDateString())->toBe('2028-04-01')
        ->and($first->record->customer_invoice_id)->not->toBeNull();
});

it('mengisi tax_percent dari PPN keluaran sebelum sinkron pajak sehingga item, header, dan document_tax_lines identik', function () {
    $world = billingWorld();
    $subscription = billingSubscription($world, billingPlan($world, ['price' => '1000000.00']));

    $record = bill($subscription);
    $invoice = CustomerInvoice::query()->with('items', 'taxDocumentLines')->findOrFail($record->customer_invoice_id);
    $item = $invoice->items->first();
    $taxLine = $invoice->taxDocumentLines->first();

    expect((string) $item->tax_percent)->toBe('11.00')
        ->and((string) $invoice->subtotal)->toBe('1000000.00')
        ->and((string) $invoice->tax_amount)->toBe('110000.00')
        ->and((string) $invoice->grand_total)->toBe('1110000.00')
        ->and((string) $item->line_total)->toBe((string) $invoice->grand_total)
        ->and($invoice->taxDocumentLines)->toHaveCount(1)
        ->and((string) $taxLine->tax_amount)->toBe((string) $invoice->tax_amount)
        ->and((string) $taxLine->base_amount)->toBe((string) $invoice->subtotal)
        ->and((string) $record->tax_amount)->toBe('110000.00')
        ->and((string) $record->total)->toBe('1110000.00')
        ->and($invoice->invoice_number)->toStartWith('INV-2028-');
});

it('menghitung prorata hari periode terakhir dengan BCMath dan kunci idempotensi bertipe prorated', function () {
    $world = billingWorld();
    $subscription = billingSubscription($world, billingPlan($world, ['price' => '3100000.00', 'tax_group_id' => null]), [
        'unit_price' => '3100000.00',
        'end_date' => '2028-03-10',
    ]);

    $record = bill($subscription);

    // 10 dari 31 hari: 3.100.000 x 10 / 31 = 1.000.000,00
    expect((string) $record->amount)->toBe('1000000.00')
        ->and((string) $record->prorated_amount)->toBe('1000000.00')
        ->and($record->idempotency_key)->toBe("sub:{$subscription->id}:2028-03-01:2028-03-10:prorated")
        ->and($subscription->fresh()->status)->toBe('expired');
});

it('menolak penagihan langganan berstatus tidak ditagih tanpa membuat faktur', function () {
    $world = billingWorld();
    $subscription = billingSubscription($world, billingPlan($world), ['status' => 'paused']);

    expect(fn () => app(GenerateSubscriptionInvoiceAction::class)->execute($subscription))->toThrow(ApiErrorException::class);
    expect(CustomerInvoice::query()->count())->toBe(0);
});

// ---------------------------------------------------------------------------------------------
// Auto-post + Faktur Pajak bersyarat
// ---------------------------------------------------------------------------------------------

it('auto-post memposting jurnal AR seimbang ke 41200 dan PPN; tanpa auto-post faktur tetap draf', function () {
    $world = billingWorld();
    $plan = billingPlan($world);
    $posted = bill(billingSubscription($world, $plan, ['auto_post_invoice' => true]));
    $draft = bill(billingSubscription($world, $plan, ['auto_post_invoice' => false]));

    $invoice = CustomerInvoice::query()->findOrFail($posted->customer_invoice_id);
    $lines = journalLines((int) $invoice->journal_entry_id);

    expect($invoice->status)->toBe('sent')
        ->and($lines)->toContain(['code' => '11200', 'debit' => '1110000.00', 'credit' => '0.00', 'department_id' => null])
        ->and($lines)->toContain(['code' => '41200', 'debit' => '0.00', 'credit' => '1000000.00', 'department_id' => null])
        ->and($lines)->toContain(['code' => '21500', 'debit' => '0.00', 'credit' => '110000.00', 'department_id' => null])
        ->and(CustomerInvoice::query()->findOrFail($draft->customer_invoice_id)->status)->toBe('draft')
        ->and(CustomerInvoice::query()->findOrFail($draft->customer_invoice_id)->journal_entry_id)->toBeNull();
});

it('membuat Faktur Pajak draf hanya bila DocumentSequence faktur_pajak aktif terkonfigurasi', function () {
    $world = billingWorld();
    $plan = billingPlan($world);

    $without = bill(billingSubscription($world, $plan));
    expect(TaxInvoice::query()->count())->toBe(0)
        ->and(CustomerInvoice::query()->findOrFail($without->customer_invoice_id)->status)->toBe('sent');

    DocumentSequence::query()->create([
        'company_id' => $world['company']->id, 'branch_id' => null, 'document_type' => 'faktur_pajak', 'prefix' => '010',
        'format_pattern' => '{PREFIX}.{YYYY}.{SEQ}', 'period_key' => 'ALL', 'reset_policy' => 'never', 'padding' => 8, 'last_number' => 0, 'is_active' => true,
    ]);

    $with = bill(billingSubscription($world, $plan));
    $taxInvoice = TaxInvoice::query()->firstOrFail();

    expect(TaxInvoice::query()->count())->toBe(1)
        ->and($taxInvoice->source_id)->toBe($with->customer_invoice_id)
        ->and($taxInvoice->status)->toBe(TaxInvoice::STATUS_DRAFT)
        ->and((string) $taxInvoice->ppn_idr)->toBe('110000.00')
        ->and((string) $taxInvoice->dpp_idr)->toBe('1000000.00')
        ->and($taxInvoice->tax_invoice_number)->toStartWith('010.2028.');
});

// ---------------------------------------------------------------------------------------------
// FX Fase 2A
// ---------------------------------------------------------------------------------------------

it('menyimpan snapshot kurs PSAK 10 pada faktur valas dan base IDR konsisten', function () {
    $world = billingWorld();
    $currency = Currency::factory()->create(['company_id' => $world['company']->id, 'code' => 'USD']);
    ExchangeRate::factory()->create([
        'company_id' => $world['company']->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '16000.000000',
        'effective_from' => '2028-01-01', 'effective_to' => null,
    ]);
    $plan = billingPlan($world, ['currency_id' => $currency->id, 'price' => '100.00', 'tax_group_id' => null]);
    $record = bill(billingSubscription($world, $plan, ['currency_id' => $currency->id, 'unit_price' => '100.00']));

    $invoice = CustomerInvoice::query()->findOrFail($record->customer_invoice_id);

    expect($invoice->currency)->toBe('USD')
        ->and((string) $invoice->exchange_rate)->toBe('16000.000000')
        ->and((string) $invoice->base_subtotal)->toBe('1600000.00')
        ->and((string) $invoice->base_grand_total)->toBe('1600000.00');
});

it('faktur valas ber-PPN menyimpan kurs pajak KMK dan nilai IDR terkonversi di tax_document_lines, termasuk jadwal ditangguhkan', function () {
    $world = billingWorld();
    $currency = Currency::factory()->create(['company_id' => $world['company']->id, 'code' => 'USD']);
    ExchangeRate::factory()->create([
        'company_id' => $world['company']->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '16000.000000',
        'effective_from' => '2028-01-01', 'effective_to' => null,
    ]);
    ExchangeRate::factory()->taxKmk()->create([
        'company_id' => $world['company']->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '15500.000000',
        'effective_from' => '2028-01-01', 'effective_to' => null,
    ]);
    $plan = billingPlan($world, ['currency_id' => $currency->id, 'billing_interval' => 'quarterly', 'price' => '100.00']);
    $record = bill(billingSubscription($world, $plan, ['currency_id' => $currency->id, 'unit_price' => '100.00', 'recognize_deferred_revenue' => true]));

    $invoice = CustomerInvoice::query()->findOrFail($record->customer_invoice_id);
    $line = TaxDocumentLine::query()->where('taxable_type', $invoice->getMorphClass())->where('taxable_id', $invoice->id)->firstOrFail();

    expect((string) $line->tax_exchange_rate)->toBe('15500.000000')
        ->and((string) $line->dpp_idr)->toBe('1550000.00')
        ->and((string) $line->tax_amount_idr)->toBe('170500.00')
        ->and((string) $invoice->exchange_rate)->toBe('16000.000000')
        ->and((string) $invoice->tax_amount)->toBe('11.00')
        ->and((string) $invoice->base_grand_total)->toBe('1776000.00')
        ->and(SubscriptionRevenueSchedule::query()->where('subscription_billing_record_id', $record->id)->count())->toBe(3);
});

function fakturPajakSequence(array $world): void
{
    DocumentSequence::query()->create([
        'company_id' => $world['company']->id, 'branch_id' => null, 'document_type' => 'faktur_pajak', 'prefix' => '010',
        'format_pattern' => '{PREFIX}.{YYYY}.{SEQ}', 'period_key' => 'ALL', 'reset_policy' => 'never', 'padding' => 8, 'last_number' => 0, 'is_active' => true,
    ]);
}

function usdBillingWorld(array $world): Currency
{
    $currency = Currency::factory()->create(['company_id' => $world['company']->id, 'code' => 'USD']);
    ExchangeRate::factory()->create([
        'company_id' => $world['company']->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '16000.000000',
        'effective_from' => '2028-01-01', 'effective_to' => null,
    ]);

    return $currency;
}

it('paritas kurs KMK USD: TaxDocumentLine dan TaxInvoice memakai kurs pajak yang sama saat faktur_pajak aktif', function () {
    $world = billingWorld();
    $currency = usdBillingWorld($world);
    ExchangeRate::factory()->taxKmk()->create([
        'company_id' => $world['company']->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '15500.000000',
        'effective_from' => '2028-01-01', 'effective_to' => null,
    ]);
    fakturPajakSequence($world);
    $plan = billingPlan($world, ['currency_id' => $currency->id, 'price' => '100.00']);

    $record = bill(billingSubscription($world, $plan, ['currency_id' => $currency->id, 'unit_price' => '100.00']));
    $invoice = CustomerInvoice::query()->findOrFail($record->customer_invoice_id);
    $line = TaxDocumentLine::query()->where('taxable_type', $invoice->getMorphClass())->where('taxable_id', $invoice->id)->firstOrFail();
    $taxInvoice = TaxInvoice::query()->where('source_id', $invoice->id)->firstOrFail();

    expect((string) $line->tax_exchange_rate)->toBe('15500.000000')
        ->and((string) $taxInvoice->tax_exchange_rate)->toBe((string) $line->tax_exchange_rate)
        ->and((string) $taxInvoice->dpp_idr)->toBe((string) $line->dpp_idr)
        ->and((string) $taxInvoice->ppn_idr)->toBe((string) $line->tax_amount_idr)
        ->and((string) $taxInvoice->dpp_idr)->toBe('1550000.00')
        ->and((string) $taxInvoice->ppn_idr)->toBe('170500.00')
        ->and((string) $invoice->exchange_rate)->toBe('16000.000000');
});

it('company_id langganan null: kurs KMK diturunkan dari perusahaan cabang, paritas TaxDocumentLine dan TaxInvoice terjaga', function () {
    $world = billingWorld();
    $currency = usdBillingWorld($world);
    ExchangeRate::factory()->taxKmk()->create([
        'company_id' => $world['company']->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '15250.000000',
        'effective_from' => '2028-01-01', 'effective_to' => null,
    ]);
    fakturPajakSequence($world);
    $plan = billingPlan($world, ['currency_id' => $currency->id, 'price' => '100.00']);
    $subscription = billingSubscription($world, $plan, ['currency_id' => $currency->id, 'unit_price' => '100.00', 'company_id' => null]);

    expect($subscription->fresh()->company_id)->toBeNull();

    $record = bill($subscription);
    $invoice = CustomerInvoice::query()->findOrFail($record->customer_invoice_id);
    $line = TaxDocumentLine::query()->where('taxable_type', $invoice->getMorphClass())->where('taxable_id', $invoice->id)->firstOrFail();
    $taxInvoice = TaxInvoice::query()->where('source_id', $invoice->id)->firstOrFail();

    expect((string) $line->tax_exchange_rate)->toBe('15250.000000')
        ->and((string) $taxInvoice->tax_exchange_rate)->toBe('15250.000000')
        ->and((string) $taxInvoice->dpp_idr)->toBe((string) $line->dpp_idr)
        ->and((string) $invoice->exchange_rate)->toBe('16000.000000');
});

it('baris KMK dengan rate 0 menolak penagihan 422 fx.rate_invalid tanpa membuat faktur', function () {
    $world = billingWorld();
    $currency = usdBillingWorld($world);
    ExchangeRate::factory()->taxKmk()->create([
        'company_id' => $world['company']->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '0.000000',
        'effective_from' => '2028-01-01', 'effective_to' => null,
    ]);
    fakturPajakSequence($world);
    $plan = billingPlan($world, ['currency_id' => $currency->id, 'price' => '100.00']);
    $subscription = billingSubscription($world, $plan, ['currency_id' => $currency->id, 'unit_price' => '100.00']);

    try {
        app(GenerateSubscriptionInvoiceAction::class)->execute($subscription->fresh());
        $this->fail('Penagihan dengan kurs KMK 0 seharusnya ditolak.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(422)->and($exception->errorCode)->toBe('fx.rate_invalid');
    }

    expect(CustomerInvoice::query()->count())->toBe(0)
        ->and(TaxInvoice::query()->count())->toBe(0)
        ->and($subscription->fresh()->next_billing_date->toDateString())->toBe('2028-03-01');
});

// ---------------------------------------------------------------------------------------------
// Pendapatan ditangguhkan 21310 -> 41200
// ---------------------------------------------------------------------------------------------

it('membuat jadwal pendapatan ditangguhkan dengan jumlah BCMath persis dan membukukan faktur ke 21310', function () {
    $world = billingWorld();
    $plan = billingPlan($world, ['billing_interval' => 'quarterly', 'price' => '1000000.00', 'tax_group_id' => null]);
    $subscription = billingSubscription($world, $plan, ['recognize_deferred_revenue' => true]);

    $record = bill($subscription);
    $schedules = SubscriptionRevenueSchedule::query()->where('subscription_billing_record_id', $record->id)->orderBy('recognition_month')->get();
    $invoice = CustomerInvoice::query()->findOrFail($record->customer_invoice_id);

    expect($schedules->pluck('amount')->map(fn ($amount) => (string) $amount)->all())->toBe(['333333.33', '333333.33', '333333.34'])
        ->and($schedules->pluck('recognition_month')->map(fn ($date) => $date->toDateString())->all())->toBe(['2028-03-01', '2028-04-01', '2028-05-01'])
        ->and($schedules->reduce(fn (string $carry, $row) => bcadd($carry, (string) $row->amount, 2), '0.00'))->toBe((string) $record->amount)
        ->and(journalLines((int) $invoice->journal_entry_id))->toContain(['code' => '21310', 'debit' => '0.00', 'credit' => '1000000.00', 'department_id' => null])
        ->and($subscription->fresh()->next_billing_date->toDateString())->toBe('2028-06-01');
});

it('tidak menangguhkan bila recognize_deferred_revenue mati, interval bulanan, atau akun 21310 tidak terkonfigurasi', function () {
    $world = billingWorld();
    $quarterly = billingPlan($world, ['billing_interval' => 'quarterly', 'tax_group_id' => null]);

    bill(billingSubscription($world, $quarterly, ['recognize_deferred_revenue' => false]));
    bill(billingSubscription($world, billingPlan($world, ['tax_group_id' => null]), ['recognize_deferred_revenue' => true]));

    expect(SubscriptionRevenueSchedule::query()->count())->toBe(0);

    Setting::query()->where('key', 'subscription_deferred_revenue_account_id')->update(['value' => null]);
    $world['deferred']->update(['is_active' => false]);
    $record = bill(billingSubscription($world, $quarterly, ['recognize_deferred_revenue' => true]));

    expect(SubscriptionRevenueSchedule::query()->count())->toBe(0)
        ->and(journalLines((int) CustomerInvoice::query()->findOrFail($record->customer_invoice_id)->journal_entry_id))
        ->toContain(['code' => '41200', 'debit' => '0.00', 'credit' => '1000000.00', 'department_id' => null]);
});

it('mengakui pendapatan ditangguhkan bulanan DR 21310 CR 41200, idempoten, hanya yang jatuh tempo', function () {
    $world = billingWorld();
    $plan = billingPlan($world, ['billing_interval' => 'quarterly', 'price' => '1000000.00', 'tax_group_id' => null]);
    $record = bill(billingSubscription($world, $plan, ['recognize_deferred_revenue' => true]));

    $first = app(RecognizeDeferredSubscriptionRevenueAction::class)->execute('2028-04-15');
    $again = app(RecognizeDeferredSubscriptionRevenueAction::class)->execute('2028-04-15');

    $recognized = SubscriptionRevenueSchedule::query()->where('status', 'recognized')->orderBy('recognition_month')->get();

    expect($first['recognized'])->toBe(2)
        ->and($first['total_amount'])->toBe('666666.66')
        ->and($again['recognized'])->toBe(0)
        ->and($recognized)->toHaveCount(2)
        ->and(SubscriptionRevenueSchedule::query()->where('status', 'pending')->count())->toBe(1)
        ->and(journalLines((int) $recognized->first()->journal_entry_id))->toBe([
            ['code' => '21310', 'debit' => '333333.33', 'credit' => '0.00', 'department_id' => null],
            ['code' => '41200', 'debit' => '0.00', 'credit' => '333333.33', 'department_id' => null],
        ])
        ->and($recognized->first()->recognized_at)->not->toBeNull()
        ->and($record->id)->toBe($recognized->first()->subscription_billing_record_id);
});

it('pengakuan hanya melekatkan departemen pada baris pendapatan', function () {
    $world = billingWorld();
    $department = Department::factory()->create();
    $plan = billingPlan($world, ['billing_interval' => 'quarterly', 'tax_group_id' => null]);
    $record = bill(billingSubscription($world, $plan, ['recognize_deferred_revenue' => true]));
    CustomerInvoice::query()->whereKey($record->customer_invoice_id)->update(['department_id' => $department->id]);

    app(RecognizeDeferredSubscriptionRevenueAction::class)->execute('2028-03-31');
    $lines = journalLines((int) SubscriptionRevenueSchedule::query()->where('status', 'recognized')->firstOrFail()->journal_entry_id);

    expect($lines[0]['code'])->toBe('21310')->and($lines[0]['department_id'])->toBeNull()
        ->and($lines[1]['code'])->toBe('41200')->and((int) $lines[1]['department_id'])->toBe($department->id);
});

it('pengakuan menolak periode tertutup: baris tetap pending dan dilaporkan gagal', function () {
    $world = billingWorld();
    $plan = billingPlan($world, ['billing_interval' => 'quarterly', 'tax_group_id' => null]);
    bill(billingSubscription($world, $plan, ['recognize_deferred_revenue' => true]));
    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $world['fiscal_year']->id, 'closing_type' => 'monthly', 'period_year' => 2028, 'period_month' => 3,
    ]);

    $result = app(RecognizeDeferredSubscriptionRevenueAction::class)->execute('2028-03-31');

    expect($result['recognized'])->toBe(0)
        ->and($result['failed'])->toHaveCount(1)
        ->and(SubscriptionRevenueSchedule::query()->where('status', 'pending')->count())->toBe(3);
});

it('pengakuan melewati jadwal yang fakturnya belum diposting', function () {
    $world = billingWorld();
    $plan = billingPlan($world, ['billing_interval' => 'quarterly', 'tax_group_id' => null]);
    bill(billingSubscription($world, $plan, ['recognize_deferred_revenue' => true, 'auto_post_invoice' => false]));

    $result = app(RecognizeDeferredSubscriptionRevenueAction::class)->execute('2028-05-31');

    expect($result['recognized'])->toBe(0)->and($result['skipped'])->toBe(3);
});

// ---------------------------------------------------------------------------------------------
// Akun pendapatan override paket: rollover COA + fail-closed
// ---------------------------------------------------------------------------------------------

it('override revenue_account_id dipetakan ke COA tahun berjalan (kode sama) dan melalui account_mappings tunggal', function () {
    $world = billingWorld();
    $override = Account::factory()->create(['coa_version_id' => $world['coa']->id, 'code' => '41210', 'name' => 'Akun 41210', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true]);
    $plan = billingPlan($world, ['revenue_account_id' => $override->id, 'tax_group_id' => null]);

    $nextYear = FiscalYear::factory()->create(['name' => '2029', 'start_date' => '2029-01-01', 'end_date' => '2029-12-31', 'status' => 'open']);
    $nextCoa = CoaVersion::factory()->create(['fiscal_year_id' => $nextYear->id, 'status' => 'active']);
    $sameCode = Account::factory()->create(['coa_version_id' => $nextCoa->id, 'code' => '41210', 'name' => 'Akun 41210', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true]);
    $resolver = app(SubscriptionAccountResolver::class);

    expect($resolver->revenue($plan, '2028-06-01')->id)->toBe($override->id)
        ->and($resolver->revenue($plan, '2029-06-01')->id)->toBe($sameCode->id);

    // Kode berbeda di COA baru: hanya lewat account_mappings tunggal.
    $sameCode->update(['code' => '41299']);
    expect(fn () => $resolver->revenue($plan, '2029-06-01'))->toThrow(ApiErrorException::class);

    AccountMapping::query()->create(['source_account_id' => $override->id, 'target_account_id' => $sameCode->id, 'type' => 'rename']);
    expect($resolver->revenue($plan, '2029-06-01')->id)->toBe($sameCode->id);
});

it('override revenue_account_id tidak aktif atau akun grup fail-closed 422 dan tidak jatuh ke 41200', function () {
    $world = billingWorld();
    $override = Account::factory()->create(['coa_version_id' => $world['coa']->id, 'code' => '41210', 'name' => 'Akun 41210', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => false]);
    $plan = billingPlan($world, ['revenue_account_id' => $override->id, 'tax_group_id' => null]);
    $resolver = app(SubscriptionAccountResolver::class);

    try {
        $resolver->revenue($plan, '2028-06-01');
        $this->fail('Override tidak aktif harus ditolak.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(422);
    }

    $override->update(['is_active' => true]);
    Account::factory()->create(['coa_version_id' => $world['coa']->id, 'parent_id' => $override->id, 'code' => '41211', 'name' => 'Akun 41211', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true]);

    expect(fn () => $resolver->revenue($plan, '2028-06-01'))->toThrow(ApiErrorException::class);
});

// ---------------------------------------------------------------------------------------------
// Sinkron siklus hidup AR
// ---------------------------------------------------------------------------------------------

it('faktur lunas menandai catatan paid dan memulihkan langganan past_due menjadi active', function () {
    $world = billingWorld();
    $subscription = billingSubscription($world, billingPlan($world));
    $record = bill($subscription);
    $subscription->fresh()->forceFill(['status' => 'past_due'])->save();

    $invoice = CustomerInvoice::query()->findOrFail($record->customer_invoice_id);
    $invoice->forceFill(['amount_received' => (string) $invoice->grand_total, 'amount_due' => '0.00'])->save();
    $invoice->refresh()->updatePaymentStatus();

    expect($invoice->fresh()->status)->toBe('paid')
        ->and($record->fresh()->status)->toBe('paid')
        ->and($record->fresh()->paid_at)->not->toBeNull()
        ->and($subscription->fresh()->status)->toBe('active');
});

it('past_due tidak dipulihkan selama masih ada tagihan berfaktur lain yang belum lunas', function () {
    $world = billingWorld();
    $subscription = billingSubscription($world, billingPlan($world));
    $first = bill($subscription);
    $second = bill($subscription);
    $subscription->fresh()->forceFill(['status' => 'past_due'])->save();

    $invoice = CustomerInvoice::query()->findOrFail($first->customer_invoice_id);
    $invoice->forceFill(['amount_received' => (string) $invoice->grand_total])->save();
    $invoice->refresh()->updatePaymentStatus();

    expect($first->fresh()->status)->toBe('paid')
        ->and($second->fresh()->status)->toBe('pending')
        ->and($subscription->fresh()->status)->toBe('past_due');
});

it('faktur dibatalkan membatalkan catatan dan jadwal pending, sedangkan jadwal yang sudah diakui tetap', function () {
    $world = billingWorld();
    $plan = billingPlan($world, ['billing_interval' => 'quarterly', 'tax_group_id' => null]);
    $record = bill(billingSubscription($world, $plan, ['recognize_deferred_revenue' => true]));
    app(RecognizeDeferredSubscriptionRevenueAction::class)->execute('2028-03-31');

    CustomerInvoice::query()->findOrFail($record->customer_invoice_id)->update(['status' => 'cancelled']);

    expect($record->fresh()->status)->toBe('cancelled')
        ->and(SubscriptionRevenueSchedule::query()->where('status', 'recognized')->count())->toBe(1)
        ->and(SubscriptionRevenueSchedule::query()->where('status', 'cancelled')->count())->toBe(2)
        ->and(SubscriptionRevenueSchedule::query()->where('status', 'pending')->count())->toBe(0);
});

it('menandai tagihan jatuh tempo overdue dan langganan past_due, lalu pelunasan memulihkannya', function () {
    $world = billingWorld();
    $subscription = billingSubscription($world, billingPlan($world));
    $record = bill($subscription);
    $invoice = CustomerInvoice::query()->findOrFail($record->customer_invoice_id);

    $early = app(SyncOverdueSubscriptionInvoicesAction::class)->execute($invoice->due_date->toDateString());
    $result = app(SyncOverdueSubscriptionInvoicesAction::class)->execute($invoice->due_date->copy()->addDay()->toDateString());
    $again = app(SyncOverdueSubscriptionInvoicesAction::class)->execute($invoice->due_date->copy()->addDay()->toDateString());

    expect($early)->toBe(['records' => 0, 'subscriptions' => 0])
        ->and($result)->toBe(['records' => 1, 'subscriptions' => 1])
        ->and($again)->toBe(['records' => 0, 'subscriptions' => 0])
        ->and($record->fresh()->status)->toBe('overdue')
        ->and($subscription->fresh()->status)->toBe('past_due');

    $invoice->refresh()->forceFill(['amount_received' => (string) $invoice->grand_total])->save();
    $invoice->refresh()->updatePaymentStatus();

    expect($record->fresh()->status)->toBe('paid')->and($subscription->fresh()->status)->toBe('active');
});

it('observer: faktur sent -> overdue menandai catatan overdue dan langganan past_due; pelunasan lalu void pembayaran past-due kembali overdue', function () {
    $world = billingWorld();
    $subscription = billingSubscription($world, billingPlan($world));
    $record = bill($subscription);
    $invoice = CustomerInvoice::query()->findOrFail($record->customer_invoice_id);

    $invoice->update(['status' => 'overdue']);

    expect($record->fresh()->status)->toBe('overdue')->and($subscription->fresh()->status)->toBe('past_due');

    $invoice->refresh()->forceFill(['amount_received' => (string) $invoice->grand_total])->save();
    $invoice->refresh()->updatePaymentStatus();

    expect($record->fresh()->status)->toBe('paid')->and($subscription->fresh()->status)->toBe('active');

    // Jatuh tempo sudah lewat (query update tidak memicu observer), lalu pembayaran dibatalkan: paid -> overdue (#1585).
    CustomerInvoice::query()->whereKey($invoice->id)->update(['due_date' => now()->subDays(3)->toDateString()]);
    $invoice->refresh()->forceFill(['amount_received' => '0.00'])->save();
    $invoice->refresh()->updatePaymentStatus();

    expect($invoice->fresh()->status)->toBe('overdue')
        ->and($record->fresh()->status)->toBe('overdue')
        ->and($record->fresh()->paid_at)->toBeNull()
        ->and($subscription->fresh()->status)->toBe('past_due');
});

it('observer: pembayaran dibatalkan sebelum jatuh tempo mengembalikan catatan paid menjadi pending', function () {
    $world = billingWorld();
    $subscription = billingSubscription($world, billingPlan($world));
    $record = bill($subscription);
    $invoice = CustomerInvoice::query()->findOrFail($record->customer_invoice_id);
    CustomerInvoice::query()->whereKey($invoice->id)->update(['due_date' => now()->addDays(10)->toDateString()]);

    $invoice->refresh()->forceFill(['amount_received' => (string) $invoice->grand_total])->save();
    $invoice->refresh()->updatePaymentStatus();
    expect($record->fresh()->status)->toBe('paid');

    $invoice->refresh()->forceFill(['amount_received' => '0.00'])->save();
    $invoice->refresh()->updatePaymentStatus();

    expect($record->fresh()->status)->toBe('pending')->and($subscription->fresh()->status)->toBe('active');
});

it('sinkron overdue dengan branch_id hanya menandai tagihan cabang itu (tanpa kebocoran lintas cabang)', function () {
    $world = billingWorld();
    $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
    $plan = billingPlan($world, ['tax_group_id' => null]);
    $mine = billingSubscription($world, $plan);
    $theirs = billingSubscription(['branch' => $otherBranch] + $world, $plan, ['branch_id' => $otherBranch->id]);
    $mineRecord = bill($mine);
    $theirRecord = bill($theirs);
    $due = CustomerInvoice::query()->findOrFail($mineRecord->customer_invoice_id)->due_date->copy()->addDays(40)->toDateString();

    $result = app(SyncOverdueSubscriptionInvoicesAction::class)->execute($due, $world['branch']->id);

    expect($result)->toBe(['records' => 1, 'subscriptions' => 1])
        ->and($mineRecord->fresh()->status)->toBe('overdue')
        ->and($theirRecord->fresh()->status)->toBe('pending')
        ->and($theirs->fresh()->status)->toBe('active');

});

it('batch menyalurkan branch_id ke sinkron overdue: hanya tagihan lewat jatuh tempo milik cabang yang dijalankan berubah overdue', function () {
    $world = billingWorld();
    $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
    $plan = billingPlan($world, ['tax_group_id' => null]);
    $mine = billingSubscription($world, $plan);
    $theirs = billingSubscription(['branch' => $otherBranch] + $world, $plan, ['branch_id' => $otherBranch->id]);
    $mineRecord = bill($mine);
    $theirRecord = bill($theirs);

    // Kedua cabang punya tagihan pending yang sudah lewat jatuh tempo; periode berikutnya tidak jatuh tempo pada as-of ini.
    CustomerSubscription::query()->whereIn('id', [$mine->id, $theirs->id])->update(['next_billing_date' => '2029-01-01']);
    $asOfAfterDue = CustomerInvoice::query()->findOrFail($mineRecord->customer_invoice_id)->due_date->copy()->addDay()->toDateString();

    expect($mineRecord->fresh()->status)->toBe('pending')
        ->and($theirRecord->fresh()->status)->toBe('pending')
        ->and(CustomerInvoice::query()->findOrFail($theirRecord->customer_invoice_id)->due_date->toDateString())->toBeLessThan($asOfAfterDue);

    $batch = app(RunSubscriptionBillingAction::class)->execute($asOfAfterDue, $world['branch']->id);

    expect($batch['processed'])->toBe(0)
        ->and($batch['overdue_records'])->toBe(1)
        ->and($mineRecord->fresh()->status)->toBe('overdue')
        ->and($mine->fresh()->status)->toBe('past_due')
        ->and($theirRecord->fresh()->status)->toBe('pending')
        ->and($theirs->fresh()->status)->toBe('active');
});

// ---------------------------------------------------------------------------------------------
// Batch, job, command
// ---------------------------------------------------------------------------------------------

it('batch menagih semua langganan jatuh tempo dan satu langganan gagal tidak menghentikan batch', function () {
    $world = billingWorld();
    $plan = billingPlan($world);
    $good = billingSubscription($world, $plan);
    $bad = billingSubscription($world, $plan, ['branch_id' => null]);
    $future = billingSubscription($world, $plan, ['next_billing_date' => '2028-06-01']);

    $summary = app(RunSubscriptionBillingAction::class)->execute('2028-03-15');
    $failedRecord = SubscriptionBillingRecord::query()->where('customer_subscription_id', $bad->id)->first();

    expect($summary['processed'])->toBe(2)
        ->and($summary['created'])->toBe(1)
        ->and($summary['failed'])->toBe(1)
        ->and(CustomerInvoice::query()->count())->toBe(1)
        ->and($failedRecord)->not->toBeNull()
        ->and($failedRecord->customer_invoice_id)->toBeNull()
        ->and($failedRecord->error_message)->toBe(__('subscription.branch_required'))
        ->and($bad->fresh()->next_billing_date->toDateString())->toBe('2028-03-01')
        ->and($future->fresh()->next_billing_date->toDateString())->toBe('2028-06-01')
        ->and($good->fresh()->next_billing_date->toDateString())->toBe('2028-04-01');
});

it('batch mengejar beberapa periode tertinggal dan menjalankan ulang tidak membuat faktur ganda', function () {
    $world = billingWorld();
    $subscription = billingSubscription($world, billingPlan($world, ['tax_group_id' => null]), ['next_billing_date' => '2028-03-01']);

    $first = app(RunSubscriptionBillingAction::class)->execute('2028-05-20');
    $second = app(RunSubscriptionBillingAction::class)->execute('2028-05-20');

    expect($first['created'])->toBe(3)
        ->and($second['processed'])->toBe(0)
        ->and(CustomerInvoice::query()->count())->toBe(3)
        ->and($subscription->fresh()->next_billing_date->toDateString())->toBe('2028-06-01');
});

it('catch-up menagih semua periode tertinggal (3 faktur) sebelum sinkron overdue menandai yang lewat jatuh tempo', function () {
    Carbon::setTestNow('2028-05-20');

    try {
        $world = billingWorld();
        $subscription = billingSubscription($world, billingPlan($world, ['tax_group_id' => null]), ['start_date' => '2028-03-01', 'next_billing_date' => '2028-03-01']);

        $summary = app(RunSubscriptionBillingAction::class)->execute('2028-05-20');

        $records = SubscriptionBillingRecord::query()->where('customer_subscription_id', $subscription->id)->orderBy('billing_period_start')->get();

        expect($summary['created'])->toBe(3)
            ->and($summary['failed'])->toBe(0)
            ->and(CustomerInvoice::query()->count())->toBe(3)
            ->and($subscription->fresh()->next_billing_date->toDateString())->toBe('2028-06-01')
            ->and($summary['overdue_records'])->toBeGreaterThan(0)
            ->and($records->pluck('status')->contains('overdue'))->toBeTrue()
            ->and($subscription->fresh()->status)->toBe('past_due');
    } finally {
        Carbon::setTestNow();
    }
});

it('catch-up dengan syncOverdue=false menagih semua periode, semua rekaman tetap pending dan langganan tetap active', function () {
    Carbon::setTestNow('2028-05-20');

    try {
        $world = billingWorld();
        $subscription = billingSubscription($world, billingPlan($world, ['tax_group_id' => null]), ['start_date' => '2028-03-01', 'next_billing_date' => '2028-03-01']);

        $summary = app(RunSubscriptionBillingAction::class)->execute('2028-05-20', null, null, false);

        $statuses = SubscriptionBillingRecord::query()->where('customer_subscription_id', $subscription->id)->pluck('status')->unique()->values()->all();

        expect($summary['created'])->toBe(3)
            ->and($summary['overdue_records'])->toBe(0)
            ->and($statuses)->toBe(['pending'])
            ->and($subscription->fresh()->status)->toBe('active')
            ->and($subscription->fresh()->next_billing_date->toDateString())->toBe('2028-06-01');
    } finally {
        Carbon::setTestNow();
    }
});

it('job antrean memakai WithoutOverlapping per cabang dan menjalankan batch', function () {
    $world = billingWorld();
    billingSubscription($world, billingPlan($world));

    $job = new RunSubscriptionBillingBatchJob('2028-03-31');
    $middleware = $job->middleware();

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->and($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware[0]->key)->toBe('subscription-billing-batch:all:all')
        ->and((new RunSubscriptionBillingBatchJob('2028-03-31', 7))->middleware()[0]->key)->toBe('subscription-billing-batch:all:7')
        ->and((new RunSubscriptionBillingBatchJob('2028-03-31', 7, null, 3))->middleware()[0]->key)->toBe('subscription-billing-batch:3:7');

    $job->handle(app(RunSubscriptionBillingAction::class));

    expect(CustomerInvoice::query()->count())->toBe(1);
});

it('command subscriptions:run-billing mendukung --dry-run, antrean, dan --sync', function () {
    $world = billingWorld();
    billingSubscription($world, billingPlan($world));

    artisan('subscriptions:run-billing', ['--date' => '2028-03-31', '--dry-run' => true])->assertSuccessful();
    expect(CustomerInvoice::query()->count())->toBe(0);

    Bus::fake();
    artisan('subscriptions:run-billing', ['--date' => '2028-03-31'])->assertSuccessful();
    Bus::assertDispatched(RunSubscriptionBillingBatchJob::class, fn ($job) => $job->asOfDate === '2028-03-31');
    expect(CustomerInvoice::query()->count())->toBe(0);

    artisan('subscriptions:run-billing', ['--date' => '2028-03-31', '--sync' => true])->assertSuccessful();
    expect(CustomerInvoice::query()->count())->toBe(1);

    artisan('subscriptions:run-billing', ['--date' => 'bukan-tanggal'])->assertFailed();
});

it('command terdaftar di schedule harian', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'subscriptions:run-billing'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('30 1 * * *');
});

// ---------------------------------------------------------------------------------------------
// API
// ---------------------------------------------------------------------------------------------

it('API daftar catatan penagihan menyaring status, tipe, langganan, tanggal, dan pencarian', function () {
    $world = billingWorld();
    $plan = billingPlan($world, ['tax_group_id' => null]);
    $one = billingSubscription($world, $plan);
    $two = billingSubscription($world, $plan, ['end_date' => '2028-03-10']);
    $recordOne = bill($one);
    $recordTwo = bill($two);
    billingActor(['subscription'], $world['branch']);

    getJson('/api/subscription-billing-records')->assertOk()->assertJsonCount(2, 'data');
    getJson('/api/subscription-billing-records?billing_type=prorated')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $recordTwo->ulid);
    getJson('/api/subscription-billing-records?billing_type=recurring')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $recordOne->ulid);
    getJson("/api/subscription-billing-records?customer_subscription_id={$one->id}")->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/subscription-billing-records?status=paid')->assertOk()->assertJsonCount(0, 'data');
    getJson('/api/subscription-billing-records?date_from=2028-03-01&date_to=2028-03-31')->assertOk()->assertJsonCount(2, 'data');
    getJson('/api/subscription-billing-records?date_from=2028-04-01')->assertOk()->assertJsonCount(0, 'data');
    getJson('/api/subscription-billing-records?search=' . $one->subscription_number)->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/subscription-billing-records?status=bukan')->assertStatus(422);
});

it('API pratinjau tidak menulis apa pun dan eksekusi menerbitkan faktur (sync) atau mengantre (async)', function () {
    $world = billingWorld();
    billingSubscription($world, billingPlan($world));
    billingActor(['subscription', 'subscription.run_billing'], $world['branch']);

    postJson('/api/subscription-billing-runs/preview', ['as_of_date' => '2028-03-31'])->assertOk()
        ->assertJsonPath('data.count', 1)
        ->assertJsonPath('data.estimated_net', '1000000.00')
        ->assertJsonPath('data.estimated_tax', '110000.00')
        ->assertJsonPath('data.estimated_total', '1110000.00');
    expect(CustomerInvoice::query()->count())->toBe(0);

    Bus::fake();
    postJson('/api/subscription-billing-runs/execute', ['as_of_date' => '2028-03-31', 'async' => true])->assertStatus(202)->assertJsonPath('data.queued', true);
    Bus::assertDispatched(RunSubscriptionBillingBatchJob::class);
    Bus::fake([]);

    postJson('/api/subscription-billing-runs/execute', ['as_of_date' => '2028-03-31'])->assertOk()
        ->assertJsonPath('data.created', 1)->assertJsonPath('data.failed', 0);
    postJson('/api/subscription-billing-runs/execute', ['as_of_date' => '2028-03-31'])->assertOk()->assertJsonPath('data.processed', 0);
    expect(CustomerInvoice::query()->count())->toBe(1);

    postJson('/api/subscription-billing-runs/preview', ['as_of_date' => '31-03-2028'])->assertStatus(422);
    postJson('/api/subscription-billing-runs/preview', ['as_of_date' => ['x']])->assertStatus(422);
});

it('API retry mencoba ulang catatan gagal lewat ULID dan menolak yang tidak dapat dicoba ulang', function () {
    $world = billingWorld('2030');
    $subscription = billingSubscription($world, billingPlan($world, ['tax_group_id' => null]), ['start_date' => '2030-01-01', 'next_billing_date' => '2030-01-01']);
    $fiscal = $world['fiscal_year'];
    $fiscal->update(['status' => 'closed']);
    billingActor(['subscription', 'subscription.run_billing'], $world['branch']);

    $summary = app(RunSubscriptionBillingAction::class)->execute('2030-01-31');
    $failed = SubscriptionBillingRecord::query()->whereNull('customer_invoice_id')->firstOrFail();

    expect($summary['failed'])->toBe(1)->and($failed->error_message)->not->toBeNull();

    postJson("/api/subscription-billing-records/{$failed->ulid}/retry")->assertStatus(422);

    $fiscal->update(['status' => 'open']);
    postJson("/api/subscription-billing-records/{$failed->ulid}/retry")->assertOk()
        ->assertJsonPath('data.ulid', $failed->ulid)
        ->assertJsonPath('data.error_message', null)
        ->assertJsonPath('data.status', 'pending');
    expect(CustomerInvoice::query()->count())->toBe(1);

    postJson("/api/subscription-billing-records/{$failed->ulid}/retry")->assertStatus(422)->assertJsonPath('error_code', 'subscription_billing.not_retryable');
    expect($subscription->fresh()->next_billing_date->toDateString())->toBe('2030-02-01');
});

it('API jadwal pendapatan dan pengakuan 21310 -> 41200 sampai as_of_date', function () {
    $world = billingWorld();
    $plan = billingPlan($world, ['billing_interval' => 'quarterly', 'tax_group_id' => null]);
    bill(billingSubscription($world, $plan, ['recognize_deferred_revenue' => true]));
    billingActor(['subscription', 'subscription.run_billing'], $world['branch']);

    getJson('/api/subscription-revenue-schedules')->assertOk()->assertJsonCount(3, 'data');
    getJson('/api/subscription-revenue-schedules?status=pending&month_to=2028-03-31')->assertOk()->assertJsonCount(1, 'data');

    postJson('/api/subscription-revenue-schedules/recognize', ['as_of_date' => '2028-04-30'])->assertOk()
        ->assertJsonPath('data.recognized', 2)->assertJsonPath('data.total_amount', '666666.66');
    postJson('/api/subscription-revenue-schedules/recognize', ['as_of_date' => '2028-04-30'])->assertOk()->assertJsonPath('data.recognized', 0);

    getJson('/api/subscription-revenue-schedules?status=recognized')->assertOk()->assertJsonCount(2, 'data');
});

it('API menegakkan izin: tanpa run_billing 403, tanpa subscription 403', function () {
    billingActor(['subscription']);
    postJson('/api/subscription-billing-runs/execute', [])->assertForbidden();
    postJson('/api/subscription-revenue-schedules/recognize', [])->assertForbidden();
    getJson('/api/subscription-billing-records')->assertOk();

    billingActor(['subscription.run_billing']);
    getJson('/api/subscription-billing-records')->assertForbidden();
});

it('isolasi cabang: pengguna ber-scope hanya melihat/menagih cabangnya dan retry lintas cabang 404', function () {
    $world = billingWorld();
    $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
    $plan = billingPlan($world, ['tax_group_id' => null]);
    $mine = billingSubscription($world, $plan);
    $theirs = billingSubscription(['branch' => $otherBranch] + $world, $plan);
    $theirRecord = SubscriptionBillingRecord::factory()->create([
        'customer_subscription_id' => $theirs->id, 'branch_id' => $otherBranch->id, 'customer_invoice_id' => null, 'status' => 'pending',
    ]);
    billingActor(['subscription', 'subscription.run_billing'], $world['branch']);

    postJson('/api/subscription-billing-runs/execute', ['as_of_date' => '2028-03-31', 'branch_id' => $otherBranch->id])->assertOk()
        ->assertJsonPath('data.created', 1);

    expect(SubscriptionBillingRecord::query()->where('customer_subscription_id', $mine->id)->exists())->toBeTrue()
        ->and(SubscriptionBillingRecord::query()->where('customer_subscription_id', $theirs->id)->whereNotNull('customer_invoice_id')->exists())->toBeFalse();

    getJson('/api/subscription-billing-records')->assertOk()->assertJsonCount(1, 'data');
    postJson("/api/subscription-billing-records/{$theirRecord->ulid}/retry", ['customer_subscription_id' => 'x'])->assertNotFound();
    postJson("/api/subscription-billing-records/{$theirRecord->id}/retry")->assertNotFound();
    postJson('/api/subscription-billing-records/' . Str::ulid() . '/retry')->assertNotFound();
});

// ---------------------------------------------------------------------------------------------
// Migrasi 000024
// ---------------------------------------------------------------------------------------------

it('migrasi 000024 membuat tabel jadwal dengan unique komposit lalu rollback dan up ulang bersih', function () {
    $migration = require database_path('migrations/2026_12_30_000024_create_subscription_revenue_schedules_table.php');

    expect(Schema::hasTable('subscription_revenue_schedules'))->toBeTrue()
        ->and(Schema::hasIndex('subscription_revenue_schedules', 'sub_rev_sched_record_month_unique', 'unique'))->toBeTrue()
        ->and(Schema::hasIndex('subscription_revenue_schedules', ['status', 'recognition_month']))->toBeTrue()
        ->and(Schema::hasColumns('subscription_revenue_schedules', ['ulid', 'company_id', 'branch_id', 'amount', 'currency_id', 'exchange_rate', 'journal_entry_id', 'recognized_at', 'recognized_by']))->toBeTrue();

    RefreshDatabaseState::$migrated = false;
    $migration->down();
    expect(Schema::hasTable('subscription_revenue_schedules'))->toBeFalse();

    $migration->up();
    $migration->up();
    expect(Schema::hasTable('subscription_revenue_schedules'))->toBeTrue();
});

it('unique komposit mencegah dua jadwal untuk bulan yang sama pada satu tagihan', function () {
    $record = SubscriptionBillingRecord::factory()->create();
    SubscriptionRevenueSchedule::factory()->create(['subscription_billing_record_id' => $record->id, 'recognition_month' => '2028-03-01']);

    expect(fn () => SubscriptionRevenueSchedule::factory()->create(['subscription_billing_record_id' => $record->id, 'recognition_month' => '2028-03-01']))
        ->toThrow(UniqueConstraintViolationException::class);
});
