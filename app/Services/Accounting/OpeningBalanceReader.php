<?php

namespace App\Services\Accounting;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\AccountMapping;
use App\Models\CoaVersion;
use App\Models\FiscalYear;
use App\Support\Accounting\BookQueryScope;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Satu aturan saldo awal lintas tahun fiskal untuk semua laporan keuangan (#2232).
 *
 * - Saldo awal akun neraca = jurnal posted milik tahun fiskal sebelumnya. Patokannya tahun fiskal jurnal, bukan
 *   tanggalnya, sama dengan mutasi laporan, sehingga setiap jurnal terhitung tepat sekali.
 * - Jurnal `OPENING-FY-{id}` memuat saldo akhir tahun-tahun sebelumnya. Karena itu jurnal yang lebih tua dari
 *   tahun terakhir yang memilikinya tidak dibaca lagi, per perusahaan dan per buku.
 * - Pendapatan dan beban tahun lalu yang belum ditutup dilipat menjadi satu angka laba, agar laporan tetap seimbang.
 *
 * Hanya membaca: tidak pernah menulis jurnal. Tanpa state (aman untuk Octane).
 */
class OpeningBalanceReader
{
    public const REFERENCE_PREFIX = 'OPENING-FY-';

    public const PRIOR_EARNINGS_CODE = '9998-PYE';

    /** Id baris sintetis laba tahun lalu; negatif agar tidak bertabrakan dengan id akun. */
    public const PRIOR_EARNINGS_ID = -1;

    private const PROFIT_LOSS_TYPES = ['revenue', 'expense'];

    /** Batas rantai pemetaan akun lintas versi COA (penjaga siklus). */
    private const MAX_MAPPING_HOPS = 10;

    /**
     * Saldo awal per akun COA tujuan. Akun tahun lalu tanpa padanan tetap dikembalikan (`mapped` = false).
     *
     * @return array{
     *     rows: list<array{account_id: int, code: string, name: string, type: string, sub_type: ?string, normal_balance: string, net: float, mapped: bool}>,
     *     prior_earnings: float,
     * } `net` = debit - kredit; `prior_earnings` = kredit - debit (positif = laba)
     */
    public function read(
        FiscalYear $fiscalYear,
        ?CoaVersion $targetCoa,
        ?int $branchId = null,
        ?int $companyId = null,
        string $bookCode = 'STATUTORY',
        ?string $journalType = null,
    ): array {
        $start = $fiscalYear->start_date->toDateString();
        $books = BookQueryScope::resolveConstituentBooks($companyId, $bookCode);
        $anchors = $this->anchors($fiscalYear, $companyId, $books);

        if ($companyId !== null && $this->coversEveryBook($anchors, $books, $start)) {
            return ['rows' => [], 'prior_earnings' => 0.0];
        }

        $query = DB::table('journal_entry_lines as l')
            ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->join('fiscal_years as f', 'f.id', '=', 'j.fiscal_year_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('j.status', 'posted')
            ->where('f.start_date', '<', $start)
            ->whereIn('j.book_code', $books)
            ->when($branchId !== null, fn (Builder $q) => $q->where('l.branch_id', $branchId))
            ->when($journalType !== null, fn (Builder $q) => $q->where('j.journal_type', $journalType));
        CompanyQueryScope::applyColumn($query, 'j.company_id', $companyId);
        $this->excludeSuperseded($query, $anchors, 'f.start_date');

        $sums = $query
            ->groupBy('a.id', 'a.code', 'a.name', 'a.type', 'a.sub_type', 'a.normal_balance', 'a.coa_version_id')
            ->orderBy('a.code')
            ->select('a.id', 'a.code', 'a.name', 'a.type', 'a.sub_type', 'a.normal_balance', 'a.coa_version_id')
            ->selectRaw('SUM(l.debit) - SUM(l.credit) as net')
            ->get();

        $earnings = 0.0;
        $balances = [];

        foreach ($sums as $sum) {
            $net = round((float) $sum->net, 2);

            if ($net === 0.0) {
                continue;
            }

            if (in_array($sum->type, self::PROFIT_LOSS_TYPES, true)) {
                $earnings -= $net;

                continue;
            }

            $balances[] = ['account' => $sum, 'net' => $net];
        }

        return [
            'rows' => $this->toTargetCoa($balances, $targetCoa),
            'prior_earnings' => round($earnings, 2) + 0.0,
        ];
    }

    /**
     * Awal tahun fiskal terakhir (sampai $fiscalYear) yang punya jurnal pembuka, per perusahaan dan buku.
     *
     * @param  list<string>  $books
     * @return list<array{company_id: int, book_code: string, start: string}>
     */
    public function anchors(FiscalYear $fiscalYear, ?int $companyId, array $books, ?string $asOfDate = null): array
    {
        $query = DB::table('journal_entries as j')
            ->join('fiscal_years as f', 'f.id', '=', 'j.fiscal_year_id')
            ->where('j.status', 'posted')
            ->whereIn('j.book_code', $books)
            ->where('j.reference', 'like', self::REFERENCE_PREFIX . '%')
            ->whereRaw('j.reference = CONCAT(?, f.id)', [self::REFERENCE_PREFIX])
            ->where('f.start_date', '<=', $fiscalYear->start_date->toDateString())
            ->when($asOfDate !== null, fn (Builder $q) => $q->where('j.entry_date', '<=', $asOfDate));
        CompanyQueryScope::applyColumn($query, 'j.company_id', $companyId);

        $rows = $query
            ->groupBy('j.company_id', 'j.book_code')
            ->select('j.company_id', 'j.book_code')
            ->selectRaw('MAX(f.start_date) as start_date')
            ->get();

        $anchors = [];

        foreach ($rows as $row) {
            // Baris legacy tanpa company_id milik perusahaan default (lihat CompanyQueryScope).
            $owner = $row->company_id !== null
                ? (int) $row->company_id
                : app(CompanyScopeResolver::class)->defaultCompanyId();
            $key = $owner . '|' . $row->book_code;
            $start = substr((string) $row->start_date, 0, 10);

            if (! isset($anchors[$key]) || $anchors[$key]['start'] < $start) {
                $anchors[$key] = ['company_id' => (int) $owner, 'book_code' => (string) $row->book_code, 'start' => $start];
            }
        }

        return array_values($anchors);
    }

    /**
     * Buang jurnal yang saldonya sudah dimuat jurnal pembuka. Query wajib memakai alias `j` untuk journal_entries.
     *
     * @param  list<array{company_id: int, book_code: string, start: string}>  $anchors
     * @param  string  $dateColumn  penentu usia jurnal: tanggal jurnal atau awal tahun fiskalnya
     */
    public function excludeSuperseded(Builder $query, array $anchors, string $dateColumn = 'j.entry_date'): void
    {
        foreach ($anchors as $anchor) {
            $query->whereNot(function (Builder $superseded) use ($anchor, $dateColumn): void {
                $superseded->where('j.book_code', $anchor['book_code'])
                    ->where($dateColumn, '<', $anchor['start']);
                CompanyQueryScope::applyColumn($superseded, 'j.company_id', $anchor['company_id']);

                if ($anchor['company_id'] !== app(CompanyScopeResolver::class)->defaultCompanyId()) {
                    // NULL = NULL tidak boleh membuat NOT(...) ikut membuang baris legacy.
                    $superseded->whereNotNull('j.company_id');
                }
            });
        }
    }

    /**
     * @param  list<array{company_id: int, book_code: string, start: string}>  $anchors
     * @param  list<string>  $books
     */
    private function coversEveryBook(array $anchors, array $books, string $start): bool
    {
        $covered = array_column(
            array_filter($anchors, static fn (array $anchor): bool => $anchor['start'] === $start),
            'book_code',
        );

        return array_diff($books, $covered) === [];
    }

    /**
     * @param  list<array{account: stdClass, net: float}>  $balances
     * @return list<array{account_id: int, code: string, name: string, type: string, sub_type: ?string, normal_balance: string, net: float, mapped: bool}>
     */
    private function toTargetCoa(array $balances, ?CoaVersion $targetCoa): array
    {
        if ($balances === []) {
            return [];
        }

        $targets = $targetCoa !== null ? $this->resolveTargets($balances, (int) $targetCoa->id) : [];
        $rows = [];

        foreach ($balances as ['account' => $source, 'net' => $net]) {
            $target = $targets[(int) $source->id] ?? null;
            $account = $target ?? $source;
            $id = (int) $account->id;

            if (isset($rows[$id])) {
                $rows[$id]['net'] = round($rows[$id]['net'] + $net, 2);

                continue;
            }

            $rows[$id] = [
                'account_id' => $id,
                'code' => (string) $account->code,
                'name' => (string) $account->name,
                'type' => (string) $account->type,
                'sub_type' => $account->sub_type !== null ? (string) $account->sub_type : null,
                'normal_balance' => (string) $account->normal_balance,
                'net' => $net,
                'mapped' => $target !== null,
            ];
        }

        return array_values($rows);
    }

    /**
     * Padanan akun di COA tujuan: akun itu sendiri, lalu kode yang sama, lalu account_mappings (berantai bila
     * melewati beberapa versi COA). Pemetaan split tidak menyimpan bobot, jadi saldo masuk ke target berkode terkecil.
     *
     * @param  list<array{account: stdClass, net: float}>  $balances
     * @return array<int, stdClass> id akun sumber => akun tujuan
     */
    private function resolveTargets(array $balances, int $targetCoaId): array
    {
        $resolved = [];
        /** @var array<int, stdClass> $pending id akun sumber => akun yang sedang ditelusuri */
        $pending = [];

        foreach ($balances as ['account' => $source]) {
            $pending[(int) $source->id] = $source;
        }

        for ($hop = 0; $hop < self::MAX_MAPPING_HOPS && $pending !== []; $hop++) {
            foreach ($pending as $sourceId => $account) {
                if ((int) $account->coa_version_id === $targetCoaId) {
                    $resolved[$sourceId] = $account;
                    unset($pending[$sourceId]);
                }
            }

            if ($pending === []) {
                break;
            }

            $sameCode = DB::table('accounts')
                ->where('coa_version_id', $targetCoaId)
                ->whereIn('code', array_values(array_unique(array_map(
                    static fn (stdClass $account): string => (string) $account->code,
                    $pending,
                ))))
                ->get(['id', 'code', 'name', 'type', 'sub_type', 'normal_balance', 'coa_version_id'])
                ->keyBy('code');

            foreach ($pending as $sourceId => $account) {
                $match = $sameCode->get((string) $account->code);

                if ($match !== null) {
                    $resolved[$sourceId] = $match;
                    unset($pending[$sourceId]);
                }
            }

            $pending = $pending === [] ? [] : $this->followMappings($pending, $targetCoaId);
        }

        return $resolved;
    }

    /**
     * @param  array<int, stdClass>  $pending
     * @return array<int, stdClass> hanya akun yang punya pemetaan lanjutan
     */
    private function followMappings(array $pending, int $targetCoaId): array
    {
        $mappings = AccountMapping::query()
            ->join('accounts', 'accounts.id', '=', 'account_mappings.target_account_id')
            ->whereIn('account_mappings.source_account_id', array_values(array_unique(array_map(
                static fn (stdClass $account): int => (int) $account->id,
                $pending,
            ))))
            ->orderByRaw('CASE WHEN accounts.coa_version_id = ? THEN 0 ELSE 1 END', [$targetCoaId])
            ->orderBy('accounts.code')
            ->toBase()
            ->get([
                'account_mappings.source_account_id',
                'accounts.id',
                'accounts.code',
                'accounts.name',
                'accounts.type',
                'accounts.sub_type',
                'accounts.normal_balance',
                'accounts.coa_version_id',
            ])
            ->groupBy('source_account_id');

        $next = [];

        foreach ($pending as $sourceId => $account) {
            $target = $mappings->get((int) $account->id)?->first();

            if ($target !== null) {
                $next[$sourceId] = $target;
            }
        }

        return $next;
    }
}
