<?php

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\Account;
use App\Models\AccountingBook;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('accounting-books');

beforeEach(function () {
    $this->company = abcDefaultCompany();
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->user = CreatesBranchScopedUser::make($this->branch->id, [
        'accounting_book',
        'accounting_book.create',
        'accounting_book.edit',
        'accounting_book.delete',
    ]);
    Sanctum::actingAs($this->user, ['*']);
});

function abcDefaultCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function abcBook(Company $company, string $code, array $overrides = []): AccountingBook
{
    return AccountingBook::query()->create(array_merge([
        'company_id' => $company->id,
        'code' => $code,
        'name' => $code . ' Ledger',
        'standard' => 'PSAK',
        'ledger_mode' => AccountingBook::MODE_STANDALONE,
        'base_book_code' => null,
        'is_active' => true,
    ], $overrides));
}

/**
 * @param  list<array{0: Account, 1: string|int|float, 2: string|int|float}>  $lines
 */
function abcPostJournal(
    string $date,
    array $lines,
    string $bookCode = 'STATUTORY',
): JournalEntry {
    return app(CreateJournalEntryAction::class)->execute([
        'entry_date' => $date,
        'description' => 'Bridge fixture ' . $bookCode,
        'status' => 'posted',
        'book_code' => $bookCode,
        'lines' => array_map(fn (array $line): array => [
            'account_id' => $line[0]->id,
            'debit' => $line[1],
            'credit' => $line[2],
            'memo' => 'fixture',
        ], $lines),
    ]);
}

test('GET /api/accounting-books ensures STATUTORY and orders it first', function () {
    AccountingBook::query()->where('company_id', $this->company->id)->delete();
    abcBook($this->company, 'TAX', ['standard' => 'TAX']);
    abcBook($this->company, 'IFRS', [
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => AccountingBook::CODE_STATUTORY,
    ]);

    $response = getJson('/api/accounting-books')->assertOk();
    $data = $response->json('data');

    expect(array_column($data, 'code'))->toBe(['STATUTORY', 'IFRS', 'TAX'])
        ->and($data[0]['ledger_mode'])->toBe('leading')
        ->and($data[0]['standard'])->toBe('PSAK')
        ->and($data[0]['is_active'])->toBeTrue()
        ->and(strlen($data[0]['ulid']))->toBe(26);

    getJson('/api/accounting-books')->assertOk();

    expect(AccountingBook::query()
        ->where('company_id', $this->company->id)
        ->where('code', 'STATUTORY')
        ->count())->toBe(1);
});

test('POST /api/accounting-books creates books and enforces protected code and extension base rules', function () {
    $created = postJson('/api/accounting-books', [
        'code' => ' ifrs ',
        'name' => 'IFRS Ledger',
        'standard' => 'IFRS',
        'ledger_mode' => 'extension',
        'base_book_code' => 'STATUTORY',
    ])->assertCreated()
        ->assertJsonPath('data.code', 'IFRS')
        ->assertJsonPath('data.name', 'IFRS Ledger')
        ->assertJsonPath('data.standard', 'IFRS')
        ->assertJsonPath('data.ledger_mode', 'extension')
        ->assertJsonPath('data.base_book_code', 'STATUTORY')
        ->assertJsonPath('data.is_active', true);

    $ifrsUlid = (string) $created->json('data.ulid');
    expect(strlen($ifrsUlid))->toBe(26);

    getJson("/api/accounting-books/{$ifrsUlid}")
        ->assertOk()
        ->assertJsonPath('data.code', 'IFRS');

    postJson('/api/accounting-books', [
        'code' => 'MGMT',
        'name' => 'Management Ledger',
        'standard' => 'MANAGEMENT',
        'ledger_mode' => 'leading',
    ])->assertCreated()
        ->assertJsonPath('data.code', 'MGMT')
        ->assertJsonPath('data.base_book_code', null);

    postJson('/api/accounting-books', [
        'code' => 'TAX',
        'name' => 'Tax Ledger',
        'standard' => 'TAX',
        'ledger_mode' => 'standalone',
    ])->assertCreated()
        ->assertJsonPath('data.base_book_code', null);

    postJson('/api/accounting-books', [
        'code' => 'IFRS_EXT',
        'name' => 'IFRS Extension Default Base',
        'standard' => 'IFRS',
        'ledger_mode' => 'extension',
    ])->assertCreated()
        ->assertJsonPath('data.base_book_code', 'STATUTORY');

    postJson('/api/accounting-books', [
        'code' => 'IFRS2',
        'name' => 'Chained Extension',
        'standard' => 'IFRS',
        'ledger_mode' => 'extension',
        'base_book_code' => 'IFRS',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'accounting_book.invalid_extension_base')
        ->assertJsonPath('message', 'An extension accounting book must reference STATUTORY or a leading book in the same company.');

    abcBook($this->company, 'OLD_LEAD', ['ledger_mode' => AccountingBook::MODE_LEADING, 'is_active' => false]);

    postJson('/api/accounting-books', [
        'code' => 'IFRS3',
        'name' => 'Inactive Base Extension',
        'standard' => 'IFRS',
        'ledger_mode' => 'extension',
        'base_book_code' => 'OLD_LEAD',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'accounting_book.invalid_extension_base');

    postJson('/api/accounting-books', [
        'code' => 'SELF_EXT',
        'name' => 'Self Base Extension',
        'standard' => 'IFRS',
        'ledger_mode' => 'extension',
        'base_book_code' => 'SELF_EXT',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'accounting_book.invalid_extension_base');

    $otherCompany = Company::factory()->create(['is_default' => false, 'is_active' => true]);
    abcBook($otherCompany, 'OTHER_LEAD', ['ledger_mode' => AccountingBook::MODE_LEADING]);

    postJson('/api/accounting-books', [
        'code' => 'CROSS_EXT',
        'name' => 'Cross Company Base Extension',
        'standard' => 'IFRS',
        'ledger_mode' => 'extension',
        'base_book_code' => 'OTHER_LEAD',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'accounting_book.invalid_extension_base');

    postJson('/api/accounting-books', [
        'code' => 'statutory',
        'name' => 'Statutory Clone',
        'standard' => 'PSAK',
        'ledger_mode' => 'leading',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'accounting_book.statutory_protected')
        ->assertJsonPath('message', 'The STATUTORY accounting book is protected and cannot be modified or deleted.');

    postJson('/api/accounting-books', [
        'code' => 'BADSTD',
        'name' => 'Bad Standard',
        'standard' => 'BOGUS',
        'ledger_mode' => 'leading',
    ])->assertStatus(422)
        ->assertJsonValidationErrors('standard');

    postJson('/api/accounting-books', [
        'code' => 'BADMODE',
        'name' => 'Bad Mode',
        'standard' => 'PSAK',
        'ledger_mode' => 'parallel',
    ])->assertStatus(422)
        ->assertJsonValidationErrors('ledger_mode');

    postJson('/api/accounting-books', [
        'code' => 'bad-code!',
        'name' => 'Bad Code',
        'standard' => 'PSAK',
        'ledger_mode' => 'leading',
    ])->assertStatus(422)
        ->assertJsonValidationErrors('code');

    postJson('/api/accounting-books', [
        'code' => 'IFRS',
        'name' => 'Duplicate IFRS',
        'standard' => 'IFRS',
        'ledger_mode' => 'extension',
        'base_book_code' => 'STATUTORY',
    ])->assertStatus(422)
        ->assertJsonValidationErrors('code');
});

test('PUT /api/accounting-books updates books and enforces protected code and extension base rules', function () {
    AccountingBook::ensureStatutory($this->company->id);
    $statutory = AccountingBook::query()
        ->where('company_id', $this->company->id)
        ->where('code', 'STATUTORY')
        ->firstOrFail();
    $ifrs = abcBook($this->company, 'IFRS', [
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => 'STATUTORY',
    ]);
    abcBook($this->company, 'LEAD1', ['ledger_mode' => AccountingBook::MODE_LEADING]);
    abcBook($this->company, 'EXT2', [
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => 'STATUTORY',
    ]);
    abcBook($this->company, 'OLD_LEAD', [
        'ledger_mode' => AccountingBook::MODE_LEADING,
        'is_active' => false,
    ]);

    putJson("/api/accounting-books/{$ifrs->ulid}", [
        'name' => 'IFRS Updated',
        'standard' => 'US_GAAP',
        'is_active' => false,
    ])->assertOk()
        ->assertJsonPath('data.name', 'IFRS Updated')
        ->assertJsonPath('data.standard', 'US_GAAP')
        ->assertJsonPath('data.is_active', false);

    putJson("/api/accounting-books/{$ifrs->ulid}", [
        'base_book_code' => 'LEAD1',
    ])->assertOk()
        ->assertJsonPath('data.base_book_code', 'LEAD1');

    putJson("/api/accounting-books/{$ifrs->ulid}", [
        'base_book_code' => 'EXT2',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'accounting_book.invalid_extension_base');

    putJson("/api/accounting-books/{$ifrs->ulid}", [
        'base_book_code' => 'OLD_LEAD',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'accounting_book.invalid_extension_base');

    putJson("/api/accounting-books/{$statutory->ulid}", [
        'name' => 'Changed Statutory',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'accounting_book.statutory_protected');

    putJson("/api/accounting-books/{$ifrs->ulid}", [
        'code' => 'statutory',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'accounting_book.statutory_protected');

    putJson("/api/accounting-books/{$ifrs->ulid}", [
        'code' => 'ifrs_renamed',
    ])->assertOk()
        ->assertJsonPath('data.code', 'IFRS_RENAMED');
});

test('DELETE /api/accounting-books rejects protected and used books and deletes unused books', function () {
    AccountingBook::ensureStatutory($this->company->id);
    $statutory = AccountingBook::query()
        ->where('company_id', $this->company->id)
        ->where('code', 'STATUTORY')
        ->firstOrFail();
    $used = abcBook($this->company, 'IFRS', [
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => 'STATUTORY',
    ]);
    $unused = abcBook($this->company, 'TAX', ['standard' => 'TAX']);

    JournalEntry::factory()->create([
        'company_id' => $this->company->id,
        'book_code' => 'IFRS',
        'status' => 'posted',
        'entry_date' => '2026-01-15',
    ]);

    deleteJson("/api/accounting-books/{$statutory->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'accounting_book.statutory_protected');

    deleteJson("/api/accounting-books/{$used->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'accounting_book.has_journal_entries')
        ->assertJsonPath('message', 'Cannot delete an accounting book that still has journal entries.');

    deleteJson("/api/accounting-books/{$unused->ulid}")->assertNoContent();

    expect(AccountingBook::query()->whereKey($unused->id)->exists())->toBeFalse();
});

test('cross-company book access is forbidden and index is company scoped', function () {
    $otherCompany = Company::factory()->create(['is_default' => false, 'is_active' => true]);
    $foreign = abcBook($otherCompany, 'FOR1', [
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => 'STATUTORY',
    ]);

    getJson("/api/accounting-books/{$foreign->ulid}")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    putJson("/api/accounting-books/{$foreign->ulid}", ['name' => 'Hacked'])
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    deleteJson("/api/accounting-books/{$foreign->ulid}")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $codes = collect(getJson('/api/accounting-books')->assertOk()->json('data'))
        ->pluck('code')
        ->all();

    expect($codes)->not->toContain('FOR1');
});

test('GET /api/accounting-books/bridge-report compares STATUTORY against IFRS and TAX with exact BCMath deltas', function () {
    AccountingBook::ensureStatutory($this->company->id);
    abcBook($this->company, 'IFRS', [
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => 'STATUTORY',
    ]);
    abcBook($this->company, 'TAX', [
        'standard' => 'TAX',
        'ledger_mode' => AccountingBook::MODE_STANDALONE,
    ]);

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
        '12500' => ['Right-of-Use Asset', 'asset', 'debit'],
        '22500' => ['Lease Liability', 'liability', 'credit'],
        '41000' => ['Sales Revenue', 'revenue', 'credit'],
        '51000' => ['Lease Depreciation Expense', 'expense', 'debit'],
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

    abcPostJournal('2026-03-10', [
        [$accounts['11110'], 1000, 0],
        [$accounts['41000'], 0, 1000],
    ], 'STATUTORY');
    abcPostJournal('2026-03-11', [
        [$accounts['12500'], 400, 0],
        [$accounts['11110'], 0, 400],
    ], 'STATUTORY');
    abcPostJournal('2026-03-12', [
        [$accounts['11110'], 300, 0],
        [$accounts['22500'], 0, 300],
    ], 'STATUTORY');
    abcPostJournal('2026-03-13', [
        [$accounts['51000'], 150, 0],
        [$accounts['11110'], 0, 150],
    ], 'STATUTORY');
    abcPostJournal('2026-03-14', [
        [$accounts['12500'], 200, 0],
        [$accounts['22500'], 0, 200],
    ], 'IFRS');
    abcPostJournal('2026-03-15', [
        [$accounts['51000'], 60, 0],
        [$accounts['11110'], 0, 60],
    ], 'IFRS');

    $ifrsResponse = getJson('/api/accounting-books/bridge-report?' . http_build_query([
        'fiscal_year_id' => $fiscalYear->id,
        'base_book_code' => 'STATUTORY',
        'target_book_code' => 'IFRS',
    ]))->assertOk();

    $ifrsRows = collect($ifrsResponse->json('data'))->keyBy('code');

    expect($ifrsRows)->toHaveCount(5)
        ->and($ifrsRows['11110']['account_id'])->toBe($accounts['11110']->id)
        ->and($ifrsRows['11110']['normal_balance'])->toBe('debit')
        ->and($ifrsRows['11110']['base_balance'])->toBe('750.00')
        ->and($ifrsRows['11110']['target_balance'])->toBe('690.00')
        ->and($ifrsRows['11110']['delta'])->toBe('-60.00')
        ->and($ifrsRows['12500']['base_balance'])->toBe('400.00')
        ->and($ifrsRows['12500']['target_balance'])->toBe('600.00')
        ->and($ifrsRows['12500']['delta'])->toBe('200.00')
        ->and($ifrsRows['22500']['normal_balance'])->toBe('credit')
        ->and($ifrsRows['22500']['base_balance'])->toBe('300.00')
        ->and($ifrsRows['22500']['target_balance'])->toBe('500.00')
        ->and($ifrsRows['22500']['delta'])->toBe('200.00')
        ->and($ifrsRows['41000']['base_balance'])->toBe('1000.00')
        ->and($ifrsRows['41000']['target_balance'])->toBe('1000.00')
        ->and($ifrsRows['41000']['delta'])->toBe('0.00')
        ->and($ifrsRows['51000']['base_balance'])->toBe('150.00')
        ->and($ifrsRows['51000']['target_balance'])->toBe('210.00')
        ->and($ifrsRows['51000']['delta'])->toBe('60.00');

    $ifrsResponse
        ->assertJsonPath('summary.total_base_debit', '1300.00')
        ->assertJsonPath('summary.total_target_debit', '1500.00')
        ->assertJsonPath('summary.total_abs_delta', '520.00')
        ->assertJsonPath('summary.differing_accounts_count', 4)
        ->assertJsonPath('meta.base_book_code', 'STATUTORY')
        ->assertJsonPath('meta.target_book_code', 'IFRS')
        ->assertJsonPath('meta.base_book_codes', ['STATUTORY'])
        ->assertJsonPath('meta.target_book_codes', ['STATUTORY', 'IFRS']);

    $asOfResponse = getJson('/api/accounting-books/bridge-report?' . http_build_query([
        'fiscal_year_id' => $fiscalYear->id,
        'base_book_code' => 'STATUTORY',
        'target_book_code' => 'IFRS',
        'as_of_date' => '2026-03-11',
    ]))->assertOk();

    $asOfRows = collect($asOfResponse->json('data'))->keyBy('code');
    expect($asOfRows['11110']['base_balance'])->toBe('600.00')
        ->and($asOfRows['11110']['target_balance'])->toBe('600.00')
        ->and($asOfResponse->json('summary.differing_accounts_count'))->toBe(0)
        ->and($asOfResponse->json('summary.total_abs_delta'))->toBe('0.00');

    abcPostJournal('2026-03-16', [
        [$accounts['11110'], 90, 0],
        [$accounts['41000'], 0, 90],
    ], 'TAX');

    $taxResponse = getJson('/api/accounting-books/bridge-report?' . http_build_query([
        'fiscal_year_id' => $fiscalYear->id,
        'base_book_code' => 'STATUTORY',
        'target_book_code' => 'TAX',
    ]))->assertOk();

    $taxRows = collect($taxResponse->json('data'))->keyBy('code');

    expect($taxRows)->toHaveCount(5)
        ->and($taxRows['11110']['base_balance'])->toBe('750.00')
        ->and($taxRows['11110']['target_balance'])->toBe('90.00')
        ->and($taxRows['11110']['delta'])->toBe('-660.00')
        ->and($taxRows['12500']['target_balance'])->toBe('0.00')
        ->and($taxRows['12500']['delta'])->toBe('-400.00')
        ->and($taxRows['22500']['target_balance'])->toBe('0.00')
        ->and($taxRows['22500']['delta'])->toBe('-300.00')
        ->and($taxRows['41000']['base_balance'])->toBe('1000.00')
        ->and($taxRows['41000']['target_balance'])->toBe('90.00')
        ->and($taxRows['41000']['delta'])->toBe('-910.00')
        ->and($taxRows['51000']['target_balance'])->toBe('0.00')
        ->and($taxRows['51000']['delta'])->toBe('-150.00');

    $taxResponse
        ->assertJsonPath('summary.total_base_debit', '1300.00')
        ->assertJsonPath('summary.total_target_debit', '90.00')
        ->assertJsonPath('summary.total_abs_delta', '2420.00')
        ->assertJsonPath('summary.differing_accounts_count', 5)
        ->assertJsonPath('meta.target_book_codes', ['TAX']);

    getJson('/api/accounting-books/bridge-report?' . http_build_query([
        'fiscal_year_id' => $fiscalYear->id,
        'base_book_code' => 'STATUTORY',
        'target_book_code' => 'IFRS',
        'start_date' => '2026-03-20',
        'end_date' => '2026-03-01',
    ]))->assertStatus(422)
        ->assertJsonValidationErrors('end_date');
});
