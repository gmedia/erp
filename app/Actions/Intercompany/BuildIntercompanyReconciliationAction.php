<?php

namespace App\Actions\Intercompany;

use App\Models\Account;
use App\Models\Company;
use App\Models\IntercompanyTransaction;
use App\Models\Setting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Rekonsiliasi antar perusahaan (T4D-PR4, #1093): per pasangan (sumber, target) membandingkan saldo
 * jurnal POSTED milik dokumen intercompany.
 *
 * - piutang 11900 di sisi sumber  vs  utang 21900 di sisi target;
 * - pendapatan 41950 di sisi sumber  vs  beban 51950 di sisi target.
 *
 * Jurnal pembalik ikut dihitung selama tanggalnya dalam rentang, sehingga dokumen yang sudah
 * dibalik menghasilkan saldo nol. `variance` = sisi sumber - sisi target (BCMath, 2 desimal);
 * status `matched` bila kedua selisih nol, selain itu `mismatch`. Perbedaan mata uang fungsional
 * antar entitas dapat menimbulkan selisih translasi yang memang harus dieliminasi saat konsolidasi.
 */
class BuildIntercompanyReconciliationAction
{
    private const SCALE = 2;

    /**
     * @param  int|null  $scopeCompanyId  Bila terisi, hanya pasangan yang melibatkan perusahaan ini.
     * @return array{as_of_date: string, date_from: string|null, pairs: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function execute(string $asOfDate, ?string $dateFrom, ?int $scopeCompanyId, ?int $sourceCompanyId = null, ?int $targetCompanyId = null): array
    {
        $transactions = IntercompanyTransaction::query()
            ->whereIn('status', [IntercompanyTransaction::STATUS_POSTED, IntercompanyTransaction::STATUS_REVERSED])
            ->where('transaction_date', '<=', $asOfDate)
            // Transaksi sebelum $dateFrom tetap relevan bila jurnal pembaliknya jatuh dalam rentang; saldo per
            // jurnal sudah disaring `entry_date` pada netByJournalAndCode(), pasangan bersaldo nol dibuang di bawah.
            ->when($dateFrom !== null, fn (Builder $query) => $query->where(function (Builder $range) use ($dateFrom, $asOfDate): void {
                $range->where('transaction_date', '>=', $dateFrom)
                    ->orWhere(function (Builder $reversed) use ($dateFrom, $asOfDate): void {
                        $reversed->where('status', IntercompanyTransaction::STATUS_REVERSED)
                            ->whereIn('source_reversal_journal_entry_id', DB::table('journal_entries')->select('id')->whereBetween('entry_date', [$dateFrom, $asOfDate]));
                    });
            }))
            ->when($scopeCompanyId !== null, fn (Builder $query) => $query->involvingCompany($scopeCompanyId))
            ->when($sourceCompanyId !== null, fn (Builder $query) => $query->where('source_company_id', $sourceCompanyId))
            ->when($targetCompanyId !== null, fn (Builder $query) => $query->where('target_company_id', $targetCompanyId))
            ->get([
                'id', 'source_company_id', 'target_company_id',
                'source_journal_entry_id', 'target_journal_entry_id',
                'source_reversal_journal_entry_id', 'target_reversal_journal_entry_id',
            ]);

        $codes = [
            'receivable' => $this->settingCode('intercompany_receivable_account_id', '11900'),
            'payable' => $this->settingCode('intercompany_payable_account_id', '21900'),
            'revenue' => $this->settingCode('intercompany_revenue_account_id', '41950'),
            'expense' => $this->settingCode('intercompany_expense_account_id', '51950'),
        ];

        $journalIds = $transactions->flatMap(fn (IntercompanyTransaction $tx): array => array_filter([
            $tx->source_journal_entry_id,
            $tx->target_journal_entry_id,
            $tx->source_reversal_journal_entry_id,
            $tx->target_reversal_journal_entry_id,
        ]))->unique()->values()->all();

        $net = $this->netByJournalAndCode($journalIds, $codes, $asOfDate, $dateFrom);

        $pairs = [];
        foreach ($transactions as $tx) {
            // Dokumen tanpa satu pun jurnal dalam rentang (saldo in-range nol) tidak membentuk pasangan.
            if (! $this->hasJournalInRange($tx, $net)) {
                continue;
            }

            $key = $tx->source_company_id . ':' . $tx->target_company_id;
            $pairs[$key] ??= [
                'source_company_id' => (int) $tx->source_company_id,
                'target_company_id' => (int) $tx->target_company_id,
                'transactions_count' => 0,
                'receivable' => '0.00',
                'payable' => '0.00',
                'revenue' => '0.00',
                'expense' => '0.00',
            ];
            $pairs[$key]['transactions_count']++;

            foreach (array_filter([$tx->source_journal_entry_id, $tx->source_reversal_journal_entry_id]) as $journalId) {
                $pairs[$key]['receivable'] = $this->add($pairs[$key]['receivable'], $net[$journalId][$codes['receivable']] ?? '0.00');
                $pairs[$key]['revenue'] = $this->add($pairs[$key]['revenue'], $this->negate($net[$journalId][$codes['revenue']] ?? '0.00'));
            }

            foreach (array_filter([$tx->target_journal_entry_id, $tx->target_reversal_journal_entry_id]) as $journalId) {
                $pairs[$key]['payable'] = $this->add($pairs[$key]['payable'], $this->negate($net[$journalId][$codes['payable']] ?? '0.00'));
                $pairs[$key]['expense'] = $this->add($pairs[$key]['expense'], $net[$journalId][$codes['expense']] ?? '0.00');
            }
        }

        $presented = $this->present(array_values($pairs), $codes);

        return [
            'as_of_date' => $asOfDate,
            'date_from' => $dateFrom,
            'pairs' => $presented,
            'totals' => [
                'pairs_count' => count($presented),
                'mismatch_count' => count(array_filter($presented, fn (array $pair): bool => $pair['status'] === 'mismatch')),
            ],
        ];
    }

    /**
     * @param  array<int, array<string, string>>  $net
     */
    private function hasJournalInRange(IntercompanyTransaction $tx, array $net): bool
    {
        foreach ([
            $tx->source_journal_entry_id,
            $tx->target_journal_entry_id,
            $tx->source_reversal_journal_entry_id,
            $tx->target_reversal_journal_entry_id,
        ] as $journalId) {
            if ($journalId !== null && isset($net[(int) $journalId])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $pairs
     * @param  array<string, string>  $codes
     * @return list<array<string, mixed>>
     */
    private function present(array $pairs, array $codes): array
    {
        $companies = Company::query()
            ->whereIn('id', collect($pairs)->flatMap(fn (array $pair): array => [$pair['source_company_id'], $pair['target_company_id']])->unique()->all())
            ->get(['id', 'ulid', 'code', 'name'])
            ->keyBy('id');

        return array_map(function (array $pair) use ($companies, $codes): array {
            $receivableVariance = bcsub($pair['receivable'], $pair['payable'], self::SCALE);
            $revenueVariance = bcsub($pair['revenue'], $pair['expense'], self::SCALE);
            $matched = bccomp($receivableVariance, '0', self::SCALE) === 0 && bccomp($revenueVariance, '0', self::SCALE) === 0;

            return [
                'source_company' => $companies->get($pair['source_company_id'])?->only(['id', 'ulid', 'code', 'name']),
                'target_company' => $companies->get($pair['target_company_id'])?->only(['id', 'ulid', 'code', 'name']),
                'transactions_count' => $pair['transactions_count'],
                'receivable_payable' => [
                    'receivable_account_code' => $codes['receivable'],
                    'payable_account_code' => $codes['payable'],
                    'receivable_balance' => $pair['receivable'],
                    'payable_balance' => $pair['payable'],
                    'variance' => $receivableVariance,
                    'status' => bccomp($receivableVariance, '0', self::SCALE) === 0 ? 'matched' : 'mismatch',
                ],
                'revenue_expense' => [
                    'revenue_account_code' => $codes['revenue'],
                    'expense_account_code' => $codes['expense'],
                    'revenue_balance' => $pair['revenue'],
                    'expense_balance' => $pair['expense'],
                    'variance' => $revenueVariance,
                    'status' => bccomp($revenueVariance, '0', self::SCALE) === 0 ? 'matched' : 'mismatch',
                ],
                'status' => $matched ? 'matched' : 'mismatch',
            ];
        }, $pairs);
    }

    /**
     * Saldo bersih (debit - kredit) per jurnal posted dan kode akun, dalam rentang tanggal.
     *
     * @param  list<int>  $journalIds
     * @param  array<string, string>  $codes
     * @return array<int, array<string, string>>
     */
    private function netByJournalAndCode(array $journalIds, array $codes, string $asOfDate, ?string $dateFrom): array
    {
        $net = [];

        foreach (array_chunk($journalIds, 500) as $chunk) {
            $rows = DB::table('journal_entry_lines as l')
                ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
                ->join('accounts as a', 'a.id', '=', 'l.account_id')
                ->whereIn('j.id', $chunk)
                ->where('j.status', 'posted')
                ->where('j.entry_date', '<=', $asOfDate)
                ->when($dateFrom !== null, fn ($query) => $query->where('j.entry_date', '>=', $dateFrom))
                ->whereIn('a.code', array_values($codes))
                ->groupBy('j.id', 'a.code')
                ->selectRaw('j.id as journal_id, a.code as account_code, SUM(l.debit) as debit, SUM(l.credit) as credit')
                ->get();

            foreach ($rows as $row) {
                $net[(int) $row->journal_id][(string) $row->account_code] = bcsub((string) $row->debit, (string) $row->credit, self::SCALE);
            }
        }

        return $net;
    }

    private function settingCode(string $settingKey, string $fallback): string
    {
        $value = Setting::get($settingKey);

        if (is_scalar($value) && ! is_bool($value) && ctype_digit((string) $value)) {
            $code = Account::query()->whereKey((int) $value)->value('code');

            if (is_string($code) && $code !== '') {
                return $code;
            }
        }

        return $fallback;
    }

    private function add(string $left, string $right): string
    {
        return bcadd($left, $right, self::SCALE);
    }

    private function negate(string $value): string
    {
        return bcsub('0', $value, self::SCALE);
    }
}
