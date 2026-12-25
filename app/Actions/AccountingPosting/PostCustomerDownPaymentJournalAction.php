<?php

namespace App\Actions\AccountingPosting;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\CustomerDownPayment;
use App\Models\JournalEntry;
use App\Services\Currency\DocumentFxCalculator;
use Illuminate\Support\Facades\DB;

/**
 * Jurnal penerimaan uang muka pelanggan (#2096): Dr kas/bank / Cr 21320 (bersih) / Cr PPN keluaran.
 *
 * Kedua sisi kredit dikonversi pada kurs komersial dokumen dan bank adalah angka penyeimbang, jadi jurnal valas seimbang
 * sampai sen. Uang muka adalah pos nonmoneter: saldo 21320 tetap pada kurs ini dan tidak ikut revaluasi kurs.
 */
class PostCustomerDownPaymentJournalAction
{
    public const LIABILITY_ACCOUNT_SETTING = 'customer_down_payment_account_id';

    public const LIABILITY_ACCOUNT_CODE = '21320';

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly DocumentFxCalculator $fx,
    ) {}

    public function execute(CustomerDownPayment $downPayment): ?JournalEntry
    {
        if ($downPayment->journal_entry_id !== null) {
            return $downPayment->journalEntry;
        }

        if ($downPayment->status !== CustomerDownPayment::STATUS_CONFIRMED) {
            return null;
        }

        return DB::transaction(function () use ($downPayment): JournalEntry {
            $dpDate = $downPayment->dp_date->toDateString();
            $rate = DocumentFxCalculator::validatedRateOrFail($downPayment->exchange_rate, $downPayment->currency, $dpDate);
            $netBase = $this->fx->toBaseAmount($downPayment->amount, $rate);
            $taxBase = $this->fx->toBaseAmount($downPayment->tax_amount, $rate);

            $lines = [
                $this->line($downPayment, $downPayment->bank_account_id, debit: bcadd($netBase, $taxBase, 2)),
                $this->line($downPayment, $this->liabilityAccount($dpDate)->id, credit: $netBase),
            ];

            if (bccomp($taxBase, '0', 2) > 0) {
                $taxAccount = $this->resolveControlAccount->resolveTaxAccount(
                    $downPayment->taxRule?->account_id,
                    'tax_ppn_output_default_account_id',
                    $dpDate,
                );
                $lines[] = $this->line($downPayment, $taxAccount->id, credit: $taxBase);
            }

            $journalEntry = $this->createJournalEntry->execute([
                'entry_date' => $dpDate,
                'reference' => $downPayment->dp_number,
                'description' => "Customer Down Payment {$downPayment->dp_number}",
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => CustomerDownPayment::class,
                'source_id' => $downPayment->id,
                'branch_id' => $downPayment->branch_id,
                'company_id' => $downPayment->company_id,
                'lines' => $lines,
            ]);

            $downPayment->update(['journal_entry_id' => $journalEntry->id]);

            return $journalEntry;
        });
    }

    /**
     * Akun 21320 di COA yang berlaku pada tanggal uang muka, bukan COA hari ini. Pencarian per kode bisa menemukan akun
     * buatan perusahaan yang kebetulan memakai kode itu, jadi tipenya diperiksa sebelum dipakai.
     */
    private function liabilityAccount(string $dpDate): Account
    {
        $account = $this->resolveControlAccount->resolveSettingAccount(
            self::LIABILITY_ACCOUNT_SETTING,
            self::LIABILITY_ACCOUNT_CODE,
            $this->resolveControlAccount->resolveVersion($dpDate)->id,
        );

        if ($account->type !== 'liability') {
            throw ApiErrorException::translated(
                422,
                'accounting.gl_setting_not_configured',
                'accounting.gl_setting_not_configured',
                ['setting' => self::LIABILITY_ACCOUNT_SETTING],
            );
        }

        return $account;
    }

    /**
     * @return array{account_id: int, debit: string, credit: string, memo: string}
     */
    private function line(CustomerDownPayment $downPayment, int $accountId, string $debit = '0.00', string $credit = '0.00'): array
    {
        return [
            'account_id' => $accountId,
            'debit' => $debit,
            'credit' => $credit,
            'memo' => "Down Payment {$downPayment->dp_number}",
        ];
    }
}
