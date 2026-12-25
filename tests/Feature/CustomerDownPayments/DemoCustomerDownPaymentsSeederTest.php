<?php

use App\Models\CoaVersion;
use App\Models\Customer;
use App\Models\CustomerDownPayment;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Support\Demo\DemoCalendar;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshDatabaseSeededOnce;

use function Pest\Laravel\getJson;

uses(RefreshDatabaseSeededOnce::class)->group('customer-down-payments');

afterAll(fn () => RefreshDatabaseState::$migrated = false);

function demoCustomerDownPaymentSeeder(): Seeder
{
    $seeder = require database_path('seeders/demo/customer-down-payments.php');

    expect($seeder)->toBeInstanceOf(Seeder::class);

    $seeder->setContainer(app());
    $seeder->__invoke();

    return $seeder;
}

function demoDownPaymentCustomer(): Customer
{
    return Customer::query()->where('name', 'PT Boga Prima Sentosa')->sole();
}

function demoPostedBalance(string $code): string
{
    $fiscalYearIds = FiscalYear::query()
        ->whereIn('name', array_map('strval', DemoCalendar::fiscalYears()))
        ->pluck('id');

    $coaVersionId = CoaVersion::query()
        ->where('status', 'active')
        ->orderByDesc('fiscal_year_id')
        ->value('id');

    $row = DB::table('journal_entry_lines')
        ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
        ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
        ->whereIn('journal_entries.fiscal_year_id', $fiscalYearIds)
        ->where('journal_entries.status', 'posted')
        ->where('accounts.coa_version_id', $coaVersionId)
        ->where('accounts.code', $code)
        ->selectRaw('COALESCE(SUM(journal_entry_lines.debit),0) as debit, COALESCE(SUM(journal_entry_lines.credit),0) as credit')
        ->first();

    return bcsub((string) $row->debit, (string) $row->credit, 2);
}

test('seeds every down payment status with a reversed application and realistic data', function () {
    $customer = demoDownPaymentCustomer();
    $downPayments = CustomerDownPayment::query()
        ->where('customer_id', $customer->id)
        ->with('allocations')
        ->get();

    expect($customer->status)->toBe('active')
        ->and($customer->email)->toBe('keuangan@bogaprima.example')
        ->and($downPayments->pluck('status')->unique()->sort()->values()->all())->toBe([
            CustomerDownPayment::STATUS_CONFIRMED,
            CustomerDownPayment::STATUS_DRAFT,
            CustomerDownPayment::STATUS_FULLY_APPLIED,
            CustomerDownPayment::STATUS_PARTIALLY_APPLIED,
            CustomerDownPayment::STATUS_VOID,
        ]);

    $draft = $downPayments->firstWhere('status', CustomerDownPayment::STATUS_DRAFT);
    $confirmed = $downPayments->firstWhere('status', CustomerDownPayment::STATUS_CONFIRMED);
    $partial = $downPayments->firstWhere('status', CustomerDownPayment::STATUS_PARTIALLY_APPLIED);
    $full = $downPayments->firstWhere('status', CustomerDownPayment::STATUS_FULLY_APPLIED);
    $void = $downPayments->firstWhere('status', CustomerDownPayment::STATUS_VOID);

    expect($draft)->not->toBeNull()
        ->and($draft->journal_entry_id)->toBeNull()
        ->and($confirmed)->not->toBeNull()
        ->and($confirmed->journal_entry_id)->not->toBeNull()
        ->and(bccomp($confirmed->applied_amount, '0', 2))->toBe(0)
        ->and(bccomp($confirmed->tax_amount, '0', 2))->toBeGreaterThan(0)
        ->and($partial)->not->toBeNull()
        ->and(bccomp($partial->applied_amount, '0', 2))->toBeGreaterThan(0)
        ->and(bccomp($partial->applied_amount, $partial->total_amount, 2))->toBeLessThan(0)
        ->and($full)->not->toBeNull()
        ->and(bccomp($full->applied_amount, $full->total_amount, 2))->toBe(0)
        ->and($void)->not->toBeNull()
        ->and($void->void_reason)->not->toBeNull()
        ->and($void->voided_by)->not->toBeNull()
        ->and($void->journal_entry_id)->not->toBeNull();

    $reversed = CustomerDownPaymentAllocation::query()
        ->whereHas('customerDownPayment', fn ($query) => $query->where('customer_id', $customer->id))
        ->where('status', CustomerDownPaymentAllocation::STATUS_REVERSED)
        ->get();

    expect($reversed)->not->toBeEmpty()
        ->and($reversed->every(fn (CustomerDownPaymentAllocation $allocation): bool => $allocation->reversal_reason !== null
            && $allocation->reversal_journal_entry_id !== null))->toBeTrue();

    $invoices = CustomerInvoice::query()->where('customer_id', $customer->id)->get();

    expect($invoices)->toHaveCount(3)
        ->and($invoices->every(fn (CustomerInvoice $invoice): bool => $invoice->status === 'paid'
            && bccomp($invoice->amount_due, '0', 2) === 0
            && $invoice->journal_entry_id !== null))->toBeTrue();

    $visible = json_encode([
        $customer->name,
        $customer->address,
        $downPayments->pluck('notes')->all(),
        $downPayments->pluck('reference')->all(),
        $invoices->pluck('notes')->all(),
    ], JSON_THROW_ON_ERROR);

    expect($visible)->not->toMatch('/\b(sample|dummy|lorem|contoh|test)\b/i');

    $source = (string) file_get_contents(database_path('seeders/demo/customer-down-payments.php'));

    expect($source)->not->toMatch('/\b(sample|dummy|lorem|contoh|test)\b/i')
        ->and($source)->not->toMatch('/gmedia/i');
});

test('renames a legacy demo customer row and keeps its documents', function () {
    $customer = demoDownPaymentCustomer();
    $downPaymentIds = CustomerDownPayment::query()
        ->where('customer_id', $customer->id)
        ->orderBy('id')
        ->pluck('id')
        ->all();

    $customer->update([
        'name' => 'PT Nusantara Karya Logistik',
        'email' => 'keuangan@nusantara-karya.example',
    ]);

    demoCustomerDownPaymentSeeder();

    $renamed = Customer::query()->whereKey($customer->id)->sole();

    expect($renamed->name)->toBe('PT Boga Prima Sentosa')
        ->and($renamed->email)->toBe('keuangan@bogaprima.example')
        ->and(Customer::query()->where('name', 'PT Nusantara Karya Logistik')->exists())->toBeFalse()
        ->and(Customer::query()->where('name', 'PT Boga Prima Sentosa')->count())->toBe(1)
        ->and(CustomerDownPayment::query()->where('customer_id', $customer->id)->orderBy('id')->pluck('id')->all())->toBe($downPaymentIds);
});

test('leaves a legacy demo customer row alone when both names exist', function () {
    $customer = demoDownPaymentCustomer();
    $legacy = Customer::query()->create([
        'name' => 'PT Nusantara Karya Logistik',
        'email' => 'keuangan@nusantara-karya.example',
        'phone' => '021-55501234',
        'address' => 'Jl. Gatot Subroto No. 88, Jakarta Selatan',
        'branch_id' => $customer->branch_id,
        'category_id' => $customer->category_id,
        'status' => 'active',
        'notes' => 'Pelanggan jasa distribusi dan pengiriman barang',
    ]);

    demoCustomerDownPaymentSeeder();

    expect($customer->fresh()->name)->toBe('PT Boga Prima Sentosa')
        ->and($legacy->fresh()->name)->toBe('PT Nusantara Karya Logistik')
        ->and($legacy->fresh()->email)->toBe('keuangan@nusantara-karya.example')
        ->and(Customer::query()->where('name', 'PT Boga Prima Sentosa')->count())->toBe(1)
        ->and(Customer::query()->where('name', 'PT Nusantara Karya Logistik')->count())->toBe(1);
});

test('does nothing when run a second time', function () {
    $customer = demoDownPaymentCustomer();
    $snapshot = function () use ($customer): array {
        $downPayments = CustomerDownPayment::query()
            ->where('customer_id', $customer->id)
            ->orderBy('id')
            ->get();

        return [
            'down_payments' => $downPayments->map(fn (CustomerDownPayment $row): array => [
                ...$row->only([
                    'id', 'dp_number', 'status', 'amount', 'tax_amount', 'total_amount', 'applied_amount', 'journal_entry_id',
                ]),
                'updated_at' => $row->updated_at?->toIso8601String(),
            ])->all(),
            'allocations' => CustomerDownPaymentAllocation::query()
                ->whereIn('customer_down_payment_id', $downPayments->pluck('id'))
                ->orderBy('id')
                ->get()
                ->map(fn (CustomerDownPaymentAllocation $row): array => [
                    ...$row->only([
                        'id', 'ulid', 'status', 'amount', 'net_amount', 'tax_amount', 'journal_entry_id', 'reversal_journal_entry_id',
                    ]),
                    'reversed_at' => $row->reversed_at?->toIso8601String(),
                    'updated_at' => $row->updated_at?->toIso8601String(),
                ])->all(),
            'invoices' => CustomerInvoice::query()
                ->where('customer_id', $customer->id)
                ->orderBy('id')
                ->get()
                ->map(fn (CustomerInvoice $row): array => [
                    ...$row->only([
                        'id', 'invoice_number', 'status', 'down_payment_applied', 'amount_due', 'journal_entry_id',
                    ]),
                    'updated_at' => $row->updated_at?->toIso8601String(),
                ])->all(),
            'journals' => JournalEntry::query()->count(),
            'journal_lines' => DB::table('journal_entry_lines')->count(),
        ];
    };

    $before = $snapshot();

    demoCustomerDownPaymentSeeder();

    expect($snapshot())->toBe($before);
});

test('ties account 21320 to the unapplied down payments', function () {
    $unapplied = '0.00';
    $downPayments = CustomerDownPayment::query()
        ->whereIn('status', [
            CustomerDownPayment::STATUS_CONFIRMED,
            CustomerDownPayment::STATUS_PARTIALLY_APPLIED,
            CustomerDownPayment::STATUS_FULLY_APPLIED,
        ])
        ->with(['allocations' => fn ($query) => $query->where('status', CustomerDownPaymentAllocation::STATUS_ACTIVE)])
        ->get();

    foreach ($downPayments as $downPayment) {
        $appliedNet = '0.00';

        foreach ($downPayment->allocations as $allocation) {
            $appliedNet = bcadd($appliedNet, $allocation->net_amount, 2);
        }

        $unapplied = bcadd($unapplied, bcsub($downPayment->amount, $appliedNet, 2), 2);
    }

    $creditBalance = bcmul(demoPostedBalance('21320'), '-1', 2);

    expect(bccomp($creditBalance, $unapplied, 2))->toBe(0);
});

test('keeps AR aging equal to account 11200', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['ar_aging_report']));

    $agingTotal = '0.00';

    foreach (['sent', 'partially_paid', 'overdue'] as $status) {
        $agingTotal = bcadd($agingTotal, (string) getJson("/api/reports/ar-aging?status={$status}")
            ->assertOk()
            ->json('summary.totals.amount_due'), 2);
    }

    expect(bccomp($agingTotal, demoPostedBalance('11200'), 2))->toBe(0);
});
