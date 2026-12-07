<?php

namespace App\Actions\AccountingPosting;

use App\Actions\AccountingPosting\Concerns\ConvertsJournalLinesToBaseCurrency;
use App\Actions\AccountingPosting\Concerns\PostsRealizedFxSettlement;
use App\Actions\AccountingPosting\Concerns\PostsWithholdingSlipLines;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\ApPayment;
use App\Models\ApPaymentAllocation;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Services\Currency\DocumentFxCalculator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PostApPaymentJournalAction
{
    use ConvertsJournalLinesToBaseCurrency;
    use PostsRealizedFxSettlement;
    use PostsWithholdingSlipLines;

    public const AP_CONTROL_ACCOUNT_CODE = '21100';

    public const AP_DISCOUNT_ACCOUNT_CODE = '51900';

    public function __construct(
        private CreateJournalEntryAction $createJournalEntry,
        private ResolveControlAccountAction $resolveControlAccount,
    ) {}

    public function execute(ApPayment $apPayment): ?JournalEntry
    {
        if ($apPayment->journal_entry_id !== null) {
            /** @var JournalEntry|null $existing */
            $existing = $apPayment->journalEntry()->first();

            return $existing;
        }

        if ($apPayment->status !== 'confirmed') {
            return null;
        }

        return DB::transaction(function () use ($apPayment): JournalEntry {
            $amount = round((float) $apPayment->total_amount, 2);

            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'total_amount' => 'Cannot post a payment with non-positive total amount.',
                ]);
            }

            $entryDate = $apPayment->payment_date->format('Y-m-d');

            if ($this->isForeignCurrency($apPayment->currency)) {
                return $this->postForeign($apPayment, $entryDate);
            }

            // B4: pembayaran IDR tidak boleh membawa alokasi valas (422 fx.allocation_currency_mismatch).
            $this->assertIdrAllocationsOnly($apPayment);

            $apAccount = $this->resolveControlAccount->execute(self::AP_CONTROL_ACCOUNT_CODE, $entryDate);

            // Issue #437: diskon alokasi dijurnal ke akun diskon; AP didebit sebesar kas + diskon.
            $discount = round((float) $apPayment->allocations()->sum('discount_taken'), 2);
            $withholding = $this->paymentWithholdingLines($apPayment, $entryDate);
            $withholdingTotal = $this->sumWithholding($withholding);
            $lines = [
                [
                    'account_id' => $apAccount->id,
                    'debit' => round($amount + $discount + $withholdingTotal, 2),
                    'credit' => 0,
                    'memo' => "Payment {$apPayment->payment_number}",
                ],
                [
                    'account_id' => (int) $apPayment->bank_account_id,
                    'debit' => 0,
                    'credit' => $amount,
                    'memo' => "Payment {$apPayment->payment_number}",
                ],
            ];

            if ($discount > 0) {
                $discountAccount = $this->resolveControlAccount->execute(self::AP_DISCOUNT_ACCOUNT_CODE, $entryDate);
                $lines[] = [
                    'account_id' => $discountAccount->id,
                    'debit' => 0,
                    'credit' => $discount,
                    'memo' => "Discount {$apPayment->payment_number}",
                ];
            }

            // T1A-PR5: hanya bila ada alokasi berslip (withholding > 0). Mode legacy tidak berubah.
            foreach ($withholding as $line) {
                $lines[] = [
                    'account_id' => $line['account_id'],
                    'debit' => 0,
                    'credit' => $line['amount'],
                    'memo' => "Withholding {$apPayment->payment_number}",
                ];
            }

            return $this->persist($apPayment, $entryDate, $lines);
        });
    }

    /**
     * Pembayaran valas (T2A-PR4, #1020). AP didebit pada kurs historis tiap bill; kas, diskon,
     * dan PPh dikonversi ke base IDR pada kurs pembayaran; selisih kurs terealisasi ke akun GL FX.
     *
     * Kas adalah angka penyeimbang: Dr AP + Dr rugi = Cr kas + Cr diskon + Cr PPh + Cr laba.
     */
    private function postForeign(ApPayment $apPayment, string $entryDate): JournalEntry
    {
        $payRate = DocumentFxCalculator::validatedRateOrFail(
            (string) $apPayment->exchange_rate,
            strtoupper((string) $apPayment->currency),
            $entryDate,
        );
        $allocations = ApPaymentAllocation::query()
            ->where('ap_payment_id', $apPayment->id)
            ->with('supplierBill')
            ->get();
        $this->assertSameCurrencyAllocations($apPayment, $allocations);

        $apDebit = '0.00';
        $realized = '0.00';
        $discountBase = '0.00';
        $allocatedCash = '0.00';

        foreach ($allocations as $allocation) {
            $bill = $allocation->supplierBill;
            $docRate = DocumentFxCalculator::validatedRateOrFail(
                (string) $bill->exchange_rate,
                strtoupper((string) $bill->currency),
                $entryDate,
            );
            $allocatedCash = bcadd($allocatedCash, (string) $allocation->allocated_amount, 2);
            // Settlement valas per alokasi = kas + diskon + PPh berslip (PPh tanpa slip bukan kas, tidak dijurnal).
            $settlement = bcadd(
                bcadd((string) $allocation->allocated_amount, (string) $allocation->discount_taken, 2),
                $allocation->withholding_tax_slip_id !== null ? (string) $allocation->withholding_amount : '0.00',
                2,
            );
            $parts = $this->realizedFxForAllocation($settlement, $docRate, $payRate, isAr: false);

            $apDebit = bcadd($apDebit, $parts['doc_base'], 2);
            $realized = bcadd($realized, $parts['realized'], 2);
            $discountBase = bcadd($discountBase, $this->baseOf((string) $allocation->discount_taken, $payRate), 2);

            $allocation->forceFill([
                'settled_base_amount' => $parts['settled_base'],
                'realized_fx_gain_loss' => $parts['realized'],
            ])->save();
        }

        // Kas tak teralokasi (unapplied) didebitkan ke AP pada kurs pembayaran, sehingga kas tetap masuk GL.
        $unallocated = bcsub((string) $apPayment->total_amount, $allocatedCash, 2);
        if (bccomp($unallocated, '0', 2) < 0) {
            throw ValidationException::withMessages([
                'allocations' => 'Allocated amount exceeds the payment total amount.',
            ]);
        }
        if (bccomp($unallocated, '0', 2) > 0) {
            $apDebit = bcadd($apDebit, $this->baseOf($unallocated, $payRate), 2);
        }

        $withholding = $this->paymentWithholdingLines($apPayment, $entryDate);
        $withholdingBase = '0.00';
        foreach ($withholding as $line) {
            $withholdingBase = bcadd($withholdingBase, $this->baseOf($line['amount'], $payRate), 2);
        }

        // Kas = sisi debit - diskon - PPh - laba + rugi (jurnal seimbang tepat 0.00).
        $gain = bccomp($realized, '0', 2) > 0 ? $realized : '0.00';
        $loss = bccomp($realized, '0', 2) < 0 ? bcmul($realized, '-1', 2) : '0.00';
        $cashBase = bcadd(bcsub(bcsub(bcsub($apDebit, $discountBase, 2), $withholdingBase, 2), $gain, 2), $loss, 2);

        $apAccount = $this->resolveControlAccount->execute(self::AP_CONTROL_ACCOUNT_CODE, $entryDate);
        $memo = "Payment {$apPayment->payment_number}";
        $lines = [
            ['account_id' => $apAccount->id, 'debit' => (float) $apDebit, 'credit' => 0, 'memo' => $memo],
            ['account_id' => (int) $apPayment->bank_account_id, 'debit' => 0, 'credit' => (float) $cashBase, 'memo' => $memo],
        ];

        if (bccomp($discountBase, '0', 2) > 0) {
            $discountAccount = $this->resolveControlAccount->execute(self::AP_DISCOUNT_ACCOUNT_CODE, $entryDate);
            $lines[] = [
                'account_id' => $discountAccount->id,
                'debit' => 0,
                'credit' => (float) $discountBase,
                'memo' => "Discount {$apPayment->payment_number}",
            ];
        }

        foreach ($withholding as $line) {
            $lines[] = [
                'account_id' => $line['account_id'],
                'debit' => 0,
                'credit' => (float) $this->baseOf($line['amount'], $payRate),
                'memo' => "Withholding {$apPayment->payment_number}",
            ];
        }

        // Pembayaran: rugi kurs = Dr, laba kurs = Cr (dibalik dari AR); pemanggil memakai arah AP.
        $fxLine = $this->realizedFxLine($realized, $this->resolveControlAccount, $entryDate, "FX {$apPayment->payment_number}");
        if ($fxLine !== null) {
            $lines[] = $fxLine;
        }

        return $this->persist($apPayment, $entryDate, $lines);
    }

    /**
     * @return list<array{account_id: int, amount: float}>
     */
    private function paymentWithholdingLines(ApPayment $apPayment, string $entryDate): array
    {
        return $this->withholdingLinesFor(
            $this->withholdingRowsFromAllocations(
                ApPaymentAllocation::query()
                    ->where('ap_payment_id', $apPayment->id)
                    ->whereNotNull('withholding_tax_slip_id')
                    ->where('withholding_amount', '>', 0)
                    ->with('withholdingTaxSlip')
                    ->get(),
            ),
            $this->resolveControlAccount,
            $entryDate,
            'tax_pph_payable_default_account_id',
        );
    }

    /**
     * Pembayaran IDR hanya boleh mengalokasikan bill IDR (422 fx.allocation_currency_mismatch).
     */
    private function assertIdrAllocationsOnly(ApPayment $apPayment): void
    {
        $foreign = ApPaymentAllocation::query()
            ->where('ap_payment_id', $apPayment->id)
            ->whereHas('supplierBill', fn ($q) => $q->where('currency', '!=', Currency::BASE_IDR))
            ->exists();

        if ($foreign) {
            throw ApiErrorException::translated(
                422,
                'fx.allocation_currency_mismatch',
                'fx.allocation_currency_mismatch',
            );
        }
    }

    /**
     * Setiap bill wajib berdenominasi sama dengan pembayaran (422 fx.allocation_currency_mismatch).
     *
     * @param  Collection<int, ApPaymentAllocation>  $allocations
     */
    private function assertSameCurrencyAllocations(ApPayment $apPayment, Collection $allocations): void
    {
        $expected = strtoupper((string) $apPayment->currency);

        foreach ($allocations as $allocation) {
            if (strtoupper((string) $allocation->supplierBill->currency) !== $expected) {
                throw ApiErrorException::translated(
                    422,
                    'fx.allocation_currency_mismatch',
                    'fx.allocation_currency_mismatch',
                );
            }
        }
    }

    private function baseOf(string|int|float $amount, string $rate): string
    {
        return app(DocumentFxCalculator::class)->toBaseAmount($amount, $rate);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function persist(ApPayment $apPayment, string $entryDate, array $lines): JournalEntry
    {
        $journalEntry = $this->createJournalEntry->execute([
            'entry_date' => $entryDate,
            'reference' => $apPayment->payment_number,
            'description' => "AP Payment {$apPayment->payment_number}",
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => ApPayment::class,
            'source_id' => $apPayment->id,
            'branch_id' => $apPayment->branch_id,
            'lines' => $lines,
        ]);

        $apPayment->forceFill([
            'journal_entry_id' => $journalEntry->id,
        ])->save();

        return $journalEntry;
    }
}
