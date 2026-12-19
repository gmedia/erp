<?php

namespace App\Http\Controllers\AccountingBooks;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AccountingBook;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Support\Accounting\BookQueryScope;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * API buku akuntansi paralel + perbandingan jembatan multi-buku (T9A-PR3, #1693).
 *
 * URL publik memakai ULID (`{accountingBook}`). Semua query dan aksi dibatasi perusahaan
 * aktif (`ResolvesCompanyScope`); record perusahaan lain -> 403 `company.scope_forbidden`.
 * Buku `STATUTORY` dilindungi: tidak dapat diubah maupun dihapus.
 */
class AccountingBookController extends Controller
{
    use ResolvesCompanyScope;

    private const MONEY_SCALE = 2;

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        AccountingBook::ensureStatutory($companyId);

        $books = AccountingBook::query()
            ->where('company_id', $companyId)
            ->orderByRaw('CASE WHEN code = ? THEN 0 ELSE 1 END', [AccountingBook::CODE_STATUTORY])
            ->orderBy('code')
            ->get();

        return response()->json([
            'data' => $books
                ->map(fn (AccountingBook $book): array => $this->bookPayload($book))
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, AccountingBook $accountingBook): JsonResponse
    {
        $this->abortUnlessCompanyInScope($request, (int) $accountingBook->company_id);

        return response()->json(['data' => $this->bookPayload($accountingBook)]);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $this->normalizeCodeInput($request);

        if ($request->input('code') === AccountingBook::CODE_STATUTORY) {
            throw $this->statutoryProtected();
        }

        $validated = $request->validate([
            'code' => [
                'bail',
                'required',
                'string',
                'regex:/^[A-Z0-9_]{2,24}$/',
                Rule::unique('accounting_books', 'code')->where(
                    fn ($query) => $query->where('company_id', $companyId),
                ),
            ],
            'name' => ['bail', 'required', 'string', 'max:120'],
            'standard' => ['sometimes', 'nullable', 'string', Rule::in(AccountingBook::STANDARDS)],
            'ledger_mode' => ['sometimes', 'nullable', 'string', Rule::in(AccountingBook::MODES)],
            'base_book_code' => ['nullable', 'string', 'max:24'],
            'is_active' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $code = (string) $validated['code'];
        $ledgerMode = (string) ($validated['ledger_mode'] ?? AccountingBook::MODE_EXTENSION);
        $baseBookCode = $this->resolveBaseBookCode(
            $companyId,
            $code,
            $ledgerMode,
            $validated['base_book_code'] ?? null,
        );

        $book = AccountingBook::query()->create([
            'company_id' => $companyId,
            'code' => $code,
            'name' => (string) $validated['name'],
            'standard' => (string) ($validated['standard'] ?? 'PSAK'),
            'ledger_mode' => $ledgerMode,
            'base_book_code' => $baseBookCode,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
            'description' => $validated['description'] ?? null,
            'created_by' => Auth::id(),
        ]);

        return response()->json(['data' => $this->bookPayload($book->refresh())], 201);
    }

    public function update(Request $request, AccountingBook $accountingBook): JsonResponse
    {
        $this->abortUnlessCompanyInScope($request, (int) $accountingBook->company_id);

        if ($accountingBook->code === AccountingBook::CODE_STATUTORY) {
            throw $this->statutoryProtected();
        }

        $this->normalizeCodeInput($request);

        if ($request->input('code') === AccountingBook::CODE_STATUTORY) {
            throw $this->statutoryProtected();
        }

        $validated = $request->validate([
            'code' => [
                'sometimes',
                'required',
                'string',
                'regex:/^[A-Z0-9_]{2,24}$/',
                Rule::unique('accounting_books', 'code')
                    ->where(fn ($query) => $query->where('company_id', $accountingBook->company_id))
                    ->ignore($accountingBook->id),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'standard' => ['sometimes', 'nullable', 'string', Rule::in(AccountingBook::STANDARDS)],
            'ledger_mode' => ['sometimes', 'nullable', 'string', Rule::in(AccountingBook::MODES)],
            'base_book_code' => ['nullable', 'string', 'max:24'],
            'is_active' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $code = (string) ($validated['code'] ?? $accountingBook->code);
        $ledgerMode = (string) ($validated['ledger_mode'] ?? $accountingBook->ledger_mode);
        $rawBaseBookCode = array_key_exists('base_book_code', $validated)
            ? $validated['base_book_code']
            : $accountingBook->base_book_code;
        $baseBookCode = $this->resolveBaseBookCode(
            (int) $accountingBook->company_id,
            $code,
            $ledgerMode,
            $rawBaseBookCode,
        );
        $isActive = array_key_exists('is_active', $validated)
            ? (bool) $validated['is_active']
            : (bool) $accountingBook->is_active;

        $this->assertBookConfigImmutable($accountingBook, $code, $ledgerMode, $baseBookCode);
        $this->assertExtensionDeactivationAllowed($accountingBook, $ledgerMode, $isActive);

        $accountingBook->fill([
            'code' => $code,
            'name' => (string) ($validated['name'] ?? $accountingBook->name),
            'standard' => (string) ($validated['standard'] ?? $accountingBook->standard),
            'ledger_mode' => $ledgerMode,
            'base_book_code' => $baseBookCode,
            'is_active' => $isActive,
            'description' => array_key_exists('description', $validated)
                ? $validated['description']
                : $accountingBook->description,
        ])->save();

        return response()->json(['data' => $this->bookPayload($accountingBook->refresh())]);
    }

    public function destroy(Request $request, AccountingBook $accountingBook): JsonResponse
    {
        $this->abortUnlessCompanyInScope($request, (int) $accountingBook->company_id);

        if ($accountingBook->code === AccountingBook::CODE_STATUTORY) {
            throw $this->statutoryProtected();
        }

        $hasEntries = JournalEntry::query()
            ->where('company_id', $accountingBook->company_id)
            ->where('book_code', $accountingBook->code)
            ->exists();

        if ($hasEntries) {
            throw ApiErrorException::translated(
                422,
                'accounting_book.has_journal_entries',
                'accounting_book.has_journal_entries',
            );
        }

        return $this->destroyModel($accountingBook);
    }

    public function bridgeReport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fiscal_year_id' => ['bail', 'required', 'integer', 'exists:fiscal_years,id'],
            'base_book_code' => ['nullable', 'string', 'max:24'],
            'target_book_code' => ['bail', 'required', 'string', 'max:24'],
            'as_of_date' => ['nullable', 'date_format:Y-m-d'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer', 'min:1', 'exists:branches,id'],
        ]);

        $companyId = $this->activeCompanyId($request);
        $fiscalYear = FiscalYear::query()->findOrFail((int) $validated['fiscal_year_id']);
        $baseBookCode = BookQueryScope::normalizeBookCode($validated['base_book_code'] ?? null);
        $targetBookCode = BookQueryScope::normalizeBookCode($validated['target_book_code']);

        $startDate = $validated['start_date'] ?? $fiscalYear->start_date->toDateString();
        $endDate = $validated['as_of_date']
            ?? $validated['end_date']
            ?? $fiscalYear->end_date->toDateString();

        if ($endDate < $startDate) {
            throw ValidationException::withMessages([
                'end_date' => [__('accounting_book.bridge_end_before_start', ['date' => $startDate])],
            ]);
        }

        $branchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;

        if ($branchId !== null) {
            $this->abortUnlessBranchInActiveCompany($request, $branchId);
        }

        $baseCodes = BookQueryScope::resolveConstituentBooks($companyId, $baseBookCode);
        $targetCodes = BookQueryScope::resolveConstituentBooks($companyId, $targetBookCode);

        $baseSums = $this->postedSumsByAccount(
            $companyId,
            (int) $fiscalYear->id,
            $startDate,
            $endDate,
            $baseCodes,
            $branchId,
        );
        $targetSums = $this->postedSumsByAccount(
            $companyId,
            (int) $fiscalYear->id,
            $startDate,
            $endDate,
            $targetCodes,
            $branchId,
        );

        $accountIds = array_values(array_unique([
            ...array_keys($baseSums),
            ...array_keys($targetSums),
        ]));
        $accounts = Account::query()
            ->whereIn('id', $accountIds)
            ->orderBy('code')
            ->get();

        $rows = [];
        $totalBaseDebit = '0.00';
        $totalTargetDebit = '0.00';
        $totalAbsDelta = '0.00';
        $differingAccountsCount = 0;

        foreach ($accounts as $account) {
            $normalBalance = (string) $account->normal_balance;
            $baseSumsForAccount = $baseSums[$account->id] ?? ['debit' => '0', 'credit' => '0'];
            $targetSumsForAccount = $targetSums[$account->id] ?? ['debit' => '0', 'credit' => '0'];

            $baseBalance = $this->signedBalance(
                $normalBalance,
                (string) $baseSumsForAccount['debit'],
                (string) $baseSumsForAccount['credit'],
            );
            $targetBalance = $this->signedBalance(
                $normalBalance,
                (string) $targetSumsForAccount['debit'],
                (string) $targetSumsForAccount['credit'],
            );
            $delta = $this->normalizeMoney(bcsub($targetBalance, $baseBalance, self::MONEY_SCALE));

            $baseNetDebit = $this->netDebitOf($normalBalance, $baseBalance);
            if (bccomp($baseNetDebit, '0', self::MONEY_SCALE) > 0) {
                $totalBaseDebit = $this->normalizeMoney(
                    bcadd($totalBaseDebit, $baseNetDebit, self::MONEY_SCALE),
                );
            }

            $targetNetDebit = $this->netDebitOf($normalBalance, $targetBalance);
            if (bccomp($targetNetDebit, '0', self::MONEY_SCALE) > 0) {
                $totalTargetDebit = $this->normalizeMoney(
                    bcadd($totalTargetDebit, $targetNetDebit, self::MONEY_SCALE),
                );
            }

            if (bccomp($delta, '0', self::MONEY_SCALE) !== 0) {
                $differingAccountsCount++;
                $totalAbsDelta = $this->normalizeMoney(
                    bcadd($totalAbsDelta, $this->absMoney($delta), self::MONEY_SCALE),
                );
            }

            $rows[] = [
                'account_id' => (int) $account->id,
                'code' => (string) $account->code,
                'name' => (string) $account->name,
                'type' => (string) $account->type,
                'normal_balance' => $normalBalance,
                'base_balance' => $baseBalance,
                'target_balance' => $targetBalance,
                'delta' => $delta,
            ];
        }

        return response()->json([
            'data' => $rows,
            'summary' => [
                'total_base_debit' => $totalBaseDebit,
                'total_target_debit' => $totalTargetDebit,
                'total_abs_delta' => $totalAbsDelta,
                'differing_accounts_count' => $differingAccountsCount,
            ],
            'meta' => [
                'fiscal_year_id' => (int) $fiscalYear->id,
                'base_book_code' => $baseBookCode,
                'target_book_code' => $targetBookCode,
                'base_book_codes' => $baseCodes,
                'target_book_codes' => $targetCodes,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'as_of_date' => $endDate,
                'branch_id' => $branchId,
            ],
        ]);
    }

    private function assertBookConfigImmutable(
        AccountingBook $book,
        string $code,
        string $ledgerMode,
        ?string $baseBookCode,
    ): void {
        $currentBaseBookCode = $book->ledger_mode === AccountingBook::MODE_EXTENSION
            ? ($this->normalizeOptionalCode($book->base_book_code) ?? AccountingBook::CODE_STATUTORY)
            : null;

        $changed = $code !== $book->code
            || $ledgerMode !== $book->ledger_mode
            || $baseBookCode !== $currentBaseBookCode;

        if (! $changed) {
            return;
        }

        $hasEntries = JournalEntry::query()
            ->where('company_id', $book->company_id)
            ->where('book_code', $book->code)
            ->exists();

        $hasClosings = PeriodClosing::query()
            ->where('company_id', $book->company_id)
            ->where('book_code', $book->code)
            ->exists();

        if ($hasEntries || $hasClosings) {
            throw ApiErrorException::translated(
                422,
                'accounting_book.config_locked',
                'accounting_book.config_locked',
            );
        }
    }

    private function assertExtensionDeactivationAllowed(
        AccountingBook $book,
        string $ledgerMode,
        bool $isActive,
    ): void {
        if ($isActive || $ledgerMode !== AccountingBook::MODE_EXTENSION) {
            return;
        }

        $hasClosedClosings = PeriodClosing::query()
            ->where('company_id', $book->company_id)
            ->where('book_code', $book->code)
            ->where('status', 'closed')
            ->exists();

        if ($hasClosedClosings) {
            throw ApiErrorException::translated(
                422,
                'accounting_book.has_closed_periods',
                'accounting_book.has_closed_periods',
            );
        }
    }

    private function normalizeCodeInput(Request $request): void
    {
        $code = $request->input('code');

        if (is_string($code)) {
            $request->merge(['code' => strtoupper(trim($code))]);
        }
    }

    private function resolveBaseBookCode(
        int $companyId,
        string $code,
        string $ledgerMode,
        mixed $rawBaseBookCode,
    ): ?string {
        if ($ledgerMode !== AccountingBook::MODE_EXTENSION) {
            return null;
        }

        $baseBookCode = $this->normalizeOptionalCode($rawBaseBookCode) ?? AccountingBook::CODE_STATUTORY;

        if ($baseBookCode === $code) {
            throw $this->invalidExtensionBase();
        }

        if ($baseBookCode === AccountingBook::CODE_STATUTORY) {
            return $baseBookCode;
        }

        $baseBook = AccountingBook::query()
            ->where('company_id', $companyId)
            ->where('code', $baseBookCode)
            ->first();

        if (! $baseBook instanceof AccountingBook
            || ! $baseBook->is_active
            || $baseBook->ledger_mode !== AccountingBook::MODE_LEADING) {
            throw $this->invalidExtensionBase();
        }

        return $baseBookCode;
    }

    private function normalizeOptionalCode(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = strtoupper(trim($value));

        return $normalized === '' ? null : $normalized;
    }

    /**
     * @param  list<string>  $bookCodes
     * @return array<int, array{debit: string, credit: string}>
     */
    private function postedSumsByAccount(
        int $companyId,
        int $fiscalYearId,
        string $startDate,
        string $endDate,
        array $bookCodes,
        ?int $branchId,
    ): array {
        $rows = DB::table('journal_entry_lines as l')
            ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('j.status', 'posted')
            ->where('j.fiscal_year_id', $fiscalYearId)
            ->whereBetween('j.entry_date', [$startDate, $endDate])
            ->whereIn('j.book_code', $bookCodes)
            ->when($branchId !== null, fn ($query) => $query->where('l.branch_id', $branchId))
            ->tap(fn ($query) => CompanyQueryScope::applyColumn($query, 'j.company_id', $companyId))
            ->groupBy('l.account_id')
            ->select('l.account_id')
            ->selectRaw('COALESCE(SUM(l.debit), 0) as debit_sum')
            ->selectRaw('COALESCE(SUM(l.credit), 0) as credit_sum')
            ->get();

        $sums = [];

        foreach ($rows as $row) {
            $sums[(int) $row->account_id] = [
                'debit' => (string) $row->debit_sum,
                'credit' => (string) $row->credit_sum,
            ];
        }

        return $sums;
    }

    private function signedBalance(string $normalBalance, string $debit, string $credit): string
    {
        $netDebit = $this->normalizeMoney(
            bcsub($this->normalizeMoney($debit), $this->normalizeMoney($credit), self::MONEY_SCALE),
        );

        if ($normalBalance === 'credit') {
            return $this->normalizeMoney(bcsub('0', $netDebit, self::MONEY_SCALE));
        }

        return $netDebit;
    }

    private function netDebitOf(string $normalBalance, string $balance): string
    {
        return $normalBalance === 'credit'
            ? $this->normalizeMoney(bcsub('0', $balance, self::MONEY_SCALE))
            : $balance;
    }

    private function absMoney(string $value): string
    {
        return bccomp($value, '0', self::MONEY_SCALE) < 0
            ? $this->normalizeMoney(bcsub('0', $value, self::MONEY_SCALE))
            : $value;
    }

    private function normalizeMoney(string $value): string
    {
        $formatted = bcadd($value, '0', self::MONEY_SCALE);

        return $formatted === '-0.00' ? '0.00' : $formatted;
    }

    /**
     * @return array<string, mixed>
     */
    private function bookPayload(AccountingBook $book): array
    {
        return [
            'id' => $book->id,
            'ulid' => $book->ulid,
            'company_id' => $book->company_id,
            'code' => $book->code,
            'name' => $book->name,
            'standard' => $book->standard,
            'ledger_mode' => $book->ledger_mode,
            'base_book_code' => $book->base_book_code,
            'is_active' => (bool) $book->is_active,
            'description' => $book->description,
            'created_by' => $book->created_by,
            'created_at' => $book->created_at?->toIso8601String(),
            'updated_at' => $book->updated_at?->toIso8601String(),
        ];
    }

    private function statutoryProtected(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'accounting_book.statutory_protected',
            'accounting_book.statutory_protected',
        );
    }

    private function invalidExtensionBase(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'accounting_book.invalid_extension_base',
            'accounting_book.invalid_extension_base',
        );
    }
}
