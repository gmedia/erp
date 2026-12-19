<?php

namespace App\Services;

use App\Models\Account;
use App\Models\CoaVersion;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class InterBranchClearingService
{
    public const CLEARING_CODE = '1999-IBC';

    public const CLEARING_MEMO = 'Inter-branch clearing (auto)';

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public function inject(array $lines, ?int $clearingAccountId): array
    {
        if ($clearingAccountId !== null) {
            $lines = array_values(array_filter(
                $lines,
                fn (array $line): bool => ($line['account_id'] ?? null) !== $clearingAccountId,
            ));
        }

        $netByBranch = [];
        $hasNullBranch = false;
        foreach ($lines as $line) {
            $branchId = $line['branch_id'] ?? null;
            $key = $branchId === null ? '__null__' : (string) $branchId;
            if ($branchId === null) {
                $hasNullBranch = true;
            }
            $netByBranch[$key] = ($netByBranch[$key] ?? 0)
                + $this->toCents($line['debit'] ?? 0)
                - $this->toCents($line['credit'] ?? 0);
        }

        if (count($netByBranch) <= 1) {
            return $lines;
        }

        $branchIds = array_keys($netByBranch);
        sort($branchIds, SORT_NUMERIC);

        $needsInjection = false;
        foreach ($netByBranch as $net) {
            if ($net !== 0) {
                $needsInjection = true;
                break;
            }
        }

        if (! $needsInjection) {
            return $lines;
        }

        // Kliring per cabang hanya boleh disisipkan bila total lintas cabang nol;
        // tanpa ini baris 1999-IBC bisa memiliki saldo bersih tidak nol (unmatched).
        if (array_sum($netByBranch) !== 0) {
            throw ValidationException::withMessages([
                'lines' => __('journal_entry.lines_not_balanced'),
            ]);
        }

        if ($hasNullBranch) {
            throw new RuntimeException(
                'Cannot inject inter-branch clearing: a journal line has an unresolved branch '
                . 'while the entry spans multiple branches.',
            );
        }

        if ($clearingAccountId === null) {
            throw new RuntimeException(
                'Cannot inject inter-branch clearing: clearing account (' . self::CLEARING_CODE . ') '
                . 'is not configured for this fiscal year.',
            );
        }

        $injected = [];
        foreach ($branchIds as $branchId) {
            $net = $netByBranch[$branchId];
            if ($net === 0) {
                continue;
            }

            $injected[] = [
                'account_id' => $clearingAccountId,
                'branch_id' => $branchId,
                'debit' => $net < 0 ? $this->fromCents(-$net) : '0.00',
                'credit' => $net > 0 ? $this->fromCents($net) : '0.00',
                'memo' => self::CLEARING_MEMO,
            ];
        }

        return array_merge($lines, $injected);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    public function assertBalancedPerBranch(array $lines): void
    {
        $netByBranch = [];
        foreach ($lines as $line) {
            $branchId = $line['branch_id'] ?? null;
            $key = $branchId === null ? '__null__' : (string) $branchId;
            $netByBranch[$key] = ($netByBranch[$key] ?? 0)
                + $this->toCents($line['debit'] ?? 0)
                - $this->toCents($line['credit'] ?? 0);
        }

        foreach ($netByBranch as $key => $net) {
            if ($net !== 0) {
                throw new RuntimeException(
                    "Per-branch balance guard failed for branch [{$key}]: net {$net} cents.",
                );
            }
        }
    }

    public function resolveAccountIdForFiscalYear(int $fiscalYearId): ?int
    {
        $coaVersion = CoaVersion::query()
            ->where('fiscal_year_id', $fiscalYearId)
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'archived' THEN 1 WHEN 'draft' THEN 2 ELSE 3 END")
            ->orderByDesc('id')
            ->first();

        if (! $coaVersion) {
            return null;
        }

        $id = Account::query()
            ->where('coa_version_id', $coaVersion->id)
            ->where('code', self::CLEARING_CODE)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Normalisasi debit/credit semua baris jurnal ke string desimal skala 2.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public function normalizeLines(array $lines): array
    {
        return array_map(function (array $line): array {
            $line['debit'] = $this->normalizeAmount($line['debit'] ?? 0);
            $line['credit'] = $this->normalizeAmount($line['credit'] ?? 0);

            return $line;
        }, $lines);
    }

    /**
     * Pastikan total debit dan kredit seluruh baris sama pada skala 2.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public function assertLinesBalanced(array $lines, string $message): void
    {
        $totalDebit = '0.00';
        $totalCredit = '0.00';
        foreach ($lines as $line) {
            $totalDebit = bcadd($totalDebit, $line['debit'], 2);
            $totalCredit = bcadd($totalCredit, $line['credit'], 2);
        }

        if (bccomp($totalDebit, $totalCredit, 2) !== 0) {
            throw ValidationException::withMessages([
                'lines' => $message,
            ]);
        }
    }

    /**
     * Lengkapi branch dari header, sisipkan kliring antar cabang, lalu validasi keseimbangan
     * per cabang sebelum baris jurnal disimpan.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public function resolveLinesForPersistence(
        array $lines,
        int|string|null $headerBranchId,
        int $fiscalYearId,
    ): array {
        $resolvedLines = array_map(
            fn (array $line): array => [
                'account_id' => $line['account_id'],
                'branch_id' => $line['branch_id'] ?? $headerBranchId,
                'department_id' => $line['department_id'] ?? null,
                'project_id' => $line['project_id'] ?? null,
                'project_task_id' => $line['project_task_id'] ?? null,
                'debit' => $line['debit'],
                'credit' => $line['credit'],
                'memo' => $line['memo'] ?? null,
            ],
            $lines,
        );

        $clearingAccountId = $this->resolveAccountIdForFiscalYear($fiscalYearId);
        $resolvedLines = $this->inject($resolvedLines, $clearingAccountId);
        $this->assertBalancedPerBranch($resolvedLines);

        return $resolvedLines;
    }

    /**
     * Normalisasi nominal baris jurnal ke string desimal skala 2 yang aman untuk BCMath.
     * Notasi ilmiah/float dibulatkan ke 2 desimal; input non-numerik atau negatif ditolak 422.
     */
    public function normalizeAmount(mixed $value): string
    {
        $decimal = $this->decimalString($value);

        if ($decimal !== null) {
            return bcadd($decimal, '0', 2);
        }

        if (! is_scalar($value) || is_bool($value) || ! is_numeric($value)) {
            throw ValidationException::withMessages([
                'lines' => __('journal_entry.line_amount_required'),
            ]);
        }

        $float = (float) (is_string($value) ? trim($value) : (string) $value);

        if (! is_finite($float) || $float < 0 || $float >= 1.0E+15) {
            throw ValidationException::withMessages([
                'lines' => __('journal_entry.line_amount_required'),
            ]);
        }

        return number_format($float, 2, '.', '');
    }

    private function decimalString(mixed $value): ?string
    {
        if (! is_scalar($value) || is_bool($value) || ! is_numeric($value)) {
            return null;
        }

        $string = is_string($value) ? trim($value) : (string) $value;

        return preg_match('/\A\d{1,15}(\.\d{1,2})?\z/', $string) === 1 ? $string : null;
    }

    private function toCents(mixed $value): int
    {
        $decimal = $this->decimalString($value);

        if ($decimal === null) {
            throw ValidationException::withMessages([
                'lines' => __('journal_entry.line_amount_required'),
            ]);
        }

        return (int) bcmul($decimal, '100', 0);
    }

    private function fromCents(int $cents): string
    {
        return bcdiv((string) $cents, '100', 2);
    }
}
