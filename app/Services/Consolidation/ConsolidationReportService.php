<?php

namespace App\Services\Consolidation;

use App\Models\Account;
use App\Models\ConsolidationElimination;
use App\Models\ConsolidationRun;
use App\Models\IntercompanyEliminationRule;
use App\Services\IcInventoryEliminations\IcInventoryProfitEliminator;
use App\Support\Accounting\BookQueryScope;

/**
 * Mesin konsolidasi murni BCMath (T4D-PR5, #1098): penjabaran PSAK 10, eliminasi, dan NCI.
 *
 * Alur: {@see self::translateEntities()} (buku besar posted + KURS DARI `rate_snapshots` run) ->
 * {@see self::build()} (eliminasi otomatis + manual, ekuitas pengendali vs 34000 NCI, invarian neraca).
 * Kurs TIDAK PERNAH dibaca dari `exchange_rates` di sini, sehingga run historis imutabel.
 *
 * Penjabaran per entitas (100% baris demi baris):
 * - Aset dan liabilitas pada kurs penutup; pendapatan dan beban pada kurs rata-rata; ekuitas pada kurs historis.
 * - CTA (33000) = (aset - liabilitas) - (ekuitas historis + laba tahun berjalan terjabar), sehingga
 *   aset = liabilitas + ekuitas historis + laba berjalan + CTA tepat 0,00 per entitas.
 * - Ekuitas total entitas dibagi menurut kepemilikan. Bagian NCI = round(ekuitas total x porsi NCI);
 *   selisih pembulatan 0,01 diserap ke CTA pengendali sehingga bagian pengendali + NCI = ekuitas total.
 *
 * Konvensi eliminasi manual: dampak pada laba (akun pendapatan/beban) dibebankan ke pemilik induk,
 * dan dampak pada akun ekuitas lain dibebankan ke ekuitas pengendali; NCI tidak berubah.
 */
class ConsolidationReportService
{
    public const CTA_CODE = '33000';

    public const NCI_CODE = '34000';

    private const DEBIT_NORMAL = ['asset', 'expense'];

    /** @var array<string, array{name: string, type: string}> */
    private array $accountCache = [];

    public function __construct(
        private readonly ConsolidationLedgerReader $ledger,
        private readonly IcInventoryProfitEliminator $icInventory,
    ) {}

    /**
     * Laporan tersimpan run (snapshot). Bila belum ada snapshot dihitung dari kurs `rate_snapshots`.
     *
     * @return array<string, mixed>
     */
    public function getReport(ConsolidationRun $run, string $bookCode = 'STATUTORY'): array
    {
        $bookCode = BookQueryScope::normalizeBookCode($bookCode);
        $stored = $run->report_snapshot_json;

        if (is_array($stored) && $stored !== []) {
            return $stored;
        }

        $built = $this->build(
            $run,
            $this->translateEntities($run, $bookCode),
            $run->eliminations()->where('is_automatic', false)->get()->all(),
            $bookCode,
        );

        return $built['report'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function translateEntities(ConsolidationRun $run, string $bookCode = 'STATUTORY'): array
    {
        $bookCode = BookQueryScope::normalizeBookCode($bookCode);
        $fiscalYear = $run->fiscalYear;
        $entities = [];

        foreach ($run->rate_snapshots as $snapshot) {
            $rates = [
                'closing' => (string) $snapshot['closing_rate'],
                'average' => (string) $snapshot['average_rate'],
                'historical' => (string) $snapshot['historical_rate'],
            ];

            $accounts = [];
            $totals = ['assets' => '0.00', 'liabilities' => '0.00', 'historical_equity' => '0.00', 'revenue' => '0.00', 'expenses' => '0.00'];

            foreach ($this->ledger->read((int) $snapshot['company_id'], $fiscalYear, $run->as_of_date, $bookCode) as $row) {
                $native = $this->naturalBalance($row['type'], $row['debit'], $row['credit']);
                $rateKey = $this->rateKeyFor($row['type']);
                $translated = ConsolidationMath::mul($native, $rates[$rateKey]);

                if (ConsolidationMath::isZero($native) && ConsolidationMath::isZero($translated)) {
                    continue;
                }

                $accounts[] = [
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'type' => $row['type'],
                    'native_balance' => $native,
                    'rate' => $rates[$rateKey],
                    'translated_balance' => $translated,
                ];

                $bucket = match ($row['type']) {
                    'asset' => 'assets',
                    'liability' => 'liabilities',
                    'equity' => 'historical_equity',
                    'revenue' => 'revenue',
                    default => 'expenses',
                };
                $totals[$bucket] = ConsolidationMath::add($totals[$bucket], $translated);
            }

            $cye = ConsolidationMath::sub($totals['revenue'], $totals['expenses']);
            $net = ConsolidationMath::sub($totals['assets'], $totals['liabilities']);
            $cta = ConsolidationMath::sub($net, ConsolidationMath::add($totals['historical_equity'], $cye));

            $entity = [
                'company_id' => (int) $snapshot['company_id'],
                'company_code' => $snapshot['company_code'] ?? null,
                'company_name' => $snapshot['company_name'] ?? null,
                'functional_currency_code' => $snapshot['functional_currency_code'],
                'reporting_currency_code' => $snapshot['reporting_currency_code'],
                'ownership_percentage' => (string) $snapshot['ownership_percentage'],
                'consolidation_method' => $snapshot['consolidation_method'],
                'rates' => $rates,
                'accounts' => $accounts,
                'totals' => [
                    ...$totals,
                    'cye' => $cye,
                    'cta' => $cta,
                    'total_equity' => $net,
                ],
            ];
            $entity['split'] = $this->splitEquity($entity);
            $entities[] = $entity;
        }

        return $entities;
    }

    /**
     * @param  list<array<string, mixed>>  $entities
     * @param  array<int, ConsolidationElimination>  $manualEliminations
     * @return array{report: array<string, mixed>, automatic: list<array<string, mixed>>, summary: array<string, string>, evaluated_lot_ids: list<int>}
     */
    public function build(ConsolidationRun $run, array $entities, array $manualEliminations, string $bookCode = 'STATUTORY'): array
    {
        $bookCode = BookQueryScope::normalizeBookCode($bookCode);
        [$lines, $ctaControlling, $nciEquity, $nciNetIncome] = $this->aggregate($entities);

        $applied = [];
        $automatic = [];

        foreach ($this->automaticEliminations($lines) as $elimination) {
            $this->applyElimination($lines, $ctaControlling, $nciEquity, $elimination);
            $automatic[] = $elimination;
            $applied[] = $elimination;
        }

        $icEvaluation = $this->icInventory->evaluate(
            (int) $run->parent_company_id,
            $run->fiscalYear,
            $run->as_of_date->toDateString(),
            $run->rate_snapshots ?? [],
        );

        foreach ($icEvaluation['eliminations'] as $elimination) {
            $this->applyElimination($lines, $ctaControlling, $nciEquity, $elimination);
            $automatic[] = $elimination;
            $applied[] = $elimination;
        }

        // Current-year IC inventory profit already emitted Dr 51950 / Cr 11300 without a 34000 line,
        // so the NCI share must reduce both NCI net income and NCI equity. Prior-year carryover lots
        // emit Dr 34000 / Cr 11300 and applyElimination() already reduces nciEquity once.
        $currentYearNciDeduction = $icEvaluation['total_nci_net_income_deduction'];
        $nciNetIncome = ConsolidationMath::sub($nciNetIncome, $currentYearNciDeduction);
        $nciEquity = ConsolidationMath::sub($nciEquity, $currentYearNciDeduction);

        $evaluatedLotIds = array_map(
            static fn (array $lot): int => (int) $lot['id'],
            $icEvaluation['lots'],
        );

        foreach ($manualEliminations as $manual) {
            $row = [
                'ulid' => $manual->ulid,
                'elimination_type' => $manual->elimination_type,
                'source_company_id' => $manual->source_company_id,
                'target_company_id' => $manual->target_company_id,
                'debit_account_code' => $manual->debit_account_code,
                'credit_account_code' => $manual->credit_account_code,
                'amount' => ConsolidationMath::add((string) $manual->amount, '0'),
                'description' => $manual->description,
                'is_automatic' => false,
            ];
            $this->applyElimination($lines, $ctaControlling, $nciEquity, $row);
            $applied[] = $row;
        }

        $statements = $this->statements($lines, $ctaControlling, $nciEquity, $nciNetIncome);
        $summary = $statements['summary'];
        $summary['total_eliminations'] = array_reduce(
            $applied,
            fn (string $carry, array $row): string => ConsolidationMath::add($carry, (string) $row['amount']),
            '0.00',
        );
        unset($statements['summary']);

        return [
            'report' => [
                'book_code' => $bookCode,
                'as_of_date' => $run->as_of_date->toDateString(),
                'reporting_currency_code' => $entities[0]['reporting_currency_code'] ?? null,
                'entities' => $entities,
                'eliminations' => $applied,
                ...$statements,
                'summary' => $summary,
            ],
            'automatic' => $automatic,
            'summary' => $summary,
            'evaluated_lot_ids' => $evaluatedLotIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array<string, mixed>
     */
    private function splitEquity(array $entity): array
    {
        $controllingRatio = bcdiv($entity['ownership_percentage'], '100', 8);
        $nciRatio = bcsub('1', $controllingRatio, 8);
        $totals = $entity['totals'];

        $nciEquity = ConsolidationMath::mul($totals['total_equity'], $nciRatio);
        $nciNetIncome = ConsolidationMath::mul($totals['cye'], $nciRatio);

        $nciByAccount = [];
        $nciHistorical = '0.00';
        foreach ($entity['accounts'] as $account) {
            if ($account['type'] !== 'equity') {
                continue;
            }

            $share = ConsolidationMath::mul($account['translated_balance'], $nciRatio);
            $nciByAccount[$account['code']] = $share;
            $nciHistorical = ConsolidationMath::add($nciHistorical, $share);
        }

        $nciCta = ConsolidationMath::sub(ConsolidationMath::sub($nciEquity, $nciHistorical), $nciNetIncome);
        $controllingCta = ConsolidationMath::sub($totals['cta'], $nciCta);
        $controllingCye = ConsolidationMath::sub($totals['cye'], $nciNetIncome);
        $controllingHistorical = ConsolidationMath::sub($totals['historical_equity'], $nciHistorical);

        return [
            'controlling_ratio' => $controllingRatio,
            'nci_ratio' => $nciRatio,
            'nci_equity' => $nciEquity,
            'nci_net_income' => $nciNetIncome,
            'nci_historical' => $nciHistorical,
            'nci_cta' => $nciCta,
            'nci_by_account' => $nciByAccount,
            'controlling_historical' => $controllingHistorical,
            'controlling_cye' => $controllingCye,
            'controlling_cta' => $controllingCta,
            'controlling_equity' => ConsolidationMath::add(ConsolidationMath::add($controllingHistorical, $controllingCye), $controllingCta),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $entities
     * @return array{0: array<string, array{code: string, name: string, type: string, balance: string}>, 1: string, 2: string, 3: string}
     */
    private function aggregate(array $entities): array
    {
        $lines = [];
        $ctaControlling = '0.00';
        $nciEquity = '0.00';
        $nciNetIncome = '0.00';

        foreach ($entities as $entity) {
            foreach ($entity['accounts'] as $account) {
                $balance = $account['translated_balance'];

                // Ekuitas historis: hanya bagian pengendali; bagian NCI masuk 34000.
                if ($account['type'] === 'equity') {
                    $balance = ConsolidationMath::sub($balance, $entity['split']['nci_by_account'][$account['code']] ?? '0.00');
                }

                $lines[$account['code']] ??= ['code' => $account['code'], 'name' => $account['name'], 'type' => $account['type'], 'balance' => '0.00'];
                $lines[$account['code']]['balance'] = ConsolidationMath::add($lines[$account['code']]['balance'], $balance);
            }

            $ctaControlling = ConsolidationMath::add($ctaControlling, $entity['split']['controlling_cta']);
            $nciEquity = ConsolidationMath::add($nciEquity, $entity['split']['nci_equity']);
            $nciNetIncome = ConsolidationMath::add($nciNetIncome, $entity['split']['nci_net_income']);
        }

        return [$lines, $ctaControlling, $nciEquity, $nciNetIncome];
    }

    /**
     * Eliminasi otomatis antar perusahaan: aturan aktif + bawaan kanonik (11900/21900 dan 41950/51950).
     *
     * @param  array<string, array{code: string, name: string, type: string, balance: string}>  $lines
     * @return list<array<string, mixed>>
     */
    private function automaticEliminations(array $lines): array
    {
        $pairs = [
            'receivable_payable:11900:21900' => ['receivable_payable', '11900', '21900'],
            'revenue_expense:41950:51950' => ['revenue_expense', '41950', '51950'],
        ];

        $rules = IntercompanyEliminationRule::query()
            ->where('is_active', true)
            ->whereIn('rule_type', ['receivable_payable', 'revenue_expense'])
            ->orderBy('id')
            ->get(['rule_type', 'source_account_code', 'target_account_code']);

        foreach ($rules as $rule) {
            $key = "{$rule->rule_type}:{$rule->source_account_code}:{$rule->target_account_code}";
            $pairs[$key] ??= [$rule->rule_type, $rule->source_account_code, $rule->target_account_code];
        }

        $running = $lines;
        $result = [];

        foreach ($pairs as [$ruleType, $sourceCode, $targetCode]) {
            $left = $running[$sourceCode]['balance'] ?? '0.00';
            $right = $running[$targetCode]['balance'] ?? '0.00';
            $leftSign = bccomp($left, '0', ConsolidationMath::MONEY_SCALE);
            $rightSign = bccomp($right, '0', ConsolidationMath::MONEY_SCALE);

            // Hanya eliminasi bila kedua sisi bukan nol dan bertanda SAMA; tanda berlawanan = tidak ada saldo timbal balik.
            if ($leftSign === 0 || $leftSign !== $rightSign) {
                continue;
            }

            // Saldo kontra (negatif, mis. pasca reversal/credit note): balik arah Dr/Cr agar kedua sisi menjadi 0.
            $reversed = $leftSign < 0;
            $amount = ConsolidationMath::min(ConsolidationMath::abs($left), ConsolidationMath::abs($right));

            $isBalance = $ruleType === 'receivable_payable';
            $row = [
                'elimination_type' => $isBalance ? ConsolidationElimination::TYPE_AUTO_IC_BALANCE : ConsolidationElimination::TYPE_AUTO_IC_PNL,
                'source_company_id' => null,
                'target_company_id' => null,
                // Piutang (11900) dikredit dan utang (21900) didebit; pendapatan (41950) didebit dan beban (51950) dikredit.
                'debit_account_code' => ($isBalance xor $reversed) ? $targetCode : $sourceCode,
                'credit_account_code' => ($isBalance xor $reversed) ? $sourceCode : $targetCode,
                'amount' => $amount,
                'description' => $isBalance
                    ? "Eliminate intercompany balances {$sourceCode} / {$targetCode}"
                    : "Eliminate intercompany revenue and expense {$sourceCode} / {$targetCode}",
                'is_automatic' => true,
            ];

            $ignoredCta = '0.00';
            $ignoredNci = '0.00';
            $this->applyElimination($running, $ignoredCta, $ignoredNci, $row);
            $result[] = $row;
        }

        return $result;
    }

    /**
     * Terapkan satu jurnal eliminasi ke saldo konsolidasi.
     *
     * @param  array<string, array{code: string, name: string, type: string, balance: string}>  $lines
     * @param  array<string, mixed>  $elimination
     */
    private function applyElimination(array &$lines, string &$ctaControlling, string &$nciEquity, array $elimination): void
    {
        $amount = (string) $elimination['amount'];

        foreach ([[$elimination['debit_account_code'], true], [$elimination['credit_account_code'], false]] as [$code, $isDebit]) {
            $code = (string) $code;
            $info = $lines[$code] ?? $this->accountInfo($code);
            $debitNormal = in_array($info['type'], self::DEBIT_NORMAL, true);
            $delta = $isDebit === $debitNormal ? $amount : ConsolidationMath::negate($amount);

            if ($code === self::CTA_CODE && $info['type'] === 'equity') {
                $ctaControlling = ConsolidationMath::add($ctaControlling, $delta);

                continue;
            }

            if ($code === self::NCI_CODE && $info['type'] === 'equity') {
                $nciEquity = ConsolidationMath::add($nciEquity, $delta);

                continue;
            }

            $lines[$code] ??= ['code' => $code, 'name' => $info['name'], 'type' => $info['type'], 'balance' => '0.00'];
            $lines[$code]['balance'] = ConsolidationMath::add($lines[$code]['balance'], $delta);
        }
    }

    /**
     * @param  array<string, array{code: string, name: string, type: string, balance: string}>  $lines
     * @return array<string, mixed>
     */
    private function statements(array $lines, string $ctaControlling, string $nciEquity, string $nciNetIncome): array
    {
        // Akun yang habis dieliminasi (saldo 0,00) tidak ditampilkan.
        $lines = array_filter($lines, fn (array $line): bool => ! ConsolidationMath::isZero($line['balance']));
        ksort($lines, SORT_STRING);

        $byType = fn (string $type): array => array_values(array_filter($lines, fn (array $line): bool => $line['type'] === $type));
        $sum = fn (array $set): string => array_reduce($set, fn (string $carry, array $line): string => ConsolidationMath::add($carry, $line['balance']), '0.00');

        $assets = $byType('asset');
        $liabilities = $byType('liability');
        $equity = $byType('equity');
        $revenue = $byType('revenue');
        $expenses = $byType('expense');

        $totalAssets = $sum($assets);
        $totalLiabilities = $sum($liabilities);
        $totalRevenue = $sum($revenue);
        $totalExpenses = $sum($expenses);
        $netIncome = ConsolidationMath::sub($totalRevenue, $totalExpenses);
        $controllingNetIncome = ConsolidationMath::sub($netIncome, $nciNetIncome);

        // 33000 pengendali digabung ke baris ekuitas 33000 bila akun itu juga punya saldo buku.
        $equityLines = [];
        foreach ($equity as $line) {
            $equityLines[$line['code']] = $line;
        }
        $this->mergeEquity($equityLines, self::CTA_CODE, $ctaControlling);
        ksort($equityLines, SORT_STRING);
        $equityLines = array_values($equityLines);

        $equityAccounts = $sum($equityLines);
        $controllingEquity = ConsolidationMath::add($equityAccounts, $controllingNetIncome);
        $totalEquityAndNci = ConsolidationMath::add($controllingEquity, $nciEquity);
        $balanceDiff = ConsolidationMath::sub($totalAssets, ConsolidationMath::add($totalLiabilities, $totalEquityAndNci));
        $controllingCta = collect($equityLines)->firstWhere('code', self::CTA_CODE)['balance'] ?? '0.00';

        $nciName = $this->accountInfo(self::NCI_CODE)['name'];
        $nciOpening = ConsolidationMath::sub($nciEquity, $nciNetIncome);

        $trialBalance = [];
        foreach ([...$assets, ...$liabilities, ...$equityLines, ...$revenue, ...$expenses] as $line) {
            $trialBalance[] = $this->trialBalanceRow($line['code'], $line['name'], $line['type'], $line['balance']);
        }
        // Porsi NCI atas laba berjalan sudah tercakup pada akun laba rugi 100%, jadi baris TB memakai saldo awal NCI.
        // Gabungkan dengan saldo 34000 standalone (bila ada) agar tidak duplikat; lewati baris 0,00/0,00.
        $nciKey = array_search(self::NCI_CODE, array_column($trialBalance, 'code'), true);
        if ($nciKey !== false) {
            $existing = $trialBalance[$nciKey];
            $standalone = ConsolidationMath::sub($existing['credit'], $existing['debit']);
            $trialBalance[$nciKey] = $this->trialBalanceRow(self::NCI_CODE, $existing['name'], 'equity', ConsolidationMath::add($standalone, $nciOpening));
        } elseif (! ConsolidationMath::isZero($nciOpening)) {
            $trialBalance[] = $this->trialBalanceRow(self::NCI_CODE, $nciName, 'equity', $nciOpening);
        }
        $trialBalance = array_values(array_filter(
            $trialBalance,
            fn (array $row): bool => ! (ConsolidationMath::isZero($row['debit']) && ConsolidationMath::isZero($row['credit'])),
        ));
        usort($trialBalance, fn (array $left, array $right): int => strcmp($left['code'], $right['code']));

        $totalDebit = array_reduce($trialBalance, fn (string $carry, array $row): string => ConsolidationMath::add($carry, $row['debit']), '0.00');
        $totalCredit = array_reduce($trialBalance, fn (string $carry, array $row): string => ConsolidationMath::add($carry, $row['credit']), '0.00');

        return [
            'trial_balance' => [
                'rows' => $trialBalance,
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'difference' => ConsolidationMath::sub($totalDebit, $totalCredit),
            ],
            'income_statement' => [
                'revenue' => $revenue,
                'expenses' => $expenses,
                'total_revenue' => $totalRevenue,
                'total_expenses' => $totalExpenses,
                'consolidated_net_income' => $netIncome,
                'net_income_attributable_to_owners' => $controllingNetIncome,
                'net_income_attributable_to_nci' => $nciNetIncome,
            ],
            'balance_sheet' => [
                'assets' => $assets,
                'liabilities' => $liabilities,
                'equity' => $equityLines,
                'total_assets' => $totalAssets,
                'total_liabilities' => $totalLiabilities,
                'equity_accounts' => $equityAccounts,
                'controlling_net_income' => $controllingNetIncome,
                'controlling_equity' => $controllingEquity,
                'non_controlling_interest' => ['code' => self::NCI_CODE, 'name' => $nciName, 'balance' => $nciEquity],
                'total_equity_and_nci' => $totalEquityAndNci,
                'total_liabilities_and_equity' => ConsolidationMath::add($totalLiabilities, $totalEquityAndNci),
                'balance_diff' => $balanceDiff,
                'difference' => $balanceDiff,
            ],
            'summary' => [
                'total_assets' => $totalAssets,
                'total_liabilities' => $totalLiabilities,
                'controlling_equity' => $controllingEquity,
                'controlling_cta' => $controllingCta,
                'controlling_cye' => $controllingNetIncome,
                'nci_equity' => $nciEquity,
                'nci_net_income' => $nciNetIncome,
                'total_equity_and_nci' => $totalEquityAndNci,
                'balance_diff' => $balanceDiff,
                'total_eliminations' => '0.00',
            ],
        ];
    }

    /**
     * @param  array<string, array{code: string, name: string, type: string, balance: string}>  $equityLines
     */
    private function mergeEquity(array &$equityLines, string $code, string $amount): void
    {
        if (ConsolidationMath::isZero($amount) && ! isset($equityLines[$code])) {
            return;
        }

        $info = $this->accountInfo($code);
        $equityLines[$code] ??= ['code' => $code, 'name' => $info['name'], 'type' => 'equity', 'balance' => '0.00'];
        $equityLines[$code]['balance'] = ConsolidationMath::add($equityLines[$code]['balance'], $amount);
    }

    /**
     * @return array{code: string, name: string, type: string, debit: string, credit: string}
     */
    private function trialBalanceRow(string $code, string $name, string $type, string $balance): array
    {
        $debitNormal = in_array($type, self::DEBIT_NORMAL, true);
        $positive = bccomp($balance, '0', ConsolidationMath::MONEY_SCALE) >= 0;
        $inDebit = $debitNormal === $positive;
        $magnitude = ConsolidationMath::abs($balance);

        return [
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'debit' => $inDebit ? $magnitude : '0.00',
            'credit' => $inDebit ? '0.00' : $magnitude,
        ];
    }

    private function naturalBalance(string $type, string $debit, string $credit): string
    {
        return in_array($type, self::DEBIT_NORMAL, true)
            ? ConsolidationMath::sub($debit, $credit)
            : ConsolidationMath::sub($credit, $debit);
    }

    private function rateKeyFor(string $type): string
    {
        return match ($type) {
            'asset', 'liability' => 'closing',
            'revenue', 'expense' => 'average',
            default => 'historical',
        };
    }

    /**
     * @return array{name: string, type: string}
     */
    private function accountInfo(string $code): array
    {
        if (isset($this->accountCache[$code])) {
            return $this->accountCache[$code];
        }

        $account = Account::query()->where('code', $code)->orderByDesc('id')->first(['name', 'type']);

        $fallbackType = match (substr($code, 0, 1)) {
            '1' => 'asset',
            '2' => 'liability',
            '3' => 'equity',
            '4', '7' => 'revenue',
            default => 'expense',
        };
        $fallbackName = match ($code) {
            self::CTA_CODE => 'Cumulative Translation Adjustment (CTA)',
            self::NCI_CODE => 'Non-Controlling Interest (NCI)',
            default => $code,
        };

        return $this->accountCache[$code] = [
            'name' => $account !== null ? (string) $account->name : $fallbackName,
            'type' => $account !== null ? (string) $account->type : $fallbackType,
        ];
    }
}
