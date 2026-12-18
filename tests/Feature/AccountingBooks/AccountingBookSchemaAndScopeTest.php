<?php

use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\AccountingBook;
use App\Models\Company;
use App\Models\ConsolidationElimination;
use App\Models\ConsolidationRun;
use App\Models\Currency;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Support\Accounting\BookQueryScope;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('accounting-books');

// DDL pada MariaDB commit implisit dan keluar dari transaksi test: paksa migrasi ulang untuk berkas berikutnya.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

function accountingBookDefaultCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
}

function accountingBookIdrCurrency(): Currency
{
    return Currency::query()->firstOrCreate(
        ['code' => 'IDR'],
        [
            'name' => 'Rupiah Indonesia',
            'symbol' => 'Rp',
            'decimal_places' => 2,
            'is_base' => true,
            'is_active' => true,
        ],
    );
}

test('migrasi membuat accounting_books, seed STATUTORY, dan kolom book_code dengan default STATUTORY', function () {
    expect(Schema::hasTable('accounting_books'))->toBeTrue()
        ->and(Schema::hasColumns('accounting_books', [
            'id', 'ulid', 'company_id', 'code', 'name', 'standard', 'ledger_mode',
            'base_book_code', 'is_active', 'description', 'created_by', 'created_at', 'updated_at',
        ]))->toBeTrue();

    $companies = DB::table('companies')->pluck('id');
    expect($companies)->not->toBeEmpty();

    foreach ($companies as $companyId) {
        $statutory = DB::table('accounting_books')
            ->where('company_id', $companyId)
            ->where('code', 'STATUTORY')
            ->first();

        expect($statutory)->not->toBeNull()
            ->and($statutory->name)->toBe('Statutory Ledger (PSAK)')
            ->and($statutory->standard)->toBe('PSAK')
            ->and($statutory->ledger_mode)->toBe('leading')
            ->and($statutory->base_book_code)->toBeNull()
            ->and((bool) $statutory->is_active)->toBeTrue()
            ->and(strlen((string) $statutory->ulid))->toBe(26);
    }

    $newCompany = Company::factory()->create();
    $migration = require database_path('migrations/2027_05_10_000100_create_accounting_books_and_add_book_code_columns.php');
    $migration->up();
    $migration->up();

    expect(DB::table('accounting_books')
        ->where('company_id', $newCompany->id)
        ->where('code', 'STATUTORY')
        ->count())->toBe(1);

    foreach (['journal_entries', 'period_closings', 'account_balances', 'consolidation_runs'] as $table) {
        expect(Schema::hasColumn($table, 'book_code'))->toBeTrue();

        $column = collect(Schema::getColumns($table))->firstWhere('name', 'book_code');
        expect($column)->not->toBeNull()
            ->and($column['type'])->toContain('varchar(24)')
            ->and(trim((string) $column['default'], "'"))->toBe('STATUTORY');
    }

    expect(Schema::hasIndex('journal_entries', 'je_company_book_status_date_idx'))->toBeTrue()
        ->and(Schema::hasIndex('journal_entries', 'je_company_book_fy_status_idx'))->toBeTrue()
        ->and(Schema::hasIndex('period_closings', 'period_closings_company_book_unique'))->toBeTrue()
        ->and(Schema::hasIndex('period_closings', 'period_closings_company_unique'))->toBeFalse()
        ->and(Schema::hasIndex('account_balances', 'account_balances_company_book_unique'))->toBeTrue()
        ->and(Schema::hasIndex('account_balances', 'account_balances_company_unique'))->toBeFalse()
        ->and(Schema::hasIndex('consolidation_runs', 'consolidation_run_scope_book_unique'))->toBeTrue()
        ->and(Schema::hasIndex('consolidation_runs', 'consolidation_run_scope_unique'))->toBeFalse();
});

test('unique komposit mengizinkan buku berbeda pada cakupan sama dan menolak duplikat dalam buku yang sama', function () {
    $company = accountingBookDefaultCompany();
    $fiscalYear = FiscalYear::factory()->create();
    $account = Account::factory()->create();
    $currency = accountingBookIdrCurrency();

    $periodAttrs = [
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'period_month' => 1,
        'period_year' => 2026,
        'closing_type' => 'monthly',
        'retained_earnings_account_id' => null,
        'created_by' => null,
    ];

    $statutoryClosing = PeriodClosing::factory()->create([...$periodAttrs, 'book_code' => 'STATUTORY']);
    $ifrsClosing = PeriodClosing::factory()->create([...$periodAttrs, 'book_code' => 'IFRS']);

    expect($statutoryClosing->book_code)->toBe('STATUTORY')
        ->and($ifrsClosing->book_code)->toBe('IFRS');

    expect(fn () => PeriodClosing::factory()->create([...$periodAttrs, 'book_code' => 'STATUTORY']))
        ->toThrow(QueryException::class);

    $balanceAttrs = [
        'company_id' => $company->id,
        'account_id' => $account->id,
        'fiscal_year_id' => $fiscalYear->id,
        'period_month' => 1,
        'period_year' => 2026,
    ];

    $statutoryBalance = AccountBalance::factory()->create([...$balanceAttrs, 'book_code' => 'STATUTORY']);
    $ifrsBalance = AccountBalance::factory()->create([...$balanceAttrs, 'book_code' => 'IFRS']);

    expect($statutoryBalance->book_code)->toBe('STATUTORY')
        ->and($ifrsBalance->book_code)->toBe('IFRS');

    expect(fn () => AccountBalance::factory()->create([...$balanceAttrs, 'book_code' => 'STATUTORY']))
        ->toThrow(QueryException::class);

    $runAttrs = [
        'parent_company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'as_of_date' => '2026-01-31',
        'reporting_currency_id' => $currency->id,
        'status' => 'completed',
        'rate_snapshots' => [['company_id' => $company->id]],
    ];

    $statutoryRun = ConsolidationRun::query()->create([
        ...$runAttrs,
        'run_number' => 'CNS-2026-900001',
        'book_code' => 'STATUTORY',
    ]);
    $ifrsRun = ConsolidationRun::query()->create([
        ...$runAttrs,
        'run_number' => 'CNS-2026-900002',
        'book_code' => 'IFRS',
    ]);

    expect($statutoryRun->book_code)->toBe('STATUTORY')
        ->and($ifrsRun->book_code)->toBe('IFRS');

    expect(fn () => ConsolidationRun::query()->create([
        ...$runAttrs,
        'run_number' => 'CNS-2026-900003',
        'book_code' => 'STATUTORY',
    ]))->toThrow(QueryException::class);
});

test('consolidation_eliminations.elimination_type menerima auto_ic_unrealized_inventory', function () {
    $company = accountingBookDefaultCompany();
    $fiscalYear = FiscalYear::factory()->create();
    $currency = accountingBookIdrCurrency();

    $run = ConsolidationRun::query()->create([
        'run_number' => 'CNS-2026-900010',
        'parent_company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'as_of_date' => '2026-01-31',
        'reporting_currency_id' => $currency->id,
        'status' => 'completed',
        'rate_snapshots' => [['company_id' => $company->id]],
    ]);

    $elimination = ConsolidationElimination::query()->create([
        'consolidation_run_id' => $run->id,
        'elimination_type' => 'auto_ic_unrealized_inventory',
        'source_company_id' => $company->id,
        'target_company_id' => $company->id,
        'debit_account_code' => '51000',
        'credit_account_code' => '13000',
        'amount' => '1250.00',
        'description' => 'Eliminasi laba belum terealisasi persediaan',
        'is_automatic' => true,
    ]);

    expect($elimination->fresh()->elimination_type)->toBe('auto_ic_unrealized_inventory');
});

test('BookQueryScope me-resolve buku, memisahkan perusahaan, dan memvalidasi konfigurasi extension', function () {
    $companyA = accountingBookDefaultCompany();
    $companyB = Company::factory()->create();

    $ifrsExtension = AccountingBook::query()->create([
        'company_id' => $companyA->id,
        'code' => AccountingBook::CODE_IFRS,
        'name' => 'IFRS Ledger',
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => AccountingBook::CODE_STATUTORY,
        'is_active' => true,
    ]);
    $taxStandalone = AccountingBook::query()->create([
        'company_id' => $companyA->id,
        'code' => AccountingBook::CODE_TAX,
        'name' => 'Tax Ledger',
        'standard' => 'TAX_ID',
        'ledger_mode' => AccountingBook::MODE_STANDALONE,
        'base_book_code' => null,
        'is_active' => true,
    ]);
    $leadingIfrs = AccountingBook::query()->create([
        'company_id' => $companyB->id,
        'code' => AccountingBook::CODE_IFRS,
        'name' => 'IFRS Leading Ledger',
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_LEADING,
        'base_book_code' => null,
        'is_active' => true,
    ]);
    AccountingBook::query()->create([
        'company_id' => $companyB->id,
        'code' => 'IFRS_LEAD',
        'name' => 'IFRS Lead Reference',
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_LEADING,
        'base_book_code' => null,
        'is_active' => true,
    ]);

    expect($ifrsExtension->constituentBookCodes())->toBe(['STATUTORY', 'IFRS'])
        ->and($taxStandalone->constituentBookCodes())->toBe(['TAX'])
        ->and($leadingIfrs->constituentBookCodes())->toBe(['IFRS']);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $statutory = BookQueryScope::resolveConstituentBooks($companyA->id, 'statutory');
    $statutoryQueries = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains($query['query'], 'accounting_books'));
    DB::disableQueryLog();

    expect($statutory)->toBe(['STATUTORY'])
        ->and($statutoryQueries)->toHaveCount(0);

    expect(BookQueryScope::normalizeBookCode(null))->toBe('STATUTORY')
        ->and(BookQueryScope::normalizeBookCode(' ifrs '))->toBe('IFRS')
        ->and(BookQueryScope::resolveConstituentBooks($companyA->id, 'IFRS'))->toBe(['STATUTORY', 'IFRS'])
        ->and(BookQueryScope::resolveConstituentBooks($companyA->id, 'TAX'))->toBe(['TAX'])
        ->and(BookQueryScope::resolveConstituentBooks($companyA->id, 'UNKNOWN'))->toBe(['UNKNOWN'])
        ->and(BookQueryScope::resolveConstituentBooks($companyB->id, 'IFRS'))->toBe(['IFRS']);

    $entryStatutory = JournalEntry::factory()->create([
        'company_id' => $companyA->id,
        'book_code' => 'STATUTORY',
    ]);
    $entryIfrs = JournalEntry::factory()->create([
        'company_id' => $companyA->id,
        'book_code' => 'IFRS',
    ]);
    $entryTax = JournalEntry::factory()->create([
        'company_id' => $companyA->id,
        'book_code' => 'TAX',
    ]);

    $extensionQuery = JournalEntry::query();
    BookQueryScope::apply($extensionQuery, 'journal_entries.book_code', $companyA->id, 'IFRS');
    expect($extensionQuery->pluck('id')->all())->toEqualCanonicalizing([$entryStatutory->id, $entryIfrs->id]);

    $standaloneQuery = JournalEntry::query();
    BookQueryScope::apply($standaloneQuery, 'journal_entries.book_code', $companyA->id, 'TAX');
    expect($standaloneQuery->pluck('id')->all())->toBe([$entryTax->id]);

    $layerQuery = JournalEntry::query();
    BookQueryScope::applyLayerOnly($layerQuery, 'journal_entries.book_code', 'ifrs');
    expect($layerQuery->pluck('id')->all())->toBe([$entryIfrs->id]);

    BookQueryScope::assertValidExtensionConfig($companyA->id, 'IFRS', 'extension', 'STATUTORY');
    BookQueryScope::assertValidExtensionConfig($companyB->id, 'IFRS_EXT', 'extension', 'IFRS_LEAD');

    expect(fn () => BookQueryScope::assertValidExtensionConfig($companyA->id, 'STATUTORY', 'extension', 'STATUTORY'))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => BookQueryScope::assertValidExtensionConfig($companyA->id, 'IFRS', 'extension', null))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => BookQueryScope::assertValidExtensionConfig($companyA->id, 'IFRS', 'extension', 'IFRS'))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => BookQueryScope::assertValidExtensionConfig($companyA->id, 'IFRS_EXT', 'extension', 'IFRS'))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => BookQueryScope::assertValidExtensionConfig($companyA->id, 'IFRS_EXT', 'extension', 'IFRS_LEAD'))
        ->toThrow(InvalidArgumentException::class);
});

test('down() idempoten dan up() memulihkan skema untuk kedua migrasi 2027_05_10', function () {
    $schemaMigration = require database_path('migrations/2027_05_10_000100_create_accounting_books_and_add_book_code_columns.php');
    $permissionMigration = require database_path('migrations/2027_05_10_000150_add_accounting_books_permissions.php');
    $permissionNames = ['accounting_book', 'accounting_book.create', 'accounting_book.edit', 'accounting_book.delete'];

    try {
        $permissionMigration->down();
        $permissionMigration->down();
        $schemaMigration->down();
        $schemaMigration->down();

        expect(Schema::hasTable('accounting_books'))->toBeFalse()
            ->and(Schema::hasColumn('journal_entries', 'book_code'))->toBeFalse()
            ->and(Schema::hasColumn('period_closings', 'book_code'))->toBeFalse()
            ->and(Schema::hasColumn('account_balances', 'book_code'))->toBeFalse()
            ->and(Schema::hasColumn('consolidation_runs', 'book_code'))->toBeFalse()
            ->and(Schema::hasIndex('period_closings', 'period_closings_company_book_unique'))->toBeFalse()
            ->and(Schema::hasIndex('account_balances', 'account_balances_company_book_unique'))->toBeFalse()
            ->and(Schema::hasIndex('consolidation_runs', 'consolidation_run_scope_book_unique'))->toBeFalse()
            ->and(Permission::query()->whereIn('name', $permissionNames)->exists())->toBeFalse();

        $schemaMigration->up();
        $permissionMigration->up();

        expect(Schema::hasTable('accounting_books'))->toBeTrue()
            ->and(Schema::hasColumn('journal_entries', 'book_code'))->toBeTrue()
            ->and(Schema::hasColumn('period_closings', 'book_code'))->toBeTrue()
            ->and(Schema::hasColumn('account_balances', 'book_code'))->toBeTrue()
            ->and(Schema::hasColumn('consolidation_runs', 'book_code'))->toBeTrue()
            ->and(Schema::hasIndex('period_closings', 'period_closings_company_unique'))->toBeFalse()
            ->and(Schema::hasIndex('period_closings', 'period_closings_company_book_unique'))->toBeTrue()
            ->and(Schema::hasIndex('account_balances', 'account_balances_company_unique'))->toBeFalse()
            ->and(Schema::hasIndex('account_balances', 'account_balances_company_book_unique'))->toBeTrue()
            ->and(Schema::hasIndex('consolidation_runs', 'consolidation_run_scope_unique'))->toBeFalse()
            ->and(Schema::hasIndex('consolidation_runs', 'consolidation_run_scope_book_unique'))->toBeTrue()
            ->and(Permission::query()->whereIn('name', $permissionNames)->count())->toBe(4);
    } finally {
        if (! Schema::hasTable('accounting_books')) {
            $schemaMigration->up();
        }
        if (! Permission::query()->whereIn('name', $permissionNames)->exists()) {
            $permissionMigration->up();
        }
    }
});
