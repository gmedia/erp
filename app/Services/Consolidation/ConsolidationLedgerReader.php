<?php

namespace App\Services\Consolidation;

use App\Models\FiscalYear;
use App\Support\Accounting\BookQueryScope;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Membaca saldo buku besar POSTED satu entitas untuk konsolidasi (T4D-PR5, #1098).
 *
 * Cut-off ketat: hanya jurnal `posted` dengan `entry_date <= as_of_date`.
 * - Neraca (asset, liability, equity): kumulatif sampai as_of_date.
 * - Laba rugi (revenue, expense): hanya `fiscal_year.start_date <= entry_date <= as_of_date`.
 * - Laba rugi periode SEBELUM tahun fiskal dilipat menjadi satu baris ekuitas sintetis
 *   {@see self::PRIOR_EARNINGS_CODE} agar neraca tetap seimbang walau tahun lalu belum ditutup.
 * - Bila entitas sudah punya jurnal carry-forward `OPENING-FY-{id tahun fiskal}` (posted, <= as_of_date), saldo
 *   tahun lalu sudah dipindahkan ke tahun berjalan: query dibatasi ke `fiscal_year_id` tahun berjalan agar
 *   Neraca tidak terhitung dua kali. Tanpa carry-forward, fallback kumulatif + {@see self::PRIOR_EARNINGS_CODE}.
 * - Jurnal legacy `company_id IS NULL` ikut terbaca untuk perusahaan default (selaras FinancialReportService).
 * - Jurnal penutup (`journal_type = closing`) bertanggal di dalam tahun fiskal berjalan dikecualikan,
 *   sehingga laba berjalan tetap terbaca dari akun laba rugi (bukan sudah dipindah ke laba ditahan).
 */
class ConsolidationLedgerReader
{
    public const PRIOR_EARNINGS_CODE = 'PRIOR-RE';

    private const BALANCE_SHEET_TYPES = ['asset', 'liability', 'equity'];

    private const PROFIT_LOSS_TYPES = ['revenue', 'expense'];

    /**
     * @return list<array{code: string, name: string, type: string, debit: string, credit: string}>
     */
    public function read(int $companyId, FiscalYear $fiscalYear, Carbon $asOfDate, string $bookCode = 'STATUTORY'): array
    {
        $start = $fiscalYear->start_date->toDateString();
        $asOf = $asOfDate->toDateString();
        $layerRestrictions = [];

        foreach (BookQueryScope::resolveConstituentBooks($companyId, $bookCode) as $layerBookCode) {
            $layerRestrictions[$layerBookCode] = $this->hasCarryForward($companyId, $fiscalYear, $asOf, $layerBookCode);
        }

        $rows = $this->baseQuery($companyId, $asOf, $fiscalYear->id, $layerRestrictions)
            ->where(function ($query) use ($start): void {
                $query->whereIn('a.type', self::BALANCE_SHEET_TYPES)
                    ->orWhere(function ($inner) use ($start): void {
                        $inner->whereIn('a.type', self::PROFIT_LOSS_TYPES)->where('j.entry_date', '>=', $start);
                    });
            })
            ->where(function ($query) use ($start): void {
                $query->where('j.entry_date', '<', $start)
                    ->orWhereNull('j.journal_type')
                    ->orWhere('j.journal_type', '<>', 'closing');
            })
            ->groupBy('a.code')
            ->orderBy('a.code')
            ->selectRaw('a.code as code, MAX(a.name) as name, MAX(a.type) as type, SUM(l.debit) as debit, SUM(l.credit) as credit')
            ->get();

        $lines = $rows->map(fn (object $row): array => [
            'code' => (string) $row->code,
            'name' => (string) $row->name,
            'type' => (string) $row->type,
            'debit' => ConsolidationMath::add((string) $row->debit, '0'),
            'credit' => ConsolidationMath::add((string) $row->credit, '0'),
        ])->all();

        $prior = $this->baseQuery($companyId, $asOf, $fiscalYear->id, $layerRestrictions)
            ->whereIn('a.type', self::PROFIT_LOSS_TYPES)
            ->where('j.entry_date', '<', $start)
            ->selectRaw('COALESCE(SUM(l.debit), 0) as debit, COALESCE(SUM(l.credit), 0) as credit')
            ->first();

        if ($prior !== null) {
            $debit = ConsolidationMath::add((string) $prior->debit, '0');
            $credit = ConsolidationMath::add((string) $prior->credit, '0');

            if (bccomp($debit, $credit, ConsolidationMath::MONEY_SCALE) !== 0) {
                $lines[] = [
                    'code' => self::PRIOR_EARNINGS_CODE,
                    'name' => 'Prior Period Earnings',
                    'type' => 'equity',
                    'debit' => $debit,
                    'credit' => $credit,
                ];
            }
        }

        return $lines;
    }

    private function hasCarryForward(int $companyId, FiscalYear $fiscalYear, string $asOf, string $layerBookCode): bool
    {
        $query = DB::table('journal_entries as j')
            ->where('j.status', 'posted')
            ->where('j.book_code', $layerBookCode)
            ->where('j.reference', 'OPENING-FY-' . $fiscalYear->id)
            ->where('j.entry_date', '<=', $asOf);
        CompanyQueryScope::applyColumn($query, 'j.company_id', $companyId);

        return $query->exists();
    }

    /**
     * @param  array<string, bool>  $layerRestrictions  book_code => apakah lapisan sudah punya carry-forward
     */
    private function baseQuery(int $companyId, string $asOf, int $fiscalYearId, array $layerRestrictions): Builder
    {
        $query = DB::table('journal_entry_lines as l')
            ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('j.status', 'posted')
            ->where('j.entry_date', '<=', $asOf);
        CompanyQueryScope::applyColumn($query, 'j.company_id', $companyId);

        $query->where(function ($bookScope) use ($layerRestrictions, $fiscalYearId): void {
            foreach ($layerRestrictions as $layerBookCode => $hasCarryForward) {
                $bookScope->orWhere(function ($layer) use ($layerBookCode, $hasCarryForward, $fiscalYearId): void {
                    $layer->where('j.book_code', $layerBookCode);

                    if ($hasCarryForward) {
                        $layer->where('j.fiscal_year_id', $fiscalYearId);
                    }
                });
            }
        });

        return $query;
    }
}
