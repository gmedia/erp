<?php

use App\Models\Account;
use App\Models\AccountingBook;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\LeaseContract;
use App\Models\LeaseSchedule;
use App\Models\LeaseScheduleJournal;
use App\Models\PeriodClosing;
use App\Models\User;
use Database\Seeders\BranchSeeder;
use Database\Seeders\CoaSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class)->group('leases');

beforeEach(function (): void {
    $this->seed(BranchSeeder::class);
    $this->seed(CoaSeeder::class);

    User::factory()->create(['email' => config('app.admin')]);
});

function runPsak73LeasesDemoSeeder(): void
{
    $seeder = require database_path('seeders/demo/psak73-leases.php');

    expect($seeder)->toBeInstanceOf(Seeder::class);

    $seeder->setContainer(app());
    $seeder->__invoke();
}

it('returns an anonymous seeder and no-ops in production', function () {
    $seeder = require database_path('seeders/demo/psak73-leases.php');

    expect($seeder)->toBeInstanceOf(Seeder::class)
        ->and((new ReflectionClass($seeder))->isAnonymous())->toBeTrue();

    $accountCountBefore = Account::query()->count();

    $this->app['env'] = 'production';

    $seeder->setContainer(app());
    $seeder->__invoke();

    expect(LeaseContract::query()->count())->toBe(0)
        ->and(LeaseSchedule::query()->count())->toBe(0)
        ->and(AccountingBook::query()->where('code', AccountingBook::CODE_TAX)->count())->toBe(0)
        ->and(Account::query()->count())->toBe($accountCountBefore)
        ->and(LeaseScheduleJournal::query()->count())->toBe(0);
});

it('seeds active, draft, and low-value exempt contracts with multi-book journals and no placeholder markers', function () {
    runPsak73LeasesDemoSeeder();

    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $contracts = LeaseContract::query()
        ->where('company_id', $company->id)
        ->orderBy('contract_number')
        ->get();

    expect($contracts->pluck('contract_number')->all())->toBe([
        'LS-2026-0001',
        'LS-2026-0002',
        'LS-2026-0003',
    ]);

    $active = $contracts->firstWhere('contract_number', 'LS-2026-0001');
    $draft = $contracts->firstWhere('contract_number', 'LS-2026-0002');
    $exempt = $contracts->firstWhere('contract_number', 'LS-2026-0003');

    expect($active)->not->toBeNull()
        ->and($active->status)->toBe(LeaseContract::STATUS_ACTIVE)
        ->and($active->asset_description)->toBe('Warehouse Logistics Cikarang')
        ->and($active->tax_book_treatment)->toBe(LeaseContract::TAX_TREATMENT_OPERATING_STRAIGHT_LINE)
        ->and(bccomp((string) $active->initial_liability_functional, '0', 2))->toBeGreaterThan(0)
        ->and(bccomp((string) $active->initial_rou_functional, '0', 2))->toBeGreaterThan(0)
        ->and($active->schedules()->count())->toBe($active->term_months)
        ->and($active->schedules()->where('status', LeaseSchedule::STATUS_POSTED)->count())->toBe(1)
        ->and($active->schedules()->where('period_number', 1)->value('status'))->toBe(LeaseSchedule::STATUS_POSTED)
        ->and($draft)->not->toBeNull()
        ->and($draft->status)->toBe(LeaseContract::STATUS_DRAFT)
        ->and($draft->asset_description)->toBe('Fleet Cold-Chain Truck')
        ->and($draft->is_short_term_exempt)->toBeFalse()
        ->and($draft->is_low_value_exempt)->toBeFalse()
        ->and($exempt)->not->toBeNull()
        ->and($exempt->status)->toBe(LeaseContract::STATUS_DRAFT)
        ->and($exempt->asset_description)->toBe('Office Printer Low-Value Exempt')
        ->and($exempt->is_low_value_exempt)->toBeTrue();

    $book = AccountingBook::query()
        ->where('company_id', $company->id)
        ->where('code', AccountingBook::CODE_TAX)
        ->first();

    expect($book)->not->toBeNull()
        ->and($book->ledger_mode)->toBe(AccountingBook::MODE_EXTENSION)
        ->and($book->base_book_code)->toBe(AccountingBook::CODE_STATUTORY)
        ->and($book->is_active)->toBeTrue();

    $fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();
    $coaVersion = CoaVersion::query()
        ->where('fiscal_year_id', $fiscalYear->id)
        ->where('status', 'active')
        ->firstOrFail();

    $leaseAccounts = Account::query()
        ->where('coa_version_id', $coaVersion->id)
        ->whereIn('code', ['12500', '12510', '22500', '21450', '21460', '52300', '52310', '52320'])
        ->get();

    expect($leaseAccounts)->toHaveCount(8);

    $journals = JournalEntry::query()
        ->where('source_type', LeaseContract::class)
        ->where('source_id', $active->id)
        ->with('lines')
        ->orderBy('id')
        ->get();

    expect($journals)->toHaveCount(4)
        ->and($journals->where('book_code', AccountingBook::CODE_STATUTORY))->toHaveCount(2)
        ->and($journals->where('book_code', AccountingBook::CODE_TAX))->toHaveCount(2)
        ->and($journals->every(fn (JournalEntry $journal): bool => $journal->status === 'posted' && $journal->isBalanced()))->toBeTrue()
        ->and($journals->every(fn (JournalEntry $journal): bool => preg_match('/^(JV|RJ)-\d{4}-\d{5}$/', $journal->entry_number) === 1))->toBeTrue();

    $pivots = LeaseScheduleJournal::query()->where('lease_contract_id', $active->id)->get();

    expect($pivots)->toHaveCount(4)
        ->and($pivots->pluck('posting_stage')->unique()->sort()->values()->all())->toBe([
            LeaseScheduleJournal::STAGE_COMMENCEMENT,
            LeaseScheduleJournal::STAGE_PERIODIC_ACCRUAL,
        ])
        ->and($pivots->pluck('book_code')->unique()->sort()->values()->all())->toBe([
            AccountingBook::CODE_STATUTORY,
            AccountingBook::CODE_TAX,
        ]);

    $forbiddenAccountIds = Account::query()
        ->where('coa_version_id', $coaVersion->id)
        ->whereIn('code', ['11110', '11120', '11200', '21100'])
        ->pluck('id')
        ->all();

    $leaseLineAccountIds = DB::table('journal_entry_lines')
        ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
        ->where('journal_entries.source_type', LeaseContract::class)
        ->pluck('journal_entry_lines.account_id')
        ->unique()
        ->all();

    expect(array_intersect($forbiddenAccountIds, $leaseLineAccountIds))->toBe([]);

    $visible = json_encode([
        $contracts->map(fn (LeaseContract $contract): array => [
            'contract_number' => $contract->contract_number,
            'asset_description' => $contract->asset_description,
            'notes' => $contract->notes,
        ])->all(),
        $leaseAccounts->pluck('name')->all(),
        $journals->pluck('description')->all(),
    ], JSON_THROW_ON_ERROR);

    expect($visible)->not->toMatch('/\b(sample|dummy|lorem|contoh|test)\b/i');

    $source = (string) file_get_contents(database_path('seeders/demo/psak73-leases.php'));

    expect($source)->not->toMatch('/\b(sample|dummy|lorem|contoh|test)\b/i')
        ->and($source)->not->toMatch('/gmedia/i');
});

it('is idempotent when run repeatedly', function () {
    runPsak73LeasesDemoSeeder();

    $before = [
        'contracts' => LeaseContract::query()->count(),
        'schedules' => LeaseSchedule::query()->count(),
        'pivots' => LeaseScheduleJournal::query()->count(),
        'journals' => JournalEntry::query()->where('source_type', LeaseContract::class)->count(),
        'books' => AccountingBook::query()->count(),
        'accounts' => Account::query()->count(),
        'contract_ulids' => LeaseContract::query()->orderBy('id')->pluck('ulid')->all(),
        'journal_ids' => JournalEntry::query()->where('source_type', LeaseContract::class)->orderBy('id')->pluck('id')->all(),
    ];

    runPsak73LeasesDemoSeeder();

    $after = [
        'contracts' => LeaseContract::query()->count(),
        'schedules' => LeaseSchedule::query()->count(),
        'pivots' => LeaseScheduleJournal::query()->count(),
        'journals' => JournalEntry::query()->where('source_type', LeaseContract::class)->count(),
        'books' => AccountingBook::query()->count(),
        'accounts' => Account::query()->count(),
        'contract_ulids' => LeaseContract::query()->orderBy('id')->pluck('ulid')->all(),
        'journal_ids' => JournalEntry::query()->where('source_type', LeaseContract::class)->orderBy('id')->pluck('id')->all(),
    ];

    expect($after)->toBe($before);
});

it('skips commencement and posting when the period is locked', function () {
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $currentYear = (int) now()->year;
    $fiscalYear = FiscalYear::query()->where('name', (string) $currentYear)->firstOrFail();
    $retainedEarningsId = Account::query()
        ->where('code', '32000')
        ->whereHas('coaVersion', fn ($query) => $query->where('fiscal_year_id', $fiscalYear->id))
        ->value('id');

    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'company_id' => $company->id,
        'closing_type' => 'monthly',
        'period_year' => $currentYear,
        'period_month' => 10,
        'retained_earnings_account_id' => $retainedEarningsId,
    ]);

    runPsak73LeasesDemoSeeder();

    $contract = LeaseContract::query()->where('contract_number', 'LS-2026-0001')->firstOrFail();

    expect($contract->status)->toBe(LeaseContract::STATUS_DRAFT)
        ->and($contract->schedules()->count())->toBe(0)
        ->and(JournalEntry::query()
            ->where('source_type', LeaseContract::class)
            ->where('source_id', $contract->id)
            ->count())->toBe(0);
});
