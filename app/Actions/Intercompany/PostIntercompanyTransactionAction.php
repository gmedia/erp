<?php

namespace App\Actions\Intercompany;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\Company;
use App\Models\IntercompanyTransaction;
use App\Models\JournalEntry;
use App\Services\Currency\DocumentFxCalculator;
use App\Support\Database\TransactionRetrier;
use App\Support\Intercompany\IntercompanyPeriodGuard;
use Illuminate\Support\Facades\Auth;

/**
 * Posting transaksi antar perusahaan sebagai DUA jurnal cermin (T4D-PR4, #1093), atomik.
 *
 * Entitas sumber (A)  : sale/recharge  Dr 11900 / Cr 41950 (atau override); loan/transfer Dr 11900 / Cr akun lawan A.
 * Entitas target (B)  : sale/recharge  Dr 51950 (atau override) / Cr 21900; loan/transfer Dr akun lawan B / Cr 21900.
 *
 * Syarat: status `approved` (SoD persetujuan tidak pernah dilewati). Periode KEDUA perusahaan harus
 * terbuka; bila salah satu tertutup, tidak ada jurnal yang dibuat. Setiap jurnal dikonversi ke mata
 * uang fungsional entitasnya (BCMath, 1:1 bila sama) sehingga Dr == Cr per entitas.
 */
class PostIntercompanyTransactionAction
{
    private const SCALE = 2;

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
        private readonly ResolveControlAccountAction $controlAccounts,
        private readonly DocumentFxCalculator $fx,
    ) {}

    public function execute(IntercompanyTransaction $transaction): IntercompanyTransaction
    {
        return TransactionRetrier::run(function () use ($transaction): IntercompanyTransaction {
            /** @var IntercompanyTransaction $locked */
            $locked = IntercompanyTransaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($locked->status !== IntercompanyTransaction::STATUS_APPROVED) {
                throw ApiErrorException::translated(422, 'intercompany.not_approved', 'intercompany.not_approved');
            }

            $locked->loadMissing(['sourceCompany.baseCurrency', 'targetCompany.baseCurrency', 'currency']);
            $date = $locked->transaction_date->toDateString();

            IntercompanyPeriodGuard::assertBothOpen($this->periodGuard, $locked, $date);

            // Resolusi COA mengikuti TANGGAL TRANSAKSI (bukan hari ini) agar dokumen periode/tahun fiskal lalu
            // tetap terposting setelah rollover versi COA.
            $coaVersionId = (int) $this->controlAccounts->resolveVersion($date)->id;
            $receivable = $this->controlAccounts->resolveSettingAccount('intercompany_receivable_account_id', '11900', $coaVersionId);
            $payable = $this->controlAccounts->resolveSettingAccount('intercompany_payable_account_id', '21900', $coaVersionId);
            $controls = [$receivable, $payable];

            $sourceLines = $this->sourceLines($locked, $coaVersionId, $receivable, $controls);
            $targetLines = $this->targetLines($locked, $coaVersionId, $payable, $controls);

            $sourceRate = $this->rateFor($locked, $locked->sourceCompany, $date, $locked->source_branch_id);
            $targetRate = $this->rateFor($locked, $locked->targetCompany, $date, $locked->target_branch_id);

            $sourceJournal = $this->createMirror($locked, $locked->sourceCompany, $locked->source_branch_id, $sourceLines, $date, $locked->targetCompany, $sourceRate);
            $targetJournal = $this->createMirror($locked, $locked->targetCompany, $locked->target_branch_id, $targetLines, $date, $locked->sourceCompany, $targetRate);

            $locked->update([
                'status' => IntercompanyTransaction::STATUS_POSTED,
                'source_journal_entry_id' => $sourceJournal->id,
                'target_journal_entry_id' => $targetJournal->id,
                'exchange_rate' => $sourceRate,
                'posted_by' => Auth::id(),
                'posted_at' => now(),
            ]);

            return $locked->refresh()->load(IntercompanyTransaction::RESOURCE_RELATIONS);
        }, 'concurrency.conflict');
    }

    /**
     * Baris entitas sumber (nominal dalam mata uang dokumen; dikonversi saat jurnal dibuat).
     *
     * @param  list<Account>  $controls
     * @return list<array{account: Account, side: string}>
     */
    private function sourceLines(IntercompanyTransaction $tx, int $coaVersionId, Account $receivable, array $controls): array
    {
        $credit = $this->isCounterpartLegRequired($tx)
            ? $this->counterpartAccount($tx->source_counterpart_account_id, $coaVersionId, 'source', $controls)
            : $this->overrideOrSetting($tx->source_counterpart_account_id, 'intercompany_revenue_account_id', '41950', $coaVersionId, 'source', $controls);

        return [['account' => $receivable, 'side' => 'debit'], ['account' => $credit, 'side' => 'credit']];
    }

    /**
     * @param  list<Account>  $controls
     * @return list<array{account: Account, side: string}>
     */
    private function targetLines(IntercompanyTransaction $tx, int $coaVersionId, Account $payable, array $controls): array
    {
        $debit = $this->isCounterpartLegRequired($tx)
            ? $this->counterpartAccount($tx->target_counterpart_account_id, $coaVersionId, 'target', $controls)
            : $this->overrideOrSetting($tx->target_counterpart_account_id, 'intercompany_expense_account_id', '51950', $coaVersionId, 'target', $controls);

        return [['account' => $debit, 'side' => 'debit'], ['account' => $payable, 'side' => 'credit']];
    }

    private function isCounterpartLegRequired(IntercompanyTransaction $tx): bool
    {
        return in_array($tx->transaction_type, IntercompanyTransaction::COUNTERPART_REQUIRED_TYPES, true);
    }

    /**
     * @param  list<Account>  $controls
     */
    private function overrideOrSetting(?int $overrideId, string $settingKey, string $fallbackCode, int $coaVersionId, string $side, array $controls): Account
    {
        if ($overrideId === null) {
            return $this->controlAccounts->resolveSettingAccount($settingKey, $fallbackCode, $coaVersionId);
        }

        return $this->counterpartAccount($overrideId, $coaVersionId, $side, $controls);
    }

    /**
     * Akun lawan eksplisit harus aktif, daun (bukan induk), berada di COA yang berlaku pada tanggal jurnal,
     * dan bukan akun kontrol antar perusahaan (11900/21900) agar jurnal tidak saling meniadakan.
     *
     * @param  list<Account>  $controls
     */
    private function counterpartAccount(?int $accountId, int $coaVersionId, string $side, array $controls): Account
    {
        $account = $accountId !== null
            ? Account::query()->whereKey($accountId)->withCount('children')->first()
            : null;

        if (
            $account === null
            || ! $account->is_active
            || (int) $account->coa_version_id !== $coaVersionId
            || $account->children_count > 0
        ) {
            throw ApiErrorException::translated(422, 'intercompany.counterpart_account_invalid', 'intercompany.counterpart_account_invalid', ['side' => $side]);
        }

        foreach ($controls as $control) {
            if ((int) $control->id === (int) $account->id || $control->code === $account->code) {
                throw ApiErrorException::translated(422, 'intercompany.counterpart_account_is_control', 'intercompany.counterpart_account_is_control', ['side' => $side]);
            }
        }

        return $account;
    }

    /**
     * @param  list<array{account: Account, side: string}>  $legs
     */
    private function createMirror(
        IntercompanyTransaction $tx,
        Company $company,
        ?int $branchId,
        array $legs,
        string $date,
        Company $counterparty,
        string $rate,
    ): JournalEntry {
        $amount = $this->toFunctional($tx, $rate);

        if (bccomp($amount, '0', self::SCALE) <= 0) {
            throw ApiErrorException::translated(422, 'intercompany.converted_amount_invalid', 'intercompany.converted_amount_invalid');
        }

        $memo = $tx->transaction_number . ' / ' . ($counterparty->code ?? $counterparty->name);

        $lines = array_map(fn (array $leg): array => [
            'account_id' => $leg['account']->id,
            'branch_id' => $branchId,
            'department_id' => null,
            'debit' => $leg['side'] === 'debit' ? $amount : '0.00',
            'credit' => $leg['side'] === 'credit' ? $amount : '0.00',
            'memo' => $memo,
        ], $legs);

        return $this->createJournalEntry->execute([
            'entry_date' => $date,
            'reference' => $tx->transaction_number,
            'description' => 'Transaksi antar perusahaan ' . $tx->transaction_number . ' (' . $tx->transaction_type . ')',
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => IntercompanyTransaction::class,
            'source_id' => $tx->id,
            'branch_id' => $branchId,
            'company_id' => (int) $company->id,
            'lines' => $lines,
        ]);
    }

    /**
     * Nominal dokumen dalam mata uang fungsional entitas (BCMath; 1:1 bila kurs 1).
     */
    private function toFunctional(IntercompanyTransaction $tx, string $rate): string
    {
        return bccomp($rate, '1', 6) === 0
            ? bcadd((string) $tx->amount, '0', self::SCALE)
            : $this->fx->toBaseAmount((string) $tx->amount, $rate);
    }

    private function rateFor(IntercompanyTransaction $tx, Company $company, string $date, ?int $branchId): string
    {
        $functional = $company->baseCurrency?->code;

        return $this->fx->resolveCommercialRate(
            (string) $tx->currency->code,
            $date,
            $branchId,
            (int) $company->id,
            null,
            $functional,
        );
    }
}
