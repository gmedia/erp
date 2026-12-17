<?php

use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerInvoice;
use App\Models\JournalEntry;
use App\Models\Kontrabon;
use App\Models\PostDatedCheck;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierCategory;
use App\Models\User;
use Database\Seeders\BranchSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\DemoKontrabonGiroSeeder;
use Database\Seeders\DemoMasterData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('kontrabon');

function demoKontrabonGiroSetup(): void
{
    seed(BranchSeeder::class);
    seed(CoaSeeder::class);

    $branch = Branch::query()
        ->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)
        ->firstOrFail();

    User::factory()->create(['email' => config('app.admin')]);

    $customerCategory = CustomerCategory::factory()->create();
    $supplierCategory = SupplierCategory::factory()->create();

    Customer::factory()->count(2)->active()->create([
        'branch_id' => $branch->id,
        'category_id' => $customerCategory->id,
    ]);

    Supplier::factory()->count(2)->create([
        'branch_id' => $branch->id,
        'category_id' => $supplierCategory->id,
        'status' => 'active',
    ]);
}

/**
 * @return array<string, int>
 */
function demoKontrabonGiroCounts(): array
{
    return [
        'kontrabons' => Kontrabon::query()->count(),
        'kontrabon_items' => DB::table('kontrabon_items')->count(),
        'post_dated_checks' => PostDatedCheck::query()->count(),
        'post_dated_check_allocations' => DB::table('post_dated_check_allocations')->count(),
        'post_dated_check_journals' => DB::table('post_dated_check_journals')->count(),
        'customer_invoices' => CustomerInvoice::query()->count(),
        'supplier_bills' => SupplierBill::query()->count(),
        'journal_entries' => JournalEntry::query()->count(),
        'journal_entry_lines' => DB::table('journal_entry_lines')->count(),
    ];
}

it('seeds realistic kontrabon and giro mundur stages idempotently', function () {
    demoKontrabonGiroSetup();

    seed(DemoKontrabonGiroSeeder::class);
    $first = demoKontrabonGiroCounts();

    seed(DemoKontrabonGiroSeeder::class);
    $second = demoKontrabonGiroCounts();

    expect($second)->toBe($first)
        ->and($first['kontrabons'])->toBe(5)
        ->and($first['post_dated_checks'])->toBe(6)
        ->and(Kontrabon::query()->pluck('status')->unique()->sort()->values()->all())
        ->toBe(collect(Kontrabon::STATUSES)->sort()->values()->all())
        ->and(PostDatedCheck::query()->pluck('status')->unique()->sort()->values()->all())
        ->toBe(['bounced', 'cleared', 'deposited', 'received']);

    $year = now()->year;
    $kontrabonNumbers = Kontrabon::query()->pluck('kontrabon_number')->all();

    expect($kontrabonNumbers)
        ->toContain("KB-AR-{$year}-0001", "KB-AR-{$year}-0002", "KB-AR-{$year}-0003", "KB-AR-{$year}-0004", "KB-AP-{$year}-0001");

    $documentNumbers = PostDatedCheck::query()->pluck('document_number')->all();

    expect(collect($documentNumbers)->filter(fn (string $number): bool => str_starts_with($number, 'GM-AR-'))->count())->toBe(4)
        ->and(collect($documentNumbers)->filter(fn (string $number): bool => str_starts_with($number, 'GM-AP-'))->count())->toBe(2);
});

it('links statutory journals per stage and keeps AR/AP subledger consistent with GL', function () {
    demoKontrabonGiroSetup();
    seed(DemoKontrabonGiroSeeder::class);

    $received = PostDatedCheck::query()->where('check_number', 'BG-8841205')->firstOrFail();
    $deposited = PostDatedCheck::query()->where('check_number', 'BG-8841206')->firstOrFail();
    $cleared = PostDatedCheck::query()->where('check_number', 'BG-8841207')->firstOrFail();
    $bounced = PostDatedCheck::query()->where('check_number', 'BG-8841208')->firstOrFail();
    $payableReceived = PostDatedCheck::query()->where('check_number', 'BG-8841301')->firstOrFail();
    $payableCleared = PostDatedCheck::query()->where('check_number', 'BG-8841302')->firstOrFail();

    expect($received->status)->toBe(PostDatedCheck::STATUS_RECEIVED)
        ->and($received->journals()->pluck('stage')->all())->toBe(['received'])
        ->and($deposited->status)->toBe(PostDatedCheck::STATUS_DEPOSITED)
        ->and($deposited->journals()->pluck('stage')->all())->toBe(['received'])
        ->and($cleared->status)->toBe(PostDatedCheck::STATUS_CLEARED)
        ->and($cleared->journals()->pluck('stage')->sort()->values()->all())->toBe(['cleared', 'received'])
        ->and($bounced->status)->toBe(PostDatedCheck::STATUS_BOUNCED)
        ->and($bounced->journals()->pluck('stage')->sort()->values()->all())->toBe(['bounced', 'received'])
        ->and($payableReceived->status)->toBe(PostDatedCheck::STATUS_RECEIVED)
        ->and($payableCleared->status)->toBe(PostDatedCheck::STATUS_CLEARED)
        ->and($payableCleared->journals()->pluck('stage')->sort()->values()->all())->toBe(['cleared', 'received']);

    $bouncedInvoice = $bounced->allocations()->firstOrFail()->customerInvoice;
    expect($bouncedInvoice->status)->toBe('overdue')
        ->and((string) $bouncedInvoice->amount_due)->toBe('2250000.00');

    $completed = Kontrabon::query()->where('status', Kontrabon::STATUS_COMPLETED)->firstOrFail();
    $cancelled = Kontrabon::query()->where('status', Kontrabon::STATUS_CANCELLED)->firstOrFail();
    expect($completed->completed_at)->not->toBeNull()
        ->and($completed->items()->firstOrFail()->customerInvoice->status)->toBe('paid')
        ->and($cancelled->cancelled_at)->not->toBeNull()
        ->and($cancelled->items()->firstOrFail()->customerInvoice->active_kontrabon_id)->toBeNull();

    $unbalanced = DB::table('journal_entry_lines')
        ->selectRaw('journal_entry_id, SUM(debit) - SUM(credit) as diff')
        ->groupBy('journal_entry_id')
        ->havingRaw('ABS(SUM(debit) - SUM(credit)) > 0.01')
        ->pluck('journal_entry_id');

    expect($unbalanced->all())->toBe([]);

    $coaVersion = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $glBalance = function (string $code) use ($coaVersion): float {
        $row = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('journal_entries.status', 'posted')
            ->where('accounts.coa_version_id', $coaVersion->id)
            ->where('accounts.code', $code)
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as debit, COALESCE(SUM(journal_entry_lines.credit), 0) as credit')
            ->first();

        return (float) $row->debit - (float) $row->credit;
    };

    $openAr = (float) DB::table('customer_invoices')
        ->whereIn('status', ['sent', 'partially_paid', 'overdue'])
        ->where('amount_due', '>', 0)
        ->sum('amount_due');
    $openAp = (float) DB::table('supplier_bills')
        ->whereIn('status', ['confirmed', 'partially_paid', 'overdue'])
        ->where('amount_due', '>', 0)
        ->sum('amount_due');

    expect(round($glBalance('11200'), 2))->toBe(round($openAr, 2))
        ->and(round(-$glBalance('21100'), 2))->toBe(round($openAp, 2));
});

it('keeps user-visible demo labels free of placeholder markers', function () {
    demoKontrabonGiroSetup();
    seed(DemoKontrabonGiroSeeder::class);

    $visibleText = collect()
        ->merge(Kontrabon::query()->get(['kontrabon_number', 'notes', 'recipient_name', 'reference_number'])->flatMap(fn ($row) => [$row->kontrabon_number, $row->notes, $row->recipient_name, $row->reference_number]))
        ->merge(PostDatedCheck::query()->get(['document_number', 'check_number', 'issuer_bank_name', 'notes', 'bounce_reason'])->flatMap(fn ($row) => [$row->document_number, $row->check_number, $row->issuer_bank_name, $row->notes, $row->bounce_reason]))
        ->filter(fn ($value): bool => is_string($value) && $value !== '')
        ->implode(' ');

    expect(preg_match('/\b(sample|dummy|test|contoh|lorem)\b/i', $visibleText))->toBe(0);
});
