<?php

declare(strict_types=1);

namespace App\Actions\PaymentGateway;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\Currency\DocumentFxCalculator;
use App\Services\InterBranchClearingService;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Tahap 2 kliring payment gateway (T5B-PG-PR6, #1212): mencocokkan satu mutasi kredit rekening koran
 * (pencairan batch T+1/T+2) ke sekumpulan PaymentIntent lunas yang belum dicairkan, lalu memposting jurnal
 * BCMath 2/3 kaki: Dr Bank = pencairan bersih, Dr Beban Fee = MDR batch yang belum dipotong (opsional),
 * Cr Kliring = total saldo kliring intent. Kaki bank ditautkan ke item rekonsiliasi (is_reconciled = true)
 * sehingga PostBankReconciliationJournalAction melewatinya tanpa perubahan.
 */
class MatchGatewaySettlementBatchAction
{
    /** Batas wajar potongan MDR batch terhadap total kliring (persen) sebelum perlu flag eksplisit. */
    public const MAX_FEE_VARIANCE_PERCENT = '20';

    private const MONEY_SCALE = 2;

    /** @var list<string> */
    private const SETTLEABLE_STATUSES = [PaymentIntent::STATUS_SUCCEEDED, PaymentIntent::STATUS_OVERPAID_SETTLED];

    private const RECEIPT_CONFIRMED_STATUS = 'confirmed';

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveAccount,
        private readonly DocumentFxCalculator $fx,
        private readonly BranchScopeResolver $branchResolver,
        private readonly InterBranchClearingService $interBranchClearing,
        private readonly SyncSubscriptionPaymentSettlementAction $syncSubscription,
    ) {}

    /**
     * Perusahaan pemilik rekonsiliasi: dari cabang; tanpa cabang (legacy) = perusahaan default.
     */
    public static function reconciliationCompanyId(BankReconciliation $reconciliation): ?int
    {
        if ($reconciliation->branch_id !== null) {
            $companyId = Branch::query()->whereKey($reconciliation->branch_id)->value('company_id');

            if ($companyId !== null) {
                return (int) $companyId;
            }
        }

        $default = Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

        return $default !== null ? (int) $default : null;
    }

    /**
     * @param  list<int>  $paymentIntentIds  Daftar eksplisit; boleh kosong bila $paidWindow diisi.
     * @param  array{paid_from?: string|null, paid_to?: string|null}|null  $paidWindow  Filter cutoff paid_at per config.
     * @return array{journal_entry: JournalEntry, intent_count: int, clearing_total: string, bank_payout_net: string, additional_fee: string, settlement_batch_ref: string|null}
     */
    public function execute(
        BankReconciliation $reconciliation,
        BankReconciliationItem $item,
        PaymentGatewayConfig $config,
        array $paymentIntentIds = [],
        ?string $settlementBatchRef = null,
        ?User $actor = null,
        ?array $paidWindow = null,
        bool $allowLargeFeeVariance = false,
    ): array {
        $companyId = self::reconciliationCompanyId($reconciliation);

        if ($companyId === null || (int) $config->company_id !== $companyId) {
            throw new NotFoundHttpException;
        }

        if ($actor !== null && Auth::guest()) {
            Auth::setUser($actor);
        }

        return DB::transaction(function () use (
            $reconciliation, $item, $config, $paymentIntentIds, $settlementBatchRef, $paidWindow, $allowLargeFeeVariance, $companyId, $actor,
        ): array {
            $lockedReconciliation = BankReconciliation::query()->whereKey($reconciliation->id)->lockForUpdate()->firstOrFail();
            $lockedItem = BankReconciliationItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            $bankPayoutNet = $this->assertItemEligible($lockedReconciliation, $lockedItem);
            $intents = $this->lockSettleableIntents($config, $companyId, $paymentIntentIds, $paidWindow, $actor);

            $entryDate = $lockedItem->transaction_date->format('Y-m-d');
            $bankAccount = $this->resolveLeaf(Account::query()->find($lockedReconciliation->account_id), $entryDate);
            $clearingAccount = $this->resolveLeaf(Account::query()->find($config->clearing_account_id), $entryDate);

            $clearingByBranch = $this->sumClearingByBranch($intents, [(int) $config->clearing_account_id, (int) $clearingAccount->id]);
            $clearingTotal = '0.00';

            foreach ($clearingByBranch as $branchTotal) {
                $clearingTotal = bcadd($clearingTotal, $branchTotal, self::MONEY_SCALE);
            }

            if (bccomp($bankPayoutNet, $clearingTotal, self::MONEY_SCALE) > 0) {
                throw ApiErrorException::translated(422, 'payment_gateway.settlement_exceeds_clearing', 'payment_gateway.settlement_exceeds_clearing');
            }

            $additionalFee = bcsub($clearingTotal, $bankPayoutNet, self::MONEY_SCALE);
            $this->assertFeeVariance($additionalFee, $clearingTotal, $allowLargeFeeVariance);

            $feeAccount = bccomp($additionalFee, '0', self::MONEY_SCALE) > 0
                ? $this->resolveLeaf(Account::query()->find($config->fee_expense_account_id), $entryDate)
                : null;

            $journal = $this->postJournal(
                $lockedReconciliation,
                $lockedItem,
                $companyId,
                $entryDate,
                $bankAccount,
                $clearingAccount,
                $feeAccount,
                $bankPayoutNet,
                $additionalFee,
                $clearingByBranch,
                $settlementBatchRef,
            );

            /** @var JournalEntryLine $bankLine */
            $bankLine = $journal->lines()->where('account_id', $bankAccount->id)->where('debit', '>', 0)->firstOrFail();

            $lockedItem->update(['journal_entry_line_id' => $bankLine->id, 'is_reconciled' => true]);

            foreach ($intents as $intent) {
                $intent->forceFill([
                    'settled_bank_reconciliation_item_id' => $lockedItem->id,
                    'settlement_journal_entry_id' => $journal->id,
                    'settlement_batch_ref' => $settlementBatchRef ?? $intent->settlement_batch_ref,
                ])->save();

                $this->syncSubscription->execute($intent);
            }

            $lockedReconciliation->recalculateBalances();
            $reconciliation->refresh();
            $item->refresh();

            return [
                'journal_entry' => $journal,
                'intent_count' => $intents->count(),
                'clearing_total' => $clearingTotal,
                'bank_payout_net' => $bankPayoutNet,
                'additional_fee' => $additionalFee,
                'settlement_batch_ref' => $settlementBatchRef,
            ];
        });
    }

    /**
     * @return string nominal pencairan bersih (kredit mutasi bank)
     */
    private function assertItemEligible(BankReconciliation $reconciliation, BankReconciliationItem $item): string
    {
        $credit = (string) $item->credit;
        $debit = (string) $item->debit;

        $eligible = ! in_array($reconciliation->status, ['completed', 'locked', 'cancelled'], true)
            && $item->bank_reconciliation_id === $reconciliation->id
            && ! $item->is_reconciled
            && $item->journal_entry_line_id === null
            && bccomp($credit, '0', self::MONEY_SCALE) > 0
            && bccomp($debit, '0', self::MONEY_SCALE) === 0;

        if (! $eligible) {
            throw ApiErrorException::translated(422, 'payment_gateway.settlement_item_not_eligible', 'payment_gateway.settlement_item_not_eligible');
        }

        return bcadd($credit, '0', self::MONEY_SCALE);
    }

    /**
     * @param  list<int>  $paymentIntentIds
     * @param  array{paid_from?: string|null, paid_to?: string|null}|null  $paidWindow
     * @return Collection<int, PaymentIntent>
     */
    private function lockSettleableIntents(PaymentGatewayConfig $config, int $companyId, array $paymentIntentIds, ?array $paidWindow, ?User $actor): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $paymentIntentIds)));
        $from = $paidWindow['paid_from'] ?? null;
        $to = $paidWindow['paid_to'] ?? null;

        if ($ids === [] && $from === null && $to === null) {
            throw ApiErrorException::translated(422, 'payment_gateway.settlement_intents_invalid', 'payment_gateway.settlement_intents_invalid');
        }

        $query = PaymentIntent::query()
            ->where('company_id', $companyId)
            ->where('payment_gateway_config_id', $config->id)
            ->where(fn ($paid) => $paid
                ->whereIn('status', self::SETTLEABLE_STATUSES)
                ->orWhere(fn ($partial) => $partial
                    ->where('status', PaymentIntent::STATUS_PARTIALLY_PAID)
                    ->whereNotNull('ar_receipt_id')))
            ->whereNull('settled_bank_reconciliation_item_id')
            ->whereNull('settlement_journal_entry_id');

        // Isolasi cabang: user terkunci satu cabang tidak boleh mencairkan intent cabang lain (filter paid_from/paid_to).
        if ($actor !== null && ! $this->branchResolver->userCanViewAllBranches($actor)) {
            $query->whereIn('branch_id', $this->branchResolver->allowedBranchIds($actor, $companyId));
        }

        if ($ids !== []) {
            $query->whereIn('id', $ids);
        }

        if ($from !== null) {
            $query->where('paid_at', '>=', $from);
        }

        if ($to !== null) {
            $query->where('paid_at', '<=', $to);
        }

        $intents = $query->orderBy('id')->lockForUpdate()->get();

        // Setiap ID eksplisit wajib layak: tidak ada yang diam-diam dilewati (lintas config/perusahaan, belum lunas, sudah dicairkan).
        if ($intents->isEmpty() || ($ids !== [] && $intents->count() !== count($ids))) {
            throw ApiErrorException::translated(422, 'payment_gateway.settlement_intents_invalid', 'payment_gateway.settlement_intents_invalid');
        }

        // Intent bertaut ArReceipt hanya layak bila kuitansinya masih terkonfirmasi (bukan void/dibatalkan).
        $intents->load('arReceipt');

        foreach ($intents as $intent) {
            if ($intent->ar_receipt_id !== null && $intent->arReceipt?->status !== self::RECEIPT_CONFIRMED_STATUS) {
                throw ApiErrorException::translated(422, 'payment_gateway.settlement_intents_invalid', 'payment_gateway.settlement_intents_invalid');
            }
        }

        return $intents;
    }

    /**
     * Saldo kliring 11130 mengambang per intent, dalam IDR dasar, dikelompokkan per cabang intent.
     *
     * Bila jurnal Tahap 1 tertaut (jurnal ArReceipt / jurnal fee intent), saldo = SUM(debit - credit) baris akun kliring
     * pada jurnal itu sehingga bebas selisih pembulatan valas. Tanpa jurnal tertaut dihitung per komponen:
     * (gross - surcharge) + surcharge - fee, masing-masing dikonversi ke IDR dasar.
     *
     * @param  Collection<int, PaymentIntent>  $intents
     * @param  list<int>  $clearingAccountIds
     * @return array<int, string> total kliring per branch_id (kunci terurut naik)
     */
    private function sumClearingByBranch(Collection $intents, array $clearingAccountIds): array
    {
        $byBranch = [];

        foreach ($intents as $intent) {
            $balance = $this->intentClearingBalance($intent, $clearingAccountIds);

            if (bccomp($balance, '0', self::MONEY_SCALE) <= 0) {
                throw ApiErrorException::translated(422, 'payment_gateway.settlement_intents_invalid', 'payment_gateway.settlement_intents_invalid');
            }

            $branchId = (int) $intent->branch_id;
            $byBranch[$branchId] = bcadd($byBranch[$branchId] ?? '0.00', $balance, self::MONEY_SCALE);
        }

        ksort($byBranch);

        return $byBranch;
    }

    /**
     * @param  list<int>  $clearingAccountIds
     */
    private function intentClearingBalance(PaymentIntent $intent, array $clearingAccountIds): string
    {
        $journalIds = array_values(array_filter([
            $intent->arReceipt?->journal_entry_id,
            $intent->fee_journal_entry_id,
        ], fn ($id): bool => $id !== null));

        if ($journalIds !== []) {
            $lines = JournalEntryLine::query()
                ->whereIn('journal_entry_id', $journalIds)
                ->whereIn('account_id', $clearingAccountIds)
                ->get(['debit', 'credit']);

            if ($lines->isNotEmpty()) {
                $balance = '0.00';

                foreach ($lines as $line) {
                    $balance = bcadd($balance, bcsub((string) $line->debit, (string) $line->credit, self::MONEY_SCALE), self::MONEY_SCALE);
                }

                return $balance;
            }
        }

        $rate = (string) $intent->exchange_rate;
        $gross = (string) $intent->paid_gross_amount;

        if (bccomp($gross, '0', self::MONEY_SCALE) === 0) {
            return $this->fx->toBaseAmount((string) $intent->net_settled_amount, $rate);
        }

        $surcharge = (string) $intent->customer_surcharge_amount;
        $principal = bcsub($gross, $surcharge, self::MONEY_SCALE);

        return bcsub(
            bcadd($this->fx->toBaseAmount($principal, $rate), $this->fx->toBaseAmount($surcharge, $rate), self::MONEY_SCALE),
            $this->fx->toBaseAmount((string) $intent->gateway_fee_amount, $rate),
            self::MONEY_SCALE,
        );
    }

    private function assertFeeVariance(string $additionalFee, string $clearingTotal, bool $allowLargeFeeVariance): void
    {
        if ($allowLargeFeeVariance || bccomp($additionalFee, '0', self::MONEY_SCALE) === 0) {
            return;
        }

        $feeScaled = bcmul($additionalFee, '100', self::MONEY_SCALE);
        $limitScaled = bcmul($clearingTotal, self::MAX_FEE_VARIANCE_PERCENT, self::MONEY_SCALE);

        if (bccomp($feeScaled, $limitScaled, self::MONEY_SCALE) > 0) {
            throw ApiErrorException::translated(422, 'payment_gateway.settlement_fee_variance_too_large', 'payment_gateway.settlement_fee_variance_too_large');
        }
    }

    private function resolveLeaf(?Account $account, string $entryDate): Account
    {
        $resolved = $account !== null ? $this->resolveAccount->resolveLeafCounterpart($account, $entryDate) : null;

        return $resolved ?? throw ApiErrorException::translated(422, 'payment_gateway.settlement_account_unresolved', 'payment_gateway.settlement_account_unresolved');
    }

    /**
     * @param  array<int, string>  $clearingByBranch  total kliring per branch_id intent
     */
    private function postJournal(
        BankReconciliation $reconciliation,
        BankReconciliationItem $item,
        int $companyId,
        string $entryDate,
        Account $bankAccount,
        Account $clearingAccount,
        ?Account $feeAccount,
        string $bankPayoutNet,
        string $additionalFee,
        array $clearingByBranch,
        ?string $settlementBatchRef,
    ): JournalEntry {
        $memo = $settlementBatchRef !== null ? "Settlement {$settlementBatchRef}" : 'Payment gateway settlement';
        // Kaki bank/fee di cabang rekonsiliasi (tanpa cabang = cabang intent terkecil); kliring 11130 dikredit per cabang
        // asal intent agar saldo 11130 tiap cabang nol (selisih antar cabang diinjeksi 1999-IBC oleh CreateJournalEntryAction).
        $homeBranchId = $reconciliation->branch_id !== null ? (int) $reconciliation->branch_id : (int) array_key_first($clearingByBranch);
        $lines = [['account_id' => $bankAccount->id, 'branch_id' => $homeBranchId, 'debit' => $bankPayoutNet, 'credit' => '0.00', 'memo' => $memo]];

        if ($feeAccount !== null) {
            $lines[] = ['account_id' => $feeAccount->id, 'branch_id' => $homeBranchId, 'debit' => $additionalFee, 'credit' => '0.00', 'memo' => $memo];
        }

        foreach ($clearingByBranch as $intentBranchId => $branchTotal) {
            $lines[] = ['account_id' => $clearingAccount->id, 'branch_id' => $intentBranchId, 'debit' => '0.00', 'credit' => $branchTotal, 'memo' => $memo];
        }

        $this->assertInterBranchClearingConfigured($lines, $entryDate);

        return $this->createJournalEntry->execute([
            'entry_date' => $entryDate,
            'reference' => $settlementBatchRef ?? "GWSET-{$reconciliation->id}-{$item->id}",
            'description' => "Payment gateway settlement - {$bankAccount->code}",
            'status' => 'posted',
            'journal_type' => 'system',
            'branch_id' => $reconciliation->branch_id,
            'company_id' => $companyId,
            'source_type' => BankReconciliation::class,
            'source_id' => $reconciliation->id,
            'lines' => $lines,
        ]);
    }

    /**
     * Jurnal lintas cabang membutuhkan akun kliring antar-cabang (1999-IBC) pada COA aktif; tanpa itu 422 bersih.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function assertInterBranchClearingConfigured(array $lines, string $entryDate): void
    {
        $branchIds = array_unique(array_map(fn (array $line): int => (int) $line['branch_id'], $lines));

        if (count($branchIds) <= 1) {
            return;
        }

        $fiscalYearId = FiscalYear::query()->where('start_date', '<=', $entryDate)->where('end_date', '>=', $entryDate)->value('id');

        if ($fiscalYearId !== null && $this->interBranchClearing->resolveAccountIdForFiscalYear((int) $fiscalYearId) === null) {
            throw ApiErrorException::translated(422, 'payment_gateway.settlement_account_unresolved', 'payment_gateway.settlement_account_unresolved');
        }
    }
}
