<?php

namespace App\Support\Accounting;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\AccountingBook;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use InvalidArgumentException;

/**
 * Scoping query lintas buku akuntansi (T9A-PR1, #1673).
 *
 * Buku `STATUTORY` selalu menjadi fast-path tanpa query database. Buku `extension`
 * membaca jurnal buku dasarnya (default `STATUTORY`) lalu lapisan buku itu sendiri;
 * buku `standalone` hanya membaca lapisannya sendiri. Kode yang belum terdaftar
 * fail-closed ke kode itu saja agar tidak bocor ke `STATUTORY`.
 */
final class BookQueryScope
{
    public static function normalizeBookCode(?string $bookCode): string
    {
        $normalized = strtoupper(trim((string) $bookCode));

        return $normalized === '' ? AccountingBook::CODE_STATUTORY : $normalized;
    }

    /**
     * @return list<string>
     */
    public static function resolveConstituentBooks(
        ?int $companyId,
        ?string $bookCode = AccountingBook::CODE_STATUTORY,
    ): array {
        $normalized = self::normalizeBookCode($bookCode);

        if ($normalized === AccountingBook::CODE_STATUTORY) {
            return [AccountingBook::CODE_STATUTORY];
        }

        $effectiveCompanyId = $companyId ?? app(CompanyScopeResolver::class)->defaultCompanyId();

        $query = AccountingBook::query()->where('code', $normalized);
        CompanyQueryScope::apply($query, $effectiveCompanyId);
        $book = $query->first();

        if (! $book instanceof AccountingBook) {
            return [$normalized];
        }

        if ($book->ledger_mode === AccountingBook::MODE_EXTENSION) {
            $rawBaseCode = trim((string) ($book->base_book_code ?? ''));
            $baseCode = $rawBaseCode === ''
                ? AccountingBook::CODE_STATUTORY
                : self::normalizeBookCode($rawBaseCode);

            self::assertValidExtensionConfig(
                (int) $book->company_id,
                $book->code,
                $book->ledger_mode,
                $baseCode,
            );

            return [$baseCode, $book->code];
        }

        return [$book->code];
    }

    public static function apply(
        EloquentBuilder|QueryBuilder $query,
        string $column = 'journal_entries.book_code',
        ?int $companyId = null,
        ?string $bookCode = AccountingBook::CODE_STATUTORY,
    ): void {
        $codes = self::resolveConstituentBooks($companyId, $bookCode);

        if (count($codes) === 1) {
            $query->where($column, $codes[0]);

            return;
        }

        $query->whereIn($column, $codes);
    }

    public static function applyLayerOnly(
        EloquentBuilder|QueryBuilder $query,
        string $column = 'journal_entries.book_code',
        ?string $bookCode = AccountingBook::CODE_STATUTORY,
    ): void {
        $query->where($column, self::normalizeBookCode($bookCode));
    }

    public static function assertValidExtensionConfig(
        int $companyId,
        string $code,
        string $ledgerMode,
        ?string $baseBookCode,
    ): void {
        $normalizedCode = self::normalizeBookCode($code);
        $normalizedMode = strtolower(trim($ledgerMode));

        if ($normalizedCode === AccountingBook::CODE_STATUTORY && $normalizedMode !== AccountingBook::MODE_LEADING) {
            throw new InvalidArgumentException('The STATUTORY accounting book must use the leading ledger mode.');
        }

        if ($normalizedMode !== AccountingBook::MODE_EXTENSION) {
            return;
        }

        $normalizedBase = $baseBookCode === null ? '' : strtoupper(trim($baseBookCode));

        if ($normalizedBase === '') {
            throw new InvalidArgumentException('An extension accounting book requires a base book code.');
        }

        if ($normalizedBase === $normalizedCode) {
            throw new InvalidArgumentException('An extension accounting book cannot use itself as its base book.');
        }

        if ($normalizedBase === AccountingBook::CODE_STATUTORY) {
            return;
        }

        $baseBook = AccountingBook::query()
            ->where('company_id', $companyId)
            ->where('code', $normalizedBase)
            ->first();

        if (! $baseBook instanceof AccountingBook || $baseBook->ledger_mode !== AccountingBook::MODE_LEADING) {
            throw new InvalidArgumentException('An extension accounting book must reference a leading book in the same company.');
        }
    }
}
