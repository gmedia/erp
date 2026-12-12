<?php

use App\Actions\BankReconciliations\AutoMatchBankReconciliationAction;
use App\Actions\BankReconciliations\AutoMatchBankStatementLinesAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationRule;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('banking');

beforeEach(function () {
    $this->company = Company::factory()->create(['is_default' => true]);
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->user = createTestUserWithPermissions([
        'bank_reconciliation',
        'bank_reconciliation.edit',
        'view_all_branches',
    ]);

    Employment::factory()->create([
        'employee_id' => $this->user->employee->id,
        'company_id' => $this->company->id,
        'branch_id' => $this->branch->id,
        'is_current' => true,
    ]);

    Sanctum::actingAs($this->user, ['*']);

    $this->account = Account::factory()->create();
    $this->fiscalYear = FiscalYear::factory()->create([
        'status' => 'open',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
    ]);
    $this->reconciliation = BankReconciliation::factory()->create([
        'account_id' => $this->account->id,
        'branch_id' => $this->branch->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-01-31',
        'reconciliation_date' => '2026-01-31',
        'status' => 'in_progress',
        'created_by' => $this->user->id,
    ]);
    $this->import = BankStatementImport::query()->create([
        'company_id' => $this->company->id,
        'bank_reconciliation_id' => $this->reconciliation->id,
        'bank_account_id' => $this->account->id,
        'driver' => BankStatementImport::DRIVER_STANDARD_CSV,
        'file_path' => 'banking/statements/test.csv',
        'original_filename' => 'statement.csv',
        'imported_by_user_id' => $this->user->id,
    ]);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function basRule(int $companyId, array $overrides = []): BankReconciliationRule
{
    return BankReconciliationRule::factory()->create([
        'company_id' => $companyId,
        'amount_tolerance' => '0.00',
        'date_tolerance_days' => 3,
        'auto_confirm_exact' => false,
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function basStatementLine(BankStatementImport $import, array $overrides = []): BankStatementLine
{
    $credit = (string) ($overrides['credit_amount'] ?? '0.00');
    $debit = (string) ($overrides['debit_amount'] ?? '0.00');

    return BankStatementLine::query()->create([
        'company_id' => $import->company_id,
        'bank_reconciliation_id' => $import->bank_reconciliation_id,
        'bank_statement_import_id' => $import->id,
        'bank_account_id' => $import->bank_account_id,
        'transaction_date' => '2026-01-15',
        'value_date' => null,
        'reference_number' => null,
        'description' => 'Statement line',
        'debit_amount' => $debit,
        'credit_amount' => $credit,
        'net_amount' => bcsub($credit, $debit, 2),
        'running_balance' => null,
        'line_hash' => hash('sha256', uniqid('stmt-', true)),
        'match_status' => BankStatementLine::MATCH_STATUS_UNMATCHED,
        'matched_journal_entry_line_id' => null,
        ...$overrides,
    ]);
}

/**
 * @param  array{entry?: array<string, mixed>, line?: array<string, mixed>}  $overrides
 */
function basJournalLine(BankReconciliation $reconciliation, int $companyId, array $overrides = []): JournalEntryLine
{
    $entry = JournalEntry::factory()->create([
        'company_id' => $companyId,
        'fiscal_year_id' => $reconciliation->fiscal_year_id,
        'status' => 'posted',
        'entry_date' => '2026-01-15',
        'reference' => 'JE-REF',
        'description' => 'Journal entry',
        ...($overrides['entry'] ?? []),
    ]);

    return JournalEntryLine::factory()->create([
        'journal_entry_id' => $entry->id,
        'account_id' => $reconciliation->account_id,
        'debit' => '0.00',
        'credit' => '0.00',
        ...($overrides['line'] ?? []),
    ]);
}

test('auto-match uses BCMath amount and date tolerance and proposes by default', function () {
    basRule($this->company->id, ['amount_tolerance' => '0.05', 'date_tolerance_days' => 2]);

    $matching = basStatementLine($this->import, [
        'credit_amount' => '100.00',
        'transaction_date' => '2026-01-15',
    ]);
    basJournalLine($this->reconciliation, $this->company->id, [
        'entry' => ['entry_date' => '2026-01-16'],
        'line' => ['debit' => '100.05'],
    ]);

    $outsideAmount = basStatementLine($this->import, [
        'credit_amount' => '50.00',
        'transaction_date' => '2026-01-15',
    ]);
    basJournalLine($this->reconciliation, $this->company->id, [
        'entry' => ['entry_date' => '2026-01-16'],
        'line' => ['debit' => '50.06'],
    ]);

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/auto-match")
        ->assertOk()
        ->assertJsonPath('proposed', 1)
        ->assertJsonPath('matched', 0)
        ->assertJsonPath('unmatched', 1)
        ->assertJsonPath('used_fallback', false);

    expect($matching->refresh()->match_status)->toBe(BankStatementLine::MATCH_STATUS_PROPOSED)
        ->and($outsideAmount->refresh()->match_status)->toBe(BankStatementLine::MATCH_STATUS_UNMATCHED);
});

test('auto_confirm_exact only confirms when the rule tolerance is zero', function () {
    basRule($this->company->id, [
        'auto_confirm_exact' => true,
        'amount_tolerance' => '0.00',
    ]);
    basRule($this->company->id, [
        'name' => 'Tolerance rule',
        'priority' => 200,
        'auto_confirm_exact' => true,
        'amount_tolerance' => '0.01',
    ]);

    $exact = basStatementLine($this->import, ['credit_amount' => '100.00']);
    basJournalLine($this->reconciliation, $this->company->id, [
        'line' => ['debit' => '100.00'],
    ]);

    $tolerance = basStatementLine($this->import, ['credit_amount' => '200.00']);
    basJournalLine($this->reconciliation, $this->company->id, [
        'line' => ['debit' => '200.01'],
    ]);

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/auto-match")
        ->assertOk()
        ->assertJsonPath('matched', 1)
        ->assertJsonPath('proposed', 1);

    expect($exact->refresh()->match_status)->toBe(BankStatementLine::MATCH_STATUS_MATCHED)
        ->and($tolerance->refresh()->match_status)->toBe(BankStatementLine::MATCH_STATUS_PROPOSED);
});

test('greedy matching enforces one-to-one exclusivity per journal line', function () {
    basRule($this->company->id);

    $first = basStatementLine($this->import, ['credit_amount' => '100.00', 'transaction_date' => '2026-01-15']);
    $second = basStatementLine($this->import, ['credit_amount' => '100.00', 'transaction_date' => '2026-01-16']);

    $journalLine = basJournalLine($this->reconciliation, $this->company->id, [
        'line' => ['debit' => '100.00'],
    ]);

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/auto-match")
        ->assertOk()
        ->assertJsonPath('proposed', 1)
        ->assertJsonPath('unmatched', 1);

    $statuses = [$first->refresh()->match_status, $second->refresh()->match_status];

    expect($statuses)->toContain(BankStatementLine::MATCH_STATUS_PROPOSED)
        ->and($statuses)->toContain(BankStatementLine::MATCH_STATUS_UNMATCHED)
        ->and(BankStatementLine::query()
            ->where('matched_journal_entry_line_id', $journalLine->id)
            ->count())->toBe(1);
});

test('reference pattern and description keyword are literal case-insensitive matches', function () {
    basRule($this->company->id, [
        'reference_pattern' => 'inv-2026',
        'description_keyword' => 'setoran',
    ]);
    basRule($this->company->id, [
        'name' => 'Literal parentheses',
        'priority' => 200,
        'reference_pattern' => 'INV(2026)+',
    ]);

    $matching = basStatementLine($this->import, [
        'credit_amount' => '100.00',
        'reference_number' => 'INV-2026-001',
        'description' => 'Setoran klien',
    ]);
    basJournalLine($this->reconciliation, $this->company->id, ['line' => ['debit' => '100.00']]);

    $nonMatching = basStatementLine($this->import, [
        'credit_amount' => '200.00',
        'reference_number' => 'INVX2026-001',
        'description' => 'Setoran klien',
    ]);
    basJournalLine($this->reconciliation, $this->company->id, ['line' => ['debit' => '200.00']]);

    $literal = basStatementLine($this->import, [
        'credit_amount' => '300.00',
        'reference_number' => 'INV(2026)+A',
        'description' => 'Setoran klien',
    ]);
    basJournalLine($this->reconciliation, $this->company->id, ['line' => ['debit' => '300.00']]);

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/auto-match")
        ->assertOk()
        ->assertJsonPath('proposed', 2)
        ->assertJsonPath('unmatched', 1);

    expect($matching->refresh()->match_status)->toBe(BankStatementLine::MATCH_STATUS_PROPOSED)
        ->and($literal->refresh()->match_status)->toBe(BankStatementLine::MATCH_STATUS_PROPOSED)
        ->and($nonMatching->refresh()->match_status)->toBe(BankStatementLine::MATCH_STATUS_UNMATCHED);
});

test('rule priority breaks ties before a lower-priority auto-confirm rule', function () {
    basRule($this->company->id, [
        'name' => 'High priority review',
        'priority' => 10,
        'auto_confirm_exact' => false,
    ]);
    basRule($this->company->id, [
        'name' => 'Low priority confirm',
        'priority' => 100,
        'auto_confirm_exact' => true,
    ]);

    $line = basStatementLine($this->import, ['credit_amount' => '100.00']);
    basJournalLine($this->reconciliation, $this->company->id, ['line' => ['debit' => '100.00']]);

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/auto-match")
        ->assertOk()
        ->assertJsonPath('matched', 0)
        ->assertJsonPath('proposed', 1);

    expect($line->refresh()->match_status)->toBe(BankStatementLine::MATCH_STATUS_PROPOSED);
});

test('inactive and other-account rules are skipped and fallback stays review-only', function () {
    $otherAccount = Account::factory()->create();

    basRule($this->company->id, [
        'name' => 'Inactive confirm',
        'is_active' => false,
        'auto_confirm_exact' => true,
    ]);
    basRule($this->company->id, [
        'name' => 'Other account confirm',
        'bank_account_id' => $otherAccount->id,
        'auto_confirm_exact' => true,
    ]);

    $line = basStatementLine($this->import, ['credit_amount' => '100.00']);
    basJournalLine($this->reconciliation, $this->company->id, ['line' => ['debit' => '100.00']]);

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/auto-match")
        ->assertOk()
        ->assertJsonPath('matched', 0)
        ->assertJsonPath('proposed', 1)
        ->assertJsonPath('used_fallback', true);

    expect($line->refresh()->match_status)->toBe(BankStatementLine::MATCH_STATUS_PROPOSED);
});

test('finance staff can confirm, override, and unmatch statement lines', function () {
    basRule($this->company->id);

    $line = basStatementLine($this->import, ['credit_amount' => '100.00']);
    $firstJournalLine = basJournalLine($this->reconciliation, $this->company->id, [
        'line' => ['debit' => '100.00'],
    ]);
    $secondJournalLine = basJournalLine($this->reconciliation, $this->company->id, [
        'line' => ['debit' => '100.00'],
    ]);

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/auto-match")->assertOk();

    $line->refresh();
    expect($line->match_status)->toBe(BankStatementLine::MATCH_STATUS_PROPOSED);

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-lines/{$line->ulid}/confirm-match")
        ->assertOk()
        ->assertJsonPath('data.match_status', BankStatementLine::MATCH_STATUS_MATCHED);

    expect($line->refresh()->match_status)->toBe(BankStatementLine::MATCH_STATUS_MATCHED);

    $override = $line->matched_journal_entry_line_id === $firstJournalLine->id
        ? $secondJournalLine
        : $firstJournalLine;

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-lines/{$line->ulid}/confirm-match",
        ['journal_entry_line_id' => $override->id],
    )
        ->assertOk()
        ->assertJsonPath('data.matched_journal_entry_line_id', $override->id);

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-lines/{$line->ulid}/unmatch")
        ->assertOk()
        ->assertJsonPath('data.match_status', BankStatementLine::MATCH_STATUS_UNMATCHED)
        ->assertJsonPath('data.matched_journal_entry_line_id', null);

    expect($line->refresh()->matched_journal_entry_line_id)->toBeNull();
});

test('confirm-match rejects a journal line already used by another statement line', function () {
    basRule($this->company->id);

    $journalLine = basJournalLine($this->reconciliation, $this->company->id, [
        'line' => ['debit' => '100.00'],
    ]);

    $first = basStatementLine($this->import, ['credit_amount' => '100.00']);
    $second = basStatementLine($this->import, ['credit_amount' => '100.00']);

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-lines/{$first->ulid}/confirm-match",
        ['journal_entry_line_id' => $journalLine->id],
    )->assertOk();

    postJson(
        "/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-lines/{$second->ulid}/confirm-match",
        ['journal_entry_line_id' => $journalLine->id],
    )
        ->assertUnprocessable()
        ->assertJsonValidationErrors('journal_entry_line_id');
});

test('auto-match rejects closed reconciliations and cross-company statement lines', function () {
    $line = basStatementLine($this->import, ['credit_amount' => '100.00']);
    $this->reconciliation->update(['status' => 'completed']);

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/auto-match")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-lines/{$line->ulid}/confirm-match")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-lines/{$line->ulid}/unmatch")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    $foreignCompany = Company::factory()->create();
    $foreignReconciliation = BankReconciliation::factory()->create([
        'account_id' => $this->account->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'status' => 'in_progress',
        'created_by' => $this->user->id,
    ]);
    $foreignLine = basStatementLine($this->import, [
        'company_id' => $foreignCompany->id,
        'bank_reconciliation_id' => $foreignReconciliation->id,
        'credit_amount' => '100.00',
    ]);

    postJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-lines/{$foreignLine->ulid}/unmatch")
        ->assertNotFound();
});

test('auto-match actions reject a completed reconciliation after taking the lock', function () {
    $this->reconciliation->update(['status' => 'completed']);
    $completed = $this->reconciliation->refresh();

    $itemsAction = app(AutoMatchBankReconciliationAction::class);
    $linesAction = app(AutoMatchBankStatementLinesAction::class);

    // Panggil Action langsung untuk membuktikan post-lock finality check, bukan hanya
    // pre-check controller (menutup TOCTOU dengan CompleteBankReconciliationAction).
    try {
        $itemsAction->execute($completed);
        $this->fail('AutoMatchBankReconciliationAction harus menolak rekonsiliasi final.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(422)
            ->and($exception->errorCode)->toBe('bank_reconciliation.already_final');
    }

    try {
        $linesAction->execute($completed);
        $this->fail('AutoMatchBankStatementLinesAction harus menolak rekonsiliasi final.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(422)
            ->and($exception->errorCode)->toBe('bank_reconciliation.already_final');
    }
});
