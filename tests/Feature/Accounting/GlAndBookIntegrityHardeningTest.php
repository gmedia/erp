<?php

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\JournalEntries\UpdateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Actions\PeriodClosings\ClosePeriodAction;
use App\Actions\PeriodClosings\ReopenPeriodAction;
use App\Models\Account;
use App\Models\AccountingBook;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Services\InterBranchClearingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('journal-entries', 'accounting-books', 'period-closings');

beforeEach(function () {
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    $user = CreatesBranchScopedUser::make($branch->id, [
        'journal_entry',
        'journal_entry.create',
        'journal_entry.edit',
        'journal_entry.delete',
        'accounting_book',
        'accounting_book.edit',
        'period_closing',
        'period_closing.create',
        'period_closing.edit',
    ]);
    Sanctum::actingAs($user, ['*']);
});

/**
 * @return array{company: Company, fiscalYear: FiscalYear, coa: CoaVersion, accounts: array<string, Account>}
 */
function gibihWorld(): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();

    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);

    $coa = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);

    $definitions = [
        '11110' => ['Cash in Banks', 'asset', 'debit'],
        '41000' => ['Sales Revenue', 'revenue', 'credit'],
        '51000' => ['Operating Expense', 'expense', 'debit'],
        '32000' => ['Retained Earnings', 'equity', 'credit'],
    ];

    $accounts = [];
    foreach ($definitions as $code => [$name, $type, $normalBalance]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'normal_balance' => $normalBalance,
            'level' => 3,
            'is_active' => true,
            'is_cash_flow' => false,
        ]);
    }

    return [
        'company' => $company,
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'accounts' => $accounts,
    ];
}

function gibihPostPnl(array $ctx): JournalEntry
{
    return app(CreateJournalEntryAction::class)->execute([
        'entry_date' => '2026-06-01',
        'description' => 'P&L activity',
        'status' => 'posted',
        'lines' => [
            ['account_id' => $ctx['accounts']['11110']->id, 'debit' => '1000.00', 'credit' => '0.00'],
            ['account_id' => $ctx['accounts']['41000']->id, 'debit' => '0.00', 'credit' => '1000.00'],
        ],
    ]);
}

function gibihAnnualClosing(array $ctx): PeriodClosing
{
    return PeriodClosing::factory()->annual()->create([
        'company_id' => $ctx['company']->id,
        'fiscal_year_id' => $ctx['fiscalYear']->id,
        'period_year' => 2026,
        'period_month' => null,
        'status' => 'draft',
        'book_code' => 'STATUTORY',
        'retained_earnings_account_id' => $ctx['accounts']['32000']->id,
    ]);
}

test('sub-cent lines are rejected 422 and inject rejects non-zero net clearing', function () {
    $ctx = gibihWorld();
    $accounts = $ctx['accounts'];

    $lines = [];
    for ($i = 0; $i < 250; $i++) {
        $lines[] = [
            'account_id' => $accounts['11110']->id,
            'debit' => '0.004',
            'credit' => '0',
        ];
    }
    $lines[] = [
        'account_id' => $accounts['41000']->id,
        'debit' => '0',
        'credit' => '1.00',
    ];

    postJson('/api/journal-entries', [
        'entry_date' => '2026-03-10',
        'description' => 'Sub-cent clearing probe',
        'lines' => $lines,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.debit']);

    foreach (['1e5', '1e-5'] as $scientific) {
        postJson('/api/journal-entries', [
            'entry_date' => '2026-03-10',
            'description' => 'Scientific notation probe ' . $scientific,
            'lines' => [
                ['account_id' => $accounts['11110']->id, 'debit' => $scientific, 'credit' => '0'],
                ['account_id' => $accounts['41000']->id, 'debit' => '0', 'credit' => $scientific],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['lines.0.debit']);
    }

    expect(JournalEntry::query()->where('description', 'Sub-cent clearing probe')->exists())->toBeFalse();

    $service = app(InterBranchClearingService::class);

    expect(fn () => $service->inject([
        ['account_id' => $accounts['11110']->id, 'branch_id' => 1, 'debit' => '100.00', 'credit' => '0.00', 'memo' => 'd'],
        ['account_id' => $accounts['41000']->id, 'branch_id' => 2, 'debit' => '0.00', 'credit' => '99.99', 'memo' => 'c'],
    ], 999))->toThrow(ValidationException::class);

    expect(fn () => $service->inject([
        ['account_id' => $accounts['11110']->id, 'branch_id' => 1, 'debit' => '0.004', 'credit' => '0', 'memo' => 'd'],
        ['account_id' => $accounts['41000']->id, 'branch_id' => 1, 'debit' => '0', 'credit' => '0.004', 'memo' => 'c'],
    ], 999))->toThrow(ValidationException::class);
});

test('CreateJournalEntryAction handles tiny and large totals without PHP 8.4 ValueError', function () {
    $ctx = gibihWorld();
    $accounts = $ctx['accounts'];
    $action = app(CreateJournalEntryAction::class);

    $tiny = $action->execute([
        'entry_date' => '2026-03-10',
        'description' => 'Tiny total fixture',
        'status' => 'posted',
        'lines' => [
            ['account_id' => $accounts['11110']->id, 'debit' => '0.000001', 'credit' => '0'],
            ['account_id' => $accounts['41000']->id, 'debit' => '0', 'credit' => '0.000001'],
        ],
    ]);

    expect($tiny)->toBeInstanceOf(JournalEntry::class);

    $largeLines = [];
    for ($i = 0; $i < 10; $i++) {
        $largeLines[] = ['account_id' => $accounts['11110']->id, 'debit' => '9999999999999.99', 'credit' => '0'];
        $largeLines[] = ['account_id' => $accounts['41000']->id, 'debit' => '0', 'credit' => '9999999999999.99'];
    }

    $large = $action->execute([
        'entry_date' => '2026-03-10',
        'description' => 'Large total fixture',
        'status' => 'posted',
        'lines' => $largeLines,
    ]);

    expect($large)->toBeInstanceOf(JournalEntry::class)
        ->and($large->lines()->count())->toBe(20);
});

test('UpdateJournalEntryAction refuses to mutate a stale posted journal entry', function () {
    $ctx = gibihWorld();
    $accounts = $ctx['accounts'];

    $draft = app(CreateJournalEntryAction::class)->execute([
        'entry_date' => '2026-03-10',
        'description' => 'Draft to post',
        'status' => 'draft',
        'lines' => [
            ['account_id' => $accounts['11110']->id, 'debit' => '10.00', 'credit' => '0.00'],
            ['account_id' => $accounts['41000']->id, 'debit' => '0.00', 'credit' => '10.00'],
        ],
    ]);

    JournalEntry::query()->whereKey($draft->id)->update(['status' => 'posted']);
    expect($draft->status)->toBe('draft');

    expect(fn () => app(UpdateJournalEntryAction::class)->execute($draft, [
        'entry_date' => '2026-03-11',
        'description' => 'Tampered',
        'lines' => [
            ['account_id' => $accounts['11110']->id, 'debit' => '99.00', 'credit' => '0.00'],
            ['account_id' => $accounts['41000']->id, 'debit' => '0.00', 'credit' => '99.00'],
        ],
    ]))->toThrow(ValidationException::class);

    expect($draft->fresh()->description)->toBe('Draft to post')
        ->and($draft->fresh()->entry_date->format('Y-m-d'))->toBe('2026-03-10')
        ->and((float) $draft->lines()->sum('debit'))->toBe(10.0);
});

test('ClosePeriodAction refuses to close a stale already-closed period instance', function () {
    $ctx = gibihWorld();
    gibihPostPnl($ctx);
    $closing = gibihAnnualClosing($ctx);
    $stale = PeriodClosing::query()->findOrFail($closing->id);

    $closed = app(ClosePeriodAction::class)->execute($closing);
    $closingEntryId = $closed->closing_journal_entry_id;
    expect($closed->status)->toBe('closed')
        ->and($closingEntryId)->not->toBeNull();

    $closingEntriesBefore = JournalEntry::query()
        ->where('source_type', PeriodClosing::class)
        ->where('source_id', $closing->id)
        ->where('journal_type', 'closing')
        ->count();

    expect(fn () => app(ClosePeriodAction::class)->execute($stale))
        ->toThrow(ValidationException::class);

    expect(JournalEntry::query()
        ->where('source_type', PeriodClosing::class)
        ->where('source_id', $closing->id)
        ->where('journal_type', 'closing')
        ->count())->toBe($closingEntriesBefore)
        ->and($stale->fresh()->status)->toBe('closed')
        ->and($stale->fresh()->closing_journal_entry_id)->toBe($closingEntryId);
});

test('ReopenPeriodAction refuses to reopen a stale already-reopened period instance', function () {
    $ctx = gibihWorld();
    gibihPostPnl($ctx);
    $closing = gibihAnnualClosing($ctx);
    $closed = app(ClosePeriodAction::class)->execute($closing);
    $stale = PeriodClosing::query()->findOrFail($closed->id);

    $reopened = app(ReopenPeriodAction::class)->execute($closed);
    expect($reopened->status)->toBe('reopened');

    $entriesBefore = JournalEntry::query()
        ->where('source_type', PeriodClosing::class)
        ->where('source_id', $closing->id)
        ->where('journal_type', 'closing')
        ->count();
    expect($entriesBefore)->toBe(2);

    expect(fn () => app(ReopenPeriodAction::class)->execute($stale))
        ->toThrow(ValidationException::class);

    expect(JournalEntry::query()
        ->where('source_type', PeriodClosing::class)
        ->where('source_id', $closing->id)
        ->where('journal_type', 'closing')
        ->count())->toBe($entriesBefore)
        ->and($stale->fresh()->status)->toBe('reopened');
});

test('closed extension book protects immutable config, deactivation, and propagates period lock to STATUTORY', function () {
    $ctx = gibihWorld();
    $company = $ctx['company'];
    $accounts = $ctx['accounts'];

    AccountingBook::ensureStatutory($company->id);

    $ifrs = AccountingBook::query()->create([
        'company_id' => $company->id,
        'code' => 'IFRS',
        'name' => 'IFRS Ledger',
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => AccountingBook::CODE_STATUTORY,
        'is_active' => true,
    ]);

    $tax = AccountingBook::query()->create([
        'company_id' => $company->id,
        'code' => 'TAX',
        'name' => 'Tax Ledger',
        'standard' => 'TAX',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => AccountingBook::CODE_STATUTORY,
        'is_active' => true,
    ]);

    AccountingBook::query()->create([
        'company_id' => $company->id,
        'code' => 'LEAD1',
        'name' => 'Leading Ledger',
        'standard' => 'PSAK',
        'ledger_mode' => AccountingBook::MODE_LEADING,
        'base_book_code' => null,
        'is_active' => true,
    ]);

    PeriodClosing::factory()->closed()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $ctx['fiscalYear']->id,
        'book_code' => 'IFRS',
        'period_year' => 2026,
        'period_month' => 3,
        'closing_type' => 'monthly',
        'retained_earnings_account_id' => $accounts['32000']->id,
    ]);

    JournalEntry::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $ctx['fiscalYear']->id,
        'book_code' => 'TAX',
        'status' => 'posted',
        'entry_date' => '2026-03-10',
    ]);

    putJson("/api/accounting-books/{$ifrs->ulid}", ['code' => 'IFRS_NEW'])->assertStatus(422);
    putJson("/api/accounting-books/{$ifrs->ulid}", ['ledger_mode' => AccountingBook::MODE_STANDALONE])->assertStatus(422);
    putJson("/api/accounting-books/{$ifrs->ulid}", ['base_book_code' => 'LEAD1'])->assertStatus(422);
    putJson("/api/accounting-books/{$ifrs->ulid}", ['is_active' => false])->assertStatus(422);

    putJson("/api/accounting-books/{$tax->ulid}", ['code' => 'TAX_NEW'])->assertStatus(422);
    putJson("/api/accounting-books/{$tax->ulid}", ['ledger_mode' => AccountingBook::MODE_STANDALONE])->assertStatus(422);

    putJson("/api/accounting-books/{$tax->ulid}", ['is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    // Even when a closed extension book is deactivated out-of-band, its closed
    // period lock must still propagate to STATUTORY postings.
    AccountingBook::query()->whereKey($ifrs->id)->update(['is_active' => false]);

    expect(app(AssertPeriodOpenForPostingAction::class)->isLocked(
        $ctx['fiscalYear']->id,
        Carbon::parse('2026-03-15'),
        $company->id,
        null,
        'STATUTORY',
    ))->toBeTrue();

    expect(fn () => app(CreateJournalEntryAction::class)->execute([
        'entry_date' => '2026-03-15',
        'description' => 'STATUTORY posting after extension close',
        'status' => 'posted',
        'book_code' => 'STATUTORY',
        'lines' => [
            ['account_id' => $accounts['11110']->id, 'debit' => '10.00', 'credit' => '0.00'],
            ['account_id' => $accounts['41000']->id, 'debit' => '0.00', 'credit' => '10.00'],
        ],
    ]))->toThrow(ValidationException::class);
});
